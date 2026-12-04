<?php

declare(strict_types=1);

namespace Tests\Database;

use PDO;
use PDOException;
use PHPUnit\Framework\TestCase;
use Src\Database\SchemaMigrationRunner;

final class SchemaMigrationRunnerTest extends TestCase
{
    private string $tmpDir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tmpDir = rtrim(sys_get_temp_dir(), '/\\') . '/schema_mig_test_' . bin2hex(random_bytes(8));
        mkdir($this->tmpDir, 0700, true);
    }

    protected function tearDown(): void
    {
        $files = glob($this->tmpDir . '/*');
        if (is_array($files)) {
            foreach ($files as $file) {
                if (is_file($file)) {
                    @unlink($file);
                }
            }
        }
        @rmdir($this->tmpDir);
        parent::tearDown();
    }

    public function testRunsPendingSqlMigrationsOnceAndPreservesFiles(): void
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

        $mig1 = $this->tmpDir . '/2026_12_04_001_create_items.sql';
        $mig2 = $this->tmpDir . '/2026_12_04_002_add_items_note.sql';

        file_put_contents($mig1, "-- Create items\nCREATE TABLE IF NOT EXISTS items (id INTEGER PRIMARY KEY, title TEXT NOT NULL);\n");
        file_put_contents($mig2, "/* Add note */\nALTER TABLE items ADD COLUMN note TEXT DEFAULT ';keep;';\n");

        $runner = new SchemaMigrationRunner($pdo, $this->tmpDir);

        $dryRun = $runner->run(dryRun: true);
        $this->assertSame(['2026_12_04_001_create_items.sql', '2026_12_04_002_add_items_note.sql'], $dryRun['pending']);
        $this->assertSame([], $runner->getAppliedMigrations());

        $first = $runner->run();
        $this->assertSame(['2026_12_04_001_create_items.sql', '2026_12_04_002_add_items_note.sql'], $first['applied']);
        $this->assertFileExists($mig1);
        $this->assertFileExists($mig2);

        // Second run skips both cleanly
        $second = $runner->run();
        $this->assertSame([], $second['applied']);
        $this->assertSame(['2026_12_04_001_create_items.sql', '2026_12_04_002_add_items_note.sql'], $second['skipped']);
    }

    public function testBaselineAndIdempotentAlterHandling(): void
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->exec('CREATE TABLE users (id INTEGER PRIMARY KEY, email TEXT NOT NULL, role TEXT DEFAULT "user")');

        file_put_contents($this->tmpDir . '/2026_12_04_001_add_role.sql', 'ALTER TABLE users ADD COLUMN role TEXT DEFAULT "user";');
        file_put_contents($this->tmpDir . '/2026_12_04_002_bad_sql.sql', 'THIS IS INVALID SQL;');

        $runner = new SchemaMigrationRunner($pdo, $this->tmpDir);

        // Idempotent mode handles duplicate column on 001, then fails hard on real SQL syntax error in 002
        try {
            $runner->run(idempotentExisting: true);
            $this->fail('Expected PDOException on invalid SQL syntax.');
        } catch (PDOException) {
            $applied = $runner->getAppliedMigrations();
            $this->assertArrayHasKey('2026_12_04_001_add_role.sql', $applied);
            $this->assertArrayNotHasKey('2026_12_04_002_bad_sql.sql', $applied);
        }

        // Baseline marks 002 applied without running it
        $base = $runner->run(baseline: true);
        $this->assertSame(['2026_12_04_002_bad_sql.sql'], $base['baselined']);
    }
}
