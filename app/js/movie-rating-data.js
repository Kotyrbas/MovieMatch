const requestedDemoMode = new URLSearchParams(location.search).get("demo");
const demoRatingMode = ["guest", "save-error"].includes(requestedDemoMode) ? requestedDemoMode : null;
const demoRatingOverrides = new Map();
let demoSaveFailed = false;

function canRateMovies() {
  // Przy integracji odczytaj stan sesji z PHP. Parametr demo nie oznacza uwierzytelnienia.
  return demoRatingMode !== "guest";
}

function demoRatingKey(movieId) {
  return `moviematch:demo-rating:${movieId}`;
}

function readMovieRating(movie) {
  // Docelowo bieżąca ocena użytkownika jest częścią danych filmu zwróconych przez PHP.
  if (!canRateMovies()) return null;
  const cached = demoRatingOverrides.get(movie.id);
  if (cached != null) return cached;

  try {
    const value = Number(sessionStorage.getItem(demoRatingKey(movie.id)));
    if (value >= 1 && value <= 10 && Number.isInteger(value * 10)) return value;
  } catch {
    // Gdy przeglądarka blokuje pamięć karty, używamy wyłącznie pamięci bieżącego widoku.
  }

  return movie.userRating ?? null;
}

async function saveMovieRating(movieId, value, signal) {
  // PHP obsłuży dodanie i zmianę oceny po ID filmu. Zwróć potwierdzoną wartość.
  // Błąd odpowiedzi przekaż do formularza, aby użytkownik mógł ponowić zapis.
  await new Promise((resolve) => setTimeout(resolve, 450));
  signal.throwIfAborted();

  if (demoRatingMode === "save-error" && !demoSaveFailed) {
    demoSaveFailed = true;
    throw new Error("Demonstracyjny błąd zapisu oceny.");
  }

  try {
    sessionStorage.setItem(demoRatingKey(movieId), String(value));
  } catch {
    demoRatingOverrides.set(movieId, value);
  }
  return value;
}
