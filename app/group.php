<?php
declare(strict_types=1);

require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/config/auth.php';
require_once __DIR__ . '/config/groups_repository.php';

start_session();

$rawGroupId = $_GET['id'] ?? '';
$groupId = (is_string($rawGroupId) && ctype_digit($rawGroupId)) ? (int) $rawGroupId : 0;
$nextUrl = $groupId > 0 ? 'group.php?id=' . $groupId : 'groups.php';

$user = require_login($nextUrl, false, 'Zaloguj się, aby wejść do pokoju grupy.');

$roomState = null;
$loadError = null;

if ($groupId <= 0) {
    set_flash('group_error', 'Nieprawidłowy identyfikator grupy.');
    header('Location: groups.php');
    exit;
}

try {
    $pdo = get_db();
    $roomState = fetch_group_room_state($pdo, $groupId, $user['id']);
} catch (PDOException $exception) {
    error_log('MovieMatch group.php DB error: ' . $exception->getMessage());
    $loadError = 'Nie udało się wczytać pokoju grupy. Spróbuj ponownie za chwilę.';
}

if ($loadError === null && $roomState === null) {
    set_flash('group_error', 'Grupa nie istnieje, wygasła lub nie jesteś jej uczestnikiem.');
    header('Location: groups.php');
    exit;
}

$flashNotice = get_flash('group_notice');
$flashError = get_flash('group_error');

$groupInfo = $roomState['group'] ?? null;
$currentMovie = $roomState['current_movie'] ?? null;
$members = $roomState['members'] ?? [];
$pendingRequests = $roomState['pending_requests'] ?? [];
$pendingInvitations = $roomState['pending_invitations'] ?? [];
$myRequests = $roomState['my_requests'] ?? [];
$invitableFriends = $roomState['invitable_friends'] ?? [];
$isAdmin = !empty($groupInfo['is_admin']);

$roomConfigJson = json_encode(
    [
        'groupId' => $groupId,
        'csrfToken' => csrf_token(),
        'initialState' => $roomState,
    ],
    JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP
);

$pageTitle = $groupInfo !== null
    ? $groupInfo['name'] . ' — Grupa — MovieMatch'
    : 'Pokój grupy — MovieMatch';
$activeNav = 'groups';
$searchQuery = '';
$catalogHref = 'movies.php';
$mainId = 'group-room-content';
$extraScripts = ['js/group-room.js'];

require __DIR__ . '/templates/header.php';
?>
    <?php if ($loadError !== null): ?>
      <section class="card-surface rounded-2xl p-6">
        <h1 class="text-2xl font-bold">Błąd wczytywania grupy</h1>
        <p class="mt-2 text-sm text-error"><?= e($loadError) ?></p>
        <a href="groups.php" class="action action-outline mt-4">Wróć do grup</a>
      </section>
    <?php elseif ($groupInfo !== null): ?>
      <section id="group-room-root" aria-labelledby="group-room-title">
        <!-- Górny pasek pokoju -->
        <div class="grid gap-3 lg:grid-cols-[minmax(0,1fr)_auto] lg:items-center">
          <div class="min-w-0">
            <a href="groups.php" class="inline-flex items-center gap-1.5 text-sm text-muted hover:text-ink">
              <svg class="icon size-4" aria-hidden="true"><use href="#icon-arrow-left"/></svg>
              Wszystkie grupy i lobby
            </a>
            <div class="mt-1.5 flex flex-wrap items-center gap-2.5">
              <h1 id="group-room-title" tabindex="-1" class="app-title"><?= e($groupInfo['name']) ?></h1>
              <span id="group-role-badge" class="rounded-lg px-2.5 py-1 text-xs font-semibold <?= $isAdmin ? 'bg-selected text-focus' : 'border border-line bg-surface text-muted' ?>">
                <?= $isAdmin ? 'Administrator' : 'Członek' ?>
              </span>
            </div>
            <p id="group-room-summary" class="mt-1 text-sm text-muted lg:text-base">
              <?= e($groupInfo['summary']) ?>
            </p>
          </div>

          <div class="flex flex-wrap items-center gap-2.5">
            <?php if ($isAdmin): ?>
              <a
                href="<?= e('group_manage.php?id=' . $groupInfo['id']) ?>"
                id="group-manage-link"
                class="action action-outline min-h-11 px-4 text-sm lg:min-h-12"
              >
                <svg class="icon size-5" aria-hidden="true"><use href="#icon-settings"/></svg>
                Zarządzaj grupą
                <span
                  id="manage-pending-badge"
                  class="rounded-full bg-match px-2 py-0.5 text-xs font-bold text-page"
                  <?= $pendingRequests === [] ? ' hidden' : '' ?>
                ><?= e((string) count($pendingRequests)) ?></span>
              </a>
            <?php else: ?>
              <button
                type="button"
                id="open-leave-group-btn"
                aria-haspopup="dialog"
                aria-controls="leave-group-dialog"
                class="action action-outline min-h-11 px-4 text-sm text-error lg:min-h-12"
              >
                <svg class="icon size-5" aria-hidden="true"><use href="#icon-leave"/></svg>
                Wyjdź z grupy
              </button>
            <?php endif; ?>
          </div>
        </div>

        <p id="group-room-notice" role="status" class="mt-3 text-sm text-match empty:sr-only"><?= e($flashNotice ?? '') ?></p>
        <p id="group-room-error" role="alert" class="mt-2 text-sm text-error empty:sr-only"><?= e($flashError ?? '') ?></p>

        <!-- Główna siatka pokoju (makieta 09): Lewa = Wspólne dopasowanie, Prawa = Kod/Link + Uczestnicy + Zarządzanie/Prośby -->
        <div class="mt-5 grid gap-5 lg:mt-6 lg:grid-cols-[minmax(0,1.15fr)_minmax(19rem,0.85fr)] lg:items-start">
          <!-- LEWA KOLUMNA: Wspólne dobieranie filmu -->
          <section aria-labelledby="group-match-heading" class="card-surface overflow-hidden rounded-2xl">
            <div class="flex items-center justify-between gap-2 border-b border-line/70 px-4 py-3 sm:px-5">
              <h2 id="group-match-heading" class="text-base font-bold text-ink lg:text-lg">Wspólne dopasowanie filmu</h2>
              <span id="group-sync-indicator" class="inline-flex items-center gap-1.5 text-xs text-muted">
                <span class="size-2 rounded-full bg-match" aria-hidden="true"></span>
                Synchronizacja na żywo
              </span>
            </div>

            <!-- Karta dobranego filmu -->
            <div id="group-movie-card"<?= $currentMovie === null ? ' hidden' : '' ?>>
              <div class="relative grid aspect-[16/9] place-items-center overflow-hidden bg-raised">
                <div
                  id="group-movie-poster-fallback"
                  class="grid justify-items-center gap-2 text-sm text-muted"
                  <?= ($currentMovie !== null && !empty($currentMovie['poster'])) ? ' hidden' : '' ?>
                >
                  <svg class="icon size-10 text-accent" aria-hidden="true"><use href="#icon-film"/></svg>
                  Brak plakatu
                </div>
                <img
                  id="group-movie-poster"
                  src="<?= ($currentMovie !== null && !empty($currentMovie['poster'])) ? e((string) $currentMovie['poster']) : '' ?>"
                  alt=""
                  width="640"
                  height="360"
                  class="movie-poster"
                  <?= ($currentMovie !== null && !empty($currentMovie['poster'])) ? '' : ' hidden' ?>
                >
              </div>

              <div class="p-4 sm:p-5 lg:p-6">
                <p id="group-movie-match" class="text-sm font-semibold text-match lg:text-base">
                  <?php if ($currentMovie !== null): ?>
                    <?= e(!empty($currentMovie['match']) ? 'Wspólne dopasowanie · ' . $currentMovie['match'] : 'Wspólne dopasowanie') ?>
                  <?php endif; ?>
                </p>
                <h3 id="group-movie-title" class="mt-1 text-2xl font-bold leading-tight tracking-tight wrap-anywhere lg:text-3xl">
                  <?= $currentMovie !== null ? e((string) $currentMovie['title']) : '' ?>
                </h3>
                <p id="group-movie-meta" class="mt-1 text-sm text-muted lg:text-base">
                  <?= $currentMovie !== null ? e((string) ($currentMovie['meta'] ?? '')) : '' ?>
                </p>
                <p id="group-movie-reason" class="mt-1 text-xs text-muted lg:text-sm">
                  <?php if ($currentMovie !== null): ?>
                    <?= e((string) ($currentMovie['reason'] ?? 'Dopasowane wspólnie dla grupy')) ?>
                    <?php if (!empty($currentMovie['picked_by'])): ?>
                      · Dobrał(a): <?= e((string) $currentMovie['picked_by']) ?>
                    <?php endif; ?>
                  <?php endif; ?>
                </p>

                <div class="mt-5 grid gap-2.5 sm:grid-cols-2">
                  <form action="api/group_match.php" method="post" data-group-match-form="next" class="contents">
                    <?= csrf_field() ?>
                    <input type="hidden" name="group_id" value="<?= e((string) $groupInfo['id']) ?>">
                    <input type="hidden" name="mode" value="next">
                    <button type="submit" id="btn-group-match-next" class="action action-primary min-h-12 w-full sm:col-span-2 lg:min-h-13">
                      Dopasuj inny film
                    </button>
                  </form>

                  <form action="api/group_match.php" method="post" data-group-match-form="random" class="contents">
                    <?= csrf_field() ?>
                    <input type="hidden" name="group_id" value="<?= e((string) $groupInfo['id']) ?>">
                    <input type="hidden" name="mode" value="random">
                    <button type="submit" id="btn-group-match-random" class="action action-outline min-h-11 w-full text-sm">
                      <svg class="icon size-4" aria-hidden="true"><use href="#icon-shuffle"/></svg>
                      Losuj z dopasowanych
                    </button>
                  </form>

                  <a
                    id="group-movie-details-link"
                    href="<?= $currentMovie !== null ? e((string) $currentMovie['details_url']) : '#' ?>"
                    class="action action-outline min-h-11 w-full text-sm"
                  >
                    Pokaż szczegóły filmu
                  </a>
                </div>
              </div>
            </div>

            <!-- Stan pusty / przed pierwszym doborem lub po wyczerpaniu puli -->
            <div id="group-movie-empty" class="p-6 text-center sm:p-8"<?= $currentMovie !== null ? ' hidden' : '' ?>>
              <span class="mx-auto grid size-14 place-items-center rounded-2xl bg-raised text-accent">
                <svg class="icon size-8" aria-hidden="true"><use href="#icon-film"/></svg>
              </span>
              <h3 id="group-movie-empty-title" class="mt-3 text-xl font-bold lg:text-2xl">
                <?= $groupInfo['rejected_count'] > 0 ? 'Wszystkie propozycje zostały sprawdzone' : 'Gotowi na wspólny seans?' ?>
              </h3>
              <p id="group-movie-empty-desc" class="mx-auto mt-1.5 max-w-md text-sm text-muted">
                <?= $groupInfo['rejected_count'] > 0
                    ? 'Zresetuj listę odrzuconych filmów w tej grupie, aby ponownie dobrać wspólny tytuł.'
                    : 'Algorytm połączy preferencje wszystkich uczestników pokoju i wykluczy obejrzane już tytuły.' ?>
              </p>

              <div class="mx-auto mt-5 grid max-w-sm gap-2.5">
                <form action="api/group_match.php" method="post" data-group-match-form="match">
                  <?= csrf_field() ?>
                  <input type="hidden" name="group_id" value="<?= e((string) $groupInfo['id']) ?>">
                  <input type="hidden" name="mode" value="match">
                  <button
                    type="submit"
                    id="btn-group-match-start"
                    class="action action-primary min-h-12 w-full"
                    <?= $groupInfo['rejected_count'] > 0 ? ' hidden' : '' ?>
                  >
                    Dopasuj film dla grupy
                  </button>
                </form>

                <form action="api/group_match.php" method="post" data-group-match-form="reset">
                  <?= csrf_field() ?>
                  <input type="hidden" name="group_id" value="<?= e((string) $groupInfo['id']) ?>">
                  <input type="hidden" name="mode" value="reset">
                  <button
                    type="submit"
                    id="btn-group-match-reset"
                    class="action action-primary min-h-12 w-full"
                    <?= $groupInfo['rejected_count'] > 0 ? '' : ' hidden' ?>
                  >
                    Zresetuj odrzucone i dobierz ponownie
                  </button>
                </form>
              </div>
            </div>
          </section>

          <!-- PRAWA KOLUMNA: Kod/Link, Uczestnicy, Prośby i Dodawanie -->
          <div class="grid gap-5">
            <!-- Kod lobby i link zaproszeniowy -->
            <section aria-labelledby="invite-share-title" class="card-surface rounded-2xl p-4 sm:p-5">
              <h2 id="invite-share-title" class="text-lg font-bold">Zaproś kodem lub linkiem</h2>
              <p class="mt-1 text-xs text-muted">
                Każdy znajomy z tym losowym kodem lub linkiem może od razu dołączyć do pokoju.
              </p>

              <div class="mt-3 flex flex-wrap items-center justify-between gap-2 rounded-xl border border-line bg-page/70 px-3.5 py-2.5">
                <div>
                  <span class="block text-[0.7rem] tracking-wide text-muted uppercase">Kod lobby</span>
                  <strong id="group-invite-code-text" class="font-mono text-xl font-bold tracking-[0.16em] text-focus">
                    <?= e($groupInfo['invite_code']) ?>
                  </strong>
                </div>
                <button
                  type="button"
                  id="copy-invite-code-btn"
                  data-copy-value="<?= e($groupInfo['invite_code']) ?>"
                  class="action action-outline min-h-10 px-3 text-xs"
                >
                  <svg class="icon size-4" aria-hidden="true"><use href="#icon-copy"/></svg>
                  Kopiuj kod
                </button>
              </div>

              <div class="mt-2.5 grid gap-2">
                <button
                  type="button"
                  id="copy-invite-link-btn"
                  data-copy-value="<?= e($groupInfo['invite_url']) ?>"
                  class="action action-outline min-h-11 w-full text-sm"
                >
                  <svg class="icon size-4" aria-hidden="true"><use href="#icon-link"/></svg>
                  Skopiuj link zaproszenia
                </button>
                <p id="copy-invite-feedback" role="status" class="text-xs text-match empty:sr-only"></p>
              </div>
            </section>

            <!-- Lista uczestników -->
            <section aria-labelledby="members-card-title" class="card-surface rounded-2xl p-4 sm:p-5">
              <div class="flex items-center justify-between gap-2">
                <h2 id="members-card-title" class="text-lg font-bold">Uczestnicy</h2>
                <span id="members-count-pill" class="rounded-full bg-raised px-2.5 py-0.5 text-xs font-semibold text-muted">
                  <?= e($groupInfo['member_count_label']) ?>
                </span>
              </div>

              <ul id="group-members-list" class="mt-3 grid gap-2">
                <?php foreach ($members as $member): ?>
                  <li class="flex flex-wrap items-center justify-between gap-2 rounded-xl border border-line bg-raised/70 px-3 py-2.5">
                    <div class="flex min-w-0 items-center gap-2">
                      <svg class="icon size-5 shrink-0 text-accent" aria-hidden="true"><use href="#icon-profile"/></svg>
                      <span class="font-semibold wrap-anywhere">
                        <?= e($member['username']) ?><?= $member['is_me'] ? ' (Ty)' : '' ?>
                      </span>
                    </div>
                    <div class="flex items-center gap-2">
                      <?php if ($member['is_admin']): ?>
                        <span class="rounded-lg bg-selected px-2 py-0.5 text-xs font-semibold text-focus">Administrator</span>
                      <?php elseif ($isAdmin): ?>
                        <form action="api/group_actions.php" method="post" data-group-action-form data-confirm-text="<?= e('Usunąć użytkownika ' . $member['username'] . ' z grupy?') ?>">
                          <?= csrf_field() ?>
                          <input type="hidden" name="action" value="remove_member">
                          <input type="hidden" name="group_id" value="<?= e((string) $groupInfo['id']) ?>">
                          <input type="hidden" name="target_user_id" value="<?= e((string) $member['id']) ?>">
                          <input type="hidden" name="return_to" value="<?= e('group.php?id=' . $groupInfo['id']) ?>">
                          <button type="submit" class="action action-outline min-h-9 px-2.5 text-xs text-error">Usuń</button>
                        </form>
                      <?php endif; ?>
                    </div>
                  </li>
                <?php endforeach; ?>
              </ul>
            </section>

            <!-- Panel zależny od roli: ADMIN (prośby + dodaj) vs CZŁONEK (wyślij prośbę + status próśb) -->
            <section id="group-admin-requests-section" aria-labelledby="admin-requests-title" class="card-surface rounded-2xl p-4 sm:p-5"<?= (!$isAdmin || $pendingRequests === []) ? ' hidden' : '' ?>>
              <div class="flex items-center justify-between gap-2">
                <h2 id="admin-requests-title" class="text-lg font-bold">Prośby o dodanie</h2>
                <span id="admin-requests-count" class="rounded-full bg-match px-2.5 py-0.5 text-xs font-bold text-page">
                  <?= e((string) count($pendingRequests)) ?>
                </span>
              </div>
              <p class="mt-1 text-xs text-muted">Członkowie grupy proszą o dodanie następujących osób:</p>

              <ul id="admin-requests-list" class="mt-3 grid gap-2.5">
                <?php foreach ($pendingRequests as $req): ?>
                  <li class="rounded-xl border border-line bg-raised/70 p-3">
                    <p class="text-sm wrap-anywhere">
                      <strong class="text-ink"><?= e($req['requester_username']) ?></strong>
                      prosi o dodanie:
                      <strong class="text-focus"><?= e($req['target_username']) ?></strong>
                    </p>
                    <div class="mt-2.5 flex flex-wrap gap-2">
                      <form action="api/group_actions.php" method="post" data-group-action-form>
                        <?= csrf_field() ?>
                        <input type="hidden" name="action" value="review_member_request">
                        <input type="hidden" name="group_id" value="<?= e((string) $groupInfo['id']) ?>">
                        <input type="hidden" name="request_id" value="<?= e((string) $req['id']) ?>">
                        <input type="hidden" name="decision" value="approve">
                        <input type="hidden" name="return_to" value="<?= e('group.php?id=' . $groupInfo['id']) ?>">
                        <button type="submit" class="action action-primary min-h-9 px-3 text-xs">Zaakceptuj i wyślij zaproszenie</button>
                      </form>
                      <form action="api/group_actions.php" method="post" data-group-action-form>
                        <?= csrf_field() ?>
                        <input type="hidden" name="action" value="review_member_request">
                        <input type="hidden" name="group_id" value="<?= e((string) $groupInfo['id']) ?>">
                        <input type="hidden" name="request_id" value="<?= e((string) $req['id']) ?>">
                        <input type="hidden" name="decision" value="reject">
                        <input type="hidden" name="return_to" value="<?= e('group.php?id=' . $groupInfo['id']) ?>">
                        <button type="submit" class="action action-outline min-h-9 px-3 text-xs">Odrzuć</button>
                      </form>
                    </div>
                  </li>
                <?php endforeach; ?>
              </ul>
            </section>

            <!-- Zapraszanie użytkownika (Admin) / Prośba o zaproszenie użytkownika (Członek) -->
            <section aria-labelledby="member-invite-panel-title" class="card-surface rounded-2xl p-4 sm:p-5">
              <h2 id="member-invite-panel-title" class="text-lg font-bold">
                <?= $isAdmin ? 'Zaproś użytkownika do grupy' : 'Poproś o zaproszenie użytkownika' ?>
              </h2>
              <p id="member-invite-panel-desc" class="mt-1 text-xs text-muted">
                <?= $isAdmin
                    ? 'Wyślij zaproszenie po nazwie użytkownika, loginie (e-mail) lub z listy znajomych. Zaproszona osoba musi je potwierdzić, aby dołączyć.'
                    : 'Nie jesteś administratorem — możesz wysłać prośbę do administratora o wysłanie zaproszenia do wybranej osoby.' ?>
              </p>

              <form
                id="group-member-add-form"
                action="api/group_actions.php"
                method="post"
                data-group-action-form
                class="mt-3 grid gap-2.5 sm:grid-cols-[minmax(0,1fr)_auto]"
              >
                <?= csrf_field() ?>
                <input type="hidden" name="action" id="group-member-form-action" value="<?= $isAdmin ? 'invite_member' : 'request_add_member' ?>">
                <input type="hidden" name="group_id" value="<?= e((string) $groupInfo['id']) ?>">
                <input type="hidden" name="return_to" value="<?= e('group.php?id=' . $groupInfo['id']) ?>">
                <label for="group-member-identifier" class="sr-only">Nazwa użytkownika lub login (e-mail)</label>
                <input
                  id="group-member-identifier"
                  name="identifier"
                  type="text"
                  maxlength="255"
                  autocomplete="off"
                  autocapitalize="none"
                  spellcheck="false"
                  placeholder="Nazwa użytkownika lub login"
                  class="auth-input"
                  required
                >
                <button type="submit" id="group-member-form-submit" class="action action-primary min-h-12 px-4 text-sm">
                  <?= $isAdmin ? 'Wyślij zaproszenie' : 'Wyślij prośbę' ?>
                </button>
              </form>

              <!-- Szybki wybór ze znajomych -->
              <div id="invitable-friends-wrapper" class="mt-4 border-t border-line/70 pt-3.5"<?= $invitableFriends === [] ? ' hidden' : '' ?>>
                <p class="text-xs font-semibold text-muted">Twoi znajomi (szybkie zaproszenie):</p>
                <ul id="invitable-friends-list" class="mt-2 flex flex-wrap gap-2">
                  <?php foreach ($invitableFriends as $friend): ?>
                    <li>
                      <form action="api/group_actions.php" method="post" data-group-action-form>
                        <?= csrf_field() ?>
                        <input type="hidden" name="action" value="<?= $isAdmin ? 'invite_member' : 'request_add_member' ?>">
                        <input type="hidden" name="group_id" value="<?= e((string) $groupInfo['id']) ?>">
                        <input type="hidden" name="target_user_id" value="<?= e((string) $friend['id']) ?>">
                        <input type="hidden" name="return_to" value="<?= e('group.php?id=' . $groupInfo['id']) ?>">
                        <button type="submit" class="inline-flex min-h-9 items-center gap-1.5 rounded-xl border border-line bg-raised px-3 py-1.5 text-xs font-semibold text-ink hover:border-accent hover:bg-selected">
                          <svg class="icon size-3.5 text-accent" aria-hidden="true"><use href="#icon-plus"/></svg>
                          <?= e($friend['username']) ?>
                        </button>
                      </form>
                    </li>
                  <?php endforeach; ?>
                </ul>
              </div>

              <!-- Wysłane zaproszenia oczekujące na potwierdzenie (dla administratora) -->
              <div id="admin-invitations-wrapper" class="mt-4 border-t border-line/70 pt-3.5"<?= (!$isAdmin || $pendingInvitations === []) ? ' hidden' : '' ?>>
                <p class="text-xs font-semibold text-muted">Wysłane zaproszenia (czekają na potwierdzenie):</p>
                <ul id="admin-invitations-list" class="mt-2 grid gap-2">
                  <?php foreach ($pendingInvitations as $inv): ?>
                    <li class="flex flex-wrap items-center justify-between gap-2 rounded-xl border border-line/80 bg-page/50 px-3 py-2 text-xs">
                      <span class="font-semibold text-ink wrap-anywhere"><?= e($inv['invited_username']) ?></span>
                      <div class="flex items-center gap-2">
                        <span class="text-accent">Oczekuje na potwierdzenie</span>
                        <form action="api/group_actions.php" method="post" data-group-action-form>
                          <?= csrf_field() ?>
                          <input type="hidden" name="action" value="cancel_group_invite">
                          <input type="hidden" name="group_id" value="<?= e((string) $groupInfo['id']) ?>">
                          <input type="hidden" name="invitation_id" value="<?= e((string) $inv['id']) ?>">
                          <input type="hidden" name="return_to" value="<?= e('group.php?id=' . $groupInfo['id']) ?>">
                          <button type="submit" class="rounded-lg border border-line px-2 py-1 text-muted hover:text-ink">Anuluj</button>
                        </form>
                      </div>
                    </li>
                  <?php endforeach; ?>
                </ul>
              </div>

              <!-- Status własnych próśb dla nie-administratora -->
              <div id="my-requests-wrapper" class="mt-4 border-t border-line/70 pt-3.5"<?= ($isAdmin || $myRequests === []) ? ' hidden' : '' ?>>
                <p class="text-xs font-semibold text-muted">Twoje wysłane prośby do administratora:</p>
                <ul id="my-requests-list" class="mt-2 grid gap-2">
                  <?php foreach ($myRequests as $mReq): ?>
                    <li class="flex flex-wrap items-center justify-between gap-2 rounded-xl border border-line/80 bg-page/50 px-3 py-2 text-xs">
                      <span class="font-semibold text-ink wrap-anywhere"><?= e($mReq['target_username']) ?></span>
                      <div class="flex items-center gap-2">
                        <?php if ($mReq['status'] === 'pending'): ?>
                          <span class="text-accent">Oczekuje na akceptację</span>
                          <form action="api/group_actions.php" method="post" data-group-action-form>
                            <?= csrf_field() ?>
                            <input type="hidden" name="action" value="cancel_member_request">
                            <input type="hidden" name="group_id" value="<?= e((string) $groupInfo['id']) ?>">
                            <input type="hidden" name="request_id" value="<?= e((string) $mReq['id']) ?>">
                            <input type="hidden" name="return_to" value="<?= e('group.php?id=' . $groupInfo['id']) ?>">
                            <button type="submit" class="rounded-lg border border-line px-2 py-1 text-muted hover:text-ink">Anuluj</button>
                          </form>
                        <?php elseif ($mReq['status'] === 'approved'): ?>
                          <span class="text-match">Zaakceptowana</span>
                        <?php else: ?>
                          <span class="text-error">Odrzucona</span>
                        <?php endif; ?>
                      </div>
                    </li>
                  <?php endforeach; ?>
                </ul>
              </div>
            </section>
          </div>
        </div>

        <script id="group-room-config" type="application/json"><?= $roomConfigJson !== false ? $roomConfigJson : '{}' ?></script>
      </section>

      <!-- Dialog potwierdzenia wyjścia z grupy -->
      <?php if (!$isAdmin): ?>
        <dialog id="leave-group-dialog" class="rating-dialog card-surface" aria-labelledby="leave-group-title" aria-describedby="leave-group-desc">
          <h2 id="leave-group-title" class="text-2xl font-bold tracking-tight">Wyjść z grupy?</h2>
          <p id="leave-group-desc" class="mt-2 text-sm text-muted">
            Opuścisz grupę <strong class="text-ink"><?= e($groupInfo['name']) ?></strong>. Aby wrócić, będziesz potrzebować kodu lub linku zaproszeniowego albo dodania przez administratora.
          </p>
          <form action="api/group_actions.php" method="post" class="mt-5 grid grid-cols-2 gap-2.5">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="leave_group">
            <input type="hidden" name="group_id" value="<?= e((string) $groupInfo['id']) ?>">
            <input type="hidden" name="return_to" value="groups.php">
            <button type="button" id="cancel-leave-group-dialog" class="action action-outline min-h-12" autofocus>Anuluj</button>
            <button type="submit" class="action min-h-12 border border-error bg-error text-page hover:bg-error/90">Wyjdź z grupy</button>
          </form>
        </dialog>
      <?php endif; ?>
    <?php endif; ?>
<?php
require __DIR__ . '/templates/footer.php';
