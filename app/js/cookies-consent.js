(() => {
  const tr = typeof window.mmTr === "function"
    ? window.mmTr
    : (pl, _en, params) => {
        if (!params) return pl;
        let text = pl;
        for (const [k, v] of Object.entries(params)) text = text.replaceAll(`:${k}`, String(v));
        return text;
      };
  const banner = document.querySelector("[data-cookie-banner]");
  const dialog = document.querySelector("[data-cookie-dialog]");
  if (!banner && !dialog) return;

  const csrf = (dialog?.dataset.csrf || banner?.dataset.csrf || "").trim();
  const prefToggle = dialog?.querySelector('[data-cookie-toggle="preferences"]');
  const analyticsToggle = dialog?.querySelector('[data-cookie-toggle="analytics"]');
  const summaryEl = dialog?.querySelector("[data-cookie-summary]");
  const statusEl = dialog?.querySelector("[data-cookie-status]");

  function setStatus(message, isError = false) {
    if (!statusEl) return;
    statusEl.textContent = message;
    statusEl.classList.toggle("text-error", isError);
    statusEl.classList.toggle("text-match", !isError);
  }

  function renderSummary(data) {
    if (!summaryEl) return;
    const consent = data?.consent;
    if (!consent) {
      summaryEl.textContent = tr(
        "Nie zapisano jeszcze zgody na ciasteczka śledzące ani preferencji.",
        "No cookie or preference consent saved yet.",
      );
      return;
    }

    const parts = [];
    if (consent.preferences) {
      const genresCount = Array.isArray(data?.preferences?.genres) ? data.preferences.genres.length : 0;
      const moviesCount = Array.isArray(data?.preferences?.recent_movies) ? data.preferences.recent_movies.length : 0;
      parts.push(
        tr(
          "Preferencje: :genres zapisanych gatunków, :movies ostatnio oglądanych filmów.",
          "Preferences: :genres saved genres, :movies recently viewed movies.",
          { genres: genresCount, movies: moviesCount },
        ),
      );
    } else {
      parts.push(tr("Preferencje: wyłączone.", "Preferences: disabled."));
    }

    if (consent.analytics) {
      const visits = Number(data?.analytics?.visits || 0);
      const searches = Array.isArray(data?.analytics?.searches) ? data.analytics.searches : [];
      const searchText = searches.length > 0
        ? tr("ostatnie wyszukiwania: :list", "recent searches: :list", { list: searches.slice(0, 3).join(", ") })
        : tr("brak wyszukiwań", "no searches");
      parts.push(
        tr("Analityka: :visits odsłon, :searches.", "Analytics: :visits page views, :searches.", {
          visits,
          searches: searchText,
        }),
      );
    } else {
      parts.push(tr("Analityka: wyłączona.", "Analytics: disabled."));
    }

    summaryEl.textContent = parts.join(" ");
  }

  async function loadSummary() {
    if (!summaryEl) return;
    summaryEl.textContent = tr("Ładowanie podsumowania…", "Loading summary…");
    try {
      const res = await fetch("api/cookie_preferences.php", {
        headers: { Accept: "application/json" },
      });
      const data = await res.json().catch(() => null);
      if (res.ok && data?.ok) {
        if (data.consent) {
          if (prefToggle) prefToggle.checked = Boolean(data.consent.preferences);
          if (analyticsToggle) analyticsToggle.checked = Boolean(data.consent.analytics);
        }
        renderSummary(data);
      } else {
        summaryEl.textContent = tr("Nie udało się odczytać stanu ciasteczek.", "Could not load cookie status.");
      }
    } catch {
      summaryEl.textContent = tr("Brak połączenia z serwerem.", "No connection to the server.");
    }
  }

  async function sendUpdate(body) {
    setStatus("");
    try {
      const res = await fetch("api/cookie_preferences.php", {
        method: "POST",
        headers: {
          "Content-Type": "application/json",
          Accept: "application/json",
          "X-CSRF-Token": csrf,
        },
        body: JSON.stringify({ ...body, csrf_token: csrf }),
      });
      const data = await res.json().catch(() => null);
      if (res.ok && data?.ok) {
        if (banner && body.action !== "clear") {
          banner.hidden = true;
        }
        renderSummary(data);
        setStatus(data.message || tr("Zapisano ustawienia cookies.", "Cookie settings saved."), false);
        return true;
      }
      setStatus(data?.error || tr("Nie udało się zapisać ustawień cookies.", "Could not save cookie settings."), true);
      return false;
    } catch {
      setStatus(tr("Nie udało się połączyć z serwerem.", "Could not connect to the server."), true);
      return false;
    }
  }

  banner?.querySelector("[data-cookie-accept-all]")?.addEventListener("click", async () => {
    await sendUpdate({ action: "save", preferences: true, analytics: true });
  });

  banner?.querySelector("[data-cookie-essential-only]")?.addEventListener("click", async () => {
    await sendUpdate({ action: "save", preferences: false, analytics: false });
  });

  for (const opener of document.querySelectorAll("[data-open-cookie-settings]")) {
    opener.addEventListener("click", () => {
      if (!dialog) return;
      setStatus("");
      if (typeof dialog.showModal === "function" && !dialog.open) {
        dialog.showModal();
      }
      loadSummary();
    });
  }

  dialog?.querySelector("[data-close-cookie-dialog]")?.addEventListener("click", () => {
    dialog.close();
  });

  dialog?.addEventListener("click", (event) => {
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

  dialog?.querySelector("[data-cookie-save]")?.addEventListener("click", async () => {
    const ok = await sendUpdate({
      action: "save",
      preferences: Boolean(prefToggle?.checked),
      analytics: Boolean(analyticsToggle?.checked),
    });
    if (ok) {
      setTimeout(() => dialog.close(), 450);
    }
  });

  dialog?.querySelector("[data-cookie-clear]")?.addEventListener("click", async () => {
    await sendUpdate({ action: "clear" });
  });
})();
