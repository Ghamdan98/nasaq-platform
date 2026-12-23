<?php

namespace App\Console\Commands;

use App\Services\Backups\SystemBackup;
use Illuminate\Console\Command;

class ExtractSystemBackup extends Command
{
    protected $signature = 'backup:extract {name : Verified backup filename}';

    protected $description = 'Extract a verified backup to the private restore staging directory';

    public function handle(SystemBackup $backups): int
    {
        try {
            $report = $backups->extractForRestore((string) $this->argument('name'));
            $this->info('Verified backup extracted for operator-led restore.');
            $this->line($report['restore_directory']);
            $this->warn('The extracted database dump and files are unencrypted. Keep this directory private and remove it after restore.');

            return self::SUCCESS;
        } catch (\Throwable $error) {
            $this->error('Backup extraction failed: '.$error->getMessage());

            return self::FAILURE;
        }
    }
}
