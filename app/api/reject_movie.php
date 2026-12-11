<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../config/auth.php';
require_once __DIR__ . '/../config/movies_repository.php';
require_once __DIR__ . '/../config/watchlist_repository.php';
require_once __DIR__ . '/../config/ml_client.php';

start_session();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    json_response(['ok' => false, 'error' => 'Metoda niedozwolona. Użyj żądania POST.'], 405);
}

$user = require_login('index.php', true, 'Zaloguj się, aby zarządzać propozycjami.');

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
        'error' => 'Sesja formularza wygasła. Odśwież stronę i spróbuj ponownie.',
    ], 403);
}

$action = isset($payload['action']) && is_string($payload['action']) ? trim($payload['action']) : 'reject';
$rawLimit = $payload['limit'] ?? 48;
$limit = (is_int($rawLimit) || (is_string($rawLimit) && ctype_digit($rawLimit)))
    ? max(1, min(50, (int) $rawLimit))
    : 48;

try {
    $pdo = get_db();

    if ($action === 'reset') {
        $removedCount = reset_rejected_movies_for_user($pdo, $user['id']);
        $recommendations = [];

        try {
            $recommendations = fetch_recommendations_for_user($pdo, $user['id'], $limit);
            $recommendations = attach_watchlist_flags($pdo, $user['id'], $recommendations);
        } catch (PDOException $nextException) {
            error_log('MovieMatch api/reject_movie.php next after reset error: ' . $nextException->getMessage());
        }

        json_response([
            'ok' => true,
            'action' => 'reset',
            'removed_count' => $removedCount,
            'rejected_count' => 0,
            'recommendations' => $recommendations,
            'recommendation' => $recommendations[0] ?? null,
        ]);
    }

    $rawMovieId = $payload['movie_id'] ?? null;
    $movieId = (is_int($rawMovieId) || (is_string($rawMovieId) && ctype_digit($rawMovieId))) ? (int) $rawMovieId : 0;

    if ($movieId <= 0) {
        json_response([
            'ok' => false,
            'error' => 'Nieprawidłowy identyfikator filmu.',
        ], 400);
    }

    if ($action === 'unreject') {
        unreject_movie_for_user($pdo, $user['id'], $movieId);
        $recommendations = [];
        $rejectedCount = 0;

        try {
            $recommendations = fetch_recommendations_for_user($pdo, $user['id'], $limit);
            $recommendations = attach_watchlist_flags($pdo, $user['id'], $recommendations);
            $rejectedCount = count_rejected_movies_for_user($pdo, $user['id']);
        } catch (PDOException $nextException) {
            error_log('MovieMatch api/reject_movie.php next after unreject error: ' . $nextException->getMessage());
        }

        json_response([
            'ok' => true,
            'action' => 'unreject',
            'restored_movie_id' => $movieId,
            'rejected_count' => $rejectedCount,
            'recommendations' => $recommendations,
            'recommendation' => $recommendations[0] ?? null,
        ]);
    }

    if (!movie_exists($pdo, $movieId)) {
        json_response([
            'ok' => false,
            'error' => 'Wybrany film nie istnieje w bazie.',
        ], 404);
    }

    reject_movie_for_user($pdo, $user['id'], $movieId);

    $recommendations = [];
    $rejectedCount = 0;
    try {
        $recommendations = fetch_recommendations_for_user($pdo, $user['id'], $limit);
        $recommendations = attach_watchlist_flags($pdo, $user['id'], $recommendations);
        $rejectedCount = count_rejected_movies_for_user($pdo, $user['id']);
    } catch (PDOException $nextException) {
        error_log('MovieMatch api/reject_movie.php next after reject error: ' . $nextException->getMessage());
    }

    json_response([
        'ok' => true,
        'action' => 'reject',
        'rejected_movie_id' => $movieId,
        'rejected_count' => $rejectedCount,
        'recommendations' => $recommendations,
        'recommendation' => $recommendations[0] ?? null,
    ]);
} catch (PDOException $exception) {
    error_log('MovieMatch api/reject_movie.php DB error: ' . $exception->getMessage());
    json_response([
        'ok' => false,
        'error' => 'Nie udało się zapisać zmiany. Spróbuj ponownie.',
    ], 500);
}
