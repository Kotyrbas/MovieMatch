<?php
declare(strict_types=1);

/**
 * Wspólny nagłówek aplikacji (mobile-first + sidebar desktop >= 1024px).
 *
 * Oczekiwane zmienne przed dołączeniem:
 * - string $pageTitle      (wymagane)
 * - string $activeNav      ('home' | 'movies' | 'movie')
 * - string $searchQuery    (opcjonalne, domyślnie '')
 * - string $catalogHref    (opcjonalne, domyślnie 'movies.php')
 * - string $mainId         (opcjonalne, domyślnie 'main-content')
 * - list<string> $extraScripts (opcjonalne, ścieżki względne względem app/, np. 'js/movie-rating-php.js')
 */

$pageTitle = $pageTitle ?? 'MovieMatch';
$activeNav = $activeNav ?? 'home';
$searchQuery = $searchQuery ?? '';
$catalogHref = $catalogHref ?? 'movies.php';
$mainId = $mainId ?? 'main-content';
$extraScripts = $extraScripts ?? [];
$user = current_user();
$navPrefix = $activeNav === 'movie' ? 'movie' : ($activeNav === 'movies' ? 'catalog' : 'app');
$isMoviesSection = $activeNav === 'movies' || $activeNav === 'movie';
$moviesAriaCurrent = $activeNav === 'movies' ? 'page' : ($activeNav === 'movie' ? 'location' : '');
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
          <a href="movies.php" class="panel-action">Katalog filmów</a>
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
          <button type="button" class="side-link" aria-label="Kategorie — niedostępne" disabled>
            <svg class="icon" aria-hidden="true"><use href="#icon-categories"/></svg>Kategorie
          </button>
        </li>
        <li>
          <a href="index.php#groups" class="side-link">
            <svg class="icon" aria-hidden="true"><use href="#icon-group"/></svg>Grupy
          </a>
        </li>
        <li>
          <button type="button" class="side-link" aria-label="Moje recenzje — wkrótce w Sprincie 2" disabled>
            <svg class="icon" aria-hidden="true"><use href="#icon-star"/></svg>Moje recenzje
          </button>
        </li>
      </ul>
    </nav>
  </aside>

  <main id="<?= e($mainId) ?>" tabindex="-1" class="app-main">
