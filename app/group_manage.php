<?php
declare(strict_types=1);

require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/config/auth.php';
require_once __DIR__ . '/config/groups_repository.php';

start_session();

$rawGroupId = $_GET['id'] ?? '';
$groupId = (is_string($rawGroupId) && ctype_digit($rawGroupId)) ? (int) $rawGroupId : 0;
$nextUrl = $groupId > 0 ? 'group_manage.php?id=' . $groupId : 'groups.php';

$user = require_login($nextUrl, false, tr('Zaloguj się, aby zarządzać grupą.', 'Sign in to manage the group.'));

if ($groupId <= 0) {
    set_flash('group_error', tr('Nieprawidłowy identyfikator grupy.', 'Invalid group ID.'));
    header('Location: groups.php');
    exit;
}

$roomState = null;
$loadError = null;

try {
    $pdo = get_db();
    $roomState = fetch_group_room_state($pdo, $groupId, $user['id']);
} catch (PDOException $exception) {
    error_log('MovieMatch group_manage.php DB error: ' . $exception->getMessage());
    $loadError = tr('Nie udało się wczytać ustawień grupy.', 'Failed to load group settings.');
}

if ($loadError === null && $roomState === null) {
    set_flash('group_error', tr('Grupa nie istnieje, wygasła lub nie masz do niej dostępu.', 'This group does not exist, has expired, or you do not have access to it.'));
    header('Location: groups.php');
    exit;
}

if ($roomState !== null && empty($roomState['group']['is_admin'])) {
    set_flash('group_error', tr('Tylko administrator grupy może zarządzać jej ustawieniami.', 'Only the group admin can manage group settings.'));
    header('Location: group.php?id=' . $groupId);
    exit;
}

$flashNotice = get_flash('group_notice');
$flashError = get_flash('group_error');

$groupInfo = $roomState['group'] ?? null;
$members = $roomState['members'] ?? [];
$pendingRequests = $roomState['pending_requests'] ?? [];
$pendingInvitations = $roomState['pending_invitations'] ?? [];
$invitableFriends = $roomState['invitable_friends'] ?? [];
$selfReturn = 'group_manage.php?id=' . $groupId;

$pageTitle = $groupInfo !== null
    ? tr('Zarządzaj grupą: :name — MovieMatch', 'Manage group: :name — MovieMatch', ['name' => $groupInfo['name']])
    : tr('Zarządzaj grupą — MovieMatch', 'Manage group — MovieMatch');
$activeNav = 'groups';
$searchQuery = '';
$catalogHref = 'movies.php';
$mainId = 'group-manage-content';
$extraScripts = ['js/group-manage.js'];

require __DIR__ . '/templates/header.php';
?>
    <?php if ($loadError !== null): ?>
      <section class="card-surface rounded-2xl p-6">
        <h1 class="text-2xl font-bold"><?= e(tr('Błąd', 'Error')) ?></h1>
        <p class="mt-2 text-sm text-error"><?= e($loadError) ?></p>
        <a href="groups.php" class="action action-outline mt-4"><?= e(tr('Wróć do grup', 'Back to groups')) ?></a>
      </section>
    <?php elseif ($groupInfo !== null): ?>
      <section aria-labelledby="manage-group-title" class="mx-auto max-w-3xl">
        <a href="<?= e('group.php?id=' . $groupInfo['id']) ?>" class="inline-flex items-center gap-1.5 text-sm text-muted hover:text-ink">
          <svg class="icon size-4" aria-hidden="true"><use href="#icon-arrow-left"/></svg>
          <?= e(tr('Wróć do pokoju:', 'Back to room:')) ?> <?= e($groupInfo['name']) ?>
        </a>
        <h1 id="manage-group-title" tabindex="-1" class="app-title mt-1.5"><?= e(tr('Zarządzaj grupą', 'Manage group')) ?></h1>
        <p class="mt-1 text-sm text-muted lg:text-base"><?= e($groupInfo['summary']) ?></p>

        <p role="status" class="mt-3 text-sm text-match empty:sr-only"><?= e($flashNotice ?? '') ?></p>
        <p role="alert" class="mt-2 text-sm text-error empty:sr-only"><?= e($flashError ?? '') ?></p>

        <div class="mt-5 grid gap-5">
          <!-- 1. Nazwa grupy (makieta 10) -->
          <section aria-labelledby="rename-section-title" class="card-surface rounded-2xl p-4 sm:p-5">
            <h2 id="rename-section-title" class="text-sm font-semibold text-muted"><?= e(tr('Nazwa grupy', 'Group name')) ?></h2>
            <form action="api/group_actions.php" method="post" class="mt-2.5 grid gap-3 sm:grid-cols-[minmax(0,1fr)_auto]">
              <?= csrf_field() ?>
              <input type="hidden" name="action" value="rename_group">
              <input type="hidden" name="group_id" value="<?= e((string) $groupInfo['id']) ?>">
              <input type="hidden" name="return_to" value="<?= e($selfReturn) ?>">
              <label for="manage-group-name-input" class="sr-only"><?= e(tr('Nowa nazwa grupy', 'New group name')) ?></label>
              <input
                id="manage-group-name-input"
                name="name"
                type="text"
                minlength="2"
                maxlength="80"
                value="<?= e($groupInfo['name']) ?>"
                class="auth-input"
                required
              >
              <button type="submit" class="action action-outline min-h-12 px-5"><?= e(tr('Zmień nazwę', 'Rename')) ?></button>
            </form>
          </section>

          <!-- 2. Kod i link zaproszenia -->
          <section aria-labelledby="invite-code-section-title" class="card-surface rounded-2xl p-4 sm:p-5">
            <h2 id="invite-code-section-title" class="text-lg font-bold"><?= e(tr('Kod i link zaproszeniowy', 'Invite code & link')) ?></h2>
            <p class="mt-1 text-xs text-muted">
              <?= e(tr('Udostępnij ten losowy kod lub link, aby znajomi mogli dołączyć do lobby. Możesz wygenerować nowy kod — poprzedni przestanie działać.', 'Share this invite code or link so friends can join the lobby. You can generate a new code — the previous one will stop working.')) ?>
            </p>

            <div class="mt-3 flex flex-wrap items-center justify-between gap-3 rounded-xl border border-line bg-page/70 px-4 py-3">
              <div class="min-w-0">
                <span class="block text-xs text-muted"><?= e(tr('Aktywny kod', 'Active code')) ?></span>
                <strong class="font-mono text-xl font-bold tracking-[0.16em] text-focus"><?= e($groupInfo['invite_code']) ?></strong>
                <p class="mt-0.5 text-xs text-muted break-all"><?= e($groupInfo['invite_url']) ?></p>
              </div>
              <div class="flex flex-wrap gap-2">
                <button
                  type="button"
                  data-copy-value="<?= e($groupInfo['invite_url']) ?>"
                  class="action action-outline min-h-10 px-3.5 text-sm"
                >
                  <svg class="icon size-4" aria-hidden="true"><use href="#icon-link"/></svg>
                  <?= e(tr('Kopiuj link', 'Copy link')) ?>
                </button>
                <form action="api/group_actions.php" method="post">
                  <?= csrf_field() ?>
                  <input type="hidden" name="action" value="regenerate_code">
                  <input type="hidden" name="group_id" value="<?= e((string) $groupInfo['id']) ?>">
                  <input type="hidden" name="return_to" value="<?= e($selfReturn) ?>">
                  <button type="submit" class="action action-outline min-h-10 px-3.5 text-sm"><?= e(tr('Wygeneruj nowy kod', 'Generate new code')) ?></button>
                </form>
              </div>
            </div>
            <p id="manage-copy-feedback" role="status" class="mt-2 text-xs text-match empty:sr-only"></p>
          </section>

          <!-- 3. Prośby członków o dodanie innych użytkowników -->
          <section aria-labelledby="manage-requests-title" class="card-surface rounded-2xl p-4 sm:p-5">
            <div class="flex items-center justify-between gap-2">
              <h2 id="manage-requests-title" class="text-lg font-bold"><?= e(tr('Prośby członków o dodanie użytkowników', 'Member requests to invite users')) ?></h2>
              <?php if ($pendingRequests !== []): ?>
                <span class="rounded-full bg-match px-2.5 py-0.5 text-xs font-bold text-page">
                  <?= e((string) count($pendingRequests)) ?>
                </span>
              <?php endif; ?>
            </div>

            <?php if ($pendingRequests === []): ?>
              <p class="mt-2 text-sm text-muted"><?= e(tr('Brak oczekujących próśb od członków grupy.', 'No pending requests from group members.')) ?></p>
            <?php else: ?>
              <ul class="mt-3 grid gap-2.5">
                <?php foreach ($pendingRequests as $req): ?>
                  <li class="flex flex-wrap items-center justify-between gap-3 rounded-xl border border-line bg-raised/70 p-3.5">
                    <p class="text-sm wrap-anywhere">
                      <strong class="text-ink"><?= e($req['requester_username']) ?></strong>
                      <?= e(tr('prosi o dodanie użytkownika', 'wants to invite')) ?>
                      <strong class="text-focus"><?= e($req['target_username']) ?></strong>
                    </p>
                    <div class="flex flex-wrap gap-2">
                      <form action="api/group_actions.php" method="post">
                        <?= csrf_field() ?>
                        <input type="hidden" name="action" value="review_member_request">
                        <input type="hidden" name="group_id" value="<?= e((string) $groupInfo['id']) ?>">
                        <input type="hidden" name="request_id" value="<?= e((string) $req['id']) ?>">
                        <input type="hidden" name="decision" value="approve">
                        <input type="hidden" name="return_to" value="<?= e($selfReturn) ?>">
                        <button type="submit" class="action action-primary min-h-10 px-3.5 text-sm"><?= e(tr('Zaakceptuj i wyślij zaproszenie', 'Approve & send invite')) ?></button>
                      </form>
                      <form action="api/group_actions.php" method="post">
                        <?= csrf_field() ?>
                        <input type="hidden" name="action" value="review_member_request">
                        <input type="hidden" name="group_id" value="<?= e((string) $groupInfo['id']) ?>">
                        <input type="hidden" name="request_id" value="<?= e((string) $req['id']) ?>">
                        <input type="hidden" name="decision" value="reject">
                        <input type="hidden" name="return_to" value="<?= e($selfReturn) ?>">
                        <button type="submit" class="action action-outline min-h-10 px-3.5 text-sm"><?= e(tr('Odrzuć', 'Decline')) ?></button>
                      </form>
                    </div>
                  </li>
                <?php endforeach; ?>
              </ul>
            <?php endif; ?>
          </section>

          <!-- 4. Zapraszanie użytkowników (wymaga ich potwierdzenia) -->
          <section aria-labelledby="manage-add-member-title" class="card-surface rounded-2xl p-4 sm:p-5">
            <h2 id="manage-add-member-title" class="text-lg font-bold"><?= e(tr('Zaproś użytkownika do grupy', 'Invite a user to the group')) ?></h2>
            <p class="mt-1 text-xs text-muted"><?= e(tr('Zaproszony użytkownik otrzyma zaproszenie w zakładce „Grupy” i dołączy po jego potwierdzeniu.', 'The invited user will receive an invitation on the “Groups” page and will join after confirming it.')) ?></p>
            <form action="api/group_actions.php" method="post" class="mt-3 grid gap-2.5 sm:grid-cols-[minmax(0,1fr)_auto]">
              <?= csrf_field() ?>
              <input type="hidden" name="action" value="invite_member">
              <input type="hidden" name="group_id" value="<?= e((string) $groupInfo['id']) ?>">
              <input type="hidden" name="return_to" value="<?= e($selfReturn) ?>">
              <label for="manage-add-identifier" class="sr-only"><?= e(tr('Nazwa użytkownika lub login (e-mail)', 'Username or email (login)')) ?></label>
              <input
                id="manage-add-identifier"
                name="identifier"
                type="text"
                maxlength="255"
                placeholder="<?= e(tr('Nazwa użytkownika lub login (e-mail)', 'Username or email (login)')) ?>"
                class="auth-input"
                required
              >
              <button type="submit" class="action action-primary min-h-12 px-5">
                <svg class="icon size-5" aria-hidden="true"><use href="#icon-user-plus"/></svg>
                <?= e(tr('Wyślij zaproszenie', 'Send invite')) ?>
              </button>
            </form>

            <?php if ($invitableFriends !== []): ?>
              <div class="mt-4 border-t border-line/70 pt-3.5">
                <p class="text-xs font-semibold text-muted"><?= e(tr('Zaproś z listy znajomych:', 'Invite from your friends list:')) ?></p>
                <ul class="mt-2 flex flex-wrap gap-2">
                  <?php foreach ($invitableFriends as $friend): ?>
                    <li>
                      <form action="api/group_actions.php" method="post">
                        <?= csrf_field() ?>
                        <input type="hidden" name="action" value="invite_member">
                        <input type="hidden" name="group_id" value="<?= e((string) $groupInfo['id']) ?>">
                        <input type="hidden" name="target_user_id" value="<?= e((string) $friend['id']) ?>">
                        <input type="hidden" name="return_to" value="<?= e($selfReturn) ?>">
                        <button type="submit" class="inline-flex min-h-10 items-center gap-1.5 rounded-xl border border-line bg-raised px-3.5 py-1.5 text-sm font-semibold text-ink hover:border-accent hover:bg-selected">
                          <svg class="icon size-4 text-accent" aria-hidden="true"><use href="#icon-plus"/></svg>
                          <?= e($friend['username']) ?>
                        </button>
                      </form>
                    </li>
                  <?php endforeach; ?>
                </ul>
              </div>
            <?php endif; ?>

            <?php if ($pendingInvitations !== []): ?>
              <div class="mt-4 border-t border-line/70 pt-3.5">
                <p class="text-xs font-semibold text-muted"><?= e(tr('Wysłane zaproszenia (oczekują na potwierdzenie):', 'Sent invitations (awaiting confirmation):')) ?></p>
                <ul class="mt-2 grid gap-2">
                  <?php foreach ($pendingInvitations as $inv): ?>
                    <li class="flex flex-wrap items-center justify-between gap-2 rounded-xl border border-line/80 bg-page/50 px-3.5 py-2.5 text-sm">
                      <span class="font-semibold text-ink wrap-anywhere"><?= e($inv['invited_username']) ?></span>
                      <div class="flex items-center gap-2.5">
                        <span class="text-xs text-accent"><?= e(tr('Oczekuje na potwierdzenie', 'Awaiting confirmation')) ?></span>
                        <form action="api/group_actions.php" method="post">
                          <?= csrf_field() ?>
                          <input type="hidden" name="action" value="cancel_group_invite">
                          <input type="hidden" name="group_id" value="<?= e((string) $groupInfo['id']) ?>">
                          <input type="hidden" name="invitation_id" value="<?= e((string) $inv['id']) ?>">
                          <input type="hidden" name="return_to" value="<?= e($selfReturn) ?>">
                          <button type="submit" class="action action-outline min-h-9 px-3 text-xs"><?= e(tr('Anuluj', 'Cancel')) ?></button>
                        </form>
                      </div>
                    </li>
                  <?php endforeach; ?>
                </ul>
              </div>
            <?php endif; ?>
          </section>

          <!-- 5. Lista uczestników (usuwanie / przekazanie administratora) -->
          <section aria-labelledby="manage-members-title" class="card-surface rounded-2xl p-4 sm:p-5">
            <h2 id="manage-members-title" class="text-lg font-bold"><?= e(tr('Uczestnicy (:count)', 'Members (:count)', ['count' => count($members)])) ?></h2>
            <ul class="mt-3 grid gap-2.5">
              <?php foreach ($members as $member): ?>
                <li class="flex flex-wrap items-center justify-between gap-3 rounded-xl border border-line bg-raised/70 px-4 py-3">
                  <div class="flex min-w-0 items-center gap-2.5">
                    <svg class="icon size-5 shrink-0 text-accent" aria-hidden="true"><use href="#icon-profile"/></svg>
                    <div>
                      <p class="font-semibold wrap-anywhere">
                        <?= e($member['username']) ?><?= $member['is_me'] ? e(tr(' (Ty)', ' (You)')) : '' ?>
                      </p>
                      <p class="text-xs text-muted"><?= e($member['is_admin'] ? tr('Administrator', 'Admin') : tr('Członek grupy', 'Group member')) ?></p>
                    </div>
                  </div>

                  <?php if (!$member['is_admin']): ?>
                    <div class="flex flex-wrap items-center gap-2">
                      <form action="api/group_actions.php" method="post" data-confirm-submit="<?= e(tr('Przekazać rolę administratora użytkownikowi :user? Stracisz uprawnienia administratora w tej grupie.', 'Transfer admin role to :user? You will lose admin privileges in this group.', ['user' => $member['username']])) ?>">
                        <?= csrf_field() ?>
                        <input type="hidden" name="action" value="transfer_admin">
                        <input type="hidden" name="group_id" value="<?= e((string) $groupInfo['id']) ?>">
                        <input type="hidden" name="target_user_id" value="<?= e((string) $member['id']) ?>">
                        <input type="hidden" name="return_to" value="<?= e('group.php?id=' . $groupInfo['id']) ?>">
                        <button type="submit" class="action action-outline min-h-10 px-3 text-xs"><?= e(tr('Mianuj administratorem', 'Make admin')) ?></button>
                      </form>

                      <form action="api/group_actions.php" method="post" data-confirm-submit="<?= e(tr('Usunąć użytkownika :user z grupy?', 'Remove :user from the group?', ['user' => $member['username']])) ?>">
                        <?= csrf_field() ?>
                        <input type="hidden" name="action" value="remove_member">
                        <input type="hidden" name="group_id" value="<?= e((string) $groupInfo['id']) ?>">
                        <input type="hidden" name="target_user_id" value="<?= e((string) $member['id']) ?>">
                        <input type="hidden" name="return_to" value="<?= e($selfReturn) ?>">
                        <button type="submit" class="action action-outline min-h-10 px-3 text-xs text-error"><?= e(tr('Usuń z grupy', 'Remove from group')) ?></button>
                      </form>
                    </div>
                  <?php endif; ?>
                </li>
              <?php endforeach; ?>
            </ul>
          </section>

          <!-- 6. Usuwanie grupy (makieta 10) -->
          <section aria-labelledby="danger-zone-title" class="card-surface rounded-2xl border-error/40 p-4 sm:p-5">
            <h2 id="danger-zone-title" class="text-lg font-bold text-error"><?= e(tr('Usuń grupę', 'Delete group')) ?></h2>
            <p class="mt-1 text-sm text-muted">
              <?= e(tr('Usunięcie grupy spowoduje trwałe wyczyszczenie pokoju, historii odrzuceń oraz usunięcie wszystkich uczestników.', 'Deleting the group will permanently clear the room, dismissal history, and remove all members.')) ?>
            </p>
            <button
              type="button"
              id="open-delete-group-btn"
              aria-haspopup="dialog"
              aria-controls="delete-group-dialog"
              class="action action-outline mt-4 min-h-11 border-error/70 text-error hover:bg-error/10"
            >
              <?= e(tr('Usuń grupę', 'Delete group')) ?>
            </button>
          </section>
        </div>
      </section>

      <dialog id="delete-group-dialog" class="rating-dialog card-surface" aria-labelledby="delete-group-dialog-title" aria-describedby="delete-group-dialog-desc">
        <h2 id="delete-group-dialog-title" class="text-2xl font-bold tracking-tight"><?= e(tr('Usunąć grupę?', 'Delete group?')) ?></h2>
        <p id="delete-group-dialog-desc" class="mt-2 text-sm text-muted">
          <?= e(tr('Grupa', 'Group')) ?> <strong class="text-ink"><?= e($groupInfo['name']) ?></strong> <?= e(tr('zostanie trwale usunięta dla wszystkich uczestników. Tej operacji nie można cofnąć.', 'will be permanently deleted for all members. This action cannot be undone.')) ?>
        </p>
        <form action="api/group_actions.php" method="post" class="mt-5 grid grid-cols-2 gap-2.5">
          <?= csrf_field() ?>
          <input type="hidden" name="action" value="delete_group">
          <input type="hidden" name="group_id" value="<?= e((string) $groupInfo['id']) ?>">
          <input type="hidden" name="return_to" value="groups.php">
          <button type="button" id="cancel-delete-group-dialog" class="action action-outline min-h-12" autofocus><?= e(tr('Anuluj', 'Cancel')) ?></button>
          <button type="submit" class="action min-h-12 border border-error bg-error text-page hover:bg-error/90"><?= e(tr('Usuń grupę', 'Delete group')) ?></button>
        </form>
      </dialog>
    <?php endif; ?>
<?php
require __DIR__ . '/templates/footer.php';
