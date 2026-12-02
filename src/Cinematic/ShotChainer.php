<?php

declare(strict_types=1);

namespace Src\Cinematic;

use Src\Exceptions\ValidationException;

/**
 * ShotChainer
 *
 * Builds FFmpeg argument fragments only (no process execution): last-frame extraction so
 * shot N seeds shot N+1, and a crossfade chain joining the rendered shots.
 */
final class ShotChainer
{
    private const TRANSITIONS = ['fade', 'dissolve', 'wipeleft', 'wiperight', 'slideup', 'slidedown', 'circleopen'];

    /**
     * Extract the final frame of a clip (used as the reference image for the next shot).
     *
     * @return array<int, string> argv for ffmpeg (safe to pass to proc_open without a shell).
     */
    public static function buildLastFrameArgs(string $inputPath, string $outputPngPath): array
    {
        foreach ([$inputPath, $outputPngPath] as $p) {
            if ($p === '' || str_contains($p, "\0") || str_contains($p, '..') || str_starts_with($p, '-')) {
                throw new ValidationException('Unsafe media path.');
            }
        }
        if (!str_ends_with(strtolower($outputPngPath), '.png')) {
            throw new ValidationException('Last-frame output must be a PNG.');
        }

        return ['-y', '-sseof', '-0.1', '-i', $inputPath, '-frames:v', '1', '-update', '1', $outputPngPath];
    }

    /**
     * Crossfade chain for N rendered clips. Offsets are cumulative, so cost is O(n).
     *
     * @param array<int, float> $clipDurationsSec
     * @return string filter_complex graph; final labels are [vout].
     */
    public static function buildCrossfadeGraph(array $clipDurationsSec, string $transition = 'fade', float $overlapSec = 0.5): string
    {
        $n = count($clipDurationsSec);
        if ($n < 1 || $n > ShotGraph::MAX_SHOTS) {
            throw new ValidationException('Crossfade chain needs 1 to ' . ShotGraph::MAX_SHOTS . ' clips.');
        }
        $trans = in_array($transition, self::TRANSITIONS, true) ? $transition : 'fade';
        $overlap = max(0.1, min(2.0, $overlapSec));

        if ($n === 1) {
            return '[0:v]null[vout]';
        }

        $parts = [];
        $label = '[0:v]';
        $elapsed = 0.0;
        for ($i = 1; $i < $n; $i++) {
            $d = (float) $clipDurationsSec[$i - 1];
            if ($d <= $overlap) {
                throw new ValidationException('Clip shorter than the crossfade overlap.');
            }
            $elapsed += $d - $overlap;
            $out = $i === $n - 1 ? '[vout]' : sprintf('[v%d]', $i);
            $parts[] = sprintf('%s[%d:v]xfade=transition=%s:duration=%.2f:offset=%.2f%s', $label, $i, $trans, $overlap, $elapsed, $out);
            $label = $out;
        }

        return implode(';', $parts);
    }

    /**
     * Build safe FFmpeg argv arrays to extract keyframe PNG stills at specific timestamps
     * for automated Step-3 visual inspection (Playwright or AI vision checks). Zero shell execution.
     *
     * @param array<int, float|int> $timestampsSec
     * @return array<int, array<int, string>>
     * @throws ValidationException
     */
    public static function buildKeyframeStillArgs(
        string $inputPath,
        array $timestampsSec,
        string $outputDir,
        string $prefix = 'still'
    ): array {
        if ($timestampsSec === [] || count($timestampsSec) > 12) {
            throw new ValidationException('Keyframe still extraction requires between 1 and 12 timestamps.');
        }
        if (preg_match('/^[A-Za-z0-9_-]{1,32}$/', $prefix) !== 1) {
            throw new ValidationException('Invalid still filename prefix.');
        }
        foreach ([$inputPath, $outputDir] as $p) {
            if ($p === '' || str_contains($p, "\0") || str_contains($p, '..') || str_starts_with($p, '-')) {
                throw new ValidationException('Unsafe media path.');
            }
        }

        $cleanDir = rtrim($outputDir, DIRECTORY_SEPARATOR);
        $commands = [];
        foreach (array_values($timestampsSec) as $idx => $ts) {
            $sec = (float) $ts;
            if (!is_finite($sec) || $sec < 0.0 || $sec > ShotRenderer::MAX_FILM_SECONDS) {
                throw new ValidationException('Keyframe timestamp out of range.');
            }
            $outPng = $cleanDir . DIRECTORY_SEPARATOR . sprintf('%s_%02d.png', $prefix, $idx + 1);
            $commands[] = [
                '-y',
                '-ss',
                sprintf('%.3f', $sec),
                '-i',
                $inputPath,
                '-frames:v',
                '1',
                '-update',
                '1',
                $outPng,
            ];
        }

        return $commands;
    }
}
