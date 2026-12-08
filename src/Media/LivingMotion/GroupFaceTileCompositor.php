<?php

declare(strict_types=1);

namespace Src\Media\LivingMotion;

use GdImage;

/**
 * Pure PHP 8.x + GD Per-Face Crop & Feathered Alpha Compositor for Group Photos.
 *
 * Extracts individual head/shoulder tiles, sends them to Gemini in parallel at full portrait
 * resolution so every person (even small or serious background faces) animates visibly, and
 * feather-blends each animated face onto the 100% untouched original photograph with
 * outer-ring luminance matching and staggered "Wave of Smiles" timing.
 */
class GroupFaceTileCompositor
{
    public const MAX_FACE_TILES = 6;
    public const TILE_SIZE = 448;

    /**
     * Sanitise, clamp, deduplicate (IoU > 0.55), sort left-to-right, and cap normalized [0..1] face boxes.
     *
     * @return list<array{x: float, y: float, w: float, h: float}>
     */
    public static function sanitiseFaceBoxes(mixed $raw): array
    {
        if (!is_array($raw) || empty($raw)) {
            return [];
        }

        /** @var list<array{x: float, y: float, w: float, h: float, area: float, cx: float}> $candidates */
        $candidates = [];
        foreach ($raw as $item) {
            if (!is_array($item)) {
                continue;
            }
            $rx = $item['x'] ?? null;
            $ry = $item['y'] ?? null;
            $rw = $item['w'] ?? null;
            $rh = $item['h'] ?? null;
            if (!is_numeric($rx) || !is_numeric($ry) || !is_numeric($rw) || !is_numeric($rh)) {
                continue;
            }
            $x = (float)$rx;
            $y = (float)$ry;
            $w = (float)$rw;
            $h = (float)$rh;
            if (!is_finite($x) || !is_finite($y) || !is_finite($w) || !is_finite($h)) {
                continue;
            }
            if ($w < 0.03 || $h < 0.03 || ($w > 0.92 && $h > 0.92)) {
                continue;
            }

            $x = max(0.0, min(0.97, $x));
            $y = max(0.0, min(0.97, $y));
            $w = max(0.03, min(1.0 - $x, $w));
            $h = max(0.03, min(1.0 - $y, $h));
            if ($w < 0.03 || $h < 0.03) {
                continue;
            }

            $candidates[] = [
                'x'    => round($x, 5),
                'y'    => round($y, 5),
                'w'    => round($w, 5),
                'h'    => round($h, 5),
                'area' => $w * $h,
                'cx'   => $x + ($w * 0.5),
            ];
        }

        if ($candidates === []) {
            return [];
        }

        // Deduplicate overlapping boxes (IoU > 0.55), keeping the larger box
        usort($candidates, static fn(array $a, array $b): int => $b['area'] <=> $a['area']);
        /** @var list<array{x: float, y: float, w: float, h: float, area: float, cx: float}> $deduped */
        $deduped = [];
        foreach ($candidates as $cand) {
            $duplicate = false;
            foreach ($deduped as $kept) {
                if (self::computeIoU($cand, $kept) > 0.55) {
                    $duplicate = true;
                    break;
                }
            }
            if (!$duplicate) {
                $deduped[] = $cand;
            }
        }

        usort($deduped, static fn(array $a, array $b): int => $a['cx'] <=> $b['cx']);
        $capped = array_slice($deduped, 0, self::MAX_FACE_TILES);

        $out = [];
        foreach ($capped as $b) {
            $out[] = [
                'x' => $b['x'],
                'y' => $b['y'],
                'w' => $b['w'],
                'h' => $b['h'],
            ];
        }

        return $out;
    }

    /**
     * @param array{x: float, y: float, w: float, h: float} $a
     * @param array{x: float, y: float, w: float, h: float} $b
     */
    private static function computeIoU(array $a, array $b): float
    {
        $ix0 = max($a['x'], $b['x']);
        $iy0 = max($a['y'], $b['y']);
        $ix1 = min($a['x'] + $a['w'], $b['x'] + $b['w']);
        $iy1 = min($a['y'] + $a['h'], $b['y'] + $b['h']);
        $iw = max(0.0, $ix1 - $ix0);
        $ih = max(0.0, $iy1 - $iy0);
        $inter = $iw * $ih;
        if ($inter <= 0.0) {
            return 0.0;
        }
        $union = ($a['w'] * $a['h']) + ($b['w'] * $b['h']) - $inter;
        return $union > 1e-9 ? ($inter / $union) : 0.0;
    }

    /**
     * Expand a tight normalized face box into a square padded head/face/chin tile inside image bounds.
     *
     * @param array{x: float, y: float, w: float, h: float} $box
     * @return array{x: int, y: int, w: int, h: int}
     */
    public static function computePaddedCropRect(array $box, int $imgW, int $imgH): array
    {
        $safeW = max(64, $imgW);
        $safeH = max(64, $imgH);

        $bx = $box['x'] * $safeW;
        $by = $box['y'] * $safeH;
        $bw = $box['w'] * $safeW;
        $bh = $box['h'] * $safeH;

        $cx = $bx + ($bw * 0.5);
        $cy = $by + ($bh * 0.5);

        $maxSide = min($safeW, $safeH);
        $rawSide = max($bw * 1.55, $bh * 1.65);
        $side = (int)max(min(64, $maxSide), min($maxSide, round($rawSide)));

        $rx = (int)round($cx - ($side * 0.5));
        $ry = (int)round(($cy - 0.04 * $side) - ($side * 0.5));

        $rx = max(0, min($safeW - $side, $rx));
        $ry = max(0, min($safeH - $side, $ry));

        return [
            'x' => $rx,
            'y' => $ry,
            'w' => $side,
            'h' => $side,
        ];
    }

    /**
     * Extract a resampled square face tile JPEG from the normalised source image.
     *
     * @param array{x: int, y: int, w: int, h: int} $rect
     */
    public static function extractFaceCropJpeg(string $baseJpeg, array $rect, int $tileSize = self::TILE_SIZE): ?string
    {
        if ($baseJpeg === '' || $rect['w'] < 8 || $rect['h'] < 8) {
            return null;
        }
        $src = @imagecreatefromstring($baseJpeg);
        if (!$src instanceof GdImage) {
            return null;
        }

        $safeTile = max(64, min(768, $tileSize));
        $dst = imagecreatetruecolor($safeTile, $safeTile);
        if (!$dst instanceof GdImage) {
            imagedestroy($src);
            return null;
        }

        imagecopyresampled(
            $dst,
            $src,
            0,
            0,
            $rect['x'],
            $rect['y'],
            $safeTile,
            $safeTile,
            $rect['w'],
            $rect['h']
        );
        imagedestroy($src);

        ob_start();
        imagejpeg($dst, null, 92);
        $bytes = (string)ob_get_clean();
        imagedestroy($dst);

        return $bytes !== '' ? $bytes : null;
    }

    /**
     * Feather-blend animated face tiles back onto the 100% untouched original base image,
     * with outer-ring (0.84 <= r <= 0.98) RGB exposure calibration to prevent haloing.
     *
     * @param list<array{rect: array{x: int, y: int, w: int, h: int}, jpeg: string, opacity: float}> $overlays
     */
    public static function compositeFeatheredFaces(string $baseJpeg, array $overlays): ?string
    {
        if ($baseJpeg === '') {
            return null;
        }
        $base = @imagecreatefromstring($baseJpeg);
        if (!$base instanceof GdImage) {
            return null;
        }

        $baseW = imagesx($base);
        $baseH = imagesy($base);

        foreach ($overlays as $overlay) {
            $opacity = max(0.0, min(1.0, (float)$overlay['opacity']));
            if ($opacity <= 0.01) {
                continue;
            }
            $ovJpeg = $overlay['jpeg'];
            $rect = $overlay['rect'];
            $rw = max(0, (int)$rect['w']);
            $rh = max(0, (int)$rect['h']);
            $rx0 = (int)$rect['x'];
            $ry0 = (int)$rect['y'];
            if ($ovJpeg === '' || $rw < 8 || $rh < 8) {
                continue;
            }

            $ovRaw = @imagecreatefromstring($ovJpeg);
            if (!$ovRaw instanceof GdImage) {
                continue;
            }

            $ov = imagecreatetruecolor($rw, $rh);
            if (!$ov instanceof GdImage) {
                imagedestroy($ovRaw);
                continue;
            }
            imagecopyresampled($ov, $ovRaw, 0, 0, 0, 0, $rw, $rh, imagesx($ovRaw), imagesy($ovRaw));
            imagedestroy($ovRaw);

            $cx = ($rw - 1) * 0.5;
            $cy = ($rh - 1) * 0.5;
            $rx = max(1.0, $rw * 0.48);
            $ry = max(1.0, $rh * 0.49);

            // Outer-ring exposure/white-balance match (0.84 <= r <= 0.98)
            $sumDr = 0.0;
            $sumDg = 0.0;
            $sumDb = 0.0;
            $ringSamples = 0;
            $sampleStep = max(1, (int)floor($rw / 48));

            for ($ly = 0; $ly < $rh; $ly += $sampleStep) {
                $by = $ry0 + $ly;
                if ($by < 0 || $by >= $baseH) {
                    continue;
                }
                $ny = ($ly - $cy) / $ry;
                $ny2 = $ny * $ny;
                for ($lx = 0; $lx < $rw; $lx += $sampleStep) {
                    $bx = $rx0 + $lx;
                    if ($bx < 0 || $bx >= $baseW) {
                        continue;
                    }
                    $nx = ($lx - $cx) / $rx;
                    $r = sqrt(($nx * $nx) + $ny2);
                    if ($r >= 0.84 && $r <= 0.98) {
                        $bRgb = imagecolorat($base, $bx, $by);
                        $oRgb = imagecolorat($ov, $lx, $ly);
                        if ($bRgb !== false && $oRgb !== false) {
                            $sumDr += (($bRgb >> 16) & 0xFF) - (($oRgb >> 16) & 0xFF);
                            $sumDg += (($bRgb >> 8) & 0xFF) - (($oRgb >> 8) & 0xFF);
                            $sumDb += ($bRgb & 0xFF) - ($oRgb & 0xFF);
                            $ringSamples++;
                        }
                    }
                }
            }

            $dr = $ringSamples > 0 ? max(-24.0, min(24.0, $sumDr / $ringSamples)) : 0.0;
            $dg = $ringSamples > 0 ? max(-24.0, min(24.0, $sumDg / $ringSamples)) : 0.0;
            $db = $ringSamples > 0 ? max(-24.0, min(24.0, $sumDb / $ringSamples)) : 0.0;

            $innerR = 0.52;
            $outerR = 0.95;
            $invSpan = 1.0 / ($outerR - $innerR);

            for ($ly = 0; $ly < $rh; $ly++) {
                $by = $ry0 + $ly;
                if ($by < 0 || $by >= $baseH) {
                    continue;
                }
                $ny = ($ly - $cy) / $ry;
                $ny2 = $ny * $ny;
                for ($lx = 0; $lx < $rw; $lx++) {
                    $bx = $rx0 + $lx;
                    if ($bx < 0 || $bx >= $baseW) {
                        continue;
                    }
                    $nx = ($lx - $cx) / $rx;
                    $r = sqrt(($nx * $nx) + $ny2);
                    if ($r >= $outerR) {
                        continue;
                    }
                    if ($r <= $innerR) {
                        $mask = 1.0;
                    } else {
                        $t = ($r - $innerR) * $invSpan;
                        $mask = 0.5 * (1.0 + cos(M_PI * $t));
                    }
                    $alpha = $mask * $opacity;
                    if ($alpha <= 0.004) {
                        continue;
                    }

                    $bRgb = imagecolorat($base, $bx, $by);
                    $oRgb = imagecolorat($ov, $lx, $ly);
                    if ($bRgb === false || $oRgb === false) {
                        continue;
                    }

                    $bR = ($bRgb >> 16) & 0xFF;
                    $bG = ($bRgb >> 8) & 0xFF;
                    $bB = $bRgb & 0xFF;

                    $oR = max(0.0, min(255.0, (($oRgb >> 16) & 0xFF) + $dr));
                    $oG = max(0.0, min(255.0, (($oRgb >> 8) & 0xFF) + $dg));
                    $oB = max(0.0, min(255.0, ($oRgb & 0xFF) + $db));

                    $invA = 1.0 - $alpha;
                    $outR = (int)max(0, min(255, round($bR * $invA + $oR * $alpha)));
                    $outG = (int)max(0, min(255, round($bG * $invA + $oG * $alpha)));
                    $outB = (int)max(0, min(255, round($bB * $invA + $oB * $alpha)));

                    imagesetpixel($base, $bx, $by, ($outR << 16) | ($outG << 8) | $outB);
                }
            }

            imagedestroy($ov);
        }

        ob_start();
        imagejpeg($base, null, 92);
        $outJpeg = (string)ob_get_clean();
        imagedestroy($base);

        return $outJpeg !== '' ? $outJpeg : null;
    }

    /**
     * Stabilise a speaking keyframe for talk_tribute: keeps eyes, brows, glasses, hair,
     * clothing, and background 100% locked to the base closed-mouth frame while smoothly
     * feather-blending only the lower-face / mouth / jaw articulation from the neural frame.
     *
     * @param array{x: float, y: float, w: float, h: float} $faceBox
     */
    public static function stabiliseSpeakingKeyframe(string $baseClosedJpeg, string $speakingJpeg, array $faceBox): ?string
    {
        if ($baseClosedJpeg === '' || $speakingJpeg === '') {
            return null;
        }
        $baseIm = @imagecreatefromstring($baseClosedJpeg);
        $spkIm = @imagecreatefromstring($speakingJpeg);
        if (!$baseIm instanceof GdImage || !$spkIm instanceof GdImage) {
            if ($baseIm instanceof GdImage) {
                imagedestroy($baseIm);
            }
            if ($spkIm instanceof GdImage) {
                imagedestroy($spkIm);
            }
            return null;
        }

        $w = imagesx($baseIm);
        $h = imagesy($baseIm);
        $sw = imagesx($spkIm);
        $sh = imagesy($spkIm);
        imagedestroy($baseIm);

        if ($w < 32 || $h < 32 || $sw < 32 || $sh < 32) {
            imagedestroy($spkIm);
            return null;
        }

        // Resize speaking frame to base dimensions if slightly mismatched
        if ($sw !== $w || $sh !== $h) {
            $resized = imagecreatetruecolor($w, $h);
            if ($resized instanceof GdImage) {
                imagecopyresampled($resized, $spkIm, 0, 0, 0, 0, $w, $h, $sw, $sh);
                imagedestroy($spkIm);
                $spkIm = $resized;
            }
        }

        $x0 = (int)max(0, floor(($faceBox['x'] - 0.14 * $faceBox['w']) * $w));
        $y0 = (int)max(0, floor(($faceBox['y'] + 0.36 * $faceBox['h']) * $h));
        $x1 = (int)min($w - 1, ceil(($faceBox['x'] + 1.14 * $faceBox['w']) * $w));
        $y1 = (int)min($h - 1, ceil(($faceBox['y'] + 1.22 * $faceBox['h']) * $h));
        $rw = $x1 - $x0 + 1;
        $rh = $y1 - $y0 + 1;

        if ($rw < 16 || $rh < 16) {
            imagedestroy($spkIm);
            return null;
        }

        $cropCanvas = imagecreatetruecolor($rw, $rh);
        if (!$cropCanvas instanceof GdImage) {
            imagedestroy($spkIm);
            return null;
        }
        imagecopy($cropCanvas, $spkIm, 0, 0, $x0, $y0, $rw, $rh);
        imagedestroy($spkIm);

        ob_start();
        imagejpeg($cropCanvas, null, 92);
        $lowerJpeg = (string)ob_get_clean();
        imagedestroy($cropCanvas);

        if ($lowerJpeg === '') {
            return null;
        }

        return self::compositeFeatheredFaces($baseClosedJpeg, [[
            'rect'    => ['x' => $x0, 'y' => $y0, 'w' => $rw, 'h' => $rh],
            'jpeg'    => $lowerJpeg,
            'opacity' => 1.0,
        ]]);
    }

    /**
     * Build 3 staggered "Wave of Smiles" composite frames from per-face animated tiles.
     *
     * @param list<array{rect: array{x: int, y: int, w: int, h: int}, tile_a: string, tile_b?: ?string}> $faceTiles
     * @return list<string> [F1_wave_start, F2_full_group_smile, F3_nod_settle]
     */
    public static function buildStaggeredWaveFrames(string $baseJpeg, array $faceTiles): array
    {
        if ($baseJpeg === '' || empty($faceTiles)) {
            return [];
        }

        $overlaysF1 = [];
        $overlaysF2 = [];
        $overlaysF3 = [];

        foreach ($faceTiles as $idx => $tile) {
            $rect = $tile['rect'];
            $tileA = $tile['tile_a'];
            $tileB = $tile['tile_b'] ?? null;

            $overlaysF1[] = [
                'rect'    => $rect,
                'jpeg'    => $tileA,
                'opacity' => ($idx % 2 === 0) ? 0.95 : 0.42,
            ];
            $overlaysF2[] = [
                'rect'    => $rect,
                'jpeg'    => $tileA,
                'opacity' => 1.0,
            ];
            if (is_string($tileB) && $tileB !== '') {
                $overlaysF3[] = [
                    'rect'    => $rect,
                    'jpeg'    => $tileB,
                    'opacity' => 1.0,
                ];
            } else {
                $overlaysF3[] = [
                    'rect'    => $rect,
                    'jpeg'    => $tileA,
                    'opacity' => ($idx % 2 === 0) ? 0.65 : 1.0,
                ];
            }
        }

        $frames = [];
        foreach ([$overlaysF1, $overlaysF2, $overlaysF3] as $ovList) {
            $comp = self::compositeFeatheredFaces($baseJpeg, $ovList);
            if ($comp !== null && $comp !== '') {
                $frames[] = $comp;
            }
        }

        return $frames;
    }

    /**
     * Check whether detected group faces are well-separated enough for isolated per-face tiles.
     * Close-up couples whose faces exceed 24% width or whose crop tiles overlap another person
     * must use the full-frame anchored pipeline instead of overlapping tile pastes.
     *
     * @param list<array{x: float, y: float, w: float, h: float}> $faceBoxes
     */
    public static function areFaceTilesWellSeparated(array $faceBoxes, int $imgW, int $imgH): bool
    {
        if (count($faceBoxes) < 2) {
            return false;
        }
        $safeW = max(64, $imgW);
        $safeH = max(64, $imgH);

        /** @var list<array{x: int, y: int, w: int, h: int}> $rects */
        $rects = [];
        /** @var list<array{x: int, y: int, w: int, h: int}> $cores */
        $cores = [];
        foreach ($faceBoxes as $box) {
            if ($box['w'] > 0.24) {
                return false;
            }
            $rects[] = self::computePaddedCropRect($box, $safeW, $safeH);
            $cores[] = [
                'x' => (int)round($box['x'] * $safeW),
                'y' => (int)round($box['y'] * $safeH),
                'w' => max(8, (int)round($box['w'] * $safeW)),
                'h' => max(8, (int)round($box['h'] * $safeH)),
            ];
        }

        $n = count($rects);
        for ($i = 0; $i < $n; $i++) {
            for ($j = 0; $j < $n; $j++) {
                if ($i === $j) {
                    continue;
                }
                $rA = $rects[$i];
                $coreB = $cores[$j];
                $cx0 = max($rA['x'], $coreB['x']);
                $cy0 = max($rA['y'], $coreB['y']);
                $cx1 = min($rA['x'] + $rA['w'], $coreB['x'] + $coreB['w']);
                $cy1 = min($rA['y'] + $rA['h'], $coreB['y'] + $coreB['h']);
                if ($cx1 > $cx0 && $cy1 > $cy0) {
                    $cInter = ($cx1 - $cx0) * ($cy1 - $cy0);
                    $cArea = max(1, $coreB['w'] * $coreB['h']);
                    if (($cInter / $cArea) > 0.05) {
                        return false;
                    }
                }
                if ($j > $i) {
                    $rB = $rects[$j];
                    $ix0 = max($rA['x'], $rB['x']);
                    $iy0 = max($rA['y'], $rB['y']);
                    $ix1 = min($rA['x'] + $rA['w'], $rB['x'] + $rB['w']);
                    $iy1 = min($rA['y'] + $rA['h'], $rB['y'] + $rB['h']);
                    if ($ix1 > $ix0 && $iy1 > $iy0) {
                        $inter = ($ix1 - $ix0) * ($iy1 - $iy0);
                        $smaller = max(1, min($rA['w'] * $rA['h'], $rB['w'] * $rB['h']));
                        if (($inter / $smaller) > 0.12) {
                            return false;
                        }
                    }
                }
            }
        }

        return true;
    }

    /**
     * Reject hallucinated keyframes where the overall scene drifted wildly or a detected subject
     * disappeared / translated away from their original position.
     *
     * @param list<array{x: float, y: float, w: float, h: float}> $faceBoxes
     */
    public static function isCoherentKeyframe(string $baseJpeg, string $candidateJpeg, array $faceBoxes = []): bool
    {
        if ($baseJpeg === '' || $candidateJpeg === '') {
            return false;
        }
        $imBase = @imagecreatefromstring($baseJpeg);
        $imCand = @imagecreatefromstring($candidateJpeg);
        if (!$imBase instanceof GdImage || !$imCand instanceof GdImage) {
            if ($imBase instanceof GdImage) imagedestroy($imBase);
            if ($imCand instanceof GdImage) imagedestroy($imCand);
            return false;
        }

        $grid = 48;
        $gBase = imagecreatetruecolor($grid, $grid);
        $gCand = imagecreatetruecolor($grid, $grid);
        if (!$gBase instanceof GdImage || !$gCand instanceof GdImage) {
            imagedestroy($imBase);
            imagedestroy($imCand);
            if ($gBase instanceof GdImage) imagedestroy($gBase);
            if ($gCand instanceof GdImage) imagedestroy($gCand);
            return true;
        }

        imagecopyresampled($gBase, $imBase, 0, 0, 0, 0, $grid, $grid, imagesx($imBase), imagesy($imBase));
        imagecopyresampled($gCand, $imCand, 0, 0, 0, 0, $grid, $grid, imagesx($imCand), imagesy($imCand));
        imagedestroy($imBase);
        imagedestroy($imCand);

        $diffGrid = [];
        $sumAll = 0.0;
        for ($y = 0; $y < $grid; $y++) {
            for ($x = 0; $x < $grid; $x++) {
                $rgbA = imagecolorat($gBase, $x, $y);
                $rgbB = imagecolorat($gCand, $x, $y);
                $dR = abs((($rgbA >> 16) & 0xFF) - (($rgbB >> 16) & 0xFF));
                $dG = abs((($rgbA >> 8) & 0xFF) - (($rgbB >> 8) & 0xFF));
                $dB = abs(($rgbA & 0xFF) - ($rgbB & 0xFF));
                $pxMad = ($dR + $dG + $dB) / 3.0;
                $diffGrid[$y][$x] = $pxMad;
                $sumAll += $pxMad;
            }
        }
        imagedestroy($gBase);
        imagedestroy($gCand);

        if (($sumAll / ($grid * $grid)) > 40.0) {
            return false;
        }

        $regions = [];
        if (count($faceBoxes) >= 2) {
            foreach ($faceBoxes as $box) {
                $regions[] = [
                    'x0' => max(0, (int)floor($box['x'] * $grid)),
                    'y0' => max(0, (int)floor($box['y'] * $grid)),
                    'x1' => min($grid - 1, (int)ceil(($box['x'] + $box['w']) * $grid)),
                    'y1' => min($grid - 1, (int)ceil(($box['y'] + $box['h']) * $grid)),
                ];
            }
        } elseif (count($faceBoxes) === 0) {
            $regions[] = ['x0' => 0, 'y0' => 4, 'x1' => 22, 'y1' => 43];
            $regions[] = ['x0' => 25, 'y0' => 4, 'x1' => 47, 'y1' => 43];
        }

        foreach ($regions as $reg) {
            $regSum = 0.0;
            $regCount = 0;
            for ($y = $reg['y0']; $y <= $reg['y1']; $y++) {
                for ($x = $reg['x0']; $x <= $reg['x1']; $x++) {
                    $regSum += $diffGrid[$y][$x];
                    $regCount++;
                }
            }
            if ($regCount > 0 && ($regSum / $regCount) > 52.0) {
                return false;
            }
        }

        return true;
    }

    /**
     * Pixel-lock outer head/hat/hair/shoulder silhouettes and sky/backdrop to $baseJpeg while
     * feather-compositing each detected face's inner facial expression (eyes, cheeks, nose, mouth)
     * from $generatedJpeg so xfade=transition=fade cannot produce double-head silhouette ghosting.
     *
     * @param list<array{x: float, y: float, w: float, h: float}> $faceBoxes
     */
    public static function stabiliseMultiFaceKeyframe(string $baseJpeg, string $generatedJpeg, array $faceBoxes): ?string
    {
        if ($baseJpeg === '' || $generatedJpeg === '' || count($faceBoxes) < 2) {
            return null;
        }

        $baseIm = @imagecreatefromstring($baseJpeg);
        $genIm = @imagecreatefromstring($generatedJpeg);
        if (!$baseIm instanceof GdImage || !$genIm instanceof GdImage) {
            if ($baseIm instanceof GdImage) imagedestroy($baseIm);
            if ($genIm instanceof GdImage) imagedestroy($genIm);
            return null;
        }

        $baseW = imagesx($baseIm);
        $baseH = imagesy($baseIm);
        $genW = imagesx($genIm);
        $genH = imagesy($genIm);
        imagedestroy($baseIm);

        if ($baseW < 64 || $baseH < 64 || $genW < 64 || $genH < 64) {
            imagedestroy($genIm);
            return null;
        }

        if ($genW !== $baseW || $genH !== $baseH) {
            $resizedGen = imagecreatetruecolor($baseW, $baseH);
            if ($resizedGen instanceof GdImage) {
                imagecopyresampled($resizedGen, $genIm, 0, 0, 0, 0, $baseW, $baseH, $genW, $genH);
                imagedestroy($genIm);
                $genIm = $resizedGen;
            }
        }

        /** @var list<array{rect: array{x: int, y: int, w: int, h: int}, jpeg: string, opacity: float}> $overlays */
        $overlays = [];
        foreach ($faceBoxes as $box) {
            $x0 = max(0, (int)round(($box['x'] + ($box['w'] * 0.04)) * $baseW));
            $y0 = max(0, (int)round(($box['y'] + ($box['h'] * 0.10)) * $baseH));
            $rw = min($baseW - $x0, (int)round($box['w'] * 0.92 * $baseW));
            $rh = min($baseH - $y0, (int)round($box['h'] * 0.94 * $baseH));
            if ($rw < 16 || $rh < 16) {
                continue;
            }

            $cropIm = imagecreatetruecolor($rw, $rh);
            if (!$cropIm instanceof GdImage) {
                continue;
            }
            imagecopy($cropIm, $genIm, 0, 0, $x0, $y0, $rw, $rh);
            ob_start();
            imagejpeg($cropIm, null, 93);
            $cropJpeg = (string)ob_get_clean();
            imagedestroy($cropIm);

            if ($cropJpeg !== '') {
                $overlays[] = [
                    'rect'    => ['x' => $x0, 'y' => $y0, 'w' => $rw, 'h' => $rh],
                    'jpeg'    => $cropJpeg,
                    'opacity' => 1.0,
                ];
            }
        }
        imagedestroy($genIm);

        if ($overlays === []) {
            return null;
        }

        return self::compositeFeatheredFaces($baseJpeg, $overlays);
    }
}
