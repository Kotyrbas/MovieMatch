(() => {
  function refreshWidget(container) {
    const scope = container || document;

    for (const widget of scope.querySelectorAll("[data-bot-widget]")) {
      const mode = widget.dataset.captchaMode || "local";

      if (mode === "turnstile") {
        if (window.turnstile && typeof window.turnstile.reset === "function") {
          window.turnstile.reset();
        }
        continue;
      }

      const img = widget.querySelector("[data-captcha-img]");
      const input = widget.querySelector('input[name="captcha_code"]');
      if (img) {
        const ctx = img.dataset.captchaCtx || "login";
        img.src = `api/captcha.php?ctx=${encodeURIComponent(ctx)}&t=${Date.now()}`;
      }
      if (input) {
        input.value = "";
      }
    }
  }

  for (const btn of document.querySelectorAll("[data-captcha-refresh]")) {
    btn.addEventListener("click", () => {
      const widget = btn.closest("[data-bot-widget]");
      refreshWidget(widget ? widget.parentElement : document);
      const input = widget?.querySelector('input[name="captcha_code"]');
      if (input) {
        input.focus();
      }
    });
  }

  window.MovieMatchCaptcha = {
    refresh: refreshWidget,
  };
})();
