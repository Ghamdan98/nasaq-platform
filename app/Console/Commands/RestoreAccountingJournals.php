<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

class RestoreAccountingJournals extends Command
{
    private const ARCHIVE_DIRECTORY = 'accounting-journal-purge';

    private const TABLES = [
        'accounting_journal_entries',
        'accounting_journal_entry_lines',
        'accounting_ledger_lines',
        'accounting_journal_entry_status_history',
        'accounting_opening_balance_batches',
    ];

    protected $signature = 'accounting:journals:restore
        {archive : The archive filename printed by accounting:journals:purge}
        {--confirm= : Must equal RESTORE-ACCOUNTING-JOURNALS}
        {--allow-production : Required in production in addition to the confirmation phrase}';

    protected $description = 'Restore accounting journal entries from a private purge archive';

    public function handle(): int
    {
        $confirmation = (string) $this->option('confirm');
        if ($confirmation === '' && $this->input->isInteractive()) {
            $confirmation = (string) $this->ask('Type RESTORE-ACCOUNTING-JOURNALS to continue');
        }
        if (! hash_equals('RESTORE-ACCOUNTING-JOURNALS', $confirmation)) {
            $this->error('Operation cancelled. Provide the exact confirmation phrase: RESTORE-ACCOUNTING-JOURNALS');

            return self::FAILURE;
        }

        if (config('app.env') === 'production' && ! $this->option('allow-production')) {
            $this->error('Production is protected. Review the archive and pass --allow-production explicitly to proceed.');

            return self::FAILURE;
        }
        if (config('app.env') === 'production' && ! app()->isDownForMaintenance()) {
            $this->error('Production must be in maintenance mode before journal data can be restored.');

            return self::FAILURE;
        }

        $archiveName = (string) $this->argument('archive');
        if (! preg_match('/^journals-[0-9]{8}-[0-9]{6}-[a-z0-9]{8}\.json$/', $archiveName)) {
            $this->error('Use the archive filename printed by accounting:journals:purge.');

            return self::FAILURE;
        }

        $disk = Storage::disk('local');
        $archivePath = self::ARCHIVE_DIRECTORY.'/'.$archiveName;
        if (! $disk->exists($archivePath)) {
            $this->error('The requested private journal archive was not found.');

            return self::FAILURE;
        }

        $archive = json_decode($disk->get($archivePath), true, 512, JSON_THROW_ON_ERROR);
        $metadata = $archive['metadata'] ?? [];
        if (
            ($metadata['version'] ?? null) !== 1
            || ($metadata['environment'] ?? null) !== config('app.env')
            || ! hash_equals((string) ($metadata['database_fingerprint'] ?? ''), $this->databaseFingerprint())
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

        DB::transaction(function () use ($tables): void {
            DB::table('companies')->orderBy('id')->lockForUpdate()->get(['id']);
            foreach (self::TABLES as $table) {
                if (DB::table($table)->exists()) {
                    throw new RuntimeException("Cannot restore while [{$table}] contains records.");
                }
            }

            $entryRows = $tables['accounting_journal_entries'];
            foreach ($entryRows as &$row) {
                $this->assertKnownColumns('accounting_journal_entries', $row);
                $row['reversal_of_id'] = null;
                $row['posted_reversal_of_id'] = null;
            }
            unset($row);
            $this->insertRows('accounting_journal_entries', $entryRows);

            foreach (array_slice(self::TABLES, 1) as $table) {
                foreach ($tables[$table] as $row) {
                    $this->assertKnownColumns($table, $row);
                }
                $this->insertRows($table, $tables[$table]);
            }

            foreach ($tables['accounting_journal_entries'] as $entry) {
                if ($entry['reversal_of_id'] !== null || $entry['posted_reversal_of_id'] !== null) {
                    DB::table('accounting_journal_entries')
                        ->where('id', $entry['id'])
                        ->update([
                            'reversal_of_id' => $entry['reversal_of_id'],
                            'posted_reversal_of_id' => $entry['posted_reversal_of_id'],
                        ]);
                }
            }
        }, 3);

        Log::notice('Accounting journal entries were restored from a private purge archive.', ['archive' => $archiveName]);
        $this->info('Restored '.count($tables['accounting_journal_entries']).' journal entries and their dependent records.');

        return self::SUCCESS;
    }

    private function insertRows(string $table, array $rows): void
    {
        foreach (array_chunk($rows, 25) as $chunk) {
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
