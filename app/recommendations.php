<?php
declare(strict_types=1);

require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/config/auth.php';
require_once __DIR__ . '/config/movies_repository.php';
require_once __DIR__ . '/templates/quick_rating_dialog.php';

start_session();
$user = require_login('recommendations.php');

$recConfigJson = json_encode(
    [
        'guest' => false,
        'mode' => 'full',
        'persistVisible' => true,
        'userId' => (int) $user['id'],
        'csrfToken' => csrf_token(),
        'pageSize' => 8,
        'fetchLimit' => 48,
    ],
    JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP
);

$pageTitle = tr('Polecane dla Ciebie — MovieMatch', 'Recommended for You — MovieMatch');
$activeNav = 'recommendations';
$searchQuery = '';
$catalogHref = 'movies.php';
$mainId = 'recommendations-content';
$extraScripts = ['js/home-php.js', 'js/quick-rating.js'];
$afterFooterHtml = render_quick_rating_dialog('recommendations.php');

require __DIR__ . '/templates/header.php';
?>
    <section id="home-recommendations" aria-labelledby="recommendations-title" class="scroll-mt-4">
      <div class="flex flex-wrap items-end justify-between gap-3 px-1 lg:px-2">
        <div class="min-w-0">
          <h1 id="recommendations-title" tabindex="-1" class="app-title"><?= e(tr('Polecane dla Ciebie', 'Recommended for You')) ?></h1>
          <p id="recommendation-intro" class="mt-1.5 text-[clamp(0.9375rem,4.45vw,1.125rem)] leading-6 text-muted lg:mt-2 lg:text-lg">
            <?= e(tr('Lista filmów dopasowanych do Twoich ocen i preferencji — posortowana od najwyższego dopasowania.', 'Movies tailored to your ratings and preferences — sorted from highest match.')) ?>
          </p>
        </div>

        <div class="flex flex-wrap items-center gap-2">
          <button
            id="recommendations-reset-header"
            type="button"
            class="action action-outline min-h-11 rounded-full px-3.5 text-sm"
            hidden
          ><?= e(tr('Przywróć odrzucone', 'Restore dismissed')) ?></button>
        </div>
      </div>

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

      <div
        id="recommendations-footer"
        class="mt-4 flex flex-wrap items-center justify-between gap-3 border-t border-line/60 pt-4 lg:mt-5"
        hidden
      >
        <p id="recommendations-count" class="text-sm text-muted"></p>
        <div class="flex flex-wrap items-center gap-2">
          <button id="recommendations-collapse" type="button" class="action min-h-11 px-4 text-sm text-focus hover:bg-raised" hidden><?= e(tr('Zwiń listę', 'Collapse list')) ?></button>
          <button id="recommendations-load-more" type="button" class="action action-outline min-h-11 px-5 text-sm sm:text-base" hidden><?= e(tr('Pokaż więcej polecanych', 'Show more recommendations')) ?></button>
        </div>
      </div>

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
          <p class="text-sm text-muted"><?= e(tr('Włącz JavaScript, aby wyświetlać spersonalizowaną listę polecanych filmów.', 'Enable JavaScript to view your personalized list of recommended movies.')) ?></p>
          <a href="movies.php" class="action action-outline mt-3"><?= e(tr('Przeglądaj katalog', 'Browse catalog')) ?></a>
        </div>
      </noscript>

      <script id="home-recommendation-config" type="application/json"><?= $recConfigJson !== false ? $recConfigJson : '{}' ?></script>
    </section>
<?php
require __DIR__ . '/templates/footer.php';
