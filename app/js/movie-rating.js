const movieRating = document.querySelector("#movie-rating");
const movieRatingValue = document.querySelector("#movie-rating-value");
const movieRatingAction = document.querySelector("#movie-rating-action");
const movieRatingHint = document.querySelector("#movie-rating-hint");
const ratingFormat = new Intl.NumberFormat("pl-PL", { minimumFractionDigits: 1, maximumFractionDigits: 1 });
let ratedMovie;
let savedRating = null;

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

const openMovieRating = createMovieRatingDialog({
  save: saveMovieRating,
  pendingMessage: "Zapisywanie oceny demonstracyjnej…",
  onSaved(movie, value) {
    showSavedRating(value);
    movieRatingHint.textContent = "Zapisano ocenę demonstracyjną w tej karcie.";
  },
});

window.addEventListener("pageshow", (event) => {
  if (event.persisted && ratedMovie) showSavedRating(readMovieRating(ratedMovie));
});

movieRatingAction.addEventListener("click", () => {
  if (!canRateMovies()) {
    location.href = "login.html";
    return;
  }
  openMovieRating(ratedMovie, savedRating, () => movieRatingAction);
});
