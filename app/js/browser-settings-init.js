(() => {
  const STORAGE_KEY = "mm_browser_settings";
  const VALID_THEMES = { dark: true, light: true };
  const VALID_CB = { none: true, deuteranopia: true, tritanopia: true, "high-contrast": true };

  let theme = "dark";
  let colorblind = "none";
  let disableEffects = false;

  try {
    const raw = localStorage.getItem(STORAGE_KEY);
    if (raw) {
      const parsed = JSON.parse(raw);
      if (parsed && typeof parsed === "object") {
        if (typeof parsed.theme === "string" && VALID_THEMES[parsed.theme]) {
          theme = parsed.theme;
        }
        if (typeof parsed.colorblind === "string" && VALID_CB[parsed.colorblind]) {
          colorblind = parsed.colorblind;
        }
        disableEffects = Boolean(parsed.disableEffects);
      }
    }
  } catch {
    // ignore storage errors
  }

  const root = document.documentElement;
  root.dataset.theme = theme;
  root.dataset.colorblind = colorblind;
  root.dataset.disableEffects = disableEffects ? "true" : "false";

  if (disableEffects) {
    try {
      localStorage.setItem("mm_seasonal_fx", "off");
    } catch {
      // ignore
    }
  }
})();
