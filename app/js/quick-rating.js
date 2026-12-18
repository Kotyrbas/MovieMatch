(() => {
  const dialog = document.querySelector("#quick-rating-dialog");
  const form = document.querySelector("#quick-rating-form");
  const titleEl = document.querySelector("#quick-rating-title");
  const movieTitleEl = document.querySelector("#quick-rating-movie-title");
  const movieIdInput = document.querySelector("#quick-rating-movie-id");
  const numberInput = document.querySelector("#quick-rating-number");
  const rangeInput = document.querySelector("#quick-rating-range");
  const reviewInput = document.querySelector("#quick-rating-review");
  const errorEl = document.querySelector("#quick-rating-error");
  const statusEl = document.querySelector("#quick-rating-status");
  const saveBtn = document.querySelector("#quick-rating-save");
  const cancelBtn = document.querySelector("#quick-rating-cancel");
  const closeBtn = document.querySelector("#quick-rating-close");

  if (!dialog || !form || !movieIdInput || !numberInput || !rangeInput || !saveBtn) {
    return;
  }

  const tr = typeof window.mmTr === "function"
    ? window.mmTr
    : (pl, _en, params) => {
        if (!params) return pl;
        let text = pl;
        for (const [k, v] of Object.entries(params)) text = text.replaceAll(`:${k}`, String(v));
        return text;
      };
  const activeLocale = typeof window.mmLocale === "function" ? window.mmLocale() : "pl-PL";
  const ratingFormat = new Intl.NumberFormat(activeLocale, {
    minimumFractionDigits: 1,
    maximumFractionDigits: 1,
  });

  let activeTrigger = null;
  let activeMovieId = "";
  let activeMovieTitle = "";
  let saveRequest = null;

  function syncRange(value) {
    rangeInput.value = String(value);
    const percentage = ((rangeInput.valueAsNumber - 1) / 9) * 100;
    rangeInput.style.setProperty("--rating-fill", `${percentage}%`);
    rangeInput.setAttribute("aria-valuetext", ratingFormat.format(value));
  }

  function showError(message) {
    if (errorEl) errorEl.textContent = message;
    if (message) numberInput.setAttribute("aria-invalid", "true");
    else numberInput.removeAttribute("aria-invalid");
    saveBtn.disabled = Boolean(message || saveRequest);
  }

  function setStatus(message, tone = "muted") {
    if (!statusEl) return;
    statusEl.textContent = message;
    statusEl.classList.remove("text-muted", "text-error", "text-match");
    if (tone === "error") statusEl.classList.add("text-error");
    else if (tone === "match") statusEl.classList.add("text-match");
    else statusEl.classList.add("text-muted");
  }

  function validateRating() {
    const entered = numberInput.value.trim();
    const value = Number(entered.replace(",", "."));
    if (!entered) {
      showError(tr("Wpisz ocenę.", "Enter a rating."));
      return null;
    }
    if (!/^\d+(?:[.,]\d)?$/.test(entered) || value < 1 || value > 10) {
      showError(
        tr(
          "Wpisz ocenę od 1,0 do 10,0 z dokładnością do 0,1.",
          "Enter a rating from 1.0 to 10.0 in 0.1 increments.",
        ),
      );
      return null;
    }
    syncRange(value);
    showError("");
    return value;
  }

  function setDraft(value) {
    syncRange(value);
    numberInput.value = ratingFormat.format(value);
    setStatus("");
    showError("");
  }

  function setBusy(busy) {
    numberInput.disabled = busy;
    rangeInput.disabled = busy;
    if (reviewInput) reviewInput.disabled = busy;
    saveBtn.disabled = busy;
  }

  function closeDialog() {
    saveRequest?.abort();
    saveRequest = null;
    if (dialog.open) dialog.close();
    if (activeTrigger && document.contains(activeTrigger)) {
      activeTrigger.focus();
    }
  }

  function updateCardsAfterSave(movieId, numericRating, formattedRating) {
    const safeId = String(movieId);
    const cards = document.querySelectorAll(`[data-movie-card-id="${CSS.escape(safeId)}"]`);

    for (const card of cards) {
      const ratingRow = card.querySelector("[data-card-rating-row]");
      const ratingVal = card.querySelector("[data-card-rating-value]");
      if (ratingRow && ratingVal) {
        ratingVal.textContent = `${formattedRating} / 10`;
        ratingRow.hidden = false;
      }

      const btn = card.querySelector("[data-quick-rate-btn]");
      if (btn) {
        btn.dataset.userRating = Number(numericRating).toFixed(1);
        const label = btn.querySelector("[data-quick-rate-label]");
        if (label) {
          label.textContent = tr("Zmień ocenę", "Edit rating");
        }
        const mTitle = btn.dataset.movieTitle || activeMovieTitle;
        if (mTitle) {
          btn.setAttribute("aria-label", tr("Zmień ocenę filmu: :title", "Edit rating for: :title", { title: mTitle }));
        }
      }
    }
  }

  document.addEventListener("click", (event) => {
    const trigger = event.target.closest("[data-quick-rate-btn]");
    if (!trigger) return;

    const movieId = (trigger.dataset.movieId || "").trim();
    if (!movieId) return;

    activeTrigger = trigger;
    activeMovieId = movieId;
    activeMovieTitle = trigger.dataset.movieTitle || "";

    const rawExisting = (trigger.dataset.userRating || "").trim();
    const existing = rawExisting !== "" ? Number(rawExisting) : NaN;
    const hasExisting = Number.isFinite(existing) && existing >= 1 && existing <= 10;

    movieIdInput.value = movieId;
    if (titleEl) titleEl.textContent = hasExisting ? tr("Zmień ocenę", "Edit rating") : tr("Oceń film", "Rate movie");
    if (movieTitleEl) movieTitleEl.textContent = activeMovieTitle;
    if (reviewInput) reviewInput.value = "";

    setBusy(false);
    setDraft(hasExisting ? existing : 5.5);

    if (typeof dialog.showModal === "function") {
      dialog.showModal();
    }
    numberInput.focus();
    numberInput.select();
  });

  numberInput.addEventListener("input", () => {
    setStatus("");
    validateRating();
  });

  numberInput.addEventListener("keydown", (event) => {
    if (event.key !== "ArrowUp" && event.key !== "ArrowDown") return;
    event.preventDefault();
    const step = event.key === "ArrowUp" ? 1 : -1;
    const ticks = Math.round(rangeInput.valueAsNumber * 10) + step;
    setDraft(Math.min(100, Math.max(10, ticks)) / 10);
  });

  rangeInput.addEventListener("input", () => {
    setDraft(rangeInput.valueAsNumber);
  });

  cancelBtn?.addEventListener("click", closeDialog);
  closeBtn?.addEventListener("click", closeDialog);

  dialog.addEventListener("click", (event) => {
    if (event.target !== dialog) return;
    if (event.clientX === 0 && event.clientY === 0) return;
    const rect = dialog.getBoundingClientRect();
    const isOutside =
      event.clientX < rect.left ||
      event.clientX > rect.right ||
      event.clientY < rect.top ||
      event.clientY > rect.bottom;
    if (isOutside) {
      closeDialog();
    }
  });

  dialog.addEventListener("cancel", (event) => {
    event.preventDefault();
    closeDialog();
  });

  form.addEventListener("submit", async (event) => {
    event.preventDefault();
    if (saveRequest) return;

    const value = validateRating();
    if (value === null || !activeMovieId) {
      numberInput.focus();
      return;
    }

    const csrfField = form.querySelector('input[name="csrf_token"]');
    const csrfToken = csrfField ? csrfField.value : "";

    const body = {
      csrf_token: csrfToken,
      movie_id: Number(activeMovieId),
      rating: value.toFixed(1),
    };

    // Wysyłamy review_text tylko wtedy, gdy użytkownik faktycznie coś wpisał,
    // aby szybka zmiana oceny nie nadpisała pustym tekstem istniejącej recenzji.
    const typedReview = reviewInput ? reviewInput.value.trim() : "";
    if (typedReview !== "") {
      body.review_text = typedReview;
    }

    saveRequest = new AbortController();
    setBusy(true);
    setStatus(tr("Zapisywanie oceny…", "Saving rating…"), "muted");

    try {
      const response = await fetch(form.getAttribute("action") || "rate_movie.php", {
        method: "POST",
        headers: {
          "Content-Type": "application/json",
          Accept: "application/json",
          "X-Requested-With": "XMLHttpRequest",
          "X-CSRF-Token": csrfToken,
        },
        body: JSON.stringify(body),
        signal: saveRequest.signal,
      });

      const data = await response.json().catch(() => null);

      if (response.status === 401) {
        location.assign(data?.login_url || "login.php");
        return;
      }

      if (!response.ok || !data?.ok) {
        setStatus(
          data?.error || tr("Nie udało się zapisać oceny. Spróbuj ponownie.", "Could not save rating. Please try again."),
          "error",
        );
        return;
      }

      const savedNumeric = typeof data.rating === "number" ? data.rating : value;
      const formatted = typeof data.formatted_rating === "string"
        ? data.formatted_rating
        : ratingFormat.format(savedNumeric);

      updateCardsAfterSave(activeMovieId, savedNumeric, formatted);
      document.dispatchEvent(
        new CustomEvent("moviematch:rating-saved", {
          bubbles: true,
          detail: {
            movieId: Number(activeMovieId),
            rating: savedNumeric,
            formatted,
            formattedRating: formatted,
          },
        }),
      );
      saveRequest = null;
      setBusy(false);
      closeDialog();
    } catch (err) {
      if (err && err.name === "AbortError") return;
      setStatus(tr("Nie udało się połączyć z serwerem. Spróbuj ponownie.", "Could not connect to the server. Please try again."), "error");
    } finally {
      saveRequest = null;
      setBusy(false);
    }
  });
})();
