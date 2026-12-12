<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

class RestoreAccountingChart extends Command
{
    private const ARCHIVE_DIRECTORY = 'accounting-chart-reset';

    private const TABLES = [
        'accounting_accounts',
        'accounting_journal_entries',
        'accounting_journal_entry_lines',
        'accounting_ledger_lines',
        'accounting_journal_entry_status_history',
        'accounting_opening_balance_batches',
    ];

    protected $signature = 'accounting:chart:restore
        {archive : The archive filename printed by accounting:chart:reset}
        {--confirm= : Must equal RESTORE-ACCOUNTING-CHART}
        {--allow-production : Required in production in addition to the confirmation phrase}';

    protected $description = 'Restore a company accounting chart and journal history from its private reset archive';

    public function handle(): int
    {
        $confirmation = (string) $this->option('confirm');
        if ($confirmation === '' && $this->input->isInteractive()) {
            $confirmation = (string) $this->ask('Type RESTORE-ACCOUNTING-CHART to continue');
        }
        if (! hash_equals('RESTORE-ACCOUNTING-CHART', $confirmation)) {
            $this->error('Operation cancelled. Provide the exact confirmation phrase: RESTORE-ACCOUNTING-CHART');

            return self::FAILURE;
        }

        if (config('app.env') === 'production' && ! $this->option('allow-production')) {
            $this->error('Production is protected. Review the archive and pass --allow-production explicitly to proceed.');

            return self::FAILURE;
        }
        if (config('app.env') === 'production' && ! app()->isDownForMaintenance()) {
            $this->error('Production must be in maintenance mode before accounting data can be restored.');

            return self::FAILURE;
        }

        $archiveName = (string) $this->argument('archive');
        if (! preg_match('/^chart-reset-[0-9]{8}-[0-9]{6}-[a-z0-9]{8}\.json$/', $archiveName)) {
            $this->error('Use the archive filename printed by accounting:chart:reset.');

            return self::FAILURE;
        }

        $disk = Storage::disk('local');
        $archivePath = self::ARCHIVE_DIRECTORY.'/'.$archiveName;
        if (! $disk->exists($archivePath)) {
            $this->error('The requested private accounting chart archive was not found.');

            return self::FAILURE;
        }

        $archive = json_decode($disk->get($archivePath), true, 512, JSON_THROW_ON_ERROR);
        $metadata = $archive['metadata'] ?? [];
        $companyId = (string) ($metadata['company_id'] ?? '');
        if (
            ($metadata['version'] ?? null) !== 1
            || ($metadata['environment'] ?? null) !== config('app.env')
            || ! hash_equals((string) ($metadata['database_fingerprint'] ?? ''), $this->databaseFingerprint())
            || $companyId === ''
        ) {
            $this->error('The archive does not belong to this application environment and database.');

            return self::FAILURE;
        }

        $tables = $archive['tables'] ?? [];
        foreach (self::TABLES as $table) {
            if (! Schema::hasTable($table) || ! isset($tables[$table]) || ! is_array($tables[$table])) {
                $this->error("The archive or database is missing required table data for [{$table}].");

                return self::FAILURE;
            }
        }

        $containsJournalHistory = false;
        foreach (array_slice(self::TABLES, 1) as $table) {
            $containsJournalHistory = $containsJournalHistory || $tables[$table] !== [];
        }

        DB::transaction(function () use ($tables, $companyId, $containsJournalHistory): void {
            $company = DB::table('companies')->where('id', $companyId)->lockForUpdate()->first(['id']);
            if (! $company) {
                throw new RuntimeException("Company [{$companyId}] no longer exists.");
            }

            foreach (array_slice(self::TABLES, 1) as $table) {
                if (DB::table($table)->where('company_id', $companyId)->exists()) {
                    throw new RuntimeException("Cannot restore while [{$table}] contains records for this company.");
                }
            }
            if ($containsJournalHistory && DB::table('accounting_accounts')->where('company_id', $companyId)->exists()) {
                throw new RuntimeException('Cannot restore archived journal history while company accounts already exist.');
            }
            if (! $containsJournalHistory) {
                DB::table('accounting_accounts')
                    ->where('company_id', $companyId)
                    ->update(['parent_account_id' => null]);
                DB::table('accounting_accounts')->where('company_id', $companyId)->delete();
            }

            $accountRows = $tables['accounting_accounts'];
            foreach ($accountRows as &$row) {
                $this->assertKnownColumns('accounting_accounts', $row);
                if ((string) ($row['company_id'] ?? '') !== $companyId) {
                    throw new RuntimeException('The archive contains accounts from a different company.');
                }
                $row['parent_account_id'] = null;
            }
            unset($row);
            $this->insertRows('accounting_accounts', $accountRows);

            foreach ($tables['accounting_accounts'] as $account) {
                if ($account['parent_account_id'] !== null) {
                    DB::table('accounting_accounts')
                        ->where('company_id', $companyId)
                        ->where('id', $account['id'])
                        ->update(['parent_account_id' => $account['parent_account_id']]);
                }
            }

            $entryRows = $tables['accounting_journal_entries'];
            foreach ($entryRows as &$row) {
                $this->assertKnownColumns('accounting_journal_entries', $row);
                if ((string) ($row['company_id'] ?? '') !== $companyId) {
                    throw new RuntimeException('The archive contains journal entries from a different company.');
                }
                $row['reversal_of_id'] = null;
                $row['posted_reversal_of_id'] = null;
            }
            unset($row);
            $this->insertRows('accounting_journal_entries', $entryRows);

            foreach (array_slice(self::TABLES, 2) as $table) {
                foreach ($tables[$table] as $row) {
                    $this->assertKnownColumns($table, $row);
                    if ((string) ($row['company_id'] ?? '') !== $companyId) {
                        throw new RuntimeException("The archive contains records from a different company in [{$table}].");
                    }
                }
                $this->insertRows($table, $tables[$table]);
            }

            foreach ($tables['accounting_journal_entries'] as $entry) {
                if ($entry['reversal_of_id'] !== null || $entry['posted_reversal_of_id'] !== null) {
                    DB::table('accounting_journal_entries')
                        ->where('company_id', $companyId)
                        ->where('id', $entry['id'])
                        ->update([
                            'reversal_of_id' => $entry['reversal_of_id'],
                            'posted_reversal_of_id' => $entry['posted_reversal_of_id'],
                        ]);
                }
            }
        }, 3);

        Log::notice('A company accounting chart and journal history were restored from a reset archive.', [
            'company_id' => $companyId,
            'archive' => $archiveName,
        ]);
        $this->info("Restored accounting data for company [{$companyId}].");

        return self::SUCCESS;
    }

    private function insertRows(string $table, array $rows): void
    {
        foreach (array_chunk($rows, 50) as $chunk) {
            DB::table($table)->insert($chunk);
        }
    }

    private function assertKnownColumns(string $table, array $row): void
    {
        $unknown = array_diff(array_keys($row), Schema::getColumnListing($table));
        if ($unknown !== []) {
            throw new RuntimeException("The archive contains unsupported columns for [{$table}].");
        }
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
}
