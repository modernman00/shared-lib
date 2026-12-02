<?php

declare(strict_types=1);

namespace Tests;

use PDO;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use Src\Auth\BaseAdminAuthController;
use Src\Db;

final class TestableAdminAuthController extends BaseAdminAuthController
{
    public string $lastResetUrl = '';

    protected function getAppName(): string
    {
        return 'TestApp Admin';
    }

    protected function getDashboardUrl(): string
    {
        return '/manager_url/dashboard';
    }

    protected function getClientIp(): string
    {
        return '127.0.0.1';
    }

    protected function generateFingerprint(string $ip, string $userAgent): string
    {
        return hash_hmac('sha256', $ip . '|' . $userAgent, 'test-secret-key');
    }

    protected function getAdminTableName(): string
    {
        return 'account';
    }

    protected function getAdminColumnMap(): array
    {
        return [
            'id'                     => 'id',
            'email'                  => 'email',
            'password'               => 'password',
            'firstName'              => 'firstName',
            'lastName'               => 'lastName',
            'type'                   => 'type',
            'status'                 => 'status',
            'totp_enabled'           => 'totp_enabled',
            'totp_secret'            => 'totp_secret',
            'totp_last_used_step'    => 'totp_last_used_step',
            'reset_token'            => 'reset_token',
            'reset_token_expires_at' => 'reset_token_expires_at',
        ];
    }

    protected function dispatchPasswordResetEmail(string $email, string $resetUrl, string $displayName): void
    {
        $this->lastResetUrl = $resetUrl;
        parent::dispatchPasswordResetEmail($email, $resetUrl, $displayName);
    }
}

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class BaseAdminAuthFlowTest extends TestCase
{
    private PDO $pdo;

    protected function setUp(): void
    {
        parent::setUp();
        if (!defined('TESTING_ENV')) {
            define('TESTING_ENV', true);
        }

        $_ENV['APP_ENV'] = 'testing';
        $_ENV['APP_URL'] = 'https://myfamilyplatform.test';
        $_ENV['ADMIN_SECRET_PATH'] = '/manager_url';
        $_ENV['ADMIN_ALLOWED_IPS'] = '';
        $_ENV['ADMIN_TOTP_REQUIRED'] = 'true';
        $_SERVER['HTTP_USER_AGENT'] = 'PHPUnit-AdminAuthTest/1.0';
        $_SERVER['REMOTE_ADDR'] = '127.0.0.1';

        $_SESSION = [];
        $_POST = [];
        $_GET = [];
        $_COOKIE = [];
        $GLOBALS['__testView'] = null;
        $GLOBALS['__testRedirect'] = null;
        $GLOBALS['__testMail'] = [];

        $this->pdo = new PDO('sqlite::memory:');
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);

        $this->pdo->exec('
            CREATE TABLE account (
                no INTEGER PRIMARY KEY AUTOINCREMENT,
                id TEXT NOT NULL,
                email TEXT NOT NULL,
                password TEXT NOT NULL,
                firstName TEXT,
                lastName TEXT,
                type TEXT NOT NULL,
                status TEXT NOT NULL DEFAULT "active",
                totp_enabled INTEGER NOT NULL DEFAULT 0,
                totp_secret TEXT,
                totp_last_used_step INTEGER DEFAULT 0,
                reset_token TEXT,
                reset_token_expires_at TEXT
            )
        ');

        $this->pdo->exec('
            CREATE TABLE admin_login_attempts (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                email TEXT NOT NULL,
                ip_address TEXT NOT NULL,
                attempt_count INTEGER NOT NULL DEFAULT 0,
                locked_until TEXT,
                last_attempt_at TEXT
            )
        ');

        Db::setMockConnection($this->pdo);
    }

    protected function tearDown(): void
    {
        Db::clearMockConnection();
        parent::tearDown();
    }

    public function testShowLoginPopsAndPassesFlashMessages(): void
    {
        $_SESSION['formError'] = 'Invalid super admin credentials.';
        $_SESSION['formSuccess'] = 'Password reset complete.';

        $controller = new TestableAdminAuthController();
        $controller->showLogin();

        $this->assertSame('admin.auth.login', $GLOBALS['__testView']['path'] ?? null);
        $this->assertSame('Invalid super admin credentials.', $GLOBALS['__testView']['data']['formError'] ?? null);
        $this->assertSame('Password reset complete.', $GLOBALS['__testView']['data']['formSuccess'] ?? null);
        $this->assertArrayNotHasKey('formError', $_SESSION);
        $this->assertArrayNotHasKey('formSuccess', $_SESSION);
    }

    public function testShowForgotPasswordAndResetPasswordPopFlashMessages(): void
    {
        $controller = new TestableAdminAuthController();

        $_SESSION['formError'] = 'Please enter a valid admin email address.';
        $controller->showForgotPassword();
        $this->assertSame('admin.auth.forgotPassword', $GLOBALS['__testView']['path'] ?? null);
        $this->assertSame('Please enter a valid admin email address.', $GLOBALS['__testView']['data']['formError'] ?? null);
        $this->assertArrayNotHasKey('formError', $_SESSION);

        $_SESSION['formSuccess'] = 'Token verified.';
        $_GET = ['token' => 'abc123', 'email' => 'admin@example.com'];
        $controller->showResetPassword();
        $this->assertSame('admin.auth.resetPassword', $GLOBALS['__testView']['path'] ?? null);
        $this->assertSame('Token verified.', $GLOBALS['__testView']['data']['formSuccess'] ?? null);
        $this->assertSame('abc123', $GLOBALS['__testView']['data']['token'] ?? null);
        $this->assertSame('admin@example.com', $GLOBALS['__testView']['data']['email'] ?? null);
        $this->assertArrayNotHasKey('formSuccess', $_SESSION);
    }

    public function testMemberRehydratedSessionDoesNotTrapShowLoginIn2fa(): void
    {
        // Simulate BaseController::rehydrateSession() for a member JWT whose account also has type='super_admin'
        $_SESSION['id'] = '318422WALLY';
        $_SESSION['auth'] = [
            'identifyCust' => '318422WALLY',
            'email'        => 'admin@example.com',
            'flow'         => 'authenticated',
            'type'         => 'super_admin',
        ];

        $controller = new TestableAdminAuthController();
        $controller->showLogin();

        $this->assertNull($GLOBALS['__testRedirect'], 'Member-rehydrated session must not redirect away from admin login.');
        $this->assertSame('admin.auth.login', $GLOBALS['__testView']['path'] ?? null);

        $controller->show2fa();
        $this->assertSame('/manager_url/login', $GLOBALS['__testRedirect']);
    }

    public function testLoginPrioritisesSuperAdminRowOverDuplicateNonAdminRowAndBindsFingerprint(): void
    {
        $memberHash = password_hash('MemberPass123!', PASSWORD_BCRYPT);
        $adminHash = password_hash('AdminSecret123!', PASSWORD_BCRYPT);

        // Insert a regular member row first with the same email, then the super_admin row
        $stmt = $this->pdo->prepare(
            'INSERT INTO account (id, email, password, firstName, lastName, type, status, totp_enabled) VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute(['MEM_1', 'dual@example.com', $memberHash, 'Member', 'Row', 'user', 'active', 0]);
        $stmt->execute(['ADM_1', 'dual@example.com', $adminHash, 'Wale', 'Admin', 'super_admin', 'active', 0]);

        $_POST = [
            'email'    => 'DUAL@example.com',
            'password' => 'AdminSecret123!',
        ];

        $controller = new TestableAdminAuthController();
        $controller->login();

        $this->assertSame('/manager_url/2fa/setup', $GLOBALS['__testRedirect']);
        $this->assertSame('ADM_1', $_SESSION['auth']['id'] ?? null);
        $this->assertTrue($_SESSION['auth']['admin_portal'] ?? false);
        $this->assertFalse($_SESSION['auth']['2fa_passed'] ?? true);
        $this->assertNotEmpty($_SESSION['admin_fingerprint'] ?? '');
        $this->assertArrayHasKey('admin_login_at', $_SESSION);

        // With ADMIN_TOTP_REQUIRED=false and totp_enabled=0, login completes straight to dashboard
        $_ENV['ADMIN_TOTP_REQUIRED'] = 'false';
        $GLOBALS['__testRedirect'] = null;
        $_SESSION = [];
        $controller->login();
        $this->assertSame('/manager_url/dashboard', $GLOBALS['__testRedirect']);
        $this->assertTrue($_SESSION['auth']['2fa_passed'] ?? false);
    }

    public function testSendResetLinkStoresHashedTokenAndDispatchesEmail(): void
    {
        $stmt = $this->pdo->prepare(
            'INSERT INTO account (id, email, password, firstName, lastName, type, status) VALUES (?, ?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute(['ADM_42', 'boss@example.com', password_hash('OldPass123!', PASSWORD_BCRYPT), 'Wale', 'Olaogun', 'super_admin', 'active']);

        $_POST = ['email' => 'BOSS@example.com'];

        $controller = new TestableAdminAuthController();
        $controller->sendResetLink();

        $this->assertSame('/manager_url/forgot-password', $GLOBALS['__testRedirect']);
        $this->assertNotEmpty($_SESSION['formSuccess'] ?? '');
        $this->assertNotEmpty($controller->lastResetUrl);
        $this->assertStringStartsWith('https://myfamilyplatform.test/manager_url/reset-password?token=', $controller->lastResetUrl);

        parse_str((string) parse_url($controller->lastResetUrl, PHP_URL_QUERY), $query);
        $rawToken = (string) ($query['token'] ?? '');
        $this->assertNotSame('', $rawToken);
        $this->assertSame('boss@example.com', $query['email'] ?? null);

        $row = $this->pdo->query("SELECT reset_token, reset_token_expires_at FROM account WHERE id = 'ADM_42'")->fetch();
        $this->assertIsArray($row);
        $this->assertNotSame($rawToken, $row['reset_token'], 'Reset token must be hashed in storage.');
        $this->assertSame(hash('sha256', $rawToken), $row['reset_token']);
        $this->assertNotEmpty($row['reset_token_expires_at']);

        $this->assertCount(1, $GLOBALS['__testMail']);
        $this->assertSame('boss@example.com', $GLOBALS['__testMail'][0]['to']);
        $this->assertStringContainsString('Password Reset', (string) $GLOBALS['__testMail'][0]['subject']);
    }

    public function testSendResetLinkDoesNotSendEmailForNonSuperAdminOrUnknownEmail(): void
    {
        $stmt = $this->pdo->prepare(
            'INSERT INTO account (id, email, password, type, status) VALUES (?, ?, ?, ?, ?)'
        );
        $stmt->execute(['MEM_9', 'member@example.com', password_hash('Secret123!', PASSWORD_BCRYPT), 'user', 'active']);

        $controller = new TestableAdminAuthController();

        $_POST = ['email' => 'member@example.com'];
        $controller->sendResetLink();
        $this->assertSame('/manager_url/forgot-password', $GLOBALS['__testRedirect']);
        $this->assertNotEmpty($_SESSION['formSuccess'] ?? '');
        $this->assertCount(0, $GLOBALS['__testMail']);
        $this->assertNull($this->pdo->query("SELECT reset_token FROM account WHERE id = 'MEM_9'")->fetchColumn());

        $_POST = ['email' => 'unknown@example.com'];
        $controller->sendResetLink();
        $this->assertCount(0, $GLOBALS['__testMail']);
    }

    public function testUpdatePasswordAcceptsPasswordConfirmationAndClearsLockout(): void
    {
        $rawToken = bin2hex(random_bytes(32));
        $tokenHash = hash('sha256', $rawToken);
        $expiresAt = date('Y-m-d H:i:s', time() + 1800);

        $this->pdo->prepare(
            'INSERT INTO account (id, email, password, type, status, reset_token, reset_token_expires_at) VALUES (?, ?, ?, ?, ?, ?, ?)'
        )->execute([
            'ADM_77',
            'recover@example.com',
            password_hash('OldPassword123!', PASSWORD_BCRYPT),
            'super_admin',
            'active',
            $tokenHash,
            $expiresAt,
        ]);

        $this->pdo->prepare(
            'INSERT INTO admin_login_attempts (email, ip_address, attempt_count, locked_until) VALUES (?, ?, ?, ?)'
        )->execute(['recover@example.com', '127.0.0.1', 3, date('Y-m-d H:i:s', time() + 900)]);

        $_POST = [
            'token'                 => $rawToken,
            'email'                 => 'recover@example.com',
            'password'              => 'NewStrongPass999!',
            'password_confirmation' => 'NewStrongPass999!',
        ];

        $controller = new TestableAdminAuthController();
        $controller->updatePassword();

        $this->assertSame('/manager_url/login', $GLOBALS['__testRedirect']);
        $this->assertNotEmpty($_SESSION['formSuccess'] ?? '');

        $updated = $this->pdo->query("SELECT password, reset_token, reset_token_expires_at FROM account WHERE id = 'ADM_77'")->fetch();
        $this->assertTrue(password_verify('NewStrongPass999!', (string) ($updated['password'] ?? '')));
        $this->assertNull($updated['reset_token']);
        $this->assertNull($updated['reset_token_expires_at']);

        $lockoutCount = (int) $this->pdo->query("SELECT COUNT(*) FROM admin_login_attempts WHERE email = 'recover@example.com'")->fetchColumn();
        $this->assertSame(0, $lockoutCount, 'Password reset should clear prior login lockout attempts.');
    }

    public function testUpdatePasswordRejectsExpiredOrInvalidTokenAndMismatchedPasswords(): void
    {
        $rawToken = bin2hex(random_bytes(32));
        $oldHash = password_hash('OriginalPass123!', PASSWORD_BCRYPT);

        $this->pdo->prepare(
            'INSERT INTO account (id, email, password, type, status, reset_token, reset_token_expires_at) VALUES (?, ?, ?, ?, ?, ?, ?)'
        )->execute([
            'ADM_88',
            'expired@example.com',
            $oldHash,
            'super_admin',
            'active',
            hash('sha256', $rawToken),
            date('Y-m-d H:i:s', time() - 60),
        ]);

        $controller = new TestableAdminAuthController();

        // 1. Mismatched password confirmation
        $_POST = [
            'token'            => $rawToken,
            'email'            => 'expired@example.com',
            'password'         => 'NewPass123!',
            'password_confirm' => 'Different123!',
        ];
        $controller->updatePassword();
        $this->assertStringContainsString('/manager_url/reset-password?', (string) $GLOBALS['__testRedirect']);
        $this->assertSame('Passwords do not match.', $_SESSION['formError'] ?? null);

        // 2. Expired token
        $_SESSION = [];
        $_POST = [
            'token'            => $rawToken,
            'email'            => 'expired@example.com',
            'password'         => 'NewPass123!',
            'password_confirm' => 'NewPass123!',
        ];
        $controller->updatePassword();
        $this->assertSame('/manager_url/forgot-password', $GLOBALS['__testRedirect']);
        $this->assertSame('Invalid or expired password reset token.', $_SESSION['formError'] ?? null);

        // 3. Wrong token
        $this->pdo->exec("UPDATE account SET reset_token_expires_at = '" . date('Y-m-d H:i:s', time() + 600) . "' WHERE id = 'ADM_88'");
        $_SESSION = [];
        $_POST['token'] = bin2hex(random_bytes(32));
        $controller->updatePassword();
        $this->assertSame('/manager_url/forgot-password', $GLOBALS['__testRedirect']);
        $this->assertSame('Invalid or expired password reset token.', $_SESSION['formError'] ?? null);

        $storedHash = (string) $this->pdo->query("SELECT password FROM account WHERE id = 'ADM_88'")->fetchColumn();
        $this->assertSame($oldHash, $storedHash);
    }
}
