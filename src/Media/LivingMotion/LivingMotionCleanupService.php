<?php

declare(strict_types=1);

namespace Src\Media\LivingMotion;

use DirectoryIterator;
use PDO;
use RuntimeException;

/**
 * Shared Scheduled TTL & Redundancy Cleanup Service for Living Motion assets.
 *
 * Supports both FamilyPlatform ('family' profile, prefix lm_, /public/uploads/heirloom-videos/)
 * and PartyPlatform ('party' profile, prefix plm_, /public/uploads/party-living-videos/).
 */
class LivingMotionCleanupService
{
    public const DEFAULT_TTL_DAYS = 14;
    public const MIN_TTL_DAYS = 1;
    public const MAX_TTL_DAYS = 365;
    public const SCRATCH_TTL_SECONDS = 3600;
    public const R2_LOCAL_GRACE_SECONDS = 3600;

    private PDO $pdo;
    private string $storageDir;
    private string $profile;
    private string $storageWebPrefix;
    private string $filePrefix;

    public function __construct(
        PDO $pdo,
        ?string $storageDir = null,
        string $profile = 'family',
        string $storageWebPrefix = '/public/uploads/heirloom-videos/',
        string $filePrefix = 'lm_'
    ) {
        $this->pdo = $pdo;
        $cleanProfile = strtolower(trim($profile)) === 'party' ? 'party' : 'family';
        $this->profile = $cleanProfile;
        $defaultRel = $cleanProfile === 'party' ? '/public/uploads/party-living-videos' : '/public/uploads/heirloom-videos';
        $this->storageDir = $storageDir ?? (dirname(__DIR__, 3) . $defaultRel);
        $this->storageWebPrefix = '/' . trim($storageWebPrefix, '/') . '/';
        $cleanPrefix = preg_replace('/[^a-z0-9_]/i', '', $filePrefix) ?? 'lm_';
        $this->filePrefix = $cleanPrefix !== '' ? strtolower($cleanPrefix) : 'lm_';
    }

    /**
     * Prune eligible files inside Living Motion upload storage.
     *
     * @return array{
     *     status: string,
     *     dry_run: bool,
     *     ttl_days: int,
     *     ttl_hours: int,
     *     scanned: int,
     *     deleted: int,
     *     would_delete: int,
     *     protected: int,
     *     ignored: int,
     *     scratch_pruned: int,
     *     r2_local_pruned: int,
     *     expired_pruned: int,
     *     bytes_freed: int,
     *     errors: int
     * }
     */
    public function prune(int $ttlDays = self::DEFAULT_TTL_DAYS, bool $dryRun = false, ?int $nowTimestamp = null, ?int $ttlHours = null): array
    {
        $ttlDays = max(self::MIN_TTL_DAYS, min(self::MAX_TTL_DAYS, $ttlDays));
        $effectiveTtlHours = $ttlHours !== null
            ? max(1, min(self::MAX_TTL_DAYS * 24, $ttlHours))
            : ($ttlDays * 24);
        $ttlSeconds = $effectiveTtlHours * 3600;
        $now = $nowTimestamp ?? time();

        $stats = [
            'status'          => 'ok',
            'dry_run'         => $dryRun,
            'ttl_days'        => $ttlDays,
            'ttl_hours'       => $effectiveTtlHours,
            'scanned'         => 0,
            'deleted'         => 0,
            'would_delete'    => 0,
            'protected'       => 0,
            'ignored'         => 0,
            'scratch_pruned'  => 0,
            'r2_local_pruned' => 0,
            'expired_pruned'  => 0,
            'bytes_freed'     => 0,
            'errors'          => 0,
        ];

        $realDir = realpath($this->storageDir);
        if ($realDir === false || !is_dir($realDir)) {
            $stats['status'] = 'skipped_missing_dir';
            return $stats;
        }

        $protection = $this->collectProtectionState();
        $protectedFiles = $protection['files'];
        $protectedJobIds = $protection['job_ids'];
        $r2OffloadedJobIds = $protection['r2_job_ids'];
        $activeProcessingJobIds = $protection['active_job_ids'];

        $dirPrefix = $realDir . DIRECTORY_SEPARATOR;
        $quotedPrefix = preg_quote($this->filePrefix, '/');
        $filePattern = '/^(' . $quotedPrefix . '[a-f0-9]+)(?:_[a-z0-9_-]+)?\.(?:mp4|webm|jpg|jpeg|png|webp|wav|mp3|ogg|m4a|aac|ffconcat)$/i';
        $scratchPattern = '/^' . $quotedPrefix . '[a-f0-9]+(?:_seq_\d+\.jpg|_vis_[a-z0-9_-]+\.jpg|_visemes\.ffconcat|_bgm\.wav|_reel_bgm\.wav|_cap\.png|_reel_cap\.png|_voice_raw\.[a-z0-9]+|_voice_norm\.wav|_reel_voice_norm\.wav|_orig\.jpg)$/i';
        $primaryPattern = '/^(' . $quotedPrefix . '[a-f0-9]+)\.(?:mp4|webm)$/i';

        $iterator = new DirectoryIterator($realDir);
        foreach ($iterator as $entry) {
            if ($entry->isDot()) {
                continue;
            }
            $stats['scanned']++;

            if ($entry->isLink() || !$entry->isFile()) {
                $stats['ignored']++;
                continue;
            }

            $filename = $entry->getFilename();
            $realPath = realpath($entry->getPathname());
            if ($realPath === false || !str_starts_with($realPath, $dirPrefix)) {
                $stats['ignored']++;
                continue;
            }

            if (preg_match($filePattern, $filename, $m) !== 1) {
                $stats['ignored']++;
                continue;
            }

            $jobId = strtolower($m[1]);
            $lowerFile = strtolower($filename);

            if (isset($activeProcessingJobIds[$jobId])) {
                $stats['protected']++;
                continue;
            }

            $isScratch = preg_match($scratchPattern, $filename) === 1;
            $isPrimaryVideo = preg_match($primaryPattern, $filename) === 1;

            if (!$isScratch && (isset($protectedFiles[$lowerFile]) || isset($protectedJobIds[$jobId]))) {
                $stats['protected']++;
                continue;
            }

            $mtime = $entry->getMTime();
            $size = (int)$entry->getSize();
            $ageSeconds = max(0, $now - $mtime);

            $category = null;
            if ($isScratch && $ageSeconds >= self::SCRATCH_TTL_SECONDS) {
                $category = 'scratch_pruned';
            } elseif ($isPrimaryVideo && isset($r2OffloadedJobIds[$jobId]) && $ageSeconds >= self::R2_LOCAL_GRACE_SECONDS) {
                $category = 'r2_local_pruned';
            } elseif ($ageSeconds >= $ttlSeconds) {
                $category = 'expired_pruned';
            }

            if ($category === null) {
                $stats['protected']++;
                continue;
            }

            if ($dryRun) {
                $stats['would_delete']++;
                $stats['bytes_freed'] += max(0, $size);
                $stats[$category]++;
                continue;
            }

            if (@unlink($realPath)) {
                $stats['deleted']++;
                $stats['bytes_freed'] += max(0, $size);
                $stats[$category]++;
            } else {
                $stats['errors']++;
            }
        }

        return $stats;
    }

    /**
     * @return array{
     *     files: array<string, bool>,
     *     job_ids: array<string, bool>,
     *     r2_job_ids: array<string, bool>,
     *     active_job_ids: array<string, bool>
     * }
     */
    private function collectProtectionState(): array
    {
        $protectedFiles = [];
        $protectedJobIds = [];
        $r2OffloadedJobIds = [];
        $activeProcessingJobIds = [];

        if ($this->profile === 'party') {
            $this->collectPartyReferences($protectedFiles, $protectedJobIds, $r2OffloadedJobIds, $activeProcessingJobIds);
        } else {
            $this->collectFamilyReferences($protectedFiles, $protectedJobIds, $r2OffloadedJobIds, $activeProcessingJobIds);
        }

        return [
            'files'          => $protectedFiles,
            'job_ids'        => $protectedJobIds,
            'r2_job_ids'     => $r2OffloadedJobIds,
            'active_job_ids' => $activeProcessingJobIds,
        ];
    }

    /**
     * @param array<string, bool> $protectedFiles
     * @param array<string, bool> $protectedJobIds
     * @param array<string, bool> $r2OffloadedJobIds
     * @param array<string, bool> $activeProcessingJobIds
     */
    private function collectFamilyReferences(
        array &$protectedFiles,
        array &$protectedJobIds,
        array &$r2OffloadedJobIds,
        array &$activeProcessingJobIds
    ): void {
        if ($this->tableExists('family_living_heirlooms')) {
            $stmt = $this->pdo->prepare('SELECT image_url, video_url FROM family_living_heirlooms');
            if (!$stmt->execute()) {
                throw new RuntimeException('Unable to read family_living_heirlooms references.');
            }
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                if (!is_array($row)) {
                    continue;
                }
                foreach (['image_url', 'video_url'] as $col) {
                    $val = trim((string)($row[$col] ?? ''));
                    if ($val !== '') {
                        $this->recordProtectedReference($val, $protectedFiles, $protectedJobIds);
                    }
                }
            }
        }

        if ($this->tableExists('member_living_avatars')) {
            $stmt = $this->pdo->prepare('SELECT video_url, poster_url FROM member_living_avatars');
            if (!$stmt->execute()) {
                throw new RuntimeException('Unable to read member_living_avatars references.');
            }
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                if (!is_array($row)) {
                    continue;
                }
                foreach (['video_url', 'poster_url'] as $col) {
                    $val = trim((string)($row[$col] ?? ''));
                    if ($val !== '') {
                        $this->recordProtectedReference($val, $protectedFiles, $protectedJobIds);
                    }
                }
            }
        }

        if ($this->tableExists('post')) {
            $likeArg = '%' . $this->storageWebPrefix . '%';
            if ($this->columnExists('post', 'post_img0')) {
                $stmt = $this->pdo->prepare(
                    'SELECT postMessage, post_img0 FROM post WHERE date_deleted IS NULL AND (postMessage LIKE ? OR post_img0 LIKE ?)'
                );
                if (!$stmt->execute([$likeArg, $likeArg])) {
                    throw new RuntimeException('Unable to read active post references.');
                }
            } else {
                $stmt = $this->pdo->prepare('SELECT postMessage FROM post WHERE date_deleted IS NULL AND postMessage LIKE ?');
                if (!$stmt->execute([$likeArg])) {
                    throw new RuntimeException('Unable to read active post references.');
                }
            }
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                if (!is_array($row)) {
                    continue;
                }
                $msg = (string)($row['postMessage'] ?? '');
                if ($msg !== '') {
                    $this->recordProtectedReference($msg, $protectedFiles, $protectedJobIds);
                }
                $postImg = trim((string)($row['post_img0'] ?? ''));
                if ($postImg !== '') {
                    $this->recordProtectedReference($postImg, $protectedFiles, $protectedJobIds);
                }
            }
        }

        if ($this->tableExists('family_living_motion_jobs')) {
            $this->collectJobTableReferences('family_living_motion_jobs', $protectedFiles, $protectedJobIds, $r2OffloadedJobIds, $activeProcessingJobIds);
        }
    }

    /**
     * @param array<string, bool> $protectedFiles
     * @param array<string, bool> $protectedJobIds
     * @param array<string, bool> $r2OffloadedJobIds
     * @param array<string, bool> $activeProcessingJobIds
     */
    private function collectPartyReferences(
        array &$protectedFiles,
        array &$protectedJobIds,
        array &$r2OffloadedJobIds,
        array &$activeProcessingJobIds
    ): void {
        if ($this->tableExists('party_event_living_videos')) {
            $stmt = $this->pdo->prepare('SELECT video_url, poster_url FROM party_event_living_videos');
            if (!$stmt->execute()) {
                throw new RuntimeException('Unable to read party_event_living_videos references.');
            }
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                if (!is_array($row)) {
                    continue;
                }
                foreach (['video_url', 'poster_url'] as $col) {
                    $val = trim((string)($row[$col] ?? ''));
                    if ($val !== '') {
                        $this->recordProtectedReference($val, $protectedFiles, $protectedJobIds);
                    }
                }
            }
        }

        if ($this->tableExists('party_living_motion_jobs')) {
            $this->collectJobTableReferences('party_living_motion_jobs', $protectedFiles, $protectedJobIds, $r2OffloadedJobIds, $activeProcessingJobIds);
        }
    }

    /**
     * @param array<string, bool> $protectedFiles
     * @param array<string, bool> $protectedJobIds
     * @param array<string, bool> $r2OffloadedJobIds
     * @param array<string, bool> $activeProcessingJobIds
     */
    private function collectJobTableReferences(
        string $tableKey,
        array &$protectedFiles,
        array &$protectedJobIds,
        array &$r2OffloadedJobIds,
        array &$activeProcessingJobIds
    ): void {
        $r2Sql = match ($tableKey) {
            'family_living_motion_jobs' => 'SELECT job_id, video_url FROM family_living_motion_jobs WHERE status = ? AND video_url LIKE ?',
            'party_living_motion_jobs'  => 'SELECT job_id, video_url FROM party_living_motion_jobs WHERE status = ? AND video_url LIKE ?',
            default                     => '',
        };
        if ($r2Sql === '') {
            return;
        }
        $stmt = $this->pdo->prepare($r2Sql);
        if (!$stmt->execute(['completed', 'https://%'])) {
            throw new RuntimeException('Unable to read R2 job status.');
        }
        $jobIdPattern = '/^' . preg_quote($this->filePrefix, '/') . '[a-f0-9]+$/';
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            if (!is_array($row)) {
                continue;
            }
            $jobId = strtolower(trim((string)($row['job_id'] ?? '')));
            $videoUrl = trim((string)($row['video_url'] ?? ''));
            if ($jobId !== '' && preg_match($jobIdPattern, $jobId) === 1 && str_starts_with($videoUrl, 'https://')) {
                $r2OffloadedJobIds[$jobId] = true;
            }
        }

        $hasExtendedJobCols = $this->columnExists($tableKey, 'poster_url')
            && $this->columnExists($tableKey, 'audio_url')
            && $this->columnExists($tableKey, 'keyframes_json');

        $activeSql = match ($tableKey) {
            'family_living_motion_jobs' => $hasExtendedJobCols
                ? 'SELECT job_id, video_url, poster_url, audio_url, keyframes_json FROM family_living_motion_jobs WHERE status = ?'
                : 'SELECT job_id, video_url FROM family_living_motion_jobs WHERE status = ?',
            'party_living_motion_jobs'  => $hasExtendedJobCols
                ? 'SELECT job_id, video_url, poster_url, audio_url, keyframes_json FROM party_living_motion_jobs WHERE status = ?'
                : 'SELECT job_id, video_url FROM party_living_motion_jobs WHERE status = ?',
            default                     => '',
        };
        if ($activeSql === '') {
            return;
        }

        $activeStmt = $this->pdo->prepare($activeSql);
        if (!$activeStmt->execute(['processing'])) {
            throw new RuntimeException('Unable to read active processing jobs.');
        }
        foreach ($activeStmt->fetchAll(PDO::FETCH_ASSOC) as $aRow) {
            if (!is_array($aRow)) {
                continue;
            }
            $aJobId = strtolower(trim((string)($aRow['job_id'] ?? '')));
            if ($aJobId !== '' && preg_match($jobIdPattern, $aJobId) === 1) {
                $activeProcessingJobIds[$aJobId] = true;
            }
            foreach (['video_url', 'poster_url', 'audio_url'] as $uCol) {
                $uVal = trim((string)($aRow[$uCol] ?? ''));
                if ($uVal !== '') {
                    $this->recordProtectedReference($uVal, $protectedFiles, $protectedJobIds);
                }
            }
            $rawKf = $aRow['keyframes_json'] ?? null;
            if (is_string($rawKf) && trim($rawKf) !== '') {
                $decodedKf = json_decode($rawKf, true);
                if (is_array($decodedKf)) {
                    foreach ($decodedKf as $kfRef) {
                        if (is_string($kfRef) && trim($kfRef) !== '') {
                            $this->recordProtectedReference($kfRef, $protectedFiles, $protectedJobIds);
                        }
                    }
                }
            }
        }
    }

    /**
     * @param array<string, bool> $protectedFiles
     * @param array<string, bool> $protectedJobIds
     */
    private function recordProtectedReference(string $text, array &$protectedFiles, array &$protectedJobIds): void
    {
        $quotedWeb = preg_quote($this->storageWebPrefix, '#');
        $quotedPrefix = preg_quote($this->filePrefix, '#');
        $pattern = '#' . $quotedWeb . '((' . $quotedPrefix . '[a-f0-9]+)(?:_[a-z0-9_-]+)?\.(?:mp4|webm|jpg|jpeg|png|webp|wav|mp3|ogg|m4a|aac|ffconcat))#i';
        if (preg_match_all($pattern, $text, $matches, PREG_SET_ORDER) < 1) {
            return;
        }
        foreach ($matches as $match) {
            $protectedFiles[strtolower($match[1])] = true;
            $protectedJobIds[strtolower($match[2])] = true;
        }
    }

    private function columnExists(string $tableName, string $columnName): bool
    {
        $driver = strtolower((string)$this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME));
        if ($driver === 'sqlite') {
            $pragmaSql = match ($tableName) {
                'post'                      => 'PRAGMA table_info(post)',
                'family_living_motion_jobs' => 'PRAGMA table_info(family_living_motion_jobs)',
                'member_living_avatars'     => 'PRAGMA table_info(member_living_avatars)',
                'family_living_heirlooms'   => 'PRAGMA table_info(family_living_heirlooms)',
                'party_living_motion_jobs'  => 'PRAGMA table_info(party_living_motion_jobs)',
                'party_event_living_videos' => 'PRAGMA table_info(party_event_living_videos)',
                default                     => '',
            };
            if ($pragmaSql === '') {
                return false;
            }
            $stmt = $this->pdo->query($pragmaSql);
            if ($stmt === false) {
                return false;
            }
            $cols = $stmt->fetchAll(PDO::FETCH_ASSOC);
            $needle = strtolower($columnName);
            foreach ($cols as $col) {
                if (is_array($col) && strtolower((string)($col['name'] ?? '')) === $needle) {
                    return true;
                }
            }
            return false;
        }

        $stmt = $this->pdo->prepare(
            'SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ? LIMIT 1'
        );
        $stmt->execute([$tableName, $columnName]);
        return $stmt->fetchColumn() !== false;
    }

    private function tableExists(string $tableName): bool
    {
        $driver = strtolower((string)$this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME));
        if ($driver === 'sqlite') {
            $stmt = $this->pdo->prepare('SELECT 1 FROM sqlite_master WHERE type = ? AND name = ? LIMIT 1');
            $stmt->execute(['table', $tableName]);
            return $stmt->fetchColumn() !== false;
        }

        $stmt = $this->pdo->prepare(
            'SELECT 1 FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? LIMIT 1'
        );
        $stmt->execute([$tableName]);
        return $stmt->fetchColumn() !== false;
    }
}
