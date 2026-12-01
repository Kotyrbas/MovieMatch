function createMovieRatingDialog({ save, onSaved, pendingMessage = "Zapisywanie oceny…", allowCancelWhileSaving = true }) {
  const template = document.createElement("template");
  template.innerHTML = `
    <dialog id="rating-dialog" aria-labelledby="rating-title" aria-describedby="rating-movie-title" class="rating-dialog card-surface">
      <header class="flex items-start justify-between gap-3">
        <div class="min-w-0">
          <h2 id="rating-title" class="text-[1.625rem] leading-tight font-bold tracking-tight lg:text-[1.875rem]"></h2>
          <p id="rating-movie-title" class="mt-1.5 text-sm text-muted wrap-anywhere lg:text-[0.9375rem]"></p>
        </div>
        <button id="rating-close" type="button" aria-label="Zamknij" class="grid size-11 shrink-0 place-items-center rounded-xl border border-control/60 bg-raised hover:bg-ink/8">
          <svg class="icon size-[1.4375rem]" aria-hidden="true"><use href="#icon-close"/></svg>
        </button>
      </header>

      <form id="rating-form" class="mt-5 lg:mt-[1.375rem]">
        <label for="rating-number" class="block font-semibold">Twoja ocena</label>
        <div class="mt-2 flex items-center gap-2.5">
          <input id="rating-number" type="text" inputmode="decimal" autocomplete="off" class="auth-input h-[2.875rem] w-[7.5rem] px-3 text-[1.375rem] font-bold tabular-nums" aria-describedby="rating-error" autofocus>
          <span class="text-muted">/ 10</span>
        </div>

        <label for="rating-range" class="sr-only">Ustaw ocenę od 1,0 do 10,0</label>
        <input id="rating-range" type="range" min="1" max="10" step="0.1" value="5.5" class="rating-range mt-3.5 block h-11 w-full cursor-pointer rounded-lg disabled:cursor-default">
        <div class="mt-1.5 flex justify-between px-2 text-sm text-muted" aria-hidden="true"><span>1,0</span><span>10,0</span></div>
        <p id="rating-error" role="status" class="mt-3 text-sm leading-5 text-error empty:sr-only"></p>
        <p id="rating-status" role="status" tabindex="-1" class="mt-3 text-sm leading-5 text-muted empty:sr-only"></p>

        <div class="mt-5 grid grid-cols-[1fr_1.3fr] gap-2.5 lg:mt-6 lg:gap-3">
          <button id="rating-cancel" type="button" class="action action-outline min-h-12 px-2">Anuluj</button>
          <button id="rating-save" type="submit" class="action action-primary min-h-12 px-2 transition-none disabled:bg-[#3f3857] disabled:bg-none disabled:text-focus">Zapisz ocenę</button>
        </div>
      </form>
    </dialog>`;
  const dialog = template.content.firstElementChild;
  document.body.append(dialog);

  const title = dialog.querySelector("#rating-title");
  const movieTitle = dialog.querySelector("#rating-movie-title");
  const form = dialog.querySelector("form");
  const number = dialog.querySelector("#rating-number");
  const range = dialog.querySelector("#rating-range");
  const error = dialog.querySelector("#rating-error");
  const status = dialog.querySelector("#rating-status");
  const saveButton = dialog.querySelector("#rating-save");
  const cancel = dialog.querySelector("#rating-cancel");
  const closeButton = dialog.querySelector("#rating-close");
  const format = new Intl.NumberFormat("pl-PL", { minimumFractionDigits: 1, maximumFractionDigits: 1 });
  let movie;
  let focusTarget;
  let request;

  function syncRange(value) {
    range.value = value;
    range.style.setProperty("--rating-fill", `${(range.valueAsNumber - 1) / 9 * 100}%`);
    range.setAttribute("aria-valuetext", format.format(value));
  }

  function showError(message) {
    error.textContent = message;
    if (message) number.setAttribute("aria-invalid", "true");
    else number.removeAttribute("aria-invalid");
    saveButton.disabled = Boolean(message || request);
  }

  function validate() {
    const entered = number.value.trim();
    const value = Number(entered.replace(",", "."));
    if (!entered) {
      showError("Wpisz ocenę.");
    } else if (!/^\d+(?:[.,]\d)?$/.test(entered) || value < 1 || value > 10) {
      showError("Wpisz ocenę od 1,0 do 10,0 z dokładnością do 0,1.");
    } else {
      syncRange(value);
      showError("");
      return value;
    }
    return null;
  }

  function setDraft(value) {
    syncRange(value);
    number.value = format.format(value);
    status.textContent = "";
    showError("");
  }

  function setBusy(busy) {
    number.disabled = busy;
    range.disabled = busy;
    saveButton.disabled = busy;
    cancel.disabled = busy && !allowCancelWhileSaving;
    closeButton.disabled = cancel.disabled;
  }

  function close() {
    if (request && !allowCancelWhileSaving) return;
    request?.abort();
    request = null;
    dialog.close();
    focusTarget()?.focus();
  }

  number.addEventListener("input", () => {
    status.textContent = "";
    validate();
  });
  number.addEventListener("keydown", (event) => {
    if (event.key !== "ArrowUp" && event.key !== "ArrowDown") return;
    event.preventDefault();
    const step = event.key === "ArrowUp" ? 1 : -1;
    const ticks = Math.round(range.valueAsNumber * 10) + step;
    setDraft(Math.min(100, Math.max(10, ticks)) / 10);
  });
  range.addEventListener("input", () => setDraft(range.valueAsNumber));

  form.addEventListener("submit", async (event) => {
    event.preventDefault();
    if (request) return;
    const value = validate();
    if (value == null) {
      number.focus();
      return;
    }

    const controller = new AbortController();
    request = controller;
    status.textContent = pendingMessage;
    (allowCancelWhileSaving ? cancel : status).focus();
    setBusy(true);
    try {
      const confirmed = await save(movie.id, value, controller.signal);
      if (controller.signal.aborted) return;
      onSaved(movie, confirmed);
      request = null;
      close();
    } catch (failure) {
      if (controller.signal.aborted) return;
      request = null;
      setBusy(false);
      status.textContent = failure instanceof Error && failure.message
        ? failure.message
        : "Nie udało się zapisać oceny. Spróbuj ponownie.";
      saveButton.focus();
    }
  });

  cancel.addEventListener("click", close);
  closeButton.addEventListener("click", close);
  dialog.addEventListener("cancel", (event) => {
    event.preventDefault();
    close();
  });
  dialog.addEventListener("keydown", (event) => {
    if (event.key !== "Tab") return;
    const controls = [...dialog.querySelectorAll("button:not(:disabled), input:not(:disabled)")];
    if (!controls.length) {
      event.preventDefault();
      return;
    }
    const first = controls[0];
    const last = controls.at(-1);
    if (event.shiftKey && document.activeElement === first) {
      event.preventDefault();
      last.focus();
    } else if (!event.shiftKey && document.activeElement === last) {
      event.preventDefault();
      first.focus();
    }
  });

  return function open(movieToRate, currentRating, getFocusTarget) {
    movie = movieToRate;
    focusTarget = getFocusTarget;
    title.textContent = currentRating == null ? "Oceń film" : "Edytuj ocenę";
    movieTitle.textContent = movie.title;
    setBusy(false);
    setDraft(currentRating ?? 5.5);
    dialog.showModal();
    number.select();
  };
}
