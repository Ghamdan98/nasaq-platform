<?php

return [
    'directory' => storage_path('app/backups'),
    'work_directory' => storage_path('app/backup-work'),
    'restore_directory' => storage_path('app/private/backup-restore'),
    'pg_dump_binary' => env('BACKUP_PG_DUMP_BINARY', 'pg_dump'),
    'pg_restore_binary' => env('BACKUP_PG_RESTORE_BINARY', 'pg_restore'),
    'pg_connect_timeout' => (int) env('BACKUP_PG_CONNECT_TIMEOUT', 15),
    'process_timeout' => (int) env('BACKUP_PROCESS_TIMEOUT', 3600),
    'time' => '02:00',
    'timezone' => 'Asia/Riyadh',
    'maximum_restore_bytes' => 5 * 1024 * 1024 * 1024,
];
