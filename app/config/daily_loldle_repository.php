<?php
declare(strict_types=1);

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/movies_repository.php';
require_once __DIR__ . '/daily_game_repository.php';

const DAILY_LOLDLE_TARGET_POOL_SIZE = 500;
const DAILY_LOLDLE_MAX_HINTS = 3;

/**
 * Sprawdza, czy tabele trybu Atrybuty (LoLdle) istnieją w bazie (i próbuje je utworzyć, jeśli brak).
 */
function ensure_daily_loldle_tables(PDO $pdo): bool
{
    static $ready = null;
    if ($ready === true) {
        return true;
    }

    try {
        $stmt = $pdo->query("SHOW TABLES LIKE 'daily_loldle_puzzles'");
        if ($stmt !== false && $stmt->fetchColumn() !== false) {
            $ready = true;
            return true;
        }

        $pdo->exec('
            CREATE TABLE IF NOT EXISTS daily_loldle_puzzles (
                puzzle_date DATE NOT NULL PRIMARY KEY,
                puzzle_number INT UNSIGNED NOT NULL,
                movie_id INT NOT NULL,
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                UNIQUE KEY uq_dlp_number (puzzle_number),
                INDEX idx_dlp_movie (movie_id),
                CONSTRAINT fk_dlp_movie FOREIGN KEY (movie_id) REFERENCES movies(id) ON DELETE CASCADE ON UPDATE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ');

        $pdo->exec('
            CREATE TABLE IF NOT EXISTS daily_loldle_plays (
                id INT AUTO_INCREMENT PRIMARY KEY,
                puzzle_date DATE NOT NULL,
                user_id INT NOT NULL,
                status ENUM(\'playing\', \'won\', \'gave_up\') NOT NULL DEFAULT \'playing\',
                attempts_count SMALLINT UNSIGNED NOT NULL DEFAULT 0,
                hints_count SMALLINT UNSIGNED NOT NULL DEFAULT 0,
                finished_at DATETIME DEFAULT NULL,
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                UNIQUE KEY uq_dlpl_date_user (puzzle_date, user_id),
                INDEX idx_dlpl_user_status (user_id, status, puzzle_date),
                CONSTRAINT fk_dlpl_puzzle FOREIGN KEY (puzzle_date) REFERENCES daily_loldle_puzzles(puzzle_date) ON DELETE CASCADE ON UPDATE CASCADE,
                CONSTRAINT fk_dlpl_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE ON UPDATE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ');

        $pdo->exec('
            CREATE TABLE IF NOT EXISTS daily_loldle_guesses (
                id INT AUTO_INCREMENT PRIMARY KEY,
                play_id INT NOT NULL,
                movie_id INT NOT NULL,
                attempt_order SMALLINT UNSIGNED NOT NULL DEFAULT 1,
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                UNIQUE KEY uq_dlg_play_movie (play_id, movie_id),
                INDEX idx_dlg_play_order (play_id, attempt_order),
                CONSTRAINT fk_dlg_play FOREIGN KEY (play_id) REFERENCES daily_loldle_plays(id) ON DELETE CASCADE ON UPDATE CASCADE,
                CONSTRAINT fk_dlg_movie FOREIGN KEY (movie_id) REFERENCES movies(id) ON DELETE CASCADE ON UPDATE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ');

        $ready = true;
        return true;
    } catch (PDOException $exception) {
        error_log('MovieMatch ensure_daily_loldle_tables error: ' . $exception->getMessage());
        $ready = false;
        return false;
    }
}

/**
 * Pobiera lub atomowo losuje dzisiejszy tajny film dla trybu Atrybuty (LoLdle).
 * Gwarantuje inny film niż w trybie Kontekst tego samego dnia oraz bogate metadane (reżyser, gatunki, obsada).
 *
 * @return array{puzzle_date: string, puzzle_number: int, movie_id: int}
 */
function get_or_create_daily_loldle_puzzle(PDO $pdo, ?string $date = null): array
{
    $puzzleDate = $date ?? daily_game_today_date();

    $selectStmt = $pdo->prepare('
        SELECT puzzle_date, puzzle_number, movie_id
        FROM daily_loldle_puzzles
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

    // Sprawdź dzisiejszy film w trybie Kontekst, aby uniknąć tego samego hasła w obu grach
    $contextMovieId = 0;
    try {
        if (daily_game_tables_ready($pdo)) {
            $ctxStmt = $pdo->prepare('SELECT movie_id FROM daily_game_puzzles WHERE puzzle_date = ? LIMIT 1');
            $ctxStmt->execute([$puzzleDate]);
            $ctxId = $ctxStmt->fetchColumn();
            if ($ctxId !== false) {
                $contextMovieId = (int) $ctxId;
            }
        }
    } catch (PDOException) {
        $contextMovieId = 0;
    }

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
              AND director IS NOT NULL
              AND director <> \'\'
              AND EXISTS (SELECT 1 FROM movie_genres mg WHERE mg.movie_id = movies.id)
              AND EXISTS (SELECT 1 FROM movie_actors ma WHERE ma.movie_id = movies.id)
            ORDER BY COALESCE(vote_count, 0) DESC, id ASC
            LIMIT ?
        ) m
        WHERE m.id <> ?
          AND NOT EXISTS (
            SELECT 1
            FROM daily_loldle_puzzles p
            WHERE p.movie_id = m.id
              AND p.puzzle_date >= DATE_SUB(?, INTERVAL 365 DAY)
        )
    ';
    $poolStmt = $pdo->prepare($poolSql);
    $poolStmt->bindValue(1, DAILY_LOLDLE_TARGET_POOL_SIZE, PDO::PARAM_INT);
    $poolStmt->bindValue(2, $contextMovieId, PDO::PARAM_INT);
    $poolStmt->bindValue(3, $puzzleDate, PDO::PARAM_STR);
    $poolStmt->execute();
    $candidateIds = array_map('intval', $poolStmt->fetchAll(PDO::FETCH_COLUMN));

    if ($candidateIds === []) {
        $fallbackStmt = $pdo->prepare('
            SELECT id FROM movies
            WHERE id <> ?
            ORDER BY COALESCE(vote_count, 0) DESC, id ASC
            LIMIT ?
        ');
        $fallbackStmt->bindValue(1, $contextMovieId, PDO::PARAM_INT);
        $fallbackStmt->bindValue(2, DAILY_LOLDLE_TARGET_POOL_SIZE, PDO::PARAM_INT);
        $fallbackStmt->execute();
        $candidateIds = array_map('intval', $fallbackStmt->fetchAll(PDO::FETCH_COLUMN));
    }

    if ($candidateIds === []) {
        $anyId = (int) $pdo->query('SELECT id FROM movies ORDER BY COALESCE(vote_count, 0) DESC, id ASC LIMIT 1')->fetchColumn();
        if ($anyId <= 0) {
            throw new RuntimeException('Brak filmów w katalogu do wylosowania zagadki dnia.');
        }
        $candidateIds = [$anyId];
    }

    $chosenMovieId = $candidateIds[random_int(0, count($candidateIds) - 1)];

    $pdo->beginTransaction();
    try {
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

        $maxNumber = (int) $pdo->query('SELECT COALESCE(MAX(puzzle_number), 0) FROM daily_loldle_puzzles')->fetchColumn();
        $nextNumber = $maxNumber + 1;

        $insertStmt = $pdo->prepare('
            INSERT IGNORE INTO daily_loldle_puzzles (puzzle_date, puzzle_number, movie_id)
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
        throw new RuntimeException('Nie udało się odczytać wylosowanej zagadki dnia (Atrybuty).');
    }

    return [
        'puzzle_date' => (string) $final['puzzle_date'],
        'puzzle_number' => (int) $final['puzzle_number'],
        'movie_id' => (int) $final['movie_id'],
    ];
}

/**
 * Dzieli pole director (np. "Joe Russo, Anthony Russo") na czystą listę reżyserów.
 *
 * @return list<string>
 */
function parse_loldle_directors(?string $rawDirector): array
{
    if ($rawDirector === null || trim($rawDirector) === '') {
        return [];
    }

    $parts = preg_split('/\s*,\s*/u', trim($rawDirector)) ?: [];
    $unique = [];
    $result = [];
    foreach ($parts as $part) {
        $clean = trim($part);
        if ($clean === '') {
            continue;
        }
        $key = utf8_strtolower($clean);
        if (!isset($unique[$key])) {
            $unique[$key] = true;
            $result[] = $clean;
        }
    }

    return $result;
}

/**
 * Pobiera pełne atrybuty porównawcze (rok, czas, ocena, reżyserzy, gatunki PL, top 10 aktorów)
 * dla podanych identyfikatorów filmów.
 *
 * @param list<int> $movieIds
 * @return array<int, array<string, mixed>>
 */
function fetch_loldle_movie_attributes(PDO $pdo, array $movieIds): array
{
    $cleanIds = array_values(array_unique(array_filter(
        array_map('intval', $movieIds),
        static fn(int $id): bool => $id > 0
    )));
    if ($cleanIds === []) {
        return [];
    }

    $hasRuntime = movies_has_runtime_column($pdo);
    $selectRuntime = $hasRuntime ? 'runtime' : 'NULL AS runtime';
    $titleExpr = sql_movie_title_expr($pdo, '');
    $overviewExpr = sql_movie_overview_expr($pdo, '');
    $placeholders = implode(', ', array_fill(0, count($cleanIds), '?'));

    $stmt = $pdo->prepare("
        SELECT id, {$titleExpr} AS title, {$overviewExpr} AS overview, release_year, {$selectRuntime}, poster_path, vote_average, director, original_language
        FROM movies
        WHERE id IN ({$placeholders})
    ");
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
            'overview' => trim((string) ($row['overview'] ?? '')),
            'release_year' => $row['release_year'] !== null ? (int) $row['release_year'] : null,
            'runtime' => $row['runtime'] !== null && (int) $row['runtime'] > 0 ? (int) $row['runtime'] : null,
            'poster' => build_poster_url($row['poster_path'] !== null ? (string) $row['poster_path'] : null),
            'vote_average' => $row['vote_average'] !== null ? round((float) $row['vote_average'], 1) : null,
            'directors' => parse_loldle_directors($row['director'] !== null ? (string) $row['director'] : null),
            'original_language' => $row['original_language'] !== null ? strtolower(trim((string) $row['original_language'])) : null,
            'genres' => [],
            'actors' => [],
            'details_url' => 'movie.php?id=' . $id,
        ];
    }

    if ($map === []) {
        return [];
    }

    // Gatunki (przetłumaczone na polski)
    $genresByMovie = fetch_genres_for_movies($pdo, array_keys($map));
    foreach ($genresByMovie as $mid => $genres) {
        if (isset($map[$mid])) {
            $map[$mid]['genres'] = $genres;
        }
    }

    // Aktorzy (do 10 najważniejszych wg cast_order)
    $actorStmt = $pdo->prepare("
        SELECT ma.movie_id, a.name, ma.cast_order
        FROM movie_actors ma
        INNER JOIN actors a ON a.id = ma.actor_id
        WHERE ma.movie_id IN ({$placeholders})
        ORDER BY ma.movie_id ASC, ma.cast_order ASC, a.id ASC
    ");
    foreach ($cleanIds as $idx => $id) {
        $actorStmt->bindValue($idx + 1, $id, PDO::PARAM_INT);
    }
    $actorStmt->execute();

    foreach ($actorStmt->fetchAll() as $row) {
        $mid = (int) $row['movie_id'];
        if (isset($map[$mid]) && count($map[$mid]['actors']) < 10) {
            $actorName = trim((string) $row['name']);
            if ($actorName !== '' && !in_array($actorName, $map[$mid]['actors'], true)) {
                $map[$mid]['actors'][] = $actorName;
            }
        }
    }

    return $map;
}

/**
 * Porównuje zgadywany film z tajnym filmem dnia w stylu LoLdle.
 * Zwraca wynik dla każdego atrybutu: status ('correct' | 'partial' | 'wrong' | 'unknown') + kierunek strzałki.
 *
 * @param array<string, mixed> $guess
 * @param array<string, mixed> $target
 * @return array<string, mixed>
 */
function compare_loldle_movies(array $guess, array $target): array
{
    $isExact = (int) $guess['id'] === (int) $target['id'];

    // 1. Rok premiery
    $gYear = $guess['release_year'];
    $tYear = $target['release_year'];
    if ($gYear === null || $tYear === null) {
        $yearComp = [
            'display' => $gYear !== null ? (string) $gYear : '—',
            'status' => $isExact ? 'correct' : 'unknown',
            'direction' => null,
        ];
    } else {
        $diff = (int) $tYear - (int) $gYear;
        if ($diff === 0) {
            $yStatus = 'correct';
            $yDir = null;
        } else {
            $yStatus = abs($diff) <= 5 ? 'partial' : 'wrong';
            $yDir = $diff > 0 ? 'higher' : 'lower';
        }
        $yearComp = [
            'display' => (string) $gYear,
            'status' => $yStatus,
            'direction' => $yDir,
        ];
    }

    // 2. Gatunki
    $gGenres = is_array($guess['genres']) ? $guess['genres'] : [];
    $tGenres = is_array($target['genres']) ? $target['genres'] : [];
    $tGenreSet = array_flip(array_map('utf8_strtolower', $tGenres));
    $matchedGenres = [];
    foreach ($gGenres as $genre) {
        if (isset($tGenreSet[utf8_strtolower($genre)])) {
            $matchedGenres[] = $genre;
        }
    }
    if ($gGenres === [] && $tGenres === []) {
        $genreStatus = $isExact ? 'correct' : 'unknown';
    } elseif (count($matchedGenres) === count($gGenres) && count($matchedGenres) === count($tGenres) && $matchedGenres !== []) {
        $genreStatus = 'correct';
    } elseif ($matchedGenres !== []) {
        $genreStatus = 'partial';
    } else {
        $genreStatus = 'wrong';
    }
    $genresComp = [
        'values' => $gGenres,
        'matched' => $matchedGenres,
        'display' => $gGenres !== [] ? implode(', ', $gGenres) : '—',
        'status' => $isExact ? 'correct' : $genreStatus,
    ];

    // 3. Reżyser
    $gDirs = is_array($guess['directors']) ? $guess['directors'] : [];
    $tDirs = is_array($target['directors']) ? $target['directors'] : [];
    $tDirSet = array_flip(array_map('utf8_strtolower', $tDirs));
    $matchedDirs = [];
    foreach ($gDirs as $dir) {
        if (isset($tDirSet[utf8_strtolower($dir)])) {
            $matchedDirs[] = $dir;
        }
    }
    if ($gDirs === [] && $tDirs === []) {
        $dirStatus = $isExact ? 'correct' : 'unknown';
    } elseif (count($matchedDirs) === count($gDirs) && count($matchedDirs) === count($tDirs) && $matchedDirs !== []) {
        $dirStatus = 'correct';
    } elseif ($matchedDirs !== []) {
        $dirStatus = 'partial';
    } else {
        $dirStatus = 'wrong';
    }
    $directorComp = [
        'values' => $gDirs,
        'matched' => $matchedDirs,
        'display' => $gDirs !== [] ? implode(', ', $gDirs) : '—',
        'status' => $isExact ? 'correct' : $dirStatus,
    ];

    // 4. Obsada (porównujemy top 10 aktorów; wyświetlamy do 3 — wspólnych zawsze na początku!)
    $gActors = is_array($guess['actors']) ? $guess['actors'] : [];
    $tActors = is_array($target['actors']) ? $target['actors'] : [];
    $tActorSet = array_flip(array_map('utf8_strtolower', $tActors));
    $matchedActors = [];
    $unmatchedActors = [];
    foreach ($gActors as $actor) {
        if (isset($tActorSet[utf8_strtolower($actor)])) {
            $matchedActors[] = $actor;
        } else {
            $unmatchedActors[] = $actor;
        }
    }
    $displayActors = array_slice(array_merge($matchedActors, $unmatchedActors), 0, 3);
    $gTop3 = array_slice($gActors, 0, 3);
    $tTop3Set = array_flip(array_map('utf8_strtolower', array_slice($tActors, 0, 3)));
    $allTop3Match = $gTop3 !== [] && count($gTop3) === count($tTop3Set);
    if ($allTop3Match) {
        foreach ($gTop3 as $a) {
            if (!isset($tTop3Set[utf8_strtolower($a)])) {
                $allTop3Match = false;
                break;
            }
        }
    }

    if ($gActors === [] && $tActors === []) {
        $actorStatus = $isExact ? 'correct' : 'unknown';
    } elseif ($isExact || $allTop3Match || count($matchedActors) >= 3) {
        $actorStatus = 'correct';
    } elseif ($matchedActors !== []) {
        $actorStatus = 'partial';
    } else {
        $actorStatus = 'wrong';
    }
    $actorsComp = [
        'values' => $displayActors,
        'matched' => $matchedActors,
        'display' => $displayActors !== [] ? implode(', ', $displayActors) : '—',
        'status' => $isExact ? 'correct' : $actorStatus,
    ];

    // 5. Czas trwania
    $gRun = $guess['runtime'];
    $tRun = $target['runtime'];
    if ($gRun === null || $tRun === null) {
        $runtimeComp = [
            'display' => $gRun !== null ? $gRun . ' min' : '—',
            'status' => $isExact ? 'correct' : 'unknown',
            'direction' => null,
        ];
    } else {
        $rDiff = (int) $tRun - (int) $gRun;
        if ($rDiff === 0) {
            $rStatus = 'correct';
            $rDir = null;
        } else {
            $rStatus = abs($rDiff) <= 15 ? 'partial' : 'wrong';
            $rDir = $rDiff > 0 ? 'higher' : 'lower';
        }
        $runtimeComp = [
            'display' => $gRun . ' min',
            'status' => $rStatus,
            'direction' => $rDir,
        ];
    }

    // 6. Ocena TMDB
    $gRate = $guess['vote_average'];
    $tRate = $target['vote_average'];
    if ($gRate === null || $tRate === null) {
        $ratingComp = [
            'display' => $gRate !== null ? format_rating_pl((float) $gRate) : '—',
            'status' => $isExact ? 'correct' : 'unknown',
            'direction' => null,
        ];
    } else {
        $vDiff = round((float) $tRate - (float) $gRate, 1);
        if (abs($vDiff) < 0.05) {
            $vStatus = 'correct';
            $vDir = null;
        } else {
            $vStatus = abs($vDiff) <= 0.55 ? 'partial' : 'wrong';
            $vDir = $vDiff > 0 ? 'higher' : 'lower';
        }
        $ratingComp = [
            'display' => format_rating_pl((float) $gRate),
            'status' => $vStatus,
            'direction' => $vDir,
        ];
    }

    return [
        'is_exact' => $isExact,
        'year' => $yearComp,
        'genres' => $genresComp,
        'director' => $directorComp,
        'actors' => $actorsComp,
        'runtime' => $runtimeComp,
        'rating' => $ratingComp,
    ];
}

/**
 * Generuje odblokowane podpowiedzi dla trybu LoLdle (maks. 3).
 * Zwraca wyłącznie podpowiedzi do poziomu $hintsCount (anty-cheat!).
 *
 * @param array<string, mixed> $targetMovie
 * @return list<array{level: int, label: string, text: string}>
 */
function build_loldle_unlocked_hints(array $targetMovie, int $hintsCount): array
{
    $unlocked = [];
    $limit = max(0, min(DAILY_LOLDLE_MAX_HINTS, $hintsCount));
    if ($limit === 0) {
        return [];
    }

    // Podpowiedź 1: Fragment opisu (z zamazanym tytułem)
    if ($limit >= 1) {
        $overview = trim((string) ($targetMovie['overview'] ?? ''));
        $title = trim((string) ($targetMovie['title'] ?? ''));
        if ($overview !== '' && $title !== '') {
            $masked = preg_replace('/' . preg_quote($title, '/') . '/iu', tr('[TYTUŁ]', '[TITLE]'), $overview);
            if (is_string($masked)) {
                $overview = $masked;
            }
        }
        if (utf8_strlen($overview) > 220) {
            $overview = rtrim(utf8_substr($overview, 0, 217)) . '…';
        }
        $unlocked[] = [
            'level' => 1,
            'label' => tr('Podpowiedź 1 · Zarys fabuły', 'Hint 1 · Plot summary'),
            'text' => $overview !== '' ? $overview : tr('Brak opisu dla tego filmu.', 'No overview available for this movie.'),
        ];
    }

    // Podpowiedź 2: Główna obsada (top 2 aktorów)
    if ($limit >= 2) {
        $actors = is_array($targetMovie['actors']) ? array_slice($targetMovie['actors'], 0, 2) : [];
        $unlocked[] = [
            'level' => 2,
            'label' => tr('Podpowiedź 2 · Główna obsada', 'Hint 2 · Lead cast'),
            'text' => $actors !== [] ? implode(', ', $actors) : tr('Brak danych o obsadzie.', 'No cast information available.'),
        ];
    }

    // Podpowiedź 3: Reżyser + pierwsza litera tytułu i liczba słów
    if ($limit >= 3) {
        $title = trim((string) ($targetMovie['title'] ?? ''));
        $firstChar = $title !== '' ? utf8_substr($title, 0, 1) : '?';
        $words = preg_split('/\s+/u', $title, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $wordCount = count($words);
        $wordLabel = is_english()
            ? ($wordCount === 1 ? '1 word' : $wordCount . ' words')
            : ($wordCount === 1 ? '1 słowo' : ($wordCount >= 2 && $wordCount <= 4 ? $wordCount . ' słowa' : $wordCount . ' słów'));
        $dirs = is_array($targetMovie['directors']) ? $targetMovie['directors'] : [];
        $dirText = $dirs !== [] ? tr('Reżyser: ', 'Director: ') . implode(', ', $dirs) . ' · ' : '';
        $unlocked[] = [
            'level' => 3,
            'label' => tr('Podpowiedź 3 · Reżyser i tytuł', 'Hint 3 · Director & title'),
            'text' => $dirText . tr(
                'Tytuł zaczyna się na „:char” (:words).',
                'Title starts with “:char” (:words).',
                ['char' => $firstChar, 'words' => $wordLabel]
            ),
        ];
    }

    return $unlocked;
}

/**
 * Pobiera lub tworzy rekord rozgrywki trybu LoLdle dla zalogowanego użytkownika.
 *
 * @return array{id: int, status: string, attempts_count: int, hints_count: int, finished_at: ?string}
 */
function fetch_or_create_user_loldle_play(PDO $pdo, string $puzzleDate, int $userId): array
{
    $select = $pdo->prepare('
        SELECT id, status, attempts_count, hints_count, finished_at
        FROM daily_loldle_plays
        WHERE puzzle_date = ? AND user_id = ?
        LIMIT 1
    ');
    $select->execute([$puzzleDate, $userId]);
    $row = $select->fetch();

    if ($row === false) {
        $insert = $pdo->prepare('
            INSERT IGNORE INTO daily_loldle_plays (puzzle_date, user_id, status)
            VALUES (?, ?, \'playing\')
        ');
        $insert->execute([$puzzleDate, $userId]);
        $select->execute([$puzzleDate, $userId]);
        $row = $select->fetch();
    }

    if ($row === false) {
        throw new RuntimeException('Nie udało się utworzyć sesji gry (Atrybuty).');
    }

    return [
        'id' => (int) $row['id'],
        'status' => (string) $row['status'],
        'attempts_count' => (int) $row['attempts_count'],
        'hints_count' => (int) $row['hints_count'],
        'finished_at' => $row['finished_at'] !== null ? (string) $row['finished_at'] : null,
    ];
}

/**
 * Pobiera surowe strzały zalogowanego gracza w trybie LoLdle (od najnowszego).
 *
 * @return list<array{movie_id: int, attempt_order: int}>
 */
function fetch_user_loldle_guesses_raw(PDO $pdo, int $playId): array
{
    $stmt = $pdo->prepare('
        SELECT movie_id, attempt_order
        FROM daily_loldle_guesses
        WHERE play_id = ?
        ORDER BY attempt_order DESC
    ');
    $stmt->execute([$playId]);

    $guesses = [];
    foreach ($stmt->fetchAll() as $row) {
        $guesses[] = [
            'movie_id' => (int) $row['movie_id'],
            'attempt_order' => (int) $row['attempt_order'],
        ];
    }
    return $guesses;
}

/**
 * Zapisuje strzał zalogowanego użytkownika w trybie LoLdle.
 *
 * @return array{already_guessed: bool, movie_id: int, attempt_order: int}
 */
function record_user_loldle_guess(PDO $pdo, int $playId, int $movieId, int $targetMovieId): array
{
    $pdo->beginTransaction();
    try {
        $existingStmt = $pdo->prepare('
            SELECT movie_id, attempt_order
            FROM daily_loldle_guesses
            WHERE play_id = ? AND movie_id = ?
            LIMIT 1
        ');
        $existingStmt->execute([$playId, $movieId]);
        $existing = $existingStmt->fetch();
        if ($existing !== false) {
            $pdo->commit();
            return [
                'already_guessed' => true,
                'movie_id' => (int) $existing['movie_id'],
                'attempt_order' => (int) $existing['attempt_order'],
            ];
        }

        $maxOrderStmt = $pdo->prepare('SELECT COALESCE(MAX(attempt_order), 0) FROM daily_loldle_guesses WHERE play_id = ?');
        $maxOrderStmt->execute([$playId]);
        $nextOrder = ((int) $maxOrderStmt->fetchColumn()) + 1;

        $insertGuess = $pdo->prepare('
            INSERT INTO daily_loldle_guesses (play_id, movie_id, attempt_order)
            VALUES (?, ?, ?)
        ');
        $insertGuess->execute([$playId, $movieId, $nextOrder]);

        if ($movieId === $targetMovieId) {
            $updatePlay = $pdo->prepare('
                UPDATE daily_loldle_plays
                SET attempts_count = attempts_count + 1,
                    status = \'won\',
                    finished_at = NOW()
                WHERE id = ?
            ');
            $updatePlay->execute([$playId]);
        } else {
            $updatePlay = $pdo->prepare('
                UPDATE daily_loldle_plays
                SET attempts_count = attempts_count + 1
                WHERE id = ?
            ');
            $updatePlay->execute([$playId]);
        }

        $pdo->commit();
        return [
            'already_guessed' => false,
            'movie_id' => $movieId,
            'attempt_order' => $nextOrder,
        ];
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $exception;
    }
}

/**
 * Odblokowuje kolejną podpowiedź (1..3) zalogowanego gracza w trybie LoLdle.
 */
function unlock_user_loldle_hint(PDO $pdo, int $playId): void
{
    $stmt = $pdo->prepare('
        UPDATE daily_loldle_plays
        SET hints_count = LEAST(?, hints_count + 1)
        WHERE id = ? AND status = \'playing\'
    ');
    $stmt->bindValue(1, DAILY_LOLDLE_MAX_HINTS, PDO::PARAM_INT);
    $stmt->bindValue(2, $playId, PDO::PARAM_INT);
    $stmt->execute();
}

/**
 * Oznacza rozgrywkę trybu LoLdle jako poddaną.
 */
function mark_user_loldle_play_gave_up(PDO $pdo, int $playId): void
{
    $stmt = $pdo->prepare('
        UPDATE daily_loldle_plays
        SET status = \'gave_up\', finished_at = COALESCE(finished_at, NOW())
        WHERE id = ? AND status = \'playing\'
    ');
    $stmt->execute([$playId]);
}

/**
 * Statystyki zalogowanego gracza dla trybu LoLdle.
 *
 * @return array{games_played: int, games_won: int, current_streak: int, best_streak: int, avg_attempts: ?float}
 */
function fetch_user_loldle_stats(PDO $pdo, int $userId, ?string $todayDate = null): array
{
    $today = $todayDate ?? daily_game_today_date();
    $stmt = $pdo->prepare('
        SELECT puzzle_date, status, attempts_count
        FROM daily_loldle_plays
        WHERE user_id = ? AND status IN (\'won\', \'gave_up\')
        ORDER BY puzzle_date ASC
    ');
    $stmt->execute([$userId]);
    $rows = $stmt->fetchAll();

    $gamesPlayed = count($rows);
    $gamesWon = 0;
    $wonAttemptsSum = 0;
    $wonDates = [];

    foreach ($rows as $row) {
        if ((string) $row['status'] === 'won') {
            $gamesWon++;
            $wonAttemptsSum += (int) $row['attempts_count'];
            $wonDates[] = (string) $row['puzzle_date'];
        }
    }

    $bestStreak = 0;
    $running = 0;
    $prevDate = null;

    foreach ($wonDates as $dateStr) {
        $currentDt = DateTimeImmutable::createFromFormat('Y-m-d', $dateStr);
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
    if ($wonDates !== []) {
        $lastWonStr = end($wonDates);
        $todayDt = DateTimeImmutable::createFromFormat('Y-m-d', $today);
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
 * Zwraca (lub inicjalizuje) stan dzisiejszej rozgrywki Gościa w trybie LoLdle w $_SESSION.
 *
 * @return array{
 *     status: string,
 *     attempts_count: int,
 *     hints_count: int,
 *     guesses: list<array{movie_id: int, attempt_order: int}>
 * }
 */
function get_guest_loldle_play(string $puzzleDate): array
{
    start_session();
    if (!isset($_SESSION['daily_loldle']) || !is_array($_SESSION['daily_loldle'])) {
        $_SESSION['daily_loldle'] = [];
    }
    if (count($_SESSION['daily_loldle']) > 3) {
        $_SESSION['daily_loldle'] = array_slice($_SESSION['daily_loldle'], -3, null, true);
    }

    if (!isset($_SESSION['daily_loldle'][$puzzleDate]) || !is_array($_SESSION['daily_loldle'][$puzzleDate])) {
        $_SESSION['daily_loldle'][$puzzleDate] = [
            'status' => 'playing',
            'attempts_count' => 0,
            'hints_count' => 0,
            'guesses' => [],
        ];
    }

    return $_SESSION['daily_loldle'][$puzzleDate];
}

/**
 * Zapisuje strzał Gościa w trybie LoLdle w $_SESSION.
 *
 * @return array{already_guessed: bool, movie_id: int, attempt_order: int}
 */
function record_guest_loldle_guess(string $puzzleDate, int $movieId, int $targetMovieId): array
{
    $play = get_guest_loldle_play($puzzleDate);
    foreach ($play['guesses'] as $existing) {
        if ((int) $existing['movie_id'] === $movieId) {
            return [
                'already_guessed' => true,
                'movie_id' => $movieId,
                'attempt_order' => (int) $existing['attempt_order'],
            ];
        }
    }

    $nextOrder = count($play['guesses']) + 1;
    array_unshift($play['guesses'], [
        'movie_id' => $movieId,
        'attempt_order' => $nextOrder,
    ]);
    $play['attempts_count'] = ((int) $play['attempts_count']) + 1;
    if ($movieId === $targetMovieId) {
        $play['status'] = 'won';
    }

    $_SESSION['daily_loldle'][$puzzleDate] = $play;
    return [
        'already_guessed' => false,
        'movie_id' => $movieId,
        'attempt_order' => $nextOrder,
    ];
}

/**
 * Odblokowuje podpowiedź Gościa w trybie LoLdle.
 */
function unlock_guest_loldle_hint(string $puzzleDate): void
{
    $play = get_guest_loldle_play($puzzleDate);
    if ($play['status'] === 'playing') {
        $play['hints_count'] = min(DAILY_LOLDLE_MAX_HINTS, ((int) $play['hints_count']) + 1);
        $_SESSION['daily_loldle'][$puzzleDate] = $play;
    }
}

/**
 * Oznacza rozgrywkę Gościa w trybie LoLdle jako poddaną.
 */
function mark_guest_loldle_play_gave_up(string $puzzleDate): void
{
    $play = get_guest_loldle_play($puzzleDate);
    if ($play['status'] === 'playing') {
        $play['status'] = 'gave_up';
        $_SESSION['daily_loldle'][$puzzleDate] = $play;
    }
}

/**
 * Zwraca skrócony status dzisiejszych obu trybów gry ('playing' | 'won' | 'gave_up') do zakładek w UI.
 *
 * @param array{id: int, username: string}|null $user
 * @return array{context: string, loldle: string}
 */
function fetch_daily_modes_status(PDO $pdo, ?array $user, ?string $date = null): array
{
    $today = $date ?? daily_game_today_date();
    $statuses = ['context' => 'playing', 'loldle' => 'playing'];

    if ($user !== null) {
        $uid = (int) $user['id'];
        try {
            if (daily_game_tables_ready($pdo)) {
                $stmt = $pdo->prepare('SELECT status FROM daily_game_plays WHERE puzzle_date = ? AND user_id = ? LIMIT 1');
                $stmt->execute([$today, $uid]);
                $st = $stmt->fetchColumn();
                if (is_string($st)) {
                    $statuses['context'] = $st;
                }
            }
        } catch (PDOException) {
            // ignoruj
        }

        try {
            if (ensure_daily_loldle_tables($pdo)) {
                $stmt = $pdo->prepare('SELECT status FROM daily_loldle_plays WHERE puzzle_date = ? AND user_id = ? LIMIT 1');
                $stmt->execute([$today, $uid]);
                $st = $stmt->fetchColumn();
                if (is_string($st)) {
                    $statuses['loldle'] = $st;
                }
            }
        } catch (PDOException) {
            // ignoruj
        }
    } else {
        start_session();
        if (isset($_SESSION['daily_game'][$today]['status']) && is_string($_SESSION['daily_game'][$today]['status'])) {
            $statuses['context'] = $_SESSION['daily_game'][$today]['status'];
        }
        if (isset($_SESSION['daily_loldle'][$today]['status']) && is_string($_SESSION['daily_loldle'][$today]['status'])) {
            $statuses['loldle'] = $_SESSION['daily_loldle'][$today]['status'];
        }
    }

    return $statuses;
}

/**
 * Składa bezpieczny (anty-cheat) payload stanu gry dla trybu Atrybuty (LoLdle).
 *
 * @param array{puzzle_date: string, puzzle_number: int, movie_id: int} $puzzle
 * @param array{id: int, username: string}|null $user
 * @return array<string, mixed>
 */
function build_daily_loldle_state_payload(
    PDO $pdo,
    array $puzzle,
    ?array $user,
    ?int $lastGuessMovieId = null,
    bool $alreadyGuessed = false
): array {
    $puzzleDate = $puzzle['puzzle_date'];
    $targetMovieId = (int) $puzzle['movie_id'];

    if ($user !== null) {
        $play = fetch_or_create_user_loldle_play($pdo, $puzzleDate, (int) $user['id']);
        $rawGuesses = fetch_user_loldle_guesses_raw($pdo, $play['id']);
        $stats = fetch_user_loldle_stats($pdo, (int) $user['id'], $puzzleDate);
    } else {
        $play = get_guest_loldle_play($puzzleDate);
        $rawGuesses = $play['guesses'];
        $stats = null;
    }

    $movieIds = [$targetMovieId];
    foreach ($rawGuesses as $g) {
        $movieIds[] = (int) $g['movie_id'];
    }

    $attrsMap = fetch_loldle_movie_attributes($pdo, $movieIds);
    $targetAttrs = $attrsMap[$targetMovieId] ?? null;
    if ($targetAttrs === null) {
        throw new RuntimeException('Nie znaleziono danych filmu dnia (Atrybuty).');
    }

    $guesses = [];
    foreach ($rawGuesses as $raw) {
        $mid = (int) $raw['movie_id'];
        if (!isset($attrsMap[$mid])) {
            continue;
        }
        $guessAttrs = $attrsMap[$mid];
        $comparison = compare_loldle_movies($guessAttrs, $targetAttrs);

        $guesses[] = [
            'movie_id' => $mid,
            'title' => $guessAttrs['title'],
            'release_year' => $guessAttrs['release_year'],
            'poster' => $guessAttrs['poster'],
            'details_url' => $guessAttrs['details_url'],
            'attempt_order' => (int) $raw['attempt_order'],
            'is_exact' => $comparison['is_exact'],
            'comparison' => [
                'year' => $comparison['year'],
                'genres' => $comparison['genres'],
                'director' => $comparison['director'],
                'actors' => $comparison['actors'],
                'runtime' => $comparison['runtime'],
                'rating' => $comparison['rating'],
            ],
        ];
    }

    $isFinished = $play['status'] === 'won' || $play['status'] === 'gave_up';
    $unlockedHints = build_loldle_unlocked_hints($targetAttrs, (int) $play['hints_count']);

    $solution = null;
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
    }

    return [
        'ok' => true,
        'mode' => 'loldle',
        'puzzle_date' => $puzzleDate,
        'puzzle_number' => (int) $puzzle['puzzle_number'],
        'authenticated' => $user !== null,
        'status' => (string) $play['status'],
        'attempts_count' => (int) $play['attempts_count'],
        'hints_count' => (int) $play['hints_count'],
        'max_hints' => DAILY_LOLDLE_MAX_HINTS,
        'unlocked_hints' => $unlockedHints,
        'guesses' => $guesses,
        'last_guess_movie_id' => $lastGuessMovieId,
        'already_guessed' => $alreadyGuessed,
        'stats' => $stats,
        'solution' => $solution,
        'modes_status' => fetch_daily_modes_status($pdo, $user, $puzzleDate),
    ];
}
