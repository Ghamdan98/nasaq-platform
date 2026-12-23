<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AccountingFiscalYear;
use App\Models\AccountingJournalEntry;
use App\Models\AccountingJournalEntryLine;
use App\Models\AccountingOpeningBalanceBatch;
use App\Models\AuditLog;
use App\Models\Company;
use App\Models\CompanyFinancialSetupVersion;
use App\Models\CompanyMembership;
use App\Services\Accounting\AccountingJournalEntryValidator;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class AccountingOpeningBalanceController extends Controller
{
    public function __construct(private readonly AccountingJournalEntryValidator $journalValidator) {}

    public function index(Request $request)
    {
        $membership = $this->viewer($request);
        $this->ensureStorage();
        $batches = AccountingOpeningBalanceBatch::query()
            ->where('company_id', $membership->company_id)
            ->with(['fiscalYear:id,company_id,name,starts_on,ends_on', 'journalEntry:id,company_id,entry_number,status,description'])
            ->orderByDesc('opening_date')
            ->get()
            ->map(fn (AccountingOpeningBalanceBatch $batch) => [
                'id' => $batch->id,
                'fiscal_year' => $batch->fiscalYear?->name,
                'opening_date' => $batch->opening_date->toDateString(),
                'currency_code' => $batch->currency_code,
                'journal_entry_id' => $batch->journal_entry_id,
                'entry_number' => $batch->journalEntry?->entry_number,
                'journal_status' => $batch->journalEntry?->status,
                'description' => $batch->journalEntry?->description,
            ])->values();

        return response()->json(['batches' => $batches])->header('Cache-Control', 'no-store');
    }

    public function store(Request $request)
    {
        $membership = $this->manager($request);
        $this->ensureStorage();
        $data = $this->validatedPayload($request);

        $batch = DB::transaction(function () use ($request, $membership, $data) {
            $company = Company::query()->lockForUpdate()->findOrFail($membership->company_id);
            abort_unless($company->setup_status === 'completed', 409, 'أكمل تهيئة المنشأة قبل إدخال الأرصدة الافتتاحية.');

            $setup = CompanyFinancialSetupVersion::query()
                ->where('company_id', $company->getKey())
                ->where('status', 'approved')
                ->orderByDesc('version')
                ->lockForUpdate()
                ->first();
            abort_unless(
                $setup,
                409,
                'لا يوجد إعداد مالي معتمد لهذه المنشأة. احفظ الإعداد المالي وراجعه ثم اعتمده، واختر أسلوب ميزان مراجعة افتتاحي قبل إنشاء الدفعة.'
            );
            abort_unless($setup->opening_balance_approach === 'trial_balance', 409, 'اختر أسلوب ميزان المراجعة الافتتاحي في الإعداد المالي.');
            abort_unless($setup->base_currency === 'SAR', 409, 'يدعم الإصدار الأول الأرصدة الافتتاحية بالريال السعودي فقط.');

            $year = AccountingFiscalYear::query()
                ->where('company_id', $company->getKey())
                ->lockForUpdate()
                ->findOrFail($data['fiscal_year_id']);
            abort_unless($year->starts_on->toDateString() === $setup->fiscal_year_start?->toDateString(), 409, 'يجب أن تبدأ السنة المالية من التاريخ المعتمد في الإعداد المالي.');
            abort_if(
                AccountingOpeningBalanceBatch::query()->where('company_id', $company->getKey())->where('fiscal_year_id', $year->getKey())->exists(),
                409,
                'توجد دفعة أرصدة افتتاحية لهذه السنة المالية بالفعل.'
            );

            $period = $year->periods()
                ->where('starts_on', '<=', $year->starts_on->toDateString())
                ->where('ends_on', '>=', $year->starts_on->toDateString())
                ->where('is_open', true)
                ->lockForUpdate()
                ->first();
            abort_unless($period, 409, 'لا توجد فترة مفتوحة في تاريخ بداية السنة المالية.');
            $this->journalValidator->assertAvailableAccounts($company->getKey(), $data['lines']);

            $batchId = (string) Str::uuid();
            $entry = AccountingJournalEntry::create([
                'company_id' => $company->getKey(),
                'period_id' => $period->getKey(),
                'entry_date' => $year->starts_on->toDateString(),
                'description' => 'الأرصدة الافتتاحية — '.$year->name,
                'reference' => 'OPENING-'.$year->starts_on->format('Y'),
                'status' => AccountingJournalEntry::STATUS_DRAFT,
                'source_type' => 'opening_balance',
                'source_id' => $batchId,
                'created_by' => $request->user()->getKey(),
                'updated_by' => $request->user()->getKey(),
            ]);

            foreach ($data['lines'] as $index => $line) {
                AccountingJournalEntryLine::create([
                    ...$line,
                    'company_id' => $company->getKey(),
                    'journal_entry_id' => $entry->getKey(),
                    'line_number' => $index + 1,
                ]);
            }

            $entry->statusHistory()->create([
                'company_id' => $company->getKey(),
                'from_status' => null,
                'to_status' => AccountingJournalEntry::STATUS_DRAFT,
                'changed_by' => $request->user()->getKey(),
            ]);

            $batch = AccountingOpeningBalanceBatch::create([
                'id' => $batchId,
                'company_id' => $company->getKey(),
                'fiscal_year_id' => $year->getKey(),
                'financial_setup_version_id' => $setup->getKey(),
                'journal_entry_id' => $entry->getKey(),
                'opening_date' => $year->starts_on->toDateString(),
                'currency_code' => 'SAR',
                'created_by' => $request->user()->getKey(),
            ]);

            AuditLog::create([
                'user_id' => $request->user()->getKey(),
                'company_id' => $company->getKey(),
                'action' => 'accounting_opening_balance_draft_created',
                'entity_type' => AccountingOpeningBalanceBatch::class,
                'entity_uuid' => $batch->getKey(),
                'new_values_json' => [
                    'batch_id' => $batch->getKey(),
                    'fiscal_year_id' => $year->getKey(),
                    'journal_entry_id' => $entry->getKey(),
                    'currency_code' => 'SAR',
                    'line_count' => count($data['lines']),
                ],
                'ip_address' => $request->ip(),
            ]);

            return $batch->load('journalEntry');
        }, 3);

        return response()->json([
            'batch' => [
                'id' => $batch->getKey(),
                'journal_entry_id' => $batch->journal_entry_id,
                'opening_date' => $batch->opening_date->toDateString(),
                'currency_code' => $batch->currency_code,
                'journal_status' => $batch->journalEntry->status,
            ],
        ], 201);
    }

    private function validatedPayload(Request $request): array
    {
        $data = Validator::make($request->all(), [
            'fiscal_year_id' => ['required', 'integer', 'min:1'],
            'lines' => ['required', 'array', 'min:2', 'max:500'],
            'lines.*' => ['required', 'array:account_id,debit_amount,credit_amount'],
            'lines.*.account_id' => ['required', 'integer', 'min:1', 'distinct'],
            'lines.*.debit_amount' => ['nullable', 'string', 'max:13', 'regex:/\A[0-9]{1,10}(?:\.[0-9]{1,2})?\z/'],
            'lines.*.credit_amount' => ['nullable', 'string', 'max:13', 'regex:/\A[0-9]{1,10}(?:\.[0-9]{1,2})?\z/'],
        ])->validate();

        if (! array_is_list($data['lines'])) {
            throw ValidationException::withMessages(['lines' => 'يجب إرسال بنود الأرصدة كمصفوفة مرتبة.']);
        }

        $lines = [];
        $debit = 0;
        $credit = 0;
        foreach ($data['lines'] as $index => $line) {
            $hasDebit = filled($line['debit_amount'] ?? null);
            $hasCredit = filled($line['credit_amount'] ?? null);
            if ($hasDebit === $hasCredit) {
                throw ValidationException::withMessages(["lines.$index" => 'أدخل مبلغًا في جهة واحدة فقط: مدين أو دائن.']);
            }
            $amount = $line[$hasDebit ? 'debit_amount' : 'credit_amount'];
            preg_match('/\A([0-9]{1,10})(?:\.([0-9]{1,2}))?\z/', $amount, $parts);
            $minor = ((int) $parts[1] * 100) + (int) str_pad($parts[2] ?? '', 2, '0');
            if ($minor < 1) {
                throw ValidationException::withMessages(["lines.$index" => 'يجب أن يكون مبلغ الرصيد أكبر من صفر.']);
            }
            $hasDebit ? $debit += $minor : $credit += $minor;
            $lines[] = [
                'account_id' => (int) $line['account_id'],
                'description' => 'رصيد افتتاحي',
                'side' => $hasDebit ? 'debit' : 'credit',
                'amount_minor' => $minor,
            ];
        }

        if ($debit !== $credit) {
            throw ValidationException::withMessages(['lines' => 'يجب أن يتساوى إجمالي المدين والدائن قبل إنشاء قيد الافتتاح.']);
        }

        return ['fiscal_year_id' => (int) $data['fiscal_year_id'], 'lines' => $lines];
    }

    private function viewer(Request $request): CompanyMembership
    {
        $membership = $request->attributes->get('company_membership');
        abort_unless($membership instanceof CompanyMembership
            && ($membership->hasPermission('view_accounting_journals') || $membership->hasPermission('manage_accounting_journals')), 403);

        return $membership;
    }

    private function manager(Request $request): CompanyMembership
    {
        $membership = $request->attributes->get('company_membership');
        abort_unless($membership instanceof CompanyMembership && $membership->hasPermission('manage_accounting_journals'), 403);

        return $membership;
    }

    private function ensureStorage(): void
    {
        abort_if(! Schema::hasTable('accounting_opening_balance_batches')
            || ! Schema::hasColumn('accounting_journal_entries', 'source_type'), 503,
            'ميزة الأرصدة الافتتاحية غير مهيأة؛ طبّق ترحيل قاعدة البيانات أولًا.');
    }
}
