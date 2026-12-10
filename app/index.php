<?php
declare(strict_types=1);

require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/config/auth.php';
require_once __DIR__ . '/config/movies_repository.php';
require_once __DIR__ . '/config/groups_repository.php';

start_session();
$user = current_user();
$isGuest = $user === null;
$surveySuccessFlash = get_flash('survey_success');

$featuredMovie = null;
$popularMovies = [];
$userGroups = [];
$dbError = false;

try {
    $pdo = get_db();
    $pageData = fetch_catalog_page($pdo, '', 1, $user !== null ? $user['id'] : null, 8);
    $popularMovies = $pageData['movies'];
    $featuredMovie = $popularMovies[0] ?? null;
    if ($user !== null) {
        try {
            $userGroups = array_slice(fetch_user_groups($pdo, $user['id']), 0, 4);
        } catch (PDOException $groupsException) {
            error_log('MovieMatch index.php groups fetch error: ' . $groupsException->getMessage());
        }
    }
} catch (PDOException $exception) {
    error_log('MovieMatch index.php DB error: ' . $exception->getMessage());
    $dbError = true;
}

$guestFilmPayload = null;
if ($featuredMovie !== null) {
    $guestFilmPayload = [
        'id' => (int) $featuredMovie['id'],
        'title' => (string) $featuredMovie['title'],
        'meta' => (string) $featuredMovie['meta'],
        'cover' => $featuredMovie['poster'],
        'detailsUrl' => 'movie.php?id=' . (int) $featuredMovie['id'],
    ];
}

$homeConfigJson = json_encode(
    [
        'guest' => $isGuest,
        'csrfToken' => csrf_token(),
        'guestFilm' => $guestFilmPayload,
    ],
    JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP
);

$popularGridMovies = $isGuest
    ? array_slice($popularMovies, 1, 4)
    : array_slice($popularMovies, 0, 4);

$pageTitle = 'MovieMatch — Co dziś oglądamy?';
$activeNav = 'home';
$searchQuery = '';
$catalogHref = 'movies.php';
$mainId = 'main-content';
$extraScripts = ['js/home-data.js', 'js/personal-recommendations.js', 'js/home-php.js'];

require __DIR__ . '/templates/header.php';
?>
    <section id="home-recommendations" aria-labelledby="home-title">
      <div class="px-2 lg:px-3">
        <h1 id="home-title" class="app-title">Co dziś oglądamy?</h1>
        <p id="recommendation-intro" class="mt-1.5 text-[clamp(0.9375rem,4.45vw,1.125rem)] leading-6 text-muted lg:mt-2 lg:text-[1.5625rem] lg:leading-8">
          <?php if ($user !== null): ?>
            Cześć, <?= e($user['username']) ?>! Znajdź film dopasowany do Twojego gustu.
          <?php else: ?>
            Załóż konto, aby otrzymywać dopasowane propozycje.
          <?php endif; ?>
        </p>
        <?php if ($surveySuccessFlash !== null): ?>
          <p role="status" class="mt-2 text-sm text-match"><?= e($surveySuccessFlash) ?></p>
        <?php endif; ?>
      </div>

      <article id="recommendation" aria-labelledby="film-title" hidden class="card-surface mt-[1.125rem] grid overflow-hidden rounded-[1.125rem] md:min-h-[21rem] md:grid-cols-[minmax(0,0.97fr)_minmax(0,1.03fr)] lg:mt-8 lg:min-h-[23.25rem] lg:rounded-[1.25rem]">
        <div class="relative grid aspect-[9/4] place-items-center overflow-hidden bg-raised md:col-start-2 md:row-start-1 md:aspect-auto">
          <div id="film-poster-fallback" class="grid justify-items-center gap-2 text-sm text-muted" hidden>
            <svg class="icon size-9 text-accent" aria-hidden="true"><use href="#icon-film"/></svg>
            Brak plakatu
          </div>
          <picture class="pointer-events-none absolute inset-0">
            <source id="film-mobile" media="(width < 48rem)">
            <img id="film-cover" width="405" height="369" alt="" fetchpriority="high" class="movie-poster" hidden>
          </picture>
        </div>
        <div class="min-w-0 px-[1.0625rem] pt-[0.875rem] pb-[1.125rem] md:col-start-1 md:row-start-1 md:flex md:flex-col md:justify-center md:p-6 lg:px-[1.625rem]">
          <p id="film-match" class="text-base leading-6 font-semibold tracking-[-0.02em] text-match lg:text-[1.3125rem] lg:leading-7"></p>
          <h2 id="film-title" class="mt-0.5 text-[clamp(1.5rem,7.7vw,1.9375rem)] leading-[2.125rem] font-bold tracking-[-0.012em] lg:mt-2.5 lg:text-[clamp(2.25rem,3.95vw,2.6875rem)] lg:leading-[1.1]"></h2>
          <p id="film-meta" class="mt-0.5 text-base leading-6 text-muted lg:mt-2 lg:text-[1.3125rem] lg:leading-7"></p>
          <p id="film-reason" class="mt-0.5 text-base leading-6 text-muted lg:mt-1.5 lg:text-[1.3125rem] lg:leading-7"></p>
          <div class="mt-4 grid gap-2.5 lg:mt-6 lg:gap-3.5">
            <button id="next-film" type="button" aria-describedby="next-film-description" class="action action-primary min-h-[2.875rem] text-[1.0625rem] aria-disabled:opacity-70 lg:min-h-14 lg:text-[1.3125rem]">Pokaż inną propozycję</button>
            <p id="next-film-description" class="sr-only">Odrzuca bieżący film i pobiera kolejną propozycję.</p>
            <a id="recommended-film-details" class="action action-outline text-[1.0625rem] lg:min-h-[3.25rem] lg:text-[1.3125rem]" hidden>Pokaż film</a>
            <a id="recommendation-register" href="register.php" class="action action-outline text-[1.0625rem] lg:min-h-[3.25rem] lg:text-[1.3125rem]" hidden>Załóż konto</a>
          </div>
        </div>
      </article>

      <div id="recommendation-state" class="card-surface mt-[1.125rem] grid min-h-[17rem] content-center justify-items-start gap-2.5 rounded-[1.125rem] p-5 md:min-h-[21rem] lg:mt-8 lg:min-h-[23.25rem] lg:p-7" hidden>
        <h2 id="recommendation-state-title" tabindex="-1" class="text-2xl leading-tight font-bold lg:text-3xl"></h2>
        <p id="recommendation-state-description" class="max-w-lg text-muted" hidden></p>
        <button id="recommendation-reset" type="button" class="action action-primary mt-1 min-h-11" hidden>Zresetuj odrzucenia</button>
        <button id="recommendation-retry" type="button" class="action action-outline mt-1 min-h-11" hidden>Spróbuj ponownie</button>
      </div>

      <p id="recommendation-status" class="sr-only" role="status"></p>
      <p id="recommendation-action-error" class="mt-3 text-sm text-error empty:sr-only" role="alert"></p>

      <noscript>
        <?php if ($featuredMovie !== null): ?>
          <article class="card-surface mt-5 rounded-2xl p-5">
            <p class="text-sm font-semibold text-muted">Popularny w katalogu</p>
            <h2 class="mt-1 text-2xl font-bold"><?= e($featuredMovie['title']) ?></h2>
            <?php if ($featuredMovie['meta'] !== ''): ?>
              <p class="mt-1 text-sm text-muted"><?= e($featuredMovie['meta']) ?></p>
            <?php endif; ?>
            <div class="mt-4 flex flex-wrap gap-2.5">
              <a href="<?= e('movie.php?id=' . $featuredMovie['id']) ?>" class="action action-primary">Pokaż film</a>
              <?php if ($isGuest): ?>
                <a href="register.php" class="action action-outline">Załóż konto</a>
              <?php else: ?>
                <a href="movies.php" class="action action-outline">Przeglądaj katalog</a>
              <?php endif; ?>
            </div>
          </article>
        <?php elseif ($dbError): ?>
          <div class="card-surface mt-5 rounded-2xl p-5">
            <p class="text-sm text-error">Nie udało się połączyć z bazą filmów. Sprawdź konfigurację pliku .env.</p>
            <a href="movies.php" class="action action-outline mt-3">Przejdź do katalogu</a>
          </div>
        <?php endif; ?>
      </noscript>

      <script id="home-recommendation-config" type="application/json"><?= $homeConfigJson !== false ? $homeConfigJson : '{}' ?></script>
    </section>

    <?php if ($popularGridMovies !== []): ?>
      <section aria-labelledby="popular-title" class="mt-[1.125rem] lg:mt-11">
        <div class="grid items-center gap-4 lg:grid-cols-[minmax(0,1fr)_auto] lg:px-1">
          <h2 id="popular-title" class="px-0.5 text-[1.625rem] leading-8 font-bold tracking-[-0.015em] lg:px-0 lg:text-[2.125rem] lg:leading-10">
            Najpopularniejsze filmy
          </h2>
          <a href="movies.php" class="action action-outline hidden lg:inline-flex lg:px-5 lg:text-lg">
            Wszystkie filmy
          </a>
        </div>

        <ul class="mt-4 grid gap-3.5 sm:grid-cols-2 lg:mt-5 lg:grid-cols-3 lg:gap-4 xl:grid-cols-4">
          <?php foreach ($popularGridMovies as $movie): ?>
            <?php $hasPoster = is_string($movie['poster']) && $movie['poster'] !== ''; ?>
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
                    loading="lazy"
                    decoding="async"
                    class="movie-poster"
                    data-poster
                  >
                <?php endif; ?>
              </div>

              <div class="flex flex-1 flex-col px-3 pt-2.5 pb-2.5 lg:p-3.5">
                <h3 class="text-[1.1875rem] leading-tight font-bold tracking-[-0.018em] wrap-anywhere">
                  <?= e($movie['title']) ?>
                </h3>
                <?php if ($movie['meta'] !== ''): ?>
                  <p class="mt-1 text-sm leading-5 text-muted"><?= e($movie['meta']) ?></p>
                <?php endif; ?>
                <?php if ($movie['user_rating'] !== null): ?>
                  <p class="mt-1.5 text-sm text-muted lg:mt-2.5">
                    Twoja ocena <strong class="ml-1 font-bold text-match"><?= e(format_rating_pl((float) $movie['user_rating'])) ?> / 10</strong>
                  </p>
                <?php endif; ?>
                <div class="mt-auto pt-2.5 lg:pt-3.5">
                  <a href="<?= e('movie.php?id=' . $movie['id']) ?>" class="action action-primary w-full text-sm">Pokaż film</a>
                </div>
              </div>
            </li>
          <?php endforeach; ?>
        </ul>
      </section>
    <?php endif; ?>

    <section id="groups" aria-labelledby="groups-title" class="mt-[1.125rem] scroll-mt-4 lg:mt-11">
      <div class="grid items-center gap-3 lg:grid-cols-[minmax(0,1fr)_auto] lg:px-1">
        <h2 id="groups-title" tabindex="-1" class="px-0.5 text-[1.625rem] leading-8 font-bold tracking-[-0.015em] lg:px-0 lg:text-[2.125rem] lg:leading-10">
          Twoje grupy i lobby
        </h2>
        <?php if ($user !== null): ?>
          <div class="flex flex-wrap gap-2">
            <a href="groups.php" class="action action-primary px-4 text-sm lg:px-5 lg:text-base">
              <svg class="icon size-5" aria-hidden="true"><use href="#icon-group"/></svg>
              Wszystkie grupy
            </a>
            <a href="friends.php" class="action action-outline px-4 text-sm lg:px-5 lg:text-base">
              <svg class="icon size-5" aria-hidden="true"><use href="#icon-user-plus"/></svg>
              Znajomi
            </a>
          </div>
        <?php endif; ?>
      </div>

      <?php if ($user === null): ?>
        <p class="mt-2 text-sm leading-5 text-muted lg:text-base">
          Twórz grupy ze znajomymi lub dołączaj do lobby kodem i wspólnie dobierajcie filmy.
          <a href="login.php" class="font-semibold text-focus hover:underline">Zaloguj się</a> lub
          <a href="register.php" class="font-semibold text-focus hover:underline">załóż konto</a>, aby zacząć.
        </p>
      <?php elseif ($userGroups === []): ?>
        <div class="card-surface mt-4 flex flex-wrap items-center justify-between gap-4 rounded-2xl p-4 sm:p-5">
          <div class="min-w-0">
            <p class="font-semibold text-ink">Nie należysz jeszcze do żadnej grupy ani lobby.</p>
            <p class="mt-0.5 text-sm text-muted">Utwórz własną grupę, dołącz losowym kodem lub dodaj znajomych.</p>
          </div>
          <a href="groups.php" class="action action-primary min-h-11 px-4 text-sm">Utwórz lub dołącz</a>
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
