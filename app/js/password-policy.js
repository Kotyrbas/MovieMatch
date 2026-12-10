(() => {
  const LETTERS_RE = /\p{L}/gu;
  const UPPER_RE = /\p{Lu}/gu;
  const DIGITS_RE = /[0-9]/g;
  const SPECIAL_RE = /[^\p{L}\p{N}\s]/gu;

  function evaluate(password, currentYear) {
    const value = String(password || "");
    const year = String(currentYear || new Date().getFullYear());

    const letters = (value.match(LETTERS_RE) || []).length;
    const upper = (value.match(UPPER_RE) || []).length;
    const hasYear = value.includes(year);
    const withoutYear = hasYear ? value.replace(year, "") : value;
    const extraDigits = (withoutYear.match(DIGITS_RE) || []).length;
    const special = (value.match(SPECIAL_RE) || []).length;

    const rules = {
      letters: letters >= 16,
      upper: upper >= 2,
      year: hasYear,
      digits: extraDigits >= 4,
      special: special >= 2,
    };

    const valid =
      value.length > 0 &&
      value.length <= 128 &&
      rules.letters &&
      rules.upper &&
      rules.year &&
      rules.digits &&
      rules.special;

    return {
      year,
      valid,
      counts: { letters, upper, extraDigits, special },
      rules,
    };
  }

  function errorMessage(password, currentYear, emptyMessage = "Podaj hasło.") {
    const value = String(password || "");
    if (!value) return emptyMessage;
    if (value.length > 128) return "Hasło jest zbyt długie (maksymalnie 128 znaków).";

    const result = evaluate(value, currentYear);
    const missing = [];
    if (!result.rules.letters) missing.push("min. 16 liter");
    if (!result.rules.upper) missing.push("min. 2 duże litery");
    if (!result.rules.digits) missing.push(`min. 4 dodatkowe cyfry (poza rokiem ${result.year})`);
    if (!result.rules.special) missing.push("min. 2 znaki specjalne");
    if (!result.rules.year) missing.push(`aktualny rok (${result.year})`);

    if (missing.length > 0) {
      return `Hasło musi zawierać: ${missing.join(", ")}.`;
    }
    return "";
  }

  function updateChecklist(checklistEl, password) {
    const year = checklistEl.dataset.currentYear || String(new Date().getFullYear());
    const result = evaluate(password, year);

    const rows = [
      { key: "letters", ok: result.rules.letters, text: `${result.counts.letters}/16` },
      { key: "upper", ok: result.rules.upper, text: `${result.counts.upper}/2` },
      { key: "year", ok: result.rules.year, text: result.rules.year ? "OK" : "brak" },
      { key: "digits", ok: result.rules.digits, text: `${result.counts.extraDigits}/4` },
      { key: "special", ok: result.rules.special, text: `${result.counts.special}/2` },
    ];

    for (const row of rows) {
      const li = checklistEl.querySelector(`[data-rule="${row.key}"]`);
      if (!li) continue;
      const icon = li.querySelector("[data-rule-icon]");
      const count = li.querySelector("[data-rule-count]");

      li.classList.toggle("text-match", row.ok);
      li.classList.toggle("text-muted", !row.ok);
      if (icon) icon.textContent = row.ok ? "✓" : "•";
      if (count) count.textContent = row.text;
    }
  }

  for (const checklistEl of document.querySelectorAll("[data-password-checklist]")) {
    const inputId = checklistEl.dataset.passwordChecklist;
    const input = inputId ? document.getElementById(inputId) : null;
    if (!input) continue;

    updateChecklist(checklistEl, input.value);
    input.addEventListener("input", () => updateChecklist(checklistEl, input.value));
  }

  window.MovieMatchPasswordPolicy = {
    evaluate,
    errorMessage,
    updateChecklist,
  };
})();
