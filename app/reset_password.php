<?php
declare(strict_types=1);

require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/config/auth.php';
require_once __DIR__ . '/config/account_security.php';
require_once __DIR__ . '/config/rate_limiter.php';

start_session();

if (current_user() !== null) {
    header('Location: index.php');
    exit;
}

$token = '';
if (isset($_GET['token']) && is_string($_GET['token'])) {
    $token = trim($_GET['token']);
} elseif (isset($_POST['token']) && is_string($_POST['token'])) {
    $token = trim($_POST['token']);
}

$email = isset($_POST['email']) && is_string($_POST['email'])
    ? trim($_POST['email'])
    : (isset($_GET['email']) && is_string($_GET['email']) ? trim($_GET['email']) : '');
$code = isset($_POST['code']) && is_string($_POST['code']) ? trim($_POST['code']) : '';

$errors = [
    'email' => '',
    'code' => '',
    'password' => '',
    'confirmation' => '',
];
$statusMessage = '';
$statusTone = 'muted';
$tokenResetRecord = null;
$tokenInvalid = false;

try {
    $pdo = get_db();

    if ($token !== '') {
        $tokenResetRecord = find_valid_password_reset_by_token($pdo, $token);
        if ($tokenResetRecord === null) {
            $tokenInvalid = true;
            $statusMessage = 'Link do przywracania hasła jest nieprawidłowy lub wygasł. Wyślij nową prośbę o reset hasła.';
            $statusTone = 'error';
        }
    }

    if ($_SERVER['REQUEST_METHOD'] === 'POST' && !$tokenInvalid) {
        $csrf = isset($_POST['csrf_token']) && is_string($_POST['csrf_token']) ? $_POST['csrf_token'] : null;
        $password = (string) ($_POST['password'] ?? '');
        $confirmation = (string) ($_POST['password_confirm'] ?? '');

        if (!verify_csrf($csrf)) {
            $statusMessage = 'Sesja formularza wygasła. Odśwież stronę i spróbuj ponownie.';
            $statusTone = 'error';
        } else {
            if ($token === '') {
                if ($email === '' || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
                    $errors['email'] = 'Podaj poprawny adres e-mail.';
                }
                if (normalize_verification_code($code) === '') {
                    $errors['code'] = 'Podaj 8-znakowy kod z e-maila w formacie XXXX-XXXX.';
                }
            }

            $passwordError = validate_strong_password($password, 'Podaj nowe hasło.');
            if ($passwordError !== null) {
                $errors['password'] = $passwordError;
            }

            if ($confirmation === '') {
                $errors['confirmation'] = 'Powtórz nowe hasło.';
            } elseif ($confirmation !== $password) {
                $errors['confirmation'] = 'Hasła muszą być identyczne.';
            }

            $hasErrors = array_filter($errors, static fn(string $e): bool => $e !== '') !== [];
            if ($hasErrors) {
                $statusMessage = 'Sprawdź oznaczone pola.';
                $statusTone = 'error';
            } else {
                $resetIp = get_client_ip();
                $resetAccountKey = $token !== '' && $tokenResetRecord !== null
                    ? 'uid:' . (int) $tokenResetRecord['user_id']
                    : utf8_strtolower($email);
                $resetLimit = rate_limit_check('reset_password_ip', $resetIp, 10, 900);
                $resetAccountLimit = $resetAccountKey !== ''
                    ? rate_limit_check('reset_password_account', $resetAccountKey, 10, 900)
                    : ['allowed' => true, 'retry_after' => 0];

                if (!$resetLimit['allowed'] || !$resetAccountLimit['allowed']) {
                    $retryAfter = max($resetLimit['retry_after'], $resetAccountLimit['retry_after']);
                    http_response_code(429);
                    header('Retry-After: ' . $retryAfter);
                    $statusMessage = 'Zbyt wiele prób resetowania hasła. Spróbuj ponownie za ' . format_retry_after_pl($retryAfter) . '.';
                    $statusTone = 'error';
                } else {
                    $resetRecord = $token !== ''
                        ? $tokenResetRecord
                        : find_valid_password_reset_by_email_and_code($pdo, $email, $code);

                    if ($resetRecord === null) {
                        rate_limit_hit('reset_password_ip', $resetIp, 10, 900);
                        if ($resetAccountKey !== '') {
                            rate_limit_hit('reset_password_account', $resetAccountKey, 10, 900);
                        }
                        $statusMessage = 'Nieprawidłowy lub wygasły kod resetowania hasła. Wyślij nową prośbę.';
                        $statusTone = 'error';
                    } else {
                        rate_limit_clear('reset_password_ip', $resetIp);
                        if ($resetAccountKey !== '') {
                            rate_limit_clear('reset_password_account', $resetAccountKey);
                        }
                        complete_password_reset($pdo, $resetRecord['reset_id'], $resetRecord['user_id'], $password);
                        set_flash('password_reset_success', 'Hasło zostało zmienione. Możesz się teraz zalogować nowym hasłem.');
                        header('Location: login.php');
                        exit;
                    }
                }
            }
        }
    }
} catch (PDOException $exception) {
    error_log('MovieMatch reset_password.php DB error: ' . $exception->getMessage());
    $statusMessage = 'Nie udało się zmienić hasła. Spróbuj ponownie za chwilę.';
    $statusTone = 'error';
}

$statusClass = match ($statusTone) {
    'error' => 'text-error',
    'match' => 'text-match',
    default => 'text-muted',
};

$pageTitle = 'Ustaw nowe hasło — MovieMatch';
$authExtraScripts = ['js/password-policy.js'];
$authScript = 'js/verify-code.js';
require __DIR__ . '/templates/auth_header.php';
?>
    <section aria-labelledby="reset-title" class="card-surface auth-card">
      <h1 id="reset-title" class="auth-title">Nowe hasło</h1>

      <?php if ($tokenInvalid): ?>
        <p role="alert" class="mt-3 text-sm leading-6 text-error"><?= e($statusMessage) ?></p>
        <div class="mt-6 grid gap-2.5">
          <a href="forgot_password.php" class="action action-primary min-h-12 w-full">Wyślij nowy link resetujący</a>
          <a href="login.php" class="action action-outline min-h-12 w-full">Wróć do logowania</a>
        </div>
      <?php else: ?>
        <p class="mt-2 text-sm leading-6 text-muted md:text-base">
          <?php if ($tokenResetRecord !== null): ?>
            Ustaw nowe hasło dla konta <strong class="text-ink"><?= e($tokenResetRecord['username']) ?></strong>
            (<?= e(mask_email_address($tokenResetRecord['email'])) ?>).
          <?php else: ?>
            Podaj swój adres e-mail, kod <strong class="font-mono text-ink">XXXX-XXXX</strong> otrzymany w wiadomości oraz nowe hasło.
          <?php endif; ?>
        </p>

        <form action="<?= $token !== '' ? e('reset_password.php?token=' . rawurlencode($token)) : 'reset_password.php' ?>" method="post" novalidate class="mt-6 grid gap-4">
          <?= csrf_field() ?>
          <?php if ($token !== ''): ?>
            <input type="hidden" name="token" value="<?= e($token) ?>">
          <?php else: ?>
            <div>
              <label for="reset-email" class="mb-2 block text-base leading-6 text-muted">Adres e-mail</label>
              <input
                id="reset-email"
                name="email"
                type="email"
                maxlength="255"
                value="<?= e($email) ?>"
                autocomplete="email"
                autocapitalize="none"
                spellcheck="false"
                placeholder="adres@example.com"
                class="auth-input"
                required
                aria-describedby="reset-email-error"
                <?= $errors['email'] !== '' ? 'aria-invalid="true"' : '' ?>
              >
              <p id="reset-email-error" class="mt-1.5 text-sm leading-5 text-error"<?= $errors['email'] === '' ? ' hidden' : '' ?>><?= e($errors['email']) ?></p>
            </div>

            <div>
              <label for="reset-code" class="mb-2 block text-base leading-6 text-muted">Kod z wiadomości e-mail (XXXX-XXXX)</label>
              <input
                id="reset-code"
                name="code"
                type="text"
                maxlength="9"
                value="<?= e($code) ?>"
                autocomplete="one-time-code"
                autocapitalize="characters"
                spellcheck="false"
                placeholder="XXXX-XXXX"
                data-code-format="xxxx-xxxx"
                class="auth-input text-center font-mono text-lg font-bold tracking-[0.2em] uppercase"
                required
                aria-describedby="reset-code-error"
                <?= $errors['code'] !== '' ? 'aria-invalid="true"' : '' ?>
              >
              <p id="reset-code-error" class="mt-1.5 text-sm leading-5 text-error"<?= $errors['code'] === '' ? ' hidden' : '' ?>><?= e($errors['code']) ?></p>
            </div>
          <?php endif; ?>

          <div>
            <label for="reset-password" class="mb-2 block text-base leading-6 text-muted">Nowe hasło</label>
            <input
              id="reset-password"
              name="password"
              type="password"
              minlength="10"
              maxlength="128"
              autocomplete="new-password"
              class="auth-input"
              required
              aria-describedby="reset-password-error"
              <?= $errors['password'] !== '' ? 'aria-invalid="true"' : '' ?>
            >
            <p id="reset-password-error" class="mt-1.5 text-sm leading-5 text-error"<?= $errors['password'] === '' ? ' hidden' : '' ?>><?= e($errors['password']) ?></p>
            <?= render_password_requirements_html('reset-password') ?>
          </div>

          <div>
            <label for="reset-password-confirm" class="mb-2 block text-base leading-6 text-muted">Powtórz nowe hasło</label>
            <input
              id="reset-password-confirm"
              name="password_confirm"
              type="password"
              minlength="10"
              maxlength="128"
              autocomplete="new-password"
              class="auth-input"
              required
              aria-describedby="reset-confirm-error"
              <?= $errors['confirmation'] !== '' ? 'aria-invalid="true"' : '' ?>
            >
            <p id="reset-confirm-error" class="mt-1.5 text-sm leading-5 text-error"<?= $errors['confirmation'] === '' ? ' hidden' : '' ?>><?= e($errors['confirmation']) ?></p>
          </div>

          <button type="submit" class="action action-primary mt-2 w-full min-h-12 text-lg md:min-h-14">
            Zapisz nowe hasło
          </button>
        </form>

        <p role="status" class="mt-4 text-sm leading-5 <?= e($statusClass) ?> empty:sr-only"><?= e($statusMessage) ?></p>

        <div class="mt-4 flex flex-wrap justify-center gap-x-4 gap-y-1">
          <a href="forgot_password.php" class="auth-alternate">Wyślij kod ponownie</a>
          <a href="login.php" class="auth-alternate">Wróć do logowania</a>
        </div>
      <?php endif; ?>
    </section>
<?php
require __DIR__ . '/templates/auth_footer.php';
