<?php

declare(strict_types=1);

namespace Src\Auth\OAuth;

/**
 * Immutable normalised profile returned by an OAuth 2.0 / OIDC provider.
 */
final class OAuthUserProfile
{
    /**
     * @param array<string, mixed> $rawClaims
     */
    public function __construct(
        public readonly string $provider,
        public readonly string $providerAccountId,
        public readonly ?string $email,
        public readonly bool $emailVerified,
        public readonly string $displayName,
        public readonly string $firstName,
        public readonly string $lastName,
        public readonly ?string $avatarUrl,
        public readonly array $rawClaims = [],
    ) {
    }

    /**
     * Split a full display name into first and last names, falling back to email local-part.
     *
     * @return array{0: string, 1: string}
     */
    public static function splitDisplayName(string $name, ?string $email = null): array
    {
        $trimmed = trim($name);
        if ($trimmed === '' && $email !== null && str_contains($email, '@')) {
            $trimmed = strstr($email, '@', true) ?: 'User';
        }
        if ($trimmed === '') {
            return ['User', ''];
        }

        $parts = preg_split('/\s+/', $trimmed, 2);
        if (!is_array($parts)) {
            return [$trimmed, ''];
        }

        return [
            trim((string) ($parts[0] ?? 'User')),
            trim((string) ($parts[1] ?? '')),
        ];
    }
}
