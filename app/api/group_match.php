<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../config/auth.php';
require_once __DIR__ . '/../config/groups_repository.php';

start_session();

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    json_response(['ok' => false, 'error' => tr('Metoda niedozwolona. Użyj żądania POST.', 'Method not allowed. Use a POST request.')], 405);
}

$isJson = wants_json();
$user = current_user();
if ($user === null) {
    $loginMsg = tr('Zaloguj się, aby dobierać filmy dla grupy.', 'Sign in to pick movies for the group.');
    if ($isJson) {
        require_login('groups.php', true, $loginMsg);
    }
    set_flash('login_notice', $loginMsg);
    header('Location: ../login.php?next=' . rawurlencode('groups.php'));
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

$groupId = isset($payload['group_id']) && is_numeric($payload['group_id']) ? (int) $payload['group_id'] : 0;
$returnTo = $groupId > 0 ? 'group.php?id=' . $groupId : 'groups.php';

if (!verify_csrf($csrfToken)) {
    $errMsg = tr('Sesja formularza wygasła. Odśwież stronę i spróbuj ponownie.', 'Form session expired. Refresh the page and try again.');
    if ($isJson) {
        json_response(['ok' => false, 'error' => $errMsg], 403);
    }
    set_flash('group_error', $errMsg);
    header('Location: ../' . $returnTo);
    exit;
}

$rawMode = isset($payload['mode']) && is_string($payload['mode']) ? trim($payload['mode']) : 'next';
$mode = in_array($rawMode, ['match', 'next', 'random', 'reset', 'dismiss_one'], true) ? $rawMode : 'next';
$rawDismissMovieId = $payload['movie_id'] ?? null;
$dismissMovieId = null;
if (is_int($rawDismissMovieId)) {
    $dismissMovieId = $rawDismissMovieId;
} elseif (is_string($rawDismissMovieId) && preg_match('/^-?\d+$/', trim($rawDismissMovieId)) === 1) {
    $dismissMovieId = (int) trim($rawDismissMovieId);
}

if ($groupId <= 0) {
    $errMsg = tr('Nieprawidłowy identyfikator grupy.', 'Invalid group ID.');
    if ($isJson) {
        json_response(['ok' => false, 'error' => $errMsg], 400);
    }
    set_flash('group_error', $errMsg);
    header('Location: ../groups.php');
    exit;
}

try {
    $pdo = get_db();
    $result = pick_group_movie($pdo, $groupId, $user['id'], $mode, $dismissMovieId);

    if ($isJson) {
        if (!$result['ok']) {
            json_response(['ok' => false, 'error' => $result['message']], (int) ($result['status'] ?? 400));
        }

        json_response([
            'ok' => true,
            'message' => $result['message'],
            'exhausted' => !empty($result['exhausted']),
            'state' => $result['state'] ?? null,
        ]);
    }

    if ($result['ok']) {
        set_flash('group_notice', $result['message']);
    } else {
        set_flash('group_error', $result['message']);
    }
    header('Location: ../' . $returnTo);
    exit;
} catch (PDOException $exception) {
    error_log('MovieMatch api/group_match.php error: ' . $exception->getMessage());
    $errMsg = tr('Nie udało się dobrać filmu dla grupy. Spróbuj ponownie.', 'Failed to pick movies for the group. Please try again.');
    if ($isJson) {
        json_response(['ok' => false, 'error' => $errMsg], 500);
    }
    set_flash('group_error', $errMsg);
    header('Location: ../' . $returnTo);
    exit;
}
