<?php

declare(strict_types=1);

namespace Src\Auth\OAuth;

/**
 * LinkedIn OpenID Connect (OIDC) provider (scopes: openid, profile, email).
 *
 * Uses LinkedIn's modern OIDC endpoints exclusively (`https://api.linkedin.com/v2/userinfo`)
 * and never uses deprecated legacy scopes (`r_liteprofile`, `r_emailaddress`).
 */
final class LinkedInOAuthProvider extends AbstractOAuthProvider
{
    private const AUTH_URL = 'https://www.linkedin.com/oauth/v2/authorization';
    private const TOKEN_URL = 'https://www.linkedin.com/oauth/v2/accessToken';
    private const USERINFO_URL = 'https://api.linkedin.com/v2/userinfo';

    public function getName(): string
    {
        return 'linkedin';
    }

    protected function getClientIdEnvKeys(): array
    {
        return ['LINKEDIN_CLIENT_ID'];
    }

    protected function getClientSecretEnvKeys(): array
    {
        return ['LINKEDIN_CLIENT_SECRET'];
    }

    public function getAuthorizationUrl(
        string $state,
        ?string $codeChallenge = null,
        ?string $nonce = null,
        array $extraParams = []
    ): string {
        $this->assertConfigured();

        $params = [
            'response_type' => 'code',
            'client_id'     => $this->clientId,
            'redirect_uri'  => $this->redirectUri,
            'state'         => $state,
            'scope'         => 'openid profile email',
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
            'grant_type'    => 'authorization_code',
            'code'          => $code,
            'client_id'     => $this->clientId,
            'client_secret' => $this->clientSecret,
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
                            'LinkedIn ID token nonce mismatch.',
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

        $subject = trim((string) ($data['sub'] ?? ''));
        if ($subject === '') {
            throw new OAuthException(
                OAuthException::PROFILE_FETCH_FAILED,
                'LinkedIn OIDC userinfo response missing subject identifier.',
                502
            );
        }

        $email = $this->normalizeEmail($data['email'] ?? null);
        $emailVerified = $email !== null && (($data['email_verified'] ?? false) === true);

        $displayName = trim((string) ($data['name'] ?? ''));
        $givenName = trim((string) ($data['given_name'] ?? ''));
        $familyName = trim((string) ($data['family_name'] ?? ''));

        if ($displayName === '') {
            $combined = trim($givenName . ' ' . $familyName);
            $displayName = $combined !== '' ? $combined : 'LinkedIn User';
        }
        [$firstName, $lastName] = OAuthUserProfile::splitDisplayName($displayName, $email);
        if ($givenName !== '') {
            $firstName = $givenName;
        }
        if ($familyName !== '') {
            $lastName = $familyName;
        }

        $avatarUrl = isset($data['picture']) && is_string($data['picture']) && trim($data['picture']) !== ''
            ? trim($data['picture'])
            : null;

        return new OAuthUserProfile(
            provider: 'linkedin',
            providerAccountId: $subject,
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
