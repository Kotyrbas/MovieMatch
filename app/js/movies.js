const searchInput = document.querySelector("#catalog-query");
const searchDemo = document.querySelector("#catalog-search [name=demo]");
const heading = document.querySelector("#catalog-title");
const catalogStatus = document.querySelector("#catalog-status");
const retry = document.querySelector("#catalog-retry");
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
const catalogParams = new URLSearchParams(location.search);
const catalogQuery = (catalogParams.get("q") ?? "").slice(0, searchInput.maxLength).trim();
const addressPage = Number(catalogParams.get("page"));
const requestedPage = Number.isSafeInteger(addressPage) && addressPage > 0 ? addressPage : 1;

let displayedMovies = [];

function catalogAddress(page, movieId) {
  const params = new URLSearchParams();
  if (movieId) params.set("id", movieId);
  if (catalogQuery) params.set("q", catalogQuery);
  if (page > 1) params.set("page", page);
  if (demoRatingMode) params.set("demo", demoRatingMode);
  const path = movieId ? "movie.html" : "movies.html";
  return params.size ? `${path}?${params}` : path;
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
  results.hidden = true;
  results.setAttribute("aria-busy", "true");
  retry.hidden = true;
  setCatalogStatus("Ładowanie filmów…");

  try {
    const { movies, total, page } = await loadCatalogPage(catalogQuery, requestedPage);
    displayedMovies = movies;
    grid.replaceChildren(...movies.map((movie, index) => renderMovie(movie, index, page)));
    renderPagination(page, total);
    results.hidden = !movies.length;
    if (movies.length) {
      setCatalogStatus(`Liczba filmów: ${countFormat.format(total)}. Strona ${page}.`, true);
    } else {
      setCatalogStatus(catalogQuery ? "Brak filmów pasujących do tytułu. Spróbuj innej frazy." : "Brak filmów w katalogu.");
    }
  } catch {
    setCatalogStatus("Nie udało się wczytać filmów.");
    retry.hidden = false;
  } finally {
    results.setAttribute("aria-busy", "false");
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

searchInput.value = catalogQuery;
heading.textContent = catalogQuery ? `Wyniki dla „${catalogQuery}”` : "Filmy";
if (demoRatingMode) {
  searchDemo.value = demoRatingMode;
  searchDemo.disabled = false;
}
showCatalog();
