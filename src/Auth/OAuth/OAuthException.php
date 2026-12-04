<?php

declare(strict_types=1);

namespace Src\Auth\OAuth;

/**
 * Typed exception for OAuth 2.0 / OIDC authentication, verification, and account-linking errors.
 */
class OAuthException extends \RuntimeException
{
    public const ACCOUNT_NOT_LINKED = 'OAuthAccountNotLinked';
    public const ACCESS_DENIED = 'AccessDenied';
    public const INVALID_STATE = 'InvalidState';
    public const PROVIDER_NOT_CONFIGURED = 'ProviderNotConfigured';
    public const PROVIDER_ALREADY_LINKED = 'ProviderAlreadyLinked';
    public const TOKEN_EXCHANGE_FAILED = 'TokenExchangeFailed';
    public const PROFILE_FETCH_FAILED = 'ProfileFetchFailed';
    public const INVALID_ID_TOKEN = 'InvalidIdToken';
    public const UNVERIFIED_EMAIL = 'UnverifiedEmail';

    public readonly string $errorCode;

    public function __construct(
        string $errorCode,
        string $message,
        int $code = 400,
        ?\Throwable $previous = null
    ) {
        $this->errorCode = $errorCode;
        parent::__construct($message, $code, $previous);
    }
}
