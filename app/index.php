<?php
declare(strict_types=1);

require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/config/auth.php';
require_once __DIR__ . '/config/movies_repository.php';

start_session();
$user = current_user();
$isGuest = $user === null;
$onlyUnrated = !$isGuest && isset($_GET['unrated']) && $_GET['unrated'] === '1';
$surveySuccessFlash = get_flash('survey_success');

$featuredMovie = null;
$popularMovies = [];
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

$pageTitle = 'MovieMatch — Co dziś oglądamy?';
$activeNav = 'home';
$searchQuery = '';
$catalogHref = 'movies.php';
$mainId = 'main-content';
$extraScripts = $isGuest ? [] : ['js/home-php.js'];

require __DIR__ . '/templates/header.php';
?>
    <section id="home-recommendations" aria-labelledby="home-title" class="scroll-mt-4">
      <div class="flex flex-wrap items-end justify-between gap-3 px-1 lg:px-2">
        <div class="min-w-0">
          <h1 id="home-title" class="app-title">Co dziś oglądamy?</h1>
          <p id="recommendation-intro" class="mt-1.5 text-[clamp(0.9375rem,4.45vw,1.125rem)] leading-6 text-muted lg:mt-2 lg:text-[1.375rem] lg:leading-7">
            <?php if ($user !== null): ?>
              Cześć, <?= e($user['username']) ?>! Oto najlepsze dopasowania dla Ciebie.
            <?php else: ?>
              Załóż konto, aby otrzymywać dopasowane propozycje.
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
            >Przywróć odrzucone</button>
            <a href="recommendations.php" class="action action-outline min-h-11 px-4 text-sm lg:px-5 lg:text-base">
              Wszystkie polecane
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
                Brak plakatu
              </div>
              <?php if ($featuredHasPoster): ?>
                <img
                  src="<?= e($featuredMovie['poster']) ?>"
                  alt="<?= e('Plakat filmu ' . $featuredMovie['title']) ?>"
                  width="300"
                  height="450"
                  fetchpriority="high"
                  class="movie-poster"
                  data-poster
                >
              <?php endif; ?>
            </div>
            <div class="min-w-0 md:col-start-1 md:row-start-1">
              <p class="text-sm font-semibold text-muted lg:text-base">Popularny w katalogu</p>
              <h2 id="guest-film-title" class="mt-1 text-[clamp(1.5rem,7vw,1.9375rem)] leading-tight font-bold tracking-[-0.012em] lg:mt-2 lg:text-[clamp(2rem,3.6vw,2.5rem)]">
                <?= e($featuredMovie['title']) ?>
              </h2>
              <?php if ($featuredMovie['meta'] !== ''): ?>
                <p class="mt-1.5 text-base leading-6 text-muted lg:mt-2 lg:text-lg"><?= e($featuredMovie['meta']) ?></p>
              <?php endif; ?>
              <div class="mt-4 flex flex-wrap gap-2.5 lg:mt-6 lg:gap-3">
                <a href="<?= e('movie.php?id=' . $featuredMovie['id']) ?>" class="action action-primary min-h-12 flex-1 sm:flex-none sm:px-6">Pokaż film</a>
                <a href="register.php" class="action action-outline min-h-12 flex-1 sm:flex-none sm:px-6">Załóż konto</a>
              </div>
            </div>
          </article>
        <?php elseif ($dbError): ?>
          <div class="card-surface mt-5 rounded-2xl p-5">
            <p class="text-sm text-error">Nie udało się połączyć z bazą filmów. Sprawdź konfigurację pliku .env.</p>
            <a href="movies.php" class="action action-outline mt-3">Przejdź do katalogu</a>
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
          <button id="recommendation-undo-btn" type="button" class="action action-outline min-h-11 rounded-lg px-3.5 text-sm">Cofnij</button>
        </div>

        <p id="recommendation-action-error" class="mt-3 text-sm text-error empty:sr-only" role="alert"></p>

        <div id="recommendation-state" class="card-surface mt-4 grid min-h-[12rem] content-center justify-items-start gap-2.5 rounded-2xl p-5 lg:mt-6 lg:p-7" hidden>
          <h2 id="recommendation-state-title" tabindex="-1" class="text-xl leading-tight font-bold lg:text-2xl"></h2>
          <p id="recommendation-state-description" class="max-w-lg text-sm text-muted lg:text-base" hidden></p>
          <div class="mt-1 flex flex-wrap gap-2.5">
            <button id="recommendation-reset" type="button" class="action action-primary min-h-11" hidden>Przywróć odrzucone</button>
            <button id="recommendation-retry" type="button" class="action action-outline min-h-11" hidden>Spróbuj ponownie</button>
            <a id="recommendation-catalog-link" href="movies.php" class="action action-outline min-h-11" hidden>Przeglądaj katalog</a>
          </div>
        </div>

        <ul
          id="recommendations-grid"
          aria-label="Polecane filmy dla Ciebie"
          class="mt-4 grid grid-cols-2 gap-3 sm:gap-3.5 md:grid-cols-3 lg:mt-6 lg:gap-4 xl:grid-cols-4"
          hidden
        ></ul>

        <template id="recommendation-card-template">
          <li class="card-surface flex min-w-0 flex-col overflow-hidden rounded-[0.875rem] lg:rounded-2xl">
            <div class="relative aspect-[2/3] w-full shrink-0 overflow-hidden bg-linear-to-br from-raised to-page">
              <a tabindex="-1" aria-hidden="true" class="relative grid size-full place-items-center" data-rec-poster-link>
                <div class="grid justify-items-center gap-2 text-sm text-muted" data-poster-fallback>
                  <svg class="icon size-8 text-accent" aria-hidden="true"><use href="#icon-film"/></svg>
                  Brak plakatu
                </div>
                <img alt="" width="300" height="450" loading="lazy" decoding="async" class="movie-poster" data-poster hidden>
              </a>
              <button type="button" class="rec-dismiss-btn" data-rec-dismiss title="Nie interesuje mnie">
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
              <div class="mt-auto pt-2.5 lg:pt-3.5">
                <a class="action action-primary w-full text-sm" data-rec-details>Pokaż film</a>
              </div>
            </div>
          </li>
        </template>

        <p id="recommendation-status" class="sr-only" role="status"></p>

        <noscript>
          <div class="card-surface mt-4 rounded-2xl p-5">
            <p class="text-sm text-muted">Włącz JavaScript, aby wyświetlać spersonalizowane propozycje filmów.</p>
            <a href="recommendations.php" class="action action-outline mt-3">Przejdź do polecanych</a>
          </div>
        </noscript>

        <script id="home-recommendation-config" type="application/json"><?= $homeConfigJson !== false ? $homeConfigJson : '{}' ?></script>
      <?php endif; ?>
    </section>

    <?php if ($popularGridMovies !== [] || ($onlyUnrated && !$dbError)): ?>
      <section id="popular-movies" aria-labelledby="popular-title" class="mt-8 scroll-mt-4 lg:mt-11">
        <div class="flex flex-wrap items-center justify-between gap-3 lg:px-1">
          <h2 id="popular-title" class="px-0.5 text-[1.625rem] leading-8 font-bold tracking-[-0.015em] lg:px-0 lg:text-[2.125rem] lg:leading-10">
            Najpopularniejsze filmy
          </h2>
          <div class="flex flex-wrap items-center gap-2">
            <?php if ($user !== null): ?>
              <a
                id="home-unrated-toggle"
                href="<?= $onlyUnrated ? 'index.php#popular-movies' : 'index.php?unrated=1#popular-movies' ?>"
                role="button"
                aria-pressed="<?= $onlyUnrated ? 'true' : 'false' ?>"
                class="action action-outline min-h-11 rounded-full px-3 text-sm aria-pressed:border-accent aria-pressed:bg-accent aria-pressed:text-on-accent"
              >Tylko nieocenione</a>
            <?php endif; ?>
            <a href="<?= $onlyUnrated ? 'movies.php?unrated=1' : 'movies.php' ?>" class="action action-outline hidden lg:inline-flex lg:px-5 lg:text-lg">
              Wszystkie filmy
            </a>
          </div>
        </div>

        <?php if ($popularGridMovies === []): ?>
          <div class="card-surface mt-4 rounded-2xl p-4 lg:mt-5 lg:p-5">
            <p class="text-sm text-muted lg:text-base">Wszystkie filmy w katalogu zostały już przez Ciebie ocenione.</p>
            <a href="index.php#popular-movies" class="action action-outline mt-3 min-h-11 text-sm">Pokaż wszystkie popularne</a>
          </div>
        <?php else: ?>
          <ul class="mt-4 grid grid-cols-2 gap-3 sm:gap-3.5 md:grid-cols-3 lg:mt-5 lg:gap-4 xl:grid-cols-4">
            <?php foreach ($popularGridMovies as $movie): ?>
              <?php
              $detailsUrl = 'movie.php?id=' . (int) $movie['id'];
              $hasPoster = is_string($movie['poster']) && $movie['poster'] !== '';
              ?>
              <li class="card-surface flex min-w-0 flex-col overflow-hidden rounded-[0.875rem] lg:rounded-2xl">
                <a href="<?= e($detailsUrl) ?>" tabindex="-1" aria-hidden="true" class="relative grid aspect-[2/3] w-full shrink-0 place-items-center overflow-hidden bg-linear-to-br from-raised to-page">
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

                <div class="flex flex-1 flex-col p-2.5 sm:p-3 lg:p-3.5">
                  <h3 class="text-base leading-tight font-bold tracking-[-0.018em] wrap-anywhere sm:text-[1.125rem] lg:text-[1.1875rem]">
                    <a href="<?= e($detailsUrl) ?>" class="hover:underline"><?= e($movie['title']) ?></a>
                  </h3>
                  <?php if ($movie['meta'] !== ''): ?>
                    <p class="mt-1 text-xs leading-5 text-muted sm:text-sm"><?= e($movie['meta']) ?></p>
                  <?php endif; ?>
                  <?php if ($movie['user_rating'] !== null): ?>
                    <p class="mt-1.5 text-xs text-muted sm:text-sm lg:mt-2.5">
                      Twoja ocena <strong class="ml-1 font-bold text-match"><?= e(format_rating_pl((float) $movie['user_rating'])) ?> / 10</strong>
                    </p>
                  <?php endif; ?>
                  <div class="mt-auto pt-2.5 lg:pt-3.5">
                    <a href="<?= e($detailsUrl) ?>" class="action action-primary w-full text-sm">Pokaż film</a>
                  </div>
                </div>
              </li>
            <?php endforeach; ?>
          </ul>
        <?php endif; ?>
      </section>
    <?php endif; ?>

    <section id="groups" aria-labelledby="groups-title" class="mt-8 scroll-mt-4 lg:mt-11">
      <h2 id="groups-title" tabindex="-1" class="px-0.5 text-[1.625rem] leading-8 font-bold tracking-[-0.015em] lg:px-0 lg:text-[2.125rem] lg:leading-10">
        Twoje grupy
      </h2>
      <p class="mt-2 text-sm leading-5 text-muted lg:text-base">
        Tworzenie grup i wspólny dobór filmów zostaną udostępnione w Sprincie 3.
        <?php if ($user === null): ?>
          Już teraz możesz <a href="register.php" class="font-semibold text-focus hover:underline">założyć konto</a> i oceniać filmy w katalogu.
        <?php endif; ?>
      </p>
    </section>
<?php
require __DIR__ . '/templates/footer.php';
