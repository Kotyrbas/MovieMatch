<?php
declare(strict_types=1);

require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/config/auth.php';
require_once __DIR__ . '/config/movies_repository.php';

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
$stateMessage = null;
$httpStatus = 200;
$canRetry = false;

if ($rawId === null || (is_string($rawId) && trim($rawId) === '')) {
    $stateMessage = 'Brakuje identyfikatora filmu. Wybierz film z katalogu.';
    $httpStatus = 400;
} elseif (!is_string($rawId) || !ctype_digit($rawId) || (int) $rawId <= 0) {
    $stateMessage = 'Nieprawidłowy identyfikator filmu.';
    $httpStatus = 400;
} else {
    $movieId = (int) $rawId;
    try {
        $pdo = get_db();
        $movie = fetch_movie_details($pdo, $movieId, $user !== null ? $user['id'] : null);
        if ($movie === null) {
            $stateMessage = 'Nie znaleziono filmu.';
            $httpStatus = 404;
        }
    } catch (PDOException $exception) {
        error_log('MovieMatch movie.php DB error: ' . $exception->getMessage());
        $stateMessage = 'Nie udało się wczytać szczegółów filmu.';
        $httpStatus = 500;
        $canRetry = true;
    }
}

$watchProviders = null;
if ($movie !== null) {
    try {
        $watchProviders = fetch_watch_providers(get_db(), $movie['id']);
    } catch (PDOException $exception) {
        error_log('MovieMatch movie.php watch_providers error: ' . $exception->getMessage());
    }
}

$isJsonRequest = wants_json() || (isset($_GET['format']) && $_GET['format'] === 'json');
if ($isJsonRequest) {
    if ($movie === null) {
        json_response(['ok' => false, 'error' => $stateMessage ?? 'Nie znaleziono filmu.'], $httpStatus);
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

$currentMovieParts = $movie !== null ? array_merge(['id=' . rawurlencode((string) $movie['id'])], $returnParts) : [];
$currentMovieUrl = $movie !== null
    ? 'movie.php?' . implode('&', $currentMovieParts)
    : $catalogReturnUrl;

$ratingFlashSuccess = get_flash('rating_success');
$ratingFlashError = get_flash('rating_error');

$pageTitle = $movie !== null ? $movie['title'] . ' — MovieMatch' : 'Szczegóły filmu — MovieMatch';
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
          <?= $movie['user_rating'] !== null ? 'Edytuj ocenę' : 'Oceń film' ?>
        </h2>
        <p id="rating-movie-title" class="mt-1.5 text-sm text-muted wrap-anywhere lg:text-[0.9375rem]">
          <?= e($movie['title']) ?>
        </p>
      </div>
      <button id="rating-close" type="button" aria-label="Zamknij" class="grid size-11 shrink-0 place-items-center rounded-xl border border-control/60 bg-raised hover:bg-ink/8">
        <svg class="icon size-[1.4375rem]" aria-hidden="true"><use href="#icon-close"/></svg>
      </button>
    </header>

    <form id="rating-form" action="rate_movie.php" method="post" class="mt-5 lg:mt-[1.375rem]">
      <?= csrf_field() ?>
      <input type="hidden" name="movie_id" value="<?= e((string) $movie['id']) ?>">
      <input type="hidden" name="return_url" value="<?= e($currentMovieUrl) ?>">

      <label for="rating-number" class="block font-semibold">Twoja ocena</label>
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

      <label for="rating-range" class="sr-only">Ustaw ocenę od 1,0 do 10,0</label>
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
      <div class="mt-1.5 flex justify-between px-2 text-sm text-muted" aria-hidden="true"><span>1,0</span><span>10,0</span></div>

      <div class="mt-4">
        <label for="rating-review-text" class="mb-1.5 block text-sm font-semibold">Twoja recenzja <span class="font-normal text-muted">(opcjonalnie)</span></label>
        <textarea
          id="rating-review-text"
          name="review_text"
          rows="3"
          maxlength="2000"
          placeholder="Napisz kilka zdań o tym filmie..."
          class="block w-full rounded-xl border border-control bg-raised/80 px-3.5 py-2.5 text-sm text-ink placeholder:text-muted/80"
        ><?= e((string) ($movie['user_review'] ?? '')) ?></textarea>
      </div>

      <p id="rating-error" role="status" class="mt-3 text-sm leading-5 text-error empty:sr-only"></p>
      <p id="rating-status" role="status" class="mt-3 text-sm leading-5 text-muted empty:sr-only"></p>

      <div class="mt-5 grid grid-cols-[1fr_1.3fr] gap-2.5 lg:mt-6 lg:gap-3">
        <button id="rating-cancel" type="button" class="action action-outline min-h-12 px-2">Anuluj</button>
        <button id="rating-save" type="submit" class="action action-primary min-h-12 px-2 transition-none disabled:bg-[#3f3857] disabled:bg-none disabled:text-focus">Zapisz ocenę</button>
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
      Wróć do katalogu
    </a>

    <?php if ($movie === null): ?>
      <section id="movie-state" aria-labelledby="movie-state-title" class="mt-4 lg:mt-5">
        <h1 id="movie-state-title" tabindex="-1" class="app-title">Szczegóły filmu</h1>
        <p id="movie-status" role="status" class="mt-2 text-muted"><?= e($stateMessage ?? 'Nie znaleziono filmu.') ?></p>
        <?php if ($canRetry): ?>
          <a href="<?= e($currentMovieUrl) ?>" class="action action-outline mt-4">Spróbuj ponownie</a>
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
            Brak plakatu
          </div>
          <?php if ($hasPoster): ?>
            <img
              id="movie-poster"
              src="<?= e($movie['poster']) ?>"
              alt="<?= e('Plakat filmu ' . $movie['title']) ?>"
              width="320"
              height="480"
              class="movie-poster"
              data-poster
            >
          <?php endif; ?>
        </div>

        <div class="min-w-0">
          <h1 id="movie-title" tabindex="-1" class="app-title"><?= e($movie['title']) ?></h1>

          <?php if ($movie['meta'] !== ''): ?>
            <p id="movie-meta" class="mt-1.5 text-[0.9375rem] leading-6 text-muted lg:mt-3 lg:text-lg">
              <?= e($movie['meta']) ?>
            </p>
          <?php endif; ?>

          <?php if ($movie['vote_average'] !== null && $movie['vote_count'] > 0): ?>
            <p class="mt-1.5 text-sm text-muted">
              Średnia TMDB: <strong class="font-semibold text-ink"><?= e(format_rating_pl((float) $movie['vote_average'])) ?> / 10</strong>
              (<?= e(number_format((int) $movie['vote_count'], 0, ',', ' ')) ?> głosów)
            </p>
          <?php endif; ?>

          <p id="movie-overview" class="mt-3.5 max-w-[36em] text-[0.9375rem] leading-relaxed lg:mt-5 lg:text-[1.0625rem]<?= $movie['overview'] === '' ? ' text-muted' : '' ?>">
            <?= e($movie['overview'] !== '' ? $movie['overview'] : 'Opis niedostępny.') ?>
          </p>

          <?php if ($movie['director'] !== ''): ?>
            <p class="mt-3 text-sm text-muted">
              Reżyseria: <span class="text-ink"><?= e($movie['director']) ?></span>
            </p>
          <?php endif; ?>

          <?php if ($movie['cast'] !== []): ?>
            <p class="mt-1.5 text-sm text-muted">
              Obsada: <span class="text-ink"><?= e(implode(', ', $movie['cast'])) ?></span>
            </p>
          <?php endif; ?>

          <?php if ($user !== null): ?>
            <p
              id="movie-rating"
              class="card-surface mt-4 flex min-h-12 items-center gap-3 rounded-xl px-4 py-2 text-[0.9375rem] lg:mt-6 lg:min-h-[3.3125rem] lg:text-base"
              <?= $userRating === null ? 'hidden' : '' ?>
            >
              Twoja ocena
              <strong id="movie-rating-value" class="text-lg font-bold text-match lg:text-xl">
                <?= $userRating !== null ? e(format_rating_pl((float) $userRating) . ' / 10') : '' ?>
              </strong>
            </p>

            <div
              id="movie-review-box"
              class="card-surface mt-2.5 rounded-xl px-4 py-3 text-sm"
              <?= empty($movie['user_review']) ? 'hidden' : '' ?>
            >
              <p class="text-xs font-semibold text-muted">Twoja recenzja</p>
              <p id="movie-review-value" class="mt-1 leading-relaxed text-ink whitespace-pre-line wrap-anywhere"><?= e((string) ($movie['user_review'] ?? '')) ?></p>
            </div>

            <button
              id="movie-rating-action"
              type="button"
              aria-describedby="movie-rating-hint"
              aria-haspopup="dialog"
              data-movie-id="<?= e((string) $movie['id']) ?>"
              data-movie-title="<?= e($movie['title']) ?>"
              data-user-rating="<?= $userRating !== null ? e(number_format((float) $userRating, 1, '.', '')) : '' ?>"
              class="action action-primary mt-2.5 min-h-12 w-full lg:mt-3 lg:min-h-[3.25rem]"
            ><?= $userRating !== null ? 'Edytuj ocenę' : 'Oceń film' ?></button>

            <p id="movie-rating-hint" role="status" class="mt-2 text-sm <?= $ratingFlashError !== null ? 'text-error' : ($ratingFlashSuccess !== null ? 'text-match' : 'text-muted') ?>">
              <?= e($ratingFlashError ?? $ratingFlashSuccess ?? '') ?>
            </p>

            <noscript>
              <form action="rate_movie.php" method="post" class="card-surface mt-4 grid gap-3 rounded-xl px-4 py-3">
                <?= csrf_field() ?>
                <input type="hidden" name="movie_id" value="<?= e((string) $movie['id']) ?>">
                <input type="hidden" name="return_url" value="<?= e($currentMovieUrl) ?>">
                <label for="noscript-rating" class="font-semibold">Wystaw ocenę (1,0–10,0, krok 0,1)</label>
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
                <button type="submit" class="action action-primary min-h-12 w-full">Zapisz ocenę</button>
              </form>
            </noscript>
          <?php else: ?>
            <a
              id="movie-rating-action"
              href="<?= e('login.php?next=' . rawurlencode($currentMovieUrl)) ?>"
              aria-describedby="movie-rating-hint"
              class="action action-primary mt-4 min-h-12 w-full lg:mt-6 lg:min-h-[3.25rem]"
            >Oceń film</a>
            <p id="movie-rating-hint" role="status" class="mt-2 text-sm text-muted">
              Zaloguj się, aby wystawić lub zmienić ocenę tego filmu.
            </p>
          <?php endif; ?>

          <?php if ($watchProviders !== null): ?>
            <?php
            $wpTypeLabels = [
                'flatrate' => 'Streaming',
                'rent'     => 'Wypożyczenie',
                'buy'      => 'Zakup',
            ];
            ?>
            <section id="movie-watch-providers" aria-labelledby="watch-providers-title" class="mt-4 lg:mt-6">
              <h2 id="watch-providers-title" class="text-xs font-semibold tracking-tight text-muted">Gdzie obejrzeć</h2>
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

        </div>
      </article>
    <?php endif; ?>
<?php
require __DIR__ . '/templates/footer.php';
