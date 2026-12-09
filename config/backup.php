<?php

/*
 * Daily database backup (db:backup): mysqldump, gzip and AES-256 encrypted
 * with BACKUP_PASSWORD before it leaves the server, so a readable bucket
 * still does not expose personal data. Restore:
 *   openssl enc -d -aes-256-cbc -pbkdf2 -pass env:BACKUP_PASSWORD -in FILE | gunzip | mysql DB
 */
return [
    'enabled' => (bool) env('BACKUP_ENABLED', false),
    'disk' => env('BACKUP_DISK', 's3'),
    'path' => env('BACKUP_PATH', 'backups/database'),
    'password' => env('BACKUP_PASSWORD'),
    'keep_days' => (int) env('BACKUP_KEEP_DAYS', 30),
    'time' => env('BACKUP_TIME', '03:00'),
    'min_password_length' => 16,
];
