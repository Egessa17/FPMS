<?php

return [
    'retention_days' => 90,
    'alert_email' => env('OPERATIONS_ALERT_EMAIL', true),
    'alert_cooldown_minutes' => 15,
    'failed_login_threshold' => 5,
    'response_threshold_ms' => 3000,
    'backup_retention_days' => 30,
    'backup_key_path' => env('BACKUP_KEY_PATH', base_path('.runtime/backup.key')),
    'backup_max_age_hours' => 26,
    'offsite_configured' => env('BACKUP_OFFSITE_CONFIGURED', false),
    'restore' => ['driver' => 'pgsql', 'host' => env('RESTORE_DB_HOST', 'restore-db'), 'port' => 5432, 'database' => 'pfms_restore',
        'username' => 'pfms_restore', 'password' => env('RESTORE_DB_PASSWORD', ''), 'sslmode' => 'disable', 'connect_timeout' => 5],
];
