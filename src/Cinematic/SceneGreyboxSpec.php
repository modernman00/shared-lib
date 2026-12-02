<?php

declare(strict_types=1);

namespace Src\Cinematic;

use Src\Exceptions\ValidationException;

/**
 * SceneGreyboxSpec
 *
 * Level 2 (3D browser environments) and Level 3 (reusable 3D assets & grey-boxing)
 * declarative blueprint. Captures validated camera rig keyframes, 3-point lighting,
 * and primitive greybox volumes that can drive both browser WebGL/Canvas stages and
 * external Python/Blender MCP asset pipelines via pure JSON (zero code eval / zero shell).
 */
final class SceneGreyboxSpec
{
    public const ALLOWED_PRIMITIVES = ['box', 'cylinder', 'sphere', 'plane', 'rig_character'];
    public const ALLOWED_CAMERA_PRESETS = ['establishing', 'hero_closeup', 'overhead_tactical', 'cinematic_dolly', 'orbit'];
    public const MAX_OBJECTS = 48;
    public const MAX_KEYFRAMES = 24;

    /**
     * @param array<int, array{name: string, preset: string, position: array{0: float, 1: float, 2: float}, target: array{0: float, 1: float, 2: float}, fov: float}> $cameraKeyframes
     * @param array{mood: string, keyIntensity: float, fillIntensity: float, rimIntensity: float, keyHex: string, rimHex: string} $lightingRig
     * @param array<int, array{id: string, primitive: string, label: string, position: array{0: float, 1: float, 2: float}, scale: array{0: float, 1: float, 2: float}}> $objects
     */
    private function __construct(
        private readonly string $sceneId,
        private readonly string $title,
        private readonly bool $greyboxDefault,
        private readonly array $cameraKeyframes,
        private readonly array $lightingRig,
        private readonly array $objects,
    ) {
    }

    /**
     * @param array<string, mixed> $payload
     * @throws ValidationException
     */
    public static function fromArray(array $payload): self
    {
        $sceneId = (string) ($payload['sceneId'] ?? 'scene_default');
        if (preg_match('/^[A-Za-z0-9_-]{1,64}$/', $sceneId) !== 1) {
            throw new ValidationException('Invalid scene identifier.');
        }

        $title = trim((string) preg_replace('/[\x00-\x1F\x7F]/', '', (string) ($payload['title'] ?? '3D Stage')));
        if ($title === '' || strlen($title) > 120) {
            throw new ValidationException('Scene title must be between 1 and 120 characters.');
        }

        $rawCams = $payload['cameraKeyframes'] ?? [
            ['name' => 'establishing', 'preset' => 'establishing', 'position' => [0.0, 4.0, 12.0], 'target' => [0.0, 1.5, 0.0], 'fov' => 45.0],
        ];
        if (!is_array($rawCams) || $rawCams === [] || count($rawCams) > self::MAX_KEYFRAMES) {
            throw new ValidationException('Camera keyframes must contain between 1 and ' . self::MAX_KEYFRAMES . ' entries.');
        }

        $cameraKeyframes = [];
        foreach ($rawCams as $cam) {
            if (!is_array($cam)) {
                throw new ValidationException('Invalid camera keyframe.');
            }
            $name = (string) ($cam['name'] ?? 'establishing');
            if (preg_match('/^[A-Za-z0-9_-]{1,48}$/', $name) !== 1) {
                throw new ValidationException('Invalid camera keyframe name.');
            }
            $preset = (string) ($cam['preset'] ?? 'establishing');
            if (!in_array($preset, self::ALLOWED_CAMERA_PRESETS, true)) {
                throw new ValidationException('Unsupported 3D camera preset.');
            }
            $fovRaw = $cam['fov'] ?? 45.0;
            if (!is_numeric($fovRaw)) {
                throw new ValidationException('Camera FOV must be numeric.');
            }
            $fov = (float) $fovRaw;
            if (!is_finite($fov) || $fov < 20.0 || $fov > 110.0) {
                throw new ValidationException('Camera FOV must be between 20 and 110 degrees.');
            }
            $cameraKeyframes[] = [
                'name'     => $name,
                'preset'   => $preset,
                'position' => self::parseVec3($cam['position'] ?? [0.0, 3.0, 10.0], 'camera.position'),
                'target'   => self::parseVec3($cam['target'] ?? [0.0, 1.0, 0.0], 'camera.target'),
                'fov'      => round($fov, 2),
            ];
        }

        $rawLight = is_array($payload['lightingRig'] ?? null) ? $payload['lightingRig'] : [];
        $mood = (string) ($rawLight['mood'] ?? 'studio');
        if (!in_array($mood, ReferenceBrief::ALLOWED_LIGHTING, true)) {
            throw new ValidationException('Unsupported lighting mood.');
        }
        $keyHex = strtolower(trim((string) ($rawLight['keyHex'] ?? '#38f8ee')));
        $rimHex = strtolower(trim((string) ($rawLight['rimHex'] ?? '#ffbf69')));
        if (preg_match('/^#[0-9a-f]{6}$/', $keyHex) !== 1 || preg_match('/^#[0-9a-f]{6}$/', $rimHex) !== 1) {
            throw new ValidationException('Invalid lighting hex colour.');
        }
        $keyIntensity = (float) ($rawLight['keyIntensity'] ?? 1.2);
        $fillIntensity = (float) ($rawLight['fillIntensity'] ?? 0.5);
        $rimIntensity = (float) ($rawLight['rimIntensity'] ?? 0.8);
        if (!is_finite($keyIntensity) || !is_finite($fillIntensity) || !is_finite($rimIntensity)) {
            throw new ValidationException('Lighting intensities must be finite numbers.');
        }
        $lightingRig = [
            'mood'          => $mood,
            'keyIntensity'  => max(0.0, min(3.0, round($keyIntensity, 2))),
            'fillIntensity' => max(0.0, min(3.0, round($fillIntensity, 2))),
            'rimIntensity'  => max(0.0, min(3.0, round($rimIntensity, 2))),
            'keyHex'        => $keyHex,
            'rimHex'        => $rimHex,
        ];

        $rawObjects = $payload['objects'] ?? [];
        if (!is_array($rawObjects) || count($rawObjects) > self::MAX_OBJECTS) {
            throw new ValidationException('Greybox scene objects must be a list of at most ' . self::MAX_OBJECTS . ' entries.');
        }

        $objects = [];
        $seen = [];
        foreach ($rawObjects as $obj) {
            if (!is_array($obj)) {
                throw new ValidationException('Invalid greybox object entry.');
            }
            $id = (string) ($obj['id'] ?? '');
            if (preg_match('/^[A-Za-z0-9_-]{1,64}$/', $id) !== 1 || isset($seen[$id])) {
                throw new ValidationException('Invalid or duplicate greybox object id.');
            }
            $seen[$id] = true;

            $primitive = (string) ($obj['primitive'] ?? 'box');
            if (!in_array($primitive, self::ALLOWED_PRIMITIVES, true)) {
                throw new ValidationException('Unsupported greybox primitive: ' . $primitive);
            }
            $label = trim((string) preg_replace('/[\x00-\x1F\x7F]/', '', (string) ($obj['label'] ?? $id)));
            $objects[] = [
                'id'        => $id,
                'primitive' => $primitive,
                'label'     => mb_substr($label, 0, 80, 'UTF-8'),
                'position'  => self::parseVec3($obj['position'] ?? [0.0, 0.0, 0.0], 'object.position'),
                'scale'     => self::parseVec3($obj['scale'] ?? [1.0, 1.0, 1.0], 'object.scale', 0.05),
            ];
        }

        return new self(
            $sceneId,
            $title,
            (bool) ($payload['greyboxDefault'] ?? false),
            $cameraKeyframes,
            $lightingRig,
            $objects
        );
    }

    /**
     * @return array{0: float, 1: float, 2: float}
     * @throws ValidationException
     */
    private static function parseVec3(mixed $raw, string $field, ?float $minPositive = null): array
    {
        if (!is_array($raw) || count($raw) !== 3) {
            throw new ValidationException($field . ' must be a 3-element coordinate vector.');
        }
        $vals = array_values($raw);
        $out = [];
        foreach ($vals as $v) {
            if (!is_numeric($v)) {
                throw new ValidationException($field . ' coordinates must be numeric.');
            }
            $f = round((float) $v, 3);
            if (!is_finite($f) || $f < -500.0 || $f > 500.0) {
                throw new ValidationException($field . ' coordinate out of bounds.');
            }
            if ($minPositive !== null && $f < $minPositive) {
                throw new ValidationException($field . ' scale must be positive.');
            }
            $out[] = $f;
        }

        return [$out[0], $out[1], $out[2]];
    }

    /**
     * Deterministic, data-only JSON manifest consumable by Python/Blender MCP or WebGL clients.
     *
     * @return array{
     *     schemaVersion: string,
     *     sceneId: string,
     *     title: string,
     *     greyboxDefault: bool,
     *     cameraKeyframes: array<int, array{name: string, preset: string, position: array{0: float, 1: float, 2: float}, target: array{0: float, 1: float, 2: float}, fov: float}>,
     *     lightingRig: array{mood: string, keyIntensity: float, fillIntensity: float, rimIntensity: float, keyHex: string, rimHex: string},
     *     objects: array<int, array{id: string, primitive: string, label: string, position: array{0: float, 1: float, 2: float}, scale: array{0: float, 1: float, 2: float}}>
     * }
     */
    public function toBlenderManifest(): array
    {
        return [
            'schemaVersion'   => '1.0',
            'sceneId'         => $this->sceneId,
            'title'           => $this->title,
            'greyboxDefault'  => $this->greyboxDefault,
            'cameraKeyframes' => $this->cameraKeyframes,
            'lightingRig'     => $this->lightingRig,
            'objects'         => $this->objects,
        ];
    }
}
