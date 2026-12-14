(() => {
  const tr = typeof window.mmTr === "function" ? window.mmTr : (pl) => pl;
  const maxSuggestions = 5;

  async function findMovies(url, params, isDemo, signal) {
    if (isDemo) {
      const { movies } = await loadCatalogPage(params.get("q"), 1, params.getAll("genres[]"));
      return movies;
    }

    url.search = params.toString();
    const response = await fetch(url, { headers: { Accept: "application/json" }, signal });
    if (!response.ok) throw new Error(tr("Nie udało się pobrać filmów.", "Could not load movies."));
    const data = await response.json();
    if (!data.ok || !Array.isArray(data.movies)) throw new Error(tr("Brak listy filmów.", "Missing movie list."));
    return data.movies;
  }

  function initializeMovieSearch(form) {
    const input = form.elements.q;
    const isDemo = form.dataset.movieSearch === "demo";
    const panel = document.createElement("div");
    const list = document.createElement("ul");
    const status = document.createElement("p");
    let timer;
    let request;
    let suggestions = [];
    let activeIndex = -1;

    panel.className = "movie-search-panel";
    panel.hidden = true;
    list.id = `${input.id}-suggestions`;
    list.className = "movie-search-options";
    list.setAttribute("role", "listbox");
    list.setAttribute("aria-label", tr("Podpowiedzi filmów", "Movie suggestions"));
    status.className = "px-3 py-2.5 text-sm text-muted";
    status.setAttribute("role", "status");
    panel.append(list, status);
    form.append(panel);

    input.setAttribute("role", "combobox");
    input.setAttribute("aria-autocomplete", "list");
    input.setAttribute("aria-controls", list.id);
    input.setAttribute("aria-expanded", "false");

    function close() {
      clearTimeout(timer);
      request?.abort();
      request = null;
      suggestions = [];
      activeIndex = -1;
      panel.hidden = true;
      list.replaceChildren();
      status.textContent = "";
      input.setAttribute("aria-expanded", "false");
      input.removeAttribute("aria-activedescendant");
    }

    function showMessage(message) {
      list.hidden = true;
      status.hidden = false;
      panel.hidden = false;
      status.textContent = message;
    }

    function openMovie(index) {
      const href = suggestions[index].href;
      close();
      location.assign(href);
    }

    function render(movies, params) {
      suggestions = movies.slice(0, maxSuggestions).map((movie, index) => {
        const href = new URL(isDemo ? "movie.html" : "movie.php", form.action);
        href.search = params.toString();
        href.searchParams.set("id", movie.id);

        const option = document.createElement("li");
        option.id = `${list.id}-${index}`;
        option.className = "movie-search-option";
        option.setAttribute("role", "option");
        option.setAttribute("aria-selected", "false");
        const title = document.createElement("span");
        title.textContent = movie.title;
        option.append(title);

        const year = movie.release_year ?? movie.meta?.match(/^\d{4}(?=\s|$)/)?.[0];
        if (year) {
          const date = document.createElement("span");
          date.className = "shrink-0 text-muted";
          date.textContent = year;
          option.append(date);
        }

        option.addEventListener("mousedown", (event) => event.preventDefault());
        option.addEventListener("click", () => openMovie(index));
        return { href, option };
      });

      if (!suggestions.length) {
        showMessage(tr("Brak pasujących filmów.", "No matching movies."));
        return;
      }

      list.replaceChildren(...suggestions.map(({ option }) => option));
      status.hidden = true;
      list.hidden = false;
      panel.hidden = false;
      input.setAttribute("aria-expanded", "true");
    }

    function scheduleSearch() {
      close();
      const query = input.value.trim();
      if (!query) return;

      const params = new URLSearchParams(new FormData(form));
      params.set("q", query);
      params.delete("page");
      request = new AbortController();
      const { signal } = request;

      timer = setTimeout(async () => {
        try {
          const movies = await findMovies(new URL(form.action), params, isDemo, signal);
          if (!signal.aborted) render(movies, params);
        } catch {
          if (!signal.aborted) showMessage(tr("Nie udało się wczytać podpowiedzi.", "Could not load suggestions."));
        }
      }, isDemo ? 0 : 250);
    }

    input.addEventListener("input", (event) => {
      if (!event.isComposing) scheduleSearch();
    });
    input.addEventListener("compositionstart", close);
    input.addEventListener("compositionend", scheduleSearch);
    input.addEventListener("focusout", close);
    input.addEventListener("keydown", (event) => {
      if (event.isComposing) return;
      if (event.key === "Escape" && (request || !panel.hidden)) {
        event.preventDefault();
        close();
      }
      if (event.key === "Enter" && activeIndex >= 0) {
        event.preventDefault();
        openMovie(activeIndex);
      }
      if (!suggestions.length || (event.key !== "ArrowDown" && event.key !== "ArrowUp")) return;

      event.preventDefault();
      suggestions[activeIndex]?.option.setAttribute("aria-selected", "false");
      const direction = event.key === "ArrowDown" ? 1 : -1;
      const next = activeIndex < 0 && direction < 0 ? suggestions.length - 1 : activeIndex + direction;
      activeIndex = Math.max(0, Math.min(next, suggestions.length - 1));
      const { option } = suggestions[activeIndex];
      option.setAttribute("aria-selected", "true");
      input.setAttribute("aria-activedescendant", option.id);
      option.scrollIntoView({ block: "nearest" });
    });
    form.addEventListener("submit", close);
    window.addEventListener("popstate", close);
    window.addEventListener("pagehide", close);
  }

  document.querySelectorAll("form[data-movie-search]").forEach(initializeMovieSearch);
})();
