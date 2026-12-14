function normalizeCatalogGenreIds(ids, genreOptions) {
  const requested = new Set(ids);
  return genreOptions.map((genre) => String(genre.id)).filter((id) => requested.has(id));
}

function appendCatalogGenreParams(params, genreIds) {
  for (const id of genreIds) params.append("genres[]", id);
}

function setCatalogSearchGenres(form, genreIds) {
  for (const input of form.querySelectorAll('input[name="genres[]"]')) input.remove();
  for (const id of genreIds) {
    const input = document.createElement("input");
    input.type = "hidden";
    input.name = "genres[]";
    input.value = id;
    form.append(input);
  }
}

function initializeCatalogFilters({ genreOptions, quickGenreIds, onChange }) {
  const tr = typeof window.mmTr === "function"
    ? window.mmTr
    : (pl, _en, params) => {
        if (!params) return pl;
        let text = pl;
        for (const [k, v] of Object.entries(params)) text = text.replaceAll(`:${k}`, String(v));
        return text;
      };
  const filterButton = document.querySelector("#catalog-filters");
  const filterLabel = filterButton.querySelector("[data-filter-label]");
  const chips = document.querySelector("#catalog-genre-chips");
  const dialog = document.querySelector("#catalog-filter-dialog");
  const form = dialog.querySelector("form");
  const options = form.querySelector("#catalog-genre-options");
  const closeButton = dialog.querySelector("[data-close-filters]");
  const reset = dialog.querySelector("[data-reset-filters]");
  const emptyReset = document.querySelector("#catalog-clear-filters");
  const names = new Map(genreOptions.map((genre) => [String(genre.id), genre.name]));
  const chipButtons = [];
  let activeGenres = new Set();
  let opener = filterButton;

  for (const [id, name] of names) {
    const label = document.createElement("label");
    label.className = "flex min-h-11 min-w-0 items-center gap-1.5 rounded-lg px-0.5 text-sm wrap-anywhere hover:bg-raised";
    const input = document.createElement("input");
    input.type = "checkbox";
    input.name = "genres[]";
    input.value = id;
    input.className = "size-5 shrink-0 accent-accent";
    const text = document.createElement("span");
    text.textContent = name;
    label.append(input, text);
    options.append(label);
  }

  for (const id of quickGenreIds) {
    if (!names.has(id)) continue;
    const button = document.createElement("button");
    button.type = "button";
    button.className = "action action-outline min-h-11 rounded-full px-3 text-sm aria-pressed:border-accent aria-pressed:bg-accent aria-pressed:text-on-accent";
    button.textContent = names.get(id);
    button.addEventListener("click", () => {
      const next = new Set(activeGenres);
      if (next.has(id)) next.delete(id);
      else next.add(id);
      onChange(next);
    });
    chips.append(button);
    chipButtons.push([id, button]);
  }

  function open(trigger = filterButton) {
    if (dialog.open) return;
    const popover = trigger.closest("nav[popover]:popover-open");
    opener = popover ? document.querySelector('[popovertarget="catalog-discover"]') : trigger;
    if (popover) popover.hidePopover();
    for (const input of options.querySelectorAll("input")) {
      input.checked = activeGenres.has(input.value);
    }
    dialog.showModal();
  }

  function setSelection(genreIds) {
    activeGenres = new Set(genreIds);
    filterLabel.textContent = activeGenres.size
      ? tr("Filtry (:count)", "Filters (:count)", { count: activeGenres.size })
      : tr("Filtry", "Filters");
    for (const [id, button] of chipButtons) {
      button.setAttribute("aria-pressed", String(activeGenres.has(id)));
    }
    chips.hidden = chipButtons.length === 0;
  }

  for (const button of document.querySelectorAll("[data-open-filters]")) {
    button.addEventListener("click", () => open(button));
  }
  closeButton.addEventListener("click", () => dialog.close());
  dialog.addEventListener("close", () => {
    if (!dialog.open) {
      const focus = opener?.getClientRects().length ? opener : filterButton;
      focus.focus({ preventScroll: true });
    }
  });
  dialog.addEventListener("click", (event) => {
    if (event.target !== dialog) return;
    const bounds = dialog.getBoundingClientRect();
    if (event.clientX < bounds.left || event.clientX > bounds.right ||
        event.clientY < bounds.top || event.clientY > bounds.bottom) dialog.close();
  });
  dialog.addEventListener("keydown", (event) => {
    if (event.key !== "Tab") return;
    const controls = [...dialog.querySelectorAll("button, input")];
    const first = controls[0];
    const last = controls.at(-1);
    if (document.activeElement === (event.shiftKey ? first : last)) {
      event.preventDefault();
      (event.shiftKey ? last : first).focus();
    }
  });
  form.addEventListener("submit", (event) => {
    event.preventDefault();
    const chosen = new FormData(form).getAll("genres[]");
    dialog.close();
    onChange(chosen);
  });
  reset.addEventListener("click", () => {
    dialog.close();
    onChange([], { resetAll: true });
  });
  emptyReset.addEventListener("click", () => {
    filterButton.focus({ preventScroll: true });
    onChange([], { resetAll: true });
  });
  return { open, setSelection };
}
