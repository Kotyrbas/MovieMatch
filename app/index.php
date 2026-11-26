<?php
declare(strict_types=1);

require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/config/auth.php';
require_once __DIR__ . '/config/movies_repository.php';

start_session();
$user = current_user();

$featuredMovie = null;
$popularMovies = [];
$dbError = false;

try {
    $pdo = get_db();
    $pageData = fetch_catalog_page($pdo, '', 1, $user !== null ? $user['id'] : null, 8);
    $popularMovies = $pageData['movies'];
    $featuredMovie = $popularMovies[0] ?? null;
} catch (PDOException $exception) {
    error_log('MovieMatch index.php DB error: ' . $exception->getMessage());
    $dbError = true;
}

$pageTitle = 'MovieMatch — Co dziś oglądamy?';
$activeNav = 'home';
$searchQuery = '';
$catalogHref = 'movies.php';
$mainId = 'main-content';

require __DIR__ . '/templates/header.php';
?>
    <section aria-labelledby="home-title">
      <div class="px-2 lg:px-3">
        <h1 id="home-title" class="app-title">Co dziś oglądamy?</h1>
        <p class="mt-1.5 text-[clamp(0.9375rem,4.45vw,1.125rem)] leading-6 text-muted lg:mt-2 lg:text-[1.5625rem] lg:leading-8">
          <?php if ($user !== null): ?>
            Cześć, <?= e($user['username']) ?>! Przeglądaj katalog i oceniaj filmy, aby zbudować swój profil gustu.
          <?php else: ?>
            Znajdź film dla siebie lub z grupą. Załóż konto i zacznij oceniać filmy.
          <?php endif; ?>
        </p>
      </div>

      <?php if ($featuredMovie !== null): ?>
        <?php $hasFeaturedPoster = is_string($featuredMovie['poster']) && $featuredMovie['poster'] !== ''; ?>
        <article aria-labelledby="featured-film-title" class="card-surface mt-[1.125rem] grid overflow-hidden rounded-[1.125rem] md:min-h-[21rem] md:grid-cols-[minmax(0,0.97fr)_minmax(0,1.03fr)] lg:mt-8 lg:min-h-[23.25rem] lg:rounded-[1.25rem]">
          <div class="relative grid aspect-[9/4] place-items-center overflow-hidden bg-raised md:col-start-2 md:row-start-1 md:aspect-auto">
            <div class="grid justify-items-center gap-2 text-sm text-muted" data-poster-fallback<?= $hasFeaturedPoster ? ' hidden' : '' ?>>
              <svg class="icon size-9 text-accent" aria-hidden="true"><use href="#icon-film"/></svg>
              Brak plakatu
            </div>
            <?php if ($hasFeaturedPoster): ?>
              <img
                src="<?= e($featuredMovie['poster']) ?>"
                alt="<?= e('Plakat filmu ' . $featuredMovie['title']) ?>"
                width="405"
                height="369"
                fetchpriority="high"
                class="block size-full object-cover object-center md:absolute md:inset-0"
                data-poster
              >
            <?php endif; ?>
          </div>

          <div class="min-w-0 px-[1.0625rem] pt-[0.875rem] pb-[1.125rem] md:col-start-1 md:row-start-1 md:flex md:flex-col md:justify-center md:p-6 lg:px-[1.625rem]">
            <p class="text-base leading-6 font-semibold tracking-[-0.02em] text-match lg:text-[1.3125rem] lg:leading-7">
              Popularny w katalogu
            </p>
            <h2 id="featured-film-title" class="mt-0.5 text-[clamp(1.5rem,7.7vw,1.9375rem)] leading-[2.125rem] font-bold tracking-[-0.012em] lg:mt-2.5 lg:text-[clamp(2.25rem,3.95vw,2.6875rem)] lg:leading-[1.1]">
              <?= e($featuredMovie['title']) ?>
            </h2>
            <?php if ($featuredMovie['meta'] !== ''): ?>
              <p class="mt-0.5 text-base leading-6 text-muted lg:mt-2 lg:text-[1.3125rem] lg:leading-7">
                <?= e($featuredMovie['meta']) ?>
              </p>
            <?php endif; ?>
            <?php if ($featuredMovie['user_rating'] !== null): ?>
              <p class="mt-1.5 text-base leading-6 text-muted">
                Twoja ocena: <strong class="font-bold text-match"><?= e(format_rating_pl((float) $featuredMovie['user_rating'])) ?> / 10</strong>
              </p>
            <?php endif; ?>

            <div class="mt-4 grid gap-2.5 lg:mt-6 lg:gap-3.5">
              <a href="<?= e('movie.php?id=' . $featuredMovie['id']) ?>" class="action action-primary min-h-[2.875rem] text-[1.0625rem] lg:min-h-14 lg:text-[1.3125rem]">
                <?= $featuredMovie['user_rating'] !== null ? 'Zobacz film i edytuj ocenę' : 'Zobacz film i oceń' ?>
              </a>
              <a href="movies.php" class="action action-outline text-[1.0625rem] lg:min-h-[3.25rem] lg:text-[1.3125rem]">
                Przeglądaj cały katalog
              </a>
            </div>
          </div>
        </article>
      <?php elseif ($dbError): ?>
        <div class="card-surface mt-5 rounded-2xl p-5">
          <p class="text-sm text-error">Nie udało się połączyć z bazą filmów. Sprawdź konfigurację pliku .env.</p>
          <a href="movies.php" class="action action-outline mt-3">Przejdź do katalogu</a>
        </div>
      <?php endif; ?>
    </section>

    <?php if (count($popularMovies) > 1): ?>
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
          <?php foreach (array_slice($popularMovies, 1, 4) as $movie): ?>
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
                    class="absolute inset-0 size-full object-cover object-[center_22%] xl:object-center"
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
