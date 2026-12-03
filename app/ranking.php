<?php
declare(strict_types=1);

require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/config/auth.php';
require_once __DIR__ . '/config/movies_repository.php';

start_session();
$user = require_login('ranking.php', false, 'Zaloguj się, aby zobaczyć swoje recenzje.');

$allowedSorts = ['rating_desc', 'rating_asc', 'date_desc', 'date_asc'];
$rawSort = isset($_GET['sort']) && is_string($_GET['sort']) ? trim($_GET['sort']) : 'rating_desc';
$sort = in_array($rawSort, $allowedSorts, true) ? $rawSort : 'rating_desc';

$ratings = [];
$loadError = null;

try {
    $pdo = get_db();
    $ratings = fetch_user_ratings($pdo, $user['id'], $sort);
} catch (PDOException $exception) {
    error_log('MovieMatch ranking.php DB error: ' . $exception->getMessage());
    $loadError = 'Nie udało się wczytać ocen.';
}

$isJsonRequest = wants_json() || (isset($_GET['format']) && $_GET['format'] === 'json');
if ($isJsonRequest) {
    if ($loadError !== null) {
        json_response(['ok' => false, 'error' => $loadError], 500);
    }

    json_response([
        'ok' => true,
        'sort' => $sort,
        'ratings' => $ratings,
    ]);
}

$flashNotice = get_flash('ranking_notice');
$flashError = get_flash('ranking_error');

$rankingConfigJson = json_encode(
    [
        'csrfToken' => csrf_token(),
        'initialSort' => $sort,
        'initialRatings' => $loadError === null ? $ratings : null,
        'loadError' => $loadError,
    ],
    JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP
);

$pageTitle = 'Moje recenzje — MovieMatch';
$activeNav = 'ranking';
$searchQuery = '';
$catalogHref = 'movies.php';
$mainId = 'ranking-content';
$extraScripts = ['js/movie-rating-dialog.js', 'js/ranking.js', 'js/ranking-php.js'];

require __DIR__ . '/templates/header.php';
?>
    <div class="grid min-w-0 items-center gap-4 lg:grid-cols-[minmax(0,1fr)_auto]">
      <h1 id="ranking-title" tabindex="-1" class="app-title">Moje recenzje</h1>
      <label class="flex min-h-11 min-w-0 items-center gap-2 rounded-xl border border-control bg-surface px-3 text-sm font-semibold lg:min-w-60">
        <span>Sortuj</span>
        <select id="ranking-sort" name="sort" class="min-h-11 min-w-0 flex-1 rounded-lg bg-surface pr-1 text-ink" disabled>
          <option value="rating_desc"<?= $sort === 'rating_desc' ? ' selected' : '' ?>>Najwyższa ocena</option>
          <option value="rating_asc"<?= $sort === 'rating_asc' ? ' selected' : '' ?>>Najniższa ocena</option>
          <option value="date_desc"<?= $sort === 'date_desc' ? ' selected' : '' ?>>Najnowsze</option>
          <option value="date_asc"<?= $sort === 'date_asc' ? ' selected' : '' ?>>Najstarsze</option>
        </select>
      </label>
    </div>

    <p id="ranking-state" role="status" class="mt-4 text-sm <?= $flashError !== null ? 'text-error' : 'text-muted' ?> empty:sr-only"><?= e($flashError ?? '') ?></p>
    <button id="ranking-retry" type="button" class="action action-outline mt-3" hidden>Spróbuj ponownie</button>
    <p id="ranking-notice" role="status" class="mt-4 text-sm text-match empty:sr-only"><?= e($flashNotice ?? '') ?></p>

    <noscript>
      <?php if ($loadError !== null): ?>
        <p class="mt-4 text-sm text-error"><?= e($loadError) ?></p>
      <?php elseif ($ratings === []): ?>
        <section aria-labelledby="ranking-empty-noscript-title" class="card-surface mt-4 rounded-2xl p-5 lg:mt-6">
          <h2 id="ranking-empty-noscript-title" class="text-xl font-bold">Nie masz jeszcze żadnych ocen.</h2>
          <p class="mt-1 text-muted">Wybierz film z katalogu i wystaw pierwszą ocenę.</p>
          <a href="movies.php" class="action action-primary mt-4">Przejdź do katalogu</a>
        </section>
      <?php else: ?>
        <ul aria-label="Ocenione filmy" class="mt-4 grid gap-2.5 lg:mt-6 lg:gap-3.5">
          <?php foreach ($ratings as $ratedMovie): ?>
            <li class="card-surface flex items-center justify-between gap-4 rounded-xl p-4">
              <div class="min-w-0">
                <h2 class="leading-tight font-bold wrap-anywhere">
                  <a href="<?= e('movie.php?id=' . $ratedMovie['id']) ?>" class="hover:underline"><?= e($ratedMovie['title']) ?></a>
                </h2>
                <?php if ($ratedMovie['meta'] !== ''): ?>
                  <p class="mt-0.5 text-xs text-muted"><?= e($ratedMovie['meta']) ?></p>
                <?php endif; ?>
              </div>
              <div class="flex shrink-0 items-center gap-3">
                <strong class="font-bold whitespace-nowrap text-match tabular-nums"><?= e(format_rating_pl((float) $ratedMovie['rating']) . ' / 10') ?></strong>
                <form action="delete_rating.php" method="post">
                  <?= csrf_field() ?>
                  <input type="hidden" name="movie_id" value="<?= e((string) $ratedMovie['id']) ?>">
                  <button type="submit" class="action action-outline min-h-11 px-3 text-sm text-error">Usuń</button>
                </form>
              </div>
            </li>
          <?php endforeach; ?>
        </ul>
      <?php endif; ?>
    </noscript>

    <ul id="ranking-list" aria-label="Ocenione filmy" class="mt-4 grid gap-2.5 lg:mt-6 lg:gap-3.5" hidden></ul>

    <section id="ranking-empty" aria-labelledby="ranking-empty-title" class="card-surface mt-4 rounded-2xl p-5 lg:mt-6" hidden>
      <h2 id="ranking-empty-title" class="text-xl font-bold">Nie masz jeszcze żadnych ocen.</h2>
      <p class="mt-1 text-muted">Wybierz film z katalogu i wystaw pierwszą ocenę.</p>
      <a href="movies.php" class="action action-primary mt-4">Przejdź do katalogu</a>
    </section>

    <template id="ranking-row">
      <li class="card-surface grid min-w-0 grid-cols-[3.875rem_minmax(0,1fr)_2.75rem] items-center gap-x-2.5 gap-y-1 rounded-xl p-2.5 lg:grid-cols-[minmax(6rem,0.22fr)_minmax(0,1fr)_auto_2.75rem] lg:gap-x-5 lg:rounded-2xl lg:p-3">
        <div class="relative row-span-2 grid h-[4.875rem] place-items-center overflow-hidden rounded-lg bg-raised lg:row-span-1 lg:h-[6.25rem] lg:rounded-xl">
          <span class="grid justify-items-center text-center text-xs text-muted" data-poster-fallback>
            <svg class="icon mb-0.5 size-6 text-accent" aria-hidden="true"><use href="#icon-film"/></svg>
            Brak plakatu
          </span>
          <img alt="" width="160" height="100" loading="lazy" decoding="async" class="movie-poster" data-poster hidden>
        </div>
        <div class="col-start-2 row-start-1 min-w-0 self-end lg:self-center">
          <h2 class="leading-tight font-bold wrap-anywhere lg:text-2xl">
            <a class="rounded-sm hover:underline" data-movie-title></a>
          </h2>
          <p class="mt-0.5 text-xs text-muted empty:hidden lg:mt-1 lg:text-sm" data-movie-meta></p>
        </div>
        <div class="col-start-2 row-start-2 min-w-0 self-start lg:col-start-3 lg:row-start-1 lg:self-center lg:text-right">
          <strong class="block text-base font-bold whitespace-nowrap text-match tabular-nums lg:text-2xl" data-movie-rating></strong>
          <time class="block text-xs text-muted lg:mt-0.5 lg:text-sm" hidden></time>
        </div>
        <button type="button" class="col-start-3 row-span-2 row-start-1 grid size-11 place-items-center rounded-lg hover:bg-raised aria-expanded:bg-raised lg:col-start-4 lg:row-span-1" aria-controls="ranking-actions" aria-expanded="false" data-rating-actions>
          <svg class="icon size-6" aria-hidden="true"><use href="#icon-more"/></svg>
        </button>
      </li>
    </template>

    <div id="ranking-actions" class="app-menu-panel fixed inset-auto m-0 w-48 shadow-xl" popover>
      <button type="button" class="panel-action min-h-11" aria-haspopup="dialog" data-edit-rating>Edytuj ocenę</button>
      <button type="button" class="panel-action min-h-11 text-error" aria-haspopup="dialog" data-remove-rating>Usuń ocenę</button>
    </div>

    <dialog id="remove-rating-dialog" class="rating-dialog card-surface" aria-labelledby="remove-rating-title" aria-describedby="remove-rating-movie remove-rating-description">
      <h2 id="remove-rating-title" class="text-[1.625rem] leading-tight font-bold tracking-tight lg:text-[1.875rem]">Usunąć ocenę?</h2>
      <p id="remove-rating-movie" class="mt-1.5 font-semibold wrap-anywhere"></p>
      <p id="remove-rating-description" class="mt-1.5 text-sm text-muted">Ocena zniknie z Twojego rankingu.</p>
      <p id="remove-rating-status" role="status" tabindex="-1" class="mt-3 text-sm text-muted empty:sr-only"></p>
      <form class="mt-5 grid grid-cols-2 gap-2.5 lg:mt-6 lg:gap-3">
        <button type="button" class="action action-outline min-h-12" autofocus>Anuluj</button>
        <button type="submit" class="action min-h-12 border border-error bg-error text-page hover:bg-error/90 disabled:opacity-60">Usuń ocenę</button>
      </form>
    </dialog>

    <script id="ranking-config" type="application/json"><?= $rankingConfigJson !== false ? $rankingConfigJson : '{}' ?></script>
<?php
require __DIR__ . '/templates/footer.php';
