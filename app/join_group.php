<?php
declare(strict_types=1);

require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/config/auth.php';
require_once __DIR__ . '/config/groups_repository.php';

start_session();

$user = current_user();
$rawCode = '';
if (isset($_GET['code']) && is_string($_GET['code'])) {
    $rawCode = $_GET['code'];
} elseif (isset($_POST['code']) && is_string($_POST['code'])) {
    $rawCode = $_POST['code'];
}

$code = normalize_invite_code($rawCode);
$group = null;
$dbError = null;
$joinError = null;

try {
    $pdo = get_db();
    if ($code !== '') {
        $group = fetch_group_by_invite_code($pdo, $code);
    }

    // Jeśli zalogowany użytkownik już jest członkiem tej grupy — od razu przenieś do pokoju.
    if ($user !== null && $group !== null) {
        if (fetch_group_membership($pdo, (int) $group['id'], $user['id']) !== null) {
            header('Location: group.php?id=' . (int) $group['id']);
            exit;
        }
    }

    // Obsługa 1-kliknięcia "Dołącz do grupy" (POST)
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && $user !== null) {
        $csrf = isset($_POST['csrf_token']) && is_string($_POST['csrf_token']) ? $_POST['csrf_token'] : null;
        if (!verify_csrf($csrf)) {
            $joinError = tr('Sesja formularza wygasła. Odśwież stronę i spróbuj ponownie.', 'Form session expired. Refresh the page and try again.');
        } else {
            $res = join_group_by_code($pdo, $user['id'], $code);
            if ($res['ok'] && isset($res['group_id'])) {
                set_flash('group_notice', $res['message']);
                header('Location: group.php?id=' . (int) $res['group_id']);
                exit;
            }
            $joinError = $res['message'];
        }
    }
} catch (PDOException $exception) {
    error_log('MovieMatch join_group.php DB error: ' . $exception->getMessage());
    $dbError = tr('Nie udało się sprawdzić zaproszenia. Spróbuj ponownie za chwilę.', 'Failed to verify the invitation. Please try again in a moment.');
}

$nextSelfUrl = $code !== '' ? 'join_group.php?code=' . rawurlencode($code) : 'groups.php';
$pageTitle = $group !== null
    ? tr('Zaproszenie do grupy :name — MovieMatch', 'Invitation to :name — MovieMatch', ['name' => $group['name']])
    : tr('Zaproszenie do grupy — MovieMatch', 'Group invitation — MovieMatch');
$activeNav = 'groups';
$searchQuery = '';
$catalogHref = 'movies.php';
$mainId = 'join-group-content';

require __DIR__ . '/templates/header.php';
?>
    <section aria-labelledby="join-card-title" class="mx-auto mt-4 max-w-lg lg:mt-10">
      <?php if ($dbError !== null): ?>
        <div class="card-surface rounded-2xl p-6 text-center sm:p-8">
          <h1 id="join-card-title" class="text-2xl font-bold"><?= e(tr('Błąd połączenia', 'Connection error')) ?></h1>
          <p class="mt-2 text-sm text-error"><?= e($dbError) ?></p>
          <a href="groups.php" class="action action-outline mt-5 w-full"><?= e(tr('Wróć do grup', 'Back to groups')) ?></a>
        </div>
      <?php elseif ($group === null): ?>
        <!-- Widok wygasłego lub niepoprawnego zaproszenia (makieta 12) -->
        <div class="card-surface rounded-2xl p-6 text-center sm:p-8">
          <span class="mx-auto grid size-16 place-items-center rounded-full bg-raised text-accent">
            <svg class="icon size-9" aria-hidden="true"><use href="#icon-clock"/></svg>
          </span>
          <h1 id="join-card-title" class="mt-4 text-2xl font-bold lg:text-3xl"><?= e(tr('Zaproszenie wygasło', 'Invitation expired')) ?></h1>
          <p class="mt-2 text-sm text-muted lg:text-base">
            <?= e(tr('Podany kod lub link zaproszeniowy jest nieprawidłowy albo tymczasowe lobby wygasło po 6 godzinach nieaktywności. Poproś administratora grupy o nowy link.', 'This invite code or link is invalid, or the temporary lobby expired after 6 hours of inactivity. Ask the group admin for a new link.')) ?>
          </p>
          <div class="mt-6 grid gap-2.5">
            <a href="groups.php" class="action action-primary min-h-12 w-full"><?= e(tr('Wróć do grup', 'Back to groups')) ?></a>
            <a href="index.php" class="action action-outline min-h-12 w-full"><?= e(tr('Strona główna', 'Home page')) ?></a>
          </div>
        </div>
      <?php else: ?>
        <!-- Widok aktywnego zaproszenia do grupy / lobby (makieta 09) -->
        <div class="card-surface rounded-2xl p-6 text-center sm:p-8">
          <span class="mx-auto grid size-16 place-items-center rounded-full bg-selected text-focus">
            <svg class="icon size-9" aria-hidden="true"><use href="#icon-group"/></svg>
          </span>
          <p class="mt-4 text-sm font-semibold text-accent"><?= e(tr('Zaproszenie do grupy', 'Group invitation')) ?></p>
          <h1 id="join-card-title" class="mt-1 text-3xl font-bold tracking-tight wrap-anywhere">
            <?= e($group['name']) ?>
          </h1>
          <p class="mt-2 text-sm text-muted lg:text-base"><?= e($group['summary']) ?></p>
          <p class="mt-1 text-xs text-muted">
            <?= e(tr('Założyciel:', 'Creator:')) ?> <strong class="text-ink"><?= e($group['creator_username']) ?></strong> · <?= e(tr('Kod:', 'Code:')) ?> <span class="font-mono text-ink"><?= e($group['invite_code']) ?></span>
          </p>

          <?php if ($joinError !== null): ?>
            <p role="alert" class="mt-3 text-sm text-error"><?= e($joinError) ?></p>
          <?php endif; ?>

          <?php if ($user !== null): ?>
            <form action="join_group.php?code=<?= e(rawurlencode($group['invite_code'])) ?>" method="post" class="mt-6 grid gap-2.5">
              <?= csrf_field() ?>
              <input type="hidden" name="code" value="<?= e($group['invite_code']) ?>">
              <button type="submit" class="action action-primary min-h-12 w-full text-base lg:min-h-14 lg:text-lg">
                <?= e(tr('Dołącz do grupy', 'Join group')) ?>
              </button>
              <a href="groups.php" class="action action-outline min-h-12 w-full"><?= e(tr('Anuluj', 'Cancel')) ?></a>
            </form>
          <?php else: ?>
            <p class="mt-4 text-sm text-muted">
              <?= e(tr('Zaloguj się, aby dołączyć do pokoju i wspólnie dobrać film.', 'Sign in to join the room and pick a movie together.')) ?>
            </p>
            <div class="mt-5 grid gap-2.5">
              <a href="<?= e('login.php?next=' . rawurlencode($nextSelfUrl)) ?>" class="action action-primary min-h-12 w-full text-base">
                <?= e(tr('Zaloguj się i dołącz', 'Sign in and join')) ?>
              </a>
              <a href="register.php" class="action action-outline min-h-12 w-full"><?= e(tr('Załóż konto', 'Create account')) ?></a>
            </div>
          <?php endif; ?>
        </div>
      <?php endif; ?>
    </section>
<?php
require __DIR__ . '/templates/footer.php';
