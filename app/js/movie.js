const movieParams = new URLSearchParams(location.search);
const movieId = movieParams.get("id");
const movieSearchInput = document.querySelector("#movie-query");
const movieDetails = document.querySelector("#movie-details");
const movieState = document.querySelector("#movie-state");
const movieStateTitle = document.querySelector("#movie-state-title");
const movieStatus = document.querySelector("#movie-status");
const movieRetry = document.querySelector("#movie-retry");
const movieTitle = document.querySelector("#movie-title");
const movieMeta = document.querySelector("#movie-meta");
const movieOverview = document.querySelector("#movie-overview");
const moviePoster = document.querySelector("#movie-poster");
const moviePosterFallback = document.querySelector("#movie-poster-fallback");

function restoreCatalogLinks() {
  const returnParams = new URLSearchParams();
  const query = (movieParams.get("q") ?? "").slice(0, movieSearchInput.maxLength).trim();
  const page = Number(movieParams.get("page"));
  const genreIds = normalizeCatalogGenreIds(movieParams.getAll("genres[]"), catalogDemoGenres);

  if (query) returnParams.set("q", query);
  appendCatalogGenreParams(returnParams, genreIds);
  if (Number.isSafeInteger(page) && page > 1) returnParams.set("page", page);
  movieSearchInput.value = query;
  setCatalogSearchGenres(movieSearchInput.form, genreIds);

  if (demoRatingMode) {
    returnParams.set("demo", demoRatingMode);
    const searchDemo = document.querySelector("#movie-search [name=demo]");
    searchDemo.value = demoRatingMode;
    searchDemo.disabled = false;
  }

  const catalogUrl = new URL("movies.html", location.href);
  catalogUrl.search = returnParams.toString();
  document.querySelectorAll("[data-catalog-link]").forEach((link) => {
    link.href = catalogUrl.href;
  });
  catalogUrl.hash = "filters";
  document.querySelectorAll("[data-catalog-filter-link]").forEach((link) => {
    link.href = catalogUrl.href;
  });
}

function renderMovieDetails(movie) {
  document.title = `${movie.title} — MovieMatch`;
  movieTitle.textContent = movie.title;
  movieMeta.textContent = movie.meta ?? "";
  movieMeta.hidden = !movie.meta;
  movieOverview.textContent = movie.overview || "Opis niedostępny.";
  movieOverview.classList.toggle("text-muted", !movie.overview);

  if (movie.poster) {
    moviePoster.addEventListener("error", () => {
      moviePoster.hidden = true;
      moviePosterFallback.hidden = false;
    }, { once: true });
    moviePoster.src = movie.poster;
    moviePoster.hidden = false;
    moviePosterFallback.hidden = true;
  }

  prepareMovieRating(movie);
}

async function showMovie() {
  movieRetry.hidden = true;

  if (movieParams.getAll("id").length > 1 || (movieId && !/^[a-z0-9]+(?:-[a-z0-9]+)*$/.test(movieId)) || movieId?.length > 120) {
    movieStatus.textContent = "Nieprawidłowy identyfikator filmu.";
    movieDetails.setAttribute("aria-busy", "false");
    return;
  }
  if (!movieId) {
    movieStatus.textContent = "Brakuje identyfikatora filmu. Wybierz film z katalogu.";
    movieDetails.setAttribute("aria-busy", "false");
    return;
  }

  movieStatus.textContent = "Ładowanie filmu…";
  movieDetails.setAttribute("aria-busy", "true");

  try {
    const movie = await loadMovieDetails(movieId);
    if (!movie) {
      movieStatus.textContent = "Nie znaleziono filmu.";
      return;
    }

    renderMovieDetails(movie);
    movieState.hidden = true;
    movieDetails.hidden = false;
  } catch {
    movieStatus.textContent = "Nie udało się wczytać szczegółów filmu.";
    movieRetry.hidden = false;
  } finally {
    movieDetails.setAttribute("aria-busy", "false");
  }
}

movieRetry.addEventListener("click", async () => {
  movieStateTitle.focus();
  await showMovie();
  if (!movieDetails.hidden) movieTitle.focus();
});

restoreCatalogLinks();
showMovie();
