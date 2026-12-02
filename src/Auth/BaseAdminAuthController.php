<?php

declare(strict_types=1);

namespace Src\Auth;

use Src\Db;
use Src\AuditLogger;

abstract class BaseAdminAuthController
{
    abstract protected function getAppName(): string;
    abstract protected function getDashboardUrl(): string;
    abstract protected function getClientIp(): string;
    abstract protected function generateFingerprint(string $ip, string $userAgent): string;
    abstract protected function getAdminTableName(): string;
    abstract protected function getAdminColumnMap(): array;

    public const TRUSTED_2FA_COOKIE_NAME = 'admin_2fa_trust';
    public const DEFAULT_2FA_LIFETIME = 604800; // 7 days in seconds

    public static function get2faTrustCookieName(): string
    {
        return (string) ($_ENV['ADMIN_2FA_COOKIE_NAME'] ?? getenv('ADMIN_2FA_COOKIE_NAME') ?: self::TRUSTED_2FA_COOKIE_NAME);
    }

    public static function get2faTrustLifetime(): int
    {
        $days = (int) ($_ENV['ADMIN_2FA_LIFETIME_DAYS'] ?? getenv('ADMIN_2FA_LIFETIME_DAYS') ?: 7);
        if ($days <= 0) {
            $days = 7;
        }
        return $days * 86400;
    }

    /**
     * Issues a cryptographically signed 7-day Trusted Device cookie upon successful TOTP verification.
     */
    public static function issue2faTrustCookie(string|int $adminId, string $email): void
    {
        $lifetime = self::get2faTrustLifetime();
        $expires = time() + $lifetime;
        $userAgent = (string) ($_SERVER['HTTP_USER_AGENT'] ?? 'Unknown');
        $deviceHash = hash('sha256', $userAgent);

        $payload = [
            'id'          => (string) $adminId,
            'email'       => strtolower(trim($email)),
            'iat'         => time(),
            'exp'         => $expires,
            'device_hash' => $deviceHash,
            'nonce'       => bin2hex(random_bytes(16)),
        ];

        $jsonPayload = json_encode($payload, JSON_UNESCAPED_SLASHES);
        if ($jsonPayload === false) {
            return;
        }

        $secretKey = (string) ($_ENV['APP_KEY'] ?? getenv('APP_KEY') ?: 'zero-trust-admin-salt');
        $signature = hash_hmac('sha256', $jsonPayload, $secretKey);
        $token = rtrim(strtr(base64_encode($jsonPayload), '+/', '-_'), '=') . '.' . $signature;

        $isProd = ($_ENV['APP_ENV'] ?? 'production') === 'production';
        $isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ||
                   (isset($_SERVER['HTTP_X_FORWARDED_PROTO']) && $_SERVER['HTTP_X_FORWARDED_PROTO'] === 'https');
        $secure = $isHttps || $isProd;

        $cookieOptions = [
            'expires'  => $expires,
            'path'     => '/',
            'secure'   => $secure,
            'httponly' => true,
            'samesite' => 'Lax',
        ];

        if (!empty($_ENV['COOKIE_DOMAIN'])) {
            $cookieOptions['domain'] = (string) $_ENV['COOKIE_DOMAIN'];
        }

        setcookie(self::get2faTrustCookieName(), $token, $cookieOptions);
        $_COOKIE[self::get2faTrustCookieName()] = $token;
    }

    /**
     * Verifies the cryptographic 7-day Trusted Device cookie.
     */
    public static function verify2faTrustCookie(string|int $adminId, string $email): bool
    {
        $cookieName = self::get2faTrustCookieName();
        $token = (string) ($_COOKIE[$cookieName] ?? '');
        if ($token === '' || !str_contains($token, '.')) {
            return false;
        }

        [$encodedPayload, $signature] = explode('.', $token, 2);
        $jsonPayload = base64_decode(strtr($encodedPayload, '-_', '+/'), true);
        if ($jsonPayload === false || $jsonPayload === '') {
            return false;
        }

        $secretKey = (string) ($_ENV['APP_KEY'] ?? getenv('APP_KEY') ?: 'zero-trust-admin-salt');
        $expectedSignature = hash_hmac('sha256', $jsonPayload, $secretKey);

        if (!hash_equals($expectedSignature, $signature)) {
            return false;
        }

        /** @var array{id?: string, email?: string, exp?: int, device_hash?: string}|null $payload */
        $payload = json_decode($jsonPayload, true);
        if (!is_array($payload)) {
            return false;
        }

        // 1. Expiration check
        if (empty($payload['exp']) || (int) $payload['exp'] < time()) {
            return false;
        }

        // 2. Identity match
        if (empty($payload['id']) || (string) $payload['id'] !== (string) $adminId) {
            return false;
        }

        if (empty($payload['email']) || strtolower((string) $payload['email']) !== strtolower(trim($email))) {
            return false;
        }

        // 3. Device platform binding check (prevents token exfiltration across different browsers)
        $userAgent = (string) ($_SERVER['HTTP_USER_AGENT'] ?? 'Unknown');
        $currentDeviceHash = hash('sha256', $userAgent);
        if (!empty($payload['device_hash']) && !hash_equals((string) $payload['device_hash'], $currentDeviceHash)) {
            return false;
        }

        return true;
    }

    /**
     * Public helper to check if a trusted device cookie is valid for a given admin.
     */
    public static function checkTrustedDevice(string|int $adminId, string $email): bool
    {
        return self::verify2faTrustCookie($adminId, $email);
    }

    /**
     * Revokes and clears the 7-day Trusted Device cookie.
     */
    public static function clear2faTrustCookie(): void
    {
        $cookieName = self::get2faTrustCookieName();
        $isProd = ($_ENV['APP_ENV'] ?? 'production') === 'production';
        $isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ||
                   (isset($_SERVER['HTTP_X_FORWARDED_PROTO']) && $_SERVER['HTTP_X_FORWARDED_PROTO'] === 'https');
        $secure = $isHttps || $isProd;

        $cookieOptions = [
            'expires'  => time() - 42000,
            'path'     => '/',
            'secure'   => $secure,
            'httponly' => true,
            'samesite' => 'Lax',
        ];

        setcookie($cookieName, '', $cookieOptions);

        if (!empty($_ENV['COOKIE_DOMAIN'])) {
            $cookieOptions['domain'] = (string) $_ENV['COOKIE_DOMAIN'];
            setcookie($cookieName, '', $cookieOptions);
        }

        unset($_COOKIE[$cookieName]);
    }

    /**
     * Cache of inspected table columns keyed by table name.
     *
     * @var array<string, array<int, string>>
     */
    private array $columnCache = [];

    protected function adminUrl(string $path = ''): string
    {
        return \Src\Utility::adminUrl($path);
    }

    /**
     * Build an absolute admin URL for outbound links (e.g. password reset emails).
     */
    protected function buildAbsoluteAdminUrl(string $path = ''): string
    {
        $relative = $this->adminUrl($path);
        $appUrl = trim((string) ($_ENV['APP_URL'] ?? getenv('APP_URL') ?: ''));
        if ($appUrl !== '' && preg_match('#^https?://#i', $appUrl)) {
            return rtrim($appUrl, '/') . $relative;
        }

        $host = trim((string) ($_SERVER['HTTP_HOST'] ?? ''));
        if ($host !== '') {
            $isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ||
                       (isset($_SERVER['HTTP_X_FORWARDED_PROTO']) && $_SERVER['HTTP_X_FORWARDED_PROTO'] === 'https');
            $scheme = $isHttps ? 'https' : 'http';
            return $scheme . '://' . $host . $relative;
        }

        return $relative;
    }

    /**
     * Extract and clear one-time flash messages from the session.
     *
     * @return array{formError: string, formSuccess: string}
     */
    protected function popFlashMessages(): array
    {
        $error = is_string($_SESSION['formError'] ?? null) ? $_SESSION['formError'] : '';
        $success = is_string($_SESSION['formSuccess'] ?? null) ? $_SESSION['formSuccess'] : '';
        unset($_SESSION['formError'], $_SESSION['formSuccess']);

        return [
            'formError'   => $error,
            'formSuccess' => $success,
        ];
    }

    /**
     * True only when the current session was explicitly authenticated through the admin portal.
     * Prevents regular member sessions (e.g. JWT cookie rehydration) from bypassing /login.
     */
    protected function isAdminPortalSession(): bool
    {
        $auth = $_SESSION['auth'] ?? null;
        if (!is_array($auth)) {
            return false;
        }
        if (($auth['type'] ?? '') !== 'super_admin') {
            return false;
        }
        $id = $auth['id'] ?? null;
        if (!is_scalar($id) || (string) $id === '') {
            return false;
        }

        return ($auth['admin_portal'] ?? false) === true || ($auth['2fa_passed'] ?? false) === true;
    }

    /**
     * Sanitise a SQL identifier (table or column name) to alphanumeric + underscore.
     */
    private function cleanIdentifier(string $identifier): string
    {
        return (string) preg_replace('/[^a-zA-Z0-9_]/', '', $identifier);
    }

    /**
     * Cache and return existing columns for a database table to avoid querying missing columns.
     *
     * @return array<int, string>
     */
    private function getExistingTableColumns(string $tableName): array
    {
        if (!isset($this->columnCache[$tableName])) {
            try {
                $db = Db::connect2();
                $cleanTable = $this->cleanIdentifier($tableName);
                if ($db->getAttribute(\PDO::ATTR_DRIVER_NAME) === 'sqlite') {
                    $stmt = $db->query("PRAGMA table_info(`{$cleanTable}`)");
                    $rows = $stmt ? $stmt->fetchAll(\PDO::FETCH_ASSOC) : [];
                    $this->columnCache[$tableName] = array_values(array_filter(array_map(
                        static fn (array $row): string => (string) ($row['name'] ?? ''),
                        $rows
                    )));
                } else {
                    $stmt = $db->query("SHOW COLUMNS FROM `{$cleanTable}`");
                    $this->columnCache[$tableName] = $stmt ? $stmt->fetchAll(\PDO::FETCH_COLUMN) : [];
                }
            } catch (\Throwable) {
                $this->columnCache[$tableName] = [];
            }
        }
        return $this->columnCache[$tableName];
    }

    private function buildAdminSelectQuery(): array
    {
        $columnMap = $this->getAdminColumnMap();
        $tableName = $this->getAdminTableName();
        $existingCols = $this->getExistingTableColumns($tableName);

        $selectParts = [];
        foreach ($columnMap as $alias => $dbColumn) {
            // Defensively skip columns that do not exist in the database table
            if (!empty($existingCols) && !in_array($dbColumn, $existingCols, true)) {
                continue;
            }
            $cleanCol = $this->cleanIdentifier((string) $dbColumn);
            $cleanAlias = $this->cleanIdentifier((string) $alias);
            if ($cleanCol !== '' && $cleanAlias !== '') {
                $selectParts[] = "`{$cleanCol}` AS `{$cleanAlias}`";
            }
        }

        $selectClause = implode(', ', $selectParts);
        $cleanTable = $this->cleanIdentifier($tableName);
        $emailCol = $this->cleanIdentifier((string) ($columnMap['email'] ?? 'email'));
        $typeCol = $this->cleanIdentifier((string) ($columnMap['type'] ?? 'type'));

        $orderBy = '';
        if ($typeCol !== '' && (empty($existingCols) || in_array((string) ($columnMap['type'] ?? 'type'), $existingCols, true))) {
            $orderBy = " ORDER BY (`{$typeCol}` = 'super_admin') DESC";
        }

        $query = "SELECT {$selectClause} FROM `{$cleanTable}` WHERE `{$emailCol}` = ?{$orderBy} LIMIT 1";

        return ['query' => $query, 'columnMap' => $columnMap];
    }

    /**
     * Defensively resolves admin first and last name across heterogeneous schemas.
     * Supports: firstName/lastName, first_name/last_name, combined 'name', or email prefix.
     *
     * @param array<string, mixed> $user
     * @return array{firstName: string, lastName: string}
     */
    private function resolveAdminDisplayName(array $user): array
    {
        // 1. Direct camelCase
        $first = $user['firstName'] ?? null;
        $last  = $user['lastName'] ?? null;

        // 2. Snake case fallback
        if ($first === null && isset($user['first_name'])) {
            $first = (string) $user['first_name'];
            $last  = (string) ($user['last_name'] ?? '');
        }

        // 3. Combined 'name' fallback (e.g. "Alex Morgan")
        if ($first === null && !empty($user['name'])) {
            $parts = explode(' ', trim((string) $user['name']), 2);
            $first = $parts[0] ?? '';
            $last  = $parts[1] ?? '';
        }

        // 4. Email prefix fallback (e.g. "admin" from "admin@domain.com")
        if (empty($first)) {
            $email = (string) ($user['email'] ?? '');
            $parts = explode('@', $email, 2);
            $first = ucfirst($parts[0] ?: 'Admin');
            $last  = '';
        }

        return [
            'firstName' => (string) $first,
            'lastName'  => (string) ($last ?? ''),
        ];
    }

    private function enforceIpFilter(): void
    {
        $allowedIpsRaw = trim((string) ($_ENV['ADMIN_ALLOWED_IPS'] ?? getenv('ADMIN_ALLOWED_IPS') ?: ''));
        if ($allowedIpsRaw === '') {
            return;
        }

        $allowedIps = array_filter(array_map('trim', explode(',', $allowedIpsRaw)));
        $clientIp   = $this->getClientIp();

        if (!in_array($clientIp, $allowedIps, true)) {
            http_response_code(404);
            exit;
        }
    }

    private function logAudit(string $email, string $status): void
    {
        try {
            AuditLogger::log('admin_auth_event', [
                'email'      => $email,
                'ip_address' => $this->getClientIp(),
                'user_agent' => substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 512),
                'status'     => $status,
            ]);
        } catch (\Throwable) {}

        try {
            $db   = Db::connect2();
            $stmt = $db->prepare(
                'INSERT INTO audit_logs (email, ip_address, user_agent, status, created_at)
                 VALUES (?, ?, ?, ?, NOW())'
            );
            $stmt->execute([
                $email,
                $this->getClientIp(),
                substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 512),
                $status,
            ]);
        } catch (\Throwable) {}
    }

    private function getLockoutRemaining(string $email): int
    {
        try {
            $db   = Db::connect2();
            $ip   = $this->getClientIp();
            $stmt = $db->prepare(
                'SELECT locked_until FROM admin_login_attempts
                 WHERE email = ? AND ip_address = ? LIMIT 1'
            );
            $stmt->execute([$email, $ip]);
            $row = $stmt->fetch(\PDO::FETCH_ASSOC);

            if ($row && !empty($row['locked_until'])) {
                $remaining = strtotime((string) $row['locked_until']) - time();
                return $remaining > 0 ? $remaining : 0;
            }
        } catch (\Throwable) {}
        return 0;
    }

    private function recordFailedAttempt(string $email): void
    {
        try {
            $db  = Db::connect2();
            $ip  = $this->getClientIp();
            $max = (int) ($_ENV['ADMIN_MAX_LOGIN_ATTEMPTS'] ?? 3);
            $lockoutSec = (int) ($_ENV['ADMIN_LOCKOUT_SECONDS'] ?? 900);

            $db->prepare(
                'INSERT INTO admin_login_attempts (email, ip_address, attempt_count, last_attempt_at)
                 VALUES (?, ?, 1, NOW())
                 ON DUPLICATE KEY UPDATE
                     attempt_count   = attempt_count + 1,
                     last_attempt_at = NOW(),
                     locked_until    = IF(attempt_count + 1 >= ?, DATE_ADD(NOW(), INTERVAL ? SECOND), locked_until)'
            )->execute([$email, $ip, $max, $lockoutSec]);
        } catch (\Throwable) {}
    }

    private function clearFailedAttempts(string $email): void
    {
        try {
            $db = Db::connect2();
            $ip = $this->getClientIp();
            $db->prepare(
                'DELETE FROM admin_login_attempts WHERE email = ? AND ip_address = ?'
            )->execute([$email, $ip]);
        } catch (\Throwable) {}
    }

    private function recordTotpUsedStep(string $email, string $otp): bool
    {
        $currentStep = (int) floor(time() / 30);

        try {
            $db = Db::connect2();
            $columnMap = $this->getAdminColumnMap();
            $tableName = $this->cleanIdentifier($this->getAdminTableName());
            $stepCol = $this->cleanIdentifier((string) ($columnMap['totp_last_used_step'] ?? 'totp_last_used_step'));
            $emailCol = $this->cleanIdentifier((string) ($columnMap['email'] ?? 'email'));
            $typeCol = $this->cleanIdentifier((string) ($columnMap['type'] ?? 'type'));

            $stmt = $db->prepare(
                "SELECT `{$stepCol}` FROM `{$tableName}` WHERE `{$emailCol}` = ? AND `{$typeCol}` = 'super_admin' LIMIT 1"
            );
            $stmt->execute([$email]);
            $lastStep = $stmt->fetchColumn();

            if ($lastStep !== false && (int) $lastStep >= $currentStep) {
                return false;
            }

            $query = sprintf(
                "UPDATE `%s` SET `%s` = ? WHERE `%s` = ? AND `%s` = 'super_admin'",
                $tableName,
                $stepCol,
                $emailCol,
                $typeCol
            );
            $db->prepare($query)->execute([$currentStep, $email]);
        } catch (\Throwable) {}

        return true;
    }

    public function showLogin(): void
    {
        $this->enforceIpFilter();

        if ($this->isAdminPortalSession()) {
            if (!empty($_SESSION['auth']['2fa_passed'])) {
                redirect($this->getDashboardUrl());
                return;
            }
            if (!empty($_SESSION['auth']['totp_enabled'])) {
                redirect($this->adminUrl('2fa'));
                return;
            }
            redirect($this->adminUrl('2fa/setup'));
            return;
        }

        view('admin.auth.login', array_merge(
            ['adminPrefix' => $this->adminUrl('')],
            $this->popFlashMessages()
        ));
    }

    public function login(): void
    {
        $this->enforceIpFilter();

        $email    = strtolower(trim((string) ($_POST['email'] ?? '')));
        $password = trim((string) ($_POST['password'] ?? ''));

        if (!filter_var($email, FILTER_VALIDATE_EMAIL) || $password === '') {
            $_SESSION['formError'] = 'Please provide a valid email and password.';
            redirect($this->adminUrl('login'));
            return;
        }

        $lockoutRemaining = $this->getLockoutRemaining($email);
        if ($lockoutRemaining > 0) {
            $mins = (int) ceil($lockoutRemaining / 60);
            $_SESSION['formError'] = "Account temporarily locked. Try again in {$mins} " . ($mins === 1 ? 'minute' : 'minutes') . '.';
            redirect($this->adminUrl('login'));
            return;
        }

        $db   = Db::connect2();
        ['query' => $query, 'columnMap' => $columnMap] = $this->buildAdminSelectQuery();
        $stmt = $db->prepare($query);
        $stmt->execute([$email]);
        $user = $stmt->fetch(\PDO::FETCH_ASSOC);

        $passwordHash = (string) ($user['password'] ?? '');
        $passwordValid = !empty($passwordHash) && password_verify($password, $passwordHash);

        if (!$user || !$passwordValid) {
            $this->recordFailedAttempt($email);
            $this->logAudit($email, 'Failed super admin login attempt');
            $_SESSION['formError'] = 'Invalid super admin credentials.';
            redirect($this->adminUrl('login'));
            return;
        }

        if (($user['type'] ?? '') !== 'super_admin') {
            $this->logAudit($email, 'Unauthorized admin portal access attempt');
            $_SESSION['formError'] = 'Access restricted to Super Admin accounts.';
            redirect($this->adminUrl('login'));
            return;
        }

        if (($user['status'] ?? '') === 'suspended') {
            $this->logAudit($email, 'Suspended admin account login attempt');
            $_SESSION['formError'] = 'This admin account has been suspended.';
            redirect($this->adminUrl('login'));
            return;
        }

        $this->clearFailedAttempts($email);
        if (session_status() === PHP_SESSION_ACTIVE && !headers_sent()) {
            session_regenerate_id(true);
        }

        $names = $this->resolveAdminDisplayName($user);
        $totpRequired = filter_var($_ENV['ADMIN_TOTP_REQUIRED'] ?? true, FILTER_VALIDATE_BOOLEAN);
        $totpEnabled  = !empty($user['totp_enabled']) && !empty($user['totp_secret']);
        $fingerprint  = $this->generateFingerprint(
            $this->getClientIp(),
            (string) ($_SERVER['HTTP_USER_AGENT'] ?? '')
        );

        $_SESSION['id'] = (string) $user['id'];
        $_SESSION['admin_fingerprint'] = $fingerprint;
        $_SESSION['admin_login_at'] = time();
        $_SESSION['auth'] = [
            'id'           => (string) $user['id'],
            'identifyCust' => (string) $user['id'],
            'email'        => (string) $user['email'],
            'firstName'    => $names['firstName'],
            'lastName'     => $names['lastName'],
            'type'         => 'super_admin',
            'admin_portal' => true,
            'totp_enabled' => $totpEnabled,
            '2fa_passed'   => false,
            'fingerprint'  => $fingerprint,
        ];

        if (!$totpRequired && !$totpEnabled) {
            $_SESSION['auth']['2fa_passed'] = true;
            $this->logAudit($email, 'Super admin login successful (2FA bypass)');
            redirect($this->getDashboardUrl());
            return;
        }

        if (!$totpEnabled) {
            $this->logAudit($email, 'Super admin login successful — 2FA pairing required');
            redirect($this->adminUrl('2fa/setup'));
            return;
        }

        if (self::verify2faTrustCookie((string) $user['id'], $email)) {
            $_SESSION['auth']['2fa_passed'] = true;
            $this->logAudit($email, 'Super admin login passed 2FA via 7-day trusted device token');
            redirect($this->getDashboardUrl());
            return;
        }

        $this->logAudit($email, 'Super admin login step 1 passed — 2FA challenge required');
        redirect($this->adminUrl('2fa'));
    }

    public function show2faSetup(): void
    {
        $this->enforceIpFilter();

        if (!$this->isAdminPortalSession()) {
            redirect($this->adminUrl('login'));
            return;
        }

        $email = (string) ($_SESSION['auth']['email'] ?? '');
        try {
            $db   = Db::connect2();
            $columnMap = $this->getAdminColumnMap();
            $tableName = $this->cleanIdentifier($this->getAdminTableName());
            $totpEnabledCol = $this->cleanIdentifier((string) ($columnMap['totp_enabled'] ?? 'totp_enabled'));
            $emailCol = $this->cleanIdentifier((string) ($columnMap['email'] ?? 'email'));
            $typeCol = $this->cleanIdentifier((string) ($columnMap['type'] ?? 'type'));

            $stmt = $db->prepare(
                "SELECT `{$totpEnabledCol}` FROM `{$tableName}` WHERE `{$emailCol}` = ? AND `{$typeCol}` = 'super_admin' LIMIT 1"
            );
            $stmt->execute([$email]);
            if ((bool) $stmt->fetchColumn()) {
                $_SESSION['auth']['totp_enabled'] = true;
                $_SESSION['formError'] = 'Google Authenticator is already configured for this account. Contact support to re-pair.';
                redirect($this->adminUrl('2fa'));
                return;
            }
        } catch (\Throwable) {}

        if (empty($_SESSION['auth']['temp_totp_secret'])) {
            $_SESSION['auth']['temp_totp_secret'] = TotpService::generateSecret();
        }

        $secret          = $_SESSION['auth']['temp_totp_secret'];
        $provisioningUri = TotpService::getProvisioningUri($email, $secret, $this->getAppName());
        $qrCodeSvg       = TotpService::getQrCodeDataUri($provisioningUri);

        view('admin.auth.twoFactorSetup', array_merge([
            'secret'      => $secret,
            'qrCodeSvg'   => $qrCodeSvg,
            'adminPrefix' => $this->adminUrl(''),
        ], $this->popFlashMessages()));
    }

    public function save2faSetup(): void
    {
        $this->enforceIpFilter();

        if (!$this->isAdminPortalSession()) {
            redirect($this->adminUrl('login'));
            return;
        }

        $otp    = trim((string) ($_POST['otp'] ?? ''));
        $secret = (string) ($_SESSION['auth']['temp_totp_secret'] ?? '');
        $email  = (string) ($_SESSION['auth']['email'] ?? '');

        if ($secret === '' || !TotpService::verifyCode($secret, $otp)) {
            $_SESSION['formError'] = 'Invalid 6-digit Google Authenticator code. Please try again.';
            redirect($this->adminUrl('2fa/setup'));
            return;
        }

        if (!$this->recordTotpUsedStep($email, $otp)) {
            $_SESSION['formError'] = 'This code has already been used. Wait for the next 30-second code.';
            redirect($this->adminUrl('2fa/setup'));
            return;
        }

        $db = Db::connect2();
        $columnMap = $this->getAdminColumnMap();
        $tableName = $this->cleanIdentifier($this->getAdminTableName());
        $totpSecretCol = $this->cleanIdentifier((string) ($columnMap['totp_secret'] ?? 'totp_secret'));
        $totpEnabledCol = $this->cleanIdentifier((string) ($columnMap['totp_enabled'] ?? 'totp_enabled'));
        $emailCol = $this->cleanIdentifier((string) ($columnMap['email'] ?? 'email'));
        $typeCol = $this->cleanIdentifier((string) ($columnMap['type'] ?? 'type'));

        $db->prepare(
            sprintf(
                "UPDATE `%s` SET `%s` = ?, `%s` = 1 WHERE `%s` = ? AND `%s` = 'super_admin'",
                $tableName,
                $totpSecretCol,
                $totpEnabledCol,
                $emailCol,
                $typeCol
            )
        )->execute([$secret, $email]);

        unset($_SESSION['auth']['temp_totp_secret']);
        $userId = (string) ($_SESSION['auth']['id'] ?? '');
        if ($userId !== '') {
            self::issue2faTrustCookie($userId, $email);
        }
        $_SESSION['auth']['totp_enabled'] = true;
        $_SESSION['auth']['2fa_passed'] = true;

        $this->logAudit($email, 'Super admin enabled and verified Google Authenticator 2FA (7-day device trust enabled)');
        $_SESSION['formSuccess'] = 'Google Authenticator 2FA successfully paired and enabled!';
        redirect($this->getDashboardUrl());
    }

    public function show2fa(): void
    {
        $this->enforceIpFilter();

        if (!$this->isAdminPortalSession()) {
            redirect($this->adminUrl('login'));
            return;
        }

        if (!empty($_SESSION['auth']['2fa_passed'])) {
            redirect($this->getDashboardUrl());
            return;
        }

        $email = (string) ($_SESSION['auth']['email'] ?? '');
        $userId = (string) ($_SESSION['auth']['id'] ?? '');

        try {
            $db = Db::connect2();
            $columnMap = $this->getAdminColumnMap();
            $tableName = $this->cleanIdentifier($this->getAdminTableName());
            $totpEnabledCol = $this->cleanIdentifier((string) ($columnMap['totp_enabled'] ?? 'totp_enabled'));
            $totpSecretCol = $this->cleanIdentifier((string) ($columnMap['totp_secret'] ?? 'totp_secret'));
            $emailCol = $this->cleanIdentifier((string) ($columnMap['email'] ?? 'email'));
            $typeCol = $this->cleanIdentifier((string) ($columnMap['type'] ?? 'type'));

            $stmt = $db->prepare(
                "SELECT `{$totpEnabledCol}` AS totp_enabled, `{$totpSecretCol}` AS totp_secret
                 FROM `{$tableName}` WHERE `{$emailCol}` = ? AND `{$typeCol}` = 'super_admin' LIMIT 1"
            );
            $stmt->execute([$email]);
            $totpRow = $stmt->fetch(\PDO::FETCH_ASSOC);
            if ($totpRow && (empty($totpRow['totp_enabled']) || empty($totpRow['totp_secret']))) {
                $_SESSION['auth']['totp_enabled'] = false;
                redirect($this->adminUrl('2fa/setup'));
                return;
            }
        } catch (\Throwable) {}

        if ($email !== '' && $userId !== '' && self::verify2faTrustCookie($userId, $email)) {
            $_SESSION['auth']['2fa_passed'] = true;
            $this->logAudit($email, 'Passed TOTP 2FA via 7-day trusted device token');
            redirect($this->getDashboardUrl());
            return;
        }

        view('admin.auth.twoFactor', array_merge(
            ['adminPrefix' => $this->adminUrl('')],
            $this->popFlashMessages()
        ));
    }

    public function verify2fa(): void
    {
        $this->enforceIpFilter();

        if (!$this->isAdminPortalSession()) {
            redirect($this->adminUrl('login'));
            return;
        }

        $otp   = trim((string) ($_POST['otp'] ?? ''));
        $email = (string) ($_SESSION['auth']['email'] ?? '');

        $db   = Db::connect2();
        $columnMap = $this->getAdminColumnMap();
        $tableName = $this->cleanIdentifier($this->getAdminTableName());
        $totpSecretCol = $this->cleanIdentifier((string) ($columnMap['totp_secret'] ?? 'totp_secret'));
        $emailCol = $this->cleanIdentifier((string) ($columnMap['email'] ?? 'email'));
        $typeCol = $this->cleanIdentifier((string) ($columnMap['type'] ?? 'type'));

        $stmt = $db->prepare(
            "SELECT `{$totpSecretCol}` FROM `{$tableName}` WHERE `{$emailCol}` = ? AND `{$typeCol}` = 'super_admin' LIMIT 1"
        );
        $stmt->execute([$email]);
        $secret = $stmt->fetchColumn();

        if ($secret === false || $secret === '' || !TotpService::verifyCode((string) $secret, $otp)) {
            $this->logAudit($email, 'Failed TOTP 2FA code verification');
            $_SESSION['formError'] = 'Invalid Google Authenticator code.';
            redirect($this->adminUrl('2fa'));
            return;
        }

        if (!$this->recordTotpUsedStep($email, $otp)) {
            $this->logAudit($email, 'TOTP replay attack blocked');
            $_SESSION['formError'] = 'This code has already been used. Wait for the next 30-second code.';
            redirect($this->adminUrl('2fa'));
            return;
        }

        $rememberDevice = !isset($_POST['remember_device']) || filter_var($_POST['remember_device'], FILTER_VALIDATE_BOOLEAN);
        $userId = (string) ($_SESSION['auth']['id'] ?? '');
        if ($rememberDevice && $userId !== '') {
            self::issue2faTrustCookie($userId, $email);
        }

        $_SESSION['auth']['2fa_passed'] = true;
        $this->logAudit($email, 'Passed TOTP 2FA challenge' . ($rememberDevice ? ' (7-day device trust enabled)' : ''));
        redirect($this->getDashboardUrl());
    }

    public function showForgotPassword(): void
    {
        $this->enforceIpFilter();
        view('admin.auth.forgotPassword', array_merge(
            ['adminPrefix' => $this->adminUrl('')],
            $this->popFlashMessages()
        ));
    }

    public function sendResetLink(): void
    {
        $this->enforceIpFilter();

        $email = strtolower(trim((string) ($_POST['email'] ?? '')));
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $_SESSION['formError'] = 'Please enter a valid admin email address.';
            redirect($this->adminUrl('forgot-password'));
            return;
        }

        try {
            \Src\Limiter::limit('admin_forgot:' . $this->getClientIp(), 'login');
        } catch (\Throwable) {
            $_SESSION['formError'] = 'Too many password reset requests. Please wait a few minutes and try again.';
            redirect($this->adminUrl('forgot-password'));
            return;
        }

        $db   = Db::connect2();
        $columnMap = $this->getAdminColumnMap();
        $tableName = $this->cleanIdentifier($this->getAdminTableName());
        $existingCols = $this->getExistingTableColumns($tableName);

        $idCol = $this->cleanIdentifier((string) ($columnMap['id'] ?? 'id'));
        $emailCol = $this->cleanIdentifier((string) ($columnMap['email'] ?? 'email'));
        $typeCol = $this->cleanIdentifier((string) ($columnMap['type'] ?? 'type'));
        $resetTokenCol = $this->cleanIdentifier((string) ($columnMap['reset_token'] ?? 'reset_token'));
        $resetExpiresCol = $this->cleanIdentifier((string) ($columnMap['reset_token_expires_at'] ?? 'reset_token_expires_at'));

        if ($existingCols !== [] && (!in_array($resetTokenCol, $existingCols, true) || !in_array($resetExpiresCol, $existingCols, true))) {
            error_log("[AdminAuth] Missing password reset columns on table {$tableName}");
            $_SESSION['formError'] = 'Password recovery is not configured for this environment. Please contact support.';
            redirect($this->adminUrl('forgot-password'));
            return;
        }

        $selectParts = [
            "`{$idCol}` AS `id`",
            "`{$emailCol}` AS `email`",
            "`{$typeCol}` AS `type`",
        ];
        foreach (['firstName', 'lastName', 'first_name', 'last_name', 'name'] as $nameAlias) {
            if (!isset($columnMap[$nameAlias])) {
                continue;
            }
            $nameCol = $this->cleanIdentifier((string) $columnMap[$nameAlias]);
            if ($nameCol !== '' && ($existingCols === [] || in_array($nameCol, $existingCols, true))) {
                $selectParts[] = "`{$nameCol}` AS `{$nameAlias}`";
            }
        }
        $selectClause = implode(', ', $selectParts);

        $stmt = $db->prepare(
            "SELECT {$selectClause} FROM `{$tableName}` WHERE `{$emailCol}` = ? AND `{$typeCol}` = 'super_admin' LIMIT 1"
        );
        $stmt->execute([$email]);
        $user = $stmt->fetch(\PDO::FETCH_ASSOC);

        if ($user && ($user['type'] ?? '') === 'super_admin') {
            $rawToken  = bin2hex(random_bytes(32));
            $tokenHash = hash('sha256', $rawToken);
            $expires   = date('Y-m-d H:i:s', time() + 3600);

            $db->prepare(
                sprintf(
                    'UPDATE `%s` SET `%s` = ?, `%s` = ? WHERE `%s` = ? AND `%s` = ?',
                    $tableName,
                    $resetTokenCol,
                    $resetExpiresCol,
                    $idCol,
                    $emailCol
                )
            )->execute([$tokenHash, $expires, (string) $user['id'], $email]);

            $resetUrl = $this->buildAbsoluteAdminUrl(
                'reset-password?token=' . rawurlencode($rawToken) . '&email=' . rawurlencode($email)
            );
            $names = $this->resolveAdminDisplayName($user);
            $displayName = trim($names['firstName'] . ' ' . $names['lastName']);

            try {
                $this->dispatchPasswordResetEmail($email, $resetUrl, $displayName !== '' ? $displayName : 'Admin');
                $this->logAudit($email, 'Admin password reset link dispatched');
            } catch (\Throwable $e) {
                error_log('[AdminAuth] Failed to dispatch password reset email for ' . $email . ': ' . $e->getMessage());
                $this->logAudit($email, 'Admin password reset email dispatch failed');
            }
        }

        $_SESSION['formSuccess'] = 'If that email belongs to a registered super admin, reset instructions have been sent.';
        redirect($this->adminUrl('forgot-password'));
    }

    /**
     * Dispatch the admin password reset email. Subclasses may override to use an app-specific template.
     */
    protected function dispatchPasswordResetEmail(string $email, string $resetUrl, string $displayName): void
    {
        if (!defined('PASS')) {
            $adminCfg = \Src\data\EmailData::getEmailConfig('admin');
            if (!empty($adminCfg['username']) && !empty($adminCfg['password']) && !empty($adminCfg['senderEmail'])) {
                \Src\data\EmailData::defineConstants('admin');
            } else {
                $memberCfg = \Src\data\EmailData::getEmailConfig('member');
                if (!empty($memberCfg['username']) && !empty($memberCfg['password']) && !empty($memberCfg['senderEmail'])) {
                    \Src\data\EmailData::defineConstants('member');
                }
            }
        }

        $safeAppName = htmlspecialchars($this->getAppName(), ENT_QUOTES, 'UTF-8');
        $safeName    = htmlspecialchars($displayName, ENT_QUOTES, 'UTF-8');
        $safeUrl     = htmlspecialchars($resetUrl, ENT_QUOTES, 'UTF-8');
        $subject     = $this->getAppName() . ' — Password Reset Request';

        $htmlBody = <<<HTML
<!DOCTYPE html>
<html lang="en">
<head><meta charset="UTF-8"><title>{$safeAppName} — Password Reset</title></head>
<body style="margin:0;padding:24px;background-color:#f4efe9;font-family:Arial,Helvetica,sans-serif;color:#1c1917;">
  <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:560px;margin:0 auto;background:#ffffff;border:1px solid #e7e5e4;border-radius:12px;overflow:hidden;">
    <tr>
      <td style="background:#a31621;padding:20px 28px;color:#ffffff;font-size:18px;font-weight:700;">
        {$safeAppName}
      </td>
    </tr>
    <tr>
      <td style="padding:28px;font-size:15px;line-height:1.6;">
        <p style="margin:0 0 16px 0;">Hello {$safeName},</p>
        <p style="margin:0 0 16px 0;">We received a request to reset the password for your administrator account. Use the button below to choose a new password:</p>
        <p style="margin:24px 0;text-align:center;">
          <a href="{$safeUrl}" style="display:inline-block;background:#a31621;color:#ffffff;text-decoration:none;font-weight:600;padding:12px 24px;border-radius:8px;">Reset Admin Password</a>
        </p>
        <p style="margin:0 0 12px 0;font-size:13px;color:#57534e;">This link will expire in 60 minutes. If you did not request a password reset, you may safely ignore this email.</p>
        <p style="margin:0;font-size:12px;color:#78716c;word-break:break-all;">If the button does not work, copy and paste this link into your browser:<br><a href="{$safeUrl}" style="color:#a31621;">{$safeUrl}</a></p>
      </td>
    </tr>
  </table>
</body>
</html>
HTML;

        \Src\SendEmail::sendEmail($email, $displayName, $subject, $htmlBody);
    }

    public function showResetPassword(): void
    {
        $this->enforceIpFilter();

        $token = (string) ($_GET['token'] ?? '');
        $email = (string) ($_GET['email'] ?? '');

        view('admin.auth.resetPassword', array_merge([
            'token'       => $token,
            'email'       => $email,
            'adminPrefix' => $this->adminUrl(''),
        ], $this->popFlashMessages()));
    }

    public function updatePassword(): void
    {
        $this->enforceIpFilter();

        $token           = trim((string) ($_POST['token'] ?? ''));
        $email           = strtolower(trim((string) ($_POST['email'] ?? '')));
        $password        = (string) ($_POST['password'] ?? '');
        $passwordConfirm = (string) ($_POST['password_confirm'] ?? $_POST['password_confirmation'] ?? '');

        if ($token === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $_SESSION['formError'] = 'Invalid or expired password reset link.';
            redirect($this->adminUrl('forgot-password'));
            return;
        }

        if (strlen($password) < 8) {
            $_SESSION['formError'] = 'Password must be at least 8 characters long.';
            redirect($this->adminUrl('reset-password?token=' . urlencode($token) . '&email=' . urlencode($email)));
            return;
        }

        if ($password !== $passwordConfirm) {
            $_SESSION['formError'] = 'Passwords do not match.';
            redirect($this->adminUrl('reset-password?token=' . urlencode($token) . '&email=' . urlencode($email)));
            return;
        }

        $db   = Db::connect2();
        $columnMap = $this->getAdminColumnMap();
        $tableName = $this->cleanIdentifier($this->getAdminTableName());
        $existingCols = $this->getExistingTableColumns($tableName);

        $idCol = $this->cleanIdentifier((string) ($columnMap['id'] ?? 'id'));
        $emailCol = $this->cleanIdentifier((string) ($columnMap['email'] ?? 'email'));
        $typeCol = $this->cleanIdentifier((string) ($columnMap['type'] ?? 'type'));
        $passwordCol = $this->cleanIdentifier((string) ($columnMap['password'] ?? 'password'));
        $resetTokenCol = $this->cleanIdentifier((string) ($columnMap['reset_token'] ?? 'reset_token'));
        $resetExpiresCol = $this->cleanIdentifier((string) ($columnMap['reset_token_expires_at'] ?? 'reset_token_expires_at'));

        if ($existingCols !== [] && (!in_array($resetTokenCol, $existingCols, true) || !in_array($resetExpiresCol, $existingCols, true))) {
            error_log("[AdminAuth] Missing password reset columns on table {$tableName}");
            $_SESSION['formError'] = 'Password recovery is not configured for this environment. Please contact support.';
            redirect($this->adminUrl('forgot-password'));
            return;
        }

        $tokenHash = hash('sha256', $token);
        $now = date('Y-m-d H:i:s');

        $stmt = $db->prepare(
            "SELECT `{$idCol}` AS id, `{$emailCol}` AS email, `{$typeCol}` AS type
             FROM `{$tableName}`
             WHERE `{$emailCol}` = ? AND `{$typeCol}` = 'super_admin' AND `{$resetTokenCol}` = ? AND `{$resetExpiresCol}` > ? LIMIT 1"
        );
        $stmt->execute([$email, $tokenHash, $now]);
        $user = $stmt->fetch(\PDO::FETCH_ASSOC);

        if (!$user || ($user['type'] ?? '') !== 'super_admin') {
            $_SESSION['formError'] = 'Invalid or expired password reset token.';
            redirect($this->adminUrl('forgot-password'));
            return;
        }

        $newHash = password_hash($password, PASSWORD_BCRYPT);
        $db->prepare(
            sprintf(
                'UPDATE `%s` SET `%s` = ?, `%s` = NULL, `%s` = NULL WHERE `%s` = ? AND `%s` = ?',
                $tableName,
                $passwordCol,
                $resetTokenCol,
                $resetExpiresCol,
                $idCol,
                $emailCol
            )
        )->execute([$newHash, (string) $user['id'], $email]);

        try {
            $db->prepare('DELETE FROM admin_login_attempts WHERE email = ?')->execute([$email]);
        } catch (\Throwable) {}

        $this->logAudit($email, 'Super admin successfully reset password');
        $_SESSION['formSuccess'] = 'Your password has been reset successfully. Please sign in with your new password.';
        redirect($this->adminUrl('login'));
    }

    public function logout(): void
    {
        if (!empty($_SESSION['auth']['email'])) {
            $this->logAudit($_SESSION['auth']['email'], 'Super admin logged out');
        }

        self::clear2faTrustCookie();

        $_SESSION = [];
        if (ini_get('session.use_cookies')) {
            $params = session_get_cookie_params();
            $name   = session_name();
            if (is_string($name)) {
                setcookie($name, '', time() - 42000, $params['path'], $params['domain'],
                    (bool) $params['secure'], (bool) $params['httponly']);
            }
        }
        session_destroy();

        redirect($this->adminUrl('login'));
    }

    public function createSuperAdmin(): void
    {
        $this->enforceIpFilter();

        if (empty($_SESSION['auth']) || ($_SESSION['auth']['type'] ?? '') !== 'super_admin') {
            http_response_code(403);
            $_SESSION['formError'] = 'Unauthorized access.';
            redirect($this->getDashboardUrl());
            return;
        }

        $name     = trim((string) ($_POST['name'] ?? ''));
        $email    = strtolower(trim((string) ($_POST['email'] ?? '')));
        $password = trim((string) ($_POST['password'] ?? ''));

        if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($password) < 8 || $name === '') {
            $_SESSION['formError'] = 'Please provide a valid name, email, and password (min 8 chars).';
            redirect($this->getDashboardUrl());
            return;
        }

        try {
            $db = Db::connect2();
            $columnMap = $this->getAdminColumnMap();
            $tableName = $this->getAdminTableName();

            // Check if user exists
            $stmt = $db->prepare("SELECT {$columnMap['id']} FROM {$tableName} WHERE {$columnMap['email']} = ? LIMIT 1");
            $stmt->execute([$email]);
            if ($stmt->fetch()) {
                $_SESSION['formError'] = 'A user with that email address already exists.';
                redirect($this->getDashboardUrl());
                return;
            }

            $hash = password_hash($password, PASSWORD_BCRYPT);
            
            $cols = "{$columnMap['email']}, {$columnMap['password']}, {$columnMap['type']}";
            $placeholders = '?, ?, ?';
            $binds = [$email, $hash, 'super_admin'];

            if (isset($columnMap['status'])) {
                $cols .= ", {$columnMap['status']}";
                $placeholders .= ', ?';
                $binds[] = 'active';
            }

            if (isset($columnMap['firstName'])) {
                $nameParts = explode(' ', $name, 2);
                $firstName = $nameParts[0];
                $lastName  = $nameParts[1] ?? '';
                $cols .= ", {$columnMap['firstName']}, {$columnMap['lastName']}";
                $placeholders .= ', ?, ?';
                $binds[] = $firstName;
                $binds[] = $lastName;
            }

            if (isset($columnMap['mobile'])) {
                $mobile = trim((string) ($_POST['mobile'] ?? '0000000000'));
                $cols .= ", {$columnMap['mobile']}";
                $placeholders .= ', ?';
                $binds[] = $mobile;
            }

            // Handle explicit string ID insertion if table uses string primary keys (e.g. familyPlatform/loaneasyfinance UUID)
            if (isset($columnMap['id'])) {
                $cols .= ", {$columnMap['id']}";
                $placeholders .= ', ?';
                $binds[] = \function_exists('uniqid') ? uniqid('usr_', true) : (string)time();
            }

            $sql = "INSERT INTO {$tableName} ({$cols}) VALUES ({$placeholders})";
            $db->prepare($sql)->execute($binds);




            $this->logAudit($email, 'New super admin created by ' . ($_SESSION['auth']['email'] ?? 'admin'));
            $_SESSION['formSuccess'] = "Super Admin '{$email}' created successfully!";
        } catch (\Throwable $e) {
            $_SESSION['formError'] = 'Failed to create Super Admin: ' . $e->getMessage();
        }

        redirect($this->getDashboardUrl());
    }
}

