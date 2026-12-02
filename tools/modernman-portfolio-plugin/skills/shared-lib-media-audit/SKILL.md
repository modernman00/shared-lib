---
name: shared-lib-media-audit
description: Mandatory shared-library audit before designing or modifying any video, image, poster, canvas, audio, or 3D media feature across the 8 ModernMan apps.
---

# Shared-Library Media & Graphics Audit

Before proposing or writing **any** video, image, photo, poster, canvas, audio, or 3D visual feature, inspect and reuse the existing primitives in `shared-js-lib` and `shared-lib` instead of duplicating logic inside app-local Blade views or controllers.

## 1. Existing `shared-js-lib` Primitives to Inspect First

- `SovereignNleEngine.js`
- `SovereignNleWorkspace.js`
- `SovereignVideoStudioClient.js`
- `AtgUniversalPosterEngine.js`
- `CardCanvasGenerator.js`
- `HyperReality3DEngine.js`
- `LivingHeirloomAnimator.js`
- `WebRtcPhotoboothMesh.js`
- `VisualSupremacyRuntime.js`
- `data/studio_how_to_use.json`

## 2. Existing `shared-lib` Primitives to Inspect First

- `src/Media/SovereignVideoJobHandler.php`
- `src/Media/SovereignMediaEngine.php`
- `src/Media/UniversalPosterStudioController.php`
- `src/Media/UniversalPosterSynthesisService.php`
- `src/Media/ShortsAndDubbingEngine.php`
- `src/Media/R2StorageService.php`
- `src/Explainer/SovereignVideoRenderer.php`

## 3. Non-Negotiable Media Rules

1. **Extend, Don't Fork:** Add new capabilities in `shared-lib` / `shared-js-lib` and propagate cleanly across all consuming applications.
2. **No Robotic Browser TTS:** Never use `speechSynthesis` or `SpeechSynthesisUtterance` for voiceovers. Use crisp on-screen captions paired with deterministic Web Audio motion SFX (`synthesiseMotionSfx()`).
3. **Interactive Playbook Parity:** Update `studio_how_to_use.json` and `/playbook` or `/how-to-use` in British English (`en-GB`) whenever studio capabilities change.
