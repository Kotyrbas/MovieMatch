const movieRating = document.querySelector("#movie-rating");
const movieRatingValue = document.querySelector("#movie-rating-value");
const movieRatingAction = document.querySelector("#movie-rating-action");
const movieRatingHint = document.querySelector("#movie-rating-hint");
const ratingDialog = document.querySelector("#rating-dialog");
const ratingTitle = document.querySelector("#rating-title");
const ratingMovieTitle = document.querySelector("#rating-movie-title");
const ratingForm = document.querySelector("#rating-form");
const ratingNumber = document.querySelector("#rating-number");
const ratingRange = document.querySelector("#rating-range");
const ratingError = document.querySelector("#rating-error");
const ratingStatus = document.querySelector("#rating-status");
const ratingSave = document.querySelector("#rating-save");
const ratingCancel = document.querySelector("#rating-cancel");
const ratingClose = document.querySelector("#rating-close");
const ratingFormat = new Intl.NumberFormat("pl-PL", { minimumFractionDigits: 1, maximumFractionDigits: 1 });

let ratedMovie;
let savedRating = null;
let saveRequest = null;

function showSavedRating(value) {
  savedRating = value;
  movieRating.hidden = value == null;
  movieRatingValue.textContent = value == null ? "" : `${ratingFormat.format(value)} / 10`;
  movieRatingAction.textContent = value == null ? "Oceń film" : "Edytuj ocenę";
}

function prepareMovieRating(movie) {
  ratedMovie = movie;
  showSavedRating(canRateMovies() ? movie.userRating : null);
  movieRatingHint.textContent = canRateMovies()
    ? "Tryb demonstracyjny. Oceny są przechowywane w tej karcie."
    : "Tryb demonstracyjny: gość. Ocenianie wymaga zalogowania.";
  movieRatingAction.disabled = false;
  if (!canRateMovies()) movieRatingAction.removeAttribute("aria-haspopup");
}

function syncRatingRange(value) {
  ratingRange.value = value;
  const percentage = (ratingRange.valueAsNumber - 1) / 9 * 100;
  ratingRange.style.setProperty("--rating-fill", `${percentage}%`);
  ratingRange.setAttribute("aria-valuetext", ratingFormat.format(value));
}

function showRatingError(message) {
  ratingError.textContent = message;
  if (message) ratingNumber.setAttribute("aria-invalid", "true");
  else ratingNumber.removeAttribute("aria-invalid");
  ratingSave.disabled = Boolean(message || saveRequest);
}

function validateRating() {
  const entered = ratingNumber.value.trim();
  const value = Number(entered.replace(",", "."));

  if (!entered) {
    showRatingError("Wpisz ocenę.");
  } else if (!/^\d+(?:[.,]\d)?$/.test(entered) || value < 1 || value > 10) {
    showRatingError("Wpisz ocenę od 1,0 do 10,0 z dokładnością do 0,1.");
  } else {
    syncRatingRange(value);
    showRatingError("");
    return value;
  }
  return null;
}

function setRatingDraft(value) {
  syncRatingRange(value);
  ratingNumber.value = ratingFormat.format(value);
  ratingStatus.textContent = "";
  showRatingError("");
}

function setRatingBusy(busy) {
  ratingNumber.disabled = busy;
  ratingRange.disabled = busy;
  ratingSave.disabled = busy;
}

function closeRatingDialog() {
  saveRequest?.abort();
  saveRequest = null;
  ratingDialog.close();
  movieRatingAction.focus();
}

window.addEventListener("pageshow", (event) => {
  if (event.persisted && ratedMovie) showSavedRating(readMovieRating(ratedMovie));
});

movieRatingAction.addEventListener("click", () => {
  if (!canRateMovies()) {
    location.href = "login.html";
    return;
  }

  ratingTitle.textContent = movieRatingAction.textContent;
  ratingMovieTitle.textContent = ratedMovie.title;
  setRatingBusy(false);
  setRatingDraft(savedRating ?? 5.5);
  ratingDialog.showModal();
  ratingNumber.select();
});

ratingNumber.addEventListener("input", () => {
  ratingStatus.textContent = "";
  validateRating();
});
ratingNumber.addEventListener("keydown", (event) => {
  if (event.key !== "ArrowUp" && event.key !== "ArrowDown") return;
  event.preventDefault();
  const step = event.key === "ArrowUp" ? 1 : -1;
  const ticks = Math.round(ratingRange.valueAsNumber * 10) + step;
  setRatingDraft(Math.min(100, Math.max(10, ticks)) / 10);
});
ratingRange.addEventListener("input", () => setRatingDraft(ratingRange.valueAsNumber));

ratingForm.addEventListener("submit", async (event) => {
  event.preventDefault();
  if (saveRequest) return;
  const value = validateRating();
  if (value == null) {
    ratingNumber.focus();
    return;
  }

  const request = new AbortController();
  saveRequest = request;
  ratingCancel.focus();
  setRatingBusy(true);
  ratingStatus.textContent = "Zapisywanie oceny demonstracyjnej…";
  try {
    const confirmedRating = await saveMovieRating(ratedMovie.id, value, request.signal);
    if (request.signal.aborted) return;
    showSavedRating(confirmedRating);
    movieRatingHint.textContent = "Zapisano ocenę demonstracyjną w tej karcie.";
    saveRequest = null;
    closeRatingDialog();
  } catch {
    if (request.signal.aborted) return;
    saveRequest = null;
    setRatingBusy(false);
    ratingStatus.textContent = "Nie udało się zapisać oceny. Spróbuj ponownie.";
    ratingSave.focus();
  }
});

ratingCancel.addEventListener("click", closeRatingDialog);
ratingClose.addEventListener("click", closeRatingDialog);
ratingDialog.addEventListener("cancel", (event) => {
  event.preventDefault();
  closeRatingDialog();
});
ratingDialog.addEventListener("keydown", (event) => {
  if (event.key !== "Tab") return;
  const controls = [...ratingDialog.querySelectorAll("button:not(:disabled), input:not(:disabled)")];
  const first = controls[0];
  const last = controls.at(-1);
  if (event.shiftKey && document.activeElement === first) {
    event.preventDefault();
    last.focus();
  } else if (!event.shiftKey && document.activeElement === last) {
    event.preventDefault();
    first.focus();
  }
});
