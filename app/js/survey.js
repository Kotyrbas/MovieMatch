(() => {
  const tr = typeof window.mmTr === "function"
    ? window.mmTr
    : (pl, _en, params) => {
        if (!params) return pl;
        let text = pl;
        for (const [k, v] of Object.entries(params)) text = text.replaceAll(`:${k}`, String(v));
        return text;
      };
  const minimumGenres = 3;
  const form = document.getElementById("survey-form");
  if (!form) return;

  const genreStep = document.getElementById("survey-genre-step");
  const filmStep = document.getElementById("survey-film-step");
  const filmTitle = document.getElementById("survey-film-title");
  const filmFields = document.getElementById("survey-film-fields");
  const counter = document.getElementById("survey-counter");
  const genreError = document.getElementById("survey-status");
  const movieStatus = document.getElementById("survey-movies-status");
  const movieList = document.getElementById("survey-movies-list");
  const saveStatus = document.getElementById("survey-save-status");
  const saveError = document.getElementById("survey-save-error");
  const next = document.getElementById("survey-next");
  const back = document.getElementById("survey-back");
  const skip = document.getElementById("survey-skip");
  const retry = document.getElementById("survey-retry");
  const submit = document.getElementById("survey-submit");
  const userId = form.dataset.userId || "anon";
  const draftKey = `moviematch:surveyDraft:${userId}`;
  const validAnswerValues = new Set(["very_liked", "liked", "disliked", "very_disliked", "unseen"]);
  const movieAnswers = new Map();
  let movieRequest;
  let saving = false;

  function selectedGenreIds() {
    return new Set(new FormData(form).getAll("genre_ids[]"));
  }

  function persistDraft(stepName) {
    try {
      const payload = {
        genres: Array.from(selectedGenreIds()),
        answers: Object.fromEntries(movieAnswers.entries()),
        step: stepName || (filmStep.hidden ? "genres" : "films"),
      };
      localStorage.setItem(draftKey, JSON.stringify(payload));
    } catch {
      // localStorage może być niedostępny w trybie prywatnym
    }
  }

  function clearDraft() {
    try {
      localStorage.removeItem(draftKey);
    } catch {
      // ignoruj błąd
    }
  }

  function restoreDraft() {
    try {
      const raw = localStorage.getItem(draftKey);
      if (!raw) return;
      const parsed = JSON.parse(raw);
      if (!parsed || typeof parsed !== "object") return;

      if (Array.isArray(parsed.genres) && selectedGenreIds().size === 0) {
        const draftSet = new Set(parsed.genres.map(String));
        for (const checkbox of genreStep.querySelectorAll('input[name="genre_ids[]"]')) {
          if (draftSet.has(checkbox.value)) {
            checkbox.checked = true;
          }
        }
      }

      if (parsed.answers && typeof parsed.answers === "object") {
        for (const [rawId, value] of Object.entries(parsed.answers)) {
          const mid = Number.parseInt(rawId, 10);
          if (Number.isInteger(mid) && mid > 0 && typeof value === "string" && validAnswerValues.has(value)) {
            movieAnswers.set(mid, value);
          }
        }
      }
    } catch {
      // ignoruj uszkodzony zapis draftu
    }
  }

  function updateSelection() {
    const count = selectedGenreIds().size;
    const canContinue = count >= minimumGenres;
    next.disabled = !canContinue;
    counter.textContent = canContinue
      ? tr("Wybrano: :count", "Selected: :count", { count })
      : tr("Wybrano :count z :min", "Selected :count of :min", { count, min: minimumGenres });
    counter.classList.toggle("text-match", canContinue);
    counter.classList.toggle("text-focus", !canContinue);
  }

  function showGenreStep() {
    movieRequest?.abort();
    filmStep.hidden = true;
    genreStep.hidden = false;
    persistDraft("genres");
    next.focus();
  }

  function requireValidGenres() {
    if (selectedGenreIds().size >= minimumGenres) return true;
    showGenreStep();
    genreError.textContent = tr(
      "Wybierz co najmniej 3 gatunki, aby zapisać preferencje.",
      "Select at least 3 genres to save your preferences.",
    );
    genreError.classList.add("text-error");
    genreStep.querySelector("input[type=checkbox]:not(:checked)")?.focus();
    return false;
  }

  async function surveyRequest(url, options = {}) {
    const response = await fetch(url, { ...options, headers: { Accept: "application/json" } });
    const data = await response.json();
    if (options.signal?.aborted) return null;

    if (data.redirect || (response.status === 401 && data.login_url)) {
      if (data.ok) clearDraft();
      location.replace(data.redirect || data.login_url);
      return null;
    }
    if (!response.ok || !data.ok) throw new Error(data.message);
    return data;
  }

  async function loadMovies() {
    const request = new AbortController();
    movieRequest?.abort();
    movieRequest = request;
    movieList.replaceChildren();
    movieStatus.textContent = tr("Wczytywanie filmów…", "Loading movies…");
    retry.hidden = true;
    submit.disabled = true;

    const url = new URL(form.action);
    url.searchParams.set("sample_movies", "1");
    for (const id of selectedGenreIds()) url.searchParams.append("genres[]", id);

    try {
      const data = await surveyRequest(url, { signal: request.signal });
      if (!data || request.signal.aborted) return;

      const movies = new Map(data.movies.map((movie) => [movie.id, movie]));
      let currentGenre = null;
      for (const movie of movies.values()) {
        if (typeof movie.genre_name === "string" && movie.genre_name && movie.genre_name !== currentGenre) {
          currentGenre = movie.genre_name;
          const headingItem = document.createElement("li");
          headingItem.className = "pt-2 first:pt-0";
          const heading = document.createElement("p");
          heading.className = "text-sm font-semibold text-accent";
          heading.textContent = currentGenre;
          headingItem.append(heading);
          movieList.append(headingItem);
        }
        movieList.append(createSurveyMovieOption(movie, movieAnswers, () => persistDraft("films")));
      }
      movieStatus.textContent = movies.size
        ? tr(
            "Wyświetlono :count najpopularniejszych filmów z wybranych gatunków.",
            "Showing :count top movies from your selected genres.",
            { count: movies.size },
          )
        : tr("Brak przykładowych filmów dla wybranych gatunków.", "No sample movies found for the selected genres.");
    } catch {
      if (request.signal.aborted) return;
      movieStatus.textContent = tr(
        "Nie udało się wczytać filmów. Możesz ponowić próbę lub zapisać same gatunki.",
        "Could not load movies. You can retry or save your genres only.",
      );
      retry.hidden = false;
    } finally {
      if (!request.signal.aborted) submit.disabled = false;
    }
  }

  function setSaving(busy) {
    saving = busy;
    filmFields.disabled = busy;
    back.disabled = busy;
    skip.disabled = busy;
    retry.disabled = busy;
    saveStatus.textContent = busy ? tr("Zapisywanie preferencji…", "Saving preferences…") : "";
  }

  async function saveSurvey(skipAnswers) {
    if (saving || filmStep.hidden || !requireValidGenres()) return;

    const body = new FormData(form);
    if (skipAnswers) {
      for (const radio of movieList.querySelectorAll("input:checked")) body.delete(radio.name);
    }

    saveError.textContent = "";
    setSaving(true);
    saveStatus.focus({ preventScroll: true });

    try {
      const data = await surveyRequest(form.action, { method: "POST", body });
      if (data) throw new Error();
    } catch (error) {
      setSaving(false);
      const fallbackError = tr(
        "Nie udało się zapisać preferencji. Spróbuj ponownie.",
        "Could not save preferences. Please try again.",
      );
      saveError.textContent = error instanceof TypeError || error instanceof SyntaxError
        ? fallbackError
        : error.message || fallbackError;
      saveError.focus();
    }
  }

  genreStep.addEventListener("change", () => {
    genreError.textContent = "";
    updateSelection();
    persistDraft("genres");
  });
  next.addEventListener("click", () => {
    if (!requireValidGenres()) return;
    genreStep.hidden = true;
    filmStep.hidden = false;
    saveError.textContent = "";
    persistDraft("films");
    filmTitle.focus();
    loadMovies();
  });
  back.addEventListener("click", showGenreStep);
  retry.addEventListener("click", () => {
    filmTitle.focus();
    loadMovies();
  });
  skip.addEventListener("click", () => saveSurvey(true));
  form.addEventListener("submit", (event) => {
    event.preventDefault();
    saveSurvey(false);
  });

  restoreDraft();
  window.addEventListener("pageshow", () => updateSelection());
  next.hidden = false;
  updateSelection();
})();
