<?php
declare(strict_types=1);

require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/config/auth.php';
require_once __DIR__ . '/config/social_repository.php';

start_session();
$user = require_login('friends.php', false, tr('Zaloguj się, aby zarządzać znajomymi.', 'Sign in to manage friends.'));

$rawQuery = isset($_GET['q']) && is_string($_GET['q']) ? trim($_GET['q']) : '';
$overview = [
    'friends' => [],
    'incoming' => [],
    'outgoing' => [],
    'pending_incoming_count' => 0,
];
$searchResults = [];
$loadError = null;

try {
    $pdo = get_db();
    $overview = fetch_friends_overview($pdo, $user['id']);
    if ($rawQuery !== '') {
        $searchResults = search_users_for_friends($pdo, $user['id'], $rawQuery);
    }
} catch (PDOException $exception) {
    error_log('MovieMatch friends.php DB error: ' . $exception->getMessage());
    $loadError = tr('Nie udało się wczytać listy znajomych. Sprawdź, czy uruchomiono migrację 007.', 'Failed to load friends list. Check whether migration 007 has been run.');
}

$flashNotice = get_flash('friends_notice');
$flashError = get_flash('friends_error');

$friendsConfigJson = json_encode(
    [
        'csrfToken' => csrf_token(),
        'initialQuery' => $rawQuery,
        'initialResults' => $searchResults,
        'friends' => $overview['friends'],
        'incoming' => $overview['incoming'],
        'outgoing' => $overview['outgoing'],
    ],
    JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP
);

$pageTitle = tr('Znajomi — MovieMatch', 'Friends — MovieMatch');
$activeNav = 'friends';
$searchQuery = '';
$catalogHref = 'movies.php';
$mainId = 'friends-content';
$extraScripts = ['js/friends.js'];

require __DIR__ . '/templates/header.php';
?>
    <section aria-labelledby="friends-title" id="friends-root">
      <div class="grid min-w-0 items-center gap-3 lg:grid-cols-[minmax(0,1fr)_auto]">
        <div>
          <h1 id="friends-title" tabindex="-1" class="app-title"><?= e(tr('Znajomi', 'Friends')) ?></h1>
          <p class="mt-1.5 text-sm leading-5 text-muted lg:text-base">
            <?= e(tr('Dodawaj znajomych po nazwie użytkownika lub loginie (e-mail), aby łatwo zapraszać ich do grup i lobby.', 'Add friends by username or email (login) to easily invite them to groups and lobbies.')) ?>
          </p>
        </div>
        <a href="groups.php" class="action action-outline justify-self-start lg:justify-self-end">
          <svg class="icon size-5" aria-hidden="true"><use href="#icon-group"/></svg>
          <?= e(tr('Przejdź do grup', 'Go to groups')) ?>
        </a>
      </div>

      <p id="friends-notice" role="status" class="mt-4 text-sm text-match empty:sr-only"><?= e($flashNotice ?? '') ?></p>
      <p id="friends-error" role="alert" class="mt-2 text-sm text-error empty:sr-only"><?= e($flashError ?? $loadError ?? '') ?></p>

      <div class="mt-5 grid gap-5 lg:mt-7 lg:grid-cols-[minmax(0,1.05fr)_minmax(0,0.95fr)] lg:items-start">
        <!-- Lewa kolumna: Dodawanie i wyszukiwanie -->
        <div class="grid gap-5">
          <section aria-labelledby="add-friend-title" class="card-surface rounded-2xl p-4 sm:p-5 lg:p-6">
            <h2 id="add-friend-title" class="text-xl font-bold lg:text-2xl"><?= e(tr('Dodaj do znajomych', 'Add friend')) ?></h2>
            <p class="mt-1 text-sm text-muted">
              <?= e(tr('Wpisz nazwę użytkownika lub adres e-mail (login), aby wysłać zaproszenie albo wyszukać profil.', 'Enter a username or email address (login) to send a request or find a profile.')) ?>
            </p>

            <form id="friend-add-form" action="api/friends.php" method="post" class="mt-4 grid gap-3 sm:grid-cols-[minmax(0,1fr)_auto]">
              <?= csrf_field() ?>
              <input type="hidden" name="action" value="send_request">
              <input type="hidden" name="return_to" value="friends.php">
              <label for="friend-identifier-input" class="sr-only"><?= e(tr('Nazwa użytkownika lub login (e-mail)', 'Username or email (login)')) ?></label>
              <input
                id="friend-identifier-input"
                name="identifier"
                type="text"
                maxlength="255"
                autocomplete="off"
                autocapitalize="none"
                spellcheck="false"
                value="<?= e($rawQuery) ?>"
                placeholder="<?= e(tr('Nazwa użytkownika lub login (e-mail)', 'Username or email (login)')) ?>"
                class="auth-input"
                required
              >
              <button type="submit" class="action action-primary min-h-12 px-5">
                <svg class="icon size-5" aria-hidden="true"><use href="#icon-user-plus"/></svg>
                <?= e(tr('Dodaj', 'Add')) ?>
              </button>
            </form>

            <div id="friend-search-section" class="mt-4"<?= $searchResults === [] ? ' hidden' : '' ?>>
              <p class="text-xs font-semibold tracking-wide text-muted uppercase"><?= e(tr('Wyniki wyszukiwania', 'Search results')) ?></p>
              <ul id="friend-search-results" class="mt-2 grid gap-2">
                <?php foreach ($searchResults as $res): ?>
                  <li class="flex flex-wrap items-center justify-between gap-3 rounded-xl border border-line bg-raised/70 px-3.5 py-2.5">
                    <a href="<?= e('profile.php?u=' . rawurlencode((string) $res['username'])) ?>" class="flex min-w-0 items-center gap-2.5 hover:text-accent">
                      <svg class="icon size-5 text-accent" aria-hidden="true"><use href="#icon-profile"/></svg>
                      <span class="font-semibold wrap-anywhere hover:underline"><?= e($res['username']) ?></span>
                    </a>
                    <?php if ($res['relation_status'] === 'friends'): ?>
                      <span class="rounded-lg bg-selected px-3 py-1.5 text-xs font-semibold text-match"><?= e(tr('Znajomy', 'Friend')) ?></span>
                    <?php elseif ($res['relation_status'] === 'outgoing'): ?>
                      <span class="rounded-lg border border-line px-3 py-1.5 text-xs text-muted"><?= e(tr('Zaproszenie wysłane', 'Request sent')) ?></span>
                    <?php elseif ($res['relation_status'] === 'incoming'): ?>
                      <form action="api/friends.php" method="post">
                        <?= csrf_field() ?>
                        <input type="hidden" name="action" value="accept">
                        <input type="hidden" name="friendship_id" value="<?= e((string) $res['friendship_id']) ?>">
                        <button type="submit" class="action action-primary min-h-10 px-3.5 text-sm"><?= e(tr('Zaakceptuj', 'Accept')) ?></button>
                      </form>
                    <?php else: ?>
                      <form action="api/friends.php" method="post">
                        <?= csrf_field() ?>
                        <input type="hidden" name="action" value="send_request">
                        <input type="hidden" name="target_user_id" value="<?= e((string) $res['id']) ?>">
                        <button type="submit" class="action action-primary min-h-10 px-3.5 text-sm"><?= e(tr('Dodaj do znajomych', 'Add friend')) ?></button>
                      </form>
                    <?php endif; ?>
                  </li>
                <?php endforeach; ?>
              </ul>
            </div>
            <p id="friend-search-empty" class="mt-3 text-sm text-muted" hidden><?= e(tr('Brak pasujących użytkowników.', 'No matching users found.')) ?></p>
          </section>

          <section aria-labelledby="incoming-requests-title" class="card-surface rounded-2xl p-4 sm:p-5 lg:p-6">
            <div class="flex items-center justify-between gap-2">
              <h2 id="incoming-requests-title" class="text-xl font-bold lg:text-2xl"><?= e(tr('Zaproszenia', 'Requests')) ?></h2>
              <span id="incoming-count-badge" class="rounded-full bg-selected px-2.5 py-0.5 text-xs font-semibold text-focus"<?= $overview['incoming'] === [] ? ' hidden' : '' ?>>
                <?= e((string) count($overview['incoming'])) ?>
              </span>
            </div>

            <ul id="incoming-list" class="mt-3 grid gap-2.5"<?= $overview['incoming'] === [] ? ' hidden' : '' ?>>
              <?php foreach ($overview['incoming'] as $req): ?>
                <li class="flex flex-wrap items-center justify-between gap-3 rounded-xl border border-line bg-raised/70 p-3.5">
                  <a href="<?= e('profile.php?u=' . rawurlencode((string) $req['username'])) ?>" class="flex min-w-0 items-center gap-2.5 hover:text-accent">
                    <svg class="icon size-5 text-accent" aria-hidden="true"><use href="#icon-profile"/></svg>
                    <span class="font-semibold wrap-anywhere hover:underline"><?= e($req['username']) ?></span>
                  </a>
                  <div class="flex items-center gap-2">
                    <form action="api/friends.php" method="post">
                      <?= csrf_field() ?>
                      <input type="hidden" name="action" value="accept">
                      <input type="hidden" name="friendship_id" value="<?= e((string) $req['friendship_id']) ?>">
                      <button type="submit" class="action action-primary min-h-10 px-3.5 text-sm"><?= e(tr('Zaakceptuj', 'Accept')) ?></button>
                    </form>
                    <form action="api/friends.php" method="post">
                      <?= csrf_field() ?>
                      <input type="hidden" name="action" value="decline">
                      <input type="hidden" name="friendship_id" value="<?= e((string) $req['friendship_id']) ?>">
                      <button type="submit" class="action action-outline min-h-10 px-3.5 text-sm"><?= e(tr('Odrzuć', 'Decline')) ?></button>
                    </form>
                  </div>
                </li>
              <?php endforeach; ?>
            </ul>
            <p id="incoming-empty" class="mt-3 text-sm text-muted"<?= $overview['incoming'] !== [] ? ' hidden' : '' ?>>
              <?= e(tr('Nie masz obecnie oczekujących zaproszeń do znajomych.', 'You have no pending friend requests right now.')) ?>
            </p>

            <div id="outgoing-wrapper" class="mt-5 border-t border-line pt-4"<?= $overview['outgoing'] === [] ? ' hidden' : '' ?>>
              <h3 class="text-sm font-semibold text-muted"><?= e(tr('Wysłane zaproszenia', 'Sent requests')) ?></h3>
              <ul id="outgoing-list" class="mt-2.5 grid gap-2">
                <?php foreach ($overview['outgoing'] as $out): ?>
                  <li class="flex flex-wrap items-center justify-between gap-3 rounded-xl border border-line/80 bg-page/50 px-3.5 py-2.5">
                    <a href="<?= e('profile.php?u=' . rawurlencode((string) $out['username'])) ?>" class="flex min-w-0 items-center gap-2.5 hover:text-accent">
                      <svg class="icon size-5 text-muted" aria-hidden="true"><use href="#icon-profile"/></svg>
                      <span class="text-sm font-semibold wrap-anywhere hover:underline"><?= e($out['username']) ?></span>
                    </a>
                    <form action="api/friends.php" method="post">
                      <?= csrf_field() ?>
                      <input type="hidden" name="action" value="cancel">
                      <input type="hidden" name="friendship_id" value="<?= e((string) $out['friendship_id']) ?>">
                      <button type="submit" class="action action-outline min-h-9 px-3 text-xs"><?= e(tr('Anuluj', 'Cancel')) ?></button>
                    </form>
                  </li>
                <?php endforeach; ?>
              </ul>
            </div>
          </section>
        </div>

        <!-- Prawa kolumna: Lista znajomych -->
        <section aria-labelledby="friends-list-title" class="card-surface rounded-2xl p-4 sm:p-5 lg:p-6">
          <div class="flex items-center justify-between gap-2">
            <h2 id="friends-list-title" class="text-xl font-bold lg:text-2xl"><?= e(tr('Twoi znajomi', 'Your friends')) ?></h2>
            <span id="friends-count-badge" class="rounded-full bg-raised px-2.5 py-0.5 text-xs font-semibold text-muted">
              <?= e((string) count($overview['friends'])) ?>
            </span>
          </div>

          <ul id="friends-list" class="mt-3.5 grid gap-2.5"<?= $overview['friends'] === [] ? ' hidden' : '' ?>>
            <?php foreach ($overview['friends'] as $friend): ?>
              <li class="flex flex-wrap items-center justify-between gap-3 rounded-xl border border-line bg-raised/70 px-3.5 py-3">
                <a href="<?= e('profile.php?u=' . rawurlencode((string) $friend['username'])) ?>" class="flex min-w-0 items-center gap-2.5 hover:text-accent">
                  <svg class="icon size-5 text-accent" aria-hidden="true"><use href="#icon-profile"/></svg>
                  <span class="font-semibold wrap-anywhere hover:underline"><?= e($friend['username']) ?></span>
                </a>
                <form action="api/friends.php" method="post" data-confirm-remove="<?= e($friend['username']) ?>">
                  <?= csrf_field() ?>
                  <input type="hidden" name="action" value="remove">
                  <input type="hidden" name="friend_user_id" value="<?= e((string) $friend['user_id']) ?>">
                  <button type="submit" class="action action-outline min-h-10 px-3 text-sm text-error"><?= e(tr('Usuń', 'Remove')) ?></button>
                </form>
              </li>
            <?php endforeach; ?>
          </ul>

          <div id="friends-empty" class="mt-3 rounded-xl border border-line/70 bg-page/40 p-4 text-sm text-muted"<?= $overview['friends'] !== [] ? ' hidden' : '' ?>>
            <?= e(tr('Nie masz jeszcze znajomych na liście. Wpisz powyżej nazwę użytkownika lub login znajomego, aby wysłać pierwsze zaproszenie.', 'You do not have any friends yet. Enter a friend’s username or login above to send your first request.')) ?>
          </div>
        </section>
      </div>

      <script id="friends-config" type="application/json"><?= $friendsConfigJson !== false ? $friendsConfigJson : '{}' ?></script>
    </section>
<?php
require __DIR__ . '/templates/footer.php';
