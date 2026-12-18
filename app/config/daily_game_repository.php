<?php
declare(strict_types=1);

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/movies_repository.php';
require_once __DIR__ . '/ml_client.php';

const DAILY_GAME_TARGET_POOL_SIZE = 500;

/**
 * Zwraca dzisiejszą datę w polskiej strefie czasowej (nowa zagadka o północy CET/CEST).
 */
function daily_game_today_date(): string
{
    $tz = new DateTimeZone('Europe/Warsaw');
    return (new DateTimeImmutable('now', $tz))->format('Y-m-d');
}

/**
 * Sprawdza, czy tabele z migracji 006_daily_game.sql istnieją w bazie.
 */
function daily_game_tables_ready(PDO $pdo): bool
{
    try {
        $stmt = $pdo->query("SHOW TABLES LIKE 'daily_game_puzzles'");
        return $stmt->fetch() !== false;
    } catch (PDOException) {
        return false;
    }
}

/**
 * Pobiera lub bezpiecznie (atomowo) losuje dzisiejszy film dnia z Top 500 najbardziej znanych tytułów.
 *
 * @return array{puzzle_date: string, puzzle_number: int, movie_id: int}
 */
function get_or_create_daily_puzzle(PDO $pdo, ?string $date = null): array
{
    $puzzleDate = $date ?? daily_game_today_date();

    $selectStmt = $pdo->prepare('
        SELECT puzzle_date, puzzle_number, movie_id
        FROM daily_game_puzzles
        WHERE puzzle_date = ?
        LIMIT 1
    ');
    $selectStmt->execute([$puzzleDate]);
    $existing = $selectStmt->fetch();
    if ($existing !== false) {
        return [
            'puzzle_date' => (string) $existing['puzzle_date'],
            'puzzle_number' => (int) $existing['puzzle_number'],
            'movie_id' => (int) $existing['movie_id'],
        ];
    }

    // Wybierz rozpoznawalne filmy z Top 500 nieużyte w ostatnich 365 dniach
    $poolSql = '
        SELECT m.id
        FROM (
            SELECT id
            FROM movies
            WHERE poster_path IS NOT NULL
              AND poster_path <> \'\'
              AND overview IS NOT NULL
              AND overview <> \'\'
              AND release_year IS NOT NULL
            ORDER BY COALESCE(vote_count, 0) DESC, id ASC
            LIMIT ?
        ) m
        WHERE NOT EXISTS (
            SELECT 1
            FROM daily_game_puzzles p
            WHERE p.movie_id = m.id
              AND p.puzzle_date >= DATE_SUB(?, INTERVAL 365 DAY)
        )
    ';
    $poolStmt = $pdo->prepare($poolSql);
    $poolStmt->bindValue(1, DAILY_GAME_TARGET_POOL_SIZE, PDO::PARAM_INT);
    $poolStmt->bindValue(2, $puzzleDate, PDO::PARAM_STR);
    $poolStmt->execute();
    $candidateIds = array_map('intval', $poolStmt->fetchAll(PDO::FETCH_COLUMN));

    if ($candidateIds === []) {
        $fallbackStmt = $pdo->prepare('
            SELECT id FROM movies
            ORDER BY COALESCE(vote_count, 0) DESC, id ASC
            LIMIT ?
        ');
        $fallbackStmt->bindValue(1, DAILY_GAME_TARGET_POOL_SIZE, PDO::PARAM_INT);
        $fallbackStmt->execute();
        $candidateIds = array_map('intval', $fallbackStmt->fetchAll(PDO::FETCH_COLUMN));
    }

    if ($candidateIds === []) {
        throw new RuntimeException('Brak filmów w katalogu do wylosowania zagadki dnia.');
    }

    $chosenMovieId = $candidateIds[random_int(0, count($candidateIds) - 1)];

    $pdo->beginTransaction();
    try {
        // Ponowne sprawdzenie pod blokadą transakcji (ochrona przed wyścigiem o północy)
        $selectStmt->execute([$puzzleDate]);
        $recheck = $selectStmt->fetch();
        if ($recheck !== false) {
            $pdo->commit();
            return [
                'puzzle_date' => (string) $recheck['puzzle_date'],
                'puzzle_number' => (int) $recheck['puzzle_number'],
                'movie_id' => (int) $recheck['movie_id'],
            ];
        }

        $maxNumber = (int) $pdo->query('SELECT COALESCE(MAX(puzzle_number), 0) FROM daily_game_puzzles')->fetchColumn();
        $nextNumber = $maxNumber + 1;

        $insertStmt = $pdo->prepare('
            INSERT IGNORE INTO daily_game_puzzles (puzzle_date, puzzle_number, movie_id)
            VALUES (?, ?, ?)
        ');
        $insertStmt->execute([$puzzleDate, $nextNumber, $chosenMovieId]);
        $pdo->commit();
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $exception;
    }

    $selectStmt->execute([$puzzleDate]);
    $final = $selectStmt->fetch();
    if ($final === false) {
        throw new RuntimeException('Nie udało się odczytać wylosowanej zagadki dnia.');
    }

    return [
        'puzzle_date' => (string) $final['puzzle_date'],
        'puzzle_number' => (int) $final['puzzle_number'],
        'movie_id' => (int) $final['movie_id'],
    ];
}

/**
 * Szybka wyszukiwarka filmów do pola zgadywania (priorytet na dopasowanie od początku tytułu i popularność).
 * Uwzględnia warianty z/bez angielskiego rodzajnika (The/A/An): "Batman" znajdzie "The Batman" i odwrotnie.
 *
 * @param list<int> $excludeIds Identyfikatory filmów do pominięcia (np. już zgadnięte).
 * @return list<array{id: int, title: string, release_year: ?int, poster: ?string}>
 */
function search_daily_game_movies(PDO $pdo, string $query, int $limit = 8, array $excludeIds = []): array
{
    $clean = utf8_substr(trim($query), 0, 120);
    if ($clean === '') {
        return [];
    }

    $limit = max(1, min(15, $limit));
    // build_title_like_patterns() dostarczone przez movies_repository.php
    $containsPatterns = build_title_like_patterns($clean);

    // Wzorce prefix do sortowania (priorytet dla dopasowania od początku)
    $prefixPatterns = [];
    foreach ($containsPatterns as $p) {
        // zamień '%...%' → '...%' (usuń wiodący %)
        $prefixPatterns[] = ltrim($p, '%');
    }

    $searchCols = sql_movie_title_search_columns($pdo, '');
    $titleExpr = sql_movie_title_expr($pdo, '');
    $altTitleExpr = sql_movie_alt_title_expr($pdo, '');

    $containsClauses = [];
    $containsParams = [];
    foreach ($searchCols as $col) {
        foreach ($containsPatterns as $p) {
            $containsClauses[] = "{$col} LIKE ?";
            $containsParams[] = $p;
        }
    }
    $containsOr = implode(' OR ', $containsClauses);

    $prefixClauses = [];
    $prefixParams = [];
    foreach ($searchCols as $col) {
        foreach ($prefixPatterns as $p) {
            $prefixClauses[] = "{$col} LIKE ?";
            $prefixParams[] = $p;
        }
    }
    $prefixOr = implode(' OR ', $prefixClauses);

    // Wykluczenie już zgadniętych
    $excludeClause = '';
    $cleanExclude = array_values(array_filter(array_map('intval', $excludeIds), static fn(int $id): bool => $id > 0));
    if ($cleanExclude !== []) {
        $excludePlaceholders = implode(', ', array_fill(0, count($cleanExclude), '?'));
        $excludeClause = "AND id NOT IN ($excludePlaceholders)";
    }

    $sql = "
        SELECT id, {$titleExpr} AS title, {$altTitleExpr} AS alt_title, release_year, poster_path
        FROM movies
        WHERE ($containsOr)
        $excludeClause
        ORDER BY
            CASE WHEN ($prefixOr) THEN 0 ELSE 1 END ASC,
            COALESCE(vote_count, 0) DESC,
            id ASC
        LIMIT ?
    ";

    $stmt = $pdo->prepare($sql);
    $paramIndex = 1;

    foreach ($containsParams as $p) {
        $stmt->bindValue($paramIndex++, $p, PDO::PARAM_STR);
    }
    foreach ($cleanExclude as $exId) {
        $stmt->bindValue($paramIndex++, $exId, PDO::PARAM_INT);
    }
    foreach ($prefixParams as $p) {
        $stmt->bindValue($paramIndex++, $p, PDO::PARAM_STR);
    }

    $stmt->bindValue($paramIndex, $limit, PDO::PARAM_INT);
    $stmt->execute();

    $movies = [];
    foreach ($stmt->fetchAll() as $row) {
        $mainTitle = (string) $row['title'];
        $altRaw = isset($row['alt_title']) && is_string($row['alt_title']) ? trim($row['alt_title']) : '';
        $alt = ($altRaw !== '' && strcasecmp($altRaw, $mainTitle) !== 0) ? $altRaw : null;
        $movies[] = [
            'id' => (int) $row['id'],
            'title' => $mainTitle,
            'alt_title' => $alt,
            'release_year' => $row['release_year'] !== null ? (int) $row['release_year'] : null,
            'poster' => build_poster_url($row['poster_path'] !== null ? (string) $row['poster_path'] : null),
        ];
    }

    return $movies;
}

/**
 * Pobiera podstawowe dane wizualne (tytuł, rok, plakat) dla zestawu ID filmów jednym zapytaniem.
 *
 * @param list<int> $movieIds
 * @return array<int, array{id: int, title: string, release_year: ?int, poster: ?string, details_url: string}>
 */
function fetch_daily_game_movie_cards(PDO $pdo, array $movieIds): array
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

    $placeholders = implode(', ', array_fill(0, count($cleanIds), '?'));
    $titleExpr = sql_movie_title_expr($pdo, '');
    $stmt = $pdo->prepare("SELECT id, {$titleExpr} AS title, release_year, poster_path FROM movies WHERE id IN ($placeholders)");
    foreach ($cleanIds as $idx => $id) {
        $stmt->bindValue($idx + 1, $id, PDO::PARAM_INT);
    }
    $stmt->execute();

    $map = [];
    foreach ($stmt->fetchAll() as $row) {
        $id = (int) $row['id'];
        $map[$id] = [
            'id' => $id,
            'title' => (string) $row['title'],
            'release_year' => $row['release_year'] !== null ? (int) $row['release_year'] : null,
            'poster' => build_poster_url($row['poster_path'] !== null ? (string) $row['poster_path'] : null),
            'details_url' => 'movie.php?id=' . $id,
        ];
    }

    return $map;
}

/**
 * Pobiera lub tworzy rekord rozgrywki zalogowanego użytkownika dla danej daty.
 *
 * @return array{id: int, status: string, attempts_count: int, hints_count: int, best_rank: ?int, finished_at: ?string}
 */
function fetch_or_create_user_daily_play(PDO $pdo, string $puzzleDate, int $userId): array
{
    $select = $pdo->prepare('
        SELECT id, status, attempts_count, hints_count, best_rank, finished_at
        FROM daily_game_plays
        WHERE puzzle_date = ? AND user_id = ?
        LIMIT 1
    ');
    $select->execute([$puzzleDate, $userId]);
    $row = $select->fetch();

    if ($row === false) {
        $insert = $pdo->prepare('
            INSERT IGNORE INTO daily_game_plays (puzzle_date, user_id, status)
            VALUES (?, ?, \'playing\')
        ');
        $insert->execute([$puzzleDate, $userId]);
        $select->execute([$puzzleDate, $userId]);
        $row = $select->fetch();
    }

    if ($row === false) {
        throw new RuntimeException('Nie udało się utworzyć sesji gry dziennej.');
    }

    return [
        'id' => (int) $row['id'],
        'status' => (string) $row['status'],
        'attempts_count' => (int) $row['attempts_count'],
        'hints_count' => (int) $row['hints_count'],
        'best_rank' => $row['best_rank'] !== null ? (int) $row['best_rank'] : null,
        'finished_at' => $row['finished_at'] !== null ? (string) $row['finished_at'] : null,
    ];
}

/**
 * Pobiera surowe próby z tabeli daily_game_guesses dla rozgrywki zalogowanego użytkownika.
 *
 * @return list<array{movie_id: int, rank: int, similarity: float, is_hint: bool, attempt_order: int}>
 */
function fetch_user_play_guesses_raw(PDO $pdo, int $playId): array
{
    $stmt = $pdo->prepare('
        SELECT movie_id, rank_position, similarity_score, is_hint, attempt_order
        FROM daily_game_guesses
        WHERE play_id = ?
        ORDER BY rank_position ASC, attempt_order ASC
    ');
    $stmt->execute([$playId]);

    $guesses = [];
    foreach ($stmt->fetchAll() as $row) {
        $guesses[] = [
            'movie_id' => (int) $row['movie_id'],
            'rank' => (int) $row['rank_position'],
            'similarity' => round((float) $row['similarity_score'], 4),
            'is_hint' => (int) $row['is_hint'] === 1,
            'attempt_order' => (int) $row['attempt_order'],
        ];
    }

    return $guesses;
}

/**
 * Zapisuje próbę / podpowiedź zalogowanego użytkownika w jednej transakcji SQL.
 *
 * @return array{
 *     already_guessed: bool,
 *     game_already_finished: bool,
 *     guess: ?array{movie_id: int, rank: int, similarity: float, is_hint: bool, attempt_order: int}
 * }
 */
function record_user_daily_guess(
    PDO $pdo,
    int $playId,
    int $movieId,
    int $rank,
    float $similarity,
    bool $isHint
): array {
    $pdo->beginTransaction();
    try {
        $lockStmt = $pdo->prepare('
            SELECT status, attempts_count, hints_count
            FROM daily_game_plays
            WHERE id = ?
            FOR UPDATE
        ');
        $lockStmt->execute([$playId]);
        $playRow = $lockStmt->fetch();
        if ($playRow === false || (string) $playRow['status'] !== 'playing') {
            $pdo->rollBack();
            return [
                'already_guessed' => false,
                'game_already_finished' => true,
                'guess' => null,
            ];
        }

        $existingStmt = $pdo->prepare('
            SELECT movie_id, rank_position, similarity_score, is_hint, attempt_order
            FROM daily_game_guesses
            WHERE play_id = ? AND movie_id = ?
            LIMIT 1
        ');
        $existingStmt->execute([$playId, $movieId]);
        $existing = $existingStmt->fetch();
        if ($existing !== false) {
            $pdo->commit();
            return [
                'already_guessed' => true,
                'game_already_finished' => false,
                'guess' => [
                    'movie_id' => (int) $existing['movie_id'],
                    'rank' => (int) $existing['rank_position'],
                    'similarity' => round((float) $existing['similarity_score'], 4),
                    'is_hint' => (int) $existing['is_hint'] === 1,
                    'attempt_order' => (int) $existing['attempt_order'],
                ],
            ];
        }

        $maxOrderStmt = $pdo->prepare('SELECT COALESCE(MAX(attempt_order), 0) FROM daily_game_guesses WHERE play_id = ?');
        $maxOrderStmt->execute([$playId]);
        $nextOrder = ((int) $maxOrderStmt->fetchColumn()) + 1;

        $insertGuess = $pdo->prepare('
            INSERT IGNORE INTO daily_game_guesses (play_id, movie_id, rank_position, similarity_score, is_hint, attempt_order)
            VALUES (?, ?, ?, ?, ?, ?)
        ');
        $insertGuess->bindValue(1, $playId, PDO::PARAM_INT);
        $insertGuess->bindValue(2, $movieId, PDO::PARAM_INT);
        $insertGuess->bindValue(3, $rank, PDO::PARAM_INT);
        $insertGuess->bindValue(4, $similarity);
        $insertGuess->bindValue(5, $isHint ? 1 : 0, PDO::PARAM_INT);
        $insertGuess->bindValue(6, $nextOrder, PDO::PARAM_INT);
        $insertGuess->execute();

        if ($insertGuess->rowCount() === 0) {
            $existingStmt->execute([$playId, $movieId]);
            $concurrentExisting = $existingStmt->fetch();
            $pdo->commit();
            return [
                'already_guessed' => true,
                'game_already_finished' => false,
                'guess' => $concurrentExisting !== false ? [
                    'movie_id' => (int) $concurrentExisting['movie_id'],
                    'rank' => (int) $concurrentExisting['rank_position'],
                    'similarity' => round((float) $concurrentExisting['similarity_score'], 4),
                    'is_hint' => (int) $concurrentExisting['is_hint'] === 1,
                    'attempt_order' => (int) $concurrentExisting['attempt_order'],
                ] : [
                    'movie_id' => $movieId,
                    'rank' => $rank,
                    'similarity' => round($similarity, 4),
                    'is_hint' => $isHint,
                    'attempt_order' => $nextOrder,
                ],
            ];
        }

        $isWon = !$isHint && $rank === 1;
        if ($isWon) {
            $updatePlay = $pdo->prepare('
                UPDATE daily_game_plays
                SET attempts_count = attempts_count + 1,
                    best_rank = 1,
                    status = \'won\',
                    finished_at = NOW()
                WHERE id = ? AND status = \'playing\'
            ');
            $updatePlay->execute([$playId]);
        } elseif ($isHint) {
            $updatePlay = $pdo->prepare('
                UPDATE daily_game_plays
                SET hints_count = hints_count + 1,
                    best_rank = CASE
                        WHEN best_rank IS NULL OR ? < best_rank THEN ?
                        ELSE best_rank
                    END
                WHERE id = ? AND status = \'playing\'
            ');
            $updatePlay->execute([$rank, $rank, $playId]);
        } else {
            $updatePlay = $pdo->prepare('
                UPDATE daily_game_plays
                SET attempts_count = attempts_count + 1,
                    best_rank = CASE
                        WHEN best_rank IS NULL OR ? < best_rank THEN ?
                        ELSE best_rank
                    END
                WHERE id = ? AND status = \'playing\'
            ');
            $updatePlay->execute([$rank, $rank, $playId]);
        }

        $pdo->commit();
        return [
            'already_guessed' => false,
            'game_already_finished' => false,
            'guess' => [
                'movie_id' => $movieId,
                'rank' => $rank,
                'similarity' => round($similarity, 4),
                'is_hint' => $isHint,
                'attempt_order' => $nextOrder,
            ],
        ];
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $exception;
    }
}

/**
 * Oznacza rozgrywkę zalogowanego użytkownika jako poddaną (odkrywa hasło dnia).
 */
function mark_user_daily_play_gave_up(PDO $pdo, int $playId): void
{
    $stmt = $pdo->prepare('
        UPDATE daily_game_plays
        SET status = \'gave_up\', finished_at = COALESCE(finished_at, NOW())
        WHERE id = ? AND status = \'playing\'
    ');
    $stmt->execute([$playId]);
}

/**
 * Zwraca statystyki gracza (liczba gier, wygrane, aktualna passa, najlepsza passa, średnia liczba prób).
 *
 * @return array{games_played: int, games_won: int, current_streak: int, best_streak: int, avg_attempts: ?float}
 */
function fetch_user_daily_game_stats(PDO $pdo, int $userId, ?string $todayDate = null): array
{
    $today = $todayDate ?? daily_game_today_date();
    $tz = new DateTimeZone('Europe/Warsaw');
    $stmt = $pdo->prepare('
        SELECT puzzle_date, status, attempts_count
        FROM daily_game_plays
        WHERE user_id = ? AND status IN (\'won\', \'gave_up\')
        ORDER BY puzzle_date ASC
    ');
    $stmt->execute([$userId]);
    $rows = $stmt->fetchAll();

    $gamesPlayed = count($rows);
    $gamesWon = 0;
    $wonAttemptsSum = 0;
    $wonDates = [];
    $gaveUpToday = false;

    foreach ($rows as $row) {
        $rowDate = (string) $row['puzzle_date'];
        $rowStatus = (string) $row['status'];
        if ($rowStatus === 'won') {
            $gamesWon++;
            $wonAttemptsSum += (int) $row['attempts_count'];
            $wonDates[] = $rowDate;
        } elseif ($rowDate === $today && $rowStatus === 'gave_up') {
            $gaveUpToday = true;
        }
    }

    // Wylicz najlepszą i aktualną passę kolejnych dni
    $bestStreak = 0;
    $running = 0;
    $prevDate = null;

    foreach ($wonDates as $dateStr) {
        $currentDt = DateTimeImmutable::createFromFormat('!Y-m-d', $dateStr, $tz);
        if ($currentDt === false) {
            continue;
        }
        if ($prevDate !== null && $prevDate->modify('+1 day')->format('Y-m-d') === $dateStr) {
            $running++;
        } else {
            $running = 1;
        }
        if ($running > $bestStreak) {
            $bestStreak = $running;
        }
        $prevDate = $currentDt;
    }

    $currentStreak = 0;
    if ($wonDates !== [] && !$gaveUpToday) {
        $lastWonStr = end($wonDates);
        $todayDt = DateTimeImmutable::createFromFormat('!Y-m-d', $today, $tz);
        $yesterdayStr = $todayDt !== false ? $todayDt->modify('-1 day')->format('Y-m-d') : '';
        if ($lastWonStr === $today || $lastWonStr === $yesterdayStr) {
            $currentStreak = $running;
        }
    }

    return [
        'games_played' => $gamesPlayed,
        'games_won' => $gamesWon,
        'current_streak' => $currentStreak,
        'best_streak' => $bestStreak,
        'avg_attempts' => $gamesWon > 0 ? round($wonAttemptsSum / $gamesWon, 1) : null,
    ];
}

/**
 * Zwraca (lub inicjalizuje) stan dzisiejszej rozgrywki Gościa w $_SESSION.
 *
 * @return array{
 *     status: string,
 *     attempts_count: int,
 *     hints_count: int,
 *     best_rank: ?int,
 *     guesses: list<array{movie_id: int, rank: int, similarity: float, is_hint: bool, attempt_order: int}>
 * }
 */
function get_guest_daily_play(string $puzzleDate): array
{
    start_session();
    if (!isset($_SESSION['daily_game']) || !is_array($_SESSION['daily_game'])) {
        $_SESSION['daily_game'] = [];
    }

    // Trzymaj w sesji tylko ostatnie 3 dni, aby nie rozdmuchiwać sesji
    if (count($_SESSION['daily_game']) > 3) {
        $_SESSION['daily_game'] = array_slice($_SESSION['daily_game'], -3, null, true);
    }

    if (!isset($_SESSION['daily_game'][$puzzleDate]) || !is_array($_SESSION['daily_game'][$puzzleDate])) {
        $_SESSION['daily_game'][$puzzleDate] = [
            'status' => 'playing',
            'attempts_count' => 0,
            'hints_count' => 0,
            'best_rank' => null,
            'guesses' => [],
        ];
    }

    return $_SESSION['daily_game'][$puzzleDate];
}

/**
 * Zapisuje próbę / podpowiedź Gościa w $_SESSION.
 *
 * @return array{
 *     already_guessed: bool,
 *     game_already_finished: bool,
 *     guess: ?array{movie_id: int, rank: int, similarity: float, is_hint: bool, attempt_order: int}
 * }
 */
function record_guest_daily_guess(
    string $puzzleDate,
    int $movieId,
    int $rank,
    float $similarity,
    bool $isHint
): array {
    $play = get_guest_daily_play($puzzleDate);
    if ($play['status'] !== 'playing') {
        return ['already_guessed' => false, 'game_already_finished' => true, 'guess' => null];
    }

    foreach ($play['guesses'] as $existing) {
        if ((int) $existing['movie_id'] === $movieId) {
            return ['already_guessed' => true, 'game_already_finished' => false, 'guess' => $existing];
        }
    }

    $nextOrder = count($play['guesses']) + 1;
    $guess = [
        'movie_id' => $movieId,
        'rank' => $rank,
        'similarity' => round($similarity, 4),
        'is_hint' => $isHint,
        'attempt_order' => $nextOrder,
    ];
    $play['guesses'][] = $guess;

    if ($isHint) {
        $play['hints_count'] = ((int) $play['hints_count']) + 1;
    } else {
        $play['attempts_count'] = ((int) $play['attempts_count']) + 1;
    }

    if ($play['best_rank'] === null || $rank < (int) $play['best_rank']) {
        $play['best_rank'] = $rank;
    }
    if (!$isHint && $rank === 1) {
        $play['status'] = 'won';
    }

    usort($play['guesses'], static function (array $a, array $b): int {
        if ($a['rank'] !== $b['rank']) {
            return $a['rank'] <=> $b['rank'];
        }
        return $a['attempt_order'] <=> $b['attempt_order'];
    });

    $_SESSION['daily_game'][$puzzleDate] = $play;
    return ['already_guessed' => false, 'game_already_finished' => false, 'guess' => $guess];
}

/**
 * Oznacza rozgrywkę Gościa jako poddaną.
 */
function mark_guest_daily_play_gave_up(string $puzzleDate): void
{
    $play = get_guest_daily_play($puzzleDate);
    if ($play['status'] === 'playing') {
        $play['status'] = 'gave_up';
        $_SESSION['daily_game'][$puzzleDate] = $play;
    }
}

/**
 * Składa bezpieczny (anty-cheat) payload stanu gry do wysłania jako JSON do przeglądarki.
 * Dane filmu docelowego (solution) i closest_movies są dołączane WYŁĄCZNIE po wygranej lub poddaniu.
 *
 * @param array{puzzle_date: string, puzzle_number: int, movie_id: int} $puzzle
 * @param array{id: int, username: string}|null $user
 * @param array{movie_id: int, rank: int, similarity: float, is_hint: bool, attempt_order: int}|null $lastGuessRaw
 * @return array<string, mixed>
 */
function build_daily_game_state_payload(
    PDO $pdo,
    array $puzzle,
    ?array $user,
    ?array $lastGuessRaw = null,
    bool $alreadyGuessed = false
): array {
    $puzzleDate = $puzzle['puzzle_date'];
    $targetMovieId = (int) $puzzle['movie_id'];

    if ($user !== null) {
        $play = fetch_or_create_user_daily_play($pdo, $puzzleDate, (int) $user['id']);
        $rawGuesses = fetch_user_play_guesses_raw($pdo, $play['id']);
        $stats = fetch_user_daily_game_stats($pdo, (int) $user['id'], $puzzleDate);
    } else {
        $play = get_guest_daily_play($puzzleDate);
        $rawGuesses = $play['guesses'];
        $stats = null;
    }

    $mlHealth = ml_health();
    $totalMovies = is_array($mlHealth) && isset($mlHealth['movies_loaded'])
        ? (int) $mlHealth['movies_loaded']
        : 8243;
    $mlAvailable = $mlHealth !== null;

    $guessMovieIds = array_map(static fn(array $g): int => (int) $g['movie_id'], $rawGuesses);
    if ($lastGuessRaw !== null) {
        $guessMovieIds[] = (int) $lastGuessRaw['movie_id'];
    }

    $isFinished = $play['status'] === 'won' || $play['status'] === 'gave_up';
    $closestRaw = $isFinished ? (ml_game_closest($targetMovieId, 10) ?? []) : [];
    foreach ($closestRaw as $c) {
        $guessMovieIds[] = (int) $c['movie_id'];
    }

    $cardsMap = fetch_daily_game_movie_cards($pdo, $guessMovieIds);

    $formatGuess = static function (array $raw) use ($cardsMap): array {
        $mid = (int) $raw['movie_id'];
        $card = $cardsMap[$mid] ?? [
            'id' => $mid,
            'title' => tr('Film niedostępny', 'Movie unavailable'),
            'release_year' => null,
            'poster' => null,
            'details_url' => null,
        ];
        return [
            'movie_id' => $mid,
            'title' => $card['title'],
            'release_year' => $card['release_year'],
            'poster' => $card['poster'],
            'details_url' => $card['details_url'],
            'rank' => (int) $raw['rank'],
            'similarity' => round((float) $raw['similarity'], 4),
            'match_percent' => (int) round(((float) $raw['similarity']) * 100.0),
            'is_hint' => (bool) $raw['is_hint'],
            'attempt_order' => (int) $raw['attempt_order'],
        ];
    };

    $guesses = array_map($formatGuess, $rawGuesses);
    $lastGuess = $lastGuessRaw !== null ? $formatGuess($lastGuessRaw) : null;

    $solution = null;
    $closestMovies = [];
    if ($isFinished) {
        $details = fetch_movie_details($pdo, $targetMovieId, $user !== null ? (int) $user['id'] : null);
        if ($details !== null) {
            $solution = [
                'id' => (int) $details['id'],
                'title' => (string) $details['title'],
                'release_year' => $details['release_year'],
                'meta' => (string) $details['meta'],
                'overview' => (string) $details['overview'],
                'director' => (string) $details['director'],
                'poster' => $details['poster'],
                'details_url' => 'movie.php?id=' . (int) $details['id'],
            ];
        }

        foreach ($closestRaw as $c) {
            $mid = (int) $c['movie_id'];
            if (!isset($cardsMap[$mid])) {
                continue;
            }
            $card = $cardsMap[$mid];
            $closestMovies[] = [
                'movie_id' => $mid,
                'title' => $card['title'],
                'release_year' => $card['release_year'],
                'poster' => $card['poster'],
                'details_url' => $card['details_url'],
                'rank' => (int) $c['rank'],
                'similarity' => (float) $c['similarity'],
                'match_percent' => (int) $c['match_percent'],
            ];
        }
    }

    return [
        'ok' => true,
        'puzzle_date' => $puzzleDate,
        'puzzle_number' => (int) $puzzle['puzzle_number'],
        'total_movies' => $totalMovies,
        'ml_available' => $mlAvailable,
        'authenticated' => $user !== null,
        'status' => (string) $play['status'],
        'attempts_count' => (int) $play['attempts_count'],
        'hints_count' => (int) $play['hints_count'],
        'best_rank' => $play['best_rank'],
        'guesses' => $guesses,
        'last_guess' => $lastGuess,
        'already_guessed' => $alreadyGuessed,
        'stats' => $stats,
        'solution' => $solution,
        'closest_movies' => $closestMovies,
    ];
}
