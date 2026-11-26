<?php
declare(strict_types=1);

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
 * Składa linię metadanych filmu (rok · gatunki · czas trwania).
 *
 * @param list<string> $genres
 */
function format_movie_meta(?int $releaseYear, array $genres, ?int $runtime): string
{
    $parts = [];

    if ($releaseYear !== null && $releaseYear > 0) {
        $parts[] = (string) $releaseYear;
    }

    if ($genres !== []) {
        $parts[] = implode(', ', array_slice($genres, 0, 2));
    }

    if ($runtime !== null && $runtime > 0) {
        $parts[] = $runtime . ' min';
    }

    return implode(' · ', $parts);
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
    $cleanQuery = mb_substr(trim($query), 0, 120, 'UTF-8');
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
            m.runtime,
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
        $runtime = $row['runtime'] !== null ? (int) $row['runtime'] : null;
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

    if ($userId !== null) {
        $sql = '
            SELECT
                m.id,
                m.tmdb_id,
                m.title,
                m.overview,
                m.release_year,
                m.runtime,
                m.poster_path,
                m.vote_average,
                m.vote_count,
                m.director,
                r.rating AS user_rating
            FROM movies m
            LEFT JOIN ratings r ON r.movie_id = m.id AND r.user_id = ?
            WHERE m.id = ?
            LIMIT 1
        ';
        $stmt = $pdo->prepare($sql);
        $stmt->execute([$userId, $movieId]);
    } else {
        $sql = '
            SELECT
                m.id,
                m.tmdb_id,
                m.title,
                m.overview,
                m.release_year,
                m.runtime,
                m.poster_path,
                m.vote_average,
                m.vote_count,
                m.director,
                NULL AS user_rating
            FROM movies m
            WHERE m.id = ?
            LIMIT 1
        ';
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
    $runtime = $row['runtime'] !== null ? (int) $row['runtime'] : null;
    $userRating = $row['user_rating'] !== null ? round((float) $row['user_rating'], 1) : null;

    return [
        'id' => (int) $row['id'],
        'tmdb_id' => (int) $row['tmdb_id'],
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
