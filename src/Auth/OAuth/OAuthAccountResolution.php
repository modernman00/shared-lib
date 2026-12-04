<?php

declare(strict_types=1);

namespace Src\Auth\OAuth;

/**
 * Result of resolving an incoming OAuth user profile against local user storage.
 */
final class OAuthAccountResolution
{
    /**
     * @param 'login'|'link'|'create'|'reject' $action
     * @param array<string, mixed>|null $user
     */
    public function __construct(
        public readonly string $action,
        public readonly ?array $user,
        public readonly ?string $userId,
        public readonly ?string $reason = null,
        public readonly bool $backfilledFromLegacy = false,
    ) {
    }
}
