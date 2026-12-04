<?php

declare(strict_types=1);

namespace Src\Auth\OAuth;

use GuzzleHttp\ClientInterface;

/**
 * Factory and registry for supported OAuth 2.0 / OIDC providers.
 */
final class OAuthProviderFactory
{
    public const SUPPORTED_PROVIDERS = [
        'google',
        'discord',
        'microsoft',
        'linkedin',
        'facebook',
    ];

    /**
     * Normalise provider aliases into canonical lowercase identifiers.
     */
    public static function normalizeProvider(string $provider): string
    {
        $clean = strtolower(trim($provider));
        return match ($clean) {
            'entra', 'entra_id', 'azure', 'azuread', 'ms' => 'microsoft',
            'fb'                                          => 'facebook',
            default                                       => $clean,
        };
    }

    /**
     * @throws OAuthException
     */
    public static function make(
        string $provider,
        ?ClientInterface $httpClient = null,
        ?string $appUrl = null
    ): OAuthProviderInterface {
        $canonical = self::normalizeProvider($provider);

        return match ($canonical) {
            'google'    => new GoogleOAuthProvider(httpClient: $httpClient, appUrl: $appUrl),
            'discord'   => new DiscordOAuthProvider(httpClient: $httpClient, appUrl: $appUrl),
            'microsoft' => new MicrosoftOAuthProvider(httpClient: $httpClient, appUrl: $appUrl),
            'linkedin'  => new LinkedInOAuthProvider(httpClient: $httpClient, appUrl: $appUrl),
            'facebook'  => new FacebookOAuthProvider(httpClient: $httpClient, appUrl: $appUrl),
            default     => throw new OAuthException(
                OAuthException::PROVIDER_NOT_CONFIGURED,
                sprintf("The login provider '%s' is not supported.", $provider),
                400
            ),
        };
    }

    /**
     * Return canonical names of providers in `$allowed` that currently have client credentials configured.
     *
     * @param list<string> $allowed
     * @return list<string>
     */
    public static function getConfiguredProviders(array $allowed = self::SUPPORTED_PROVIDERS, ?string $appUrl = null): array
    {
        $configured = [];
        foreach ($allowed as $candidate) {
            $canonical = self::normalizeProvider($candidate);
            if (!in_array($canonical, self::SUPPORTED_PROVIDERS, true) || in_array($canonical, $configured, true)) {
                continue;
            }
            $instance = self::make($canonical, appUrl: $appUrl);
            if ($instance->isConfigured()) {
                $configured[] = $canonical;
            }
        }

        return $configured;
    }
}
