<?php

declare(strict_types=1);

namespace Src\Auth\OAuth;

/**
 * Cryptographic OAuth 2.0 / OIDC state, PKCE (S256), and nonce manager.
 *
 * Uses HMAC-SHA256 signed state payloads combined with one-time session-bound
 * PKCE verifiers and nonces (bounded to 5 concurrent slots with a 600s TTL) so
 * multi-tab login flows work safely while CSRF and replay attacks are blocked.
 */
final class OAuthStateManager
{
    public const DEFAULT_TTL_SECONDS = 600;
    public const MAX_SLOTS = 5;
    private const SESSION_KEY = 'oauth_flow_states';
    private const COOKIE_NAME = 'oauth_flow_state';

    private string $secret;
    private int $ttlSeconds;

    public function __construct(?string $secret = null, int $ttlSeconds = self::DEFAULT_TTL_SECONDS)
    {
        $this->secret = $secret !== null && $secret !== '' ? $secret : self::resolveDefaultSecret();
        $this->ttlSeconds = max(60, $ttlSeconds);
    }

    /**
     * Issue a signed state token, PKCE code_verifier / code_challenge (S256), and OIDC nonce.
     *
     * @param array<string, mixed> $context
     * @return array{state: string, code_verifier: string, code_challenge: string, nonce: string}
     */
    public function issue(
        string $provider,
        array $context = [],
        ?string $cookieDomain = null,
        ?bool $secureCookie = null,
        ?int $now = null
    ): array {
        $timestamp = $now ?? time();
        $stateId = bin2hex(random_bytes(16));
        $codeVerifier = self::base64UrlEncode(random_bytes(32));
        $codeChallenge = self::base64UrlEncode(hash('sha256', $codeVerifier, true));
        $nonce = bin2hex(random_bytes(16));

        $payload = [
            'sid'      => $stateId,
            'provider' => strtolower(trim($provider)),
            'iat'      => $timestamp,
            'ctx'      => $context,
        ];

        $encodedPayload = self::base64UrlEncode((string) json_encode($payload, JSON_UNESCAPED_SLASHES));
        $signature = hash_hmac('sha256', $encodedPayload, $this->secret);
        $signedState = $encodedPayload . '.' . $signature;

        $slot = [
            'state'         => $signedState,
            'provider'      => strtolower(trim($provider)),
            'code_verifier' => $codeVerifier,
            'nonce'         => $nonce,
            'iat'           => $timestamp,
            'ctx'           => $context,
        ];

        if (!isset($_SESSION[self::SESSION_KEY]) || !is_array($_SESSION[self::SESSION_KEY])) {
            $_SESSION[self::SESSION_KEY] = [];
        }

        $_SESSION[self::SESSION_KEY] = self::pruneSlots($_SESSION[self::SESSION_KEY], $timestamp, $this->ttlSeconds);
        while (count($_SESSION[self::SESSION_KEY]) >= self::MAX_SLOTS) {
            array_shift($_SESSION[self::SESSION_KEY]);
        }
        $_SESSION[self::SESSION_KEY][$stateId] = $slot;

        if (PHP_SAPI !== 'cli' && !headers_sent()) {
            $isHttps = $secureCookie ?? (
                (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
                || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https')
            );
            $cookieValue = self::base64UrlEncode((string) json_encode($slot, JSON_UNESCAPED_SLASHES));
            $cookieSig = hash_hmac('sha256', $cookieValue, $this->secret);
            $opts = [
                'expires'  => $timestamp + $this->ttlSeconds,
                'path'     => '/',
                'secure'   => $isHttps,
                'httponly' => true,
                'samesite' => 'Lax',
            ];
            if ($cookieDomain !== null && $cookieDomain !== '') {
                $opts['domain'] = $cookieDomain;
            }
            setcookie(self::COOKIE_NAME, $cookieValue . '.' . $cookieSig, $opts);
        }

        return [
            'state'          => $signedState,
            'code_verifier'  => $codeVerifier,
            'code_challenge' => $codeChallenge,
            'nonce'          => $nonce,
        ];
    }

    /**
     * Validate an incoming OAuth state parameter and consume it immediately (one-time use).
     *
     * @return array{provider: string, code_verifier: string, nonce: string, context: array<string, mixed>}
     * @throws OAuthException
     */
    public function validateAndConsume(
        string $receivedState,
        string $expectedProvider,
        ?string $cookieDomain = null,
        ?int $now = null
    ): array {
        $timestamp = $now ?? time();
        $normalizedProvider = strtolower(trim($expectedProvider));
        $receivedState = trim($receivedState);

        if ($receivedState === '' || !str_contains($receivedState, '.')) {
            throw new OAuthException(
                OAuthException::INVALID_STATE,
                'Invalid or missing OAuth security token. Please start sign-in again.',
                400
            );
        }

        [$encodedPayload, $signature] = explode('.', $receivedState, 2);
        $expectedSig = hash_hmac('sha256', $encodedPayload, $this->secret);
        if (!hash_equals($expectedSig, $signature)) {
            throw new OAuthException(
                OAuthException::INVALID_STATE,
                'OAuth security token verification failed. Please start sign-in again.',
                400
            );
        }

        $decoded = self::base64UrlDecode($encodedPayload);
        $payload = json_decode($decoded, true);
        if (!is_array($payload)) {
            throw new OAuthException(
                OAuthException::INVALID_STATE,
                'Malformed OAuth security token. Please start sign-in again.',
                400
            );
        }

        $stateId = (string) ($payload['sid'] ?? '');
        $tokenProvider = strtolower(trim((string) ($payload['provider'] ?? '')));
        $iat = isset($payload['iat']) && is_numeric($payload['iat']) ? (int) $payload['iat'] : 0;

        if ($stateId === '' || $tokenProvider !== $normalizedProvider) {
            throw new OAuthException(
                OAuthException::INVALID_STATE,
                'OAuth provider state mismatch. Please start sign-in again.',
                400
            );
        }

        if ($iat <= 0 || ($timestamp - $iat) > $this->ttlSeconds || ($iat - $timestamp) > 60) {
            $this->consumeSlot($stateId, $cookieDomain);
            throw new OAuthException(
                OAuthException::INVALID_STATE,
                'Your sign-in session expired. Please try again.',
                400
            );
        }

        $slot = null;
        if (isset($_SESSION[self::SESSION_KEY]) && is_array($_SESSION[self::SESSION_KEY]) && isset($_SESSION[self::SESSION_KEY][$stateId])) {
            $candidate = $_SESSION[self::SESSION_KEY][$stateId];
            if (is_array($candidate) && hash_equals((string) ($candidate['state'] ?? ''), $receivedState)) {
                $slot = $candidate;
            }
        }

        if ($slot === null && !empty($_COOKIE[self::COOKIE_NAME]) && is_string($_COOKIE[self::COOKIE_NAME])) {
            $slot = $this->readSignedCookieSlot($_COOKIE[self::COOKIE_NAME], $receivedState);
        }

        $this->consumeSlot($stateId, $cookieDomain);

        if ($slot === null || !$this->markStateConsumedOnce($stateId)) {
            throw new OAuthException(
                OAuthException::INVALID_STATE,
                'Sign-in session not found or already used. Please try again.',
                400
            );
        }

        $slotIat = isset($slot['iat']) && is_numeric($slot['iat']) ? (int) $slot['iat'] : 0;
        if ($slotIat <= 0 || ($timestamp - $slotIat) > $this->ttlSeconds) {
            throw new OAuthException(
                OAuthException::INVALID_STATE,
                'Your sign-in session expired. Please try again.',
                400
            );
        }

        $codeVerifier = (string) ($slot['code_verifier'] ?? '');
        $nonce = (string) ($slot['nonce'] ?? '');
        $ctx = is_array($slot['ctx'] ?? null) ? $slot['ctx'] : (is_array($payload['ctx'] ?? null) ? $payload['ctx'] : []);

        if ($codeVerifier === '' || $nonce === '') {
            throw new OAuthException(
                OAuthException::INVALID_STATE,
                'Incomplete OAuth security state. Please start sign-in again.',
                400
            );
        }

        return [
            'provider'      => $normalizedProvider,
            'code_verifier' => $codeVerifier,
            'nonce'         => $nonce,
            'context'       => $ctx,
        ];
    }

    /**
     * Restrict post-auth redirects to safe relative same-origin paths (blocks open redirects).
     */
    public static function sanitizeRedirectPath(?string $raw): ?string
    {
        if ($raw === null) {
            return null;
        }
        $trimmed = trim($raw);
        if ($trimmed === '' || preg_match('/[\r\n\x00-\x1f]/', $trimmed) === 1) {
            return null;
        }
        if (!str_starts_with($trimmed, '/') || str_starts_with($trimmed, '//') || str_contains($trimmed, '\\')) {
            return null;
        }

        return $trimmed;
    }

    /**
     * @param array<array-key, mixed> $slots
     * @return array<string, array<string, mixed>>
     */
    private static function pruneSlots(array $slots, int $now, int $ttlSeconds): array
    {
        $kept = [];
        foreach ($slots as $id => $slot) {
            if (!is_string($id) || !is_array($slot)) {
                continue;
            }
            $iat = isset($slot['iat']) && is_numeric($slot['iat']) ? (int) $slot['iat'] : 0;
            if ($iat > 0 && ($now - $iat) < $ttlSeconds) {
                $kept[$id] = $slot;
            }
        }
        return $kept;
    }

    private function consumeSlot(string $stateId, ?string $cookieDomain): void
    {
        if (isset($_SESSION[self::SESSION_KEY]) && is_array($_SESSION[self::SESSION_KEY])) {
            unset($_SESSION[self::SESSION_KEY][$stateId]);
        }

        if (PHP_SAPI !== 'cli' && !headers_sent()) {
            $isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
                || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
            $opts = [
                'expires'  => time() - 3600,
                'path'     => '/',
                'secure'   => $isHttps,
                'httponly' => true,
                'samesite' => 'Lax',
            ];
            if ($cookieDomain !== null && $cookieDomain !== '') {
                $opts['domain'] = $cookieDomain;
            }
            setcookie(self::COOKIE_NAME, '', $opts);
        }
        unset($_COOKIE[self::COOKIE_NAME]);
    }

    private static function consumedMarkerDir(): string
    {
        return rtrim(sys_get_temp_dir(), '/\\') . '/shared_lib_oauth_consumed';
    }

    private function markStateConsumedOnce(string $stateId): bool
    {
        $dir = self::consumedMarkerDir();
        if (!is_dir($dir)) {
            @mkdir($dir, 0700, true);
        }
        if (!is_dir($dir) || !is_writable($dir)) {
            return true;
        }

        $marker = $dir . '/' . hash('sha256', $stateId) . '.used';
        $fh = @fopen($marker, 'xb');
        if ($fh === false) {
            return false;
        }
        fwrite($fh, (string) time());
        fclose($fh);
        if (random_int(1, 100) === 1) {
            $this->pruneConsumedMarkers(time());
        }
        return true;
    }

    private function pruneConsumedMarkers(int $now): void
    {
        $dir = self::consumedMarkerDir();
        $maxAge = $this->ttlSeconds + 300;
        $entries = @scandir($dir);
        if (!is_array($entries)) {
            return;
        }
        foreach ($entries as $entry) {
            if (preg_match('/^[0-9a-f]{64}\.used$/', $entry) !== 1) {
                continue;
            }
            $path = $dir . '/' . $entry;
            if (!is_file($path) || is_link($path)) {
                continue;
            }
            $mtime = @filemtime($path);
            if ($mtime !== false && ($now - $mtime) > $maxAge) {
                // Path is strictly confined to self::consumedMarkerDir() + /^[0-9a-f]{64}\.used$/ (no user input)
                // nosemgrep: php.lang.security.unlink-use.unlink-use
                @unlink($path);
            }
        }
    }

    /**
     * @return array<string, mixed>|null
     */
    private function readSignedCookieSlot(string $cookieValue, string $expectedState): ?array
    {
        if (!str_contains($cookieValue, '.')) {
            return null;
        }
        [$encodedSlot, $sig] = explode('.', $cookieValue, 2);
        $expectedSig = hash_hmac('sha256', $encodedSlot, $this->secret);
        if (!hash_equals($expectedSig, $sig)) {
            return null;
        }
        $decoded = json_decode(self::base64UrlDecode($encodedSlot), true);
        if (!is_array($decoded)) {
            return null;
        }
        if (!hash_equals((string) ($decoded['state'] ?? ''), $expectedState)) {
            return null;
        }

        return $decoded;
    }

    private static function resolveDefaultSecret(): string
    {
        $candidates = [
            $_ENV['JWT_KEY'] ?? null,
            $_ENV['JWT_TOKEN'] ?? null,
            $_ENV['JWT_SECRET'] ?? null,
            $_ENV['APP_SECRET'] ?? null,
            $_ENV['APP_KEY'] ?? null,
            getenv('JWT_KEY') ?: null,
            getenv('JWT_TOKEN') ?: null,
            getenv('JWT_SECRET') ?: null,
            getenv('APP_SECRET') ?: null,
            getenv('APP_KEY') ?: null,
        ];

        foreach ($candidates as $candidate) {
            if (is_string($candidate) && trim($candidate) !== '') {
                return trim($candidate);
            }
        }

        throw new \RuntimeException(
            'OAuthStateManager requires a signing secret: configure JWT_KEY, JWT_TOKEN, JWT_SECRET, APP_SECRET, or APP_KEY, or pass $secret explicitly.'
        );
    }

    private static function base64UrlEncode(string $binary): string
    {
        return rtrim(strtr(base64_encode($binary), '+/', '-_'), '=');
    }

    private static function base64UrlDecode(string $encoded): string
    {
        $remainder = strlen($encoded) % 4;
        if ($remainder > 0) {
            $encoded .= str_repeat('=', 4 - $remainder);
        }
        $decoded = base64_decode(strtr($encoded, '-_', '+/'), true);

        return $decoded !== false ? $decoded : '';
    }
}
