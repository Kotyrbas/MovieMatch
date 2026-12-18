(() => {
  const root = document.querySelector("#home-recommendations");
  const configElement = document.querySelector("#home-recommendation-config");
  const grid = document.querySelector("#recommendations-grid");
  const template = document.querySelector("#recommendation-card-template");
  if (!root || !configElement || !grid || !template) {
    return;
  }

  let config;
  try {
    config = JSON.parse(configElement.textContent || "{}");
  } catch {
    return;
  }

  if (config.guest) {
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

  const csrfToken = typeof config.csrfToken === "string" ? config.csrfToken : "";
  const isPreview = config.mode === "preview";
  const persistVisible = config.persistVisible !== false && !isPreview;
  const pageSize = Number.isInteger(config.pageSize) && config.pageSize > 0 ? config.pageSize : 4;
  const fetchLimit = Number.isInteger(config.fetchLimit) && config.fetchLimit > 0 ? config.fetchLimit : 48;
  const storageKey = config.userId ? `moviematch:recVisible:${config.userId}` : "moviematch:recVisible";

  const statePanel = document.querySelector("#recommendation-state");
  const stateTitle = document.querySelector("#recommendation-state-title");
  const stateDescription = document.querySelector("#recommendation-state-description");
  const resetStateBtn = document.querySelector("#recommendation-reset");
  const retryBtn = document.querySelector("#recommendation-retry");
  const catalogLink = document.querySelector("#recommendation-catalog-link");
  const resetHeaderBtn = document.querySelector("#recommendations-reset-header");
  const footer = document.querySelector("#recommendations-footer");
  const countEl = document.querySelector("#recommendations-count");
  const moreBtn = document.querySelector("#recommendations-load-more");
  const collapseBtn = document.querySelector("#recommendations-collapse");
  const undoBar = document.querySelector("#recommendation-undo");
  const undoText = document.querySelector("#recommendation-undo-text");
  const undoBtn = document.querySelector("#recommendation-undo-btn");
  const statusEl = document.querySelector("#recommendation-status");
  const errorEl = document.querySelector("#recommendation-action-error");

  const ratingFormat = new Intl.NumberFormat("pl-PL", {
    minimumFractionDigits: 1,
    maximumFractionDigits: 1,
  });
  const savedRatings = new Map();

  let items = [];
  let rejectedCount = 0;
  let visibleCount = persistVisible ? readSavedVisibleCount() : pageSize;
  let busy = false;
  let lastDismissed = null;

  function parseUserRating(rawRating) {
    if (rawRating === null || rawRating === undefined || rawRating === "") return null;
    const numeric = Number(rawRating);
    if (!Number.isFinite(numeric) || numeric < 1 || numeric > 10) return null;
    return numeric;
  }

  function readSavedVisibleCount() {
    try {
      const raw = sessionStorage.getItem(storageKey);
      const parsed = raw ? Number.parseInt(raw, 10) : NaN;
      if (Number.isInteger(parsed) && parsed >= pageSize) {
        return Math.min(fetchLimit, parsed);
      }
    } catch {
      // sessionStorage może być niedostępny w trybie prywatnym
    }
    return pageSize;
  }

  function saveVisibleCount(value) {
    if (!persistVisible) return;
    try {
      sessionStorage.setItem(storageKey, String(value));
    } catch {
      // ignoruj błąd zapisu sessionStorage
    }
  }

  function sanitizeLocalUrl(href, fallbackId) {
    const candidate = typeof href === "string" && href ? href : `movie.php?id=${encodeURIComponent(String(fallbackId))}`;
    try {
      const url = new URL(candidate, location.href);
      if (url.origin === location.origin && url.protocol === location.protocol) {
        return url.href;
      }
    } catch {
      // fallback niżej
    }
    return `movie.php?id=${encodeURIComponent(String(fallbackId))}`;
  }

  function mapRecommendation(raw) {
    if (!raw || typeof raw !== "object") return null;
    const id = Number.parseInt(String(raw.id ?? ""), 10);
    if (!Number.isInteger(id) || id <= 0) return null;

    const matchText = typeof raw.match === "string" && raw.match
      ? raw.match
      : (typeof raw.match_percent === "number"
          ? tr(":pct% dopasowania", ":pct% match", { pct: raw.match_percent })
          : "");

    const sessionRating = savedRatings.get(id) ?? null;
    const apiRating = parseUserRating(raw.user_rating);
    const userRating = sessionRating ? sessionRating.rating : apiRating;
    const formattedUserRating = sessionRating
      ? sessionRating.formattedRating
      : (userRating !== null
        ? (typeof raw.formatted_user_rating === "string" && raw.formatted_user_rating
          ? raw.formatted_user_rating
          : ratingFormat.format(userRating))
        : null);

    return {
      id,
      title: String(raw.title ?? ""),
      match: matchText,
      meta: typeof raw.meta === "string" ? raw.meta : "",
      reason: typeof raw.reason === "string" ? raw.reason : "",
      poster: typeof raw.poster === "string" && raw.poster ? raw.poster : null,
      detailsUrl: sanitizeLocalUrl(raw.details_url, id),
      inWatchlist: Boolean(raw.in_watchlist),
      user_rating: userRating,
      formatted_user_rating: formattedUserRating,
    };
  }

  function showState(mode) {
    grid.hidden = true;
    if (footer) footer.hidden = true;
    statePanel.hidden = false;
    resetStateBtn.hidden = true;
    retryBtn.hidden = true;
    catalogLink.hidden = true;
    stateDescription.hidden = true;

    if (mode === "loading") {
      stateTitle.textContent = tr("Wczytywanie polecanych filmów…", "Loading recommended movies…");
    } else if (mode === "empty") {
      stateTitle.textContent = tr("Brak dostępnych propozycji", "No recommendations available");
      stateDescription.hidden = false;
      if (rejectedCount > 0) {
        stateDescription.textContent = tr(
          "Odrzucono wszystkie bieżące propozycje. Przywróć je, aby znów wyświetlić listę.",
          "All current recommendations have been dismissed. Restore them to view the list again.",
        );
        resetStateBtn.hidden = false;
      } else {
        stateDescription.textContent = tr(
          "Wygląda na to, że wszystkie dostępne filmy zostały już ocenione lub obejrzane.",
          "It looks like all available movies have already been rated or watched.",
        );
        catalogLink.hidden = false;
      }
    } else {
      stateTitle.textContent = tr("Nie udało się pobrać polecanych filmów", "Could not load recommended movies");
      stateDescription.textContent = tr("Sprawdź połączenie i spróbuj ponownie.", "Check your connection and try again.");
      stateDescription.hidden = false;
      retryBtn.hidden = false;
    }

    statusEl.textContent = stateTitle.textContent;
  }

  function updateHeaderReset() {
    if (!resetHeaderBtn) return;
    if (rejectedCount > 0) {
      resetHeaderBtn.textContent = tr("Przywróć odrzucone (:count)", "Restore dismissed (:count)", {
        count: rejectedCount,
      });
      resetHeaderBtn.hidden = false;
    } else {
      resetHeaderBtn.hidden = true;
    }
  }

  function updateUndoBar() {
    if (!lastDismissed) {
      undoBar.hidden = true;
      undoText.textContent = "";
      return;
    }
    undoText.textContent = tr("Ukryto film „:title”.", 'Hidden ":title".', { title: lastDismissed.title });
    undoBar.hidden = false;
  }

  function createCard(item) {
    const card = template.content.firstElementChild.cloneNode(true);
    const posterLink = card.querySelector("[data-rec-poster-link]");
    const posterImg = card.querySelector("[data-poster]");
    const posterFallback = card.querySelector("[data-poster-fallback]");
    const dismissBtn = card.querySelector("[data-rec-dismiss]");
    const watchlistBtn = card.querySelector("[data-watchlist-toggle]");
    const matchEl = card.querySelector("[data-rec-match]");
    const titleLink = card.querySelector("[data-rec-title]");
    const metaEl = card.querySelector("[data-rec-meta]");
    const reasonEl = card.querySelector("[data-rec-reason]");
    const detailsLink = card.querySelector("[data-rec-details]");
    const ratingRow = card.querySelector("[data-card-rating-row]");
    const ratingValue = card.querySelector("[data-card-rating-value]");
    const quickRateBtn = card.querySelector("[data-quick-rate-btn]");
    const quickRateLabel = quickRateBtn?.querySelector("[data-quick-rate-label]");

    card.dataset.movieCardId = String(item.id);
    posterLink.href = item.detailsUrl;
    titleLink.href = item.detailsUrl;
    titleLink.textContent = item.title;
    detailsLink.href = item.detailsUrl;
    detailsLink.setAttribute("aria-label", tr("Pokaż film: :title", "View movie: :title", { title: item.title }));

    const sessionEntry = savedRatings.get(item.id) ?? null;
    const savedNumeric = sessionEntry ? sessionEntry.rating : parseUserRating(item.user_rating);
    const savedFormatted = sessionEntry
      ? sessionEntry.formattedRating
      : (savedNumeric !== null
        ? (typeof item.formatted_user_rating === "string" && item.formatted_user_rating
          ? item.formatted_user_rating
          : ratingFormat.format(savedNumeric))
        : null);

    if (savedNumeric !== null && savedFormatted !== null && ratingRow && ratingValue) {
      ratingValue.textContent = `${savedFormatted} / 10`;
      ratingRow.hidden = false;
    }

    if (quickRateBtn) {
      quickRateBtn.dataset.movieId = String(item.id);
      quickRateBtn.dataset.movieTitle = item.title;
      if (savedNumeric !== null) {
        quickRateBtn.dataset.userRating = savedNumeric.toFixed(1);
        if (quickRateLabel) {
          quickRateLabel.textContent = tr("Zmień ocenę", "Edit rating");
        }
        quickRateBtn.setAttribute("aria-label", tr("Zmień ocenę filmu: :title", "Edit rating for: :title", { title: item.title }));
      } else {
        quickRateBtn.dataset.userRating = "";
        if (quickRateLabel) {
          quickRateLabel.textContent = tr("Oceń film", "Rate movie");
        }
        quickRateBtn.setAttribute("aria-label", tr("Oceń film: :title", "Rate movie: :title", { title: item.title }));
      }
    }

    if (item.match) {
      matchEl.textContent = item.match;
      matchEl.hidden = false;
    }
    if (item.meta) {
      metaEl.textContent = item.meta;
      metaEl.hidden = false;
    }
    if (item.reason) {
      reasonEl.textContent = item.reason;
      reasonEl.hidden = false;
    }

    if (watchlistBtn) {
      const saved = Boolean(item.inWatchlist);
      watchlistBtn.dataset.movieId = String(item.id);
      watchlistBtn.dataset.movieTitle = item.title;
      watchlistBtn.dataset.inWatchlist = saved ? "1" : "0";
      watchlistBtn.setAttribute("aria-pressed", saved ? "true" : "false");
      const actionLabel = saved
        ? tr("Usuń z listy do obejrzenia", "Remove from watchlist")
        : tr("Dodaj do listy do obejrzenia", "Add to watchlist");
      watchlistBtn.title = actionLabel;
      watchlistBtn.setAttribute("aria-label", `${actionLabel}: ${item.title}`);
      const iconUse = watchlistBtn.querySelector("svg use");
      if (iconUse) {
        iconUse.setAttribute("href", saved ? "#icon-bookmark-filled" : "#icon-bookmark");
      }
    }

    dismissBtn.setAttribute("aria-label", tr("Nie interesuje mnie: :title", "Not interested: :title", { title: item.title }));
    dismissBtn.addEventListener("click", () => handleDismiss(item, dismissBtn));

    if (typeof showMoviePoster === "function") {
      showMoviePoster(posterImg, posterFallback, item.poster);
    } else if (item.poster) {
      posterImg.src = item.poster;
      posterImg.hidden = false;
      posterFallback.hidden = true;
    }

    return card;
  }

  function render() {
    updateHeaderReset();
    updateUndoBar();

    if (items.length === 0) {
      grid.replaceChildren();
      showState("empty");
      return;
    }

    const shownCount = Math.min(isPreview ? pageSize : visibleCount, items.length);
    const fragment = document.createDocumentFragment();
    for (let i = 0; i < shownCount; i += 1) {
      fragment.append(createCard(items[i]));
    }

    grid.replaceChildren(fragment);
    statePanel.hidden = true;
    grid.hidden = false;

    if (footer && !isPreview) {
      footer.hidden = false;
      const remaining = items.length - shownCount;
      if (countEl) {
        countEl.textContent = tr(
          "Pokazano :shown z :total polecanych filmów",
          "Showing :shown of :total recommended movies",
          { shown: shownCount, total: items.length },
        );
      }
      if (moreBtn) {
        if (remaining > 0) {
          const nextStep = Math.min(pageSize, remaining);
          moreBtn.textContent = tr("Pokaż więcej polecanych (+:step)", "Show more recommendations (+:step)", {
            step: nextStep,
          });
          moreBtn.hidden = false;
        } else {
          moreBtn.hidden = true;
        }
      }
      if (collapseBtn) {
        collapseBtn.hidden = shownCount <= pageSize;
      }
    }

    statusEl.textContent = tr("Wyświetlono :count polecanych filmów.", "Displayed :count recommended movies.", {
      count: shownCount,
    });
  }

  function setBusy(nextBusy) {
    busy = nextBusy;
    grid.setAttribute("aria-busy", String(nextBusy));
    if (resetHeaderBtn) resetHeaderBtn.disabled = nextBusy;
    resetStateBtn.disabled = nextBusy;
    retryBtn.disabled = nextBusy;
    undoBtn.disabled = nextBusy;
    if (moreBtn) moreBtn.disabled = nextBusy;
    if (collapseBtn) collapseBtn.disabled = nextBusy;
    for (const btn of grid.querySelectorAll("[data-rec-dismiss]")) {
      btn.disabled = nextBusy;
    }
  }

  function applyPayload(data) {
    const rawList = Array.isArray(data.recommendations)
      ? data.recommendations
      : (data.recommendation ? [data.recommendation] : []);
    items = rawList.map(mapRecommendation).filter(Boolean);
    if (typeof data.rejected_count === "number" && data.rejected_count >= 0) {
      rejectedCount = data.rejected_count;
    }
  }

  async function requestJson(url, init) {
    const response = await fetch(url, init);
    if (response.status === 401) {
      location.reload();
      return null;
    }
    const data = await response.json().catch(() => null);
    if (!response.ok || !data || data.ok !== true) {
      throw new Error(data?.error || tr("Nie udało się pobrać danych.", "Could not load data."));
    }
    return data;
  }

  async function loadRecommendations({ silent = false } = {}) {
    if (busy) return;
    errorEl.textContent = "";
    setBusy(true);
    if (!silent) {
      showState("loading");
    }

    try {
      const data = await requestJson(`api/recommendation.php?limit=${encodeURIComponent(String(fetchLimit))}`, {
        method: "GET",
        headers: {
          Accept: "application/json",
          "X-Requested-With": "XMLHttpRequest",
        },
      });
      if (!data) return;
      applyPayload(data);
      render();
    } catch (error) {
      if (items.length > 0) {
        errorEl.textContent = error.message || tr("Nie udało się odświeżyć polecanych filmów.", "Could not refresh recommended movies.");
      } else {
        showState("error");
      }
    } finally {
      setBusy(false);
    }
  }

  async function postRejectAction(fields) {
    const formData = new FormData();
    formData.set("csrf_token", csrfToken);
    formData.set("limit", String(fetchLimit));
    for (const [key, value] of Object.entries(fields)) {
      formData.set(key, String(value));
    }

    return requestJson("api/reject_movie.php", {
      method: "POST",
      body: formData,
      headers: {
        Accept: "application/json",
        "X-Requested-With": "XMLHttpRequest",
      },
    });
  }

  async function handleDismiss(item, button) {
    if (busy) return;
    errorEl.textContent = "";
    setBusy(true);
    try {
      const data = await postRejectAction({ action: "reject", movie_id: item.id });
      if (!data) return;
      lastDismissed = { id: item.id, title: item.title };
      applyPayload(data);
      render();
    } catch (error) {
      errorEl.textContent = error.message || tr("Nie udało się ukryć propozycji. Spróbuj ponownie.", "Could not hide the recommendation. Please try again.");
      button?.focus({ preventScroll: true });
    } finally {
      setBusy(false);
    }
  }

  async function handleUndo() {
    if (busy || !lastDismissed) return;
    const movieToRestore = lastDismissed;
    errorEl.textContent = "";
    setBusy(true);
    try {
      const data = await postRejectAction({ action: "unreject", movie_id: movieToRestore.id });
      if (!data) return;
      lastDismissed = null;
      applyPayload(data);
      render();
      statusEl.textContent = tr("Przywrócono film :title.", 'Restored ":title".', {
        title: movieToRestore.title,
      });
    } catch (error) {
      errorEl.textContent = error.message || tr("Nie udało się cofnąć odrzucenia. Spróbuj ponownie.", "Could not undo dismissal. Please try again.");
    } finally {
      setBusy(false);
    }
  }

  async function handleReset() {
    if (busy) return;
    errorEl.textContent = "";
    setBusy(true);
    try {
      const data = await postRejectAction({ action: "reset" });
      if (!data) return;
      lastDismissed = null;
      rejectedCount = 0;
      applyPayload(data);
      render();
      statusEl.textContent = tr("Przywrócono odrzucone propozycje.", "Restored dismissed recommendations.");
    } catch (error) {
      errorEl.textContent = error.message || tr("Nie udało się przywrócić odrzuconych propozycji.", "Could not restore dismissed recommendations.");
    } finally {
      setBusy(false);
    }
  }

  if (moreBtn) {
    moreBtn.addEventListener("click", () => {
      if (busy) return;
      const previousCount = Math.min(visibleCount, items.length);
      visibleCount = Math.min(items.length, visibleCount + pageSize);
      saveVisibleCount(visibleCount);
      render();
      const firstNewCard = grid.children[previousCount];
      firstNewCard?.querySelector("[data-rec-title]")?.focus({ preventScroll: true });
    });
  }

  if (collapseBtn) {
    collapseBtn.addEventListener("click", () => {
      if (busy) return;
      visibleCount = pageSize;
      saveVisibleCount(visibleCount);
      render();
      root.scrollIntoView({ behavior: "smooth", block: "start" });
    });
  }

  undoBtn.addEventListener("click", handleUndo);
  resetHeaderBtn?.addEventListener("click", handleReset);
  resetStateBtn.addEventListener("click", handleReset);
  retryBtn.addEventListener("click", () => loadRecommendations());

  window.addEventListener("moviematch:rating-saved", (event) => {
    const detail = event?.detail;
    if (!detail) return;
    const movieId = Number.parseInt(String(detail.movieId ?? ""), 10);
    const rating = parseUserRating(detail.rating);
    if (!Number.isInteger(movieId) || movieId <= 0 || rating === null) return;

    const formattedRating = typeof detail.formattedRating === "string" && detail.formattedRating
      ? detail.formattedRating
      : ratingFormat.format(rating);

    savedRatings.set(movieId, { rating, formattedRating });
    for (const item of items) {
      if (item.id === movieId) {
        item.user_rating = rating;
        item.formatted_user_rating = formattedRating;
      }
    }
  });

  window.addEventListener("pageshow", (event) => {
    if (event.persisted) {
      loadRecommendations({ silent: items.length > 0 });
    }
  });

  loadRecommendations();
})();
