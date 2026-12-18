<?php
declare(strict_types=1);

require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/config/auth.php';
require_once __DIR__ . '/config/movies_repository.php';
require_once __DIR__ . '/config/account_security.php';
require_once __DIR__ . '/config/email_validator.php';
require_once __DIR__ . '/config/rate_limiter.php';
require_once __DIR__ . '/config/bot_protection.php';

start_session();

$existingUser = current_user();
if ($existingUser !== null) {
    $redirectTarget = 'movies.php';
    try {
        $pdoCheck = get_db();
        if (!is_onboarding_completed($pdoCheck, $existingUser['id'])) {
            $redirectTarget = 'survey.php';
        }
    } catch (PDOException $e) {
        error_log('MovieMatch register.php onboarding check error: ' . $e->getMessage());
    }
    if (wants_json()) {
        json_response(['ok' => true, 'redirect' => $redirectTarget]);
    }
    header('Location: ' . $redirectTarget);
    exit;
}

$email = '';
$username = '';
$errors = [
    'email' => '',
    'username' => '',
    'password' => '',
    'confirmation' => '',
    'captcha' => '',
];
$statusMessage = '';
$statusIsError = false;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $csrf = isset($_POST['csrf_token']) ? (string) $_POST['csrf_token'] : null;
    $email = trim((string) ($_POST['email'] ?? ''));
    $username = trim((string) ($_POST['username'] ?? ''));
    $password = (string) ($_POST['password'] ?? '');
    $confirmation = (string) ($_POST['password_confirm'] ?? '');

    if (!verify_csrf($csrf)) {
        $statusMessage = tr(
            'Sesja formularza wygasła. Odśwież stronę i spróbuj ponownie.',
            'Your form session has expired. Refresh the page and try again.'
        );
        $statusIsError = true;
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
        $regLimit = rate_limit_check('register_ip', $clientIp, 5, 3600);

        if (!$regLimit['allowed']) {
            header('Retry-After: ' . $regLimit['retry_after']);
            $statusMessage = tr(
                'Zbyt wiele prób rejestracji z tego adresu. Spróbuj ponownie za :time.',
                'Too many registration attempts from this address. Please try again in :time.',
                ['time' => format_retry_after_pl($regLimit['retry_after'])]
            );
            $statusIsError = true;
            if (wants_json()) {
                json_response([
                    'ok' => false,
                    'message' => $statusMessage,
                    'errors' => $errors,
                    'refresh_captcha' => true,
                ], 429);
            }
        } else {
            $emailError = validate_registration_email($email);
            if ($emailError !== null) {
                $errors['email'] = $emailError;
            }

            $usernameLength = utf8_strlen($username);
            if ($username === '') {
                $errors['username'] = tr('Podaj nazwę użytkownika.', 'Enter a username.');
            } elseif ($usernameLength < 3 || $usernameLength > 50) {
                $errors['username'] = tr(
                    'Nazwa użytkownika musi mieć od 3 do 50 znaków.',
                    'Username must be between 3 and 50 characters.'
                );
            } elseif (!preg_match('/^[a-zA-Z0-9._-]+$/', $username)) {
                $errors['username'] = tr(
                    'Nazwa użytkownika może zawierać tylko litery, cyfry oraz znaki . _ -',
                    'Username can only contain letters, numbers, and . _ - characters.'
                );
            }

            $passwordError = validate_strong_password($password);
            if ($passwordError !== null) {
                $errors['password'] = $passwordError;
            }

            if ($confirmation === '') {
                $errors['confirmation'] = tr('Powtórz hasło.', 'Confirm your password.');
            } elseif ($confirmation !== $password) {
                $errors['confirmation'] = tr('Hasła muszą być identyczne.', 'Passwords must match.');
            }

            $botCheck = verify_bot_protection('register', $_POST, 2);
            if (!$botCheck['ok']) {
                if ($botCheck['field'] === 'captcha') {
                    $errors['captcha'] = $botCheck['error'];
                } else {
                    $statusMessage = $botCheck['error'];
                    $statusIsError = true;
                }
            }

            $hasFieldErrors = array_filter($errors, static fn(string $msg): bool => $msg !== '') !== [] || !$botCheck['ok'];

            if (!$hasFieldErrors) {
                rate_limit_hit('register_ip', $clientIp, 5, 3600);
                try {
                $pdo = get_db();
                $normalizedEmail = utf8_strtolower($email);

                $checkStmt = $pdo->prepare('
                    SELECT email, username
                    FROM users
                    WHERE email = ? OR username = ?
                    LIMIT 2
                ');
                $checkStmt->execute([$normalizedEmail, $username]);
                $existingRows = $checkStmt->fetchAll();

                foreach ($existingRows as $row) {
                    if (utf8_strtolower((string) $row['email']) === $normalizedEmail) {
                        $errors['email'] = tr(
                            'Ten adres e-mail jest już zarejestrowany.',
                            'This email address is already registered.'
                        );
                    }
                    if (utf8_strtolower((string) $row['username']) === utf8_strtolower($username)) {
                        $errors['username'] = tr(
                            'Ta nazwa użytkownika jest już zajęta.',
                            'This username is already taken.'
                        );
                    }
                }

                $hasFieldErrors = array_filter($errors, static fn(string $msg): bool => $msg !== '') !== [];

                if (!$hasFieldErrors) {
                    $passwordHash = password_hash($password, PASSWORD_DEFAULT);

                    $insertStmt = $pdo->prepare('
                        INSERT INTO users (username, email, password_hash)
                        VALUES (?, ?, ?)
                    ');
                    $insertStmt->execute([$username, $normalizedEmail, $passwordHash]);
                    $newUserId = (int) $pdo->lastInsertId();

                    if (users_has_email_verification_columns($pdo) && $newUserId > 0) {
                        set_pending_verification_user($newUserId, null, true);
                        $verifyIssue = issue_email_verification_code($pdo, $newUserId, false);
                        if (!empty($verifyIssue['dev_code'])) {
                            set_flash('verify_dev_code', (string) $verifyIssue['dev_code']);
                        }

                        $successMessage = tr(
                            'Konto zostało utworzone! Wysłaliśmy losowy kod weryfikacyjny (XXXX-XXXX) na adres :email.',
                            'Account created! We have sent a random verification code (XXXX-XXXX) to :email.',
                            ['email' => mask_email_address($normalizedEmail)]
                        );
                        set_flash('verify_notice', $successMessage);

                        if (wants_json()) {
                            json_response([
                                'ok' => true,
                                'message' => $successMessage,
                                'redirect' => 'verify_email.php',
                            ], 201);
                        }

                        header('Location: verify_email.php');
                        exit;
                    }

                    $successMessage = tr(
                        'Konto zostało utworzone. Możesz się teraz zalogować.',
                        'Account created. You can now sign in.'
                    );
                    set_flash('register_success', $successMessage);

                    if (wants_json()) {
                        json_response([
                            'ok' => true,
                            'message' => $successMessage,
                            'redirect' => 'login.php',
                        ], 201);
                    }

                    header('Location: login.php');
                    exit;
                }
            } catch (PDOException $exception) {
                if ((string) $exception->getCode() === '23000') {
                    $statusMessage = tr(
                        'Konto z podanym adresem e-mail lub nazwą użytkownika już istnieje.',
                        'An account with this email address or username already exists.'
                    );
                } else {
                    error_log('MovieMatch register.php DB error: ' . $exception->getMessage());
                    $statusMessage = tr(
                        'Nie udało się utworzyć konta. Spróbuj ponownie za chwilę.',
                        'Unable to create your account right now. Please try again in a moment.'
                    );
                }
                $statusIsError = true;
            }
        }

        if ($hasFieldErrors && $statusMessage === '') {
            $statusMessage = tr('Sprawdź oznaczone pola.', 'Please check the highlighted fields.');
            $statusIsError = true;
        }

        if (wants_json()) {
            json_response([
                'ok' => false,
                'message' => $statusMessage,
                'errors' => $errors,
                'refresh_captcha' => true,
            ], $hasFieldErrors ? 422 : 500);
        }
        }
    }
}

$pageTitle = tr('Załóż konto — MovieMatch', 'Create account — MovieMatch');
$authExtraScripts = ['js/password-policy.js', 'js/captcha.js'];
$authScript = 'js/register.js';
require __DIR__ . '/templates/auth_header.php';
?>
    <section aria-labelledby="register-title" class="card-surface auth-card">
      <h1 id="register-title" class="auth-title"><?= e(tr('Załóż konto', 'Create account')) ?></h1>

      <form id="registration-form" action="register.php" method="post" data-php-form="true" novalidate class="mt-7 grid gap-4 md:mt-8">
        <?= csrf_field() ?>

        <div>
          <label for="register-email" class="mb-2 block text-base leading-6 text-muted"><?= e(tr('Adres e-mail', 'Email address')) ?></label>
          <input
            id="register-email"
            class="auth-input"
            name="email"
            type="email"
            maxlength="255"
            value="<?= e($email) ?>"
            autocomplete="email"
            autocapitalize="none"
            spellcheck="false"
            required
            aria-describedby="register-email-error"
            <?= $errors['email'] !== '' ? 'aria-invalid="true"' : '' ?>
          >
          <p id="register-email-error" class="mt-1.5 text-sm leading-5 text-error"<?= $errors['email'] === '' ? ' hidden' : '' ?>><?= e($errors['email']) ?></p>
        </div>

        <div>
          <label for="register-username" class="mb-2 block text-base leading-6 text-muted"><?= e(tr('Nazwa użytkownika', 'Username')) ?></label>
          <input
            id="register-username"
            class="auth-input"
            name="username"
            type="text"
            minlength="3"
            maxlength="50"
            value="<?= e($username) ?>"
            autocomplete="username"
            autocapitalize="none"
            spellcheck="false"
            required
            aria-describedby="register-username-error"
            <?= $errors['username'] !== '' ? 'aria-invalid="true"' : '' ?>
          >
          <p id="register-username-error" class="mt-1.5 text-sm leading-5 text-error"<?= $errors['username'] === '' ? ' hidden' : '' ?>><?= e($errors['username']) ?></p>
        </div>

        <div>
          <label for="register-password" class="mb-2 block text-base leading-6 text-muted"><?= e(tr('Hasło', 'Password')) ?></label>
          <input
            id="register-password"
            class="auth-input"
            name="password"
            type="password"
            minlength="10"
            maxlength="128"
            autocomplete="new-password"
            required
            aria-describedby="register-password-error"
            <?= $errors['password'] !== '' ? 'aria-invalid="true"' : '' ?>
          >
          <p id="register-password-error" class="mt-1.5 text-sm leading-5 text-error"<?= $errors['password'] === '' ? ' hidden' : '' ?>><?= e($errors['password']) ?></p>
          <?= render_password_requirements_html('register-password') ?>
        </div>

        <div>
          <label for="register-confirmation" class="mb-2 block text-base leading-6 text-muted"><?= e(tr('Powtórz hasło', 'Confirm password')) ?></label>
          <input
            id="register-confirmation"
            class="auth-input"
            name="password_confirm"
            type="password"
            minlength="10"
            maxlength="128"
            autocomplete="new-password"
            required
            aria-describedby="register-confirmation-error"
            <?= $errors['confirmation'] !== '' ? 'aria-invalid="true"' : '' ?>
          >
          <p id="register-confirmation-error" class="mt-1.5 text-sm leading-5 text-error"<?= $errors['confirmation'] === '' ? ' hidden' : '' ?>><?= e($errors['confirmation']) ?></p>
        </div>

        <?= render_bot_protection_widget('register', $errors['captcha']) ?>

        <button type="submit" class="action action-primary mt-2 w-full min-h-12 text-lg md:min-h-14"><?= e(tr('Załóż konto', 'Create account')) ?></button>
      </form>

      <p id="registration-status" role="status" class="mt-4 text-sm leading-5 <?= $statusIsError ? 'text-error' : 'text-muted' ?> empty:sr-only"><?= e($statusMessage) ?></p>
      <div class="mt-2 flex justify-center">
        <a id="registration-login" href="login.php" class="auth-alternate"><?= e(tr('Zaloguj się', 'Sign in')) ?></a>
      </div>
    </section>
<?php
require __DIR__ . '/templates/auth_footer.php';
