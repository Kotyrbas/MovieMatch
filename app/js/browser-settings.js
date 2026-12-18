(() => {
  const tr = typeof window.mmTr === "function" ? window.mmTr : (pl) => pl;
  const STORAGE_KEY = "mm_browser_settings";
  const DEFAULTS = {
    theme: "dark",
    colorblind: "none",
    disableEffects: false,
  };

  const VALID_THEMES = new Set(["dark", "light"]);
  const VALID_COLORBLIND = new Set(["none", "deuteranopia", "tritanopia", "high-contrast"]);

  function loadSettings() {
    try {
      const raw = localStorage.getItem(STORAGE_KEY);
      if (!raw) return { ...DEFAULTS };
      const parsed = JSON.parse(raw);
      if (!parsed || typeof parsed !== "object") return { ...DEFAULTS };
      return {
        theme: VALID_THEMES.has(parsed.theme) ? parsed.theme : DEFAULTS.theme,
        colorblind: VALID_COLORBLIND.has(parsed.colorblind) ? parsed.colorblind : DEFAULTS.colorblind,
        disableEffects: Boolean(parsed.disableEffects),
      };
    } catch {
      return { ...DEFAULTS };
    }
  }

  let lastDisableEffects = null;

  function applySettings(settings, persist = true) {
    const clean = {
      theme: VALID_THEMES.has(settings.theme) ? settings.theme : "dark",
      colorblind: VALID_COLORBLIND.has(settings.colorblind) ? settings.colorblind : "none",
      disableEffects: Boolean(settings.disableEffects),
    };

    const disableEffectsChanged = lastDisableEffects !== null && lastDisableEffects !== clean.disableEffects;
    lastDisableEffects = clean.disableEffects;

    const root = document.documentElement;
    root.dataset.theme = clean.theme;
    root.dataset.colorblind = clean.colorblind;
    root.dataset.disableEffects = clean.disableEffects ? "true" : "false";

    const themeMeta = document.querySelector('meta[name="theme-color"]');
    if (themeMeta) {
      themeMeta.setAttribute("content", clean.theme === "light" ? "#f4f5fa" : "#101116");
    }

    if (persist) {
      try {
        localStorage.setItem(STORAGE_KEY, JSON.stringify(clean));
        // Synchronizacja z nakładkami sezonowymi: zapisuj "off" przy wyłączeniu efektów,
        // a przy ponownym włączeniu usuń blokadę zamiast nadpisywać ręczny przełącznik lub prefers-reduced-motion.
        if (clean.disableEffects) {
          localStorage.setItem("mm_seasonal_fx", "off");
        } else if (disableEffectsChanged) {
          localStorage.removeItem("mm_seasonal_fx");
        }
      } catch {
        // ignore storage errors
      }
    }

    // Jeśli wyłączono efekty wizualne, natychmiast ukryj warstwę śniegu i girlandę;
    // ich ponowne pokazanie obsługuje seasonal-effects.js zgodnie z mm_seasonal_fx i prefers-reduced-motion.
    if (clean.disableEffects) {
      const snowCanvas = document.getElementById("seasonal-snow-canvas");
      if (snowCanvas) {
        snowCanvas.hidden = true;
      }
      const garland = document.querySelector("[data-seasonal-garland]");
      if (garland) {
        garland.hidden = true;
      }
    }

    window.dispatchEvent(
      new CustomEvent("moviematch:browser-settings-changed", {
        detail: { ...clean, disableEffectsChanged },
      })
    );
    return clean;
  }

  let current = applySettings(loadSettings(), false);

  const dialog = document.querySelector("[data-browser-settings-dialog]");
  if (!dialog) {
    window.MovieMatchBrowserSettings = { load: loadSettings, apply: applySettings };
    return;
  }

  const themeRadios = Array.from(dialog.querySelectorAll("[data-setting-theme]"));
  const colorblindSelect = dialog.querySelector("[data-setting-colorblind]");
  const disableEffectsCheckbox = dialog.querySelector("[data-setting-disable-effects]");
  const resetBtn = dialog.querySelector("[data-reset-browser-settings]");
  const statusEl = dialog.querySelector("[data-browser-settings-status]");

  function showStatus(msg) {
    if (!statusEl) return;
    statusEl.textContent = msg;
  }

  function syncForm(settings) {
    for (const radio of themeRadios) {
      radio.checked = radio.value === settings.theme;
    }
    if (colorblindSelect) {
      colorblindSelect.value = settings.colorblind;
    }
    if (disableEffectsCheckbox) {
      disableEffectsCheckbox.checked = Boolean(settings.disableEffects);
    }
  }

  function readFormAndApply(message) {
    const selectedRadio = themeRadios.find((r) => r.checked);
    current = applySettings({
      theme: selectedRadio ? selectedRadio.value : current.theme,
      colorblind: colorblindSelect ? colorblindSelect.value : current.colorblind,
      disableEffects: disableEffectsCheckbox ? disableEffectsCheckbox.checked : current.disableEffects,
    }, true);
    showStatus(message);
  }

  for (const opener of document.querySelectorAll("[data-open-browser-settings]")) {
    opener.addEventListener("click", () => {
      current = loadSettings();
      lastDisableEffects = current.disableEffects;
      syncForm(current);
      showStatus("");
      // Zamknij ewentualny otwarty popover (np. menu profilu / Więcej)
      try {
        for (const pop of document.querySelectorAll("[popover]:popover-open")) {
          if (typeof pop.hidePopover === "function") {
            pop.hidePopover();
          }
        }
      } catch {
        // Starsze przeglądarki bez wsparcia dla :popover-open
      }
      if (typeof dialog.showModal === "function" && !dialog.open) {
        dialog.showModal();
      }
    });
  }

  for (const closer of dialog.querySelectorAll("[data-close-browser-settings]")) {
    closer.addEventListener("click", () => dialog.close());
  }

  dialog.addEventListener("click", (event) => {
    if (event.target !== dialog) return;
    const bounds = dialog.getBoundingClientRect();
    if (
      event.clientX < bounds.left ||
      event.clientX > bounds.right ||
      event.clientY < bounds.top ||
      event.clientY > bounds.bottom
    ) {
      dialog.close();
    }
  });

  for (const radio of themeRadios) {
    radio.addEventListener("change", () => {
      readFormAndApply(
        radio.value === "light"
          ? tr("Włączono jasny motyw.", "Light theme enabled.")
          : tr("Włączono ciemny motyw.", "Dark theme enabled."),
      );
    });
  }

  colorblindSelect?.addEventListener("change", () => {
    readFormAndApply(
      colorblindSelect.value === "none"
        ? tr("Wyłączono tryb dla daltonistów.", "Colorblind mode disabled.")
        : tr("Zastosowano tryb dla daltonistów.", "Colorblind mode applied."),
    );
  });

  disableEffectsCheckbox?.addEventListener("change", () => {
    readFormAndApply(
      disableEffectsCheckbox.checked
        ? tr("Wyłączono efekty wizualne i sezonowe.", "Visual and seasonal effects disabled.")
        : tr("Włączono efekty wizualne i sezonowe.", "Visual and seasonal effects enabled."),
    );
  });

  resetBtn?.addEventListener("click", () => {
    current = applySettings({ ...DEFAULTS }, true);
    syncForm(current);
    showStatus(tr("Przywrócono domyślne ustawienia przeglądarki.", "Default browser settings restored."));
  });

  syncForm(current);

  window.MovieMatchBrowserSettings = {
    load: loadSettings,
    apply: applySettings,
  };
})();
