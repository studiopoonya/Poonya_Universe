<?php

namespace App\Services;

use Illuminate\Support\Facades\{DB, File};

/**
 * Daily database backup as a gzipped .sql file in storage/app/backups.
 *
 * Written in PHP (no mysqldump needed), so it works the same on the VPS and on a laptop.
 * Restore: gunzip -c backup.sql.gz | mysql -u USER -p DATABASE
 */
class DatabaseBackup
{
    /** How many daily files to keep; older ones are deleted after each backup. */
    public const KEEP = 14;

    /** Rows that are cheap to lose and can be large — skipped to keep backups small. */
    private const SKIP_DATA = ['cache', 'cache_locks', 'jobs', 'failed_jobs', 'sessions', 'personal_access_tokens'];

    public static function dir(): string
    {
        return storage_path('app/backups');
    }

    /** @return string full path of the new file */
    public static function run(): string
    {
        File::ensureDirectoryExists(self::dir());
        $path = self::dir() . '/backup-' . now()->format('Y-m-d_His') . '.sql.gz';
        $gz   = gzopen($path, 'wb6');

        try {
            $pdo = DB::connection()->getPdo();
            $db  = DB::connection()->getDatabaseName();

            gzwrite($gz, "-- " . config('app.name') . " database backup\n-- {$db} at " . now()->toDateTimeString() . "\n\n");
            gzwrite($gz, "SET NAMES utf8mb4;\nSET FOREIGN_KEY_CHECKS=0;\n\n");

            foreach (DB::select('SHOW FULL TABLES WHERE Table_type = "BASE TABLE"') as $row) {
                $table = array_values((array) $row)[0];
                $create = (array) DB::selectOne("SHOW CREATE TABLE `{$table}`");

                gzwrite($gz, "DROP TABLE IF EXISTS `{$table}`;\n" . $create['Create Table'] . ";\n\n");
                if (in_array($table, self::SKIP_DATA, true)) continue;

                // Stream rows in batches so a large table never has to fit in memory
                $stmt  = $pdo->query("SELECT * FROM `{$table}`", \PDO::FETCH_ASSOC);
                $cols  = null;
                $batch = [];
                $flush = function () use (&$batch, &$cols, $gz, $table) {
                    if ($batch) gzwrite($gz, "INSERT INTO `{$table}` ({$cols}) VALUES\n" . implode(",\n", $batch) . ";\n");
                    $batch = [];
                };
                foreach ($stmt as $r) {
                    $cols  ??= '`' . implode('`,`', array_keys($r)) . '`';
                    $batch[] = '(' . implode(',', array_map(fn ($v) => $v === null ? 'NULL' : $pdo->quote((string) $v), $r)) . ')';
                    if (count($batch) >= 200) $flush();
                }
                $flush();
                gzwrite($gz, "\n");
            }

            gzwrite($gz, "SET FOREIGN_KEY_CHECKS=1;\n");
        } catch (\Throwable $e) {
            gzclose($gz);
            @unlink($path);
            throw $e;
        }

        gzclose($gz);
        self::prune();

        return $path;
    }

    /** @return list<array{name:string, size:int, created_at:string}> newest first */
    public static function list(): array
    {
        return collect(File::glob(self::dir() . '/backup-*.sql.gz'))
            ->map(fn ($f) => ['name' => basename($f), 'size' => filesize($f), 'created_at' => date(DATE_ATOM, filemtime($f))])
            ->sortByDesc('name')->values()->all();
    }

    /** Full path for a listed backup name, or null (never lets a name escape the folder). */
    public static function path(string $name): ?string
    {
        if (! preg_match('/^backup-[0-9_\-]+\.sql\.gz$/', $name)) return null;
        $path = self::dir() . '/' . $name;

        return is_file($path) ? $path : null;
    }

    private static function prune(): void
    {
        foreach (array_slice(self::list(), self::KEEP) as $old) {
            @unlink(self::dir() . '/' . $old['name']);
        }
    }
}
