<?php
declare(strict_types=1);

/**
 * Wspólny nagłówek aplikacji (mobile-first + sidebar desktop >= 1024px).
 *
 * Oczekiwane zmienne przed dołączeniem:
 * - string $pageTitle          (wymagane)
 * - string $activeNav          ('home' | 'recommendations' | 'movies' | 'movie' | 'game' | 'ranking' | 'reviews' | 'groups' | 'friends' | 'account')
 * - string $searchQuery        (opcjonalne, domyślnie '')
 * - list<int> $searchGenreIds  (opcjonalne, aktywne gatunki przekazywane w wyszukiwarce)
 * - bool $searchOnlyUnrated    (opcjonalne, zachowanie filtra nieocenionych filmów w wyszukiwarce)
 * - string $catalogHref        (opcjonalne, domyślnie 'movies.php')
 * - string $catalogFilterHref  (opcjonalne, domyślnie 'movies.php#filters')
 * - string $mainId             (opcjonalne, domyślnie 'main-content')
 * - string $mainAttrs          (opcjonalne, dodatkowe atrybuty HTML na elemencie <main>)
 * - list<string> $extraScripts (opcjonalne, ścieżki względne względem app/, np. 'js/movie-rating-php.js')
 */

$pageTitle = $pageTitle ?? 'MovieMatch';
$activeNav = $activeNav ?? 'home';
$searchQuery = $searchQuery ?? '';
$searchGenreIds = $searchGenreIds ?? [];
$searchOnlyUnrated = (bool) ($searchOnlyUnrated ?? false);
$catalogHref = $catalogHref ?? 'movies.php';
$catalogFilterHref = $catalogFilterHref ?? 'movies.php#filters';
$mainId = $mainId ?? 'main-content';
$mainAttrs = $mainAttrs ?? '';
$extraScripts = $extraScripts ?? [];
$user = current_user();
$navPrefix = match ($activeNav) {
    'recommendations' => 'recommendations',
    'movie' => 'movie',
    'movies' => 'catalog',
    'game' => 'game',
    'ranking' => 'ranking',
    'reviews' => 'reviews',
    'groups' => 'groups',
    'friends' => 'friends',
    'account' => 'account',
    default => 'app',
};
$isMoviesSection = $activeNav === 'movies' || $activeNav === 'movie';
$moviesAriaCurrent = $activeNav === 'movies' ? 'page' : ($activeNav === 'movie' ? 'location' : '');
$isCatalogFilterDialogPage = $activeNav === 'movies';

require_once __DIR__ . '/../config/cookies.php';
track_user_activity_cookie(
    $activeNav,
    $searchQuery !== '' ? $searchQuery : null,
    isset($cookieTrackedMovieId) && is_int($cookieTrackedMovieId) ? $cookieTrackedMovieId : null,
    isset($cookieTrackedGenres) && is_array($cookieTrackedGenres) ? $cookieTrackedGenres : null,
    isset($cookieTrackedOnlyUnrated) && is_bool($cookieTrackedOnlyUnrated) ? $cookieTrackedOnlyUnrated : null
);
?>
<!doctype html>
<html lang="pl" class="app-viewport">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
  <meta name="theme-color" content="#101116">
  <title><?= e($pageTitle) ?></title>
  <link rel="stylesheet" href="css/output.css">
  <script src="js/catalog-navigation.js" defer></script>
  <script src="js/movie-posters.js" defer></script>
  <script src="js/movie-search.js" defer></script>
  <script src="js/cookies-consent.js" defer></script>
  <?php foreach ($extraScripts as $scriptPath): ?>
    <script src="<?= e($scriptPath) ?>" defer></script>
  <?php endforeach; ?>
</head>
<body class="page-shell app-layout">
  <?php require __DIR__ . '/icons.php'; ?>

  <a href="#<?= e($mainId) ?>" class="sr-only z-50 rounded-xl bg-accent px-4 py-3 font-semibold text-on-accent focus:not-sr-only focus:fixed focus:top-3 focus:left-3">Przejdź do treści</a>

  <header id="start" class="app-header">
    <div class="app-header-brand">
      <a href="index.php" aria-label="MovieMatch — strona główna" class="brand-link">
        <svg class="brand-icon" aria-hidden="true"><use href="#icon-play"/></svg>
        MovieMatch
      </a>
    </div>

    <form id="<?= e($navPrefix) ?>-search" action="movies.php" method="get" role="search" class="app-search" data-movie-search>
      <label for="<?= e($navPrefix) ?>-query" class="sr-only">Szukaj filmów po tytule</label>
      <button type="submit" aria-label="Szukaj">
        <svg class="icon" aria-hidden="true"><use href="#icon-search"/></svg>
      </button>
      <input
        id="<?= e($navPrefix) ?>-query"
        name="q"
        type="search"
        maxlength="120"
        autocomplete="off"
        value="<?= e($searchQuery) ?>"
        placeholder="Szukaj filmów po tytule"
      >
      <?php foreach ($searchGenreIds as $searchGenreId): ?>
        <input type="hidden" name="genres[]" value="<?= e((string) (int) $searchGenreId) ?>">
      <?php endforeach; ?>
      <?php if ($searchOnlyUnrated && $user !== null): ?>
        <input type="hidden" name="unrated" value="1">
      <?php endif; ?>
    </form>

    <button
      type="button"
      popovertarget="<?= e($navPrefix) ?>-profile"
      aria-label="<?= $user !== null ? e('Profil: ' . $user['username']) : 'Profil' ?>"
      class="app-profile-trigger"
    >
      <svg class="icon" aria-hidden="true"><use href="#icon-profile"/></svg>
    </button>

    <nav id="<?= e($navPrefix) ?>-profile" popover aria-label="Menu profilu" class="app-menu-panel app-profile-popover app-profile-pointer">
      <?php if ($user !== null): ?>
        <div class="border-b border-line px-3 py-2">
          <p class="text-xs text-muted">Zalogowano jako</p>
          <p class="font-semibold text-ink wrap-anywhere"><?= e($user['username']) ?></p>
        </div>
        <div class="pt-1">
          <a href="recommendations.php" class="panel-action"<?= $activeNav === 'recommendations' ? ' aria-current="page"' : '' ?>>Polecane dla Ciebie</a>
          <a href="my_reviews.php" class="panel-action"<?= $activeNav === 'reviews' ? ' aria-current="page"' : '' ?>>Moje recenzje</a>
          <a href="ranking.php" class="panel-action"<?= $activeNav === 'ranking' ? ' aria-current="page"' : '' ?>>Ranking ocen</a>
          <a href="groups.php" class="panel-action"<?= $activeNav === 'groups' ? ' aria-current="page"' : '' ?>>Grupy i lobby</a>
          <a href="friends.php" class="panel-action"<?= $activeNav === 'friends' ? ' aria-current="page"' : '' ?>>Znajomi</a>
          <a href="movies.php" class="panel-action"<?= $activeNav === 'movies' ? ' aria-current="page"' : '' ?>>Katalog filmów</a>
          <a href="account.php" class="panel-action"<?= $activeNav === 'account' ? ' aria-current="page"' : '' ?>>Ustawienia konta</a>
          <form action="logout.php" method="post" class="mt-1 border-t border-line pt-1">
            <?= csrf_field() ?>
            <button type="submit" class="panel-action">Wyloguj się</button>
          </form>
        </div>
      <?php else: ?>
        <a href="login.php" class="panel-action">Zaloguj się</a>
        <a href="register.php" class="panel-action">Zarejestruj się</a>
      <?php endif; ?>
    </nav>
  </header>

  <aside class="app-sidebar">
    <nav aria-label="Nawigacja główna">
      <ul>
        <li>
          <a href="index.php" class="side-link"<?= $activeNav === 'home' ? ' aria-current="page"' : '' ?>>
            <svg class="icon" aria-hidden="true"><use href="#icon-home"/></svg>Start
          </a>
        </li>
        <li>
          <a href="recommendations.php" class="side-link"<?= $activeNav === 'recommendations' ? ' aria-current="page"' : '' ?>>
            <svg class="icon" aria-hidden="true"><use href="#icon-sparkles"/></svg>Polecane
          </a>
        </li>
        <li>
          <a href="<?= e($catalogHref) ?>" class="side-link"<?= $moviesAriaCurrent !== '' ? ' aria-current="' . e($moviesAriaCurrent) . '"' : '' ?>>
            <svg class="icon" aria-hidden="true"><use href="#icon-film"/></svg>Filmy
          </a>
        </li>
        <li>
          <button type="button" class="side-link" aria-label="Seriale — niedostępne" disabled>
            <svg class="icon" aria-hidden="true"><use href="#icon-series"/></svg>Seriale
          </button>
        </li>
        <li>
          <?php if ($isCatalogFilterDialogPage): ?>
            <button type="button" class="side-link" aria-haspopup="dialog" aria-controls="catalog-filter-dialog" data-open-filters>
              <svg class="icon" aria-hidden="true"><use href="#icon-categories"/></svg>Kategorie
            </button>
          <?php else: ?>
            <a href="<?= e($catalogFilterHref) ?>" class="side-link">
              <svg class="icon" aria-hidden="true"><use href="#icon-categories"/></svg>Kategorie
            </a>
          <?php endif; ?>
        </li>
        <li>
          <a href="gra.php" class="side-link"<?= $activeNav === 'game' ? ' aria-current="page"' : '' ?>>
            <svg class="icon" aria-hidden="true"><use href="#icon-game"/></svg>Film dnia
          </a>
        </li>
        <li>
          <a href="groups.php" class="side-link"<?= $activeNav === 'groups' ? ' aria-current="page"' : '' ?>>
            <svg class="icon" aria-hidden="true"><use href="#icon-group"/></svg>Grupy
          </a>
        </li>
        <li>
          <a href="friends.php" class="side-link"<?= $activeNav === 'friends' ? ' aria-current="page"' : '' ?>>
            <svg class="icon" aria-hidden="true"><use href="#icon-user-plus"/></svg>Znajomi
          </a>
        </li>
        <li class="mt-3 border-t border-line/60 pt-3">
          <button type="button" data-open-cookie-settings class="side-link text-sm text-muted">
            <svg class="icon" aria-hidden="true"><use href="#icon-settings"/></svg>Cookies
          </button>
        </li>
      </ul>
    </nav>
  </aside>

  <main id="<?= e($mainId) ?>" tabindex="-1" class="app-main"<?= $mainAttrs !== '' ? ' ' . $mainAttrs : '' ?>>
