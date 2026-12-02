<?php

declare(strict_types=1);

namespace Tests;

use PHPUnit\Framework\TestCase;
use Src\Cinematic\DirectorApi;
use Src\Cinematic\FrameQualityInspector;
use Src\Cinematic\ReferenceBrief;
use Src\Cinematic\SceneGreyboxSpec;
use Src\Cinematic\ShotChainer;
use Src\Cinematic\ShotRenderer;
use Src\Cinematic\StoryboardContactSheet;
use Src\Exceptions\ValidationException;

final class CinematicWorkflowTest extends TestCase
{
    public function testAllReferencePresetsPassWcagAaContrast(): void
    {
        foreach (ReferenceBrief::presets() as $id => $preset) {
            $brief = ReferenceBrief::fromArray(['aesthetic' => $id]);
            $palette = $brief->getPalette();
            $this->assertGreaterThanOrEqual(
                4.5,
                FrameQualityInspector::contrastRatio($palette['text'], $palette['bg']),
                "Preset {$id} failed body contrast"
            );
            $this->assertGreaterThanOrEqual(
                4.5,
                FrameQualityInspector::contrastRatio($palette['text'], $palette['surface']),
                "Preset {$id} failed surface contrast"
            );
        }
    }

    public function testReferenceBriefRejectsSsrfAndUnsafeUrls(): void
    {
        $unsafeUrls = [
            'http://example.com/reel',
            'https://127.0.0.1/admin',
            'https://169.254.169.254/latest/meta-data',
            'https://localhost/internal',
            'https://localhost./internal',
            'https://[::1]/secret',
            'https://[::ffff:127.0.0.1]/admin',
            'https://[::ffff:10.0.0.1]/admin',
            'https://2130706433/',
            'https://0x7f000001/',
            'https://0177.0.0.1/',
            'https://user:pass@youtube.com/watch?v=1',
            'javascript:alert(1)',
        ];

        foreach ($unsafeUrls as $badUrl) {
            try {
                ReferenceBrief::fromArray([
                    'aesthetic'        => 'editorial_telemetry',
                    'referenceSources' => [
                        ['platform' => 'youtube', 'label' => 'Ref', 'url' => $badUrl],
                    ],
                ]);
                $this->fail('Expected ValidationException for URL: ' . $badUrl);
            } catch (ValidationException) {
                $this->addToAssertionCount(1);
            }
        }

        $safe = ReferenceBrief::fromArray([
            'aesthetic'        => 'architectural_noir',
            'tier'             => ReferenceBrief::TIER_LEVEL2_3D_STAGE,
            'greybox'          => true,
            'referenceSources' => [
                ['platform' => 'youtube', 'label' => 'Camera pacing study', 'url' => 'https://youtu.be/uoRNXp77Vwc', 'note' => 'Slow dolly beats'],
                ['platform' => 'tiktok', 'label' => 'Creator handle', 'url' => 'https://www.tiktok.com/@creator/video/123', 'note' => 'Kinetic pacing'],
            ],
        ]);
        $this->assertSame('architectural_noir', $safe->getAesthetic());
        $this->assertTrue($safe->isGreybox());
        $this->assertCount(2, $safe->getReferenceSources());
        $this->assertSame('https://www.tiktok.com/@creator/video/123', $safe->getReferenceSources()[1]['url']);
    }

    public function testDirectorApiStoryboardContactSheetAndApprovalGate(): void
    {
        $payload = [
            'assets'    => ['options', 'tradeoffs', 'verdict'],
            'style'     => 'storytelling',
            'beatCount' => 6,
            'reference' => [
                'aesthetic' => 'tactile_3d_stage',
                'tier'      => ReferenceBrief::TIER_LEVEL3_ASSET_PIPELINE,
                'greybox'   => true,
            ],
            'shots' => [
                ['id' => 's1', 'durationSec' => 3.0, 'camera' => 'dolly', 'audioIntent' => 'dialogue', 'prompt' => 'Compare @options clearly'],
                ['id' => 's2', 'durationSec' => 3.0, 'camera' => 'pan_right', 'audioIntent' => 'sfx', 'prompt' => 'Weigh @tradeoffs and @verdict'],
            ],
        ];

        $board = DirectorApi::storyboard($payload);
        $this->assertTrue($board['ok']);
        $this->assertSame(0.0, $board['costGbp']);
        $this->assertSame(6, $board['contactSheet']['beatCount']);
        $this->assertTrue($board['contactSheet']['greybox']);
        $this->assertCount(6, $board['contactSheet']['beats']);
        $this->assertStringContainsString('GREYBOX', $board['contactSheet']['beats'][0]['svgMarkup']);
        $this->assertTrue($board['qaReport']['passed']);

        $approvalHash = (string) $board['contactSheet']['approvalHash'];
        $this->assertSame(64, strlen($approvalHash));

        $tmpDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'sce_wf_' . bin2hex(random_bytes(4));
        mkdir($tmpDir, 0700, true);
        try {
            // Render blocked when approval required and hash missing or tampered
            try {
                DirectorApi::render(
                    $payload + ['requireStoryboardApproval' => true, 'approvalHash' => str_repeat('0', 64)],
                    $tmpDir,
                    'blocked',
                    640,
                    360,
                    new ShotRenderer('')
                );
                $this->fail('Expected ValidationException for unapproved render');
            } catch (ValidationException $e) {
                $this->assertStringContainsString('approved', strtolower($e->getMessage()));
            }

            // Render proceeds when valid approval hash supplied (using empty ffmpeg to test deterministic fallback)
            $rendered = DirectorApi::render(
                $payload + ['requireStoryboardApproval' => true, 'approvalHash' => $approvalHash],
                $tmpDir,
                'approved_film',
                640,
                360,
                new ShotRenderer('')
            );
            $this->assertTrue($rendered['ok']);
            $this->assertTrue($rendered['qaReport']['passed']);
            $this->assertSame('fallback', $rendered['render']['status']);
        } finally {
            foreach (scandir($tmpDir) ?: [] as $f) {
                if ($f !== '.' && $f !== '..') {
                    @unlink($tmpDir . DIRECTORY_SEPARATOR . $f);
                }
            }
            @rmdir($tmpDir);
        }
    }

    public function testStoryboardEscapesXssAndInspectsLowContrastFailure(): void
    {
        $brief = ReferenceBrief::fromArray([
            'aesthetic' => 'editorial_telemetry',
            'palette'   => ['bg' => '#111111', 'surface' => '#181818', 'text' => '#222222'],
        ]);

        $sheet = StoryboardContactSheet::fromScenes([
            ['id' => 'sc1', 'duration' => 5.0, 'title' => '<script>alert(1)</script> Weekly Pulse'],
        ], $brief, 3);

        $this->assertCount(3, $sheet['beats']);
        $this->assertStringNotContainsString('<script>', $sheet['beats'][0]['svgMarkup']);
        $this->assertStringContainsString('&lt;script&gt;', $sheet['beats'][0]['svgMarkup']);

        $qa = FrameQualityInspector::inspectScenes([
            ['id' => 'sc1', 'duration' => 5.0, 'title' => 'Pulse', 'narration' => 'Clean brief'],
        ], $brief);
        $this->assertFalse($qa['passed']);
        $this->assertLessThan(4.5, $qa['contrastBody']);
    }

    public function testSceneGreyboxSpecBuildsBlenderManifestAndRejectsBadBounds(): void
    {
        $spec = SceneGreyboxSpec::fromArray([
            'sceneId'        => 'crossroads_hub',
            'title'          => 'The Crossroads 3D Hub',
            'greyboxDefault' => false,
            'cameraKeyframes' => [
                ['name' => 'establishing', 'preset' => 'establishing', 'position' => [0, 5, 14], 'target' => [0, 2, 0], 'fov' => 45],
                ['name' => 'hero', 'preset' => 'hero_closeup', 'position' => [2, 3, 6], 'target' => [0, 2, 0], 'fov' => 38],
            ],
            'lightingRig' => ['mood' => 'noir', 'keyIntensity' => 1.4, 'fillIntensity' => 0.4, 'rimIntensity' => 0.9, 'keyHex' => '#38f8ee', 'rimHex' => '#ffbf69'],
            'objects' => [
                ['id' => 'apex_tower', 'primitive' => 'box', 'label' => 'Apex Tower', 'position' => [-6, 4, 0], 'scale' => [2.5, 8.0, 2.5]],
                ['id' => 'elena_hub', 'primitive' => 'cylinder', 'label' => 'Elena Hub', 'position' => [0, 2, 0], 'scale' => [3.0, 4.0, 3.0]],
            ],
        ]);

        $manifest = $spec->toBlenderManifest();
        $this->assertSame('1.0', $manifest['schemaVersion']);
        $this->assertSame('crossroads_hub', $manifest['sceneId']);
        $this->assertCount(2, $manifest['cameraKeyframes']);
        $this->assertCount(2, $manifest['objects']);

        $this->expectException(ValidationException::class);
        SceneGreyboxSpec::fromArray([
            'sceneId' => 'bad',
            'title'   => 'Bad',
            'objects' => [
                ['id' => 'x', 'primitive' => 'invalid_mesh', 'position' => [0, 0, 0], 'scale' => [1, 1, 1]],
            ],
        ]);
    }

    public function testShotChainerBuildsSafeKeyframeStillArgs(): void
    {
        $cmds = ShotChainer::buildKeyframeStillArgs('/tmp/film.mp4', [0.0, 2.5, 5.0], '/tmp/stills', 'beat');
        $this->assertCount(3, $cmds);
        $this->assertSame('-ss', $cmds[1][1]);
        $this->assertSame('2.500', $cmds[1][2]);
        $this->assertSame('/tmp/stills/beat_02.png', $cmds[1][9]);

        try {
            ShotChainer::buildKeyframeStillArgs('/tmp/film.mp4', [NAN], '/tmp/stills');
            $this->fail('Expected ValidationException for NAN timestamp');
        } catch (ValidationException) {
            $this->addToAssertionCount(1);
        }

        $this->expectException(ValidationException::class);
        ShotChainer::buildKeyframeStillArgs('../etc/passwd', [1.0], '/tmp/stills');
    }

    public function testSceneGreyboxSpecRejectsNanAndPreservesMultibyteUtf8Labels(): void
    {
        $spec = SceneGreyboxSpec::fromArray([
            'sceneId' => 'utf8_scene',
            'title'   => 'Café Booth — Stage',
            'objects' => [
                ['id' => 'cafe', 'primitive' => 'box', 'label' => str_repeat('Café — ', 20), 'position' => [0, 0, 0], 'scale' => [1, 1, 1]],
            ],
        ]);
        $json = json_encode($spec->toBlenderManifest());
        $this->assertIsString($json);

        $this->expectException(ValidationException::class);
        SceneGreyboxSpec::fromArray([
            'sceneId'         => 'nan_scene',
            'title'           => 'NAN Scene',
            'cameraKeyframes' => [
                ['name' => 'cam1', 'preset' => 'establishing', 'position' => [NAN, 1.0, 2.0], 'target' => [0, 0, 0], 'fov' => 45.0],
            ],
        ]);
    }
}
