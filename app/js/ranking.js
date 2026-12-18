function initializeMovieRanking(root, dataSource) {
  const sort = root.querySelector("#ranking-sort");
  const list = root.querySelector("#ranking-list");
  const heading = root.querySelector("#ranking-title");
  const state = root.querySelector("#ranking-state");
  const notice = root.querySelector("#ranking-notice");
  const retry = root.querySelector("#ranking-retry");
  const empty = root.querySelector("#ranking-empty");
  const rowTemplate = root.querySelector("#ranking-row");
  const menu = root.querySelector("#ranking-actions");
  const edit = menu.querySelector("[data-edit-rating]");
  const remove = menu.querySelector("[data-remove-rating]");
  const removeDialog = root.querySelector("#remove-rating-dialog");
  const removeForm = removeDialog.querySelector("form");
  const removeMovieTitle = removeDialog.querySelector("#remove-rating-movie");
  const removeStatus = removeDialog.querySelector("#remove-rating-status");
  const removeConfirm = removeForm.querySelector('button[type="submit"]');
  const removeCancel = removeForm.querySelector('button[type="button"]');
  const ratingFormat = new Intl.NumberFormat("pl-PL", { minimumFractionDigits: 1, maximumFractionDigits: 1 });
  const dateFormat = new Intl.DateTimeFormat("pl-PL", {
    day: "numeric", month: "short", year: "numeric", timeZone: "UTC",
  });
  let movies = [];
  let loading = false;
  let activeTrigger;
  let movieToRemove;
  let removing = false;
  const openRating = createMovieRatingDialog({
    save: dataSource.save,
    allowCancelWhileSaving: false,
    onSaved(movie, rating) {
      movie.rating = rating;
      renderList();
      if (retry.hidden) {
        state.textContent = "";
        state.classList.remove("text-error");
        state.classList.add("text-muted");
      }
      notice.textContent = "Zapisano ocenę.";
    },
  });

  function compareDate(first, second, direction) {
    if (first.createdAt == null) return second.createdAt == null ? 0 : 1;
    if (second.createdAt == null) return -1;
    return (Date.parse(first.createdAt) - Date.parse(second.createdAt)) * direction;
  }

  function sortedMovies() {
    const sorting = sort.value;
    const direction = sorting.endsWith("_asc") ? 1 : -1;
    return [...movies].sort((first, second) => {
      const difference = sorting.startsWith("date_")
        ? compareDate(first, second, direction)
        : (first.rating - second.rating) * direction;
      return difference || first.title.localeCompare(second.title, "pl");
    });
  }

  function ratingButton(movieId) {
    return list.querySelector(`[data-movie-id="${CSS.escape(String(movieId))}"]`);
  }

  function closeActions() {
    activeTrigger?.setAttribute("aria-expanded", "false");
    activeTrigger = null;
    if (menu.matches(":popover-open")) menu.hidePopover();
  }

  function renderRow(movie) {
    const row = rowTemplate.content.firstElementChild.cloneNode(true);
    const title = row.querySelector("[data-movie-title]");
    const image = row.querySelector("[data-poster]");
    const fallback = row.querySelector("[data-poster-fallback]");
    const date = row.querySelector("time");
    const trigger = row.querySelector("[data-rating-actions]");
    title.textContent = movie.title;
    title.href = dataSource.movieHref(movie.id);
    row.querySelector("[data-movie-meta]").textContent = movie.meta ?? "";
    row.querySelector("[data-movie-rating]").textContent = `${ratingFormat.format(movie.rating)} / 10`;
    if (movie.createdAt && Number.isFinite(Date.parse(movie.createdAt))) {
      date.dateTime = movie.createdAt;
      date.textContent = dateFormat.format(new Date(movie.createdAt));
      date.hidden = false;
    }

    showMoviePoster(image, fallback, movie.poster);

    trigger.dataset.movieId = movie.id;
    trigger.setAttribute("aria-label", `Opcje oceny filmu ${movie.title}`);
    trigger.addEventListener("click", () => {
      const alreadyOpen = activeTrigger === trigger;
      closeActions();
      if (alreadyOpen) return;

      activeTrigger = trigger;
      trigger.setAttribute("aria-expanded", "true");
      menu.showPopover();
      const bounds = trigger.getBoundingClientRect();
      const availableBottom = window.matchMedia("(width < 64rem)").matches
        ? document.querySelector(".app-mobile-bar").getBoundingClientRect().top
        : window.innerHeight;
      const opensAbove = bounds.bottom + menu.offsetHeight + 8 > availableBottom;
      const top = opensAbove ? bounds.top - menu.offsetHeight - 4 : bounds.bottom + 4;
      menu.style.top = `${Math.max(8, top)}px`;
      menu.style.left = `${Math.max(8, bounds.right - menu.offsetWidth)}px`;
      edit.focus({ preventScroll: true });
    });
    return row;
  }

  function renderList() {
    closeActions();
    list.replaceChildren(...sortedMovies().map(renderRow));
    list.hidden = movies.length === 0;
    empty.hidden = movies.length > 0;
    sort.disabled = movies.length === 0;
  }

  async function loadRanking({ preserveFlash = false } = {}) {
    if (loading) return;
    loading = true;
    closeActions();
    sort.disabled = true;
    list.hidden = true;
    empty.hidden = true;
    retry.hidden = true;

    const initialNotice = preserveFlash ? notice.textContent.trim() : "";
    const initialState = preserveFlash ? state.textContent.trim() : "";
    const initialStateIsError = preserveFlash && state.classList.contains("text-error");

    if (!initialNotice) {
      notice.textContent = "";
    }
    if (!initialState) {
      state.classList.remove("text-error");
      state.classList.add("text-muted");
      state.textContent = "Wczytywanie ocen…";
    }

    try {
      movies = await dataSource.load();
      renderList();
      if (initialState) {
        state.textContent = initialState;
        state.classList.toggle("text-error", initialStateIsError);
        state.classList.toggle("text-muted", !initialStateIsError);
      } else {
        state.textContent = "";
      }
    } catch {
      state.classList.remove("text-muted");
      state.classList.add("text-error");
      state.textContent = "Nie udało się wczytać ocen.";
      retry.hidden = false;
    } finally {
      loading = false;
    }
  }

  function selectedMovie() {
    return movies.find((movie) => String(movie.id) === activeTrigger?.dataset.movieId);
  }

  menu.addEventListener("toggle", () => {
    if (!menu.matches(":popover-open")) closeActions();
  });
  menu.addEventListener("keydown", (event) => {
    if (event.key !== "Escape") return;
    event.preventDefault();
    const trigger = activeTrigger;
    closeActions();
    trigger?.focus();
  });
  document.addEventListener("focusin", (event) => {
    if (activeTrigger && event.target !== activeTrigger && !menu.contains(event.target)) closeActions();
  });
  window.addEventListener("resize", closeActions);
  window.addEventListener("scroll", closeActions);

  edit.addEventListener("click", () => {
    const movie = selectedMovie();
    if (movie) openRating(movie, movie.rating, () => ratingButton(movie.id));
    closeActions();
  });

  remove.addEventListener("click", () => {
    movieToRemove = selectedMovie();
    if (!movieToRemove) return;
    removeMovieTitle.textContent = movieToRemove.title;
    removeStatus.textContent = "";
    removeDialog.showModal();
    removeCancel.focus();
    closeActions();
  });

  function closeRemoveDialog(nextFocus) {
    removeDialog.close();
    (nextFocus ?? ratingButton(movieToRemove.id))?.focus();
  }

  removeCancel.addEventListener("click", () => closeRemoveDialog());
  removeDialog.addEventListener("cancel", (event) => {
    event.preventDefault();
    if (!removing) closeRemoveDialog();
  });
  removeDialog.addEventListener("keydown", (event) => {
    if (event.key !== "Tab") return;
    if (removing) {
      event.preventDefault();
    } else if (event.shiftKey && document.activeElement === removeCancel) {
      event.preventDefault();
      removeConfirm.focus();
    } else if (!event.shiftKey && document.activeElement === removeConfirm) {
      event.preventDefault();
      removeCancel.focus();
    }
  });
  removeForm.addEventListener("submit", async (event) => {
    event.preventDefault();
    if (removing) return;
    const ids = sortedMovies().map((movie) => movie.id);
    const position = ids.indexOf(movieToRemove.id);
    const neighbor = ids[position + 1] ?? ids[position - 1];
    removing = true;
    removeStatus.classList.replace("text-error", "text-muted");
    removeStatus.textContent = "Usuwanie oceny…";
    removeStatus.focus();
    removeConfirm.disabled = true;
    removeCancel.disabled = true;

    try {
      await dataSource.remove(movieToRemove.id);
      movies = movies.filter((movie) => movie.id !== movieToRemove.id);
      renderList();
      if (retry.hidden) {
        state.textContent = "";
        state.classList.remove("text-error");
        state.classList.add("text-muted");
      }
      notice.textContent = "Usunięto ocenę.";
      closeRemoveDialog(neighbor == null ? empty.querySelector("a") : ratingButton(neighbor));
    } catch (error) {
      removeStatus.classList.replace("text-muted", "text-error");
      removeStatus.textContent = error instanceof Error && error.message
        ? error.message
        : "Nie udało się usunąć oceny. Spróbuj ponownie.";
    } finally {
      removing = false;
      removeConfirm.disabled = false;
      removeCancel.disabled = false;
      if (removeDialog.open) removeConfirm.focus();
    }
  });

  sort.addEventListener("change", () => {
    notice.textContent = "";
    renderList();
  });
  retry.addEventListener("click", async () => {
    heading.focus();
    await loadRanking();
    if (!retry.hidden) retry.focus();
  });
  window.addEventListener("pageshow", (event) => {
    if (event.persisted) loadRanking();
  });
  loadRanking({ preserveFlash: true });
}

function createDemoRankingDataSource() {
  let failed = false;
  return {
    async load() {
      await new Promise((resolve) => setTimeout(resolve, 220));
      if (demoRatingMode === "load-error" && !failed) {
        failed = true;
        throw new Error("Nie udało się wczytać ocen.");
      }
      return catalogDemoMovies
        .map((movie) => ({ ...movie, ...readMovieRatingEntry(movie) }))
        .filter((movie) => movie.rating != null);
    },
    save: saveMovieRating,
    remove: deleteDemoMovieRating,
    movieHref(movieId) {
      const url = new URL("movie.html", location.href);
      url.searchParams.set("id", movieId);
      if (demoRatingMode) url.searchParams.set("demo", demoRatingMode);
      return url.href;
    },
  };
}

const demoRanking = document.querySelector("[data-ranking-demo]");
if (demoRanking) {
  if (canRateMovies()) initializeMovieRanking(demoRanking, createDemoRankingDataSource());
  else location.replace("login.html");
}
