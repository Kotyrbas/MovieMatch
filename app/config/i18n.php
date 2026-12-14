<?php
declare(strict_types=1);

/**
 * Warstwa wielojęzyczności (PL / EN) dla MovieMatch.
 *
 * Przechowywanie wyboru języka:
 *  - cookie `moviematch_lang` ('pl' | 'en', 1 rok, SameSite=Lax, Path=/)
 *  - sesja `$_SESSION['lang']`
 *  - opcjonalny parametr GET `?lang=pl|en` (zapisuje wybór i od razu go stosuje)
 */

const APP_LANG_COOKIE = 'moviematch_lang';
const APP_SUPPORTED_LANGS = ['pl', 'en'];
const APP_DEFAULT_LANG = 'pl';

/**
 * Normalizuje kod języka do 'pl' lub 'en' (albo null, jeśli niepoprawny).
 */
function normalize_lang(mixed $raw): ?string
{
    if (!is_string($raw)) {
        return null;
    }
    $clean = strtolower(trim($raw));
    if ($clean === 'pl' || str_starts_with($clean, 'pl-') || str_starts_with($clean, 'pl_')) {
        return 'pl';
    }
    if ($clean === 'en' || str_starts_with($clean, 'en-') || str_starts_with($clean, 'en_')) {
        return 'en';
    }
    return null;
}

/**
 * Zapisuje aktywny język interfejsu w ciasteczku oraz w sesji (jeśli aktywna).
 */
function set_current_lang(string $lang): string
{
    $normalized = normalize_lang($lang) ?? APP_DEFAULT_LANG;
    $GLOBALS['_mm_active_lang'] = $normalized;

    if (session_status() === PHP_SESSION_ACTIVE) {
        $_SESSION['lang'] = $normalized;
    }

    $_COOKIE[APP_LANG_COOKIE] = $normalized;

    if (PHP_SAPI !== 'cli' && !headers_sent()) {
        $isHttps = function_exists('is_https_request') ? is_https_request() : false;
        setcookie(APP_LANG_COOKIE, $normalized, [
            'expires' => time() + 31536000, // 1 rok
            'path' => '/',
            'domain' => '',
            'secure' => $isHttps,
            'httponly' => false,
            'samesite' => 'Lax',
        ]);
    }

    return $normalized;
}

/**
 * Zwraca bieżący język aplikacji ('pl' lub 'en').
 */
function current_lang(): string
{
    if (isset($GLOBALS['_mm_active_lang']) && in_array($GLOBALS['_mm_active_lang'], APP_SUPPORTED_LANGS, true)) {
        return (string) $GLOBALS['_mm_active_lang'];
    }

    // 1. Jawny parametr GET ?lang=pl|en
    if (isset($_GET['lang'])) {
        $fromGet = normalize_lang($_GET['lang']);
        if ($fromGet !== null) {
            return set_current_lang($fromGet);
        }
    }

    // 2. Ciasteczko przeglądarki
    if (isset($_COOKIE[APP_LANG_COOKIE])) {
        $fromCookie = normalize_lang($_COOKIE[APP_LANG_COOKIE]);
        if ($fromCookie !== null) {
            $GLOBALS['_mm_active_lang'] = $fromCookie;
            return $fromCookie;
        }
    }

    // 3. Sesja PHP
    if (session_status() === PHP_SESSION_ACTIVE && isset($_SESSION['lang'])) {
        $fromSession = normalize_lang($_SESSION['lang']);
        if ($fromSession !== null) {
            $GLOBALS['_mm_active_lang'] = $fromSession;
            return $fromSession;
        }
    }

    $GLOBALS['_mm_active_lang'] = APP_DEFAULT_LANG;
    return APP_DEFAULT_LANG;
}

/**
 * Zwraca true, jeśli bieżącym językiem jest angielski.
 */
function is_english(): bool
{
    return current_lang() === 'en';
}

/**
 * Zwraca tekst w aktualnym języku ('pl' lub 'en') z opcjonalną podmianą placeholderów (:key).
 *
 * @param array<string, string|int|float> $params
 */
function tr(string $pl, string $en, array $params = []): string
{
    $text = current_lang() === 'en' ? $en : $pl;
    if ($params === []) {
        return $text;
    }

    $replace = [];
    foreach ($params as $key => $value) {
        $replace[':' . $key] = (string) $value;
    }
    return strtr($text, $replace);
}

/**
 * Formatuje liczbę całkowitą zgodnie z bieżącym językiem (PL: "8 243", EN: "8,243").
 */
function format_int_localized(int $value): string
{
    return is_english()
        ? number_format($value, 0, '.', ',')
        : number_format($value, 0, ',', ' ');
}

/**
 * Zwraca bieżący względny adres URL (np. "movies.php?page=2") do bezpiecznego powrotu po zmianie języka.
 */
function current_relative_url(): string
{
    $script = basename((string) ($_SERVER['SCRIPT_NAME'] ?? 'index.php'));
    $queryParams = $_GET;
    unset($queryParams['lang']);
    $qs = http_build_query($queryParams);
    $candidate = $qs !== '' ? $script . '?' . $qs : $script;
    if (function_exists('safe_redirect_target')) {
        return safe_redirect_target($candidate, 'index.php');
    }
    return $candidate;
}

/**
 * Buduje adres URL przełącznika języka (działa zarówno z JS, jak i bez JS).
 */
function build_language_switch_url(string $targetLang): string
{
    $lang = normalize_lang($targetLang) ?? APP_DEFAULT_LANG;
    $returnUrl = current_relative_url();
    return 'api/set_language.php?lang=' . rawurlencode($lang) . '&return_url=' . rawurlencode($returnUrl);
}

// =============================================================================
// POMOCNIKI SQL DLA DWUJĘZYCZNYCH KOLUMN W BAZIE (migracja 013_bilingual_pl_en.sql)
// =============================================================================

/**
 * Sprawdza raz na żądanie, czy tabela `movies` posiada kolumny i18n (title_pl, title_en, overview_pl, overview_en).
 */
function movies_has_i18n_columns(PDO $pdo): bool
{
    static $hasI18n = null;
    if ($hasI18n !== null) {
        return $hasI18n;
    }

    $hasI18n = false;
    try {
        $stmt = $pdo->query("SHOW COLUMNS FROM movies LIKE 'title_pl'");
        $hasI18n = $stmt !== false && $stmt->fetch() !== false;
    } catch (PDOException $exception) {
        error_log('MovieMatch movies_has_i18n_columns error: ' . $exception->getMessage());
    }

    return $hasI18n;
}

/**
 * Sprawdza raz na żądanie, czy tabela `genres` posiada kolumny i18n (name_pl, name_en).
 */
function genres_has_i18n_columns(PDO $pdo): bool
{
    static $hasI18n = null;
    if ($hasI18n !== null) {
        return $hasI18n;
    }

    $hasI18n = false;
    try {
        $stmt = $pdo->query("SHOW COLUMNS FROM genres LIKE 'name_pl'");
        $hasI18n = $stmt !== false && $stmt->fetch() !== false;
    } catch (PDOException $exception) {
        error_log('MovieMatch genres_has_i18n_columns error: ' . $exception->getMessage());
    }

    return $hasI18n;
}

/**
 * Wyrażenie SQL zwracające tytuł filmu w wybranym języku (z bezpiecznym fallbackiem).
 */
function sql_movie_title_expr(PDO $pdo, string $alias = 'm', ?string $lang = null): string
{
    $prefix = $alias !== '' ? $alias . '.' : '';
    if (!movies_has_i18n_columns($pdo)) {
        return "{$prefix}title";
    }

    $active = normalize_lang($lang) ?? current_lang();
    if ($active === 'pl') {
        return "COALESCE(NULLIF({$prefix}title_pl, ''), NULLIF({$prefix}title_en, ''), {$prefix}title)";
    }
    return "COALESCE(NULLIF({$prefix}title_en, ''), {$prefix}title)";
}

/**
 * Wyrażenie SQL zwracające alternatywny tytuł (w drugim języku) — np. angielski pod polskim tytułem.
 */
function sql_movie_alt_title_expr(PDO $pdo, string $alias = 'm', ?string $lang = null): string
{
    $prefix = $alias !== '' ? $alias . '.' : '';
    if (!movies_has_i18n_columns($pdo)) {
        return 'NULL';
    }

    $active = normalize_lang($lang) ?? current_lang();
    if ($active === 'pl') {
        return "COALESCE(NULLIF({$prefix}title_en, ''), {$prefix}title)";
    }
    return "NULLIF({$prefix}title_pl, '')";
}

/**
 * Wyrażenie SQL zwracające opis filmu w wybranym języku (z bezpiecznym fallbackiem do EN).
 */
function sql_movie_overview_expr(PDO $pdo, string $alias = 'm', ?string $lang = null): string
{
    $prefix = $alias !== '' ? $alias . '.' : '';
    if (!movies_has_i18n_columns($pdo)) {
        return "{$prefix}overview";
    }

    $active = normalize_lang($lang) ?? current_lang();
    if ($active === 'pl') {
        return "COALESCE(NULLIF({$prefix}overview_pl, ''), NULLIF({$prefix}overview_en, ''), {$prefix}overview)";
    }
    return "COALESCE(NULLIF({$prefix}overview_en, ''), {$prefix}overview)";
}

/**
 * Wyrażenie SQL zwracające nazwę gatunku w wybranym języku.
 */
function sql_genre_name_expr(PDO $pdo, string $alias = 'g', ?string $lang = null): string
{
    $prefix = $alias !== '' ? $alias . '.' : '';
    if (!genres_has_i18n_columns($pdo)) {
        return "{$prefix}name";
    }

    $active = normalize_lang($lang) ?? current_lang();
    if ($active === 'pl') {
        return "COALESCE(NULLIF({$prefix}name_pl, ''), {$prefix}name)";
    }
    return "COALESCE(NULLIF({$prefix}name_en, ''), {$prefix}name)";
}

/**
 * Zwraca listę kolumn tytułu do wyszukiwania (w obu językach PL i EN jednocześnie).
 *
 * @return list<string>
 */
function sql_movie_title_search_columns(PDO $pdo, string $alias = 'm'): array
{
    $prefix = $alias !== '' ? $alias . '.' : '';
    if (!movies_has_i18n_columns($pdo)) {
        return ["{$prefix}title"];
    }
    return ["{$prefix}title_pl", "{$prefix}title_en", "{$prefix}title"];
}
