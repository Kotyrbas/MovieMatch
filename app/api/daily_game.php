<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../config/auth.php';
require_once __DIR__ . '/../config/daily_game_repository.php';
require_once __DIR__ . '/../config/daily_loldle_repository.php';

start_session();
$user = current_user();
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

try {
    $pdo = get_db();

    if ($method === 'GET') {
        $action = isset($_GET['action']) && is_string($_GET['action']) ? trim($_GET['action']) : 'state';

        if ($action === 'search') {
            $query = isset($_GET['q']) && is_string($_GET['q']) ? $_GET['q'] : '';

            // Odfiltruj już zgadnięte filmy przekazane przez frontend jako exclude[]=id
            $excludeIds = [];
            if (isset($_GET['exclude']) && is_array($_GET['exclude'])) {
                foreach ($_GET['exclude'] as $rawId) {
                    if (is_string($rawId) && ctype_digit($rawId) && (int) $rawId > 0) {
                        $excludeIds[] = (int) $rawId;
                    }
                }
            }

            $movies = search_daily_game_movies($pdo, $query, 8, $excludeIds);
            json_response([
                'ok' => true,
                'movies' => $movies,
            ]);
        }

        $rawMode = isset($_GET['mode']) && is_string($_GET['mode']) ? trim($_GET['mode']) : 'context';
        $mode = $rawMode === 'loldle' ? 'loldle' : 'context';

        if ($mode === 'loldle') {
            if (!ensure_daily_loldle_tables($pdo)) {
                json_response([
                    'ok' => false,
                    'error' => tr(
                        'Tabele trybu Atrybuty (LoLdle) nie są jeszcze utworzone w bazie danych (uruchom migrację database/migrations/012_watchlist_and_daily_loldle.sql).',
                        'Attributes (LoLdle) mode database tables have not been created yet (run migration database/migrations/012_watchlist_and_daily_loldle.sql).'
                    ),
                ], 503);
            }

            $puzzle = get_or_create_daily_loldle_puzzle($pdo);
            $state = build_daily_loldle_state_payload($pdo, $puzzle, $user);
            json_response($state);
        }

        if (!daily_game_tables_ready($pdo)) {
            json_response([
                'ok' => false,
                'error' => tr(
                    'Tabele gry dziennej nie są jeszcze utworzone w bazie danych (uruchom migrację database/migrations/006_daily_game.sql).',
                    'Daily game database tables have not been created yet (run migration database/migrations/006_daily_game.sql).'
                ),
            ], 503);
        }

        $puzzle = get_or_create_daily_puzzle($pdo);
        $state = build_daily_game_state_payload($pdo, $puzzle, $user);
        $state['mode'] = 'context';
        $state['modes_status'] = fetch_daily_modes_status($pdo, $user, $puzzle['puzzle_date']);
        json_response($state);
    }

    if ($method !== 'POST') {
        json_response(['ok' => false, 'error' => tr('Metoda niedozwolona. Użyj GET lub POST.', 'Method not allowed. Use GET or POST.')], 405);
    }

    $payload = $_POST;
    $contentType = strtolower((string) ($_SERVER['CONTENT_TYPE'] ?? ''));
    if (str_contains($contentType, 'application/json')) {
        $rawBody = file_get_contents('php://input');
        $decoded = is_string($rawBody) ? json_decode($rawBody, true) : null;
        if (is_array($decoded)) {
            $payload = $decoded;
        }
    }

    $csrfToken = null;
    if (isset($payload['csrf_token']) && is_string($payload['csrf_token'])) {
        $csrfToken = $payload['csrf_token'];
    } elseif (!empty($_SERVER['HTTP_X_CSRF_TOKEN'])) {
        $csrfToken = (string) $_SERVER['HTTP_X_CSRF_TOKEN'];
    }

    if (!verify_csrf($csrfToken)) {
        json_response([
            'ok' => false,
            'error' => tr('Sesja wygasła. Odśwież stronę i spróbuj ponownie.', 'Session expired. Refresh the page and try again.'),
        ], 403);
    }

    $rawMode = isset($payload['mode']) && is_string($payload['mode']) ? trim($payload['mode']) : 'context';
    $mode = $rawMode === 'loldle' ? 'loldle' : 'context';
    $action = isset($payload['action']) && is_string($payload['action']) ? trim($payload['action']) : 'guess';

    // =========================================================================
    // TRYB 2: ATRYBUTY (LOLDLE)
    // =========================================================================
    if ($mode === 'loldle') {
        if (!ensure_daily_loldle_tables($pdo)) {
            json_response([
                'ok' => false,
                'error' => tr('Tabele trybu Atrybuty (LoLdle) nie są jeszcze utworzone w bazie danych.', 'Attributes (LoLdle) mode database tables have not been created yet.'),
            ], 503);
        }

        $puzzle = get_or_create_daily_loldle_puzzle($pdo);
        $puzzleDate = $puzzle['puzzle_date'];
        $targetMovieId = (int) $puzzle['movie_id'];

        if ($user !== null) {
            $play = fetch_or_create_user_loldle_play($pdo, $puzzleDate, (int) $user['id']);
            $existingGuesses = fetch_user_loldle_guesses_raw($pdo, $play['id']);
        } else {
            $play = get_guest_loldle_play($puzzleDate);
            $existingGuesses = $play['guesses'];
        }

        if ($action === 'give_up') {
            if ($play['status'] === 'playing') {
                if ($user !== null) {
                    mark_user_loldle_play_gave_up($pdo, $play['id']);
                } else {
                    mark_guest_loldle_play_gave_up($puzzleDate);
                }
            }
            $state = build_daily_loldle_state_payload($pdo, $puzzle, $user);
            json_response($state);
        }

        if ($play['status'] !== 'playing') {
            $state = build_daily_loldle_state_payload($pdo, $puzzle, $user);
            json_response($state);
        }

        if ($action === 'hint') {
            if ((int) $play['hints_count'] >= DAILY_LOLDLE_MAX_HINTS) {
                json_response([
                    'ok' => false,
                    'error' => tr('Wszystkie 3 podpowiedzi zostały już wykorzystane.', 'All 3 hints have already been used.'),
                ], 400);
            }

            if ($user !== null) {
                unlock_user_loldle_hint($pdo, $play['id']);
            } else {
                unlock_guest_loldle_hint($puzzleDate);
            }

            $state = build_daily_loldle_state_payload($pdo, $puzzle, $user);
            json_response($state);
        }

        if ($action !== 'guess') {
            json_response(['ok' => false, 'error' => tr('Nieznana akcja gry.', 'Unknown game action.')], 400);
        }

        $rawMovieId = $payload['movie_id'] ?? null;
        $guessMovieId = (is_int($rawMovieId) || (is_string($rawMovieId) && ctype_digit($rawMovieId)))
            ? (int) $rawMovieId
            : 0;

        if ($guessMovieId <= 0 || !movie_exists($pdo, $guessMovieId)) {
            json_response(['ok' => false, 'error' => tr('Wybierz poprawny film z listy podpowiedzi.', 'Select a valid movie from the suggestions list.')], 400);
        }

        foreach ($existingGuesses as $existing) {
            if ((int) $existing['movie_id'] === $guessMovieId) {
                $state = build_daily_loldle_state_payload($pdo, $puzzle, $user, $guessMovieId, true);
                json_response($state);
            }
        }

        if ($user !== null) {
            $recorded = record_user_loldle_guess($pdo, $play['id'], $guessMovieId, $targetMovieId);
        } else {
            $recorded = record_guest_loldle_guess($puzzleDate, $guessMovieId, $targetMovieId);
        }

        $state = build_daily_loldle_state_payload(
            $pdo,
            $puzzle,
            $user,
            (int) $recorded['movie_id'],
            (bool) $recorded['already_guessed']
        );
        json_response($state);
    }

    // =========================================================================
    // TRYB 1: KONTEKST (WEKTORY ML)
    // =========================================================================
    if (!daily_game_tables_ready($pdo)) {
        json_response([
            'ok' => false,
            'error' => tr(
                'Tabele gry dziennej nie są jeszcze utworzone w bazie danych (uruchom migrację database/migrations/006_daily_game.sql).',
                'Daily game database tables have not been created yet (run migration database/migrations/006_daily_game.sql).'
            ),
        ], 503);
    }

    $puzzle = get_or_create_daily_puzzle($pdo);
    $puzzleDate = $puzzle['puzzle_date'];
    $targetMovieId = (int) $puzzle['movie_id'];

    if ($user !== null) {
        $play = fetch_or_create_user_daily_play($pdo, $puzzleDate, (int) $user['id']);
        $existingGuesses = fetch_user_play_guesses_raw($pdo, $play['id']);
    } else {
        $play = get_guest_daily_play($puzzleDate);
        $existingGuesses = $play['guesses'];
    }

    if ($action === 'give_up') {
        if ($play['status'] === 'playing') {
            if ($user !== null) {
                mark_user_daily_play_gave_up($pdo, $play['id']);
            } else {
                mark_guest_daily_play_gave_up($puzzleDate);
            }
        }
        $state = build_daily_game_state_payload($pdo, $puzzle, $user);
        $state['mode'] = 'context';
        $state['modes_status'] = fetch_daily_modes_status($pdo, $user, $puzzleDate);
        json_response($state);
    }

    if ($play['status'] !== 'playing') {
        $state = build_daily_game_state_payload($pdo, $puzzle, $user);
        $state['mode'] = 'context';
        $state['modes_status'] = fetch_daily_modes_status($pdo, $user, $puzzleDate);
        json_response($state);
    }

    if ($action === 'hint') {
        $excludeIds = array_map(static fn(array $g): int => (int) $g['movie_id'], $existingGuesses);
        $bestRank = $play['best_rank'] !== null ? (int) $play['best_rank'] : null;

        $hint = ml_game_hint($targetMovieId, $bestRank, $excludeIds);
        if ($hint === null) {
            if (ml_last_http_status() === 404) {
                json_response([
                    'ok' => false,
                    'error' => 'Wybrany film nie jest jeszcze dostępny w indeksie gry dnia.',
                ], 422);
            }
            json_response([
                'ok' => false,
                'error' => tr(
                    'Nie udało się pobrać podpowiedzi. Sprawdź, czy mikroserwis ML działa i jest zaktualizowany.',
                    'Failed to fetch a hint. Check whether the ML service is running and up to date.'
                ),
            ], 503);
        }

        // Katalog mógł się zmienić od uruchomienia ML. Nie naliczaj niedostępnej podpowiedzi.
        if (!movie_exists($pdo, (int) $hint['movie_id'])) {
            json_response([
                'ok' => false,
                'error' => tr('Ta podpowiedź nie jest już dostępna w katalogu. Spróbuj ponownie później.', 'This hint is no longer in the catalog. Please try again later.'),
            ], 503);
        }

        if ($user !== null) {
            $recorded = record_user_daily_guess(
                $pdo,
                $play['id'],
                (int) $hint['movie_id'],
                (int) $hint['rank'],
                (float) $hint['similarity'],
                true
            );
        } else {
            $recorded = record_guest_daily_guess(
                $puzzleDate,
                (int) $hint['movie_id'],
                (int) $hint['rank'],
                (float) $hint['similarity'],
                true
            );
        }

        if (!empty($recorded['game_already_finished'])) {
            $state = build_daily_game_state_payload($pdo, $puzzle, $user);
            $state['ok'] = false;
            $state['error'] = 'Dzisiejsza rozgrywka została już zakończona.';
            $state['game_already_finished'] = true;
            json_response($state, 409);
        }

        $state = build_daily_game_state_payload(
            $pdo,
            $puzzle,
            $user,
            $recorded['guess'],
            $recorded['already_guessed']
        );
        $state['mode'] = 'context';
        $state['modes_status'] = fetch_daily_modes_status($pdo, $user, $puzzleDate);
        json_response($state);
    }

    if ($action !== 'guess') {
        json_response(['ok' => false, 'error' => tr('Nieznana akcja gry.', 'Unknown game action.')], 400);
    }

    $rawMovieId = $payload['movie_id'] ?? null;
    $guessMovieId = (is_int($rawMovieId) || (is_string($rawMovieId) && ctype_digit($rawMovieId)))
        ? (int) $rawMovieId
        : 0;

    if ($guessMovieId <= 0 || !movie_exists($pdo, $guessMovieId)) {
        json_response(['ok' => false, 'error' => tr('Wybierz poprawny film z listy podpowiedzi.', 'Select a valid movie from the suggestions list.')], 400);
    }

    foreach ($existingGuesses as $existing) {
        if ((int) $existing['movie_id'] === $guessMovieId) {
            $state = build_daily_game_state_payload($pdo, $puzzle, $user, $existing, true);
            $state['mode'] = 'context';
            $state['modes_status'] = fetch_daily_modes_status($pdo, $user, $puzzleDate);
            json_response($state);
        }
    }

    $scored = ml_game_rank($targetMovieId, $guessMovieId);
    if ($scored === null) {
        if (ml_last_http_status() === 404) {
            json_response([
                'ok' => false,
                'error' => 'Wybrany film nie jest jeszcze dostępny w indeksie gry dnia.',
            ], 422);
        }
        json_response([
            'ok' => false,
            'error' => tr(
                'Mikroserwis ML jest chwilowo niedostępny albo nie ma jeszcze endpointów gry (/ml/game/rank).',
                'The ML service is temporarily unavailable or does not yet expose the game endpoints (/ml/game/rank).'
            ),
        ], 503);
    }

    if ($user !== null) {
        $recorded = record_user_daily_guess(
            $pdo,
            $play['id'],
            $guessMovieId,
            (int) $scored['rank'],
            (float) $scored['similarity'],
            false
        );
    } else {
        $recorded = record_guest_daily_guess(
            $puzzleDate,
            $guessMovieId,
            (int) $scored['rank'],
            (float) $scored['similarity'],
            false
        );
    }

    if (!empty($recorded['game_already_finished'])) {
        $state = build_daily_game_state_payload($pdo, $puzzle, $user);
        $state['ok'] = false;
        $state['error'] = 'Dzisiejsza rozgrywka została już zakończona.';
        $state['game_already_finished'] = true;
        json_response($state, 409);
    }

    $state = build_daily_game_state_payload(
        $pdo,
        $puzzle,
        $user,
        $recorded['guess'],
        $recorded['already_guessed']
    );
    $state['mode'] = 'context';
    $state['modes_status'] = fetch_daily_modes_status($pdo, $user, $puzzleDate);
    json_response($state);
} catch (Throwable $exception) {
    error_log('MovieMatch api/daily_game.php error: ' . $exception->getMessage());
    json_response([
        'ok' => false,
        'error' => tr('Wystąpił błąd serwera podczas przetwarzania gry. Spróbuj ponownie.', 'A server error occurred while processing the game. Please try again.'),
    ], 500);
}
