<?php

declare(strict_types=1);

namespace Src\Database;

use PDO;
use PDOException;

/**
 * Idempotent SQL schema migration runner backed by a `schema_migrations` ledger.
 *
 * Design principles:
 * 1. Migration files stay in Git and `database/migrations/` permanently (never deleted).
 * 2. Applied filenames are recorded in `schema_migrations` so each migration runs once per DB.
 * 3. Supports `--dry-run`, `--baseline` (mark already-live manual changes as applied), and
 *    optional `--idempotent` mode for MySQL 1050/1060/1061 while failing hard on real SQL errors.
 */
final class SchemaMigrationRunner
{
    private PDO $pdo;

    /** @var list<string> */
    private array $migrationDirs;

    private string $ledgerTable;

    /**
     * @param string|list<string> $migrationDirs
     */
    public function __construct(PDO $pdo, string|array $migrationDirs, string $ledgerTable = 'schema_migrations')
    {
        $this->pdo = $pdo;
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $dirs = is_array($migrationDirs) ? $migrationDirs : [$migrationDirs];
        $normalized = [];
        foreach ($dirs as $dir) {
            $trimmed = rtrim($dir, '/\\');
            if ($trimmed !== '') {
                $normalized[] = $trimmed;
            }
        }
        $this->migrationDirs = $normalized;
        $this->ledgerTable = self::assertIdentifier($ledgerTable);
    }

    /**
     * @return array{applied: list<string>, skipped: list<string>, baselined: list<string>, pending: list<string>}
     */
    public function run(bool $dryRun = false, bool $baseline = false, bool $idempotentExisting = false): array
    {
        $this->ensureLedgerTable();
        $appliedMap = $this->getAppliedMigrations();
        $discovered = $this->discoverSqlMigrations();

        $applied = [];
        $skipped = [];
        $baselined = [];
        $pending = [];
        $batch = $this->getNextBatch();

        foreach ($discovered as $item) {
            $name = $item['name'];
            if (isset($appliedMap[$name])) {
                $skipped[] = $name;
                continue;
            }

            if ($dryRun) {
                $pending[] = $name;
                continue;
            }

            $sql = @file_get_contents($item['path']);
            if (!is_string($sql)) {
                throw new \RuntimeException(sprintf('Unable to read migration file: %s', $item['path']));
            }
            $checksum = hash('sha256', $sql);

            if ($baseline) {
                $this->recordApplied($name, $checksum, $batch);
                $baselined[] = $name;
                continue;
            }

            $statements = self::splitSqlStatements($sql);
            foreach ($statements as $statement) {
                try {
                    $this->pdo->exec($statement);
                } catch (PDOException $e) {
                    if ($idempotentExisting && self::isAlreadyAppliedDdlError($e)) {
                        continue;
                    }
                    throw $e;
                }
            }

            $this->recordApplied($name, $checksum, $batch);
            $applied[] = $name;
        }

        return [
            'applied'   => $applied,
            'skipped'   => $skipped,
            'baselined' => $baselined,
            'pending'   => $pending,
        ];
    }

    /**
     * @return array<string, string>
     */
    public function getAppliedMigrations(): array
    {
        $this->ensureLedgerTable();
        $sql = sprintf('SELECT `migration`, `executed_at` FROM `%s` ORDER BY `id` ASC', $this->ledgerTable);
        $stmt = $this->pdo->query($sql);
        if ($stmt === false) {
            return [];
        }

        $rows = [];
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            if (is_array($row) && isset($row['migration'])) {
                $rows[(string) $row['migration']] = (string) ($row['executed_at'] ?? '');
            }
        }
        return $rows;
    }

    /**
     * @return list<array{name: string, path: string}>
     */
    public function discoverSqlMigrations(): array
    {
        $byName = [];
        foreach ($this->migrationDirs as $dir) {
            if (!is_dir($dir)) {
                continue;
            }
            $entries = @scandir($dir);
            if (!is_array($entries)) {
                continue;
            }
            foreach ($entries as $entry) {
                if (
                    str_starts_with($entry, '.')
                    || str_contains($entry, 'snapshot')
                    || !str_ends_with(strtolower($entry), '.sql')
                ) {
                    continue;
                }
                $fullPath = $dir . '/' . $entry;
                if (!is_file($fullPath)) {
                    continue;
                }
                if (!isset($byName[$entry])) {
                    $byName[$entry] = [
                        'name' => $entry,
                        'path' => $fullPath,
                    ];
                }
            }
        }

        ksort($byName, SORT_STRING);
        return array_values($byName);
    }

    /**
     * Split a SQL script into executable statements while respecting string literals and comments.
     *
     * @return list<string>
     */
    public static function splitSqlStatements(string $sql): array
    {
        $statements = [];
        $buffer = '';
        $len = strlen($sql);
        $inSingle = false;
        $inDouble = false;
        $inBacktick = false;
        $inLineComment = false;
        $inBlockComment = false;

        for ($i = 0; $i < $len; $i++) {
            $ch = $sql[$i];
            $next = ($i + 1 < $len) ? $sql[$i + 1] : '';

            if ($inLineComment) {
                if ($ch === "\n") {
                    $inLineComment = false;
                }
                continue;
            }

            if ($inBlockComment) {
                if ($ch === '*' && $next === '/') {
                    $inBlockComment = false;
                    $i++;
                }
                continue;
            }

            if (!$inSingle && !$inDouble && !$inBacktick) {
                if ($ch === '-' && $next === '-' && ($i + 2 >= $len || $sql[$i + 2] === ' ' || $sql[$i + 2] === "\t" || $sql[$i + 2] === "\r" || $sql[$i + 2] === "\n")) {
                    $inLineComment = true;
                    $i++;
                    continue;
                }
                if ($ch === '#') {
                    $inLineComment = true;
                    continue;
                }
                if ($ch === '/' && $next === '*') {
                    $inBlockComment = true;
                    $i++;
                    continue;
                }
            }

            if ($ch === "'" && !$inDouble && !$inBacktick) {
                $escaped = ($i > 0 && $sql[$i - 1] === '\\');
                if (!$escaped) {
                    if ($inSingle && $next === "'") {
                        $buffer .= "''";
                        $i++;
                        continue;
                    }
                    $inSingle = !$inSingle;
                }
            } elseif ($ch === '"' && !$inSingle && !$inBacktick) {
                $escaped = ($i > 0 && $sql[$i - 1] === '\\');
                if (!$escaped) {
                    $inDouble = !$inDouble;
                }
            } elseif ($ch === '`' && !$inSingle && !$inDouble) {
                $inBacktick = !$inBacktick;
            }

            if ($ch === ';' && !$inSingle && !$inDouble && !$inBacktick) {
                $trimmed = trim($buffer);
                if ($trimmed !== '') {
                    $statements[] = $trimmed;
                }
                $buffer = '';
                continue;
            }

            $buffer .= $ch;
        }

        $tail = trim($buffer);
        if ($tail !== '') {
            $statements[] = $tail;
        }

        return $statements;
    }

    private function ensureLedgerTable(): void
    {
        $driver = (string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        if ($driver === 'sqlite') {
            $sql = sprintf(
                'CREATE TABLE IF NOT EXISTS "%s" (
                    "id" INTEGER PRIMARY KEY AUTOINCREMENT,
                    "migration" TEXT NOT NULL UNIQUE,
                    "checksum" TEXT DEFAULT NULL,
                    "batch" INTEGER NOT NULL DEFAULT 1,
                    "executed_at" TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
                )',
                $this->ledgerTable
            );
            $this->pdo->exec($sql);
            return;
        }

        $sql = sprintf(
            'CREATE TABLE IF NOT EXISTS `%s` (
                `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                `migration` VARCHAR(255) NOT NULL UNIQUE,
                `checksum` CHAR(64) DEFAULT NULL,
                `batch` INT UNSIGNED NOT NULL DEFAULT 1,
                `executed_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
            $this->ledgerTable
        );
        $this->pdo->exec($sql);
    }

    private function getNextBatch(): int
    {
        $sql = sprintf('SELECT MAX(`batch`) FROM `%s`', $this->ledgerTable);
        $stmt = $this->pdo->query($sql);
        $max = $stmt !== false ? (int) $stmt->fetchColumn() : 0;
        return $max + 1;
    }

    private function recordApplied(string $migrationName, string $checksum, int $batch): void
    {
        if ($this->hasChecksumColumn()) {
            $sql = sprintf(
                'INSERT INTO `%s` (`migration`, `checksum`, `batch`) VALUES (?, ?, ?)',
                $this->ledgerTable
            );
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute([$migrationName, $checksum, $batch]);
            return;
        }

        $sql = sprintf(
            'INSERT INTO `%s` (`migration`, `batch`) VALUES (?, ?)',
            $this->ledgerTable
        );
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([$migrationName, $batch]);
    }

    private function hasChecksumColumn(): bool
    {
        $driver = (string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        if ($driver === 'sqlite') {
            $stmt = $this->pdo->query(sprintf('PRAGMA table_info("%s")', $this->ledgerTable));
            if ($stmt === false) {
                return false;
            }
            while ($col = $stmt->fetch(PDO::FETCH_ASSOC)) {
                if (is_array($col) && ($col['name'] ?? '') === 'checksum') {
                    return true;
                }
            }
            return false;
        }

        $stmt = $this->pdo->query(sprintf('SHOW COLUMNS FROM `%s` LIKE \'checksum\'', $this->ledgerTable));
        return $stmt !== false && $stmt->fetch(PDO::FETCH_ASSOC) !== false;
    }

    private static function isAlreadyAppliedDdlError(PDOException $e): bool
    {
        $errorInfo = $e->errorInfo;
        $driverCode = is_array($errorInfo) && isset($errorInfo[1]) ? (int) $errorInfo[1] : 0;
        if (in_array($driverCode, [1050, 1060, 1061], true)) {
            return true;
        }

        $msg = strtolower($e->getMessage());
        return str_contains($msg, 'already exists') || str_contains($msg, 'duplicate column name');
    }

    private static function assertIdentifier(string $identifier): string
    {
        $clean = trim($identifier);
        if (preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/', $clean) !== 1) {
            throw new \InvalidArgumentException(sprintf('Invalid SQL identifier: %s', $identifier));
        }

        return $clean;
    }
}
