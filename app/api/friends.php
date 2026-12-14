<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../config/auth.php';
require_once __DIR__ . '/../config/social_repository.php';

start_session();

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$isJson = wants_json() || (isset($_GET['format']) && $_GET['format'] === 'json');

if ($method === 'GET') {
    $user = require_login('friends.php', true, tr('Zaloguj się, aby zarządzać znajomymi.', 'Sign in to manage friends.'));

    try {
        $pdo = get_db();
        $overview = fetch_friends_overview($pdo, $user['id']);
        $rawQuery = isset($_GET['q']) && is_string($_GET['q']) ? trim($_GET['q']) : '';
        $results = $rawQuery !== '' ? search_users_for_friends($pdo, $user['id'], $rawQuery) : [];

        json_response([
            'ok' => true,
            'query' => $rawQuery,
            'results' => $results,
            'friends' => $overview['friends'],
            'incoming' => $overview['incoming'],
            'outgoing' => $overview['outgoing'],
            'pending_incoming_count' => $overview['pending_incoming_count'],
        ]);
    } catch (PDOException $exception) {
        error_log('MovieMatch api/friends.php GET error: ' . $exception->getMessage());
        json_response(['ok' => false, 'error' => tr('Nie udało się pobrać listy znajomych.', 'Failed to load friends list.')], 500);
    }
}

if ($method !== 'POST') {
    json_response(['ok' => false, 'error' => tr('Metoda niedozwolona.', 'Method not allowed.')], 405);
}

$user = current_user();
if ($user === null) {
    $loginMsg = tr('Zaloguj się, aby zarządzać znajomymi.', 'Sign in to manage friends.');
    if ($isJson) {
        require_login('friends.php', true, $loginMsg);
    }
    set_flash('login_notice', $loginMsg);
    header('Location: ../login.php?next=' . rawurlencode('friends.php'));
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

$csrfToken = null;
if (isset($payload['csrf_token']) && is_string($payload['csrf_token'])) {
    $csrfToken = $payload['csrf_token'];
} elseif (!empty($_SERVER['HTTP_X_CSRF_TOKEN'])) {
    $csrfToken = (string) $_SERVER['HTTP_X_CSRF_TOKEN'];
}

$redirectBack = safe_redirect_target(
    isset($payload['return_to']) && is_string($payload['return_to']) ? $payload['return_to'] : 'friends.php',
    'friends.php'
);

if (!verify_csrf($csrfToken)) {
    $errMsg = tr('Sesja formularza wygasła. Odśwież stronę i spróbuj ponownie.', 'Form session expired. Refresh the page and try again.');
    if ($isJson) {
        json_response(['ok' => false, 'error' => $errMsg], 403);
    }
    set_flash('friends_error', $errMsg);
    header('Location: ../' . $redirectBack);
    exit;
}

$action = isset($payload['action']) && is_string($payload['action']) ? trim($payload['action']) : '';

try {
    $pdo = get_db();

    $result = match ($action) {
        'send_request' => send_friend_request(
            $pdo,
            $user['id'],
            isset($payload['target_user_id']) && is_numeric($payload['target_user_id']) ? (int) $payload['target_user_id'] : null,
            isset($payload['identifier']) && is_string($payload['identifier']) ? $payload['identifier'] : ''
        ),
        'accept' => accept_friend_request(
            $pdo,
            $user['id'],
            isset($payload['friendship_id']) && is_numeric($payload['friendship_id']) ? (int) $payload['friendship_id'] : 0
        ),
        'decline', 'cancel' => remove_friend_request(
            $pdo,
            $user['id'],
            isset($payload['friendship_id']) && is_numeric($payload['friendship_id']) ? (int) $payload['friendship_id'] : 0
        ),
        'remove' => remove_friend(
            $pdo,
            $user['id'],
            isset($payload['friend_user_id']) && is_numeric($payload['friend_user_id']) ? (int) $payload['friend_user_id'] : 0
        ),
        default => ['ok' => false, 'message' => tr('Nieznana akcja.', 'Unknown action.'), 'status' => 400],
    };

    if ($isJson) {
        if (!$result['ok']) {
            json_response([
                'ok' => false,
                'error' => $result['message'],
            ], (int) ($result['status'] ?? 400));
        }

        $overview = fetch_friends_overview($pdo, $user['id']);
        $searchQuery = isset($payload['q']) && is_string($payload['q']) ? trim($payload['q']) : '';
        $searchResults = $searchQuery !== '' ? search_users_for_friends($pdo, $user['id'], $searchQuery) : null;

        json_response([
            'ok' => true,
            'message' => $result['message'],
            'friends' => $overview['friends'],
            'incoming' => $overview['incoming'],
            'outgoing' => $overview['outgoing'],
            'pending_incoming_count' => $overview['pending_incoming_count'],
            'results' => $searchResults,
        ]);
    }

    if ($result['ok']) {
        set_flash('friends_notice', $result['message']);
    } else {
        set_flash('friends_error', $result['message']);
    }
    header('Location: ../' . $redirectBack);
    exit;
} catch (PDOException $exception) {
    error_log('MovieMatch api/friends.php POST error: ' . $exception->getMessage());
    $errMsg = tr('Nie udało się zapisać zmiany. Spróbuj ponownie.', 'Failed to save changes. Please try again.');
    if ($isJson) {
        json_response(['ok' => false, 'error' => $errMsg], 500);
    }
    set_flash('friends_error', $errMsg);
    header('Location: ../' . $redirectBack);
    exit;
}
