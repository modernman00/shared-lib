<?php

declare(strict_types=1);

namespace Src\Auth\OAuth;

/**
 * Discord OAuth 2.0 provider (scopes: identify, email).
 *
 * Security: Discord allows unverified email addresses, so `verified === true`
 * is strictly required before email-based account linking is permitted.
 */
final class DiscordOAuthProvider extends AbstractOAuthProvider
{
    private const AUTH_URL = 'https://discord.com/oauth2/authorize';
    private const TOKEN_URL = 'https://discord.com/api/oauth2/token';
    private const USER_URL = 'https://discord.com/api/users/@me';

    public function getName(): string
    {
        return 'discord';
    }

    protected function getClientIdEnvKeys(): array
    {
        return ['DISCORD_CLIENT_ID'];
    }

    protected function getClientSecretEnvKeys(): array
    {
        return ['DISCORD_CLIENT_SECRET'];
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
            'scope'         => 'identify email',
            'state'         => $state,
            'prompt'        => 'none',
        ];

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
        $data = $this->getJsonRequest(
            self::USER_URL,
            [],
            ['Authorization' => 'Bearer ' . $tokens->accessToken]
        );

        $discordId = trim((string) ($data['id'] ?? ''));
        if ($discordId === '') {
            throw new OAuthException(
                OAuthException::PROFILE_FETCH_FAILED,
                'Discord profile did not include a user identifier.',
                502
            );
        }

        $email = $this->normalizeEmail($data['email'] ?? null);
        // Discord explicitly sets verified boolean; strictly require === true.
        $emailVerified = $email !== null && (($data['verified'] ?? false) === true);

        $globalName = trim((string) ($data['global_name'] ?? ''));
        $username = trim((string) ($data['username'] ?? ''));
        $displayName = $globalName !== '' ? $globalName : ($username !== '' ? $username : 'Discord User');
        [$firstName, $lastName] = OAuthUserProfile::splitDisplayName($displayName, $email);

        $avatarHash = isset($data['avatar']) && is_string($data['avatar']) ? trim($data['avatar']) : '';
        $avatarUrl = null;
        if ($avatarHash !== '') {
            $ext = str_starts_with($avatarHash, 'a_') ? 'gif' : 'png';
            $avatarUrl = sprintf('https://cdn.discordapp.com/avatars/%s/%s.%s', rawurlencode($discordId), rawurlencode($avatarHash), $ext);
        }

        return new OAuthUserProfile(
            provider: 'discord',
            providerAccountId: $discordId,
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
