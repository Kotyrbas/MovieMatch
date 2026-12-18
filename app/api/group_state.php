<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../config/auth.php';
require_once __DIR__ . '/../config/groups_repository.php';

start_session(false);

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
    json_response(['ok' => false, 'error' => tr('Metoda niedozwolona. Użyj żądania GET.', 'Method not allowed. Use a GET request.')], 405);
}

$user = require_login('groups.php', true, tr('Zaloguj się, aby pobierać stan pokoju grupy.', 'Sign in to fetch the group room state.'));

$rawGroupId = $_GET['id'] ?? '';
$groupId = (is_string($rawGroupId) && ctype_digit($rawGroupId)) ? (int) $rawGroupId : 0;

if ($groupId <= 0) {
    json_response(['ok' => false, 'error' => tr('Nieprawidłowy identyfikator grupy.', 'Invalid group ID.')], 400);
}

$rawSinceVersion = $_GET['since_version'] ?? '';
$sinceVersion = (is_string($rawSinceVersion) && ctype_digit($rawSinceVersion)) ? (int) $rawSinceVersion : 0;

try {
    $pdo = get_db();
    $membership = fetch_group_membership($pdo, $groupId, $user['id']);

    if ($membership === null) {
        json_response([
            'ok' => false,
            'removed' => true,
            'error' => tr('Grupa nie istnieje, wygasła lub nie jesteś już jej uczestnikiem.', 'This group does not exist, has expired, or you are no longer a member.'),
            'redirect' => 'groups.php',
        ], 404);
    }

    if ($sinceVersion > 0 && $membership['state_version'] === $sinceVersion) {
        json_response([
            'ok' => true,
            'unchanged' => true,
            'state_version' => $membership['state_version'],
            'expiry_label' => $membership['is_temporary']
                ? format_temporary_expiry_label($membership['remaining_seconds'])
                : null,
        ]);
    }

    $state = fetch_group_room_state($pdo, $groupId, $user['id']);
    if ($state === null) {
        json_response([
            'ok' => false,
            'removed' => true,
            'error' => tr('Grupa nie istnieje lub wygasła.', 'This group does not exist or has expired.'),
            'redirect' => 'groups.php',
        ], 404);
    }

    json_response([
        'ok' => true,
        'unchanged' => false,
        'state' => $state,
    ]);
} catch (PDOException $exception) {
    error_log('MovieMatch api/group_state.php error: ' . $exception->getMessage());
    json_response(['ok' => false, 'error' => tr('Nie udało się odświeżyć stanu pokoju.', 'Failed to refresh the room state.')], 500);
}
