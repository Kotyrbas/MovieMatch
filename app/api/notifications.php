<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../config/auth.php';
require_once __DIR__ . '/../config/notifications_repository.php';

start_session(false);

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
    json_response(['ok' => false, 'error' => tr('Metoda niedozwolona. Użyj żądania GET.', 'Method not allowed. Use a GET request.')], 405);
}

$user = require_login('index.php', true, tr('Zaloguj się, aby pobrać powiadomienia.', 'Sign in to load notifications.'));

try {
    $pdo = get_db();
    $data = fetch_user_notifications($pdo, $user['id']);

    json_response([
        'ok' => true,
        'total_count' => $data['total_count'],
        'friend_requests_count' => $data['friend_requests_count'],
        'group_invitations_count' => $data['group_invitations_count'],
        'group_member_requests_count' => $data['group_member_requests_count'],
        'items' => $data['items'],
    ]);
} catch (Throwable $exception) {
    error_log('MovieMatch api/notifications.php error: ' . $exception->getMessage());
    json_response(['ok' => false, 'error' => tr('Nie udało się pobrać powiadomień.', 'Failed to load notifications.')], 500);
}
