(() => {
  const tr = typeof window.mmTr === "function"
    ? window.mmTr
    : (pl, _en, params) => {
        if (!params) return pl;
        let text = pl;
        for (const [k, v] of Object.entries(params)) text = text.replaceAll(`:${k}`, String(v));
        return text;
      };
  const LETTERS_RE = /\p{L}/gu;
  const DIGITS_RE = /[0-9]/g;
  const SPECIAL_RE = /[^\p{L}\p{N}\s]/gu;

  function evaluate(password) {
    const value = String(password || "");
    const letters = (value.match(LETTERS_RE) || []).length;
    const digits = (value.match(DIGITS_RE) || []).length;
    const special = (value.match(SPECIAL_RE) || []).length;

    const rules = {
      letters: letters >= 8,
      digits: digits >= 1,
      special: special >= 1,
    };

    const valid =
      value.length > 0 &&
      value.length <= 128 &&
      rules.letters &&
      rules.digits &&
      rules.special;

    return {
      valid,
      counts: { letters, digits, special },
      rules,
    };
  }

  function errorMessage(password, emptyMessage = tr("Podaj hasło.", "Enter a password.")) {
    const value = String(password || "");
    if (!value) return emptyMessage;
    if (value.length > 128) {
      return tr("Hasło jest zbyt długie (maksymalnie 128 znaków).", "Password is too long (maximum 128 characters).");
    }

    const result = evaluate(value);
    const missing = [];
    if (!result.rules.letters) missing.push(tr("min. 8 liter", "at least 8 letters"));
    if (!result.rules.digits) missing.push(tr("min. 1 cyfrę", "at least 1 digit"));
    if (!result.rules.special) missing.push(tr("min. 1 znak specjalny", "at least 1 special character"));

    if (missing.length > 0) {
      return tr("Hasło musi zawierać: :list.", "Password must contain: :list.", {
        list: missing.join(", "),
      });
    }
    return "";
  }

  function updateChecklist(checklistEl, password) {
    const result = evaluate(password);

    const rows = [
      { key: "letters", ok: result.rules.letters, text: `${result.counts.letters}/8` },
      { key: "digits", ok: result.rules.digits, text: `${result.counts.digits}/1` },
      { key: "special", ok: result.rules.special, text: `${result.counts.special}/1` },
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
