<?php

declare(strict_types=1);

namespace Src\Cinematic;

use Src\Exceptions\ValidationException;

/**
 * StoryboardContactSheet
 *
 * Step 2 of the Sovereign Motion Design Workflow (Storyboard First).
 * Produces 3, 6, 9, or 12 deterministic keyframe beat stills (with optional Level-3
 * greybox wireframe preview) and an approval digest before committing compute to
 * full multi-frame rendering.
 *
 * Zero I/O, zero external APIs, £0 recurring cost.
 */
final class StoryboardContactSheet
{
    public const ALLOWED_BEAT_COUNTS = [3, 6, 9, 12];

    /**
     * Build a keyframe contact sheet from a validated ShotGraph and AudioFirstPlanner timeline.
     *
     * @param array<int, array{shotId: string, startSec: float, endSec: float, durationSec: float, snapped: bool}> $timeline
     * @return array{
     *     beatCount: int,
     *     greybox: bool,
     *     tier: string,
     *     aesthetic: string,
     *     totalDurationSec: float,
     *     approvalHash: string,
     *     beats: array<int, array{
     *         beatIndex: int,
     *         shotId: string,
     *         timestampSec: float,
     *         camera: string,
     *         audioIntent: string,
     *         continuityKey: string,
     *         label: string,
     *         greybox: bool,
     *         svgMarkup: string
     *     }>
     * }
     * @throws ValidationException
     */
    public static function fromShotGraph(
        ShotGraph $graph,
        array $timeline,
        IdentityLock $lock,
        ReferenceBrief $brief,
        int $beatCount = 6,
        ?bool $greyboxOverride = null
    ): array {
        if (!in_array($beatCount, self::ALLOWED_BEAT_COUNTS, true)) {
            throw new ValidationException('Beat count must be 3, 6, 9, or 12.');
        }

        $shots = $graph->getShots();
        if (count($timeline) !== count($shots)) {
            throw new ValidationException('Timeline does not match the shot graph.');
        }

        $total = $timeline === [] ? 0.0 : (float) $timeline[count($timeline) - 1]['endSec'];
        $greybox = $greyboxOverride ?? $brief->isGreybox();
        $palette = $brief->getPalette();

        $beats = [];
        for ($i = 0; $i < $beatCount; $i++) {
            $fraction = $i / ($beatCount - 1);
            $ts = round($total * $fraction, 3);
            $shotIdx = self::locateShotIndex($timeline, $ts);
            $shot = $shots[$shotIdx];
            $identity = $lock->forShot($shot['continuityKey']);

            $label = $shot['prompt'] !== '' ? $shot['prompt'] : ('Shot ' . ($shotIdx + 1) . ' (' . $shot['camera'] . ')');
            $svg = self::renderBeatSvg(
                $i + 1,
                $beatCount,
                $ts,
                $shot['camera'],
                $label,
                $palette,
                $greybox,
                $identity['seed']
            );

            $beats[] = [
                'beatIndex'     => $i + 1,
                'shotId'        => $shot['id'],
                'timestampSec'  => $ts,
                'camera'        => $shot['camera'],
                'audioIntent'   => $shot['audioIntent'],
                'continuityKey' => $shot['continuityKey'],
                'label'         => mb_substr($label, 0, 120),
                'greybox'       => $greybox,
                'svgMarkup'     => $svg,
            ];
        }

        return [
            'beatCount'        => $beatCount,
            'greybox'          => $greybox,
            'tier'             => $brief->getTier(),
            'aesthetic'        => $brief->getAesthetic(),
            'totalDurationSec' => round($total, 3),
            'approvalHash'     => self::computeApprovalHash($shots, $brief, $beatCount),
            'beats'            => $beats,
        ];
    }

    /**
     * Build a keyframe contact sheet from generic scenes/chapters (e.g., ExplainerStoryboard or Weekly Report).
     *
     * @param array<int, array<string, mixed>> $scenes
     * @return array{
     *     beatCount: int,
     *     greybox: bool,
     *     tier: string,
     *     aesthetic: string,
     *     totalDurationSec: float,
     *     approvalHash: string,
     *     beats: array<int, array{
     *         beatIndex: int,
     *         shotId: string,
     *         timestampSec: float,
     *         camera: string,
     *         audioIntent: string,
     *         continuityKey: string,
     *         label: string,
     *         greybox: bool,
     *         svgMarkup: string
     *     }>
     * }
     * @throws ValidationException
     */
    public static function fromScenes(
        array $scenes,
        ReferenceBrief $brief,
        int $beatCount = 6,
        ?bool $greyboxOverride = null
    ): array {
        if (!in_array($beatCount, self::ALLOWED_BEAT_COUNTS, true)) {
            throw new ValidationException('Beat count must be 3, 6, 9, or 12.');
        }
        if ($scenes === []) {
            throw new ValidationException('At least one scene is required for a storyboard contact sheet.');
        }

        $timeline = [];
        $normalised = [];
        $cursor = 0.0;
        foreach (array_values($scenes) as $idx => $scene) {
            $dur = max(0.5, (float) ($scene['duration'] ?? $scene['durationSec'] ?? 4.0));
            $id = (string) ($scene['id'] ?? 'scene-' . ($idx + 1));
            $title = (string) ($scene['title'] ?? $scene['label'] ?? ('Scene ' . ($idx + 1)));
            $camera = is_string($scene['camera'] ?? null) ? $scene['camera'] : 'static';
            $timeline[] = [
                'shotId'      => $id,
                'startSec'    => round($cursor, 3),
                'endSec'      => round($cursor + $dur, 3),
                'durationSec' => round($dur, 3),
                'snapped'     => false,
            ];
            $normalised[] = [
                'id'            => $id,
                'durationSec'   => round($dur, 3),
                'camera'        => $camera,
                'audioIntent'   => (string) ($scene['audioIntent'] ?? 'dialogue'),
                'continuityKey' => (string) ($scene['stage'] ?? 'default'),
                'prompt'        => $title,
            ];
            $cursor += $dur;
        }

        $total = round($cursor, 3);
        $greybox = $greyboxOverride ?? $brief->isGreybox();
        $palette = $brief->getPalette();

        $beats = [];
        for ($i = 0; $i < $beatCount; $i++) {
            $fraction = $i / ($beatCount - 1);
            $ts = round($total * $fraction, 3);
            $shotIdx = self::locateShotIndex($timeline, $ts);
            $shot = $normalised[$shotIdx];
            $svg = self::renderBeatSvg(
                $i + 1,
                $beatCount,
                $ts,
                $shot['camera'],
                $shot['prompt'],
                $palette,
                $greybox,
                100 + $i * 37
            );
            $beats[] = [
                'beatIndex'     => $i + 1,
                'shotId'        => $shot['id'],
                'timestampSec'  => $ts,
                'camera'        => $shot['camera'],
                'audioIntent'   => $shot['audioIntent'],
                'continuityKey' => $shot['continuityKey'],
                'label'         => mb_substr($shot['prompt'], 0, 120),
                'greybox'       => $greybox,
                'svgMarkup'     => $svg,
            ];
        }

        return [
            'beatCount'        => $beatCount,
            'greybox'          => $greybox,
            'tier'             => $brief->getTier(),
            'aesthetic'        => $brief->getAesthetic(),
            'totalDurationSec' => $total,
            'approvalHash'     => self::computeApprovalHash($normalised, $brief, $beatCount),
            'beats'            => $beats,
        ];
    }

    /**
     * Verifies a client-supplied approval hash against the canonical ShotGraph + ReferenceBrief.
     */
    public static function verifyApprovalHash(
        ShotGraph $graph,
        ReferenceBrief $brief,
        string $providedHash,
        int $beatCount = 6
    ): bool {
        if ($providedHash === '' || !in_array($beatCount, self::ALLOWED_BEAT_COUNTS, true)) {
            return false;
        }
        $expected = self::computeApprovalHash($graph->getShots(), $brief, $beatCount);

        return hash_equals($expected, $providedHash);
    }

    /**
     * @param array<int, array<string, mixed>> $shots
     */
    private static function computeApprovalHash(array $shots, ReferenceBrief $brief, int $beatCount): string
    {
        $canonical = json_encode([
            'beatCount' => $beatCount,
            'aesthetic' => $brief->getAesthetic(),
            'tier'      => $brief->getTier(),
            'shots'     => array_map(static fn (array $s): array => [
                'id'       => (string) ($s['id'] ?? ''),
                'duration' => (float) ($s['durationSec'] ?? 0.0),
                'camera'   => (string) ($s['camera'] ?? 'static'),
                'prompt'   => (string) ($s['prompt'] ?? ''),
            ], $shots),
        ]);

        return hash('sha256', (string) $canonical);
    }

    /**
     * @param array<int, array{shotId: string, startSec: float, endSec: float, durationSec: float, snapped: bool}> $timeline
     */
    private static function locateShotIndex(array $timeline, float $timestampSec): int
    {
        $lastIdx = max(0, count($timeline) - 1);
        foreach ($timeline as $idx => $slot) {
            if ($timestampSec <= $slot['endSec'] || $idx === $lastIdx) {
                return $idx;
            }
        }

        return $lastIdx;
    }

    /**
     * Generates a self-contained, XSS-safe 320x180 SVG keyframe preview (shaded or greybox wireframe).
     *
     * @param array{bg: string, surface: string, primary: string, accent: string, text: string} $palette
     */
    private static function renderBeatSvg(
        int $beatNum,
        int $totalBeats,
        float $timestampSec,
        string $camera,
        string $label,
        array $palette,
        bool $greybox,
        int $seed
    ): string {
        $safeLabel = htmlspecialchars(mb_substr(trim($label), 0, 38), ENT_QUOTES | ENT_XML1, 'UTF-8');
        $safeCamera = htmlspecialchars(strtoupper(str_replace('_', ' ', $camera)), ENT_QUOTES | ENT_XML1, 'UTF-8');
        $timeText = sprintf('%0.1fs', $timestampSec);
        $beatTag = sprintf('BEAT %02d/%02d · %s', $beatNum, $totalBeats, $timeText);

        $bg = $greybox ? '#111827' : $palette['bg'];
        $surface = $greybox ? '#1f2937' : $palette['surface'];
        $primary = $greybox ? '#94a3b8' : $palette['primary'];
        $accent = $greybox ? '#e2e8f0' : $palette['accent'];
        $text = '#f8fafc';

        $shiftX = ($seed % 32) - 16;
        $cx = 160 + $shiftX;
        $modePill = $greybox ? 'GREYBOX' : 'KEYFRAME';

        $wireframe = $greybox
            ? '<path d="M40 135 L110 80 L210 80 L280 135 Z" fill="none" stroke="#64748b" stroke-width="1.5" stroke-dasharray="4 3"/>'
              . '<rect x="118" y="64" width="84" height="54" fill="none" stroke="#e2e8f0" stroke-width="1.6"/>'
              . '<line x1="118" y1="64" x2="202" y2="118" stroke="#64748b" stroke-width="1"/>'
              . '<line x1="202" y1="64" x2="118" y2="118" stroke="#64748b" stroke-width="1"/>'
            : '<circle cx="' . $cx . '" cy="88" r="46" fill="' . $primary . '" fill-opacity="0.22"/>'
              . '<rect x="44" y="54" width="232" height="72" rx="10" fill="' . $surface . '" stroke="' . $primary . '" stroke-opacity="0.55" stroke-width="1.2"/>'
              . '<rect x="60" y="72" width="120" height="8" rx="4" fill="' . $primary . '"/>'
              . '<rect x="60" y="90" width="176" height="6" rx="3" fill="' . $accent . '" fill-opacity="0.7"/>'
              . '<rect x="60" y="104" width="96" height="6" rx="3" fill="' . $text . '" fill-opacity="0.45"/>';

        return '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 320 180" role="img" aria-label="' . $beatTag . '">'
            . '<rect width="320" height="180" rx="10" fill="' . $bg . '"/>'
            . '<rect x="14" y="12" width="292" height="156" rx="6" fill="none" stroke="' . $primary . '" stroke-opacity="0.28" stroke-dasharray="3 3"/>'
            . $wireframe
            . '<text x="22" y="30" fill="' . $primary . '" font-family="ui-monospace,monospace" font-size="10" font-weight="700">' . $beatTag . '</text>'
            . '<text x="298" y="30" text-anchor="end" fill="' . $accent . '" font-family="ui-monospace,monospace" font-size="9" font-weight="700">' . $modePill . ' · ' . $safeCamera . '</text>'
            . '<text x="22" y="156" fill="' . $text . '" font-family="system-ui,sans-serif" font-size="11" font-weight="600">' . $safeLabel . '</text>'
            . '</svg>';
    }
}
