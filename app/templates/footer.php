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

  <nav aria-label="<?= e(tr('Nawigacja główna', 'Main navigation')) ?>" class="app-mobile-bar">
    <a href="index.php" class="mobile-link"<?= $activeNav === 'home' ? ' aria-current="page"' : '' ?>>
      <svg class="icon" aria-hidden="true"><use href="#icon-home"/></svg><?= e(tr('Start', 'Home')) ?>
    </a>
    <button
      type="button"
      class="mobile-link"
      popovertarget="<?= e($navPrefix) ?>-discover"
      <?= $discoverAriaCurrent !== '' ? 'aria-current="' . e($discoverAriaCurrent) . '"' : '' ?>
    >
      <svg class="icon" aria-hidden="true"><use href="#icon-search"/></svg><?= e(tr('Odkrywaj', 'Discover')) ?>
    </button>
    <a href="groups.php" class="mobile-link"<?= $activeNav === 'groups' ? ' aria-current="page"' : '' ?>>
      <svg class="icon" aria-hidden="true"><use href="#icon-group"/></svg><?= e(tr('Grupy', 'Groups')) ?>
    </a>
    <button
      type="button"
      class="mobile-link"
      popovertarget="<?= e($navPrefix) ?>-more"
      <?= $moreAriaCurrent !== '' ? 'aria-current="' . e($moreAriaCurrent) . '"' : ($activeNav === 'friends' ? 'aria-current="location"' : '') ?>
    >
      <svg class="icon" aria-hidden="true"><use href="#icon-more"/></svg><?= e(tr('Więcej', 'More')) ?>
    </button>
  </nav>

  <nav id="<?= e($navPrefix) ?>-discover" popover aria-label="<?= e(tr('Odkrywaj', 'Discover')) ?>" class="app-menu-panel app-mobile-panel">
    <a href="recommendations.php" class="panel-action"<?= $activeNav === 'recommendations' ? ' aria-current="page"' : '' ?>>
      <svg class="icon size-5" aria-hidden="true"><use href="#icon-sparkles"/></svg><?= e(tr('Polecane', 'For you')) ?>
    </a>
    <a href="<?= e($catalogHref) ?>" class="panel-action"<?= $moviesAriaCurrent !== '' ? ' aria-current="' . e($moviesAriaCurrent) . '"' : '' ?>>
      <svg class="icon size-5" aria-hidden="true"><use href="#icon-film"/></svg><?= e(tr('Filmy', 'Movies')) ?>
    </a>
    <?php if ($user !== null): ?>
      <a href="watchlist.php" class="panel-action"<?= $activeNav === 'watchlist' ? ' aria-current="page"' : '' ?>>
        <svg class="icon size-5" aria-hidden="true"><use href="#icon-bookmark"/></svg><?= e(tr('Do obejrzenia', 'Watchlist')) ?>
      </a>
    <?php endif; ?>
    <a href="gra.php" class="panel-action"<?= $activeNav === 'game' ? ' aria-current="page"' : '' ?>>
      <svg class="icon size-5" aria-hidden="true"><use href="#icon-game"/></svg><?= e(tr('Film dnia', 'Daily movie')) ?>
    </a>
  </nav>

  <nav id="<?= e($navPrefix) ?>-more" popover aria-label="<?= e(tr('Więcej', 'More')) ?>" class="app-menu-panel app-mobile-panel">
    <a href="friends.php" class="panel-action"<?= $activeNav === 'friends' ? ' aria-current="page"' : '' ?>>
      <svg class="icon size-5" aria-hidden="true"><use href="#icon-user-plus"/></svg>
      <span class="flex-1"><?= e(tr('Znajomi', 'Friends')) ?></span>
      <?php if ($user !== null): ?>
        <span class="rounded-full bg-match px-2 py-0.5 text-xs font-bold text-page" data-nav-friends-badge<?= ($notifFriendsCount ?? 0) <= 0 ? ' hidden' : '' ?>>
          <?= e(($notifFriendsCount ?? 0) > 9 ? '9+' : (string) ($notifFriendsCount ?? 0)) ?>
        </span>
      <?php endif; ?>
    </a>
    <?php if ($user !== null): ?>
      <a href="account.php" class="panel-action"<?= $activeNav === 'account' ? ' aria-current="page"' : '' ?>>
        <svg class="icon size-5" aria-hidden="true"><use href="#icon-settings"/></svg><?= e(tr('Ustawienia konta', 'Account settings')) ?>
      </a>
    <?php endif; ?>
    <button type="button" data-open-browser-settings class="panel-action">
      <svg class="icon size-5" aria-hidden="true"><use href="#icon-settings"/></svg><?= e(tr('Ustawienia przeglądarki', 'Browser settings')) ?>
    </button>
    <button type="button" data-open-cookie-settings class="panel-action">
      <svg class="icon size-5" aria-hidden="true"><use href="#icon-filters"/></svg><?= e(tr('Ustawienia cookies', 'Cookie settings')) ?>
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
