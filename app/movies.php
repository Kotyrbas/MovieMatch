<?php
declare(strict_types=1);

require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/config/auth.php';
require_once __DIR__ . '/config/movies_repository.php';

start_session();
$user = current_user();

$rawQuery = isset($_GET['q']) && is_string($_GET['q']) ? $_GET['q'] : '';
$catalogQuery = utf8_substr(trim($rawQuery), 0, 120);

$rawPage = isset($_GET['page']) && is_string($_GET['page']) ? trim($_GET['page']) : '1';
$requestedPage = ctype_digit($rawPage) && (int) $rawPage > 0 ? (int) $rawPage : 1;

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
        $selectedGenreIds
    );
} catch (PDOException $exception) {
    error_log('MovieMatch movies.php DB error: ' . $exception->getMessage());
    $loadError = 'Nie udało się wczytać filmów z bazy danych. Spróbuj ponownie za chwilę.';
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
        'movies' => $catalog['movies'],
        'total' => $catalog['total'],
        'page' => $catalog['page'],
        'total_pages' => $catalog['total_pages'],
        'page_size' => $catalog['page_size'],
        'authenticated' => $user !== null,
    ]);
}

/**
 * Buduje adres URL katalogu lub szczegółów filmu z zachowaniem frazy, filtrów gatunków i paginacji.
 *
 * @param list<int> $genreIds
 */
function build_catalog_url(string $query, int $page = 1, ?int $movieId = null, array $genreIds = []): string
{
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
$hasActiveFilters = $selectedGenreIds !== [];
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
        'query' => $catalogQuery,
    ],
    JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP
);

$pageTitle = $catalogQuery !== ''
    ? 'Wyniki dla „' . $catalogQuery . '” — MovieMatch'
    : 'Filmy — MovieMatch';
$activeNav = 'movies';
$searchQuery = $catalogQuery;
$searchGenreIds = $selectedGenreIds;
$catalogHref = 'movies.php';
$mainId = 'catalog-content';
$extraScripts = ['js/catalog-filters.js', 'js/movies-php.js'];

require __DIR__ . '/templates/header.php';
?>
    <div class="grid min-w-0 items-center gap-3 lg:grid-cols-[minmax(0,1fr)_auto] lg:gap-4">
      <div class="min-w-0">
        <h1 id="catalog-title" tabindex="-1" class="app-title">
          <?= $catalogQuery !== '' ? e('Wyniki dla „' . $catalogQuery . '”') : 'Filmy' ?>
        </h1>
        <p class="mt-1.5 text-sm text-muted lg:mt-2 lg:text-base">Od największej liczby głosów</p>
      </div>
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
          <span data-filter-label><?= $hasActiveFilters ? e('Filtry (' . count($selectedGenreIds) . ')') : 'Filtry' ?></span>
        </button>
      <?php endif; ?>
    </div>

    <?php if ($allGenres !== []): ?>
      <div id="catalog-genre-chips" class="mt-3 flex flex-wrap gap-2 lg:mt-4" role="group" aria-label="Popularne gatunki"></div>
    <?php endif; ?>

    <?php if ($loadError !== null): ?>
      <p id="catalog-status" role="status" class="mt-5 text-sm text-error"><?= e($loadError) ?></p>
      <a href="<?= e(build_catalog_url($catalogQuery, $requestedPage, null, $selectedGenreIds)) ?>" class="action action-outline mt-3">Spróbuj ponownie</a>
    <?php elseif ($isEmptyFiltered): ?>
      <p id="catalog-status" role="status" class="sr-only">Brak filmów spełniających wybrane kryteria.</p>
    <?php elseif ($movies === []): ?>
      <p id="catalog-status" role="status" class="mt-5 text-sm text-muted">
        <?= $catalogQuery !== ''
            ? 'Brak filmów pasujących do tytułu. Spróbuj innej frazy.'
            : 'Brak filmów w katalogu.' ?>
      </p>
      <?php if ($catalogQuery !== ''): ?>
        <a href="movies.php" class="action action-outline mt-3">Pokaż wszystkie filmy</a>
      <?php endif; ?>
    <?php else: ?>
      <p id="catalog-status" role="status" class="sr-only">
        <?= e('Liczba filmów: ' . number_format($total, 0, ',', ' ') . '. Strona ' . $currentPage . '.') ?>
      </p>

      <section id="catalog-results" aria-labelledby="catalog-title">
        <ul id="catalog-grid" class="mt-4 grid gap-3.5 sm:grid-cols-2 lg:mt-5 lg:grid-cols-3 lg:gap-4 xl:grid-cols-4">
          <?php foreach ($movies as $index => $movie): ?>
            <?php
            $detailsUrl = build_catalog_url($catalogQuery, $currentPage, (int) $movie['id'], $selectedGenreIds);
            $hasPoster = is_string($movie['poster']) && $movie['poster'] !== '';
            ?>
            <li class="card-surface flex min-w-0 flex-col overflow-hidden rounded-[0.875rem] lg:rounded-2xl">
              <div class="relative grid h-[7.125rem] shrink-0 place-items-center bg-linear-to-br from-raised to-page sm:h-44 xl:h-[15.5rem]">
                <div class="grid justify-items-center gap-2 text-sm text-muted" data-poster-fallback<?= $hasPoster ? ' hidden' : '' ?>>
                  <svg class="icon size-8 text-accent" aria-hidden="true"><use href="#icon-film"/></svg>
                  Brak plakatu
                </div>
                <?php if ($hasPoster): ?>
                  <img
                    src="<?= e($movie['poster']) ?>"
                    alt=""
                    width="320"
                    height="260"
                    loading="<?= $index < 4 ? 'eager' : 'lazy' ?>"
                    decoding="async"
                    class="movie-poster"
                    data-poster
                  >
                <?php endif; ?>
              </div>

              <div class="flex flex-1 flex-col px-3 pt-2.5 pb-2.5 lg:p-3.5">
                <h2 class="text-[1.1875rem] leading-tight font-bold tracking-[-0.018em] wrap-anywhere">
                  <?= e($movie['title']) ?>
                </h2>

                <?php if ($movie['meta'] !== ''): ?>
                  <p class="mt-1 text-sm leading-5 text-muted"><?= e($movie['meta']) ?></p>
                <?php endif; ?>

                <?php if ($movie['user_rating'] !== null): ?>
                  <p class="mt-1.5 text-sm text-muted lg:mt-2.5">
                    Twoja ocena
                    <strong class="ml-1 font-bold text-match"><?= e(format_rating_pl((float) $movie['user_rating'])) ?> / 10</strong>
                  </p>
                <?php endif; ?>

                <div class="mt-auto pt-2.5 lg:pt-3.5">
                  <a
                    href="<?= e($detailsUrl) ?>"
                    aria-label="<?= e('Pokaż film: ' . $movie['title']) ?>"
                    class="action action-primary w-full text-sm"
                  >Pokaż film</a>
                </div>
              </div>
            </li>
          <?php endforeach; ?>
        </ul>

        <?php if ($totalPages >= 2): ?>
          <nav id="catalog-pagination" aria-label="Strony katalogu filmów" class="mt-5 grid gap-2 border-t border-line/70 pt-3 lg:mt-6 lg:flex lg:items-center lg:justify-between">
            <p id="catalog-range" class="text-center text-sm text-muted lg:text-left">
              <?= e(number_format($firstItem, 0, ',', ' ') . '–' . number_format($lastItem, 0, ',', ' ') . ' z ' . number_format($total, 0, ',', ' ') . ' filmów') ?>
            </p>

            <div class="flex items-center justify-between gap-1.5">
              <?php if ($currentPage > 1): ?>
                <a href="<?= e(build_catalog_url($catalogQuery, $currentPage - 1, null, $selectedGenreIds)) ?>" class="action min-h-11 gap-1 rounded-[0.625rem] border border-line px-2 text-sm hover:bg-raised sm:px-3">
                  <svg class="icon size-4 rotate-180" aria-hidden="true"><use href="#icon-chevron"/></svg><span>Poprzednia</span>
                </a>
              <?php else: ?>
                <a class="action min-h-11 gap-1 rounded-[0.625rem] border border-line px-2 text-sm aria-disabled:text-muted/70 aria-disabled:hover:bg-transparent sm:px-3" aria-disabled="true">
                  <svg class="icon size-4 rotate-180" aria-hidden="true"><use href="#icon-chevron"/></svg><span>Poprzednia</span>
                </a>
              <?php endif; ?>

              <span class="px-1 text-center text-sm font-semibold whitespace-nowrap lg:hidden">
                <?= e($currentPage . ' z ' . $totalPages) ?>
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
                    href="<?= e(build_catalog_url($catalogQuery, $pageNum, null, $selectedGenreIds)) ?>"
                    aria-label="<?= e('Strona ' . $pageNum) ?>"
                    <?= $pageNum === $currentPage ? 'aria-current="page"' : '' ?>
                    class="action size-11 rounded-[0.625rem] border border-line px-0 text-sm hover:bg-raised aria-[current=page]:border-transparent aria-[current=page]:bg-accent aria-[current=page]:text-on-accent"
                  ><?= e((string) $pageNum) ?></a>
                <?php
                    $previous = $pageNum;
                endforeach;
                ?>
              </div>

              <?php if ($currentPage < $totalPages): ?>
                <a href="<?= e(build_catalog_url($catalogQuery, $currentPage + 1, null, $selectedGenreIds)) ?>" class="action min-h-11 gap-1 rounded-[0.625rem] border border-line px-2 text-sm hover:bg-raised sm:px-3">
                  <span>Następna</span><svg class="icon size-4" aria-hidden="true"><use href="#icon-chevron"/></svg>
                </a>
              <?php else: ?>
                <a class="action min-h-11 gap-1 rounded-[0.625rem] border border-line px-2 text-sm aria-disabled:text-muted/70 aria-disabled:hover:bg-transparent sm:px-3" aria-disabled="true">
                  <span>Następna</span><svg class="icon size-4" aria-hidden="true"><use href="#icon-chevron"/></svg>
                </a>
              <?php endif; ?>
            </div>
          </nav>
        <?php endif; ?>
      </section>
    <?php endif; ?>

    <section id="catalog-filter-empty" class="card-surface mt-4 rounded-2xl p-4 lg:p-5" aria-labelledby="catalog-filter-empty-title"<?= $isEmptyFiltered ? '' : ' hidden' ?>>
      <h2 id="catalog-filter-empty-title" class="text-xl leading-tight font-bold">Brak filmów spełniających wybrane kryteria.</h2>
      <div class="mt-3 flex flex-wrap gap-2">
        <button id="catalog-clear-filters" type="button" class="action action-outline min-h-11">Wyczyść filtry</button>
        <noscript>
          <a href="<?= e(build_catalog_url($catalogQuery, 1)) ?>" class="action action-outline min-h-11">Wyczyść filtry</a>
        </noscript>
      </div>
    </section>

    <?php if ($allGenres !== []): ?>
      <dialog id="catalog-filter-dialog" class="rating-dialog card-surface max-[375px]:px-3 lg:max-w-[35rem]" aria-labelledby="catalog-filter-title">
        <header class="flex items-center justify-between gap-3">
          <h2 id="catalog-filter-title" class="text-[1.625rem] leading-tight font-bold tracking-tight lg:text-[1.875rem]">Gatunki</h2>
          <button type="button" class="grid size-11 shrink-0 place-items-center rounded-xl border border-control/60 bg-raised hover:bg-ink/8" aria-label="Zamknij filtry" data-close-filters autofocus>
            <svg class="icon size-6" aria-hidden="true"><use href="#icon-close"/></svg>
          </button>
        </header>
        <form action="movies.php" method="get" class="mt-3">
          <?php if ($catalogQuery !== ''): ?>
            <input type="hidden" name="q" value="<?= e($catalogQuery) ?>">
          <?php endif; ?>
          <fieldset class="min-w-0">
            <legend class="sr-only">Gatunki filmów</legend>
            <div id="catalog-genre-options" class="grid grid-cols-2 gap-x-1.5 lg:grid-cols-3 lg:gap-x-2.5"></div>
          </fieldset>
          <div class="mt-4 grid gap-2 lg:grid-cols-2">
            <button type="submit" class="action action-primary min-h-11 lg:col-start-2 lg:row-start-1">Pokaż wyniki</button>
            <button type="button" class="action min-h-11 text-focus hover:bg-raised lg:col-start-1 lg:row-start-1" data-reset-filters>Wyczyść filtry</button>
          </div>
        </form>
      </dialog>
      <script id="catalog-filter-config" type="application/json"><?= $filterConfigJson !== false ? $filterConfigJson : '{}' ?></script>
    <?php endif; ?>
<?php
require __DIR__ . '/templates/footer.php';
