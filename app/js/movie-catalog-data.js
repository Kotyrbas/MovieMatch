const CATALOG_PAGE_SIZE = 20;
const catalogAssetsBase = new URL("../", document.currentScript.src);

// Filmy ze strony głównej korzystają z tych samych identyfikatorów, metadanych i grafik.
const homeMovieVotes = {
  "film-ostatnie-swiatlo": 1780,
  "film-swiatlo-nad-zatoka": 3860,
};

const catalogDemoMovies = [
  ...demoFilms.map(({ id, title, meta, cover }) => ({
    id, title, meta, voteCount: homeMovieVotes[id],
    poster: cover,
  })),
  {
    id: "film-na-horyzoncie", title: "Na horyzoncie", meta: "2020 · Dramat · 104 min",
    voteCount: 4300, poster: "./assets/catalog/na-horyzoncie.jpg",
  },
  {
    id: "film-zimne-morze", title: "Zimne morze", meta: "2021 · Thriller · 118 min",
    voteCount: 5140, poster: "./assets/catalog/zimne-morze.jpg", userRating: 9.2,
  },
  {
    id: "film-cisza-nad-miastem", title: "Cisza nad miastem", meta: "2024 · Dramat · 102 min",
    voteCount: 4720, poster: "./assets/catalog/cisza-nad-miastem.jpg", userRating: 7.4,
    overview: "Po latach spędzonych z dala od domu mężczyzna wraca do rodzinnego miasta, by zmierzyć się z przeszłością i odbudować więź z bliskimi.",
  },
  {
    id: "film-polnocny-peron", title: "Północny peron", meta: "2019 · Dramat",
    voteCount: 3550, poster: "./assets/catalog/polnocny-peron.jpg", userRating: 8.6,
  },
  {
    id: "film-latarnia", title: "Latarnia", meta: "2018 · Thriller · 106 min",
    voteCount: 3190, poster: "./assets/catalog/latarnia.jpg",
  },
  {
    id: "film-powrot-do-portu", title: "Powrót do portu", meta: "2019 · Kryminał · 112 min",
    voteCount: 3120, poster: "./assets/catalog/powrot-do-portu.jpg",
  },
  { id: "film-przed-switaniem", title: "Przed świtaniem", meta: "2023 · Dramat", voteCount: 2980, userRating: 8.1 },
  { id: "film-echo-w-gorach", title: "Echo w górach", meta: "2022 · Przygodowy", voteCount: 2510 },
  { id: "film-po-drugiej-stronie", title: "Po drugiej stronie", meta: "2021 · Sci-fi", voteCount: 2270 },
  { id: "film-letni-deszcz", title: "Letni deszcz", meta: "2020 · Komedia", voteCount: 2010 },
  { id: "film-za-ostatnim-mostem", title: "Za ostatnim mostem", meta: "2017 · Kryminał", voteCount: 1590 },
  { id: "film-miasto-z-papieru", title: "Miasto z papieru", meta: "2024 · Animacja", voteCount: 1470 },
  { id: "film-znikajacy-punkt", title: "Znikający punkt", meta: "2019 · Thriller", voteCount: 1310 },
  { id: "film-przez-okno", title: "Przez okno", meta: "2021 · Dramat", voteCount: 1220 },
  { id: "film-bal-nad-rzeka", title: "Bal nad rzeką", meta: "2018 · Komedia", voteCount: 1080 },
  { id: "film-dni-bez-konca", title: "Dni bez końca", meta: "2022 · Dramat", voteCount: 960 },
  { id: "film-wysoka-fala", title: "Wysoka fala", meta: "2016 · Przygodowy", voteCount: 840 },
  { id: "film-pod-niebem", title: "Pod niebem", meta: "2023 · Dokumentalny", voteCount: 720 },
  { id: "film-slad-na-sniegu", title: "Ślad na śniegu", meta: "2020 · Kryminał", voteCount: 640 },
  { id: "film-ostatni-kurs", title: "Ostatni kurs", meta: "2022 · Kryminał", voteCount: 520 },
  { id: "film-maly-ksiezyc", title: "Mały księżyc", meta: "2024 · Animacja", voteCount: 430 },
  { id: "film-ogien-na-wodzie", title: "Ogień na wodzie", meta: "2018 · Dramat", voteCount: 350 },
  { id: "film-godzina-ciszy", title: "Godzina ciszy", meta: "2021 · Dramat", voteCount: 290 },
].map((movie) => movie.poster ? { ...movie, poster: new URL(movie.poster, catalogAssetsBase).href } : movie)
  .sort((first, second) => second.voteCount - first.voteCount);

function normalizeTitle(value) {
  return value.toLocaleLowerCase("pl").normalize("NFD").replace(/\p{Diacritic}/gu, "").replaceAll("ł", "l");
}

async function loadCatalogPage(query, requestedPage) {
  // Po uzgodnieniu z zespołem pobierz z PHP jedną stronę wyników. Zmapuj plakat i ocenę
  // zalogowanego użytkownika na pola widoku. Brak oceny oznacza null lub brak wartości.
  const normalizedQuery = normalizeTitle(query);
  const matchingMovies = catalogDemoMovies.filter((movie) =>
    normalizeTitle(movie.title).includes(normalizedQuery),
  );
  const total = matchingMovies.length;
  const page = Math.min(requestedPage, Math.max(1, Math.ceil(total / CATALOG_PAGE_SIZE)));
  const first = (page - 1) * CATALOG_PAGE_SIZE;

  const movies = matchingMovies.slice(first, first + CATALOG_PAGE_SIZE).map(withCurrentMovieRating);
  return { movies, total, page };
}

async function loadMovieDetails(movieId) {
  // Po uzgodnieniu integracji pobierz jeden film z PHP po jego identyfikatorze.
  // Zmapuj opis, dostępne metadane, plakat i ocenę użytkownika. Brak filmu zwróć jako null.
  const movie = catalogDemoMovies.find((item) => item.id === movieId);
  return movie ? withCurrentMovieRating(movie) : null;
}

function withCurrentMovieRating(movie) {
  return { ...movie, userRating: readMovieRating(movie) };
}
