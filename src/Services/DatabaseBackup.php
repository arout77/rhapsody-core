<?php

declare (strict_types = 1);

namespace Rhapsody\Core\Services;

use PDO;
use RuntimeException;

/**
 * Writes a complete, verified SQL dump of the current database using PDO only
 * (no mysqldump binary required).
 *
 * Verification: every table's dumped row count is compared with a COUNT(*)
 * taken from the same consistent snapshot, the file is written to a ".partial"
 * name and only renamed once it ends with a completion marker and its on-disk
 * size matches the bytes written. Any mismatch throws and the partial file is
 * removed, so a file in the backup folder is always a complete one.
 *
 * Currently supports MySQL / MariaDB.
 */
final class DatabaseBackup
{
    private const INSERT_BATCH_ROWS = 500;
    private const END_MARKER        = '-- Rhapsody backup complete';

    private ?PDO $pdo = null;

    /**
     * @param \Closure(): PDO $connection Opens the PDO connection lazily, so merely resolving this
     *                                     service (e.g. when the CLI lists commands) never touches the database.
     */
    public function __construct(
        private readonly \Closure $connection,
        private readonly string $driver,
        private readonly string $database,
    ) {
    }

    private function pdo(): PDO
    {
        return $this->pdo ??= ($this->connection)();
    }

    /**
     * @return array{path: string, database: string, tables: int, rows: int, bytes: int}
     */
    public function run(string $directory, string $label = 'manual'): array
    {
        if (strtolower($this->driver) !== 'mysql') {
            throw new RuntimeException(
                "db:backup currently supports MySQL/MariaDB only (configured driver: '{$this->driver}')."
            );
        }

        if ($this->database === '') {
            throw new RuntimeException('No database name is configured.');
        }

        if (! is_dir($directory) && ! mkdir($directory, 0775, true) && ! is_dir($directory)) {
            throw new RuntimeException("Cannot create backup directory: {$directory}");
        }

        $safeLabel = trim((string) preg_replace('/[^A-Za-z0-9_-]+/', '-', $label), '-');
        $safeLabel = $safeLabel === '' ? 'manual' : $safeLabel;
        $final     = rtrim($directory, '/\\') . DIRECTORY_SEPARATOR
            . sprintf('%s_%s_%s.sql', $this->database, date('Ymd-His'), $safeLabel);
        $partial   = $final . '.partial';

        $handle = fopen($partial, 'wb');
        if ($handle === false) {
            throw new RuntimeException("Cannot write to {$partial}");
        }

        try {
            $stats = $this->dump($handle);
            fclose($handle);
            $handle = null;

            clearstatcache(true, $partial);
            $size = filesize($partial);
            if ($size !== $stats['bytes']) {
                throw new RuntimeException("File size on disk ({$size}) does not match bytes written ({$stats['bytes']}).");
            }
            $this->assertCompletionMarker($partial);

            if (! rename($partial, $final)) {
                throw new RuntimeException("Could not move finished backup into place: {$final}");
            }
        } catch (\Throwable $e) {
            if (is_resource($handle)) {
                fclose($handle);
            }
            if (is_file($partial)) {
                @unlink($partial);
            }
            throw $e;
        }

        return [
            'path'     => $final,
            'database' => $this->database,
            'tables'   => $stats['tables'],
            'rows'     => $stats['rows'],
            'bytes'    => $stats['bytes'],
        ];
    }

    /**
     * @param  resource $handle
     * @return array{tables: int, rows: int, bytes: int}
     */
    private function dump($handle): array
    {
        $bytes = 0;
        $write = static function (string $sql) use ($handle, &$bytes): void {
            $written = fwrite($handle, $sql);
            if ($written === false || $written !== strlen($sql)) {
                throw new RuntimeException('Write failed (disk full?).');
            }
            $bytes += $written;
        };

        [$tables, $views] = $this->listObjects();

        // One consistent snapshot for the whole dump, so counts and rows agree.
        $this->pdo()->exec('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        $this->pdo()->exec('START TRANSACTION WITH CONSISTENT SNAPSHOT');

        $totalRows = 0;

        try {
            $write("-- Rhapsody database backup\n");
            $write('-- Database: ' . $this->database . "\n");
            $write('-- Created:  ' . date('Y-m-d H:i:s') . "\n\n");
            $write("SET NAMES utf8mb4;\nSET FOREIGN_KEY_CHECKS=0;\nSET UNIQUE_CHECKS=0;\nSET SQL_MODE='NO_AUTO_VALUE_ON_ZERO';\n\n");

            foreach ($tables as $table) {
                $quoted  = $this->ident($table);
                $expect  = $this->countRows($quoted);
                $dumped  = 0;

                $write("-- ----------------------------\n-- Table: {$table}\n-- ----------------------------\n");
                $write("DROP TABLE IF EXISTS {$quoted};\n");
                $write($this->createStatement($quoted, 'Create Table') . ";\n\n");

                $dumped = $this->dumpRows($quoted, $write);

                if ($dumped !== $expect) {
                    throw new RuntimeException("Row count mismatch in `{$table}`: expected {$expect}, wrote {$dumped}.");
                }

                $totalRows += $dumped;
                $write("\n");
            }

            foreach ($views as $view) {
                $quoted = $this->ident($view);
                $write("DROP VIEW IF EXISTS {$quoted};\n");
                $write($this->createStatement($quoted, 'Create View') . ";\n\n");
            }

            $write("SET FOREIGN_KEY_CHECKS=1;\nSET UNIQUE_CHECKS=1;\n\n");
            $write(self::END_MARKER . "\n");
        } finally {
            $this->pdo()->exec('ROLLBACK');
        }

        return ['tables' => count($tables), 'rows' => $totalRows, 'bytes' => $bytes];
    }

    /**
     * @param callable(string): void $write
     */
    private function dumpRows(string $quotedTable, callable $write): int
    {
        // Stream rows instead of buffering the whole table in PHP memory.
        $this->pdo()->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, false);

        $stmt = $this->pdo()->query("SELECT * FROM {$quotedTable}");
        if ($stmt === false) {
            $this->pdo()->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, true);
            throw new RuntimeException("Could not read rows from {$quotedTable}.");
        }

        $columns = null;
        $batch   = [];
        $count   = 0;

        while (($row = $stmt->fetch(PDO::FETCH_ASSOC)) !== false) {
            /** @var array<string, mixed> $row */
            if ($columns === null) {
                $columns = implode(', ', array_map(fn(string|int $c): string => $this->ident((string) $c), array_keys($row)));
            }

            $batch[] = '(' . implode(', ', array_map($this->literal(...), array_values($row))) . ')';
            $count++;

            if (count($batch) >= self::INSERT_BATCH_ROWS) {
                $write("INSERT INTO {$quotedTable} ({$columns}) VALUES\n" . implode(",\n", $batch) . ";\n");
                $batch = [];
            }
        }

        if ($batch !== [] && $columns !== null) {
            $write("INSERT INTO {$quotedTable} ({$columns}) VALUES\n" . implode(",\n", $batch) . ";\n");
        }

        $stmt->closeCursor();
        $this->pdo()->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, true);

        return $count;
    }

    /**
     * @return array{0: list<string>, 1: list<string>} [base tables, views]
     */
    private function listObjects(): array
    {
        $stmt = $this->pdo()->query('SHOW FULL TABLES');
        if ($stmt === false) {
            throw new RuntimeException('Could not list tables.');
        }

        $tables = [];
        $views  = [];
        foreach ($stmt->fetchAll(PDO::FETCH_NUM) as $row) {
            $name = (string) $row[0];
            if (strtoupper((string) ($row[1] ?? 'BASE TABLE')) === 'VIEW') {
                $views[] = $name;
            } else {
                $tables[] = $name;
            }
        }

        return [$tables, $views];
    }

    private function countRows(string $quotedTable): int
    {
        $stmt = $this->pdo()->query("SELECT COUNT(*) FROM {$quotedTable}");
        if ($stmt === false) {
            throw new RuntimeException("Could not count rows in {$quotedTable}.");
        }

        return (int) $stmt->fetchColumn();
    }

    private function createStatement(string $quotedName, string $key): string
    {
        $kind = $key === 'Create View' ? 'VIEW' : 'TABLE';
        $stmt = $this->pdo()->query("SHOW CREATE {$kind} {$quotedName}");
        $row  = $stmt === false ? false : $stmt->fetch(PDO::FETCH_ASSOC);

        if (! is_array($row) || ! isset($row[$key]) || ! is_string($row[$key])) {
            throw new RuntimeException("Could not read the definition of {$quotedName}.");
        }

        return $row[$key];
    }

    private function ident(string $name): string
    {
        return '`' . str_replace('`', '``', $name) . '`';
    }

    private function literal(mixed $value): string
    {
        if ($value === null) {
            return 'NULL';
        }

        if (is_int($value) || is_float($value)) {
            return (string) $value;
        }

        if (is_bool($value)) {
            return $value ? '1' : '0';
        }

        $string = is_scalar($value) || $value instanceof \Stringable ? (string) $value : '';

        // Binary data (BLOBs) as hex so it survives the round trip byte for byte.
        if ($string !== '' && ! mb_check_encoding($string, 'UTF-8')) {
            return '0x' . bin2hex($string);
        }

        $quoted = $this->pdo()->quote($string);

        return $quoted === false ? "''" : $quoted;
    }

    private function assertCompletionMarker(string $path): void
    {
        $handle = fopen($path, 'rb');
        if ($handle === false) {
            throw new RuntimeException('Could not re-open the backup for verification.');
        }

        fseek($handle, -128, SEEK_END);
        $tail = (string) stream_get_contents($handle);
        fclose($handle);

        if (! str_contains($tail, self::END_MARKER)) {
            throw new RuntimeException('Backup file is incomplete (completion marker missing).');
        }
    }
}
