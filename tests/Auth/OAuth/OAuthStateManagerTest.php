<?php

declare(strict_types=1);

namespace Tests\Auth\OAuth;

use PHPUnit\Framework\TestCase;
use Src\Auth\OAuth\OAuthException;
use Src\Auth\OAuth\OAuthStateManager;

final class OAuthStateManagerTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $_SESSION = [];
        $_COOKIE = [];
    }

    public function testIssueAndConsumeValidStateWithPkceAndNonce(): void
    {
        $manager = new OAuthStateManager('test-secret-key-32-chars-minimum', 600);
        $issued = $manager->issue('microsoft', ['redirect' => '/dashboard'], now: 1_700_000_000);

        $this->assertStringContainsString('.', $issued['state']);
        $this->assertNotEmpty($issued['code_verifier']);
        $this->assertNotEmpty($issued['code_challenge']);
        $this->assertNotEmpty($issued['nonce']);

        $expectedChallenge = rtrim(strtr(base64_encode(hash('sha256', $issued['code_verifier'], true)), '+/', '-_'), '=');
        $this->assertSame($expectedChallenge, $issued['code_challenge']);

        $consumed = $manager->validateAndConsume($issued['state'], 'microsoft', now: 1_700_000_120);
        $this->assertSame('microsoft', $consumed['provider']);
        $this->assertSame($issued['code_verifier'], $consumed['code_verifier']);
        $this->assertSame($issued['nonce'], $consumed['nonce']);
        $this->assertSame('/dashboard', $consumed['context']['redirect'] ?? null);

        // One-time replay must fail
        $this->expectException(OAuthException::class);
        $manager->validateAndConsume($issued['state'], 'microsoft', now: 1_700_000_121);
    }

    public function testRejectsTamperedState(): void
    {
        $manager = new OAuthStateManager('test-secret-key', 600);
        $issued = $manager->issue('discord', now: 1_700_000_000);
        $tampered = substr($issued['state'], 0, -4) . 'dead';

        $this->expectException(OAuthException::class);
        $manager->validateAndConsume($tampered, 'discord', now: 1_700_000_010);
    }

    public function testRejectsProviderMismatchAndExpiredState(): void
    {
        $manager = new OAuthStateManager('test-secret-key', 300);
        $issued = $manager->issue('linkedin', now: 1_700_000_000);

        try {
            $manager->validateAndConsume($issued['state'], 'discord', now: 1_700_000_010);
            $this->fail('Expected provider mismatch to throw OAuthException.');
        } catch (OAuthException $e) {
            $this->assertSame(OAuthException::INVALID_STATE, $e->errorCode);
        }

        $this->expectException(OAuthException::class);
        $manager->validateAndConsume($issued['state'], 'linkedin', now: 1_700_000_400);
    }

    public function testSanitizesPostAuthRedirects(): void
    {
        $this->assertSame('/dashboard?tab=1', OAuthStateManager::sanitizeRedirectPath(' /dashboard?tab=1 '));
        $this->assertNull(OAuthStateManager::sanitizeRedirectPath('https://evil.example/phish'));
        $this->assertNull(OAuthStateManager::sanitizeRedirectPath('//evil.example/phish'));
        $this->assertNull(OAuthStateManager::sanitizeRedirectPath('/\\evil.example'));
        $this->assertNull(OAuthStateManager::sanitizeRedirectPath("/dashboard\r\nLocation: https://evil.test"));
        $this->assertNull(OAuthStateManager::sanitizeRedirectPath(''));
    }

    public function testThrowsRuntimeExceptionWhenNoSecretIsConfigured(): void
    {
        $this->withCleanSecretEnv(function (): void {
            $this->expectException(\RuntimeException::class);
            new OAuthStateManager();
        });
    }

    public function testAcceptsJwtTokenAsFallbackSigningSecret(): void
    {
        $this->withCleanSecretEnv(function (): void {
            $_ENV['JWT_TOKEN'] = 'jwt-token-fallback-secret-32-chars';
            $manager = new OAuthStateManager();
            $issued = $manager->issue('google', now: 1_700_000_000);
            $consumed = $manager->validateAndConsume($issued['state'], 'google', now: 1_700_000_010);

            $this->assertSame('google', $consumed['provider']);
        });
    }

    private function withCleanSecretEnv(callable $callback): void
    {
        $keys = ['JWT_KEY', 'JWT_TOKEN', 'JWT_SECRET', 'APP_SECRET', 'APP_KEY'];
        $backupEnv = [];
        $backupGetEnv = [];

        foreach ($keys as $key) {
            $hadEnv = array_key_exists($key, $_ENV);
            $backupEnv[$key] = $hadEnv ? $_ENV[$key] : null;
            $backupGetEnv[$key] = getenv($key);

            unset($_ENV[$key]);
            putenv($key);
        }

        try {
            $callback();
        } finally {
            foreach ($keys as $key) {
                if ($backupEnv[$key] !== null) {
                    $_ENV[$key] = $backupEnv[$key];
                } else {
                    unset($_ENV[$key]);
                }

                if ($backupGetEnv[$key] !== false) {
                    putenv($key . '=' . $backupGetEnv[$key]);
                } else {
                    putenv($key);
                }
            }
        }
    }

    public function testPrunesExpiredConsumedMarkersAndRetainsFreshOnes(): void
    {
        $dir = rtrim(sys_get_temp_dir(), '/\\') . '/shared_lib_oauth_consumed';
        if (!is_dir($dir)) {
            mkdir($dir, 0700, true);
        }

        $now = time();
        $stale = $dir . '/' . hash('sha256', 'gc-stale-' . bin2hex(random_bytes(8))) . '.used';
        $fresh = $dir . '/' . hash('sha256', 'gc-fresh-' . bin2hex(random_bytes(8))) . '.used';

        file_put_contents($stale, (string) ($now - 950));
        file_put_contents($fresh, (string) ($now - 100));
        touch($stale, $now - 950);
        touch($fresh, $now - 100);

        try {
            $manager = new OAuthStateManager('test-secret-key-32-chars-minimum', 600);
            $method = new \ReflectionMethod(OAuthStateManager::class, 'pruneConsumedMarkers');
            $method->invoke($manager, $now);

            $this->assertFileDoesNotExist($stale);
            $this->assertFileExists($fresh);
        } finally {
            @unlink($stale);
            @unlink($fresh);
        }
    }
}
