<?php

declare(strict_types=1);

namespace Src\Media\LivingMotion;

/**
 * In-House PHP 16-bit PCM Audio Analyzer (Per-Frame Envelope + Viseme Timeline).
 *
 * Slices 16-bit signed PCM audio at the exact target video framerate (e.g. 30 fps = 33.33ms windows)
 * using unpack('s*', ...), computing per-frame:
 *  - Normalized RMS loudness (0.0–1.0) with adaptive noise-floor gating
 *  - Sample-rate-invariant Zero-Crossing Rate (ZCR) + 1-pole low/high band energy ratio (~1100 Hz split)
 *  - Fast 2-frame attack / 3-frame release smoothing filter
 *  - 3 canonical mouth states: 'closed' (silence/breaths/M/B/P), 'wide_smile_spread' (E/I/S), 'open_vowel' (A/O/U)
 */
class PcmVisemeAnalyzer
{
    public const VISEME_CLOSED = 'closed';
    public const VISEME_OPEN_VOWEL = 'open_vowel';
    public const VISEME_WIDE_SMILE_SPREAD = 'wide_smile_spread';

    public const STATE_CLOSED = 0;
    public const STATE_OPEN_VOWEL = 1;
    public const STATE_WIDE_SMILE_SPREAD = 2;

    public const DEFAULT_FPS = 30.0;
    public const ABS_NOISE_FLOOR = 0.012;
    public const SPLIT_CUTOFF_HZ = 1100.0;

    // 2-frame attack (~80% step in 2 frames), 3-frame release + 120ms (3-4 frame) holdover
    public const ATTACK_ALPHA = 0.55;
    public const RELEASE_ALPHA = 0.42;
    public const CLOSE_ENVELOPE_THRESHOLD = 0.10;
    public const SILENCE_HOLDOVER_SEC = 0.12;

    /**
     * Parse a RIFF/WAVE binary buffer into mono 16-bit signed little-endian PCM bytes.
     * Supports arbitrary subchunk ordering (LIST/INFO/fact/data) and multi-channel downmixing.
     *
     * @return array{pcm: string, sample_rate: int, duration: float, channels: int, bits_per_sample: int}|null
     */
    public static function parseWavToMono16BitPcm(string $wavBytes): ?array
    {
        $totalLen = strlen($wavBytes);
        if ($totalLen < 44 || substr($wavBytes, 0, 4) !== 'RIFF' || substr($wavBytes, 8, 4) !== 'WAVE') {
            return null;
        }

        $audioFormat = 0;
        $channels = 0;
        $sampleRate = 0;
        $bitsPerSample = 0;
        $dataChunk = null;

        $offset = 12;
        while ($offset + 8 <= $totalLen) {
            $chunkId = substr($wavBytes, $offset, 4);
            $sizeInfo = @unpack('Vsize', substr($wavBytes, $offset + 4, 4));
            if (!is_array($sizeInfo)) {
                break;
            }
            $chunkSize = (int)$sizeInfo['size'];
            $payloadStart = $offset + 8;
            if ($payloadStart > $totalLen) {
                break;
            }
            $availSize = min($chunkSize, $totalLen - $payloadStart);

            if ($chunkId === 'fmt ' && $availSize >= 16) {
                $fmt = @unpack('vfmt/vch/Vsr/Vbr/vba/vbits', substr($wavBytes, $payloadStart, 16));
                if (is_array($fmt)) {
                    $audioFormat = (int)$fmt['fmt'];
                    $channels = (int)$fmt['ch'];
                    $sampleRate = (int)$fmt['sr'];
                    $bitsPerSample = (int)$fmt['bits'];
                    // Support WAVE_FORMAT_EXTENSIBLE (0xFFFE) when SubFormat GUID is uncompressed PCM (0x0001)
                    if ($audioFormat === 0xFFFE && $availSize >= 40) {
                        $subFmt = @unpack('vsub', substr($wavBytes, $payloadStart + 24, 2));
                        if (is_array($subFmt) && (int)$subFmt['sub'] === 1) {
                            $audioFormat = 1;
                        }
                    }
                }
            } elseif ($chunkId === 'data') {
                $dataLen = $availSize > 0 ? $availSize : max(0, $totalLen - $payloadStart);
                if ($dataLen > 0) {
                    $dataChunk = substr($wavBytes, $payloadStart, $dataLen);
                }
            }

            // RIFF chunks are word-aligned (odd chunk sizes have 1 pad byte)
            $step = $chunkSize + ($chunkSize & 1);
            if ($step <= 0 && $chunkSize < 0) {
                break;
            }
            $offset = $payloadStart + $step;
        }

        // Only handle standard uncompressed 16-bit PCM (format 1) in pure PHP
        if (
            $dataChunk === null
            || $audioFormat !== 1
            || $bitsPerSample !== 16
            || $channels < 1
            || $channels > 8
            || $sampleRate < 4000
            || $sampleRate > 96000
        ) {
            return null;
        }

        $pcmMono = $dataChunk;
        if ($channels > 1) {
            $pcmMono = self::downmixInterleaved16BitToMono($dataChunk, $channels);
        } else {
            $evenLen = strlen($pcmMono) & ~1;
            if ($evenLen !== strlen($pcmMono)) {
                $pcmMono = substr($pcmMono, 0, $evenLen);
            }
        }

        $sampleCount = (int)(strlen($pcmMono) / 2);
        if ($sampleCount <= 0) {
            return null;
        }

        return [
            'pcm'             => $pcmMono,
            'sample_rate'     => $sampleRate,
            'duration'        => round($sampleCount / $sampleRate, 4),
            'channels'        => $channels,
            'bits_per_sample' => $bitsPerSample,
        ];
    }

    /**
     * Downmix interleaved N-channel 16-bit signed PCM into mono 16-bit signed PCM.
     */
    private static function downmixInterleaved16BitToMono(string $interleavedPcm, int $channels): string
    {
        $frameBytes = $channels * 2;
        $totalFrames = intdiv(strlen($interleavedPcm), $frameBytes);
        if ($totalFrames <= 0) {
            return '';
        }

        $monoOut = '';
        $chunkFrames = 4096;
        for ($f = 0; $f < $totalFrames; $f += $chunkFrames) {
            $take = min($chunkFrames, $totalFrames - $f);
            $slice = substr($interleavedPcm, $f * $frameBytes, $take * $frameBytes);
            $unpacked = @unpack('s*', $slice);
            if (!is_array($unpacked) || empty($unpacked)) {
                continue;
            }
            $vals = array_values($unpacked);
            $packArgs = [];
            for ($i = 0; $i < $take; $i++) {
                $sum = 0;
                $base = $i * $channels;
                for ($c = 0; $c < $channels; $c++) {
                    $sum += (int)($vals[$base + $c] ?? 0);
                }
                $avg = (int)round($sum / $channels);
                $packArgs[] = max(-32768, min(32767, $avg));
            }
            if (!empty($packArgs)) {
                $monoOut .= pack('s*', ...$packArgs);
            }
        }

        return $monoOut;
    }

    /**
     * Analyze raw RIFF/WAVE bytes directly into a per-frame viseme timeline.
     *
     * @return array{
     *     fps: float,
     *     sample_rate: int,
     *     audio_duration: float,
     *     duration: float,
     *     frame_count: int,
     *     has_speech: bool,
     *     noise_floor: float,
     *     peak_ref: float,
     *     last_speech_frame: int,
     *     last_speech_sec: float,
     *     counts: array{closed: int, open_vowel: int, wide_smile_spread: int},
     *     frames: list<array{
     *         frame: int,
     *         time: float,
     *         rms: float,
     *         raw_rms: float,
     *         zcr: float,
     *         zcr_hz: float,
     *         low_high_ratio: float,
     *         high_share: float,
     *         viseme: string,
     *         state_idx: int
     *     }>
     * }|null
     */
    public static function analyzeWavBytes(string $wavBytes, float $fps = self::DEFAULT_FPS, ?float $targetDurationSec = null): ?array
    {
        $parsed = self::parseWavToMono16BitPcm($wavBytes);
        if ($parsed === null) {
            return null;
        }
        return self::analyzePcm($parsed['pcm'], $parsed['sample_rate'], $fps, $targetDurationSec);
    }

    /**
     * Slice mono 16-bit signed PCM at exact video framerate windows using unpack('s*', ...)
     * and compute smoothed per-frame loudness envelope + 3-state viseme timeline.
     *
     * @return array{
     *     fps: float,
     *     sample_rate: int,
     *     audio_duration: float,
     *     duration: float,
     *     frame_count: int,
     *     has_speech: bool,
     *     noise_floor: float,
     *     peak_ref: float,
     *     last_speech_frame: int,
     *     last_speech_sec: float,
     *     counts: array{closed: int, open_vowel: int, wide_smile_spread: int},
     *     frames: list<array{
     *         frame: int,
     *         time: float,
     *         rms: float,
     *         raw_rms: float,
     *         zcr: float,
     *         zcr_hz: float,
     *         low_high_ratio: float,
     *         high_share: float,
     *         viseme: string,
     *         state_idx: int
     *     }>
     * }
     */
    public static function analyzePcm(
        string $pcmBytes,
        int $sampleRate = 24000,
        float $fps = self::DEFAULT_FPS,
        ?float $targetDurationSec = null
    ): array {
        $safeRate = max(4000, min(96000, $sampleRate));
        $safeFps = max(5.0, min(60.0, $fps));

        $evenBytes = strlen($pcmBytes) & ~1;
        $totalSamples = intdiv($evenBytes, 2);
        $audioDuration = $totalSamples > 0 ? ($totalSamples / $safeRate) : 0.0;

        $effectiveDuration = ($targetDurationSec !== null && $targetDurationSec > 0.0)
            ? max(1.0 / $safeFps, min(32.0, $targetDurationSec))
            : max(1.0 / $safeFps, min(32.0, $audioDuration));

        $frameCount = max(1, (int)round($effectiveDuration * $safeFps));
        $samplesPerFrame = $safeRate / $safeFps;

        // 1-pole IIR low-pass / high-pass split at ~1100 Hz (F1 open vowels vs F2/sibilance spread vowels)
        $dt = 1.0 / $safeRate;
        $rc = 1.0 / (2.0 * M_PI * self::SPLIT_CUTOFF_HZ);
        $alphaLp = $dt / ($rc + $dt);

        /** @var list<array{raw_rms: float, zcr: float, zcr_hz: float, low_high_ratio: float, high_share: float}> $rawMetrics */
        $rawMetrics = [];
        /** @var list<float> $allAudioRms */
        $allAudioRms = [];

        $lpState = 0.0;

        for ($f = 0; $f < $frameCount; $f++) {
            $sStart = (int)round($f * $samplesPerFrame);
            $sEnd = (int)round(($f + 1) * $samplesPerFrame);

            if ($sStart >= $totalSamples || $sEnd <= $sStart) {
                $lpState = 0.0;
                $rawMetrics[] = [
                    'raw_rms'        => 0.0,
                    'zcr'            => 0.0,
                    'zcr_hz'         => 0.0,
                    'low_high_ratio' => 0.0,
                    'high_share'     => 0.0,
                ];
                continue;
            }

            $clampedEnd = min($totalSamples, $sEnd);
            $winLen = $clampedEnd - $sStart;
            if ($winLen <= 0) {
                $rawMetrics[] = [
                    'raw_rms'        => 0.0,
                    'zcr'            => 0.0,
                    'zcr_hz'         => 0.0,
                    'low_high_ratio' => 0.0,
                    'high_share'     => 0.0,
                ];
                continue;
            }

            $slice = substr($pcmBytes, $sStart * 2, $winLen * 2);
            $unpacked = @unpack('s*', $slice);
            if (!is_array($unpacked) || empty($unpacked)) {
                $rawMetrics[] = [
                    'raw_rms'        => 0.0,
                    'zcr'            => 0.0,
                    'zcr_hz'         => 0.0,
                    'low_high_ratio' => 0.0,
                    'high_share'     => 0.0,
                ];
                continue;
            }

            // Compute window DC mean to prevent mic DC offset from inflating RMS or skewing ZCR
            $sum = 0;
            foreach ($unpacked as $sv) {
                $sum += $sv;
            }
            $dcMean = $sum / $winLen;

            $sumSq = 0.0;
            $lowEnergy = 0.0;
            $highEnergy = 0.0;
            $zeroCrossings = 0;
            $prevSign = 0; // -1 or +1 (with hysteresis around zero)
            $hyst = 0.0005;

            foreach ($unpacked as $sv) {
                $x = ($sv - $dcMean) / 32768.0;
                $sumSq += $x * $x;

                // Zero-crossing counter with tiny hysteresis against quantization jitter
                if ($x > $hyst) {
                    if ($prevSign === -1) {
                        $zeroCrossings++;
                    }
                    $prevSign = 1;
                } elseif ($x < -$hyst) {
                    if ($prevSign === 1) {
                        $zeroCrossings++;
                    }
                    $prevSign = -1;
                }

                // 1-pole low/high band split at 1100 Hz
                $lpState += $alphaLp * ($x - $lpState);
                $hp = $x - $lpState;
                $lowEnergy += $lpState * $lpState;
                $highEnergy += $hp * $hp;
            }

            $rawRms = sqrt($sumSq / $winLen);
            $zcr = $winLen > 1 ? ($zeroCrossings / ($winLen - 1)) : 0.0;
            $zcrHz = 0.5 * $zcr * $safeRate;
            $bandSum = $lowEnergy + $highEnergy;
            $highShare = $bandSum > 1e-12 ? ($highEnergy / $bandSum) : 0.0;
            $lowHighRatio = $highEnergy > 1e-12
                ? min(50.0, $lowEnergy / $highEnergy)
                : ($lowEnergy > 1e-12 ? 50.0 : 0.0);

            $rawMetrics[] = [
                'raw_rms'        => $rawRms,
                'zcr'            => $zcr,
                'zcr_hz'         => $zcrHz,
                'low_high_ratio' => $lowHighRatio,
                'high_share'     => $highShare,
            ];
            $allAudioRms[] = $rawRms;
        }

        // Estimate ambient background room-noise floor before selecting active speech frames
        // so continuous room hum/fan noise (> 0.012) cannot pollute medianActive or lastSpeechFrame
        $ambientGate = self::ABS_NOISE_FLOOR;
        if (!empty($allAudioRms)) {
            $sortedAll = $allAudioRms;
            sort($sortedAll);
            $allCount = count($sortedAll);
            $p15All = $sortedAll[(int)floor($allCount * 0.15)];
            $p90All = $sortedAll[min($allCount - 1, (int)floor($allCount * 0.90))];
            if ($p15All > 0.0 && $p15All < 0.06 && $p90All > max(0.015, $p15All * 1.8)) {
                $ambientGate = max($ambientGate, $p15All * 1.55 + 0.004);
            }
        }

        /** @var list<float> $activeRms */
        $activeRms = [];
        foreach ($rawMetrics as $rm) {
            if ($rm['raw_rms'] > $ambientGate) {
                $activeRms[] = $rm['raw_rms'];
            }
        }

        // Compute adaptive noise-floor gate and 80th-percentile peak normalization reference
        // (with clamped divisor so a single early loud spike never squashes quieter trailing words)
        $hasSpeech = !empty($activeRms);
        $noiseFloor = $ambientGate;
        $peakRef = 0.25;
        $medianActive = 0.0;

        if ($hasSpeech) {
            sort($activeRms);
            $actCount = count($activeRms);
            $medianActive = $activeRms[(int)floor($actCount * 0.50)];
            $p80Active = $activeRms[min($actCount - 1, (int)floor($actCount * 0.80))];
            $noiseFloor = max($ambientGate, 0.10 * $medianActive);
            $normDivisor = max(0.03, min(0.35, $p80Active - $noiseFloor));
            $peakRef = $noiseFloor + $normDivisor;
        }

        // Identify exact final active speech frame so mouth locks closed after the final word ends
        $lastSpeechFrame = -1;
        if ($hasSpeech) {
            for ($f = $frameCount - 1; $f >= 0; $f--) {
                if ($rawMetrics[$f]['raw_rms'] > $noiseFloor) {
                    $lastSpeechFrame = $f;
                    break;
                }
            }
            if ($lastSpeechFrame < 0) {
                $hasSpeech = false;
            }
        }

        // Second pass: normalize 0.0-1.0, apply 2-frame attack / 3-frame release smoothing + ~120ms holdover, classify visemes
        $holdoverFrames = max(3, min(4, (int)round(self::SILENCE_HOLDOVER_SEC * $safeFps)));
        $env = 0.0;
        $smoothedHighShare = 0.25;
        $smoothedZcrHz = 450.0;
        $belowGateRun = 0;
        $wasClosed = true;

        /** @var list<array{frame: int, time: float, rms: float, raw_rms: float, zcr: float, zcr_hz: float, low_high_ratio: float, high_share: float, viseme: string, state_idx: int}> $frames */
        $frames = [];

        for ($f = 0; $f < $frameCount; $f++) {
            $m = $rawMetrics[$f];
            $rawNorm = 0.0;
            $isBilabialClosure = false;

            if ($hasSpeech && $f <= $lastSpeechFrame && $m['raw_rms'] > $noiseFloor) {
                $rawNorm = min(1.0, ($m['raw_rms'] - $noiseFloor) / max(1e-5, $peakRef - $noiseFloor));
                // Detect muffled low-frequency nasal/bilabial closure (M/B/P murmur below vowel loudness)
                if (
                    $m['raw_rms'] < 0.36 * $medianActive
                    && $m['high_share'] < 0.12
                    && $m['zcr_hz'] < 400.0
                ) {
                    $isBilabialClosure = true;
                }
            }

            $targetRms = $isBilabialClosure ? 0.0 : $rawNorm;

            if ($isBilabialClosure) {
                // Active articulatory lip closure for M/B/P closes swiftly even on short 1-2 frame (33-67ms) stops
                $env = 0.0;
                $belowGateRun++;
            } elseif ($targetRms > $env) {
                // Fast 2-frame attack
                $env += self::ATTACK_ALPHA * ($targetRms - $env);
                $belowGateRun = $targetRms < self::CLOSE_ENVELOPE_THRESHOLD ? ($belowGateRun + 1) : 0;
            } else {
                // Smooth 3-frame release
                $env += self::RELEASE_ALPHA * ($targetRms - $env);
                if ($targetRms < self::CLOSE_ENVELOPE_THRESHOLD) {
                    $belowGateRun++;
                } else {
                    $belowGateRun = 0;
                }
            }

            $inHoldover = !$wasClosed
                && !$isBilabialClosure
                && $f <= $lastSpeechFrame + 3
                && $belowGateRun > 0
                && $belowGateRun < $holdoverFrames;

            // Force strict closure on bilabial M/B/P, sustained pauses (>= ~120ms / 3-4 frames), and after final word release
            if (
                !$hasSpeech
                || $isBilabialClosure
                || $f > $lastSpeechFrame + 3
                || $belowGateRun >= $holdoverFrames
                || (!$inHoldover && $env < self::CLOSE_ENVELOPE_THRESHOLD && $targetRms < self::CLOSE_ENVELOPE_THRESHOLD)
            ) {
                if (!$hasSpeech || $isBilabialClosure || $belowGateRun >= $holdoverFrames || $f > $lastSpeechFrame + 3) {
                    $env = 0.0;
                }
                $viseme = self::VISEME_CLOSED;
                $stateIdx = self::STATE_CLOSED;
                $wasClosed = true;
            } else {
                // Snap spectral trackers on syllable onset after a closed pause so pre-pause sibilance never bleeds
                // into the first frame of the next word; smooth continuously within an active voiced run.
                if ($targetRms > 0.0) {
                    if ($wasClosed) {
                        $smoothedHighShare = $m['high_share'];
                        $smoothedZcrHz = $m['zcr_hz'];
                    } else {
                        $smoothedHighShare += 0.60 * ($m['high_share'] - $smoothedHighShare);
                        $smoothedZcrHz += 0.60 * ($m['zcr_hz'] - $smoothedZcrHz);
                    }
                }
                $wasClosed = false;

                // Distinguish spread vowels / sibilants (E/I/S) vs open / round vowels (A/O/U)
                // using BOTH ZCR (sample-rate-invariant Hz) and low/high energy ratio
                $isSpread = ($smoothedHighShare >= 0.42)
                    || ($smoothedZcrHz >= 1150.0)
                    || ($m['low_high_ratio'] > 0.0 && $m['low_high_ratio'] < 1.25 && $smoothedZcrHz >= 850.0);

                if ($isSpread) {
                    $viseme = self::VISEME_WIDE_SMILE_SPREAD;
                    $stateIdx = self::STATE_WIDE_SMILE_SPREAD;
                } else {
                    $viseme = self::VISEME_OPEN_VOWEL;
                    $stateIdx = self::STATE_OPEN_VOWEL;
                }
            }

            $frames[] = [
                'frame'          => $f,
                'time'           => round($f / $safeFps, 4),
                'rms'            => round(max(0.0, min(1.0, $env)), 4),
                'raw_rms'        => round($rawNorm, 4),
                'zcr'            => round($m['zcr'], 4),
                'zcr_hz'         => round($m['zcr_hz'], 1),
                'low_high_ratio' => round($m['low_high_ratio'], 4),
                'high_share'     => round($m['high_share'], 4),
                'viseme'         => $viseme,
                'state_idx'      => $stateIdx,
            ];
        }

        // 1-frame de-glitch between open_vowel and wide_smile_spread only (never delays silence closure or onset)
        $totalFrames = count($frames);
        for ($f = 1; $f < $totalFrames - 1; $f++) {
            $curFrame = $frames[$f];
            $cur = $curFrame['viseme'];
            $prev = $frames[$f - 1]['viseme'];
            $next = $frames[$f + 1]['viseme'];
            if (
                $cur !== self::VISEME_CLOSED
                && $prev !== self::VISEME_CLOSED
                && $prev === $next
                && $cur !== $prev
            ) {
                $curFrame['viseme'] = $prev;
                $curFrame['state_idx'] = $prev === self::VISEME_WIDE_SMILE_SPREAD
                    ? self::STATE_WIDE_SMILE_SPREAD
                    : self::STATE_OPEN_VOWEL;
                $frames[$f] = $curFrame;
            }
        }

        $closedCount = 0;
        $openCount = 0;
        $spreadCount = 0;
        foreach ($frames as $fr) {
            if ($fr['viseme'] === self::VISEME_OPEN_VOWEL) {
                $openCount++;
            } elseif ($fr['viseme'] === self::VISEME_WIDE_SMILE_SPREAD) {
                $spreadCount++;
            } else {
                $closedCount++;
            }
        }
        $counts = [
            self::VISEME_CLOSED            => $closedCount,
            self::VISEME_OPEN_VOWEL        => $openCount,
            self::VISEME_WIDE_SMILE_SPREAD => $spreadCount,
        ];

        return [
            'fps'               => $safeFps,
            'sample_rate'       => $safeRate,
            'audio_duration'    => round($audioDuration, 4),
            'duration'          => round($frameCount / $safeFps, 4),
            'frame_count'       => $frameCount,
            'has_speech'        => $hasSpeech,
            'noise_floor'       => round($noiseFloor, 5),
            'peak_ref'          => round($peakRef, 5),
            'last_speech_frame' => $lastSpeechFrame,
            'last_speech_sec'   => $lastSpeechFrame >= 0 ? round(($lastSpeechFrame + 1) / $safeFps, 4) : 0.0,
            'counts'            => $counts,
            'frames'            => $frames,
        ];
    }

    /**
     * Build compact parallel-array JSON payload for the client WebGL2 478-point Delaunay engine.
     *
     * @param array<string, mixed> $analysis Output of analyzePcm() or analyzeWavBytes()
     * @return array{
     *     fps: float,
     *     duration: float,
     *     frame_count: int,
     *     has_speech: bool,
     *     last_speech_sec: float,
     *     rms: list<float>,
     *     high: list<float>,
     *     visemes: list<int>
     * }
     */
    public static function toCompactClientTimeline(array $analysis): array
    {
        $rmsList = [];
        $highList = [];
        $visemeList = [];

        foreach (($analysis['frames'] ?? []) as $fr) {
            $rmsList[] = round((float)($fr['rms'] ?? 0.0), 3);
            $highList[] = round((float)($fr['high_share'] ?? 0.0), 3);
            $visemeList[] = (int)($fr['state_idx'] ?? self::STATE_CLOSED);
        }

        return [
            'fps'             => (float)($analysis['fps'] ?? self::DEFAULT_FPS),
            'duration'        => (float)($analysis['duration'] ?? 0.0),
            'frame_count'     => count($visemeList),
            'has_speech'      => (bool)($analysis['has_speech'] ?? false),
            'last_speech_sec' => (float)($analysis['last_speech_sec'] ?? 0.0),
            'rms'             => $rmsList,
            'high'            => $highList,
            'visemes'         => $visemeList,
        ];
    }

    /**
     * Run-length encode the per-frame viseme timeline into exact FFmpeg concat demuxer segments.
     *
     * @param array<string, mixed> $analysis
     * @param array{closed: string, open_vowel: string, wide_smile_spread: string, round_vowel?: string} $stateFramePaths
     * @param array{closed_open?: string, closed_open_33?: string, closed_open_67?: string, closed_spread?: string, closed_spread_33?: string, closed_spread_67?: string} $transitionBlendPaths
     * @return list<array{path: string, frames: int, duration: float, start_frame: int, viseme: string}>
     */
    public static function buildRunLengthSegments(
        array $analysis,
        array $stateFramePaths,
        array $transitionBlendPaths = []
    ): array {
        $fps = max(5.0, (float)($analysis['fps'] ?? self::DEFAULT_FPS));
        $frames = $analysis['frames'] ?? [];
        if (empty($frames)) {
            return [];
        }

        $closedPath = $stateFramePaths[self::VISEME_CLOSED];
        $openPath = $stateFramePaths[self::VISEME_OPEN_VOWEL];
        $spreadPath = $stateFramePaths[self::VISEME_WIDE_SMILE_SPREAD];
        $roundPath = $stateFramePaths['round_vowel'] ?? $openPath;

        $blendClosedOpen = $transitionBlendPaths['closed_open'] ?? null;
        $blendClosedOpen33 = $transitionBlendPaths['closed_open_33'] ?? $blendClosedOpen;
        $blendClosedOpen67 = $transitionBlendPaths['closed_open_67'] ?? $blendClosedOpen;
        $blendClosedSpread = $transitionBlendPaths['closed_spread'] ?? null;
        $blendClosedSpread33 = $transitionBlendPaths['closed_spread_33'] ?? $blendClosedSpread;
        $blendClosedSpread67 = $transitionBlendPaths['closed_spread_67'] ?? $blendClosedSpread;

        /** @var list<array{path: string, frames: int, duration: float, start_frame: int, viseme: string}> $segments */
        $segments = [];
        $curPath = null;
        $curViseme = self::VISEME_CLOSED;
        $curStart = 0;
        $curFrames = 0;

        foreach ($frames as $idx => $fr) {
            $viseme = (string)($fr['viseme'] ?? self::VISEME_CLOSED);
            $rms = (float)($fr['rms'] ?? 0.0);
            $highShare = (float)($fr['high_share'] ?? 0.0);

            if ($viseme === self::VISEME_CLOSED) {
                $path = $closedPath;
            } elseif ($viseme === self::VISEME_WIDE_SMILE_SPREAD) {
                if ($rms < 0.34 && is_string($blendClosedSpread33) && $blendClosedSpread33 !== '') {
                    $path = $blendClosedSpread33;
                } elseif ($rms < 0.68 && is_string($blendClosedSpread67) && $blendClosedSpread67 !== '') {
                    $path = $blendClosedSpread67;
                } else {
                    $path = $spreadPath;
                }
            } else {
                if ($rms < 0.34 && is_string($blendClosedOpen33) && $blendClosedOpen33 !== '') {
                    $path = $blendClosedOpen33;
                } elseif ($rms < 0.68 && is_string($blendClosedOpen67) && $blendClosedOpen67 !== '') {
                    $path = $blendClosedOpen67;
                } elseif ($roundPath !== $openPath && $rms < 0.78 && $highShare < 0.14) {
                    $path = $roundPath;
                } else {
                    $path = $openPath;
                }
            }

            if ($curPath === $path) {
                $curFrames++;
            } else {
                if ($curPath !== null) {
                    $segments[] = [
                        'path'        => $curPath,
                        'frames'      => $curFrames,
                        'duration'    => round($curFrames / $fps, 6),
                        'start_frame' => $curStart,
                        'viseme'      => $curViseme,
                    ];
                }
                $curPath = $path;
                $curViseme = $viseme;
                $curStart = (int)$idx;
                $curFrames = 1;
            }
        }

        if ($curPath !== null) {
            $segments[] = [
                'path'        => $curPath,
                'frames'      => $curFrames,
                'duration'    => round($curFrames / $fps, 6),
                'start_frame' => $curStart,
                'viseme'      => $curViseme,
            ];
        }

        return $segments;
    }

    /**
     * Format run-length segments as an FFmpeg concat demuxer manifest (ffconcat version 1.0).
     * Repeats the final file entry without a duration line as required by FFmpeg's concat demuxer
     * so the last segment's duration is strictly honoured.
     *
     * @param list<array{path: string, frames: int, duration: float, start_frame: int, viseme: string}> $segments
     */
    public static function formatFfconcatManifest(array $segments): string
    {
        if (empty($segments)) {
            return '';
        }

        $lines = ['ffconcat version 1.0'];
        $lastEscaped = '';
        foreach ($segments as $seg) {
            $escaped = str_replace("'", "'\\''", $seg['path']);
            $lines[] = "file '" . $escaped . "'";
            $lines[] = sprintf('duration %.6f', max(0.016667, (float)$seg['duration']));
            $lastEscaped = $escaped;
        }
        // FFmpeg concat demuxer requires duplicating the final file entry to honour its duration
        $lines[] = "file '" . $lastEscaped . "'";

        return implode("\n", $lines) . "\n";
    }
}
