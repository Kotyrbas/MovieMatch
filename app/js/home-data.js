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
    reason: "Na podstawie Twoich ocen",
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

function createHomeDataSource(requests = {}, demoOptions = {}) {
  const personalOperations = ["recommendation", "rejectRecommendation", "resetRecommendations"];
  const usesRemoteRecommendations = personalOperations.some((operation) => requests[operation]);
  let demoRecommendations;

  // Po uzgodnieniu PHP przekaż opis żądania. Funkcja decode mapuje odpowiedź na dane widoku.
  async function load(operation, demo, ...args) {
    const request = requests[operation];
    if (!request) return demo(...args);

    const { input, init, decode } = request(...args);
    const response = await fetch(input, init);
    if (!response.ok) {
      const error = new Error(`HTTP ${response.status}`);
      error.status = response.status;
      throw error;
    }
    return decode(response);
  }

  function loadPersonal(operation, ...args) {
    return load(operation, () => {
      if (usesRemoteRecommendations) throw new Error("Brak konfiguracji rekomendacji.");
      demoRecommendations ??= createDemoRecommendationSource(demoOptions);
      return demoRecommendations[operation](...args);
    }, ...args);
  }

  return {
    recommendation(currentId) {
      return loadPersonal("recommendation", currentId);
    },
    rejectRecommendation(movieId) {
      return loadPersonal("rejectRecommendation", movieId);
    },
    resetRecommendations() {
      return loadPersonal("resetRecommendations");
    },
    groups() {
      return load("groups", () => demoGroups);
    },
  };
}

function createDemoRecommendationSource({ isRated = () => false, mode } = {}) {
  const key = "moviematch:demo-rejected-movies";
  const rejected = new Set();
  const simulatedFailures = new Set();
  let rejectedInView = false;

  try {
    const stored = JSON.parse(sessionStorage.getItem(key));
    if (Array.isArray(stored)) {
      for (const id of stored) {
        if (typeof id === "string") rejected.add(id);
      }
    }
  } catch {
    // Dane demonstracyjne pozostają dostępne przy zablokowanej pamięci przeglądarki.
  }

  function saveRejected() {
    try {
      sessionStorage.setItem(key, JSON.stringify([...rejected]));
    } catch {
      // W razie blokady pamięci stan odrzuceń jest dostępny w bieżącym widoku.
    }
  }

  async function simulateRequest(operation) {
    await new Promise((resolve) => setTimeout(resolve, 210));
    if (mode === `recommendation-${operation}-error` && !simulatedFailures.has(operation)) {
      simulatedFailures.add(operation);
      throw new Error("Demonstracyjny błąd rekomendacji.");
    }
  }

  return {
    async recommendation() {
      await simulateRequest(rejectedInView && mode === "recommendation-next-error" ? "next" : "load");
      const film = demoFilms.find((item) => !rejected.has(item.id) && !isRated(item));
      if (film && mode === "recommendation-no-poster") {
        return { ...film, cover: null, mobileCover: null };
      }
      return film ?? null;
    },
    async rejectRecommendation(movieId) {
      await simulateRequest("reject");
      rejected.add(movieId);
      rejectedInView = true;
      saveRejected();
    },
    async resetRecommendations() {
      await simulateRequest("reset");
      rejected.clear();
      rejectedInView = false;
      saveRejected();
    },
  };
}
