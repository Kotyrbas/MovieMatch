<?php
declare(strict_types=1);

require_once __DIR__ . '/config/auth.php';

start_session();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $csrf = isset($_POST['csrf_token']) ? (string) $_POST['csrf_token'] : null;

    if (!verify_csrf($csrf)) {
        if (wants_json()) {
            json_response([
                'ok' => false,
                'error' => tr(
                    'Nieprawidłowy token bezpieczeństwa. Spróbuj ponownie.',
                    'Invalid security token. Please try again.'
                ),
            ], 403);
        }
        header('Location: index.php');
        exit;
    }

    logout_user();
    start_session();
    set_flash('logout_notice', tr('Wylogowano pomyślnie.', 'You have been signed out.'));

    if (wants_json()) {
        json_response([
            'ok' => true,
            'redirect' => 'login.php',
        ]);
    }

    header('Location: login.php');
    exit;
}

if (!is_logged_in()) {
    header('Location: login.php');
    exit;
}

$pageTitle = tr('Wylogowanie — MovieMatch', 'Sign out — MovieMatch');
require __DIR__ . '/templates/auth_header.php';
?>
    <section aria-labelledby="logout-title" class="card-surface auth-card">
      <h1 id="logout-title" class="auth-title"><?= e(tr('Wyloguj się', 'Sign out')) ?></h1>
      <p class="mt-4 text-base text-muted"><?= e(tr('Czy na pewno chcesz zakończyć bieżącą sesję?', 'Are you sure you want to end your current session?')) ?></p>

      <form action="logout.php" method="post" class="mt-5 grid gap-3">
        <?= csrf_field() ?>
        <button type="submit" class="action action-primary w-full min-h-12 text-lg"><?= e(tr('Wyloguj się', 'Sign out')) ?></button>
        <a href="movies.php" class="action action-outline w-full min-h-12 text-lg"><?= e(tr('Anuluj', 'Cancel')) ?></a>
      </form>
    </section>
<?php
require __DIR__ . '/templates/auth_footer.php';
