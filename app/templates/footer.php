<?php
declare(strict_types=1);

$activeNav = $activeNav ?? 'home';
$catalogHref = $catalogHref ?? 'movies.php';
$user = $user ?? current_user();
$navPrefix = match ($activeNav) {
    'recommendations' => 'recommendations',
    'movie' => 'movie',
    'movies' => 'catalog',
    'watchlist' => 'watchlist',
    'game' => 'game',
    'reviews' => 'reviews',
    'groups' => 'groups',
    'friends' => 'friends',
    'profile' => 'profile',
    'account' => 'account',
    default => 'app',
};
$moviesAriaCurrent = $activeNav === 'movies' ? 'page' : ($activeNav === 'movie' ? 'location' : '');
$discoverAriaCurrent = ($activeNav === 'recommendations' || $activeNav === 'game' || $activeNav === 'watchlist') ? 'location' : $moviesAriaCurrent;
$moreAriaCurrent = ($activeNav === 'account' || $activeNav === 'profile' || $activeNav === 'reviews') ? 'location' : '';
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
    <?php if ($user !== null): ?>
      <a href="watchlist.php" class="panel-action"<?= $activeNav === 'watchlist' ? ' aria-current="page"' : '' ?>>
        <svg class="icon size-5" aria-hidden="true"><use href="#icon-bookmark"/></svg>Do obejrzenia
      </a>
    <?php endif; ?>
    <a href="gra.php" class="panel-action"<?= $activeNav === 'game' ? ' aria-current="page"' : '' ?>>
      <svg class="icon size-5" aria-hidden="true"><use href="#icon-game"/></svg>Film dnia
    </a>
  </nav>

  <nav id="<?= e($navPrefix) ?>-more" popover aria-label="Więcej" class="app-menu-panel app-mobile-panel">
    <a href="friends.php" class="panel-action"<?= $activeNav === 'friends' ? ' aria-current="page"' : '' ?>>
      <svg class="icon size-5" aria-hidden="true"><use href="#icon-user-plus"/></svg>
      <span class="flex-1">Znajomi</span>
      <?php if ($user !== null): ?>
        <span class="rounded-full bg-match px-2 py-0.5 text-xs font-bold text-page" data-nav-friends-badge<?= ($notifFriendsCount ?? 0) <= 0 ? ' hidden' : '' ?>>
          <?= e(($notifFriendsCount ?? 0) > 9 ? '9+' : (string) ($notifFriendsCount ?? 0)) ?>
        </span>
      <?php endif; ?>
    </a>
    <?php if ($user !== null): ?>
      <a href="account.php" class="panel-action"<?= $activeNav === 'account' ? ' aria-current="page"' : '' ?>>
        <svg class="icon size-5" aria-hidden="true"><use href="#icon-settings"/></svg>Ustawienia konta
      </a>
    <?php endif; ?>
    <button type="button" data-open-browser-settings class="panel-action">
      <svg class="icon size-5" aria-hidden="true"><use href="#icon-settings"/></svg>Ustawienia przeglądarki
    </button>
    <button type="button" data-open-cookie-settings class="panel-action">
      <svg class="icon size-5" aria-hidden="true"><use href="#icon-filters"/></svg>Ustawienia cookies
    </button>
  </nav>

  <?php if (!empty($afterFooterHtml) && is_string($afterFooterHtml)): ?>
    <?= $afterFooterHtml ?>
  <?php endif; ?>
  <?php
  require_once __DIR__ . '/browser_settings_dialog.php';
  echo render_browser_settings_dialog();
  ?>
  <?php if (function_exists('render_cookie_consent_ui')): ?>
    <?= render_cookie_consent_ui() ?>
  <?php endif; ?>
  <?php if (function_exists('render_seasonal_header_garland') && !empty($activeSeasonalEvent)): ?>
    <?= render_seasonal_header_garland($activeSeasonalEvent) ?>
    <?= render_seasonal_snow_layer($activeSeasonalEvent) ?>
  <?php endif; ?>
</body>
</html>
