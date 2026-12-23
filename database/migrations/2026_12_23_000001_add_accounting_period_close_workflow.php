<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Period close/reopen governance (docs/ACCOUNTING_PERIOD_CLOSE_DESIGN.md).
 * `is_open` stays the enforcement flag; `status` is the lifecycle source and is kept in step with it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('accounting_periods', function (Blueprint $table) {
            $table->string('status', 20)->default('open');
            $table->timestamp('closed_at')->nullable();
            $table->foreignId('closed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->index(['company_id', 'fiscal_year_id', 'status'], 'accounting_periods_company_year_status_index');
        });

        Schema::create('accounting_period_close_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('company_id')->constrained('companies')->restrictOnDelete();
            $table->unsignedBigInteger('period_id');
            $table->string('action', 10);
            $table->string('status', 12)->default('pending');
            $table->text('reason')->nullable();
            $table->json('checklist')->nullable();
            $table->json('approval_checklist')->nullable();
            $table->foreignId('requested_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('requested_at');
            $table->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->text('decision_note')->nullable();
            $table->boolean('self_approved')->default(false);
            $table->string('request_key', 150);
            $table->timestamps();

            $table->unique(['company_id', 'request_key'], 'accounting_period_close_requests_company_key_unique');
            $table->index(['company_id', 'status'], 'accounting_period_close_requests_company_status_index');
            $table->index(['company_id', 'period_id'], 'accounting_period_close_requests_company_period_index');
            $table->foreign(['company_id', 'period_id'], 'accounting_period_close_requests_period_fk')
                ->references(['company_id', 'id'])->on('accounting_periods')->restrictOnDelete();
        });

        // One pending request per period (partial unique index; supported by PostgreSQL and SQLite).
        DB::statement(
            "CREATE UNIQUE INDEX accounting_period_close_requests_one_pending
             ON accounting_period_close_requests (company_id, period_id) WHERE status = 'pending'"
        );

        // Existing data: closed periods become `closed` with no approval record; audit that once.
        $legacyClosed = DB::table('accounting_periods')->where('is_open', false)->get(['id', 'company_id']);
        DB::table('accounting_periods')->where('is_open', false)->update(['status' => 'closed']);
        $now = now();
        foreach ($legacyClosed as $period) {
            DB::table('audit_logs')->insert([
                'user_id' => null,
                'company_id' => $period->company_id,
                'action' => 'accounting_period_status_migrated',
                'entity_type' => 'App\\Models\\AccountingPeriod',
                'entity_id' => $period->id,
                'old_values_json' => json_encode(['is_open' => false]),
                'new_values_json' => json_encode([
                    'status' => 'closed',
                    'note' => 'Closed before period close workflow; no approval record exists.',
                ]),
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('accounting_period_close_requests') && DB::table('accounting_period_close_requests')->exists()) {
            throw new RuntimeException('Period close history exists; this migration cannot be rolled back without a reviewed preservation plan.');
        }

        DB::statement('DROP INDEX IF EXISTS accounting_period_close_requests_one_pending');
        Schema::dropIfExists('accounting_period_close_requests');
        Schema::table('accounting_periods', function (Blueprint $table) {
            $table->dropIndex('accounting_periods_company_year_status_index');
            $table->dropConstrainedForeignId('closed_by');
            $table->dropColumn(['status', 'closed_at']);
        });
    }
};
