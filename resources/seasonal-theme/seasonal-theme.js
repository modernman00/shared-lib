/**
 * ModernMan Centralised Multi-Festival Dynamic Seasonal Theme Controller (v3.1)
 * Mirrors @modernman00/shared-js-lib/SeasonalThemeController.js as a zero-bundler
 * browser script, exposing window.initSeasonalTheme(config, options).
 */
(function (global) {
  'use strict';

  function clamp(value, min, max, fallback) {
    var num = Number(value);
    if (!isFinite(num)) return fallback;
    return Math.min(max, Math.max(min, num));
  }

  function detectDarkSurface(root, doc, cfg) {
    var d = doc || document;
    var r = root || d.documentElement;
    var body = d.body;

    if (body && (body.classList.contains('public-layout') || body.getAttribute('data-surface') === 'light')) {
      return false;
    }

    return Boolean(
      (r && (r.classList.contains('dark') || r.classList.contains('dark-mode') || r.getAttribute('data-theme') === 'dark')) ||
      (body && (body.classList.contains('dark-mode') || body.classList.contains('ui-dark') || body.getAttribute('data-surface') === 'dark')) ||
      (cfg && cfg.default_dark_surface === true)
    );
  }

  function drawSnowflake(ctx, x, y, r, rot, color, alpha) {
    ctx.save();
    ctx.translate(x, y);
    ctx.rotate(rot);
    ctx.strokeStyle = color;
    ctx.globalAlpha = alpha;
    ctx.lineWidth = Math.max(1.15, r * 0.16);
    ctx.lineCap = 'round';
    for (var i = 0; i < 6; i++) {
      ctx.rotate(Math.PI / 3);
      ctx.beginPath();
      ctx.moveTo(0, 0);
      ctx.lineTo(0, -r);
      ctx.moveTo(0, -r * 0.55);
      ctx.lineTo(-r * 0.28, -r * 0.78);
      ctx.moveTo(0, -r * 0.55);
      ctx.lineTo(r * 0.28, -r * 0.78);
      ctx.stroke();
    }
    ctx.restore();
  }

  function drawStar4(ctx, x, y, r, rot, fill, alpha) {
    ctx.save();
    ctx.translate(x, y);
    ctx.rotate(rot);
    ctx.fillStyle = fill;
    ctx.globalAlpha = alpha;
    ctx.beginPath();
    for (var i = 0; i < 4; i++) {
      var a = (i * Math.PI) / 2;
      ctx.lineTo(Math.cos(a) * r, Math.sin(a) * r);
      ctx.lineTo(Math.cos(a + Math.PI / 4) * (r * 0.32), Math.sin(a + Math.PI / 4) * (r * 0.32));
    }
    ctx.closePath();
    ctx.fill();
    ctx.restore();
  }

  function drawHeart(ctx, x, y, r, rot, fill, alpha) {
    ctx.save();
    ctx.translate(x, y);
    ctx.rotate(rot * 0.25);
    ctx.fillStyle = fill;
    ctx.globalAlpha = alpha;
    ctx.beginPath();
    ctx.moveTo(0, r * 0.35);
    ctx.bezierCurveTo(-r, -r * 0.45, -r * 0.55, -r * 1.15, 0, -r * 0.45);
    ctx.bezierCurveTo(r * 0.55, -r * 1.15, r, -r * 0.45, 0, r * 0.35);
    ctx.closePath();
    ctx.fill();
    ctx.restore();
  }

  function drawPetal(ctx, x, y, r, rot, fill, alpha) {
    ctx.save();
    ctx.translate(x, y);
    ctx.rotate(rot);
    ctx.fillStyle = fill;
    ctx.globalAlpha = alpha;
    ctx.beginPath();
    ctx.ellipse(0, 0, r * 0.48, r, 0, 0, Math.PI * 2);
    ctx.fill();
    ctx.restore();
  }

  function drawLantern(ctx, x, y, r, fill, alpha) {
    ctx.save();
    ctx.translate(x, y);
    ctx.fillStyle = fill;
    ctx.globalAlpha = alpha;
    ctx.beginPath();
    ctx.ellipse(0, 0, r * 0.62, r * 0.85, 0, 0, Math.PI * 2);
    ctx.fill();
    ctx.fillStyle = '#fde047';
    ctx.fillRect(-r * 0.3, -r * 0.92, r * 0.6, r * 0.16);
    ctx.fillRect(-r * 0.3, r * 0.76, r * 0.6, r * 0.16);
    ctx.restore();
  }

  function drawCrescent(ctx, x, y, r, rot, fill, alpha) {
    ctx.save();
    ctx.translate(x, y);
    ctx.rotate(rot * 0.2);
    ctx.fillStyle = fill;
    ctx.globalAlpha = alpha;
    ctx.beginPath();
    ctx.arc(0, 0, r, 0.35, Math.PI * 2 - 0.35, false);
    ctx.arc(r * 0.35, -r * 0.1, r * 0.78, Math.PI * 2 - 0.55, 0.55, true);
    ctx.closePath();
    ctx.fill();
    ctx.restore();
  }

  function drawCircle(ctx, x, y, r, fill, alpha) {
    ctx.save();
    ctx.fillStyle = fill;
    ctx.globalAlpha = alpha;
    ctx.beginPath();
    ctx.arc(x, y, r, 0, Math.PI * 2);
    ctx.fill();
    ctx.restore();
  }

  function buildParticles(width, height, mode, densityScale, opacityScale) {
    var isMobile = width < 768;
    var baseCount = isMobile ? 20 : 38;
    var count = Math.max(6, Math.round(baseCount * densityScale));
    var list = [];
    var upward = (mode === 'sparkle' || mode === 'lantern' || mode === 'hearts' || mode === 'diya');

    for (var i = 0; i < count; i++) {
      var roll = Math.random();
      var kind = 'star4';
      var size = 4 + Math.random() * 5;

      if (mode === 'snow') {
        kind = roll < 0.6 ? 'snowflake' : (roll < 0.82 ? 'star4' : 'ornament');
        size = kind === 'snowflake' ? (5 + Math.random() * 6) : (kind === 'star4' ? (4 + Math.random() * 4.5) : (2.6 + Math.random() * 2.4));
      } else if (mode === 'sparkle') {
        kind = roll < 0.55 ? 'star4' : (roll < 0.85 ? 'confetti' : 'bubble');
        size = kind === 'star4' ? (4.5 + Math.random() * 5.5) : (2.5 + Math.random() * 3.5);
      } else if (mode === 'lantern') {
        kind = roll < 0.45 ? 'lantern' : 'star4';
        size = kind === 'lantern' ? (5.5 + Math.random() * 4.5) : (3.5 + Math.random() * 4);
      } else if (mode === 'hearts') {
        kind = roll < 0.7 ? 'heart' : 'star4';
        size = kind === 'heart' ? (4.5 + Math.random() * 4.5) : (3.5 + Math.random() * 3.5);
      } else if (mode === 'petals') {
        kind = 'petal';
        size = 4.5 + Math.random() * 4.5;
      } else if (mode === 'crescent') {
        kind = roll < 0.42 ? 'crescent' : 'star4';
        size = kind === 'crescent' ? (6 + Math.random() * 4.5) : (4 + Math.random() * 4);
      } else if (mode === 'diya') {
        kind = roll < 0.6 ? 'star4' : 'ornament';
        size = kind === 'star4' ? (4.5 + Math.random() * 5.5) : (2.5 + Math.random() * 3);
      }

      list.push({
        kind: kind,
        x: Math.random() * width,
        y: Math.random() * height,
        size: size,
        vy: upward ? -(0.38 + Math.random() * 0.65) : (0.5 + Math.random() * 0.8),
        vx: (Math.random() - 0.5) * 0.4,
        rot: Math.random() * Math.PI * 2,
        vRot: (Math.random() - 0.5) * 0.02,
        alpha: (0.52 + Math.random() * 0.38) * opacityScale,
        phase: Math.random() * Math.PI * 2,
        tone: i % 3
      });
    }
    return list;
  }

  function renderParticle(ctx, mode, p, dark) {
    var twinkle = 0.65 + 0.35 * Math.sin(p.phase * 1.5);

    if (mode === 'snow') {
      if (p.kind === 'snowflake') {
        var flakeCol = dark ? (p.tone === 0 ? '#e0f2fe' : '#ffffff') : (p.tone === 0 ? '#3b82f6' : (p.tone === 1 ? '#475569' : '#0284c7'));
        drawSnowflake(ctx, p.x, p.y, p.size, p.rot, flakeCol, dark ? p.alpha : p.alpha * 0.58);
      } else if (p.kind === 'star4') {
        drawStar4(ctx, p.x, p.y, p.size, p.rot, dark ? '#fbbf24' : '#b45309', p.alpha * twinkle * (dark ? 0.9 : 0.68));
      } else {
        var ornCol = dark ? (p.tone === 0 ? '#fb7185' : (p.tone === 1 ? '#4ade80' : '#fbbf24')) : (p.tone === 0 ? '#b91c1c' : (p.tone === 1 ? '#15803d' : '#d97706'));
        drawCircle(ctx, p.x, p.y, p.size, ornCol, dark ? p.alpha * 0.78 : p.alpha * 0.55);
      }
    } else if (mode === 'sparkle') {
      var nyCol = dark ? (p.tone === 0 ? '#fbbf24' : (p.tone === 1 ? '#fde68a' : '#a5b4fc')) : (p.tone === 0 ? '#b45309' : (p.tone === 1 ? '#d97706' : '#4338ca'));
      if (p.kind === 'star4') drawStar4(ctx, p.x, p.y, p.size, p.rot, nyCol, p.alpha * twinkle);
      else if (p.kind === 'confetti') {
        ctx.save(); ctx.translate(p.x, p.y); ctx.rotate(p.rot * 1.5); ctx.fillStyle = nyCol; ctx.globalAlpha = p.alpha * 0.8;
        ctx.fillRect(-p.size * 0.7, -p.size * 0.35, p.size * 1.4, p.size * 0.7); ctx.restore();
      } else {
        ctx.save(); ctx.strokeStyle = nyCol; ctx.globalAlpha = p.alpha * twinkle; ctx.lineWidth = 1.25;
        ctx.beginPath(); ctx.arc(p.x, p.y, p.size, 0, Math.PI * 2); ctx.stroke(); ctx.restore();
      }
    } else if (mode === 'lantern') {
      if (p.kind === 'lantern') drawLantern(ctx, p.x, p.y, p.size, p.tone === 0 ? '#dc2626' : '#b91c1c', p.alpha * 0.72);
      else drawStar4(ctx, p.x, p.y, p.size, p.rot, dark ? '#fbbf24' : '#b45309', p.alpha * twinkle * 0.8);
    } else if (mode === 'hearts') {
      var hCol = p.tone === 0 ? '#e11d48' : (p.tone === 1 ? '#be123c' : '#db2777');
      if (p.kind === 'heart') drawHeart(ctx, p.x, p.y, p.size, p.rot, hCol, p.alpha * 0.65);
      else drawStar4(ctx, p.x, p.y, p.size, p.rot, '#f43f5e', p.alpha * twinkle * 0.65);
    } else if (mode === 'petals') {
      var petCol = p.tone === 0 ? '#a855f7' : (p.tone === 1 ? '#ec4899' : '#10b981');
      drawPetal(ctx, p.x, p.y, p.size, p.rot, petCol, p.alpha * 0.55);
    } else if (mode === 'crescent') {
      var eidCol = dark ? (p.tone === 0 ? '#fbbf24' : '#34d399') : (p.tone === 0 ? '#047857' : '#b45309');
      if (p.kind === 'crescent') drawCrescent(ctx, p.x, p.y, p.size, p.rot, eidCol, p.alpha * 0.7);
      else drawStar4(ctx, p.x, p.y, p.size, p.rot, dark ? '#fde047' : '#d97706', p.alpha * twinkle * 0.75);
    } else if (mode === 'diya') {
      var diyaCol = p.tone === 0 ? '#f59e0b' : (p.tone === 1 ? '#ea580c' : '#7e22ce');
      if (p.kind === 'star4') drawStar4(ctx, p.x, p.y, p.size, p.rot, diyaCol, p.alpha * twinkle * 0.78);
      else drawCircle(ctx, p.x, p.y, p.size, diyaCol, p.alpha * twinkle * 0.7);
    }
  }

  function initSeasonalTheme(config, options) {
    var opts = options || {};
    var cfg = config || global.__SEASONAL_THEME__ || { mode: 'standard', is_active: false, particle_mode: 'none' };
    var root = document.documentElement;
    var prefix = (typeof cfg.storage_prefix === 'string' && cfg.storage_prefix !== '') ? cfg.storage_prefix : 'seasonal_';
    var OPT_OUT_KEY = prefix + 'seasonal_opt_out';
    var FX_KEY = prefix + 'seasonal_fx';
    var DISMISS_PREFIX = prefix + 'seasonal_dismissed_';

    var densityScale = clamp(cfg.particle_density_scale, 0.15, 1.5, 1.0);
    var opacityScale = clamp(cfg.particle_opacity_scale, 0.2, 1.0, 1.0);
    var particlesEnabled = cfg.particles_enabled !== false;

    var animFrameId = null;
    var particles = [];
    var resizeTimer = null;
    var destroyed = false;

    function isReducedMotion() {
      return Boolean(global.matchMedia && global.matchMedia('(prefers-reduced-motion: reduce)').matches);
    }

    function isOptedOut() {
      try { return global.localStorage.getItem(OPT_OUT_KEY) === '1'; } catch (e) { return false; }
    }

    function isFxOff() {
      try { return global.localStorage.getItem(FX_KEY) === 'off'; } catch (e) { return false; }
    }

    function dismissKey() {
      return DISMISS_PREFIX + (cfg.mode || 'standard') + '_' + new Date().getFullYear();
    }

    function isRibbonDismissed() {
      try { return global.localStorage.getItem(dismissKey()) === '1'; } catch (e) { return false; }
    }

    function syncAttributes() {
      var active = Boolean(cfg.is_active);
      root.setAttribute('data-seasonal-theme', active ? cfg.mode : 'standard');
      if (cfg.app_key) root.setAttribute('data-seasonal-app', String(cfg.app_key));
      if (cfg.intensity) root.setAttribute('data-seasonal-intensity', String(cfg.intensity));
      root.setAttribute('data-seasonal-opt-out', isOptedOut() ? '1' : '0');
      root.setAttribute('data-seasonal-fx', !particlesEnabled || isFxOff() || isReducedMotion() ? 'off' : 'on');
      root.setAttribute('data-seasonal-dismissed', isRibbonDismissed() ? '1' : '0');
    }

    function syncUiControls() {
      var ribbonWrap = document.getElementById('seasonalRibbonWrap');
      var restoreWrap = document.getElementById('seasonalRestoreWrap');
      var fxBtn = document.getElementById('seasonalFxToggleBtn');
      var fxLabel = document.getElementById('seasonalFxToggleLabel');
      var optOutBtn = document.getElementById('seasonalThemeOptOutBtn');

      var optedOut = isOptedOut();
      var dismissed = isRibbonDismissed();
      var fxOff = !particlesEnabled || isFxOff() || isReducedMotion();

      if (ribbonWrap) ribbonWrap.hidden = !cfg.is_active || optedOut || dismissed;
      if (restoreWrap) restoreWrap.hidden = !cfg.is_active || (!optedOut && !dismissed);
      if (fxBtn) {
        fxBtn.setAttribute('aria-pressed', fxOff ? 'true' : 'false');
        if (!particlesEnabled || isReducedMotion()) fxBtn.hidden = true;
      }
      if (fxLabel) fxLabel.textContent = fxOff ? 'Play FX' : 'Pause FX';
      if (optOutBtn) optOutBtn.setAttribute('aria-pressed', optedOut ? 'true' : 'false');
    }

    function stopParticles() {
      if (animFrameId !== null) {
        global.cancelAnimationFrame(animFrameId);
        animFrameId = null;
      }
      var canvas = document.getElementById('seasonalAmbientCanvas');
      if (canvas) {
        var ctx = canvas.getContext('2d');
        if (ctx) ctx.clearRect(0, 0, canvas.width, canvas.height);
      }
    }

    function startParticles() {
      stopParticles();
      if (destroyed || !cfg.is_active || !particlesEnabled || isOptedOut() || isFxOff() || isReducedMotion() || document.hidden) return;
      var canvas = document.getElementById('seasonalAmbientCanvas');
      if (!canvas || !canvas.getContext) return;
      var ctx = canvas.getContext('2d');
      if (!ctx) return;

      var dpr = Math.min(global.devicePixelRatio || 1, 2);
      var width = global.innerWidth;
      var height = global.innerHeight;
      canvas.width = Math.floor(width * dpr);
      canvas.height = Math.floor(height * dpr);
      ctx.setTransform(dpr, 0, 0, dpr, 0, 0);

      var mode = cfg.particle_mode || 'snow';
      if (mode === 'none') return;

      particles = buildParticles(width, height, mode, densityScale, opacityScale);

      function tick() {
        if (destroyed || document.hidden || isOptedOut() || isFxOff() || isReducedMotion()) {
          stopParticles();
          return;
        }
        var dark = detectDarkSurface(root, document, cfg);
        ctx.clearRect(0, 0, width, height);

        for (var i = 0; i < particles.length; i++) {
          var p = particles[i];
          p.phase += 0.025;
          p.rot += p.vRot;
          p.x += p.vx + Math.sin(p.phase) * 0.25;
          p.y += p.vy;

          if (p.vy < 0 && p.y < -14) { p.y = height + 14; p.x = Math.random() * width; }
          if (p.vy > 0 && p.y > height + 14) { p.y = -14; p.x = Math.random() * width; }
          if (p.x > width + 14) p.x = -14;
          if (p.x < -14) p.x = width + 14;

          renderParticle(ctx, mode, p, dark);
        }
        animFrameId = global.requestAnimationFrame(tick);
      }

      animFrameId = global.requestAnimationFrame(tick);
    }

    function bindOnce(el, evt, handler) {
      if (!el || el.getAttribute('data-seasonal-bound') === '1') return;
      el.setAttribute('data-seasonal-bound', '1');
      el.addEventListener(evt, handler);
    }

    function onVisibilityChange() {
      if (document.hidden) stopParticles(); else startParticles();
    }

    function onResize() {
      clearTimeout(resizeTimer);
      resizeTimer = setTimeout(function () {
        if (!destroyed) startParticles();
      }, 200);
    }

    function bindEvents() {
      bindOnce(document.getElementById('seasonalFxToggleBtn'), 'click', function () {
        var nextOff = !isFxOff();
        try { global.localStorage.setItem(FX_KEY, nextOff ? 'off' : 'on'); } catch (e) {}
        syncAttributes(); syncUiControls();
        if (nextOff) stopParticles(); else startParticles();
      });

      bindOnce(document.getElementById('seasonalThemeOptOutBtn'), 'click', function () {
        try { global.localStorage.setItem(OPT_OUT_KEY, '1'); } catch (e) {}
        syncAttributes(); syncUiControls(); stopParticles();
      });

      bindOnce(document.getElementById('seasonalRibbonDismissBtn'), 'click', function () {
        try { global.localStorage.setItem(dismissKey(), '1'); } catch (e) {}
        syncAttributes(); syncUiControls();
      });

      bindOnce(document.getElementById('seasonalRestoreBtn'), 'click', function () {
        try {
          global.localStorage.setItem(OPT_OUT_KEY, '0');
          global.localStorage.removeItem(dismissKey());
        } catch (e) {}
        syncAttributes(); syncUiControls(); startParticles();
      });

      document.addEventListener('visibilitychange', onVisibilityChange);
      global.addEventListener('resize', onResize, { passive: true });
    }

    function scheduleParticlesAfterInteractive() {
      if (!particlesEnabled || !cfg.is_active) return;
      if (opts.deferParticles === false) {
        startParticles();
        return;
      }
      var launch = function () {
        if (destroyed) return;
        if (typeof global.requestIdleCallback === 'function') {
          global.requestIdleCallback(function () { startParticles(); }, { timeout: 4000 });
        } else {
          setTimeout(startParticles, 2500);
        }
      };
      if (document.readyState === 'complete') {
        setTimeout(launch, 1800);
      } else {
        global.addEventListener('load', function () {
          setTimeout(launch, 1800);
        }, { once: true });
      }
    }

    syncAttributes();
    syncUiControls();
    bindEvents();
    scheduleParticlesAfterInteractive();

    return {
      destroy: function () {
        destroyed = true;
        clearTimeout(resizeTimer);
        stopParticles();
        document.removeEventListener('visibilitychange', onVisibilityChange);
        global.removeEventListener('resize', onResize);
      },
      startParticles: startParticles,
      stopParticles: stopParticles
    };
  }

  global.initSeasonalTheme = initSeasonalTheme;

  if (global.__SEASONAL_THEME__ && optsShouldAutoInit()) {
    if (document.readyState === 'loading') {
      document.addEventListener('DOMContentLoaded', function () {
        initSeasonalTheme(global.__SEASONAL_THEME__);
      });
    } else {
      initSeasonalTheme(global.__SEASONAL_THEME__);
    }
  }

  function optsShouldAutoInit() {
    return !global.__SEASONAL_THEME_MANUAL_INIT__;
  }
})(window);
