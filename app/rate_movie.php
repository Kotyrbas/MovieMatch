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
    header('Location: movies.php');
    exit;
}

// Obsługa zarówno tradycyjnego POST formularza, jak i JSON z fetch().
$payload = $_POST;
$contentType = strtolower((string) ($_SERVER['CONTENT_TYPE'] ?? ''));
if (str_contains($contentType, 'application/json')) {
    $rawBody = file_get_contents('php://input');
    $decoded = is_string($rawBody) ? json_decode($rawBody, true) : null;
    if (is_array($decoded)) {
        $payload = $decoded;
    }
}

$rawMovieId = $payload['movie_id'] ?? null;
$movieId = (is_int($rawMovieId) || (is_string($rawMovieId) && ctype_digit($rawMovieId))) ? (int) $rawMovieId : 0;

$rawReturnUrl = isset($payload['return_url']) && is_string($payload['return_url'])
    ? $payload['return_url']
    : ($movieId > 0 ? 'movie.php?id=' . $movieId : 'movies.php');
$returnUrl = safe_redirect_target($rawReturnUrl, $movieId > 0 ? 'movie.php?id=' . $movieId : 'movies.php');

// Gość (brak sesji) otrzymuje HTTP 401 (fetch) lub przekierowanie do login.php.
$user = require_login($returnUrl);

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
    set_flash('rating_error', $error);
    header('Location: ' . $returnUrl);
    exit;
}

if ($movieId <= 0) {
    $error = 'Nieprawidłowy identyfikator filmu.';
    if (wants_json()) {
        json_response(['ok' => false, 'error' => $error], 400);
    }
    set_flash('rating_error', $error);
    header('Location: movies.php');
    exit;
}

$validatedRating = parse_and_validate_rating($payload['rating'] ?? null);
if ($validatedRating === null) {
    $error = 'Wpisz ocenę od 1,0 do 10,0 z dokładnością do 0,1.';
    if (wants_json()) {
        json_response(['ok' => false, 'error' => $error], 422);
    }
    set_flash('rating_error', $error);
    header('Location: ' . $returnUrl);
    exit;
}

$hasReviewField = array_key_exists('review_text', $payload);
$reviewText = null;
if ($hasReviewField) {
    if (!is_string($payload['review_text']) && $payload['review_text'] !== null) {
        $error = 'Nieprawidłowa treść recenzji.';
        if (wants_json()) {
            json_response(['ok' => false, 'error' => $error], 422);
        }
        set_flash('rating_error', $error);
        header('Location: ' . $returnUrl);
        exit;
    }
    $trimmedReview = trim((string) ($payload['review_text'] ?? ''));
    if (utf8_strlen($trimmedReview) > 2000) {
        $error = 'Recenzja może mieć maksymalnie 2000 znaków.';
        if (wants_json()) {
            json_response(['ok' => false, 'error' => $error], 422);
        }
        set_flash('rating_error', $error);
        header('Location: ' . $returnUrl);
        exit;
    }
    $reviewText = $trimmedReview !== '' ? $trimmedReview : null;
}

try {
    $pdo = get_db();

    if (!movie_exists($pdo, $movieId)) {
        $error = 'Wybrany film nie istnieje w bazie.';
        if (wants_json()) {
            json_response(['ok' => false, 'error' => $error], 404);
        }
        set_flash('rating_error', $error);
        header('Location: movies.php');
        exit;
    }

    $savedRating = upsert_movie_rating($pdo, $user['id'], $movieId, $validatedRating, $reviewText, $hasReviewField);
    $formattedRating = format_rating_pl($savedRating);

    // Fail-safe przeliczenie wektora użytkownika po zapisie oceny w MariaDB
    $mlRecomputed = false;
    try {
        $mlRecomputed = ml_recompute_user($user['id']);
    } catch (Throwable $mlException) {
        error_log('MovieMatch rate_movie.php ML recompute error: ' . $mlException->getMessage());
    }
    if (!$mlRecomputed) {
        try {
            $invalidateStmt = $pdo->prepare('DELETE FROM user_vectors WHERE user_id = ?');
            $invalidateStmt->execute([$user['id']]);
        } catch (PDOException $invalidateException) {
            error_log('MovieMatch rate_movie.php user_vectors invalidate error: ' . $invalidateException->getMessage());
        }
    }

    $savedWithReview = $hasReviewField && $reviewText !== null;

    if (wants_json()) {
        $jsonPayload = [
            'ok' => true,
            'movie_id' => $movieId,
            'rating' => $savedRating,
            'formatted_rating' => $formattedRating,
            'message' => $savedWithReview ? 'Zapisano recenzję i ocenę.' : 'Zapisano ocenę.',
        ];
        if ($hasReviewField) {
            $jsonPayload['review_text'] = $reviewText;
        }
        json_response($jsonPayload);
    }

    set_flash(
        'rating_success',
        $savedWithReview
            ? 'Zapisano recenzję i ocenę: ' . $formattedRating . ' / 10.'
            : 'Zapisano ocenę: ' . $formattedRating . ' / 10.'
    );
    header('Location: ' . $returnUrl);
    exit;
} catch (PDOException $exception) {
    error_log('MovieMatch rate_movie.php DB error: ' . $exception->getMessage());
    $error = 'Nie udało się zapisać oceny. Spróbuj ponownie.';

    if (wants_json()) {
        json_response(['ok' => false, 'error' => $error], 500);
    }

    set_flash('rating_error', $error);
    header('Location: ' . $returnUrl);
    exit;
}
