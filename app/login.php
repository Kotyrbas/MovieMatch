<?php
declare(strict_types=1);

require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/config/auth.php';
require_once __DIR__ . '/config/movies_repository.php';
require_once __DIR__ . '/config/account_security.php';
require_once __DIR__ . '/config/rate_limiter.php';
require_once __DIR__ . '/config/bot_protection.php';

start_session();

$rawNext = $_POST['next'] ?? $_GET['next'] ?? '';
$hasExplicitNext = is_string($rawNext) && trim($rawNext) !== '';
$nextTarget = safe_redirect_target(is_string($rawNext) ? $rawNext : '', 'index.php');

$existingUser = current_user();
if ($existingUser !== null) {
    $redirectTarget = $nextTarget;
    try {
        $pdo = get_db();
        if (!is_onboarding_completed($pdo, $existingUser['id'])) {
            if ($nextTarget !== '' && $nextTarget !== 'index.php') {
                $_SESSION['onboarding_next'] = $nextTarget;
            }
            $redirectTarget = 'survey.php';
        }
    } catch (PDOException $exception) {
        error_log('MovieMatch login.php onboarding check error: ' . $exception->getMessage());
    }

    if (wants_json()) {
        json_response(['ok' => true, 'redirect' => $redirectTarget]);
    }
    header('Location: ' . $redirectTarget);
    exit;
}

$identifier = '';
$errors = [
    'identifier' => '',
    'password' => '',
    'captcha' => '',
];
$statusMessage = '';
$statusTone = 'muted';

$flashSuccess = get_flash('register_success') ?? get_flash('password_reset_success') ?? get_flash('logout_notice');
$flashNotice = get_flash('login_notice');
if ($flashSuccess !== null) {
    $statusMessage = $flashSuccess;
    $statusTone = 'match';
} elseif ($flashNotice !== null) {
    $statusMessage = $flashNotice;
    $statusTone = 'muted';
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $csrf = isset($_POST['csrf_token']) ? (string) $_POST['csrf_token'] : null;
    $identifier = trim((string) ($_POST['login_lub_email'] ?? ''));
    $password = (string) ($_POST['password'] ?? '');

    if (!verify_csrf($csrf)) {
        $statusMessage = 'Sesja formularza wygasła. Odśwież stronę i spróbuj ponownie.';
        $statusTone = 'error';
        if (wants_json()) {
            json_response([
                'ok' => false,
                'message' => $statusMessage,
                'errors' => $errors,
                'refresh_captcha' => true,
            ], 403);
        }
    } else {
        $clientIp = get_client_ip();
        $normalizedIdentifier = utf8_strtolower($identifier);
        $loginKey = $clientIp . '|' . $normalizedIdentifier;
        $ipLimit = rate_limit_check('login_ip', $clientIp, 20, 900);
        $accountLimit = $normalizedIdentifier !== ''
            ? rate_limit_check('login_account', $loginKey, 5, 900)
            : ['allowed' => true, 'retry_after' => 0];
        $accountGlobalLimit = $normalizedIdentifier !== ''
            ? rate_limit_check('login_account_global', $normalizedIdentifier, 15, 900)
            : ['allowed' => true, 'retry_after' => 0];

        if (!$ipLimit['allowed'] || !$accountLimit['allowed'] || !$accountGlobalLimit['allowed']) {
            $retryAfter = max($ipLimit['retry_after'], $accountLimit['retry_after'], $accountGlobalLimit['retry_after']);
            http_response_code(429);
            header('Retry-After: ' . $retryAfter);
            $statusMessage = 'Zbyt wiele nieudanych prób logowania. Spróbuj ponownie za ' . format_retry_after_pl($retryAfter) . '.';
            $statusTone = 'error';
            if (wants_json()) {
                json_response([
                    'ok' => false,
                    'message' => $statusMessage,
                    'errors' => $errors,
                    'refresh_captcha' => true,
                ], 429);
            }
        } else {
            if ($identifier === '') {
                $errors['identifier'] = 'Podaj e-mail lub nazwę użytkownika.';
            }
            if ($password === '') {
                $errors['password'] = 'Podaj hasło.';
            }

            $botCheck = verify_bot_protection('login', $_POST, 0);
            if (!$botCheck['ok']) {
                if ($botCheck['field'] === 'captcha') {
                    $errors['captcha'] = $botCheck['error'];
                } else {
                    $statusMessage = $botCheck['error'];
                }
            }

            $hasFieldErrors = $errors['identifier'] !== '' || $errors['password'] !== '' || $errors['captcha'] !== '' || !$botCheck['ok'];

            if ($hasFieldErrors) {
                if ($statusMessage === '') {
                    $statusMessage = 'Sprawdź oznaczone pola.';
                }
                $statusTone = 'error';
                if (wants_json()) {
                    json_response([
                        'ok' => false,
                        'message' => $statusMessage,
                        'errors' => $errors,
                        'refresh_captcha' => true,
                    ], 422);
                }
            } else {
                try {
                    $pdo = get_db();
                    $stmt = $pdo->prepare('
                        SELECT id, username, password_hash, is_active
                        FROM users
                        WHERE email = ? OR username = ?
                        LIMIT 1
                    ');
                    $stmt->execute([$identifier, $identifier]);
                    $user = $stmt->fetch();

                    $isValidCredentials =
                        $user !== false &&
                        (int) $user['is_active'] === 1 &&
                        password_verify($password, (string) $user['password_hash']);

                    if ($isValidCredentials) {
                        rate_limit_clear('login_account', $loginKey);
                        if ($normalizedIdentifier !== '') {
                            rate_limit_clear('login_account_global', $normalizedIdentifier);
                        }
                        $userId = (int) $user['id'];

                        // Egzekwowanie weryfikacji adresu e-mail (również dla starych, niezweryfikowanych kont)
                        if (users_has_email_verification_columns($pdo)) {
                            $verState = fetch_user_verification_state($pdo, $userId);
                            if ($verState !== null && !$verState['is_verified']) {
                                set_pending_verification_user($userId, $nextTarget, true);

                                if (!$verState['has_active_code']) {
                                    $issue = issue_email_verification_code($pdo, $userId, false);
                                    if (!empty($issue['dev_code'])) {
                                        set_flash('verify_dev_code', (string) $issue['dev_code']);
                                    }
                                    $verifyNotice = 'Twoje konto wymaga weryfikacji adresu e-mail. Wysłaliśmy nowy kod (XXXX-XXXX) na adres '
                                        . mask_email_address($verState['email']) . '.';
                                } else {
                                    $verifyNotice = 'Twoje konto wymaga weryfikacji adresu e-mail. Wpisz kod XXXX-XXXX wysłany na adres '
                                        . mask_email_address($verState['email']) . ' lub wyślij nowy.';
                                }

                                set_flash('verify_notice', $verifyNotice);

                                if (wants_json()) {
                                    json_response([
                                        'ok' => true,
                                        'requires_verification' => true,
                                        'message' => $verifyNotice,
                                        'redirect' => 'verify_email.php',
                                    ]);
                                }

                                header('Location: verify_email.php');
                                exit;
                            }
                        }

                        login_user($userId, (string) $user['username']);

                        $redirectTarget = $nextTarget;
                        try {
                            if (!is_onboarding_completed($pdo, $userId)) {
                                if ($nextTarget !== '' && $nextTarget !== 'index.php') {
                                    $_SESSION['onboarding_next'] = $nextTarget;
                                }
                                $redirectTarget = 'survey.php';
                            }
                        } catch (PDOException $onboardingError) {
                            error_log('MovieMatch login.php onboarding check error: ' . $onboardingError->getMessage());
                        }

                        if (wants_json()) {
                            json_response([
                                'ok' => true,
                                'redirect' => $redirectTarget,
                            ]);
                        }

                        header('Location: ' . $redirectTarget);
                        exit;
                    }

                    // Zlicz nieudaną próbę w rate limiterze
                    rate_limit_hit('login_ip', $clientIp, 20, 900);
                    rate_limit_hit('login_account', $loginKey, 5, 900);
                    if ($normalizedIdentifier !== '') {
                        rate_limit_hit('login_account_global', $normalizedIdentifier, 15, 900);
                    }

                    // Ogólny komunikat — nie zdradzamy, czy konto istnieje.
                    $statusMessage = 'Nieprawidłowy login lub hasło.';
                    $statusTone = 'error';
                    if (wants_json()) {
                        json_response([
                            'ok' => false,
                            'message' => $statusMessage,
                            'refresh_captcha' => true,
                        ], 401);
                    }
                } catch (PDOException $exception) {
                    error_log('MovieMatch login.php DB error: ' . $exception->getMessage());
                    $statusMessage = 'Nie udało się zalogować. Spróbuj ponownie za chwilę.';
                    $statusTone = 'error';
                    if (wants_json()) {
                        json_response([
                            'ok' => false,
                            'message' => $statusMessage,
                            'refresh_captcha' => true,
                        ], 500);
                    }
                }
            }
        }
    }
}

$statusClass = match ($statusTone) {
    'error' => 'text-error',
    'match' => 'text-match',
    default => 'text-muted',
};

$pageTitle = 'Zaloguj się — MovieMatch';
$authExtraScripts = ['js/captcha.js'];
$authScript = 'js/login.js';
require __DIR__ . '/templates/auth_header.php';
?>
    <section aria-labelledby="login-title" class="card-surface auth-card">
      <h1 id="login-title" class="auth-title">Zaloguj się</h1>

      <form id="login-form" action="login.php" method="post" data-php-form="true" novalidate class="mt-7 grid gap-4 md:mt-8">
        <?= csrf_field() ?>
        <?php if ($hasExplicitNext && $nextTarget !== 'index.php'): ?>
          <input type="hidden" name="next" value="<?= e($nextTarget) ?>">
        <?php endif; ?>

        <div>
          <label for="login-identifier" class="mb-2 block text-base leading-6 text-muted">E-mail lub nazwa użytkownika</label>
          <input
            id="login-identifier"
            class="auth-input"
            name="login_lub_email"
            type="text"
            maxlength="255"
            value="<?= e($identifier) ?>"
            autocomplete="username"
            autocapitalize="none"
            spellcheck="false"
            required
            aria-describedby="login-identifier-error"
            <?= $errors['identifier'] !== '' ? 'aria-invalid="true"' : '' ?>
          >
          <p id="login-identifier-error" class="mt-1.5 text-sm leading-5 text-error"<?= $errors['identifier'] === '' ? ' hidden' : '' ?>><?= e($errors['identifier']) ?></p>
        </div>

        <div>
          <label for="login-password" class="mb-2 block text-base leading-6 text-muted">Hasło</label>
          <input
            id="login-password"
            class="auth-input"
            name="password"
            type="password"
            autocomplete="current-password"
            required
            aria-describedby="login-password-error"
            <?= $errors['password'] !== '' ? 'aria-invalid="true"' : '' ?>
          >
          <p id="login-password-error" class="mt-1.5 text-sm leading-5 text-error"<?= $errors['password'] === '' ? ' hidden' : '' ?>><?= e($errors['password']) ?></p>
        </div>

        <?= render_bot_protection_widget('login', $errors['captcha']) ?>

        <button type="submit" class="action action-primary mt-8 w-full min-h-12 text-lg md:mt-4 md:min-h-14">Zaloguj się</button>
      </form>

      <p id="login-status" role="status" class="mt-4 text-sm leading-5 <?= e($statusClass) ?> empty:sr-only"><?= e($statusMessage) ?></p>
      <div class="mt-3 flex flex-wrap items-center justify-center gap-x-4 gap-y-1">
        <a href="forgot_password.php" class="auth-alternate">Nie pamiętasz hasła?</a>
        <a href="register.php" class="auth-alternate">Załóż konto</a>
      </div>
      <div class="mt-1 flex justify-center">
        <a href="verify_email.php" class="text-sm text-muted underline underline-offset-4 hover:text-accent">Mam kod weryfikacyjny e-mail</a>
      </div>
    </section>
<?php
require __DIR__ . '/templates/auth_footer.php';
