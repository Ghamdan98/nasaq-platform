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
            $table->unsignedBigInteger('entry_number')->nullable();
            $table->foreignId('posted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('posted_at')->nullable();
            $table->string('posting_idempotency_key', 150)->nullable();
            $table->uuid('reversal_of_id')->nullable();
            $table->uuid('posted_reversal_of_id')->nullable();
            $table->text('reversal_reason')->nullable();
            $table->string('reversal_request_key', 150)->nullable();

            $table->unique(
                ['company_id', 'period_id', 'entry_number'],
                'accounting_journal_entries_company_period_number_unique'
            );
            $table->unique(
                ['company_id', 'posting_idempotency_key'],
                'accounting_journal_entries_company_post_key_unique'
            );
            $table->unique(
                ['company_id', 'reversal_request_key'],
                'accounting_journal_entries_company_reverse_key_unique'
            );
            $table->unique(
                ['company_id', 'posted_reversal_of_id'],
                'accounting_journal_entries_company_posted_reverse_unique'
            );
            $table->index(
                ['company_id', 'reversal_of_id'],
                'accounting_journal_entries_company_reversal_index'
            );
            $table->foreign(['company_id', 'reversal_of_id'], 'accounting_journal_entries_reversal_fk')
                ->references(['company_id', 'id'])
                ->on('accounting_journal_entries')
                ->restrictOnDelete();
            $table->foreign(['company_id', 'posted_reversal_of_id'], 'accounting_journal_entries_posted_reversal_fk')
                ->references(['company_id', 'id'])
                ->on('accounting_journal_entries')
                ->restrictOnDelete();
        });

        Schema::table('accounting_journal_entry_lines', function (Blueprint $table) {
            $table->unique(
                ['company_id', 'journal_entry_id', 'id'],
                'accounting_journal_lines_company_entry_id_unique'
            );
        });

        Schema::create('accounting_journal_entry_status_history', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('company_id')->constrained('companies')->restrictOnDelete();
            $table->uuid('journal_entry_id');
            $table->string('from_status', 24)->nullable();
            $table->string('to_status', 24);
            $table->text('reason')->nullable();
            $table->foreignId('changed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('created_at')->useCurrent();

            $table->index(
                ['company_id', 'journal_entry_id', 'created_at'],
                'accounting_journal_status_history_entry_index'
            );
            $table->foreign(['company_id', 'journal_entry_id'], 'accounting_journal_status_history_entry_fk')
                ->references(['company_id', 'id'])
                ->on('accounting_journal_entries')
                ->restrictOnDelete();
        });

        DB::table('accounting_journal_entries')
            ->select(['id', 'company_id', 'status', 'created_by', 'created_at', 'cancelled_by', 'cancelled_at', 'updated_at'])
            ->chunkById(250, function ($entries): void {
                $history = [];
                foreach ($entries as $entry) {
                    if ($entry->status === 'cancelled') {
                        $history[] = [
                            'company_id' => $entry->company_id,
                            'journal_entry_id' => $entry->id,
                            'from_status' => null,
                            'to_status' => 'draft',
                            'changed_by' => $entry->created_by,
                            'created_at' => $entry->created_at,
                        ];
                        $history[] = [
                            'company_id' => $entry->company_id,
                            'journal_entry_id' => $entry->id,
                            'from_status' => 'draft',
                            'to_status' => 'cancelled',
                            'changed_by' => $entry->cancelled_by,
                            'created_at' => $entry->cancelled_at ?? $entry->updated_at,
                        ];
                    } else {
                        $history[] = [
                            'company_id' => $entry->company_id,
                            'journal_entry_id' => $entry->id,
                            'from_status' => null,
                            'to_status' => $entry->status,
                            'changed_by' => $entry->created_by,
                            'created_at' => $entry->created_at,
                        ];
                    }
                }
                if ($history !== []) {
                    DB::table('accounting_journal_entry_status_history')->insert($history);
                }
            });

        Schema::create('accounting_ledger_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('company_id')->constrained('companies')->restrictOnDelete();
            $table->uuid('journal_entry_id');
            $table->unsignedBigInteger('journal_entry_line_id');
            $table->unsignedBigInteger('period_id');
            $table->unsignedBigInteger('entry_number');
            $table->date('entry_date');
            $table->unsignedBigInteger('account_id');
            $table->string('description', 500)->nullable();
            $table->string('side', 6);
            $table->unsignedBigInteger('amount_minor');
            $table->timestamp('created_at')->useCurrent();

            $table->unique(
                ['company_id', 'journal_entry_line_id'],
                'accounting_ledger_lines_company_source_unique'
            );
            $table->index(
                ['company_id', 'period_id', 'entry_number'],
                'accounting_ledger_lines_company_period_number_index'
            );
            $table->index(
                ['company_id', 'account_id', 'entry_date'],
                'accounting_ledger_lines_company_account_date_index'
            );
            $table->foreign(['company_id', 'journal_entry_id'], 'accounting_ledger_lines_entry_fk')
                ->references(['company_id', 'id'])
                ->on('accounting_journal_entries')
                ->restrictOnDelete();
            $table->foreign(
                ['company_id', 'journal_entry_id', 'journal_entry_line_id'],
                'accounting_ledger_lines_source_fk'
            )
                ->references(['company_id', 'journal_entry_id', 'id'])
                ->on('accounting_journal_entry_lines')
                ->restrictOnDelete();
            $table->foreign(['company_id', 'period_id'], 'accounting_ledger_lines_period_fk')
                ->references(['company_id', 'id'])
                ->on('accounting_periods')
                ->restrictOnDelete();
            $table->foreign(['company_id', 'account_id'], 'accounting_ledger_lines_account_fk')
                ->references(['company_id', 'id'])
                ->on('accounting_accounts')
                ->restrictOnDelete();
        });
    }

    public function down(): void
    {
        $hasWorkflowData = (Schema::hasTable('accounting_journal_entry_status_history')
                && DB::table('accounting_journal_entry_status_history')->exists())
            || (Schema::hasTable('accounting_ledger_lines')
                && DB::table('accounting_ledger_lines')->exists())
            || (Schema::hasTable('accounting_journal_entries')
                && DB::table('accounting_journal_entries')
                    ->whereNotIn('status', ['draft', 'cancelled'])
                    ->orWhereNotNull('entry_number')
                    ->orWhereNotNull('posted_at')
                    ->orWhereNotNull('posting_idempotency_key')
                    ->orWhereNotNull('reversal_of_id')
                    ->orWhereNotNull('posted_reversal_of_id')
                    ->orWhereNotNull('reversal_reason')
                    ->orWhereNotNull('reversal_request_key')
                    ->exists());

        if ($hasWorkflowData) {
            throw new RuntimeException('Accounting workflow history or posted ledger data exists; this migration cannot be rolled back without a reviewed preservation plan.');
        }

        Schema::dropIfExists('accounting_ledger_lines');
        Schema::dropIfExists('accounting_journal_entry_status_history');

        Schema::table('accounting_journal_entry_lines', function (Blueprint $table) {
            $table->dropUnique('accounting_journal_lines_company_entry_id_unique');
        });

        Schema::table('accounting_journal_entries', function (Blueprint $table) {
            $table->dropForeign('accounting_journal_entries_reversal_fk');
            $table->dropForeign('accounting_journal_entries_posted_reversal_fk');
            $table->dropUnique('accounting_journal_entries_company_period_number_unique');
            $table->dropUnique('accounting_journal_entries_company_post_key_unique');
            $table->dropUnique('accounting_journal_entries_company_reverse_key_unique');
            $table->dropUnique('accounting_journal_entries_company_posted_reverse_unique');
            $table->dropIndex('accounting_journal_entries_company_reversal_index');
            $table->dropConstrainedForeignId('posted_by');
            $table->dropColumn([
                'entry_number',
                'posted_at',
                'posting_idempotency_key',
                'reversal_of_id',
                'posted_reversal_of_id',
                'reversal_reason',
                'reversal_request_key',
            ]);
        });
    }
};
