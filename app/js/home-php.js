(() => {
  const root = document.querySelector("#home-recommendations");
  const configElement = document.querySelector("#home-recommendation-config");
  if (
    !root ||
    !configElement ||
    typeof createHomeDataSource !== "function" ||
    typeof initializePersonalRecommendations !== "function"
  ) {
    return;
  }

  let config;
  try {
    config = JSON.parse(configElement.textContent || "{}");
  } catch {
    return;
  }

  const isGuest = Boolean(config.guest);
  const csrfToken = typeof config.csrfToken === "string" ? config.csrfToken : "";
  const guestFilm = config.guestFilm && typeof config.guestFilm === "object" ? config.guestFilm : null;

  function mapRecommendation(item) {
    if (!item || typeof item !== "object") return null;
    const matchText = typeof item.match === "string" && item.match
      ? item.match
      : (typeof item.match_percent === "number" ? `${item.match_percent}% dopasowania` : undefined);

    return {
      id: item.id,
      title: String(item.title ?? ""),
      match: matchText,
      meta: typeof item.meta === "string" ? item.meta : "",
      reason: typeof item.reason === "string" ? item.reason : "",
      cover: typeof item.poster === "string" && item.poster ? item.poster : null,
      detailsUrl: typeof item.details_url === "string" && item.details_url
        ? item.details_url
        : `movie.php?id=${encodeURIComponent(String(item.id))}`,
    };
  }

  async function decodeRecommendationResponse(response, allowUndefined = false) {
    const data = await response.json().catch(() => null);
    if (!data || data.ok !== true) {
      throw new Error(data?.error || "Nie udało się pobrać propozycji.");
    }
    if (!Object.prototype.hasOwnProperty.call(data, "recommendation")) {
      return allowUndefined ? undefined : null;
    }
    return data.recommendation ? mapRecommendation(data.recommendation) : null;
  }

  const dataSource = createHomeDataSource({
    recommendation() {
      return {
        input: "api/recommendation.php",
        init: {
          method: "GET",
          headers: {
            Accept: "application/json",
            "X-Requested-With": "XMLHttpRequest",
          },
        },
        decode: (response) => decodeRecommendationResponse(response, false),
      };
    },
    rejectRecommendation(movieId) {
      const formData = new FormData();
      formData.set("movie_id", String(movieId));
      formData.set("csrf_token", csrfToken);
      return {
        input: "api/reject_movie.php",
        init: {
          method: "POST",
          body: formData,
          headers: {
            Accept: "application/json",
            "X-Requested-With": "XMLHttpRequest",
          },
        },
        decode: (response) => decodeRecommendationResponse(response, true),
      };
    },
    resetRecommendations() {
      const formData = new FormData();
      formData.set("action", "reset");
      formData.set("csrf_token", csrfToken);
      return {
        input: "api/reject_movie.php",
        init: {
          method: "POST",
          body: formData,
          headers: {
            Accept: "application/json",
            "X-Requested-With": "XMLHttpRequest",
          },
        },
        decode: (response) => decodeRecommendationResponse(response, true),
      };
    },
  });

  initializePersonalRecommendations(root, dataSource, {
    guest: isGuest,
    guestFilm,
  });
})();
