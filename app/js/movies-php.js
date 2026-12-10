(() => {
  const configElement = document.querySelector("#catalog-filter-config");
  const filterButton = document.querySelector("#catalog-filters");
  if (!configElement || !filterButton || typeof initializeCatalogFilters !== "function") {
    return;
  }

  let config;
  try {
    config = JSON.parse(configElement.textContent || "{}");
  } catch {
    return;
  }

  const genreOptions = Array.isArray(config.genreOptions)
    ? config.genreOptions.map((item) => ({ id: String(item.id), name: String(item.name) }))
    : [];
  const quickGenreIds = Array.isArray(config.quickGenreIds)
    ? config.quickGenreIds.map((id) => String(id))
    : [];
  const initialSelected = normalizeCatalogGenreIds(
    Array.isArray(config.selectedGenreIds) ? config.selectedGenreIds.map((id) => String(id)) : [],
    genreOptions,
  );
  const currentQuery = typeof config.query === "string" ? config.query : "";
  const onlyUnrated = config.onlyUnrated === true;
  const searchForm = document.querySelector("#catalog-search");

  function sameGenreIds(first, second) {
    return first.length === second.length && first.every((id, index) => id === second[index]);
  }

  function buildCatalogUrl(genreIds, includeUnrated = onlyUnrated) {
    const params = new URLSearchParams();
    if (currentQuery) params.set("q", currentQuery);
    appendCatalogGenreParams(params, genreIds);
    if (includeUnrated) params.set("unrated", "1");
    const search = params.toString();
    return search ? `movies.php?${search}` : "movies.php";
  }

  const filters = initializeCatalogFilters({
    genreOptions,
    quickGenreIds,
    onChange(chosen, options = {}) {
      const nextGenreIds = normalizeCatalogGenreIds(
        Array.from(chosen, (id) => String(id)),
        genreOptions,
      );
      const nextOnlyUnrated = options.resetAll ? false : onlyUnrated;
      if (sameGenreIds(nextGenreIds, initialSelected) && nextOnlyUnrated === onlyUnrated) {
        return;
      }
      location.assign(buildCatalogUrl(nextGenreIds, nextOnlyUnrated));
    },
  });

  filters.setSelection(initialSelected);
  if (searchForm) {
    setCatalogSearchGenres(searchForm, initialSelected);
  }

  function openFiltersFromAddress() {
    const url = new URL(location.href);
    const shouldOpen = url.hash === "#filters" || url.searchParams.get("open_filters") === "1";
    if (!shouldOpen) return;

    url.hash = "";
    url.searchParams.delete("open_filters");
    history.replaceState(history.state, "", url);
    filters.open();
  }

  window.addEventListener("hashchange", openFiltersFromAddress);
  openFiltersFromAddress();
})();
