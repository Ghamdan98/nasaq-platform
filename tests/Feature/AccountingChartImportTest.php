<?php

namespace Tests\Feature;

use App\Exports\Accounting\ChartOfAccountsTemplateSpreadsheet;
use App\Models\AccountingAccount;
use App\Models\AccountingFiscalYear;
use App\Models\AccountingJournalEntry;
use App\Models\AccountingPeriod;
use App\Models\CompanyMembership;
use App\Models\User;
use App\Services\Accounting\CommercialChartOfAccountsTemplate;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\Support\UsesCompanyContext;
use Tests\TestCase;

class AccountingChartImportTest extends TestCase
{
    use RefreshDatabase;
    use UsesCompanyContext;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAs(User::factory()->create(['role' => 'admin', 'status' => 'active']), 'sanctum');
    }

    public function test_excel_template_is_accepted_and_import_adds_hierarchy_only_after_confirmation(): void
    {
        $companyId = $this->testCompany()->id;
        $existingRoot = AccountingAccount::create([
            'company_id' => $companyId,
            'code' => '1000',
            'name_ar' => 'الأصول الأصلية',
            'category' => 'asset',
            'is_group' => true,
            'is_active' => true,
        ]);
        $file = $this->upload([
            ['1110', 'الصندوق', 'Cash', 'asset', '1100', 0, 1],
            ['1100', 'النقدية', 'Cash assets', 'asset', '1000', 1, 1],
        ]);

        $preview = $this->post('/api/accounting/accounts/import/preview', ['file' => $file], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonPath('total_accounts', 2)
            ->assertJsonPath('root_accounts', 0)
            ->assertJsonCount(2, 'accounts');

        $this->assertDatabaseCount('accounting_accounts', 1);
        $this->postJson('/api/accounting/accounts/import/apply', [
            'preview_token' => $preview->json('preview_token'),
        ])->assertCreated()->assertJsonPath('accounts_created', 2);

        $branch = AccountingAccount::query()->where('company_id', $companyId)->where('code', '1100')->firstOrFail();
        $leaf = AccountingAccount::query()->where('company_id', $companyId)->where('code', '1110')->firstOrFail();
        $this->assertSame($existingRoot->getKey(), $branch->parent_account_id);
        $this->assertSame($branch->getKey(), $leaf->parent_account_id);
        $this->assertSame('الأصول الأصلية', $existingRoot->fresh()->name_ar);
        $this->assertDatabaseHas('audit_logs', [
            'company_id' => $companyId,
            'action' => 'accounting_chart_imported',
        ]);
    }

    public function test_template_workbook_can_be_previewed_without_creating_accounts(): void
    {
        $template = $this->get('/api/accounting/accounts/import/template')
            ->assertOk()
            ->assertHeader('Content-Type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet')
            ->getContent();

        $file = UploadedFile::fake()->createWithContent('chart-of-accounts-template.xlsx', $template);
        $chart = app(CommercialChartOfAccountsTemplate::class)->accounts();
        $this->post('/api/accounting/accounts/import/preview', ['file' => $file], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonPath('total_accounts', count($chart))
            ->assertJsonPath('root_accounts', count(array_filter($chart, fn (array $account): bool => $account['parent_code'] === null)))
            ->assertJsonPath('accounts.3.code', '110101')
            ->assertJsonPath('accounts.3.name_ar', 'الصندوق الرئيسي');

        $this->assertDatabaseCount('accounting_accounts', 0);
    }

    public function test_replacement_is_explicit_archived_and_restorable_when_the_company_has_no_journals(): void
    {
        $companyId = $this->testCompany()->id;
        $oldAccount = AccountingAccount::create([
            'company_id' => $companyId,
            'code' => 'OLD-1',
            'name_ar' => 'الدليل السابق',
            'category' => 'asset',
            'is_group' => true,
            'is_active' => true,
        ]);
        Storage::fake('local');

        $preview = $this->post('/api/accounting/accounts/import/preview', [
            'file' => $this->upload([
                ['1000', 'الأصول', 'Assets', 'asset', '', 1, 1],
                ['1100', 'النقدية', 'Cash', 'asset', '1000', 0, 1],
            ]),
            'replace_existing' => '1',
        ], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonPath('replace_existing', true)
            ->assertJsonPath('existing_accounts_to_remove', 1);

        $this->assertDatabaseHas('accounting_accounts', ['id' => $oldAccount->id]);
        $result = $this->postJson('/api/accounting/accounts/import/apply', [
            'preview_token' => $preview->json('preview_token'),
        ])->assertCreated()
            ->assertJsonPath('replace_existing', true)
            ->assertJsonPath('accounts_created', 2)
            ->assertJsonPath('accounts_removed', 1);

        $archive = $result->json('backup_archive');
        $this->assertIsString($archive);
        $this->assertTrue(Storage::disk('local')->exists('accounting-chart-reset/'.$archive));
        $this->assertDatabaseMissing('accounting_accounts', ['id' => $oldAccount->id]);
        $branch = AccountingAccount::query()->where('company_id', $companyId)->where('code', '1000')->firstOrFail();
        $leaf = AccountingAccount::query()->where('company_id', $companyId)->where('code', '1100')->firstOrFail();
        $this->assertSame($branch->id, $leaf->parent_account_id);
        $this->assertDatabaseHas('audit_logs', [
            'company_id' => $companyId,
            'action' => 'accounting_chart_replaced',
        ]);

        $this->artisan('accounting:chart:restore', [
            'archive' => $archive,
            '--confirm' => 'RESTORE-ACCOUNTING-CHART',
            '--no-interaction' => true,
        ])->assertExitCode(0);

        $this->assertDatabaseCount('accounting_accounts', 1);
        $this->assertDatabaseHas('accounting_accounts', [
            'id' => $oldAccount->id,
            'code' => 'OLD-1',
            'parent_account_id' => null,
        ]);
    }

    public function test_replacement_is_blocked_if_journals_appear_after_preview(): void
    {
        $company = $this->testCompany();
        $user = auth()->user();
        $oldAccount = AccountingAccount::create([
            'company_id' => $company->id,
            'code' => 'OLD-1',
            'name_ar' => 'الدليل السابق',
            'category' => 'asset',
            'is_group' => false,
            'is_active' => true,
        ]);
        $preview = $this->post('/api/accounting/accounts/import/preview', [
            'file' => $this->upload([
                ['1000', 'الأصول', 'Assets', 'asset', '', 1, 1],
            ]),
            'replace_existing' => '1',
        ], ['Accept' => 'application/json'])->assertOk();
        $year = AccountingFiscalYear::create([
            'company_id' => $company->id,
            'name' => 'السنة المالية',
            'starts_on' => '2026-01-01',
            'ends_on' => '2026-12-31',
        ]);
        $period = AccountingPeriod::create([
            'company_id' => $company->id,
            'fiscal_year_id' => $year->id,
            'name' => 'يناير',
            'starts_on' => '2026-01-01',
            'ends_on' => '2026-01-31',
        ]);
        AccountingJournalEntry::create([
            'company_id' => $company->id,
            'period_id' => $period->id,
            'entry_date' => '2026-01-15',
            'description' => 'قيد بعد المعاينة',
            'status' => AccountingJournalEntry::STATUS_DRAFT,
            'created_by' => $user->id,
            'updated_by' => $user->id,
        ]);

        $this->postJson('/api/accounting/accounts/import/apply', [
            'preview_token' => $preview->json('preview_token'),
        ])->assertConflict();

        $this->assertDatabaseHas('accounting_accounts', ['id' => $oldAccount->id]);
        $this->assertDatabaseMissing('accounting_accounts', [
            'company_id' => $company->id,
            'code' => '1000',
        ]);
    }

    public function test_duplicate_codes_and_invalid_parents_block_the_entire_import_with_row_errors(): void
    {
        $companyId = $this->testCompany()->id;
        AccountingAccount::create([
            'company_id' => $companyId,
            'code' => 'A-1',
            'name_ar' => 'الأصول',
            'category' => 'asset',
            'is_group' => true,
            'is_active' => true,
        ]);

        $response = $this->post('/api/accounting/accounts/import/preview', [
            'file' => $this->upload([
                ['A-1', 'نسخة', '', 'asset', '', 1, 1],
                ['a-1', 'نسخة مكررة', '', 'asset', 'UNKNOWN', 0, 1],
            ]),
        ], ['Accept' => 'application/json'])->assertUnprocessable();

        $issues = collect($response->json('issues'));
        $this->assertTrue($issues->contains(fn (array $issue): bool => $issue['row'] === 2 && $issue['column'] === 'code'));
        $this->assertTrue($issues->contains(fn (array $issue): bool => $issue['row'] === 3 && $issue['column'] === 'code'));
        $this->assertTrue($issues->contains(fn (array $issue): bool => $issue['row'] === 3 && $issue['column'] === 'parent_code'));
        $this->assertDatabaseCount('accounting_accounts', 1);
    }

    public function test_circular_parent_references_are_rejected_with_row_information(): void
    {
        $this->testCompany();
        $response = $this->post('/api/accounting/accounts/import/preview', [
            'file' => $this->upload([
                ['A-1', 'الأصول', '', 'asset', 'A-2', 1, 1],
                ['A-2', 'الأصول الفرعية', '', 'asset', 'A-1', 1, 1],
            ]),
        ], ['Accept' => 'application/json'])->assertUnprocessable();

        $this->assertTrue(collect($response->json('issues'))->contains(
            fn (array $issue): bool => $issue['column'] === 'parent_code'
                && str_contains($issue['reason'], 'دائرية')
        ));
        $this->assertDatabaseCount('accounting_accounts', 0);
    }

    public function test_non_xlsx_upload_is_rejected_with_an_arabic_validation_message(): void
    {
        $this->testCompany();
        $this->post('/api/accounting/accounts/import/preview', [
            'file' => UploadedFile::fake()->createWithContent('accounts.csv', 'code,name_ar'),
        ], ['Accept' => 'application/json'])
            ->assertUnprocessable()
            ->assertJsonPath('errors.file.0', 'صيغة الملف غير مدعومة. ارفع ملف Excel بصيغة XLSX.');

        $this->assertDatabaseCount('accounting_accounts', 0);
    }

    public function test_preview_expires_when_existing_chart_changes_and_import_permission_is_required(): void
    {
        $companyId = $this->testCompany()->id;
        $preview = $this->post('/api/accounting/accounts/import/preview', [
            'file' => $this->upload([
                ['A-1', 'الأصول', '', 'asset', '', 1, 1],
            ]),
        ], ['Accept' => 'application/json'])->assertOk();

        AccountingAccount::create([
            'company_id' => $companyId,
            'code' => 'EXISTING',
            'name_ar' => 'حساب أضيف بعد المعاينة',
            'category' => 'asset',
            'is_group' => false,
            'is_active' => true,
        ]);
        $this->postJson('/api/accounting/accounts/import/apply', [
            'preview_token' => $preview->json('preview_token'),
        ])->assertConflict();
        $this->assertDatabaseMissing('accounting_accounts', ['company_id' => $companyId, 'code' => 'A-1']);

        $member = User::factory()->create(['role' => 'hr', 'status' => 'active']);
        CompanyMembership::create([
            'company_id' => $companyId,
            'user_id' => $member->id,
            'role' => 'member',
            'status' => 'active',
        ]);
        $token = $member->createToken('accounting-import-denied');
        $token->accessToken->forceFill(['company_id' => $companyId])->save();
        auth()->forgetGuards();

        $this->withToken($token->plainTextToken)
            ->get('/api/accounting/accounts/import/template', ['Accept' => 'application/json'])
            ->assertForbidden();
    }

    private function upload(array $accounts): UploadedFile
    {
        $spreadsheet = new Spreadsheet;
        $spreadsheet->getActiveSheet()->fromArray([
            ChartOfAccountsTemplateSpreadsheet::HEADINGS,
            ...$accounts,
        ], null, 'A1', true);

        $temporaryFile = tempnam(sys_get_temp_dir(), 'chart-import-');
        (new Xlsx($spreadsheet))->save($temporaryFile);
        $contents = file_get_contents($temporaryFile);
        unlink($temporaryFile);
        $spreadsheet->disconnectWorksheets();

        return UploadedFile::fake()->createWithContent('accounts.xlsx', $contents);
    }
}
