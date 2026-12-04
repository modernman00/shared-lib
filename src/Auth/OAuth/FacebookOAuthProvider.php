<?php

declare(strict_types=1);

namespace Src\Auth\OAuth;

/**
 * Facebook Login OAuth 2.0 provider (Graph API v21.0 with appsecret_proof).
 */
final class FacebookOAuthProvider extends AbstractOAuthProvider
{
    private const AUTH_URL = 'https://www.facebook.com/v21.0/dialog/oauth';
    private const TOKEN_URL = 'https://graph.facebook.com/v21.0/oauth/access_token';
    private const USER_URL = 'https://graph.facebook.com/v21.0/me';

    public function getName(): string
    {
        return 'facebook';
    }

    protected function getClientIdEnvKeys(): array
    {
        return ['FACEBOOK_CLIENT_ID', 'FACEBOOK_APP_ID'];
    }

    protected function getClientSecretEnvKeys(): array
    {
        return ['FACEBOOK_CLIENT_SECRET', 'FACEBOOK_APP_SECRET'];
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
            'state'         => $state,
            'response_type' => 'code',
            'scope'         => 'email,public_profile',
        ];

        return self::AUTH_URL . '?' . http_build_query(array_merge($params, $extraParams));
    }

    public function exchangeCode(string $code, ?string $codeVerifier = null): OAuthTokenSet
    {
        $this->assertConfigured();

        return $this->hydrateTokenSet($this->postTokenRequest(self::TOKEN_URL, [
            'client_id'     => $this->clientId,
            'client_secret' => $this->clientSecret,
            'redirect_uri'  => $this->redirectUri,
            'code'          => $code,
        ]));
    }

    public function fetchUserProfile(OAuthTokenSet $tokens, ?string $expectedNonce = null): OAuthUserProfile
    {
        $appSecretProof = hash_hmac('sha256', $tokens->accessToken, $this->clientSecret);

        $data = $this->getJsonRequest(
            self::USER_URL,
            [
                'fields'          => 'id,name,first_name,last_name,email,picture.type(large)',
                'access_token'    => $tokens->accessToken,
                'appsecret_proof' => $appSecretProof,
            ]
        );

        $facebookId = trim((string) ($data['id'] ?? ''));
        if ($facebookId === '') {
            throw new OAuthException(
                OAuthException::PROFILE_FETCH_FAILED,
                'Facebook profile did not include a user identifier.',
                502
            );
        }

        $email = $this->normalizeEmail($data['email'] ?? null);
        // Facebook Graph API returns email only when confirmed on the user account, unless
        // an explicit verified/is_verified boolean denies it.
        $explicitFalse = (isset($data['verified']) && $data['verified'] === false)
            || (isset($data['is_verified']) && $data['is_verified'] === false);
        $emailVerified = $email !== null && !$explicitFalse;

        $displayName = trim((string) ($data['name'] ?? ''));
        $given = trim((string) ($data['first_name'] ?? ''));
        $family = trim((string) ($data['last_name'] ?? ''));
        if ($displayName === '') {
            $combined = trim($given . ' ' . $family);
            $displayName = $combined !== '' ? $combined : 'Facebook User';
        }
        [$firstName, $lastName] = OAuthUserProfile::splitDisplayName($displayName, $email);
        if ($given !== '') {
            $firstName = $given;
        }
        if ($family !== '') {
            $lastName = $family;
        }

        $avatarUrl = null;
        if (isset($data['picture']['data']['url']) && is_string($data['picture']['data']['url'])) {
            $avatarUrl = trim($data['picture']['data']['url']) ?: null;
        }

        return new OAuthUserProfile(
            provider: 'facebook',
            providerAccountId: $facebookId,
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
