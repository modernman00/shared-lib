<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use Src\ErrorHandler;

/**
 * Tests for ErrorHandler — the global PHP exception/error handler
 * that wraps LoggerFactory and ensures uncaught exceptions (including
 * PDOException propagated from Select::selectFn2() post v2.0.0) never
 * produce raw stack traces in the browser.
 */
class ErrorHandlerTest extends TestCase
{
    protected function setUp(): void
    {
        // LoggerFactory is aliased by Mockery in bootstrap.php and handles getLogger().
        // We only need to ensure the env vars ErrorHandler uses for Utility::isLocalEnv() are set.
        $_ENV['APP_ENV'] = 'production'; // suppress debug output in handleException responses
    }

    protected function tearDown(): void
    {
        unset($_ENV['APP_ENV']);
    }

    // -----------------------------------------------------------------------
    // handleException — output & response code
    // -----------------------------------------------------------------------

    public function testHandleExceptionOutputsJsonWithoutStackTrace(): void
    {
        ob_start();
        ErrorHandler::handleException(new \PDOException('SQLSTATE[42S02]: Table not found'));
        $output = ob_get_clean();

        $this->assertNotEmpty($output, 'ErrorHandler must echo a response body.');
        $decoded = json_decode($output, true);
        $this->assertIsArray($decoded, 'Response must be valid JSON.');
        $this->assertArrayHasKey('status', $decoded);
        $this->assertSame('error', $decoded['status']);
        $this->assertArrayHasKey('message', $decoded);

        // Must NOT contain raw PHP file paths or stack trace in production mode.
        $this->assertStringNotContainsString('ErrorHandler.php', $decoded['message']);
        $this->assertStringNotContainsString('#0 ', $decoded['message']);
    }

    public function testHandleExceptionOutputsJsonForGenericThrowable(): void
    {
        ob_start();
        ErrorHandler::handleException(new \RuntimeException('Something broke', 500));
        $output = ob_get_clean();

        $decoded = json_decode($output, true);
        $this->assertIsArray($decoded);
        $this->assertSame('error', $decoded['status']);
        $this->assertSame(500, $decoded['code']);
    }

    public function testHandleExceptionReturnsFriendlyMessageForRecaptchaFailuresInProduction(): void
    {
        ob_start();
        ErrorHandler::handleException(new \Src\Exceptions\RecaptchaFailedException('Missing reCAPTCHA SiteKey'));
        $output = ob_get_clean();

        $decoded = json_decode((string) $output, true);
        $this->assertIsArray($decoded);
        $this->assertSame('error', $decoded['status']);
        $this->assertSame(400, $decoded['code']);
        $this->assertSame('Security verification failed. Please refresh the page and try again.', $decoded['message']);
        $this->assertStringNotContainsString('SiteKey', $decoded['message']);
        $this->assertStringNotContainsString('ErrorHandler.php', $decoded['message']);
    }

    public function testUtilityShowErrorReturnsFriendlyMessageForRecaptchaFailuresInProduction(): void
    {
        ob_start();
        \Src\Utility::showError(new \Src\Exceptions\RecaptchaFailedException('Missing reCAPTCHA SiteKey'));
        $output = ob_get_clean();

        $decoded = json_decode((string) $output, true);
        $this->assertIsArray($decoded);
        $this->assertSame('error', $decoded['status']);
        $this->assertSame(400, $decoded['code']);
        $this->assertSame('Security verification failed. Please refresh the page and try again.', $decoded['message']);
        $this->assertStringNotContainsString('SiteKey', $decoded['message']);
    }

    public function testUtilityShowErrorReturnsFriendlyMessageForRecaptchaBrokenInProduction(): void
    {
        ob_start();
        \Src\Utility::showError(new \Src\Exceptions\RecaptchaBrokenException('Missing reCAPTCHA Enterprise configuration.'));
        $output = ob_get_clean();

        $decoded = json_decode((string) $output, true);
        $this->assertIsArray($decoded);
        $this->assertSame('error', $decoded['status']);
        $this->assertSame(503, $decoded['code']);
        $this->assertSame('Security check is temporarily unavailable. Please try again shortly.', $decoded['message']);
    }

    public function testGlobalShowError2ReturnsFriendlyMessageForRecaptchaFailuresInProduction(): void
    {
        $prevAccept = $_SERVER['HTTP_ACCEPT'] ?? null;
        $_SERVER['HTTP_ACCEPT'] = 'application/json';
        try {
            $logger = new \Monolog\Logger('t', [new \Monolog\Handler\NullHandler()]);
            $output = showError2(new \Src\Exceptions\RecaptchaFailedException('Missing reCAPTCHA SiteKey'), $logger);
        } finally {
            if ($prevAccept === null) {
                unset($_SERVER['HTTP_ACCEPT']);
            } else {
                $_SERVER['HTTP_ACCEPT'] = $prevAccept;
            }
        }

        $decoded = json_decode((string) $output, true);
        $this->assertIsArray($decoded);
        $this->assertSame('error', $decoded['status']);
        $this->assertSame(400, $decoded['code']);
        $this->assertSame('Security verification failed. Please refresh the page and try again.', $decoded['message']);
        $this->assertStringNotContainsString('SiteKey', $decoded['message']);
    }

    // -----------------------------------------------------------------------
    // handleError — converts PHP native errors to ErrorException
    // -----------------------------------------------------------------------

    public function testHandleErrorThrowsErrorExceptionForUserError(): void
    {
        $previousLevel = error_reporting(E_ALL);
        try {
            $this->expectException(\ErrorException::class);
            $this->expectExceptionMessage('Unrecoverable state');

            ErrorHandler::handleError(E_USER_ERROR, 'Unrecoverable state', __FILE__, __LINE__);
        } finally {
            error_reporting($previousLevel);
        }
    }

    /**
     * Regression: v2.0.0 threw on every warning, so LoggedOut's session_regenerate_id()
     * warning turned logout into a 500 in every app.
     */
    public function testHandleErrorLetsWarningsNoticesAndDeprecationsThrough(): void
    {
        $previousLevel = error_reporting(E_ALL);
        try {
            foreach ([E_WARNING, E_NOTICE, E_DEPRECATED, E_USER_WARNING, E_USER_NOTICE, E_USER_DEPRECATED] as $type) {
                $this->assertFalse(
                    ErrorHandler::handleError($type, 'non-fatal', __FILE__, __LINE__),
                    "Error type {$type} must not abort the request."
                );
            }
        } finally {
            error_reporting($previousLevel);
        }
    }

    public function testHandleErrorReturnsFalseWhenErrorSuppressed(): void
    {
        // Simulate error_reporting() == 0 (error suppressed with @).
        $previousLevel = error_reporting(0);
        try {
            $result = ErrorHandler::handleError(E_WARNING, 'Suppressed error', __FILE__, __LINE__);
            $this->assertFalse($result, 'Suppressed errors must return false, not throw.');
        } finally {
            error_reporting($previousLevel);
        }
    }

    // -----------------------------------------------------------------------
    // register() — idempotent
    // -----------------------------------------------------------------------

    public function testRegisterIsIdempotent(): void
    {
        // Should not throw even when called multiple times.
        ErrorHandler::register();
        ErrorHandler::register();
        ErrorHandler::register();
        $this->assertTrue(true); // reached without error
    }
}
