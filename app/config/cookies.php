<?php
declare(strict_types=1);

require_once __DIR__ . '/auth.php';

const COOKIE_CONSENT_NAME = 'mm_consent';
const COOKIE_PREFS_NAME = 'mm_prefs';
const COOKIE_ANALYTICS_NAME = 'mm_analytics';
const COOKIE_TRACKING_TTL_SECONDS = 15552000; // 180 dni

/**
 * Zapisuje lub usuwa ciasteczko MovieMatch z bezpiecznymi flagami (SameSite=Lax, Secure na HTTPS).
 */
function mm_set_cookie(string $name, string $value, int $ttlSeconds, bool $httpOnly = false): void
{
    $expires = $ttlSeconds > 0 ? time() + $ttlSeconds : time() - 42000;

    if (PHP_SAPI !== 'cli' && !headers_sent()) {
        setcookie($name, $value, [
            'expires' => $expires,
            'path' => '/',
            'domain' => '',
            'secure' => is_https_request(),
            'httponly' => $httpOnly,
            'samesite' => 'Lax',
        ]);
    }

    if ($ttlSeconds > 0) {
        $_COOKIE[$name] = $value;
    } else {
        unset($_COOKIE[$name]);
    }
}

/**
 * Odczytuje i bezpiecznie dekoduje tablicę JSON z ciasteczka.
 *
 * @return array<string, mixed>|null
 */
function mm_read_json_cookie(string $name): ?array
{
    if (!isset($_COOKIE[$name]) || !is_string($_COOKIE[$name])) {
        return null;
    }

    $raw = $_COOKIE[$name];
    if ($raw === '' || strlen($raw) > 3500) {
        return null;
    }

    $decoded = json_decode($raw, true);
    return is_array($decoded) ? $decoded : null;
}

/**
 * Zwraca bieżącą zgodę użytkownika na pliki cookies lub null, jeśli użytkownik jeszcze nie dokonał wyboru.
 *
 * @return array{v: int, necessary: bool, preferences: bool, analytics: bool, updated_at: int}|null
 */
function get_cookie_consent(): ?array
{
    $data = mm_read_json_cookie(COOKIE_CONSENT_NAME);
    if ($data === null) {
        return null;
    }

    return [
        'v' => (int) ($data['v'] ?? 1),
        'necessary' => true,
        'preferences' => !empty($data['preferences']),
        'analytics' => !empty($data['analytics']),
        'updated_at' => (int) ($data['updated_at'] ?? 0),
    ];
}

/**
 * Sprawdza, czy użytkownik wyraził zgodę na daną kategorię cookies: necessary | preferences | analytics.
 */
function has_cookie_consent(string $category): bool
{
    if ($category === 'necessary') {
        return true;
    }

    $consent = get_cookie_consent();
    if ($consent === null) {
        return false;
    }

    return match ($category) {
        'preferences' => $consent['preferences'],
        'analytics' => $consent['analytics'],
        default => false,
    };
}

/**
 * Zapisuje wybór zgody na cookies; jeśli użytkownik wyłączył kategorię, natychmiast usuwa powiązane ciasteczko.
 *
 * @return array{v: int, necessary: bool, preferences: bool, analytics: bool, updated_at: int}
 */
function save_cookie_consent(bool $preferences, bool $analytics): array
{
    $payload = [
        'v' => 1,
        'necessary' => true,
        'preferences' => $preferences,
        'analytics' => $analytics,
        'updated_at' => time(),
    ];

    $encoded = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if (is_string($encoded)) {
        mm_set_cookie(COOKIE_CONSENT_NAME, $encoded, COOKIE_TRACKING_TTL_SECONDS, false);
    }

    if (!$preferences) {
        mm_set_cookie(COOKIE_PREFS_NAME, '', -1, false);
    } elseif (mm_read_json_cookie(COOKIE_PREFS_NAME) === null) {
        update_user_pref_cookie([]);
    }

    if (!$analytics) {
        mm_set_cookie(COOKIE_ANALYTICS_NAME, '', -1, false);
    } elseif (mm_read_json_cookie(COOKIE_ANALYTICS_NAME) === null) {
        track_user_activity_cookie('consent');
    }

    return $payload;
}

/**
 * Usuwa ciasteczka śledzące preferencje i analitykę (bez usuwania samej decyzji w banerze).
 */
function clear_tracking_cookies(): void
{
    mm_set_cookie(COOKIE_PREFS_NAME, '', -1, false);
    mm_set_cookie(COOKIE_ANALYTICS_NAME, '', -1, false);
}

/**
 * Odczytuje ciasteczko preferencji użytkownika (filtry katalogu, ostatnio przeglądane filmy).
 *
 * @return array{genres: list<int>, unrated: bool, recent_movies: list<int>, updated_at: int}
 */
function get_user_pref_cookie(): array
{
    $default = [
        'genres' => [],
        'unrated' => false,
        'recent_movies' => [],
        'updated_at' => 0,
    ];

    if (!has_cookie_consent('preferences')) {
        return $default;
    }

    $data = mm_read_json_cookie(COOKIE_PREFS_NAME);
    if ($data === null) {
        return $default;
    }

    $genres = [];
    if (isset($data['genres']) && is_array($data['genres'])) {
        foreach ($data['genres'] as $gid) {
            if (is_numeric($gid) && (int) $gid > 0) {
                $genres[] = (int) $gid;
            }
        }
        $genres = array_values(array_slice(array_unique($genres), 0, 12));
    }

    $recentMovies = [];
    if (isset($data['recent_movies']) && is_array($data['recent_movies'])) {
        foreach ($data['recent_movies'] as $mid) {
            if (is_numeric($mid) && (int) $mid > 0) {
                $recentMovies[] = (int) $mid;
            }
        }
        $recentMovies = array_values(array_slice(array_unique($recentMovies), 0, 10));
    }

    return [
        'genres' => $genres,
        'unrated' => !empty($data['unrated']),
        'recent_movies' => $recentMovies,
        'updated_at' => (int) ($data['updated_at'] ?? 0),
    ];
}

/**
 * Aktualizuje ciasteczko preferencji użytkownika (wyłącznie po wyrażeniu zgody na kategorię "preferences").
 *
 * @param array{genres?: list<int>, unrated?: bool, recent_movie_id?: int} $patch
 */
function update_user_pref_cookie(array $patch): void
{
    if (!has_cookie_consent('preferences')) {
        return;
    }

    $current = get_user_pref_cookie();

    if (array_key_exists('genres', $patch) && is_array($patch['genres'])) {
        $cleanGenres = [];
        foreach ($patch['genres'] as $gid) {
            if (is_numeric($gid) && (int) $gid > 0) {
                $cleanGenres[] = (int) $gid;
            }
        }
        $current['genres'] = array_values(array_slice(array_unique($cleanGenres), 0, 12));
    }

    if (array_key_exists('unrated', $patch)) {
        $current['unrated'] = (bool) $patch['unrated'];
    }

    if (isset($patch['recent_movie_id']) && is_int($patch['recent_movie_id']) && $patch['recent_movie_id'] > 0) {
        $movieId = $patch['recent_movie_id'];
        $filtered = array_values(array_filter(
            $current['recent_movies'],
            static fn(int $id): bool => $id !== $movieId
        ));
        array_unshift($filtered, $movieId);
        $current['recent_movies'] = array_slice($filtered, 0, 10);
    }

    $current['updated_at'] = time();

    $encoded = json_encode($current, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if (is_string($encoded) && strlen($encoded) <= 2048) {
        mm_set_cookie(COOKIE_PREFS_NAME, $encoded, COOKIE_TRACKING_TTL_SECONDS, false);
    }
}

/**
 * Odczytuje ciasteczko analityczne / śledzące aktywność użytkownika.
 *
 * @return array{
 *     visitor_id: string,
 *     visits: int,
 *     last_page: string,
 *     pages: array<string, int>,
 *     searches: list<string>,
 *     first_seen: int,
 *     last_seen: int
 * }
 */
function get_user_analytics_cookie(): array
{
    $default = [
        'visitor_id' => '',
        'visits' => 0,
        'last_page' => '',
        'pages' => [],
        'searches' => [],
        'first_seen' => 0,
        'last_seen' => 0,
    ];

    if (!has_cookie_consent('analytics')) {
        return $default;
    }

    $data = mm_read_json_cookie(COOKIE_ANALYTICS_NAME);
    if ($data === null) {
        return $default;
    }

    $pages = [];
    if (isset($data['pages']) && is_array($data['pages'])) {
        foreach ($data['pages'] as $key => $val) {
            if (is_string($key) && is_numeric($val)) {
                $cleanKey = preg_replace('/[^a-z0-9_-]/i', '', $key) ?: '';
                if ($cleanKey !== '') {
                    $pages[$cleanKey] = max(0, (int) $val);
                }
            }
        }
        $pages = array_slice($pages, 0, 15, true);
    }

    $searches = [];
    if (isset($data['searches']) && is_array($data['searches'])) {
        foreach ($data['searches'] as $query) {
            if (is_string($query)) {
                $trimmed = trim($query);
                if ($trimmed !== '') {
                    $searches[] = utf8_substr($trimmed, 0, 60);
                }
            }
        }
        $searches = array_values(array_slice(array_unique($searches), 0, 8));
    }

    $visitorId = isset($data['visitor_id']) && is_string($data['visitor_id'])
        ? preg_replace('/[^a-f0-9]/', '', strtolower($data['visitor_id']))
        : '';

    return [
        'visitor_id' => is_string($visitorId) ? substr($visitorId, 0, 24) : '',
        'visits' => max(0, (int) ($data['visits'] ?? 0)),
        'last_page' => is_string($data['last_page'] ?? null) ? substr((string) $data['last_page'], 0, 32) : '',
        'pages' => $pages,
        'searches' => $searches,
        'first_seen' => (int) ($data['first_seen'] ?? 0),
        'last_seen' => (int) ($data['last_seen'] ?? 0),
    ];
}

/**
 * Rejestruje aktywność użytkownika w ciasteczkach (wyłącznie gdy użytkownik wyraził odpowiednie zgody).
 *
 * @param list<int>|null $genreIds
 */
function track_user_activity_cookie(
    string $pageKey,
    ?string $searchQuery = null,
    ?int $movieId = null,
    ?array $genreIds = null,
    ?bool $onlyUnrated = null
): void {
    // 1. Preferencje (filtry katalogu, ostatnio przeglądane filmy)
    if (has_cookie_consent('preferences')) {
        $prefPatch = [];
        if ($movieId !== null && $movieId > 0) {
            $prefPatch['recent_movie_id'] = $movieId;
        }
        if ($genreIds !== null) {
            $prefPatch['genres'] = $genreIds;
        }
        if ($onlyUnrated !== null) {
            $prefPatch['unrated'] = $onlyUnrated;
        }
        if ($prefPatch !== []) {
            update_user_pref_cookie($prefPatch);
        }
    }

    // 2. Analityka i śledzenie aktywności (wizyty, podstrony, wyszukiwania)
    if (!has_cookie_consent('analytics')) {
        return;
    }

    $now = time();
    $cleanPage = preg_replace('/[^a-z0-9_-]/i', '', strtolower($pageKey)) ?: 'page';
    $analytics = get_user_analytics_cookie();

    if ($analytics['visitor_id'] === '') {
        $analytics['visitor_id'] = bin2hex(random_bytes(8));
    }
    if ($analytics['first_seen'] <= 0) {
        $analytics['first_seen'] = $now;
    }

    $analytics['visits']++;
    $analytics['last_page'] = $cleanPage;
    $analytics['last_seen'] = $now;
    $analytics['pages'][$cleanPage] = ($analytics['pages'][$cleanPage] ?? 0) + 1;

    if ($searchQuery !== null) {
        $cleanSearch = trim(preg_replace('/\s+/', ' ', $searchQuery) ?? '');
        if ($cleanSearch !== '') {
            $cleanSearch = utf8_substr($cleanSearch, 0, 60);
            $filtered = array_values(array_filter(
                $analytics['searches'],
                static fn(string $item): bool => utf8_strtolower($item) !== utf8_strtolower($cleanSearch)
            ));
            array_unshift($filtered, $cleanSearch);
            $analytics['searches'] = array_slice($filtered, 0, 8);
        }
    }

    $encoded = json_encode($analytics, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if (is_string($encoded) && strlen($encoded) <= 2500) {
        mm_set_cookie(COOKIE_ANALYTICS_NAME, $encoded, COOKIE_TRACKING_TTL_SECONDS, false);
    }
}

/**
 * Renderuje baner zgody na pliki cookies oraz modal ustawień i podglądu zapisanych danych.
 */
function render_cookie_consent_ui(): string
{
    $consent = get_cookie_consent();
    $needsConsent = $consent === null;
    $prefChecked = $consent !== null ? $consent['preferences'] : true;
    $analyticsChecked = $consent !== null ? $consent['analytics'] : true;
    $csrf = e(csrf_token());

    $bannerHiddenAttr = $needsConsent ? '' : ' hidden';
    $prefCheckedAttr = $prefChecked ? ' checked' : '';
    $analyticsCheckedAttr = $analyticsChecked ? ' checked' : '';

    $bannerAria = e(tr('Zgoda na pliki cookies', 'Cookie consent'));
    $bannerTitle = e(tr('Pliki cookies i personalizacja w MovieMatch', 'Cookies and personalization in MovieMatch'));
    $bannerDesc = e(tr(
        'Używamy niezbędnych ciasteczek do logowania i bezpieczeństwa oraz — za Twoją zgodą — ciasteczek śledzących preferencje (filtry, oglądane filmy) i aktywność w serwisie.',
        'We use essential cookies for sign-in and security, plus — with your consent — preference cookies (filters, viewed movies) and activity analytics.'
    ));
    $acceptAll = e(tr('Akceptuj wszystkie', 'Accept all'));
    $essentialOnly = e(tr('Tylko niezbędne', 'Essential only'));
    $settingsBtn = e(tr('Ustawienia', 'Settings'));
    $dialogTitle = e(tr('Ustawienia plików cookies', 'Cookie settings'));
    $dialogDesc = e(tr(
        'Zarządzaj zgodą na ciasteczka preferencji i śledzenia aktywności w MovieMatch.',
        'Manage your consent for preference and activity tracking cookies in MovieMatch.'
    ));
    $closeLabel = e(tr('Zamknij ustawienia cookies', 'Close cookie settings'));
    $essTitle = e(tr('Niezbędne (zawsze aktywne)', 'Essential (always active)'));
    $essDesc = e(tr('Sesja logowania, język, ochrona CSRF i weryfikacja CAPTCHA.', 'Login session, language, CSRF protection, and CAPTCHA verification.'));
    $prefTitle = e(tr('Preferencje użytkownika', 'User preferences'));
    $prefDesc = e(tr('Zapamiętuje wybrane filtry katalogu (gatunki, nieocenione) i ostatnio oglądane filmy.', 'Remembers catalog filters (genres, unrated) and recently viewed movies.'));
    $anaTitle = e(tr('Analityczne i śledzące', 'Analytics & tracking'));
    $anaDesc = e(tr('Śledzi statystyki wizyt, odwiedzane sekcje oraz ostatnie wyszukiwania filmów.', 'Tracks visit counts, visited sections, and recent movie searches.'));
    $savedHeading = e(tr('Zapisane dane w Twoich ciasteczkach:', 'Data stored in your cookies:'));
    $loadingSummary = e(tr('Ładowanie podsumowania…', 'Loading summary…'));
    $clearBtn = e(tr('Wyczyść dane śledzące', 'Clear tracking data'));
    $saveBtn = e(tr('Zapisz ustawienia', 'Save settings'));

    return <<<HTML
  <aside
    id="cookie-consent-banner"
    role="region"
    aria-label="{$bannerAria}"
    data-cookie-banner
    data-csrf="{$csrf}"
    class="cookie-consent-banner"{$bannerHiddenAttr}
  >
    <div class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
      <div class="min-w-0">
        <p class="text-sm font-semibold text-ink">{$bannerTitle}</p>
        <p class="mt-1 text-xs leading-5 text-muted">
          {$bannerDesc}
        </p>
      </div>
      <div class="flex shrink-0 flex-wrap gap-2">
        <button type="button" data-cookie-accept-all class="action action-primary min-h-10 px-4 text-xs font-semibold">
          {$acceptAll}
        </button>
        <button type="button" data-cookie-essential-only class="action action-outline min-h-10 px-3.5 text-xs">
          {$essentialOnly}
        </button>
        <button type="button" data-open-cookie-settings class="action action-outline min-h-10 px-3.5 text-xs">
          {$settingsBtn}
        </button>
      </div>
    </div>
  </aside>

  <dialog
    id="cookie-settings-dialog"
    aria-labelledby="cookie-settings-title"
    data-cookie-dialog
    data-csrf="{$csrf}"
    class="rating-dialog card-surface"
  >
    <header class="flex items-start justify-between gap-3">
      <div>
        <h2 id="cookie-settings-title" class="text-xl font-bold tracking-tight text-ink">{$dialogTitle}</h2>
        <p class="mt-1 text-xs leading-5 text-muted">{$dialogDesc}</p>
      </div>
      <button
        type="button"
        data-close-cookie-dialog
        aria-label="{$closeLabel}"
        class="grid size-10 shrink-0 place-items-center rounded-xl border border-control/60 bg-raised text-ink hover:bg-ink/8"
      >
        <span aria-hidden="true">✕</span>
      </button>
    </header>

    <div class="mt-4 grid gap-3">
      <label class="flex items-start justify-between gap-3 rounded-xl border border-line/70 bg-page/60 p-3">
        <div>
          <span class="block text-sm font-semibold text-ink">{$essTitle}</span>
          <span class="mt-0.5 block text-xs leading-5 text-muted">{$essDesc}</span>
        </div>
        <input type="checkbox" checked disabled class="mt-1 size-4 accent-accent">
      </label>

      <label class="flex cursor-pointer items-start justify-between gap-3 rounded-xl border border-line/70 bg-page/60 p-3">
        <div>
          <span class="block text-sm font-semibold text-ink">{$prefTitle} (<code class="font-mono text-[11px] text-accent">mm_prefs</code>)</span>
          <span class="mt-0.5 block text-xs leading-5 text-muted">{$prefDesc}</span>
        </div>
        <input type="checkbox" data-cookie-toggle="preferences"{$prefCheckedAttr} class="mt-1 size-4 accent-accent">
      </label>

      <label class="flex cursor-pointer items-start justify-between gap-3 rounded-xl border border-line/70 bg-page/60 p-3">
        <div>
          <span class="block text-sm font-semibold text-ink">{$anaTitle} (<code class="font-mono text-[11px] text-accent">mm_analytics</code>)</span>
          <span class="mt-0.5 block text-xs leading-5 text-muted">{$anaDesc}</span>
        </div>
        <input type="checkbox" data-cookie-toggle="analytics"{$analyticsCheckedAttr} class="mt-1 size-4 accent-accent">
      </label>

      <div class="rounded-xl border border-line/70 bg-page/40 p-3 text-xs leading-5 text-muted">
        <p class="font-semibold text-ink">{$savedHeading}</p>
        <p data-cookie-summary class="mt-1">{$loadingSummary}</p>
      </div>
    </div>

    <p data-cookie-status role="status" class="mt-3 text-xs leading-5 text-match empty:sr-only"></p>

    <div class="mt-4 flex flex-wrap items-center justify-between gap-2">
      <button type="button" data-cookie-clear class="action action-outline min-h-10 px-3.5 text-xs">
        {$clearBtn}
      </button>
      <div class="flex flex-wrap gap-2">
        <button type="button" data-cookie-save class="action action-primary min-h-10 px-4 text-xs font-semibold">
          {$saveBtn}
        </button>
      </div>
    </div>
  </dialog>
HTML;
}
