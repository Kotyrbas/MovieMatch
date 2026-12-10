<?php
declare(strict_types=1);

$activeNav = $activeNav ?? 'home';
$catalogHref = $catalogHref ?? 'movies.php';
$catalogFilterHref = $catalogFilterHref ?? 'movies.php#filters';
$navPrefix = match ($activeNav) {
    'movie' => 'movie',
    'movies' => 'catalog',
    'ranking' => 'ranking',
    'reviews' => 'reviews',
    'groups' => 'groups',
    'friends' => 'friends',
    default => 'app',
};
$moviesAriaCurrent = $activeNav === 'movies' ? 'page' : ($activeNav === 'movie' ? 'location' : '');
$isCatalogFilterDialogPage = $activeNav === 'movies';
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
    <a href="groups.php" class="mobile-link"<?= $activeNav === 'groups' ? ' aria-current="page"' : '' ?>>
      <svg class="icon" aria-hidden="true"><use href="#icon-group"/></svg>Grupy
    </a>
    <button
      type="button"
      class="mobile-link"
      popovertarget="<?= e($navPrefix) ?>-more"
      <?= $activeNav === 'friends' ? 'aria-current="location"' : '' ?>
    >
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
    <?php if ($isCatalogFilterDialogPage): ?>
      <button type="button" class="panel-action" aria-haspopup="dialog" aria-controls="catalog-filter-dialog" data-open-filters>
        <svg class="icon size-5" aria-hidden="true"><use href="#icon-categories"/></svg>Kategorie
      </button>
    <?php else: ?>
      <a href="<?= e($catalogFilterHref) ?>" class="panel-action">
        <svg class="icon size-5" aria-hidden="true"><use href="#icon-categories"/></svg>Kategorie
      </a>
    <?php endif; ?>
  </nav>

  <nav id="<?= e($navPrefix) ?>-more" popover aria-label="Więcej" class="app-menu-panel app-mobile-panel">
    <a href="friends.php" class="panel-action"<?= $activeNav === 'friends' ? ' aria-current="page"' : '' ?>>
      <svg class="icon size-5" aria-hidden="true"><use href="#icon-user-plus"/></svg>Znajomi
    </a>
  </nav>

  <?php if (!empty($afterFooterHtml) && is_string($afterFooterHtml)): ?>
    <?= $afterFooterHtml ?>
  <?php endif; ?>
</body>
</html>
