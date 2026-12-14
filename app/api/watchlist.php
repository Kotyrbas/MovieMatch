<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../config/auth.php';
require_once __DIR__ . '/../config/movies_repository.php';
require_once __DIR__ . '/../config/watchlist_repository.php';

start_session();
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

if ($method === 'GET') {
    $user = require_login('watchlist.php', true, tr('Zaloguj się, aby pobrać swoją listę do obejrzenia.', 'Log in to fetch your watchlist.'));

    try {
        $pdo = get_db();
        if (!ensure_watchlist_table($pdo)) {
            json_response(['ok' => false, 'error' => tr('Tabela listy do obejrzenia nie jest jeszcze dostępna.', 'The watchlist table is not available yet.')], 503);
        }

        $mode = isset($_GET['mode']) && is_string($_GET['mode']) ? trim($_GET['mode']) : 'list';
        if ($mode === 'ids') {
            $map = fetch_user_watchlist_movie_ids($pdo, $user['id']);
            json_response([
                'ok' => true,
                'ids' => array_keys($map),
                'count' => count($map),
            ]);
        }

        $allowedSorts = ['date_desc', 'date_asc', 'title_asc', 'year_desc', 'rating_desc'];
        $rawSort = isset($_GET['sort']) && is_string($_GET['sort']) ? trim($_GET['sort']) : 'date_desc';
        $sort = in_array($rawSort, $allowedSorts, true) ? $rawSort : 'date_desc';
        $onlyUnrated = isset($_GET['unrated']) && $_GET['unrated'] === '1';

        $items = fetch_user_watchlist($pdo, $user['id'], $sort, $onlyUnrated);
        json_response([
            'ok' => true,
            'items' => $items,
            'count' => count($items),
        ]);
    } catch (PDOException $exception) {
        error_log('MovieMatch api/watchlist.php GET error: ' . $exception->getMessage());
        json_response(['ok' => false, 'error' => tr('Nie udało się wczytać listy do obejrzenia.', 'Failed to load your watchlist.')], 500);
    }
}

if ($method !== 'POST') {
    if (wants_json()) {
        json_response(['ok' => false, 'error' => tr('Metoda niedozwolona. Użyj żądania GET lub POST.', 'Method not allowed. Use a GET or POST request.')], 405);
    }
    header('Location: ../watchlist.php');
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
    : 'watchlist.php';
$returnUrl = safe_redirect_target($rawReturnUrl, 'watchlist.php');
$redirectHref = str_starts_with($returnUrl, '../') ? $returnUrl : '../' . ltrim($returnUrl, '/');

$user = require_login($returnUrl, false, tr('Zaloguj się, aby zarządzać swoją listą do obejrzenia.', 'Log in to manage your watchlist.'));

$csrfToken = null;
if (isset($payload['csrf_token']) && is_string($payload['csrf_token'])) {
    $csrfToken = $payload['csrf_token'];
} elseif (!empty($_SERVER['HTTP_X_CSRF_TOKEN'])) {
    $csrfToken = (string) $_SERVER['HTTP_X_CSRF_TOKEN'];
}

if (!verify_csrf($csrfToken)) {
    $error = tr('Sesja formularza wygasła. Odśwież stronę i spróbuj ponownie.', 'Form session expired. Refresh the page and try again.');
    if (wants_json()) {
        json_response(['ok' => false, 'error' => $error], 403);
    }
    set_flash('watchlist_error', $error);
    header('Location: ' . $redirectHref);
    exit;
}

$rawMovieId = $payload['movie_id'] ?? null;
$movieId = (is_int($rawMovieId) || (is_string($rawMovieId) && ctype_digit($rawMovieId))) ? (int) $rawMovieId : 0;

if ($movieId <= 0) {
    $error = tr('Nieprawidłowy identyfikator filmu.', 'Invalid movie ID.');
    if (wants_json()) {
        json_response(['ok' => false, 'error' => $error], 400);
    }
    set_flash('watchlist_error', $error);
    header('Location: ' . $redirectHref);
    exit;
}

$action = isset($payload['action']) && is_string($payload['action']) ? trim($payload['action']) : 'toggle';
if (!in_array($action, ['toggle', 'add', 'remove'], true)) {
    $action = 'toggle';
}

try {
    $pdo = get_db();

    if (!ensure_watchlist_table($pdo)) {
        $error = tr('Tabela listy do obejrzenia nie jest jeszcze dostępna w bazie danych.', 'The watchlist table is not available in the database yet.');
        if (wants_json()) {
            json_response(['ok' => false, 'error' => $error], 503);
        }
        set_flash('watchlist_error', $error);
        header('Location: ' . $redirectHref);
        exit;
    }

    if ($action !== 'remove' && !movie_exists($pdo, $movieId)) {
        $error = tr('Wybrany film nie istnieje w katalogu.', 'The selected movie does not exist in the catalog.');
        if (wants_json()) {
            json_response(['ok' => false, 'error' => $error], 404);
        }
        set_flash('watchlist_error', $error);
        header('Location: ' . $redirectHref);
        exit;
    }

    if ($action === 'add') {
        add_movie_to_watchlist($pdo, $user['id'], $movieId);
        $inWatchlist = true;
    } elseif ($action === 'remove') {
        remove_movie_from_watchlist($pdo, $user['id'], $movieId);
        $inWatchlist = false;
    } else {
        $inWatchlist = toggle_movie_watchlist($pdo, $user['id'], $movieId);
    }

    $watchlistCount = count_user_watchlist($pdo, $user['id']);
    $message = $inWatchlist
        ? tr('Dodano film do listy „Do obejrzenia”.', 'Movie added to your watchlist.')
        : tr('Usunięto film z listy „Do obejrzenia”.', 'Movie removed from your watchlist.');

    if (wants_json()) {
        json_response([
            'ok' => true,
            'movie_id' => $movieId,
            'in_watchlist' => $inWatchlist,
            'watchlist_count' => $watchlistCount,
            'message' => $message,
        ]);
    }

    set_flash('watchlist_success', $message);
    header('Location: ' . $redirectHref);
    exit;
} catch (PDOException $exception) {
    error_log('MovieMatch api/watchlist.php POST error: ' . $exception->getMessage());
    $error = tr('Nie udało się zaktualizować listy do obejrzenia. Spróbuj ponownie.', 'Failed to update your watchlist. Please try again.');
    if (wants_json()) {
        json_response(['ok' => false, 'error' => $error], 500);
    }
    set_flash('watchlist_error', $error);
    header('Location: ' . $redirectHref);
    exit;
}
