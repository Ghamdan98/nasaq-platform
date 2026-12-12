<?php

namespace App\Services\Accounting;

use App\Models\AccountingAccount;
use App\Models\AccountingJournalEntry;
use App\Models\AccountingJournalEntryLine;
use App\Models\AuditLog;
use App\Models\Company;
use App\Models\CompanyMembership;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use JsonException;
use Symfony\Component\HttpFoundation\File\UploadedFile;

class ChartOfAccountsImportService
{
    private const CATEGORIES = ['asset', 'liability', 'equity', 'revenue', 'expense'];

    private const PREVIEW_LIFETIME_MINUTES = 15;

    public function __construct(private readonly ChartOfAccountsSpreadsheetReader $reader) {}

    public function preview(UploadedFile $file, CompanyMembership $membership, int $userId, bool $replaceExisting = false): array
    {
        $company = Company::query()->findOrFail($membership->company_id);
        abort_unless($company->setup_status === 'completed', 409, 'أكمل ملف المنشأة قبل استيراد دليل الحسابات.');

        $spreadsheet = $this->reader->read($file);
        if ($spreadsheet['issues'] !== []) {
            return ['issues' => $spreadsheet['issues']];
        }

        $accounts = AccountingAccount::query()
            ->where('company_id', $membership->company_id)
            ->orderBy('id')
            ->get();
        $existingByCode = [];
        foreach ($accounts as $account) {
            $existingByCode[$this->codeKey($account->code)] = $account;
        }

        if ($replaceExisting && AccountingJournalEntry::query()->where('company_id', $membership->company_id)->exists()) {
            abort(409, 'لا يمكن استبدال الدليل مع وجود قيود محاسبية. احتفظ بالدليل الحالي أو عالج القيود بإجراء معتمد أولًا.');
        }

        $validationExistingByCode = $replaceExisting ? [] : $existingByCode;
        [$rows, $issues] = $this->normalizeRows($spreadsheet['rows'], $validationExistingByCode);
        $issues = array_merge(
            $issues,
            $this->validateRelationships($rows, $validationExistingByCode, $membership->company_id)
        );
        if ($issues !== []) {
            return ['issues' => $issues];
        }

        $orderedRows = $this->orderByHierarchy($rows);
        if ($issues !== []) {
            return ['issues' => $issues];
        }

        $expiresAt = now()->addMinutes(self::PREVIEW_LIFETIME_MINUTES);
        $payload = [
            'version' => 1,
            'company_id' => $membership->company_id,
            'user_id' => $userId,
            'expires_at' => $expiresAt->timestamp,
            'replace_existing' => $replaceExisting,
            'account_fingerprint' => $this->accountFingerprint($accounts),
            'accounts' => $orderedRows,
        ];

        return [
            'preview_token' => Crypt::encryptString(json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)),
            'expires_at' => $expiresAt->toIso8601String(),
            'replace_existing' => $replaceExisting,
            'existing_accounts_to_remove' => $replaceExisting ? $accounts->count() : 0,
            'total_accounts' => count($orderedRows),
            'root_accounts' => count(array_filter($orderedRows, fn (array $row): bool => $row['parent_code'] === null)),
            'group_accounts' => count(array_filter($orderedRows, fn (array $row): bool => $row['is_group'])),
            'detail_accounts' => count(array_filter($orderedRows, fn (array $row): bool => ! $row['is_group'])),
            'accounts' => $orderedRows,
            'issues' => [],
        ];
    }

    public function apply(string $token, CompanyMembership $membership, int $userId, ?string $ipAddress): array
    {
        try {
            $payload = json_decode(Crypt::decryptString($token), true, 512, JSON_THROW_ON_ERROR);
        } catch (DecryptException|JsonException $exception) {
            throw ValidationException::withMessages(['preview_token' => 'المعاينة غير صالحة. ارفع الملف وعاينه مرة أخرى.']);
        }

        if (
            ! is_array($payload)
            || ($payload['version'] ?? null) !== 1
            || (string) ($payload['company_id'] ?? '') !== (string) $membership->company_id
            || (int) ($payload['user_id'] ?? 0) !== $userId
            || ! is_int($payload['expires_at'] ?? null)
            || $payload['expires_at'] < now()->timestamp
            || ! is_array($payload['accounts'] ?? null)
            || ! is_string($payload['account_fingerprint'] ?? null)
            || (isset($payload['replace_existing']) && ! is_bool($payload['replace_existing']))
        ) {
            throw ValidationException::withMessages(['preview_token' => 'انتهت صلاحية المعاينة أو لا تخص المستخدم والمنشأة الحالية. ارفع الملف وعاينه مرة أخرى.']);
        }

        $replaceExisting = $payload['replace_existing'] ?? false;

        return DB::transaction(function () use ($payload, $membership, $userId, $ipAddress, $replaceExisting): array {
            $company = Company::query()->lockForUpdate()->findOrFail($membership->company_id);
            abort_unless($company->setup_status === 'completed', 409, 'أكمل ملف المنشأة قبل استيراد دليل الحسابات.');

            $existingAccounts = AccountingAccount::query()
                ->where('company_id', $membership->company_id)
                ->orderBy('id')
                ->lockForUpdate()
                ->get();
            if (! hash_equals($payload['account_fingerprint'], $this->accountFingerprint($existingAccounts))) {
                abort(409, 'تغير دليل الحسابات بعد المعاينة. أعد رفع الملف ومعاينته قبل التطبيق.');
            }

            $backupArchive = null;
            if ($replaceExisting) {
                if (AccountingJournalEntry::query()->where('company_id', $membership->company_id)->exists()) {
                    abort(409, 'ظهرت قيود محاسبية بعد المعاينة. لم يتم تغيير الدليل؛ أعد المعاينة بعد مراجعة القيود.');
                }
                if ($existingAccounts->isNotEmpty()) {
                    $backupArchive = $this->archiveExistingChart($existingAccounts, (string) $membership->company_id);
                    DB::table('accounting_accounts')
                        ->where('company_id', $membership->company_id)
                        ->update(['parent_account_id' => null]);
                    DB::table('accounting_accounts')
                        ->where('company_id', $membership->company_id)
                        ->delete();
                }
            }

            $existingByCode = [];
            if (! $replaceExisting) {
                foreach ($existingAccounts as $account) {
                    $existingByCode[$this->codeKey($account->code)] = $account;
                }
            }

            $createdByCode = [];
            $created = [];
            foreach ($payload['accounts'] as $row) {
                $parentCode = $row['parent_code'];
                $parentKey = $parentCode === null ? null : $this->codeKey($parentCode);
                $parent = $parentKey === null
                    ? null
                    : ($createdByCode[$parentKey] ?? $existingByCode[$parentKey] ?? null);

                if ($parentKey !== null && (
                    ! $parent
                    || ! $parent->is_group
                    || ! $parent->is_active
                    || $parent->category !== $row['category']
                    || $this->hasPostedJournalLines($parent)
                )) {
                    abort(409, "لم يعد الحساب الأب [{$parentCode}] صالحًا. لم يتم حفظ أي حساب؛ أعد المعاينة.");
                }

                $account = AccountingAccount::create([
                    'company_id' => $membership->company_id,
                    'code' => $row['code'],
                    'name_ar' => $row['name_ar'],
                    'name_en' => $row['name_en'],
                    'category' => $row['category'],
                    'parent_account_id' => $parent?->getKey(),
                    'is_group' => $row['is_group'],
                    'is_active' => $row['is_active'],
                ]);
                $createdByCode[$this->codeKey($account->code)] = $account;
                $created[] = $account;
            }

            $firstAccount = $created[0];
            AuditLog::create([
                'user_id' => $userId,
                'company_id' => $membership->company_id,
                'action' => $replaceExisting ? 'accounting_chart_replaced' : 'accounting_chart_imported',
                'entity_type' => AccountingAccount::class,
                'entity_id' => $firstAccount->getKey(),
                'old_values_json' => $replaceExisting
                    ? ['accounts_removed' => $existingAccounts->count(), 'backup_archive' => $backupArchive]
                    : null,
                'new_values_json' => [
                    'accounts_created' => count($created),
                    'first_code' => $firstAccount->code,
                    'last_code' => $created[array_key_last($created)]->code,
                    'replace_existing' => $replaceExisting,
                ],
                'ip_address' => $ipAddress,
            ]);

            return [
                'accounts_created' => count($created),
                'accounts_removed' => $replaceExisting ? $existingAccounts->count() : 0,
                'backup_archive' => $backupArchive,
                'replace_existing' => $replaceExisting,
            ];
        }, 3);
    }

    private function archiveExistingChart(Collection $accounts, string $companyId): string
    {
        $archiveName = 'chart-reset-'.now()->format('Ymd-His').'-'.Str::lower(Str::random(8)).'.json';
        $counts = array_fill_keys([
            'accounting_accounts',
            'accounting_journal_entries',
            'accounting_journal_entry_lines',
            'accounting_ledger_lines',
            'accounting_journal_entry_status_history',
            'accounting_opening_balance_batches',
        ], 0);
        $counts['accounting_accounts'] = $accounts->count();
        $archive = [
            'metadata' => [
                'version' => 1,
                'created_at' => now()->toIso8601String(),
                'environment' => config('app.env'),
                'database_fingerprint' => $this->databaseFingerprint(),
                'company_id' => $companyId,
                'counts' => $counts,
            ],
            'tables' => [
                'accounting_accounts' => $accounts->map(fn (AccountingAccount $account): array => $account->getAttributes())->all(),
                'accounting_journal_entries' => [],
                'accounting_journal_entry_lines' => [],
                'accounting_ledger_lines' => [],
                'accounting_journal_entry_status_history' => [],
                'accounting_opening_balance_batches' => [],
            ],
        ];
        $relativePath = 'accounting-chart-reset/'.$archiveName;
        $contents = json_encode($archive, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if (! Storage::disk('local')->put($relativePath, $contents)) {
            throw new \RuntimeException('Could not create a private backup of the existing accounting chart.');
        }

        return $archiveName;
    }

    private function databaseFingerprint(): string
    {
        $connection = DB::connection();

        return hash('sha256', json_encode([
            'connection' => config('database.default'),
            'driver' => $connection->getDriverName(),
            'database' => $connection->getDatabaseName(),
            'host' => $connection->getConfig('host'),
            'port' => $connection->getConfig('port'),
            'unix_socket' => $connection->getConfig('unix_socket'),
            'schema' => $connection->getConfig('schema'),
            'environment' => config('app.env'),
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
    }

    private function normalizeRows(array $spreadsheetRows, array $existingByCode): array
    {
        $rows = [];
        $issues = [];
        $seenCodes = [];

        foreach ($spreadsheetRows as $spreadsheetRow) {
            $rowNumber = $spreadsheetRow['row'];
            $data = $spreadsheetRow['data'];
            $code = trim($data['code']);
            $nameAr = trim($data['name_ar']);
            $nameEn = trim($data['name_en']);
            $category = trim($data['category']);
            $parentCode = trim($data['parent_code']);
            $isGroup = $this->parseBoolean($data['is_group']);
            $isActive = $this->parseBoolean($data['is_active']);

            if (! preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,63}$/D', $code)) {
                $issues[] = $this->issue($rowNumber, 'code', 'رمز الحساب مطلوب، ويجب أن يتكون من 1 إلى 64 حرفًا/رقمًا أو . أو _ أو - ويبدأ بحرف أو رقم.');
            } else {
                $codeKey = $this->codeKey($code);
                if (isset($seenCodes[$codeKey])) {
                    $issues[] = $this->issue($rowNumber, 'code', "رمز الحساب مكرر في الصف {$seenCodes[$codeKey]}.");
                } elseif (isset($existingByCode[$codeKey])) {
                    $issues[] = $this->issue($rowNumber, 'code', 'رمز الحساب موجود مسبقًا في دليل المنشأة؛ الاستيراد لا يعدل الحسابات القائمة.');
                }
                $seenCodes[$codeKey] = $rowNumber;
            }

            if ($nameAr === '' || mb_strlen($nameAr) > 255) {
                $issues[] = $this->issue($rowNumber, 'name_ar', 'اسم الحساب بالعربية مطلوب وبحد أقصى 255 حرفًا.');
            }
            if (mb_strlen($nameEn) > 255) {
                $issues[] = $this->issue($rowNumber, 'name_en', 'الاسم الإضافي يجب ألا يتجاوز 255 حرفًا.');
            }
            if (! in_array($category, self::CATEGORIES, true)) {
                $issues[] = $this->issue($rowNumber, 'category', 'التصنيف يجب أن يكون asset أو liability أو equity أو revenue أو expense.');
            }
            if ($isGroup === null) {
                $issues[] = $this->issue($rowNumber, 'is_group', 'استخدم 1 للحساب التجميعي أو 0 للحساب التفصيلي.');
            }
            if ($isActive === null) {
                $issues[] = $this->issue($rowNumber, 'is_active', 'استخدم 1 للحساب الفعال أو 0 للحساب غير الفعال.');
            }

            $rows[] = [
                'row' => $rowNumber,
                'code' => $code,
                'name_ar' => $nameAr,
                'name_en' => $nameEn === '' ? null : $nameEn,
                'category' => $category,
                'parent_code' => $parentCode === '' ? null : $parentCode,
                'is_group' => $isGroup ?? false,
                'is_active' => $isActive ?? false,
            ];
        }

        return [$rows, $issues];
    }

    private function validateRelationships(array $rows, array $existingByCode, string $companyId): array
    {
        $issues = [];
        $importedByCode = [];
        foreach ($rows as $row) {
            $importedByCode[$this->codeKey($row['code'])] = $row;
        }

        $existingParentIds = [];
        foreach ($rows as $row) {
            if ($row['parent_code'] === null) {
                continue;
            }

            $parentKey = $this->codeKey($row['parent_code']);
            $parent = $importedByCode[$parentKey] ?? $existingByCode[$parentKey] ?? null;
            if (! $parent) {
                $issues[] = $this->issue($row['row'], 'parent_code', "الحساب الأب [{$row['parent_code']}] غير موجود في الملف أو دليل المنشأة.");

                continue;
            }
            if ($parent['code'] === $row['code'] || ! $parent['is_group']) {
                $issues[] = $this->issue($row['row'], 'parent_code', 'الحساب الأب يجب أن يكون حسابًا تجميعيًا آخر.');
            }
            if (! $parent['is_active']) {
                $issues[] = $this->issue($row['row'], 'parent_code', 'الحساب الأب يجب أن يكون فعالًا.');
            }
            if ($parent['category'] !== $row['category']) {
                $issues[] = $this->issue($row['row'], 'parent_code', 'يجب أن يكون تصنيف الحساب الأب والابن متطابقًا.');
            }
            if ($parent instanceof AccountingAccount) {
                $existingParentIds[] = $parent->getKey();
            }
        }

        if ($existingParentIds !== []) {
            $parentsWithPostedEntries = AccountingJournalEntryLine::query()
                ->where('company_id', $companyId)
                ->whereIn('account_id', array_unique($existingParentIds))
                ->whereHas('journalEntry', fn ($query) => $query->where('status', AccountingJournalEntry::STATUS_POSTED))
                ->pluck('account_id')
                ->map(fn ($id): int => (int) $id)
                ->unique()
                ->all();
            if ($parentsWithPostedEntries !== []) {
                $postedParentIds = array_fill_keys($parentsWithPostedEntries, true);
                foreach ($rows as $row) {
                    $parent = $row['parent_code'] === null
                        ? null
                        : ($existingByCode[$this->codeKey($row['parent_code'])] ?? null);
                    if ($parent instanceof AccountingAccount && isset($postedParentIds[$parent->getKey()])) {
                        $issues[] = $this->issue($row['row'], 'parent_code', 'لا يمكن إضافة فرع تحت حساب أب له قيود مرحلة.');
                    }
                }
            }
        }

        $visiting = [];
        $visited = [];
        $visit = function (string $codeKey) use (&$visit, &$visiting, &$visited, &$issues, $importedByCode): void {
            if (isset($visited[$codeKey])) {
                return;
            }
            if (isset($visiting[$codeKey])) {
                $cycleRow = $importedByCode[$codeKey];
                $issues[] = $this->issue($cycleRow['row'], 'parent_code', 'توجد علاقة دائرية بين الحسابات.');

                return;
            }

            $visiting[$codeKey] = true;
            $parentCode = $importedByCode[$codeKey]['parent_code'];
            if ($parentCode !== null) {
                $parentKey = $this->codeKey($parentCode);
                if (isset($importedByCode[$parentKey])) {
                    $visit($parentKey);
                }
            }
            unset($visiting[$codeKey]);
            $visited[$codeKey] = true;
        };
        foreach (array_keys($importedByCode) as $codeKey) {
            $visit($codeKey);
        }

        return $issues;
    }

    private function orderByHierarchy(array $rows): array
    {
        $rowsByCode = [];
        foreach ($rows as $row) {
            $rowsByCode[$this->codeKey($row['code'])] = $row;
        }
        $ordered = [];
        $visiting = [];
        $visited = [];
        $visit = function (string $codeKey) use (&$visit, &$ordered, &$visiting, &$visited, $rowsByCode): void {
            if (isset($visited[$codeKey]) || isset($visiting[$codeKey])) {
                return;
            }
            $visiting[$codeKey] = true;
            $row = $rowsByCode[$codeKey];
            if ($row['parent_code'] !== null) {
                $parentKey = $this->codeKey($row['parent_code']);
                if (isset($rowsByCode[$parentKey])) {
                    $visit($parentKey);
                }
            }
            unset($visiting[$codeKey]);
            $visited[$codeKey] = true;
            $ordered[] = $row;
        };

        foreach (array_keys($rowsByCode) as $codeKey) {
            $visit($codeKey);
        }

        return $ordered;
    }

    private function accountFingerprint(Collection $accounts): string
    {
        $values = $accounts->map(fn (AccountingAccount $account): array => [
            $account->getKey(),
            $account->code,
            $account->name_ar,
            $account->name_en,
            $account->category,
            $account->parent_account_id,
            (bool) $account->is_group,
            (bool) $account->is_active,
            $account->updated_at?->toISOString(),
        ])->all();

        return hash('sha256', json_encode($values, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
    }

    private function hasPostedJournalLines(AccountingAccount $account): bool
    {
        return AccountingJournalEntryLine::query()
            ->where('company_id', $account->company_id)
            ->where('account_id', $account->getKey())
            ->whereHas('journalEntry', fn ($query) => $query->where('status', AccountingJournalEntry::STATUS_POSTED))
            ->exists();
    }

    private function parseBoolean(string $value): ?bool
    {
        return match (mb_strtolower(trim($value), 'UTF-8')) {
            '1', 'true', 'yes', 'نعم' => true,
            '0', 'false', 'no', 'لا' => false,
            default => null,
        };
    }

    private function codeKey(string $code): string
    {
        return strtolower(trim($code));
    }

    private function issue(int $row, string $column, string $reason): array
    {
        return ['row' => $row, 'column' => $column, 'reason' => $reason];
    }
}
