<?php
declare(strict_types=1);

$activeNav = $activeNav ?? 'home';
$catalogHref = $catalogHref ?? 'movies.php';
$user = $user ?? current_user();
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
$moviesAriaCurrent = $activeNav === 'movies' ? 'page' : ($activeNav === 'movie' ? 'location' : '');
$discoverAriaCurrent = ($activeNav === 'recommendations' || $activeNav === 'game') ? 'location' : $moviesAriaCurrent;
$moreAriaCurrent = ($activeNav === 'ranking' || $activeNav === 'account') ? 'location' : '';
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
      <?= $discoverAriaCurrent !== '' ? 'aria-current="' . e($discoverAriaCurrent) . '"' : '' ?>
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
      <?= $moreAriaCurrent !== '' ? 'aria-current="' . e($moreAriaCurrent) . '"' : ($activeNav === 'friends' ? 'aria-current="location"' : '') ?>
    >
      <svg class="icon" aria-hidden="true"><use href="#icon-more"/></svg>Więcej
    </button>
  </nav>

  <nav id="<?= e($navPrefix) ?>-discover" popover aria-label="Odkrywaj" class="app-menu-panel app-mobile-panel">
    <a href="recommendations.php" class="panel-action"<?= $activeNav === 'recommendations' ? ' aria-current="page"' : '' ?>>
      <svg class="icon size-5" aria-hidden="true"><use href="#icon-sparkles"/></svg>Polecane
    </a>
    <a href="<?= e($catalogHref) ?>" class="panel-action"<?= $moviesAriaCurrent !== '' ? ' aria-current="' . e($moviesAriaCurrent) . '"' : '' ?>>
      <svg class="icon size-5" aria-hidden="true"><use href="#icon-film"/></svg>Filmy
    </a>
    <a href="gra.php" class="panel-action"<?= $activeNav === 'game' ? ' aria-current="page"' : '' ?>>
      <svg class="icon size-5" aria-hidden="true"><use href="#icon-game"/></svg>Film dnia
    </a>
    <button type="button" class="panel-action" aria-label="Seriale — niedostępne" disabled>
      <svg class="icon size-5" aria-hidden="true"><use href="#icon-series"/></svg>Seriale
    </button>
  </nav>

  <nav id="<?= e($navPrefix) ?>-more" popover aria-label="Więcej" class="app-menu-panel app-mobile-panel">
    <a href="friends.php" class="panel-action"<?= $activeNav === 'friends' ? ' aria-current="page"' : '' ?>>
      <svg class="icon size-5" aria-hidden="true"><use href="#icon-user-plus"/></svg>Znajomi
    </a>
    <?php if ($user !== null): ?>
      <a href="account.php" class="panel-action"<?= $activeNav === 'account' ? ' aria-current="page"' : '' ?>>
        <svg class="icon size-5" aria-hidden="true"><use href="#icon-settings"/></svg>Ustawienia konta
      </a>
    <?php endif; ?>
    <button type="button" data-open-cookie-settings class="panel-action">
      <svg class="icon size-5" aria-hidden="true"><use href="#icon-settings"/></svg>Ustawienia cookies
    </button>
  </nav>

  <?php if (!empty($afterFooterHtml) && is_string($afterFooterHtml)): ?>
    <?= $afterFooterHtml ?>
  <?php endif; ?>
  <?php if (function_exists('render_cookie_consent_ui')): ?>
    <?= render_cookie_consent_ui() ?>
  <?php endif; ?>
</body>
</html>
