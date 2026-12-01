function initializePersonalRecommendations(root, dataSource, {
  guest = false,
  guestFilm = null,
  detailsHref = (film) => film.detailsUrl,
} = {}) {
  const intro = root.querySelector("#recommendation-intro");
  const card = root.querySelector("#recommendation");
  const filmTitle = root.querySelector("#film-title");
  const filmMatch = root.querySelector("#film-match");
  const filmMeta = root.querySelector("#film-meta");
  const filmReason = root.querySelector("#film-reason");
  const filmCover = root.querySelector("#film-cover");
  const mobileCover = root.querySelector("#film-mobile");
  const posterFallback = root.querySelector("#film-poster-fallback");
  const details = root.querySelector("#recommended-film-details");
  const register = root.querySelector("#recommendation-register");
  const next = root.querySelector("#next-film");
  const statePanel = root.querySelector("#recommendation-state");
  const stateTitle = root.querySelector("#recommendation-state-title");
  const stateDescription = root.querySelector("#recommendation-state-description");
  const retry = root.querySelector("#recommendation-retry");
  const reset = root.querySelector("#recommendation-reset");
  const announcement = root.querySelector("#recommendation-status");
  const actionError = root.querySelector("#recommendation-action-error");
  const states = {
    loading: { title: "Wczytywanie propozycji…" },
    empty: {
      title: "Brak dostępnych propozycji",
      description: "Zresetuj odrzucenia, aby ponownie uwzględnić odrzucone filmy.",
      action: reset,
    },
    error: { title: "Nie udało się pobrać propozycji", action: retry },
    guest: { title: "Brak wyróżnionego filmu" },
  };
  let currentFilm = null;
  let pending = false;

  function showState(name) {
    const state = states[name];
    card.hidden = true;
    statePanel.hidden = false;
    stateTitle.textContent = state.title;
    stateDescription.textContent = state.description ?? "";
    stateDescription.hidden = !state.description;
    retry.hidden = state.action !== retry;
    reset.hidden = state.action !== reset;
    announcement.textContent = state.title;
    return state.action ?? stateTitle;
  }

  function hidePoster() {
    filmCover.hidden = true;
    posterFallback.hidden = false;
  }

  function showPoster(film) {
    if (film.mobileCover && film.cover) mobileCover.srcset = film.mobileCover;
    else mobileCover.removeAttribute("srcset");
    if (!film.cover) {
      filmCover.removeAttribute("src");
      hidePoster();
      return;
    }
    filmCover.alt = film.alt || `Plakat filmu ${film.title}`;
    filmCover.src = film.cover;
    filmCover.hidden = false;
    posterFallback.hidden = true;
  }

  function localFilmLink(film) {
    const href = detailsHref(film);
    if (!href) return null;
    try {
      const url = new URL(href, location.href);
      return url.origin === location.origin && url.protocol === location.protocol ? url.href : null;
    } catch {
      return null;
    }
  }

  function showFilm(film) {
    statePanel.hidden = true;
    filmTitle.textContent = film.title;
    filmMatch.textContent = guest ? "Popularny w katalogu" : (film.match ?? "");
    filmMatch.hidden = !filmMatch.textContent;
    filmMatch.classList.toggle("text-match", !guest);
    filmMatch.classList.toggle("text-muted", guest);
    filmMeta.textContent = film.meta ?? "";
    filmMeta.hidden = !film.meta;
    filmReason.textContent = guest ? "" : (film.reason ?? "");
    filmReason.hidden = !filmReason.textContent;
    showPoster(film);

    const href = localFilmLink(film);
    if (href) details.href = href;
    else details.removeAttribute("href");
    details.hidden = !href;
    details.classList.toggle("action-primary", guest);
    details.classList.toggle("action-outline", !guest);
    next.hidden = guest;
    register.hidden = !guest;
    card.hidden = false;
    announcement.textContent = [film.title, filmMatch.textContent].filter(Boolean).join(". ");
    return guest ? (href ? details : register) : next;
  }

  function showGuest() {
    guest = true;
    intro.textContent = "Załóż konto, aby otrzymywać dopasowane propozycje.";
    return guestFilm ? showFilm(guestFilm) : showState("guest");
  }

  function setPending(value, operation) {
    pending = value;
    card.setAttribute("aria-busy", String(value));
    details.inert = value && operation === "reject";
    for (const button of [next, reset, retry]) {
      if (value) button.setAttribute("aria-disabled", "true");
      else button.removeAttribute("aria-disabled");
    }
    next.textContent = value && operation === "reject" ? "Szukamy innej propozycji…" : "Pokaż inną propozycję";
  }

  async function update(operation, trigger) {
    if (pending || guest || (operation === "reject" && !currentFilm)) return;
    const restoreFocus = trigger && document.activeElement === trigger;
    const previousId = currentFilm?.id ?? null;
    let writing = operation !== "load";
    let focusTarget;
    setPending(true, operation);
    actionError.textContent = "";
    if (operation === "reject") announcement.textContent = "Szukamy innej propozycji.";
    else showState("loading");

    try {
      let recommendation;
      if (operation === "reject") recommendation = await dataSource.rejectRecommendation(previousId);
      else if (operation === "reset") recommendation = await dataSource.resetRecommendations();

      writing = false;
      currentFilm = null;
      if (recommendation === undefined) {
        if (operation === "reject") showState("loading");
        recommendation = await dataSource.recommendation(previousId);
      }

      currentFilm = recommendation;
      focusTarget = currentFilm ? showFilm(currentFilm) : showState("empty");
    } catch (error) {
      if (error?.status === 401) {
        focusTarget = showGuest();
      } else if (writing && operation === "reject") {
        actionError.textContent = "Nie udało się odrzucić propozycji. Spróbuj ponownie.";
        focusTarget = next;
      } else if (writing) {
        focusTarget = showState("empty");
        actionError.textContent = "Nie udało się zresetować odrzuceń. Spróbuj ponownie.";
      } else {
        focusTarget = showState("error");
      }
    } finally {
      setPending(false, operation);
      if (restoreFocus && (document.activeElement === trigger || document.activeElement === document.body)) {
        focusTarget?.focus({ preventScroll: true });
      }
    }
  }

  filmCover.addEventListener("error", hidePoster);
  next.addEventListener("click", () => update("reject", next));
  reset.addEventListener("click", () => update("reset", reset));
  retry.addEventListener("click", () => update("load", retry));
  window.addEventListener("pageshow", (event) => {
    if (event.persisted) update("load");
  });

  if (guest) showGuest();
  else update("load");
}
