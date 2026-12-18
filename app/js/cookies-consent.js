(() => {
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
      summaryEl.textContent = "Nie zapisano jeszcze zgody na ciasteczka śledzące ani preferencji.";
      return;
    }

    const parts = [];
    if (consent.preferences) {
      const genresCount = Array.isArray(data?.preferences?.genres) ? data.preferences.genres.length : 0;
      const moviesCount = Array.isArray(data?.preferences?.recent_movies) ? data.preferences.recent_movies.length : 0;
      parts.push(`Preferencje: ${genresCount} zapisanych gatunków, ${moviesCount} ostatnio oglądanych filmów.`);
    } else {
      parts.push("Preferencje: wyłączone.");
    }

    if (consent.analytics) {
      const visits = Number(data?.analytics?.visits || 0);
      const searches = Array.isArray(data?.analytics?.searches) ? data.analytics.searches : [];
      const searchText = searches.length > 0 ? `ostatnie wyszukiwania: ${searches.slice(0, 3).join(", ")}` : "brak wyszukiwań";
      parts.push(`Analityka: ${visits} odsłon, ${searchText}.`);
    } else {
      parts.push("Analityka: wyłączona.");
    }

    summaryEl.textContent = parts.join(" ");
  }

  async function loadSummary() {
    if (!summaryEl) return;
    summaryEl.textContent = "Ładowanie podsumowania…";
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
        summaryEl.textContent = "Nie udało się odczytać stanu ciasteczek.";
      }
    } catch {
      summaryEl.textContent = "Brak połączenia z serwerem.";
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
        setStatus(data.message || "Zapisano ustawienia cookies.", false);
        return true;
      }
      setStatus(data?.error || "Nie udało się zapisać ustawień cookies.", true);
      return false;
    } catch {
      setStatus("Nie udało się połączyć z serwerem.", true);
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
