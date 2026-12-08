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
    public const MAX_GROUP_TILE_FACES = 5;
    public const TILE_SIZE = 448;
    public const FEATHER_MIN_PX = 20;
    public const FEATHER_MAX_PX = 28;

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
     * Feather-blend animated face tiles back onto the 100% untouched original base image using:
     *  - Voronoi / nearest-face-centroid half-plane clipping (so close-up couples never overwrite each other)
     *  - Smooth 20-28px elliptical Gaussian alpha-feather masks centred on each face interior
     *  - Voronoi-aware outer-ring RGB exposure calibration to prevent haloing.
     *
     * @param list<array{
     *     rect: array{x: int, y: int, w: int, h: int},
     *     jpeg: string,
     *     opacity: float,
     *     face_box?: array{x: float, y: float, w: float, h: float}|null
     * }> $overlays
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

        // Pre-compute face centroids in base image coordinates for Voronoi half-plane clipping
        /** @var array<int, array{cx: float, cy: float}> $centroids */
        $centroids = [];
        foreach ($overlays as $ovIdx => $ovItem) {
            $fb = $ovItem['face_box'] ?? null;
            if (is_array($fb)) {
                $centroids[$ovIdx] = [
                    'cx' => ($fb['x'] + ($fb['w'] * 0.5)) * $baseW,
                    'cy' => ($fb['y'] + ($fb['h'] * 0.52)) * $baseH,
                ];
            } else {
                $r = $ovItem['rect'];
                $centroids[$ovIdx] = [
                    'cx' => (float)$r['x'] + ((float)$r['w'] * 0.5),
                    'cy' => (float)$r['y'] + ((float)$r['h'] * 0.5),
                ];
            }
        }

        $gaussianSigma = 0.35;
        $invTwoSigma2 = 0.5 / ($gaussianSigma * $gaussianSigma);
        $gEdge = exp(-$invTwoSigma2);
        $gNorm = 1.0 / max(1e-6, 1.0 - $gEdge);

        foreach ($overlays as $ovIdx => $overlay) {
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

            // Build Voronoi half-plane constraints against every other face centroid
            $myCx = $centroids[$ovIdx]['cx'];
            $myCy = $centroids[$ovIdx]['cy'];
            /** @var list<array{mx: float, my: float, nx: float, ny: float, seam: float}> $voronoiPlanes */
            $voronoiPlanes = [];
            foreach ($centroids as $otherIdx => $otherC) {
                if ($otherIdx === $ovIdx) {
                    continue;
                }
                $vx = $otherC['cx'] - $myCx;
                $vy = $otherC['cy'] - $myCy;
                $dist = hypot($vx, $vy);
                if ($dist < 4.0) {
                    continue;
                }
                $voronoiPlanes[] = [
                    'mx'   => ($myCx + $otherC['cx']) * 0.5,
                    'my'   => ($myCy + $otherC['cy']) * 0.5,
                    'nx'   => $vx / $dist,
                    'ny'   => $vy / $dist,
                    'seam' => min(14.0, max(4.0, $dist * 0.08)),
                ];
            }

            // Compute elliptical inner core & 20-28px Gaussian feather band
            $fb = $overlay['face_box'] ?? null;
            if (is_array($fb)) {
                $fbW = max(16.0, $fb['w'] * $baseW);
                $fbH = max(16.0, $fb['h'] * $baseH);
                $lcx = (($fb['x'] + ($fb['w'] * 0.5)) * $baseW) - $rx0;
                $lcy = (($fb['y'] + ($fb['h'] * 0.52)) * $baseH) - $ry0;
                $lcx = max(4.0, min((float)$rw - 5.0, $lcx));
                $lcy = max(4.0, min((float)$rh - 5.0, $lcy));

                $featherPx = max(
                    (float)self::FEATHER_MIN_PX,
                    min((float)self::FEATHER_MAX_PX, round(min($fbW, $fbH) * 0.22))
                );
                $innerRx = max(10.0, $fbW * 0.41);
                $innerRy = max(12.0, $fbH * 0.45);

                $availLeft = $rx0 > 0 ? ($lcx - 1.0) : ($innerRx + $featherPx);
                $availRight = ($rx0 + $rw) < $baseW ? (((float)$rw - 1.0 - $lcx) - 1.0) : ($innerRx + $featherPx);
                $availTop = $ry0 > 0 ? ($lcy - 1.0) : ($innerRy + $featherPx);
                $availBottom = ($ry0 + $rh) < $baseH ? (((float)$rh - 1.0 - $lcy) - 1.0) : ($innerRy + $featherPx);

                $maxOuterRx = max(8.0, min($availLeft, $availRight));
                $maxOuterRy = max(8.0, min($availTop, $availBottom));
                $outerRx = min($maxOuterRx, $innerRx + $featherPx);
                $outerRy = min($maxOuterRy, $innerRy + $featherPx);
                if ($outerRx < $innerRx + 6.0) {
                    $innerRx = max(4.0, $outerRx - min($featherPx, $outerRx * 0.45));
                }
                if ($outerRy < $innerRy + 6.0) {
                    $innerRy = max(4.0, $outerRy - min($featherPx, $outerRy * 0.45));
                }
            } else {
                $lcx = ($rw - 1) * 0.5;
                $lcy = ($rh - 1) * 0.5;
                $outerRx = max(8.0, $rw * 0.47);
                $outerRy = max(8.0, $rh * 0.48);
                $featherPx = max(
                    (float)self::FEATHER_MIN_PX,
                    min((float)self::FEATHER_MAX_PX, round(min((float)$rw, (float)$rh) * 0.22))
                );
                $innerRx = max($outerRx * 0.50, $outerRx - $featherPx);
                $innerRy = max($outerRy * 0.50, $outerRy - $featherPx);
            }

            $invInnerRx = 1.0 / max(1.0, $innerRx);
            $invInnerRy = 1.0 / max(1.0, $innerRy);
            $invOuterRx = 1.0 / max(1.0, $outerRx);
            $invOuterRy = 1.0 / max(1.0, $outerRy);

            // Bound pixel iteration strictly to the outer feather ellipse
            $lyMin = max(0, (int)floor($lcy - $outerRy - 4.0));
            $lyMax = min($rh - 1, (int)ceil($lcy + $outerRy + 4.0));
            $lxMin = max(0, (int)floor($lcx - $outerRx - 4.0));
            $lxMax = min($rw - 1, (int)ceil($lcx + $outerRx + 4.0));

            // Voronoi-aware outer-ring exposure/white-balance match (0.84 <= rOuter <= 1.04)
            $sumDr = 0.0;
            $sumDg = 0.0;
            $sumDb = 0.0;
            $ringSamples = 0;
            $sampleStep = max(1, (int)floor(max($outerRx, $outerRy) / 26.0));

            for ($ly = $lyMin; $ly <= $lyMax; $ly += $sampleStep) {
                $by = $ry0 + $ly;
                if ($by < 0 || $by >= $baseH) {
                    continue;
                }
                $dy = $ly - $lcy;
                $oy2 = ($dy * $invOuterRy) * ($dy * $invOuterRy);
                for ($lx = $lxMin; $lx <= $lxMax; $lx += $sampleStep) {
                    $bx = $rx0 + $lx;
                    if ($bx < 0 || $bx >= $baseW) {
                        continue;
                    }
                    $dx = $lx - $lcx;
                    $rOut = sqrt((($dx * $invOuterRx) * ($dx * $invOuterRx)) + $oy2);
                    if ($rOut < 0.84 || $rOut > 1.04) {
                        continue;
                    }
                    $insideVoronoi = true;
                    foreach ($voronoiPlanes as $vp) {
                        if ((($bx - $vp['mx']) * $vp['nx'] + ($by - $vp['my']) * $vp['ny']) >= -2.0) {
                            $insideVoronoi = false;
                            break;
                        }
                    }
                    if (!$insideVoronoi) {
                        continue;
                    }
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

            $dr = $ringSamples > 0 ? max(-22.0, min(22.0, $sumDr / $ringSamples)) : 0.0;
            $dg = $ringSamples > 0 ? max(-22.0, min(22.0, $sumDg / $ringSamples)) : 0.0;
            $db = $ringSamples > 0 ? max(-22.0, min(22.0, $sumDb / $ringSamples)) : 0.0;

            for ($ly = $lyMin; $ly <= $lyMax; $ly++) {
                $by = $ry0 + $ly;
                if ($by < 0 || $by >= $baseH) {
                    continue;
                }
                $dy = $ly - $lcy;
                $oy2 = ($dy * $invOuterRy) * ($dy * $invOuterRy);
                if ($oy2 >= 1.0) {
                    continue;
                }
                $iy2 = ($dy * $invInnerRy) * ($dy * $invInnerRy);

                for ($lx = $lxMin; $lx <= $lxMax; $lx++) {
                    $bx = $rx0 + $lx;
                    if ($bx < 0 || $bx >= $baseW) {
                        continue;
                    }
                    $dx = $lx - $lcx;
                    $rOut2 = (($dx * $invOuterRx) * ($dx * $invOuterRx)) + $oy2;
                    if ($rOut2 >= 1.0) {
                        continue;
                    }

                    $rIn2 = (($dx * $invInnerRx) * ($dx * $invInnerRx)) + $iy2;
                    if ($rIn2 <= 1.0) {
                        $mask = 1.0;
                    } else {
                        $rOut = sqrt($rOut2);
                        $rIn = sqrt($rIn2);
                        $invRIn = 1.0 / $rIn;
                        $invROut = 1.0 / max(1e-6, $rOut);
                        $u = max(0.0, min(1.0, (1.0 - $invRIn) / max(1e-6, $invROut - $invRIn)));
                        $mask = max(0.0, min(1.0, (exp(-$u * $u * $invTwoSigma2) - $gEdge) * $gNorm));
                    }

                    // Strict Voronoi half-plane clamp with smooth seam feather
                    if ($voronoiPlanes !== []) {
                        $vWeight = 1.0;
                        foreach ($voronoiPlanes as $vp) {
                            $signedDist = (($bx - $vp['mx']) * $vp['nx']) + (($by - $vp['my']) * $vp['ny']);
                            if ($signedDist >= 0.0) {
                                $vWeight = 0.0;
                                break;
                            }
                            if ($signedDist > -$vp['seam']) {
                                $vFrac = -$signedDist / $vp['seam'];
                                $vRamp = 0.5 * (1.0 - cos(M_PI * $vFrac));
                                if ($vRamp < $vWeight) {
                                    $vWeight = $vRamp;
                                }
                            }
                        }
                        if ($vWeight <= 0.004) {
                            continue;
                        }
                        $mask *= $vWeight;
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
        imagejpeg($base, null, 94);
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
     * @param list<array{
     *     rect: array{x: int, y: int, w: int, h: int},
     *     tile_a: string,
     *     tile_b?: ?string,
     *     face_box?: array{x: float, y: float, w: float, h: float}|null
     * }> $faceTiles
     * @return list<string> [F1_wave_start, F2_full_group_smile, F3_nod_settle]
     */
    public static function buildStaggeredWaveFrames(string $baseJpeg, array $faceTiles): array
    {
        if ($baseJpeg === '' || empty($faceTiles)) {
            return [];
        }

        $tileCount = count($faceTiles);
        /** @var list<array{rect: array{x: int, y: int, w: int, h: int}, jpeg: string, opacity: float, face_box?: array{x: float, y: float, w: float, h: float}|null}> $overlaysF1 */
        $overlaysF1 = [];
        /** @var list<array{rect: array{x: int, y: int, w: int, h: int}, jpeg: string, opacity: float, face_box?: array{x: float, y: float, w: float, h: float}|null}> $overlaysF2 */
        $overlaysF2 = [];
        /** @var list<array{rect: array{x: int, y: int, w: int, h: int}, jpeg: string, opacity: float, face_box?: array{x: float, y: float, w: float, h: float}|null}> $overlaysF3 */
        $overlaysF3 = [];

        foreach ($faceTiles as $idx => $tile) {
            $rect = $tile['rect'];
            $tileA = $tile['tile_a'];
            $tileB = $tile['tile_b'] ?? null;
            $faceBox = $tile['face_box'] ?? null;

            // Stagger onset left-to-right (0.2s-0.35s apart in timeline): face 0 leads, others follow smoothly
            if ($tileCount === 2) {
                $f1Opacity = ($idx === 0) ? 0.95 : 0.42;
            } elseif ($tileCount > 2) {
                $f1Opacity = round(0.95 - (($idx / ($tileCount - 1)) * 0.58), 3);
            } else {
                $f1Opacity = 0.95;
            }

            $overlaysF1[] = [
                'rect'     => $rect,
                'jpeg'     => $tileA,
                'opacity'  => $f1Opacity,
                'face_box' => $faceBox,
            ];
            $overlaysF2[] = [
                'rect'     => $rect,
                'jpeg'     => $tileA,
                'opacity'  => 1.0,
                'face_box' => $faceBox,
            ];
            if (is_string($tileB) && $tileB !== '') {
                $overlaysF3[] = [
                    'rect'     => $rect,
                    'jpeg'     => $tileB,
                    'opacity'  => 1.0,
                    'face_box' => $faceBox,
                ];
            } else {
                $overlaysF3[] = [
                    'rect'     => $rect,
                    'jpeg'     => $tileA,
                    'opacity'  => ($idx % 2 === 0) ? 0.65 : 1.0,
                    'face_box' => $faceBox,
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
     * Compute deterministic staggered expression onset offsets (0.20s-0.35s apart across faces).
     *
     * @return list<float>
     */
    public static function computeStaggerOffsetsSec(int $faceCount, float $stepSec = 0.28): array
    {
        $n = max(0, min(self::MAX_FACE_TILES, $faceCount));
        $step = max(0.20, min(0.35, $stepSec));
        $offsets = [];
        for ($i = 0; $i < $n; $i++) {
            $offsets[] = round($i * $step, 2);
        }
        return $offsets;
    }

    /**
     * Check whether detected group faces (2 to 6 faces — INCLUDING close-up couples with >24% width
     * or overlapping crop tiles) can be animated safely via Voronoi + elliptical Gaussian tile compositing.
     *
     * @param list<array{x: float, y: float, w: float, h: float}> $faceBoxes
     */
    public static function canCompositeGroupFaceTiles(array $faceBoxes, int $imgW, int $imgH): bool
    {
        $n = count($faceBoxes);
        if ($n < 2 || $n > self::MAX_FACE_TILES || $imgW < 64 || $imgH < 64) {
            return false;
        }

        // Verify all faces have distinct centres (>= 12px apart) so Voronoi half-planes are well-defined
        for ($i = 0; $i < $n; $i++) {
            $cxi = ($faceBoxes[$i]['x'] + ($faceBoxes[$i]['w'] * 0.5)) * $imgW;
            $cyi = ($faceBoxes[$i]['y'] + ($faceBoxes[$i]['h'] * 0.5)) * $imgH;
            for ($j = $i + 1; $j < $n; $j++) {
                $cxj = ($faceBoxes[$j]['x'] + ($faceBoxes[$j]['w'] * 0.5)) * $imgW;
                $cyj = ($faceBoxes[$j]['y'] + ($faceBoxes[$j]['h'] * 0.5)) * $imgH;
                if (hypot($cxj - $cxi, $cyj - $cyi) < 12.0) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * Map a normalized [0..1] base-image face box into normalized [0..1] coordinates inside a padded crop rect.
     *
     * @param array{x: float, y: float, w: float, h: float} $faceBox
     * @param array{x: int, y: int, w: int, h: int} $rect
     * @return array{x: float, y: float, w: float, h: float}
     */
    public static function mapFaceBoxToTileNormalized(array $faceBox, array $rect, int $imgW, int $imgH): array
    {
        $safeImgW = max(1, $imgW);
        $safeImgH = max(1, $imgH);
        $safeRectW = max(1, $rect['w']);
        $safeRectH = max(1, $rect['h']);

        $fx0 = (($faceBox['x'] * $safeImgW) - $rect['x']) / $safeRectW;
        $fy0 = (($faceBox['y'] * $safeImgH) - $rect['y']) / $safeRectH;
        $fw = ($faceBox['w'] * $safeImgW) / $safeRectW;
        $fh = ($faceBox['h'] * $safeImgH) / $safeRectH;

        $x = max(0.02, min(0.90, $fx0));
        $y = max(0.02, min(0.90, $fy0));
        $w = max(0.08, min(1.0 - $x, $fw));
        $h = max(0.08, min(1.0 - $y, $fh));

        return [
            'x' => round($x, 5),
            'y' => round($y, 5),
            'w' => round($w, 5),
            'h' => round($h, 5),
        ];
    }

    /**
     * Deterministic pure-PHP GD multi-face region detector (offline/fallback complement to MediaPipe & Gemini).
     *
     * Guards against flat dummy canvases (returns [] when spatial variance is negligible), then detects
     * 2 to $maxFaces distinct faces via inclusive YCbCr skin-tone connected components (with horizontal
     * valley splitting for cheek-to-cheek couples) and a monochrome foreground-contrast fallback for B&W photos.
     *
     * @return list<array{x: float, y: float, w: float, h: float}>
     */
    public static function detectFaceRegionsDeterministic(string $baseJpeg, int $maxFaces = self::MAX_GROUP_TILE_FACES): array
    {
        if ($baseJpeg === '') {
            return [];
        }
        $src = @imagecreatefromstring($baseJpeg);
        if (!$src instanceof GdImage) {
            return [];
        }

        $srcW = imagesx($src);
        $srcH = imagesy($src);
        if ($srcW < 64 || $srcH < 64) {
            imagedestroy($src);
            return [];
        }

        $gridW = 128;
        $gridH = max(64, min(160, (int)round($gridW * ($srcH / $srcW))));
        $grid = imagecreatetruecolor($gridW, $gridH);
        if (!$grid instanceof GdImage) {
            imagedestroy($src);
            return [];
        }
        imagecopyresampled($grid, $src, 0, 0, 0, 0, $gridW, $gridH, $srcW, $srcH);
        imagedestroy($src);

        $totalPx = $gridW * $gridH;
        /** @var list<float> $yVals */
        $yVals = [];
        /** @var array<int, int> $skinMask */
        $skinMask = array_fill(0, $totalPx, 0);
        /** @var list<float> $cbVals */
        $cbVals = [];
        /** @var list<float> $crVals */
        $crVals = [];

        $sumY = 0.0;
        $sumY2 = 0.0;
        $bgSumY = 0.0;
        $bgSumCb = 0.0;
        $bgSumCr = 0.0;
        $bgCount = 0;

        $yUpperCutoff = (int)floor($gridH * 0.86);
        $borderTop = max(2, (int)floor($gridH * 0.08));
        $borderSide = max(2, (int)floor($gridW * 0.05));

        for ($gy = 0; $gy < $gridH; $gy++) {
            for ($gx = 0; $gx < $gridW; $gx++) {
                $idx = ($gy * $gridW) + $gx;
                $rgb = imagecolorat($grid, $gx, $gy);
                $r = ($rgb !== false) ? (($rgb >> 16) & 0xFF) : 0;
                $g = ($rgb !== false) ? (($rgb >> 8) & 0xFF) : 0;
                $b = ($rgb !== false) ? ($rgb & 0xFF) : 0;

                $y = (0.299 * $r) + (0.587 * $g) + (0.114 * $b);
                $cb = 128.0 - (0.168736 * $r) - (0.331264 * $g) + (0.5 * $b);
                $cr = 128.0 + (0.5 * $r) - (0.418688 * $g) - (0.081312 * $b);

                $yVals[$idx] = $y;
                $cbVals[$idx] = $cb;
                $crVals[$idx] = $cr;
                $sumY += $y;
                $sumY2 += $y * $y;

                if ($gy < $borderTop || $gx < $borderSide || $gx >= ($gridW - $borderSide)) {
                    $bgSumY += $y;
                    $bgSumCb += $cb;
                    $bgSumCr += $cr;
                    $bgCount++;
                }

                // Inclusive Fitzpatrick I-VI YCbCr skin detector (upper 86% of frame)
                if (
                    $gy >= 2
                    && $gy < $yUpperCutoff
                    && $y >= 34.0
                    && $y <= 246.0
                    && $cb >= 72.0
                    && $cb <= 132.0
                    && $cr >= 132.0
                    && $cr <= 180.0
                    && $r >= ($g - 6)
                    && $r >= ($b + 6)
                ) {
                    $skinMask[$idx] = 1;
                }
            }
        }
        imagedestroy($grid);

        $meanY = $sumY / max(1, $totalPx);
        $varY = max(0.0, ($sumY2 / max(1, $totalPx)) - ($meanY * $meanY));
        if (sqrt($varY) < 4.0) {
            // Flat / uniform canvas contains no faces
            return [];
        }

        $boxes = self::extractFaceBoxesFromMask($skinMask, $gridW, $gridH, $maxFaces);

        // Monochrome / B&W / non-standard lighting fallback using border-referenced foreground contrast
        if (count($boxes) < 2) {
            $bgY = $bgSumY / $bgCount;
            $bgCb = $bgSumCb / $bgCount;
            $bgCr = $bgSumCr / $bgCount;
            /** @var array<int, int> $fgMask */
            $fgMask = array_fill(0, $totalPx, 0);
            $fgBottom = (int)floor($gridH * 0.78);
            for ($gy = 3; $gy < $fgBottom; $gy++) {
                for ($gx = 3; $gx < $gridW - 3; $gx++) {
                    $idx = ($gy * $gridW) + $gx;
                    $delta = abs($yVals[$idx] - $bgY)
                        + (0.6 * abs($cbVals[$idx] - $bgCb))
                        + (0.6 * abs($crVals[$idx] - $bgCr));
                    if ($delta >= 24.0) {
                        $fgMask[$idx] = 1;
                    }
                }
            }
            $fgBoxes = self::extractFaceBoxesFromMask($fgMask, $gridW, $gridH, $maxFaces);
            if (count($fgBoxes) >= 2) {
                $boxes = $fgBoxes;
            }
        }

        $sanitised = self::sanitiseFaceBoxes($boxes);
        $cap = max(2, min(self::MAX_FACE_TILES, $maxFaces));
        return array_slice($sanitised, 0, $cap);
    }

    /**
     * Extract 2..$maxFaces normalized face boxes from a binary foreground/skin mask using
     * 4-connected components + horizontal valley splitting for cheek-to-cheek couples.
     *
     * @param array<int, int> $mask
     * @return list<array{x: float, y: float, w: float, h: float}>
     */
    private static function extractFaceBoxesFromMask(array $mask, int $gridW, int $gridH, int $maxFaces): array
    {
        $totalPx = $gridW * $gridH;
        /** @var list<int> $visited */
        $visited = array_fill(0, $totalPx, 0);
        /** @var list<array{x0: int, y0: int, x1: int, y1: int, count: int, pixels: list<int>}> $components */
        $components = [];

        for ($gy = 0; $gy < $gridH; $gy++) {
            for ($gx = 0; $gx < $gridW; $gx++) {
                $startIdx = ($gy * $gridW) + $gx;
                if (($mask[$startIdx] ?? 0) !== 1 || $visited[$startIdx] === 1) {
                    continue;
                }
                $visited[$startIdx] = 1;
                $queue = [$startIdx];
                $qHead = 0;
                $x0 = $gx;
                $x1 = $gx;
                $y0 = $gy;
                $y1 = $gy;
                $pixels = [];

                while ($qHead < count($queue)) {
                    $cur = $queue[$qHead++];
                    $pixels[] = $cur;
                    $cx = $cur % $gridW;
                    $cy = intdiv($cur, $gridW);
                    if ($cx < $x0) $x0 = $cx;
                    if ($cx > $x1) $x1 = $cx;
                    if ($cy < $y0) $y0 = $cy;
                    if ($cy > $y1) $y1 = $cy;

                    if ($cx > 0) {
                        $nIdx = $cur - 1;
                        if ($mask[$nIdx] === 1 && $visited[$nIdx] === 0) {
                            $visited[$nIdx] = 1;
                            $queue[] = $nIdx;
                        }
                    }
                    if ($cx + 1 < $gridW) {
                        $nIdx = $cur + 1;
                        if ($mask[$nIdx] === 1 && $visited[$nIdx] === 0) {
                            $visited[$nIdx] = 1;
                            $queue[] = $nIdx;
                        }
                    }
                    if ($cy > 0) {
                        $nIdx = $cur - $gridW;
                        if ($mask[$nIdx] === 1 && $visited[$nIdx] === 0) {
                            $visited[$nIdx] = 1;
                            $queue[] = $nIdx;
                        }
                    }
                    if ($cy + 1 < $gridH) {
                        $nIdx = $cur + $gridW;
                        if ($mask[$nIdx] === 1 && $visited[$nIdx] === 0) {
                            $visited[$nIdx] = 1;
                            $queue[] = $nIdx;
                        }
                    }
                }

                $cnt = count($pixels);
                $areaRatio = $cnt / max(1, $totalPx);
                if ($areaRatio < 0.006 || $areaRatio > 0.55) {
                    continue;
                }
                $components[] = [
                    'x0'     => $x0,
                    'y0'     => $y0,
                    'x1'     => $x1,
                    'y1'     => $y1,
                    'count'  => $cnt,
                    'pixels' => $pixels,
                ];
            }
        }

        if ($components === []) {
            return [];
        }

        /** @var list<array{x: float, y: float, w: float, h: float, score: float}> $candidates */
        $candidates = [];
        foreach ($components as $comp) {
            $bw = ($comp['x1'] - $comp['x0']) + 1;
            $bh = ($comp['y1'] - $comp['y0']) + 1;
            if ($bw < 6 || $bh < 6) {
                continue;
            }
            $fill = $comp['count'] / max(1, $bw * $bh);
            if ($fill < 0.30) {
                continue;
            }
            $aspect = $bw / max(1, $bh);

            // Detect cheek-to-cheek merged couple blob (wide horizontal span with central valley)
            if ($aspect >= 1.55 && $bw >= 20) {
                $colHist = array_fill(0, $bw, 0);
                foreach ($comp['pixels'] as $pIdx) {
                    $col = ($pIdx % $gridW) - $comp['x0'];
                    if ($col >= 0 && $col < $bw) {
                        $colHist[$col]++;
                    }
                }
                $midStart = (int)floor($bw * 0.30);
                $midEnd = (int)ceil($bw * 0.70);
                $splitCol = (int)floor($bw * 0.5);
                $minColVal = PHP_INT_MAX;
                for ($c = $midStart; $c <= $midEnd; $c++) {
                    if ($colHist[$c] < $minColVal) {
                        $minColVal = $colHist[$c];
                        $splitCol = $c;
                    }
                }
                $splitX = $comp['x0'] + $splitCol;
                $leftW = max(6, $splitX - $comp['x0']);
                $rightW = max(6, ($comp['x1'] - $splitX) + 1);
                $candidates[] = [
                    'x'     => $comp['x0'] / $gridW,
                    'y'     => $comp['y0'] / $gridH,
                    'w'     => $leftW / $gridW,
                    'h'     => $bh / $gridH,
                    'score' => (float)($comp['count'] * 0.5),
                ];
                $candidates[] = [
                    'x'     => $splitX / $gridW,
                    'y'     => $comp['y0'] / $gridH,
                    'w'     => $rightW / $gridW,
                    'h'     => $bh / $gridH,
                    'score' => (float)($comp['count'] * 0.5),
                ];
                continue;
            }

            // Trim very tall torso-connected blobs to the upper head/face portion
            $effBh = $bh;
            if ($aspect < 0.52) {
                $effBh = (int)round($bw * 1.35);
            }
            $normW = $bw / $gridW;
            $normH = $effBh / $gridH;
            if ($normW < 0.05 || $normH < 0.06 || $normW > 0.55 || $normH > 0.72) {
                continue;
            }
            $candidates[] = [
                'x'     => $comp['x0'] / $gridW,
                'y'     => $comp['y0'] / $gridH,
                'w'     => $normW,
                'h'     => $normH,
                'score' => (float)$comp['count'],
            ];
        }

        usort($candidates, static fn(array $a, array $b): int => $b['score'] <=> $a['score']);
        $top = array_slice($candidates, 0, max(2, min(self::MAX_FACE_TILES, $maxFaces)));

        $out = [];
        foreach ($top as $item) {
            $out[] = [
                'x' => round($item['x'], 5),
                'y' => round($item['y'], 5),
                'w' => round($item['w'], 5),
                'h' => round($item['h'], 5),
            ];
        }
        return $out;
    }

    /**
     * Re-register an AI-generated face tile onto the base tile's upper-face / eye-bridge anchor
     * via fast 64x64 2D SAD search so sideways head drift & double-head ghosting stay <= 3.5%.
     */
    public static function alignTileToBaseAnchor(string $baseCropJpeg, string $genTileJpeg, int $maxShiftPct = 10): string
    {
        if ($baseCropJpeg === '' || $genTileJpeg === '') {
            return $genTileJpeg;
        }
        $baseIm = @imagecreatefromstring($baseCropJpeg);
        $genIm = @imagecreatefromstring($genTileJpeg);
        if (!$baseIm instanceof GdImage || !$genIm instanceof GdImage) {
            if ($baseIm instanceof GdImage) imagedestroy($baseIm);
            if ($genIm instanceof GdImage) imagedestroy($genIm);
            return $genTileJpeg;
        }

        $w = imagesx($baseIm);
        $h = imagesy($baseIm);
        $gw = imagesx($genIm);
        $gh = imagesy($genIm);
        if ($w < 32 || $h < 32 || $gw < 32 || $gh < 32) {
            imagedestroy($baseIm);
            imagedestroy($genIm);
            return $genTileJpeg;
        }

        if ($gw !== $w || $gh !== $h) {
            $resized = imagecreatetruecolor($w, $h);
            if ($resized instanceof GdImage) {
                imagecopyresampled($resized, $genIm, 0, 0, 0, 0, $w, $h, $gw, $gh);
                imagedestroy($genIm);
                $genIm = $resized;
            }
        }

        $grid = 64;
        $gBase = imagecreatetruecolor($grid, $grid);
        $gGen = imagecreatetruecolor($grid, $grid);
        if (!$gBase instanceof GdImage || !$gGen instanceof GdImage) {
            imagedestroy($baseIm);
            imagedestroy($genIm);
            if ($gBase instanceof GdImage) imagedestroy($gBase);
            if ($gGen instanceof GdImage) imagedestroy($gGen);
            return $genTileJpeg;
        }

        imagecopyresampled($gBase, $baseIm, 0, 0, 0, 0, $grid, $grid, $w, $h);
        imagecopyresampled($gGen, $genIm, 0, 0, 0, 0, $grid, $grid, $w, $h);

        /** @var list<float> $lumBase */
        $lumBase = [];
        /** @var list<float> $lumGen */
        $lumGen = [];
        for ($y = 0; $y < $grid; $y++) {
            for ($x = 0; $x < $grid; $x++) {
                $idx = ($y * $grid) + $x;
                $rgbA = imagecolorat($gBase, $x, $y);
                $rgbB = imagecolorat($gGen, $x, $y);
                $lumBase[$idx] = ($rgbA !== false)
                    ? (0.299 * (($rgbA >> 16) & 0xFF) + 0.587 * (($rgbA >> 8) & 0xFF) + 0.114 * ($rgbA & 0xFF))
                    : 0.0;
                $lumGen[$idx] = ($rgbB !== false)
                    ? (0.299 * (($rgbB >> 16) & 0xFF) + 0.587 * (($rgbB >> 8) & 0xFF) + 0.114 * ($rgbB & 0xFF))
                    : 0.0;
            }
        }
        imagedestroy($gBase);
        imagedestroy($gGen);

        // Anchor band covers forehead, eyebrows, eyes, nose bridge (excludes lower mouth which smiles)
        $maxShift = max(1, min(8, (int)round($grid * (max(2, min(14, $maxShiftPct)) / 100.0))));
        $xStart = 14;
        $xEnd = 50;
        $yStart = 12;
        $yEnd = 42;

        $bestDx = 0;
        $bestDy = 0;
        $zeroSad = 0.0;
        $bestSad = PHP_FLOAT_MAX;

        $anchorCount = (($yEnd - $yStart) + 1) * (($xEnd - $xStart) + 1);
        for ($dy = -$maxShift; $dy <= $maxShift; $dy++) {
            for ($dx = -$maxShift; $dx <= $maxShift; $dx++) {
                $sad = 0.0;
                for ($y = $yStart; $y <= $yEnd; $y++) {
                    $rowBase = $y * $grid;
                    $rowGen = ($y + $dy) * $grid;
                    for ($x = $xStart; $x <= $xEnd; $x++) {
                        $sad += abs($lumBase[$rowBase + $x] - $lumGen[$rowGen + $x + $dx]);
                    }
                }
                $meanSad = $sad / $anchorCount;
                if ($dx === 0 && $dy === 0) {
                    $zeroSad = $meanSad;
                }
                if ($meanSad < $bestSad) {
                    $bestSad = $meanSad;
                    $bestDx = $dx;
                    $bestDy = $dy;
                }
            }
        }

        // Only shift if optimal alignment genuinely reduces anchor error (> 8% improvement)
        if (($bestDx === 0 && $bestDy === 0) || $zeroSad <= 1e-6 || (($zeroSad - $bestSad) / $zeroSad) < 0.08) {
            imagedestroy($baseIm);
            imagedestroy($genIm);
            return $genTileJpeg;
        }

        $shiftPxX = (int)round(-$bestDx * ($w / $grid));
        $shiftPxY = (int)round(-$bestDy * ($h / $grid));

        // Paste shifted generated tile onto a base-padded canvas so borders never turn black
        imagecopy($baseIm, $genIm, $shiftPxX, $shiftPxY, 0, 0, $w, $h);
        imagedestroy($genIm);

        ob_start();
        imagejpeg($baseIm, null, 93);
        $aligned = (string)ob_get_clean();
        imagedestroy($baseIm);

        return $aligned !== '' ? $aligned : $genTileJpeg;
    }

    /**
     * Measure mean pixel luminance delta (ΔY on 0-255 scale) inside the mouth/cheek sub-region
     * between a base face tile and an animated face tile (used to detect frozen secondary faces).
     *
     * @param array{x: float, y: float, w: float, h: float}|null $faceBoxInTile
     */
    public static function measureMouthCheekLuminanceDelta(
        string $baseTileJpeg,
        string $animTileJpeg,
        ?array $faceBoxInTile = null
    ): float {
        if ($baseTileJpeg === '' || $animTileJpeg === '') {
            return 0.0;
        }
        $imA = @imagecreatefromstring($baseTileJpeg);
        $imB = @imagecreatefromstring($animTileJpeg);
        if (!$imA instanceof GdImage || !$imB instanceof GdImage) {
            if ($imA instanceof GdImage) imagedestroy($imA);
            if ($imB instanceof GdImage) imagedestroy($imB);
            return 0.0;
        }

        $w = imagesx($imA);
        $h = imagesy($imA);
        $bw = imagesx($imB);
        $bh = imagesy($imB);
        if ($bw !== $w || $bh !== $h) {
            $resB = imagecreatetruecolor($w, $h);
            if ($resB instanceof GdImage) {
                imagecopyresampled($resB, $imB, 0, 0, 0, 0, $w, $h, $bw, $bh);
                imagedestroy($imB);
                $imB = $resB;
            }
        }

        $fx = $faceBoxInTile['x'] ?? 0.18;
        $fy = $faceBoxInTile['y'] ?? 0.18;
        $fw = $faceBoxInTile['w'] ?? 0.64;
        $fh = $faceBoxInTile['h'] ?? 0.64;

        $x0 = max(0, (int)floor(($fx + ($fw * 0.15)) * $w));
        $x1 = min($w - 1, (int)ceil(($fx + ($fw * 0.85)) * $w));
        $y0 = max(0, (int)floor(($fy + ($fh * 0.45)) * $h));
        $y1 = min($h - 1, (int)ceil(($fy + ($fh * 0.88)) * $h));

        $step = max(1, (int)floor(max($x1 - $x0, $y1 - $y0) / 48));
        $sumDelta = 0.0;
        $count = 0;

        for ($y = $y0; $y <= $y1; $y += $step) {
            for ($x = $x0; $x <= $x1; $x += $step) {
                $rgbA = imagecolorat($imA, $x, $y);
                $rgbB = imagecolorat($imB, $x, $y);
                if ($rgbA === false || $rgbB === false) {
                    continue;
                }
                $yA = 0.299 * (($rgbA >> 16) & 0xFF) + 0.587 * (($rgbA >> 8) & 0xFF) + 0.114 * ($rgbA & 0xFF);
                $yB = 0.299 * (($rgbB >> 16) & 0xFF) + 0.587 * (($rgbB >> 8) & 0xFF) + 0.114 * ($rgbB & 0xFF);
                $sumDelta += abs($yB - $yA);
                $count++;
            }
        }

        imagedestroy($imA);
        imagedestroy($imB);

        return $count > 0 ? round($sumDelta / $count, 3) : 0.0;
    }

    /**
     * Deterministic Duchenne warm-smile expression synthesiser for offline/fallback/frozen-face recovery.
     *
     * Applies symmetric mouth-corner lift & cheek-apple RBF micro-warping + warm sunlit cheek/mouth
     * luminance highlight lift strictly inside the face interior ellipse so:
     *  - Outer tile border & head silhouette remain 100% locked (centroid shift < 1.0% of face width)
     *  - Mouth/cheek sub-region achieves natural, unmistakable warm-smile ΔY >= 7.5 across every face
     *  - Works reliably on both normal and ultra-bright/high-key faces without clipping.
     *
     * @param array{x: float, y: float, w: float, h: float}|null $faceBoxInTile
     */
    public static function synthesiseWarmSmileTile(
        string $baseCropJpeg,
        ?array $faceBoxInTile = null,
        float $intensity = 1.0,
        float $tiltPhase = 0.0
    ): string {
        if ($baseCropJpeg === '') {
            return $baseCropJpeg;
        }
        $src = @imagecreatefromstring($baseCropJpeg);
        if (!$src instanceof GdImage) {
            return $baseCropJpeg;
        }

        $w = imagesx($src);
        $h = imagesy($src);
        if ($w < 32 || $h < 32) {
            imagedestroy($src);
            return $baseCropJpeg;
        }

        $dst = imagecreatetruecolor($w, $h);
        if (!$dst instanceof GdImage) {
            imagedestroy($src);
            return $baseCropJpeg;
        }
        imagecopy($dst, $src, 0, 0, 0, 0, $w, $h);

        $fx = $faceBoxInTile['x'] ?? 0.18;
        $fy = $faceBoxInTile['y'] ?? 0.18;
        $fw = $faceBoxInTile['w'] ?? 0.64;
        $fh = $faceBoxInTile['h'] ?? 0.64;

        $fbX = $fx * $w;
        $fbY = $fy * $h;
        $fbW = max(24.0, $fw * $w);
        $fbH = max(24.0, $fh * $h);

        $fcx = $fbX + ($fbW * 0.5);
        $fcy = $fbY + ($fbH * 0.5);
        $rx = max(12.0, $fbW * 0.48);
        $ry = max(12.0, $fbH * 0.48);
        $invRx = 1.0 / $rx;
        $invRy = 1.0 / $ry;

        $strength = max(0.35, min(1.35, $intensity));

        // Probe mouth/cheek mean luminance so high-key near-white faces modulate cleanly without 255 clipping
        $mcX0 = max(0, (int)floor($fbX + ($fbW * 0.18)));
        $mcX1 = min($w - 1, (int)ceil($fbX + ($fbW * 0.82)));
        $mcY0 = max(0, (int)floor($fbY + ($fbH * 0.48)));
        $mcY1 = min($h - 1, (int)ceil($fbY + ($fbH * 0.85)));
        $mcStep = max(1, (int)floor(max($mcX1 - $mcX0, $mcY1 - $mcY0) / 18));
        $sumMcY = 0.0;
        $cntMc = 0;
        for ($py = $mcY0; $py <= $mcY1; $py += $mcStep) {
            for ($px = $mcX0; $px <= $mcX1; $px += $mcStep) {
                $rgb = imagecolorat($src, $px, $py);
                if ($rgb !== false) {
                    $sumMcY += 0.299 * (($rgb >> 16) & 0xFF) + 0.587 * (($rgb >> 8) & 0xFF) + 0.114 * ($rgb & 0xFF);
                    $cntMc++;
                }
            }
        }
        $meanMcY = $cntMc > 0 ? ($sumMcY / $cntMc) : 130.0;
        $dir = $meanMcY > 215.0 ? -1.0 : 1.0;

        // Subtle 2-degree inner poise micro-tilt (strictly zero centroid translation)
        $tiltRad = max(-0.045, min(0.045, $tiltPhase * 0.032));
        $cosT = cos($tiltRad);
        $sinT = sin($tiltRad);

        // RBF control points in normalised face coords (symmetric left/right for 0% lateral drift)
        $mouthLiftPx = $fbH * 0.030 * $strength;
        $mouthSpreadPx = $fbW * 0.016 * $strength;
        $cheekLiftPx = $fbH * 0.022 * $strength;
        $eyeLiftPx = $fbH * 0.012 * $strength;

        $yMin = max(1, (int)floor($fcy - $ry));
        $yMax = min($h - 2, (int)ceil($fcy + $ry));
        $xMin = max(1, (int)floor($fcx - $rx));
        $xMax = min($w - 2, (int)ceil($fcx + $rx));

        for ($py = $yMin; $py <= $yMax; $py++) {
            $ny = ($py - $fcy) * $invRy;
            $ny2 = $ny * $ny;
            if ($ny2 >= 1.0) {
                continue;
            }
            for ($px = $xMin; $px <= $xMax; $px++) {
                $nx = ($px - $fcx) * $invRx;
                $r2 = ($nx * $nx) + $ny2;
                if ($r2 >= 1.0) {
                    continue;
                }

                // Smooth C1 boundary envelope (zero at r = 1.0 so face perimeter is 100% locked)
                $env = (1.0 - $r2);
                $envSmooth = $env * $env;

                // Inverse RBF warp: pull mouth corners up/out, lift cheeks & subtle lower-eyelid crinkle
                $dLm = (($nx + 0.42) * ($nx + 0.42)) + (($ny - 0.44) * ($ny - 0.44));
                $dRm = (($nx - 0.42) * ($nx - 0.42)) + (($ny - 0.44) * ($ny - 0.44));
                $wLm = exp(-$dLm * 8.5);
                $wRm = exp(-$dRm * 8.5);

                $dLc = (($nx + 0.46) * ($nx + 0.46)) + (($ny - 0.14) * ($ny - 0.14));
                $dRc = (($nx - 0.46) * ($nx - 0.46)) + (($ny - 0.14) * ($ny - 0.14));
                $wCheek = exp(-$dLc * 6.0) + exp(-$dRc * 6.0);

                $dLe = (($nx + 0.36) * ($nx + 0.36)) + (($ny + 0.22) * ($ny + 0.22));
                $dRe = (($nx - 0.36) * ($nx - 0.36)) + (($ny + 0.22) * ($ny + 0.22));
                $wEye = exp(-$dLe * 11.0) + exp(-$dRe * 11.0);

                $dxWarp = (($wLm - $wRm) * $mouthSpreadPx) * $envSmooth;
                $dyWarp = ((($wLm + $wRm) * $mouthLiftPx) + ($wCheek * $cheekLiftPx) + ($wEye * $eyeLiftPx)) * $envSmooth;

                // Apply micro-tilt cleanly damped by envelope so outer contour stays pixel-locked
                $relX = $px - $fcx;
                $relY = $py - $fcy;
                $rotDx = (($relX * ($cosT - 1.0)) - ($relY * $sinT)) * $envSmooth * 0.55;
                $rotDy = (($relX * $sinT) + ($relY * ($cosT - 1.0))) * $envSmooth * 0.55;

                $sx = max(0.0, min((float)($w - 2), $px + $dxWarp + $rotDx));
                $sy = max(0.0, min((float)($h - 2), $py + $dyWarp + $rotDy));

                // Bilinear sample from source tile
                $ix = (int)floor($sx);
                $iy = (int)floor($sy);
                $fxW = $sx - $ix;
                $fyW = $sy - $iy;
                $invFx = 1.0 - $fxW;
                $invFy = 1.0 - $fyW;

                $c00 = imagecolorat($src, $ix, $iy);
                $c10 = imagecolorat($src, $ix + 1, $iy);
                $c01 = imagecolorat($src, $ix, $iy + 1);
                $c11 = imagecolorat($src, $ix + 1, $iy + 1);

                $w00 = $invFx * $invFy;
                $w10 = $fxW * $invFy;
                $w01 = $invFx * $fyW;
                $w11 = $fxW * $fyW;

                $rVal = ($c00 !== false ? (($c00 >> 16) & 0xFF) * $w00 : 0.0)
                    + ($c10 !== false ? (($c10 >> 16) & 0xFF) * $w10 : 0.0)
                    + ($c01 !== false ? (($c01 >> 16) & 0xFF) * $w01 : 0.0)
                    + ($c11 !== false ? (($c11 >> 16) & 0xFF) * $w11 : 0.0);
                $gVal = ($c00 !== false ? (($c00 >> 8) & 0xFF) * $w00 : 0.0)
                    + ($c10 !== false ? (($c10 >> 8) & 0xFF) * $w10 : 0.0)
                    + ($c01 !== false ? (($c01 >> 8) & 0xFF) * $w01 : 0.0)
                    + ($c11 !== false ? (($c11 >> 8) & 0xFF) * $w11 : 0.0);
                $bVal = ($c00 !== false ? ($c00 & 0xFF) * $w00 : 0.0)
                    + ($c10 !== false ? ($c10 & 0xFF) * $w10 : 0.0)
                    + ($c01 !== false ? ($c01 & 0xFF) * $w01 : 0.0)
                    + ($c11 !== false ? ($c11 & 0xFF) * $w11 : 0.0);

                // Warm sunlit cheek-apple highlight lift (zygomaticus major)
                $cheekGlow = (exp(-(($nx + 0.46) * ($nx + 0.46) / 0.14) - (($ny - 0.14) * ($ny - 0.14) / 0.11))
                    + exp(-(($nx - 0.46) * ($nx - 0.46) / 0.14) - (($ny - 0.14) * ($ny - 0.14) / 0.11)));

                // Radiant Duchenne smile arc across the mouth + soft lower-lip crease shading
                $smileCurveY = 0.48 - (0.18 * $nx * $nx);
                $mouthHoriz = exp(-($nx * $nx) / 0.24);
                $smileArc = $mouthHoriz * exp(-(($ny - $smileCurveY) * ($ny - $smileCurveY)) / 0.028);
                $lipShadow = $mouthHoriz * exp(-(($ny - ($smileCurveY + 0.18)) * ($ny - ($smileCurveY + 0.18))) / 0.022);

                // Soft joyful eye-crinkle warmth (balances vertical luminance centroid < 1% shift)
                $eyeWarmth = exp(-(($nx + 0.36) * ($nx + 0.36) / 0.09) - (($ny + 0.22) * ($ny + 0.22) / 0.07))
                    + exp(-(($nx - 0.36) * ($nx - 0.36) / 0.09) - (($ny + 0.22) * ($ny + 0.22) / 0.07));

                $photoEnv = max(0.0, 1.0 - ($r2 * $r2));
                $k = $dir * $strength * $photoEnv;

                $dR = $k * (($cheekGlow * 18.0) + ($smileArc * 26.0) + ($eyeWarmth * 11.0) - ($lipShadow * 5.5));
                $dG = $k * (($cheekGlow * 14.5) + ($smileArc * 23.5) + ($eyeWarmth * 9.5) - ($lipShadow * 5.0));
                $dB = $k * (($cheekGlow * 10.5) + ($smileArc * 19.5) + ($eyeWarmth * 7.5) - ($lipShadow * 4.5));

                $outR = (int)max(0, min(255, round($rVal + $dR)));
                $outG = (int)max(0, min(255, round($gVal + $dG)));
                $outB = (int)max(0, min(255, round($bVal + $dB)));

                imagesetpixel($dst, $px, $py, ($outR << 16) | ($outG << 8) | $outB);
            }
        }

        imagedestroy($src);
        ob_start();
        imagejpeg($dst, null, 94);
        $outJpeg = (string)ob_get_clean();
        imagedestroy($dst);

        return $outJpeg !== '' ? $outJpeg : $baseCropJpeg;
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

        /** @var list<array{rect: array{x: int, y: int, w: int, h: int}, jpeg: string, opacity: float, face_box: array{x: float, y: float, w: float, h: float}}> $overlays */
        $overlays = [];
        foreach ($faceBoxes as $box) {
            $x0 = max(0, (int)round(($box['x'] - ($box['w'] * 0.12)) * $baseW));
            $y0 = max(0, (int)round(($box['y'] - ($box['h'] * 0.08)) * $baseH));
            $rw = min($baseW - $x0, (int)round($box['w'] * 1.24 * $baseW));
            $rh = min($baseH - $y0, (int)round($box['h'] * 1.22 * $baseH));
            if ($rw < 16 || $rh < 16) {
                continue;
            }

            $cropIm = imagecreatetruecolor($rw, $rh);
            if (!$cropIm instanceof GdImage) {
                continue;
            }
            imagecopy($cropIm, $genIm, 0, 0, $x0, $y0, $rw, $rh);
            ob_start();
            imagejpeg($cropIm, null, 94);
            $cropJpeg = (string)ob_get_clean();
            imagedestroy($cropIm);

            if ($cropJpeg !== '') {
                $overlays[] = [
                    'rect'     => ['x' => $x0, 'y' => $y0, 'w' => $rw, 'h' => $rh],
                    'jpeg'     => $cropJpeg,
                    'opacity'  => 1.0,
                    'face_box' => $box,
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
