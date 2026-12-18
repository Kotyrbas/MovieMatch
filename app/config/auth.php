<?php
declare(strict_types=1);

require_once __DIR__ . '/i18n.php';

/**
 * Sprawdza, czy bieżące żądanie przyszło przez HTTPS (także za reverse proxy Caddy/Nginx).
 */
function is_https_request(): bool
{
    if (!empty($_SERVER['HTTPS']) && strtolower((string) $_SERVER['HTTPS']) !== 'off') {
        return true;
    }

    if (isset($_SERVER['HTTP_X_FORWARDED_PROTO']) && strtolower((string) $_SERVER['HTTP_X_FORWARDED_PROTO']) === 'https') {
        return true;
    }

    return isset($_SERVER['SERVER_PORT']) && (int) $_SERVER['SERVER_PORT'] === 443;
}

const SESSION_IDLE_TIMEOUT_SECONDS = 7200; // 2 godziny bezczynności

/**
 * Wysyła standardowe nagłówki bezpieczeństwa HTTP (OWASP).
 */
function send_security_headers(): void
{
    static $sent = false;
    if ($sent || PHP_SAPI === 'cli' || headers_sent()) {
        return;
    }
    $sent = true;

    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: DENY');
    header('Referrer-Policy: strict-origin-when-cross-origin');
    header('Permissions-Policy: camera=(), microphone=(), geolocation=()');

    if (is_https_request()) {
        header('Strict-Transport-Security: max-age=31536000; includeSubDomains');
    }

    $turnstileEnabled = function_exists('env_value')
        && trim(env_value('TURNSTILE_SITE_KEY', '')) !== ''
        && trim(env_value('TURNSTILE_SECRET_KEY', '')) !== '';

    $scriptSrc = $turnstileEnabled
        ? "'self' https://challenges.cloudflare.com"
        : "'self'";
    $frameSrc = $turnstileEnabled
        ? "https://challenges.cloudflare.com"
        : "'none'";
    $connectSrc = $turnstileEnabled
        ? "'self' https://challenges.cloudflare.com"
        : "'self'";

    $csp = implode('; ', [
        "default-src 'self'",
        "script-src {$scriptSrc}",
        "style-src 'self' 'unsafe-inline'",
        "img-src 'self' https://image.tmdb.org data:",
        "font-src 'self' data:",
        "connect-src {$connectSrc}",
        "frame-src {$frameSrc}",
        "object-src 'none'",
        "base-uri 'self'",
        "form-action 'self'",
        "frame-ancestors 'none'",
    ]);
    header('Content-Security-Policy: ' . $csp);
}

/**
 * Bezpiecznie uruchamia sesję PHP z flagami HttpOnly, SameSite=Lax, Secure (HTTPS)
 * oraz automatycznym wygasaniem po bezczynności.
 * Parametr $touchActivity = false pozwala endpointom pollingowym sprawdzić ważność sesji
 * bez przedłużania znacznika ostatniej aktywności użytkownika.
 */
function start_session(bool $touchActivity = true): void
{
    send_security_headers();

    if (session_status() === PHP_SESSION_ACTIVE) {
        return;
    }

    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');
    ini_set('session.cookie_httponly', '1');
    ini_set('session.gc_maxlifetime', (string) SESSION_IDLE_TIMEOUT_SECONDS);

    session_set_cookie_params([
        'lifetime' => 0,
        'path' => '/',
        'domain' => '',
        'secure' => is_https_request(),
        'httponly' => true,
        'samesite' => 'Lax',
    ]);

    session_start();

    $now = time();
    if (
        !empty($_SESSION['user_id'])
        && isset($_SESSION['_last_activity'])
        && is_int($_SESSION['_last_activity'])
        && ($now - $_SESSION['_last_activity']) > SESSION_IDLE_TIMEOUT_SECONDS
    ) {
        $_SESSION = [];
        session_regenerate_id(true);
        $_SESSION['_flash'] = [
            'login_notice' => tr(
                'Sesja wygasła z powodu bezczynności. Zaloguj się ponownie.',
                'Your session expired due to inactivity. Please sign in again.'
            ),
        ];
    }

    if ($touchActivity || !isset($_SESSION['_last_activity']) || !is_int($_SESSION['_last_activity'])) {
        $_SESSION['_last_activity'] = $now;
    }
}

/**
 * Bezpieczne escapowanie danych do HTML (ochrona przed XSS).
 */
function e(mixed $value): string
{
    return htmlspecialchars((string) ($value ?? ''), ENT_QUOTES, 'UTF-8');
}

/**
 * Zwraca ścieżkę do lokalnego zasobu (CSS/JS) z automatycznym cache-bustingiem (?v=mtime),
 * aby przeglądarki Chromium/Edge/Safari/Opera zawsze pobierały najnowszą wersję po deployu.
 */
function asset_url(string $relativePath): string
{
    $clean = ltrim($relativePath, '/');
    $fullPath = dirname(__DIR__) . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $clean);
    if (is_file($fullPath)) {
        $mtime = @filemtime($fullPath);
        if (is_int($mtime) && $mtime > 0) {
            return $clean . '?v=' . $mtime;
        }
    }
    return $clean;
}

/**
 * Zapisuje identyfikator konta oczekującego na weryfikację adresu e-mail.
 * Parametr $trusted = true ustawiamy WYŁĄCZNIE po poprawnej rejestracji lub uwierzytelnieniu hasłem w tej samej sesji.
 */
function set_pending_verification_user(int $userId, ?string $nextUrl = null, bool $trusted = false): void
{
    start_session();
    $_SESSION['pending_verification_user_id'] = $userId;
    $_SESSION['pending_verification_trusted'] = $trusted;
    if ($nextUrl !== null && $nextUrl !== '') {
        $_SESSION['pending_verification_next'] = safe_redirect_target($nextUrl, 'index.php');
    }
}

/**
 * Czyści dane oczekującej weryfikacji e-mail z sesji.
 */
function clear_pending_verification_user(): void
{
    start_session();
    unset(
        $_SESSION['pending_verification_user_id'],
        $_SESSION['pending_verification_next'],
        $_SESSION['pending_verification_trusted']
    );
}

/**
 * Zwraca true wyłącznie gdy konto oczekujące na weryfikację zostało zweryfikowane hasłem/rejestracją w bieżącej sesji.
 */
function is_pending_verification_trusted(int $userId): bool
{
    start_session();
    return !empty($_SESSION['pending_verification_trusted'])
        && isset($_SESSION['pending_verification_user_id'])
        && is_numeric($_SESSION['pending_verification_user_id'])
        && (int) $_SESSION['pending_verification_user_id'] === $userId;
}

/**
 * Zwraca ID konta oczekującego na weryfikację e-mail albo null.
 */
function get_pending_verification_user_id(): ?int
{
    start_session();
    if (empty($_SESSION['pending_verification_user_id']) || !is_numeric($_SESSION['pending_verification_user_id'])) {
        return null;
    }
    return (int) $_SESSION['pending_verification_user_id'];
}

/**
 * Sprawdza raz na żądanie, czy zalogowany w sesji użytkownik ma ważną wersję sesji oraz zweryfikowany adres e-mail.
 * Unieważnia sesję po resecie hasła (session_version) i odcina dostęp dla niezweryfikowanych kont.
 */
function enforce_verified_session_user(int $userId): bool
{
    static $checkedUserId = null;
    static $isVerified = true;

    if ($checkedUserId === $userId) {
        return $isVerified;
    }

    $checkedUserId = $userId;
    $isVerified = true;

    $scriptName = basename((string) ($_SERVER['SCRIPT_NAME'] ?? ''));
    $verificationBypassScripts = [
        'verify_email.php',
        'logout.php',
        'login.php',
        'register.php',
        'forgot_password.php',
        'reset_password.php',
    ];

    try {
        require_once __DIR__ . '/db.php';
        require_once __DIR__ . '/account_security.php';
        $pdo = get_db();

        $hasVerificationColumns = users_has_email_verification_columns($pdo);
        $hasSessionVersionColumn = users_has_session_version_column($pdo);

        if (!$hasVerificationColumns && !$hasSessionVersionColumn) {
            return true;
        }

        $state = null;
        $dbSessionVersion = null;

        if ($hasVerificationColumns) {
            $state = fetch_user_verification_state($pdo, $userId);
            if ($state === null || !$state['is_active']) {
                logout_user();
                $isVerified = false;
                return false;
            }
            $dbSessionVersion = $state['session_version'] ?? null;
        } else {
            $dbSessionVersion = fetch_user_session_version($pdo, $userId);
            if ($dbSessionVersion === null) {
                logout_user();
                $isVerified = false;
                return false;
            }
        }

        // Unieważnienie aktywnych sesji po resecie/zmianie hasła (users.session_version)
        if ($hasSessionVersionColumn && $dbSessionVersion !== null) {
            $sessionHasVersion = isset($_SESSION['session_version']) && is_int($_SESSION['session_version']);
            $versionMismatch = $sessionHasVersion
                ? ($_SESSION['session_version'] !== $dbSessionVersion)
                : ($dbSessionVersion > 1);

            if ($versionMismatch) {
                $isVerified = false;
                $_SESSION = [];
                session_regenerate_id(true);
                set_flash('login_notice', 'Hasło zostało zmienione. Zaloguj się ponownie.');

                if (in_array($scriptName, $verificationBypassScripts, true)) {
                    return false;
                }

                $inApiDir = str_ends_with(str_replace('\\', '/', dirname((string) ($_SERVER['SCRIPT_NAME'] ?? '/'))), '/api');
                $loginTarget = $inApiDir ? '../login.php' : 'login.php';

                if (wants_json()) {
                    json_response([
                        'ok' => false,
                        'error' => 'Hasło zostało zmienione. Zaloguj się ponownie.',
                        'login_url' => 'login.php',
                    ], 401);
                }

                header('Location: ' . $loginTarget);
                exit;
            }

            if (!$sessionHasVersion) {
                $_SESSION['session_version'] = $dbSessionVersion;
            }
        }

        if (!$hasVerificationColumns || ($state !== null && $state['is_verified'])) {
            return true;
        }

        // Konto (w tym stare konto sprzed migracji) nie jest zweryfikowane — odcinamy dostęp!
        $isVerified = false;
        unset($_SESSION['user_id'], $_SESSION['username'], $_SESSION['session_version']);
        set_pending_verification_user($userId, null, false);

        if ($state !== null && !$state['has_active_code']) {
            $issue = issue_email_verification_code($pdo, $userId, false);
            if (!empty($issue['dev_code'])) {
                set_flash('verify_dev_code', (string) $issue['dev_code']);
            }
        }

        if (in_array($scriptName, $verificationBypassScripts, true)) {
            return false;
        }

        set_flash(
            'verify_notice',
            tr(
                'Dostęp do konta wymaga weryfikacji adresu e-mail. Wpisz kod XXXX-XXXX wysłany na Twój e-mail.',
                'Account access requires email verification. Enter the XXXX-XXXX code sent to your email.'
            )
        );

        $inApiDir = str_ends_with(str_replace('\\', '/', dirname((string) ($_SERVER['SCRIPT_NAME'] ?? '/'))), '/api');
        $verifyTarget = $inApiDir ? '../verify_email.php' : 'verify_email.php';

        if (wants_json()) {
            json_response([
                'ok' => false,
                'requires_verification' => true,
                'error' => tr(
                    'Twoje konto wymaga weryfikacji adresu e-mail (kod XXXX-XXXX).',
                    'Your account requires email verification (XXXX-XXXX code).'
                ),
                'redirect' => 'verify_email.php',
            ], 403);
        }

        header('Location: ' . $verifyTarget);
        exit;
    } catch (Throwable $exception) {
        error_log('MovieMatch enforce_verified_session_user error: ' . $exception->getMessage());
        return true;
    }
}

/**
 * Sprawdza raz na żądanie, czy zalogowany użytkownik ukończył początkową ankietę preferencji (FR-01).
 * Jeśli użytkownik zamknął przeglądarkę po rejestracji/weryfikacji lub przeszedł na inną podstronę,
 * przekierowuje go z powrotem do survey.php aż do ukończenia ankiety.
 */
function enforce_onboarding_survey_for_session_user(int $userId): void
{
    static $checkedUserId = null;

    if ($checkedUserId === $userId) {
        return;
    }
    $checkedUserId = $userId;

    $scriptName = basename((string) ($_SERVER['SCRIPT_NAME'] ?? ''));
    $onboardingBypassScripts = [
        'survey.php',
        'logout.php',
        'verify_email.php',
        'login.php',
        'register.php',
        'forgot_password.php',
        'reset_password.php',
    ];

    if (in_array($scriptName, $onboardingBypassScripts, true)) {
        return;
    }

    $inApiDir = str_ends_with(str_replace('\\', '/', dirname((string) ($_SERVER['SCRIPT_NAME'] ?? '/'))), '/api');
    if ($inApiDir || wants_json() || (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET')) {
        return;
    }

    try {
        require_once __DIR__ . '/db.php';
        require_once __DIR__ . '/movies_repository.php';
        $pdo = get_db();

        if (is_onboarding_completed($pdo, $userId)) {
            return;
        }

        $queryString = isset($_SERVER['QUERY_STRING']) && is_string($_SERVER['QUERY_STRING']) && $_SERVER['QUERY_STRING'] !== ''
            ? '?' . $_SERVER['QUERY_STRING']
            : '';
        $requestedRelative = $scriptName . $queryString;
        if ($scriptName !== '' && $scriptName !== 'index.php') {
            $safeTarget = safe_redirect_target($requestedRelative, 'index.php');
            if ($safeTarget !== 'index.php') {
                $_SESSION['onboarding_next'] = $safeTarget;
            }
        }

        header('Location: survey.php');
        exit;
    } catch (Throwable $exception) {
        error_log('MovieMatch enforce_onboarding_survey_for_session_user error: ' . $exception->getMessage());
    }
}

/**
 * Zwraca dane zalogowanego użytkownika albo null dla gościa.
 *
 * @return array{id: int, username: string}|null
 */
function current_user(): ?array
{
    start_session();

    if (empty($_SESSION['user_id']) || !is_numeric($_SESSION['user_id'])) {
        return null;
    }

    $userId = (int) $_SESSION['user_id'];
    if (!enforce_verified_session_user($userId)) {
        return null;
    }

    enforce_onboarding_survey_for_session_user($userId);

    return [
        'id' => $userId,
        'username' => (string) ($_SESSION['username'] ?? ''),
    ];
}

function is_logged_in(): bool
{
    return current_user() !== null;
}

/**
 * Zapisuje sesję po udanym logowaniu i regeneruje identyfikator sesji.
 */
function login_user(int $userId, string $username, ?int $sessionVersion = null): void
{
    start_session();
    session_regenerate_id(true);
    unset(
        $_SESSION['pending_verification_user_id'],
        $_SESSION['pending_verification_next'],
        $_SESSION['pending_verification_trusted']
    );
    $_SESSION['user_id'] = $userId;
    $_SESSION['username'] = $username;
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    $_SESSION['_last_activity'] = time();

    if ($sessionVersion === null) {
        try {
            require_once __DIR__ . '/db.php';
            require_once __DIR__ . '/account_security.php';
            $pdo = get_db();
            $sessionVersion = fetch_user_session_version($pdo, $userId);
        } catch (Throwable $exception) {
            error_log('MovieMatch login_user session_version fetch error: ' . $exception->getMessage());
        }
    }

    if ($sessionVersion !== null) {
        $_SESSION['session_version'] = $sessionVersion;
    } else {
        unset($_SESSION['session_version']);
    }
}

/**
 * Czyści dane sesji i usuwa ciasteczko sesyjne.
 */
function logout_user(): void
{
    start_session();
    $_SESSION = [];

    if (ini_get('session.use_cookies')) {
        $params = session_get_cookie_params();
        setcookie(
            session_name(),
            '',
            [
                'expires' => time() - 42000,
                'path' => $params['path'] ?: '/',
                'domain' => $params['domain'] ?: '',
                'secure' => (bool) $params['secure'],
                'httponly' => (bool) $params['httponly'],
                'samesite' => $params['samesite'] ?: 'Lax',
            ]
        );
    }

    session_destroy();
}

/**
 * Generuje lub zwraca bieżący token CSRF dla formularzy i wywołań fetch().
 */
function csrf_token(): string
{
    start_session();

    if (empty($_SESSION['csrf_token']) || !is_string($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }

    return $_SESSION['csrf_token'];
}

function verify_csrf(?string $token): bool
{
    start_session();

    if (!is_string($token) || $token === '' || empty($_SESSION['csrf_token']) || !is_string($_SESSION['csrf_token'])) {
        return false;
    }

    return hash_equals($_SESSION['csrf_token'], $token);
}

function csrf_field(): string
{
    return '<input type="hidden" name="csrf_token" value="' . e(csrf_token()) . '">';
}

/**
 * Zapisuje jednorazowy komunikat flash w sesji.
 */
function set_flash(string $key, string $message): void
{
    start_session();
    if (!isset($_SESSION['_flash']) || !is_array($_SESSION['_flash'])) {
        $_SESSION['_flash'] = [];
    }
    $_SESSION['_flash'][$key] = $message;
}

/**
 * Pobiera i usuwa jednorazowy komunikat flash z sesji.
 */
function get_flash(string $key): ?string
{
    start_session();

    if (!isset($_SESSION['_flash'][$key]) || !is_string($_SESSION['_flash'][$key])) {
        return null;
    }

    $message = $_SESSION['_flash'][$key];
    unset($_SESSION['_flash'][$key]);
    return $message;
}

/**
 * Sprawdza, czy klient oczekuje odpowiedzi JSON (np. fetch z frontendu).
 */
function wants_json(): bool
{
    $accept = strtolower((string) ($_SERVER['HTTP_ACCEPT'] ?? ''));
    if (str_contains($accept, 'application/json')) {
        return true;
    }

    $requestedWith = strtolower((string) ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? ''));
    if ($requestedWith === 'xmlhttprequest') {
        return true;
    }

    $contentType = strtolower((string) ($_SERVER['CONTENT_TYPE'] ?? ''));
    return str_contains($contentType, 'application/json');
}

/**
 * Wysyła odpowiedź JSON z odpowiednim kodem HTTP i kończy skrypt.
 *
 * @param array<string, mixed> $payload
 */
function json_response(array $payload, int $status = 200): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=UTF-8');
    header('Cache-Control: no-store');
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

/**
 * Waliduje cel przekierowania, aby zapobiec atakom Open Redirect.
 * Zezwala wyłącznie na lokalne, względne ścieżki wewnątrz aplikacji.
 */
function safe_redirect_target(?string $target, string $default = 'movies.php'): string
{
    if (!is_string($target)) {
        return $default;
    }

    $target = trim($target);
    if ($target === '' || strlen($target) > 512) {
        return $default;
    }

    if (
        str_contains($target, "\r") ||
        str_contains($target, "\n") ||
        str_starts_with($target, '//') ||
        str_starts_with($target, 'http://') ||
        str_starts_with($target, 'https://') ||
        str_contains($target, '://') ||
        str_starts_with($target, '/')
    ) {
        return $default;
    }

    if (!preg_match('/^[a-zA-Z0-9._-]+\.php(?:\?[a-zA-Z0-9_=&%.\[\]-]*)?$/', $target)) {
        return $default;
    }

    return $target;
}

/**
 * Wymaga zalogowanego użytkownika. Gość otrzymuje HTTP 401 (JSON) lub przekierowanie do login.php.
 *
 * @return array{id: int, username: string}
 */
function require_login(?string $nextUrl = null, bool $forceJson = false, ?string $jsonError = null): array
{
    $user = current_user();
    if ($user !== null) {
        return $user;
    }

    $resolvedError = $jsonError ?? tr('Zaloguj się, aby kontynuować.', 'Please sign in to continue.');
    $safeNext = $nextUrl !== null ? safe_redirect_target($nextUrl, '') : '';
    $loginUrl = $safeNext !== '' ? 'login.php?next=' . rawurlencode($safeNext) : 'login.php';

    if ($forceJson || wants_json()) {
        json_response([
            'ok' => false,
            'error' => $resolvedError,
            'login_url' => $loginUrl,
        ], 401);
    }

    set_flash('login_notice', tr('Zaloguj się, aby kontynuować.', 'Please sign in to continue.'));
    header('Location: ' . $loginUrl);
    exit;
}

/**
 * Formatuje ocenę zgodnie z aktywnym językiem (PL: "7,4", EN: "7.4").
 */
function format_rating_pl(float $rating): string
{
    return number_format($rating, 1, is_english() ? '.' : ',', '');
}

/**
 * Zwraca fragment tekstu UTF-8 z bezpiecznym fallbackiem, gdy brak rozszerzenia mbstring.
 */
function utf8_substr(string $value, int $start, ?int $length = null): string
{
    if (function_exists('mb_substr')) {
        return mb_substr($value, $start, $length, 'UTF-8');
    }

    $chars = preg_split('//u', $value, -1, PREG_SPLIT_NO_EMPTY);
    if ($chars === false) {
        return $length === null ? substr($value, $start) : substr($value, $start, $length);
    }

    return implode('', array_slice($chars, $start, $length));
}

/**
 * Zwraca liczbę znaków UTF-8 z bezpiecznym fallbackiem, gdy brak rozszerzenia mbstring.
 */
function utf8_strlen(string $value): int
{
    if (function_exists('mb_strlen')) {
        return mb_strlen($value, 'UTF-8');
    }

    $count = preg_match_all('/./us', $value);
    return $count !== false ? $count : strlen($value);
}

/**
 * Zamienia znaki na małe litery (UTF-8) z fallbackiem, gdy brak rozszerzenia mbstring.
 */
function utf8_strtolower(string $value): string
{
    if (function_exists('mb_strtolower')) {
        return mb_strtolower($value, 'UTF-8');
    }

    return strtr(strtolower($value), [
        'Ą' => 'ą',
        'Ć' => 'ć',
        'Ę' => 'ę',
        'Ł' => 'ł',
        'Ń' => 'ń',
        'Ó' => 'ó',
        'Ś' => 'ś',
        'Ź' => 'ź',
        'Ż' => 'ż',
    ]);
}
