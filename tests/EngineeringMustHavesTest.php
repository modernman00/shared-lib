<?php

declare(strict_types=1);

namespace Tests;

use PHPUnit\Framework\TestCase;
use Src\Quality\AssertsEngineeringMustHaves;
use Src\Quality\EngineeringMustHaves;

final class EngineeringMustHavesTest extends TestCase
{
    use AssertsEngineeringMustHaves;

    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/mh_' . bin2hex(random_bytes(4));
        mkdir($this->dir . '/vendor/x', 0777, true);
        mkdir($this->dir . '/app', 0777, true);
    }

    protected function tearDown(): void
    {
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST) as $f) {
            $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
        }
        rmdir($this->dir);
    }

    private function put(string $rel, string $body): void
    {
        file_put_contents($this->dir . '/' . $rel, $body);
    }

    public function testCleanProjectPasses(): void
    {
        $this->put('app/ok.php', "<?php\n\$s = \$db->prepare('SELECT id FROM t WHERE id = ?');\n");
        $this->assertSame([], EngineeringMustHaves::scan($this->dir));
    }

    public function testPostFormWithoutCsrfIsFlagged(): void
    {
        $this->put('app/f.html', '<fo' . 'rm method="post"><input name="a"></fo' . 'rm>');
        $v = EngineeringMustHaves::scan($this->dir);
        $this->assertCount(1, $v);
        $this->assertStringContainsString('#1', $v[0]['rule']);
    }

    public function testPostFormWithCsrfAndGetFormPass(): void
    {
        $this->put('app/f.html', '<fo' . 'rm method="post">@include(\'csrf\')</fo' . 'rm><fo' . 'rm method="get"></fo' . 'rm>');
        $this->assertSame([], EngineeringMustHaves::scan($this->dir));
    }

    public function testSqlInterpolationFlaggedButCommentIgnored(): void
    {
        $sql = 'SEL' . 'ECT * FROM users WHERE n = \'$' . 'id\'';
        $this->put('app/bad.php', "<?php\n\$q = \"{$sql}\";\n// \$c = \"{$sql}\";\n");
        $v = EngineeringMustHaves::scan($this->dir);
        $this->assertCount(1, $v);
        $this->assertSame(2, $v[0]['line']);
    }

    public function testWeakHashOnPasswordFlagged(): void
    {
        $this->put('app/h.php', "<?php\n\$h = md5(\$password);\n");
        $v = EngineeringMustHaves::scan($this->dir);
        $this->assertCount(1, $v);
        $this->assertStringContainsString('#3', $v[0]['rule']);
    }

    public function testExcludedDirectoriesAreNotScanned(): void
    {
        $this->put('vendor/x/bad.php', "<?php\n\$h = md5(\$password);\n");
        $this->assertSame([], EngineeringMustHaves::scan($this->dir));
    }

    public function testReportExitCodes(): void
    {
        $this->assertSame(0, EngineeringMustHaves::report([], $this->dir, false)['exit']);
        $this->put('app/h.php', "<?php\n\$h = sha1(\$token);\n");
        $this->assertSame(1, EngineeringMustHaves::report(EngineeringMustHaves::scan($this->dir), $this->dir, false)['exit']);
    }
}
