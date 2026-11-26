<?php
declare(strict_types=1);

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/auth.php';

const TMDB_POSTER_BASE_URL = 'https://image.tmdb.org/t/p/w500';
const CATALOG_PAGE_SIZE = 20;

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
    $sql = "
        SELECT mg.movie_id, g.name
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
        $map[$movieId][] = (string) $row['name'];
    }

    return $map;
}

/**
 * Pobiera paginowaną stronę katalogu filmów posortowaną malejąco po liczbie głosów (vote_count DESC).
 * Dla zalogowanego użytkownika dołącza jego bieżącą ocenę z tabeli ratings.
 *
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
    int $pageSize = CATALOG_PAGE_SIZE
): array {
    $pageSize = max(1, min(50, $pageSize));
    $cleanQuery = utf8_substr(trim($query), 0, 120);
    $hasQuery = $cleanQuery !== '';
    $likePattern = '%' . escape_like($cleanQuery) . '%';

    if ($hasQuery) {
        $countStmt = $pdo->prepare('SELECT COUNT(*) FROM movies WHERE title LIKE ?');
        $countStmt->execute([$likePattern]);
    } else {
        $countStmt = $pdo->query('SELECT COUNT(*) FROM movies');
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

    $whereClause = '';
    if ($hasQuery) {
        $whereClause = 'WHERE m.title LIKE ?';
        $params[] = $likePattern;
    }

    $sql = "
        SELECT
            m.id,
            m.title,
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

    if ($userId !== null) {
        $sql = "
            SELECT
                m.id,
                m.tmdb_id,
                m.title,
                m.overview,
                m.release_year,
                $selectRuntime,
                m.poster_path,
                m.vote_average,
                m.vote_count,
                m.director,
                r.rating AS user_rating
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
                m.title,
                m.overview,
                m.release_year,
                $selectRuntime,
                m.poster_path,
                m.vote_average,
                m.vote_count,
                m.director,
                NULL AS user_rating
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

    $genresStmt = $pdo->prepare('
        SELECT g.name
        FROM movie_genres mg
        INNER JOIN genres g ON g.id = mg.genre_id
        WHERE mg.movie_id = ?
        ORDER BY g.name ASC
    ');
    $genresStmt->execute([$movieId]);
    $genres = array_map(static fn(array $item): string => (string) $item['name'], $genresStmt->fetchAll());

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

    return [
        'id' => (int) $row['id'],
        'tmdb_id' => $tmdbId,
        'title' => (string) $row['title'],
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
 * Dodaje lub aktualizuje ocenę filmu jednym zapytaniem upsert (UNIQUE user_id + movie_id).
 */
function upsert_movie_rating(PDO $pdo, int $userId, int $movieId, float $rating): float
{
    $normalized = round($rating, 1);

    $stmt = $pdo->prepare('
        INSERT INTO ratings (user_id, movie_id, rating)
        VALUES (?, ?, ?)
        ON DUPLICATE KEY UPDATE rating = VALUES(rating)
    ');
    $stmt->execute([
        $userId,
        $movieId,
        number_format($normalized, 1, '.', ''),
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
