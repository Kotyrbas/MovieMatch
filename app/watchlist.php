<?php
declare(strict_types=1);

require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/config/auth.php';
require_once __DIR__ . '/config/movies_repository.php';
require_once __DIR__ . '/config/watchlist_repository.php';
require_once __DIR__ . '/templates/quick_rating_dialog.php';

start_session();
$user = require_login('watchlist.php', false, 'Zaloguj się, aby zobaczyć swoją listę filmów do obejrzenia.');

$allowedSorts = ['date_desc', 'date_asc', 'title_asc', 'year_desc', 'rating_desc'];
$rawSort = isset($_GET['sort']) && is_string($_GET['sort']) ? trim($_GET['sort']) : 'date_desc';
$sort = in_array($rawSort, $allowedSorts, true) ? $rawSort : 'date_desc';
$onlyUnrated = isset($_GET['unrated']) && $_GET['unrated'] === '1';

$items = [];
$loadError = null;

try {
    $pdo = get_db();
    $items = fetch_user_watchlist($pdo, $user['id'], $sort, false);
} catch (PDOException $exception) {
    error_log('MovieMatch watchlist.php DB error: ' . $exception->getMessage());
    $loadError = 'Nie udało się wczytać listy filmów do obejrzenia. Spróbuj ponownie za chwilę.';
}

$totalCount = count($items);
$ratedCount = 0;
foreach ($items as $item) {
    if ($item['user_rating'] !== null) {
        $ratedCount++;
    }
}
$unratedCount = $totalCount - $ratedCount;

$visibleItems = $onlyUnrated
    ? array_values(array_filter($items, static fn(array $m): bool => $m['user_rating'] === null))
    : $items;

$flashSuccess = get_flash('watchlist_success') ?? get_flash('rating_success');
$flashError = get_flash('watchlist_error') ?? get_flash('rating_error');

$watchlistConfigJson = json_encode(
    [
        'csrfToken' => csrf_token(),
        'initialSort' => $sort,
        'onlyUnrated' => $onlyUnrated,
        'items' => $items,
    ],
    JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP
);

$pageTitle = 'Do obejrzenia — MovieMatch';
$activeNav = 'watchlist';
$searchQuery = '';
$catalogHref = 'movies.php';
$mainId = 'watchlist-content';
$extraScripts = ['js/watchlist.js', 'js/quick-rating.js'];
$afterFooterHtml = render_quick_rating_dialog('watchlist.php');

require __DIR__ . '/templates/header.php';
?>
    <section id="watchlist-root" aria-labelledby="watchlist-title">
      <div class="grid min-w-0 items-start gap-4 lg:grid-cols-[minmax(0,1fr)_auto]">
        <div>
          <h1 id="watchlist-title" tabindex="-1" class="app-title">Do obejrzenia</h1>
          <p class="mt-1.5 text-sm leading-5 text-muted lg:text-base">
            Twoja osobista watchlista filmów zapisanych na później. Dodawaj tytuły w katalogu, polecanych lub na stronie filmu.
          </p>
        </div>
        <a href="movies.php" class="action action-primary min-h-11 justify-self-start px-4 text-sm lg:min-h-12 lg:justify-self-end">
          <svg class="icon size-5" aria-hidden="true"><use href="#icon-film"/></svg>
          Przeglądaj filmy
        </a>
      </div>

      <!-- Podsumowanie -->
      <div class="mt-4 grid grid-cols-3 gap-2.5 sm:gap-3.5 lg:mt-6">
        <div class="card-surface rounded-2xl p-3.5 sm:p-4">
          <p class="text-xs text-muted">Na liście</p>
          <p id="watchlist-stat-total" class="mt-1 text-2xl font-bold tabular-nums lg:text-3xl"><?= e((string) $totalCount) ?></p>
        </div>
        <div class="card-surface rounded-2xl p-3.5 sm:p-4">
          <p class="text-xs text-muted">Nieobejrzane</p>
          <p id="watchlist-stat-unrated" class="mt-1 text-2xl font-bold tabular-nums text-focus lg:text-3xl"><?= e((string) $unratedCount) ?></p>
        </div>
        <div class="card-surface rounded-2xl p-3.5 sm:p-4">
          <p class="text-xs text-muted">Już ocenione</p>
          <p id="watchlist-stat-rated" class="mt-1 text-2xl font-bold tabular-nums text-match lg:text-3xl"><?= e((string) $ratedCount) ?></p>
        </div>
      </div>

      <!-- Filtry i sortowanie -->
      <div class="mt-4 flex flex-wrap items-center justify-between gap-3 lg:mt-5">
        <div class="flex flex-wrap items-center gap-2" role="group" aria-label="Filtr listy do obejrzenia">
          <a
            href="<?= e('watchlist.php?sort=' . rawurlencode($sort)) ?>"
            id="watchlist-filter-all"
            class="action min-h-10 px-3.5 text-sm <?= !$onlyUnrated ? 'action-primary' : 'action-outline' ?>"
          >Wszystkie</a>
          <a
            href="<?= e('watchlist.php?sort=' . rawurlencode($sort) . '&unrated=1') ?>"
            id="watchlist-filter-unrated"
            class="action min-h-10 px-3.5 text-sm <?= $onlyUnrated ? 'action-primary' : 'action-outline' ?>"
          >Tylko nieocenione</a>
        </div>

        <label class="flex min-h-11 min-w-0 items-center gap-2 rounded-xl border border-control bg-surface px-3 text-sm font-semibold sm:min-w-64">
          <span>Sortuj</span>
          <select id="watchlist-sort" name="sort" class="min-h-10 min-w-0 flex-1 rounded-lg bg-surface pr-1 text-ink">
            <option value="date_desc"<?= $sort === 'date_desc' ? ' selected' : '' ?>>Ostatnio dodane</option>
            <option value="date_asc"<?= $sort === 'date_asc' ? ' selected' : '' ?>>Najstarsze na liście</option>
            <option value="title_asc"<?= $sort === 'title_asc' ? ' selected' : '' ?>>Tytuł A–Z</option>
            <option value="year_desc"<?= $sort === 'year_desc' ? ' selected' : '' ?>>Najnowsze premiery</option>
            <option value="rating_desc"<?= $sort === 'rating_desc' ? ' selected' : '' ?>>Najwyższa ocena TMDB</option>
          </select>
        </label>
      </div>

      <!-- Pasek cofania usunięcia -->
      <div
        id="watchlist-undo"
        role="status"
        class="card-surface mt-4 flex flex-wrap items-center justify-between gap-3 rounded-xl px-4 py-2.5 text-sm"
        hidden
      >
        <span id="watchlist-undo-text" class="text-muted"></span>
        <button id="watchlist-undo-btn" type="button" class="action action-outline min-h-10 rounded-lg px-3.5 text-sm">Cofnij</button>
      </div>

      <p id="watchlist-notice" role="status" class="mt-3 text-sm text-match empty:sr-only"><?= e($flashSuccess ?? '') ?></p>
      <p id="watchlist-error" role="alert" class="mt-2 text-sm text-error empty:sr-only"><?= e($flashError ?? $loadError ?? '') ?></p>

      <!-- Siatka filmów -->
      <ul
        id="watchlist-grid"
        aria-label="Lista filmów do obejrzenia"
        class="mt-4 grid grid-cols-2 gap-3 sm:gap-3.5 md:grid-cols-3 lg:mt-5 lg:gap-4 xl:grid-cols-4"
        <?= $visibleItems === [] ? 'hidden' : '' ?>
      >
        <?php foreach ($visibleItems as $movie): ?>
          <?php
          $detailsUrl = 'movie.php?id=' . (int) $movie['id'];
          $hasPoster = is_string($movie['poster']) && $movie['poster'] !== '';
          ?>
          <li class="card-surface flex min-w-0 flex-col overflow-hidden rounded-[0.875rem] lg:rounded-2xl" data-movie-card-id="<?= e((string) $movie['id']) ?>" data-watchlist-card="<?= e((string) $movie['id']) ?>">
            <div class="relative aspect-[2/3] w-full shrink-0 overflow-hidden bg-linear-to-br from-raised to-page">
              <a href="<?= e($detailsUrl) ?>" tabindex="-1" aria-hidden="true" class="relative grid size-full place-items-center">
                <div class="grid justify-items-center gap-2 text-sm text-muted" data-poster-fallback<?= $hasPoster ? ' hidden' : '' ?>>
                  <svg class="icon size-8 text-accent" aria-hidden="true"><use href="#icon-film"/></svg>
                  Brak plakatu
                </div>
                <?php if ($hasPoster): ?>
                  <img
                    src="<?= e($movie['poster']) ?>"
                    alt=""
                    width="300"
                    height="450"
                    loading="lazy"
                    decoding="async"
                    class="movie-poster"
                    data-poster
                  >
                <?php endif; ?>
              </a>
              <form action="api/watchlist.php" method="post" data-watchlist-remove-form="<?= e((string) $movie['id']) ?>">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="remove">
                <input type="hidden" name="movie_id" value="<?= e((string) $movie['id']) ?>">
                <input type="hidden" name="return_url" value="watchlist.php">
                <button
                  type="submit"
                  class="rec-dismiss-btn"
                  title="Usuń z listy do obejrzenia"
                  aria-label="<?= e('Usuń z listy do obejrzenia: ' . $movie['title']) ?>"
                >
                  <svg class="icon size-4" aria-hidden="true"><use href="#icon-close"/></svg>
                </button>
              </form>
            </div>

            <div class="flex flex-1 flex-col p-2.5 sm:p-3 lg:p-3.5">
              <?php if ($movie['vote_average_formatted'] !== null && $movie['vote_count'] > 0): ?>
                <p class="text-xs font-semibold text-accent">TMDB ★ <?= e($movie['vote_average_formatted']) ?></p>
              <?php endif; ?>
              <h2 class="mt-0.5 text-base leading-tight font-bold tracking-[-0.018em] wrap-anywhere sm:text-[1.125rem] lg:text-[1.1875rem]">
                <a href="<?= e($detailsUrl) ?>" class="hover:underline"><?= e($movie['title']) ?></a>
              </h2>
              <?php if ($movie['meta'] !== ''): ?>
                <p class="mt-1 text-xs leading-5 text-muted sm:text-sm"><?= e($movie['meta']) ?></p>
              <?php endif; ?>
              <p class="mt-1.5 text-xs text-muted sm:text-sm lg:mt-2.5" data-card-rating-row<?= $movie['user_rating'] === null ? ' hidden' : '' ?>>
                Twoja ocena
                <strong class="ml-1 font-bold text-match" data-card-rating-value>
                  <?= $movie['user_rating'] !== null ? e(format_rating_pl((float) $movie['user_rating']) . ' / 10') : '' ?>
                </strong>
              </p>

              <div class="mt-auto grid gap-2 pt-2.5 lg:pt-3.5">
                <a href="<?= e($detailsUrl) ?>" class="action action-primary w-full text-sm">Pokaż film</a>
                <button
                  type="button"
                  class="action action-outline w-full text-sm"
                  data-quick-rate-btn
                  data-movie-id="<?= e((string) $movie['id']) ?>"
                  data-movie-title="<?= e($movie['title']) ?>"
                  data-user-rating="<?= $movie['user_rating'] !== null ? e(number_format((float) $movie['user_rating'], 1, '.', '')) : '' ?>"
                  aria-label="<?= e(($movie['user_rating'] !== null ? 'Zmień ocenę filmu: ' : 'Oceń film: ') . $movie['title']) ?>"
                >
                  <svg class="icon size-4 text-accent" aria-hidden="true"><use href="#icon-star"/></svg>
                  <span data-quick-rate-label><?= $movie['user_rating'] !== null ? 'Zmień ocenę' : 'Oceń film' ?></span>
                </button>
              </div>
            </div>
          </li>
        <?php endforeach; ?>
      </ul>

      <section id="watchlist-empty" aria-labelledby="watchlist-empty-title" class="card-surface mt-4 rounded-2xl p-6 text-center sm:p-8"<?= $visibleItems !== [] ? ' hidden' : '' ?>>
        <svg class="icon mx-auto size-10 text-accent" aria-hidden="true"><use href="#icon-bookmark"/></svg>
        <h2 id="watchlist-empty-title" class="mt-3 text-xl font-bold">
          <?= $onlyUnrated && $totalCount > 0 ? 'Wszystkie filmy na liście zostały już ocenione' : 'Twoja lista do obejrzenia jest pusta' ?>
        </h2>
        <p id="watchlist-empty-desc" class="mx-auto mt-1.5 max-w-md text-sm text-muted">
          <?= $onlyUnrated && $totalCount > 0
              ? 'Przełącz filtr na „Wszystkie”, aby zobaczyć całą swoją listę, lub dodaj nowe tytuły z katalogu.'
              : 'Kliknij ikonę zakładki na dowolnej karcie filmu lub na stronie szczegółów, aby zapisać go na później.' ?>
        </p>
        <a href="movies.php" class="action action-primary mt-5 min-h-11 px-5">Przeglądaj katalog filmów</a>
      </section>

      <script id="watchlist-config" type="application/json"><?= $watchlistConfigJson !== false ? $watchlistConfigJson : '{}' ?></script>
    </section>
<?php
require __DIR__ . '/templates/footer.php';
