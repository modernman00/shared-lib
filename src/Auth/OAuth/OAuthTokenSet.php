<?php

declare(strict_types=1);

namespace Src\Auth\OAuth;

/**
 * Immutable OAuth 2.0 / OIDC token response payload.
 */
final class OAuthTokenSet
{
    public function __construct(
        public readonly string $accessToken,
        public readonly ?string $refreshToken = null,
        public readonly ?string $idToken = null,
        public readonly ?int $expiresAt = null,
        public readonly string $tokenType = 'Bearer',
        public readonly ?string $scope = null,
    ) {
    }
}
