(() => {
  const root = document.querySelector("#daily-game");
  const configEl = document.querySelector("#daily-game-config");
  if (!root || !configEl) {
    return;
  }

  let config;
  try {
    config = JSON.parse(configEl.textContent || "{}");
  } catch {
    return;
  }

  const apiUrl = typeof config.apiUrl === "string" && config.apiUrl ? config.apiUrl : "api/daily_game.php";
  const csrfToken = typeof config.csrfToken === "string" ? config.csrfToken : "";

  const puzzleBadge = document.querySelector("#game-puzzle-badge");
  const metricsBar = document.querySelector("#game-metrics");
  const attemptsEl = document.querySelector("#game-attempts");
  const hintsEl = document.querySelector("#game-hints");
  const bestWrap = document.querySelector("#game-best-wrap");
  const bestEl = document.querySelector("#game-best");
  const playActions = document.querySelector("#game-play-actions");
  const hintBtn = document.querySelector("#game-hint-btn");
  const giveUpOpenBtn = document.querySelector("#game-giveup-open");
  const giveUpConfirmBtn = document.querySelector("#game-giveup-confirm");
  const rulesOpenBtn = document.querySelector("#game-rules-open");
  const rulesDialog = document.querySelector("#game-rules-dialog");
  const giveUpDialog = document.querySelector("#game-giveup-dialog");

  const errorEl = document.querySelector("#game-error");
  const noticeEl = document.querySelector("#game-notice");
  const loadingEl = document.querySelector("#game-loading");

  const inputSection = document.querySelector("#game-input-section");
  const input = document.querySelector("#game-guess-input");
  const dropdown = document.querySelector("#game-search-dropdown");

  const solutionCard = document.querySelector("#game-solution-card");
  const solutionHeading = document.querySelector("#game-solution-heading");
  const countdownEl = document.querySelector("#game-countdown");
  const solutionPoster = document.querySelector("#game-solution-poster");
  const solutionPosterFallback = document.querySelector("#game-solution-poster-fallback");
  const solutionTitle = document.querySelector("#game-solution-title");
  const solutionMeta = document.querySelector("#game-solution-meta");
  const solutionDirector = document.querySelector("#game-solution-director");
  const solutionOverview = document.querySelector("#game-solution-overview");
  const solutionLink = document.querySelector("#game-solution-link");
  const shareBtn = document.querySelector("#game-share-btn");
  const closestDetails = document.querySelector("#game-closest-details");
  const closestList = document.querySelector("#game-closest-list");

  const latestSection = document.querySelector("#game-latest-section");
  const latestLabel = document.querySelector("#game-latest-label");
  const latestSlot = document.querySelector("#game-latest-slot");

  const guessesSection = document.querySelector("#game-guesses-section");
  const totalHintEl = document.querySelector("#game-total-hint");
  const guessesList = document.querySelector("#game-guesses-list");

  const statsSection = document.querySelector("#game-stats-section");
  const statPlayed = document.querySelector("#stat-played");
  const statWon = document.querySelector("#stat-won");
  const statStreak = document.querySelector("#stat-streak");
  const statBestStreak = document.querySelector("#stat-best-streak");

  let state = null;
  let busy = false;
  let searchTimer = null;
  let searchController = null;
  let suggestions = [];
  let activeOptionIndex = -1;
  let countdownTimer = null;

  function rankTier(rank) {
    if (rank === 1) return "exact";
    if (rank <= 300) return "hot";
    if (rank <= 1500) return "warm";
    return "cold";
  }

  function heatWidthPercent(rank, total) {
    if (rank <= 1) return 100;
    const maxRank = Math.max(2, total || 8243);
    const ratio = 1 - Math.log(rank) / Math.log(maxRank);
    return Math.round(Math.max(5, Math.min(98, 5 + ratio * 93)));
  }

  function formatDatePl(isoDate) {
    if (typeof isoDate !== "string" || !/^\d{4}-\d{2}-\d{2}$/.test(isoDate)) return isoDate || "";
    const [year, month, day] = isoDate.split("-");
    return `${day}.${month}.${year}`;
  }

  function setBusy(nextBusy) {
    busy = nextBusy;
    if (hintBtn) hintBtn.disabled = nextBusy;
    if (giveUpOpenBtn) giveUpOpenBtn.disabled = nextBusy;
    if (giveUpConfirmBtn) giveUpConfirmBtn.disabled = nextBusy;
    if (input) input.disabled = nextBusy;
  }

  function buildGuessRow(item, totalMovies, { highlight = false, linkTitle = false } = {}) {
    const tier = rankTier(item.rank);
    const widthPct = heatWidthPercent(item.rank, totalMovies);

    const row = document.createElement("div");
    row.className = "game-guess-row";
    row.dataset.tier = tier;
    if (highlight) row.dataset.latest = "true";

    const fill = document.createElement("span");
    fill.className = "game-heat-fill";
    fill.style.setProperty("--heat-width", `${widthPct}%`);
    fill.setAttribute("aria-hidden", "true");

    const left = document.createElement("div");
    left.className = "relative z-10 flex min-w-0 items-center gap-2.5";

    const thumbWrap = document.createElement("div");
    thumbWrap.className = "relative grid h-11 w-[1.875rem] shrink-0 place-items-center overflow-hidden rounded-md bg-raised";
    const thumbFallback = document.createElement("span");
    thumbFallback.className = "text-[0.625rem] text-muted";
    thumbFallback.textContent = "🎬";
    thumbWrap.append(thumbFallback);

    if (item.poster) {
      const img = document.createElement("img");
      img.src = item.poster;
      img.alt = "";
      img.width = 30;
      img.height = 44;
      img.loading = "lazy";
      img.decoding = "async";
      img.className = "movie-poster";
      img.addEventListener("load", () => { thumbFallback.hidden = true; });
      img.addEventListener("error", () => { img.hidden = true; });
      thumbWrap.append(img);
    }

    const titleWrap = document.createElement("div");
    titleWrap.className = "min-w-0";

    const titleLine = document.createElement("div");
    titleLine.className = "flex flex-wrap items-center gap-1.5";

    if (linkTitle && item.details_url) {
      const link = document.createElement("a");
      link.href = item.details_url;
      link.className = "font-semibold text-ink hover:underline wrap-anywhere";
      link.textContent = item.title;
      titleLine.append(link);
    } else {
      const titleSpan = document.createElement("span");
      titleSpan.className = "font-semibold text-ink wrap-anywhere";
      titleSpan.textContent = item.title;
      titleLine.append(titleSpan);
    }

    if (item.release_year) {
      const yearSpan = document.createElement("span");
      yearSpan.className = "text-xs text-muted";
      yearSpan.textContent = `(${item.release_year})`;
      titleLine.append(yearSpan);
    }

    if (item.is_hint) {
      const hintBadge = document.createElement("span");
      hintBadge.className = "rounded-full border border-accent/40 bg-selected px-2 py-0.5 text-[0.6875rem] font-semibold text-focus";
      hintBadge.textContent = "Podpowiedź";
      titleLine.append(hintBadge);
    }

    titleWrap.append(titleLine);
    left.append(thumbWrap, titleWrap);

    const badge = document.createElement("span");
    badge.className = "game-rank-badge";
    badge.textContent = item.rank === 1 ? "#1 ★" : `#${item.rank}`;

    row.append(fill, left, badge);
    return row;
  }

  function updateCountdown() {
    if (!countdownEl) return;
    const now = new Date();
    const parts = new Intl.DateTimeFormat("en-GB", {
      timeZone: "Europe/Warsaw",
      hour: "2-digit",
      minute: "2-digit",
      second: "2-digit",
      hourCycle: "h23",
    }).formatToParts(now);

    const h = Number(parts.find((p) => p.type === "hour")?.value ?? 0) % 24;
    const m = Number(parts.find((p) => p.type === "minute")?.value ?? 0);
    const s = Number(parts.find((p) => p.type === "second")?.value ?? 0);
    let remainingSec = Math.max(0, 24 * 3600 - (h * 3600 + m * 60 + s));
    if (remainingSec >= 86400) {
      remainingSec = 0;
    }

    const rh = String(Math.floor(remainingSec / 3600)).padStart(2, "0");
    const rm = String(Math.floor((remainingSec % 3600) / 60)).padStart(2, "0");
    const rs = String(remainingSec % 60).padStart(2, "0");
    countdownEl.textContent = `Następny film za ${rh}:${rm}:${rs}`;
  }

  function buildShareText(currentState) {
    const guesses = Array.isArray(currentState.guesses) ? currentState.guesses : [];
    let green = 0;
    let yellow = 0;
    let red = 0;
    for (const g of guesses) {
      if (g.rank <= 300) green += 1;
      else if (g.rank <= 1500) yellow += 1;
      else red += 1;
    }

    const header = `🎬 MovieMatch — Film dnia #${currentState.puzzle_number}`;
    const resultLine = currentState.status === "won"
      ? `Odgadnięto w ${currentState.attempts_count} próbach${currentState.hints_count > 0 ? ` (${currentState.hints_count} podpow.)` : ""}!`
      : `Poddano po ${currentState.attempts_count} próbach (najlepszy: ${currentState.best_rank ? `#${currentState.best_rank}` : "—"}).`;

    const barsLine = `🟩 ${green}   🟨 ${yellow}   🟥 ${red}`;
    return `${header}\n${resultLine}\n${barsLine}`;
  }

  function renderState(nextState) {
    state = nextState;
    loadingEl.hidden = true;
    metricsBar.hidden = false;

    puzzleBadge.textContent = `#${state.puzzle_number} · ${formatDatePl(state.puzzle_date)}`;
    puzzleBadge.hidden = false;

    attemptsEl.textContent = String(state.attempts_count ?? 0);
    hintsEl.textContent = String(state.hints_count ?? 0);

    if (typeof state.best_rank === "number" && state.best_rank > 0) {
      bestEl.textContent = `#${state.best_rank}`;
      bestWrap.hidden = false;
    } else {
      bestWrap.hidden = true;
    }

    const isPlaying = state.status === "playing";
    playActions.hidden = !isPlaying;
    inputSection.hidden = !isPlaying;

    if (!state.ml_available && isPlaying) {
      errorEl.textContent = "Mikroserwis ML jest chwilowo niedostępny — sprawdzanie strzałów wymaga włączonego silnika wektorowego.";
    }

    // Ostatni strzał
    if (state.last_guess) {
      latestLabel.textContent = state.already_guessed
        ? "Ten film był już sprawdzony"
        : (state.last_guess.is_hint ? "Otrzymana podpowiedź" : "Ostatni strzał");
      latestSlot.replaceChildren(
        buildGuessRow(state.last_guess, state.total_movies, { highlight: true, linkTitle: !isPlaying }),
      );
      latestSection.hidden = false;
    } else {
      latestSection.hidden = true;
      latestSlot.replaceChildren();
    }

    // Lista wszystkich strzałów posortowana od najbliższego
    const guesses = Array.isArray(state.guesses) ? state.guesses : [];
    if (guesses.length > 0) {
      totalHintEl.textContent = `Baza: ${Number(state.total_movies || 8243).toLocaleString("pl-PL")} filmów`;
      const fragment = document.createDocumentFragment();
      for (const guess of guesses) {
        const li = document.createElement("li");
        const isLatest = state.last_guess && state.last_guess.movie_id === guess.movie_id;
        li.append(buildGuessRow(guess, state.total_movies, { highlight: isLatest, linkTitle: !isPlaying }));
        fragment.append(li);
      }
      guessesList.replaceChildren(fragment);
      guessesSection.hidden = false;
    } else {
      guessesList.replaceChildren();
      guessesSection.hidden = true;
    }

    // Karta wygranej / poddania
    if (!isPlaying && state.solution) {
      const sol = state.solution;
      solutionHeading.textContent = state.status === "won"
        ? `Brawo! Odgadłeś w ${state.attempts_count} próbach!`
        : "Tajny film dnia to:";
      solutionHeading.classList.toggle("text-match", state.status === "won");
      solutionTitle.textContent = sol.title;
      solutionMeta.textContent = sol.meta || "";
      solutionMeta.hidden = !sol.meta;

      if (sol.director) {
        solutionDirector.textContent = `Reżyseria: ${sol.director}`;
        solutionDirector.hidden = false;
      } else {
        solutionDirector.hidden = true;
      }

      solutionOverview.textContent = sol.overview || "Brak opisu dla tego filmu.";
      solutionLink.href = sol.details_url || `movie.php?id=${sol.id}`;

      if (typeof showMoviePoster === "function") {
        showMoviePoster(solutionPoster, solutionPosterFallback, sol.poster);
      } else if (sol.poster) {
        solutionPoster.src = sol.poster;
        solutionPoster.hidden = false;
        solutionPosterFallback.hidden = true;
      }

      const closest = Array.isArray(state.closest_movies) ? state.closest_movies : [];
      if (closest.length > 0) {
        const closestFrag = document.createDocumentFragment();
        for (const c of closest) {
          const li = document.createElement("li");
          li.append(buildGuessRow(c, state.total_movies, { linkTitle: true }));
          closestFrag.append(li);
        }
        closestList.replaceChildren(closestFrag);
        closestDetails.hidden = false;
      } else {
        closestDetails.hidden = true;
      }

      solutionCard.hidden = false;
      updateCountdown();
      clearInterval(countdownTimer);
      countdownTimer = setInterval(updateCountdown, 1000);
    } else {
      solutionCard.hidden = true;
      clearInterval(countdownTimer);
    }

    // Statystyki (dla zalogowanych)
    if (state.stats) {
      statPlayed.textContent = String(state.stats.games_played ?? 0);
      statWon.textContent = String(state.stats.games_won ?? 0);
      statStreak.textContent = String(state.stats.current_streak ?? 0);
      statBestStreak.textContent = String(state.stats.best_streak ?? 0);
      statsSection.hidden = false;
    } else {
      statsSection.hidden = true;
    }
  }

  async function apiGet(params) {
    const url = new URL(apiUrl, location.href);
    for (const [k, v] of Object.entries(params)) {
      url.searchParams.set(k, String(v));
    }
    const response = await fetch(url, {
      method: "GET",
      headers: { Accept: "application/json", "X-Requested-With": "XMLHttpRequest" },
    });
    const data = await response.json().catch(() => null);
    if (!response.ok || !data || data.ok !== true) {
      throw new Error(data?.error || "Nie udało się połączyć z serwerem gry.");
    }
    return data;
  }

  async function apiPost(fields) {
    const body = new FormData();
    body.set("csrf_token", csrfToken);
    for (const [k, v] of Object.entries(fields)) {
      body.set(k, String(v));
    }
    const response = await fetch(apiUrl, {
      method: "POST",
      body,
      headers: { Accept: "application/json", "X-Requested-With": "XMLHttpRequest" },
    });
    const data = await response.json().catch(() => null);
    if (!response.ok || !data || data.ok !== true) {
      const err = new Error(data?.error || "Nie udało się zapisać ruchu. Spróbuj ponownie.");
      if (data && typeof data === "object" && typeof data.status === "string") {
        err.state = data;
      }
      throw err;
    }
    return data;
  }

  function closeDropdown() {
    clearTimeout(searchTimer);
    searchController?.abort();
    searchController = null;
    suggestions = [];
    activeOptionIndex = -1;
    dropdown.hidden = true;
    dropdown.replaceChildren();
    input.setAttribute("aria-expanded", "false");
    input.removeAttribute("aria-activedescendant");
  }

  function setActiveOption(nextIndex) {
    if (!suggestions.length) {
      activeOptionIndex = -1;
      input.removeAttribute("aria-activedescendant");
      return;
    }
    activeOptionIndex = (nextIndex + suggestions.length) % suggestions.length;
    suggestions.forEach((entry, idx) => {
      const selected = idx === activeOptionIndex;
      entry.option.setAttribute("aria-selected", String(selected));
      if (selected) {
        input.setAttribute("aria-activedescendant", entry.option.id);
        entry.option.scrollIntoView({ block: "nearest" });
      }
    });
  }

  function renderDropdown(movies) {
    dropdown.replaceChildren();
    activeOptionIndex = -1;
    input.removeAttribute("aria-activedescendant");

    if (!movies.length) {
      const emptyLi = document.createElement("li");
      emptyLi.className = "px-3.5 py-3 text-sm text-muted";
      emptyLi.textContent = "Nie znaleziono pasującego filmu.";
      dropdown.append(emptyLi);
      suggestions = [];
      dropdown.hidden = false;
      input.setAttribute("aria-expanded", "true");
      return;
    }

    suggestions = movies.map((movie, idx) => {
      const li = document.createElement("li");
      li.id = `game-search-opt-${idx}`;
      li.className = "game-dropdown-option";
      li.setAttribute("role", "option");
      li.setAttribute("aria-selected", "false");

      const thumbWrap = document.createElement("div");
      thumbWrap.className = "relative grid h-10 w-[1.6875rem] shrink-0 place-items-center overflow-hidden rounded bg-raised";
      if (movie.poster) {
        const img = document.createElement("img");
        img.src = movie.poster;
        img.alt = "";
        img.width = 27;
        img.height = 40;
        img.loading = "lazy";
        img.className = "movie-poster";
        img.addEventListener("error", () => { img.hidden = true; });
        thumbWrap.append(img);
      } else {
        const dot = document.createElement("span");
        dot.className = "text-[0.625rem] text-muted";
        dot.textContent = "🎬";
        thumbWrap.append(dot);
      }

      const titleSpan = document.createElement("span");
      titleSpan.className = "min-w-0 flex-1 font-medium text-ink wrap-anywhere";
      titleSpan.textContent = movie.title;

      li.append(thumbWrap, titleSpan);

      if (movie.release_year) {
        const yearSpan = document.createElement("span");
        yearSpan.className = "shrink-0 text-xs text-muted";
        yearSpan.textContent = String(movie.release_year);
        li.append(yearSpan);
      }

      li.addEventListener("mousedown", (e) => e.preventDefault());
      li.addEventListener("click", () => submitGuess(movie.id));
      dropdown.append(li);
      return { movie, option: li };
    });

    dropdown.hidden = false;
    input.setAttribute("aria-expanded", "true");
  }

  async function runSearch(query) {
    const trimmed = query.trim();
    if (trimmed.length < 2) {
      closeDropdown();
      return;
    }

    searchController?.abort();
    const controller = new AbortController();
    searchController = controller;

    try {
      const url = new URL(apiUrl, location.href);
      url.searchParams.set("action", "search");
      url.searchParams.set("q", trimmed);

      // Wyklucz już zgadnięte filmy z wyników wyszukiwania
      const guessedIds = Array.isArray(state?.guesses)
        ? state.guesses.map((g) => String(g.movie_id))
        : [];
      for (const id of guessedIds) {
        url.searchParams.append("exclude[]", id);
      }

      const response = await fetch(url, {
        headers: { Accept: "application/json", "X-Requested-With": "XMLHttpRequest" },
        signal: controller.signal,
      });
      const data = await response.json().catch(() => null);
      if (controller.signal.aborted) return;
      if (!response.ok || !data || !Array.isArray(data.movies)) {
        closeDropdown();
        return;
      }
      renderDropdown(data.movies);
    } catch {
      if (!controller.signal.aborted) closeDropdown();
    }
  }

  async function submitGuess(movieId) {
    if (busy || !movieId) return;
    closeDropdown();
    input.value = "";
    errorEl.textContent = "";
    noticeEl.textContent = "";
    setBusy(true);
    let focusTarget = "input";

    try {
      const nextState = await apiPost({ action: "guess", movie_id: movieId });
      renderState(nextState);
      focusTarget = nextState.status === "playing" ? "input" : "solution";
    } catch (error) {
      errorEl.textContent = error.message;
      if (error.state) {
        renderState(error.state);
        focusTarget = error.state.status === "playing" ? "input" : "solution";
      } else {
        focusTarget = inputSection.hidden ? null : "input";
      }
    } finally {
      setBusy(false);
      if (focusTarget === "solution" && solutionHeading && !solutionCard.hidden) {
        solutionHeading.focus({ preventScroll: true });
      } else if (focusTarget === "input" && input && !inputSection.hidden) {
        input.focus({ preventScroll: true });
      }
    }
  }

  async function requestHint() {
    if (busy) return;
    closeDropdown();
    errorEl.textContent = "";
    noticeEl.textContent = "";
    setBusy(true);
    let focusTarget = null;

    try {
      const nextState = await apiPost({ action: "hint" });
      renderState(nextState);
      focusTarget = nextState.status === "playing" ? "input" : "solution";
    } catch (error) {
      errorEl.textContent = error.message;
      if (error.state) {
        renderState(error.state);
        focusTarget = error.state.status === "playing" ? "input" : "solution";
      } else {
        focusTarget = inputSection.hidden ? null : "input";
      }
    } finally {
      setBusy(false);
      if (focusTarget === "solution" && solutionHeading && !solutionCard.hidden) {
        solutionHeading.focus({ preventScroll: true });
      } else if (focusTarget === "input" && input && !inputSection.hidden) {
        input.focus({ preventScroll: true });
      }
    }
  }

  async function confirmGiveUp() {
    if (busy) return;
    giveUpDialog?.close();
    closeDropdown();
    errorEl.textContent = "";
    noticeEl.textContent = "";
    setBusy(true);
    let shouldFocusSolution = false;

    try {
      const nextState = await apiPost({ action: "give_up" });
      renderState(nextState);
      shouldFocusSolution = nextState.status !== "playing";
    } catch (error) {
      errorEl.textContent = error.message;
    } finally {
      setBusy(false);
      if (shouldFocusSolution && solutionHeading && !solutionCard.hidden) {
        solutionHeading.focus({ preventScroll: true });
      }
    }
  }

  async function loadInitialState() {
    errorEl.textContent = "";
    try {
      const initialState = await apiGet({ action: "state" });
      renderState(initialState);
    } catch (error) {
      loadingEl.hidden = true;
      errorEl.textContent = error.message;
    }
  }

  // Wyszukiwanie i obsługa klawiatury
  input.addEventListener("input", () => {
    clearTimeout(searchTimer);
    const value = input.value;
    if (value.trim().length < 2) {
      closeDropdown();
      return;
    }
    searchTimer = setTimeout(() => runSearch(value), 180);
  });

  input.addEventListener("keydown", (event) => {
    if (event.key === "ArrowDown") {
      if (suggestions.length) {
        event.preventDefault();
        setActiveOption(activeOptionIndex + 1);
      }
    } else if (event.key === "ArrowUp") {
      if (suggestions.length) {
        event.preventDefault();
        setActiveOption(activeOptionIndex - 1);
      }
    } else if (event.key === "Escape") {
      closeDropdown();
    } else if (event.key === "Enter") {
      event.preventDefault();
      if (suggestions.length) {
        const chosen = activeOptionIndex >= 0 ? suggestions[activeOptionIndex] : suggestions[0];
        if (chosen) submitGuess(chosen.movie.id);
      }
    }
  });

  document.addEventListener("click", (event) => {
    if (!inputSection.contains(event.target)) {
      closeDropdown();
    }
  });

  // Przyciski akcji i modale
  hintBtn.addEventListener("click", requestHint);
  rulesOpenBtn.addEventListener("click", () => rulesDialog?.showModal());
  giveUpOpenBtn.addEventListener("click", () => giveUpDialog?.showModal());
  giveUpConfirmBtn.addEventListener("click", confirmGiveUp);

  shareBtn.addEventListener("click", async () => {
    if (!state) return;
    const text = buildShareText(state);
    try {
      await navigator.clipboard.writeText(text);
      noticeEl.textContent = "Skopiowano wynik do schowka! Możesz go wkleić na czat.";
    } catch {
      noticeEl.textContent = text;
    }
  });

  for (const dialog of [rulesDialog, giveUpDialog]) {
    if (!dialog) continue;
    for (const btn of dialog.querySelectorAll("[data-close-dialog]")) {
      btn.addEventListener("click", () => dialog.close());
    }
    dialog.addEventListener("click", (event) => {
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
  }

  loadInitialState();
})();
