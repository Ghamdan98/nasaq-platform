<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('accounting_periods', function (Blueprint $table) {
            $table->unique(['company_id', 'id'], 'accounting_periods_company_id_id_unique');
            $table->boolean('is_open')->default(true);
        });

        Schema::create('accounting_journal_entries', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('company_id')->constrained('companies')->restrictOnDelete();
            $table->unsignedBigInteger('period_id');
            $table->date('entry_date');
            $table->text('description');
            $table->string('reference', 120)->nullable();
            $table->string('status', 16)->default('draft');
            $table->timestamp('cancelled_at')->nullable();
            $table->foreignId('cancelled_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['company_id', 'id'], 'accounting_journal_entries_company_id_unique');
            $table->index(['company_id', 'status', 'entry_date'], 'accounting_journal_entries_company_status_date_index');
            $table->index(['company_id', 'period_id'], 'accounting_journal_entries_company_period_index');
            $table->foreign(['company_id', 'period_id'], 'accounting_journal_entries_company_period_fk')
                ->references(['company_id', 'id'])
                ->on('accounting_periods')
                ->restrictOnDelete();
        });

        Schema::create('accounting_journal_entry_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('company_id')->constrained('companies')->restrictOnDelete();
            $table->uuid('journal_entry_id');
            $table->unsignedSmallInteger('line_number');
            $table->unsignedBigInteger('account_id');
            $table->string('description', 500)->nullable();
            $table->string('side', 6);
            $table->unsignedBigInteger('amount_minor');
            $table->timestamps();

            $table->unique(
                ['company_id', 'journal_entry_id', 'line_number'],
                'accounting_journal_lines_company_entry_line_unique'
            );
            $table->index(['company_id', 'account_id'], 'accounting_journal_lines_company_account_index');
            $table->foreign(['company_id', 'journal_entry_id'], 'accounting_journal_lines_company_entry_fk')
                ->references(['company_id', 'id'])
                ->on('accounting_journal_entries')
                ->restrictOnDelete();
            $table->foreign(['company_id', 'account_id'], 'accounting_journal_lines_company_account_fk')
                ->references(['company_id', 'id'])
                ->on('accounting_accounts')
                ->restrictOnDelete();
        });
    }

    public function down(): void
    {
        if (
            (Schema::hasTable('accounting_journal_entries') && DB::table('accounting_journal_entries')->exists())
            || (Schema::hasTable('accounting_periods')
                && DB::table('accounting_periods')->where('is_open', false)->exists())
        ) {
            throw new RuntimeException('Accounting journal drafts or closed periods exist; this migration cannot be rolled back without a reviewed preservation plan.');
        }

        Schema::dropIfExists('accounting_journal_entry_lines');
        Schema::dropIfExists('accounting_journal_entries');
        Schema::table('accounting_periods', function (Blueprint $table) {
            $table->dropUnique('accounting_periods_company_id_id_unique');
            $table->dropColumn('is_open');
        });
    }
};
