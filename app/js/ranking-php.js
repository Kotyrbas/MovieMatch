(() => {
  const root = document.querySelector("#ranking-content");
  const configElement = document.querySelector("#ranking-config");
  if (!root || !configElement || typeof initializeMovieRanking !== "function") {
    return;
  }

  let config;
  try {
    config = JSON.parse(configElement.textContent || "{}");
  } catch {
    return;
  }

  const csrfToken = typeof config.csrfToken === "string" ? config.csrfToken : "";
  let initialRatings = Array.isArray(config.initialRatings) ? config.initialRatings : null;
  let initialLoadError = typeof config.loadError === "string" ? config.loadError : null;

  function redirectToLogin(loginUrl) {
    location.assign(loginUrl || "login.php?next=ranking.php");
  }

  const dataSource = {
    async load() {
      if (initialRatings !== null) {
        const snapshot = initialRatings;
        initialRatings = null;
        return snapshot;
      }
      if (initialLoadError !== null) {
        const errorMessage = initialLoadError;
        initialLoadError = null;
        throw new Error(errorMessage);
      }

      const sortSelect = root.querySelector("#ranking-sort");
      const params = new URLSearchParams({ format: "json" });
      if (sortSelect?.value) params.set("sort", sortSelect.value);

      const response = await fetch(`ranking.php?${params}`, {
        headers: {
          Accept: "application/json",
          "X-Requested-With": "XMLHttpRequest",
        },
      });
      const data = await response.json().catch(() => null);

      if (response.status === 401) {
        redirectToLogin(data?.login_url);
        throw new Error(data?.error || "Zaloguj się, aby zobaczyć swoje recenzje.");
      }

      if (!response.ok || !data?.ok || !Array.isArray(data.ratings)) {
        throw new Error(data?.error || "Nie udało się wczytać ocen.");
      }

      return data.ratings;
    },

    movieHref(movieId) {
      return `movie.php?id=${encodeURIComponent(String(movieId))}`;
    },

    async save(movieId, value, signal) {
      const formData = new FormData();
      formData.set("movie_id", String(movieId));
      formData.set("rating", Number(value).toFixed(1));
      formData.set("csrf_token", csrfToken);

      const response = await fetch("rate_movie.php", {
        method: "POST",
        body: formData,
        signal,
        headers: {
          Accept: "application/json",
          "X-Requested-With": "XMLHttpRequest",
        },
      });
      const data = await response.json().catch(() => null);

      if (response.status === 401) {
        redirectToLogin(data?.login_url);
        throw new Error(data?.error || "Zaloguj się, aby zapisać ocenę.");
      }

      if (!response.ok || !data?.ok) {
        throw new Error(data?.error || "Nie udało się zapisać oceny. Spróbuj ponownie.");
      }

      const confirmed = Number(data.rating);
      return Number.isFinite(confirmed) ? confirmed : Number(value);
    },

    async remove(movieId) {
      const formData = new FormData();
      formData.set("movie_id", String(movieId));
      formData.set("csrf_token", csrfToken);

      const response = await fetch("delete_rating.php", {
        method: "POST",
        body: formData,
        headers: {
          Accept: "application/json",
          "X-Requested-With": "XMLHttpRequest",
        },
      });
      const data = await response.json().catch(() => null);

      if (response.status === 401) {
        redirectToLogin(data?.login_url);
        throw new Error(data?.error || "Zaloguj się, aby usunąć ocenę.");
      }

      if (!response.ok || !data?.ok) {
        throw new Error(data?.error || "Nie udało się usunąć oceny. Spróbuj ponownie.");
      }
    },
  };

  initializeMovieRanking(root, dataSource);
})();
