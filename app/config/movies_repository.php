<?php
declare(strict_types=1);

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/ml_client.php';

const TMDB_POSTER_BASE_URL = 'https://image.tmdb.org/t/p/w500';
const CATALOG_PAGE_SIZE = 20;

/**
 * Mapa tłumaczeń angielskich nazw gatunków TMDB na polskie etykiety UI (docs/SPRINT_2_SPEC.md).
 */
const GENRE_TRANSLATIONS_PL = [
    'Action' => 'Akcja',
    'Adventure' => 'Przygodowy',
    'Animation' => 'Animacja',
    'Comedy' => 'Komedia',
    'Crime' => 'Kryminał',
    'Documentary' => 'Dokumentalny',
    'Drama' => 'Dramat',
    'Family' => 'Familijny',
    'Fantasy' => 'Fantasy',
    'History' => 'Historyczny',
    'Horror' => 'Horror',
    'Music' => 'Muzyczny',
    'Mystery' => 'Tajemnica',
    'Romance' => 'Romans',
    'Science Fiction' => 'Sci-Fi',
    'TV Movie' => 'Film TV',
    'Thriller' => 'Thriller',
    'War' => 'Wojenny',
    'Western' => 'Western',
];

/**
 * Popularne gatunki wyświetlane jako szybkie pigułki w katalogu (kolejność ze specyfikacji Sprintu 2).
 */
const QUICK_FILTER_GENRE_NAMES = [
    'Thriller',
    'Drama',
    'Comedy',
    'Science Fiction',
    'Action',
    'Horror',
    'Animation',
];

/**
 * Tłumaczy angielską nazwę gatunku TMDB na etykietę polską (fallback gdy brak kolumn i18n w bazie).
 */
function translate_genre_pl(string $tmdbName): string
{
    $trimmed = trim($tmdbName);
    return GENRE_TRANSLATIONS_PL[$trimmed] ?? $trimmed;
}

/**
 * Zwraca nazwę gatunku w bieżącym języku (z kolumny DB name_pl/name_en lub fallbacku).
 */
function resolve_genre_name(string $rawName, ?string $localizedDbName = null): string
{
    $dbClean = $localizedDbName !== null ? trim($localizedDbName) : '';
    if (is_english()) {
        return $dbClean !== '' ? $dbClean : trim($rawName);
    }
    if ($dbClean !== '' && $dbClean !== trim($rawName)) {
        return $dbClean;
    }
    return translate_genre_pl($rawName);
}

/**
 * Porównuje dwa łańcuchy alfabetycznie z uwzględnieniem aktywnego języka (PL/EN).
 */
function compare_polish_strings(string $first, string $second): int
{
    if (is_english()) {
        return strcasecmp($first, $second);
    }

    if (class_exists('Collator')) {
        static $collator = null;
        if ($collator === null) {
            $collator = new Collator('pl_PL');
        }
        $result = $collator->compare($first, $second);
        if ($result !== false) {
            return (int) $result;
        }
    }

    $map = [
        'ą' => 'a~', 'ć' => 'c~', 'ę' => 'e~', 'ł' => 'l~',
        'ń' => 'n~', 'ó' => 'o~', 'ś' => 's~', 'ź' => 'z~', 'ż' => 'z~~',
    ];
    $a = strtr(utf8_strtolower($first), $map);
    $b = strtr(utf8_strtolower($second), $map);
    return strcmp($a, $b);
}

/**
 * Pobiera wszystkie gatunki z tabeli genres, posortowane alfabetycznie po nazwie w aktywnym języku.
 *
 * @return list<array{id: int, tmdb_genre_id: int, raw_name: string, name: string}>
 */
function fetch_all_genres(PDO $pdo): array
{
    $nameExpr = sql_genre_name_expr($pdo, '');
    $stmt = $pdo->query("SELECT id, tmdb_genre_id, name, {$nameExpr} AS localized_name FROM genres ORDER BY id ASC");
    $genres = [];
    foreach ($stmt->fetchAll() as $row) {
        $rawName = (string) $row['name'];
        $localized = isset($row['localized_name']) && is_string($row['localized_name']) ? $row['localized_name'] : null;
        $genres[] = [
            'id' => (int) $row['id'],
            'tmdb_genre_id' => (int) $row['tmdb_genre_id'],
            'raw_name' => $rawName,
            'name' => resolve_genre_name($rawName, $localized),
        ];
    }

    usort($genres, static fn(array $a, array $b): int => compare_polish_strings($a['name'], $b['name']));
    return $genres;
}

/**
 * Zwraca listę identyfikatorów popularnych gatunków do szybkich filtrów (w ustalonej kolejności).
 *
 * @param list<array{id: int, tmdb_genre_id: int, raw_name: string, name: string}> $allGenres
 * @return list<int>
 */
function get_quick_genre_ids(array $allGenres): array
{
    $byRawName = [];
    foreach ($allGenres as $genre) {
        $byRawName[$genre['raw_name']] = $genre['id'];
    }

    $quickIds = [];
    foreach (QUICK_FILTER_GENRE_NAMES as $rawName) {
        if (isset($byRawName[$rawName])) {
            $quickIds[] = $byRawName[$rawName];
        }
    }
    return $quickIds;
}

/**
 * Waliduje i normalizuje przekazane identyfikatory gatunków względem dostępnych gatunków w bazie.
 *
 * @param list<int> $validGenreIds
 * @return list<int>
 */
function normalize_genre_ids(mixed $rawGenreIds, array $validGenreIds): array
{
    if ($rawGenreIds === null || $rawGenreIds === '') {
        return [];
    }

    $items = is_array($rawGenreIds) ? $rawGenreIds : [$rawGenreIds];
    $validSet = array_flip($validGenreIds);
    $normalized = [];

    foreach ($items as $item) {
        if (is_int($item)) {
            $id = $item;
        } elseif (is_string($item) && ctype_digit(trim($item))) {
            $id = (int) trim($item);
        } else {
            continue;
        }

        if ($id > 0 && isset($validSet[$id])) {
            $normalized[$id] = $id;
        }
    }

    return array_values($normalized);
}

/**
 * Buduje pełny adres plakatu TMDB lub zwraca null, gdy brak ścieżki.
 */
function build_poster_url(?string $posterPath): ?string
{
    if ($posterPath === null) {
        return null;
    }

    $trimmed = trim($posterPath);
    if ($trimmed === '') {
        return null;
    }

    if (str_starts_with($trimmed, 'http://') || str_starts_with($trimmed, 'https://')) {
        return $trimmed;
    }

    return TMDB_POSTER_BASE_URL . (str_starts_with($trimmed, '/') ? $trimmed : '/' . $trimmed);
}

/**
 * Składa linię metadanych filmu (rok · czas trwania · gatunki).
 *
 * @param list<string> $genres
 */
function format_movie_meta(?int $releaseYear, array $genres, ?int $runtime): string
{
    $parts = [];

    if ($releaseYear !== null && $releaseYear > 0) {
        $parts[] = (string) $releaseYear;
    }

    if ($runtime !== null && $runtime > 0) {
        $parts[] = $runtime . ' min';
    }

    if ($genres !== []) {
        $parts[] = implode(', ', array_slice($genres, 0, 2));
    }

    return implode(' · ', $parts);
}

/**
 * Sprawdza raz na żądanie, czy tabela movies posiada kolumnę runtime (migracja 003),
 * aby aplikacja działała poprawnie zarówno przed, jak i po migracji.
 */
function movies_has_runtime_column(PDO $pdo): bool
{
    static $hasRuntime = null;
    if ($hasRuntime !== null) {
        return $hasRuntime;
    }

    $hasRuntime = false;
    try {
        $stmt = $pdo->query("SHOW COLUMNS FROM movies LIKE 'runtime'");
        $hasRuntime = $stmt->fetch() !== false;
    } catch (PDOException $exception) {
        error_log('MovieMatch movies_has_runtime_column error: ' . $exception->getMessage());
    }

    return $hasRuntime;
}

/**
 * Sprawdza raz na żądanie, czy tabela ratings posiada kolumnę review_text (migracja 006).
 */
function ratings_has_review_text_column(PDO $pdo): bool
{
    static $hasReviewText = null;
    if ($hasReviewText !== null) {
        return $hasReviewText;
    }

    $hasReviewText = false;
    try {
        $stmt = $pdo->query("SHOW COLUMNS FROM ratings LIKE 'review_text'");
        $hasReviewText = $stmt->fetch() !== false;
    } catch (PDOException $exception) {
        error_log('MovieMatch ratings_has_review_text_column error: ' . $exception->getMessage());
    }

    return $hasReviewText;
}

/**
 * Pobiera z API TMDB czas trwania filmu (w minutach) w trybie fail-safe
 * (krótki timeout 2s — błąd sieci nigdy nie blokuje widoku filmu).
 */
function fetch_tmdb_movie_runtime(int $tmdbId): ?int
{
    if ($tmdbId <= 0) {
        return null;
    }

    $token = env_value('TMDB_BEARER_TOKEN', '');
    if ($token === '') {
        return null;
    }

    $url = 'https://api.themoviedb.org/3/movie/' . $tmdbId . '?language=en-US';
    $rawBody = null;

    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        if ($ch !== false) {
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_CONNECTTIMEOUT => 2,
                CURLOPT_TIMEOUT => 2,
                CURLOPT_HTTPHEADER => [
                    'Authorization: Bearer ' . $token,
                    'Accept: application/json',
                ],
            ]);
            $response = curl_exec($ch);
            $statusCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);

            if (is_string($response) && $statusCode === 200) {
                $rawBody = $response;
            }
        }
    } elseif (ini_get('allow_url_fopen')) {
        $context = stream_context_create([
            'http' => [
                'method' => 'GET',
                'timeout' => 2,
                'ignore_errors' => true,
                'header' => "Authorization: Bearer {$token}\r\nAccept: application/json\r\n",
            ],
        ]);
        $response = @file_get_contents($url, false, $context);
        if (is_string($response) && $response !== '') {
            $rawBody = $response;
        }
    }

    if ($rawBody === null) {
        return null;
    }

    $decoded = json_decode($rawBody, true);
    if (!is_array($decoded) || !isset($decoded['runtime']) || !is_numeric($decoded['runtime'])) {
        return null;
    }

    $parsedRuntime = (int) $decoded['runtime'];
    return ($parsedRuntime > 0 && $parsedRuntime < 10000) ? $parsedRuntime : null;
}

/**
 * Uzupełnia brakujący czas trwania filmu z pamięci sesji lub TMDB
 * i zapisuje go w bazie danych (jeśli kolumna runtime istnieje).
 */
function hydrate_movie_runtime(
    PDO $pdo,
    int $movieId,
    int $tmdbId,
    ?int $runtime,
    bool $hasRuntimeColumn
): ?int {
    if ($runtime !== null || $tmdbId <= 0) {
        return $runtime;
    }

    $sessionCacheActive = session_status() === PHP_SESSION_ACTIVE;
    if (
        $sessionCacheActive
        && isset($_SESSION['tmdb_movie_runtime'][$tmdbId])
        && is_int($_SESSION['tmdb_movie_runtime'][$tmdbId])
    ) {
        return $_SESSION['tmdb_movie_runtime'][$tmdbId];
    }

    $fetchedRuntime = fetch_tmdb_movie_runtime($tmdbId);
    if ($fetchedRuntime === null) {
        return null;
    }

    if ($sessionCacheActive) {
        if (!isset($_SESSION['tmdb_movie_runtime']) || !is_array($_SESSION['tmdb_movie_runtime'])) {
            $_SESSION['tmdb_movie_runtime'] = [];
        }
        if (count($_SESSION['tmdb_movie_runtime']) >= 50) {
            $oldestKey = array_key_first($_SESSION['tmdb_movie_runtime']);
            if ($oldestKey !== null) {
                unset($_SESSION['tmdb_movie_runtime'][$oldestKey]);
            }
        }
        $_SESSION['tmdb_movie_runtime'][$tmdbId] = $fetchedRuntime;
    }

    if ($hasRuntimeColumn) {
        try {
            $stmt = $pdo->prepare('UPDATE movies SET runtime = COALESCE(runtime, ?) WHERE id = ?');
            $stmt->execute([$fetchedRuntime, $movieId]);
        } catch (PDOException $exception) {
            error_log('MovieMatch hydrate_movie_runtime DB update error: ' . $exception->getMessage());
        }
    }

    return $fetchedRuntime;
}

/**
 * Escapuje znaki wieloznaczne SQL LIKE (%, _, \).
 */
function escape_like(string $value): string
{
    return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $value);
}

/**
 * Usuwa wiodący rodzajnik angielski (The/A/An) z tytułu.
 * Np. "The Batman" → "Batman", "A Star Is Born" → "Star Is Born".
 */
function strip_title_article(string $title): string
{
    return preg_replace('/^(The|A|An)\s+/i', '', $title) ?? $title;
}

/**
 * Buduje listę wzorców LIKE uwzględniającą warianty z/bez rodzajnika angielskiego.
 * Np. "Batman" → ["%Batman%", "%The Batman%", "%A Batman%"]
 *      "The Batman" → ["%The Batman%", "%Batman%"]
 *
 * @return list<string> wartości do użycia bezpośrednio w LIKE ?
 */
function build_title_like_patterns(string $query): array
{
    $variants = [$query];

    $stripped = strip_title_article($query);
    if ($stripped !== $query) {
        $variants[] = $stripped;
    }

    if (preg_match('/^(The|A|An)\s+/i', $query) === 0) {
        $variants[] = 'The ' . $query;
        $variants[] = 'A ' . $query;
    }

    $patterns = [];
    $seen = [];
    foreach ($variants as $v) {
        $esc = escape_like(trim($v));
        if ($esc === '' || isset($seen[$esc])) {
            continue;
        }
        $seen[$esc] = true;
        $patterns[] = '%' . $esc . '%';
    }

    return $patterns;
}

/**
 * Pobiera mapę gatunków dla podanych identyfikatorów filmów (bez problemu N+1).
 *
 * @param list<int> $movieIds
 * @return array<int, list<string>>
 */
function fetch_genres_for_movies(PDO $pdo, array $movieIds): array
{
    if ($movieIds === []) {
        return [];
    }

    $placeholders = implode(', ', array_fill(0, count($movieIds), '?'));
    $nameExpr = sql_genre_name_expr($pdo, 'g');
    $sql = "
        SELECT mg.movie_id, g.name, {$nameExpr} AS localized_name
        FROM movie_genres mg
        INNER JOIN genres g ON g.id = mg.genre_id
        WHERE mg.movie_id IN ($placeholders)
        ORDER BY g.name ASC
    ";

    $stmt = $pdo->prepare($sql);
    $stmt->execute($movieIds);

    $map = [];
    foreach ($stmt->fetchAll() as $row) {
        $movieId = (int) $row['movie_id'];
        $localized = isset($row['localized_name']) && is_string($row['localized_name']) ? $row['localized_name'] : null;
        $map[$movieId][] = resolve_genre_name((string) $row['name'], $localized);
    }

    foreach ($map as &$genreList) {
        usort($genreList, static fn(string $a, string $b): int => compare_polish_strings($a, $b));
    }
    unset($genreList);

    return $map;
}

/**
 * Pobiera paginowaną stronę katalogu filmów posortowaną malejąco po liczbie głosów (vote_count DESC).
 * Obsługuje wyszukiwanie po tytule oraz filtrowanie po wybranych gatunkach (relacja movie_genres).
 * Dla zalogowanego użytkownika dołącza jego bieżącą ocenę z tabeli ratings.
 *
 * @param list<int> $genreIds
 * @return array{
 *     movies: list<array<string, mixed>>,
 *     total: int,
 *     page: int,
 *     total_pages: int,
 *     page_size: int
 * }
 */
function fetch_catalog_page(
    PDO $pdo,
    string $query,
    int $requestedPage,
    ?int $userId,
    int $pageSize = CATALOG_PAGE_SIZE,
    array $genreIds = [],
    bool $onlyUnrated = false
): array {
    $pageSize = max(1, min(50, $pageSize));
    $cleanQuery = utf8_substr(trim($query), 0, 120);
    $hasQuery = $cleanQuery !== '';
    $titlePatterns = $hasQuery ? build_title_like_patterns($cleanQuery) : [];

    $cleanGenreIds = [];
    foreach ($genreIds as $gid) {
        $intId = (int) $gid;
        if ($intId > 0) {
            $cleanGenreIds[$intId] = $intId;
        }
    }
    $cleanGenreIds = array_values($cleanGenreIds);
    $hasGenres = $cleanGenreIds !== [];

    $whereConditions = [];
    $whereParams = [];

    if ($hasQuery && $titlePatterns !== []) {
        $searchCols = sql_movie_title_search_columns($pdo, 'm');
        $colClauses = [];
        foreach ($searchCols as $col) {
            foreach ($titlePatterns as $p) {
                $colClauses[] = "{$col} LIKE ?";
                $whereParams[] = $p;
            }
        }
        $whereConditions[] = '(' . implode(' OR ', $colClauses) . ')';
    }

    if ($hasGenres) {
        $genrePlaceholders = implode(', ', array_fill(0, count($cleanGenreIds), '?'));
        $whereConditions[] = "EXISTS (SELECT 1 FROM movie_genres mg WHERE mg.movie_id = m.id AND mg.genre_id IN ($genrePlaceholders))";
        foreach ($cleanGenreIds as $gid) {
            $whereParams[] = $gid;
        }
    }

    if ($onlyUnrated && $userId !== null) {
        $whereConditions[] = 'NOT EXISTS (SELECT 1 FROM ratings ur WHERE ur.movie_id = m.id AND ur.user_id = ?)';
        $whereParams[] = $userId;
    }

    $whereClause = $whereConditions !== [] ? 'WHERE ' . implode(' AND ', $whereConditions) : '';

    if ($whereParams !== []) {
        $countStmt = $pdo->prepare("SELECT COUNT(*) FROM movies m $whereClause");
        $paramIndex = 1;
        foreach ($whereParams as $value) {
            $countStmt->bindValue($paramIndex++, $value, is_int($value) ? PDO::PARAM_INT : PDO::PARAM_STR);
        }
        $countStmt->execute();
    } else {
        $countStmt = $pdo->query('SELECT COUNT(*) FROM movies m');
    }

    $total = (int) $countStmt->fetchColumn();
    $totalPages = max(1, (int) ceil($total / $pageSize));
    $page = max(1, min($requestedPage, $totalPages));
    $offset = ($page - 1) * $pageSize;

    if ($total === 0) {
        return [
            'movies' => [],
            'total' => 0,
            'page' => 1,
            'total_pages' => 1,
            'page_size' => $pageSize,
        ];
    }

    $hasRuntimeColumn = movies_has_runtime_column($pdo);
    $selectRuntime = $hasRuntimeColumn ? 'm.runtime' : 'NULL AS runtime';

    $params = [];
    if ($userId !== null) {
        $selectRating = 'r.rating AS user_rating';
        $joinRating = 'LEFT JOIN ratings r ON r.movie_id = m.id AND r.user_id = ?';
        $params[] = $userId;
    } else {
        $selectRating = 'NULL AS user_rating';
        $joinRating = '';
    }

    foreach ($whereParams as $value) {
        $params[] = $value;
    }

    $titleExpr = sql_movie_title_expr($pdo, 'm');
    $sql = "
        SELECT
            m.id,
            {$titleExpr} AS title,
            m.release_year,
            $selectRuntime,
            m.poster_path,
            m.vote_average,
            m.vote_count,
            $selectRating
        FROM movies m
        $joinRating
        $whereClause
        ORDER BY COALESCE(m.vote_count, 0) DESC, m.id ASC
        LIMIT ? OFFSET ?
    ";

    $stmt = $pdo->prepare($sql);
    $paramIndex = 1;
    foreach ($params as $value) {
        $stmt->bindValue($paramIndex++, $value, is_int($value) ? PDO::PARAM_INT : PDO::PARAM_STR);
    }
    $stmt->bindValue($paramIndex++, $pageSize, PDO::PARAM_INT);
    $stmt->bindValue($paramIndex, $offset, PDO::PARAM_INT);
    $stmt->execute();

    $rows = $stmt->fetchAll();
    $movieIds = array_map(static fn(array $row): int => (int) $row['id'], $rows);
    $genresByMovie = fetch_genres_for_movies($pdo, $movieIds);

    $movies = [];
    foreach ($rows as $row) {
        $id = (int) $row['id'];
        $genres = $genresByMovie[$id] ?? [];
        $year = $row['release_year'] !== null ? (int) $row['release_year'] : null;
        $runtime = $row['runtime'] !== null && (int) $row['runtime'] > 0 ? (int) $row['runtime'] : null;
        $userRating = $row['user_rating'] !== null ? round((float) $row['user_rating'], 1) : null;

        $movies[] = [
            'id' => $id,
            'title' => (string) $row['title'],
            'release_year' => $year,
            'runtime' => $runtime,
            'genres' => $genres,
            'meta' => format_movie_meta($year, $genres, $runtime),
            'poster' => build_poster_url($row['poster_path'] !== null ? (string) $row['poster_path'] : null),
            'vote_average' => $row['vote_average'] !== null ? round((float) $row['vote_average'], 1) : null,
            'vote_count' => $row['vote_count'] !== null ? (int) $row['vote_count'] : 0,
            'user_rating' => $userRating,
        ];
    }

    return [
        'movies' => $movies,
        'total' => $total,
        'page' => $page,
        'total_pages' => $totalPages,
        'page_size' => $pageSize,
    ];
}

/**
 * Pobiera szczegóły jednego filmu wraz z gatunkami, główną obsadą i oceną użytkownika.
 *
 * @return array<string, mixed>|null
 */
function fetch_movie_details(PDO $pdo, int $movieId, ?int $userId): ?array
{
    if ($movieId <= 0) {
        return null;
    }

    $hasRuntimeColumn = movies_has_runtime_column($pdo);
    $selectRuntime = $hasRuntimeColumn ? 'm.runtime' : 'NULL AS runtime';
    $hasReviewColumn = ratings_has_review_text_column($pdo);
    $selectReview = $hasReviewColumn ? 'r.review_text AS user_review' : 'NULL AS user_review';
    $titleExpr = sql_movie_title_expr($pdo, 'm');
    $altTitleExpr = sql_movie_alt_title_expr($pdo, 'm');
    $overviewExpr = sql_movie_overview_expr($pdo, 'm');

    if ($userId !== null) {
        $sql = "
            SELECT
                m.id,
                m.tmdb_id,
                {$titleExpr} AS title,
                {$altTitleExpr} AS alt_title,
                {$overviewExpr} AS overview,
                m.release_year,
                $selectRuntime,
                m.poster_path,
                m.vote_average,
                m.vote_count,
                m.director,
                r.rating AS user_rating,
                $selectReview
            FROM movies m
            LEFT JOIN ratings r ON r.movie_id = m.id AND r.user_id = ?
            WHERE m.id = ?
            LIMIT 1
        ";
        $stmt = $pdo->prepare($sql);
        $stmt->execute([$userId, $movieId]);
    } else {
        $sql = "
            SELECT
                m.id,
                m.tmdb_id,
                {$titleExpr} AS title,
                {$altTitleExpr} AS alt_title,
                {$overviewExpr} AS overview,
                m.release_year,
                $selectRuntime,
                m.poster_path,
                m.vote_average,
                m.vote_count,
                m.director,
                NULL AS user_rating,
                NULL AS user_review
            FROM movies m
            WHERE m.id = ?
            LIMIT 1
        ";
        $stmt = $pdo->prepare($sql);
        $stmt->execute([$movieId]);
    }

    $row = $stmt->fetch();
    if ($row === false) {
        return null;
    }

    $genreNameExpr = sql_genre_name_expr($pdo, 'g');
    $genresStmt = $pdo->prepare("
        SELECT g.name, {$genreNameExpr} AS localized_name
        FROM movie_genres mg
        INNER JOIN genres g ON g.id = mg.genre_id
        WHERE mg.movie_id = ?
        ORDER BY g.name ASC
    ");
    $genresStmt->execute([$movieId]);
    $genres = array_map(
        static fn(array $item): string => resolve_genre_name(
            (string) $item['name'],
            isset($item['localized_name']) && is_string($item['localized_name']) ? $item['localized_name'] : null
        ),
        $genresStmt->fetchAll()
    );
    usort($genres, static fn(string $a, string $b): int => compare_polish_strings($a, $b));

    $castStmt = $pdo->prepare('
        SELECT a.name
        FROM movie_actors ma
        INNER JOIN actors a ON a.id = ma.actor_id
        WHERE ma.movie_id = ?
        ORDER BY ma.cast_order ASC
        LIMIT 5
    ');
    $castStmt->execute([$movieId]);
    $cast = array_map(static fn(array $item): string => (string) $item['name'], $castStmt->fetchAll());

    $year = $row['release_year'] !== null ? (int) $row['release_year'] : null;
    $tmdbId = (int) $row['tmdb_id'];
    $runtime = $row['runtime'] !== null && (int) $row['runtime'] > 0 ? (int) $row['runtime'] : null;
    $runtime = hydrate_movie_runtime($pdo, (int) $row['id'], $tmdbId, $runtime, $hasRuntimeColumn);
    $userRating = $row['user_rating'] !== null ? round((float) $row['user_rating'], 1) : null;

    $titleStr = (string) $row['title'];
    $altTitleRaw = isset($row['alt_title']) && is_string($row['alt_title']) ? trim($row['alt_title']) : '';
    $altTitle = ($altTitleRaw !== '' && strcasecmp($altTitleRaw, $titleStr) !== 0) ? $altTitleRaw : null;

    return [
        'id' => (int) $row['id'],
        'tmdb_id' => $tmdbId,
        'title' => $titleStr,
        'alt_title' => $altTitle,
        'overview' => trim((string) ($row['overview'] ?? '')),
        'release_year' => $year,
        'runtime' => $runtime,
        'director' => trim((string) ($row['director'] ?? '')),
        'genres' => $genres,
        'cast' => $cast,
        'meta' => format_movie_meta($year, $genres, $runtime),
        'poster' => build_poster_url($row['poster_path'] !== null ? (string) $row['poster_path'] : null),
        'vote_average' => $row['vote_average'] !== null ? round((float) $row['vote_average'], 1) : null,
        'vote_count' => $row['vote_count'] !== null ? (int) $row['vote_count'] : 0,
        'user_rating' => $userRating,
        'user_review' => isset($row['user_review']) && is_string($row['user_review']) && trim($row['user_review']) !== ''
            ? trim($row['user_review'])
            : null,
    ];
}

/**
 * Waliduje ocenę filmu zgodnie z FR-04: skala 1.0–10.0 z krokiem 0.1.
 * Akceptuje zarówno kropkę, jak i przecinek dziesiętny.
 */
function parse_and_validate_rating(mixed $rawValue): ?float
{
    if (!is_string($rawValue) && !is_int($rawValue) && !is_float($rawValue)) {
        return null;
    }

    $trimmed = trim((string) $rawValue);
    if ($trimmed === '' || !preg_match('/^\d+(?:[.,]\d)?$/', $trimmed)) {
        return null;
    }

    $normalized = str_replace(',', '.', $trimmed);
    $floatValue = round((float) $normalized, 1);

    if ($floatValue < 1.0 || $floatValue > 10.0) {
        return null;
    }

    return $floatValue;
}

/**
 * Dodaje lub aktualizuje ocenę (oraz opcjonalnie treść recenzji) jednym zapytaniem upsert (UNIQUE user_id + movie_id).
 */
function upsert_movie_rating(
    PDO $pdo,
    int $userId,
    int $movieId,
    float $rating,
    ?string $reviewText = null,
    bool $updateReviewText = false
): float {
    $normalized = round($rating, 1);
    $formattedRating = number_format($normalized, 1, '.', '');

    if ($updateReviewText && ratings_has_review_text_column($pdo)) {
        $cleanReview = $reviewText !== null ? trim($reviewText) : '';
        if ($cleanReview === '') {
            $cleanReview = null;
        } else {
            $cleanReview = utf8_substr($cleanReview, 0, 2000);
        }

        $stmt = $pdo->prepare('
            INSERT INTO ratings (user_id, movie_id, rating, review_text)
            VALUES (?, ?, ?, ?)
            ON DUPLICATE KEY UPDATE
                rating = VALUES(rating),
                review_text = VALUES(review_text)
        ');
        $stmt->bindValue(1, $userId, PDO::PARAM_INT);
        $stmt->bindValue(2, $movieId, PDO::PARAM_INT);
        $stmt->bindValue(3, $formattedRating, PDO::PARAM_STR);
        if ($cleanReview === null) {
            $stmt->bindValue(4, null, PDO::PARAM_NULL);
        } else {
            $stmt->bindValue(4, $cleanReview, PDO::PARAM_STR);
        }
        $stmt->execute();

        return $normalized;
    }

    $stmt = $pdo->prepare('
        INSERT INTO ratings (user_id, movie_id, rating)
        VALUES (?, ?, ?)
        ON DUPLICATE KEY UPDATE rating = VALUES(rating)
    ');
    $stmt->execute([
        $userId,
        $movieId,
        $formattedRating,
    ]);

    return $normalized;
}

/**
 * Sprawdza, czy film o podanym ID istnieje w bazie.
 */
function movie_exists(PDO $pdo, int $movieId): bool
{
    if ($movieId <= 0) {
        return false;
    }

    $stmt = $pdo->prepare('SELECT 1 FROM movies WHERE id = ? LIMIT 1');
    $stmt->execute([$movieId]);
    return $stmt->fetchColumn() !== false;
}

/**
 * Usuwa ocenę użytkownika dla podanego filmu.
 * Trigger w bazie automatycznie aktualizuje kolumnę users.rated_movies_count.
 */
function delete_movie_rating(PDO $pdo, int $userId, int $movieId): bool
{
    if ($userId <= 0 || $movieId <= 0) {
        return false;
    }

    $stmt = $pdo->prepare('DELETE FROM ratings WHERE user_id = ? AND movie_id = ?');
    $stmt->execute([$userId, $movieId]);
    return $stmt->rowCount() > 0;
}

/**
 * Formatuje znacznik czasu z bazy danych do ISO 8601 (UTC) dla frontendu.
 */
function format_timestamp_iso(?string $timestamp): ?string
{
    if ($timestamp === null || trim($timestamp) === '') {
        return null;
    }

    try {
        $date = new DateTimeImmutable($timestamp, new DateTimeZone('UTC'));
        return $date->format('Y-m-d\TH:i:s\Z');
    } catch (Exception) {
        return null;
    }
}

/**
 * Pobiera listę filmów ocenionych przez użytkownika z bezpieczną białą listą sortowania (FR-08).
 *
 * @return list<array{
 *     id: int,
 *     title: string,
 *     release_year: ?int,
 *     runtime: ?int,
 *     genres: list<string>,
 *     meta: string,
 *     poster: ?string,
 *     rating: float,
 *     createdAt: ?string
 * }>
 */
function fetch_user_ratings(PDO $pdo, int $userId, string $sort = 'rating_desc'): array
{
    if ($userId <= 0) {
        return [];
    }

    $titleExpr = sql_movie_title_expr($pdo, 'm');
    $orderBy = match ($sort) {
        'rating_asc' => "r.rating ASC, {$titleExpr} ASC, m.id ASC",
        'date_desc' => "r.created_at DESC, {$titleExpr} ASC, m.id ASC",
        'date_asc' => "r.created_at ASC, {$titleExpr} ASC, m.id ASC",
        default => "r.rating DESC, {$titleExpr} ASC, m.id ASC",
    };

    $hasRuntimeColumn = movies_has_runtime_column($pdo);
    $selectRuntime = $hasRuntimeColumn ? 'm.runtime' : 'NULL AS runtime';
    $hasReviewColumn = ratings_has_review_text_column($pdo);
    $selectReview = $hasReviewColumn ? 'r.review_text' : 'NULL AS review_text';

    $sql = "
        SELECT
            m.id,
            {$titleExpr} AS title,
            m.release_year,
            $selectRuntime,
            m.poster_path,
            r.rating,
            $selectReview,
            r.created_at,
            r.updated_at
        FROM ratings r
        INNER JOIN movies m ON m.id = r.movie_id
        WHERE r.user_id = ?
        ORDER BY $orderBy
    ";

    $stmt = $pdo->prepare($sql);
    $stmt->execute([$userId]);
    $rows = $stmt->fetchAll();

    if ($rows === []) {
        return [];
    }

    $movieIds = array_map(static fn(array $row): int => (int) $row['id'], $rows);
    $genresByMovie = fetch_genres_for_movies($pdo, $movieIds);

    $items = [];
    foreach ($rows as $row) {
        $id = (int) $row['id'];
        $genres = $genresByMovie[$id] ?? [];
        $year = $row['release_year'] !== null ? (int) $row['release_year'] : null;
        $runtime = $row['runtime'] !== null && (int) $row['runtime'] > 0 ? (int) $row['runtime'] : null;
        $reviewText = isset($row['review_text']) && is_string($row['review_text']) && trim($row['review_text']) !== ''
            ? trim($row['review_text'])
            : null;

        $items[] = [
            'id' => $id,
            'title' => (string) $row['title'],
            'release_year' => $year,
            'runtime' => $runtime,
            'genres' => $genres,
            'meta' => format_movie_meta($year, $genres, $runtime),
            'poster' => build_poster_url($row['poster_path'] !== null ? (string) $row['poster_path'] : null),
            'rating' => round((float) $row['rating'], 1),
            'review_text' => $reviewText,
            'createdAt' => format_timestamp_iso($row['created_at'] !== null ? (string) $row['created_at'] : null),
            'updatedAt' => format_timestamp_iso($row['updated_at'] !== null ? (string) $row['updated_at'] : null),
        ];
    }

    return $items;
}

/**
 * Sprawdza, czy użytkownik ukończył początkową ankietę preferencji (FR-01).
 */
function is_onboarding_completed(PDO $pdo, int $userId): bool
{
    if ($userId <= 0) {
        return false;
    }

    $stmt = $pdo->prepare('SELECT is_completed FROM user_onboarding_surveys WHERE user_id = ? LIMIT 1');
    $stmt->execute([$userId]);
    $row = $stmt->fetch();

    return $row !== false && (int) $row['is_completed'] === 1;
}

/**
 * Pobiera po $perGenreLimit (domyślnie 5) najpopularniejszych unikalnych filmów
 * z każdego wybranego gatunku dla opcjonalnego kroku 2 ankiety startowej (np. 3 gatunki = 15 filmów).
 *
 * @param list<int> $genreIds
 * @return list<array<string, mixed>>
 */
function fetch_onboarding_sample_movies(PDO $pdo, array $genreIds = [], int $perGenreLimit = 5): array
{
    $perGenreLimit = max(1, min(10, $perGenreLimit));
    $cleanGenreIds = [];
    foreach ($genreIds as $gid) {
        $intId = (int) $gid;
        if ($intId > 0) {
            $cleanGenreIds[$intId] = $intId;
        }
    }
    $cleanGenreIds = array_values($cleanGenreIds);

    $hasRuntimeColumn = movies_has_runtime_column($pdo);
    $selectRuntime = $hasRuntimeColumn ? 'm.runtime' : 'NULL AS runtime';
    $titleExpr = sql_movie_title_expr($pdo, 'm');
    $genreNameExpr = sql_genre_name_expr($pdo, '');

    $rows = [];
    $selectedGenreNames = [];

    if ($cleanGenreIds !== []) {
        $genrePlaceholders = implode(', ', array_fill(0, count($cleanGenreIds), '?'));
        $genreNameStmt = $pdo->prepare("SELECT id, name, {$genreNameExpr} AS localized_name FROM genres WHERE id IN ($genrePlaceholders)");
        foreach ($cleanGenreIds as $idx => $gid) {
            $genreNameStmt->bindValue($idx + 1, $gid, PDO::PARAM_INT);
        }
        $genreNameStmt->execute();

        $orderedGenres = [];
        foreach ($genreNameStmt->fetchAll() as $gRow) {
            $translated = resolve_genre_name(
                (string) $gRow['name'],
                isset($gRow['localized_name']) && is_string($gRow['localized_name']) ? $gRow['localized_name'] : null
            );
            $orderedGenres[] = [
                'id' => (int) $gRow['id'],
                'name' => $translated,
            ];
            $selectedGenreNames[] = $translated;
        }
        usort($orderedGenres, static fn(array $a, array $b): int => compare_polish_strings($a['name'], $b['name']));

        // Zapas kandydatów na gatunek, aby mimo ewentualnych duplikatów między gatunkami
        // każdy wybrany gatunek otrzymał pełne $perGenreLimit (5) unikalnych filmów.
        $candidateLimit = min(100, $perGenreLimit * count($orderedGenres) + 5);
        $perGenreSql = "
            SELECT
                m.id,
                {$titleExpr} AS title,
                m.release_year,
                $selectRuntime,
                m.poster_path
            FROM movies m
            INNER JOIN movie_genres mg ON mg.movie_id = m.id
            WHERE mg.genre_id = ?
            ORDER BY COALESCE(m.vote_count, 0) DESC, COALESCE(m.weighted_rating, m.vote_average, 0) DESC, m.id ASC
            LIMIT ?
        ";
        $perGenreStmt = $pdo->prepare($perGenreSql);

        $pickedIds = [];
        foreach ($orderedGenres as $genreInfo) {
            $perGenreStmt->bindValue(1, $genreInfo['id'], PDO::PARAM_INT);
            $perGenreStmt->bindValue(2, $candidateLimit, PDO::PARAM_INT);
            $perGenreStmt->execute();

            $addedForGenre = 0;
            foreach ($perGenreStmt->fetchAll() as $candidate) {
                $cid = (int) $candidate['id'];
                if (isset($pickedIds[$cid])) {
                    continue;
                }
                $pickedIds[$cid] = true;
                $candidate['_picked_genre'] = $genreInfo['name'];
                $rows[] = $candidate;
                $addedForGenre++;
                if ($addedForGenre >= $perGenreLimit) {
                    break;
                }
            }
        }
    } else {
        $sql = "
            SELECT
                m.id,
                {$titleExpr} AS title,
                m.release_year,
                $selectRuntime,
                m.poster_path
            FROM movies m
            ORDER BY COALESCE(m.vote_count, 0) DESC, COALESCE(m.weighted_rating, m.vote_average, 0) DESC, m.id ASC
            LIMIT ?
        ";
        $stmt = $pdo->prepare($sql);
        $stmt->bindValue(1, $perGenreLimit, PDO::PARAM_INT);
        $stmt->execute();
        $rows = $stmt->fetchAll();
    }

    if ($rows === []) {
        return [];
    }

    $movieIds = array_map(static fn(array $row): int => (int) $row['id'], $rows);
    $genresByMovie = fetch_genres_for_movies($pdo, $movieIds);
    $selectedGenreNameSet = array_flip($selectedGenreNames);

    $movies = [];
    foreach ($rows as $row) {
        $id = (int) $row['id'];
        $genres = $genresByMovie[$id] ?? [];
        $pickedGenre = isset($row['_picked_genre']) && is_string($row['_picked_genre']) ? $row['_picked_genre'] : null;

        // Pokaż gatunek z danej sekcji (a następnie inne wybrane gatunki) jako pierwsze w metadanych
        if (($pickedGenre !== null || $selectedGenreNameSet !== []) && $genres !== []) {
            usort($genres, static function (string $a, string $b) use ($pickedGenre, $selectedGenreNameSet): int {
                $aRank = $a === $pickedGenre ? 0 : (isset($selectedGenreNameSet[$a]) ? 1 : 2);
                $bRank = $b === $pickedGenre ? 0 : (isset($selectedGenreNameSet[$b]) ? 1 : 2);
                if ($aRank !== $bRank) {
                    return $aRank <=> $bRank;
                }
                return compare_polish_strings($a, $b);
            });
        }

        $year = $row['release_year'] !== null ? (int) $row['release_year'] : null;
        $runtime = $row['runtime'] !== null && (int) $row['runtime'] > 0 ? (int) $row['runtime'] : null;

        $movies[] = [
            'id' => $id,
            'title' => (string) $row['title'],
            'meta' => format_movie_meta($year, $genres, $runtime),
            'poster' => build_poster_url($row['poster_path'] !== null ? (string) $row['poster_path'] : null),
            'genre_name' => $pickedGenre,
        ];
    }

    return $movies;
}

/**
 * Sprawdza raz na żądanie, czy tabela user_onboarding_movie_responses ma kolumnę reaction_score (migracja 010).
 */
function onboarding_responses_has_reaction_score_column(PDO $pdo): bool
{
    static $hasColumn = null;
    if ($hasColumn !== null) {
        return $hasColumn;
    }

    $hasColumn = false;
    try {
        $stmt = $pdo->query("SHOW COLUMNS FROM user_onboarding_movie_responses LIKE 'reaction_score'");
        $hasColumn = $stmt->fetch() !== false;
    } catch (PDOException $exception) {
        error_log('MovieMatch onboarding_responses_has_reaction_score_column error: ' . $exception->getMessage());
    }

    return $hasColumn;
}

/**
 * Zapisuje ukończoną ankietę początkową w jednej transakcji SQL (FR-01).
 *
 * @param list<int> $genreIds Zwalidowane ID gatunków (min. 3).
 * @param array<int, array{seen: int, liked: ?int, reaction_score?: ?int}> $movieResponses Mapa movie_id => ['seen' => 0|1, 'liked' => null|0|1, 'reaction_score' => null|-2|-1|0|1|2].
 */
function save_onboarding_survey(PDO $pdo, int $userId, array $genreIds, array $movieResponses = []): void
{
    $hasReactionScore = onboarding_responses_has_reaction_score_column($pdo);
    $pdo->beginTransaction();

    try {
        $upsertSurvey = $pdo->prepare('
            INSERT INTO user_onboarding_surveys (user_id, is_completed, completed_at)
            VALUES (?, 1, NOW())
            ON DUPLICATE KEY UPDATE is_completed = 1, completed_at = NOW()
        ');
        $upsertSurvey->execute([$userId]);

        $surveyIdStmt = $pdo->prepare('SELECT id FROM user_onboarding_surveys WHERE user_id = ? LIMIT 1');
        $surveyIdStmt->execute([$userId]);
        $surveyId = (int) $surveyIdStmt->fetchColumn();

        if ($surveyId <= 0) {
            throw new RuntimeException('Nie udało się odczytać identyfikatora ankiety.');
        }

        $pdo->prepare('DELETE FROM user_onboarding_genres WHERE user_id = ?')->execute([$userId]);

        $insertGenre = $pdo->prepare('
            INSERT INTO user_onboarding_genres (survey_id, user_id, genre_id)
            VALUES (?, ?, ?)
        ');
        foreach ($genreIds as $genreId) {
            $insertGenre->execute([$surveyId, $userId, $genreId]);
        }

        $pdo->prepare('DELETE FROM user_onboarding_movie_responses WHERE user_id = ?')->execute([$userId]);

        if ($movieResponses !== []) {
            $candidateMovieIds = array_values(array_filter(
                array_map('intval', array_keys($movieResponses)),
                static fn(int $id): bool => $id > 0
            ));

            if ($candidateMovieIds !== []) {
                $placeholders = implode(', ', array_fill(0, count($candidateMovieIds), '?'));
                $existingStmt = $pdo->prepare("SELECT id FROM movies WHERE id IN ($placeholders)");
                $existingStmt->execute($candidateMovieIds);
                $existingSet = array_flip(array_map('intval', $existingStmt->fetchAll(PDO::FETCH_COLUMN)));

                $insertResponse = $hasReactionScore
                    ? $pdo->prepare('
                        INSERT INTO user_onboarding_movie_responses (survey_id, user_id, movie_id, seen, liked, reaction_score)
                        VALUES (?, ?, ?, ?, ?, ?)
                    ')
                    : $pdo->prepare('
                        INSERT INTO user_onboarding_movie_responses (survey_id, user_id, movie_id, seen, liked)
                        VALUES (?, ?, ?, ?, ?)
                    ');

                foreach ($movieResponses as $movieId => $response) {
                    $intMovieId = (int) $movieId;
                    if (!isset($existingSet[$intMovieId])) {
                        continue;
                    }
                    $seen = ((int) $response['seen']) === 1 ? 1 : 0;
                    $liked = $seen === 1 && $response['liked'] !== null
                        ? (((int) $response['liked']) === 1 ? 1 : 0)
                        : null;
                    $reactionScore = isset($response['reaction_score']) && is_numeric($response['reaction_score'])
                        ? max(-2, min(2, (int) $response['reaction_score']))
                        : ($seen === 0 ? 0 : ($liked === 1 ? 1 : ($liked === 0 ? -1 : 0)));

                    $insertResponse->bindValue(1, $surveyId, PDO::PARAM_INT);
                    $insertResponse->bindValue(2, $userId, PDO::PARAM_INT);
                    $insertResponse->bindValue(3, $intMovieId, PDO::PARAM_INT);
                    $insertResponse->bindValue(4, $seen, PDO::PARAM_INT);
                    if ($liked === null) {
                        $insertResponse->bindValue(5, null, PDO::PARAM_NULL);
                    } else {
                        $insertResponse->bindValue(5, $liked, PDO::PARAM_INT);
                    }
                    if ($hasReactionScore) {
                        $insertResponse->bindValue(6, $reactionScore, PDO::PARAM_INT);
                    }
                    $insertResponse->execute();
                }
            }
        }

        $pdo->commit();
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $exception;
    }
}

/**
 * Pobiera podstawowe metadane dla listy identyfikatorów filmów jednym zapytaniem (bez problemu N+1).
 *
 * @param list<int> $movieIds
 * @return array<int, array<string, mixed>>
 */
function fetch_movie_summaries_by_ids(PDO $pdo, array $movieIds): array
{
    $cleanIds = [];
    foreach ($movieIds as $movieId) {
        $id = (int) $movieId;
        if ($id > 0) {
            $cleanIds[$id] = $id;
        }
    }
    $cleanIds = array_values($cleanIds);

    if ($cleanIds === []) {
        return [];
    }

    $hasRuntimeColumn = movies_has_runtime_column($pdo);
    $selectRuntime = $hasRuntimeColumn ? 'm.runtime' : 'NULL AS runtime';
    $titleExpr = sql_movie_title_expr($pdo, 'm');
    $placeholders = implode(', ', array_fill(0, count($cleanIds), '?'));

    $stmt = $pdo->prepare("
        SELECT
            m.id,
            {$titleExpr} AS title,
            m.release_year,
            $selectRuntime,
            m.poster_path
        FROM movies m
        WHERE m.id IN ($placeholders)
    ");
    foreach ($cleanIds as $idx => $id) {
        $stmt->bindValue($idx + 1, $id, PDO::PARAM_INT);
    }
    $stmt->execute();

    $rows = $stmt->fetchAll();
    if ($rows === []) {
        return [];
    }

    $foundIds = array_map(static fn(array $row): int => (int) $row['id'], $rows);
    $genresByMovie = fetch_genres_for_movies($pdo, $foundIds);

    $summaries = [];
    foreach ($rows as $row) {
        $id = (int) $row['id'];
        $genres = $genresByMovie[$id] ?? [];
        $year = $row['release_year'] !== null ? (int) $row['release_year'] : null;
        $runtime = $row['runtime'] !== null && (int) $row['runtime'] > 0 ? (int) $row['runtime'] : null;

        $summaries[$id] = [
            'id' => $id,
            'title' => (string) $row['title'],
            'meta' => format_movie_meta($year, $genres, $runtime),
            'poster' => build_poster_url($row['poster_path'] !== null ? (string) $row['poster_path'] : null),
        ];
    }

    return $summaries;
}

/**
 * Pobiera podstawowe metadane pojedynczego filmu do karty rekomendacji.
 *
 * @return array<string, mixed>|null
 */
function fetch_movie_summary_by_id(PDO $pdo, int $movieId): ?array
{
    if ($movieId <= 0) {
        return null;
    }

    $summaries = fetch_movie_summaries_by_ids($pdo, [$movieId]);
    return $summaries[$movieId] ?? null;
}

/**
 * Składa ustandaryzowany obiekt rekomendacji JSON zgodny z kontraktem Sprintu 2.
 *
 * @param array<string, mixed> $movie
 * @return array<string, mixed>
 */
function format_recommendation_payload(array $movie, ?int $matchPercent, ?string $reason): array
{
    $id = (int) $movie['id'];
    return [
        'id' => $id,
        'title' => (string) $movie['title'],
        'match_percent' => $matchPercent,
        'match' => $matchPercent !== null ? ($matchPercent . tr('% dopasowania', '% match')) : null,
        'meta' => (string) ($movie['meta'] ?? ''),
        'reason' => $reason,
        'poster' => $movie['poster'] ?? null,
        'details_url' => 'movie.php?id=' . $id,
    ];
}

/**
 * Zapasowy fallback SQL zwracający listę rekomendacji indywidualnych, gdy mikroserwis ML nie odpowiada.
 * Wyklucza filmy ocenione (ratings), obejrzane w ankiecie (seen = 1) oraz odrzucone (user_rejected_movies).
 *
 * @return list<array<string, mixed>>
 */
function fetch_fallback_sql_recommendations(PDO $pdo, int $userId, int $limit = 36): array
{
    if ($userId <= 0) {
        return [];
    }

    $limit = max(1, min(50, $limit));
    $hasRuntimeColumn = movies_has_runtime_column($pdo);
    $selectRuntime = $hasRuntimeColumn ? 'm.runtime' : 'NULL AS runtime';

    $exclusionsSql = '
        NOT EXISTS (
            SELECT 1 FROM ratings r
            WHERE r.user_id = ? AND r.movie_id = m.id
        )
        AND NOT EXISTS (
            SELECT 1 FROM user_onboarding_movie_responses omr
            WHERE omr.user_id = ? AND omr.movie_id = m.id AND omr.seen = 1
        )
        AND NOT EXISTS (
            SELECT 1 FROM user_rejected_movies urm
            WHERE urm.user_id = ? AND urm.movie_id = m.id
        )
    ';

    $titleExpr = sql_movie_title_expr($pdo, 'm');
    $genreSql = "
        SELECT
            m.id,
            {$titleExpr} AS title,
            m.release_year,
            $selectRuntime,
            m.poster_path
        FROM movies m
        WHERE $exclusionsSql
          AND EXISTS (
              SELECT 1
              FROM movie_genres mg
              INNER JOIN user_onboarding_genres uog ON uog.genre_id = mg.genre_id
              WHERE mg.movie_id = m.id AND uog.user_id = ?
          )
        ORDER BY COALESCE(m.weighted_rating, m.vote_average, 0) DESC, COALESCE(m.vote_count, 0) DESC, m.id ASC
        LIMIT ?
    ";
    $stmt = $pdo->prepare($genreSql);
    $stmt->bindValue(1, $userId, PDO::PARAM_INT);
    $stmt->bindValue(2, $userId, PDO::PARAM_INT);
    $stmt->bindValue(3, $userId, PDO::PARAM_INT);
    $stmt->bindValue(4, $userId, PDO::PARAM_INT);
    $stmt->bindValue(5, $limit, PDO::PARAM_INT);
    $stmt->execute();

    $selectedRows = [];
    $seenIds = [];
    foreach ($stmt->fetchAll() as $row) {
        $id = (int) $row['id'];
        $seenIds[$id] = true;
        $row['_reason'] = tr('Na podstawie ankiety preferencji', 'Based on your preferences');
        $selectedRows[] = $row;
    }

    $remaining = $limit - count($selectedRows);
    if ($remaining > 0) {
        $fallbackSql = "
            SELECT
                m.id,
                {$titleExpr} AS title,
                m.release_year,
                $selectRuntime,
                m.poster_path
            FROM movies m
            WHERE $exclusionsSql
            ORDER BY COALESCE(m.weighted_rating, m.vote_average, 0) DESC, COALESCE(m.vote_count, 0) DESC, m.id ASC
            LIMIT ?
        ";
        $fallbackStmt = $pdo->prepare($fallbackSql);
        $fallbackStmt->bindValue(1, $userId, PDO::PARAM_INT);
        $fallbackStmt->bindValue(2, $userId, PDO::PARAM_INT);
        $fallbackStmt->bindValue(3, $userId, PDO::PARAM_INT);
        $fallbackStmt->bindValue(4, $limit, PDO::PARAM_INT);
        $fallbackStmt->execute();

        foreach ($fallbackStmt->fetchAll() as $row) {
            $id = (int) $row['id'];
            if (isset($seenIds[$id])) {
                continue;
            }
            $seenIds[$id] = true;
            $row['_reason'] = tr('Popularny w katalogu', 'Popular in catalog');
            $selectedRows[] = $row;
            if (count($selectedRows) >= $limit) {
                break;
            }
        }
    }

    if ($selectedRows === []) {
        return [];
    }

    $movieIds = array_map(static fn(array $row): int => (int) $row['id'], $selectedRows);
    $genresByMovie = fetch_genres_for_movies($pdo, $movieIds);

    $results = [];
    foreach ($selectedRows as $row) {
        $movieId = (int) $row['id'];
        $genres = $genresByMovie[$movieId] ?? [];
        $year = $row['release_year'] !== null ? (int) $row['release_year'] : null;
        $runtime = $row['runtime'] !== null && (int) $row['runtime'] > 0 ? (int) $row['runtime'] : null;

        $movie = [
            'id' => $movieId,
            'title' => (string) $row['title'],
            'meta' => format_movie_meta($year, $genres, $runtime),
            'poster' => build_poster_url($row['poster_path'] !== null ? (string) $row['poster_path'] : null),
        ];

        $results[] = format_recommendation_payload($movie, null, (string) $row['_reason']);
    }

    return $results;
}

/**
 * Zapasowy fallback SQL dla pojedynczej rekomendacji indywidualnej.
 *
 * @return array<string, mixed>|null
 */
function fetch_fallback_sql_recommendation(PDO $pdo, int $userId): ?array
{
    $items = fetch_fallback_sql_recommendations($pdo, $userId, 1);
    return $items[0] ?? null;
}

/**
 * Pobiera posortowaną listę rekomendacji indywidualnych dla użytkownika:
 * najpierw próbuje mikroserwisu ML, a przy jego niedostępności przechodzi na fallback SQL.
 *
 * @return list<array<string, mixed>>
 */
function fetch_recommendations_for_user(PDO $pdo, int $userId, int $limit = 36): array
{
    if ($userId <= 0) {
        return [];
    }

    $limit = max(1, min(50, $limit));
    $mlItems = ml_get_user_recommendations($userId, $limit);
    if ($mlItems === null || $mlItems === []) {
        return fetch_fallback_sql_recommendations($pdo, $userId, $limit);
    }

    $orderedIds = [];
    foreach ($mlItems as $item) {
        if (is_array($item) && isset($item['movie_id'])) {
            $movieId = (int) $item['movie_id'];
            if ($movieId > 0) {
                $orderedIds[] = $movieId;
            }
        }
    }

    $summaries = fetch_movie_summaries_by_ids($pdo, $orderedIds);
    $results = [];
    $seenIds = [];

    foreach ($mlItems as $item) {
        if (!is_array($item) || !isset($item['movie_id'])) {
            continue;
        }
        $movieId = (int) $item['movie_id'];
        if (isset($seenIds[$movieId]) || !isset($summaries[$movieId])) {
            continue;
        }
        $seenIds[$movieId] = true;

        $matchPercent = isset($item['match_percent']) && is_numeric($item['match_percent'])
            ? max(0, min(100, (int) round((float) $item['match_percent'])))
            : null;
        $reason = isset($item['reason']) && is_string($item['reason']) && trim($item['reason']) !== ''
            ? trim($item['reason'])
            : null;

        $results[] = format_recommendation_payload($summaries[$movieId], $matchPercent, $reason);
        if (count($results) >= $limit) {
            return $results;
        }
    }

    // Po zmianie katalogu część wyników ML może już nie istnieć. Zachowaj kolejność ML.
    foreach (fetch_fallback_sql_recommendations($pdo, $userId, $limit) as $movie) {
        if (isset($seenIds[$movie['id']])) {
            continue;
        }
        $results[] = $movie;
        if (count($results) >= $limit) {
            break;
        }
    }

    return $results;
}

/**
 * Pobiera kolejną najlepszą rekomendację dla użytkownika (kompatybilność wsteczna).
 *
 * @return array<string, mixed>|null
 */
function fetch_next_recommendation_for_user(PDO $pdo, int $userId): ?array
{
    $items = fetch_recommendations_for_user($pdo, $userId, 5);
    return $items[0] ?? null;
}

/**
 * Zapisuje odrzucenie propozycji przez użytkownika (FR-11 KA-2).
 */
function reject_movie_for_user(PDO $pdo, int $userId, int $movieId): void
{
    $stmt = $pdo->prepare('
        INSERT IGNORE INTO user_rejected_movies (user_id, movie_id)
        VALUES (?, ?)
    ');
    $stmt->execute([$userId, $movieId]);
}

/**
 * Cofa odrzucenie pojedynczego filmu przez użytkownika.
 */
function unreject_movie_for_user(PDO $pdo, int $userId, int $movieId): bool
{
    $stmt = $pdo->prepare('DELETE FROM user_rejected_movies WHERE user_id = ? AND movie_id = ?');
    $stmt->execute([$userId, $movieId]);
    return $stmt->rowCount() > 0;
}

/**
 * Zwraca liczbę filmów odrzuconych przez użytkownika.
 */
function count_rejected_movies_for_user(PDO $pdo, int $userId): int
{
    $stmt = $pdo->prepare('SELECT COUNT(*) FROM user_rejected_movies WHERE user_id = ?');
    $stmt->execute([$userId]);
    return (int) $stmt->fetchColumn();
}

/**
 * Czyści wszystkie odrzucone propozycje użytkownika (reset puli rekomendacji).
 */
function reset_rejected_movies_for_user(PDO $pdo, int $userId): int
{
    $stmt = $pdo->prepare('DELETE FROM user_rejected_movies WHERE user_id = ?');
    $stmt->execute([$userId]);
    return $stmt->rowCount();
}

/**
 * Pobiera dane konta zalogowanego użytkownika (do widoku ustawień konta i weryfikacji hasła).
 *
 * @return array{id: int, username: string, email: string, password_hash: string, rated_movies_count: int, created_at: string}|null
 */
function fetch_user_account_info(PDO $pdo, int $userId): ?array
{
    if ($userId <= 0) {
        return null;
    }

    $stmt = $pdo->prepare('
        SELECT
            u.id,
            u.username,
            u.email,
            u.password_hash,
            (SELECT COUNT(*) FROM ratings r WHERE r.user_id = u.id) AS rated_movies_count,
            u.created_at
        FROM users u
        WHERE u.id = ?
        LIMIT 1
    ');
    $stmt->execute([$userId]);
    $row = $stmt->fetch();

    if ($row === false) {
        return null;
    }

    return [
        'id' => (int) $row['id'],
        'username' => (string) $row['username'],
        'email' => (string) $row['email'],
        'password_hash' => (string) $row['password_hash'],
        'rated_movies_count' => (int) $row['rated_movies_count'],
        'created_at' => (string) $row['created_at'],
    ];
}

/**
 * Trwale usuwa konto użytkownika oraz wszystkie powiązane rekordy
 * (oceny, odpowiedzi i gatunki ankiety, odrzucone propozycje, wektor ML) w jednej transakcji SQL.
 * Działa bezpiecznie zarówno z ON DELETE CASCADE, jak i przy jawnych usunięciach.
 */
function delete_user_account(PDO $pdo, int $userId): bool
{
    if ($userId <= 0) {
        return false;
    }

    // Sprawdź przed transakcją, czy tabele grup istnieją (bezpieczne także na starszych schematach).
    $hasGroupsTables = false;
    try {
        $wgCheck = $pdo->query("SHOW TABLES LIKE 'watch_groups'");
        $gmCheck = $pdo->query("SHOW TABLES LIKE 'group_members'");
        $hasGroupsTables = ($wgCheck !== false && $wgCheck->fetch() !== false)
            && ($gmCheck !== false && $gmCheck->fetch() !== false);
    } catch (PDOException $exception) {
        error_log('MovieMatch delete_user_account table check error: ' . $exception->getMessage());
    }

    $pdo->beginTransaction();

    try {
        if ($hasGroupsTables) {
            $groupIdsStmt = $pdo->prepare('
                SELECT DISTINCT group_id
                FROM (
                    SELECT group_id FROM group_members WHERE user_id = ?
                    UNION
                    SELECT id AS group_id FROM watch_groups WHERE created_by = ?
                ) affected_groups
                ORDER BY group_id ASC
            ');
            $groupIdsStmt->execute([$userId, $userId]);
            $affectedGroupIds = array_map('intval', $groupIdsStmt->fetchAll(PDO::FETCH_COLUMN));

            if ($affectedGroupIds !== []) {
                $lockGroupStmt = $pdo->prepare('SELECT id, created_by FROM watch_groups WHERE id = ? FOR UPDATE');
                $remainingStmt = $pdo->prepare('
                    SELECT user_id, role
                    FROM group_members
                    WHERE group_id = ? AND user_id <> ?
                    ORDER BY CASE WHEN role = \'admin\' THEN 0 ELSE 1 END, joined_at ASC, user_id ASC
                ');
                $deleteGroupStmt = $pdo->prepare('DELETE FROM watch_groups WHERE id = ?');
                $promoteAdminStmt = $pdo->prepare('
                    UPDATE group_members
                    SET role = \'admin\'
                    WHERE group_id = ? AND user_id = ?
                ');
                $transferOwnerStmt = $pdo->prepare('
                    UPDATE watch_groups
                    SET created_by = ?, state_version = state_version + 1, last_activity_at = NOW()
                    WHERE id = ?
                ');
                $touchGroupStmt = $pdo->prepare('
                    UPDATE watch_groups
                    SET state_version = state_version + 1, last_activity_at = NOW()
                    WHERE id = ?
                ');

                foreach ($affectedGroupIds as $groupId) {
                    if ($groupId <= 0) {
                        continue;
                    }

                    $lockGroupStmt->execute([$groupId]);
                    $groupRow = $lockGroupStmt->fetch();
                    if ($groupRow === false) {
                        continue;
                    }

                    $remainingStmt->execute([$groupId, $userId]);
                    $remainingMembers = $remainingStmt->fetchAll();

                    if ($remainingMembers === []) {
                        $deleteGroupStmt->execute([$groupId]);
                        continue;
                    }

                    $designatedAdminId = (int) $remainingMembers[0]['user_id'];
                    $hasRemainingAdmin = ((string) $remainingMembers[0]['role'] === 'admin');
                    if (!$hasRemainingAdmin) {
                        $promoteAdminStmt->execute([$groupId, $designatedAdminId]);
                    }

                    $wasCreator = $groupRow['created_by'] !== null && (int) $groupRow['created_by'] === $userId;
                    if ($wasCreator) {
                        $transferOwnerStmt->execute([$designatedAdminId, $groupId]);
                    } else {
                        $touchGroupStmt->execute([$groupId]);
                    }
                }
            }
        }

        $dependentTables = [
            'ratings',
            'user_onboarding_movie_responses',
            'user_onboarding_genres',
            'user_onboarding_surveys',
            'user_rejected_movies',
            'user_vectors',
        ];

        foreach ($dependentTables as $table) {
            $stmt = $pdo->prepare("DELETE FROM {$table} WHERE user_id = ?");
            $stmt->execute([$userId]);
        }

        $deleteUser = $pdo->prepare('DELETE FROM users WHERE id = ?');
        $deleteUser->execute([$userId]);
        $deleted = $deleteUser->rowCount() > 0;

        $pdo->commit();
        return $deleted;
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $exception;
    }
}

/**
 * Pobiera dostawców streamingowych dla danego filmu z tabeli movie_watch_providers.
 * Wyniki są grupowane według typu (flatrate/rent/buy) i posortowane alfabetycznie.
 * Zwraca null gdy tabela nie istnieje (przed uruchomieniem migracji 005).
 *
 * @return array{
 *     flatrate: list<array{name: string, logo: string|null}>,
 *     rent:     list<array{name: string, logo: string|null}>,
 *     buy:      list<array{name: string, logo: string|null}>
 * }|null
 */
function fetch_watch_providers(PDO $pdo, int $movieId): ?array
{
    if ($movieId <= 0) {
        return null;
    }

    // Fail-safe: sprawdź czy tabele istnieją (bezpieczne przed migracją)
    static $tableExists = null;
    if ($tableExists === null) {
        try {
            $check = $pdo->query("SELECT 1 FROM movie_watch_providers LIMIT 0");
            $tableExists = $check !== false;
        } catch (PDOException) {
            $tableExists = false;
        }
    }
    if (!$tableExists) {
        return null;
    }

    $stmt = $pdo->prepare('
        SELECT
            wp.provider_name,
            wp.logo_path,
            mwp.type
        FROM movie_watch_providers mwp
        INNER JOIN watch_providers wp ON wp.id = mwp.provider_id
        WHERE mwp.movie_id = ?
        ORDER BY mwp.type ASC, wp.provider_name ASC
    ');
    $stmt->execute([$movieId]);
    $rows = $stmt->fetchAll();

    $result = ['flatrate' => [], 'rent' => [], 'buy' => []];
    foreach ($rows as $row) {
        $type = (string) $row['type'];
        if (!array_key_exists($type, $result)) {
            continue;
        }
        $logoPath = $row['logo_path'] !== null ? trim((string) $row['logo_path']) : null;
        $result[$type][] = [
            'name' => (string) $row['provider_name'],
            'logo' => $logoPath !== null && $logoPath !== ''
                ? 'https://image.tmdb.org/t/p/original' . (str_starts_with($logoPath, '/') ? $logoPath : '/' . $logoPath)
                : null,
        ];
    }

    // Zwróć null gdy brak jakichkolwiek danych (film nie ma dostawców w PL)
    if ($result['flatrate'] === [] && $result['rent'] === [] && $result['buy'] === []) {
        return null;
    }

    return $result;
}
