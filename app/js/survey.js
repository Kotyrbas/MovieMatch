(() => {
  const form = document.querySelector("#survey-form");
  if (!form) return;

  const counter = document.querySelector("#survey-counter");
  const status = document.querySelector("#survey-status");
  const submitButton = document.querySelector("#survey-submit");
  const loadMoviesButton = document.querySelector("#survey-load-movies");
  const moviesSection = document.querySelector("#survey-movies-section");
  const moviesHideButton = document.querySelector("#survey-movies-hide");
  const moviesStatus = document.querySelector("#survey-movies-status");
  const moviesList = document.querySelector("#survey-movies-list");
  const checkboxes = Array.from(form.querySelectorAll("[data-genre-checkbox]"));
  const minGenres = 3;

  let submitting = false;
  let moviesLoadedForKey = "";
  const chosenResponses = new Map();

  function selectedIds() {
    return checkboxes.filter((input) => input.checked).map((input) => input.value);
  }

  function setStatus(message, isError = false) {
    status.textContent = message;
    status.classList.toggle("text-error", isError);
    status.classList.toggle("text-muted", !isError);
  }

  function syncTile(checkbox) {
    const label = checkbox.closest("[data-genre-tile]");
    const check = label?.querySelector("[data-genre-check]");
    if (!label) return;

    const checked = checkbox.checked;
    label.classList.toggle("border-transparent", checked);
    label.classList.toggle("bg-accent", checked);
    label.classList.toggle("text-on-accent", checked);
    label.classList.toggle("border-control", !checked);
    label.classList.toggle("bg-raised", !checked);
    label.classList.toggle("text-ink", !checked);
    if (check) check.hidden = !checked;
  }

  function syncCounter() {
    const count = selectedIds().length;
    counter.textContent = count >= minGenres
      ? `Wybrano gatunków: ${count} (możesz zapisać preferencje)`
      : `Wybierz co najmniej ${minGenres} gatunki (wybrano: ${count}/${minGenres})`;
  }

  function renderSampleMovies(movies) {
    moviesList.replaceChildren();
    if (!movies.length) {
      moviesStatus.textContent = "Brak przykładowych filmów dla wybranych gatunków.";
      return;
    }

    moviesStatus.textContent = "";
    const options = [
      { value: "liked", label: "Podobał mi się" },
      { value: "disliked", label: "Nie podobał mi się" },
      { value: "unseen", label: "Nie widziałem" },
    ];

    for (const movie of movies) {
      const item = document.createElement("li");
      item.className = "rounded-xl border border-line bg-surface p-4";

      const title = document.createElement("p");
      title.className = "font-semibold text-ink wrap-anywhere";
      title.textContent = movie.title;
      item.append(title);

      if (movie.meta) {
        const meta = document.createElement("p");
        meta.className = "mt-0.5 text-xs text-muted";
        meta.textContent = movie.meta;
        item.append(meta);
      }

      const group = document.createElement("div");
      group.className = "mt-2.5 flex flex-wrap gap-2";
      group.setAttribute("role", "radiogroup");
      group.setAttribute("aria-label", `Twoja opinia o filmie ${movie.title}`);

      const movieKey = String(movie.id);
      const savedChoice = chosenResponses.get(movieKey) ?? "";

      for (const option of options) {
        const optionLabel = document.createElement("label");
        const isSelected = savedChoice === option.value;
        optionLabel.className = isSelected
          ? "inline-flex min-h-11 cursor-pointer items-center rounded-xl border border-transparent bg-accent px-3 text-sm font-semibold text-on-accent"
          : "inline-flex min-h-11 cursor-pointer items-center rounded-xl border border-control bg-raised px-3 text-sm font-semibold text-ink hover:bg-ink/8";

        const radio = document.createElement("input");
        radio.type = "radio";
        radio.name = `movie_responses[${movieKey}]`;
        radio.value = option.value;
        radio.checked = isSelected;
        radio.className = "sr-only";

        radio.addEventListener("change", () => {
          chosenResponses.set(movieKey, option.value);
          group.querySelectorAll("label").forEach((lbl) => {
            const input = lbl.querySelector("input");
            const active = Boolean(input?.checked);
            lbl.classList.toggle("border-transparent", active);
            lbl.classList.toggle("bg-accent", active);
            lbl.classList.toggle("text-on-accent", active);
            lbl.classList.toggle("border-control", !active);
            lbl.classList.toggle("bg-raised", !active);
            lbl.classList.toggle("text-ink", !active);
          });
        });

        const text = document.createElement("span");
        text.textContent = option.label;
        optionLabel.append(radio, text);
        group.append(optionLabel);
      }

      item.append(group);
      moviesList.append(item);
    }
  }

  async function loadSampleMovies() {
    const ids = selectedIds();
    if (ids.length < minGenres) {
      setStatus(`Najpierw wybierz co najmniej ${minGenres} gatunki.`, true);
      checkboxes[0]?.focus();
      return;
    }

    setStatus("");
    moviesSection.hidden = false;
    const key = ids.join(",");
    if (key === moviesLoadedForKey && moviesList.children.length > 0) {
      return;
    }

    moviesStatus.textContent = "Wczytywanie przykładowych filmów…";
    moviesList.replaceChildren();

    const params = new URLSearchParams();
    params.set("sample_movies", "1");
    for (const id of ids) params.append("genres[]", id);

    try {
      const response = await fetch(`survey.php?${params}`, {
        headers: { Accept: "application/json" },
      });
      const data = await response.json().catch(() => null);
      if (!response.ok || !data?.ok || !Array.isArray(data.movies)) {
        throw new Error("Nie udało się wczytać filmów.");
      }
      moviesLoadedForKey = key;
      renderSampleMovies(data.movies);
    } catch {
      moviesStatus.textContent = "Nie udało się pobrać przykładowych filmów. Możesz zapisać same gatunki.";
    }
  }

  checkboxes.forEach((checkbox) => {
    syncTile(checkbox);
    checkbox.addEventListener("change", () => {
      syncTile(checkbox);
      syncCounter();
      setStatus("");
    });
  });

  loadMoviesButton?.addEventListener("click", () => {
    loadSampleMovies();
  });

  moviesHideButton?.addEventListener("click", () => {
    moviesSection.hidden = true;
    loadMoviesButton?.focus();
  });

  form.addEventListener("submit", async (event) => {
    event.preventDefault();
    if (submitting) return;

    const ids = selectedIds();
    if (ids.length < minGenres) {
      setStatus(`Wybierz co najmniej ${minGenres} ulubione gatunki, aby zapisać preferencje.`, true);
      const firstUnchecked = checkboxes.find((input) => !input.checked) ?? checkboxes[0];
      firstUnchecked?.focus();
      return;
    }

    submitting = true;
    submitButton.disabled = true;
    setStatus("Zapisywanie preferencji…", false);

    try {
      const response = await fetch(form.getAttribute("action") || "survey.php", {
        method: "POST",
        body: new FormData(form),
        headers: {
          Accept: "application/json",
          "X-Requested-With": "XMLHttpRequest",
        },
      });
      const data = await response.json().catch(() => null);

      if (response.status === 401) {
        location.assign(data?.login_url || "login.php");
        return;
      }

      if (response.ok && data?.ok) {
        location.assign(data.redirect || "index.php");
        return;
      }

      setStatus(data?.message || "Nie udało się zapisać preferencji. Spróbuj ponownie.", true);
    } catch {
      setStatus("Nie udało się połączyć z serwerem. Spróbuj ponownie.", true);
    } finally {
      submitting = false;
      submitButton.disabled = false;
    }
  });

  syncCounter();
})();
