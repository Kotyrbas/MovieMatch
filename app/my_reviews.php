<?php
declare(strict_types=1);

require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/config/auth.php';
require_once __DIR__ . '/config/movies_repository.php';

start_session();
$allowedSorts = ['date_desc', 'date_asc', 'rating_desc', 'rating_asc'];
$rawSort = isset($_GET['sort']) && is_string($_GET['sort']) ? trim($_GET['sort']) : 'date_desc';
$sort = in_array($rawSort, $allowedSorts, true) ? $rawSort : 'date_desc';
$onlyWithText = isset($_GET['with_text']) && $_GET['with_text'] === '1';
$nextUrl = 'my_reviews.php?sort=' . $sort . ($onlyWithText ? '&with_text=1' : '');
$user = require_login($nextUrl, false, tr('Zaloguj się, aby zobaczyć i edytować swoje recenzje.', 'Log in to view and edit your reviews.'));

$reviews = [];
$loadError = null;

try {
    $pdo = get_db();
    $reviews = fetch_user_ratings($pdo, $user['id'], $sort);
} catch (PDOException $exception) {
    error_log('MovieMatch my_reviews.php DB error: ' . $exception->getMessage());
    $loadError = tr('Nie udało się wczytać Twoich recenzji. Spróbuj ponownie za chwilę.', 'Failed to load your reviews. Please try again in a moment.');
}

$totalCount = count($reviews);
$withTextCount = 0;
$ratingSum = 0.0;
foreach ($reviews as $item) {
    $ratingSum += (float) $item['rating'];
    if (!empty($item['review_text'])) {
        $withTextCount++;
    }
}
$avgRating = $totalCount > 0 ? round($ratingSum / $totalCount, 1) : null;

$visibleReviews = $onlyWithText
    ? array_values(array_filter($reviews, static fn(array $r): bool => !empty($r['review_text'])))
    : $reviews;

$flashNotice = get_flash('rating_success');
$flashError = get_flash('rating_error');

$reviewsConfigJson = json_encode(
    [
        'csrfToken' => csrf_token(),
        'initialSort' => $sort,
        'onlyWithText' => $onlyWithText,
        'loadError' => $loadError,
        'reviews' => $reviews,
    ],
    JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP
);

$pageTitle = tr('Moje recenzje — MovieMatch', 'My reviews — MovieMatch');
$activeNav = 'reviews';
$searchQuery = '';
$catalogHref = 'movies.php';
$mainId = 'my-reviews-content';
$extraScripts = ['js/my-reviews.js'];

require __DIR__ . '/templates/header.php';
?>
    <section id="my-reviews-root" aria-labelledby="my-reviews-title">
      <div class="grid min-w-0 items-start gap-4 lg:grid-cols-[minmax(0,1fr)_auto]">
        <div>
          <h1 id="my-reviews-title" tabindex="-1" class="app-title"><?= e(tr('Moje recenzje', 'My reviews')) ?></h1>
          <p class="mt-1.5 text-sm leading-5 text-muted lg:text-base">
            <?= e(tr('Lista wszystkich Twoich ocen i recenzji filmów. Każdą pozycję możesz w dowolnym momencie edytować lub usunąć.', 'A list of all your movie ratings and reviews. You can edit or delete any entry at any time.')) ?>
          </p>
        </div>
        <a href="movies.php" class="action action-primary min-h-11 justify-self-start px-4 text-sm lg:min-h-12 lg:justify-self-end">
          <svg class="icon size-5" aria-hidden="true"><use href="#icon-film"/></svg>
          <?= e(tr('Oceń kolejny film', 'Rate another movie')) ?>
        </a>
      </div>

      <!-- Podsumowanie -->
      <div id="reviews-stats" class="mt-4 grid grid-cols-3 gap-2.5 sm:gap-3.5 lg:mt-6">
        <div class="card-surface rounded-2xl p-3.5 sm:p-4">
          <p class="text-xs text-muted"><?= e(tr('Wszystkie recenzje', 'All reviews')) ?></p>
          <p id="stat-total-reviews" class="mt-1 text-2xl font-bold tabular-nums lg:text-3xl"><?= e((string) $totalCount) ?></p>
        </div>
        <div class="card-surface rounded-2xl p-3.5 sm:p-4">
          <p class="text-xs text-muted"><?= e(tr('Z opisem', 'With text')) ?></p>
          <p id="stat-text-reviews" class="mt-1 text-2xl font-bold tabular-nums text-focus lg:text-3xl"><?= e((string) $withTextCount) ?></p>
        </div>
        <div class="card-surface rounded-2xl p-3.5 sm:p-4">
          <p class="text-xs text-muted"><?= e(tr('Średnia ocena', 'Average rating')) ?></p>
          <p id="stat-avg-rating" class="mt-1 text-2xl font-bold tabular-nums text-match lg:text-3xl">
            <?= $avgRating !== null ? e(format_rating_pl($avgRating)) : '—' ?>
          </p>
        </div>
      </div>

      <!-- Sortowanie i filtr -->
      <div class="mt-4 flex flex-wrap items-center justify-between gap-3 lg:mt-5">
        <div class="flex flex-wrap items-center gap-2" role="group" aria-label="<?= e(tr('Filtr recenzji', 'Reviews filter')) ?>">
          <a
            href="<?= e('my_reviews.php?sort=' . rawurlencode($sort)) ?>"
            id="filter-all-reviews"
            data-review-filter="all"
            class="action min-h-10 px-3.5 text-sm <?= !$onlyWithText ? 'action-primary' : 'action-outline' ?>"
          ><?= e(tr('Wszystkie', 'All')) ?></a>
          <a
            href="<?= e('my_reviews.php?sort=' . rawurlencode($sort) . '&with_text=1') ?>"
            id="filter-text-reviews"
            data-review-filter="with_text"
            class="action min-h-10 px-3.5 text-sm <?= $onlyWithText ? 'action-primary' : 'action-outline' ?>"
          ><?= e(tr('Tylko z opisem', 'With text only')) ?></a>
        </div>

        <label class="flex min-h-11 min-w-0 items-center gap-2 rounded-xl border border-control bg-surface px-3 text-sm font-semibold sm:min-w-60">
          <span><?= e(tr('Sortuj', 'Sort')) ?></span>
          <select id="my-reviews-sort" name="sort" class="min-h-10 min-w-0 flex-1 rounded-lg bg-surface pr-1 text-ink">
            <option value="date_desc"<?= $sort === 'date_desc' ? ' selected' : '' ?>><?= e(tr('Najnowsze', 'Newest')) ?></option>
            <option value="date_asc"<?= $sort === 'date_asc' ? ' selected' : '' ?>><?= e(tr('Najstarsze', 'Oldest')) ?></option>
            <option value="rating_desc"<?= $sort === 'rating_desc' ? ' selected' : '' ?>><?= e(tr('Najwyższa ocena', 'Highest rating')) ?></option>
            <option value="rating_asc"<?= $sort === 'rating_asc' ? ' selected' : '' ?>><?= e(tr('Najniższa ocena', 'Lowest rating')) ?></option>
          </select>
        </label>
      </div>

      <p id="my-reviews-notice" role="status" class="mt-4 text-sm text-match empty:sr-only"><?= e($flashNotice ?? '') ?></p>
      <p id="my-reviews-error" role="alert" class="mt-2 text-sm text-error empty:sr-only"><?= e($flashError ?? $loadError ?? '') ?></p>

      <!-- Lista recenzji -->
      <ul id="my-reviews-list" aria-label="<?= e(tr('Lista Twoich recenzji', 'List of your reviews')) ?>" class="mt-4 grid gap-3.5 lg:mt-5"<?= $visibleReviews === [] ? ' hidden' : '' ?>>
        <?php foreach ($visibleReviews as $review): ?>
          <?php $hasPoster = is_string($review['poster']) && $review['poster'] !== ''; ?>
          <li class="card-surface grid gap-3.5 rounded-2xl p-4 sm:grid-cols-[5.5rem_minmax(0,1fr)] sm:p-5" data-review-movie-id="<?= e((string) $review['id']) ?>">
            <div class="relative grid h-32 w-full place-items-center overflow-hidden rounded-xl bg-raised sm:h-32 sm:w-[5.5rem]">
              <span class="grid justify-items-center text-center text-xs text-muted" data-poster-fallback<?= $hasPoster ? ' hidden' : '' ?>>
                <svg class="icon mb-0.5 size-6 text-accent" aria-hidden="true"><use href="#icon-film"/></svg>
                <?= e(tr('Brak plakatu', 'No poster')) ?>
              </span>
              <?php if ($hasPoster): ?>
                <img
                  src="<?= e($review['poster']) ?>"
                  alt=""
                  width="120"
                  height="160"
                  loading="lazy"
                  decoding="async"
                  class="movie-poster"
                  data-poster
                >
              <?php endif; ?>
            </div>

            <div class="flex min-w-0 flex-col">
              <div class="flex flex-wrap items-start justify-between gap-2">
                <div class="min-w-0">
                  <h2 class="text-lg font-bold leading-snug wrap-anywhere lg:text-xl">
                    <a href="<?= e('movie.php?id=' . $review['id']) ?>" class="hover:underline"><?= e($review['title']) ?></a>
                  </h2>
                  <?php if ($review['meta'] !== ''): ?>
                    <p class="mt-0.5 text-xs text-muted lg:text-sm"><?= e($review['meta']) ?></p>
                  <?php endif; ?>
                </div>
                <strong class="rounded-xl bg-selected px-3 py-1.5 text-base font-bold whitespace-nowrap text-match tabular-nums lg:text-lg">
                  <?= e(format_rating_pl((float) $review['rating']) . ' / 10') ?>
                </strong>
              </div>

              <div class="mt-3 rounded-xl border border-line/70 bg-page/55 px-3.5 py-2.5 text-sm">
                <?php if (!empty($review['review_text'])): ?>
                  <p class="leading-relaxed text-ink whitespace-pre-line wrap-anywhere"><?= e((string) $review['review_text']) ?></p>
                <?php else: ?>
                  <p class="italic text-muted"><?= e(tr('Brak tekstu recenzji — kliknij „Edytuj recenzję”, aby dopisać swoją opinię.', 'No written review yet — click "Edit review" to add your thoughts.')) ?></p>
                <?php endif; ?>
              </div>

              <div class="mt-3 flex flex-wrap items-center justify-between gap-2.5">
                <?php if (!empty($review['createdAt'])): ?>
                  <time datetime="<?= e((string) $review['createdAt']) ?>" class="text-xs text-muted">
                    <?= e(substr((string) $review['createdAt'], 0, 10)) ?>
                  </time>
                <?php else: ?>
                  <span></span>
                <?php endif; ?>

                <div class="flex flex-wrap items-center gap-2">
                  <button
                    type="button"
                    data-edit-review="<?= e((string) $review['id']) ?>"
                    class="action action-primary min-h-10 px-3.5 text-sm"
                  >
                    <?= e(tr('Edytuj recenzję', 'Edit review')) ?>
                  </button>
                  <form action="delete_rating.php" method="post" data-delete-review-form="<?= e((string) $review['id']) ?>">
                    <?= csrf_field() ?>
                    <input type="hidden" name="movie_id" value="<?= e((string) $review['id']) ?>">
                    <input type="hidden" name="return_url" value="my_reviews.php">
                    <button type="submit" class="action action-outline min-h-10 px-3 text-sm text-error"><?= e(tr('Usuń', 'Delete')) ?></button>
                  </form>
                </div>
              </div>
            </div>
          </li>
        <?php endforeach; ?>
      </ul>

      <section id="my-reviews-empty" aria-labelledby="my-reviews-empty-title" class="card-surface mt-4 rounded-2xl p-6 text-center sm:p-8"<?= ($visibleReviews !== [] || $loadError !== null) ? ' hidden' : '' ?>>
        <svg class="icon mx-auto size-10 text-accent" aria-hidden="true"><use href="#icon-star"/></svg>
        <h2 id="my-reviews-empty-title" class="mt-3 text-xl font-bold">
          <?= e($onlyWithText && $totalCount > 0 ? tr('Brak recenzji z opisem', 'No reviews with text') : tr('Nie masz jeszcze żadnych recenzji', 'You have no reviews yet')) ?>
        </h2>
        <p id="my-reviews-empty-desc" class="mx-auto mt-1.5 max-w-md text-sm text-muted">
          <?= e($onlyWithText && $totalCount > 0
              ? tr('Przełącz na „Wszystkie” i kliknij „Edytuj recenzję”, aby dodać swoją opinię do ocenionych filmów.', 'Switch to "All" and click "Edit review" to add your thoughts to rated movies.')
              : tr('Wybierz film z katalogu, wystaw ocenę i napisz swoją pierwszą recenzję.', 'Pick a movie from the catalog, rate it, and write your first review.')) ?>
        </p>
        <a href="movies.php" class="action action-primary mt-5 min-h-11 px-5"><?= e(tr('Przejdź do katalogu', 'Go to catalog')) ?></a>
      </section>

      <script id="my-reviews-config" type="application/json"><?= $reviewsConfigJson !== false ? $reviewsConfigJson : '{}' ?></script>
    </section>

    <!-- Okno dialogowe edycji oceny i treści recenzji -->
    <dialog id="edit-review-dialog" class="rating-dialog card-surface" aria-labelledby="edit-review-dialog-title">
      <div class="flex items-start justify-between gap-3">
        <div class="min-w-0">
          <h2 id="edit-review-dialog-title" class="text-2xl font-bold tracking-tight"><?= e(tr('Edytuj recenzję', 'Edit review')) ?></h2>
          <p id="edit-review-movie-title" class="mt-1 text-sm text-muted wrap-anywhere"></p>
        </div>
        <button type="button" id="edit-review-close" aria-label="<?= e(tr('Zamknij', 'Close')) ?>" class="grid size-10 shrink-0 place-items-center rounded-xl border border-control/60 bg-raised hover:bg-ink/8">
          <svg class="icon size-5" aria-hidden="true"><use href="#icon-close"/></svg>
        </button>
      </div>

      <form id="edit-review-form" action="rate_movie.php" method="post" class="mt-4 grid gap-4">
        <?= csrf_field() ?>
        <input type="hidden" name="movie_id" id="edit-review-movie-id" value="">
        <input type="hidden" name="return_url" value="my_reviews.php">

        <div>
          <label for="edit-review-rating-number" class="block text-sm font-semibold"><?= e(tr('Twoja ocena (1,0–10,0)', 'Your rating (1.0–10.0)')) ?></label>
          <div class="mt-2 flex items-center gap-2.5">
            <input
              id="edit-review-rating-number"
              name="rating"
              type="text"
              inputmode="decimal"
              autocomplete="off"
              class="auth-input h-11 w-28 px-3 text-xl font-bold tabular-nums"
              required
            >
            <span class="text-muted">/ 10</span>
          </div>
          <label for="edit-review-rating-range" class="sr-only"><?= e(tr('Suwak oceny od 1,0 do 10,0', 'Rating slider from 1.0 to 10.0')) ?></label>
          <input
            id="edit-review-rating-range"
            type="range"
            min="1"
            max="10"
            step="0.1"
            value="7.0"
            class="rating-range mt-3 block h-10 w-full cursor-pointer rounded-lg"
          >
          <div class="mt-1 flex justify-between px-1 text-xs text-muted" aria-hidden="true"><span><?= e(tr('1,0', '1.0')) ?></span><span><?= e(tr('10,0', '10.0')) ?></span></div>
        </div>

        <div>
          <div class="mb-1.5 flex items-center justify-between gap-2">
            <label for="edit-review-textarea" class="text-sm font-semibold"><?= e(tr('Treść recenzji', 'Review text')) ?></label>
            <span id="edit-review-char-count" class="text-xs text-muted tabular-nums">0 / 2000</span>
          </div>
          <textarea
            id="edit-review-textarea"
            name="review_text"
            rows="5"
            maxlength="2000"
            placeholder="<?= e(tr('Podziel się wrażeniami z seansu...', 'Share your thoughts about the movie...')) ?>"
            class="block w-full rounded-xl border border-control bg-raised/80 px-3.5 py-2.5 text-sm leading-relaxed text-ink placeholder:text-muted/80"
          ></textarea>
        </div>

        <p id="edit-review-error" role="alert" class="text-sm text-error empty:sr-only"></p>

        <div class="grid grid-cols-2 gap-2.5">
          <button type="button" id="edit-review-cancel" class="action action-outline min-h-12"><?= e(tr('Anuluj', 'Cancel')) ?></button>
          <button type="submit" id="edit-review-save" class="action action-primary min-h-12"><?= e(tr('Zapisz zmiany', 'Save changes')) ?></button>
        </div>
      </form>
    </dialog>

    <!-- Okno dialogowe potwierdzenia usunięcia recenzji -->
    <dialog id="delete-review-dialog" class="rating-dialog card-surface" aria-labelledby="delete-review-title">
      <h2 id="delete-review-title" class="text-2xl font-bold tracking-tight"><?= e(tr('Usunąć recenzję?', 'Delete review?')) ?></h2>
      <p id="delete-review-movie-title" class="mt-1.5 font-semibold wrap-anywhere"></p>
      <p class="mt-1.5 text-sm text-muted"><?= e(tr('Ocena wraz z treścią recenzji zostanie trwale usunięta.', 'Your rating and written review will be permanently deleted.')) ?></p>
      <p id="delete-review-error" role="alert" class="mt-2 text-sm text-error empty:sr-only"></p>
      <form id="delete-review-confirm-form" class="mt-5 grid grid-cols-2 gap-2.5">
        <button type="button" id="delete-review-cancel" class="action action-outline min-h-12" autofocus><?= e(tr('Anuluj', 'Cancel')) ?></button>
        <button type="submit" id="delete-review-confirm" class="action min-h-12 border border-error bg-error text-page hover:bg-error/90"><?= e(tr('Usuń recenzję', 'Delete review')) ?></button>
      </form>
    </dialog>
<?php
require __DIR__ . '/templates/footer.php';
