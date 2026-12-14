<?php
declare(strict_types=1);

require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/config/auth.php';
require_once __DIR__ . '/config/movies_repository.php';
require_once __DIR__ . '/config/watchlist_repository.php';
require_once __DIR__ . '/templates/quick_rating_dialog.php';
require_once __DIR__ . '/config/groups_repository.php';

start_session();
$user = current_user();
$isGuest = $user === null;
$onlyUnrated = !$isGuest && isset($_GET['unrated']) && $_GET['unrated'] === '1';
$surveySuccessFlash = get_flash('survey_success');

$featuredMovie = null;
$popularMovies = [];
$watchlistMap = [];
$userGroups = [];
$incomingGroupInvites = [];
$dbError = false;

try {
    $pdo = get_db();
    $pageData = fetch_catalog_page(
        $pdo,
        '',
        1,
        $user !== null ? $user['id'] : null,
        8,
        [],
        $onlyUnrated
    );
    $popularMovies = $pageData['movies'];
    $featuredMovie = $popularMovies[0] ?? null;
    if ($user !== null) {
        if ($popularMovies !== []) {
            $popIds = array_map(static fn(array $m): int => (int) $m['id'], $popularMovies);
            $watchlistMap = fetch_user_watchlist_movie_ids($pdo, $user['id'], $popIds);
        }
        try {
            $userGroups = array_slice(fetch_user_groups($pdo, $user['id']), 0, 4);
            $incomingGroupInvites = fetch_incoming_group_invitations($pdo, $user['id']);
        } catch (PDOException $groupsException) {
            error_log('MovieMatch index.php groups fetch error: ' . $groupsException->getMessage());
        }
    }
} catch (PDOException $exception) {
    error_log('MovieMatch index.php DB error: ' . $exception->getMessage());
    $dbError = true;
}

$homeConfigJson = json_encode(
    [
        'guest' => $isGuest,
        'mode' => 'preview',
        'persistVisible' => false,
        'userId' => $user !== null ? (int) $user['id'] : null,
        'csrfToken' => csrf_token(),
        'pageSize' => 4,
        'fetchLimit' => 12,
    ],
    JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP
);

$popularGridMovies = $isGuest
    ? array_slice($popularMovies, 1, 4)
    : array_slice($popularMovies, 0, 4);

$pageTitle = tr('MovieMatch — Co dziś oglądamy?', 'MovieMatch — What are we watching tonight?');
$activeNav = 'home';
$searchQuery = '';
$catalogHref = 'movies.php';
$mainId = 'main-content';
$extraScripts = $isGuest ? [] : ['js/home-php.js', 'js/quick-rating.js'];
if (!$isGuest) {
    $afterFooterHtml = render_quick_rating_dialog($onlyUnrated ? 'index.php?unrated=1' : 'index.php');
}

require __DIR__ . '/templates/header.php';
?>
    <section id="home-recommendations" aria-labelledby="home-title" class="scroll-mt-4">
      <div class="flex flex-wrap items-end justify-between gap-3 px-1 lg:px-2">
        <div class="min-w-0">
          <h1 id="home-title" class="app-title"><?= e(tr('Co dziś oglądamy?', 'What are we watching tonight?')) ?></h1>
          <p id="recommendation-intro" class="mt-1.5 text-[clamp(0.9375rem,4.45vw,1.125rem)] leading-6 text-muted lg:mt-2 lg:text-[1.375rem] lg:leading-7">
            <?php if ($user !== null): ?>
              <?= e(tr('Cześć, :username! Oto najlepsze dopasowania dla Ciebie.', 'Hi, :username! Here are the best matches for you.', ['username' => $user['username']])) ?>
            <?php else: ?>
              <?= e(tr('Załóż konto, aby otrzymywać dopasowane propozycje.', 'Create an account to get personalized recommendations.')) ?>
            <?php endif; ?>
          </p>
          <?php if ($surveySuccessFlash !== null): ?>
            <p role="status" class="mt-2 text-sm text-match"><?= e($surveySuccessFlash) ?></p>
          <?php endif; ?>
        </div>

        <?php if (!$isGuest): ?>
          <div class="flex flex-wrap items-center gap-2">
            <button
              id="recommendations-reset-header"
              type="button"
              class="action action-outline min-h-11 rounded-full px-3.5 text-sm"
              hidden
            ><?= e(tr('Przywróć odrzucone', 'Restore dismissed')) ?></button>
            <a href="recommendations.php" class="action action-outline min-h-11 px-4 text-sm lg:px-5 lg:text-base">
              <?= e(tr('Wszystkie polecane', 'All recommendations')) ?>
            </a>
          </div>
        <?php endif; ?>
      </div>

      <?php if ($isGuest): ?>
        <?php if ($featuredMovie !== null): ?>
          <?php $featuredHasPoster = is_string($featuredMovie['poster']) && $featuredMovie['poster'] !== ''; ?>
          <article aria-labelledby="guest-film-title" class="card-surface mt-[1.125rem] grid items-center gap-4 overflow-hidden rounded-[1.125rem] p-4 md:grid-cols-[minmax(0,1fr)_minmax(11rem,14.5rem)] md:gap-6 md:p-6 lg:mt-8 lg:rounded-[1.25rem]">
            <div class="relative mx-auto grid aspect-[2/3] w-full max-w-[13rem] place-items-center overflow-hidden rounded-xl bg-linear-to-br from-raised to-page md:col-start-2 md:row-start-1 md:max-w-none">
              <div class="grid justify-items-center gap-2 text-sm text-muted" data-poster-fallback<?= $featuredHasPoster ? ' hidden' : '' ?>>
                <svg class="icon size-9 text-accent" aria-hidden="true"><use href="#icon-film"/></svg>
                <?= e(tr('Brak plakatu', 'No poster')) ?>
              </div>
              <?php if ($featuredHasPoster): ?>
                <img
                  src="<?= e($featuredMovie['poster']) ?>"
                  alt="<?= e(tr('Plakat filmu :title', 'Poster for :title', ['title' => $featuredMovie['title']])) ?>"
                  width="300"
                  height="450"
                  fetchpriority="high"
                  class="movie-poster"
                  data-poster
                >
              <?php endif; ?>
            </div>
            <div class="min-w-0 md:col-start-1 md:row-start-1">
              <p class="text-sm font-semibold text-muted lg:text-base"><?= e(tr('Popularny w katalogu', 'Popular in the catalog')) ?></p>
              <h2 id="guest-film-title" class="mt-1 text-[clamp(1.5rem,7vw,1.9375rem)] leading-tight font-bold tracking-[-0.012em] lg:mt-2 lg:text-[clamp(2rem,3.6vw,2.5rem)]">
                <?= e($featuredMovie['title']) ?>
              </h2>
              <?php if ($featuredMovie['meta'] !== ''): ?>
                <p class="mt-1.5 text-base leading-6 text-muted lg:mt-2 lg:text-lg"><?= e($featuredMovie['meta']) ?></p>
              <?php endif; ?>
              <div class="mt-4 flex flex-wrap gap-2.5 lg:mt-6 lg:gap-3">
                <a href="<?= e('movie.php?id=' . $featuredMovie['id']) ?>" class="action action-primary min-h-12 flex-1 sm:flex-none sm:px-6"><?= e(tr('Pokaż film', 'View movie')) ?></a>
                <a href="register.php" class="action action-outline min-h-12 flex-1 sm:flex-none sm:px-6"><?= e(tr('Załóż konto', 'Sign up')) ?></a>
              </div>
            </div>
          </article>
        <?php elseif ($dbError): ?>
          <div class="card-surface mt-5 rounded-2xl p-5">
            <p class="text-sm text-error"><?= e(tr('Nie udało się połączyć z bazą filmów. Sprawdź konfigurację pliku .env.', 'Could not connect to the movies database. Check your .env configuration.')) ?></p>
            <a href="movies.php" class="action action-outline mt-3"><?= e(tr('Przejdź do katalogu', 'Go to catalog')) ?></a>
          </div>
        <?php endif; ?>
      <?php else: ?>
        <div
          id="recommendation-undo"
          role="status"
          class="card-surface mt-4 flex flex-wrap items-center justify-between gap-3 rounded-xl px-4 py-2.5 text-sm"
          hidden
        >
          <span id="recommendation-undo-text" class="text-muted"></span>
          <button id="recommendation-undo-btn" type="button" class="action action-outline min-h-11 rounded-lg px-3.5 text-sm"><?= e(tr('Cofnij', 'Undo')) ?></button>
        </div>

        <p id="recommendation-action-error" class="mt-3 text-sm text-error empty:sr-only" role="alert"></p>

        <div id="recommendation-state" class="card-surface mt-4 grid min-h-[12rem] content-center justify-items-start gap-2.5 rounded-2xl p-5 lg:mt-6 lg:p-7" hidden>
          <h2 id="recommendation-state-title" tabindex="-1" class="text-xl leading-tight font-bold lg:text-2xl"></h2>
          <p id="recommendation-state-description" class="max-w-lg text-sm text-muted lg:text-base" hidden></p>
          <div class="mt-1 flex flex-wrap gap-2.5">
            <button id="recommendation-reset" type="button" class="action action-primary min-h-11" hidden><?= e(tr('Przywróć odrzucone', 'Restore dismissed')) ?></button>
            <button id="recommendation-retry" type="button" class="action action-outline min-h-11" hidden><?= e(tr('Spróbuj ponownie', 'Try again')) ?></button>
            <a id="recommendation-catalog-link" href="movies.php" class="action action-outline min-h-11" hidden><?= e(tr('Przeglądaj katalog', 'Browse catalog')) ?></a>
          </div>
        </div>

        <ul
          id="recommendations-grid"
          aria-label="<?= e(tr('Polecane filmy dla Ciebie', 'Recommended movies for you')) ?>"
          class="mt-4 grid grid-cols-2 gap-3 sm:gap-3.5 md:grid-cols-3 lg:mt-6 lg:gap-4 xl:grid-cols-4"
          hidden
        ></ul>

        <template id="recommendation-card-template">
          <li class="card-surface flex min-w-0 flex-col overflow-hidden rounded-[0.875rem] lg:rounded-2xl">
            <div class="relative aspect-[2/3] w-full shrink-0 overflow-hidden bg-linear-to-br from-raised to-page">
              <a tabindex="-1" aria-hidden="true" class="relative grid size-full place-items-center" data-rec-poster-link>
                <div class="grid justify-items-center gap-2 text-sm text-muted" data-poster-fallback>
                  <svg class="icon size-8 text-accent" aria-hidden="true"><use href="#icon-film"/></svg>
                  <?= e(tr('Brak plakatu', 'No poster')) ?>
                </div>
                <img alt="" width="300" height="450" loading="lazy" decoding="async" class="movie-poster" data-poster hidden>
              </a>
              <button type="button" class="watchlist-card-btn" data-watchlist-toggle data-in-watchlist="0" aria-pressed="false" title="<?= e(tr('Dodaj do listy do obejrzenia', 'Add to watchlist')) ?>">
                <svg class="icon size-4" aria-hidden="true"><use href="#icon-bookmark"/></svg>
              </button>
              <button type="button" class="rec-dismiss-btn" data-rec-dismiss title="<?= e(tr('Nie interesuje mnie', 'Not interested')) ?>">
                <svg class="icon size-4" aria-hidden="true"><use href="#icon-close"/></svg>
              </button>
            </div>

            <div class="flex flex-1 flex-col p-2.5 sm:p-3 lg:p-3.5">
              <p class="text-xs font-semibold tracking-[-0.01em] text-match sm:text-sm" data-rec-match hidden></p>
              <h2 class="mt-0.5 text-base leading-tight font-bold tracking-[-0.018em] wrap-anywhere sm:text-[1.125rem] lg:text-[1.1875rem]">
                <a class="hover:underline" data-rec-title></a>
              </h2>
              <p class="mt-1 text-xs leading-5 text-muted sm:text-sm" data-rec-meta hidden></p>
              <p class="mt-1 text-xs leading-4 text-muted/85" data-rec-reason hidden></p>
              <p class="mt-1.5 text-xs text-muted sm:text-sm lg:mt-2.5" data-card-rating-row hidden>
                <?= e(tr('Twoja ocena', 'Your rating')) ?> <strong class="ml-1 font-bold text-match" data-card-rating-value></strong>
              </p>
              <div class="mt-auto grid gap-2 pt-2.5 lg:pt-3.5">
                <a class="action action-primary w-full text-sm" data-rec-details><?= e(tr('Pokaż film', 'View movie')) ?></a>
                <button type="button" class="action action-outline w-full text-sm" data-quick-rate-btn>
                  <svg class="icon size-4 text-accent" aria-hidden="true"><use href="#icon-star"/></svg>
                  <span data-quick-rate-label><?= e(tr('Oceń film', 'Rate movie')) ?></span>
                </button>
              </div>
            </div>
          </li>
        </template>

        <p id="recommendation-status" class="sr-only" role="status"></p>

        <noscript>
          <div class="card-surface mt-4 rounded-2xl p-5">
            <p class="text-sm text-muted"><?= e(tr('Włącz JavaScript, aby wyświetlać spersonalizowane propozycje filmów.', 'Enable JavaScript to view personalized movie recommendations.')) ?></p>
            <a href="recommendations.php" class="action action-outline mt-3"><?= e(tr('Przejdź do polecanych', 'Go to recommendations')) ?></a>
          </div>
        </noscript>

        <script id="home-recommendation-config" type="application/json"><?= $homeConfigJson !== false ? $homeConfigJson : '{}' ?></script>
      <?php endif; ?>
    </section>

    <?php if ($popularGridMovies !== [] || ($onlyUnrated && !$dbError)): ?>
      <section id="popular-movies" aria-labelledby="popular-title" class="mt-8 scroll-mt-4 lg:mt-11">
        <div class="flex flex-wrap items-center justify-between gap-3 lg:px-1">
          <h2 id="popular-title" class="px-0.5 text-[1.625rem] leading-8 font-bold tracking-[-0.015em] lg:px-0 lg:text-[2.125rem] lg:leading-10">
            <?= e(tr('Najpopularniejsze filmy', 'Most popular movies')) ?>
          </h2>
          <div class="flex flex-wrap items-center gap-2">
            <?php if ($user !== null): ?>
              <a
                id="home-unrated-toggle"
                href="<?= $onlyUnrated ? 'index.php#popular-movies' : 'index.php?unrated=1#popular-movies' ?>"
                role="button"
                aria-pressed="<?= $onlyUnrated ? 'true' : 'false' ?>"
                class="action action-outline min-h-11 rounded-full px-3 text-sm aria-pressed:border-accent aria-pressed:bg-accent aria-pressed:text-on-accent"
              ><?= e(tr('Tylko nieocenione', 'Unrated only')) ?></a>
            <?php endif; ?>
            <a href="<?= $onlyUnrated ? 'movies.php?unrated=1' : 'movies.php' ?>" class="action action-outline hidden lg:inline-flex lg:px-5 lg:text-lg">
              <?= e(tr('Wszystkie filmy', 'All movies')) ?>
            </a>
          </div>
        </div>

        <?php if ($popularGridMovies === []): ?>
          <div class="card-surface mt-4 rounded-2xl p-4 lg:mt-5 lg:p-5">
            <p class="text-sm text-muted lg:text-base"><?= e(tr('Wszystkie filmy w katalogu zostały już przez Ciebie ocenione.', 'You have already rated all movies in the catalog.')) ?></p>
            <a href="index.php#popular-movies" class="action action-outline mt-3 min-h-11 text-sm"><?= e(tr('Pokaż wszystkie popularne', 'Show all popular')) ?></a>
          </div>
        <?php else: ?>
          <ul class="mt-4 grid grid-cols-2 gap-3 sm:gap-3.5 md:grid-cols-3 lg:mt-5 lg:gap-4 xl:grid-cols-4">
            <?php foreach ($popularGridMovies as $movie): ?>
              <?php
              $detailsUrl = 'movie.php?id=' . (int) $movie['id'];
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
                        loading="lazy"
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
                  <h3 class="text-base leading-tight font-bold tracking-[-0.018em] wrap-anywhere sm:text-[1.125rem] lg:text-[1.1875rem]">
                    <a href="<?= e($detailsUrl) ?>" class="hover:underline"><?= e($movie['title']) ?></a>
                  </h3>
                  <?php if ($movie['meta'] !== ''): ?>
                    <p class="mt-1 text-xs leading-5 text-muted sm:text-sm"><?= e($movie['meta']) ?></p>
                  <?php endif; ?>
                  <p class="mt-1.5 text-xs text-muted sm:text-sm lg:mt-2.5" data-card-rating-row<?= $movie['user_rating'] === null ? ' hidden' : '' ?>>
                    <?= e(tr('Twoja ocena', 'Your rating')) ?> <strong class="ml-1 font-bold text-match" data-card-rating-value><?= $movie['user_rating'] !== null ? e(format_rating_pl((float) $movie['user_rating']) . ' / 10') : '' ?></strong>
                  </p>
                  <div class="mt-auto grid gap-2 pt-2.5 lg:pt-3.5">
                    <a href="<?= e($detailsUrl) ?>" class="action action-primary w-full text-sm"><?= e(tr('Pokaż film', 'View movie')) ?></a>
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
        <?php endif; ?>
      </section>
    <?php endif; ?>

    <section id="groups" aria-labelledby="groups-title" class="mt-[1.125rem] scroll-mt-4 lg:mt-11">
      <div class="grid items-center gap-3 lg:grid-cols-[minmax(0,1fr)_auto] lg:px-1">
        <h2 id="groups-title" tabindex="-1" class="px-0.5 text-[1.625rem] leading-8 font-bold tracking-[-0.015em] lg:px-0 lg:text-[2.125rem] lg:leading-10">
          <?= e(tr('Twoje grupy i lobby', 'Your groups & lobbies')) ?>
        </h2>
        <?php if ($user !== null): ?>
          <div class="flex flex-wrap gap-2">
            <a href="groups.php" class="action action-primary px-4 text-sm lg:px-5 lg:text-base">
              <svg class="icon size-5" aria-hidden="true"><use href="#icon-group"/></svg>
              <?= e(tr('Wszystkie grupy', 'All groups')) ?>
              <?php if ($incomingGroupInvites !== []): ?>
                <span class="rounded-full bg-page/25 px-2 py-0.5 text-xs font-bold"><?= e((string) count($incomingGroupInvites)) ?></span>
              <?php endif; ?>
            </a>
            <a href="friends.php" class="action action-outline px-4 text-sm lg:px-5 lg:text-base">
              <svg class="icon size-5" aria-hidden="true"><use href="#icon-user-plus"/></svg>
              <?= e(tr('Znajomi', 'Friends')) ?>
            </a>
          </div>
        <?php endif; ?>
      </div>

      <?php if ($user !== null && $incomingGroupInvites !== []): ?>
        <div class="card-surface mt-4 flex flex-wrap items-center justify-between gap-3 rounded-2xl border-accent/60 p-4">
          <div class="min-w-0">
            <p class="text-sm font-bold text-focus"><?= e(tr('Masz oczekujące zaproszenia do grup (:count)', 'You have pending group invitations (:count)', ['count' => (string) count($incomingGroupInvites)])) ?></p>
            <p class="mt-0.5 text-xs text-muted">
              <?= e(tr(':group — zaprosił(a): :inviter', ':group — invited by: :inviter', ['group' => $incomingGroupInvites[0]['group_name'], 'inviter' => $incomingGroupInvites[0]['invited_by_username']])) ?>
            </p>
          </div>
          <a href="groups.php" class="action action-primary min-h-10 px-4 text-sm"><?= e(tr('Zobacz zaproszenia', 'View invitations')) ?></a>
        </div>
      <?php endif; ?>

      <?php if ($user === null): ?>
        <p class="mt-2 text-sm leading-5 text-muted lg:text-base">
          <?= e(tr('Twórz grupy ze znajomymi lub dołączaj do lobby kodem i wspólnie dobierajcie filmy.', 'Create groups with friends or join a lobby by code to pick movies together.')) ?>
          <a href="login.php" class="font-semibold text-focus hover:underline"><?= e(tr('Zaloguj się', 'Log in')) ?></a> <?= e(tr('lub', 'or')) ?>
          <a href="register.php" class="font-semibold text-focus hover:underline"><?= e(tr('załóż konto', 'sign up')) ?></a><?= e(tr(', aby zacząć.', ' to get started.')) ?>
        </p>
      <?php elseif ($userGroups === []): ?>
        <div class="card-surface mt-4 flex flex-wrap items-center justify-between gap-4 rounded-2xl p-4 sm:p-5">
          <div class="min-w-0">
            <p class="font-semibold text-ink"><?= e(tr('Nie należysz jeszcze do żadnej grupy ani lobby.', 'You are not a member of any group or lobby yet.')) ?></p>
            <p class="mt-0.5 text-sm text-muted"><?= e(tr('Utwórz własną grupę, dołącz losowym kodem lub dodaj znajomych.', 'Create your own group, join with an invite code, or add friends.')) ?></p>
          </div>
          <a href="groups.php" class="action action-primary min-h-11 px-4 text-sm"><?= e(tr('Utwórz lub dołącz', 'Create or join')) ?></a>
        </div>
      <?php else: ?>
        <ul class="mt-4 grid gap-3 sm:grid-cols-2 lg:gap-4">
          <?php foreach ($userGroups as $group): ?>
            <li>
              <a
                href="<?= e('group.php?id=' . $group['id']) ?>"
                class="card-surface flex items-center justify-between gap-3 rounded-2xl p-4 transition-colors hover:border-accent/80 hover:bg-raised/80"
              >
                <div class="flex min-w-0 items-center gap-3">
                  <span class="grid size-11 shrink-0 place-items-center rounded-xl bg-raised text-accent">
                    <svg class="icon size-6" aria-hidden="true"><use href="#icon-group"/></svg>
                  </span>
                  <div class="min-w-0">
                    <p class="font-bold leading-snug wrap-anywhere"><?= e($group['name']) ?></p>
                    <p class="mt-0.5 text-xs text-muted lg:text-sm"><?= e($group['summary']) ?></p>
                  </div>
                </div>
                <svg class="icon size-5 shrink-0 text-muted" aria-hidden="true"><use href="#icon-chevron"/></svg>
              </a>
            </li>
          <?php endforeach; ?>
        </ul>
      <?php endif; ?>
    </section>
<?php
require __DIR__ . '/templates/footer.php';
