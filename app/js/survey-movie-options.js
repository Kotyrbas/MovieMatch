const surveyMovieTemplate = document.createElement("template");
surveyMovieTemplate.innerHTML = `
  <li class="card-surface min-w-0 rounded-xl p-3.5">
    <div class="flex items-center gap-3">
      <div class="relative grid h-20 w-14 shrink-0 place-items-center overflow-hidden rounded-lg bg-raised">
        <span class="px-1 text-center text-xs text-muted" data-poster-fallback>Brak plakatu</span>
        <img class="movie-poster" data-poster alt="" width="56" height="80" loading="lazy" decoding="async" hidden>
      </div>
      <div class="min-w-0">
        <h2 class="text-lg leading-tight font-bold wrap-anywhere" data-film-title></h2>
        <p class="mt-1 text-sm text-muted wrap-anywhere" data-film-meta></p>
      </div>
    </div>
    <fieldset class="mt-3 grid grid-cols-1 gap-2 sm:grid-cols-2">
      <legend class="sr-only"></legend>
    </fieldset>
    <button type="button" class="action mt-2 text-sm text-focus hover:bg-raised" data-clear-answer hidden>Wyczyść odpowiedź</button>
  </li>
`;

const surveyMovieAnswers = [
  { value: "very_liked", label: "Bardzo mi się podobał", tone: "positive-strong" },
  { value: "liked", label: "Podobał mi się", tone: "positive" },
  { value: "disliked", label: "Nie podobał mi się", tone: "negative" },
  { value: "very_disliked", label: "Bardzo mi się nie podobał", tone: "negative-strong" },
  { value: "unseen", label: "Nie oglądałem / nie mam zdania", tone: "neutral", fullWidth: true },
];

function createSurveyMovieOption(movie, answers, onAnswerChange) {
  const card = surveyMovieTemplate.content.firstElementChild.cloneNode(true);
  const choices = card.querySelector("fieldset");
  const clear = card.querySelector("[data-clear-answer]");
  const previousAnswer = answers.get(movie.id);

  card.querySelector("[data-film-title]").textContent = movie.title;
  card.querySelector("[data-film-meta]").textContent = movie.meta;
  choices.querySelector("legend").textContent = `Twoja opinia o filmie ${movie.title}`;
  showMoviePoster(card.querySelector("[data-poster]"), card.querySelector("[data-poster-fallback]"), movie.poster);

  for (const { value, label, tone, fullWidth } of surveyMovieAnswers) {
    const option = document.createElement("label");
    const radio = document.createElement("input");
    option.className = fullWidth ? "survey-choice sm:col-span-2" : "survey-choice";
    option.dataset.tone = tone;
    radio.type = "radio";
    radio.className = "size-4 shrink-0 accent-accent";
    radio.name = `movie_responses[${movie.id}]`;
    radio.value = value;
    radio.checked = previousAnswer === value;
    radio.addEventListener("change", () => {
      answers.set(movie.id, value);
      clear.hidden = false;
      if (typeof onAnswerChange === "function") onAnswerChange();
    });
    const text = document.createElement("span");
    text.textContent = label;
    option.append(radio, text);
    choices.append(option);
  }

  clear.hidden = !previousAnswer;
  clear.setAttribute("aria-label", `Wyczyść odpowiedź dla filmu ${movie.title}`);
  clear.addEventListener("click", () => {
    const radio = choices.querySelector("input:checked");
    if (!radio) return;
    radio.checked = false;
    answers.delete(movie.id);
    clear.hidden = true;
    if (typeof onAnswerChange === "function") onAnswerChange();
    radio.focus();
  });

  return card;
}
