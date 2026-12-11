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
  let activeMode = config.initialMode === "loldle" ? "loldle" : "context";

  const modeSubtitle = document.querySelector("#game-mode-subtitle");
  const tabContext = document.querySelector("#mode-tab-context");
  const tabLoldle = document.querySelector("#mode-tab-loldle");
  const modeStatusContext = document.querySelector("#mode-status-context");
  const modeStatusLoldle = document.querySelector("#mode-status-loldle");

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
  const giveUpDesc = document.querySelector("#game-giveup-desc");
  const rulesOpenBtn = document.querySelector("#game-rules-open");
  const rulesDialog = document.querySelector("#game-rules-dialog");
  const rulesContextBody = document.querySelector("#rules-context-body");
  const rulesLoldleBody = document.querySelector("#rules-loldle-body");
  const giveUpDialog = document.querySelector("#game-giveup-dialog");

  const errorEl = document.querySelector("#game-error");
  const noticeEl = document.querySelector("#game-notice");
  const loadingEl = document.querySelector("#game-loading");

  const inputSection = document.querySelector("#game-input-section");
  const input = document.querySelector("#game-guess-input");
  const dropdown = document.querySelector("#game-search-dropdown");

  const loldleHintsSection = document.querySelector("#loldle-hints-section");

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
  const switchOtherBtn = document.querySelector("#game-switch-other-btn");
  const closestDetails = document.querySelector("#game-closest-details");
  const closestList = document.querySelector("#game-closest-list");

  const latestSection = document.querySelector("#game-latest-section");
  const latestLabel = document.querySelector("#game-latest-label");
  const latestSlot = document.querySelector("#game-latest-slot");

  const guessesSection = document.querySelector("#game-guesses-section");
  const totalHintEl = document.querySelector("#game-total-hint");
  const guessesList = document.querySelector("#game-guesses-list");

  const loldleBoardSection = document.querySelector("#loldle-board-section");
  const loldleHeaderRow = document.querySelector("#loldle-header-row");
  const loldleGuessesList = document.querySelector("#loldle-guesses-list");

  const statsSection = document.querySelector("#game-stats-section");
  const statsHeading = document.querySelector("#game-stats-heading");
  const statPlayed = document.querySelector("#stat-played");
  const statWon = document.querySelector("#stat-won");
  const statStreak = document.querySelector("#stat-streak");
  const statBestStreak = document.querySelector("#stat-best-streak");

  const stateCache = { context: null, loldle: null };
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
    if (hintBtn) {
      const loldleHintsMaxed = activeMode === "loldle"
        && state
        && Number(state.hints_count ?? 0) >= Number(state.max_hints ?? 3);
      hintBtn.disabled = nextBusy || Boolean(loldleHintsMaxed);
    }
    if (giveUpOpenBtn) giveUpOpenBtn.disabled = nextBusy;
    if (giveUpConfirmBtn) giveUpConfirmBtn.disabled = nextBusy;
    if (input) input.disabled = nextBusy;
    if (tabContext) tabContext.disabled = nextBusy;
    if (tabLoldle) tabLoldle.disabled = nextBusy;
  }

  function updateModeChrome() {
    const isLoldle = activeMode === "loldle";
    root.classList.toggle("max-w-5xl", isLoldle);
    root.classList.toggle("max-w-2xl", !isLoldle);

    if (tabContext) tabContext.setAttribute("aria-selected", String(!isLoldle));
    if (tabLoldle) tabLoldle.setAttribute("aria-selected", String(isLoldle));

    if (modeSubtitle) {
      modeSubtitle.textContent = isLoldle
        ? "Zgadnij tajny film w stylu LoLdle — porównuj rok, gatunki, reżysera, obsadę, czas i ocenę!"
        : "Zgadnij tajny film po bliskości kontekstowej wektorów — im bliżej #1, tym cieplej!";
    }

    if (rulesContextBody) rulesContextBody.hidden = isLoldle;
    if (rulesLoldleBody) rulesLoldleBody.hidden = !isLoldle;

    if (giveUpDesc) {
      giveUpDesc.textContent = isLoldle
        ? "Odkryjemy dzisiejszy tajny film w trybie Atrybuty (LoLdle). Tej rozgrywki nie będzie już można kontynuować."
        : "Odkryjemy tajny film dnia oraz 10 najbliższych mu tytułów. Dzisiejszej rozgrywki nie będzie już można kontynuować.";
    }

    if (statsHeading) {
      statsHeading.textContent = isLoldle
        ? "Twoje statystyki — Atrybuty (LoLdle)"
        : "Twoje statystyki — Kontekst";
    }
  }

  function updateModeStatusBadges(modesStatus) {
    if (!modesStatus || typeof modesStatus !== "object") return;
    const apply = (el, status) => {
      if (!el) return;
      if (status === "won") {
        el.textContent = "✓";
        el.dataset.tone = "won";
        el.hidden = false;
      } else if (status === "gave_up") {
        el.textContent = "✕";
        el.dataset.tone = "gave_up";
        el.hidden = false;
      } else {
        el.textContent = "";
        delete el.dataset.tone;
        el.hidden = true;
      }
    };
    apply(modeStatusContext, modesStatus.context);
    apply(modeStatusLoldle, modesStatus.loldle);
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

  function statusSymbol(status, direction) {
    if (direction === "higher") return "↑";
    if (direction === "lower") return "↓";
    if (status === "correct") return "✓";
    if (status === "partial") return "~";
    if (status === "wrong") return "✕";
    return "";
  }

  function statusAriaWord(status, direction) {
    let base = "nieznane";
    if (status === "correct") base = "trafione";
    else if (status === "partial") base = "częściowo lub blisko";
    else if (status === "wrong") base = "źle";
    if (direction === "higher") return `${base}, szukany film ma wyższą wartość`;
    if (direction === "lower") return `${base}, szukany film ma niższą wartość`;
    return base;
  }

  function buildLoldleCell(label, comp, { isList = false } = {}) {
    const status = comp?.status || "unknown";
    const direction = comp?.direction || null;
    const cell = document.createElement("div");
    cell.className = "loldle-cell";
    cell.dataset.status = status;

    const headLine = document.createElement("div");
    headLine.className = "flex items-center justify-between gap-1 md:justify-center";

    const mobileLabel = document.createElement("span");
    mobileLabel.className = "text-[10px] font-semibold tracking-wide uppercase opacity-80 md:hidden";
    mobileLabel.textContent = label;
    headLine.append(mobileLabel);

    const sym = statusSymbol(status, direction);
    if (sym) {
      const symEl = document.createElement("span");
      symEl.className = "loldle-cell-indicator";
      symEl.setAttribute("aria-hidden", "true");
      symEl.textContent = sym;
      headLine.append(symEl);
    }

    const srStatus = document.createElement("span");
    srStatus.className = "sr-only";
    srStatus.textContent = `${label}: ${statusAriaWord(status, direction)}`;

    const valueWrap = document.createElement("div");
    valueWrap.className = "mt-1 text-xs leading-snug font-semibold wrap-anywhere md:mt-0.5 md:text-center";

    if (isList && Array.isArray(comp?.values) && comp.values.length > 0) {
      const matchedSet = new Set(
        (Array.isArray(comp.matched) ? comp.matched : []).map((v) => String(v).toLowerCase()),
      );
      comp.values.forEach((val, idx) => {
        if (idx > 0) {
          valueWrap.append(document.createTextNode(", "));
        }
        const span = document.createElement("span");
        span.textContent = String(val);
        if (status === "partial" && matchedSet.has(String(val).toLowerCase())) {
          span.className = "underline decoration-2 underline-offset-2 font-bold";
        }
        valueWrap.append(span);
      });
    } else {
      valueWrap.textContent = comp?.display || "—";
    }

    cell.append(srStatus, headLine, valueWrap);
    return cell;
  }

  function buildLoldleGuessRow(item, { highlight = false, linkTitle = false } = {}) {
    const li = document.createElement("li");
    li.className = "loldle-row";
    if (highlight) li.dataset.latest = "true";
    if (item.is_exact) li.dataset.exact = "true";

    // Kolumna 1: Film (plakat + tytuł)
    const movieCell = document.createElement("div");
    movieCell.className = "loldle-movie-cell";

    const thumbWrap = document.createElement("div");
    thumbWrap.className = "relative grid h-12 w-8 shrink-0 place-items-center overflow-hidden rounded-md bg-raised";
    const thumbFallback = document.createElement("span");
    thumbFallback.className = "text-[0.625rem] text-muted";
    thumbFallback.textContent = "🎬";
    thumbWrap.append(thumbFallback);

    if (item.poster) {
      const img = document.createElement("img");
      img.src = item.poster;
      img.alt = "";
      img.width = 32;
      img.height = 48;
      img.loading = "lazy";
      img.decoding = "async";
      img.className = "movie-poster";
      img.addEventListener("load", () => { thumbFallback.hidden = true; });
      img.addEventListener("error", () => { img.hidden = true; });
      thumbWrap.append(img);
    }

    const titleBox = document.createElement("div");
    titleBox.className = "min-w-0 flex-1";

    if (linkTitle && item.details_url) {
      const a = document.createElement("a");
      a.href = item.details_url;
      a.className = "block text-sm leading-tight font-bold text-ink hover:underline wrap-anywhere";
      a.textContent = item.title;
      titleBox.append(a);
    } else {
      const titleP = document.createElement("p");
      titleP.className = "text-sm leading-tight font-bold text-ink wrap-anywhere";
      titleP.textContent = item.title;
      titleBox.append(titleP);
    }

    const attemptMeta = document.createElement("p");
    attemptMeta.className = "mt-0.5 text-[11px] text-muted";
    attemptMeta.textContent = item.is_exact ? `Próba #${item.attempt_order} · Trafiony!` : `Próba #${item.attempt_order}`;
    titleBox.append(attemptMeta);

    movieCell.append(thumbWrap, titleBox);

    // 6 kafelków porównawczych
    const attrsWrap = document.createElement("div");
    attrsWrap.className = "loldle-attrs-grid";
    const comp = item.comparison || {};

    attrsWrap.append(
      buildLoldleCell("Rok", comp.year),
      buildLoldleCell("Gatunki", comp.genres, { isList: true }),
      buildLoldleCell("Reżyser", comp.director, { isList: true }),
      buildLoldleCell("Obsada", comp.actors, { isList: true }),
      buildLoldleCell("Czas", comp.runtime),
      buildLoldleCell("Ocena", comp.rating),
    );

    li.append(movieCell, attrsWrap);
    return li;
  }

  function updateCountdown() {
    if (!countdownEl) return;
    const now = new Date();
    const parts = new Intl.DateTimeFormat("en-GB", {
      timeZone: "Europe/Warsaw",
      hour: "2-digit",
      minute: "2-digit",
      second: "2-digit",
      hour12: false,
    }).formatToParts(now);

    const h = Number(parts.find((p) => p.type === "hour")?.value ?? 0);
    const m = Number(parts.find((p) => p.type === "minute")?.value ?? 0);
    const s = Number(parts.find((p) => p.type === "second")?.value ?? 0);
    const remainingSec = Math.max(0, 24 * 3600 - (h * 3600 + m * 60 + s));

    const rh = String(Math.floor(remainingSec / 3600)).padStart(2, "0");
    const rm = String(Math.floor((remainingSec % 3600) / 60)).padStart(2, "0");
    const rs = String(remainingSec % 60).padStart(2, "0");
    countdownEl.textContent = `Następny film za ${rh}:${rm}:${rs}`;
  }

  function buildShareText(currentState) {
    if (currentState.mode === "loldle") {
      const guesses = Array.isArray(currentState.guesses) ? [...currentState.guesses].reverse() : [];
      const toSquare = (st) => {
        if (st === "correct") return "🟩";
        if (st === "partial") return "🟨";
        return "🟥";
      };
      const rows = guesses.map((g) => {
        const c = g.comparison || {};
        return [
          toSquare(c.year?.status),
          toSquare(c.genres?.status),
          toSquare(c.director?.status),
          toSquare(c.actors?.status),
          toSquare(c.runtime?.status),
          toSquare(c.rating?.status),
        ].join("");
      });
      const header = `🎬 MovieMatch — Film dnia (Atrybuty) #${currentState.puzzle_number}`;
      const resultLine = currentState.status === "won"
        ? `Odgadnięto w ${currentState.attempts_count} próbach${currentState.hints_count > 0 ? ` (${currentState.hints_count} podpow.)` : ""}!`
        : `Poddano po ${currentState.attempts_count} próbach.`;
      return rows.length > 0 ? `${header}\n${resultLine}\n${rows.join("\n")}` : `${header}\n${resultLine}`;
    }

    const guesses = Array.isArray(currentState.guesses) ? currentState.guesses : [];
    let green = 0;
    let yellow = 0;
    let red = 0;
    for (const g of guesses) {
      if (g.rank <= 300) green += 1;
      else if (g.rank <= 1500) yellow += 1;
      else red += 1;
    }

    const header = `🎬 MovieMatch — Film dnia (Kontekst) #${currentState.puzzle_number}`;
    const resultLine = currentState.status === "won"
      ? `Odgadnięto w ${currentState.attempts_count} próbach${currentState.hints_count > 0 ? ` (${currentState.hints_count} podpow.)` : ""}!`
      : `Poddano po ${currentState.attempts_count} próbach (najlepszy: ${currentState.best_rank ? `#${currentState.best_rank}` : "—"}).`;

    const barsLine = `🟩 ${green}   🟨 ${yellow}   🟥 ${red}`;
    return `${header}\n${resultLine}\n${barsLine}`;
  }

  function renderLoldleHints(unlockedHints) {
    if (!loldleHintsSection) return;
    const list = Array.isArray(unlockedHints) ? unlockedHints : [];
    if (activeMode !== "loldle" || list.length === 0) {
      loldleHintsSection.replaceChildren();
      loldleHintsSection.hidden = true;
      return;
    }

    const frag = document.createDocumentFragment();
    for (const h of list) {
      const card = document.createElement("div");
      card.className = "card-surface rounded-xl border-accent/45 px-4 py-3 text-sm";
      const label = document.createElement("p");
      label.className = "text-xs font-bold tracking-wide text-accent uppercase";
      label.textContent = String(h.label || "Podpowiedź");
      const text = document.createElement("p");
      text.className = "mt-1 leading-6 text-ink";
      text.textContent = String(h.text || "");
      card.append(label, text);
      frag.append(card);
    }
    loldleHintsSection.replaceChildren(frag);
    loldleHintsSection.hidden = false;
  }

  function renderState(nextState) {
    state = nextState;
    activeMode = nextState.mode === "loldle" ? "loldle" : "context";
    stateCache[activeMode] = nextState;

    updateModeChrome();
    updateModeStatusBadges(nextState.modes_status);

    loadingEl.hidden = true;
    metricsBar.hidden = false;

    const isLoldle = activeMode === "loldle";
    const isPlaying = state.status === "playing";

    puzzleBadge.textContent = `#${state.puzzle_number} · ${formatDatePl(state.puzzle_date)}`;
    puzzleBadge.hidden = false;

    attemptsEl.textContent = String(state.attempts_count ?? 0);
    if (isLoldle) {
      const maxH = Number(state.max_hints ?? 3);
      const curH = Number(state.hints_count ?? 0);
      hintsEl.textContent = `${curH} / ${maxH}`;
      if (hintBtn) {
        hintBtn.textContent = curH >= maxH ? `Podpowiedzi (${curH}/${maxH})` : `Podpowiedź (${curH}/${maxH})`;
        hintBtn.disabled = busy || curH >= maxH;
      }
      bestWrap.hidden = true;
    } else {
      hintsEl.textContent = String(state.hints_count ?? 0);
      if (hintBtn) {
        hintBtn.textContent = "Podpowiedź";
        hintBtn.disabled = busy;
      }
      if (typeof state.best_rank === "number" && state.best_rank > 0) {
        bestEl.textContent = `#${state.best_rank}`;
        bestWrap.hidden = false;
      } else {
        bestWrap.hidden = true;
      }
    }

    playActions.hidden = !isPlaying;
    inputSection.hidden = !isPlaying;

    if (!isLoldle && !state.ml_available && isPlaying) {
      errorEl.textContent = "Mikroserwis ML jest chwilowo niedostępny — tryb Kontekst wymaga silnika wektorowego. Możesz bez problemu zagrać w tryb Atrybuty (LoLdle)!";
    }

    if (isLoldle) {
      latestSection.hidden = true;
      latestSlot.replaceChildren();
      guessesSection.hidden = true;
      guessesList.replaceChildren();

      renderLoldleHints(state.unlocked_hints);

      if (state.already_guessed) {
        noticeEl.textContent = "Ten film był już sprawdzony w dzisiejszej grze.";
      }

      const guesses = Array.isArray(state.guesses) ? state.guesses : [];
      if (guesses.length > 0) {
        const frag = document.createDocumentFragment();
        for (const g of guesses) {
          const isLatest = state.last_guess_movie_id && Number(state.last_guess_movie_id) === Number(g.movie_id);
          frag.append(buildLoldleGuessRow(g, { highlight: Boolean(isLatest), linkTitle: !isPlaying }));
        }
        loldleGuessesList.replaceChildren(frag);
        loldleHeaderRow.hidden = false;
        loldleBoardSection.hidden = false;
      } else {
        loldleGuessesList.replaceChildren();
        loldleHeaderRow.hidden = true;
        loldleBoardSection.hidden = true;
      }
    } else {
      loldleHintsSection.hidden = true;
      loldleHintsSection.replaceChildren();
      loldleBoardSection.hidden = true;
      loldleGuessesList.replaceChildren();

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

      if (switchOtherBtn) {
        const otherMode = isLoldle ? "context" : "loldle";
        const otherStatus = state.modes_status ? state.modes_status[otherMode] : "playing";
        if (otherStatus === "playing") {
          switchOtherBtn.textContent = otherMode === "loldle"
            ? "Zagraj w tryb Atrybuty (LoLdle)"
            : "Zagraj w tryb Kontekst";
          switchOtherBtn.dataset.switchTarget = otherMode;
          switchOtherBtn.hidden = false;
        } else {
          switchOtherBtn.hidden = true;
        }
      }

      if (typeof showMoviePoster === "function") {
        showMoviePoster(solutionPoster, solutionPosterFallback, sol.poster);
      } else if (sol.poster) {
        solutionPoster.src = sol.poster;
        solutionPoster.hidden = false;
        solutionPosterFallback.hidden = true;
      }

      const closest = !isLoldle && Array.isArray(state.closest_movies) ? state.closest_movies : [];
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
    body.set("mode", activeMode);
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
      throw new Error(data?.error || "Nie udało się zapisać ruchu. Spróbuj ponownie.");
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

    try {
      const nextState = await apiPost({ action: "guess", movie_id: movieId });
      renderState(nextState);
      if (nextState.status === "won") {
        solutionHeading.focus({ preventScroll: true });
      } else {
        input.focus({ preventScroll: true });
      }
    } catch (error) {
      errorEl.textContent = error.message;
      input.focus({ preventScroll: true });
    } finally {
      setBusy(false);
    }
  }

  async function requestHint() {
    if (busy) return;
    closeDropdown();
    errorEl.textContent = "";
    noticeEl.textContent = "";
    setBusy(true);

    try {
      const nextState = await apiPost({ action: "hint" });
      renderState(nextState);
      if (activeMode === "loldle") {
        noticeEl.textContent = `Odblokowano podpowiedź ${nextState.hints_count}/${nextState.max_hints}.`;
      }
      input.focus({ preventScroll: true });
    } catch (error) {
      errorEl.textContent = error.message;
    } finally {
      setBusy(false);
    }
  }

  async function confirmGiveUp() {
    if (busy) return;
    giveUpDialog?.close();
    closeDropdown();
    errorEl.textContent = "";
    noticeEl.textContent = "";
    setBusy(true);

    try {
      const nextState = await apiPost({ action: "give_up" });
      renderState(nextState);
      solutionHeading.focus({ preventScroll: true });
    } catch (error) {
      errorEl.textContent = error.message;
    } finally {
      setBusy(false);
    }
  }

  async function loadMode(mode, { updateUrl = true } = {}) {
    const targetMode = mode === "loldle" ? "loldle" : "context";
    activeMode = targetMode;
    closeDropdown();
    if (input) input.value = "";
    errorEl.textContent = "";
    noticeEl.textContent = "";
    updateModeChrome();

    if (updateUrl) {
      try {
        const url = new URL(location.href);
        if (targetMode === "loldle") {
          url.searchParams.set("mode", "loldle");
        } else {
          url.searchParams.delete("mode");
        }
        history.replaceState(history.state, "", url);
      } catch {
        // ignoruj
      }
    }

    if (stateCache[targetMode]) {
      renderState(stateCache[targetMode]);
    } else {
      loadingEl.hidden = false;
      metricsBar.hidden = true;
      inputSection.hidden = true;
      solutionCard.hidden = true;
      latestSection.hidden = true;
      guessesSection.hidden = true;
      loldleBoardSection.hidden = true;
      loldleHintsSection.hidden = true;
    }

    setBusy(true);
    try {
      const freshState = await apiGet({ action: "state", mode: targetMode });
      if (activeMode === targetMode) {
        renderState(freshState);
      }
    } catch (error) {
      loadingEl.hidden = true;
      errorEl.textContent = error.message;
    } finally {
      setBusy(false);
    }
  }

  // Przełączanie trybów gry
  for (const tabBtn of [tabContext, tabLoldle]) {
    if (!tabBtn) continue;
    tabBtn.addEventListener("click", () => {
      const target = tabBtn.dataset.gameMode;
      if (!target || target === activeMode || busy) return;
      loadMode(target);
    });
  }

  if (switchOtherBtn) {
    switchOtherBtn.addEventListener("click", () => {
      const target = switchOtherBtn.dataset.switchTarget;
      if (target && !busy) {
        loadMode(target);
        root.scrollIntoView({ behavior: "smooth", block: "start" });
      }
    });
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

  loadMode(activeMode, { updateUrl: false });
})();
