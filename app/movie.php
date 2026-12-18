<?php
declare(strict_types=1);

require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/config/auth.php';
require_once __DIR__ . '/config/movies_repository.php';
require_once __DIR__ . '/config/watchlist_repository.php';
require_once __DIR__ . '/config/related_movies.php';

start_session();
$user = current_user();

$rawId = $_GET['id'] ?? null;
$rawQuery = isset($_GET['q']) && is_string($_GET['q']) ? $_GET['q'] : '';
$catalogQuery = utf8_substr(trim($rawQuery), 0, 120);
$rawPage = isset($_GET['page']) && is_string($_GET['page']) ? trim($_GET['page']) : '1';
$catalogPage = ctype_digit($rawPage) && (int) $rawPage > 0 ? (int) $rawPage : 1;

$catalogGenreIds = [];
if (isset($_GET['genres'])) {
    $rawGenres = is_array($_GET['genres']) ? $_GET['genres'] : [$_GET['genres']];
    foreach ($rawGenres as $rawGenre) {
        if (is_string($rawGenre) && ctype_digit(trim($rawGenre)) && (int) trim($rawGenre) > 0) {
            $gid = (int) trim($rawGenre);
            $catalogGenreIds[$gid] = $gid;
        }
    }
    $catalogGenreIds = array_values($catalogGenreIds);
}
$catalogOnlyUnrated = $user !== null && isset($_GET['unrated']) && $_GET['unrated'] === '1';

$returnParts = [];
if ($catalogQuery !== '') {
    $returnParts[] = 'q=' . rawurlencode($catalogQuery);
}
foreach ($catalogGenreIds as $gid) {
    $returnParts[] = 'genres%5B%5D=' . rawurlencode((string) $gid);
}
if ($catalogOnlyUnrated) {
    $returnParts[] = 'unrated=1';
}
if ($catalogPage > 1) {
    $returnParts[] = 'page=' . rawurlencode((string) $catalogPage);
}
$catalogReturnUrl = $returnParts !== [] ? 'movies.php?' . implode('&', $returnParts) : 'movies.php';

$movie = null;
$movieId = 0;
$stateMessage = null;
$httpStatus = 200;
$canRetry = false;

if ($rawId === null || (is_string($rawId) && trim($rawId) === '')) {
    $stateMessage = tr('Brakuje identyfikatora filmu. Wybierz film z katalogu.', 'Movie ID is missing. Choose a movie from the catalog.');
    $httpStatus = 400;
} elseif (!is_string($rawId) || !ctype_digit($rawId) || (int) $rawId <= 0) {
    $stateMessage = tr('Nieprawidłowy identyfikator filmu.', 'Invalid movie ID.');
    $httpStatus = 400;
} else {
    $movieId = (int) $rawId;
    try {
        $pdo = get_db();
        $movie = fetch_movie_details($pdo, $movieId, $user !== null ? $user['id'] : null);
        if ($movie === null) {
            $stateMessage = tr('Nie znaleziono filmu.', 'Movie not found.');
            $httpStatus = 404;
        }
    } catch (PDOException $exception) {
        error_log('MovieMatch movie.php DB error: ' . $exception->getMessage());
        $stateMessage = tr('Nie udało się wczytać szczegółów filmu.', 'Failed to load movie details.');
        $httpStatus = 500;
        $canRetry = true;
    }
}

$watchProviders = null;
$inWatchlist = false;
$seriesRelations = [
    'has_prequel' => false,
    'has_sequel' => false,
    'collection_name' => null,
    'prequel' => null,
    'sequel' => null,
    'earlier_parts' => [],
    'later_parts' => [],
    'source' => 'none',
];
$similarMovies = [
    'source' => 'none',
    'items' => [],
];

if ($movie !== null) {
    if ($user !== null) {
        try {
            $inWatchlist = is_movie_in_watchlist(get_db(), $user['id'], (int) $movie['id']);
        } catch (Throwable $exception) {
            error_log('MovieMatch movie.php watchlist error: ' . $exception->getMessage());
        }
    }

    try {
        $pdoRelated = get_db();
        $watchProviders = fetch_watch_providers($pdoRelated, $movie['id']);
    } catch (PDOException $exception) {
        error_log('MovieMatch movie.php watch_providers error: ' . $exception->getMessage());
    }

    try {
        $pdoRelated = get_db();
        $seriesRelations = fetch_movie_series_relations($pdoRelated, $movie);
    } catch (Throwable $exception) {
        error_log('MovieMatch movie.php series_relations error: ' . $exception->getMessage());
    }

    try {
        $pdoRelated = get_db();
        $excludeForSimilar = [];
        if (is_array($seriesRelations['prequel'])) {
            $excludeForSimilar[] = (int) $seriesRelations['prequel']['id'];
        }
        if (is_array($seriesRelations['sequel'])) {
            $excludeForSimilar[] = (int) $seriesRelations['sequel']['id'];
        }
        foreach ($seriesRelations['earlier_parts'] as $part) {
            $excludeForSimilar[] = (int) $part['id'];
        }
        foreach ($seriesRelations['later_parts'] as $part) {
            $excludeForSimilar[] = (int) $part['id'];
        }
        $similarMovies = fetch_similar_movies($pdoRelated, $movie, $excludeForSimilar, 6);
    } catch (Throwable $exception) {
        error_log('MovieMatch movie.php similar_movies error: ' . $exception->getMessage());
    }
}

$isJsonRequest = wants_json() || (isset($_GET['format']) && $_GET['format'] === 'json');
if ($isJsonRequest) {
    if ($movie === null) {
        json_response(['ok' => false, 'error' => $stateMessage ?? tr('Nie znaleziono filmu.', 'Movie not found.')], $httpStatus);
    }
    json_response([
        'ok' => true,
        'movie' => $movie,
        'authenticated' => $user !== null,
    ]);
}

if ($httpStatus !== 200) {
    http_response_code($httpStatus);
}

$resolvedMovieId = $movie !== null ? (int) $movie['id'] : ($movieId > 0 ? $movieId : null);
$currentMovieParts = $resolvedMovieId !== null
    ? array_merge(['id=' . rawurlencode((string) $resolvedMovieId)], $returnParts)
    : [];
$currentMovieUrl = $resolvedMovieId !== null
    ? 'movie.php?' . implode('&', $currentMovieParts)
    : $catalogReturnUrl;

$ratingFlashSuccess = get_flash('rating_success') ?? get_flash('watchlist_success');
$ratingFlashError = get_flash('rating_error') ?? get_flash('watchlist_error');

$pageTitle = $movie !== null ? $movie['title'] . ' — MovieMatch' : tr('Szczegóły filmu — MovieMatch', 'Movie details — MovieMatch');
$activeNav = 'movie';
$searchQuery = $catalogQuery;
$searchGenreIds = $catalogGenreIds;
$searchOnlyUnrated = $catalogOnlyUnrated;
$catalogHref = $catalogReturnUrl;
$mainId = 'movie-content';
$cookieTrackedMovieId = $movie !== null ? (int) $movie['id'] : null;
$extraScripts = ($movie !== null && $user !== null) ? ['js/movie-rating-php.js'] : [];

$afterFooterHtml = '';
if ($movie !== null && $user !== null) {
    $initialRating = $movie['user_rating'] !== null ? (float) $movie['user_rating'] : 5.5;
    $initialFormatted = format_rating_pl($initialRating);
    $initialDot = number_format($initialRating, 1, '.', '');
    $fillPercent = (($initialRating - 1.0) / 9.0) * 100.0;

    ob_start();
    ?>
  <dialog
    id="rating-dialog"
    aria-labelledby="rating-title"
    aria-describedby="rating-movie-title"
    class="card-surface fixed inset-x-0 top-auto bottom-0 mx-auto mb-[max(0.625rem,env(safe-area-inset-bottom))] max-h-[calc(100dvh-1.25rem)] w-[calc(100%-1.25rem)] max-w-[33.125rem] overflow-y-auto overscroll-contain rounded-[1.125rem] border-control/70 p-[1.125rem] text-ink shadow-2xl lg:inset-0 lg:m-auto lg:max-h-[calc(100dvh-2rem)] lg:rounded-[1.3125rem] lg:p-7"
  >
    <header class="flex items-start justify-between gap-3">
      <div class="min-w-0">
        <h2 id="rating-title" class="text-[1.625rem] leading-tight font-bold tracking-tight lg:text-[1.875rem]">
          <?= e($movie['user_rating'] !== null ? tr('Edytuj ocenę', 'Edit rating') : tr('Oceń film', 'Rate movie')) ?>
        </h2>
        <p id="rating-movie-title" class="mt-1.5 text-sm text-muted wrap-anywhere lg:text-[0.9375rem]">
          <?= e($movie['title']) ?>
        </p>
      </div>
      <button id="rating-close" type="button" aria-label="<?= e(tr('Zamknij', 'Close')) ?>" class="grid size-11 shrink-0 place-items-center rounded-xl border border-control/60 bg-raised hover:bg-ink/8">
        <svg class="icon size-[1.4375rem]" aria-hidden="true"><use href="#icon-close"/></svg>
      </button>
    </header>

    <form id="rating-form" action="rate_movie.php" method="post" class="mt-5 lg:mt-[1.375rem]">
      <?= csrf_field() ?>
      <input type="hidden" name="movie_id" value="<?= e((string) $movie['id']) ?>">
      <input type="hidden" name="return_url" value="<?= e($currentMovieUrl) ?>">

      <label for="rating-number" class="block font-semibold"><?= e(tr('Twoja ocena', 'Your rating')) ?></label>
      <div class="mt-2 flex items-center gap-2.5">
        <input
          id="rating-number"
          name="rating"
          type="text"
          inputmode="decimal"
          autocomplete="off"
          value="<?= e($initialFormatted) ?>"
          class="auth-input h-[2.875rem] w-[7.5rem] px-3 text-[1.375rem] font-bold tabular-nums"
          aria-describedby="rating-error"
          autofocus
        >
        <span class="text-muted">/ 10</span>
      </div>

      <label for="rating-range" class="sr-only"><?= e(tr('Ustaw ocenę od 1,0 do 10,0', 'Set rating from 1.0 to 10.0')) ?></label>
      <input
        id="rating-range"
        type="range"
        min="1"
        max="10"
        step="0.1"
        value="<?= e($initialDot) ?>"
        style="--rating-fill: <?= e(number_format($fillPercent, 2, '.', '')) ?>%;"
        class="rating-range mt-3.5 block h-11 w-full cursor-pointer rounded-lg disabled:cursor-default"
      >
      <div class="mt-1.5 flex justify-between px-2 text-sm text-muted" aria-hidden="true"><span><?= e(tr('1,0', '1.0')) ?></span><span><?= e(tr('10,0', '10.0')) ?></span></div>

      <div class="mt-4">
        <label for="rating-review-text" class="mb-1.5 block text-sm font-semibold"><?= e(tr('Twoja recenzja', 'Your review')) ?> <span class="font-normal text-muted"><?= e(tr('(opcjonalnie)', '(optional)')) ?></span></label>
        <textarea
          id="rating-review-text"
          name="review_text"
          rows="3"
          maxlength="2000"
          placeholder="<?= e(tr('Napisz kilka zdań o tym filmie...', 'Write a few sentences about this movie...')) ?>"
          class="block w-full rounded-xl border border-control bg-raised/80 px-3.5 py-2.5 text-sm text-ink placeholder:text-muted/80"
        ><?= e((string) ($movie['user_review'] ?? '')) ?></textarea>
      </div>

      <p id="rating-error" role="alert" class="mt-3 text-sm leading-5 text-error empty:sr-only"></p>
      <p id="rating-status" role="status" class="mt-3 text-sm leading-5 text-muted empty:sr-only"></p>

      <div class="mt-5 grid grid-cols-[1fr_1.3fr] gap-2.5 lg:mt-6 lg:gap-3">
        <button id="rating-cancel" type="button" class="action action-outline min-h-12 px-2"><?= e(tr('Anuluj', 'Cancel')) ?></button>
        <button id="rating-save" type="submit" class="action action-primary min-h-12 px-2 transition-none disabled:bg-[#3f3857] disabled:bg-none disabled:text-focus"><?= e(tr('Zapisz ocenę', 'Save rating')) ?></button>
      </div>
    </form>
  </dialog>
    <?php
    $afterFooterHtml = (string) ob_get_clean();
}

require __DIR__ . '/templates/header.php';
?>
    <a id="movie-back" href="<?= e($catalogReturnUrl) ?>" class="inline-flex min-h-11 items-center gap-1.5 rounded-lg text-[0.9375rem] font-semibold text-focus hover:underline">
      <svg class="icon size-[1.0625rem] rotate-180" aria-hidden="true"><use href="#icon-chevron"/></svg>
      <?= e(tr('Wróć do katalogu', 'Back to catalog')) ?>
    </a>

    <?php if ($movie === null): ?>
      <section id="movie-state" aria-labelledby="movie-state-title" class="mt-4 lg:mt-5">
        <h1 id="movie-state-title" tabindex="-1" class="app-title"><?= e(tr('Szczegóły filmu', 'Movie details')) ?></h1>
        <p id="movie-status" role="status" class="mt-2 text-muted"><?= e($stateMessage ?? tr('Nie znaleziono filmu.', 'Movie not found.')) ?></p>
        <?php if ($canRetry): ?>
          <a href="<?= e($currentMovieUrl) ?>" class="action action-outline mt-4"><?= e(tr('Spróbuj ponownie', 'Try again')) ?></a>
        <?php endif; ?>
      </section>
    <?php else: ?>
      <?php
      $hasPoster = is_string($movie['poster']) && $movie['poster'] !== '';
      $userRating = $movie['user_rating'];
      ?>
      <article id="movie-details" aria-labelledby="movie-title" class="mt-0.5 grid min-w-0 items-start gap-5 lg:mt-3.5 lg:grid-cols-[minmax(14rem,20rem)_minmax(0,1fr)] lg:gap-9">
        <div class="card-surface relative mx-auto grid aspect-[2/3] w-full max-w-[16rem] min-w-0 place-items-center overflow-hidden rounded-[0.9375rem] sm:max-w-[18rem] lg:mx-0 lg:max-w-none lg:rounded-[1.125rem]">
          <div id="movie-poster-fallback" class="grid justify-items-center gap-2 text-sm text-muted" data-poster-fallback<?= $hasPoster ? ' hidden' : '' ?>>
            <svg class="icon size-9 text-accent" aria-hidden="true"><use href="#icon-film"/></svg>
            <?= e(tr('Brak plakatu', 'No poster')) ?>
          </div>
          <?php if ($hasPoster): ?>
            <img
              id="movie-poster"
              src="<?= e($movie['poster']) ?>"
              alt="<?= e(tr('Plakat filmu :title', 'Poster for :title', ['title' => $movie['title']])) ?>"
              width="320"
              height="480"
              class="movie-poster"
              data-poster
            >
          <?php endif; ?>
        </div>

        <div class="min-w-0">
          <h1 id="movie-title" tabindex="-1" class="app-title"><?= e($movie['title']) ?></h1>
          <?php if (!empty($movie['alt_title'])): ?>
            <p class="mt-1 text-sm text-muted"><?= e((string) $movie['alt_title']) ?></p>
          <?php endif; ?>

          <?php if ($movie['meta'] !== ''): ?>
            <p id="movie-meta" class="mt-1.5 text-[0.9375rem] leading-6 text-muted lg:mt-3 lg:text-lg">
              <?= e($movie['meta']) ?>
            </p>
          <?php endif; ?>

          <?php if ($movie['vote_average'] !== null && $movie['vote_count'] > 0): ?>
            <p class="mt-1.5 text-sm text-muted">
              <?= e(tr('Średnia TMDB:', 'TMDB average:')) ?> <strong class="font-semibold text-ink"><?= e(format_rating_pl((float) $movie['vote_average'])) ?> / 10</strong>
              (<?= e(tr(':count głosów', ':count votes', ['count' => format_int_localized((int) $movie['vote_count'])])) ?>)
            </p>
          <?php endif; ?>

          <p id="movie-overview" class="mt-3.5 max-w-[36em] text-[0.9375rem] leading-relaxed lg:mt-5 lg:text-[1.0625rem]<?= $movie['overview'] === '' ? ' text-muted' : '' ?>">
            <?= e($movie['overview'] !== '' ? $movie['overview'] : tr('Opis niedostępny.', 'Overview unavailable.')) ?>
          </p>

          <?php if ($movie['director'] !== ''): ?>
            <p class="mt-3 text-sm text-muted">
              <?= e(tr('Reżyseria:', 'Director:')) ?> <span class="text-ink"><?= e($movie['director']) ?></span>
            </p>
          <?php endif; ?>

          <?php if ($movie['cast'] !== []): ?>
            <p class="mt-1.5 text-sm text-muted">
              <?= e(tr('Obsada:', 'Cast:')) ?> <span class="text-ink"><?= e(implode(', ', $movie['cast'])) ?></span>
            </p>
          <?php endif; ?>

          <?php if ($user !== null): ?>
            <p
              id="movie-rating"
              class="card-surface mt-4 flex min-h-12 items-center gap-3 rounded-xl px-4 py-2 text-[0.9375rem] lg:mt-6 lg:min-h-[3.3125rem] lg:text-base"
              <?= $userRating === null ? 'hidden' : '' ?>
            >
              <?= e(tr('Twoja ocena', 'Your rating')) ?>
              <strong id="movie-rating-value" class="text-lg font-bold text-match lg:text-xl">
                <?= $userRating !== null ? e(format_rating_pl((float) $userRating) . ' / 10') : '' ?>
              </strong>
            </p>

            <div
              id="movie-review-box"
              class="card-surface mt-2.5 rounded-xl px-4 py-3 text-sm"
              <?= empty($movie['user_review']) ? 'hidden' : '' ?>
            >
              <p class="text-xs font-semibold text-muted"><?= e(tr('Twoja recenzja', 'Your review')) ?></p>
              <p id="movie-review-value" class="mt-1 leading-relaxed text-ink whitespace-pre-line wrap-anywhere"><?= e((string) ($movie['user_review'] ?? '')) ?></p>
            </div>

            <div class="mt-2.5 grid gap-2.5 sm:grid-cols-2 lg:mt-3">
              <button
                id="movie-rating-action"
                type="button"
                aria-describedby="movie-rating-hint"
                aria-haspopup="dialog"
                data-movie-id="<?= e((string) $movie['id']) ?>"
                data-movie-title="<?= e($movie['title']) ?>"
                data-user-rating="<?= $userRating !== null ? e(number_format((float) $userRating, 1, '.', '')) : '' ?>"
                class="action action-primary min-h-12 w-full lg:min-h-[3.25rem]"
              ><?= e($userRating !== null ? tr('Edytuj ocenę', 'Edit rating') : tr('Oceń film', 'Rate movie')) ?></button>

              <button
                id="movie-watchlist-action"
                type="button"
                data-watchlist-toggle
                data-watchlist-variant="button"
                data-watchlist-status-target="movie-rating-hint"
                data-movie-id="<?= e((string) $movie['id']) ?>"
                data-movie-title="<?= e($movie['title']) ?>"
                data-in-watchlist="<?= $inWatchlist ? '1' : '0' ?>"
                aria-pressed="<?= $inWatchlist ? 'true' : 'false' ?>"
                class="action action-outline min-h-12 w-full lg:min-h-[3.25rem]<?= $inWatchlist ? ' border-accent bg-selected text-focus' : '' ?>"
              >
                <svg class="icon size-5 text-accent" aria-hidden="true"><use href="<?= $inWatchlist ? '#icon-bookmark-filled' : '#icon-bookmark' ?>"/></svg>
                <span data-watchlist-label><?= e($inWatchlist ? tr('Na liście do obejrzenia', 'On your watchlist') : tr('Dodaj do obejrzenia', 'Add to watchlist')) ?></span>
              </button>
            </div>

            <p id="movie-rating-hint" role="status" class="mt-2 text-sm <?= $ratingFlashError !== null ? 'text-error' : ($ratingFlashSuccess !== null ? 'text-match' : 'text-muted') ?>">
              <?= e($ratingFlashError ?? $ratingFlashSuccess ?? '') ?>
            </p>

            <noscript>
              <form action="api/watchlist.php" method="post" class="mt-2">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="toggle">
                <input type="hidden" name="movie_id" value="<?= e((string) $movie['id']) ?>">
                <input type="hidden" name="return_url" value="<?= e($currentMovieUrl) ?>">
                <button type="submit" class="action action-outline min-h-11 w-full text-sm">
                  <?= e($inWatchlist ? tr('Usuń z listy do obejrzenia', 'Remove from watchlist') : tr('Dodaj do listy do obejrzenia', 'Add to watchlist')) ?>
                </button>
              </form>
              <form action="rate_movie.php" method="post" class="card-surface mt-4 grid gap-3 rounded-xl px-4 py-3">
                <?= csrf_field() ?>
                <input type="hidden" name="movie_id" value="<?= e((string) $movie['id']) ?>">
                <input type="hidden" name="return_url" value="<?= e($currentMovieUrl) ?>">
                <label for="noscript-rating" class="font-semibold"><?= e(tr('Wystaw ocenę (1,0–10,0, krok 0,1)', 'Rate movie (1.0–10.0, step 0.1)')) ?></label>
                <input
                  id="noscript-rating"
                  name="rating"
                  type="number"
                  min="1"
                  max="10"
                  step="0.1"
                  required
                  value="<?= e($userRating !== null ? number_format((float) $userRating, 1, '.', '') : '5.5') ?>"
                  class="auth-input"
                >
                <button type="submit" class="action action-primary min-h-12 w-full"><?= e(tr('Zapisz ocenę', 'Save rating')) ?></button>
              </form>
            </noscript>
          <?php else: ?>
            <div class="mt-4 grid gap-2.5 sm:grid-cols-2 lg:mt-6">
              <a
                id="movie-rating-action"
                href="<?= e('login.php?next=' . rawurlencode($currentMovieUrl)) ?>"
                aria-describedby="movie-rating-hint"
                class="action action-primary min-h-12 w-full lg:min-h-[3.25rem]"
              ><?= e(tr('Oceń film', 'Rate movie')) ?></a>
              <a
                href="<?= e('login.php?next=' . rawurlencode($currentMovieUrl)) ?>"
                class="action action-outline min-h-12 w-full lg:min-h-[3.25rem]"
              >
                <svg class="icon size-5 text-accent" aria-hidden="true"><use href="#icon-bookmark"/></svg>
                <?= e(tr('Dodaj do obejrzenia', 'Add to watchlist')) ?>
              </a>
            </div>
            <p id="movie-rating-hint" role="status" class="mt-2 text-sm text-muted">
              <?= e(tr('Zaloguj się, aby wystawić ocenę lub dodać film do swojej listy do obejrzenia.', 'Log in to rate this movie or add it to your watchlist.')) ?>
            </p>
          <?php endif; ?>

          <?php if ($watchProviders !== null): ?>
            <?php
            $wpTypeLabels = [
                'flatrate' => tr('Streaming', 'Streaming'),
                'rent'     => tr('Wypożyczenie', 'Rent'),
                'buy'      => tr('Zakup', 'Buy'),
            ];
            ?>
            <section id="movie-watch-providers" aria-labelledby="watch-providers-title" class="mt-4 lg:mt-6">
              <h2 id="watch-providers-title" class="text-xs font-semibold tracking-tight text-muted"><?= e(tr('Gdzie obejrzeć', 'Where to watch')) ?></h2>
              <div class="mt-3 grid gap-4">
                <?php foreach (['flatrate', 'rent', 'buy'] as $wpType): ?>
                  <?php if ($watchProviders[$wpType] !== []): ?>
                    <div>
                      <p class="mb-2 text-xs font-semibold text-muted"><?= e($wpTypeLabels[$wpType]) ?></p>
                      <ul class="flex flex-wrap gap-2" aria-label="<?= e($wpTypeLabels[$wpType]) ?>">
                        <?php foreach ($watchProviders[$wpType] as $provider): ?>
                          <li>
                            <?php if ($provider['logo'] !== null): ?>
                              <img
                                src="<?= e($provider['logo']) ?>"
                                alt="<?= e($provider['name']) ?>"
                                title="<?= e($provider['name']) ?>"
                                width="44"
                                height="44"
                                loading="lazy"
                                decoding="async"
                                class="size-11 rounded-xl border border-line object-cover"
                              >
                            <?php else: ?>
                              <span class="inline-flex h-11 items-center rounded-xl border border-line bg-raised px-3 text-xs font-semibold text-muted">
                                <?= e($provider['name']) ?>
                              </span>
                            <?php endif; ?>
                          </li>
                        <?php endforeach; ?>
                      </ul>
                    </div>
                  <?php endif; ?>
                <?php endforeach; ?>
              </div>
            </section>
          <?php endif; ?>

          <!-- Sequel i prequel -->
          <section id="movie-series" aria-labelledby="movie-series-title" class="mt-6 border-t border-line/70 pt-5">
            <div class="flex flex-wrap items-center justify-between gap-2">
              <h2 id="movie-series-title" class="text-sm font-semibold tracking-tight text-muted">
                <?= e(tr('Sequel i prequel', 'Sequel & prequel')) ?>
              </h2>
              <?php if (!empty($seriesRelations['collection_name'])): ?>
                <span class="rounded-full border border-line bg-raised px-2.5 py-0.5 text-xs text-muted">
                  <?= e(tr('Seria: :name', 'Series: :name', ['name' => (string) $seriesRelations['collection_name']])) ?>
                </span>
              <?php endif; ?>
            </div>

            <div class="mt-2.5 flex flex-wrap gap-2 text-xs">
              <span class="inline-flex items-center gap-1.5 rounded-full border <?= $seriesRelations['has_prequel'] ? 'border-match/40 bg-selected text-match' : 'border-line bg-raised/70 text-muted' ?> px-3 py-1 font-semibold">
                <?= e($seriesRelations['has_prequel'] ? tr('Prequel: Tak', 'Prequel: Yes') : tr('Prequel: Brak', 'Prequel: None')) ?>
              </span>
              <span class="inline-flex items-center gap-1.5 rounded-full border <?= $seriesRelations['has_sequel'] ? 'border-match/40 bg-selected text-match' : 'border-line bg-raised/70 text-muted' ?> px-3 py-1 font-semibold">
                <?= e($seriesRelations['has_sequel'] ? tr('Sequel: Tak', 'Sequel: Yes') : tr('Sequel: Brak', 'Sequel: None')) ?>
              </span>
            </div>

            <?php if ($seriesRelations['has_prequel'] || $seriesRelations['has_sequel']): ?>
              <div class="mt-3 grid gap-2.5 sm:grid-cols-2">
                <?php
                $seriesCards = [];
                if (is_array($seriesRelations['prequel'])) {
                    $seriesCards[] = ['label' => tr('Prequel (poprzednia część)', 'Prequel (previous part)'), 'movie' => $seriesRelations['prequel']];
                }
                if (is_array($seriesRelations['sequel'])) {
                    $seriesCards[] = ['label' => tr('Sequel (kolejna część)', 'Sequel (next part)'), 'movie' => $seriesRelations['sequel']];
                }
                ?>
                <?php foreach ($seriesCards as $card): ?>
                  <?php
                  $sMovie = $card['movie'];
                  $sUrl = 'movie.php?id=' . (int) $sMovie['id'];
                  $sHasPoster = is_string($sMovie['poster']) && $sMovie['poster'] !== '';
                  ?>
                  <a
                    href="<?= e($sUrl) ?>"
                    class="card-surface flex items-center gap-3 rounded-xl p-2.5 transition hover:border-accent/60 hover:bg-raised"
                  >
                    <?php if ($sHasPoster): ?>
                      <img
                        src="<?= e((string) $sMovie['poster']) ?>"
                        alt=""
                        width="48"
                        height="72"
                        loading="lazy"
                        decoding="async"
                        class="aspect-[2/3] w-12 shrink-0 rounded-lg border border-line/70 object-cover object-center"
                      >
                    <?php else: ?>
                      <div class="grid aspect-[2/3] w-12 shrink-0 place-items-center rounded-lg border border-line/70 bg-page text-muted">
                        <svg class="icon size-5 text-accent" aria-hidden="true"><use href="#icon-film"/></svg>
                      </div>
                    <?php endif; ?>
                    <div class="min-w-0 flex-1">
                      <span class="block text-[11px] font-semibold tracking-wide text-accent uppercase"><?= e($card['label']) ?></span>
                      <span class="mt-0.5 block truncate text-sm font-bold text-ink"><?= e((string) $sMovie['title']) ?></span>
                      <?php if ($sMovie['release_year'] !== null): ?>
                        <span class="mt-0.5 block text-xs text-muted"><?= e((string) $sMovie['release_year']) ?></span>
                      <?php endif; ?>
                    </div>
                    <svg class="icon size-4 shrink-0 text-muted" aria-hidden="true"><use href="#icon-chevron"/></svg>
                  </a>
                <?php endforeach; ?>
              </div>

              <?php
              $otherParts = array_merge($seriesRelations['earlier_parts'], $seriesRelations['later_parts']);
              if ($otherParts !== []):
              ?>
                <div class="mt-3">
                  <p class="text-xs text-muted"><?= e(tr('Pozostałe części serii:', 'Other parts in the series:')) ?></p>
                  <div class="mt-1.5 flex flex-wrap gap-1.5">
                    <?php foreach ($otherParts as $part): ?>
                      <a
                        href="<?= e('movie.php?id=' . (int) $part['id']) ?>"
                        class="inline-flex items-center gap-1.5 rounded-lg border border-line bg-raised/70 px-2.5 py-1 text-xs font-medium text-ink transition hover:border-accent/60 hover:text-accent"
                      >
                        <span><?= e((string) $part['title']) ?></span>
                        <?php if ($part['release_year'] !== null): ?>
                          <span class="text-muted">(<?= e((string) $part['release_year']) ?>)</span>
                        <?php endif; ?>
                      </a>
                    <?php endforeach; ?>
                  </div>
                </div>
              <?php endif; ?>
            <?php else: ?>
              <p class="mt-2.5 text-sm text-muted">
                <?= e(tr('Ten film jest samodzielną produkcją — brak powiązanego prequela i sequela w katalogu.', 'This is a standalone movie — no linked prequel or sequel in the catalog.')) ?>
              </p>
            <?php endif; ?>
          </section>

        </div>
      </article>

      <!-- Podobne filmy -->
      <?php if ($similarMovies['items'] !== []): ?>
        <section id="movie-similar" aria-labelledby="movie-similar-title" class="mt-8 border-t border-line/70 pt-6 lg:mt-10 lg:pt-8">
          <div class="flex flex-wrap items-baseline justify-between gap-2">
            <h2 id="movie-similar-title" class="text-xl font-bold tracking-tight text-ink lg:text-2xl">
              <?= e(tr('Podobne filmy', 'Similar movies')) ?>
            </h2>
            <p class="text-xs text-muted sm:text-sm">
              <?= e($similarMovies['source'] === 'ml'
                  ? tr('Dobrane na podstawie klimatu, fabuły i gatunku', 'Matched by mood, plot, and genre')
                  : tr('Dobrane na podstawie gatunków, reżysera i obsady', 'Matched by genres, director, and cast')) ?>
            </p>
          </div>

          <ul class="mt-4 grid grid-cols-2 gap-3 sm:grid-cols-3 sm:gap-3.5 lg:grid-cols-6 lg:gap-4">
            <?php foreach ($similarMovies['items'] as $sim): ?>
              <?php
              $simUrl = 'movie.php?id=' . (int) $sim['id'];
              $simHasPoster = is_string($sim['poster']) && $sim['poster'] !== '';
              ?>
              <li class="card-surface flex min-w-0 flex-col overflow-hidden rounded-xl transition hover:border-accent/60">
                <a href="<?= e($simUrl) ?>" class="flex flex-1 flex-col">
                  <div class="relative grid aspect-[2/3] w-full shrink-0 place-items-center overflow-hidden bg-linear-to-br from-raised to-page">
                    <div class="grid justify-items-center gap-1.5 text-xs text-muted" data-poster-fallback<?= $simHasPoster ? ' hidden' : '' ?>>
                      <svg class="icon size-7 text-accent" aria-hidden="true"><use href="#icon-film"/></svg>
                      <?= e(tr('Brak plakatu', 'No poster')) ?>
                    </div>
                    <?php if ($simHasPoster): ?>
                      <img
                        src="<?= e((string) $sim['poster']) ?>"
                        alt="<?= e(tr('Plakat filmu :title', 'Poster for :title', ['title' => (string) $sim['title']])) ?>"
                        width="240"
                        height="360"
                        loading="lazy"
                        decoding="async"
                        class="movie-poster"
                        data-poster
                      >
                    <?php endif; ?>
                  </div>
                  <div class="flex flex-1 flex-col p-2.5">
                    <?php if ($sim['match_percent'] !== null && $sim['match_percent'] > 0): ?>
                      <p class="text-[11px] font-semibold text-match"><?= e(tr(':pct% podobieństwa', ':pct% match', ['pct' => (string) $sim['match_percent']])) ?></p>
                    <?php endif; ?>
                    <h3 class="mt-0.5 line-clamp-2 text-sm leading-snug font-bold text-ink wrap-anywhere">
                      <?= e((string) $sim['title']) ?>
                    </h3>
                    <?php if ($sim['release_year'] !== null || $sim['vote_average_formatted'] !== null): ?>
                      <p class="mt-auto pt-1.5 text-xs text-muted">
                        <?= $sim['release_year'] !== null ? e((string) $sim['release_year']) : '' ?>
                        <?= ($sim['release_year'] !== null && $sim['vote_average_formatted'] !== null) ? ' · ' : '' ?>
                        <?php if ($sim['vote_average_formatted'] !== null): ?>
                          <span class="font-semibold text-ink">★ <?= e((string) $sim['vote_average_formatted']) ?></span>
                        <?php endif; ?>
                      </p>
                    <?php endif; ?>
                  </div>
                </a>
              </li>
            <?php endforeach; ?>
          </ul>
        </section>
      <?php endif; ?>
    <?php endif; ?>
<?php
require __DIR__ . '/templates/footer.php';
