<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AccountingJournalEntry;
use App\Models\AccountingJournalEntryLine;
use App\Models\AccountingLedgerLine;
use App\Models\AuditLog;
use App\Models\Company;
use App\Models\CompanyMembership;
use App\Services\Accounting\AccountingJournalEntryValidator;
use App\Services\Accounting\AccountingJournalWorkflowService;
use App\Services\SystemSettingsService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Mpdf\Mpdf;
use Mpdf\Output\Destination;

class AccountingJournalEntryController extends Controller
{
    public function __construct(
        private readonly AccountingJournalEntryValidator $validator,
        private readonly AccountingJournalWorkflowService $workflow
    ) {}

    public function index(Request $request)
    {
        $membership = $this->viewer($request);
        $entries = AccountingJournalEntry::query()
            ->where('company_id', $membership->company_id)
            ->with('period:id,company_id,name')
            ->withCount('lines')
            ->withSum(['lines as debit_minor_total' => fn ($query) => $query->where('side', 'debit')], 'amount_minor')
            ->withSum(['lines as credit_minor_total' => fn ($query) => $query->where('side', 'credit')], 'amount_minor')
            ->orderByDesc('updated_at')
            ->orderByDesc('id')
            ->paginate(25);
        $entries->getCollection()->transform(fn (AccountingJournalEntry $entry) => $this->summary($entry));

        return response()->json(['entries' => $entries])->header('Cache-Control', 'no-store');
    }

    public function show(Request $request, string $entryId)
    {
        $membership = $this->viewer($request);
        $entry = AccountingJournalEntry::query()
            ->where('company_id', $membership->company_id)
            ->with([
                'period:id,company_id,name,starts_on,ends_on,is_open',
                'lines.account:id,company_id,code,name_ar',
                'statusHistory.changedBy:id,name',
                'reversalOf:id,company_id,entry_number,description,status',
                'postedReversal:id,company_id,posted_reversal_of_id,entry_number,description,status',
                'reversalAttempts:id,company_id,reversal_of_id,entry_number,description,status,reversal_reason,created_at',
                'createdBy:id,name',
                'postedBy:id,name',
            ])
            ->findOrFail($entryId);

        return response()->json(['entry' => $this->details($entry)])->header('Cache-Control', 'no-store');
    }

    public function exportPdf(Request $request, string $entryId)
    {
        $membership = $this->viewer($request);
        $entry = AccountingJournalEntry::query()
            ->where('company_id', $membership->company_id)
            ->with([
                'period:id,company_id,name,starts_on,ends_on,is_open',
                'lines.account:id,company_id,code,name_ar',
                'statusHistory.changedBy:id,name',
                'reversalOf:id,company_id,entry_number,description,status',
                'postedReversal:id,company_id,posted_reversal_of_id,entry_number,description,status',
                'reversalAttempts:id,company_id,reversal_of_id,entry_number,description,status,reversal_reason,created_at',
                'createdBy:id,name',
                'postedBy:id,name',
            ])
            ->findOrFail($entryId);

        $entryData = $this->details($entry);
        $statusLabels = [
            'draft' => 'مسودة',
            'returned' => 'معاد للتعديل',
            'pending_review' => 'مرسل للمراجعة',
            'rejected' => 'مرفوض',
            'approved' => 'معتمد',
            'posted' => 'مرحّل',
            'cancelled' => 'ملغاة',
        ];
        $entryData['status_label'] = $statusLabels[$entryData['status']] ?? $entryData['status'];
        $header = $this->journalHeader($membership->company_id);
        $html = view('exports.accounting-journal-pdf', compact('entryData', 'header'))->with('entry', $entryData)->render();

        $settings = app(SystemSettingsService::class);
        $mpdf = new Mpdf([
            'mode' => 'utf-8',
            'format' => $settings->get('reports.paper'),
            'orientation' => 'portrait',
            'default_font' => 'dejavusans',
            'autoScriptToLang' => true,
            'autoLangToFont' => true,
            'useOTL' => 0xFF,
            'useKashida' => 75,
            'tempDir' => storage_path('framework/cache/mpdf'),
        ]);
        $mpdf->SetDirectionality('rtl');
        $mpdf->SetTitle('القيد اليومي '.($entryData['entry_number'] ?? $entryData['id']));
        $mpdf->WriteHTML($html);
        $contents = $mpdf->Output('', Destination::STRING_RETURN);
        $filename = 'journal-entry-'.($entryData['entry_number'] ?: $entryData['id']).'.pdf';

        return response($contents, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="'.$filename.'"',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function store(Request $request)
    {
        $membership = $this->manager($request);
        $data = $this->validatedPayload($request);

        $entry = DB::transaction(function () use ($request, $membership, $data) {
            $company = Company::query()->lockForUpdate()->findOrFail($membership->company_id);
            $this->ensureCompanySetupComplete($company);
            $this->validator->openPeriod($membership->company_id, $data['period_id'], $data['entry_date']);
            $this->validator->assertAvailableAccounts($membership->company_id, $data['lines']);

            $entry = AccountingJournalEntry::create([
                'company_id' => $membership->company_id,
                'period_id' => $data['period_id'],
                'entry_date' => $data['entry_date'],
                'description' => $data['description'],
                'reference' => $data['reference'],
                'status' => AccountingJournalEntry::STATUS_DRAFT,
                'created_by' => $request->user()->getKey(),
                'updated_by' => $request->user()->getKey(),
            ]);
            $this->replaceLines($entry, $membership->company_id, $data['lines']);
            $entry->statusHistory()->create([
                'company_id' => $membership->company_id,
                'from_status' => null,
                'to_status' => AccountingJournalEntry::STATUS_DRAFT,
                'changed_by' => $request->user()->getKey(),
            ]);
            $entry = $this->loadEntry($entry);

            $this->audit($request, $membership, 'accounting_journal_draft_created', $entry, null, $this->details($entry));

            return $entry;
        });

        return response()->json(['entry' => $this->details($entry)], 201);
    }

    public function update(Request $request, string $entryId)
    {
        $membership = $this->manager($request);
        $data = $this->validatedPayload($request);

        $entry = DB::transaction(function () use ($request, $membership, $entryId, $data) {
            $company = Company::query()->lockForUpdate()->findOrFail($membership->company_id);
            $this->ensureCompanySetupComplete($company);
            $entry = AccountingJournalEntry::query()
                ->where('company_id', $membership->company_id)
                ->lockForUpdate()
                ->findOrFail($entryId);
            abort_unless(
                in_array($entry->status, [AccountingJournalEntry::STATUS_DRAFT, AccountingJournalEntry::STATUS_RETURNED], true),
                409,
                'لا يمكن تعديل القيد في حالته الحالية.'
            );
            abort_if(
                $entry->status === AccountingJournalEntry::STATUS_RETURNED
                    && (int) $entry->created_by !== (int) $request->user()->getKey(),
                403,
                'يمكن لمنشئ القيد فقط تعديل القيد المعاد إليه.'
            );

            $this->validator->openPeriod($membership->company_id, $data['period_id'], $data['entry_date']);
            $this->validator->assertAvailableAccounts($membership->company_id, $data['lines']);
            if ($entry->reversal_of_id && $this->normalizedExistingLines($entry) !== $data['lines']) {
                throw ValidationException::withMessages([
                    'lines' => 'بنود القيد العكسي ثابتة ويجب أن تبقى مطابقة لبنود القيد الأصلي.',
                ]);
            }
            $oldValues = $this->details($this->loadEntry($entry));

            $entry->fill([
                'period_id' => $data['period_id'],
                'entry_date' => $data['entry_date'],
                'description' => $data['description'],
                'reference' => $data['reference'],
                'updated_by' => $request->user()->getKey(),
            ])->save();
            $entry->lines()->delete();
            $this->replaceLines($entry, $membership->company_id, $data['lines']);
            $entry = $this->loadEntry($entry);

            $this->audit(
                $request,
                $membership,
                'accounting_journal_draft_updated',
                $entry,
                $oldValues,
                $this->details($entry)
            );

            return $entry;
        });

        return response()->json(['entry' => $this->details($entry)]);
    }

    public function cancel(Request $request, string $entryId)
    {
        $membership = $this->manager($request);

        $entry = DB::transaction(function () use ($request, $membership, $entryId) {
            $company = Company::query()->lockForUpdate()->findOrFail($membership->company_id);
            $this->ensureCompanySetupComplete($company);
            $entry = AccountingJournalEntry::query()
                ->where('company_id', $membership->company_id)
                ->lockForUpdate()
                ->findOrFail($entryId);
            abort_unless(
                in_array($entry->status, [AccountingJournalEntry::STATUS_DRAFT, AccountingJournalEntry::STATUS_RETURNED], true),
                409,
                'لا يمكن إلغاء القيد في حالته الحالية.'
            );

            $oldValues = $this->details($this->loadEntry($entry));
            $fromStatus = $entry->status;
            $entry->fill([
                'status' => AccountingJournalEntry::STATUS_CANCELLED,
                'cancelled_at' => now(),
                'cancelled_by' => $request->user()->getKey(),
                'updated_by' => $request->user()->getKey(),
            ])->save();
            $entry->statusHistory()->create([
                'company_id' => $membership->company_id,
                'from_status' => $fromStatus,
                'to_status' => AccountingJournalEntry::STATUS_CANCELLED,
                'changed_by' => $request->user()->getKey(),
            ]);
            $entry = $this->loadEntry($entry);

            $this->audit(
                $request,
                $membership,
                'accounting_journal_draft_cancelled',
                $entry,
                $oldValues,
                $this->details($entry)
            );

            return $entry;
        });

        return response()->json(['entry' => $this->details($entry)]);
    }

    public function destroy(Request $request, string $entryId)
    {
        $membership = $this->manager($request);

        DB::transaction(function () use ($request, $membership, $entryId): void {
            $company = Company::query()->lockForUpdate()->findOrFail($membership->company_id);
            $this->ensureCompanySetupComplete($company);
            $entry = AccountingJournalEntry::query()
                ->where('company_id', $membership->company_id)
                ->lockForUpdate()
                ->first();
            if (! $entry) {
                return;
            }
            abort_unless(
                $entry->status === AccountingJournalEntry::STATUS_DRAFT,
                409,
                'يمكن حذف المسودة فقط؛ القيود التي دخلت سير المراجعة لا تُحذف.'
            );
            abort_if(
                DB::table('accounting_opening_balance_batches')
                    ->where('company_id', $membership->company_id)
                    ->where('journal_entry_id', $entry->id)
                    ->exists(),
                409,
                'لا يمكن حذف قيد مرتبط بدفعة أرصدة افتتاحية.'
            );
            abort_if(
                AccountingLedgerLine::query()->where('journal_entry_id', $entry->id)->exists()
                    || AccountingJournalEntry::query()->where('reversal_of_id', $entry->id)->exists()
                    || AccountingJournalEntry::query()->where('posted_reversal_of_id', $entry->id)->exists(),
                409,
                'لا يمكن حذف قيد مرتبط بدفتر الأستاذ أو بقيود أخرى.'
            );

            $oldValues = $this->details($this->loadEntry($entry));
            $this->audit($request, $membership, 'accounting_journal_draft_deleted', $entry, $oldValues, []);
            $entry->statusHistory()->delete();
            $entry->lines()->delete();
            $entry->delete();
        });

        return response()->json(['deleted' => true]);
    }

    public function submit(Request $request, string $entryId)
    {
        $membership = $this->authorizedMembership($request, 'submit_accounting_journals');
        $entry = $this->workflow->submit(
            $membership->company_id,
            $entryId,
            $request->user(),
            $request->ip()
        );

        return response()->json(['entry' => $this->details($entry)]);
    }

    public function returnForEdits(Request $request, string $entryId)
    {
        $membership = $this->authorizedMembership($request, 'review_accounting_journals');
        $data = $request->validate(['reason' => 'required|string|min:10|max:2000']);
        $data['reason'] = trim($data['reason']);
        if (mb_strlen($data['reason']) < 10) {
            throw ValidationException::withMessages(['reason' => 'سبب الإعادة مطلوب ويجب ألا يقل عن 10 أحرف.']);
        }

        $entry = $this->workflow->returnForEdits(
            $membership->company_id,
            $entryId,
            $request->user(),
            $data['reason'],
            $request->ip()
        );

        return response()->json(['entry' => $this->details($entry)]);
    }

    public function reject(Request $request, string $entryId)
    {
        $membership = $this->authorizedMembership($request, 'review_accounting_journals');
        $data = $request->validate(['reason' => 'required|string|min:10|max:2000']);
        $data['reason'] = trim($data['reason']);
        if (mb_strlen($data['reason']) < 10) {
            throw ValidationException::withMessages(['reason' => 'سبب الرفض مطلوب ويجب ألا يقل عن 10 أحرف.']);
        }

        $entry = $this->workflow->reject(
            $membership->company_id,
            $entryId,
            $request->user(),
            $data['reason'],
            $request->ip()
        );

        return response()->json(['entry' => $this->details($entry)]);
    }

    public function approve(Request $request, string $entryId)
    {
        $membership = $this->authorizedMembership($request, 'review_accounting_journals');
        $entry = $this->workflow->approve(
            $membership->company_id,
            $entryId,
            $request->user(),
            $request->ip()
        );

        return response()->json(['entry' => $this->details($entry)]);
    }

    public function post(Request $request, string $entryId)
    {
        $membership = $this->authorizedMembership($request, 'post_accounting_journals');
        $data = $request->validate(['idempotency_key' => 'required|string|max:150']);
        $entry = $this->workflow->post(
            $membership->company_id,
            $entryId,
            $request->user(),
            $data['idempotency_key'],
            $request->ip()
        );

        return response()->json(['entry' => $this->details($entry)]);
    }

    public function reverse(Request $request, string $entryId)
    {
        $membership = $this->authorizedMembership($request, 'reverse_accounting_journals');
        $data = $request->validate([
            'period_id' => 'required|integer|min:1',
            'entry_date' => 'required|date_format:Y-m-d',
            'reason' => 'required|string|min:10|max:2000',
            'idempotency_key' => 'required|string|max:150',
        ]);
        $data['reason'] = trim($data['reason']);
        if (mb_strlen($data['reason']) < 10) {
            throw ValidationException::withMessages(['reason' => 'سبب العكس مطلوب ويجب ألا يقل عن 10 أحرف.']);
        }
        abort_unless($membership->hasPermission('submit_accounting_journals'), 403);

        $result = $this->workflow->requestReversal(
            $membership->company_id,
            $entryId,
            $request->user(),
            $data,
            $request->ip()
        );

        return response()->json([
            'entry' => $this->details($result['entry']),
            'created' => $result['created'],
        ], $result['created'] ? 201 : 200);
    }

    private function validatedPayload(Request $request): array
    {
        $input = $request->all();
        if (is_string($input['description'] ?? null)) {
            $input['description'] = trim($input['description']);
        }
        if (is_string($input['reference'] ?? null)) {
            $input['reference'] = trim($input['reference']);
        }
        if (isset($input['lines']) && is_array($input['lines'])) {
            foreach ($input['lines'] as &$line) {
                if (! is_array($line)) {
                    continue;
                }
                if (is_string($line['description'] ?? null)) {
                    $line['description'] = trim($line['description']);
                    if ($line['description'] === '') {
                        $line['description'] = null;
                    }
                }
                foreach (['debit_amount', 'credit_amount'] as $field) {
                    if (($line[$field] ?? null) === '') {
                        $line[$field] = null;
                    }
                }
            }
            unset($line);
        }

        $data = Validator::make($input, [
            'period_id' => ['required', 'integer', 'min:1'],
            'entry_date' => ['required', 'date_format:Y-m-d'],
            'description' => ['required', 'string', 'max:2000'],
            'reference' => ['nullable', 'string', 'max:120'],
            'lines' => ['required', 'array', 'min:2', 'max:500'],
            'lines.*' => ['required', 'array:account_id,description,debit_amount,credit_amount'],
            'lines.*.account_id' => ['required', 'integer', 'min:1'],
            'lines.*.description' => ['nullable', 'string', 'max:500'],
            'lines.*.debit_amount' => ['nullable', 'string', 'max:13', 'regex:/\\A[0-9]{1,10}(?:\\.[0-9]{1,2})?\\z/'],
            'lines.*.credit_amount' => ['nullable', 'string', 'max:13', 'regex:/\\A[0-9]{1,10}(?:\\.[0-9]{1,2})?\\z/'],
        ], [
            'lines.min' => 'يجب أن يحتوي القيد على بندين على الأقل.',
            'lines.*.debit_amount.regex' => 'أدخل مبلغًا موجبًا حتى منزلتين عشريتين دون فواصل أو صيغة أسية.',
            'lines.*.credit_amount.regex' => 'أدخل مبلغًا موجبًا حتى منزلتين عشريتين دون فواصل أو صيغة أسية.',
        ])->validate();
        if (! array_is_list($data['lines'])) {
            throw ValidationException::withMessages(['lines' => 'يجب إرسال بنود القيد كمصفوفة مرتبة.']);
        }

        return [
            'period_id' => (int) $data['period_id'],
            'entry_date' => $data['entry_date'],
            'description' => $data['description'],
            'reference' => $data['reference'] ?? null,
            'lines' => $this->normalizeLines($data['lines']),
        ];
    }

    private function normalizeLines(array $lines): array
    {
        $normalized = [];
        $errors = [];
        foreach ($lines as $index => $line) {
            $hasDebit = ($line['debit_amount'] ?? null) !== null;
            $hasCredit = ($line['credit_amount'] ?? null) !== null;
            if ($hasDebit === $hasCredit) {
                $errors["lines.$index.debit_amount"] = 'أدخل مبلغًا في جهة واحدة فقط: مدين أو دائن.';

                continue;
            }

            $side = $hasDebit ? 'debit' : 'credit';
            $amount = $line[$hasDebit ? 'debit_amount' : 'credit_amount'];
            $minor = $this->minorUnits($amount);
            if ($minor < 1) {
                $errors["lines.$index.".($hasDebit ? 'debit_amount' : 'credit_amount')] = 'يجب أن يكون مبلغ البند أكبر من صفر.';

                continue;
            }

            $normalized[] = [
                'account_id' => (int) $line['account_id'],
                'description' => $line['description'] ?? null,
                'side' => $side,
                'amount_minor' => $minor,
            ];
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return $normalized;
    }

    private function minorUnits(string $amount): int
    {
        preg_match('/\\A([0-9]{1,10})(?:\\.([0-9]{1,2}))?\\z/', $amount, $parts);

        return ((int) $parts[1] * 100) + (int) str_pad($parts[2] ?? '', 2, '0');
    }

    private function replaceLines(AccountingJournalEntry $entry, string $companyId, array $lines): void
    {
        foreach ($lines as $index => $line) {
            AccountingJournalEntryLine::create([
                ...$line,
                'company_id' => $companyId,
                'journal_entry_id' => $entry->getKey(),
                'line_number' => $index + 1,
            ]);
        }
    }

    private function loadEntry(AccountingJournalEntry $entry): AccountingJournalEntry
    {
        return $entry->load([
            'period:id,company_id,name,starts_on,ends_on,is_open',
            'lines.account:id,company_id,code,name_ar',
            'statusHistory.changedBy:id,name',
            'reversalOf:id,company_id,entry_number,description,status',
            'postedReversal:id,company_id,posted_reversal_of_id,entry_number,description,status',
            'reversalAttempts:id,company_id,reversal_of_id,entry_number,description,status,reversal_reason,created_at',
            'createdBy:id,name',
            'postedBy:id,name',
        ]);
    }

    private function details(AccountingJournalEntry $entry): array
    {
        $debitMinor = (int) $entry->lines->where('side', 'debit')->sum('amount_minor');
        $creditMinor = (int) $entry->lines->where('side', 'credit')->sum('amount_minor');
        $differenceMinor = abs($debitMinor - $creditMinor);

        return [
            'id' => $entry->getKey(),
            'header' => $this->journalHeader($entry->company_id),
            'period_id' => $entry->period_id,
            'period' => [
                'id' => $entry->period->getKey(),
                'name' => $entry->period->name,
                'is_open' => $entry->period->is_open,
                'starts_on' => $entry->period->starts_on?->toDateString(),
                'ends_on' => $entry->period->ends_on?->toDateString(),
            ],
            'entry_date' => $entry->entry_date->toDateString(),
            'description' => $entry->description,
            'reference' => $entry->reference,
            'status' => $entry->status,
            'entry_number' => $entry->entry_number,
            'created_by_name' => $entry->createdBy?->name,
            'posted_by_name' => $entry->postedBy?->name,
            'posted_at' => $entry->posted_at?->toISOString(),
            'reversal_reason' => $entry->reversal_reason,
            'reversal_of' => $entry->reversalOf ? [
                'id' => $entry->reversalOf->getKey(),
                'entry_number' => $entry->reversalOf->entry_number,
                'description' => $entry->reversalOf->description,
                'status' => $entry->reversalOf->status,
            ] : null,
            'posted_reversal' => $entry->postedReversal ? [
                'id' => $entry->postedReversal->getKey(),
                'entry_number' => $entry->postedReversal->entry_number,
                'description' => $entry->postedReversal->description,
                'status' => $entry->postedReversal->status,
            ] : null,
            'reversal_attempts' => $entry->reversalAttempts->map(fn (AccountingJournalEntry $reversal) => [
                'id' => $reversal->getKey(),
                'status' => $reversal->status,
                'entry_number' => $reversal->entry_number,
                'description' => $reversal->description,
                'reason' => $reversal->reversal_reason,
            ])->values()->all(),
            'status_history' => $entry->statusHistory->map(fn ($history) => [
                'from_status' => $history->from_status,
                'to_status' => $history->to_status,
                'reason' => $history->reason,
                'changed_by' => $history->changedBy?->name,
                'created_at' => $history->created_at?->toISOString(),
            ])->values()->all(),
            'cancelled_at' => $entry->cancelled_at?->toISOString(),
            'lines' => $entry->lines->map(fn (AccountingJournalEntryLine $line) => [
                'id' => $line->getKey(),
                'line_number' => $line->line_number,
                'account_id' => $line->account_id,
                'account_code' => $line->account->code,
                'account_name' => $line->account->name_ar,
                'description' => $line->description,
                'debit_amount' => $line->side === 'debit' ? $this->formatMinor($line->amount_minor) : null,
                'credit_amount' => $line->side === 'credit' ? $this->formatMinor($line->amount_minor) : null,
            ])->values()->all(),
            'totals' => [
                'debit' => $this->formatMinor($debitMinor),
                'credit' => $this->formatMinor($creditMinor),
                'difference' => $this->formatMinor($differenceMinor),
                'difference_side' => $debitMinor > $creditMinor
                    ? 'debit'
                    : ($creditMinor > $debitMinor ? 'credit' : null),
            ],
        ];
    }

    private function summary(AccountingJournalEntry $entry): array
    {
        $debitMinor = (int) ($entry->debit_minor_total ?? 0);
        $creditMinor = (int) ($entry->credit_minor_total ?? 0);

        return [
            'id' => $entry->getKey(),
            'period_id' => $entry->period_id,
            'period_name' => $entry->period->name,
            'entry_date' => $entry->entry_date->toDateString(),
            'description' => $entry->description,
            'reference' => $entry->reference,
            'status' => $entry->status,
            'entry_number' => $entry->entry_number,
            'reversal_of_id' => $entry->reversal_of_id,
            'line_count' => $entry->lines_count,
            'totals' => [
                'debit' => $this->formatMinor($debitMinor),
                'credit' => $this->formatMinor($creditMinor),
                'difference' => $this->formatMinor(abs($debitMinor - $creditMinor)),
                'difference_side' => $debitMinor > $creditMinor
                    ? 'debit'
                    : ($creditMinor > $debitMinor ? 'credit' : null),
            ],
        ];
    }

    private function journalHeader(string $companyId): array
    {
        $company = Company::query()->find($companyId);
        $branding = app(SystemSettingsService::class)->reportBranding();
        $logoId = $branding['settings']['branding.print_logo'] ?? ($branding['settings']['branding.logo'] ?? null);

        return [
            'company' => $company ? [
                'legal_name' => $company->legal_name ?: null,
                'trade_name' => $company->trade_name ?: null,
                'commercial_registration_number' => $company->commercial_registration_number ?: null,
                'phone' => $company->phone ?: null,
                'contact_email' => $company->contact_email ?: null,
                'address' => $company->address ?: null,
            ] : [],
            'logo_path' => $branding['logo_path'] ?? null,
            'logo_url' => ! empty($branding['logo_path']) && $logoId ? '/api/system/branding/'.$logoId : null,
            'footer' => $branding['settings']['reports.footer'] ?? '',
        ];
    }

    private function formatMinor(int $minor): string
    {
        return intdiv($minor, 100).'.'.str_pad((string) ($minor % 100), 2, '0', STR_PAD_LEFT);
    }

    private function viewer(Request $request): CompanyMembership
    {
        $membership = $request->attributes->get('company_membership');
        abort_unless(
            $membership instanceof CompanyMembership
                && ($membership->hasPermission('view_accounting_journals')
                    || $membership->hasPermission('manage_accounting_journals')),
            403
        );

        return $membership;
    }

    private function manager(Request $request): CompanyMembership
    {
        $membership = $request->attributes->get('company_membership');
        abort_unless(
            $membership instanceof CompanyMembership
                && $membership->hasPermission('manage_accounting_journals'),
            403
        );

        return $membership;
    }

    private function authorizedMembership(Request $request, string $permission): CompanyMembership
    {
        $membership = $request->attributes->get('company_membership');
        abort_unless($membership instanceof CompanyMembership && $membership->hasPermission($permission), 403);

        return $membership;
    }

    private function normalizedExistingLines(AccountingJournalEntry $entry): array
    {
        return $entry->lines()->orderBy('line_number')->get()->map(fn (AccountingJournalEntryLine $line) => [
            'account_id' => (int) $line->account_id,
            'description' => $line->description,
            'side' => $line->side,
            'amount_minor' => (int) $line->amount_minor,
        ])->all();
    }

    private function ensureCompanySetupComplete(Company $company): void
    {
        abort_unless($company->setup_status === 'completed', 409, 'أكمل ملف المنشأة قبل إنشاء قيود يومية.');
    }

    private function audit(
        Request $request,
        CompanyMembership $membership,
        string $action,
        AccountingJournalEntry $entry,
        ?array $oldValues,
        array $newValues
    ): void {
        AuditLog::create([
            'user_id' => $request->user()->getKey(),
            'company_id' => $membership->company_id,
            'action' => $action,
            'entity_type' => $entry::class,
            'entity_uuid' => $entry->getKey(),
            'old_values_json' => $oldValues,
            'new_values_json' => $newValues,
            'ip_address' => $request->ip(),
        ]);
    }
}
