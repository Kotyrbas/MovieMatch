(() => {
  const htmlLang = (document.documentElement.getAttribute("lang") || "pl").toLowerCase();
  const activeLang = htmlLang.startsWith("en") ? "en" : "pl";
  const activeLocale = activeLang === "en" ? "en-US" : "pl-PL";
  const ratingFmt = new Intl.NumberFormat(activeLocale, {
    minimumFractionDigits: 1,
    maximumFractionDigits: 1,
  });
  const intFmt = new Intl.NumberFormat(activeLocale);

  window.mmLang = () => activeLang;
  window.mmIsEn = () => activeLang === "en";
  window.mmLocale = () => activeLocale;

  window.mmTr = (pl, en, params) => {
    let text = activeLang === "en" ? en : pl;
    if (params && typeof params === "object") {
      for (const [key, value] of Object.entries(params)) {
        text = text.replaceAll(`:${key}`, String(value));
      }
    }
    return text;
  };

  window.mmFormatRating = (value) => {
    const num = Number(value);
    return Number.isFinite(num) ? ratingFmt.format(num) : "";
  };

  window.mmFormatNumber = (value) => {
    const num = Number(value);
    return Number.isFinite(num) ? intFmt.format(num) : String(value ?? "");
  };

  window.mmSetLanguage = async (nextLang) => {
    const normalized = String(nextLang || "").toLowerCase().startsWith("en") ? "en" : "pl";
    if (normalized === activeLang) return;
    try {
      document.cookie = `moviematch_lang=${normalized}; path=/; max-age=31536000; SameSite=Lax`;
      await fetch("api/set_language.php", {
        method: "POST",
        headers: {
          "Content-Type": "application/json",
          Accept: "application/json",
          "X-Requested-With": "XMLHttpRequest",
        },
        body: JSON.stringify({ lang: normalized }),
      });
    } catch {
      // Fallback: ciasteczko już zapisane lokalnie
    }
    location.reload();
  };

  document.addEventListener("click", (event) => {
    const trigger = event.target.closest("[data-lang-switch]");
    if (!trigger) return;
    const targetLang = trigger.dataset.langSwitch;
    if (!targetLang) return;
    event.preventDefault();
    window.mmSetLanguage(targetLang);
  });
})();
