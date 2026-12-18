<?php
declare(strict_types=1);

require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/config/auth.php';
require_once __DIR__ . '/config/movies_repository.php';
require_once __DIR__ . '/config/ml_client.php';

start_session();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    if (wants_json()) {
        json_response(['ok' => false, 'error' => 'Metoda niedozwolona. Użyj żądania POST.'], 405);
    }
    header('Location: ranking.php');
    exit;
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

$rawReturnUrl = isset($payload['return_url']) && is_string($payload['return_url'])
    ? $payload['return_url']
    : 'ranking.php';
$returnUrl = safe_redirect_target($rawReturnUrl, 'ranking.php');

$user = require_login($returnUrl, false, 'Zaloguj się, aby usunąć ocenę.');

$csrfToken = null;
if (isset($payload['csrf_token']) && is_string($payload['csrf_token'])) {
    $csrfToken = $payload['csrf_token'];
} elseif (!empty($_SERVER['HTTP_X_CSRF_TOKEN'])) {
    $csrfToken = (string) $_SERVER['HTTP_X_CSRF_TOKEN'];
}

if (!verify_csrf($csrfToken)) {
    $error = 'Sesja formularza wygasła. Odśwież stronę i spróbuj ponownie.';
    if (wants_json()) {
        json_response(['ok' => false, 'error' => $error], 403);
    }
    set_flash('ranking_error', $error);
    header('Location: ' . $returnUrl);
    exit;
}

$rawMovieId = $payload['movie_id'] ?? null;
$movieId = (is_int($rawMovieId) || (is_string($rawMovieId) && ctype_digit($rawMovieId))) ? (int) $rawMovieId : 0;

if ($movieId <= 0) {
    $error = 'Nieprawidłowy identyfikator filmu.';
    if (wants_json()) {
        json_response(['ok' => false, 'error' => $error], 400);
    }
    set_flash('ranking_error', $error);
    header('Location: ' . $returnUrl);
    exit;
}

try {
    $pdo = get_db();
    $deleted = delete_movie_rating($pdo, $user['id'], $movieId);

    // Fail-safe przeliczenie wektora preferencji po usunięciu oceny
    $mlRecomputed = false;
    try {
        $mlRecomputed = ml_recompute_user($user['id']);
    } catch (Throwable $mlException) {
        error_log('MovieMatch delete_rating.php ML recompute error: ' . $mlException->getMessage());
    }
    if (!$mlRecomputed) {
        try {
            $invalidateStmt = $pdo->prepare('DELETE FROM user_vectors WHERE user_id = ?');
            $invalidateStmt->execute([$user['id']]);
        } catch (PDOException $invalidateException) {
            error_log('MovieMatch delete_rating.php user_vectors invalidate error: ' . $invalidateException->getMessage());
        }
    }

    if (wants_json()) {
        json_response([
            'ok' => true,
            'movie_id' => $movieId,
            'deleted' => $deleted,
            'message' => 'Usunięto ocenę.',
        ]);
    }

    set_flash('ranking_notice', 'Usunięto ocenę.');
    header('Location: ' . $returnUrl);
    exit;
} catch (PDOException $exception) {
    error_log('MovieMatch delete_rating.php DB error: ' . $exception->getMessage());
    $error = 'Nie udało się usunąć oceny. Spróbuj ponownie.';

    if (wants_json()) {
        json_response(['ok' => false, 'error' => $error], 500);
    }

    set_flash('ranking_error', $error);
    header('Location: ' . $returnUrl);
    exit;
}
