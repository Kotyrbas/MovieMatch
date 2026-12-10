<?php
declare(strict_types=1);

require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/config/auth.php';
require_once __DIR__ . '/config/account_security.php';
require_once __DIR__ . '/config/rate_limiter.php';
require_once __DIR__ . '/config/bot_protection.php';

start_session();

if (current_user() !== null) {
    header('Location: index.php');
    exit;
}

$email = '';
$emailError = '';
$captchaError = '';
$statusMessage = '';
$statusTone = 'muted';
$devResetUrl = null;
$devResetCode = null;
$sent = false;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $csrf = isset($_POST['csrf_token']) && is_string($_POST['csrf_token']) ? $_POST['csrf_token'] : null;
    $email = trim((string) ($_POST['email'] ?? ''));

    if (!verify_csrf($csrf)) {
        $statusMessage = 'Sesja formularza wygasła. Odśwież stronę i spróbuj ponownie.';
        $statusTone = 'error';
    } else {
        $clientIp = get_client_ip();
        $ipLimit = rate_limit_check('forgot_ip', $clientIp, 5, 900);
        $emailLimit = $email !== ''
            ? rate_limit_check('forgot_email', utf8_strtolower($email), 3, 900)
            : ['allowed' => true, 'retry_after' => 0];

        if (!$ipLimit['allowed'] || !$emailLimit['allowed']) {
            $retryAfter = max($ipLimit['retry_after'], $emailLimit['retry_after']);
            http_response_code(429);
            header('Retry-After: ' . $retryAfter);
            $statusMessage = 'Zbyt wiele prób odzyskiwania hasła. Spróbuj ponownie za ' . format_retry_after_pl($retryAfter) . '.';
            $statusTone = 'error';
        } else {
            if ($email === '' || strlen($email) > 255 || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
                $emailError = 'Podaj adres e-mail w poprawnym formacie, np. adres@example.com.';
            }

            $botCheck = verify_bot_protection('forgot', $_POST, 2);
            if (!$botCheck['ok']) {
                if ($botCheck['field'] === 'captcha') {
                    $captchaError = $botCheck['error'];
                } else {
                    $statusMessage = $botCheck['error'];
                }
            }

            if ($emailError !== '' || $captchaError !== '' || !$botCheck['ok']) {
                if ($statusMessage === '') {
                    $statusMessage = 'Sprawdź oznaczone pola.';
                }
                $statusTone = 'error';
            } else {
                rate_limit_hit('forgot_ip', $clientIp, 5, 900);
                rate_limit_hit('forgot_email', utf8_strtolower($email), 3, 900);
                try {
                    $pdo = get_db();
                    $result = create_password_reset_request($pdo, $email);
                    $statusMessage = $result['message'];
                    $statusTone = $result['ok'] ? 'match' : 'error';
                    $sent = $result['ok'];
                    if (!empty($result['dev_reset_url'])) {
                        $devResetUrl = (string) $result['dev_reset_url'];
                    }
                    if (!empty($result['dev_code'])) {
                        $devResetCode = (string) $result['dev_code'];
                    }
                } catch (PDOException $exception) {
                    error_log('MovieMatch forgot_password.php DB error: ' . $exception->getMessage());
                    $statusMessage = 'Nie udało się wysłać wiadomości. Sprawdź, czy uruchomiono migrację 008.';
                    $statusTone = 'error';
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

$pageTitle = 'Przywracanie hasła — MovieMatch';
$authExtraScripts = ['js/captcha.js'];
require __DIR__ . '/templates/auth_header.php';
?>
    <section aria-labelledby="forgot-title" class="card-surface auth-card">
      <h1 id="forgot-title" class="auth-title">Odzyskaj hasło</h1>
      <p class="mt-2 text-sm leading-6 text-muted md:text-base">
        Podaj adres e-mail przypisany do Twojego konta. Wyślemy na niego link oraz kod <strong class="font-mono text-ink">XXXX-XXXX</strong> do ustawienia nowego hasła.
      </p>

      <?php if ($devResetUrl !== null || $devResetCode !== null): ?>
        <div role="note" class="mt-4 rounded-xl border border-accent/60 bg-selected/80 p-3.5 text-sm">
          <p class="font-semibold text-focus">Tryb lokalny (MAIL_DEV_PREVIEW=1):</p>
          <?php if ($devResetCode !== null): ?>
            <p class="mt-1 text-muted">Kod resetu: <strong class="font-mono text-ink"><?= e($devResetCode) ?></strong></p>
          <?php endif; ?>
          <?php if ($devResetUrl !== null): ?>
            <p class="mt-1 break-all">
              <a href="<?= e($devResetUrl) ?>" class="font-semibold text-focus underline">Otwórz link resetowania hasła</a>
            </p>
          <?php endif; ?>
        </div>
      <?php endif; ?>

      <form action="forgot_password.php" method="post" novalidate class="mt-6 grid gap-4">
        <?= csrf_field() ?>

        <div>
          <label for="forgot-email" class="mb-2 block text-base leading-6 text-muted">Adres e-mail</label>
          <input
            id="forgot-email"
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
            aria-describedby="forgot-email-error"
            <?= $emailError !== '' ? 'aria-invalid="true"' : '' ?>
          >
          <p id="forgot-email-error" class="mt-1.5 text-sm leading-5 text-error"<?= $emailError === '' ? ' hidden' : '' ?>><?= e($emailError) ?></p>
        </div>

        <?= render_bot_protection_widget('forgot', $captchaError) ?>

        <button type="submit" class="action action-primary mt-2 w-full min-h-12 text-lg md:min-h-14">
          Wyślij instrukcję resetowania
        </button>
      </form>

      <p role="status" class="mt-4 text-sm leading-5 <?= e($statusClass) ?> empty:sr-only"><?= e($statusMessage) ?></p>

      <?php if ($sent): ?>
        <div class="mt-3 flex justify-center">
          <a href="<?= e('reset_password.php?email=' . rawurlencode($email)) ?>" class="action action-outline w-full min-h-11 text-sm">
            Mam kod z e-maila — ustaw nowe hasło
          </a>
        </div>
      <?php endif; ?>

      <div class="mt-4 flex flex-wrap justify-center gap-x-4 gap-y-1">
        <a href="reset_password.php" class="auth-alternate">Mam już kod resetowania</a>
        <a href="login.php" class="auth-alternate">Wróć do logowania</a>
      </div>
    </section>
<?php
require __DIR__ . '/templates/auth_footer.php';
