<?php
declare(strict_types=1);

require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/config/auth.php';
require_once __DIR__ . '/config/groups_repository.php';

start_session();
$user = require_login('groups.php', false, tr('Zaloguj się, aby korzystać z grup i lobby.', 'Sign in to use groups and lobbies.'));

$groups = [];
$incomingInvites = [];
$loadError = null;

try {
    $pdo = get_db();
    $groups = fetch_user_groups($pdo, $user['id']);
    $incomingInvites = fetch_incoming_group_invitations($pdo, $user['id']);
} catch (PDOException $exception) {
    error_log('MovieMatch groups.php DB error: ' . $exception->getMessage());
    $loadError = tr('Nie udało się wczytać grup. Sprawdź, czy uruchomiono migrację 007.', 'Failed to load groups. Check whether migration 007 has been run.');
}

$flashNotice = get_flash('group_notice');
$flashError = get_flash('group_error');

$pageTitle = tr('Grupy i lobby — MovieMatch', 'Groups & Lobbies — MovieMatch');
$activeNav = 'groups';
$searchQuery = '';
$catalogHref = 'movies.php';
$mainId = 'groups-content';
$extraScripts = ['js/groups.js'];

require __DIR__ . '/templates/header.php';
?>
    <section aria-labelledby="groups-page-title">
      <div class="grid min-w-0 items-center gap-4 lg:grid-cols-[minmax(0,1fr)_auto]">
        <div>
          <h1 id="groups-page-title" tabindex="-1" class="app-title"><?= e(tr('Twoje grupy', 'Your groups')) ?></h1>
          <p class="mt-1.5 text-sm leading-5 text-muted lg:text-base">
            <?= e(tr('Twórz stałe grupy z administratorem albo szybkie lobby na kod i link, aby wspólnie dobierać filmy.', 'Create permanent groups with an admin or quick lobbies with an invite code and link to pick movies together.')) ?>
          </p>
        </div>
        <div class="flex flex-wrap items-center gap-2.5">
          <button
            type="button"
            id="open-create-group-btn"
            aria-haspopup="dialog"
            aria-controls="create-group-dialog"
            class="action action-primary min-h-12 px-5"
          >
            <svg class="icon size-5" aria-hidden="true"><use href="#icon-plus"/></svg>
            <?= e(tr('Utwórz grupę / lobby', 'Create group / lobby')) ?>
          </button>
          <a href="friends.php" class="action action-outline min-h-12 px-4">
            <svg class="icon size-5" aria-hidden="true"><use href="#icon-user-plus"/></svg>
            <?= e(tr('Znajomi', 'Friends')) ?>
          </a>
        </div>
      </div>

      <p id="groups-notice" role="status" class="mt-4 text-sm text-match empty:sr-only"><?= e($flashNotice ?? '') ?></p>
      <p id="groups-error" role="alert" class="mt-2 text-sm text-error empty:sr-only"><?= e($flashError ?? $loadError ?? '') ?></p>

      <?php if ($incomingInvites !== []): ?>
        <!-- Oczekujące zaproszenia do grup (wymagają potwierdzenia użytkownika) -->
        <section aria-labelledby="incoming-group-invites-title" class="card-surface mt-5 rounded-2xl border-accent/60 p-4 sm:p-5 lg:mt-6">
          <div class="flex items-center justify-between gap-2">
            <h2 id="incoming-group-invites-title" class="text-lg font-bold lg:text-xl"><?= e(tr('Zaproszenia do grup', 'Group invitations')) ?></h2>
            <span class="rounded-full bg-match px-2.5 py-0.5 text-xs font-bold text-page">
              <?= e((string) count($incomingInvites)) ?>
            </span>
          </div>
          <p class="mt-1 text-sm text-muted">
            <?= e(tr('Potwierdź zaproszenie, aby dołączyć do grupy, albo je odrzuć.', 'Accept an invitation to join the group, or decline it.')) ?>
          </p>

          <ul class="mt-3.5 grid gap-3 sm:grid-cols-2">
            <?php foreach ($incomingInvites as $invite): ?>
              <li class="flex flex-col justify-between gap-3 rounded-xl border border-line bg-raised/75 p-4">
                <div class="flex items-start gap-3">
                  <span class="grid size-10 shrink-0 place-items-center rounded-xl bg-selected text-focus">
                    <svg class="icon size-5" aria-hidden="true"><use href="#icon-group"/></svg>
                  </span>
                  <div class="min-w-0">
                    <p class="font-bold leading-snug wrap-anywhere"><?= e($invite['group_name']) ?></p>
                    <p class="mt-0.5 text-xs text-muted"><?= e($invite['summary']) ?></p>
                    <p class="mt-1 text-xs text-muted">
                      <?= e(tr('Zaprosił(a):', 'Invited by:')) ?> <strong class="text-ink"><?= e($invite['invited_by_username']) ?></strong>
                    </p>
                  </div>
                </div>
                <div class="grid grid-cols-2 gap-2">
                  <form action="api/group_actions.php" method="post">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="respond_group_invite">
                    <input type="hidden" name="invitation_id" value="<?= e((string) $invite['id']) ?>">
                    <input type="hidden" name="decision" value="accept">
                    <input type="hidden" name="return_to" value="groups.php">
                    <button type="submit" class="action action-primary min-h-10 w-full px-3 text-sm"><?= e(tr('Dołącz', 'Join')) ?></button>
                  </form>
                  <form action="api/group_actions.php" method="post">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="respond_group_invite">
                    <input type="hidden" name="invitation_id" value="<?= e((string) $invite['id']) ?>">
                    <input type="hidden" name="decision" value="decline">
                    <input type="hidden" name="return_to" value="groups.php">
                    <button type="submit" class="action action-outline min-h-10 w-full px-3 text-sm"><?= e(tr('Odrzuć', 'Decline')) ?></button>
                  </form>
                </div>
              </li>
            <?php endforeach; ?>
          </ul>
        </section>
      <?php endif; ?>

      <!-- Dołącz kodem lub linkiem -->
      <section aria-labelledby="join-code-title" class="card-surface mt-5 rounded-2xl p-4 sm:p-5 lg:mt-6">
        <div class="grid gap-3 lg:grid-cols-[minmax(0,1fr)_minmax(20rem,0.95fr)] lg:items-center">
          <div>
            <h2 id="join-code-title" class="text-lg font-bold lg:text-xl"><?= e(tr('Dołącz do lobby kodem lub linkiem', 'Join a lobby by code or link')) ?></h2>
            <p class="mt-1 text-sm text-muted">
              <?= e(tr('Wpisz losowy kod zaproszenia (np.', 'Enter an invite code (e.g.')) ?> <span class="font-mono text-ink">A7K9M2PX</span><?= e(tr(') lub wklej cały link od znajomego.', ') or paste the full link from a friend.')) ?>
            </p>
          </div>
          <form action="api/group_actions.php" method="post" class="grid gap-2.5 sm:grid-cols-[minmax(0,1fr)_auto]">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="join_by_code">
            <input type="hidden" name="return_to" value="groups.php">
            <label for="join-lobby-code" class="sr-only"><?= e(tr('Kod lobby lub link zaproszeniowy', 'Lobby code or invite link')) ?></label>
            <input
              id="join-lobby-code"
              name="code"
              type="text"
              maxlength="255"
              autocomplete="off"
              autocapitalize="characters"
              spellcheck="false"
              placeholder="<?= e(tr('Wpisz kod lub wklej link...', 'Enter code or paste link...')) ?>"
              class="auth-input font-mono tracking-wider"
              required
            >
            <button type="submit" class="action action-primary min-h-12 px-5"><?= e(tr('Dołącz', 'Join')) ?></button>
          </form>
        </div>
      </section>

      <!-- Lista grup i lobby -->
      <section aria-labelledby="my-groups-list-title" class="mt-6 lg:mt-8">
        <h2 id="my-groups-list-title" class="sr-only"><?= e(tr('Lista Twoich grup i lobby', 'List of your groups and lobbies')) ?></h2>

        <?php if ($groups === []): ?>
          <div class="card-surface rounded-2xl p-6 text-center sm:p-8">
            <svg class="icon mx-auto size-11 text-accent" aria-hidden="true"><use href="#icon-group"/></svg>
            <h3 class="mt-3 text-xl font-bold"><?= e(tr('Nie należysz jeszcze do żadnej grupy', 'You are not in any group yet')) ?></h3>
            <p class="mx-auto mt-1.5 max-w-md text-sm text-muted">
              <?= e(tr('Utwórz nową grupę stałą lub tymczasowe lobby i udostępnij znajomym kod zaproszenia, albo dołącz do istniejącego pokoju kodem powyżej.', 'Create a new permanent group or temporary lobby and share the invite code with friends, or join an existing room using the code above.')) ?>
            </p>
            <div class="mt-5 flex flex-wrap justify-center gap-3">
              <button
                type="button"
                data-open-create-group
                class="action action-primary min-h-12 px-5"
              >
                <svg class="icon size-5" aria-hidden="true"><use href="#icon-plus"/></svg>
                <?= e(tr('Utwórz pierwszą grupę', 'Create your first group')) ?>
              </button>
            </div>
          </div>
        <?php else: ?>
          <ul class="grid gap-3.5 sm:grid-cols-2 lg:gap-4">
            <?php foreach ($groups as $group): ?>
              <li>
                <a
                  href="<?= e('group.php?id=' . $group['id']) ?>"
                  class="card-surface flex h-full flex-col justify-between gap-3 rounded-2xl p-4 transition-colors hover:border-accent/80 hover:bg-raised/80 sm:p-5"
                >
                  <div class="flex items-start justify-between gap-3">
                    <div class="flex min-w-0 items-start gap-3">
                      <span class="grid size-11 shrink-0 place-items-center rounded-xl bg-raised text-accent">
                        <svg class="icon size-6" aria-hidden="true"><use href="#icon-group"/></svg>
                      </span>
                      <div class="min-w-0">
                        <h3 class="text-lg font-bold leading-snug wrap-anywhere lg:text-xl"><?= e($group['name']) ?></h3>
                        <p class="mt-0.5 text-sm text-muted"><?= e($group['summary']) ?></p>
                      </div>
                    </div>
                    <svg class="icon mt-1 size-5 shrink-0 text-muted" aria-hidden="true"><use href="#icon-chevron"/></svg>
                  </div>

                  <div class="flex flex-wrap items-center gap-2 text-xs">
                    <?php if ($group['is_admin']): ?>
                      <span class="rounded-lg bg-selected px-2.5 py-1 font-semibold text-focus"><?= e(tr('Administrator', 'Admin')) ?></span>
                    <?php else: ?>
                      <span class="rounded-lg border border-line bg-page/50 px-2.5 py-1 text-muted"><?= e(tr('Członek', 'Member')) ?></span>
                    <?php endif; ?>

                    <span class="rounded-lg border border-line/80 bg-page/50 px-2.5 py-1 font-mono text-muted">
                      <?= e(tr('Kod:', 'Code:')) ?> <?= e($group['invite_code']) ?>
                    </span>

                    <?php if ($group['pending_requests_count'] > 0): ?>
                      <span class="rounded-lg bg-match/15 px-2.5 py-1 font-semibold text-match">
                        <?= e(tr('Prośby o dodanie:', 'Member requests:')) ?> <?= e((string) $group['pending_requests_count']) ?>
                      </span>
                    <?php endif; ?>
                  </div>

                  <?php if ($group['current_movie_title'] !== null): ?>
                    <p class="border-t border-line/70 pt-2.5 text-xs text-muted">
                      <?= e(tr('Aktualnie dobrany film:', 'Currently picked movie:')) ?>
                      <strong class="font-semibold text-ink"><?= e($group['current_movie_title']) ?></strong>
                      <?php if ($group['current_match_percent'] !== null): ?>
                        <span class="text-match">(<?= e((string) $group['current_match_percent']) ?>%)</span>
                      <?php endif; ?>
                    </p>
                  <?php endif; ?>
                </a>
              </li>
            <?php endforeach; ?>
          </ul>
        <?php endif; ?>
      </section>

      <!-- Formularz awaryjny bez JS -->
      <noscript>
        <section aria-labelledby="noscript-create-group-title" class="card-surface mt-6 rounded-2xl p-5">
          <h2 id="noscript-create-group-title" class="text-xl font-bold"><?= e(tr('Utwórz grupę lub lobby', 'Create a group or lobby')) ?></h2>
          <form action="api/group_actions.php" method="post" class="mt-4 grid gap-4">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="create_group">
            <input type="hidden" name="return_to" value="groups.php">
            <div>
              <label for="noscript-group-name" class="mb-1.5 block text-sm text-muted"><?= e(tr('Nazwa grupy', 'Group name')) ?></label>
              <input id="noscript-group-name" name="name" type="text" minlength="2" maxlength="80" required class="auth-input" placeholder="<?= e(tr('np. Piątkowe kino', 'e.g. Friday Movie Night')) ?>">
            </div>
            <fieldset class="grid gap-2">
              <legend class="mb-1 text-sm text-muted"><?= e(tr('Typ grupy', 'Group type')) ?></legend>
              <label class="flex items-center gap-2 text-sm">
                <input type="radio" name="is_temporary" value="0" checked> <?= e(tr('Grupa stała (bez limitu czasu, zarządzana przez administratora)', 'Permanent group (no time limit, managed by an admin)')) ?>
              </label>
              <label class="flex items-center gap-2 text-sm">
                <input type="radio" name="is_temporary" value="1"> <?= e(tr('Lobby tymczasowe (usuwa się po 6 godzinach nieaktywności)', 'Temporary lobby (auto-deletes after 6 hours of inactivity)')) ?>
              </label>
            </fieldset>
            <button type="submit" class="action action-primary min-h-12"><?= e(tr('Utwórz grupę', 'Create group')) ?></button>
          </form>
        </section>
      </noscript>
    </section>

    <!-- Okno dialogowe tworzenia grupy / lobby (spójne z makietą 08) -->
    <dialog id="create-group-dialog" class="rating-dialog card-surface" aria-labelledby="create-group-dialog-title">
      <div class="flex items-center justify-between gap-3">
        <h2 id="create-group-dialog-title" class="text-2xl font-bold tracking-tight"><?= e(tr('Utwórz grupę', 'Create group')) ?></h2>
        <button type="button" id="close-create-group-dialog" aria-label="<?= e(tr('Zamknij okno', 'Close dialog')) ?>" class="grid size-10 place-items-center rounded-lg hover:bg-raised">
          <svg class="icon size-6" aria-hidden="true"><use href="#icon-close"/></svg>
        </button>
      </div>

      <form id="create-group-form" action="api/group_actions.php" method="post" class="mt-4 grid gap-4">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="create_group">
        <input type="hidden" name="return_to" value="groups.php">

        <div>
          <label for="create-group-name" class="mb-1.5 block text-sm text-muted"><?= e(tr('Nazwa grupy lub lobby', 'Group or lobby name')) ?></label>
          <input
            id="create-group-name"
            name="name"
            type="text"
            minlength="2"
            maxlength="80"
            placeholder="<?= e(tr('np. Piątkowe kino', 'e.g. Friday Movie Night')) ?>"
            class="auth-input"
            required
          >
        </div>

        <fieldset class="grid gap-2.5">
          <legend class="mb-1 text-sm font-semibold text-ink"><?= e(tr('Wybierz rodzaj pokoju', 'Choose room type')) ?></legend>
          <div class="grid gap-3 sm:grid-cols-2">
            <label class="group-type-card">
              <input type="radio" name="is_temporary" value="0" checked class="sr-only">
              <div class="flex items-start justify-between gap-2">
                <div class="flex items-center gap-2.5">
                  <span class="group-type-icon">
                    <svg class="icon size-5" aria-hidden="true"><use href="#icon-group"/></svg>
                  </span>
                  <span class="text-base font-bold text-ink"><?= e(tr('Grupa stała', 'Permanent group')) ?></span>
                </div>
                <span class="group-type-radio" aria-hidden="true"></span>
              </div>
              <span class="mt-2.5 text-xs leading-5 text-muted"><?= e(tr('Zostaje na koncie bez limitu czasu. Jako administrator zarządzasz członkami i zaproszeniami.', 'Stays on your account with no time limit. As admin, you manage members and invitations.')) ?></span>
              <div class="mt-3 flex flex-wrap items-center justify-between gap-2 pt-1">
                <span class="rounded-md border border-line/80 bg-page/70 px-2 py-0.5 text-[0.7rem] font-semibold text-muted"><?= e(tr('Bez limitu czasu', 'No time limit')) ?></span>
                <span class="group-type-badge" aria-hidden="true"><?= e(tr('Wybrano', 'Selected')) ?></span>
              </div>
            </label>

            <label class="group-type-card">
              <input type="radio" name="is_temporary" value="1" class="sr-only">
              <div class="flex items-start justify-between gap-2">
                <div class="flex items-center gap-2.5">
                  <span class="group-type-icon">
                    <svg class="icon size-5" aria-hidden="true"><use href="#icon-clock"/></svg>
                  </span>
                  <span class="text-base font-bold text-ink"><?= e(tr('Tymczasowe lobby', 'Temporary lobby')) ?></span>
                </div>
                <span class="group-type-radio" aria-hidden="true"></span>
              </div>
              <span class="mt-2.5 text-xs leading-5 text-muted"><?= e(tr('Szybki pokój na jeden wieczór. Znajomi dołączają kodem lub linkiem, a pokój znika sam.', 'Quick room for one evening. Friends join via code or link, and the room expires automatically.')) ?></span>
              <div class="mt-3 flex flex-wrap items-center justify-between gap-2 pt-1">
                <span class="rounded-md border border-line/80 bg-page/70 px-2 py-0.5 text-[0.7rem] font-semibold text-muted"><?= e(tr('Wygasa po 6 godz.', 'Expires after 6h')) ?></span>
                <span class="group-type-badge" aria-hidden="true"><?= e(tr('Wybrano', 'Selected')) ?></span>
              </div>
            </label>
          </div>
        </fieldset>

        <p id="create-group-hint" class="rounded-xl border border-line/70 bg-page/60 px-3.5 py-2.5 text-xs leading-5 text-muted">
          <?= e(tr('Wybrano:', 'Selected:')) ?> <strong class="text-ink"><?= e(tr('Grupa stała', 'Permanent group')) ?></strong> <?= e(tr('— zostaje na koncie bez limitu czasu, a po utworzeniu dostaniesz też kod i link zaproszeniowy.', '— stays on your account with no time limit, and you also get an invite code and link after creation.')) ?>
        </p>

        <div class="mt-1 grid grid-cols-2 gap-2.5">
          <button type="button" id="cancel-create-group-dialog" class="action action-outline min-h-12"><?= e(tr('Anuluj', 'Cancel')) ?></button>
          <button type="submit" id="submit-create-group-btn" class="action action-primary min-h-12"><?= e(tr('Utwórz grupę stałą', 'Create permanent group')) ?></button>
        </div>
      </form>
    </dialog>
<?php
require __DIR__ . '/templates/footer.php';
