<?php
declare(strict_types=1);

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/movies_repository.php';

/**
 * Sprawdza, czy tabela user_watchlist istnieje (i próbuje utworzyć ją automatycznie, jeśli brak).
 */
function ensure_watchlist_table(PDO $pdo): bool
{
    static $ready = null;
    if ($ready === true) {
        return true;
    }

    try {
        $stmt = $pdo->query("SHOW TABLES LIKE 'user_watchlist'");
        if ($stmt !== false && $stmt->fetchColumn() !== false) {
            $ready = true;
            return true;
        }

        $pdo->exec('
            CREATE TABLE IF NOT EXISTS user_watchlist (
                user_id INT NOT NULL,
                movie_id INT NOT NULL,
                added_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (user_id, movie_id),
                INDEX idx_watchlist_user_date (user_id, added_at),
                INDEX idx_watchlist_movie (movie_id),
                CONSTRAINT fk_watchlist_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE ON UPDATE CASCADE,
                CONSTRAINT fk_watchlist_movie FOREIGN KEY (movie_id) REFERENCES movies(id) ON DELETE CASCADE ON UPDATE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ');
        $ready = true;
        return true;
    } catch (PDOException $exception) {
        error_log('MovieMatch ensure_watchlist_table error: ' . $exception->getMessage());
        $ready = false;
        return false;
    }
}

/**
 * Sprawdza, czy dany film znajduje się na liście „Do obejrzenia” użytkownika.
 */
function is_movie_in_watchlist(PDO $pdo, int $userId, int $movieId): bool
{
    if ($userId <= 0 || $movieId <= 0 || !ensure_watchlist_table($pdo)) {
        return false;
    }

    $stmt = $pdo->prepare('SELECT 1 FROM user_watchlist WHERE user_id = ? AND movie_id = ? LIMIT 1');
    $stmt->execute([$userId, $movieId]);
    return $stmt->fetchColumn() !== false;
}

/**
 * Pobiera mapę [movie_id => true] dla filmów z listy użytkownika (opcjonalnie zawężoną do podanych ID).
 *
 * @param list<int> $movieIds
 * @return array<int, bool>
 */
function fetch_user_watchlist_movie_ids(PDO $pdo, int $userId, array $movieIds = []): array
{
    if ($userId <= 0 || !ensure_watchlist_table($pdo)) {
        return [];
    }

    if ($movieIds !== []) {
        $cleanIds = array_values(array_unique(array_filter(
            array_map('intval', $movieIds),
            static fn(int $id): bool => $id > 0
        )));
        if ($cleanIds === []) {
            return [];
        }

        $placeholders = implode(', ', array_fill(0, count($cleanIds), '?'));
        $stmt = $pdo->prepare("SELECT movie_id FROM user_watchlist WHERE user_id = ? AND movie_id IN ({$placeholders})");
        $stmt->bindValue(1, $userId, PDO::PARAM_INT);
        foreach ($cleanIds as $idx => $mid) {
            $stmt->bindValue($idx + 2, $mid, PDO::PARAM_INT);
        }
        $stmt->execute();
    } else {
        $stmt = $pdo->prepare('SELECT movie_id FROM user_watchlist WHERE user_id = ?');
        $stmt->execute([$userId]);
    }

    $map = [];
    foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $mid) {
        $map[(int) $mid] = true;
    }

    return $map;
}

/**
 * Dodaje film do watchlisty użytkownika. Zwraca true, jeśli film jest na liście.
 */
function add_movie_to_watchlist(PDO $pdo, int $userId, int $movieId): bool
{
    if ($userId <= 0 || $movieId <= 0 || !ensure_watchlist_table($pdo)) {
        return false;
    }

    $stmt = $pdo->prepare('INSERT IGNORE INTO user_watchlist (user_id, movie_id) VALUES (?, ?)');
    $stmt->execute([$userId, $movieId]);
    return true;
}

/**
 * Usuwa film z watchlisty użytkownika. Zwraca true, jeśli wpis został usunięty.
 */
function remove_movie_from_watchlist(PDO $pdo, int $userId, int $movieId): bool
{
    if ($userId <= 0 || $movieId <= 0 || !ensure_watchlist_table($pdo)) {
        return false;
    }

    $stmt = $pdo->prepare('DELETE FROM user_watchlist WHERE user_id = ? AND movie_id = ?');
    $stmt->execute([$userId, $movieId]);
    return $stmt->rowCount() > 0;
}

/**
 * Przełącza obecność filmu na watchliście użytkownika.
 * Zwraca nowy stan (true = dodano do listy, false = usunięto z listy).
 */
function toggle_movie_watchlist(PDO $pdo, int $userId, int $movieId): bool
{
    if (is_movie_in_watchlist($pdo, $userId, $movieId)) {
        remove_movie_from_watchlist($pdo, $userId, $movieId);
        return false;
    }

    add_movie_to_watchlist($pdo, $userId, $movieId);
    return true;
}

/**
 * Zwraca liczbę filmów na liście „Do obejrzenia” użytkownika.
 */
function count_user_watchlist(PDO $pdo, int $userId): int
{
    if ($userId <= 0 || !ensure_watchlist_table($pdo)) {
        return 0;
    }

    $stmt = $pdo->prepare('SELECT COUNT(*) FROM user_watchlist WHERE user_id = ?');
    $stmt->execute([$userId]);
    return (int) $stmt->fetchColumn();
}

/**
 * Zwraca nazwę kolumny daty dodania w tabeli user_watchlist ('added_at' lub 'created_at'),
 * aby kod działał poprawnie zarówno z istniejącą tabelą (added_at), jak i starszym wariantem.
 */
function watchlist_timestamp_column(PDO $pdo): string
{
    static $col = null;
    if ($col !== null) {
        return $col;
    }

    try {
        $stmt = $pdo->query("SHOW COLUMNS FROM user_watchlist LIKE 'added_at'");
        if ($stmt !== false && $stmt->fetchColumn() !== false) {
            $col = 'added_at';
            return $col;
        }
        $stmt2 = $pdo->query("SHOW COLUMNS FROM user_watchlist LIKE 'created_at'");
        if ($stmt2 !== false && $stmt2->fetchColumn() !== false) {
            $col = 'created_at';
            return $col;
        }
    } catch (PDOException) {
        // fallback poniżej
    }

    $col = 'added_at';
    return $col;
}

/**
 * Pobiera listę filmów z watchlisty użytkownika wraz z gatunkami, oceną TMDB i oceną użytkownika.
 *
 * @return list<array<string, mixed>>
 */
function fetch_user_watchlist(
    PDO $pdo,
    int $userId,
    string $sort = 'date_desc',
    bool $onlyUnrated = false,
    ?int $limit = null
): array {
    if ($userId <= 0 || !ensure_watchlist_table($pdo)) {
        return [];
    }

    $tsCol = watchlist_timestamp_column($pdo);
    $titleExpr = sql_movie_title_expr($pdo, 'm');

    $orderBy = match ($sort) {
        'date_asc' => "w.{$tsCol} ASC, m.id ASC",
        'title_asc' => "{$titleExpr} ASC, m.id ASC",
        'year_desc' => "COALESCE(m.release_year, 0) DESC, {$titleExpr} ASC",
        'rating_desc' => "COALESCE(m.vote_average, 0) DESC, COALESCE(m.vote_count, 0) DESC, {$titleExpr} ASC",
        default => "w.{$tsCol} DESC, m.id DESC",
    };

    $hasRuntimeColumn = movies_has_runtime_column($pdo);
    $selectRuntime = $hasRuntimeColumn ? 'm.runtime' : 'NULL AS runtime';
    $unratedClause = $onlyUnrated ? 'AND r.rating IS NULL' : '';
    $limitClause = ($limit !== null && $limit > 0) ? 'LIMIT ' . max(1, min(200, $limit)) : '';

    $sql = "
        SELECT
            m.id,
            {$titleExpr} AS title,
            m.release_year,
            {$selectRuntime},
            m.poster_path,
            m.vote_average,
            m.vote_count,
            m.director,
            r.rating AS user_rating,
            w.{$tsCol} AS added_at
        FROM user_watchlist w
        INNER JOIN movies m ON m.id = w.movie_id
        LEFT JOIN ratings r ON r.movie_id = m.id AND r.user_id = w.user_id
        WHERE w.user_id = ?
        {$unratedClause}
        ORDER BY {$orderBy}
        {$limitClause}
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
        $voteAvg = $row['vote_average'] !== null ? round((float) $row['vote_average'], 1) : null;
        $userRating = $row['user_rating'] !== null ? round((float) $row['user_rating'], 1) : null;

        $items[] = [
            'id' => $id,
            'title' => (string) $row['title'],
            'release_year' => $year,
            'runtime' => $runtime,
            'genres' => $genres,
            'meta' => format_movie_meta($year, $genres, $runtime),
            'poster' => build_poster_url($row['poster_path'] !== null ? (string) $row['poster_path'] : null),
            'director' => trim((string) ($row['director'] ?? '')),
            'vote_average' => $voteAvg,
            'vote_average_formatted' => $voteAvg !== null ? format_rating_pl($voteAvg) : null,
            'vote_count' => $row['vote_count'] !== null ? (int) $row['vote_count'] : 0,
            'user_rating' => $userRating,
            'added_at' => format_timestamp_iso(is_string($row['added_at']) ? $row['added_at'] : null),
        ];
    }

    return $items;
}

/**
 * Dołącza flagę 'in_watchlist' (bool) do listy filmów (każdy element musi mieć klucz 'id').
 *
 * @param list<array<string, mixed>> $movies
 * @return list<array<string, mixed>>
 */
function attach_watchlist_flags(PDO $pdo, int $userId, array $movies): array
{
    if ($movies === [] || $userId <= 0) {
        return $movies;
    }

    $ids = [];
    foreach ($movies as $m) {
        if (isset($m['id']) && is_numeric($m['id'])) {
            $ids[] = (int) $m['id'];
        }
    }

    $map = fetch_user_watchlist_movie_ids($pdo, $userId, $ids);
    foreach ($movies as &$movie) {
        $mid = isset($movie['id']) ? (int) $movie['id'] : 0;
        $movie['in_watchlist'] = isset($map[$mid]);
    }
    unset($movie);

    return $movies;
}
