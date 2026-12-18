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
    'game' => 'game',
    'ranking' => 'ranking',
    'reviews' => 'reviews',
    'groups' => 'groups',
    'friends' => 'friends',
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
<html lang="pl" class="app-viewport">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
  <meta name="theme-color" content="#101116">
  <title><?= e($pageTitle) ?></title>
  <script src="<?= e(asset_url('js/browser-settings-init.js')) ?>"></script>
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
  <?php endif; ?>
  <?php foreach ($extraScripts as $scriptPath): ?>
    <script src="<?= e(asset_url($scriptPath)) ?>" defer></script>
  <?php endforeach; ?>
</head>
<body class="page-shell app-layout"<?= $activeSeasonalEvent !== null ? ' data-seasonal-event="' . e($activeSeasonalEvent) . '"' : '' ?>>
  <?php require __DIR__ . '/icons.php'; ?>

  <a href="#<?= e($mainId) ?>" class="sr-only z-50 rounded-xl bg-accent px-4 py-3 font-semibold text-on-accent focus:not-sr-only focus:fixed focus:top-3 focus:left-3">Przejdź do treści</a>

  <header id="start" class="app-header">
    <div class="app-header-brand">
      <a href="index.php" aria-label="MovieMatch — strona główna" class="brand-link">
        <span class="brand-icon-wrap">
          <svg class="brand-icon" aria-hidden="true"><use href="#icon-play"/></svg>
          <?= render_brand_event_accessory($activeSeasonalEvent) ?>
        </span>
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

    <div class="app-header-actions">
      <?= render_seasonal_toggle_button($activeSeasonalEvent) ?>
      <?php if ($user !== null): ?>
        <button
          type="button"
          popovertarget="<?= e($navPrefix) ?>-notifications"
          aria-label="<?= $notifTotalCount > 0 ? e('Powiadomienia (' . $notifTotalCount . ' nowe)') : 'Powiadomienia' ?>"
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
        aria-label="<?= $user !== null ? e('Profil: ' . $user['username']) : 'Profil' ?>"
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
        aria-label="Powiadomienia"
        class="app-menu-panel app-notif-popover app-notif-pointer"
        data-notif-popover
      >
        <div class="flex items-center justify-between gap-2 border-b border-line px-3 py-2">
          <p class="text-sm font-bold text-ink">Powiadomienia</p>
          <span class="rounded-full bg-match px-2 py-0.5 text-xs font-bold text-page" data-notif-badge<?= $notifTotalCount <= 0 ? ' hidden' : '' ?>>
            <?= e($notifTotalCount > 9 ? '9+' : (string) $notifTotalCount) ?>
          </span>
        </div>

        <p class="px-3 pt-2 text-xs empty:hidden" role="status" data-notif-status></p>

        <div class="max-h-[min(24rem,60dvh)] overflow-y-auto p-2">
          <p class="px-2 py-4 text-center text-sm text-muted" data-notif-empty<?= $notifTotalCount > 0 ? ' hidden' : '' ?>>
            Brak nowych powiadomień.
          </p>
          <ul class="grid gap-2" data-notif-list<?= $notifTotalCount <= 0 ? ' hidden' : '' ?>>
            <?php foreach ($notificationsData['items'] as $notif): ?>
              <li class="rounded-xl border border-line bg-raised/70 p-3">
                <p class="text-xs font-semibold text-accent"><?= e((string) $notif['title']) ?></p>
                <p class="mt-0.5 text-sm leading-5 text-ink wrap-anywhere"><?= e((string) $notif['description']) ?></p>
                <div class="mt-2.5 flex flex-wrap gap-2">
                  <a href="<?= e((string) $notif['href']) ?>" class="action action-outline min-h-9 px-3 text-xs">Zobacz</a>
                </div>
              </li>
            <?php endforeach; ?>
          </ul>
        </div>

        <div class="grid grid-cols-2 gap-1.5 border-t border-line pt-2">
          <a href="friends.php" class="panel-action justify-center text-xs">Znajomi</a>
          <a href="groups.php" class="panel-action justify-center text-xs">Grupy</a>
        </div>
      </nav>
      <script id="app-notifications-config" type="application/json"><?= $notificationsConfigJson !== false ? $notificationsConfigJson : '{}' ?></script>
    <?php endif; ?>

    <nav id="<?= e($navPrefix) ?>-profile" popover aria-label="Menu profilu" class="app-menu-panel app-profile-popover app-profile-pointer">
      <div class="max-h-[calc(100dvh-8rem)] overflow-y-auto overscroll-contain rounded-[inherit] p-2">
        <?php if ($user !== null): ?>
          <div class="border-b border-line px-3 py-2">
            <p class="text-xs text-muted">Zalogowano jako</p>
            <p class="font-semibold text-ink wrap-anywhere"><?= e($user['username']) ?></p>
          </div>
          <div class="pt-1">
            <a href="profile.php" class="panel-action">Mój profil</a>
            <a href="edit_profile.php" class="panel-action">Edytuj profil</a>
            <a href="recommendations.php" class="panel-action"<?= $activeNav === 'recommendations' ? ' aria-current="page"' : '' ?>>Polecane dla Ciebie</a>
            <a href="my_reviews.php" class="panel-action"<?= $activeNav === 'reviews' ? ' aria-current="page"' : '' ?>>Moje recenzje</a>
            <a href="ranking.php" class="panel-action"<?= $activeNav === 'ranking' ? ' aria-current="page"' : '' ?>>Ranking ocen</a>
            <a href="groups.php" class="panel-action"<?= $activeNav === 'groups' ? ' aria-current="page"' : '' ?>>Grupy i lobby</a>
            <a href="friends.php" class="panel-action"<?= $activeNav === 'friends' ? ' aria-current="page"' : '' ?>>Znajomi</a>
            <a href="movies.php" class="panel-action"<?= $activeNav === 'movies' ? ' aria-current="page"' : '' ?>>Katalog filmów</a>
            <a href="account.php" class="panel-action"<?= $activeNav === 'account' ? ' aria-current="page"' : '' ?>>Ustawienia konta</a>
            <button type="button" data-open-browser-settings class="panel-action">Ustawienia przeglądarki</button>
            <form action="logout.php" method="post" class="mt-1 border-t border-line pt-1">
              <?= csrf_field() ?>
              <button type="submit" class="panel-action">Wyloguj się</button>
            </form>
          </div>
        <?php else: ?>
          <a href="login.php" class="panel-action">Zaloguj się</a>
          <a href="register.php" class="panel-action">Zarejestruj się</a>
          <button type="button" data-open-browser-settings class="panel-action mt-1 border-t border-line pt-1">Ustawienia przeglądarki</button>
        <?php endif; ?>
      </div>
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
          <a href="gra.php" class="side-link"<?= $activeNav === 'game' ? ' aria-current="page"' : '' ?>>
            <svg class="icon" aria-hidden="true"><use href="#icon-game"/></svg>Film dnia
          </a>
        </li>
        <li>
          <a href="groups.php" class="side-link"<?= $activeNav === 'groups' ? ' aria-current="page"' : '' ?>>
            <svg class="icon" aria-hidden="true"><use href="#icon-group"/></svg>
            <span class="flex-1">Grupy</span>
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
            <span class="flex-1">Znajomi</span>
            <?php if ($user !== null): ?>
              <span class="rounded-full bg-match px-2 py-0.5 text-xs font-bold text-page" data-nav-friends-badge<?= $notifFriendsCount <= 0 ? ' hidden' : '' ?>>
                <?= e($notifFriendsCount > 9 ? '9+' : (string) $notifFriendsCount) ?>
              </span>
            <?php endif; ?>
          </a>
        </li>
        <li class="mt-3 border-t border-line/60 pt-3">
          <button type="button" data-open-browser-settings class="side-link text-sm text-muted">
            <svg class="icon" aria-hidden="true"><use href="#icon-settings"/></svg>Ustawienia przeglądarki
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
