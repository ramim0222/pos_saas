<?php

/*
 * Backups (App\Ops\Backups): `backup:run` daily, `backup:verify` weekly.
 *
 * Each backup is one ZIP: the MySQL/MariaDB dump, the uploaded files
 * (product images, logos, payment screenshots) and a manifest of row counts.
 * The "backups" disk is a folder on the app server: quick to restore from,
 * but lost with the server. Set BACKUP_COPY_DISK=offsite (and the
 * BACKUP_OFFSITE_* keys) so each backup is also copied to cloud storage.
 */

return [

    'enabled' => (bool) env('BACKUP_ENABLED', true),

    'disk' => env('BACKUP_DISK', 'backups'),

    // Folder on the disk. Keep one per environment if the disk is shared.
    'path' => env('BACKUP_PATH', 'dokan'),

    // Backups older than this are deleted after each successful run.
    'keep_days' => (int) env('BACKUP_KEEP_DAYS', 14),

    // Client programs; give the full path if they aren't on PATH
    // (XAMPP on Windows: C:/xampp/mysql/bin/mysqldump.exe).
    'mysqldump' => env('BACKUP_MYSQLDUMP', 'mysqldump'),
    'mysql' => env('BACKUP_MYSQL', 'mysql'),

    // `backup:verify` restores the latest backup here and compares row counts.
    // It is emptied first, so it must never be the live database.
    'verify_database' => env('BACKUP_VERIFY_DATABASE'),

    // Uploaded files included in each backup (storage disks).
    'file_disks' => ['public', 'local'],

    // /health reports trouble when the last good backup is older than this.
    'max_age_hours' => (int) env('BACKUP_MAX_AGE_HOURS', 36),

    // A second copy of every backup on another disk, normally "offsite"
    // (config/filesystems.php). Empty: no copy. The terms and privacy policy
    // promise backups are gone 14 days after a store is deleted; change them
    // before keeping copies longer.
    'copy_disk' => env('BACKUP_COPY_DISK') ?: null,
    'copy_keep_days' => (int) env('BACKUP_COPY_KEEP_DAYS', 14),
];
