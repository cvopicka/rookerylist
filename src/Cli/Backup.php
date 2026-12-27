<?php

declare(strict_types=1);

namespace Rookery\Cli;

use PDO;
use RuntimeException;

/**
 * Database backup in plain PHP (no mysqldump needed, so it works on any host): one consistent
 * snapshot of every table, written as a gzipped .sql file that phpMyAdmin (Import) or the mysql
 * command can load back. Values are written as hex (text as _utf8mb4 0x…, so JSON and dates accept it;
 * binary columns as plain 0x…), so no character or quoting can break the file.
 *
 * Files: <dir>/rookery-YYYYMMDD-HHMMSS.sql.gz, mode 600, newest $keep kept.
 */
final class Backup
{
    private const NUMERIC = ['tinyint', 'smallint', 'mediumint', 'int', 'bigint', 'decimal', 'float', 'double'];
    private const BINARY = ['binary', 'varbinary', 'tinyblob', 'blob', 'mediumblob', 'longblob'];

    /**
     * @param array{dsn: string, user: string, password?: string} $db
     * @return string|null the new file, or null when a backup younger than $minHours already exists
     */
    public static function run(array $db, string $dir, int $keep = 7, float $minHours = 2.0): ?string
    {
        if (!is_dir($dir) && !mkdir($dir, 0700, true) && !is_dir($dir)) {
            throw new RuntimeException("Can't create $dir");
        }
        @chmod($dir, 0700);
        $existing = self::existing($dir);
        // A cron line set to run too often can't rotate last week's backups away.
        if ($minHours > 0 && $existing !== [] && filemtime($existing[0]) > time() - (int) ($minHours * 3600)) {
            return null;
        }

        $pdo = new PDO($db['dsn'], $db['user'], $db['password'] ?? '', [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::MYSQL_ATTR_USE_BUFFERED_QUERY => false, // stream big tables instead of loading them
        ]);
        $pdo->exec("SET time_zone = '+00:00'");
        $pdo->exec('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        $pdo->exec('START TRANSACTION WITH CONSISTENT SNAPSHOT');

        $stamp = gmdate('Ymd-His');
        $file = sprintf('%s/rookery-%s.sql.gz', $dir, $stamp);
        for ($n = 2; file_exists($file); $n++) { // two in the same second: never overwrite one
            $file = sprintf('%s/rookery-%s-%d.sql.gz', $dir, $stamp, $n);
        }
        $tmp = "$file.part";
        $old = umask(0077);
        $gz = gzopen($tmp, 'wb6');
        umask($old);
        if ($gz === false) {
            throw new RuntimeException("Can't write $tmp");
        }
        try {
            $w = static function (string $s) use ($gz): void {
                if (gzwrite($gz, $s) === false) {
                    throw new RuntimeException('Writing the backup failed (disk full?)');
                }
            };
            $w("-- RookeryList database backup, " . gmdate('Y-m-d H:i:s') . " UTC\n");
            $w("SET NAMES utf8mb4;\nSET time_zone = '+00:00';\nSET FOREIGN_KEY_CHECKS = 0;\n\n");
            $tables = $pdo->query("SHOW FULL TABLES WHERE Table_type = 'BASE TABLE'")->fetchAll(PDO::FETCH_NUM);
            foreach ($tables as [$table]) {
                $q = '`' . str_replace('`', '``', (string) $table) . '`';
                $create = $pdo->query("SHOW CREATE TABLE $q")->fetch(PDO::FETCH_NUM);
                $w("DROP TABLE IF EXISTS $q;\n" . $create[1] . ";\n");
                // Column types from the catalog, in table order (= the order SELECT * returns them).
                $types = $pdo->prepare('SELECT DATA_TYPE FROM information_schema.COLUMNS
                    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? ORDER BY ORDINAL_POSITION');
                $types->execute([$table]);
                $kind = array_map(static fn ($t) => in_array(strtolower((string) $t), self::NUMERIC, true) ? 'n'
                    : (in_array(strtolower((string) $t), self::BINARY, true) ? 'b' : 't'), $types->fetchAll(PDO::FETCH_COLUMN));
                $st = $pdo->query("SELECT * FROM $q");
                $batch = [];
                while (($row = $st->fetch(PDO::FETCH_NUM)) !== false) {
                    $vals = [];
                    foreach ($row as $i => $v) {
                        $vals[] = match (true) {
                            $v === null => 'NULL',
                            ($kind[$i] ?? 't') === 'n' && is_numeric($v) => (string) $v,
                            $v === '' => "''",
                            ($kind[$i] ?? 't') === 'b' => '0x' . bin2hex((string) $v),
                            default => '_utf8mb4 0x' . bin2hex((string) $v),
                        };
                    }
                    $batch[] = '(' . implode(',', $vals) . ')';
                    if (count($batch) >= 200) {
                        $w("INSERT INTO $q VALUES\n" . implode(",\n", $batch) . ";\n");
                        $batch = [];
                    }
                }
                if ($batch !== []) {
                    $w("INSERT INTO $q VALUES\n" . implode(",\n", $batch) . ";\n");
                }
                $w("\n");
            }
            $w("SET FOREIGN_KEY_CHECKS = 1;\n-- end of backup\n");
        } catch (\Throwable $e) {
            gzclose($gz);
            @unlink($tmp);
            throw $e;
        }
        gzclose($gz);
        $pdo->exec('COMMIT');
        @chmod($tmp, 0600);
        if (!rename($tmp, $file)) {
            throw new RuntimeException("Can't finish $file");
        }
        foreach (array_slice(self::existing($dir), max(1, $keep)) as $gone) {
            @unlink($gone);
        }
        return $file;
    }

    /** @return list<string> backups in $dir, newest first */
    public static function existing(string $dir): array
    {
        $files = glob("$dir/rookery-*.sql.gz") ?: [];
        usort($files, static fn ($a, $b) => strcmp($b, $a)); // names sort by time
        return $files;
    }
}
