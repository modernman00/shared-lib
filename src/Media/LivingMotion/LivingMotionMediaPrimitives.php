<?php

declare(strict_types=1);

namespace Src\Media\LivingMotion;

use GdImage;
use InvalidArgumentException;
use PDO;
use Throwable;

/**
 * Shared Sovereign Living Motion Media, Audio, Branding, Security & Quota Primitives.
 *
 * Single source of truth consumed by FamilyPlatform (myfamilyplatform.com) and
 * PartyPlatform (mypartyplatform.com). Covers:
 *  - Namecheap-safe FFmpeg/FFprobe binary discovery & LVE thread caps
 *  - Decompression-bomb guard & HEIC/HEIF transcode helpers
 *  - Vocal mastering & studio normalisation (highpass + lowpass + EBU R128 loudnorm)
 *  - Procedural 24 kHz harmonic Music Mood WAV generation (None, Warm Piano, Joyful Celebration, Nostalgic Acoustic)
 *  - GD rounded-pill brand watermark & caption card rendering
 *  - Daily per-user quota checks across family_living_motion_jobs / party_living_motion_jobs
 */
class LivingMotionMediaPrimitives
{
    public const DEFAULT_FFMPEG_MODE = 'lightweight';
    public const DEFAULT_FFMPEG_THREADS = 2;
    public const DEFAULT_DAILY_QUOTA_STANDARD = 10;
    public const DEFAULT_DAILY_QUOTA_PREMIUM = 50;

    public const MAX_RAW_BYTES = 4 * 1024 * 1024;
    public const MIN_IMAGE_DIMENSION = 48;
    public const MAX_IMAGE_WIDTH = 4096;
    public const MAX_IMAGE_HEIGHT = 4096;
    public const MAX_IMAGE_PIXELS = 20_000_000;

    public const MUSIC_BEDS = [
        'none'               => 'None',
        'warm_piano'         => 'Warm Piano',
        'joyful_celebration' => 'Joyful Celebration',
        'nostalgic_acoustic' => 'Nostalgic Acoustic',
    ];

    public static function readEnv(string $key): string
    {
        $val = $_ENV[$key] ?? $_SERVER[$key] ?? getenv($key);
        return is_string($val) ? trim($val) : '';
    }

    public static function sanitiseMusicBed(string $bed): string
    {
        $clean = strtolower(trim($bed));
        if ($clean === 'gentle_strings') {
            return 'nostalgic_acoustic';
        }
        return array_key_exists($clean, self::MUSIC_BEDS) ? $clean : 'none';
    }

    public static function resolveFfmpegMode(?string $override = null): string
    {
        $raw = strtolower(trim($override ?? self::readEnv('LIVING_MOTION_FFMPEG_MODE')));
        if ($raw === 'optical_flow' || $raw === 'minterpolate') {
            return 'optical_flow';
        }
        return self::DEFAULT_FFMPEG_MODE;
    }

    public static function resolveFfmpegThreads(): int
    {
        $raw = (int)self::readEnv('LIVING_MOTION_FFMPEG_THREADS');
        if ($raw <= 0) {
            return self::DEFAULT_FFMPEG_THREADS;
        }
        return max(1, min(4, $raw));
    }

    /**
     * Resolve configurable daily Living Motion / Reel render limit by account privilege.
     * Admins are unlimited (null). Returns null when explicitly configured as 0 / unlimited.
     */
    public static function resolveDailyQuotaLimit(
        bool $isAdmin = false,
        bool $isPremium = false,
        int $defaultStandard = self::DEFAULT_DAILY_QUOTA_STANDARD,
        int $defaultPremium = self::DEFAULT_DAILY_QUOTA_PREMIUM
    ): ?int {
        if ($isAdmin) {
            return null;
        }
        if ($isPremium) {
            $rawPrem = strtolower(self::readEnv('LIVING_MOTION_DAILY_QUOTA_PREMIUM'));
            if ($rawPrem === '0' || $rawPrem === 'unlimited') {
                return null;
            }
            if ($rawPrem !== '' && ctype_digit($rawPrem)) {
                return max(1, (int)$rawPrem);
            }
            return max(1, $defaultPremium);
        }
        $rawStd = strtolower(self::readEnv('LIVING_MOTION_DAILY_QUOTA_STANDARD'));
        if ($rawStd === '0' || $rawStd === 'unlimited') {
            return null;
        }
        if ($rawStd !== '' && ctype_digit($rawStd)) {
            return max(1, (int)$rawStd);
        }
        return max(1, $defaultStandard);
    }

    /**
     * Count active + completed renders since UTC midnight using strict parameterised static SQL.
     *
     * @return array{allowed: bool, used: int, limit: ?int, remaining: ?int, reset_at_utc: string}
     */
    public static function checkDailyQuota(
        PDO $pdo,
        string $tableKey,
        string $actorId,
        bool $isAdmin = false,
        bool $isPremium = false
    ): array {
        $sql = match ($tableKey) {
            'family_living_motion_jobs' => "SELECT COUNT(*) FROM family_living_motion_jobs WHERE user_id = ? AND status IN ('completed', 'processing') AND created_at >= ?",
            'party_living_motion_jobs'  => "SELECT COUNT(*) FROM party_living_motion_jobs WHERE caller_key = ? AND status IN ('completed', 'processing') AND created_at >= ?",
            default                     => throw new InvalidArgumentException('Unsupported Living Motion quota table.'),
        };

        $limit = self::resolveDailyQuotaLimit($isAdmin, $isPremium);
        $dayStart = gmdate('Y-m-d 00:00:00');
        $stmt = $pdo->prepare($sql);
        $stmt->execute([$actorId, $dayStart]);
        $used = max(0, (int)$stmt->fetchColumn());

        return [
            'allowed'      => ($limit === null || $used < $limit),
            'used'         => $used,
            'limit'        => $limit,
            'remaining'    => $limit === null ? null : max(0, $limit - $used),
            'reset_at_utc' => gmdate('Y-m-d\T00:00:00\Z', time() + 86400),
        ];
    }

    /**
     * Wrap raw mono/stereo 16-bit PCM bytes into a valid RIFF/WAVE buffer.
     */
    public static function pcmToWav(string $pcmBytes, int $sampleRate = 24000, int $channels = 1, int $bitsPerSample = 16): string
    {
        $dataSize = strlen($pcmBytes);
        $byteRate = $sampleRate * $channels * (int)($bitsPerSample / 8);
        $blockAlign = $channels * (int)($bitsPerSample / 8);
        $riffSize = 36 + $dataSize;

        return 'RIFF'
            . pack('V', $riffSize)
            . 'WAVE'
            . 'fmt '
            . pack('VvvVVvv', 16, 1, $channels, $sampleRate, $byteRate, $blockAlign, $bitsPerSample)
            . 'data'
            . pack('V', $dataSize)
            . $pcmBytes;
    }

    /**
     * Load bundled local music bed or generate a warm, lightweight 24 kHz WAV harmonic underscore.
     */
    public static function generateAmbientMusicWav(string $style, float $durationSec, ?string $customAudioDir = null): ?string
    {
        $cleanStyle = self::sanitiseMusicBed($style);
        if ($cleanStyle === 'none') {
            return null;
        }

        if ($customAudioDir !== null && $customAudioDir !== '') {
            $bundledPath = rtrim($customAudioDir, '/') . '/' . $cleanStyle . '.wav';
            if (is_file($bundledPath) && (int)filesize($bundledPath) >= 44) {
                $bundled = @file_get_contents($bundledPath);
                if (is_string($bundled) && str_starts_with($bundled, 'RIFF')) {
                    return $bundled;
                }
            }
        }

        $dur = max(1.0, min(32.0, $durationSec));
        $sampleRate = 24000;
        $totalSamples = (int)round($dur * $sampleRate);
        if ($totalSamples <= 0) {
            return null;
        }

        if ($cleanStyle === 'warm_piano') {
            $chords = [
                [261.63, 329.63, 392.00, 493.88, 587.33],
                [174.61, 220.00, 261.63, 329.63, 440.00],
                [220.00, 261.63, 329.63, 392.00, 523.25],
                [196.00, 246.94, 293.66, 392.00, 493.88],
            ];
            $chordLen = 1.6;
        } elseif ($cleanStyle === 'joyful_celebration') {
            $chords = [
                [261.63, 329.63, 392.00, 523.25],
                [196.00, 246.94, 293.66, 392.00],
                [220.00, 261.63, 329.63, 440.00],
                [174.61, 220.00, 261.63, 349.23],
            ];
            $chordLen = 0.85;
        } else {
            $chords = [
                [196.00, 246.94, 293.66, 392.00],
                [164.81, 196.00, 246.94, 329.63],
                [130.81, 196.00, 261.63, 329.63],
                [146.83, 220.00, 293.66, 369.99],
            ];
            $chordLen = 1.5;
        }

        $twoPi = 2.0 * M_PI;
        $pcm = '';

        for ($i = 0; $i < $totalSamples; $i++) {
            $t = $i / $sampleRate;
            $chordIdx = ((int)floor($t / $chordLen)) % count($chords);
            $chordT = $t - ((int)floor($t / $chordLen)) * $chordLen;
            $notes = $chords[$chordIdx];

            $val = 0.0;
            if ($cleanStyle === 'warm_piano') {
                foreach ($notes as $nIdx => $freq) {
                    $delay = $nIdx * 0.14;
                    $nt = $chordT - $delay;
                    if ($nt > 0.0) {
                        $env = (1.0 - exp(-$nt * 55.0)) * exp(-$nt * 1.9);
                        $tone = sin($twoPi * $freq * $nt) * 0.72 + sin($twoPi * $freq * 2.0 * $nt) * 0.18;
                        $val += $tone * $env * 0.22;
                    }
                }
            } elseif ($cleanStyle === 'joyful_celebration') {
                foreach ($notes as $nIdx => $freq) {
                    $delay = $nIdx * 0.075;
                    $nt = $chordT - $delay;
                    if ($nt > 0.0) {
                        $env = (1.0 - exp(-$nt * 75.0)) * exp(-$nt * 3.1);
                        $tone = sin($twoPi * $freq * $nt) * 0.65
                            + sin($twoPi * $freq * 2.0 * $nt) * 0.24
                            + sin($twoPi * $freq * 3.0 * $nt) * 0.08;
                        $val += $tone * $env * 0.23;
                    }
                }
            } else {
                foreach ($notes as $nIdx => $freq) {
                    $delay = $nIdx * 0.11;
                    $nt = $chordT - $delay;
                    if ($nt > 0.0) {
                        $pluck = (1.0 - exp(-$nt * 65.0)) * exp(-$nt * 2.4);
                        $body = sin($twoPi * $freq * $nt) * 0.74
                            + sin($twoPi * $freq * 2.0 * $nt) * 0.16
                            + sin($twoPi * $freq * 0.5 * $nt) * 0.10;
                        $val += $body * $pluck * 0.22;
                    }
                }
            }

            $masterFadeIn = min(1.0, $t / 0.80);
            $masterFadeOut = min(1.0, max(0.0, ($dur - $t) / 0.80));
            $sample = (int)max(-32000, min(32000, round($val * $masterFadeIn * $masterFadeOut * 9500.0)));
            $pcm .= pack('v', $sample & 0xFFFF);
        }

        return self::pcmToWav($pcm, $sampleRate, 1, 16);
    }

    public static function resolveFfmpegBinary(): ?string
    {
        return self::resolveMediaBinary('FFMPEG_BIN', 'FFMPEG_PATH', 'ffmpeg');
    }

    public static function resolveFfprobeBinary(): ?string
    {
        return self::resolveMediaBinary('FFPROBE_BIN', 'FFPROBE_PATH', 'ffprobe');
    }

    private static function resolveMediaBinary(string $envKey, string $altEnvKey, string $binName): ?string
    {
        foreach ([$envKey, $altEnvKey] as $key) {
            $envBin = self::readEnv($key);
            if ($envBin !== '' && is_file($envBin) && is_executable($envBin)) {
                return $envBin;
            }
        }

        $candidates = [];
        $homeDir = rtrim((string)(getenv('HOME') ?: ''), '/');
        if ($homeDir !== '') {
            $candidates[] = $homeDir . '/bin/' . $binName;
            $candidates[] = $homeDir . '/.local/bin/' . $binName;
        }
        $candidates[] = '/home/bestiias/bin/' . $binName;
        $candidates[] = '/opt/homebrew/bin/' . $binName;
        $candidates[] = '/usr/local/bin/' . $binName;
        $candidates[] = '/usr/bin/' . $binName;
        $candidates[] = '/bin/' . $binName;

        foreach (array_unique($candidates) as $bin) {
            if (is_file($bin) && is_executable($bin)) {
                return $bin;
            }
        }

        if (function_exists('shell_exec')) {
            $found = trim((string)@shell_exec('command -v ' . escapeshellarg($binName) . ' 2>/dev/null'));
            if ($found !== '' && is_file($found) && is_executable($found)) {
                return $found;
            }
        }

        return null;
    }

    public static function probeAudioDurationSec(string $audioPath): ?float
    {
        if (!is_file($audioPath) || (int)filesize($audioPath) <= 0) {
            return null;
        }
        $ffprobe = self::resolveFfprobeBinary();
        if ($ffprobe !== null) {
            $proc = @proc_open(
                [$ffprobe, '-v', 'error', '-show_entries', 'format=duration', '-of', 'default=noprint_wrappers=1:nokey=1', $audioPath],
                [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                $pipes
            );
            if (is_resource($proc)) {
                fclose($pipes[0]);
                $out = trim((string)stream_get_contents($pipes[1]));
                fclose($pipes[1]);
                fclose($pipes[2]);
                proc_close($proc);
                if (is_numeric($out) && (float)$out > 0.0) {
                    return (float)$out;
                }
            }
        }

        $raw = @file_get_contents($audioPath);
        if (!is_string($raw) || strlen($raw) < 44) {
            return null;
        }
        $parsedWav = PcmVisemeAnalyzer::parseWavToMono16BitPcm($raw);
        if ($parsedWav !== null && $parsedWav['duration'] > 0.0) {
            return (float)$parsedWav['duration'];
        }
        return null;
    }

    /**
     * Normalise & optionally studio-master recorded/uploaded user speech into 24 kHz mono WAV.
     */
    public static function normaliseVoiceToWav(string $audioPath, string $destWavPath, bool $studioMaster = true): ?string
    {
        $ffmpeg = self::resolveFfmpegBinary();
        if ($ffmpeg === null || !is_file($audioPath) || (int)filesize($audioPath) <= 0) {
            return null;
        }

        if ($studioMaster) {
            $filterFull = 'silenceremove=start_periods=1:start_silence=0.10:start_threshold=-42dB,highpass=f=110,lowpass=f=7500,loudnorm=I=-16:TP=-1.5:LRA=11';
            $argsFull = [$ffmpeg, '-nostdin', '-y', '-loglevel', 'error', '-i', $audioPath, '-t', '30', '-af', $filterFull, '-ac', '1', '-ar', '24000', $destWavPath];
            if (self::runBinaryWithTimeout($argsFull, 15) && is_file($destWavPath) && (int)filesize($destWavPath) >= 2048) {
                $durFull = self::probeAudioDurationSec($destWavPath);
                if ($durFull !== null && $durFull >= 0.25) {
                    return $destWavPath;
                }
            }
            @unlink($destWavPath);

            $filterSafe = 'highpass=f=110,lowpass=f=7500,loudnorm=I=-16:TP=-1.5:LRA=11';
            $argsSafe = [$ffmpeg, '-nostdin', '-y', '-loglevel', 'error', '-i', $audioPath, '-t', '30', '-af', $filterSafe, '-ac', '1', '-ar', '24000', $destWavPath];
            if (self::runBinaryWithTimeout($argsSafe, 15) && is_file($destWavPath) && (int)filesize($destWavPath) >= 1024) {
                return $destWavPath;
            }
            @unlink($destWavPath);

            $filterDyn = 'highpass=f=110,lowpass=f=7500,acompressor=threshold=-22dB:ratio=3:attack=15:release=180:makeup=6dB,dynaudnorm=f=75:g=5:p=0.90:m=12';
            $argsDyn = [$ffmpeg, '-nostdin', '-y', '-loglevel', 'error', '-i', $audioPath, '-t', '30', '-af', $filterDyn, '-ac', '1', '-ar', '24000', $destWavPath];
            if (self::runBinaryWithTimeout($argsDyn, 15) && is_file($destWavPath) && (int)filesize($destWavPath) >= 1024) {
                return $destWavPath;
            }
            @unlink($destWavPath);
        }

        $args = [$ffmpeg, '-nostdin', '-y', '-loglevel', 'error', '-i', $audioPath, '-t', '30', '-ac', '1', '-ar', '24000', $destWavPath];
        if (self::runBinaryWithTimeout($args, 15) && is_file($destWavPath) && (int)filesize($destWavPath) >= 1024) {
            return $destWavPath;
        }
        @unlink($destWavPath);
        return null;
    }

    public static function assertSafeImageDimensions(string $rawBytes): void
    {
        $info = @getimagesizefromstring($rawBytes);
        if (!is_array($info)) {
            return;
        }
        $w = (int)$info[0];
        $h = (int)$info[1];
        if ($w < self::MIN_IMAGE_DIMENSION || $h < self::MIN_IMAGE_DIMENSION) {
            throw new InvalidArgumentException('Image dimensions are too small.');
        }
        if (($w * $h) > self::MAX_IMAGE_PIXELS || $w > self::MAX_IMAGE_WIDTH || $h > self::MAX_IMAGE_HEIGHT) {
            throw new InvalidArgumentException('Image resolution exceeds the maximum 4096×4096 safety limit. Please resize the image and try again.');
        }
    }

    public static function isHeifBytes(string $rawBytes): bool
    {
        if (strlen($rawBytes) < 12 || substr($rawBytes, 4, 4) !== 'ftyp') {
            return false;
        }
        $header = strtolower(substr($rawBytes, 8, 24));
        $heifBrands = ['heic', 'heix', 'hevc', 'hevx', 'heim', 'heis', 'hevm', 'hevs', 'mif1', 'msf1', 'heif'];
        if (in_array(substr($header, 0, 4), $heifBrands, true)) {
            return true;
        }
        $compatLen = strlen($header);
        for ($offset = 8; $offset + 4 <= $compatLen; $offset += 4) {
            if (in_array(substr($header, $offset, 4), $heifBrands, true)) {
                return true;
            }
        }
        return false;
    }

    public static function transcodeHeicToJpegIfNeeded(string $rawBytes): string
    {
        if (!self::isHeifBytes($rawBytes)) {
            return $rawBytes;
        }
        if (strlen($rawBytes) > self::MAX_RAW_BYTES) {
            throw new InvalidArgumentException('Image exceeds maximum 4 MB size limit.');
        }

        if (class_exists(\Imagick::class)) {
            $imagick = null;
            try {
                $imagick = new \Imagick();
                $imagick->pingImageBlob($rawBytes);
                $w = (int)$imagick->getImageWidth();
                $h = (int)$imagick->getImageHeight();
                if ($w > 0 && $h > 0) {
                    if ($w < self::MIN_IMAGE_DIMENSION || $h < self::MIN_IMAGE_DIMENSION) {
                        throw new InvalidArgumentException('Image dimensions are too small.');
                    }
                    if (($w * $h) > self::MAX_IMAGE_PIXELS || $w > self::MAX_IMAGE_WIDTH || $h > self::MAX_IMAGE_HEIGHT) {
                        throw new InvalidArgumentException('Image resolution exceeds the maximum 4096×4096 safety limit. Please resize the image and try again.');
                    }
                }
                $imagick->clear();
                $imagick->readImageBlob($rawBytes);
                $imagick->autoOrient();
                if ($imagick->getImageWidth() > 2048 || $imagick->getImageHeight() > 2048) {
                    $imagick->thumbnailImage(2048, 2048, true);
                }
                $imagick->setImageFormat('jpeg');
                $imagick->setImageCompressionQuality(92);
                $jpegBlob = $imagick->getImageBlob();
                if (strlen($jpegBlob) >= 64) {
                    self::assertSafeImageDimensions($jpegBlob);
                    return $jpegBlob;
                }
            } catch (InvalidArgumentException $e) {
                throw $e;
            } catch (Throwable) {
                // Fall through to CLI converters
            } finally {
                if ($imagick instanceof \Imagick) {
                    $imagick->clear();
                    $imagick->destroy();
                }
            }
        }

        $tmpBase = @tempnam(sys_get_temp_dir(), 'lm_heic_in_');
        if (!is_string($tmpBase)) {
            throw new InvalidArgumentException('Unable to allocate temporary buffer for HEIC conversion.');
        }
        $inPath = $tmpBase . '.heic';
        $outPath = $tmpBase . '.jpg';

        try {
            if (@file_put_contents($inPath, $rawBytes) === false) {
                throw new InvalidArgumentException('Unable to prepare HEIC photo for conversion.');
            }

            /** @var list<list<string>> $commands */
            $commands = [];
            foreach (['/opt/homebrew/bin/magick', '/usr/local/bin/magick', '/usr/bin/magick', '/opt/homebrew/bin/convert', '/usr/local/bin/convert', '/usr/bin/convert'] as $bin) {
                if (is_file($bin) && is_executable($bin)) {
                    $commands[] = [
                        $bin, '-limit', 'memory', '128MiB', '-limit', 'map', '256MiB', '-limit', 'area', '32MP',
                        $inPath, '-auto-orient', '-resize', '2048x2048>', '-quality', '92', 'jpg:' . $outPath,
                    ];
                    break;
                }
            }
            if (is_file('/usr/bin/sips') && is_executable('/usr/bin/sips')) {
                $commands[] = ['/usr/bin/sips', '-s', 'format', 'jpeg', '-s', 'formatOptions', '92', '-Z', '2048', $inPath, '--out', $outPath];
            }
            $ffBin = self::resolveFfmpegBinary();
            if ($ffBin !== null) {
                $commands[] = [
                    $ffBin, '-y', '-loglevel', 'error', '-i', $inPath,
                    '-frames:v', '1', '-vf', "scale='min(2048,iw)':'min(2048,ih)':force_original_aspect_ratio=decrease", '-q:v', '3', $outPath,
                ];
            }

            foreach ($commands as $argv) {
                @unlink($outPath);
                if (self::runBinaryWithTimeout($argv, 10) && is_file($outPath) && (int)@filesize($outPath) >= 64) {
                    $jpeg = @file_get_contents($outPath);
                    if (is_string($jpeg) && strlen($jpeg) >= 64) {
                        self::assertSafeImageDimensions($jpeg);
                        return $jpeg;
                    }
                }
            }
        } finally {
            @unlink($inPath);
            @unlink($outPath);
            @unlink($tmpBase);
        }

        throw new InvalidArgumentException('HEIC/HEIF photos require ImageMagick or FFmpeg HEIF support on this server. Please save as JPEG or PNG and try again.');
    }

    /**
     * @param list<string> $argv
     */
    public static function runBinaryWithTimeout(array $argv, int $timeoutSec): bool
    {
        $proc = @proc_open(
            $argv,
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes
        );
        if (!is_resource($proc)) {
            return false;
        }
        fclose($pipes[0]);
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);

        $deadline = microtime(true) + $timeoutSec;
        $exitCode = -1;
        while (true) {
            $status = proc_get_status($proc);
            if (!$status['running']) {
                $exitCode = (int)$status['exitcode'];
                break;
            }
            if (microtime(true) > $deadline) {
                proc_terminate($proc, 9);
                break;
            }
            usleep(50_000);
        }

        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($proc);
        return $exitCode === 0;
    }

    public static function resolveGdFontFile(): ?string
    {
        foreach ([
            '/System/Library/Fonts/Supplemental/Arial.ttf',
            '/System/Library/Fonts/Helvetica.ttc',
            '/usr/share/fonts/dejavu/DejaVuSans.ttf',
            '/usr/share/fonts/truetype/dejavu/DejaVuSans.ttf',
            '/usr/share/fonts/truetype/dejavu/DejaVuSans-Bold.ttf',
            '/usr/share/fonts/truetype/liberation/LiberationSans-Bold.ttf',
        ] as $candidateFont) {
            if (is_file($candidateFont)) {
                return $candidateFont;
            }
        }
        return null;
    }

    public static function drawFilledRoundedRect(GdImage $img, int $x1, int $y1, int $x2, int $y2, int $radius, int $color): void
    {
        $w = $x2 - $x1 + 1;
        $h = $y2 - $y1 + 1;
        $r = max(0, min($radius, (int)floor($w / 2), (int)floor($h / 2)));
        if ($r <= 1) {
            imagefilledrectangle($img, $x1, $y1, $x2, $y2, $color);
            return;
        }
        $dia = $r * 2;
        imagefilledellipse($img, $x1 + $r, $y1 + $r, $dia, $dia, $color);
        imagefilledellipse($img, $x2 - $r, $y1 + $r, $dia, $dia, $color);
        imagefilledellipse($img, $x1 + $r, $y2 - $r, $dia, $dia, $color);
        imagefilledellipse($img, $x2 - $r, $y2 - $r, $dia, $dia, $color);
        imagefilledrectangle($img, $x1 + $r, $y1, $x2 - $r, $y2, $color);
        imagefilledrectangle($img, $x1, $y1 + $r, $x2, $y2 - $r, $color);
    }

    public static function renderBrandWatermarkPng(
        int $width = 512,
        int $height = 56,
        string $label = 'myfamilyplatform.com',
        bool $centred = false
    ): ?string {
        if (!function_exists('imagecreatetruecolor') || !function_exists('imagepng')) {
            return null;
        }
        $safeW = max(160, $width);
        $safeH = max(44, $height + 12);
        $clean = trim(preg_replace('/\s+/', ' ', strip_tags($label)) ?? '');
        if ($clean === '') {
            $clean = 'myfamilyplatform.com';
        }

        $img = @imagecreatetruecolor($safeW, $safeH);
        if (!$img instanceof GdImage) {
            return null;
        }
        imagealphablending($img, false);
        imagesavealpha($img, true);

        $transparent = imagecolorallocatealpha($img, 0, 0, 0, 127);
        if ($transparent !== false) {
            imagefilledrectangle($img, 0, 0, $safeW, $safeH, $transparent);
        }

        $fontFile = self::resolveGdFontFile();
        $fontSize = max(12.0, round($safeW * 0.023, 1));
        $gdFont = $safeW >= 540 ? 4 : 3;
        if ($fontFile !== null && function_exists('imagettfbbox') && function_exists('imagettftext')) {
            $bbox = @imagettfbbox($fontSize, 0.0, $fontFile, $clean);
            $txtW = is_array($bbox) ? (int)abs($bbox[2] - $bbox[0]) : strlen($clean) * 8;
            $txtH = is_array($bbox) ? (int)abs($bbox[7] - $bbox[1]) : 15;
        } else {
            $txtW = strlen($clean) * imagefontwidth($gdFont);
            $txtH = imagefontheight($gdFont);
        }

        $dotDia = 6;
        $dotGap = 8;
        $contentW = $dotDia + $dotGap + $txtW;
        $pillPadX = 16;
        $insetX = 24;
        $insetBottom = 24;
        $pillH = max(32, min($safeH - $insetBottom - 4, $txtH + 14));
        if ($pillH % 2 === 0) {
            $pillH++;
        }
        $pillW = max($pillH + 4, min($safeW - ($insetX * 2), $contentW + $pillPadX * 2));
        $pillY2 = max($pillH + 2, $safeH - $insetBottom);
        $pillY1 = max(2, $pillY2 - $pillH + 1);
        $pillX1 = $centred
            ? max($insetX, (int)round(($safeW - $pillW) / 2))
            : max($insetX, ($safeW - $insetX) - $pillW);
        $pillX2 = min($safeW - $insetX, $pillX1 + $pillW);

        $cy = $pillY1 + (int)(($pillH - 1) / 2);

        $bgCol = imagecolorallocatealpha($img, 15, 18, 25, 28);
        $accentCol = imagecolorallocatealpha($img, 251, 191, 36, 16);
        $textCol = imagecolorallocatealpha($img, 255, 255, 255, 36);
        if ($bgCol !== false) {
            self::drawFilledRoundedRect($img, $pillX1, $pillY1, $pillX2, $pillY2, (int)(($pillH - 1) / 2), $bgCol);
        }
        imagealphablending($img, true);

        $contentX = $pillX1 + (int)round(($pillW - $contentW) / 2);
        if ($accentCol !== false) {
            imagefilledellipse($img, $contentX + 3, $cy, $dotDia, $dotDia, $accentCol);
        }
        if ($textCol !== false) {
            $tx = $contentX + $dotDia + $dotGap;
            if ($fontFile !== null && function_exists('imagettftext')) {
                $ty = $pillY1 + (int)round(($pillH + $txtH) / 2) - 1;
                @imagettftext($img, $fontSize, 0.0, $tx, $ty, $textCol, $fontFile, $clean);
            } else {
                $ty = $pillY1 + (int)round(($pillH - $txtH) / 2);
                @imagestring($img, $gdFont, $tx, $ty, $clean, $textCol);
            }
        }

        ob_start();
        imagepng($img);
        $pngBytes = ob_get_clean();
        unset($img);

        return (is_string($pngBytes) && strlen($pngBytes) > 64) ? $pngBytes : null;
    }

    public static function renderCaptionOverlayPng(
        string $text,
        int $width = 512,
        int $height = 172,
        string $brandLabel = 'myfamilyplatform.com'
    ): ?string {
        $clean = trim(preg_replace('/\s+/', ' ', strip_tags($text)) ?? '');
        if ($clean === '' || !function_exists('imagecreatetruecolor') || !function_exists('imagepng')) {
            return null;
        }
        $clean = mb_substr($clean, 0, 140);

        $safeW = max(200, $width);
        $insetX = 24;
        $insetBottom = 24;
        $cardW = max(140, $safeW - ($insetX * 2));
        $innerPadX = 22;
        $maxTextW = max(90, $cardW - ($innerPadX * 2));

        $fontFile = self::resolveGdFontFile();
        $fontSize = max(14.0, min(18.0, round($safeW * 0.029, 1)));
        $wmSize = max(10.5, min(13.0, round($fontSize * 0.72, 1)));

        /** @var list<string> $lines */
        $lines = [];
        if ($fontFile !== null && function_exists('imagettfbbox')) {
            $words = preg_split('/\s+/', $clean) ?: [$clean];
            $curLine = '';
            foreach ($words as $word) {
                $cand = $curLine === '' ? $word : ($curLine . ' ' . $word);
                $box = @imagettfbbox($fontSize, 0.0, $fontFile, $cand);
                $wPx = is_array($box) ? (int)abs($box[2] - $box[0]) : strlen($cand) * 9;
                if ($wPx > $maxTextW && $curLine !== '') {
                    $lines[] = $curLine;
                    $curLine = $word;
                    if (count($lines) >= 3) {
                        break;
                    }
                } else {
                    $curLine = $cand;
                }
            }
            if ($curLine !== '' && count($lines) < 3) {
                $lines[] = $curLine;
            }
        }
        if ($lines === []) {
            $charLimit = max(18, (int)floor($maxTextW / 9));
            $wrapped = wordwrap($clean, $charLimit, "\n", true);
            $lines = array_slice(array_values(array_filter(explode("\n", $wrapped), static fn(string $l): bool => trim($l) !== '')), 0, 3);
        }
        if ($lines === []) {
            return null;
        }

        $lineH = (int)ceil($fontSize * 1.48);
        $topPad = 16;
        $divGapTop = 10;
        $divGapBot = 10;
        $wmText = trim($brandLabel) !== '' ? trim($brandLabel) : 'myfamilyplatform.com';
        $wmH = (int)ceil($wmSize * 1.25);
        $botPad = 14;
        $cardH = $topPad + (count($lines) * $lineH) + $divGapTop + 1 + $divGapBot + $wmH + $botPad;

        $canvasH = max(84, max($height, $cardH + $insetBottom + 8));
        $img = @imagecreatetruecolor($safeW, $canvasH);
        if (!$img instanceof GdImage) {
            return null;
        }
        imagealphablending($img, false);
        imagesavealpha($img, true);

        $transparent = imagecolorallocatealpha($img, 0, 0, 0, 127);
        if ($transparent !== false) {
            imagefilledrectangle($img, 0, 0, $safeW, $canvasH, $transparent);
        }

        $cardX1 = $insetX;
        $cardX2 = $safeW - $insetX;
        $cardY2 = $canvasH - $insetBottom;
        $cardY1 = max(4, $cardY2 - $cardH);

        $bgCol = imagecolorallocatealpha($img, 15, 18, 25, 28);
        if ($bgCol !== false) {
            self::drawFilledRoundedRect($img, $cardX1, $cardY1, $cardX2, $cardY2, 18, $bgCol);
        }
        imagealphablending($img, true);

        $whiteCol = imagecolorallocatealpha($img, 255, 255, 255, 2);
        $dividerCol = imagecolorallocatealpha($img, 255, 255, 255, 104);
        $brandCol = imagecolorallocatealpha($img, 255, 255, 255, 44);

        foreach ($lines as $i => $lineText) {
            if ($whiteCol === false) {
                continue;
            }
            if ($fontFile !== null && function_exists('imagettftext')) {
                $bbox = @imagettfbbox($fontSize, 0.0, $fontFile, $lineText);
                $txtW = is_array($bbox) ? (int)abs($bbox[2] - $bbox[0]) : strlen($lineText) * 9;
                $x = max($cardX1 + $innerPadX, (int)round(($safeW - $txtW) / 2));
                $y = $cardY1 + $topPad + (int)ceil($fontSize) + ($i * $lineH);
                @imagettftext($img, $fontSize, 0.0, $x, $y, $whiteCol, $fontFile, $lineText);
            } else {
                $gdFont = $safeW >= 540 ? 5 : 4;
                $txtW = strlen($lineText) * imagefontwidth($gdFont);
                $x = max($cardX1 + $innerPadX, (int)round(($safeW - $txtW) / 2));
                $y = $cardY1 + $topPad + ($i * 20);
                @imagestring($img, $gdFont, $x, $y, $lineText, $whiteCol);
            }
        }

        $divY = $cardY1 + $topPad + (count($lines) * $lineH) + $divGapTop;
        if ($dividerCol !== false) {
            imageline($img, $cardX1 + 28, $divY, $cardX2 - 28, $divY, $dividerCol);
        }

        if ($brandCol !== false) {
            if ($fontFile !== null && function_exists('imagettftext')) {
                $wmBox = @imagettfbbox($wmSize, 0.0, $fontFile, $wmText);
                $wmW = is_array($wmBox) ? (int)abs($wmBox[2] - $wmBox[0]) : strlen($wmText) * 7;
                $wmX = max($cardX1 + $innerPadX, (int)round(($safeW - $wmW) / 2));
                $wmY = $divY + 1 + $divGapBot + (int)ceil($wmSize);
                @imagettftext($img, $wmSize, 0.0, $wmX, $wmY, $brandCol, $fontFile, $wmText);
            } else {
                $wmW = strlen($wmText) * imagefontwidth(3);
                $wmX = max($cardX1 + $innerPadX, (int)round(($safeW - $wmW) / 2));
                $wmY = $divY + 1 + $divGapBot;
                @imagestring($img, 3, $wmX, $wmY, $wmText, $brandCol);
            }
        }

        ob_start();
        imagepng($img);
        $pngBytes = ob_get_clean();
        unset($img);

        return (is_string($pngBytes) && strlen($pngBytes) > 64) ? $pngBytes : null;
    }
}
