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
    $loginMsg = tr('Zaloguj się, aby zarządzać grupami.', 'Sign in to manage groups.');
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
$defaultReturn = $groupId > 0 ? 'group.php?id=' . $groupId : 'groups.php';
$returnTo = safe_redirect_target(
    isset($payload['return_to']) && is_string($payload['return_to']) ? $payload['return_to'] : $defaultReturn,
    $defaultReturn
);

if (!verify_csrf($csrfToken)) {
    $errMsg = tr('Sesja formularza wygasła. Odśwież stronę i spróbuj ponownie.', 'Form session expired. Refresh the page and try again.');
    if ($isJson) {
        json_response(['ok' => false, 'error' => $errMsg], 403);
    }
    set_flash('group_error', $errMsg);
    header('Location: ../' . $returnTo);
    exit;
}

$action = isset($payload['action']) && is_string($payload['action']) ? trim($payload['action']) : '';

try {
    $pdo = get_db();

    $redirectTarget = $returnTo;
    $includeRoomState = false;

    switch ($action) {
        case 'create_group':
            $name = isset($payload['name']) && is_string($payload['name']) ? $payload['name'] : '';
            $rawTemp = $payload['is_temporary'] ?? '0';
            $isTemp = ($rawTemp === true || $rawTemp === 1 || $rawTemp === '1' || $rawTemp === 'true' || $rawTemp === 'temporary');
            $result = create_watch_group($pdo, $user['id'], $name, $isTemp);
            if ($result['ok'] && isset($result['group_id'])) {
                $redirectTarget = 'group.php?id=' . (int) $result['group_id'];
            }
            break;

        case 'join_by_code':
            $code = isset($payload['code']) && is_string($payload['code']) ? $payload['code'] : '';
            $result = join_group_by_code($pdo, $user['id'], $code);
            if ($result['ok'] && isset($result['group_id'])) {
                $redirectTarget = 'group.php?id=' . (int) $result['group_id'];
            }
            break;

        case 'add_member':
        case 'invite_member':
            $targetUserId = isset($payload['target_user_id']) && is_numeric($payload['target_user_id']) ? (int) $payload['target_user_id'] : null;
            $identifier = isset($payload['identifier']) && is_string($payload['identifier']) ? $payload['identifier'] : '';
            $result = add_member_to_group_as_admin($pdo, $groupId, $user['id'], $targetUserId, $identifier);
            $includeRoomState = true;
            break;

        case 'respond_group_invite':
            $invitationId = isset($payload['invitation_id']) && is_numeric($payload['invitation_id']) ? (int) $payload['invitation_id'] : 0;
            $decision = isset($payload['decision']) && is_string($payload['decision']) ? trim($payload['decision']) : '';
            $result = respond_to_group_invitation($pdo, $user['id'], $invitationId, $decision);
            if ($result['ok'] && $decision === 'accept' && isset($result['group_id'])) {
                $redirectTarget = 'group.php?id=' . (int) $result['group_id'];
            }
            break;

        case 'cancel_group_invite':
            $invitationId = isset($payload['invitation_id']) && is_numeric($payload['invitation_id']) ? (int) $payload['invitation_id'] : 0;
            $result = cancel_group_invitation($pdo, $groupId, $user['id'], $invitationId);
            $includeRoomState = true;
            break;

        case 'remove_member':
            $targetUserId = isset($payload['target_user_id']) && is_numeric($payload['target_user_id']) ? (int) $payload['target_user_id'] : 0;
            $result = remove_member_from_group_as_admin($pdo, $groupId, $user['id'], $targetUserId);
            $includeRoomState = true;
            break;

        case 'request_add_member':
            $targetUserId = isset($payload['target_user_id']) && is_numeric($payload['target_user_id']) ? (int) $payload['target_user_id'] : null;
            $identifier = isset($payload['identifier']) && is_string($payload['identifier']) ? $payload['identifier'] : '';
            $result = create_member_add_request($pdo, $groupId, $user['id'], $targetUserId, $identifier);
            $includeRoomState = true;
            break;

        case 'cancel_member_request':
            $requestId = isset($payload['request_id']) && is_numeric($payload['request_id']) ? (int) $payload['request_id'] : 0;
            $result = cancel_member_add_request($pdo, $groupId, $user['id'], $requestId);
            $includeRoomState = true;
            break;

        case 'review_member_request':
            $requestId = isset($payload['request_id']) && is_numeric($payload['request_id']) ? (int) $payload['request_id'] : 0;
            $decision = isset($payload['decision']) && is_string($payload['decision']) ? trim($payload['decision']) : '';
            $result = review_member_add_request($pdo, $groupId, $user['id'], $requestId, $decision);
            $includeRoomState = true;
            break;

        case 'leave_group':
            $result = leave_watch_group($pdo, $groupId, $user['id']);
            if ($result['ok']) {
                $redirectTarget = 'groups.php';
            }
            break;

        case 'transfer_admin':
            $targetUserId = isset($payload['target_user_id']) && is_numeric($payload['target_user_id']) ? (int) $payload['target_user_id'] : 0;
            $result = transfer_group_admin($pdo, $groupId, $user['id'], $targetUserId);
            if ($result['ok']) {
                $redirectTarget = 'group.php?id=' . $groupId;
            }
            break;

        case 'rename_group':
            $newName = isset($payload['name']) && is_string($payload['name']) ? $payload['name'] : '';
            $result = rename_watch_group($pdo, $groupId, $user['id'], $newName);
            $includeRoomState = true;
            break;

        case 'regenerate_code':
            $result = regenerate_group_invite_code($pdo, $groupId, $user['id']);
            $includeRoomState = true;
            break;

        case 'delete_group':
            $result = delete_watch_group($pdo, $groupId, $user['id']);
            if ($result['ok']) {
                $redirectTarget = 'groups.php';
            }
            break;

        default:
            $result = ['ok' => false, 'message' => tr('Nieznana akcja grupy.', 'Unknown group action.'), 'status' => 400];
            break;
    }

    if ($isJson) {
        if (!$result['ok']) {
            json_response([
                'ok' => false,
                'error' => $result['message'],
            ], (int) ($result['status'] ?? 400));
        }

        $response = [
            'ok' => true,
            'message' => $result['message'],
            'redirect' => $redirectTarget,
        ];

        if (isset($result['group_id'])) {
            $response['group_id'] = (int) $result['group_id'];
        }
        if (isset($result['invite_code'])) {
            $response['invite_code'] = (string) $result['invite_code'];
        }
        if (isset($result['invite_url'])) {
            $response['invite_url'] = (string) $result['invite_url'];
        }
        if ($includeRoomState && $groupId > 0) {
            $state = fetch_group_room_state($pdo, $groupId, $user['id']);
            if ($state !== null) {
                $response['state'] = $state;
            }
        }

        json_response($response);
    }

    if ($result['ok']) {
        set_flash('group_notice', $result['message']);
    } else {
        set_flash('group_error', $result['message']);
    }

    header('Location: ../' . $redirectTarget);
    exit;
} catch (PDOException $exception) {
    error_log('MovieMatch api/group_actions.php error: ' . $exception->getMessage());
    $sqlState = (string) $exception->getCode();
    $driverCode = isset($exception->errorInfo[1]) ? (string) $exception->errorInfo[1] : '';
    $codeTag = $driverCode !== '' ? $sqlState . '/' . $driverCode : $sqlState;
    if ($sqlState === '42S02') {
        $errMsg = tr(
            'Brakuje tabel grup w bazie danych (kod :code). Uruchom migrację 007_friends_groups_lobby.sql.',
            'Group tables are missing in the database (code :code). Run migration 007_friends_groups_lobby.sql.',
            ['code' => $codeTag]
        );
    } elseif ($sqlState === '42S22') {
        $errMsg = tr(
            'Nieaktualna struktura tabeli grup w bazie danych (kod :code). Zaktualizuj schemat migracją 007.',
            'Outdated group table structure in the database (code :code). Update the schema with migration 007.',
            ['code' => $codeTag]
        );
    } else {
        $errMsg = tr(
            'Nie udało się wykonać akcji w grupie (kod błędu bazy: :code). Spróbuj ponownie.',
            'Failed to complete the group action (database error code: :code). Please try again.',
            ['code' => $codeTag]
        );
    }
    if ($isJson) {
        json_response(['ok' => false, 'error' => $errMsg], 500);
    }
    set_flash('group_error', $errMsg);
    header('Location: ../' . $returnTo);
    exit;
}
