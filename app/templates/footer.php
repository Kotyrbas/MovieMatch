<?php
declare(strict_types=1);

$activeNav = $activeNav ?? 'home';
$catalogHref = $catalogHref ?? 'movies.php';
$navPrefix = $activeNav === 'movie' ? 'movie' : ($activeNav === 'movies' ? 'catalog' : 'app');
$moviesAriaCurrent = $activeNav === 'movies' ? 'page' : ($activeNav === 'movie' ? 'location' : '');
?>
  </main>

  <nav aria-label="Nawigacja główna" class="app-mobile-bar">
    <a href="index.php" class="mobile-link"<?= $activeNav === 'home' ? ' aria-current="page"' : '' ?>>
      <svg class="icon" aria-hidden="true"><use href="#icon-home"/></svg>Start
    </a>
    <button
      type="button"
      class="mobile-link"
      popovertarget="<?= e($navPrefix) ?>-discover"
      <?= $moviesAriaCurrent !== '' ? 'aria-current="' . e($moviesAriaCurrent) . '"' : '' ?>
    >
      <svg class="icon" aria-hidden="true"><use href="#icon-search"/></svg>Odkrywaj
    </button>
    <a href="index.php#groups" class="mobile-link">
      <svg class="icon" aria-hidden="true"><use href="#icon-group"/></svg>Grupy
    </a>
    <button type="button" class="mobile-link" popovertarget="<?= e($navPrefix) ?>-more">
      <svg class="icon" aria-hidden="true"><use href="#icon-more"/></svg>Więcej
    </button>
  </nav>

  <nav id="<?= e($navPrefix) ?>-discover" popover aria-label="Odkrywaj" class="app-menu-panel app-mobile-panel">
    <a href="<?= e($catalogHref) ?>" class="panel-action"<?= $moviesAriaCurrent !== '' ? ' aria-current="' . e($moviesAriaCurrent) . '"' : '' ?>>
      <svg class="icon size-5" aria-hidden="true"><use href="#icon-film"/></svg>Filmy
    </a>
    <button type="button" class="panel-action" aria-label="Seriale — niedostępne" disabled>
      <svg class="icon size-5" aria-hidden="true"><use href="#icon-series"/></svg>Seriale
    </button>
    <button type="button" class="panel-action" aria-label="Kategorie — niedostępne" disabled>
      <svg class="icon size-5" aria-hidden="true"><use href="#icon-categories"/></svg>Kategorie
    </button>
  </nav>

  <nav id="<?= e($navPrefix) ?>-more" popover aria-label="Więcej" class="app-menu-panel app-mobile-panel">
    <button type="button" class="panel-action" aria-label="Moje recenzje — wkrótce w Sprincie 2" disabled>
      <svg class="icon size-5" aria-hidden="true"><use href="#icon-star"/></svg>Moje recenzje
    </button>
  </nav>

  <?php if (!empty($afterFooterHtml) && is_string($afterFooterHtml)): ?>
    <?= $afterFooterHtml ?>
  <?php endif; ?>
</body>
</html>
