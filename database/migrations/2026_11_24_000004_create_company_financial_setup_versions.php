<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('company_financial_setup_versions', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('company_id')->constrained('companies')->cascadeOnDelete();
            $table->unsignedInteger('version');
            $table->unsignedInteger('revision')->default(0);
            $table->string('status', 20)->default('draft');

            $table->string('reporting_framework', 32)->default('unknown');
            $table->string('reporting_framework_details', 500)->nullable();
            $table->string('accounting_basis', 20)->default('accrual');
            $table->char('base_currency', 3)->default('SAR');
            $table->date('fiscal_year_start')->nullable();
            $table->date('fiscal_year_end')->nullable();
            $table->string('period_frequency', 20)->default('monthly');
            $table->boolean('first_year_transition')->default(false);

            $table->string('chart_setup_mode', 24)->default('template');
            $table->string('chart_setup_status', 24)->default('in_preparation');
            $table->string('opening_balance_approach', 24)->default('unknown');
            $table->string('journal_workflow', 32)->default('draft_review_approve_post');
            $table->json('requested_modules')->nullable();
            $table->json('requested_reports')->nullable();
            $table->json('decision_states')->nullable();

            $table->string('tax_registration_claim', 32)->default('unknown');
            $table->text('tax_registration_number')->nullable();
            $table->date('tax_effective_from')->nullable();
            $table->string('tax_verification_status', 32)->default('verification_required');

            $table->date('effective_from')->nullable();
            $table->timestamp('reviewed_at')->nullable();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('posting_started_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['company_id', 'version']);
            $table->index(['company_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('company_financial_setup_versions');
    }
};
