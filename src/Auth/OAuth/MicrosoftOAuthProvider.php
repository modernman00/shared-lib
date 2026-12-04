<?php

declare(strict_types=1);

namespace Src\Auth\OAuth;

use Firebase\JWT\BeforeValidException;
use Firebase\JWT\ExpiredException;
use Firebase\JWT\JWK;
use Firebase\JWT\JWT;
use Firebase\JWT\Key;
use GuzzleHttp\ClientInterface;

/**
 * Microsoft Entra ID (Azure AD + personal MSA `/common`) OIDC provider.
 *
 * Security: Cryptographically verifies the returned `id_token` against Microsoft's
 * JWKS keys (`iss`, `aud`, `exp`, `nonce`) and safely handles Entra ID v2.0 tokens
 * where `email_verified` may be omitted by rejecting `email_verified === false`,
 * `xms_edov === false`, and unverified `#EXT#` external guest identities.
 */
final class MicrosoftOAuthProvider extends AbstractOAuthProvider
{
    private const CONSUMER_MSA_TENANT_ID = '9188040d-6c67-4c5b-b112-36a304b66dad';
    private const JWKS_CACHE_TTL_SECONDS = 86400;
    private const JWKS_REFRESH_COOLDOWN_SECONDS = 60;
    private string $tenantId;
    /** @var array<string, Key>|null */
    private ?array $jwksOverride;

    /**
     * @param array<string, Key>|null $jwksOverride Optional pre-parsed JWKS keys for deterministic unit testing
     */
    public function __construct(
        ?string $clientId = null,
        ?string $clientSecret = null,
        ?string $redirectUri = null,
        ?ClientInterface $httpClient = null,
        ?string $appUrl = null,
        ?string $tenantId = null,
        ?array $jwksOverride = null
    ) {
        $resolvedTenant = trim($tenantId ?? '');
        if ($resolvedTenant === '') {
            $envTenant = $_ENV['MICROSOFT_TENANT_ID'] ?? getenv('MICROSOFT_TENANT_ID');
            $resolvedTenant = (is_string($envTenant) && trim($envTenant) !== '') ? trim($envTenant) : 'common';
        }
        $this->tenantId = preg_match('/^[a-zA-Z0-9._-]+$/', $resolvedTenant) === 1 ? $resolvedTenant : 'common';
        $this->jwksOverride = $jwksOverride;
        parent::__construct($clientId, $clientSecret, $redirectUri, $httpClient, $appUrl);
    }

    public function getName(): string
    {
        return 'microsoft';
    }

    public function getTenantId(): string
    {
        return $this->tenantId;
    }

    protected function getClientIdEnvKeys(): array
    {
        return ['MICROSOFT_CLIENT_ID'];
    }

    protected function getClientSecretEnvKeys(): array
    {
        return ['MICROSOFT_CLIENT_SECRET'];
    }

    public function getAuthorizationUrl(
        string $state,
        ?string $codeChallenge = null,
        ?string $nonce = null,
        array $extraParams = []
    ): string {
        $this->assertConfigured();

        $params = [
            'client_id'     => $this->clientId,
            'redirect_uri'  => $this->redirectUri,
            'response_type' => 'code',
            'response_mode' => 'query',
            'scope'         => 'openid profile email',
            'state'         => $state,
            'prompt'        => 'select_account',
        ];

        if ($nonce !== null && $nonce !== '') {
            $params['nonce'] = $nonce;
        }
        if ($codeChallenge !== null && $codeChallenge !== '') {
            $params['code_challenge'] = $codeChallenge;
            $params['code_challenge_method'] = 'S256';
        }

        $authUrl = sprintf('https://login.microsoftonline.com/%s/oauth2/v2.0/authorize', rawurlencode($this->tenantId));
        return $authUrl . '?' . http_build_query(array_merge($params, $extraParams));
    }

    public function exchangeCode(string $code, ?string $codeVerifier = null): OAuthTokenSet
    {
        $this->assertConfigured();

        $tokenUrl = sprintf('https://login.microsoftonline.com/%s/oauth2/v2.0/token', rawurlencode($this->tenantId));
        $params = [
            'client_id'     => $this->clientId,
            'client_secret' => $this->clientSecret,
            'grant_type'    => 'authorization_code',
            'code'          => $code,
            'redirect_uri'  => $this->redirectUri,
            'scope'         => 'openid profile email',
        ];

        if ($codeVerifier !== null && $codeVerifier !== '') {
            $params['code_verifier'] = $codeVerifier;
        }

        return $this->hydrateTokenSet($this->postTokenRequest($tokenUrl, $params));
    }

    public function fetchUserProfile(OAuthTokenSet $tokens, ?string $expectedNonce = null): OAuthUserProfile
    {
        $this->assertConfigured();

        if ($tokens->idToken === null || trim($tokens->idToken) === '') {
            throw new OAuthException(
                OAuthException::INVALID_ID_TOKEN,
                'Microsoft sign-in did not return an ID token.',
                401
            );
        }

        $claims = $this->verifyIdToken($tokens->idToken, $expectedNonce);

        $subject = trim((string) ($claims['sub'] ?? $claims['oid'] ?? ''));
        if ($subject === '') {
            throw new OAuthException(
                OAuthException::INVALID_ID_TOKEN,
                'Microsoft ID token missing subject identifier.',
                401
            );
        }

        $rawEmail = $claims['email'] ?? $claims['preferred_username'] ?? $claims['upn'] ?? null;
        $email = $this->normalizeEmail($rawEmail);
        $emailVerified = $this->isEmailClaimVerified($claims, $email);

        $displayName = trim((string) ($claims['name'] ?? ''));
        if ($displayName === '') {
            $displayName = $email !== null ? (strstr($email, '@', true) ?: 'Microsoft User') : 'Microsoft User';
        }
        [$firstName, $lastName] = OAuthUserProfile::splitDisplayName($displayName, $email);

        $given = trim((string) ($claims['given_name'] ?? ''));
        $family = trim((string) ($claims['family_name'] ?? ''));
        if ($given !== '') {
            $firstName = $given;
        }
        if ($family !== '') {
            $lastName = $family;
        }

        return new OAuthUserProfile(
            provider: 'microsoft',
            providerAccountId: $subject,
            email: $email,
            emailVerified: $emailVerified,
            displayName: $displayName,
            firstName: $firstName,
            lastName: $lastName,
            avatarUrl: null,
            rawClaims: $claims,
        );
    }

    /**
     * Cryptographically verify Microsoft Entra ID v2.0 ID token signature and standard claims.
     *
     * @return array<string, mixed>
     * @throws OAuthException
     */
    private function verifyIdToken(string $idToken, ?string $expectedNonce): array
    {
        $keys = $this->getMicrosoftPublicKeys(false);
        if ($keys === []) {
            throw new OAuthException(
                OAuthException::INVALID_ID_TOKEN,
                'Unable to verify Microsoft signing keys.',
                502
            );
        }

        try {
            $claims = (array) JWT::decode($idToken, $keys);
        } catch (ExpiredException|BeforeValidException $timeError) {
            throw new OAuthException(
                OAuthException::INVALID_ID_TOKEN,
                'Microsoft ID token expired or not yet valid.',
                401,
                $timeError
            );
        } catch (\UnexpectedValueException $keyOrSigError) {
            if ($this->jwksOverride !== null) {
                throw new OAuthException(
                    OAuthException::INVALID_ID_TOKEN,
                    'Microsoft ID token signature or key validation failed.',
                    401,
                    $keyOrSigError
                );
            }

            // Refresh JWKS once (throttled by cooldown) to survive mid-day Microsoft key rotation
            $refreshedKeys = $this->getMicrosoftPublicKeys(true);
            if ($refreshedKeys === []) {
                throw new OAuthException(
                    OAuthException::INVALID_ID_TOKEN,
                    'Microsoft ID token signature or key validation failed.',
                    401,
                    $keyOrSigError
                );
            }

            try {
                $claims = (array) JWT::decode($idToken, $refreshedKeys);
            } catch (\Throwable $retryError) {
                throw new OAuthException(
                    OAuthException::INVALID_ID_TOKEN,
                    'Microsoft ID token signature or expiry validation failed.',
                    401,
                    $retryError
                );
            }
        } catch (\Throwable $e) {
            throw new OAuthException(
                OAuthException::INVALID_ID_TOKEN,
                'Microsoft ID token signature or expiry validation failed.',
                401,
                $e
            );
        }

        // Audience must match client ID
        $aud = $claims['aud'] ?? null;
        $audMatch = is_array($aud)
            ? in_array($this->clientId, $aud, true)
            : (is_string($aud) && hash_equals($this->clientId, $aud));
        if (!$audMatch) {
            throw new OAuthException(
                OAuthException::INVALID_ID_TOKEN,
                'Microsoft ID token audience mismatch.',
                401
            );
        }

        // Tenant ID & issuer validation: `/common` issues `https://login.microsoftonline.com/{tid}/v2.0`
        $tid = trim((string) ($claims['tid'] ?? ''));
        if (preg_match('/^[0-9a-fA-F-]{36}$/', $tid) !== 1) {
            throw new OAuthException(
                OAuthException::INVALID_ID_TOKEN,
                'Microsoft ID token missing valid tenant identifier.',
                401
            );
        }

        if (!in_array($this->tenantId, ['common', 'organizations', 'consumers'], true) && strcasecmp($this->tenantId, $tid) !== 0) {
            throw new OAuthException(
                OAuthException::INVALID_ID_TOKEN,
                'Microsoft ID token tenant mismatch.',
                401
            );
        }

        $expectedIss = sprintf('https://login.microsoftonline.com/%s/v2.0', strtolower($tid));
        $actualIss = strtolower(trim((string) ($claims['iss'] ?? '')));
        if (!hash_equals($expectedIss, $actualIss)) {
            throw new OAuthException(
                OAuthException::INVALID_ID_TOKEN,
                'Microsoft ID token issuer validation failed.',
                401
            );
        }

        if ($expectedNonce !== null && $expectedNonce !== '') {
            $tokenNonce = is_string($claims['nonce'] ?? null) ? $claims['nonce'] : '';
            if ($tokenNonce === '' || !hash_equals($expectedNonce, $tokenNonce)) {
                throw new OAuthException(
                    OAuthException::INVALID_ID_TOKEN,
                    'Microsoft ID token nonce mismatch.',
                    401
                );
            }
        }

        return $claims;
    }

    /**
     * Evaluate Entra ID v2.0 email verification rules.
     *
     * Entra ID v2.0 often omits `email_verified` on verified tenant/MSA tokens,
     * while emitting `xms_edov` (Email Domain Owner Verified) or `#EXT#` UPN markers
     * for unverified external B2B guests. Reject unverified guests and explicit false flags.
     *
     * @param array<string, mixed> $claims
     */
    private function isEmailClaimVerified(array $claims, ?string $email): bool
    {
        if ($email === null) {
            return false;
        }

        // 1. Explicit denials and external B2B guest markers ALWAYS fail closed first
        if (array_key_exists('email_verified', $claims)) {
            $ev = $claims['email_verified'];
            if ($ev === false || $ev === 0 || $ev === 'false' || $ev === '0') {
                return false;
            }
        }

        if (array_key_exists('xms_edov', $claims)) {
            $edov = $claims['xms_edov'];
            if ($edov === false || $edov === 0 || $edov === 'false' || $edov === '0') {
                return false;
            }
        }

        $upn = is_string($claims['upn'] ?? null) ? $claims['upn'] : '';
        $preferred = is_string($claims['preferred_username'] ?? null) ? $claims['preferred_username'] : '';
        if (str_contains($upn, '#EXT#') || str_contains($preferred, '#EXT#')) {
            return false;
        }

        // 2. Explicit positive verification claims or Microsoft Consumer MSA tenant
        if (array_key_exists('email_verified', $claims)) {
            $ev = $claims['email_verified'];
            if ($ev === true || $ev === 1 || $ev === 'true' || $ev === '1') {
                return true;
            }
        }

        if (array_key_exists('xms_edov', $claims)) {
            $edov = $claims['xms_edov'];
            if ($edov === true || $edov === 1 || $edov === 'true' || $edov === '1') {
                return true;
            }
        }

        $tid = strtolower(trim((string) ($claims['tid'] ?? '')));
        if ($tid === self::CONSUMER_MSA_TENANT_ID) {
            return true;
        }

        // 3. Entra ID v2.0 organisational fallback when optional claims are omitted:
        //    require email to match the verified tenant's UPN/preferred_username domain.
        if (!isset($claims['email']) || $this->normalizeEmail($claims['email']) !== $email) {
            return false;
        }
        $emailDomain = substr(strrchr($email, '@') ?: '', 1);
        $identityEmail = $this->normalizeEmail($preferred !== '' ? $preferred : $upn);
        if ($identityEmail === null) {
            return false;
        }
        $identityDomain = substr(strrchr($identityEmail, '@') ?: '', 1);

        return $emailDomain !== '' && hash_equals($identityDomain, $emailDomain);
    }

    /**
     * @return array<string, Key>
     */
    private function getMicrosoftPublicKeys(bool $forceRefresh = false): array
    {
        if ($this->jwksOverride !== null) {
            return $this->jwksOverride;
        }

        $cacheDir = rtrim(sys_get_temp_dir(), '/\\') . '/shared_lib_ms_jwks';
        if (!is_dir($cacheDir) && !is_link($cacheDir)) {
            @mkdir($cacheDir, 0700, true);
        }

        $safeTenant = preg_replace('/[^a-zA-Z0-9_-]/', '_', $this->tenantId) ?? 'common';
        $cacheFile = $cacheDir . '/jwks_' . $safeTenant . '.json';
        $jwks = null;
        $now = time();

        $cacheExists = is_file($cacheFile) && !is_link($cacheFile);
        $mtime = $cacheExists ? @filemtime($cacheFile) : false;
        $cacheAge = $mtime !== false ? ($now - $mtime) : PHP_INT_MAX;

        // Enforce cooldown on forced refreshes to block outbound HTTP cache-busting DoS
        if ($forceRefresh && $cacheExists && $cacheAge < self::JWKS_REFRESH_COOLDOWN_SECONDS) {
            return [];
        }

        if (!$forceRefresh && $cacheExists && $cacheAge < self::JWKS_CACHE_TTL_SECONDS) {
            $cached = @file_get_contents($cacheFile);
            if (is_string($cached)) {
                $parsed = json_decode($cached, true);
                if (is_array($parsed) && !empty($parsed['keys'])) {
                    $jwks = $parsed;
                }
            }
        }

        if (!is_array($jwks)) {
            $jwksUrl = sprintf('https://login.microsoftonline.com/%s/discovery/v2.0/keys', rawurlencode($this->tenantId));
            try {
                $response = $this->httpClient->request('GET', $jwksUrl, [
                    'headers' => ['Accept' => 'application/json'],
                ]);
                if ($response->getStatusCode() < 400) {
                    $raw = (string) $response->getBody();
                    $parsed = json_decode($raw, true);
                    if (is_array($parsed) && !empty($parsed['keys'])) {
                        $jwks = $parsed;
                        if (is_dir($cacheDir) && !is_link($cacheDir)) {
                            $tmpFile = $cacheDir . '/jwks_' . $safeTenant . '.' . bin2hex(random_bytes(6)) . '.tmp';
                            if (@file_put_contents($tmpFile, $raw, LOCK_EX) !== false) {
                                @chmod($tmpFile, 0600);
                                @rename($tmpFile, $cacheFile);
                            }
                        }
                    }
                }
            } catch (\Throwable) {
                return [];
            }
        }

        if (!is_array($jwks)) {
            return [];
        }

        try {
            return JWK::parseKeySet($jwks, 'RS256');
        } catch (\Throwable) {
            return [];
        }
    }
}
