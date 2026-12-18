<?php
declare(strict_types=1);

require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/config/auth.php';
require_once __DIR__ . '/config/movies_repository.php';
require_once __DIR__ . '/config/account_security.php';
require_once __DIR__ . '/config/rate_limiter.php';
require_once __DIR__ . '/config/bot_protection.php';

start_session();

// Jeśli użytkownik jest już zalogowany i zweryfikowany, nie musi weryfikować konta ponownie.
$alreadyLoggedIn = current_user();
if ($alreadyLoggedIn !== null) {
    $redirectTarget = 'index.php';
    try {
        $pdoCheck = get_db();
        if (!is_onboarding_completed($pdoCheck, $alreadyLoggedIn['id'])) {
            $redirectTarget = 'survey.php';
        }
    } catch (PDOException $e) {
        error_log('MovieMatch verify_email.php onboarding check error: ' . $e->getMessage());
    }
    header('Location: ' . $redirectTarget);
    exit;
}

$pendingUserId = get_pending_verification_user_id();
$pendingState = null;
$identifierInput = '';
$codeInput = '';
$resendCaptchaError = '';
$statusMessage = get_flash('verify_notice') ?? '';
$statusTone = $statusMessage !== '' ? 'match' : 'muted';
$devCodePreview = get_flash('verify_dev_code');

try {
    $pdo = get_db();

    if ($pendingUserId !== null) {
        $pendingState = fetch_user_verification_state($pdo, $pendingUserId);
        if ($pendingState === null || !$pendingState['is_active']) {
            clear_pending_verification_user();
            $pendingUserId = null;
            $pendingState = null;
        } elseif ($pendingState['is_verified']) {
            clear_pending_verification_user();
            set_flash('login_notice', 'Ten adres e-mail jest już zweryfikowany. Zaloguj się.');
            header('Location: login.php');
            exit;
        }
    }

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $csrf = isset($_POST['csrf_token']) && is_string($_POST['csrf_token']) ? $_POST['csrf_token'] : null;
        $action = isset($_POST['action']) && is_string($_POST['action']) ? trim($_POST['action']) : 'verify';
        $identifierInput = trim((string) ($_POST['identifier'] ?? ''));
        $codeInput = trim((string) ($_POST['code'] ?? ''));

        if (!verify_csrf($csrf)) {
            $statusMessage = 'Sesja formularza wygasła. Odśwież stronę i spróbuj ponownie.';
            $statusTone = 'error';
        } elseif ($action === 'resend') {
            $clientIp = get_client_ip();
            $resendIpLimit = rate_limit_check('verify_resend_ip', $clientIp, 5, 900);

            if (!$resendIpLimit['allowed']) {
                http_response_code(429);
                header('Retry-After: ' . $resendIpLimit['retry_after']);
                $statusMessage = 'Zbyt wiele prób ponownego wysłania kodu. Spróbuj ponownie za ' . format_retry_after_pl($resendIpLimit['retry_after']) . '.';
                $statusTone = 'error';
            } elseif ($pendingUserId !== null) {
                $resendAccountKey = 'uid:' . $pendingUserId;
                $resendAccountLimit = rate_limit_check('verify_resend_account', $resendAccountKey, 3, 900);

                if (!$resendAccountLimit['allowed']) {
                    http_response_code(429);
                    header('Retry-After: ' . $resendAccountLimit['retry_after']);
                    $statusMessage = 'Zbyt wiele prób ponownego wysłania kodu dla tego konta. Spróbuj ponownie za ' . format_retry_after_pl($resendAccountLimit['retry_after']) . '.';
                    $statusTone = 'error';
                } else {
                    $issue = issue_email_verification_code($pdo, $pendingUserId, true);
                    if ($issue['ok']) {
                        rate_limit_hit('verify_resend_ip', $clientIp, 5, 900);
                        rate_limit_hit('verify_resend_account', $resendAccountKey, 3, 900);
                        $statusMessage = $issue['message'];
                        $statusTone = 'match';
                        if (!empty($issue['dev_code'])) {
                            $devCodePreview = (string) $issue['dev_code'];
                        }
                        $pendingState = fetch_user_verification_state($pdo, $pendingUserId);
                    } else {
                        $statusMessage = $issue['message'];
                        $statusTone = 'error';
                    }
                }
            } else {
                // Niezalogowana prośba o ponowne wysłanie — wymaga CAPTCHA, limitów i neutralnego komunikatu (bez ujawniania konta)
                if ($identifierInput === '') {
                    $statusMessage = 'Podaj adres e-mail lub nazwę konta, które chcesz zweryfikować.';
                    $statusTone = 'error';
                } else {
                    $botCheck = verify_bot_protection('verify', $_POST, 0);
                    if (!$botCheck['ok']) {
                        if ($botCheck['field'] === 'captcha') {
                            $resendCaptchaError = $botCheck['error'];
                        }
                        $statusMessage = $botCheck['error'];
                        $statusTone = 'error';
                    } else {
                        $normalizedId = utf8_strtolower($identifierInput);
                        $resendIdKey = 'id:' . $normalizedId;
                        $resendAccountLimit = rate_limit_check('verify_resend_account', $resendIdKey, 3, 900);

                        if (!$resendAccountLimit['allowed']) {
                            http_response_code(429);
                            header('Retry-After: ' . $resendAccountLimit['retry_after']);
                            $statusMessage = 'Zbyt wiele prób ponownego wysłania kodu. Spróbuj ponownie za ' . format_retry_after_pl($resendAccountLimit['retry_after']) . '.';
                            $statusTone = 'error';
                        } else {
                            rate_limit_hit('verify_resend_ip', $clientIp, 5, 900);
                            rate_limit_hit('verify_resend_account', $resendIdKey, 3, 900);

                            $lookupStmt = $pdo->prepare('
                                SELECT id
                                FROM users
                                WHERE is_active = 1 AND email_verified_at IS NULL AND (email = ? OR username = ?)
                                LIMIT 1
                            ');
                            $lookupStmt->execute([$normalizedId, $identifierInput]);
                            $foundId = $lookupStmt->fetchColumn();

                            if ($foundId !== false) {
                                $foundUserId = (int) $foundId;
                                $uidResendKey = 'uid:' . $foundUserId;
                                $uidLimit = rate_limit_check('verify_resend_account', $uidResendKey, 3, 900);
                                if ($uidLimit['allowed']) {
                                    $issue = issue_email_verification_code($pdo, $foundUserId, true);
                                    if ($issue['ok']) {
                                        rate_limit_hit('verify_resend_account', $uidResendKey, 3, 900);
                                        if (!empty($issue['dev_code'])) {
                                            $devCodePreview = (string) $issue['dev_code'];
                                        }
                                    }
                                }
                            }

                            $statusMessage = 'Jeśli podane konto istnieje i wymaga weryfikacji adresu e-mail, wysłaliśmy nowy kod weryfikacyjny (XXXX-XXXX).';
                            $statusTone = 'match';
                        }
                    }
                }
            }
        } else {
            $clientIp = get_client_ip();

            if ($pendingUserId !== null) {
                $targetUserId = $pendingUserId;
                $verifyKey = $clientIp . '|' . $targetUserId;
                $verifyAccountKey = (string) $targetUserId;
                $verifyLimit = rate_limit_check('verify_email_code', $verifyKey, 10, 900);
                $verifyAccountLimit = rate_limit_check('verify_email_account', $verifyAccountKey, 10, 900);

                if (!$verifyLimit['allowed'] || !$verifyAccountLimit['allowed']) {
                    $retryAfter = max($verifyLimit['retry_after'], $verifyAccountLimit['retry_after']);
                    http_response_code(429);
                    header('Retry-After: ' . $retryAfter);
                    $statusMessage = 'Zbyt wiele prób wpisania kodu. Spróbuj ponownie za ' . format_retry_after_pl($retryAfter) . '.';
                    $statusTone = 'error';
                } else {
                    $verifyResult = verify_user_email_code($pdo, $targetUserId, $codeInput);
                    if ($verifyResult['ok'] && isset($verifyResult['user'])) {
                        rate_limit_clear('verify_email_code', $verifyKey);
                        rate_limit_clear('verify_email_account', $verifyAccountKey);

                        if (is_pending_verification_trusted($targetUserId)) {
                            $nextUrl = isset($_SESSION['pending_verification_next']) && is_string($_SESSION['pending_verification_next'])
                                ? safe_redirect_target($_SESSION['pending_verification_next'], 'index.php')
                                : 'index.php';

                            login_user($verifyResult['user']['id'], $verifyResult['user']['username']);

                            $redirectTarget = $nextUrl;
                            try {
                                if (!is_onboarding_completed($pdo, $verifyResult['user']['id'])) {
                                    if ($nextUrl !== '' && $nextUrl !== 'index.php') {
                                        $_SESSION['onboarding_next'] = $nextUrl;
                                    }
                                    $redirectTarget = 'survey.php';
                                }
                            } catch (PDOException $onboardingError) {
                                error_log('MovieMatch verify_email.php onboarding check error: ' . $onboardingError->getMessage());
                            }

                            set_flash('survey_success', 'Adres e-mail został zweryfikowany. Witamy w MovieMatch!');
                            header('Location: ' . $redirectTarget);
                            exit;
                        }

                        clear_pending_verification_user();
                        set_flash('login_notice', 'Adres e-mail został zweryfikowany. Możesz się teraz zalogować.');
                        header('Location: login.php');
                        exit;
                    }

                    rate_limit_hit('verify_email_code', $verifyKey, 10, 900);
                    rate_limit_hit('verify_email_account', $verifyAccountKey, 10, 900);
                    $statusMessage = $verifyResult['message'];
                    $statusTone = 'error';
                }
            } else {
                // Niezalogowana weryfikacja po identyfikatorze — nigdy nie loguje automatycznie i nie zapisuje konta w sesji
                if ($identifierInput === '') {
                    $statusMessage = 'Podaj adres e-mail lub nazwę konta, które chcesz zweryfikować.';
                    $statusTone = 'error';
                } elseif (normalize_verification_code($codeInput) === '') {
                    $statusMessage = 'Wpisz poprawny kod w formacie XXXX-XXXX.';
                    $statusTone = 'error';
                } else {
                    $normalizedId = utf8_strtolower($identifierInput);
                    $verifyIpLimit = rate_limit_check('verify_email_ip', $clientIp, 20, 900);
                    $verifyIdKey = $clientIp . '|' . $normalizedId;
                    $verifyIdLimit = rate_limit_check('verify_email_code', $verifyIdKey, 10, 900);
                    $verifyAccountIdKey = 'id:' . $normalizedId;
                    $verifyAccountIdLimit = rate_limit_check('verify_email_account', $verifyAccountIdKey, 10, 900);

                    if (!$verifyIpLimit['allowed'] || !$verifyIdLimit['allowed'] || !$verifyAccountIdLimit['allowed']) {
                        $retryAfter = max(
                            $verifyIpLimit['retry_after'],
                            $verifyIdLimit['retry_after'],
                            $verifyAccountIdLimit['retry_after']
                        );
                        http_response_code(429);
                        header('Retry-After: ' . $retryAfter);
                        $statusMessage = 'Zbyt wiele prób wpisania kodu. Spróbuj ponownie za ' . format_retry_after_pl($retryAfter) . '.';
                        $statusTone = 'error';
                    } else {
                        $lookupStmt = $pdo->prepare('
                            SELECT id
                            FROM users
                            WHERE is_active = 1 AND email_verified_at IS NULL AND (email = ? OR username = ?)
                            LIMIT 1
                        ');
                        $lookupStmt->execute([$normalizedId, $identifierInput]);
                        $foundId = $lookupStmt->fetchColumn();

                        if ($foundId === false) {
                            rate_limit_hit('verify_email_ip', $clientIp, 20, 900);
                            rate_limit_hit('verify_email_code', $verifyIdKey, 10, 900);
                            rate_limit_hit('verify_email_account', $verifyAccountIdKey, 10, 900);
                            $statusMessage = 'Nieprawidłowe dane konta lub kod weryfikacyjny. Sprawdź wpisane informacje i spróbuj ponownie.';
                            $statusTone = 'error';
                        } else {
                            $targetUserId = (int) $foundId;
                            $verifyUserIpKey = $clientIp . '|' . $targetUserId;
                            $verifyUserKey = (string) $targetUserId;
                            $verifyUserIpLimit = rate_limit_check('verify_email_code', $verifyUserIpKey, 10, 900);
                            $verifyUserLimit = rate_limit_check('verify_email_account', $verifyUserKey, 10, 900);

                            if (!$verifyUserIpLimit['allowed'] || !$verifyUserLimit['allowed']) {
                                $retryAfter = max($verifyUserIpLimit['retry_after'], $verifyUserLimit['retry_after']);
                                http_response_code(429);
                                header('Retry-After: ' . $retryAfter);
                                $statusMessage = 'Zbyt wiele prób wpisania kodu. Spróbuj ponownie za ' . format_retry_after_pl($retryAfter) . '.';
                                $statusTone = 'error';
                            } else {
                                $verifyResult = verify_user_email_code($pdo, $targetUserId, $codeInput);
                                if ($verifyResult['ok']) {
                                    rate_limit_clear('verify_email_code', $verifyIdKey);
                                    rate_limit_clear('verify_email_code', $verifyUserIpKey);
                                    rate_limit_clear('verify_email_account', $verifyAccountIdKey);
                                    rate_limit_clear('verify_email_account', $verifyUserKey);
                                    clear_pending_verification_user();
                                    set_flash('login_notice', 'Adres e-mail został zweryfikowany. Możesz się teraz zalogować.');
                                    header('Location: login.php');
                                    exit;
                                }

                                rate_limit_hit('verify_email_ip', $clientIp, 20, 900);
                                rate_limit_hit('verify_email_code', $verifyIdKey, 10, 900);
                                rate_limit_hit('verify_email_code', $verifyUserIpKey, 10, 900);
                                rate_limit_hit('verify_email_account', $verifyAccountIdKey, 10, 900);
                                rate_limit_hit('verify_email_account', $verifyUserKey, 10, 900);
                                $statusMessage = 'Nieprawidłowe dane konta lub kod weryfikacyjny. Sprawdź wpisane informacje i spróbuj ponownie.';
                                $statusTone = 'error';
                            }
                        }
                    }
                }
            }
        }
    }
} catch (PDOException $exception) {
    error_log('MovieMatch verify_email.php DB error: ' . $exception->getMessage());
    $statusMessage = 'Nie udało się połączyć z bazą danych. Spróbuj ponownie za chwilę.';
    $statusTone = 'error';
}

$statusClass = match ($statusTone) {
    'error' => 'text-error',
    'match' => 'text-match',
    default => 'text-muted',
};

$pageTitle = 'Weryfikacja adresu e-mail — MovieMatch';
$authExtraScripts = $pendingState === null ? ['js/captcha.js'] : [];
$authScript = 'js/verify-code.js';
require __DIR__ . '/templates/auth_header.php';
?>
    <section aria-labelledby="verify-title" class="card-surface auth-card">
      <h1 id="verify-title" class="auth-title">Zweryfikuj e-mail</h1>
      <p class="mt-2 text-sm leading-6 text-muted md:text-base">
        <?php if ($pendingState !== null): ?>
          Wpisz 8-znakowy kod w formacie <strong class="font-mono text-ink">XXXX-XXXX</strong> wysłany na adres
          <strong class="text-ink"><?= e(mask_email_address($pendingState['email'])) ?></strong>, aby odblokować dostęp do konta
          <strong class="text-ink"><?= e($pendingState['username']) ?></strong>.
        <?php else: ?>
          Aby uzyskać dostęp do konta, potwierdź swój adres e-mail wpisując kod <strong class="font-mono text-ink">XXXX-XXXX</strong> z wiadomości e-mail.
        <?php endif; ?>
      </p>

      <?php if ($devCodePreview !== null && $devCodePreview !== ''): ?>
        <div role="note" class="mt-4 rounded-xl border border-accent/60 bg-selected/80 p-3.5 text-sm">
          <p class="font-semibold text-focus">Tryb lokalny (MAIL_DEV_PREVIEW=1):</p>
          <p class="mt-1 text-muted">
            Kod weryfikacyjny: <strong class="font-mono text-lg tracking-widest text-ink"><?= e($devCodePreview) ?></strong>
          </p>
        </div>
      <?php endif; ?>

      <form action="verify_email.php" method="post" class="mt-6 grid gap-4">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="verify">

        <?php if ($pendingState === null): ?>
          <div>
            <label for="verify-identifier" class="mb-2 block text-base leading-6 text-muted">E-mail lub nazwa użytkownika</label>
            <input
              id="verify-identifier"
              name="identifier"
              type="text"
              maxlength="255"
              value="<?= e($identifierInput) ?>"
              autocomplete="username"
              autocapitalize="none"
              spellcheck="false"
              placeholder="adres@example.com"
              class="auth-input"
              required
            >
          </div>
        <?php endif; ?>

        <div>
          <label for="verify-code" class="mb-2 block text-base leading-6 text-muted">Kod weryfikacyjny (XXXX-XXXX)</label>
          <input
            id="verify-code"
            name="code"
            type="text"
            maxlength="9"
            value="<?= e($codeInput) ?>"
            autocomplete="one-time-code"
            autocapitalize="characters"
            spellcheck="false"
            placeholder="XXXX-XXXX"
            data-code-format="xxxx-xxxx"
            class="auth-input text-center font-mono text-xl font-bold tracking-[0.2em] uppercase"
            required
          >
        </div>

        <button type="submit" class="action action-primary mt-2 w-full min-h-12 text-lg md:min-h-14">
          Zweryfikuj adres e-mail
        </button>
      </form>

      <p id="verify-status" role="status" class="mt-4 text-sm leading-5 <?= e($statusClass) ?> empty:sr-only"><?= e($statusMessage) ?></p>

      <form action="verify_email.php" method="post" class="mt-4 grid gap-3 border-t border-line/70 pt-4">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="resend">
        <?php if ($pendingState === null): ?>
          <input type="hidden" name="identifier" id="resend-identifier-mirror" value="<?= e($identifierInput) ?>">
          <?= render_bot_protection_widget('verify', $resendCaptchaError) ?>
        <?php endif; ?>
        <div class="flex flex-wrap items-center justify-between gap-2">
          <span class="text-sm text-muted">Nie dotarł kod lub wygasł?</span>
          <button type="submit" class="action action-outline min-h-10 px-4 text-sm">
            Wyślij kod ponownie
          </button>
        </div>
      </form>

      <div class="mt-4 flex justify-center">
        <a href="login.php" class="auth-alternate">Wróć do logowania</a>
      </div>
    </section>
<?php
require __DIR__ . '/templates/auth_footer.php';
