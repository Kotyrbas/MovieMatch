(() => {
  const tr = typeof window.mmTr === "function" ? window.mmTr : (pl) => pl;
  const eventName = document.body?.dataset?.seasonalEvent || "";
  if (eventName !== "christmas") return;

  const canvas = document.getElementById("seasonal-snow-canvas");
  const garland = document.querySelector("[data-seasonal-garland]");
  const toggleButtons = Array.from(document.querySelectorAll("[data-seasonal-toggle]"));

  const STORAGE_KEY = "mm_seasonal_fx";
  const reducedMotionQuery = window.matchMedia ? window.matchMedia("(prefers-reduced-motion: reduce)") : null;

  function readInitialEnabled() {
    if (document.documentElement?.dataset?.disableEffects === "true") {
      return false;
    }
    try {
      const saved = localStorage.getItem(STORAGE_KEY);
      if (saved === "off") return false;
      if (saved === "on") return true;
    } catch {
      // ignore storage errors
    }
    return !(reducedMotionQuery && reducedMotionQuery.matches);
  }

  let enabled = readInitialEnabled();
  let rafId = null;
  let width = 0;
  let height = 0;
  let flakes = [];
  let lastTime = 0;

  function updateToggleUI() {
    document.body.dataset.seasonalPaused = enabled ? "false" : "true";
    if (garland) {
      garland.hidden = !enabled;
    }
    if (canvas) {
      canvas.hidden = !enabled;
    }
    for (const btn of toggleButtons) {
      btn.setAttribute("aria-pressed", enabled ? "true" : "false");
      btn.setAttribute(
        "aria-label",
        enabled
          ? tr("Wyłącz efekt śniegu i lampek", "Disable snow and lights effect")
          : tr("Włącz efekt śniegu i lampek", "Enable snow and lights effect"),
      );
      btn.setAttribute(
        "title",
        enabled
          ? tr("Efekt świąteczny: włączony", "Holiday effect: on")
          : tr("Efekt świąteczny: wyłączony", "Holiday effect: off"),
      );
    }
  }

  function createFlake(randomY = false) {
    const depth = Math.random(); // 0 = daleki, 1 = bliski
    const radius = 1.1 + depth * 2.4;
    return {
      x: Math.random() * width,
      y: randomY ? Math.random() * height : -radius - Math.random() * 24,
      r: radius,
      speedY: 16 + depth * 34,
      driftAmp: 10 + depth * 22,
      driftFreq: 0.45 + Math.random() * 0.75,
      phase: Math.random() * Math.PI * 2,
      alpha: 0.22 + depth * 0.52,
      accent: Math.random() < 0.28,
    };
  }

  function resizeCanvas() {
    if (!canvas) return;
    const dpr = Math.min(window.devicePixelRatio || 1, 2);
    width = window.innerWidth;
    height = window.innerHeight;
    canvas.width = Math.max(1, Math.floor(width * dpr));
    canvas.height = Math.max(1, Math.floor(height * dpr));

    const ctx = canvas.getContext("2d");
    if (ctx) {
      ctx.setTransform(dpr, 0, 0, dpr, 0, 0);
    }

    const targetCount = width < 640 ? 34 : width < 1024 ? 50 : 68;
    if (flakes.length === 0) {
      for (let i = 0; i < targetCount; i++) {
        flakes.push(createFlake(true));
      }
    } else if (flakes.length < targetCount) {
      while (flakes.length < targetCount) {
        flakes.push(createFlake(true));
      }
    } else if (flakes.length > targetCount) {
      flakes.length = targetCount;
    }
  }

  function stopSnow() {
    if (rafId !== null) {
      cancelAnimationFrame(rafId);
      rafId = null;
    }
    if (canvas) {
      const ctx = canvas.getContext("2d");
      if (ctx) ctx.clearRect(0, 0, width, height);
    }
  }

  function tick(timestamp) {
    if (!enabled || !canvas || document.hidden) {
      rafId = null;
      return;
    }

    const ctx = canvas.getContext("2d");
    if (!ctx) return;

    const dt = lastTime ? Math.min(0.05, (timestamp - lastTime) / 1000) : 0.016;
    lastTime = timestamp;
    const seconds = timestamp / 1000;

    ctx.clearRect(0, 0, width, height);

    const isLightTheme = document.documentElement?.dataset?.theme === "light";
    const primaryRgb = isLightTheme ? "96, 118, 168" : "245, 245, 250";
    const accentRgb = isLightTheme ? "108, 71, 224" : "229, 217, 255";

    for (let i = 0; i < flakes.length; i++) {
      const f = flakes[i];
      f.y += f.speedY * dt;
      f.x += Math.sin(seconds * f.driftFreq + f.phase) * f.driftAmp * dt;

      if (f.y > height + f.r + 4) {
        flakes[i] = createFlake(false);
        continue;
      }
      if (f.x < -10) f.x = width + 8;
      else if (f.x > width + 10) f.x = -8;

      ctx.beginPath();
      ctx.arc(f.x, f.y, f.r, 0, Math.PI * 2);
      ctx.fillStyle = `rgba(${f.accent ? accentRgb : primaryRgb}, ${f.alpha})`;
      ctx.fill();
    }

    rafId = requestAnimationFrame(tick);
  }

  function startSnow() {
    if (!enabled || !canvas || document.hidden) return;
    if (width === 0 || height === 0) {
      resizeCanvas();
    }
    if (rafId === null) {
      lastTime = 0;
      rafId = requestAnimationFrame(tick);
    }
  }

  for (const btn of toggleButtons) {
    btn.addEventListener("click", () => {
      enabled = !enabled;
      try {
        localStorage.setItem(STORAGE_KEY, enabled ? "on" : "off");
      } catch {
        // ignore storage errors
      }
      updateToggleUI();
      if (enabled) startSnow();
      else stopSnow();
    });
  }

  let resizeTimer = null;
  window.addEventListener("resize", () => {
    clearTimeout(resizeTimer);
    resizeTimer = setTimeout(() => {
      resizeCanvas();
    }, 120);
  });

  document.addEventListener("visibilitychange", () => {
    if (document.hidden) {
      if (rafId !== null) {
        cancelAnimationFrame(rafId);
        rafId = null;
      }
    } else if (enabled) {
      startSnow();
    }
  });

  window.addEventListener("moviematch:browser-settings-changed", (event) => {
    const disabled = Boolean(event?.detail?.disableEffects);
    enabled = disabled ? false : readInitialEnabled();
    updateToggleUI();
    if (enabled) startSnow();
    else stopSnow();
  });

  updateToggleUI();
  resizeCanvas();
  if (enabled) {
    startSnow();
  }
})();
