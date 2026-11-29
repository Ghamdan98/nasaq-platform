<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('accounting_accounts', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('company_id')->constrained('companies')->restrictOnDelete();
            $table->string('code', 64);
            $table->string('name_ar', 255);
            $table->string('name_en', 255)->nullable();
            $table->string('category', 24);
            $table->unsignedBigInteger('parent_account_id')->nullable();
            $table->boolean('is_group')->default(false);
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->unique(['company_id', 'code'], 'accounting_accounts_company_code_unique');
            $table->unique(['company_id', 'id'], 'accounting_accounts_company_id_id_unique');
            $table->index(['company_id', 'parent_account_id'], 'accounting_accounts_company_parent_index');
            $table->foreign(['company_id', 'parent_account_id'], 'accounting_accounts_parent_company_fk')
                ->references(['company_id', 'id'])
                ->on('accounting_accounts')
                ->restrictOnDelete();
        });

        Schema::create('accounting_fiscal_years', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('company_id')->constrained('companies')->restrictOnDelete();
            $table->string('name', 100);
            $table->date('starts_on');
            $table->date('ends_on');
            $table->timestamps();

            $table->unique(['company_id', 'name'], 'accounting_fiscal_years_company_name_unique');
            $table->unique(['company_id', 'id'], 'accounting_fiscal_years_company_id_id_unique');
            $table->index(['company_id', 'starts_on'], 'accounting_fiscal_years_company_start_index');
        });

        Schema::create('accounting_periods', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('company_id')->constrained('companies')->restrictOnDelete();
            $table->unsignedBigInteger('fiscal_year_id');
            $table->string('name', 100);
            $table->date('starts_on');
            $table->date('ends_on');
            $table->timestamps();

            $table->unique(['company_id', 'fiscal_year_id', 'name'], 'accounting_periods_company_year_name_unique');
            $table->index(['company_id', 'fiscal_year_id', 'starts_on'], 'accounting_periods_company_year_start_index');
            $table->foreign(['company_id', 'fiscal_year_id'], 'accounting_periods_company_year_fk')
                ->references(['company_id', 'id'])
                ->on('accounting_fiscal_years')
                ->restrictOnDelete();
        });
    }

    public function down(): void
    {
        foreach (['accounting_periods', 'accounting_fiscal_years', 'accounting_accounts'] as $table) {
            if (Schema::hasTable($table) && DB::table($table)->exists()) {
                throw new RuntimeException('Accounting setup data exists; this migration cannot be rolled back without a reviewed preservation plan.');
            }
        }

        Schema::dropIfExists('accounting_periods');
        Schema::dropIfExists('accounting_fiscal_years');
        Schema::dropIfExists('accounting_accounts');
    }
};
