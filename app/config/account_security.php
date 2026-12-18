<?php
declare(strict_types=1);

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/mailer.php';
require_once __DIR__ . '/email_templates.php';

const VERIFICATION_CODE_ALPHABET = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
const VERIFICATION_CODE_TTL_MINUTES = 30;
const VERIFICATION_RESEND_COOLDOWN_SECONDS = 60;
const PASSWORD_RESET_TTL_MINUTES = 30;
const PASSWORD_RESET_COOLDOWN_SECONDS = 60;

/**
 * Generuje kryptograficznie losowy kod w formacie XXXX-XXXX.
 */
function generate_verification_code(): string
{
    $alphabet = VERIFICATION_CODE_ALPHABET;
    $maxIdx = strlen($alphabet) - 1;
    $part1 = '';
    $part2 = '';

    for ($i = 0; $i < 4; $i++) {
        $part1 .= $alphabet[random_int(0, $maxIdx)];
        $part2 .= $alphabet[random_int(0, $maxIdx)];
    }

    return $part1 . '-' . $part2;
}

/**
 * Normalizuje kod wprowadzony przez użytkownika do kanonicznego formatu XXXX-XXXX.
 * Zwraca pusty łańcuch, jeśli kod nie ma dokładnie 8 znaków alfanumerycznych.
 */
function normalize_verification_code(string $rawCode): string
{
    $upper = strtoupper(trim($rawCode));
    $clean = preg_replace('/[^A-Z0-9]/', '', $upper);
    if (!is_string($clean) || strlen($clean) !== 8) {
        return '';
    }

    return substr($clean, 0, 4) . '-' . substr($clean, 4, 4);
}

/**
 * Maskuje adres e-mail do bezpiecznego wyświetlenia w UI (np. ja***@example.com).
 */
function mask_email_address(string $email): string
{
    $parts = explode('@', trim($email), 2);
    if (count($parts) !== 2) {
        return '***';
    }

    [$local, $domain] = $parts;
    $len = strlen($local);
    if ($len <= 2) {
        $maskedLocal = substr($local, 0, 1) . '***';
    } else {
        $maskedLocal = substr($local, 0, 2) . str_repeat('*', min(5, $len - 2));
    }

    return $maskedLocal . '@' . $domain;
}

/**
 * Buduje pełny URL do pliku w katalogu app/ (np. dla linku resetowania hasła).
 * Używa zaufanego APP_URL z .env lub zweryfikowanego SERVER_NAME (nigdy surowego HTTP_HOST).
 */
function build_app_absolute_url(string $relativePath): string
{
    $appUrl = trim(env_value('APP_URL', ''));
    if ($appUrl !== '') {
        $parsedAppUrl = parse_url($appUrl);
        $appScheme = strtolower((string) ($parsedAppUrl['scheme'] ?? ''));
        $appHost = (string) ($parsedAppUrl['host'] ?? '');
        if (
            filter_var($appUrl, FILTER_VALIDATE_URL) !== false
            && in_array($appScheme, ['http', 'https'], true)
            && $appHost !== ''
        ) {
            return rtrim($appUrl, '/') . '/' . ltrim($relativePath, '/');
        }
    }

    $scheme = is_https_request() ? 'https' : 'http';
    $serverName = trim((string) ($_SERVER['SERVER_NAME'] ?? ''));
    if (
        $serverName !== ''
        && preg_match('/^[a-zA-Z0-9.-]+$/', $serverName) === 1
        && !str_starts_with($serverName, '.')
        && !str_ends_with($serverName, '.')
        && !str_contains($serverName, '..')
    ) {
        $host = $serverName;
        $serverPort = isset($_SERVER['SERVER_PORT']) && ctype_digit((string) $_SERVER['SERVER_PORT'])
            ? (int) $_SERVER['SERVER_PORT']
            : 0;
        if ($serverPort > 0 && $serverPort !== 80 && $serverPort !== 443) {
            $host .= ':' . $serverPort;
        }
    } else {
        $host = '127.0.0.1:8000';
    }

    $scriptName = str_replace('\\', '/', (string) ($_SERVER['SCRIPT_NAME'] ?? '/index.php'));
    $dir = dirname($scriptName);

    if (str_ends_with($dir, '/api')) {
        $dir = dirname($dir);
    }
    if ($dir === '/' || $dir === '.' || $dir === '\\') {
        $dir = '';
    }

    return $scheme . '://' . $host . $dir . '/' . ltrim($relativePath, '/');
}

/**
 * Sprawdza raz na żądanie, czy tabela users posiada kolumny weryfikacji e-mail (migracja 008).
 */
function users_has_email_verification_columns(PDO $pdo): bool
{
    static $hasColumns = null;
    if ($hasColumns !== null) {
        return $hasColumns;
    }

    $hasColumns = false;
    try {
        $stmt = $pdo->query("SHOW COLUMNS FROM users LIKE 'email_verified_at'");
        $hasColumns = $stmt !== false && $stmt->fetch() !== false;
    } catch (PDOException $exception) {
        error_log('MovieMatch users_has_email_verification_columns error: ' . $exception->getMessage());
    }

    return $hasColumns;
}

/**
 * Sprawdza raz na żądanie, czy tabela users posiada kolumnę session_version (migracja 012).
 */
function users_has_session_version_column(PDO $pdo): bool
{
    static $hasColumn = null;
    if ($hasColumn !== null) {
        return $hasColumn;
    }

    $hasColumn = false;
    try {
        $stmt = $pdo->query("SHOW COLUMNS FROM users LIKE 'session_version'");
        $hasColumn = $stmt !== false && $stmt->fetch() !== false;
    } catch (PDOException $exception) {
        error_log('MovieMatch users_has_session_version_column error: ' . $exception->getMessage());
    }

    return $hasColumn;
}

/**
 * Pobiera bieżący numer wersji sesji użytkownika (lub null, jeśli brak kolumny lub aktywnego konta).
 */
function fetch_user_session_version(PDO $pdo, int $userId): ?int
{
    if ($userId <= 0 || !users_has_session_version_column($pdo)) {
        return null;
    }

    $stmt = $pdo->prepare('SELECT session_version FROM users WHERE id = ? AND is_active = 1 LIMIT 1');
    $stmt->execute([$userId]);
    $value = $stmt->fetchColumn();
    if ($value === false || $value === null) {
        return null;
    }

    return (int) $value;
}

/**
 * Pobiera stan weryfikacji użytkownika po ID.
 *
 * @return array{
 *     id: int,
 *     username: string,
 *     email: string,
 *     is_active: bool,
 *     is_verified: bool,
 *     has_active_code: bool,
 *     seconds_until_resend: int,
 *     session_version: ?int
 * }|null
 */
function fetch_user_verification_state(PDO $pdo, int $userId): ?array
{
    if ($userId <= 0 || !users_has_email_verification_columns($pdo)) {
        return null;
    }

    $selectSessionVersion = users_has_session_version_column($pdo)
        ? 'session_version,'
        : 'NULL AS session_version,';

    $stmt = $pdo->prepare("
        SELECT
            id,
            username,
            email,
            is_active,
            {$selectSessionVersion}
            email_verified_at,
            email_verification_code_hash,
            email_verification_expires_at,
            email_verification_sent_at,
            IF(email_verification_expires_at IS NOT NULL AND email_verification_expires_at > NOW(), 1, 0) AS code_not_expired,
            IF(
                email_verification_sent_at IS NOT NULL,
                GREATEST(0, ? - TIMESTAMPDIFF(SECOND, email_verification_sent_at, NOW())),
                0
            ) AS seconds_until_resend
        FROM users
        WHERE id = ?
        LIMIT 1
    ");
    $stmt->execute([VERIFICATION_RESEND_COOLDOWN_SECONDS, $userId]);
    $row = $stmt->fetch();

    if ($row === false) {
        return null;
    }

    return [
        'id' => (int) $row['id'],
        'username' => (string) $row['username'],
        'email' => (string) $row['email'],
        'is_active' => (int) $row['is_active'] === 1,
        'is_verified' => $row['email_verified_at'] !== null,
        'has_active_code' => !empty($row['email_verification_code_hash']) && (int) $row['code_not_expired'] === 1,
        'seconds_until_resend' => (int) $row['seconds_until_resend'],
        'session_version' => $row['session_version'] !== null ? (int) $row['session_version'] : null,
    ];
}

/**
 * Generuje nowy kod weryfikacyjny XXXX-XXXX, zapisuje jego hash w bazie i wysyła wiadomość e-mail.
 *
 * @return array{ok: bool, message: string, dev_code?: string, cooldown_seconds?: int}
 */
function issue_email_verification_code(PDO $pdo, int $userId, bool $respectCooldown = true): array
{
    if (!users_has_email_verification_columns($pdo)) {
        return [
            'ok' => false,
            'message' => 'Kolumny weryfikacji e-mail nie są jeszcze utworzone. Uruchom migrację 008.',
        ];
    }

    $state = fetch_user_verification_state($pdo, $userId);
    if ($state === null || !$state['is_active']) {
        return ['ok' => false, 'message' => 'Nie znaleziono aktywnego konta.'];
    }

    if ($state['is_verified']) {
        return ['ok' => true, 'message' => 'Adres e-mail jest już zweryfikowany.'];
    }

    if ($respectCooldown && $state['seconds_until_resend'] > 0) {
        return [
            'ok' => false,
            'message' => sprintf('Nowy kod możesz wysłać za %d s.', $state['seconds_until_resend']),
            'cooldown_seconds' => $state['seconds_until_resend'],
        ];
    }

    $code = generate_verification_code();
    $codeHash = password_hash($code, PASSWORD_DEFAULT);

    $updateStmt = $pdo->prepare('
        UPDATE users
        SET email_verification_code_hash = ?,
            email_verification_expires_at = DATE_ADD(NOW(), INTERVAL ? MINUTE),
            email_verification_sent_at = NOW()
        WHERE id = ?
    ');
    $updateStmt->execute([$codeHash, VERIFICATION_CODE_TTL_MINUTES, $userId]);

    $verifyUrl = build_app_absolute_url('verify_email.php');
    $subject = 'MovieMatch — Kod weryfikacyjny adresu e-mail';
    $body = implode("\n", [
        'Cześć ' . $state['username'] . ',',
        '',
        'Wysłaliśmy kod weryfikacyjny wymagany do potwierdzenia adresu e-mail i odblokowania dostępu do Twojego konta w MovieMatch.',
        '',
        '    ' . $code,
        '',
        'Kod jest ważny przez ' . VERIFICATION_CODE_TTL_MINUTES . ' minut.',
        'Strona weryfikacji: ' . $verifyUrl,
        '',
        'Jeśli nie wykonywałeś/aś tej czynności, zignoruj tę wiadomość — bez wpisania kodu nikt nie uzyska dostępu do Twojego konta.',
    ]);

    $logoAttachments = get_moviematch_email_logo_attachments();
    $htmlBody = build_email_verification_html(
        $state['username'],
        $code,
        $verifyUrl,
        VERIFICATION_CODE_TTL_MINUTES,
        $logoAttachments !== []
    );

    send_app_email($state['email'], $subject, $body, $htmlBody, $logoAttachments);

    $result = [
        'ok' => true,
        'message' => 'Wysłaliśmy kod weryfikacyjny (XXXX-XXXX) na adres ' . mask_email_address($state['email']) . '.',
    ];

    if (is_mail_dev_preview_enabled()) {
        $result['dev_code'] = $code;
    }

    return $result;
}

/**
 * Sprawdza podany kod XXXX-XXXX i oznacza adres e-mail użytkownika jako zweryfikowany.
 *
 * @return array{ok: bool, message: string, user?: array{id: int, username: string}}
 */
function verify_user_email_code(PDO $pdo, int $userId, string $rawCode): array
{
    if (!users_has_email_verification_columns($pdo)) {
        return ['ok' => false, 'message' => 'Brak kolumn weryfikacji e-mail (uruchom migrację 008).'];
    }

    $code = normalize_verification_code($rawCode);
    if ($code === '') {
        return ['ok' => false, 'message' => 'Wpisz poprawny kod w formacie XXXX-XXXX.'];
    }

    $stmt = $pdo->prepare('
        SELECT
            id,
            username,
            is_active,
            email_verified_at,
            email_verification_code_hash,
            IF(email_verification_expires_at IS NOT NULL AND email_verification_expires_at >= NOW(), 1, 0) AS is_not_expired
        FROM users
        WHERE id = ?
        LIMIT 1
    ');
    $stmt->execute([$userId]);
    $row = $stmt->fetch();

    if ($row === false || (int) $row['is_active'] !== 1) {
        return ['ok' => false, 'message' => 'Nie znaleziono konta do weryfikacji.'];
    }

    if ($row['email_verified_at'] !== null) {
        return [
            'ok' => false,
            'message' => 'Adres e-mail jest już zweryfikowany. Zaloguj się na swoje konto.',
        ];
    }

    $hash = is_string($row['email_verification_code_hash']) ? $row['email_verification_code_hash'] : '';
    if ($hash === '' || (int) $row['is_not_expired'] !== 1) {
        return ['ok' => false, 'message' => 'Kod weryfikacyjny wygasł. Kliknij „Wyślij kod ponownie”.'];
    }

    if (!password_verify($code, $hash)) {
        return ['ok' => false, 'message' => 'Nieprawidłowy kod weryfikacyjny. Sprawdź wiadomość e-mail i spróbuj ponownie.'];
    }

    $confirmStmt = $pdo->prepare('
        UPDATE users
        SET email_verified_at = NOW(),
            email_verification_code_hash = NULL,
            email_verification_expires_at = NULL
        WHERE id = ?
    ');
    $confirmStmt->execute([$userId]);

    return [
        'ok' => true,
        'message' => 'Adres e-mail został pomyślnie zweryfikowany!',
        'user' => ['id' => (int) $row['id'], 'username' => (string) $row['username']],
    ];
}

/**
 * Tworzy żądanie przywrócenia hasła dla podanego adresu e-mail (link + kod XXXX-XXXX).
 * Ze względów bezpieczeństwa zwraca zawsze ogólny komunikat, nie zdradzając czy konto istnieje.
 *
 * @return array{ok: bool, message: string, dev_reset_url?: string, dev_code?: string}
 */
function create_password_reset_request(PDO $pdo, string $rawEmail): array
{
    $email = utf8_strtolower(trim($rawEmail));
    $genericMessage = 'Jeśli konto powiązane z tym adresem e-mail istnieje w MovieMatch, wysłaliśmy wiadomość z linkiem i kodem do ustawienia nowego hasła.';

    if ($email === '' || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
        return ['ok' => false, 'message' => 'Podaj poprawny adres e-mail.'];
    }

    $userStmt = $pdo->prepare('
        SELECT id, username, email
        FROM users
        WHERE email = ? AND is_active = 1
        LIMIT 1
    ');
    $userStmt->execute([$email]);
    $userRow = $userStmt->fetch();

    if ($userRow === false) {
        return ['ok' => true, 'message' => $genericMessage];
    }

    $userId = (int) $userRow['id'];

    // Prosty limit częstotliwości (cooldown 60 s), bez ujawniania istnienia konta
    $recentStmt = $pdo->prepare('
        SELECT 1
        FROM password_reset_tokens
        WHERE user_id = ?
          AND used_at IS NULL
          AND created_at > DATE_SUB(NOW(), INTERVAL ? SECOND)
        LIMIT 1
    ');
    $recentStmt->execute([$userId, PASSWORD_RESET_COOLDOWN_SECONDS]);
    if ($recentStmt->fetchColumn() !== false) {
        return ['ok' => true, 'message' => $genericMessage];
    }

    // Unieważnij wcześniejsze nieużyte tokeny
    $pdo->prepare('
        UPDATE password_reset_tokens
        SET used_at = NOW()
        WHERE user_id = ? AND used_at IS NULL
    ')->execute([$userId]);

    $rawToken = bin2hex(random_bytes(32));
    $tokenHash = hash('sha256', $rawToken);
    $resetCode = generate_verification_code();
    $codeHash = password_hash($resetCode, PASSWORD_DEFAULT);

    $insertStmt = $pdo->prepare('
        INSERT INTO password_reset_tokens (user_id, token_hash, code_hash, expires_at)
        VALUES (?, ?, ?, DATE_ADD(NOW(), INTERVAL ? MINUTE))
    ');
    $insertStmt->execute([$userId, $tokenHash, $codeHash, PASSWORD_RESET_TTL_MINUTES]);

    $resetUrl = build_app_absolute_url('reset_password.php?token=' . rawurlencode($rawToken));
    $subject = 'MovieMatch — Przywracanie hasła';
    $body = implode("\n", [
        'Cześć ' . (string) $userRow['username'] . ',',
        '',
        'Otrzymaliśmy prośbę o zmianę hasła do Twojego konta MovieMatch.',
        '',
        'Kliknij poniższy link, aby ustawić nowe hasło:',
        $resetUrl,
        '',
        'Możesz też wpisać ręcznie jednorazowy kod na stronie resetowania hasła:',
        '    ' . $resetCode,
        '',
        'Link oraz kod są ważne przez ' . PASSWORD_RESET_TTL_MINUTES . ' minut i można ich użyć tylko raz.',
        'Jeśli nie prosiłeś/aś o zresetowanie hasła, zignoruj tę wiadomość — Twoje obecne hasło pozostanie bez zmian.',
    ]);

    $logoAttachments = get_moviematch_email_logo_attachments();
    $htmlBody = build_password_reset_html(
        (string) $userRow['username'],
        $resetUrl,
        $resetCode,
        PASSWORD_RESET_TTL_MINUTES,
        $logoAttachments !== []
    );

    send_app_email((string) $userRow['email'], $subject, $body, $htmlBody, $logoAttachments);

    $result = ['ok' => true, 'message' => $genericMessage];
    if (is_mail_dev_preview_enabled()) {
        $result['dev_reset_url'] = $resetUrl;
        $result['dev_code'] = $resetCode;
    }

    return $result;
}

/**
 * Waliduje token przywracania hasła z parametru URL.
 *
 * @return array{reset_id: int, user_id: int, username: string, email: string}|null
 */
function find_valid_password_reset_by_token(PDO $pdo, string $rawToken): ?array
{
    $cleanToken = trim($rawToken);
    if ($cleanToken === '' || !preg_match('/^[a-f0-9]{64}$/i', $cleanToken)) {
        return null;
    }

    $tokenHash = hash('sha256', strtolower($cleanToken));
    $stmt = $pdo->prepare('
        SELECT
            prt.id AS reset_id,
            u.id AS user_id,
            u.username,
            u.email
        FROM password_reset_tokens prt
        INNER JOIN users u ON u.id = prt.user_id
        WHERE prt.token_hash = ?
          AND prt.used_at IS NULL
          AND prt.expires_at >= NOW()
          AND u.is_active = 1
        LIMIT 1
    ');
    $stmt->execute([$tokenHash]);
    $row = $stmt->fetch();

    if ($row === false) {
        return null;
    }

    return [
        'reset_id' => (int) $row['reset_id'],
        'user_id' => (int) $row['user_id'],
        'username' => (string) $row['username'],
        'email' => (string) $row['email'],
    ];
}

/**
 * Waliduje parę e-mail + kod XXXX-XXXX do resetowania hasła.
 *
 * @return array{reset_id: int, user_id: int, username: string, email: string}|null
 */
function find_valid_password_reset_by_email_and_code(PDO $pdo, string $rawEmail, string $rawCode): ?array
{
    $email = utf8_strtolower(trim($rawEmail));
    $code = normalize_verification_code($rawCode);
    if ($email === '' || $code === '') {
        return null;
    }

    $stmt = $pdo->prepare('
        SELECT
            prt.id AS reset_id,
            prt.code_hash,
            u.id AS user_id,
            u.username,
            u.email
        FROM password_reset_tokens prt
        INNER JOIN users u ON u.id = prt.user_id
        WHERE u.email = ?
          AND u.is_active = 1
          AND prt.used_at IS NULL
          AND prt.expires_at >= NOW()
        ORDER BY prt.created_at DESC
        LIMIT 5
    ');
    $stmt->execute([$email]);

    foreach ($stmt->fetchAll() as $row) {
        $hash = is_string($row['code_hash']) ? $row['code_hash'] : '';
        if ($hash !== '' && password_verify($code, $hash)) {
            return [
                'reset_id' => (int) $row['reset_id'],
                'user_id' => (int) $row['user_id'],
                'username' => (string) $row['username'],
                'email' => (string) $row['email'],
            ];
        }
    }

    return null;
}

/**
 * Sprawdza, czy hasło spełnia politykę bezpieczeństwa MovieMatch:
 * - min. 8 liter,
 * - min. 1 cyfra,
 * - min. 1 znak specjalny (bez spacji),
 * - maksymalnie 128 znaków.
 *
 * Zwraca komunikat błędu po polsku albo null, jeśli hasło jest poprawne.
 */
function validate_strong_password(
    string $password,
    string $emptyMessage = 'Podaj hasło.'
): ?string {
    if ($password === '') {
        return $emptyMessage;
    }

    if (utf8_strlen($password) > 128) {
        return 'Hasło jest zbyt długie (maksymalnie 128 znaków).';
    }

    $lettersCount = preg_match_all('/\p{L}/u', $password);
    $digitsCount = preg_match_all('/[0-9]/', $password);
    $specialCount = preg_match_all('/[^\p{L}\p{N}\s]/u', $password);

    $missing = [];
    if ($lettersCount < 8) {
        $missing[] = 'min. 8 liter';
    }
    if ($digitsCount < 1) {
        $missing[] = 'min. 1 cyfrę';
    }
    if ($specialCount < 1) {
        $missing[] = 'min. 1 znak specjalny';
    }

    if ($missing !== []) {
        return 'Hasło musi zawierać: ' . implode(', ', $missing) . '.';
    }

    return null;
}

/**
 * Renderuje listę wymagań hasła (aktualizowaną na żywo przez js/password-policy.js).
 */
function render_password_requirements_html(string $inputId): string
{
    $safeInputId = htmlspecialchars($inputId, ENT_QUOTES, 'UTF-8');

    return <<<HTML
<ul
  class="mt-2.5 grid gap-1 rounded-xl border border-line/70 bg-page/50 px-3.5 py-2.5 text-xs leading-5 text-muted"
  data-password-checklist="{$safeInputId}"
>
  <li data-rule="letters" class="flex items-center justify-between gap-2">
    <span><span data-rule-icon aria-hidden="true">•</span> Min. 8 liter</span>
    <span data-rule-count class="font-mono text-[11px]">0/8</span>
  </li>
  <li data-rule="digits" class="flex items-center justify-between gap-2">
    <span><span data-rule-icon aria-hidden="true">•</span> Min. 1 cyfra</span>
    <span data-rule-count class="font-mono text-[11px]">0/1</span>
  </li>
  <li data-rule="special" class="flex items-center justify-between gap-2">
    <span><span data-rule-icon aria-hidden="true">•</span> Min. 1 znak specjalny (np. ! @ # $ %)</span>
    <span data-rule-count class="font-mono text-[11px]">0/1</span>
  </li>
</ul>
HTML;
}

/**
 * Zapisuje nowe zahaszowane hasło i oznacza tokeny resetowania użytkownika jako zużyte.
 */
function complete_password_reset(PDO $pdo, int $resetId, int $userId, string $newPassword): void
{
    $newHash = password_hash($newPassword, PASSWORD_DEFAULT);

    $hasSessionVersion = users_has_session_version_column($pdo);

    $pdo->beginTransaction();
    try {
        if ($hasSessionVersion) {
            $pdo->prepare('UPDATE users SET password_hash = ?, session_version = session_version + 1 WHERE id = ?')
                ->execute([$newHash, $userId]);
        } else {
            $pdo->prepare('UPDATE users SET password_hash = ? WHERE id = ?')
                ->execute([$newHash, $userId]);
        }

        $pdo->prepare('
            UPDATE password_reset_tokens
            SET used_at = NOW()
            WHERE user_id = ? AND (id = ? OR used_at IS NULL)
        ')->execute([$userId, $resetId]);

        $pdo->commit();
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $exception;
    }
}
