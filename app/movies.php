<?php
declare(strict_types=1);

require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/config/auth.php';
require_once __DIR__ . '/config/movies_repository.php';
require_once __DIR__ . '/config/watchlist_repository.php';
require_once __DIR__ . '/templates/quick_rating_dialog.php';

start_session();
$user = current_user();

$rawQuery = isset($_GET['q']) && is_string($_GET['q']) ? $_GET['q'] : '';
$catalogQuery = utf8_substr(trim($rawQuery), 0, 120);

$rawPage = isset($_GET['page']) && is_string($_GET['page']) ? trim($_GET['page']) : '1';
$requestedPage = ctype_digit($rawPage) && (int) $rawPage > 0 ? (int) $rawPage : 1;
$onlyUnrated = $user !== null && isset($_GET['unrated']) && $_GET['unrated'] === '1';

$allGenres = [];
$quickGenreIds = [];
$selectedGenreIds = [];

$catalog = [
    'movies' => [],
    'total' => 0,
    'page' => 1,
    'total_pages' => 1,
    'page_size' => CATALOG_PAGE_SIZE,
];
$watchlistMap = [];
$loadError = null;

try {
    $pdo = get_db();
    $allGenres = fetch_all_genres($pdo);
    $validGenreIds = array_map(static fn(array $genre): int => (int) $genre['id'], $allGenres);
    $quickGenreIds = get_quick_genre_ids($allGenres);
    $selectedGenreIds = normalize_genre_ids($_GET['genres'] ?? [], $validGenreIds);

    $catalog = fetch_catalog_page(
        $pdo,
        $catalogQuery,
        $requestedPage,
        $user !== null ? $user['id'] : null,
        CATALOG_PAGE_SIZE,
        $selectedGenreIds,
        $onlyUnrated
    );
    if ($user !== null && $catalog['movies'] !== []) {
        $pageMovieIds = array_map(static fn(array $m): int => (int) $m['id'], $catalog['movies']);
        $watchlistMap = fetch_user_watchlist_movie_ids($pdo, $user['id'], $pageMovieIds);
    }
} catch (PDOException $exception) {
    error_log('MovieMatch movies.php DB error: ' . $exception->getMessage());
    $loadError = tr('Nie udało się wczytać filmów z bazy danych. Spróbuj ponownie za chwilę.', 'Failed to load movies from the database. Please try again in a moment.');
}

$isJsonRequest = wants_json() || (isset($_GET['format']) && $_GET['format'] === 'json');
if ($isJsonRequest) {
    if ($loadError !== null) {
        json_response(['ok' => false, 'error' => $loadError], 500);
    }

    json_response([
        'ok' => true,
        'query' => $catalogQuery,
        'genres' => $selectedGenreIds,
        'only_unrated' => $onlyUnrated,
        'movies' => $catalog['movies'],
        'total' => $catalog['total'],
        'page' => $catalog['page'],
        'total_pages' => $catalog['total_pages'],
        'page_size' => $catalog['page_size'],
        'authenticated' => $user !== null,
    ]);
}

/**
 * Buduje adres URL katalogu lub szczegółów filmu z zachowaniem frazy, filtrów gatunków, filtra nieocenionych i paginacji.
 *
 * @param list<int> $genreIds
 */
function build_catalog_url(
    string $query,
    int $page = 1,
    ?int $movieId = null,
    array $genreIds = [],
    bool $onlyUnrated = false
): string {
    $parts = [];
    if ($movieId !== null) {
        $parts[] = 'id=' . rawurlencode((string) $movieId);
    }
    if ($query !== '') {
        $parts[] = 'q=' . rawurlencode($query);
    }
    foreach ($genreIds as $genreId) {
        $parts[] = 'genres%5B%5D=' . rawurlencode((string) (int) $genreId);
    }
    if ($onlyUnrated) {
        $parts[] = 'unrated=1';
    }
    if ($page > 1) {
        $parts[] = 'page=' . rawurlencode((string) $page);
    }

    $path = $movieId !== null ? 'movie.php' : 'movies.php';
    return $parts !== [] ? $path . '?' . implode('&', $parts) : $path;
}

$movies = $catalog['movies'];
$total = $catalog['total'];
$currentPage = $catalog['page'];
$totalPages = $catalog['total_pages'];
$pageSize = $catalog['page_size'];
$hasActiveFilters = $selectedGenreIds !== [] || $onlyUnrated;
$isEmptyFiltered = $loadError === null && $movies === [] && $hasActiveFilters;

$firstItem = $total > 0 ? (($currentPage - 1) * $pageSize + 1) : 0;
$lastItem = min($currentPage * $pageSize, $total);

$pageNumbers = [];
if ($totalPages >= 2) {
    $candidates = [1, $currentPage - 1, $currentPage, $currentPage + 1, $totalPages];
    foreach ($candidates as $num) {
        if ($num >= 1 && $num <= $totalPages) {
            $pageNumbers[$num] = $num;
        }
    }
    ksort($pageNumbers);
    $pageNumbers = array_values($pageNumbers);
}

$filterConfigJson = json_encode(
    [
        'genreOptions' => array_map(
            static fn(array $genre): array => ['id' => (string) $genre['id'], 'name' => $genre['name']],
            $allGenres
        ),
        'quickGenreIds' => array_map(static fn(int $id): string => (string) $id, $quickGenreIds),
        'selectedGenreIds' => array_map(static fn(int $id): string => (string) $id, $selectedGenreIds),
        'onlyUnrated' => $onlyUnrated,
        'query' => $catalogQuery,
    ],
    JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP
);

$pageTitle = $catalogQuery !== ''
    ? tr('Wyniki dla „:query” — MovieMatch', 'Results for ":query" — MovieMatch', ['query' => $catalogQuery])
    : tr('Filmy — MovieMatch', 'Movies — MovieMatch');
$activeNav = 'movies';
$searchQuery = $catalogQuery;
$searchGenreIds = $selectedGenreIds;
$searchOnlyUnrated = $onlyUnrated;
$catalogHref = 'movies.php';
$mainId = 'catalog-content';
if (isset($_GET['genres']) || isset($_GET['unrated'])) {
    $cookieTrackedGenres = $selectedGenreIds;
    $cookieTrackedOnlyUnrated = $onlyUnrated;
}
$extraScripts = ['js/catalog-filters.js', 'js/movies-php.js'];
if ($user !== null) {
    $extraScripts[] = 'js/quick-rating.js';
    $afterFooterHtml = render_quick_rating_dialog(
        build_catalog_url($catalogQuery, $currentPage, null, $selectedGenreIds, $onlyUnrated)
    );
}

require __DIR__ . '/templates/header.php';
?>
    <div class="grid min-w-0 items-center gap-3 lg:grid-cols-[minmax(0,1fr)_auto] lg:gap-4">
      <div class="min-w-0">
        <h1 id="catalog-title" tabindex="-1" class="app-title">
          <?= $catalogQuery !== '' ? e(tr('Wyniki dla „:query”', 'Results for ":query"', ['query' => $catalogQuery])) : e(tr('Filmy', 'Movies')) ?>
        </h1>
        <p class="mt-1.5 text-sm text-muted lg:mt-2 lg:text-base"><?= e(tr('Od największej liczby głosów', 'Sorted by most votes')) ?></p>
      </div>
      <?php if ($allGenres !== [] || $user !== null): ?>
        <div class="flex flex-wrap items-center gap-2">
          <?php if ($user !== null): ?>
            <a
              id="catalog-unrated-toggle"
              href="<?= e(build_catalog_url($catalogQuery, 1, null, $selectedGenreIds, !$onlyUnrated)) ?>"
              role="button"
              aria-pressed="<?= $onlyUnrated ? 'true' : 'false' ?>"
              class="action action-outline min-h-11 rounded-full px-3 text-sm aria-pressed:border-accent aria-pressed:bg-accent aria-pressed:text-on-accent"
            ><?= e(tr('Tylko nieocenione', 'Unrated only')) ?></a>
          <?php endif; ?>
          <?php if ($allGenres !== []): ?>
            <button
              id="catalog-filters"
              type="button"
              class="action action-outline min-h-11 min-w-28 gap-2 px-4"
              aria-haspopup="dialog"
              aria-controls="catalog-filter-dialog"
              data-open-filters
            >
              <svg class="icon size-5" aria-hidden="true"><use href="#icon-filters"/></svg>
              <span data-filter-label><?= $selectedGenreIds !== [] ? e(tr('Filtry (:count)', 'Filters (:count)', ['count' => (string) count($selectedGenreIds)])) : e(tr('Filtry', 'Filters')) ?></span>
            </button>
          <?php endif; ?>
        </div>
      <?php endif; ?>
    </div>

    <?php if ($allGenres !== []): ?>
      <div id="catalog-genre-chips" class="mt-3 flex flex-wrap gap-2 lg:mt-4" role="group" aria-label="<?= e(tr('Popularne gatunki', 'Popular genres')) ?>"></div>
    <?php endif; ?>

    <?php if ($loadError !== null): ?>
      <p id="catalog-status" role="status" class="mt-5 text-sm text-error"><?= e($loadError) ?></p>
      <a href="<?= e(build_catalog_url($catalogQuery, $requestedPage, null, $selectedGenreIds, $onlyUnrated)) ?>" class="action action-outline mt-3"><?= e(tr('Spróbuj ponownie', 'Try again')) ?></a>
    <?php elseif ($isEmptyFiltered): ?>
      <p id="catalog-status" role="status" class="sr-only"><?= e(tr('Brak filmów spełniających wybrane kryteria.', 'No movies match the selected filters.')) ?></p>
    <?php elseif ($movies === []): ?>
      <p id="catalog-status" role="status" class="mt-5 text-sm text-muted">
        <?= $catalogQuery !== ''
            ? e(tr('Brak filmów pasujących do tytułu. Spróbuj innej frazy.', 'No movies match that title. Try a different search term.'))
            : e(tr('Brak filmów w katalogu.', 'No movies in the catalog.')) ?>
      </p>
      <?php if ($catalogQuery !== ''): ?>
        <a href="movies.php" class="action action-outline mt-3"><?= e(tr('Pokaż wszystkie filmy', 'Show all movies')) ?></a>
      <?php endif; ?>
    <?php else: ?>
      <p id="catalog-status" role="status" class="sr-only">
        <?= e(tr('Liczba filmów: :total. Strona :page.', 'Number of movies: :total. Page :page.', ['total' => format_int_localized($total), 'page' => (string) $currentPage])) ?>
      </p>

      <section id="catalog-results" aria-labelledby="catalog-title">
        <ul id="catalog-grid" class="mt-4 grid grid-cols-2 gap-3 sm:gap-3.5 md:grid-cols-3 lg:mt-5 lg:gap-4 xl:grid-cols-4">
          <?php foreach ($movies as $index => $movie): ?>
            <?php
            $detailsUrl = build_catalog_url($catalogQuery, $currentPage, (int) $movie['id'], $selectedGenreIds, $onlyUnrated);
            $hasPoster = is_string($movie['poster']) && $movie['poster'] !== '';
            $inWatchlist = isset($watchlistMap[(int) $movie['id']]);
            ?>
            <li class="card-surface flex min-w-0 flex-col overflow-hidden rounded-[0.875rem] lg:rounded-2xl" data-movie-card-id="<?= e((string) $movie['id']) ?>">
              <div class="relative aspect-[2/3] w-full shrink-0 overflow-hidden bg-linear-to-br from-raised to-page">
                <a href="<?= e($detailsUrl) ?>" tabindex="-1" aria-hidden="true" class="relative grid size-full place-items-center">
                  <div class="grid justify-items-center gap-2 text-sm text-muted" data-poster-fallback<?= $hasPoster ? ' hidden' : '' ?>>
                    <svg class="icon size-8 text-accent" aria-hidden="true"><use href="#icon-film"/></svg>
                    <?= e(tr('Brak plakatu', 'No poster')) ?>
                  </div>
                  <?php if ($hasPoster): ?>
                    <img
                      src="<?= e($movie['poster']) ?>"
                      alt=""
                      width="300"
                      height="450"
                      loading="<?= $index < 4 ? 'eager' : 'lazy' ?>"
                      decoding="async"
                      class="movie-poster"
                      data-poster
                    >
                  <?php endif; ?>
                </a>
                <?php if ($user !== null): ?>
                  <button
                    type="button"
                    class="watchlist-card-btn"
                    data-watchlist-toggle
                    data-movie-id="<?= e((string) $movie['id']) ?>"
                    data-movie-title="<?= e($movie['title']) ?>"
                    data-in-watchlist="<?= $inWatchlist ? '1' : '0' ?>"
                    aria-pressed="<?= $inWatchlist ? 'true' : 'false' ?>"
                    title="<?= e($inWatchlist ? tr('Usuń z listy do obejrzenia', 'Remove from watchlist') : tr('Dodaj do listy do obejrzenia', 'Add to watchlist')) ?>"
                    aria-label="<?= e($inWatchlist ? tr('Usuń z listy do obejrzenia: :title', 'Remove from watchlist: :title', ['title' => $movie['title']]) : tr('Dodaj do listy do obejrzenia: :title', 'Add to watchlist: :title', ['title' => $movie['title']])) ?>"
                  >
                    <svg class="icon size-4" aria-hidden="true"><use href="<?= $inWatchlist ? '#icon-bookmark-filled' : '#icon-bookmark' ?>"/></svg>
                  </button>
                <?php endif; ?>
              </div>

              <div class="flex flex-1 flex-col p-2.5 sm:p-3 lg:p-3.5">
                <h2 class="text-base leading-tight font-bold tracking-[-0.018em] wrap-anywhere sm:text-[1.125rem] lg:text-[1.1875rem]">
                  <a href="<?= e($detailsUrl) ?>" class="hover:underline"><?= e($movie['title']) ?></a>
                </h2>

                <?php if ($movie['meta'] !== ''): ?>
                  <p class="mt-1 text-xs leading-5 text-muted sm:text-sm"><?= e($movie['meta']) ?></p>
                <?php endif; ?>

                <p class="mt-1.5 text-xs text-muted sm:text-sm lg:mt-2.5" data-card-rating-row<?= $movie['user_rating'] === null ? ' hidden' : '' ?>>
                  <?= e(tr('Twoja ocena', 'Your rating')) ?>
                  <strong class="ml-1 font-bold text-match" data-card-rating-value>
                    <?= $movie['user_rating'] !== null ? e(format_rating_pl((float) $movie['user_rating']) . ' / 10') : '' ?>
                  </strong>
                </p>

                <div class="mt-auto grid gap-2 pt-2.5 lg:pt-3.5">
                  <a
                    href="<?= e($detailsUrl) ?>"
                    aria-label="<?= e(tr('Pokaż film: :title', 'View movie: :title', ['title' => $movie['title']])) ?>"
                    class="action action-primary w-full text-sm"
                  ><?= e(tr('Pokaż film', 'View movie')) ?></a>
                  <?php if ($user !== null): ?>
                    <button
                      type="button"
                      class="action action-outline w-full text-sm"
                      data-quick-rate-btn
                      data-movie-id="<?= e((string) $movie['id']) ?>"
                      data-movie-title="<?= e($movie['title']) ?>"
                      data-user-rating="<?= $movie['user_rating'] !== null ? e(number_format((float) $movie['user_rating'], 1, '.', '')) : '' ?>"
                      aria-label="<?= e($movie['user_rating'] !== null ? tr('Zmień ocenę filmu: :title', 'Edit rating for :title', ['title' => $movie['title']]) : tr('Oceń film: :title', 'Rate movie: :title', ['title' => $movie['title']])) ?>"
                    >
                      <svg class="icon size-4 text-accent" aria-hidden="true"><use href="#icon-star"/></svg>
                      <span data-quick-rate-label><?= e($movie['user_rating'] !== null ? tr('Zmień ocenę', 'Edit rating') : tr('Oceń film', 'Rate movie')) ?></span>
                    </button>
                  <?php else: ?>
                    <a
                      href="<?= e('login.php?next=' . rawurlencode($detailsUrl)) ?>"
                      aria-label="<?= e(tr('Zaloguj się, aby ocenić film: :title', 'Log in to rate movie: :title', ['title' => $movie['title']])) ?>"
                      class="action action-outline w-full text-sm"
                    >
                      <svg class="icon size-4 text-accent" aria-hidden="true"><use href="#icon-star"/></svg>
                      <?= e(tr('Oceń film', 'Rate movie')) ?>
                    </a>
                  <?php endif; ?>
                </div>
              </div>
            </li>
          <?php endforeach; ?>
        </ul>

        <?php if ($totalPages >= 2): ?>
          <nav id="catalog-pagination" aria-label="<?= e(tr('Strony katalogu filmów', 'Movie catalog pages')) ?>" class="mt-5 grid gap-2 border-t border-line/70 pt-3 lg:mt-6 lg:flex lg:items-center lg:justify-between">
            <p id="catalog-range" class="text-center text-sm text-muted lg:text-left">
              <?= e(tr(':first–:last z :total filmów', ':first–:last of :total movies', [
                  'first' => format_int_localized($firstItem),
                  'last' => format_int_localized($lastItem),
                  'total' => format_int_localized($total),
              ])) ?>
            </p>

            <div class="flex items-center justify-between gap-1.5">
              <?php if ($currentPage > 1): ?>
                <a href="<?= e(build_catalog_url($catalogQuery, $currentPage - 1, null, $selectedGenreIds, $onlyUnrated)) ?>" class="action min-h-11 gap-1 rounded-[0.625rem] border border-line px-2 text-sm hover:bg-raised sm:px-3">
                  <svg class="icon size-4 rotate-180" aria-hidden="true"><use href="#icon-chevron"/></svg><span><?= e(tr('Poprzednia', 'Previous')) ?></span>
                </a>
              <?php else: ?>
                <a class="action min-h-11 gap-1 rounded-[0.625rem] border border-line px-2 text-sm aria-disabled:text-muted/70 aria-disabled:hover:bg-transparent sm:px-3" aria-disabled="true">
                  <svg class="icon size-4 rotate-180" aria-hidden="true"><use href="#icon-chevron"/></svg><span><?= e(tr('Poprzednia', 'Previous')) ?></span>
                </a>
              <?php endif; ?>

              <span class="px-1 text-center text-sm font-semibold whitespace-nowrap lg:hidden">
                <?= e(tr(':current z :total', ':current of :total', ['current' => (string) $currentPage, 'total' => (string) $totalPages])) ?>
              </span>

              <div class="hidden items-center gap-1.5 lg:flex">
                <?php
                $previous = 0;
                foreach ($pageNumbers as $pageNum):
                    if ($pageNum > $previous + 1):
                ?>
                  <span aria-hidden="true">…</span>
                <?php endif; ?>
                  <a
                    href="<?= e(build_catalog_url($catalogQuery, $pageNum, null, $selectedGenreIds, $onlyUnrated)) ?>"
                    aria-label="<?= e(tr('Strona :page', 'Page :page', ['page' => (string) $pageNum])) ?>"
                    <?= $pageNum === $currentPage ? 'aria-current="page"' : '' ?>
                    class="action size-11 rounded-[0.625rem] border border-line px-0 text-sm hover:bg-raised aria-[current=page]:border-transparent aria-[current=page]:bg-accent aria-[current=page]:text-on-accent"
                  ><?= e((string) $pageNum) ?></a>
                <?php
                    $previous = $pageNum;
                endforeach;
                ?>
              </div>

              <?php if ($currentPage < $totalPages): ?>
                <a href="<?= e(build_catalog_url($catalogQuery, $currentPage + 1, null, $selectedGenreIds, $onlyUnrated)) ?>" class="action min-h-11 gap-1 rounded-[0.625rem] border border-line px-2 text-sm hover:bg-raised sm:px-3">
                  <span><?= e(tr('Następna', 'Next')) ?></span><svg class="icon size-4" aria-hidden="true"><use href="#icon-chevron"/></svg>
                </a>
              <?php else: ?>
                <a class="action min-h-11 gap-1 rounded-[0.625rem] border border-line px-2 text-sm aria-disabled:text-muted/70 aria-disabled:hover:bg-transparent sm:px-3" aria-disabled="true">
                  <span><?= e(tr('Następna', 'Next')) ?></span><svg class="icon size-4" aria-hidden="true"><use href="#icon-chevron"/></svg>
                </a>
              <?php endif; ?>
            </div>
          </nav>
        <?php endif; ?>
      </section>
    <?php endif; ?>

    <section id="catalog-filter-empty" class="card-surface mt-4 rounded-2xl p-4 lg:p-5" aria-labelledby="catalog-filter-empty-title"<?= $isEmptyFiltered ? '' : ' hidden' ?>>
      <h2 id="catalog-filter-empty-title" class="text-xl leading-tight font-bold"><?= e(tr('Brak filmów spełniających wybrane kryteria.', 'No movies match the selected filters.')) ?></h2>
      <div class="mt-3 flex flex-wrap gap-2">
        <button id="catalog-clear-filters" type="button" class="action action-outline min-h-11"><?= e(tr('Wyczyść filtry', 'Clear filters')) ?></button>
        <noscript>
          <a href="<?= e(build_catalog_url($catalogQuery, 1)) ?>" class="action action-outline min-h-11"><?= e(tr('Wyczyść filtry', 'Clear filters')) ?></a>
        </noscript>
      </div>
    </section>

    <?php if ($allGenres !== []): ?>
      <dialog id="catalog-filter-dialog" class="rating-dialog card-surface max-[375px]:px-3 lg:max-w-[35rem]" aria-labelledby="catalog-filter-title">
        <header class="flex items-center justify-between gap-3">
          <h2 id="catalog-filter-title" class="text-[1.625rem] leading-tight font-bold tracking-tight lg:text-[1.875rem]"><?= e(tr('Gatunki', 'Genres')) ?></h2>
          <button type="button" class="grid size-11 shrink-0 place-items-center rounded-xl border border-control/60 bg-raised hover:bg-ink/8" aria-label="<?= e(tr('Zamknij filtry', 'Close filters')) ?>" data-close-filters autofocus>
            <svg class="icon size-6" aria-hidden="true"><use href="#icon-close"/></svg>
          </button>
        </header>
        <form action="movies.php" method="get" class="mt-3">
          <?php if ($catalogQuery !== ''): ?>
            <input type="hidden" name="q" value="<?= e($catalogQuery) ?>">
          <?php endif; ?>
          <?php if ($onlyUnrated): ?>
            <input type="hidden" name="unrated" value="1">
          <?php endif; ?>
          <fieldset class="min-w-0">
            <legend class="sr-only"><?= e(tr('Gatunki filmów', 'Movie genres')) ?></legend>
            <div id="catalog-genre-options" class="grid grid-cols-2 gap-x-1.5 lg:grid-cols-3 lg:gap-x-2.5"></div>
          </fieldset>
          <div class="mt-4 grid gap-2 lg:grid-cols-2">
            <button type="submit" class="action action-primary min-h-11 lg:col-start-2 lg:row-start-1"><?= e(tr('Pokaż wyniki', 'Show results')) ?></button>
            <button type="button" class="action min-h-11 text-focus hover:bg-raised lg:col-start-1 lg:row-start-1" data-reset-filters><?= e(tr('Wyczyść filtry', 'Clear filters')) ?></button>
          </div>
        </form>
      </dialog>
      <script id="catalog-filter-config" type="application/json"><?= $filterConfigJson !== false ? $filterConfigJson : '{}' ?></script>
    <?php endif; ?>
<?php
require __DIR__ . '/templates/footer.php';
