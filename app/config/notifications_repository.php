<?php
declare(strict_types=1);

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/social_repository.php';
require_once __DIR__ . '/groups_repository.php';

/**
 * Pobiera bieżące, aktywne powiadomienia dla zalogowanego użytkownika:
 * 1. Przychodzące zaproszenia do znajomych (friendships),
 * 2. Przychodzące zaproszenia do grup (group_invitations),
 * 3. Oczekujące prośby członków o dodanie użytkowników do grup zarządzanych przez użytkownika (group_member_requests).
 *
 * @return array{
 *     total_count: int,
 *     friend_requests_count: int,
 *     group_invitations_count: int,
 *     group_member_requests_count: int,
 *     items: list<array<string, mixed>>
 * }
 */
function fetch_user_notifications(PDO $pdo, int $userId): array
{
    $empty = [
        'total_count' => 0,
        'friend_requests_count' => 0,
        'group_invitations_count' => 0,
        'group_member_requests_count' => 0,
        'items' => [],
    ];

    if ($userId <= 0) {
        return $empty;
    }

    $items = [];
    $friendRequestsCount = 0;
    $groupInvitationsCount = 0;
    $groupMemberRequestsCount = 0;

    // 1. Zaproszenia do znajomych
    try {
        $friendsOverview = fetch_friends_overview($pdo, $userId);
        foreach ($friendsOverview['incoming'] as $req) {
            $friendRequestsCount++;
            $items[] = [
                'id' => 'friend:' . (int) $req['friendship_id'],
                'type' => 'friend_request',
                'title' => tr('Zaproszenie do znajomych', 'Friend request'),
                'actor' => (string) $req['username'],
                'description' => tr(':user chce dodać Cię do znajomych.', ':user wants to add you as a friend.', ['user' => (string) $req['username']]),
                'href' => 'friends.php',
                'created_at' => $req['created_at'] ?? null,
                'friendship_id' => (int) $req['friendship_id'],
            ];
        }
    } catch (Throwable $exception) {
        error_log('MovieMatch notifications (friends) error: ' . $exception->getMessage());
    }

    // 2. Zaproszenia do grup
    try {
        $groupInvites = fetch_incoming_group_invitations($pdo, $userId);
        foreach ($groupInvites as $invite) {
            $groupInvitationsCount++;
            $items[] = [
                'id' => 'group_invite:' . (int) $invite['id'],
                'type' => 'group_invitation',
                'title' => tr('Zaproszenie do grupy', 'Group invitation'),
                'actor' => (string) $invite['invited_by_username'],
                'group_name' => (string) $invite['group_name'],
                'description' => tr(':user zaprasza Cię do „:group”.', ':user invited you to “:group”.', [
                    'user' => (string) $invite['invited_by_username'],
                    'group' => (string) $invite['group_name'],
                ]),
                'href' => 'groups.php',
                'created_at' => $invite['created_at'] ?? null,
                'invitation_id' => (int) $invite['id'],
                'group_id' => (int) $invite['group_id'],
            ];
        }
    } catch (Throwable $exception) {
        error_log('MovieMatch notifications (group invites) error: ' . $exception->getMessage());
    }

    // 3. Prośby członków o dodanie osób do grup, których użytkownik jest administratorem
    try {
        purge_expired_temporary_groups($pdo);
        $stmt = $pdo->prepare('
            SELECT
                r.id AS request_id,
                r.group_id,
                r.created_at,
                g.name AS group_name,
                req.username AS requester_username,
                tgt.username AS target_username
            FROM group_member_requests r
            INNER JOIN group_members gm
                ON gm.group_id = r.group_id AND gm.user_id = ? AND gm.role = \'admin\'
            INNER JOIN watch_groups g ON g.id = r.group_id
            INNER JOIN users req ON req.id = r.requested_by_user_id
            INNER JOIN users tgt ON tgt.id = r.target_user_id
            WHERE r.status = \'pending\'
            ORDER BY r.created_at DESC
            LIMIT 20
        ');
        $stmt->execute([$userId]);
        foreach ($stmt->fetchAll() as $row) {
            $groupMemberRequestsCount++;
            $gid = (int) $row['group_id'];
            $items[] = [
                'id' => 'member_request:' . (int) $row['request_id'],
                'type' => 'group_member_request',
                'title' => tr('Prośba w grupie „:group”', 'Request in “:group”', ['group' => (string) $row['group_name']]),
                'actor' => (string) $row['requester_username'],
                'group_name' => (string) $row['group_name'],
                'description' => tr(':requester prosi o zaproszenie :target.', ':requester requests to invite :target.', [
                    'requester' => (string) $row['requester_username'],
                    'target' => (string) $row['target_username'],
                ]),
                'href' => 'group.php?id=' . $gid,
                'created_at' => format_timestamp_iso($row['created_at'] !== null ? (string) $row['created_at'] : null),
                'request_id' => (int) $row['request_id'],
                'group_id' => $gid,
            ];
        }
    } catch (Throwable $exception) {
        error_log('MovieMatch notifications (group member requests) error: ' . $exception->getMessage());
    }

    usort($items, static function (array $a, array $b): int {
        return strcmp((string) ($b['created_at'] ?? ''), (string) ($a['created_at'] ?? ''));
    });

    return [
        'total_count' => count($items),
        'friend_requests_count' => $friendRequestsCount,
        'group_invitations_count' => $groupInvitationsCount,
        'group_member_requests_count' => $groupMemberRequestsCount,
        'items' => $items,
    ];
}
