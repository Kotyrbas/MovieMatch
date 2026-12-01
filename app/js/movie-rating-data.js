const requestedDemoMode = new URLSearchParams(location.search).get("demo");
const demoRatingMode = ["guest", "save-error", "load-error", "delete-error"].includes(requestedDemoMode) ? requestedDemoMode : null;
const demoRatingOverrides = new Map();
const demoRatingDates = {
  "film-cisza-nad-miastem": "2026-11-27T12:00:00Z",
  "film-zimne-morze": "2026-11-25T12:00:00Z",
  "film-przed-switaniem": "2026-11-24T12:00:00Z",
  "film-polnocny-peron": "2026-11-22T12:00:00Z",
};
let demoSaveFailed = false;
let demoDeleteFailed = false;

function canRateMovies() {
  // Przy integracji odczytaj stan sesji z PHP. Parametr demo nie oznacza uwierzytelnienia.
  return demoRatingMode !== "guest";
}

function demoRatingKey(movieId) {
  return `moviematch:demo-rating:${movieId}`;
}

function readStoredDemoRating(movieId) {
  if (demoRatingOverrides.has(movieId)) return demoRatingOverrides.get(movieId);

  try {
    const stored = JSON.parse(sessionStorage.getItem(demoRatingKey(movieId)));
    if (stored?.rating === null) return { rating: null, createdAt: null };
    const rating = typeof stored === "number" ? stored : stored?.rating;
    if (typeof rating === "number" && rating >= 1 && rating <= 10 && Number.isInteger(rating * 10)) {
      return { rating, createdAt: stored?.createdAt ?? demoRatingDates[movieId] ?? null };
    }
  } catch {
    // Niedostępny lub uszkodzony zapis zastępują dane demonstracyjne.
  }
  return null;
}

function readMovieRatingEntry(movie) {
  if (!canRateMovies()) return { rating: null, createdAt: null };
  return readStoredDemoRating(movie.id) ?? {
    rating: movie.userRating ?? null,
    createdAt: demoRatingDates[movie.id] ?? null,
  };
}

function readMovieRating(movie) {
  return readMovieRatingEntry(movie).rating;
}

function writeDemoRating(movieId, record) {
  try {
    sessionStorage.setItem(demoRatingKey(movieId), JSON.stringify(record));
    demoRatingOverrides.delete(movieId);
  } catch {
    demoRatingOverrides.set(movieId, record);
  }
}

async function saveMovieRating(movieId, value, signal) {
  await new Promise((resolve) => setTimeout(resolve, 450));
  signal.throwIfAborted();

  if (demoRatingMode === "save-error" && !demoSaveFailed) {
    demoSaveFailed = true;
    throw new Error("Nie udało się zapisać oceny. Spróbuj ponownie.");
  }

  const previous = readStoredDemoRating(movieId);
  const firstRatingDate = demoRatingDates[movieId] ?? new Date().toISOString();
  let createdAt = firstRatingDate;
  if (previous) {
    createdAt = previous.rating === null ? new Date().toISOString() : previous.createdAt;
  }
  writeDemoRating(movieId, { rating: value, createdAt });
  return value;
}

async function deleteDemoMovieRating(movieId) {
  await new Promise((resolve) => setTimeout(resolve, 450));
  if (demoRatingMode === "delete-error" && !demoDeleteFailed) {
    demoDeleteFailed = true;
    throw new Error("Nie udało się usunąć oceny. Spróbuj ponownie.");
  }
  // Zapis braku oceny zapobiega przywróceniu wartości przykładowej po przejściu do katalogu.
  writeDemoRating(movieId, { rating: null, createdAt: null });
}
