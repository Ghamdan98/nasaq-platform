<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

class PurgeAccountingJournals extends Command
{
    private const CONFIRMATION = 'PURGE-ALL-ACCOUNTING-JOURNALS';

    private const ARCHIVE_DIRECTORY = 'accounting-journal-purge';

    private const TABLES = [
        'accounting_journal_entries',
        'accounting_journal_entry_lines',
        'accounting_ledger_lines',
        'accounting_journal_entry_status_history',
        'accounting_opening_balance_batches',
    ];

    protected $signature = 'accounting:journals:purge
        {--confirm= : Must equal PURGE-ALL-ACCOUNTING-JOURNALS}
        {--allow-production : Required in production in addition to the confirmation phrase}';

    protected $description = 'Archive and remove all accounting journal entries and their dependent records';

    public function handle(): int
    {
        if (! $this->confirmationProvided()) {
            $this->error('Operation cancelled. Provide the exact confirmation phrase: '.self::CONFIRMATION);

            return self::FAILURE;
        }

        if (config('app.env') === 'production' && ! $this->option('allow-production')) {
            $this->error('Production is protected. Review the backup and pass --allow-production explicitly to proceed.');

            return self::FAILURE;
        }

        if (config('app.env') === 'production' && ! app()->isDownForMaintenance()) {
            $this->error('Production must be in maintenance mode before accounting journals can be purged.');

            return self::FAILURE;
        }

        foreach (self::TABLES as $table) {
            if (! Schema::hasTable($table)) {
                $this->error("Required accounting table [{$table}] does not exist. No records were changed.");

                return self::FAILURE;
            }
        }

        $archiveName = null;
        $result = DB::transaction(function () use (&$archiveName): array {
            DB::table('companies')->orderBy('id')->lockForUpdate()->get(['id']);
            $entryQuery = DB::table('accounting_journal_entries');
            $entryCount = $entryQuery->count();
            if ($entryCount === 0) {
                return ['entries' => 0, 'counts' => []];
            }

            $archiveName = 'journals-'.now()->format('Ymd-His').'-'.Str::lower(Str::random(8)).'.json';
            $counts = [];
            foreach (self::TABLES as $table) {
                $counts[$table] = $this->tableQuery($table)->count();
            }

            $this->writeArchive($archiveName, $counts);

            DB::table('accounting_journal_entries')
                ->update(['reversal_of_id' => null, 'posted_reversal_of_id' => null]);

            DB::table('accounting_ledger_lines')
                ->whereIn('journal_entry_id', DB::table('accounting_journal_entries')->select('id'))
                ->delete();
            DB::table('accounting_opening_balance_batches')
                ->whereIn('journal_entry_id', DB::table('accounting_journal_entries')->select('id'))
                ->delete();
            DB::table('accounting_journal_entry_status_history')
                ->whereIn('journal_entry_id', DB::table('accounting_journal_entries')->select('id'))
                ->delete();
            DB::table('accounting_journal_entry_lines')
                ->whereIn('journal_entry_id', DB::table('accounting_journal_entries')->select('id'))
                ->delete();
            DB::table('accounting_journal_entries')->delete();

            return ['entries' => $entryCount, 'counts' => $counts];
        }, 3);

        if ($result['entries'] === 0) {
            $this->info('No accounting journal entries were found. No records were changed.');

            return self::SUCCESS;
        }

        Log::warning('All accounting journal entries were purged by an explicit administrative command.', [
            'archive' => $archiveName,
            'counts' => $result['counts'],
        ]);
        $this->info('Archived and removed '.$result['entries'].' journal entries and their dependent records.');
        foreach ($result['counts'] as $table => $count) {
            $this->line("  {$table}: {$count}");
        }
        $this->line('Private backup: storage/app/private/'.self::ARCHIVE_DIRECTORY.'/'.$archiveName);
        $this->line('Restore with: php artisan accounting:journals:restore '.$archiveName);

        return self::SUCCESS;
    }

    private function confirmationProvided(): bool
    {
        $confirmation = (string) $this->option('confirm');
        if ($confirmation === '' && $this->input->isInteractive()) {
            $confirmation = (string) $this->ask('Type '.self::CONFIRMATION.' to continue');
        }

        return hash_equals(self::CONFIRMATION, $confirmation);
    }

    private function writeArchive(string $archiveName, array $counts): void
    {
        $disk = Storage::disk('local');
        $disk->makeDirectory(self::ARCHIVE_DIRECTORY);
        $relativePath = self::ARCHIVE_DIRECTORY.'/'.$archiveName;
        $absolutePath = $disk->path($relativePath);
        $handle = fopen($absolutePath, 'wb');
        if ($handle === false) {
            throw new RuntimeException('Could not create the private accounting journal archive.');
        }

        $complete = false;
        try {
            $metadata = [
                'version' => 1,
                'created_at' => now()->toIso8601String(),
                'environment' => config('app.env'),
                'connection' => config('database.default'),
                'database_fingerprint' => $this->databaseFingerprint(),
                'counts' => $counts,
            ];
            $this->write($handle, '{"metadata":'.json_encode($metadata, JSON_THROW_ON_ERROR).',"tables":{');

            foreach (self::TABLES as $index => $table) {
                if ($index > 0) {
                    $this->write($handle, ',');
                }
                $this->write($handle, json_encode($table, JSON_THROW_ON_ERROR).':[');
                $first = true;
                $this->tableQuery($table)->chunkById(250, function ($rows) use ($handle, &$first): void {
                    foreach ($rows as $row) {
                        if (! $first) {
                            $this->write($handle, ',');
                        }
                        $this->write($handle, json_encode((array) $row, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
                        $first = false;
                    }
                });
                $this->write($handle, ']');
            }

            $this->write($handle, '}}');
            $complete = true;
        } finally {
            fclose($handle);
            if (! $complete) {
                $disk->delete($relativePath);
            }
        }
    }

    private function tableQuery(string $table): Builder
    {
        $entries = DB::table('accounting_journal_entries')->select('id');

        return match ($table) {
            'accounting_journal_entries' => DB::table($table),
            'accounting_journal_entry_lines',
            'accounting_ledger_lines',
            'accounting_journal_entry_status_history',
            'accounting_opening_balance_batches' => DB::table($table)->whereIn('journal_entry_id', $entries),
            default => throw new RuntimeException("Unsupported journal archive table [{$table}]."),
        };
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

    private function write($handle, string $contents): void
    {
        if (fwrite($handle, $contents) !== strlen($contents)) {
            throw new RuntimeException('Could not write the complete accounting journal archive.');
        }
    }
}
