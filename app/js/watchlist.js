(() => {
  const root = document.querySelector("#watchlist-root");
  const configEl = document.querySelector("#watchlist-config");
  if (!root || !configEl) return;

  let config;
  try {
    config = JSON.parse(configEl.textContent || "{}");
  } catch {
    return;
  }

  const csrfToken = typeof config.csrfToken === "string" ? config.csrfToken : "";
  let items = Array.isArray(config.items) ? [...config.items] : [];
  let onlyUnrated = Boolean(config.onlyUnrated);
  let lastRemoved = null;
  let busy = false;

  const gridEl = document.querySelector("#watchlist-grid");
  const emptyEl = document.querySelector("#watchlist-empty");
  const emptyTitleEl = document.querySelector("#watchlist-empty-title");
  const emptyDescEl = document.querySelector("#watchlist-empty-desc");
  const sortSelect = document.querySelector("#watchlist-sort");
  const filterAllBtn = document.querySelector("#watchlist-filter-all");
  const filterUnratedBtn = document.querySelector("#watchlist-filter-unrated");
  const noticeEl = document.querySelector("#watchlist-notice");
  const errorEl = document.querySelector("#watchlist-error");
  const undoBar = document.querySelector("#watchlist-undo");
  const undoText = document.querySelector("#watchlist-undo-text");
  const undoBtn = document.querySelector("#watchlist-undo-btn");

  const statTotalEl = document.querySelector("#watchlist-stat-total");
  const statUnratedEl = document.querySelector("#watchlist-stat-unrated");
  const statRatedEl = document.querySelector("#watchlist-stat-rated");

  const ratingFmt = new Intl.NumberFormat("pl-PL", { minimumFractionDigits: 1, maximumFractionDigits: 1 });

  function showNotice(msg) {
    if (errorEl) errorEl.textContent = "";
    if (noticeEl) noticeEl.textContent = msg || "";
  }

  function showError(msg) {
    if (noticeEl) noticeEl.textContent = "";
    if (errorEl) errorEl.textContent = msg || "";
  }

  function updateUndoBar() {
    if (!undoBar || !undoText) return;
    if (!lastRemoved) {
      undoBar.hidden = true;
      undoText.textContent = "";
      return;
    }
    undoText.textContent = `Usunięto film „${lastRemoved.title}” z listy do obejrzenia.`;
    undoBar.hidden = false;
  }

  function updateStats() {
    const total = items.length;
    const rated = items.filter((m) => m.user_rating !== null && m.user_rating !== undefined).length;
    const unrated = total - rated;
    if (statTotalEl) statTotalEl.textContent = String(total);
    if (statUnratedEl) statUnratedEl.textContent = String(unrated);
    if (statRatedEl) statRatedEl.textContent = String(rated);
  }

  function updateFilterStyles() {
    if (filterAllBtn) {
      filterAllBtn.classList.toggle("action-primary", !onlyUnrated);
      filterAllBtn.classList.toggle("action-outline", onlyUnrated);
    }
    if (filterUnratedBtn) {
      filterUnratedBtn.classList.toggle("action-primary", onlyUnrated);
      filterUnratedBtn.classList.toggle("action-outline", !onlyUnrated);
    }
  }

  function getFilteredAndSorted() {
    const sortVal = sortSelect?.value || "date_desc";
    const base = onlyUnrated
      ? items.filter((m) => m.user_rating === null || m.user_rating === undefined)
      : [...items];

    return base.sort((a, b) => {
      if (sortVal === "date_asc") {
        const da = a.added_at ? Date.parse(a.added_at) : 0;
        const db = b.added_at ? Date.parse(b.added_at) : 0;
        return da - db || String(a.title || "").localeCompare(String(b.title || ""), "pl");
      }
      if (sortVal === "title_asc") {
        return String(a.title || "").localeCompare(String(b.title || ""), "pl");
      }
      if (sortVal === "year_desc") {
        const ya = Number(a.release_year || 0);
        const yb = Number(b.release_year || 0);
        return yb - ya || String(a.title || "").localeCompare(String(b.title || ""), "pl");
      }
      if (sortVal === "rating_desc") {
        const ra = Number(a.vote_average || 0);
        const rb = Number(b.vote_average || 0);
        return rb - ra || Number(b.vote_count || 0) - Number(a.vote_count || 0);
      }
      const da = a.added_at ? Date.parse(a.added_at) : 0;
      const db = b.added_at ? Date.parse(b.added_at) : 0;
      return db - da || String(a.title || "").localeCompare(String(b.title || ""), "pl");
    });
  }

  function createSvgIcon(href, cls) {
    const svg = document.createElementNS("http://www.w3.org/2000/svg", "svg");
    svg.setAttribute("class", cls);
    svg.setAttribute("aria-hidden", "true");
    const use = document.createElementNS("http://www.w3.org/2000/svg", "use");
    use.setAttribute("href", href);
    svg.append(use);
    return svg;
  }

  function buildCard(movie) {
    const detailsUrl = `movie.php?id=${encodeURIComponent(String(movie.id))}`;
    const li = document.createElement("li");
    li.className = "card-surface flex min-w-0 flex-col overflow-hidden rounded-[0.875rem] lg:rounded-2xl";
    li.dataset.movieCardId = String(movie.id);
    li.dataset.watchlistCard = String(movie.id);

    const mediaWrap = document.createElement("div");
    mediaWrap.className = "relative aspect-[2/3] w-full shrink-0 overflow-hidden bg-linear-to-br from-raised to-page";

    const posterLink = document.createElement("a");
    posterLink.href = detailsUrl;
    posterLink.tabIndex = -1;
    posterLink.setAttribute("aria-hidden", "true");
    posterLink.className = "relative grid size-full place-items-center";

    const fallback = document.createElement("div");
    fallback.className = "grid justify-items-center gap-2 text-sm text-muted";
    fallback.append(createSvgIcon("#icon-film", "icon size-8 text-accent"), "Brak plakatu");

    const img = document.createElement("img");
    img.alt = "";
    img.width = 300;
    img.height = 450;
    img.loading = "lazy";
    img.decoding = "async";
    img.className = "movie-poster";
    if (typeof showMoviePoster === "function") {
      showMoviePoster(img, fallback, movie.poster || null);
    } else if (movie.poster) {
      img.src = movie.poster;
      fallback.hidden = true;
    } else {
      img.hidden = true;
    }

    posterLink.append(fallback, img);

    const removeBtn = document.createElement("button");
    removeBtn.type = "button";
    removeBtn.className = "rec-dismiss-btn";
    removeBtn.title = "Usuń z listy do obejrzenia";
    removeBtn.setAttribute("aria-label", `Usuń z listy do obejrzenia: ${movie.title}`);
    removeBtn.append(createSvgIcon("#icon-close", "icon size-4"));
    removeBtn.addEventListener("click", () => handleRemove(movie, removeBtn));

    mediaWrap.append(posterLink, removeBtn);

    const body = document.createElement("div");
    body.className = "flex flex-1 flex-col p-2.5 sm:p-3 lg:p-3.5";

    if (movie.vote_average_formatted && Number(movie.vote_count || 0) > 0) {
      const tmdbP = document.createElement("p");
      tmdbP.className = "text-xs font-semibold text-accent";
      tmdbP.textContent = `TMDB ★ ${movie.vote_average_formatted}`;
      body.append(tmdbP);
    }

    const h2 = document.createElement("h2");
    h2.className = "mt-0.5 text-base leading-tight font-bold tracking-[-0.018em] wrap-anywhere sm:text-[1.125rem] lg:text-[1.1875rem]";
    const titleA = document.createElement("a");
    titleA.href = detailsUrl;
    titleA.className = "hover:underline";
    titleA.textContent = String(movie.title || "");
    h2.append(titleA);
    body.append(h2);

    if (movie.meta) {
      const metaP = document.createElement("p");
      metaP.className = "mt-1 text-xs leading-5 text-muted sm:text-sm";
      metaP.textContent = String(movie.meta);
      body.append(metaP);
    }

    const hasRating = movie.user_rating !== null && movie.user_rating !== undefined;
    const ratingRow = document.createElement("p");
    ratingRow.className = "mt-1.5 text-xs text-muted sm:text-sm lg:mt-2.5";
    ratingRow.dataset.cardRatingRow = "";
    ratingRow.hidden = !hasRating;
    ratingRow.append("Twoja ocena ");
    const ratingStrong = document.createElement("strong");
    ratingStrong.className = "ml-1 font-bold text-match";
    ratingStrong.dataset.cardRatingValue = "";
    ratingStrong.textContent = hasRating ? `${ratingFmt.format(Number(movie.user_rating))} / 10` : "";
    ratingRow.append(ratingStrong);
    body.append(ratingRow);

    const actions = document.createElement("div");
    actions.className = "mt-auto grid gap-2 pt-2.5 lg:pt-3.5";

    const detailsA = document.createElement("a");
    detailsA.href = detailsUrl;
    detailsA.className = "action action-primary w-full text-sm";
    detailsA.textContent = "Pokaż film";

    const rateBtn = document.createElement("button");
    rateBtn.type = "button";
    rateBtn.className = "action action-outline w-full text-sm";
    rateBtn.dataset.quickRateBtn = "";
    rateBtn.dataset.movieId = String(movie.id);
    rateBtn.dataset.movieTitle = String(movie.title || "");
    rateBtn.dataset.userRating = hasRating ? Number(movie.user_rating).toFixed(1) : "";
    rateBtn.setAttribute("aria-label", `${hasRating ? "Zmień ocenę filmu: " : "Oceń film: "}${movie.title}`);
    const rateLabel = document.createElement("span");
    rateLabel.dataset.quickRateLabel = "";
    rateLabel.textContent = hasRating ? "Zmień ocenę" : "Oceń film";
    rateBtn.append(createSvgIcon("#icon-star", "icon size-4 text-accent"), rateLabel);

    actions.append(detailsA, rateBtn);
    body.append(actions);

    li.append(mediaWrap, body);
    return li;
  }

  function render() {
    updateStats();
    updateFilterStyles();
    updateUndoBar();

    const visible = getFilteredAndSorted();
    if (!gridEl || !emptyEl) return;

    if (visible.length === 0) {
      gridEl.replaceChildren();
      gridEl.hidden = true;
      emptyEl.hidden = false;
      if (onlyUnrated && items.length > 0) {
        if (emptyTitleEl) emptyTitleEl.textContent = "Wszystkie filmy na liście zostały już ocenione";
        if (emptyDescEl) emptyDescEl.textContent = "Przełącz filtr na „Wszystkie”, aby zobaczyć całą swoją listę, lub dodaj nowe tytuły z katalogu.";
      } else {
        if (emptyTitleEl) emptyTitleEl.textContent = "Twoja lista do obejrzenia jest pusta";
        if (emptyDescEl) emptyDescEl.textContent = "Kliknij ikonę zakładki na dowolnej karcie filmu lub na stronie szczegółów, aby zapisać go na później.";
      }
      return;
    }

    const fragment = document.createDocumentFragment();
    for (const movie of visible) {
      fragment.append(buildCard(movie));
    }
    gridEl.replaceChildren(fragment);
    emptyEl.hidden = true;
    gridEl.hidden = false;
  }

  async function postWatchlist(action, movieId) {
    const response = await fetch("api/watchlist.php", {
      method: "POST",
      headers: {
        "Content-Type": "application/json",
        Accept: "application/json",
        "X-Requested-With": "XMLHttpRequest",
        "X-CSRF-Token": csrfToken,
      },
      body: JSON.stringify({
        csrf_token: csrfToken,
        action,
        movie_id: Number(movieId),
      }),
    });

    const data = await response.json().catch(() => null);
    if (response.status === 401) {
      location.assign(data?.login_url || "login.php?next=watchlist.php");
      return null;
    }
    if (!response.ok || !data?.ok) {
      throw new Error(data?.error || "Nie udało się zaktualizować listy do obejrzenia.");
    }
    return data;
  }

  async function handleRemove(movie, btn) {
    if (busy) return;
    busy = true;
    if (btn) btn.disabled = true;
    showError("");

    try {
      const data = await postWatchlist("remove", movie.id);
      if (!data) return;
      lastRemoved = movie;
      items = items.filter((m) => Number(m.id) !== Number(movie.id));
      render();
    } catch (error) {
      showError(error instanceof Error ? error.message : "Nie udało się usunąć filmu z listy.");
      if (btn) btn.disabled = false;
    } finally {
      busy = false;
    }
  }

  async function handleUndo() {
    if (busy || !lastRemoved) return;
    const movieToRestore = lastRemoved;
    busy = true;
    if (undoBtn) undoBtn.disabled = true;
    showError("");

    try {
      const data = await postWatchlist("add", movieToRestore.id);
      if (!data) return;
      if (!items.some((m) => Number(m.id) === Number(movieToRestore.id))) {
        items.unshift(movieToRestore);
      }
      lastRemoved = null;
      showNotice(`Przywrócono film „${movieToRestore.title}” na listę.`);
      render();
    } catch (error) {
      showError(error instanceof Error ? error.message : "Nie udało się przywrócić filmu.");
    } finally {
      busy = false;
      if (undoBtn) undoBtn.disabled = false;
    }
  }

  // Synchronizacja po szybkiej ocenie filmu z quick-rating.js
  document.addEventListener("moviematch:rating-saved", (event) => {
    const detail = event.detail || {};
    const mid = Number(detail.movieId);
    const rating = Number(detail.rating);
    if (!mid || !Number.isFinite(rating)) return;
    const target = items.find((m) => Number(m.id) === mid);
    if (target) {
      target.user_rating = rating;
      render();
    }
  });

  if (sortSelect) {
    sortSelect.addEventListener("change", () => render());
  }

  if (filterAllBtn) {
    filterAllBtn.addEventListener("click", (event) => {
      event.preventDefault();
      onlyUnrated = false;
      render();
    });
  }

  if (filterUnratedBtn) {
    filterUnratedBtn.addEventListener("click", (event) => {
      event.preventDefault();
      onlyUnrated = true;
      render();
    });
  }

  if (undoBtn) {
    undoBtn.addEventListener("click", handleUndo);
  }

  render();
})();
