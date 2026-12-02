---
name: remotion-studio
description: Build, preview, and render Remotion video compositions and @remotion/player experiences across ModernMan apps using shared tokens, procedural Web Audio SFX, and on-screen captions.
---

# Remotion Video Studio

Use this skill whenever creating, editing, previewing, or rendering Remotion compositions (`remotion` / `@remotion/player`), such as the studio setup in `idecideapp/resources/assets/js/remotion/`.

## 1. Check Shared Media Primitives First

Before creating a new player or render pipeline, inspect existing media primitives:
- **App Remotion studio (`idecideapp`):** `resources/assets/js/remotion/Root.jsx`, `TheatrePlayer.jsx`, `PlaylistThumbnails.jsx`, and `shared/` (`tokens.js`, `CinematicPrimitives.jsx`, `captionEngine.js`, `proceduralAudio.js`, `voiceoverEngine.js`).
- **Shared libraries:** `shared-js-lib` (`SovereignNleEngine.js`, `SovereignNleWorkspace.js`, `SovereignVideoStudioClient.js`) and `shared-lib` (`src/Media/SovereignVideoJobHandler.php`, `src/Explainer/SovereignVideoRenderer.php`).

## 2. Composition & Design Standards

- **Canvas & Timing:** Use `VIDEO_WIDTH` (`1920`), `VIDEO_HEIGHT` (`1080`), `VIDEO_FPS` (`30`), and `SAFE_PADDING_X` / `SAFE_PADDING_Y` from `shared/tokens.js` (or explicit 9:16 portrait dimensions when building Shorts/Reels).
- **Deterministic Motion:** Drive all animations from `useCurrentFrame()` and `useVideoConfig()` with `spring()` (`SPRING_SNAPPY`, `SPRING_SMOOTH`, `SPRING_DRAMATIC`) and `interpolate(..., { extrapolateLeft: 'clamp', extrapolateRight: 'clamp' })`. Never use CSS transitions or `requestAnimationFrame` inside Remotion compositions.
- **Theme & Atlas Tokens:** Consume `getStyleAtlas()` from `shared/tokens.js` so compositions respect `ExplainerStyleAtlas` palettes and typography injected by `shared-lib`.
- **Audio & Captions:** Never use robotic browser `speechSynthesis` / `SpeechSynthesisUtterance` voiceovers. Pair on-screen captions (`captionEngine.js` / `showCaptions`) with deterministic Web Audio motion SFX (`proceduralAudio.js` / `synthesiseMotionSfx()`).
- **British English (`en-GB`):** All on-screen titles, captions, and player controls must use British spelling (`organise`, `optimise`, `customise`, `colour`, `behaviour`, `centre`).

## 3. Previewing & Rendering

- **Register every composition** in `Root.jsx` with explicit `id`, `component`, `durationInFrames`, `fps`, `width`, `height`, and `defaultProps`.
- **Browser preview:** Wire new compositions into `TheatrePlayer.jsx` (`@remotion/player`) and verify in the browser with `0` console errors.
- **Local CLI render (MP4 / still frame):**
  ```bash
  npx remotion render resources/assets/js/remotion/Root.jsx <CompositionId> out/<output>.mp4
  npx remotion still resources/assets/js/remotion/Root.jsx <CompositionId> out/<frame>.png --frame=30
  ```
