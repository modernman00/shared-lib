<?php

declare(strict_types=1);

namespace Src\Auth\OAuth;

/**
 * Contract for OAuth 2.0 / OIDC authentication providers.
 */
interface OAuthProviderInterface
{
    public function getName(): string;

    public function isConfigured(): bool;

    public function getRedirectUri(): string;

    /**
     * Build the provider's authorization URL with state, PKCE challenge, and nonce.
     *
     * @param array<string, string> $extraParams
     */
    public function getAuthorizationUrl(
        string $state,
        ?string $codeChallenge = null,
        ?string $nonce = null,
        array $extraParams = []
    ): string;

    /**
     * Exchange an authorization code for access / ID tokens.
     *
     * @throws OAuthException
     */
    public function exchangeCode(string $code, ?string $codeVerifier = null): OAuthTokenSet;

    /**
     * Fetch and validate the authenticated user's normalised profile.
     *
     * @throws OAuthException
     */
    public function fetchUserProfile(OAuthTokenSet $tokens, ?string $expectedNonce = null): OAuthUserProfile;
}
