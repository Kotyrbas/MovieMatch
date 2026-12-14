<?php
declare(strict_types=1);

require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/config/auth.php';
require_once __DIR__ . '/config/movies_repository.php';
require_once __DIR__ . '/config/account_security.php';
require_once __DIR__ . '/config/rate_limiter.php';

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
$statusMessage = get_flash('verify_notice') ?? '';
$statusTone = $statusMessage !== '' ? 'match' : 'muted';
$devCodePreview = get_flash('verify_dev_code');

try {
    $pdo = get_db();

    if ($pendingUserId !== null) {
        $pendingState = fetch_user_verification_state($pdo, $pendingUserId);
        if ($pendingState === null || !$pendingState['is_active']) {
            unset($_SESSION['pending_verification_user_id'], $_SESSION['pending_verification_next']);
            $pendingUserId = null;
            $pendingState = null;
        } elseif ($pendingState['is_verified']) {
            login_user($pendingState['id'], $pendingState['username']);
            $redirectTarget = !is_onboarding_completed($pdo, $pendingState['id']) ? 'survey.php' : 'index.php';
            header('Location: ' . $redirectTarget);
            exit;
        }
    }

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $csrf = isset($_POST['csrf_token']) && is_string($_POST['csrf_token']) ? $_POST['csrf_token'] : null;
        $action = isset($_POST['action']) && is_string($_POST['action']) ? trim($_POST['action']) : 'verify';
        $identifierInput = trim((string) ($_POST['identifier'] ?? ''));
        $codeInput = trim((string) ($_POST['code'] ?? ''));

        if (!verify_csrf($csrf)) {
            $statusMessage = tr(
                'Sesja formularza wygasła. Odśwież stronę i spróbuj ponownie.',
                'Your form session has expired. Refresh the page and try again.'
            );
            $statusTone = 'error';
        } else {
            // Ustal konto do weryfikacji: z sesji lub po podanym e-mailu / nazwie użytkownika
            $targetUserId = $pendingUserId;
            if ($targetUserId === null && $identifierInput !== '') {
                $lookupStmt = $pdo->prepare('
                    SELECT id
                    FROM users
                    WHERE is_active = 1 AND (email = ? OR username = ?)
                    LIMIT 1
                ');
                $lookupStmt->execute([utf8_strtolower($identifierInput), $identifierInput]);
                $foundId = $lookupStmt->fetchColumn();
                if ($foundId !== false) {
                    $targetUserId = (int) $foundId;
                    set_pending_verification_user($targetUserId);
                    $pendingUserId = $targetUserId;
                    $pendingState = fetch_user_verification_state($pdo, $targetUserId);
                }
            }

            if ($targetUserId === null) {
                $statusMessage = tr(
                    'Podaj adres e-mail lub nazwę konta, które chcesz zweryfikować.',
                    'Enter the email address or username of the account you want to verify.'
                );
                $statusTone = 'error';
            } elseif ($action === 'resend') {
                $issue = issue_email_verification_code($pdo, $targetUserId, true);
                if ($issue['ok']) {
                    $statusMessage = $issue['message'];
                    $statusTone = 'match';
                    if (!empty($issue['dev_code'])) {
                        $devCodePreview = (string) $issue['dev_code'];
                    }
                    $pendingState = fetch_user_verification_state($pdo, $targetUserId);
                } else {
                    $statusMessage = $issue['message'];
                    $statusTone = 'error';
                }
            } else {
                $verifyKey = get_client_ip() . '|' . $targetUserId;
                $verifyLimit = rate_limit_check('verify_email_code', $verifyKey, 10, 900);
                if (!$verifyLimit['allowed']) {
                    http_response_code(429);
                    header('Retry-After: ' . $verifyLimit['retry_after']);
                    $statusMessage = tr(
                        'Zbyt wiele prób wpisania kodu. Spróbuj ponownie za :time.',
                        'Too many code attempts. Please try again in :time.',
                        ['time' => format_retry_after_pl($verifyLimit['retry_after'])]
                    );
                    $statusTone = 'error';
                } else {
                    $verifyResult = verify_user_email_code($pdo, $targetUserId, $codeInput);
                    if ($verifyResult['ok'] && isset($verifyResult['user'])) {
                        rate_limit_clear('verify_email_code', $verifyKey);
                        $nextUrl = isset($_SESSION['pending_verification_next']) && is_string($_SESSION['pending_verification_next'])
                            ? safe_redirect_target($_SESSION['pending_verification_next'], 'index.php')
                            : 'index.php';

                        login_user($verifyResult['user']['id'], $verifyResult['user']['username']);

                        $redirectTarget = $nextUrl;
                        try {
                            if (!is_onboarding_completed($pdo, $verifyResult['user']['id'])) {
                                $redirectTarget = 'survey.php';
                            }
                        } catch (PDOException $onboardingError) {
                            error_log('MovieMatch verify_email.php onboarding check error: ' . $onboardingError->getMessage());
                        }

                        set_flash(
                            'survey_success',
                            tr(
                                'Adres e-mail został zweryfikowany. Witamy w MovieMatch!',
                                'Your email address has been verified. Welcome to MovieMatch!'
                            )
                        );
                        header('Location: ' . $redirectTarget);
                        exit;
                    }

                    rate_limit_hit('verify_email_code', $verifyKey, 10, 900);
                    $statusMessage = $verifyResult['message'];
                    $statusTone = 'error';
                }
            }
        }
    }
} catch (PDOException $exception) {
    error_log('MovieMatch verify_email.php DB error: ' . $exception->getMessage());
    $statusMessage = tr(
        'Nie udało się połączyć z bazą danych. Spróbuj ponownie za chwilę.',
        'Unable to connect to the database. Please try again in a moment.'
    );
    $statusTone = 'error';
}

$statusClass = match ($statusTone) {
    'error' => 'text-error',
    'match' => 'text-match',
    default => 'text-muted',
};

$pageTitle = tr('Weryfikacja adresu e-mail — MovieMatch', 'Email verification — MovieMatch');
$authScript = 'js/verify-code.js';
require __DIR__ . '/templates/auth_header.php';
?>
    <section aria-labelledby="verify-title" class="card-surface auth-card">
      <h1 id="verify-title" class="auth-title"><?= e(tr('Zweryfikuj e-mail', 'Verify email')) ?></h1>
      <p class="mt-2 text-sm leading-6 text-muted md:text-base">
        <?php if ($pendingState !== null): ?>
          <?php if (is_english()): ?>
            Enter the 8-character <strong class="font-mono text-ink">XXXX-XXXX</strong> code sent to
            <strong class="text-ink"><?= e(mask_email_address($pendingState['email'])) ?></strong> to unlock access to account
            <strong class="text-ink"><?= e($pendingState['username']) ?></strong>.
          <?php else: ?>
            Wpisz 8-znakowy kod w formacie <strong class="font-mono text-ink">XXXX-XXXX</strong> wysłany na adres
            <strong class="text-ink"><?= e(mask_email_address($pendingState['email'])) ?></strong>, aby odblokować dostęp do konta
            <strong class="text-ink"><?= e($pendingState['username']) ?></strong>.
          <?php endif; ?>
        <?php else: ?>
          <?php if (is_english()): ?>
            To access your account, confirm your email address by entering the <strong class="font-mono text-ink">XXXX-XXXX</strong> code from your email.
          <?php else: ?>
            Aby uzyskać dostęp do konta, potwierdź swój adres e-mail wpisując kod <strong class="font-mono text-ink">XXXX-XXXX</strong> z wiadomości e-mail.
          <?php endif; ?>
        <?php endif; ?>
      </p>

      <?php if ($devCodePreview !== null && $devCodePreview !== ''): ?>
        <div role="note" class="mt-4 rounded-xl border border-accent/60 bg-selected/80 p-3.5 text-sm">
          <p class="font-semibold text-focus"><?= e(tr('Tryb lokalny (MAIL_DEV_PREVIEW=1):', 'Local preview mode (MAIL_DEV_PREVIEW=1):')) ?></p>
          <p class="mt-1 text-muted">
            <?= e(tr('Kod weryfikacyjny:', 'Verification code:')) ?> <strong class="font-mono text-lg tracking-widest text-ink"><?= e($devCodePreview) ?></strong>
          </p>
        </div>
      <?php endif; ?>

      <form action="verify_email.php" method="post" class="mt-6 grid gap-4">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="verify">

        <?php if ($pendingState === null): ?>
          <div>
            <label for="verify-identifier" class="mb-2 block text-base leading-6 text-muted"><?= e(tr('E-mail lub nazwa użytkownika', 'Email or username')) ?></label>
            <input
              id="verify-identifier"
              name="identifier"
              type="text"
              maxlength="255"
              value="<?= e($identifierInput) ?>"
              autocomplete="username"
              autocapitalize="none"
              spellcheck="false"
              placeholder="<?= e(tr('adres@example.com', 'you@example.com')) ?>"
              class="auth-input"
              required
            >
          </div>
        <?php endif; ?>

        <div>
          <label for="verify-code" class="mb-2 block text-base leading-6 text-muted"><?= e(tr('Kod weryfikacyjny (XXXX-XXXX)', 'Verification code (XXXX-XXXX)')) ?></label>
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
          <?= e(tr('Zweryfikuj adres e-mail', 'Verify email address')) ?>
        </button>
      </form>

      <p id="verify-status" role="status" class="mt-4 text-sm leading-5 <?= e($statusClass) ?> empty:sr-only"><?= e($statusMessage) ?></p>

      <form action="verify_email.php" method="post" class="mt-4 border-t border-line/70 pt-4">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="resend">
        <?php if ($pendingState === null): ?>
          <input type="hidden" name="identifier" id="resend-identifier-mirror" value="<?= e($identifierInput) ?>">
        <?php endif; ?>
        <div class="flex flex-wrap items-center justify-between gap-2">
          <span class="text-sm text-muted"><?= e(tr('Nie dotarł kod lub wygasł?', "Didn't receive the code or it expired?")) ?></span>
          <button type="submit" class="action action-outline min-h-10 px-4 text-sm">
            <?= e(tr('Wyślij kod ponownie', 'Resend code')) ?>
          </button>
        </div>
      </form>

      <div class="mt-4 flex justify-center">
        <a href="login.php" class="auth-alternate"><?= e(tr('Wróć do logowania', 'Back to sign in')) ?></a>
      </div>
    </section>
<?php
require __DIR__ . '/templates/auth_footer.php';
