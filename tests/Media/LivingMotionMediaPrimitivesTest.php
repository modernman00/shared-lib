<?php

declare(strict_types=1);

namespace Tests\Media;

use InvalidArgumentException;
use PDO;
use PHPUnit\Framework\TestCase;
use Src\Media\LivingMotion\GroupFaceTileCompositor;
use Src\Media\LivingMotion\LivingMotionCleanupService;
use Src\Media\LivingMotion\LivingMotionMediaPrimitives;
use Src\Media\LivingMotion\PcmVisemeAnalyzer;

final class LivingMotionMediaPrimitivesTest extends TestCase
{
    public function testMusicMoodSanitisationAndWavSynthesis(): void
    {
        $this->assertSame('nostalgic_acoustic', LivingMotionMediaPrimitives::sanitiseMusicBed('gentle_strings'));
        $this->assertSame('warm_piano', LivingMotionMediaPrimitives::sanitiseMusicBed('warm_piano'));
        $this->assertSame('joyful_celebration', LivingMotionMediaPrimitives::sanitiseMusicBed('joyful_celebration'));
        $this->assertSame('none', LivingMotionMediaPrimitives::sanitiseMusicBed('unknown_bed'));
        $this->assertNull(LivingMotionMediaPrimitives::generateAmbientMusicWav('none', 2.0));

        foreach (['warm_piano', 'joyful_celebration', 'nostalgic_acoustic'] as $style) {
            $wav = LivingMotionMediaPrimitives::generateAmbientMusicWav($style, 2.2);
            $this->assertIsString($wav);
            $this->assertGreaterThan(44, strlen($wav));
            $this->assertSame('RIFF', substr($wav, 0, 4));
            $this->assertSame('WAVE', substr($wav, 8, 4));
        }
    }

    public function testBrandWatermarkAndCaptionOverlaysRenderForBothPlatforms(): void
    {
        $familyBadge = LivingMotionMediaPrimitives::renderBrandWatermarkPng(512, 56, 'myfamilyplatform.com', false);
        $partyBadge = LivingMotionMediaPrimitives::renderBrandWatermarkPng(576, 56, 'mypartyplatform.com', true);

        $this->assertIsString($familyBadge);
        $this->assertStringStartsWith("\x89PNG", $familyBadge);
        $this->assertIsString($partyBadge);
        $this->assertStringStartsWith("\x89PNG", $partyBadge);

        $partyCap = LivingMotionMediaPrimitives::renderCaptionOverlayPng(
            'Happy 60th Birthday Mum!',
            512,
            172,
            'mypartyplatform.com'
        );
        $this->assertIsString($partyCap);
        $this->assertStringStartsWith("\x89PNG", $partyCap);
    }

    public function testDecompressionBombAndHeifGuards(): void
    {
        $this->assertTrue(LivingMotionMediaPrimitives::isHeifBytes("\x00\x00\x00\x18ftypheic\x00\x00\x00\x00"));
        $this->assertTrue(LivingMotionMediaPrimitives::isHeifBytes("\x00\x00\x00\x18ftypmif1\x00\x00\x00\x00heic"));
        $this->assertFalse(LivingMotionMediaPrimitives::isHeifBytes("\x89PNG\r\n\x1a\n"));

        $ihdrData = pack('NNCCCCC', 5000, 5000, 8, 2, 0, 0, 0);
        $bombPng = "\x89PNG\r\n\x1a\n"
            . pack('N', 13) . 'IHDR' . $ihdrData . pack('N', crc32('IHDR' . $ihdrData))
            . pack('N', 0) . 'IEND' . pack('N', crc32('IEND'));

        $this->expectException(InvalidArgumentException::class);
        LivingMotionMediaPrimitives::assertSafeImageDimensions($bombPng);
    }

    public function testDailyQuotaForFamilyAndPartyTables(): void
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->exec('CREATE TABLE family_living_motion_jobs (id INTEGER PRIMARY KEY AUTOINCREMENT, job_id TEXT, user_id TEXT, status TEXT, created_at TEXT)');
        $pdo->exec('CREATE TABLE party_living_motion_jobs (id INTEGER PRIMARY KEY AUTOINCREMENT, job_id TEXT, caller_key TEXT, status TEXT, created_at TEXT)');

        $todayUtc = gmdate('Y-m-d H:i:s');
        $insFam = $pdo->prepare('INSERT INTO family_living_motion_jobs (job_id, user_id, status, created_at) VALUES (?, ?, ?, ?)');
        for ($i = 0; $i < 10; $i++) {
            $insFam->execute(['lm_' . $i, 'fam_user_1', 'completed', $todayUtc]);
        }
        $insFam->execute(['lm_fail', 'fam_user_1', 'failed', $todayUtc]);

        $famStd = LivingMotionMediaPrimitives::checkDailyQuota($pdo, 'family_living_motion_jobs', 'fam_user_1', false, false);
        $this->assertFalse($famStd['allowed']);
        $this->assertSame(10, $famStd['used']);
        $this->assertSame(10, $famStd['limit']);

        $famAdm = LivingMotionMediaPrimitives::checkDailyQuota($pdo, 'family_living_motion_jobs', 'fam_user_1', true, false);
        $this->assertTrue($famAdm['allowed']);
        $this->assertNull($famAdm['limit']);

        $insParty = $pdo->prepare('INSERT INTO party_living_motion_jobs (job_id, caller_key, status, created_at) VALUES (?, ?, ?, ?)');
        for ($i = 0; $i < 10; $i++) {
            $insParty->execute(['plm_' . $i, 'rsvp:GUEST1', 'completed', $todayUtc]);
        }
        $partyGuest = LivingMotionMediaPrimitives::checkDailyQuota($pdo, 'party_living_motion_jobs', 'rsvp:GUEST1', false, false);
        $this->assertFalse($partyGuest['allowed']);
        $this->assertSame(10, $partyGuest['used']);
    }

    public function testVisemeAnalyzerCompositorAndPartyCleanup(): void
    {
        // Sine speech burst + silence
        $pcm = '';
        for ($i = 0; $i < 24000; $i++) {
            $s = ($i < 12000) ? (int)(12000 * sin(2.0 * M_PI * 300.0 * ($i / 24000))) : 0;
            $pcm .= pack('v', $s & 0xFFFF);
        }
        $wav = LivingMotionMediaPrimitives::pcmToWav($pcm, 24000, 1, 16);
        $analysis = PcmVisemeAnalyzer::analyzeWavBytes($wav, 30.0);
        $this->assertIsArray($analysis);
        $this->assertTrue($analysis['has_speech']);
        $this->assertSame(30, $analysis['frame_count']);

        $boxes = GroupFaceTileCompositor::sanitiseFaceBoxes([
            ['x' => 0.55, 'y' => 0.2, 'w' => 0.14, 'h' => 0.16],
            ['x' => 0.12, 'y' => 0.2, 'w' => 0.14, 'h' => 0.16],
        ]);
        $this->assertCount(2, $boxes);
        $this->assertLessThan($boxes[1]['x'], $boxes[0]['x']);

        // Party cleanup profile test
        $tmpDir = sys_get_temp_dir() . '/plm_shared_cleanup_' . bin2hex(random_bytes(4));
        @mkdir($tmpDir, 0755, true);
        try {
            $pdo = new PDO('sqlite::memory:');
            $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
            $pdo->exec('CREATE TABLE party_event_living_videos (event_id TEXT PRIMARY KEY, video_url TEXT, poster_url TEXT)');
            $pdo->exec('CREATE TABLE party_living_motion_jobs (job_id TEXT, status TEXT, video_url TEXT)');

            $now = 1_796_700_000;
            $old26h = $now - (26 * 3600);
            file_put_contents($tmpDir . '/plm_aaaa1111.mp4', 'pinned');
            touch($tmpDir . '/plm_aaaa1111.mp4', $old26h);
            file_put_contents($tmpDir . '/plm_bbbb2222.mp4', 'unpinned');
            touch($tmpDir . '/plm_bbbb2222.mp4', $old26h);
            file_put_contents($tmpDir . '/plm_bbbb2222_reel_bgm.wav', 'scratch');
            touch($tmpDir . '/plm_bbbb2222_reel_bgm.wav', $old26h);

            $pdo->prepare('INSERT INTO party_event_living_videos (event_id, video_url, poster_url) VALUES (?, ?, ?)')
                ->execute(['evt_1', '/public/uploads/party-living-videos/plm_aaaa1111.mp4', null]);

            $cleanup = new LivingMotionCleanupService(
                $pdo,
                $tmpDir,
                'party',
                '/public/uploads/party-living-videos/',
                'plm_'
            );
            $stats = $cleanup->prune(14, false, $now, 24);
            $this->assertSame(2, $stats['deleted']);
            $this->assertFileExists($tmpDir . '/plm_aaaa1111.mp4');
            $this->assertFileDoesNotExist($tmpDir . '/plm_bbbb2222.mp4');
            $this->assertFileDoesNotExist($tmpDir . '/plm_bbbb2222_reel_bgm.wav');
        } finally {
            foreach (glob($tmpDir . '/*') ?: [] as $f) {
                @unlink($f);
            }
            @rmdir($tmpDir);
        }
    }
}
