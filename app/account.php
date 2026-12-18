<?php
declare(strict_types=1);

require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/config/auth.php';
require_once __DIR__ . '/config/movies_repository.php';
require_once __DIR__ . '/config/profile_repository.php';
require_once __DIR__ . '/config/rate_limiter.php';

start_session();
$user = require_login('account.php');

$account = null;
$profileSummary = null;
$dbError = false;
$deleteError = '';
$openDeleteDialog = false;

try {
    $pdo = get_db();
    $account = fetch_user_account_info($pdo, $user['id']);
    if ($account !== null) {
        $profileSummary = fetch_user_profile_by_id($pdo, $user['id']);
    }

    if ($account === null) {
        logout_user();
        start_session();
        set_flash('login_notice', tr('Sesja wygasła. Zaloguj się ponownie.', 'Your session has expired. Please sign in again.'));
        if (wants_json()) {
            json_response(['ok' => false, 'error' => tr('Konto nie istnieje.', 'Account does not exist.'), 'redirect' => 'login.php'], 401);
        }
        header('Location: login.php');
        exit;
    }

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $action = isset($_POST['action']) && is_string($_POST['action']) ? trim($_POST['action']) : '';
        $csrf = isset($_POST['csrf_token']) && is_string($_POST['csrf_token']) ? $_POST['csrf_token'] : null;

        if ($action === 'delete_account') {
            $openDeleteDialog = true;
            $password = isset($_POST['password']) && is_string($_POST['password']) ? $_POST['password'] : '';
            $deleteLimitKey = (string) $user['id'];

            if (!verify_csrf($csrf)) {
                $deleteError = tr(
                    'Sesja formularza wygasła. Odśwież stronę i spróbuj ponownie.',
                    'Your form session has expired. Refresh the page and try again.'
                );
                if (wants_json()) {
                    json_response(['ok' => false, 'error' => $deleteError], 403);
                }
            } else {
                $deleteLimit = rate_limit_check('delete_account', $deleteLimitKey, 5, 900);
                if (!$deleteLimit['allowed']) {
                    http_response_code(429);
                    header('Retry-After: ' . $deleteLimit['retry_after']);
                    $deleteError = tr(
                        'Zbyt wiele nieudanych prób potwierdzenia hasła. Spróbuj ponownie za :time.',
                        'Too many failed password confirmation attempts. Please try again in :time.',
                        ['time' => format_retry_after_pl($deleteLimit['retry_after'])]
                    );
                    if (wants_json()) {
                        json_response(['ok' => false, 'error' => $deleteError], 429);
                    }
                } elseif ($password === '') {
                    $deleteError = tr(
                        'Wpisz swoje obecne hasło, aby potwierdzić usunięcie konta.',
                        'Enter your current password to confirm account deletion.'
                    );
                    if (wants_json()) {
                        json_response(['ok' => false, 'error' => $deleteError], 422);
                    }
                } elseif (!password_verify($password, $account['password_hash'])) {
                    rate_limit_hit('delete_account', $deleteLimitKey, 5, 900);
                    $deleteError = tr(
                        'Nieprawidłowe hasło. Konto nie zostało usunięte.',
                        'Incorrect password. Your account was not deleted.'
                    );
                    if (wants_json()) {
                        json_response(['ok' => false, 'error' => $deleteError], 422);
                    }
                } else {
                    $avatarPathToDelete = is_array($profileSummary) && isset($profileSummary['avatar_path']) && is_string($profileSummary['avatar_path'])
                        ? $profileSummary['avatar_path']
                        : null;
                    delete_user_account($pdo, $user['id']);
                    delete_avatar_file($avatarPathToDelete);
                    rate_limit_clear('delete_account', $deleteLimitKey);
                    logout_user();
                    start_session();
                    set_flash(
                        'logout_notice',
                        tr(
                            'Twoje konto oraz wszystkie powiązane dane (oceny, ankieta i profil rekomendacji) zostały trwale usunięte.',
                            'Your account and all associated data (ratings, survey, and recommendation profile) have been permanently deleted.'
                        )
                    );

                    if (wants_json()) {
                        json_response(['ok' => true, 'redirect' => 'login.php']);
                    }

                    header('Location: login.php');
                    exit;
                }
            }
        }
    }
} catch (Throwable $exception) {
    error_log('MovieMatch account.php error: ' . $exception->getMessage());
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $openDeleteDialog = true;
        $deleteError = tr(
            'Nie udało się usunąć konta z powodu błędu serwera. Spróbuj ponownie za chwilę.',
            'Unable to delete your account due to a server error. Please try again in a moment.'
        );
        if (wants_json()) {
            json_response(['ok' => false, 'error' => $deleteError], 500);
        }
    } else {
        $dbError = true;
    }
}

$createdAtFormatted = '';
if ($account !== null && $account['created_at'] !== '') {
    try {
        $dt = new DateTimeImmutable($account['created_at']);
        $createdAtFormatted = $dt->format(is_english() ? 'M j, Y' : 'd.m.Y');
    } catch (Exception) {
        $createdAtFormatted = $account['created_at'];
    }
}

$pageTitle = tr('Ustawienia konta — MovieMatch', 'Account settings — MovieMatch');
$activeNav = 'account';
$searchQuery = '';
$catalogHref = 'movies.php';
$mainId = 'account-content';
$extraScripts = ['js/account-php.js'];

$afterFooterHtml = '';
if ($account !== null) {
    ob_start();
    ?>
  <dialog
    id="account-delete-dialog"
    class="rating-dialog card-surface"
    aria-labelledby="account-confirm-title"
    aria-describedby="account-confirm-description"
    data-open-on-load="<?= $openDeleteDialog ? '1' : '0' ?>"
  >
    <header class="flex items-start justify-between gap-3">
      <h2 id="account-confirm-title" class="text-[1.5rem] leading-tight font-bold tracking-tight lg:text-[1.75rem]">
        <?= e(tr('Usunąć konto na stałe?', 'Permanently delete account?')) ?>
      </h2>
      <button
        type="button"
        class="grid size-11 shrink-0 place-items-center rounded-xl border border-control/60 bg-raised hover:bg-ink/8"
        aria-label="<?= e(tr('Zamknij okno', 'Close dialog')) ?>"
        data-close-account-dialog
      >
        <svg class="icon size-6" aria-hidden="true"><use href="#icon-close"/></svg>
      </button>
    </header>

    <p id="account-confirm-description" class="mt-2.5 text-sm leading-6 text-muted">
      <?= e(tr(
          'Tej operacji nie można cofnąć. Z bazy zostaną trwale usunięte Twoje konto, wszystkie wystawione oceny filmów (:count), odpowiedzi z ankiety, odrzucone propozycje oraz profil rekomendacji.',
          'This action cannot be undone. Your account, all your movie ratings (:count), survey responses, dismissed recommendations, and recommendation profile will be permanently deleted.',
          ['count' => format_int_localized((int) $account['rated_movies_count'])]
      )) ?>
    </p>

    <form id="account-delete-form" action="account.php" method="post" class="mt-4 grid gap-3.5">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="delete_account">

      <div>
        <label for="account-delete-password" class="block text-sm font-semibold">
          <?= e(tr('Potwierdź obecnym hasłem', 'Confirm with your current password')) ?>
        </label>
        <input
          id="account-delete-password"
          name="password"
          type="password"
          autocomplete="current-password"
          required
          aria-invalid="<?= $deleteError !== '' ? 'true' : 'false' ?>"
          aria-describedby="account-delete-error"
          placeholder="<?= e(tr('Wpisz swoje hasło', 'Enter your password')) ?>"
          class="auth-input mt-1.5"
        >
        <p id="account-delete-error" role="alert" class="mt-1.5 text-sm text-error empty:sr-only"><?= e($deleteError) ?></p>
      </div>

      <div class="mt-1 grid gap-2.5 sm:grid-cols-2">
        <button type="button" class="action action-outline min-h-12" data-close-account-dialog><?= e(tr('Anuluj', 'Cancel')) ?></button>
        <button
          id="account-delete-submit"
          type="submit"
          class="action min-h-12 border border-error bg-error text-page hover:bg-error/90 disabled:opacity-60"
        ><?= e(tr('Usuń konto na stałe', 'Delete account permanently')) ?></button>
      </div>
    </form>
  </dialog>
    <?php
    $afterFooterHtml = (string) ob_get_clean();
}

require __DIR__ . '/templates/header.php';
?>
    <section aria-labelledby="account-title" class="max-w-3xl">
      <div class="px-1 lg:px-2">
        <h1 id="account-title" tabindex="-1" class="app-title"><?= e(tr('Ustawienia konta', 'Account settings')) ?></h1>
        <p class="mt-1.5 text-sm text-muted lg:mt-2 lg:text-base">
          <?= e(tr('Zarządzaj swoim kontem MovieMatch. Kolejne opcje ustawień pojawią się w następnych aktualizacjach.', 'Manage your MovieMatch account. More settings will arrive in upcoming updates.')) ?>
        </p>
      </div>

      <?php if ($dbError || $account === null): ?>
        <div class="card-surface mt-5 rounded-2xl p-5">
          <p class="text-sm text-error"><?= e(tr('Nie udało się wczytać danych konta. Spróbuj ponownie za chwilę.', 'Unable to load account details. Please try again in a moment.')) ?></p>
          <a href="account.php" class="action action-outline mt-3"><?= e(tr('Spróbuj ponownie', 'Try again')) ?></a>
        </div>
      <?php else: ?>
        <?php if ($profileSummary !== null): ?>
          <section aria-labelledby="account-profile-title" class="card-surface mt-5 rounded-2xl p-5 lg:mt-6 lg:p-6">
            <div class="flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between">
              <div class="flex min-w-0 items-center gap-3.5">
                <?php if ($profileSummary['avatar_url'] !== null): ?>
                  <img
                    src="<?= e((string) $profileSummary['avatar_url']) ?>"
                    alt="<?= e(tr('Twoje zdjęcie profilowe', 'Your profile picture')) ?>"
                    width="64"
                    height="64"
                    class="size-16 shrink-0 rounded-full border border-line bg-raised object-cover"
                  >
                <?php else: ?>
                  <div aria-hidden="true" class="grid size-16 shrink-0 place-items-center rounded-full border border-line bg-selected text-xl font-bold text-accent">
                    <?= e((string) $profileSummary['avatar_initial']) ?>
                  </div>
                <?php endif; ?>
                <div class="min-w-0">
                  <h2 id="account-profile-title" class="text-xl font-bold text-ink"><?= e(tr('Profil publiczny', 'Public profile')) ?></h2>
                  <p class="mt-0.5 text-sm text-muted">
                    <?= e(tr('Zdjęcie profilowe, opis, wiek oraz linki do Facebooka, Instagrama, Steama i Discorda.', 'Profile picture, bio, age, and links to Facebook, Instagram, Steam, and Discord.')) ?>
                  </p>
                </div>
              </div>
              <div class="flex shrink-0 flex-wrap gap-2">
                <a href="profile.php" class="action action-outline min-h-11 px-4 text-sm"><?= e(tr('Zobacz profil', 'View profile')) ?></a>
                <a href="edit_profile.php" class="action action-primary min-h-11 px-4 text-sm">
                  <svg class="icon size-4" aria-hidden="true"><use href="#icon-edit"/></svg>
                  <?= e(tr('Edytuj profil', 'Edit profile')) ?>
                </a>
              </div>
            </div>
          </section>
        <?php endif; ?>

        <section aria-labelledby="account-info-title" class="card-surface mt-5 rounded-2xl p-5 lg:mt-6 lg:p-6">
          <h2 id="account-info-title" class="text-xl font-bold lg:text-2xl"><?= e(tr('Twoje dane', 'Your details')) ?></h2>

          <dl class="mt-4 grid gap-3 sm:grid-cols-2">
            <div class="rounded-xl border border-line/70 bg-raised/50 px-4 py-3">
              <dt class="text-xs text-muted"><?= e(tr('Nazwa użytkownika', 'Username')) ?></dt>
              <dd class="mt-0.5 font-semibold wrap-anywhere"><?= e($account['username']) ?></dd>
            </div>
            <div class="rounded-xl border border-line/70 bg-raised/50 px-4 py-3">
              <dt class="text-xs text-muted"><?= e(tr('Adres e-mail', 'Email address')) ?></dt>
              <dd class="mt-0.5 font-semibold wrap-anywhere"><?= e($account['email']) ?></dd>
            </div>
            <div class="rounded-xl border border-line/70 bg-raised/50 px-4 py-3">
              <dt class="text-xs text-muted"><?= e(tr('Ocenione filmy', 'Rated movies')) ?></dt>
              <dd class="mt-0.5 font-semibold">
                <a href="my_reviews.php" class="text-focus hover:underline">
                  <?= e(format_int_localized((int) $account['rated_movies_count'])) ?>
                </a>
              </dd>
            </div>
            <?php if ($createdAtFormatted !== ''): ?>
              <div class="rounded-xl border border-line/70 bg-raised/50 px-4 py-3">
                <dt class="text-xs text-muted"><?= e(tr('Konto utworzone', 'Account created')) ?></dt>
                <dd class="mt-0.5 font-semibold"><?= e($createdAtFormatted) ?></dd>
              </div>
            <?php endif; ?>
          </dl>
        </section>

        <section aria-labelledby="account-danger-title" class="card-surface mt-5 rounded-2xl border-error/40 p-5 lg:mt-6 lg:p-6">
          <h2 id="account-danger-title" class="text-xl font-bold text-error lg:text-2xl"><?= e(tr('Usuwanie konta', 'Delete account')) ?></h2>
          <p class="mt-2 text-sm leading-6 text-muted lg:text-base">
            <?= e(tr(
                'Usunięcie konta jest trwałe i nieodwracalne. Wraz z kontem zostaną usunięte wszystkie Twoje oceny filmów, odpowiedzi z ankiety preferencji, ukryte propozycje oraz wyliczony profil rekomendacji.',
                'Deleting your account is permanent and irreversible. All of your movie ratings, preference survey responses, dismissed recommendations, and computed recommendation profile will be removed with it.'
            )) ?>
          </p>

          <?php if ($deleteError !== ''): ?>
            <p role="alert" class="mt-3 text-sm text-error"><?= e($deleteError) ?></p>
          <?php endif; ?>

          <div class="mt-4">
            <button
              id="account-delete-open"
              type="button"
              aria-haspopup="dialog"
              aria-controls="account-delete-dialog"
              class="action min-h-11 w-full border border-error bg-error text-page hover:bg-error/90 sm:w-auto sm:px-6"
            ><?= e(tr('Usuń konto', 'Delete account')) ?></button>
          </div>

          <noscript>
            <form action="account.php" method="post" class="mt-5 grid gap-3 border-t border-line pt-4">
              <?= csrf_field() ?>
              <input type="hidden" name="action" value="delete_account">
              <label for="account-delete-password-noscript" class="text-sm font-semibold">
                <?= e(tr('Potwierdź obecnym hasłem, aby trwale usunąć konto', 'Confirm with your current password to permanently delete your account')) ?>
              </label>
              <input
                id="account-delete-password-noscript"
                name="password"
                type="password"
                autocomplete="current-password"
                required
                class="auth-input"
              >
              <button type="submit" class="action min-h-11 w-full border border-error bg-error text-page hover:bg-error/90 sm:w-auto">
                <?= e(tr('Usuń konto na stałe', 'Delete account permanently')) ?>
              </button>
            </form>
          </noscript>
        </section>
      <?php endif; ?>
    </section>
<?php
require __DIR__ . '/templates/footer.php';
