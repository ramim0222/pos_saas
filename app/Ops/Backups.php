<?php

namespace App\Ops;

use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use ZipArchive;

/**
 * Backups of the whole platform: one ZIP per run with the database dump
 * (database.sql.gz), the uploaded files (files/{disk}/…) and manifest.json
 * (when, which database, row counts per table).
 *
 * Restores go through the mysql client, so a backup is exactly what
 * `backup:verify` proves it can bring back. MySQL and MariaDB only.
 */
class Backups
{
    public const LAST_VERIFY = 'ops.backup.last_verify';

    public const LAST_COPY = 'ops.backup.last_copy';

    /** Tables whose rows come and go by themselves; their counts aren't compared. */
    private const VOLATILE = ['sessions', 'cache', 'cache_locks', 'jobs', 'job_batches', 'failed_jobs', 'password_reset_tokens'];

    /** Make a backup and keep it on the backup disk. */
    public function run(): array
    {
        $connection = $this->connection();
        $work = $this->workDir();

        try {
            $sql = "{$work}/database.sql";
            // Counted just before the dump; at a quiet hour the two agree.
            $counts = $this->rowCounts(DB::connection());
            $this->dump($connection, $sql);
            $this->gzip($sql, "{$sql}.gz");

            $name = config('backup.path').'/dokan-'.now()->utc()->format('Ymd-His').'.zip';
            $zipPath = "{$work}/backup.zip";
            $files = $this->zip($zipPath, "{$sql}.gz", [
                'created_at' => now()->utc()->toIso8601String(),
                'app_url' => config('app.url'),
                'database' => $connection['database'],
                'driver' => $connection['driver'],
                'tables' => $counts,
            ]);

            $this->upload($this->disk(), $name, $zipPath);
            $size = filesize($zipPath);
            $pruned = $this->prune();
            $copy = $this->copy($name, $zipPath);

            return ['name' => $name, 'size' => $size, 'tables' => count($counts), 'files' => $files, 'pruned' => $pruned, 'copy' => $copy];
        } finally {
            File::deleteDirectory($work);
        }
    }

    /**
     * Load a backup into $database (default: the live one). Uploaded files are
     * put back only when asked, since a test restore must not touch them.
     */
    public function restore(string $name, ?string $database = null, bool $withFiles = false, bool $fromCopy = false): array
    {
        $connection = $this->connection();
        $database ??= $connection['database'];
        $work = $this->workDir();

        try {
            $source = $fromCopy ? ($this->copyDisk() ?? throw new RuntimeException('No copy disk is set (BACKUP_COPY_DISK).')) : $this->disk();
            $manifest = $this->unpack($name, $work, $source);
            $this->load($connection, $database, "{$work}/database.sql");

            if ($withFiles) {
                foreach (File::allFiles("{$work}/files") as $file) {
                    [$disk, $path] = explode('/', str_replace('\\', '/', $file->getRelativePathname()), 2);
                    if (in_array($disk, config('backup.file_disks'), true)) {
                        Storage::disk($disk)->put($path, File::get($file->getPathname()));
                    }
                }
            }

            return $manifest;
        } finally {
            File::deleteDirectory($work);
        }
    }

    /**
     * Prove the latest backup restores: load it into the scratch database,
     * compare row counts with its manifest, then empty the scratch database.
     */
    public function verify(): array
    {
        $connection = $this->connection();
        $target = (string) config('backup.verify_database');
        if ($target === '' || $target === $connection['database']) {
            throw new RuntimeException('Set BACKUP_VERIFY_DATABASE to a spare database (never the live one).');
        }

        $latest = $this->latest() ?? throw new RuntimeException('There is no backup to verify yet.');
        $quote = fn (string $name) => '`'.str_replace('`', '``', $name).'`';

        DB::statement('DROP DATABASE IF EXISTS '.$quote($target));
        DB::statement('CREATE DATABASE '.$quote($target).' CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');

        try {
            $manifest = $this->restore($latest, $target);

            config(['database.connections.backup_verify' => array_merge($connection, ['database' => $target])]);
            DB::purge('backup_verify');
            $restored = $this->rowCounts(DB::connection('backup_verify'));
            DB::disconnect('backup_verify');

            $problems = [];
            foreach ($manifest['tables'] as $table => $expected) {
                if (! array_key_exists($table, $restored)) {
                    $problems[] = "{$table} is missing";
                } elseif (! in_array($table, self::VOLATILE, true) && abs($restored[$table] - $expected) > max(5, (int) ceil($expected * 0.01))) {
                    $problems[] = "{$table}: {$restored[$table]} rows, expected about {$expected}";
                }
            }

            $result = [
                'at' => now()->utc()->toIso8601String(),
                'backup' => $latest,
                'ok' => $problems === [],
                'tables' => count($restored),
                'rows' => array_sum(Arr::except($restored, self::VOLATILE)),
                'problems' => $problems,
            ];
        } finally {
            DB::statement('DROP DATABASE IF EXISTS '.$quote($target));
        }

        Cache::forever(self::LAST_VERIFY, $result);

        return $result;
    }

    /** Backup names on the disk (or the copy disk), oldest first. */
    public function list(bool $copies = false): array
    {
        $disk = $copies ? $this->copyDisk() : $this->disk();
        if (! $disk) {
            return [];
        }

        return collect($disk->files(config('backup.path')))
            ->filter(fn (string $path) => preg_match('/dokan-\d{8}-\d{6}\.zip$/', $path))
            ->sort()
            ->values()
            ->all();
    }

    public function latest(bool $copies = false): ?string
    {
        return Arr::last($this->list($copies));
    }

    /** When the newest backup was taken, from its name. */
    public function latestAt(): ?Carbon
    {
        $latest = $this->latest();

        return $latest ? $this->takenAt($latest) : null;
    }

    /** Delete backups past the keep window; the newest always stays. */
    public function prune(bool $copies = false): int
    {
        $all = $this->list($copies);
        $cutoff = now()->subDays(max(1, (int) config($copies ? 'backup.copy_keep_days' : 'backup.keep_days')));
        $old = array_filter(array_slice($all, 0, -1), fn (string $name) => $this->takenAt($name)->lt($cutoff));

        foreach ($old as $name) {
            ($copies ? $this->copyDisk() : $this->disk())->delete($name);
        }

        return count($old);
    }

    public function disk(): Filesystem
    {
        return Storage::disk(config('backup.disk'));
    }

    /** The off-site disk, or null when copies are off. */
    public function copyDisk(): ?Filesystem
    {
        $name = config('backup.copy_disk');

        return $name && $name !== config('backup.disk') ? Storage::disk($name) : null;
    }

    /**
     * Copy a fresh backup to the copy disk. A failed copy doesn't undo the
     * local backup: it is recorded for /health and reported by backup:run.
     *
     * @return array{ok: bool, at: string, backup: string, error?: string, pruned?: int}|null null when copies are off
     */
    private function copy(string $name, string $zipPath): ?array
    {
        $disk = $this->copyDisk();
        if (! $disk) {
            return null;
        }

        $result = ['at' => now()->utc()->toIso8601String(), 'backup' => $name];
        try {
            $this->upload($disk, $name, $zipPath);
            if ($disk->size($name) !== filesize($zipPath)) {
                throw new RuntimeException('the copy is not the same size as the backup');
            }
            $result += ['ok' => true, 'pruned' => $this->prune(copies: true)];
        } catch (\Throwable $e) {
            report($e);
            $result += ['ok' => false, 'error' => $e->getMessage()];
        }

        Cache::forever(self::LAST_COPY, $result);

        return $result;
    }

    private function upload(Filesystem $disk, string $name, string $path): void
    {
        $stream = fopen($path, 'rb');
        try {
            $disk->writeStream($name, $stream);
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }
    }

    /* ---------- Internals ---------- */

    private function takenAt(string $name): Carbon
    {
        preg_match('/dokan-(\d{8}-\d{6})\.zip$/', $name, $m);

        return Carbon::createFromFormat('Ymd-His', $m[1], 'UTC');
    }

    private function connection(): array
    {
        $connection = config('database.connections.'.config('database.default'));
        if (! in_array($connection['driver'] ?? null, ['mysql', 'mariadb'], true)) {
            throw new RuntimeException('Backups need MySQL or MariaDB; the database connection is '.($connection['driver'] ?? 'unknown').'.');
        }

        return $connection;
    }

    /** Arguments every client call shares. The password goes in the environment, not the command line. */
    private function clientArgs(array $connection): array
    {
        $args = ['--user='.$connection['username'], '--default-character-set=utf8mb4'];
        if (! empty($connection['unix_socket'])) {
            $args[] = '--socket='.$connection['unix_socket'];
        } else {
            $args[] = '--host='.$connection['host'];
            $args[] = '--port='.$connection['port'];
        }

        return $args;
    }

    private function dump(array $connection, string $file): void
    {
        $result = Process::env(['MYSQL_PWD' => (string) $connection['password']])
            ->timeout(3600)
            ->run([
                config('backup.mysqldump'),
                ...$this->clientArgs($connection),
                '--single-transaction', '--quick', '--routines', '--triggers', '--no-tablespaces',
                '--result-file='.$file,
                $connection['database'],
            ]);

        if ($result->failed() || ! is_file($file) || filesize($file) === 0) {
            throw new RuntimeException('mysqldump failed: '.trim($result->errorOutput() ?: $result->output()));
        }
    }

    private function load(array $connection, string $database, string $sqlFile): void
    {
        $input = fopen($sqlFile, 'rb');

        try {
            $result = Process::env(['MYSQL_PWD' => (string) $connection['password']])
                ->timeout(3600)
                ->input($input)
                ->run([config('backup.mysql'), ...$this->clientArgs($connection), $database]);
        } finally {
            if (is_resource($input)) {
                fclose($input);
            }
        }

        if ($result->failed()) {
            throw new RuntimeException('Restoring into '.$database.' failed: '.trim($result->errorOutput()));
        }
    }

    /** @return array<string, int> */
    private function rowCounts($db): array
    {
        $database = $db->getDatabaseName();
        $counts = [];
        foreach ($db->getSchemaBuilder()->getTables() as $table) {
            if (($table['schema'] ?? $database) !== $database) {
                continue;
            }
            $counts[$table['name']] = $db->table($table['name'])->count();
        }
        ksort($counts);

        return $counts;
    }

    private function gzip(string $from, string $to): void
    {
        $in = fopen($from, 'rb');
        $out = gzopen($to, 'wb6');
        while (! feof($in)) {
            gzwrite($out, fread($in, 1 << 20));
        }
        fclose($in);
        gzclose($out);
        unlink($from);
    }

    private function gunzip(string $from, string $to): void
    {
        $in = gzopen($from, 'rb');
        $out = fopen($to, 'wb');
        while (! gzeof($in)) {
            fwrite($out, gzread($in, 1 << 20));
        }
        gzclose($in);
        fclose($out);
    }

    /** @return int number of uploaded files included */
    private function zip(string $zipPath, string $sqlGz, array $manifest): int
    {
        $zip = new ZipArchive;
        if ($zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('Could not create the backup file.');
        }

        $zip->addFile($sqlGz, 'database.sql.gz');
        $files = 0;
        foreach (config('backup.file_disks') as $disk) {
            $storage = Storage::disk($disk);
            foreach ($storage->allFiles() as $path) {
                $zip->addFromString("files/{$disk}/{$path}", $storage->get($path));
                $files++;
            }
        }
        $manifest['files'] = $files;
        $zip->addFromString('manifest.json', json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        $zip->close();

        return $files;
    }

    private function unpack(string $name, string $work, ?Filesystem $disk = null): array
    {
        $disk ??= $this->disk();
        if (! $disk->exists($name)) {
            throw new RuntimeException("No backup called {$name}.");
        }

        $zipPath = "{$work}/backup.zip";
        $stream = $disk->readStream($name);
        $out = fopen($zipPath, 'wb');
        stream_copy_to_stream($stream, $out);
        fclose($out);
        if (is_resource($stream)) {
            fclose($stream);
        }

        $zip = new ZipArchive;
        if ($zip->open($zipPath) !== true || $zip->locateName('manifest.json') === false || $zip->locateName('database.sql.gz') === false) {
            throw new RuntimeException("{$name} is not a Dokan backup.");
        }
        $zip->extractTo($work);
        $zip->close();

        $this->gunzip("{$work}/database.sql.gz", "{$work}/database.sql");

        return json_decode(File::get("{$work}/manifest.json"), true);
    }

    private function workDir(): string
    {
        $dir = storage_path('framework/backup-work/'.Str::random(12));
        File::ensureDirectoryExists($dir);

        return $dir;
    }
}
