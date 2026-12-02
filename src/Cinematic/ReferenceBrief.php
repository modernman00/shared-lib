<?php

declare(strict_types=1);

namespace Src\Cinematic;

use Src\Exceptions\ValidationException;

/**
 * ReferenceBrief
 *
 * Step 1 of the Sovereign Motion Design Workflow (Gather References & Declare Tier).
 * Immutable, strictly validated creative direction pack capturing aesthetic preset,
 * production level (Level 1 2D JS/FFmpeg, Level 2 3D WebGL/Stage, Level 3 3D Asset/Greybox),
 * WCAG-AA verified palette tokens, lighting mood, motion curve, and safe reference URLs.
 *
 * Zero I/O, zero network fetches, £0 recurring cost.
 */
final class ReferenceBrief
{
    public const TIER_LEVEL1_2D = 'level1_2d';
    public const TIER_LEVEL2_3D_STAGE = 'level2_3d_stage';
    public const TIER_LEVEL3_ASSET_PIPELINE = 'level3_asset_pipeline';

    public const ALLOWED_TIERS = [
        self::TIER_LEVEL1_2D,
        self::TIER_LEVEL2_3D_STAGE,
        self::TIER_LEVEL3_ASSET_PIPELINE,
    ];

    public const ALLOWED_CURVES = ['snappy', 'smooth', 'dramatic', 'linear'];
    public const ALLOWED_LIGHTING = ['studio', 'dramatic', 'daylight', 'noir'];
    public const ALLOWED_PLATFORMS = ['instagram', 'x', 'youtube', 'tiktok', 'internal', 'other'];
    public const MAX_REFERENCES = 8;

    /**
     * Curated sovereign visual reference presets with WCAG-AA (>= 4.5:1) verified text palettes.
     *
     * @return array<string, array{
     *     id: string,
     *     label: string,
     *     summary: string,
     *     defaultTier: string,
     *     motionCurve: string,
     *     lightingMood: string,
     *     palette: array{bg: string, surface: string, primary: string, accent: string, text: string}
     * }>
     */
    public static function presets(): array
    {
        return [
            'editorial_telemetry' => [
                'id'           => 'editorial_telemetry',
                'label'        => 'Editorial Telemetry',
                'summary'      => 'Crisp slate canvas with cyan telemetry accents for analytical data stories and explainers.',
                'defaultTier'  => self::TIER_LEVEL1_2D,
                'motionCurve'  => 'snappy',
                'lightingMood' => 'studio',
                'palette'      => [
                    'bg'      => '#071324',
                    'surface' => '#0f172a',
                    'primary' => '#38bdf8',
                    'accent'  => '#34d399',
                    'text'    => '#f8fafc',
                ],
            ],
            'architectural_noir' => [
                'id'           => 'architectural_noir',
                'label'        => 'Architectural Noir',
                'summary'      => 'High-contrast obsidian framing with warm amber rim light for high-stakes decision narratives.',
                'defaultTier'  => self::TIER_LEVEL2_3D_STAGE,
                'motionCurve'  => 'dramatic',
                'lightingMood' => 'noir',
                'palette'      => [
                    'bg'      => '#090d16',
                    'surface' => '#141c2c',
                    'primary' => '#fbbf24',
                    'accent'  => '#38f8ee',
                    'text'    => '#f8fafc',
                ],
            ],
            'warm_documentary' => [
                'id'           => 'warm_documentary',
                'label'        => 'Warm Documentary',
                'summary'      => 'Human-centred charcoal warmth with emerald clarity highlights for reflective weekly reports.',
                'defaultTier'  => self::TIER_LEVEL1_2D,
                'motionCurve'  => 'smooth',
                'lightingMood' => 'daylight',
                'palette'      => [
                    'bg'      => '#111827',
                    'surface' => '#1f2937',
                    'primary' => '#34d399',
                    'accent'  => '#f59e0b',
                    'text'    => '#f9fafb',
                ],
            ],
            'kinetic_broadcast' => [
                'id'           => 'kinetic_broadcast',
                'label'        => 'Kinetic Broadcast',
                'summary'      => 'Punchy studio indigo and sky-blue broadcast system built for 1080p kinetic typography tours.',
                'defaultTier'  => self::TIER_LEVEL1_2D,
                'motionCurve'  => 'snappy',
                'lightingMood' => 'studio',
                'palette'      => [
                    'bg'      => '#070b14',
                    'surface' => '#131c31',
                    'primary' => '#38bdf8',
                    'accent'  => '#818cf8',
                    'text'    => '#f8fafc',
                ],
            ],
            'tactile_3d_stage' => [
                'id'           => 'tactile_3d_stage',
                'label'        => 'Tactile 3D Stage',
                'summary'      => 'Deep maritime theatre with cyan key light and amber depth markers for interactive 3D games and greybox previews.',
                'defaultTier'  => self::TIER_LEVEL3_ASSET_PIPELINE,
                'motionCurve'  => 'dramatic',
                'lightingMood' => 'dramatic',
                'palette'      => [
                    'bg'      => '#07131d',
                    'surface' => '#0e2231',
                    'primary' => '#38f8ee',
                    'accent'  => '#ffbf69',
                    'text'    => '#f8fafc',
                ],
            ],
        ];
    }

    /**
     * @param array{bg: string, surface: string, primary: string, accent: string, text: string} $palette
     * @param array<int, array{platform: string, label: string, url: ?string, note: string}> $referenceSources
     */
    private function __construct(
        private readonly string $aesthetic,
        private readonly string $tier,
        private readonly array $palette,
        private readonly string $motionCurve,
        private readonly string $lightingMood,
        private readonly bool $greybox,
        private readonly string $note,
        private readonly array $referenceSources,
    ) {
    }

    /**
     * @param array<string, mixed> $payload
     * @throws ValidationException
     */
    public static function fromArray(array $payload = []): self
    {
        $presets = self::presets();
        $aesthetic = (string) ($payload['aesthetic'] ?? 'editorial_telemetry');
        if (!isset($presets[$aesthetic])) {
            throw new ValidationException('Unsupported aesthetic reference preset.');
        }

        $preset = $presets[$aesthetic];
        $tier = (string) ($payload['tier'] ?? $preset['defaultTier']);
        if (!in_array($tier, self::ALLOWED_TIERS, true)) {
            throw new ValidationException('Unsupported production tier.');
        }

        $motionCurve = (string) ($payload['motionCurve'] ?? $preset['motionCurve']);
        if (!in_array($motionCurve, self::ALLOWED_CURVES, true)) {
            throw new ValidationException('Unsupported motion curve.');
        }

        $lightingMood = (string) ($payload['lightingMood'] ?? $preset['lightingMood']);
        if (!in_array($lightingMood, self::ALLOWED_LIGHTING, true)) {
            throw new ValidationException('Unsupported lighting mood.');
        }

        $palette = $preset['palette'];
        if (isset($payload['palette']) && is_array($payload['palette'])) {
            foreach (['bg', 'surface', 'primary', 'accent', 'text'] as $key) {
                if (isset($payload['palette'][$key]) && is_string($payload['palette'][$key])) {
                    $hex = strtolower(trim($payload['palette'][$key]));
                    if (preg_match('/^#[0-9a-f]{6}$/', $hex) !== 1) {
                        throw new ValidationException('Invalid hex colour for palette.' . $key);
                    }
                    $palette[$key] = $hex;
                }
            }
        }

        $note = self::cleanText((string) ($payload['note'] ?? ''), 300);
        $greybox = (bool) ($payload['greybox'] ?? false);

        $rawSources = $payload['referenceSources'] ?? [];
        if (!is_array($rawSources)) {
            throw new ValidationException('Reference sources must be a list.');
        }
        if (count($rawSources) > self::MAX_REFERENCES) {
            throw new ValidationException('A reference brief may contain at most ' . self::MAX_REFERENCES . ' references.');
        }

        $sources = [];
        foreach ($rawSources as $src) {
            if (!is_array($src)) {
                throw new ValidationException('Each reference source must be an object.');
            }
            $platform = strtolower(trim((string) ($src['platform'] ?? 'other')));
            if (!in_array($platform, self::ALLOWED_PLATFORMS, true)) {
                throw new ValidationException('Unsupported reference platform.');
            }
            $label = self::cleanText((string) ($src['label'] ?? ''), 80);
            if ($label === '') {
                throw new ValidationException('Each reference source requires a label.');
            }
            $url = null;
            if (isset($src['url']) && is_string($src['url']) && trim($src['url']) !== '') {
                $url = self::validateSafeReferenceUrl(trim($src['url']));
            }
            $sources[] = [
                'platform' => $platform,
                'label'    => $label,
                'url'      => $url,
                'note'     => self::cleanText((string) ($src['note'] ?? ''), 200),
            ];
        }

        return new self($aesthetic, $tier, $palette, $motionCurve, $lightingMood, $greybox, $note, $sources);
    }

    /**
     * Validates an external visual reference URL strictly as HTTPS and blocks private/loopback SSRF targets
     * including IPv6 loopback, IPv4-mapped IPv6, trailing-dot hostnames, and integer/octal/hex IP encodings.
     *
     * @throws ValidationException
     */
    private static function validateSafeReferenceUrl(string $url): string
    {
        if (strlen($url) > 512 || preg_match('/[\x00-\x1F\x7F\s]/', $url) === 1) {
            throw new ValidationException('Invalid reference URL.');
        }
        $parts = parse_url($url);
        if (!is_array($parts) || strtolower((string) ($parts['scheme'] ?? '')) !== 'https') {
            throw new ValidationException('Reference URLs must use HTTPS.');
        }
        if (isset($parts['user']) || isset($parts['pass'])) {
            throw new ValidationException('Reference URLs must not contain credentials.');
        }

        $rawHost = strtolower((string) ($parts['host'] ?? ''));
        $host = rtrim($rawHost, '.');
        if (str_starts_with($host, '[') && str_ends_with($host, ']')) {
            $host = substr($host, 1, -1);
        }

        if (
            $host === ''
            || $host === 'localhost'
            || $host === 'ip6-localhost'
            || str_ends_with($host, '.localhost')
            || str_ends_with($host, '.local')
            || str_ends_with($host, '.localdomain')
            || str_ends_with($host, '.internal')
        ) {
            throw new ValidationException('Reference URL host is not permitted.');
        }

        // Reject bare numeric, hexadecimal, or octal IPv4 representations (e.g. 2130706433, 0x7f000001, 0177.0.0.1)
        if (preg_match('/^(?:0x[0-9a-f]+|\d+)$/i', $host) === 1 || preg_match('/^(?:0[0-7]+|0x[0-9a-f]+)(?:\.(?:0[0-7]+|0x[0-9a-f]+|\d+)){1,3}$/i', $host) === 1) {
            throw new ValidationException('Numeric or encoded IP reference URLs are not permitted.');
        }

        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            if (filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
                throw new ValidationException('Private or reserved IP reference URLs are not permitted.');
            }
            // Inspect IPv4-mapped IPv6 addresses (e.g. ::ffff:127.0.0.1 or ::ffff:7f00:1)
            $packed = @inet_pton($host);
            if ($packed !== false && strlen($packed) === 16 && str_starts_with($packed, "\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\xff\xff")) {
                $mappedV4 = @inet_ntop(substr($packed, 12, 4));
                if ($mappedV4 === false || filter_var($mappedV4, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
                    throw new ValidationException('Private or reserved IP reference URLs are not permitted.');
                }
            }
        }

        return $url;
    }

    private static function cleanText(string $raw, int $maxLen): string
    {
        $clean = trim((string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $raw));
        if (strlen($clean) > $maxLen) {
            throw new ValidationException('Reference text exceeds maximum length.');
        }

        return $clean;
    }

    public function getAesthetic(): string
    {
        return $this->aesthetic;
    }

    public function getTier(): string
    {
        return $this->tier;
    }

    /** @return array{bg: string, surface: string, primary: string, accent: string, text: string} */
    public function getPalette(): array
    {
        return $this->palette;
    }

    public function getMotionCurve(): string
    {
        return $this->motionCurve;
    }

    public function getLightingMood(): string
    {
        return $this->lightingMood;
    }

    public function isGreybox(): bool
    {
        return $this->greybox;
    }

    public function getNote(): string
    {
        return $this->note;
    }

    /** @return array<int, array{platform: string, label: string, url: ?string, note: string}> */
    public function getReferenceSources(): array
    {
        return $this->referenceSources;
    }

    /**
     * @return array{
     *     aesthetic: string,
     *     tier: string,
     *     palette: array{bg: string, surface: string, primary: string, accent: string, text: string},
     *     motionCurve: string,
     *     lightingMood: string,
     *     greybox: bool,
     *     note: string,
     *     referenceSources: array<int, array{platform: string, label: string, url: ?string, note: string}>
     * }
     */
    public function toArray(): array
    {
        return [
            'aesthetic'        => $this->aesthetic,
            'tier'             => $this->tier,
            'palette'          => $this->palette,
            'motionCurve'      => $this->motionCurve,
            'lightingMood'     => $this->lightingMood,
            'greybox'          => $this->greybox,
            'note'             => $this->note,
            'referenceSources' => $this->referenceSources,
        ];
    }
}
