const searchForm = document.querySelector("#catalog-search");
const searchInput = document.querySelector("#catalog-query");
const searchDemo = searchForm.querySelector("[name=demo]");
const heading = document.querySelector("#catalog-title");
const catalogStatus = document.querySelector("#catalog-status");
const retry = document.querySelector("#catalog-retry");
const emptyFiltered = document.querySelector("#catalog-filter-empty");
const results = document.querySelector("#catalog-results");
const grid = document.querySelector("#catalog-grid");
const pagination = document.querySelector("#catalog-pagination");
const pageRange = document.querySelector("#catalog-range");
const pageCurrent = document.querySelector("#catalog-current");
const previousPage = document.querySelector("#catalog-previous");
const nextPage = document.querySelector("#catalog-next");
const pageList = document.querySelector("#catalog-page-list");
const cardTemplate = document.querySelector("#catalog-card");
const pageTemplate = document.querySelector("#catalog-page-link");
const ratingFormat = new Intl.NumberFormat("pl-PL", { minimumFractionDigits: 1, maximumFractionDigits: 1 });
const countFormat = new Intl.NumberFormat("pl-PL");
let catalog = readCatalogAddress();
let displayedMovies = [];
let catalogRequest = 0;
const filters = initializeCatalogFilters({
  genreOptions: catalogDemoGenres,
  quickGenreIds: popularCatalogDemoGenreIds,
  onChange: applyGenreFilters,
});

function readCatalogAddress() {
  const params = new URLSearchParams(location.search);
  const page = Number(params.get("page"));
  return {
    query: (params.get("q") ?? "").slice(0, searchInput.maxLength).trim(),
    page: Number.isSafeInteger(page) && page > 0 ? page : 1,
    genreIds: normalizeCatalogGenreIds(params.getAll("genres[]"), catalogDemoGenres),
  };
}

function catalogAddress(page, movieId, genreIds = catalog.genreIds) {
  const params = new URLSearchParams();
  if (movieId) params.set("id", movieId);
  if (catalog.query) params.set("q", catalog.query);
  appendCatalogGenreParams(params, genreIds);
  if (page > 1) params.set("page", page);
  if (demoRatingMode) params.set("demo", demoRatingMode);
  const path = movieId ? "movie.html" : "movies.html";
  return params.size ? `${path}?${params}` : path;
}

function sameGenreIds(first, second) {
  return first.length === second.length && first.every((id, index) => id === second[index]);
}

function syncCatalogFilters() {
  filters.setSelection(catalog.genreIds);
  setCatalogSearchGenres(searchForm, catalog.genreIds);
}

function syncCatalogQuery() {
  searchInput.value = catalog.query;
  heading.textContent = catalog.query ? `Wyniki dla „${catalog.query}”` : "Filmy";
}

function applyGenreFilters(values) {
  const genreIds = normalizeCatalogGenreIds(values, catalogDemoGenres);
  if (sameGenreIds(genreIds, catalog.genreIds)) return;
  const address = catalogAddress(1, null, genreIds);

  if (location.protocol === "file:") {
    location.assign(address);
    return;
  }
  history.pushState(null, "", address);
  catalog = { ...catalog, genreIds, page: 1 };
  syncCatalogFilters();
  showCatalog();
}

function openFiltersFromAddress() {
  if (location.hash !== "#filters") return;
  const url = new URL(location.href);
  url.hash = "";
  history.replaceState(history.state, "", url);
  filters.open();
}

function renderCardRating(card, value) {
  card.querySelector("[data-rating]").hidden = value == null;
  card.querySelector("[data-rating-value]").textContent =
    value == null ? "" : `${ratingFormat.format(value)} / 10`;
}

function renderMovie(movie, index, page) {
  const card = cardTemplate.content.cloneNode(true);
  card.querySelector("[data-title]").textContent = movie.title;
  card.querySelector("[data-meta]").textContent = movie.meta;

  const detailsLink = card.querySelector("[data-movie-link]");
  detailsLink.href = catalogAddress(page, movie.id);
  detailsLink.setAttribute("aria-label", `Pokaż film: ${movie.title}`);
  renderCardRating(card, movie.userRating);

  if (movie.poster) {
    const image = card.querySelector("[data-poster]");
    const fallback = card.querySelector("[data-poster-fallback]");
    image.addEventListener("error", () => {
      image.hidden = true;
      fallback.hidden = false;
    }, { once: true });
    image.loading = index < 4 ? "eager" : "lazy";
    image.src = movie.poster;
    image.hidden = false;
    fallback.hidden = true;
  }

  return card;
}

function setPageLink(link, page, available) {
  if (available) {
    link.href = catalogAddress(page);
    link.removeAttribute("aria-disabled");
  } else {
    link.removeAttribute("href");
    link.setAttribute("aria-disabled", "true");
  }
}

function renderPagination(page, total) {
  const pages = Math.ceil(total / CATALOG_PAGE_SIZE);
  pagination.hidden = pages < 2;
  if (pages < 2) return;

  const first = (page - 1) * CATALOG_PAGE_SIZE + 1;
  const last = Math.min(page * CATALOG_PAGE_SIZE, total);
  pageRange.textContent = `${countFormat.format(first)}–${countFormat.format(last)} z ${countFormat.format(total)} filmów`;
  pageCurrent.textContent = `${page} z ${pages}`;
  setPageLink(previousPage, page - 1, page > 1);
  setPageLink(nextPage, page + 1, page < pages);

  const pageNumbers = new Set([1, page - 1, page, page + 1, pages].filter((number) => number >= 1 && number <= pages));
  const controls = document.createDocumentFragment();
  let previous = 0;

  for (const number of [...pageNumbers].sort((firstPage, secondPage) => firstPage - secondPage)) {
    if (number > previous + 1) {
      const gap = document.createElement("span");
      gap.setAttribute("aria-hidden", "true");
      gap.textContent = "…";
      controls.append(gap);
    }

    const link = pageTemplate.content.firstElementChild.cloneNode(true);
    link.textContent = number;
    link.href = catalogAddress(number);
    link.setAttribute("aria-label", `Strona ${number}`);
    if (page === number) link.setAttribute("aria-current", "page");
    controls.append(link);
    previous = number;
  }

  pageList.replaceChildren(controls);
}

function setCatalogStatus(message, visuallyHidden = false) {
  catalogStatus.textContent = message;
  catalogStatus.classList.toggle("sr-only", visuallyHidden);
}

async function showCatalog() {
  const revision = ++catalogRequest;
  const { query, page: requestedPage, genreIds } = catalog;
  results.hidden = true;
  results.setAttribute("aria-busy", "true");
  emptyFiltered.hidden = true;
  retry.hidden = true;
  setCatalogStatus("Ładowanie filmów…");

  try {
    const { movies, total, page } = await loadCatalogPage(query, requestedPage, genreIds);
    if (revision !== catalogRequest) return;
    displayedMovies = movies;
    grid.replaceChildren(...movies.map((movie, index) => renderMovie(movie, index, page)));
    renderPagination(page, total);
    results.hidden = !movies.length;
    if (movies.length) {
      setCatalogStatus(`Liczba filmów: ${countFormat.format(total)}. Strona ${page}.`, true);
    } else if (genreIds.length) {
      emptyFiltered.hidden = false;
      setCatalogStatus("Brak filmów spełniających wybrane kryteria.", true);
    } else {
      setCatalogStatus(query ? "Brak filmów pasujących do tytułu. Spróbuj innej frazy." : "Brak filmów w katalogu.");
    }
  } catch {
    if (revision !== catalogRequest) return;
    setCatalogStatus("Nie udało się wczytać filmów.");
    retry.hidden = false;
  } finally {
    if (revision === catalogRequest) results.setAttribute("aria-busy", "false");
  }
}

retry.addEventListener("click", () => {
  heading.focus();
  showCatalog();
});

window.addEventListener("pageshow", (event) => {
  if (!event.persisted) return;
  displayedMovies.forEach((movie, index) => renderCardRating(grid.children[index], readMovieRating(movie)));
});

window.addEventListener("popstate", () => {
  const previous = readCatalogAddress();
  if (previous.query === catalog.query && previous.page === catalog.page &&
      sameGenreIds(previous.genreIds, catalog.genreIds)) return;
  catalog = previous;
  syncCatalogQuery();
  syncCatalogFilters();
  showCatalog();
});
window.addEventListener("hashchange", openFiltersFromAddress);

syncCatalogQuery();
syncCatalogFilters();
if (demoRatingMode) {
  searchDemo.value = demoRatingMode;
  searchDemo.disabled = false;
}
openFiltersFromAddress();
showCatalog();
