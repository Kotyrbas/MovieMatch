<?php
declare(strict_types=1);

/**
 * Wspólny nagłówek aplikacji (mobile-first + sidebar desktop >= 1024px).
 *
 * Oczekiwane zmienne przed dołączeniem:
 * - string $pageTitle          (wymagane)
 * - string $activeNav          ('home' | 'recommendations' | 'movies' | 'movie' | 'watchlist' | 'game' | 'reviews' | 'groups' | 'friends' | 'profile' | 'account')
 * - string $searchQuery        (opcjonalne, domyślnie '')
 * - list<int> $searchGenreIds  (opcjonalne, aktywne gatunki przekazywane w wyszukiwarce)
 * - bool $searchOnlyUnrated    (opcjonalne, zachowanie filtra nieocenionych filmów w wyszukiwarce)
 * - string $catalogHref        (opcjonalne, domyślnie 'movies.php')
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
$mainId = $mainId ?? 'main-content';
$mainAttrs = $mainAttrs ?? '';
$extraScripts = $extraScripts ?? [];
$user = current_user();

$notificationsData = [
    'total_count' => 0,
    'friend_requests_count' => 0,
    'group_invitations_count' => 0,
    'group_member_requests_count' => 0,
    'items' => [],
];
if ($user !== null) {
    try {
        require_once __DIR__ . '/../config/notifications_repository.php';
        $notifPdo = get_db();
        $notificationsData = fetch_user_notifications($notifPdo, $user['id']);
    } catch (Throwable $notifException) {
        error_log('MovieMatch header.php notifications error: ' . $notifException->getMessage());
    }
}
$notifTotalCount = (int) $notificationsData['total_count'];
$notifFriendsCount = (int) $notificationsData['friend_requests_count'];
$notifGroupsCount = (int) $notificationsData['group_invitations_count'] + (int) $notificationsData['group_member_requests_count'];

$headerAvatarUrl = null;
if ($user !== null) {
    try {
        require_once __DIR__ . '/../config/profile_repository.php';
        $avatarMap = fetch_avatar_urls_for_users(get_db(), [$user['id']]);
        $headerAvatarUrl = $avatarMap[$user['id']] ?? null;
    } catch (Throwable $avatarException) {
        error_log('MovieMatch header.php avatar error: ' . $avatarException->getMessage());
    }
}

$notificationsConfigJson = $user !== null ? json_encode(
    [
        'csrfToken' => csrf_token(),
        'initialData' => $notificationsData,
    ],
    JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP
) : null;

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

require_once __DIR__ . '/../config/cookies.php';
require_once __DIR__ . '/../config/seasonal_events.php';
$activeSeasonalEvent = get_active_seasonal_event();
track_user_activity_cookie(
    $activeNav,
    $searchQuery !== '' ? $searchQuery : null,
    isset($cookieTrackedMovieId) && is_int($cookieTrackedMovieId) ? $cookieTrackedMovieId : null,
    isset($cookieTrackedGenres) && is_array($cookieTrackedGenres) ? $cookieTrackedGenres : null,
    isset($cookieTrackedOnlyUnrated) && is_bool($cookieTrackedOnlyUnrated) ? $cookieTrackedOnlyUnrated : null
);
?>
<!doctype html>
<html lang="<?= e(current_lang()) ?>" class="app-viewport">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
  <meta name="theme-color" content="#101116">
  <?php if ($user !== null): ?>
    <meta name="csrf-token" content="<?= e(csrf_token()) ?>">
  <?php endif; ?>
  <title><?= e($pageTitle) ?></title>
  <link rel="icon" type="image/svg+xml" href="<?= e(asset_url('assets/favicon.svg')) ?>">
  <script src="<?= e(asset_url('js/browser-settings-init.js')) ?>"></script>
  <script src="<?= e(asset_url('js/i18n.js')) ?>"></script>
  <link rel="stylesheet" href="<?= e(asset_url('css/output.css')) ?>">
  <script src="<?= e(asset_url('js/catalog-navigation.js')) ?>" defer></script>
  <script src="<?= e(asset_url('js/movie-posters.js')) ?>" defer></script>
  <script src="<?= e(asset_url('js/movie-search.js')) ?>" defer></script>
  <script src="<?= e(asset_url('js/cookies-consent.js')) ?>" defer></script>
  <script src="<?= e(asset_url('js/browser-settings.js')) ?>" defer></script>
  <?php if ($activeSeasonalEvent !== null): ?>
    <script src="<?= e(asset_url('js/seasonal-effects.js')) ?>" defer></script>
  <?php endif; ?>
  <?php if ($user !== null): ?>
    <script src="<?= e(asset_url('js/notifications.js')) ?>" defer></script>
    <script src="<?= e(asset_url('js/watchlist-toggle.js')) ?>" defer></script>
  <?php endif; ?>
  <?php foreach ($extraScripts as $scriptPath): ?>
    <script src="<?= e(asset_url($scriptPath)) ?>" defer></script>
  <?php endforeach; ?>
</head>
<body class="page-shell app-layout"<?= $activeSeasonalEvent !== null ? ' data-seasonal-event="' . e($activeSeasonalEvent) . '"' : '' ?>>
  <?php require __DIR__ . '/icons.php'; ?>

  <a href="#<?= e($mainId) ?>" class="sr-only z-50 rounded-xl bg-accent px-4 py-3 font-semibold text-on-accent focus:not-sr-only focus:fixed focus:top-3 focus:left-3"><?= e(tr('Przejdź do treści', 'Skip to content')) ?></a>

  <header id="start" class="app-header">
    <div class="app-header-brand">
      <a href="index.php" aria-label="<?= e(tr('MovieMatch — strona główna', 'MovieMatch — Home')) ?>" class="brand-link">
        <span class="brand-icon-wrap">
          <svg class="brand-icon" aria-hidden="true"><use href="#icon-play"/></svg>
          <?= render_brand_event_accessory($activeSeasonalEvent) ?>
        </span>
        <span class="brand-name">MovieMatch</span>
      </a>
    </div>

    <form id="<?= e($navPrefix) ?>-search" action="movies.php" method="get" role="search" class="app-search" data-movie-search>
      <label for="<?= e($navPrefix) ?>-query" class="sr-only"><?= e(tr('Szukaj filmów po tytule', 'Search movies by title')) ?></label>
      <button type="submit" aria-label="<?= e(tr('Szukaj', 'Search')) ?>">
        <svg class="icon" aria-hidden="true"><use href="#icon-search"/></svg>
      </button>
      <input
        id="<?= e($navPrefix) ?>-query"
        name="q"
        type="search"
        maxlength="120"
        autocomplete="off"
        value="<?= e($searchQuery) ?>"
        placeholder="<?= e(tr('Szukaj filmów po tytule', 'Search movies by title')) ?>"
      >
      <?php foreach ($searchGenreIds as $searchGenreId): ?>
        <input type="hidden" name="genres[]" value="<?= e((string) (int) $searchGenreId) ?>">
      <?php endforeach; ?>
      <?php if ($searchOnlyUnrated && $user !== null): ?>
        <input type="hidden" name="unrated" value="1">
      <?php endif; ?>
    </form>

    <div class="app-header-actions">
      <div class="app-lang-switch" role="group" aria-label="<?= e(tr('Wybór języka', 'Language selector')) ?>">
        <a
          href="<?= e(build_language_switch_url('pl')) ?>"
          data-lang-switch="pl"
          aria-current="<?= !is_english() ? 'true' : 'false' ?>"
          class="app-lang-btn"
        >PL</a>
        <a
          href="<?= e(build_language_switch_url('en')) ?>"
          data-lang-switch="en"
          aria-current="<?= is_english() ? 'true' : 'false' ?>"
          class="app-lang-btn"
        >EN</a>
      </div>
      <?= render_seasonal_toggle_button($activeSeasonalEvent) ?>
      <?php if ($user !== null): ?>
        <button
          type="button"
          popovertarget="<?= e($navPrefix) ?>-notifications"
          aria-label="<?= $notifTotalCount > 0 ? e(tr('Powiadomienia (:count nowe)', 'Notifications (:count new)', ['count' => $notifTotalCount])) : e(tr('Powiadomienia', 'Notifications')) ?>"
          class="app-notif-trigger"
          data-notif-trigger
        >
          <svg class="icon" aria-hidden="true"><use href="#icon-bell"/></svg>
          <span class="app-notif-badge" data-notif-badge<?= $notifTotalCount <= 0 ? ' hidden' : '' ?>>
            <?= e($notifTotalCount > 9 ? '9+' : (string) $notifTotalCount) ?>
          </span>
        </button>
      <?php endif; ?>

      <button
        type="button"
        popovertarget="<?= e($navPrefix) ?>-profile"
        aria-label="<?= $user !== null ? e(tr('Profil: :name', 'Profile: :name', ['name' => $user['username']])) : e(tr('Profil', 'Profile')) ?>"
        class="app-profile-trigger overflow-hidden"
      >
        <?php if ($headerAvatarUrl !== null): ?>
          <img src="<?= e($headerAvatarUrl) ?>" alt="" width="40" height="40" class="size-full rounded-full object-cover">
        <?php else: ?>
          <svg class="icon" aria-hidden="true"><use href="#icon-profile"/></svg>
        <?php endif; ?>
      </button>
    </div>

    <?php if ($user !== null): ?>
      <nav
        id="<?= e($navPrefix) ?>-notifications"
        popover
        aria-label="<?= e(tr('Powiadomienia', 'Notifications')) ?>"
        class="app-menu-panel app-notif-popover app-notif-pointer"
        data-notif-popover
      >
        <div class="flex items-center justify-between gap-2 border-b border-line px-3 py-2">
          <p class="text-sm font-bold text-ink"><?= e(tr('Powiadomienia', 'Notifications')) ?></p>
          <span class="rounded-full bg-match px-2 py-0.5 text-xs font-bold text-page" data-notif-badge<?= $notifTotalCount <= 0 ? ' hidden' : '' ?>>
            <?= e($notifTotalCount > 9 ? '9+' : (string) $notifTotalCount) ?>
          </span>
        </div>

        <p class="px-3 pt-2 text-xs empty:hidden" role="status" data-notif-status></p>

        <div class="max-h-[min(24rem,60dvh)] overflow-y-auto p-2">
          <p class="px-2 py-4 text-center text-sm text-muted" data-notif-empty<?= $notifTotalCount > 0 ? ' hidden' : '' ?>>
            <?= e(tr('Brak nowych powiadomień.', 'No new notifications.')) ?>
          </p>
          <ul class="grid gap-2" data-notif-list<?= $notifTotalCount <= 0 ? ' hidden' : '' ?>>
            <?php foreach ($notificationsData['items'] as $notif): ?>
              <li class="rounded-xl border border-line bg-raised/70 p-3">
                <p class="text-xs font-semibold text-accent"><?= e((string) $notif['title']) ?></p>
                <p class="mt-0.5 text-sm leading-5 text-ink wrap-anywhere"><?= e((string) $notif['description']) ?></p>
                <div class="mt-2.5 flex flex-wrap gap-2">
                  <a href="<?= e((string) $notif['href']) ?>" class="action action-outline min-h-9 px-3 text-xs"><?= e(tr('Zobacz', 'View')) ?></a>
                </div>
              </li>
            <?php endforeach; ?>
          </ul>
        </div>

        <div class="grid grid-cols-2 gap-1.5 border-t border-line pt-2">
          <a href="friends.php" class="panel-action justify-center text-xs"><?= e(tr('Znajomi', 'Friends')) ?></a>
          <a href="groups.php" class="panel-action justify-center text-xs"><?= e(tr('Grupy', 'Groups')) ?></a>
        </div>
      </nav>
      <script id="app-notifications-config" type="application/json"><?= $notificationsConfigJson !== false ? $notificationsConfigJson : '{}' ?></script>
    <?php endif; ?>

    <nav id="<?= e($navPrefix) ?>-profile" popover aria-label="<?= e(tr('Menu profilu', 'Profile menu')) ?>" class="app-menu-panel app-profile-popover app-profile-pointer">
      <div class="max-h-[calc(100dvh-8rem)] overflow-y-auto overscroll-contain rounded-[inherit] p-2">
        <?php if ($user !== null): ?>
          <div class="border-b border-line px-3 py-2">
            <p class="text-xs text-muted"><?= e(tr('Zalogowano jako', 'Signed in as')) ?></p>
            <p class="font-semibold text-ink wrap-anywhere"><?= e($user['username']) ?></p>
          </div>
          <div class="pt-1">
            <a href="profile.php" class="panel-action"<?= $activeNav === 'profile' ? ' aria-current="page"' : '' ?>><?= e(tr('Mój profil', 'My profile')) ?></a>
            <a href="my_reviews.php" class="panel-action"<?= $activeNav === 'reviews' ? ' aria-current="page"' : '' ?>><?= e(tr('Moje recenzje', 'My reviews')) ?></a>
            <form action="logout.php" method="post" class="mt-1 border-t border-line pt-1">
              <?= csrf_field() ?>
              <button type="submit" class="panel-action"><?= e(tr('Wyloguj się', 'Sign out')) ?></button>
            </form>
          </div>
        <?php else: ?>
          <a href="login.php" class="panel-action"><?= e(tr('Zaloguj się', 'Sign in')) ?></a>
          <a href="register.php" class="panel-action"><?= e(tr('Zarejestruj się', 'Sign up')) ?></a>
        <?php endif; ?>
      </div>
    </nav>
  </header>

  <aside class="app-sidebar">
    <nav aria-label="<?= e(tr('Nawigacja główna', 'Main navigation')) ?>">
      <ul>
        <li>
          <a href="index.php" class="side-link"<?= $activeNav === 'home' ? ' aria-current="page"' : '' ?>>
            <svg class="icon" aria-hidden="true"><use href="#icon-home"/></svg><?= e(tr('Start', 'Home')) ?>
          </a>
        </li>
        <li>
          <a href="recommendations.php" class="side-link"<?= $activeNav === 'recommendations' ? ' aria-current="page"' : '' ?>>
            <svg class="icon" aria-hidden="true"><use href="#icon-sparkles"/></svg><?= e(tr('Polecane', 'For you')) ?>
          </a>
        </li>
        <li>
          <a href="<?= e($catalogHref) ?>" class="side-link"<?= $moviesAriaCurrent !== '' ? ' aria-current="' . e($moviesAriaCurrent) . '"' : '' ?>>
            <svg class="icon" aria-hidden="true"><use href="#icon-film"/></svg><?= e(tr('Filmy', 'Movies')) ?>
          </a>
        </li>
        <?php if ($user !== null): ?>
          <li>
            <a href="watchlist.php" class="side-link"<?= $activeNav === 'watchlist' ? ' aria-current="page"' : '' ?>>
              <svg class="icon" aria-hidden="true"><use href="#icon-bookmark"/></svg><?= e(tr('Do obejrzenia', 'Watchlist')) ?>
            </a>
          </li>
        <?php endif; ?>
        <li>
          <a href="gra.php" class="side-link"<?= $activeNav === 'game' ? ' aria-current="page"' : '' ?>>
            <svg class="icon" aria-hidden="true"><use href="#icon-game"/></svg><?= e(tr('Film dnia', 'Daily movie')) ?>
          </a>
        </li>
        <li>
          <a href="groups.php" class="side-link"<?= $activeNav === 'groups' ? ' aria-current="page"' : '' ?>>
            <svg class="icon" aria-hidden="true"><use href="#icon-group"/></svg>
            <span class="flex-1"><?= e(tr('Grupy', 'Groups')) ?></span>
            <?php if ($user !== null): ?>
              <span class="rounded-full bg-match px-2 py-0.5 text-xs font-bold text-page" data-nav-groups-badge<?= $notifGroupsCount <= 0 ? ' hidden' : '' ?>>
                <?= e($notifGroupsCount > 9 ? '9+' : (string) $notifGroupsCount) ?>
              </span>
            <?php endif; ?>
          </a>
        </li>
        <li>
          <a href="friends.php" class="side-link"<?= $activeNav === 'friends' ? ' aria-current="page"' : '' ?>>
            <svg class="icon" aria-hidden="true"><use href="#icon-user-plus"/></svg>
            <span class="flex-1"><?= e(tr('Znajomi', 'Friends')) ?></span>
            <?php if ($user !== null): ?>
              <span class="rounded-full bg-match px-2 py-0.5 text-xs font-bold text-page" data-nav-friends-badge<?= $notifFriendsCount <= 0 ? ' hidden' : '' ?>>
                <?= e($notifFriendsCount > 9 ? '9+' : (string) $notifFriendsCount) ?>
              </span>
            <?php endif; ?>
          </a>
        </li>
        <li class="mt-3 border-t border-line/60 pt-3">
          <button type="button" data-open-browser-settings class="side-link text-sm text-muted">
            <svg class="icon" aria-hidden="true"><use href="#icon-settings"/></svg><?= e(tr('Ustawienia przeglądarki', 'Browser settings')) ?>
          </button>
        </li>
        <li>
          <button type="button" data-open-cookie-settings class="side-link text-sm text-muted">
            <svg class="icon" aria-hidden="true"><use href="#icon-filters"/></svg>Cookies
          </button>
        </li>
      </ul>
    </nav>
  </aside>

  <main id="<?= e($mainId) ?>" tabindex="-1" class="app-main"<?= $mainAttrs !== '' ? ' ' . $mainAttrs : '' ?>>
