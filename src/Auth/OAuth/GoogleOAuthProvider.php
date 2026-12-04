<?php

declare(strict_types=1);

namespace Src\Auth\OAuth;

/**
 * Google OAuth 2.0 / OIDC provider (scopes: openid, email, profile).
 */
final class GoogleOAuthProvider extends AbstractOAuthProvider
{
    private const AUTH_URL = 'https://accounts.google.com/o/oauth2/v2/auth';
    private const TOKEN_URL = 'https://oauth2.googleapis.com/token';
    private const USERINFO_URL = 'https://openidconnect.googleapis.com/v1/userinfo';

    public function getName(): string
    {
        return 'google';
    }

    protected function getClientIdEnvKeys(): array
    {
        return ['GOOGLE_CLIENT_ID'];
    }

    protected function getClientSecretEnvKeys(): array
    {
        return ['GOOGLE_CLIENT_SECRET'];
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
            'scope'         => 'openid email profile',
            'state'         => $state,
            'prompt'        => 'select_account',
            'access_type'   => 'online',
        ];

        if ($nonce !== null && $nonce !== '') {
            $params['nonce'] = $nonce;
        }
        if ($codeChallenge !== null && $codeChallenge !== '') {
            $params['code_challenge'] = $codeChallenge;
            $params['code_challenge_method'] = 'S256';
        }

        return self::AUTH_URL . '?' . http_build_query(array_merge($params, $extraParams));
    }

    public function exchangeCode(string $code, ?string $codeVerifier = null): OAuthTokenSet
    {
        $this->assertConfigured();

        $params = [
            'client_id'     => $this->clientId,
            'client_secret' => $this->clientSecret,
            'grant_type'    => 'authorization_code',
            'code'          => $code,
            'redirect_uri'  => $this->redirectUri,
        ];

        if ($codeVerifier !== null && $codeVerifier !== '') {
            $params['code_verifier'] = $codeVerifier;
        }

        return $this->hydrateTokenSet($this->postTokenRequest(self::TOKEN_URL, $params));
    }

    public function fetchUserProfile(OAuthTokenSet $tokens, ?string $expectedNonce = null): OAuthUserProfile
    {
        if ($tokens->idToken !== null && $tokens->idToken !== '' && $expectedNonce !== null && $expectedNonce !== '') {
            $parts = explode('.', $tokens->idToken);
            if (count($parts) === 3) {
                $padded = str_pad(strtr($parts[1], '-_', '+/'), (int) (ceil(strlen($parts[1]) / 4) * 4), '=');
                $claims = json_decode((string) base64_decode($padded, true), true);
                if (is_array($claims) && isset($claims['nonce']) && is_string($claims['nonce'])) {
                    if (!hash_equals($expectedNonce, $claims['nonce'])) {
                        throw new OAuthException(
                            OAuthException::INVALID_ID_TOKEN,
                            'Google ID token nonce mismatch.',
                            401
                        );
                    }
                }
            }
        }

        $data = $this->getJsonRequest(
            self::USERINFO_URL,
            [],
            ['Authorization' => 'Bearer ' . $tokens->accessToken]
        );

        $googleId = trim((string) ($data['sub'] ?? $data['id'] ?? ''));
        if ($googleId === '') {
            throw new OAuthException(
                OAuthException::PROFILE_FETCH_FAILED,
                'Google profile did not include a subject identifier.',
                502
            );
        }

        $email = $this->normalizeEmail($data['email'] ?? null);
        $emailVerified = $email !== null && (($data['email_verified'] ?? false) === true);

        $displayName = trim((string) ($data['name'] ?? ''));
        $given = trim((string) ($data['given_name'] ?? ''));
        $family = trim((string) ($data['family_name'] ?? ''));
        if ($displayName === '') {
            $combined = trim($given . ' ' . $family);
            $displayName = $combined !== '' ? $combined : 'Google User';
        }
        [$firstName, $lastName] = OAuthUserProfile::splitDisplayName($displayName, $email);
        if ($given !== '') {
            $firstName = $given;
        }
        if ($family !== '') {
            $lastName = $family;
        }

        $avatarUrl = isset($data['picture']) && is_string($data['picture']) && trim($data['picture']) !== ''
            ? trim($data['picture'])
            : null;

        return new OAuthUserProfile(
            provider: 'google',
            providerAccountId: $googleId,
            email: $email,
            emailVerified: $emailVerified,
            displayName: $displayName,
            firstName: $firstName,
            lastName: $lastName,
            avatarUrl: $avatarUrl,
            rawClaims: $data,
        );
    }
}
