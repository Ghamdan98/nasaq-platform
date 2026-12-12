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

class ResetAccountingChart extends Command
{
    private const CONFIRMATION = 'RESET-ACCOUNTING-CHART';

    private const ARCHIVE_DIRECTORY = 'accounting-chart-reset';

    private const TABLES = [
        'accounting_accounts',
        'accounting_journal_entries',
        'accounting_journal_entry_lines',
        'accounting_ledger_lines',
        'accounting_journal_entry_status_history',
        'accounting_opening_balance_batches',
    ];

    protected $signature = 'accounting:chart:reset
        {company : Company UUID whose entire chart and journal history will be archived and removed}
        {--confirm= : Must equal RESET-ACCOUNTING-CHART}
        {--allow-production : Required in production in addition to the confirmation phrase}';

    protected $description = 'Archive and reset one company accounting chart and its journal history';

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
            $this->error('Production must be in maintenance mode before the accounting chart can be reset.');

            return self::FAILURE;
        }

        foreach (self::TABLES as $table) {
            if (! Schema::hasTable($table)) {
                $this->error("Required accounting table [{$table}] does not exist. No records were changed.");

                return self::FAILURE;
            }
        }

        $companyId = (string) $this->argument('company');
        $archiveName = null;
        $result = DB::transaction(function () use ($companyId, &$archiveName): array {
            $company = DB::table('companies')->where('id', $companyId)->lockForUpdate()->first(['id']);
            if (! $company) {
                throw new RuntimeException("Company [{$companyId}] does not exist. No records were changed.");
            }

            $counts = [];
            foreach (self::TABLES as $table) {
                $counts[$table] = $this->tableQuery($table, $companyId)->count();
            }
            if (array_sum($counts) === 0) {
                return ['counts' => $counts, 'changed' => false];
            }

            $archiveName = 'chart-reset-'.now()->format('Ymd-His').'-'.Str::lower(Str::random(8)).'.json';
            $this->writeArchive($archiveName, $companyId, $counts);

            DB::table('accounting_journal_entries')
                ->where('company_id', $companyId)
                ->update(['reversal_of_id' => null, 'posted_reversal_of_id' => null]);

            foreach ([
                'accounting_ledger_lines',
                'accounting_opening_balance_batches',
                'accounting_journal_entry_status_history',
                'accounting_journal_entry_lines',
                'accounting_journal_entries',
            ] as $table) {
                DB::table($table)->where('company_id', $companyId)->delete();
            }

            DB::table('accounting_accounts')
                ->where('company_id', $companyId)
                ->update(['parent_account_id' => null]);
            DB::table('accounting_accounts')->where('company_id', $companyId)->delete();

            return ['counts' => $counts, 'changed' => true];
        }, 3);

        if (! $result['changed']) {
            $this->info('No chart or journal records were found for this company. No records were changed.');

            return self::SUCCESS;
        }

        Log::warning('A company accounting chart and journal history were reset by an explicit administrative command.', [
            'company_id' => $companyId,
            'archive' => $archiveName,
            'counts' => $result['counts'],
        ]);
        $this->info("Archived and removed accounting data for company [{$companyId}].");
        foreach ($result['counts'] as $table => $count) {
            $this->line("  {$table}: {$count}");
        }
        $this->line('Private backup: storage/app/private/'.self::ARCHIVE_DIRECTORY.'/'.$archiveName);
        $this->line('Restore with: php artisan accounting:chart:restore '.$archiveName);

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

    private function writeArchive(string $archiveName, string $companyId, array $counts): void
    {
        $disk = Storage::disk('local');
        $disk->makeDirectory(self::ARCHIVE_DIRECTORY);
        $relativePath = self::ARCHIVE_DIRECTORY.'/'.$archiveName;
        $handle = fopen($disk->path($relativePath), 'wb');
        if ($handle === false) {
            throw new RuntimeException('Could not create the private accounting chart archive.');
        }

        $complete = false;
        try {
            $metadata = [
                'version' => 1,
                'created_at' => now()->toIso8601String(),
                'environment' => config('app.env'),
                'database_fingerprint' => $this->databaseFingerprint(),
                'company_id' => $companyId,
                'counts' => $counts,
            ];
            $this->write($handle, '{"metadata":'.json_encode($metadata, JSON_THROW_ON_ERROR).',"tables":{');

            foreach (self::TABLES as $index => $table) {
                if ($index > 0) {
                    $this->write($handle, ',');
                }
                $this->write($handle, json_encode($table, JSON_THROW_ON_ERROR).':[');
                $first = true;
                $this->tableQuery($table, $companyId)->chunkById(250, function ($rows) use ($handle, &$first): void {
                    foreach ($rows as $row) {
                        if (! $first) {
                            $this->write($handle, ',');
                        }
                        $this->write(
                            $handle,
                            json_encode((array) $row, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
                        );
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

    private function tableQuery(string $table, string $companyId): Builder
    {
        if (! in_array($table, self::TABLES, true)) {
            throw new RuntimeException("Unsupported accounting chart archive table [{$table}].");
        }

        return DB::table($table)->where('company_id', $companyId);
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
            throw new RuntimeException('Could not write the complete accounting chart archive.');
        }
    }
}
