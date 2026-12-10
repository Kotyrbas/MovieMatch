(() => {
  const demoMode = new URLSearchParams(location.search).get("demo");
  if (demoMode === "guest") {
    location.replace("login.html");
    return;
  }

  const minimumGenres = 3;
  const genreStep = document.getElementById("survey-genre-step");
  const filmStep = document.getElementById("survey-film-step");
  const genreForm = document.getElementById("survey-genre-form");
  const filmForm = document.getElementById("survey-film-form");
  const filmFields = document.getElementById("survey-film-fields");
  const options = document.getElementById("survey-genres");
  const optionTemplate = document.getElementById("survey-genre-option");
  const count = document.getElementById("survey-genre-count");
  const error = document.getElementById("survey-genre-error");
  const next = document.getElementById("survey-next");
  const back = document.getElementById("survey-back");
  const skip = document.getElementById("survey-skip");
  const saveStatus = document.getElementById("survey-save-status");
  const saveError = document.getElementById("survey-save-error");
  const movieList = document.getElementById("survey-films");
  const emptyMovies = document.getElementById("survey-films-empty");
  const movieAnswers = new Map();
  const answerOptions = [
    { value: "very_liked", seen: 1, liked: 1, reaction_score: 2 },
    { value: "liked", seen: 1, liked: 1, reaction_score: 1 },
    { value: "disliked", seen: 1, liked: 0, reaction_score: -1 },
    { value: "very_disliked", seen: 1, liked: 0, reaction_score: -2 },
    { value: "unseen", seen: 0, liked: null, reaction_score: 0 },
  ];
  let saving = false;
  let failNextSave = demoMode === "survey-save-error";

  if (redirectFromCompletedSurvey()) return;

  for (const { id, name } of catalogDemoGenres) {
    const option = optionTemplate.content.cloneNode(true);
    option.querySelector("input").value = id;
    option.querySelector("[data-genre-name]").textContent = name;
    options.append(option);
  }

  function selectedGenreIds() {
    return new Set(new FormData(genreForm).getAll("genre_ids[]"));
  }

  function selectedGenres(ids = selectedGenreIds()) {
    return catalogDemoGenres.filter(({ id }) => ids.has(id));
  }

  function updateSelection() {
    const selected = selectedGenres().length;
    const canContinue = selected >= minimumGenres;
    next.disabled = !canContinue;
    count.textContent = canContinue ? `Wybrano: ${selected}` : `Wybrano ${selected} z ${minimumGenres}`;
    count.classList.toggle("text-match", canContinue);
    count.classList.toggle("text-focus", !canContinue);
    if (canContinue) error.textContent = "";
  }

  function createMovieOption(movie, selected) {
    const genreNames = movie.genreIds.filter((id) => selected.has(id)).map((id) => selected.get(id));
    return createSurveyMovieOption({
      id: movie.id,
      title: movie.title,
      meta: `${movie.releaseYear} · ${genreNames.join(", ")}`,
      poster: movie.posterPath ? `https://image.tmdb.org/t/p/w500${movie.posterPath}` : null,
    }, movieAnswers);
  }

  function matchingMovies(genreIds) {
    return surveyDemoMovies.filter((movie) => movie.genreIds.some((id) => genreIds.has(id)));
  }

  function showMovies(selection) {
    const selected = new Map(selection.map(({ id, name }) => [id, name]));
    const matches = matchingMovies(selected);
    movieList.replaceChildren(...matches.map((movie) => createMovieOption(movie, selected)));
    movieList.hidden = matches.length === 0;
    emptyMovies.hidden = matches.length > 0;
    skip.hidden = matches.length === 0;
  }

  function requireValidGenres() {
    const ids = selectedGenreIds();
    const selection = selectedGenres(ids);
    if (selection.length >= minimumGenres && selection.length === ids.size) return selection;

    filmStep.hidden = true;
    genreStep.hidden = false;
    error.textContent = "Wybierz co najmniej 3 dostępne gatunki, aby przejść dalej.";
    options.querySelector("input:not(:checked)")?.focus();
    return null;
  }

  function redirectFromCompletedSurvey() {
    if (!hasCompletedDemoSurvey()) return false;
    genreStep.hidden = true;
    filmStep.hidden = true;
    location.replace("../index.html");
    return true;
  }

  function setSaving(busy) {
    saving = busy;
    filmFields.disabled = busy;
    back.disabled = busy;
    skip.disabled = busy;
    saveStatus.textContent = busy ? "Zapisywanie preferencji…" : "";
  }

  genreForm.addEventListener("change", updateSelection);
  genreForm.addEventListener("submit", (event) => {
    event.preventDefault();
    const selection = requireValidGenres();
    if (!selection) return;
    saveError.textContent = "";
    showMovies(selection);
    genreStep.hidden = true;
    filmStep.hidden = false;
    document.getElementById("survey-film-title").focus();
  });

  back.addEventListener("click", () => {
    filmStep.hidden = true;
    genreStep.hidden = false;
    next.focus();
  });

  async function saveSurvey(skipAnswers) {
    if (saving || redirectFromCompletedSurvey()) return;
    const selection = requireValidGenres();
    if (!selection) return;

    const ids = new Set(selection.map(({ id }) => id));
    const movieResponses = skipAnswers ? [] : matchingMovies(ids).flatMap(({ id }) => {
      const answer = answerOptions.find(({ value }) => value === movieAnswers.get(id));
      return answer ? [{ movie_id: id, seen: answer.seen, liked: answer.liked }] : [];
    });

    saveError.textContent = "";
    setSaving(true);
    saveStatus.focus({ preventScroll: true });

    try {
      await new Promise((resolve) => setTimeout(resolve, 450));
      if (failNextSave) {
        failNextSave = false;
        throw new Error("Demonstracyjny błąd zapisu ankiety.");
      }
      if (redirectFromCompletedSurvey()) return;
      completeDemoSurvey(Array.from(ids, Number), movieResponses);
      location.replace("../index.html#survey-completed");
    } catch {
      setSaving(false);
      saveError.textContent = "Nie udało się zapisać preferencji. Spróbuj ponownie.";
      saveError.focus();
    }
  }

  filmForm.addEventListener("submit", (event) => {
    event.preventDefault();
    saveSurvey(false);
  });
  skip.addEventListener("click", () => saveSurvey(true));

  window.addEventListener("pageshow", () => {
    if (!redirectFromCompletedSurvey()) updateSelection();
  });
  updateSelection();
})();
