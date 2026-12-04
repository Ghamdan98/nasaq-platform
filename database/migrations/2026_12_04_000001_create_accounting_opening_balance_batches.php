<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('accounting_journal_entries', function (Blueprint $table) {
            $table->string('source_type', 40)->nullable();
            $table->uuid('source_id')->nullable();
            $table->unique(['company_id', 'source_type', 'source_id'], 'accounting_journal_entries_company_source_unique');
        });

        Schema::create('accounting_opening_balance_batches', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('company_id')->constrained('companies')->restrictOnDelete();
            $table->unsignedBigInteger('fiscal_year_id');
            $table->unsignedBigInteger('financial_setup_version_id');
            $table->uuid('journal_entry_id');
            $table->date('opening_date');
            $table->char('currency_code', 3)->default('SAR');
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['company_id', 'fiscal_year_id'], 'accounting_opening_batches_company_year_unique');
            $table->unique(['company_id', 'journal_entry_id'], 'accounting_opening_batches_company_entry_unique');
            $table->foreign(['company_id', 'fiscal_year_id'], 'accounting_opening_batches_year_fk')
                ->references(['company_id', 'id'])->on('accounting_fiscal_years')->restrictOnDelete();
            $table->foreign(['company_id', 'journal_entry_id'], 'accounting_opening_batches_entry_fk')
                ->references(['company_id', 'id'])->on('accounting_journal_entries')->restrictOnDelete();
            $table->foreign('financial_setup_version_id', 'accounting_opening_batches_setup_fk')
                ->references('id')->on('company_financial_setup_versions')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        if (Schema::hasTable('accounting_opening_balance_batches') && DB::table('accounting_opening_balance_batches')->exists()) {
            throw new RuntimeException('Opening balance history exists; this migration cannot be rolled back without a reviewed preservation plan.');
        }

        Schema::dropIfExists('accounting_opening_balance_batches');
        Schema::table('accounting_journal_entries', function (Blueprint $table) {
            $table->dropUnique('accounting_journal_entries_company_source_unique');
            $table->dropColumn(['source_type', 'source_id']);
        });
    }
};
