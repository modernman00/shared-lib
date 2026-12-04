<?php

declare(strict_types=1);

namespace Src\Theme;

use DateTimeInterface;

/**
 * SeasonalThemeRenderer — CSP-safe Blade/HTML Head & Chrome Renderer
 *
 * Emits zero bytes when inactive or suppressed for regulated/internal routes.
 * Eliminates inline `onload=` attributes so strict nonce CSP policies pass cleanly.
 */
final class SeasonalThemeRenderer
{
    /** @var array<string, list<string>> */
    private const SUPPRESSED_PATH_PREFIXES = [
        'loaneasyfinance' => ['/application', '/pre-contract', '/precontract', '/decision', '/nextstep', '/admin'],
        'iaccount' => ['/admin', '/dossier', '/report', '/reports', '/pdf', '/print', '/export'],
        'idecide' => ['/admin'],
        'partyplatform' => ['/admin'],
        'familyplatform' => [],
    ];

    /** @var list<string> Public marketing/info paths on LoanEasyFinance eligible for subtle snowfall */
    private const LOAN_EASY_PUBLIC_PARTICLE_PATHS = [
        '/',
        '/index',
        '/faq',
        '/about',
        '/policy',
        '/contact',
        '/calculator',
    ];

    /**
     * Determine whether seasonal theming must be suppressed for the active request path.
     */
    public static function shouldSuppressForPath(string $appKey, ?string $requestUri = null): bool
    {
        $normalizedApp = strtolower(trim($appKey));
        $prefixes = self::SUPPRESSED_PATH_PREFIXES[$normalizedApp] ?? [];
        if ($prefixes === []) {
            return false;
        }

        $path = self::extractNormalizedPath($requestUri);
        foreach ($prefixes as $prefix) {
            if ($path === $prefix || str_starts_with($path, $prefix . '/')) {
                return true;
            }
        }

        return false;
    }

    /**
     * Determine whether ambient particles should be disabled on the active path.
     */
    public static function shouldDisableParticlesForPath(string $appKey, ?string $requestUri = null): bool
    {
        $normalizedApp = strtolower(trim($appKey));
        if ($normalizedApp !== 'loaneasyfinance') {
            return false;
        }

        $path = self::extractNormalizedPath($requestUri);
        return !in_array($path, self::LOAN_EASY_PUBLIC_PARTICLE_PATHS, true);
    }

    /**
     * Render <head> stylesheet link + synchronous FOUC-prevention script.
     *
     * @param array<string, mixed> $options
     */
    public static function head(string $appKey, ?string $nonce = null, array $options = []): string
    {
        $theme = self::resolveTheme($appKey, $options);
        if ($theme === null) {
            return '';
        }

        $cssHref = is_string($options['css_href'] ?? null) && $options['css_href'] !== ''
            ? $options['css_href']
            : self::versionedAssetUrl('/public/css/seasonal-themes.css', $options);

        $nonceAttr = self::formatNonceAttribute($nonce);
        $json = json_encode(
            $theme,
            JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
        );
        if ($json === false) {
            $json = '{}';
        }

        $html = '<link rel="stylesheet" href="' . self::esc($cssHref) . '">' . "\n";
        $html .= '<script' . $nonceAttr . '>' . "\n";
        $html .= '  (function () {' . "\n";
        $html .= '    var theme = ' . $json . ';' . "\n";
        $html .= '    window.__SEASONAL_THEME__ = theme;' . "\n";
        $html .= '    var root = document.documentElement;' . "\n";
        $html .= '    var prefix = theme.storage_prefix || "seasonal_";' . "\n";
        $html .= '    root.setAttribute("data-seasonal-theme", theme.mode || "standard");' . "\n";
        $html .= '    if (theme.app_key) root.setAttribute("data-seasonal-app", theme.app_key);' . "\n";
        $html .= '    if (theme.intensity) root.setAttribute("data-seasonal-intensity", theme.intensity);' . "\n";
        $html .= '    try {' . "\n";
        $html .= '      var optOut = localStorage.getItem(prefix + "seasonal_opt_out") === "1";' . "\n";
        $html .= '      var fxOff = !theme.particles_enabled || localStorage.getItem(prefix + "seasonal_fx") === "off";' . "\n";
        $html .= '      var dismissed = localStorage.getItem(prefix + "seasonal_dismissed_" + (theme.mode || "standard") + "_" + new Date().getFullYear()) === "1";' . "\n";
        $html .= '      root.setAttribute("data-seasonal-opt-out", optOut ? "1" : "0");' . "\n";
        $html .= '      root.setAttribute("data-seasonal-fx", fxOff ? "off" : "on");' . "\n";
        $html .= '      root.setAttribute("data-seasonal-dismissed", dismissed ? "1" : "0");' . "\n";
        $html .= '    } catch (e) {}' . "\n";
        $html .= '  })();' . "\n";
        $html .= '</script>' . "\n";

        return $html;
    }

    /**
     * Render seasonal ambient canvas, banner ribbon, restore pill, and deferred controller script.
     *
     * @param array<string, mixed> $options
     */
    public static function chrome(string $appKey, ?string $nonce = null, array $options = []): string
    {
        $theme = self::resolveTheme($appKey, $options);
        if ($theme === null) {
            return '';
        }

        $mode = (string) ($theme['mode'] ?? 'standard');
        $label = (string) ($theme['label'] ?? 'Seasonal');
        $brandName = (string) ($theme['brand_name'] ?? 'Standard');
        $badgeText = (string) ($theme['badge_text'] ?? '');
        $subGreeting = (string) ($theme['sub_greeting'] ?? '');
        $particlesEnabled = !empty($theme['particles_enabled']);
        $fairyLights = !empty($theme['fairy_lights']);
        $ctaHref = is_string($theme['cta_href'] ?? null) ? $theme['cta_href'] : null;
        $ctaLabel = is_string($theme['cta_label'] ?? null) ? $theme['cta_label'] : null;

        $jsHref = is_string($options['js_href'] ?? null) && $options['js_href'] !== ''
            ? $options['js_href']
            : self::versionedAssetUrl('/public/js/seasonal-theme.js', $options);

        $nonceAttr = self::formatNonceAttribute($nonce);

        $out = '';
        if ($particlesEnabled) {
            $out .= '<canvas id="seasonalAmbientCanvas" aria-hidden="true"></canvas>' . "\n";
        }

        $out .= '<div class="seasonal-ribbon-wrap" id="seasonalRibbonWrap" role="region" aria-label="' . self::esc($label) . ' seasonal theme">' . "\n";
        $out .= '  <div class="seasonal-ribbon">' . "\n";

        if ($fairyLights) {
            $out .= '    <div class="seasonal-fairy-lights" aria-hidden="true">' . "\n";
            $out .= '      <span class="seasonal-fairy-dot seasonal-fairy-dot--gold"></span>' . "\n";
            $out .= '      <span class="seasonal-fairy-dot seasonal-fairy-dot--crimson"></span>' . "\n";
            $out .= '      <span class="seasonal-fairy-dot seasonal-fairy-dot--pine"></span>' . "\n";
            $out .= '      <span class="seasonal-fairy-dot seasonal-fairy-dot--gold"></span>' . "\n";
            $out .= '      <span class="seasonal-fairy-dot seasonal-fairy-dot--crimson"></span>' . "\n";
            $out .= '      <span class="seasonal-fairy-dot seasonal-fairy-dot--pine"></span>' . "\n";
            $out .= '      <span class="seasonal-fairy-dot seasonal-fairy-dot--gold"></span>' . "\n";
            $out .= '    </div>' . "\n";
        }

        $out .= '    <div class="seasonal-ribbon__identity">' . "\n";
        $out .= '      <span class="seasonal-ribbon__icon" aria-hidden="true">' . self::renderModeIconSvg($mode) . '</span>' . "\n";
        $out .= '      <div class="seasonal-ribbon__copy">' . "\n";
        $out .= '        <span class="seasonal-ribbon__title">' . self::esc($badgeText) . '</span>' . "\n";
        $out .= '        <span class="seasonal-ribbon__sub">' . self::esc($subGreeting) . '</span>' . "\n";
        $out .= '      </div>' . "\n";
        $out .= '    </div>' . "\n";

        $out .= '    <div class="seasonal-ribbon__actions">' . "\n";

        if ($ctaHref !== null && $ctaHref !== '' && $ctaLabel !== null && $ctaLabel !== '') {
            $out .= '      <a class="seasonal-ribbon__btn seasonal-ribbon__cta" href="' . self::esc($ctaHref) . '">' . self::esc($ctaLabel) . '</a>' . "\n";
        }

        if ($particlesEnabled) {
            $out .= '      <button type="button" class="seasonal-ribbon__btn" id="seasonalFxToggleBtn" aria-pressed="false" title="Pause or resume festive animations">' . "\n";
            $out .= '        <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M9.937 15.5A2 2 0 0 0 8.5 14.063l-6.135-1.582a.5.5 0 0 1 0-.962L8.5 9.936A2 2 0 0 0 9.937 8.5l1.582-6.135a.5.5 0 0 1 .963 0L14.063 8.5A2 2 0 0 0 15.5 9.937l6.135 1.581a.5.5 0 0 1 0 .964L15.5 14.063a2 2 0 0 0-1.437 1.437l-1.582 6.135a.5.5 0 0 1-.963 0z"/></svg>' . "\n";
            $out .= '        <span id="seasonalFxToggleLabel">Pause FX</span>' . "\n";
            $out .= '      </button>' . "\n";
        }

        $out .= '      <button type="button" class="seasonal-ribbon__btn" id="seasonalThemeOptOutBtn" aria-pressed="false" title="Switch back to standard ' . self::esc($brandName) . ' colours">' . "\n";
        $out .= '        <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="13.5" cy="6.5" r=".5" fill="currentColor"/><circle cx="17.5" cy="10.5" r=".5" fill="currentColor"/><circle cx="8.5" cy="7.5" r=".5" fill="currentColor"/><circle cx="6.5" cy="12.5" r=".5" fill="currentColor"/><path d="M12 2C6.5 2 2 6.5 2 12s4.5 10 10 10c.926 0 1.648-.746 1.648-1.688 0-.437-.18-.835-.437-1.125-.29-.289-.438-.652-.438-1.125a1.64 1.64 0 0 1 1.668-1.668h1.996c3.051 0 5.555-2.503 5.555-5.554C21.965 6.012 17.461 2 12 2z"/></svg>' . "\n";
        $out .= '        <span>Standard Look</span>' . "\n";
        $out .= '      </button>' . "\n";

        $out .= '      <button type="button" class="seasonal-ribbon__btn seasonal-ribbon__btn--icon" id="seasonalRibbonDismissBtn" aria-label="Dismiss festive banner" title="Dismiss festive banner">' . "\n";
        $out .= '        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M18 6L6 18M6 6l12 12"/></svg>' . "\n";
        $out .= '      </button>' . "\n";
        $out .= '    </div>' . "\n";
        $out .= '  </div>' . "\n";
        $out .= '</div>' . "\n";

        $out .= '<div class="seasonal-restore-wrap" id="seasonalRestoreWrap" hidden>' . "\n";
        $out .= '  <button type="button" class="seasonal-restore-pill" id="seasonalRestoreBtn" title="Restore ' . self::esc($label) . ' look">' . "\n";
        $out .= '    <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 2l2.1 6.2L20.5 10l-5.3 3.9L17 20.5 12 16.8 7 20.5l1.8-6.6L3.5 10l6.4-1.8L12 2z"/></svg>' . "\n";
        $out .= '    <span>Festive Look</span>' . "\n";
        $out .= '  </button>' . "\n";
        $out .= '</div>' . "\n";

        $out .= '<script' . $nonceAttr . ' src="' . self::esc($jsHref) . '" defer></script>' . "\n";

        return $out;
    }

    /**
     * @param array<string, mixed> $options
     * @return array<string, mixed>|null
     */
    private static function resolveTheme(string $appKey, array $options): ?array
    {
        if (!empty($options['suppress'])) {
            return null;
        }

        $requestUri = is_string($options['request_uri'] ?? null)
            ? $options['request_uri']
            : ($_SERVER['REQUEST_URI'] ?? '/');

        if (self::shouldSuppressForPath($appKey, $requestUri)) {
            return null;
        }

        $now = ($options['now'] ?? null) instanceof DateTimeInterface ? $options['now'] : null;
        $preview = is_string($options['preview'] ?? null) ? $options['preview'] : null;

        $theme = ($now !== null || $preview !== null)
            ? SeasonalThemeService::resolve($now, $preview, $appKey)
            : SeasonalThemeService::current($appKey);

        if (empty($theme['is_active'])) {
            return null;
        }

        if (array_key_exists('dark_surface', $options)) {
            $theme['default_dark_surface'] = (bool) $options['dark_surface'];
        }

        if (array_key_exists('particles_enabled', $options)) {
            $theme['particles_enabled'] = (bool) $options['particles_enabled'];
        } elseif (self::shouldDisableParticlesForPath($appKey, $requestUri)) {
            $theme['particles_enabled'] = false;
        }

        return $theme;
    }

    private static function extractNormalizedPath(?string $requestUri): string
    {
        $raw = $requestUri ?? ($_SERVER['REQUEST_URI'] ?? '/');
        $parsed = parse_url($raw, PHP_URL_PATH);
        $path = is_string($parsed) && $parsed !== '' ? strtolower(trim($parsed)) : '/';
        if ($path !== '/') {
            $path = rtrim($path, '/');
        }
        return $path === '' ? '/' : $path;
    }

    private static function formatNonceAttribute(?string $nonce): string
    {
        $candidate = $nonce;
        if (($candidate === null || $candidate === '') && defined('CSP_NONCE')) {
            $constVal = constant('CSP_NONCE');
            $candidate = is_string($constVal) ? $constVal : null;
        }
        if ($candidate !== null && preg_match('/^[A-Za-z0-9+\/=_-]{8,128}$/', $candidate) === 1) {
            return ' nonce="' . htmlspecialchars($candidate, ENT_QUOTES, 'UTF-8') . '"';
        }
        return '';
    }

    /**
     * @param array<string, mixed> $options
     */
    private static function versionedAssetUrl(string $publicPath, array $options): string
    {
        if (is_string($options['app_root'] ?? null) && $options['app_root'] !== '') {
            $appRoot = rtrim($options['app_root'], '/');
        } else {
            // .../vendor/modernman00/shared-lib/src/Theme -> 5 levels up is app root
            $candidate = dirname(__DIR__, 5);
            $appRoot = is_dir($candidate . '/public') ? $candidate : dirname(__DIR__, 4);
        }

        $fullPath = $appRoot . $publicPath;
        $ver = is_file($fullPath) ? (string) @filemtime($fullPath) : '1';
        if ($ver === '' || $ver === '0') {
            $ver = '1';
        }
        return $publicPath . '?v=' . $ver;
    }

    private static function renderModeIconSvg(string $mode): string
    {
        return match ($mode) {
            SeasonalThemeService::MODE_CHRISTMAS => '<svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M12 2L7.5 8.5h3L6 14h3.5L5 20h14l-4.5-6H18l-4.5-5.5h3L12 2z" fill="currentColor" fill-opacity="0.2"/><path d="M12 20v2"/></svg>',
            SeasonalThemeService::MODE_VALENTINES,
            SeasonalThemeService::MODE_MOTHERS_DAY => '<svg width="20" height="20" viewBox="0 0 24 24" fill="currentColor" fill-opacity="0.25" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round"><path d="M19 14c1.49-1.46 3-3.21 3-5.5A5.5 5.5 0 0 0 16.5 3c-1.76 0-3 .5-4.5 2-1.5-1.5-2.74-2-4.5-2A5.5 5.5 0 0 0 2 8.5c0 2.3 1.5 4.05 3 5.5l7 7Z"/></svg>',
            SeasonalThemeService::MODE_EID_FITR,
            SeasonalThemeService::MODE_EID_ADHA => '<svg width="20" height="20" viewBox="0 0 24 24" fill="currentColor" fill-opacity="0.2" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round"><path d="M12 3a6 6 0 0 0 9 9 9 9 0 1 1-9-9Z"/></svg>',
            SeasonalThemeService::MODE_DIWALI => '<svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round"><path d="M12 3c1.5 2.5 2.5 4.2 2.5 6a2.5 2.5 0 0 1-5 0c0-1.8 1-3.5 2.5-6Z" fill="currentColor" fill-opacity="0.3"/><path d="M4 14h16c0 3.5-3.5 6-8 6s-8-2.5-8-6Z" fill="currentColor" fill-opacity="0.18"/></svg>',
            default => '<svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round"><path d="M12 2l2.1 6.2L20.5 10l-5.3 3.9L17 20.5 12 16.8 7 20.5l1.8-6.6L3.5 10l6.4-1.8L12 2z" fill="currentColor" fill-opacity="0.22"/></svg>',
        };
    }

    private static function esc(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
    }
}
