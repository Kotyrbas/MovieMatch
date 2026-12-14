<?php
declare(strict_types=1);

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/rate_limiter.php';

const CAPTCHA_TTL_SECONDS = 600; // 10 minut
const CAPTCHA_ALPHABET = '23456789ABCDEFGHJKLMNPQRSTUVWXYZ'; // bez mylących 0, O, 1, I
const CAPTCHA_ALLOWED_CONTEXTS = ['login', 'register', 'forgot'];

/**
 * Sprawdza, czy skonfigurowano Cloudflare Turnstile w pliku .env.
 */
function is_turnstile_enabled(): bool
{
    return trim(env_value('TURNSTILE_SITE_KEY', '')) !== ''
        && trim(env_value('TURNSTILE_SECRET_KEY', '')) !== '';
}

/**
 * Normalizuje nazwę kontekstu formularza CAPTCHA.
 */
function normalize_captcha_context(string $context): string
{
    $clean = strtolower(trim($context));
    return in_array($clean, CAPTCHA_ALLOWED_CONTEXTS, true) ? $clean : 'login';
}

/**
 * Zwraca klucz HMAC przypisany do bieżącej sesji (do podpisywania znaczników czasu i kodów).
 */
function bot_protection_session_secret(): string
{
    start_session();
    if (empty($_SESSION['_mm_bot_secret']) || !is_string($_SESSION['_mm_bot_secret'])) {
        $_SESSION['_mm_bot_secret'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['_mm_bot_secret'];
}

/**
 * Generuje nowy 5-znakowy kod CAPTCHA, zapisuje jego hash w sesji i zwraca jawny tekst do wyrenderowania jako SVG.
 */
function generate_local_captcha(string $context): string
{
    start_session();
    $ctx = normalize_captcha_context($context);
    $alphabet = CAPTCHA_ALPHABET;
    $maxIdx = strlen($alphabet) - 1;

    $code = '';
    for ($i = 0; $i < 5; $i++) {
        $code .= $alphabet[random_int(0, $maxIdx)];
    }

    $secret = bot_protection_session_secret();
    if (!isset($_SESSION['_mm_captcha']) || !is_array($_SESSION['_mm_captcha'])) {
        $_SESSION['_mm_captcha'] = [];
    }

    $_SESSION['_mm_captcha'][$ctx] = [
        'hash' => hash_hmac('sha256', $code, $secret),
        'expires_at' => time() + CAPTCHA_TTL_SECONDS,
    ];

    return $code;
}

/**
 * Renderuje ciemny obrazek SVG CAPTCHA w motywie MovieMatch (z krzywymi zakłócającymi i rotacją znaków).
 */
function render_svg_captcha_image(string $code): string
{
    $width = 216;
    $height = 64;

    $dots = '';
    for ($i = 0; $i < 42; $i++) {
        $cx = random_int(4, $width - 4);
        $cy = random_int(4, $height - 4);
        $r = random_int(1, 2);
        $opacity = number_format(random_int(15, 40) / 100, 2, '.', '');
        $dotColor = $i % 3 === 0 ? '#b8a5ff' : '#6d7389';
        $dots .= '<circle cx="' . $cx . '" cy="' . $cy . '" r="' . $r . '" fill="' . $dotColor . '" opacity="' . $opacity . '"/>';
    }

    $curves = '';
    for ($i = 0; $i < 4; $i++) {
        $x1 = random_int(0, 35);
        $y1 = random_int(8, $height - 8);
        $cx1 = random_int(55, 105);
        $cy1 = random_int(4, $height - 4);
        $cx2 = random_int(115, 165);
        $cy2 = random_int(4, $height - 4);
        $x2 = random_int($width - 35, $width);
        $y2 = random_int(8, $height - 8);
        $stroke = $i % 2 === 0 ? '#b8a5ff' : '#6d7389';
        $strokeWidth = number_format(random_int(12, 20) / 10, 1, '.', '');
        $curves .= sprintf(
            '<path d="M %d %d C %d %d, %d %d, %d %d" fill="none" stroke="%s" stroke-width="%s" opacity="0.45"/>',
            $x1,
            $y1,
            $cx1,
            $cy1,
            $cx2,
            $cy2,
            $x2,
            $y2,
            $stroke,
            $strokeWidth
        );
    }

    $palette = ['#f5f5fa', '#e5d9ff', '#b8a5ff', '#87e2b6', '#f5f5fa'];
    $charsSvg = '';
    $len = strlen($code);
    $startX = 24;
    $stepX = 37;

    for ($i = 0; $i < $len; $i++) {
        $ch = htmlspecialchars($code[$i], ENT_QUOTES, 'UTF-8');
        $x = $startX + ($i * $stepX) + random_int(-4, 4);
        $y = 42 + random_int(-6, 7);
        $angle = random_int(-18, 18);
        $fontSize = random_int(26, 32);
        $color = $palette[random_int(0, count($palette) - 1)];

        $charsSvg .= sprintf(
            '<text x="%d" y="%d" fill="%s" font-family="Consolas,Menlo,Monaco,monospace" font-size="%d" font-weight="700" transform="rotate(%d %d %d)">%s</text>',
            $x,
            $y,
            $color,
            $fontSize,
            $angle,
            $x + 8,
            $y - 8,
            $ch
        );
    }

    $svgAriaLabel = e(tr('Kod weryfikacyjny CAPTCHA', 'CAPTCHA verification code'));

    return '<?xml version="1.0" encoding="UTF-8"?>'
        . '<svg xmlns="http://www.w3.org/2000/svg" width="' . $width . '" height="' . $height . '" viewBox="0 0 ' . $width . ' ' . $height . '" role="img" aria-label="' . $svgAriaLabel . '">'
        . '<rect width="' . $width . '" height="' . $height . '" rx="10" fill="#101116"/>'
        . '<rect x="0.5" y="0.5" width="' . ($width - 1) . '" height="' . ($height - 1) . '" rx="10" fill="none" stroke="#35394a"/>'
        . $dots
        . $curves
        . $charsSvg
        . '</svg>';
}

/**
 * Weryfikuje jednorazowy kod lokalnej CAPTCHA z sesji i natychmiast go unieważnia.
 */
function verify_local_captcha_code(string $context, string $input): bool
{
    start_session();
    $ctx = normalize_captcha_context($context);
    $stored = $_SESSION['_mm_captcha'][$ctx] ?? null;
    unset($_SESSION['_mm_captcha'][$ctx]); // jednorazowy kod — natychmiastowe unieważnienie

    if (!is_array($stored) || empty($stored['hash']) || empty($stored['expires_at'])) {
        return false;
    }

    if (time() > (int) $stored['expires_at']) {
        return false;
    }

    $normalized = strtoupper(preg_replace('/\s+/', '', trim($input)) ?? '');
    if ($normalized === '' || strlen($normalized) !== 5) {
        return false;
    }

    $secret = bot_protection_session_secret();
    $expectedHash = hash_hmac('sha256', $normalized, $secret);

    return hash_equals((string) $stored['hash'], $expectedHash);
}

/**
 * Weryfikuje token Cloudflare Turnstile po stronie serwera.
 */
function verify_turnstile_token(string $token): bool
{
    $secret = trim(env_value('TURNSTILE_SECRET_KEY', ''));
    if ($secret === '' || trim($token) === '') {
        return false;
    }

    $postFields = http_build_query([
        'secret' => $secret,
        'response' => trim($token),
        'remoteip' => get_client_ip(),
    ]);

    $url = 'https://challenges.cloudflare.com/turnstile/v0/siteverify';
    $raw = false;

    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        if ($ch !== false) {
            curl_setopt_array($ch, [
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => $postFields,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT => 4,
                CURLOPT_CONNECTTIMEOUT => 3,
                CURLOPT_HTTPHEADER => ['Content-Type: application/x-www-form-urlencoded'],
            ]);
            $result = curl_exec($ch);
            curl_close($ch);
            if (is_string($result)) {
                $raw = $result;
            }
        }
    } else {
        $context = stream_context_create([
            'http' => [
                'method' => 'POST',
                'header' => "Content-Type: application/x-www-form-urlencoded\r\n",
                'content' => $postFields,
                'timeout' => 4,
            ],
        ]);
        $result = @file_get_contents($url, false, $context);
        if (is_string($result)) {
            $raw = $result;
        }
    }

    if (!is_string($raw) || $raw === '') {
        error_log('MovieMatch Turnstile verification request failed.');
        return false;
    }

    $decoded = json_decode($raw, true);
    return is_array($decoded) && !empty($decoded['success']);
}

/**
 * Tworzy ukryte pola honeypot + podpisany znacznik czasu otwarcia formularza.
 */
function render_bot_trap_fields(string $context): string
{
    $ctx = normalize_captcha_context($context);
    $ts = (string) time();
    $sig = hash_hmac('sha256', $ctx . '|' . $ts, bot_protection_session_secret());

    return '<div class="sr-only" aria-hidden="true">'
        . '<label for="hp-website-' . e($ctx) . '">' . e(tr('Zostaw to pole puste', 'Leave this field empty')) . '</label>'
        . '<input id="hp-website-' . e($ctx) . '" name="website_hp" type="text" value="" tabindex="-1" autocomplete="off">'
        . '</div>'
        . '<input type="hidden" name="form_ts" value="' . e($ts) . '">'
        . '<input type="hidden" name="form_ts_sig" value="' . e($sig) . '">';
}

/**
 * Renderuje kompletny widget ochrony przed botami (Turnstile albo wbudowana CAPTCHA SVG + honeypot).
 */
function render_bot_protection_widget(string $context, string $error = ''): string
{
    $ctx = normalize_captcha_context($context);
    $traps = render_bot_trap_fields($ctx);
    $errorId = 'captcha-error-' . $ctx;
    $errorHtml = '<p id="' . e($errorId) . '" class="mt-1.5 text-sm leading-5 text-error"' . ($error === '' ? ' hidden' : '') . '>' . e($error) . '</p>';

    if (is_turnstile_enabled()) {
        $siteKey = e(trim(env_value('TURNSTILE_SITE_KEY', '')));
        return $traps
            . '<div data-bot-widget="' . e($ctx) . '" data-captcha-mode="turnstile">'
            . '<p class="mb-2 block text-base leading-6 text-muted">' . e(tr('Weryfikacja antybotowa', 'Bot verification')) . '</p>'
            . '<div class="cf-turnstile" data-sitekey="' . $siteKey . '" data-theme="dark"></div>'
            . $errorHtml
            . '</div>';
    }

    $imgUrl = 'api/captcha.php?ctx=' . rawurlencode($ctx) . '&t=' . time();
    $inputId = 'captcha-code-' . $ctx;

    return $traps
        . '<div data-bot-widget="' . e($ctx) . '" data-captcha-mode="local">'
        . '<label for="' . e($inputId) . '" class="mb-2 block text-base leading-6 text-muted">' . e(tr('Przepisz kod z obrazka', 'Enter the code from the image')) . '</label>'
        . '<div class="flex flex-wrap items-center gap-2.5">'
        . '<img src="' . e($imgUrl) . '" width="216" height="64" alt="' . e(tr('Kod weryfikacyjny CAPTCHA', 'CAPTCHA verification code')) . '" data-captcha-img data-captcha-ctx="' . e($ctx) . '" class="h-16 w-[216px] rounded-xl border border-line bg-page object-contain select-none">'
        . '<button type="button" data-captcha-refresh class="action action-outline min-h-11 px-3.5 text-sm">' . e(tr('Odśwież kod', 'Refresh code')) . '</button>'
        . '</div>'
        . '<input id="' . e($inputId) . '" name="captcha_code" type="text" maxlength="5" autocomplete="off" autocapitalize="characters" spellcheck="false" placeholder="' . e(tr('5 znaków z obrazka', '5 characters from image')) . '" required aria-describedby="' . e($errorId) . '" ' . ($error !== '' ? 'aria-invalid="true" ' : '') . 'class="auth-input mt-2.5 font-mono uppercase tracking-[0.22em]">'
        . $errorHtml
        . '</div>';
}

/**
 * Weryfikuje komplet zabezpieczeń antybotowych: honeypot, minimalny czas wypełnienia oraz CAPTCHA.
 *
 * @param array<string, mixed> $post
 * @return array{ok: bool, error: string, field: string}
 */
function verify_bot_protection(string $context, array $post, int $minSubmitSeconds = 0): array
{
    $ctx = normalize_captcha_context($context);

    // 1. Honeypot — człowiek nigdy nie wypełnia ukrytego pola
    $honeypot = isset($post['website_hp']) && is_string($post['website_hp']) ? trim($post['website_hp']) : '';
    if ($honeypot !== '') {
        return [
            'ok' => false,
            'error' => tr(
                'Wykryto automatyczne wysłanie formularza. Odśwież stronę i spróbuj ponownie.',
                'Automated form submission detected. Refresh the page and try again.'
            ),
            'field' => 'form',
        ];
    }

    // 2. Minimalny czas wysłania formularza (opcjonalny — np. 2s dla rejestracji/resetu)
    if ($minSubmitSeconds > 0) {
        $rawTs = isset($post['form_ts']) && is_string($post['form_ts']) ? trim($post['form_ts']) : '';
        $rawSig = isset($post['form_ts_sig']) && is_string($post['form_ts_sig']) ? trim($post['form_ts_sig']) : '';
        $expectedSig = hash_hmac('sha256', $ctx . '|' . $rawTs, bot_protection_session_secret());

        if ($rawTs === '' || !ctype_digit($rawTs) || !hash_equals($expectedSig, $rawSig)) {
            return [
                'ok' => false,
                'error' => tr(
                    'Sesja formularza wygasła. Odśwież stronę i spróbuj ponownie.',
                    'Your form session has expired. Refresh the page and try again.'
                ),
                'field' => 'form',
            ];
        }

        $elapsed = time() - (int) $rawTs;
        if ($elapsed < $minSubmitSeconds) {
            return [
                'ok' => false,
                'error' => tr(
                    'Formularz został wysłany zbyt szybko. Odczekaj chwilę i spróbuj ponownie.',
                    'The form was submitted too quickly. Wait a moment and try again.'
                ),
                'field' => 'form',
            ];
        }
    }

    // 3. CAPTCHA (Cloudflare Turnstile lub lokalna CAPTCHA SVG)
    if (is_turnstile_enabled()) {
        $token = isset($post['cf-turnstile-response']) && is_string($post['cf-turnstile-response'])
            ? trim($post['cf-turnstile-response'])
            : '';
        if ($token === '' || !verify_turnstile_token($token)) {
            return [
                'ok' => false,
                'error' => tr(
                    'Potwierdź, że nie jesteś robotem (CAPTCHA).',
                    'Please confirm that you are not a robot (CAPTCHA).'
                ),
                'field' => 'captcha',
            ];
        }
        return ['ok' => true, 'error' => '', 'field' => ''];
    }

    $captchaInput = isset($post['captcha_code']) && is_string($post['captcha_code'])
        ? $post['captcha_code']
        : '';
    if (trim($captchaInput) === '') {
        return [
            'ok' => false,
            'error' => tr(
                'Przepisz 5-znakowy kod z obrazka.',
                'Enter the 5-character code from the image.'
            ),
            'field' => 'captcha',
        ];
    }

    if (!verify_local_captcha_code($ctx, $captchaInput)) {
        return [
            'ok' => false,
            'error' => tr(
                'Nieprawidłowy lub wygasły kod z obrazka. Wpisz nowy kod.',
                'Invalid or expired image code. Please enter the new code.'
            ),
            'field' => 'captcha',
        ];
    }

    return ['ok' => true, 'error' => '', 'field' => ''];
}
