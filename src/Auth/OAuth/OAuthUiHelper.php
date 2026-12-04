<?php

declare(strict_types=1);

namespace Src\Auth\OAuth;

/**
 * Shared British English UI labels, accessible SVG icons, and error message mapping for OAuth buttons.
 */
final class OAuthUiHelper
{
    /**
     * Return user-friendly British English copy for OAuth error codes.
     */
    public static function errorMessage(string $errorCode, string $providerLabel = 'this provider'): string
    {
        return match ($errorCode) {
            OAuthException::ACCOUNT_NOT_LINKED => 'Your email address is not verified with ' . $providerLabel . '. Please verify your email address first or sign in with your password.',
            OAuthException::ACCESS_DENIED => 'Sign-in with ' . $providerLabel . ' was cancelled or denied. Please try again.',
            OAuthException::INVALID_STATE => 'Your sign-in session expired or failed security verification. Please try again.',
            OAuthException::PROVIDER_ALREADY_LINKED => 'This email address is already linked to a different ' . $providerLabel . ' account. Please sign in with your password.',
            OAuthException::PROVIDER_NOT_CONFIGURED => $providerLabel . ' sign-in is currently unavailable. Please use another method.',
            OAuthException::INVALID_ID_TOKEN => 'We could not verify your ' . $providerLabel . ' security token. Please try again.',
            default => 'Unable to complete sign-in with ' . $providerLabel . '. Please try again or use your email and password.',
        };
    }

    /**
     * Return brand label, aria-label, and inline 18px SVG icon for supported OAuth providers.
     *
     * @return array{label: string, brand: string, svg: string, accent_border: string, accent_bg: string}
     */
    public static function buttonMeta(string $provider, string $verb = 'Continue with'): array
    {
        $canonical = OAuthProviderFactory::normalizeProvider($provider);

        return match ($canonical) {
            'discord' => [
                'brand'         => 'Discord',
                'label'         => trim($verb) . ' Discord',
                'accent_border' => 'rgba(88, 101, 242, 0.35)',
                'accent_bg'     => 'rgba(88, 101, 242, 0.08)',
                'svg'           => '<svg class="flex-shrink-0" width="18" height="18" viewBox="0 0 24 24" aria-hidden="true" fill="#5865F2"><path d="M20.317 4.37a19.791 19.791 0 0 0-4.885-1.515.074.074 0 0 0-.079.037c-.21.375-.444.864-.608 1.25a18.27 18.27 0 0 0-5.487 0 12.64 12.64 0 0 0-.617-1.25.077.077 0 0 0-.079-.037A19.736 19.736 0 0 0 3.677 4.37a.07.07 0 0 0-.032.027C.533 9.046-.32 13.58.099 18.057a.082.082 0 0 0 .031.057 19.9 19.9 0 0 0 5.993 3.03.078.078 0 0 0 .084-.028c.462-.63.874-1.295 1.226-1.994a.076.076 0 0 0-.041-.106 13.107 13.107 0 0 1-1.872-.892.077.077 0 0 1-.008-.128 10.2 10.2 0 0 0 .372-.292.074.074 0 0 1 .077-.01c3.928 1.793 8.18 1.793 12.061 0a.074.074 0 0 1 .078.01c.12.098.246.198.373.292a.077.077 0 0 1-.006.127 12.299 12.299 0 0 1-1.873.892.077.077 0 0 0-.041.107c.36.698.772 1.362 1.225 1.993a.076.076 0 0 0 .084.028 19.839 19.839 0 0 0 6.002-3.03.077.077 0 0 0 .032-.054c.5-5.177-.838-9.674-3.549-13.66a.061.061 0 0 0-.031-.028ZM8.02 15.33c-1.183 0-2.157-1.085-2.157-2.419 0-1.333.956-2.419 2.157-2.419 1.21 0 2.176 1.096 2.157 2.42 0 1.333-.956 2.418-2.157 2.418Zm7.975 0c-1.183 0-2.157-1.085-2.157-2.419 0-1.333.955-2.419 2.157-2.419 1.21 0 2.176 1.096 2.157 2.42 0 1.333-.946 2.418-2.157 2.418Z"/></svg>',
            ],
            'microsoft' => [
                'brand'         => 'Microsoft',
                'label'         => trim($verb) . ' Microsoft',
                'accent_border' => 'rgba(0, 164, 239, 0.35)',
                'accent_bg'     => 'rgba(0, 164, 239, 0.08)',
                'svg'           => '<svg class="flex-shrink-0" width="18" height="18" viewBox="0 0 21 21" aria-hidden="true"><rect x="1" y="1" width="9" height="9" fill="#f25022"/><rect x="11" y="1" width="9" height="9" fill="#7fba00"/><rect x="1" y="11" width="9" height="9" fill="#00a4ef"/><rect x="11" y="11" width="9" height="9" fill="#ffb900"/></svg>',
            ],
            'linkedin' => [
                'brand'         => 'LinkedIn',
                'label'         => trim($verb) . ' LinkedIn',
                'accent_border' => 'rgba(10, 102, 194, 0.35)',
                'accent_bg'     => 'rgba(10, 102, 194, 0.08)',
                'svg'           => '<svg class="flex-shrink-0" width="18" height="18" viewBox="0 0 24 24" aria-hidden="true" fill="#0A66C2"><path d="M20.447 20.452h-3.554v-5.569c0-1.328-.027-3.037-1.852-3.037-1.853 0-2.136 1.445-2.136 2.939v5.667H9.351V9h3.414v1.561h.046c.477-.9 1.637-1.85 3.37-1.85 3.601 0 4.267 2.37 4.267 5.455v6.286zM5.337 7.433a2.062 2.062 0 0 1-2.063-2.065 2.064 2.064 0 1 1 2.063 2.065zm1.782 13.019H3.555V9h3.564v11.452zM22.225 0H1.771C.792 0 0 .774 0 1.729v20.542C0 23.227.792 24 1.771 24h20.451C23.2 24 24 23.227 24 22.271V1.729C24 .774 23.2 0 22.222 0h.003z"/></svg>',
            ],
            'facebook' => [
                'brand'         => 'Facebook',
                'label'         => trim($verb) . ' Facebook',
                'accent_border' => 'rgba(24, 119, 242, 0.35)',
                'accent_bg'     => 'rgba(24, 119, 242, 0.10)',
                'svg'           => '<svg class="flex-shrink-0" width="18" height="18" viewBox="0 0 24 24" aria-hidden="true" fill="#1877F2"><path d="M24 12.073c0-6.627-5.373-12-12-12s-12 5.373-12 12c0 5.99 4.388 10.954 10.125 11.854v-8.385H7.078v-3.47h3.047V9.43c0-3.007 1.792-4.669 4.533-4.669 1.312 0 2.686.235 2.686.235v2.953H15.83c-1.491 0-1.956.925-1.956 1.874v2.25h3.328l-.532 3.47h-2.796v8.385C19.612 23.027 24 18.062 24 12.073z"/></svg>',
            ],
            default => [
                'brand'         => 'Google',
                'label'         => trim($verb) . ' Google',
                'accent_border' => 'rgba(148, 163, 184, 0.35)',
                'accent_bg'     => 'rgba(255, 255, 255, 0.04)',
                'svg'           => '<svg class="flex-shrink-0" width="18" height="18" viewBox="0 0 24 24" aria-hidden="true"><path fill="#4285F4" d="M23.745 12.27c0-.7-.06-1.4-.19-2.07H12v4.51h6.6c-.29 1.52-1.14 2.82-2.4 3.68v3.05h3.88c2.27-2.09 3.665-5.17 3.665-9.17Z"/><path fill="#34A853" d="M12 24c3.24 0 5.95-1.08 7.93-2.91l-3.88-3.05c-1.08.72-2.45 1.16-4.05 1.16-3.12 0-5.77-2.1-6.72-4.93H1.25v3.15C3.26 21.36 7.33 24 12 24Z"/><path fill="#FBBC05" d="M5.28 14.27c-.25-.72-.38-1.49-.38-2.27s.13-1.55.38-2.27V6.58H1.25C.45 8.18 0 9.99 0 12s.45 3.82 1.25 5.42l4.03-3.15Z"/><path fill="#EA4335" d="M12 4.75c1.77 0 3.35.61 4.6 1.8l3.42-3.42C17.95 1.19 15.24 0 12 0 7.33 0 3.26 2.64 1.25 6.58l4.03 3.15c.95-2.83 3.6-4.98 6.72-4.98Z"/></svg>',
            ],
        };
    }
}
