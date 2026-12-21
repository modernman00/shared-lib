<?php

declare(strict_types=1);

use Monolog\Handler\TestHandler;
use Monolog\Level;
use Monolog\Logger;
use PHPUnit\Framework\TestCase;
use Src\Logging\ThrottledAlertHandler;

final class ThrottledAlertHandlerTest extends TestCase
{
    private string $dir;
    private int $now = 1_800_000_000;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/sl-throttle-test-' . bin2hex(random_bytes(4));
        unset($_ENV['LOGGER_ALERT_MIN_LEVEL'], $_ENV['LOGGER_ALERT_THROTTLE_SECONDS']);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . '/*') ?: [] as $f) {
            @unlink($f);
        }
        @rmdir($this->dir);
        unset($_ENV['LOGGER_ALERT_MIN_LEVEL'], $_ENV['LOGGER_ALERT_THROTTLE_SECONDS']);
    }

    /** @return array{0: Logger, 1: TestHandler} */
    private function make(int $window = 1800, ?string $dir = null): array
    {
        $inner = new TestHandler(Level::Warning);
        $throttle = new ThrottledAlertHandler($inner, $window, $dir ?? $this->dir, fn (): int => $this->now);
        return [new Logger('t', [$throttle]), $inner];
    }

    public function testIdenticalAlertsAreDeliveredOncePerWindow(): void
    {
        [$logger, $inner] = $this->make();
        for ($i = 0; $i < 9; $i++) {
            $logger->critical('Uncaught Exception', ['class' => 'DatabaseException', 'message' => 'Failed to post message', 'file' => 'GoodwillController.php', 'line' => 150]);
        }
        $this->assertCount(1, $inner->getRecords(), '9 identical retries must send exactly 1 email.');
    }

    public function testWarningAndCriticalPairIsOneEmailEachNotTwoPerRetry(): void
    {
        [$logger, $inner] = $this->make();
        for ($i = 0; $i < 9; $i++) {
            $logger->warning('Uncaught Exception', ['class' => 'RecaptchaFailedException', 'message' => 'Missing reCAPTCHA SiteKey', 'file' => 'Recaptcha.php', 'line' => 115]);
            $logger->critical('Uncaught Exception', ['class' => 'DatabaseException', 'message' => 'Failed to post message', 'file' => 'GoodwillController.php', 'line' => 150]);
        }
        $this->assertCount(2, $inner->getRecords(), '9 incident pairs (18 records) collapse to one email per signature.');
    }

    public function testSuppressedCountIsReportedWhenWindowExpires(): void
    {
        [$logger, $inner] = $this->make(1800);
        $ctx = ['class' => 'E', 'message' => 'boom', 'file' => 'a.php', 'line' => 1];
        $logger->error('x', $ctx);
        $logger->error('x', $ctx);
        $logger->error('x', $ctx);
        $this->now += 1801;
        $logger->error('x', $ctx);

        $records = $inner->getRecords();
        $this->assertCount(2, $records);
        $this->assertStringContainsString('2 similar alert(s) suppressed', $records[1]->message);
        $this->assertSame(2, $records[1]->extra['suppressed_count']);
    }

    public function testDifferentSignaturesAreNotMerged(): void
    {
        [$logger, $inner] = $this->make();
        $logger->error('x', ['class' => 'A', 'message' => 'one', 'file' => 'a.php', 'line' => 1]);
        $logger->error('x', ['class' => 'B', 'message' => 'two', 'file' => 'b.php', 'line' => 2]);
        $this->assertCount(2, $inner->getRecords());
    }

    public function testVaryingIdsInMessageStillShareOneSignature(): void
    {
        [$logger, $inner] = $this->make();
        $logger->error('x', ['class' => 'E', 'message' => 'Event 12345 failed for invitee 98', 'file' => 'a.php', 'line' => 1]);
        $logger->error('x', ['class' => 'E', 'message' => 'Event 67890 failed for invitee 11', 'file' => 'a.php', 'line' => 1]);
        $this->assertCount(1, $inner->getRecords());
    }

    public function testZeroWindowDisablesThrottling(): void
    {
        [$logger, $inner] = $this->make(0);
        for ($i = 0; $i < 3; $i++) {
            $logger->error('x', ['class' => 'E', 'message' => 'm', 'file' => 'a.php', 'line' => 1]);
        }
        $this->assertCount(3, $inner->getRecords());
    }

    public function testFailsOpenWhenStoreIsUnusable(): void
    {
        $blocker = tempnam(sys_get_temp_dir(), 'sl-blocker');
        [$logger, $inner] = $this->make(1800, $blocker . '/cannot/exist'); // parent is a file
        for ($i = 0; $i < 3; $i++) {
            $logger->error('x', ['class' => 'E', 'message' => 'm', 'file' => 'a.php', 'line' => 1]);
        }
        @unlink((string) $blocker);
        $this->assertCount(3, $inner->getRecords(), 'If throttling cannot work, alerts must still be delivered.');
    }

    public function testBelowThresholdRecordsAreNeverDelivered(): void
    {
        [$logger, $inner] = $this->make();
        $logger->info('just info');
        $this->assertCount(0, $inner->getRecords());
    }

    public function testResolveMinLevelRaisesLegacyDebugDefaultToError(): void
    {
        $this->assertSame(Level::Error, ThrottledAlertHandler::resolveMinLevel(Level::Debug));
        $this->assertSame(Level::Critical, ThrottledAlertHandler::resolveMinLevel(Level::Critical));
    }

    public function testResolveMinLevelHonoursEnvOverride(): void
    {
        $_ENV['LOGGER_ALERT_MIN_LEVEL'] = 'warning';
        $this->assertSame(Level::Warning, ThrottledAlertHandler::resolveMinLevel(Level::Debug));
        $_ENV['LOGGER_ALERT_MIN_LEVEL'] = 'nonsense';
        $this->assertSame(Level::Error, ThrottledAlertHandler::resolveMinLevel(Level::Debug));
    }
}
