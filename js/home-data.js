// Dane demonstracyjne strony. Identyfikatory są niezależne od wyświetlanych nazw.
const demoFilms = [
  {
    id: "film-ostatnie-swiatlo",
    title: "Ostatnie światło",
    match: "94% dopasowania",
    meta: "2025 · Thriller · 108 min",
    reason: "Na podstawie Twoich ocen",
    cover: "./assets/ostatnie-swiatlo.jpg",
    mobileCover: "./assets/ostatnie-swiatlo-mobile.jpg",
    alt: "Sylwetka na ulicy w deszczu na tle zachodzącego słońca",
  },
  {
    id: "film-swiatlo-nad-zatoka",
    title: "Światło nad zatoką",
    match: "89% dopasowania",
    meta: "2025 · Dramat · 104 min",
    reason: "Przykładowe dopasowanie",
    cover: "./assets/swiatlo-nad-zatoka.jpg",
    alt: "Dwie osoby patrzą na zatokę podczas zachodu słońca",
  },
];

const demoGroups = [
  {
    id: "grupa-piatkowe-kino",
    name: "Piątkowe kino",
    summary: "Grupa stała · 4 osoby",
    temporary: false,
  },
  {
    id: "grupa-wieczorny-seans",
    name: "Wieczorny seans",
    summary: "Grupa tymczasowa · Wygasa za 6 godz.",
    temporary: true,
  },
];

function normalizeTitle(value) {
  return value.toLocaleLowerCase("pl").normalize("NFD").replace(/\p{Diacritic}/gu, "").replaceAll("ł", "l");
}

function createHomeDataSource(requests = {}) {
  // Po uzgodnieniu PHP przekaż opis żądania. Funkcja decode mapuje odpowiedź na dane widoku.
  async function load(operation, demo, ...args) {
    const request = requests[operation];
    if (!request) return demo(...args);

    const { input, init, decode } = request(...args);
    const response = await fetch(input, init);
    if (!response.ok) throw new Error(`HTTP ${response.status}`);
    return decode(response);
  }

  return {
    recommendation(currentId) {
      return load("recommendation", (id) => {
        const index = demoFilms.findIndex((film) => film.id === id);
        return demoFilms[index + 1] ?? demoFilms[0] ?? null;
      }, currentId);
    },
    groups() {
      return load("groups", () => demoGroups);
    },
    searchTitles(query) {
      return load("searchTitles", (phrase) => {
        const normalizedQuery = normalizeTitle(phrase);
        return demoFilms.filter((film) => normalizeTitle(film.title).includes(normalizedQuery));
      }, query);
    },
  };
}
