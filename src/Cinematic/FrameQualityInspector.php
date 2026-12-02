<?php

declare(strict_types=1);

namespace Src\Cinematic;

/**
 * FrameQualityInspector
 *
 * Step 3 of the Sovereign Motion Design Workflow (Build With Automated Checks).
 * Runs deterministic, £0 visual & motion quality checks against palettes, pacing,
 * caption density, camera choreography, and greybox approval gates before or alongside
 * Playwright/still-frame inspection.
 */
final class FrameQualityInspector
{
    public const MIN_WCAG_AA_CONTRAST = 4.5;
    public const MAX_WORDS_PER_SECOND = 4.5;

    /**
     * WCAG 2.1 contrast ratio between two #RRGGBB hex colours (1.0 to 21.0).
     */
    public static function contrastRatio(string $hexA, string $hexB): float
    {
        $l1 = self::relativeLuminance($hexA);
        $l2 = self::relativeLuminance($hexB);
        $bright = max($l1, $l2);
        $dark = min($l1, $l2);

        return round(($bright + 0.05) / ($dark + 0.05), 2);
    }

    /**
     * Inspect a ShotGraph + timeline + ReferenceBrief for motion and accessibility defects.
     *
     * @param array<int, array{shotId: string, startSec: float, endSec: float, durationSec: float, snapped: bool}> $timeline
     * @param array{storyboardApproved?: bool} $options
     * @return array{
     *     passed: bool,
     *     score: int,
     *     tier: string,
     *     contrastBody: float,
     *     contrastSurface: float,
     *     checks: array<int, array{id: string, passed: bool, severity: string, message: string}>,
     *     warnings: array<int, string>
     * }
     */
    public static function inspect(
        ShotGraph $graph,
        array $timeline,
        ReferenceBrief $brief,
        array $options = []
    ): array {
        $palette = $brief->getPalette();
        $contrastBody = self::contrastRatio($palette['text'], $palette['bg']);
        $contrastSurface = self::contrastRatio($palette['text'], $palette['surface']);
        $shots = $graph->getShots();

        $checks = [];
        $warnings = [];

        $bodyOk = $contrastBody >= self::MIN_WCAG_AA_CONTRAST;
        $checks[] = [
            'id'       => 'wcag_contrast_body',
            'passed'   => $bodyOk,
            'severity' => $bodyOk ? 'ok' : 'error',
            'message'  => sprintf('Body text contrast against canvas is %.2f:1 (minimum 4.50:1).', $contrastBody),
        ];

        $surfaceOk = $contrastSurface >= self::MIN_WCAG_AA_CONTRAST;
        $checks[] = [
            'id'       => 'wcag_contrast_surface',
            'passed'   => $surfaceOk,
            'severity' => $surfaceOk ? 'ok' : 'error',
            'message'  => sprintf('Body text contrast against card surface is %.2f:1 (minimum 4.50:1).', $contrastSurface),
        ];

        $totalSec = $timeline === [] ? 0.0 : (float) $timeline[count($timeline) - 1]['endSec'];
        $pacingOk = $totalSec > 0.0 && $totalSec <= ShotRenderer::MAX_FILM_SECONDS;
        $checks[] = [
            'id'       => 'timeline_pacing',
            'passed'   => $pacingOk,
            'severity' => $pacingOk ? 'ok' : 'error',
            'message'  => sprintf('Total sequence duration is %.1fs across %d shots.', $totalSec, count($shots)),
        ];

        $denseShots = [];
        $staticRun = 0;
        $maxStaticRun = 0;
        foreach ($shots as $i => $shot) {
            $dur = max(0.5, (float) ($timeline[$i]['durationSec'] ?? $shot['durationSec']));
            $words = str_word_count($shot['prompt']);
            if ($words > 0 && ($words / $dur) > self::MAX_WORDS_PER_SECOND) {
                $denseShots[] = $shot['id'];
            }
            if ($shot['camera'] === 'static') {
                $staticRun++;
                $maxStaticRun = max($maxStaticRun, $staticRun);
            } else {
                $staticRun = 0;
            }
        }

        $captionsOk = $denseShots === [];
        $checks[] = [
            'id'       => 'caption_readability',
            'passed'   => $captionsOk,
            'severity' => $captionsOk ? 'ok' : 'warning',
            'message'  => $captionsOk
                ? 'All shot captions stay within readable pacing (<= 4.5 words/sec).'
                : 'Dense caption pacing detected in: ' . implode(', ', $denseShots) . '.',
        ];
        if (!$captionsOk) {
            $warnings[] = 'Consider splitting or lengthening shots with dense caption text: ' . implode(', ', $denseShots);
        }

        $is3dTier = $brief->getTier() !== ReferenceBrief::TIER_LEVEL1_2D;
        $cameraVarietyOk = !$is3dTier || $maxStaticRun < 3 || count($shots) < 3;
        $checks[] = [
            'id'       => 'camera_variety',
            'passed'   => $cameraVarietyOk,
            'severity' => $cameraVarietyOk ? 'ok' : 'warning',
            'message'  => $cameraVarietyOk
                ? 'Camera motion variety matches the selected production tier.'
                : 'Three or more consecutive static shots in a 3D tier; add dolly, pan, or orbit motion.',
        ];
        if (!$cameraVarietyOk) {
            $warnings[] = 'Add dynamic camera movement (dolly/pan/zoom) for Level 2/3 spatial depth.';
        }

        $storyboardApproved = (bool) ($options['storyboardApproved'] ?? false);
        $greyboxGateOk = $brief->getTier() !== ReferenceBrief::TIER_LEVEL3_ASSET_PIPELINE
            || $brief->isGreybox()
            || $storyboardApproved;
        $checks[] = [
            'id'       => 'greybox_approval_gate',
            'passed'   => $greyboxGateOk,
            'severity' => $greyboxGateOk ? 'ok' : 'warning',
            'message'  => $greyboxGateOk
                ? 'Storyboard/greybox approval gate satisfied.'
                : 'Level 3 asset pipeline recommends approving a greybox storyboard before final render.',
        ];
        if (!$greyboxGateOk) {
            $warnings[] = 'Preview and approve a greybox storyboard contact sheet before full Level 3 rendering.';
        }

        $hardPassed = $bodyOk && $surfaceOk && $pacingOk;
        $passedCount = 0;
        foreach ($checks as $c) {
            if ($c['passed']) {
                $passedCount++;
            }
        }
        $score = (int) round(($passedCount / max(1, count($checks))) * 100);

        return [
            'passed'          => $hardPassed,
            'score'           => $score,
            'tier'            => $brief->getTier(),
            'contrastBody'    => $contrastBody,
            'contrastSurface' => $contrastSurface,
            'checks'          => $checks,
            'warnings'        => $warnings,
        ];
    }

    /**
     * Inspect generic scene/chapter lists (e.g., Weekly Report or Remotion Explainer).
     *
     * @param array<int, array<string, mixed>> $scenes
     * @return array{
     *     passed: bool,
     *     score: int,
     *     tier: string,
     *     contrastBody: float,
     *     contrastSurface: float,
     *     checks: array<int, array{id: string, passed: bool, severity: string, message: string}>,
     *     warnings: array<int, string>
     * }
     */
    public static function inspectScenes(array $scenes, ReferenceBrief $brief): array
    {
        $palette = $brief->getPalette();
        $contrastBody = self::contrastRatio($palette['text'], $palette['bg']);
        $contrastSurface = self::contrastRatio($palette['text'], $palette['surface']);

        $totalSec = 0.0;
        $denseScenes = [];
        foreach (array_values($scenes) as $idx => $scene) {
            $dur = max(0.5, (float) ($scene['duration'] ?? $scene['durationSec'] ?? 4.0));
            $totalSec += $dur;
            $narration = (string) ($scene['narration'] ?? $scene['title'] ?? '');
            if (str_word_count($narration) / $dur > self::MAX_WORDS_PER_SECOND) {
                $denseScenes[] = (string) ($scene['id'] ?? 'scene_' . ($idx + 1));
            }
        }

        $bodyOk = $contrastBody >= self::MIN_WCAG_AA_CONTRAST;
        $surfaceOk = $contrastSurface >= self::MIN_WCAG_AA_CONTRAST;
        $pacingOk = count($scenes) > 0 && $totalSec >= 3.0 && $totalSec <= 300.0;
        $captionsOk = $denseScenes === [];

        $checks = [
            [
                'id'       => 'wcag_contrast_body',
                'passed'   => $bodyOk,
                'severity' => $bodyOk ? 'ok' : 'error',
                'message'  => sprintf('Canvas text contrast is %.2f:1 (minimum 4.50:1).', $contrastBody),
            ],
            [
                'id'       => 'wcag_contrast_surface',
                'passed'   => $surfaceOk,
                'severity' => $surfaceOk ? 'ok' : 'error',
                'message'  => sprintf('Card surface text contrast is %.2f:1 (minimum 4.50:1).', $contrastSurface),
            ],
            [
                'id'       => 'timeline_pacing',
                'passed'   => $pacingOk,
                'severity' => $pacingOk ? 'ok' : 'error',
                'message'  => sprintf('Sequence covers %.1fs across %d scenes.', $totalSec, count($scenes)),
            ],
            [
                'id'       => 'caption_readability',
                'passed'   => $captionsOk,
                'severity' => $captionsOk ? 'ok' : 'warning',
                'message'  => $captionsOk
                    ? 'All scene narrations fit readable caption pacing.'
                    : 'Dense narration detected in: ' . implode(', ', $denseScenes) . '.',
            ],
        ];

        $warnings = $captionsOk ? [] : ['Trim or extend duration for dense narration scenes: ' . implode(', ', $denseScenes)];
        $passedCount = count(array_filter($checks, static fn (array $c): bool => $c['passed']));

        return [
            'passed'          => $bodyOk && $surfaceOk && $pacingOk,
            'score'           => (int) round(($passedCount / count($checks)) * 100),
            'tier'            => $brief->getTier(),
            'contrastBody'    => $contrastBody,
            'contrastSurface' => $contrastSurface,
            'checks'          => $checks,
            'warnings'        => $warnings,
        ];
    }

    private static function relativeLuminance(string $hex): float
    {
        $clean = ltrim(strtolower(trim($hex)), '#');
        if (strlen($clean) !== 6 || !ctype_xdigit($clean)) {
            return 0.0;
        }
        $channels = [
            hexdec(substr($clean, 0, 2)) / 255.0,
            hexdec(substr($clean, 2, 2)) / 255.0,
            hexdec(substr($clean, 4, 2)) / 255.0,
        ];
        $linear = array_map(
            static fn (float $c): float => $c <= 0.03928 ? $c / 12.92 : (($c + 0.055) / 1.055) ** 2.4,
            $channels
        );

        return 0.2126 * $linear[0] + 0.7152 * $linear[1] + 0.0722 * $linear[2];
    }
}
