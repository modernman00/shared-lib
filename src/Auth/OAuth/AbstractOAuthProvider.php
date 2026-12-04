<?php

declare(strict_types=1);

namespace Src\Auth\OAuth;

use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;

/**
 * Shared HTTP transport, credential resolution, and JSON decoding for OAuth 2.0 / OIDC providers.
 */
abstract class AbstractOAuthProvider implements OAuthProviderInterface
{
    protected ClientInterface $httpClient;
    protected string $clientId;
    protected string $clientSecret;
    protected string $redirectUri;

    public function __construct(
        ?string $clientId = null,
        ?string $clientSecret = null,
        ?string $redirectUri = null,
        ?ClientInterface $httpClient = null,
        ?string $appUrl = null
    ) {
        $this->clientId = trim($clientId ?? $this->resolveEnvValue($this->getClientIdEnvKeys()));
        $this->clientSecret = trim($clientSecret ?? $this->resolveEnvValue($this->getClientSecretEnvKeys()));
        $this->redirectUri = trim($redirectUri ?? $this->resolveDefaultRedirectUri($appUrl));
        $this->httpClient = $httpClient ?? new Client([
            'timeout'         => 10.0,
            'connect_timeout' => 5.0,
            'http_errors'     => false,
        ]);
    }

    public function isConfigured(): bool
    {
        return $this->clientId !== '' && $this->clientSecret !== '';
    }

    public function getRedirectUri(): string
    {
        return $this->redirectUri;
    }

    /**
     * @return list<string>
     */
    abstract protected function getClientIdEnvKeys(): array;

    /**
     * @return list<string>
     */
    abstract protected function getClientSecretEnvKeys(): array;

    /**
     * @return list<string>
     */
    protected function getRedirectUriEnvKeys(): array
    {
        $upper = strtoupper($this->getName());
        return [
            "{$upper}_REDIRECT_URI",
            "{$upper}_REDIRECT_URL",
        ];
    }

    protected function resolveDefaultRedirectUri(?string $appUrl = null): string
    {
        $explicit = $this->resolveEnvValue($this->getRedirectUriEnvKeys());
        if ($explicit !== '') {
            return $explicit;
        }

        $base = trim($appUrl ?? $this->resolveEnvValue(['APP_URL']));
        if ($base === '') {
            $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
                || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https')
                ? 'https'
                : 'http';
            $host = (string) ($_SERVER['HTTP_HOST'] ?? 'localhost');
            $base = $scheme . '://' . $host;
        }

        return rtrim($base, '/') . '/auth/callback/' . $this->getName();
    }

    /**
     * @param list<string> $keys
     */
    protected function resolveEnvValue(array $keys): string
    {
        foreach ($keys as $key) {
            $val = $_ENV[$key] ?? getenv($key);
            if (is_string($val) && trim($val) !== '') {
                return trim($val);
            }
        }

        return '';
    }

    protected function assertConfigured(): void
    {
        if (!$this->isConfigured()) {
            throw new OAuthException(
                OAuthException::PROVIDER_NOT_CONFIGURED,
                ucfirst($this->getName()) . ' sign-in is not configured.',
                503
            );
        }
    }

    /**
     * @param array<string, string> $formParams
     * @return array<string, mixed>
     * @throws OAuthException
     */
    protected function postTokenRequest(string $tokenUrl, array $formParams): array
    {
        try {
            $response = $this->httpClient->request('POST', $tokenUrl, [
                'headers' => [
                    'Accept'       => 'application/json',
                    'Content-Type' => 'application/x-www-form-urlencoded',
                ],
                'form_params' => $formParams,
            ]);
        } catch (\Throwable $e) {
            throw new OAuthException(
                OAuthException::TOKEN_EXCHANGE_FAILED,
                'Unable to reach ' . ucfirst($this->getName()) . ' token endpoint.',
                502,
                $e
            );
        }

        $status = $response->getStatusCode();
        $body = (string) $response->getBody();
        $data = json_decode($body, true);

        if (!is_array($data)) {
            $parsedQuery = [];
            parse_str($body, $parsedQuery);
            $data = $parsedQuery;
        }

        if ($status >= 400 || !empty($data['error']) || empty($data['access_token'])) {
            error_log(sprintf(
                '[OAuth %s token error] HTTP %d: %s (%s)',
                $this->getName(),
                $status,
                (string) ($data['error'] ?? 'unknown'),
                (string) ($data['error_description'] ?? '')
            ));
            throw new OAuthException(
                OAuthException::TOKEN_EXCHANGE_FAILED,
                ucfirst($this->getName()) . ' token exchange failed.',
                502
            );
        }

        return $data;
    }

    /**
     * @param array<string, string> $query
     * @param array<string, string> $headers
     * @return array<string, mixed>
     * @throws OAuthException
     */
    protected function getJsonRequest(string $url, array $query = [], array $headers = []): array
    {
        try {
            $options = [
                'headers' => array_merge(['Accept' => 'application/json'], $headers),
            ];
            if ($query !== []) {
                $options['query'] = $query;
            }
            $response = $this->httpClient->request('GET', $url, $options);
        } catch (\Throwable $e) {
            throw new OAuthException(
                OAuthException::PROFILE_FETCH_FAILED,
                'Unable to retrieve profile from ' . ucfirst($this->getName()) . '.',
                502,
                $e
            );
        }

        $status = $response->getStatusCode();
        $data = json_decode((string) $response->getBody(), true);
        if ($status >= 400 || !is_array($data)) {
            throw new OAuthException(
                OAuthException::PROFILE_FETCH_FAILED,
                'Failed to retrieve valid user profile from ' . ucfirst($this->getName()) . '.',
                502
            );
        }

        return $data;
    }

    /**
     * @param array<string, mixed> $tokenData
     */
    protected function hydrateTokenSet(array $tokenData): OAuthTokenSet
    {
        $expiresIn = isset($tokenData['expires_in']) && is_numeric($tokenData['expires_in'])
            ? (int) $tokenData['expires_in']
            : null;

        return new OAuthTokenSet(
            accessToken: (string) $tokenData['access_token'],
            refreshToken: isset($tokenData['refresh_token']) && is_string($tokenData['refresh_token'])
                ? $tokenData['refresh_token']
                : null,
            idToken: isset($tokenData['id_token']) && is_string($tokenData['id_token'])
                ? $tokenData['id_token']
                : null,
            expiresAt: $expiresIn !== null ? time() + $expiresIn : null,
            tokenType: isset($tokenData['token_type']) && is_string($tokenData['token_type'])
                ? $tokenData['token_type']
                : 'Bearer',
            scope: isset($tokenData['scope']) && is_string($tokenData['scope'])
                ? $tokenData['scope']
                : null,
        );
    }

    protected function normalizeEmail(mixed $rawEmail): ?string
    {
        if (!is_string($rawEmail)) {
            return null;
        }
        $clean = strtolower(trim($rawEmail));
        if ($clean === '' || !filter_var($clean, FILTER_VALIDATE_EMAIL)) {
            return null;
        }

        return $clean;
    }
}
