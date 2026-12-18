<?php
declare(strict_types=1);

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/movies_repository.php';

/**
 * Wyszukuje aktywnego użytkownika dokładnie po nazwie użytkownika (username) lub loginie (email).
 * Nigdy nie zwraca adresu e-mail ani hasha hasła na zewnątrz.
 *
 * @return array{id: int, username: string}|null
 */
function find_user_by_login_or_username(PDO $pdo, string $identifier): ?array
{
    $clean = trim($identifier);
    if ($clean === '' || utf8_strlen($clean) > 255) {
        return null;
    }

    $stmt = $pdo->prepare('
        SELECT id, username
        FROM users
        WHERE is_active = 1
          AND (username = ? OR email = ?)
        LIMIT 1
    ');
    $stmt->execute([$clean, $clean]);
    $row = $stmt->fetch();

    if ($row === false) {
        return null;
    }

    return [
        'id' => (int) $row['id'],
        'username' => (string) $row['username'],
    ];
}

/**
 * Wyszukuje aktywnego użytkownika po ID.
 *
 * @return array{id: int, username: string}|null
 */
function find_active_user_by_id(PDO $pdo, int $userId): ?array
{
    if ($userId <= 0) {
        return null;
    }

    $stmt = $pdo->prepare('
        SELECT id, username
        FROM users
        WHERE id = ? AND is_active = 1
        LIMIT 1
    ');
    $stmt->execute([$userId]);
    $row = $stmt->fetch();

    if ($row === false) {
        return null;
    }

    return [
        'id' => (int) $row['id'],
        'username' => (string) $row['username'],
    ];
}

/**
 * Wyszukuje użytkowników do dodania do znajomych (po fragmencie nazwy użytkownika lub dokładnym loginie/e-mailu).
 * Zwraca wyłącznie bezpieczne pola (bez adresu e-mail) wraz z aktualnym statusem relacji.
 *
 * @return list<array{
 *     id: int,
 *     username: string,
 *     relation_status: string,
 *     friendship_id: ?int
 * }>
 */
function search_users_for_friends(PDO $pdo, int $currentUserId, string $query, int $limit = 12): array
{
    $clean = trim($query);
    if ($currentUserId <= 0 || $clean === '' || utf8_strlen($clean) < 2) {
        return [];
    }

    $clean = utf8_substr($clean, 0, 120);
    $limit = max(1, min(25, $limit));
    $likePattern = '%' . escape_like($clean) . '%';

    $stmt = $pdo->prepare('
        SELECT
            u.id,
            u.username,
            f.id AS friendship_id,
            f.status AS friendship_status,
            f.requester_id
        FROM users u
        LEFT JOIN friendships f
            ON f.user_low_id = LEAST(u.id, ?)
           AND f.user_high_id = GREATEST(u.id, ?)
        WHERE u.is_active = 1
          AND u.id <> ?
          AND (u.username LIKE ? OR u.email = ?)
        ORDER BY
            CASE WHEN u.username = ? OR u.email = ? THEN 0 ELSE 1 END,
            u.username ASC
        LIMIT ?
    ');

    $stmt->bindValue(1, $currentUserId, PDO::PARAM_INT);
    $stmt->bindValue(2, $currentUserId, PDO::PARAM_INT);
    $stmt->bindValue(3, $currentUserId, PDO::PARAM_INT);
    $stmt->bindValue(4, $likePattern, PDO::PARAM_STR);
    $stmt->bindValue(5, $clean, PDO::PARAM_STR);
    $stmt->bindValue(6, $clean, PDO::PARAM_STR);
    $stmt->bindValue(7, $clean, PDO::PARAM_STR);
    $stmt->bindValue(8, $limit, PDO::PARAM_INT);
    $stmt->execute();

    $results = [];
    foreach ($stmt->fetchAll() as $row) {
        $relationStatus = 'none';
        if ($row['friendship_status'] === 'accepted') {
            $relationStatus = 'friends';
        } elseif ($row['friendship_status'] === 'pending') {
            $relationStatus = ((int) $row['requester_id'] === $currentUserId) ? 'outgoing' : 'incoming';
        }

        $results[] = [
            'id' => (int) $row['id'],
            'username' => (string) $row['username'],
            'relation_status' => $relationStatus,
            'friendship_id' => $row['friendship_id'] !== null ? (int) $row['friendship_id'] : null,
        ];
    }

    return $results;
}

/**
 * Pobiera pełny stan znajomych użytkownika: zaakceptowanych znajomych, zaproszenia przychodzące i wysłane.
 *
 * @return array{
 *     friends: list<array{friendship_id: int, user_id: int, username: string, since: ?string}>,
 *     incoming: list<array{friendship_id: int, user_id: int, username: string, created_at: ?string}>,
 *     outgoing: list<array{friendship_id: int, user_id: int, username: string, created_at: ?string}>,
 *     pending_incoming_count: int
 * }
 */
function fetch_friends_overview(PDO $pdo, int $userId): array
{
    if ($userId <= 0) {
        return [
            'friends' => [],
            'incoming' => [],
            'outgoing' => [],
            'pending_incoming_count' => 0,
        ];
    }

    $stmt = $pdo->prepare('
        SELECT
            f.id AS friendship_id,
            f.requester_id,
            f.addressee_id,
            f.status,
            f.created_at,
            f.updated_at,
            u.id AS other_user_id,
            u.username AS other_username
        FROM friendships f
        INNER JOIN users u
            ON u.id = CASE WHEN f.user_low_id = ? THEN f.user_high_id ELSE f.user_low_id END
        WHERE (f.user_low_id = ? OR f.user_high_id = ?)
          AND u.is_active = 1
        ORDER BY f.updated_at DESC, u.username ASC
    ');
    $stmt->execute([$userId, $userId, $userId]);

    $friends = [];
    $incoming = [];
    $outgoing = [];

    foreach ($stmt->fetchAll() as $row) {
        $status = (string) $row['status'];
        if ($status === 'accepted') {
            $friends[] = [
                'friendship_id' => (int) $row['friendship_id'],
                'user_id' => (int) $row['other_user_id'],
                'username' => (string) $row['other_username'],
                'since' => format_timestamp_iso($row['updated_at'] !== null ? (string) $row['updated_at'] : null),
            ];
        } elseif ((int) $row['addressee_id'] === $userId) {
            $incoming[] = [
                'friendship_id' => (int) $row['friendship_id'],
                'user_id' => (int) $row['other_user_id'],
                'username' => (string) $row['other_username'],
                'created_at' => format_timestamp_iso($row['created_at'] !== null ? (string) $row['created_at'] : null),
            ];
        } else {
            $outgoing[] = [
                'friendship_id' => (int) $row['friendship_id'],
                'user_id' => (int) $row['other_user_id'],
                'username' => (string) $row['other_username'],
                'created_at' => format_timestamp_iso($row['created_at'] !== null ? (string) $row['created_at'] : null),
            ];
        }
    }

    usort($friends, static fn(array $a, array $b): int => compare_polish_strings($a['username'], $b['username']));

    return [
        'friends' => $friends,
        'incoming' => $incoming,
        'outgoing' => $outgoing,
        'pending_incoming_count' => count($incoming),
    ];
}

/**
 * Zwraca listę zaakceptowanych znajomych użytkownika (id + username).
 *
 * @return list<array{id: int, username: string}>
 */
function fetch_accepted_friends_simple(PDO $pdo, int $userId): array
{
    if ($userId <= 0) {
        return [];
    }

    $stmt = $pdo->prepare('
        SELECT
            u.id,
            u.username
        FROM friendships f
        INNER JOIN users u
            ON u.id = CASE WHEN f.user_low_id = ? THEN f.user_high_id ELSE f.user_low_id END
        WHERE (f.user_low_id = ? OR f.user_high_id = ?)
          AND f.status = \'accepted\'
          AND u.is_active = 1
        ORDER BY u.username ASC
    ');
    $stmt->execute([$userId, $userId, $userId]);

    $friends = [];
    foreach ($stmt->fetchAll() as $row) {
        $friends[] = [
            'id' => (int) $row['id'],
            'username' => (string) $row['username'],
        ];
    }

    return $friends;
}

/**
 * Wysyła zaproszenie do znajomych (po ID lub po loginie/nazwie użytkownika).
 * Jeśli druga osoba już wcześniej wysłała zaproszenie, relacja zostaje automatycznie zaakceptowana.
 *
 * @return array{ok: bool, message: string, status?: int, auto_accepted?: bool}
 */
function send_friend_request(PDO $pdo, int $userId, ?int $targetUserId = null, string $identifier = ''): array
{
    $targetUser = null;
    if ($targetUserId !== null && $targetUserId > 0) {
        $targetUser = find_active_user_by_id($pdo, $targetUserId);
    } elseif (trim($identifier) !== '') {
        $targetUser = find_user_by_login_or_username($pdo, $identifier);
    } else {
        return ['ok' => false, 'message' => tr('Podaj login (e-mail) lub nazwę użytkownika.', 'Enter an email (login) or username.'), 'status' => 422];
    }

    if ($targetUser === null) {
        return ['ok' => false, 'message' => tr('Nie znaleziono użytkownika o podanym loginie lub nazwie.', 'No user found with that login or username.'), 'status' => 404];
    }

    $targetId = $targetUser['id'];
    if ($targetId === $userId) {
        return ['ok' => false, 'message' => tr('Nie możesz dodać samego siebie do znajomych.', 'You cannot add yourself as a friend.'), 'status' => 422];
    }

    $lowId = min($userId, $targetId);
    $highId = max($userId, $targetId);

    $existingStmt = $pdo->prepare('
        SELECT id, requester_id, addressee_id, status
        FROM friendships
        WHERE user_low_id = ? AND user_high_id = ?
        LIMIT 1
    ');

    $resolveExisting = static function (array $existing) use ($pdo, $existingStmt, $lowId, $highId, $userId, $targetUser): array {
        if ($existing['status'] === 'accepted') {
            return ['ok' => false, 'message' => tr('Użytkownik :user jest już na Twojej liście znajomych.', ':user is already on your friends list.', ['user' => $targetUser['username']]), 'status' => 409];
        }

        if ((int) $existing['requester_id'] === $userId) {
            return ['ok' => false, 'message' => tr('Zaproszenie do użytkownika :user zostało już wysłane.', 'A friend request to :user has already been sent.', ['user' => $targetUser['username']]), 'status' => 409];
        }

        // Druga strona już zaprosiła — akceptujemy automatycznie (atomowo tylko gdy wciąż pending).
        $acceptStmt = $pdo->prepare('UPDATE friendships SET status = \'accepted\' WHERE id = ? AND status = \'pending\'');
        $acceptStmt->execute([(int) $existing['id']]);
        if ($acceptStmt->rowCount() > 0) {
            return [
                'ok' => true,
                'message' => tr('Użytkownik :user już Cię zaprosił — zostaliście znajomymi!', ':user had already sent you a request — you are now friends!', ['user' => $targetUser['username']]),
                'auto_accepted' => true,
            ];
        }

        $existingStmt->execute([$lowId, $highId]);
        $rechecked = $existingStmt->fetch();
        if ($rechecked !== false && $rechecked['status'] === 'accepted') {
            return ['ok' => false, 'message' => tr('Użytkownik :user jest już na Twojej liście znajomych.', ':user is already on your friends list.', ['user' => $targetUser['username']]), 'status' => 409];
        }

        return ['ok' => false, 'message' => tr('Zaproszenie zostało anulowane lub zmienione. Spróbuj ponownie.', 'The friend request was cancelled or changed. Please try again.'), 'status' => 409];
    };

    $existingStmt->execute([$lowId, $highId]);
    $existing = $existingStmt->fetch();

    if ($existing !== false) {
        return $resolveExisting($existing);
    }

    try {
        $insertStmt = $pdo->prepare('
            INSERT INTO friendships (user_low_id, user_high_id, requester_id, addressee_id, status)
            VALUES (?, ?, ?, ?, \'pending\')
        ');
        $insertStmt->execute([$lowId, $highId, $userId, $targetId]);
    } catch (PDOException $exception) {
        $isDuplicateKey = ((string) $exception->getCode() === '23000')
            || (isset($exception->errorInfo[1]) && (int) $exception->errorInfo[1] === 1062);

        if (!$isDuplicateKey) {
            throw $exception;
        }

        $existingStmt->execute([$lowId, $highId]);
        $racedRow = $existingStmt->fetch();
        if ($racedRow !== false) {
            return $resolveExisting($racedRow);
        }

        return [
            'ok' => false,
            'message' => 'Stan zaproszenia uległ zmianie. Spróbuj ponownie.',
            'status' => 409,
        ];
    }

    return [
        'ok' => true,
        'message' => tr('Wysłano zaproszenie do znajomych dla użytkownika :user.', 'Friend request sent to :user.', ['user' => $targetUser['username']]),
    ];
}

/**
 * Akceptuje przychodzące zaproszenie do znajomych.
 *
 * @return array{ok: bool, message: string, status?: int}
 */
function accept_friend_request(PDO $pdo, int $userId, int $friendshipId): array
{
    if ($friendshipId <= 0) {
        return ['ok' => false, 'message' => tr('Nieprawidłowe zaproszenie.', 'Invalid friend request.'), 'status' => 400];
    }

    $stmt = $pdo->prepare('
        SELECT f.id, f.status, f.addressee_id, u.username AS requester_username
        FROM friendships f
        INNER JOIN users u ON u.id = f.requester_id
        WHERE f.id = ?
        LIMIT 1
    ');
    $stmt->execute([$friendshipId]);
    $row = $stmt->fetch();

    if ($row === false || (int) $row['addressee_id'] !== $userId) {
        return ['ok' => false, 'message' => tr('Zaproszenie nie istnieje lub zostało już rozpatrzone.', 'This friend request does not exist or has already been handled.'), 'status' => 404];
    }

    if ($row['status'] === 'accepted') {
        return ['ok' => true, 'message' => tr('Jesteście już znajomymi.', 'You are already friends.')];
    }

    $updateStmt = $pdo->prepare('
        UPDATE friendships
        SET status = \'accepted\'
        WHERE id = ? AND addressee_id = ? AND status = \'pending\'
    ');
    $updateStmt->execute([$friendshipId, $userId]);

    if ($updateStmt->rowCount() === 0) {
        $stmt->execute([$friendshipId]);
        $rechecked = $stmt->fetch();
        if ($rechecked !== false && $rechecked['status'] === 'accepted' && (int) $rechecked['addressee_id'] === $userId) {
            return ['ok' => true, 'message' => 'Jesteście już znajomymi.'];
        }
        return ['ok' => false, 'message' => 'Zaproszenie nie istnieje lub zostało już rozpatrzone.', 'status' => 404];
    }

    return [
        'ok' => true,
        'message' => tr('Zaakceptowano zaproszenie od użytkownika :user.', 'Accepted friend request from :user.', ['user' => (string) $row['requester_username']]),
    ];
}

/**
 * Odrzuca przychodzące zaproszenie lub anuluje wysłane zaproszenie.
 *
 * @return array{ok: bool, message: string, status?: int}
 */
function remove_friend_request(PDO $pdo, int $userId, int $friendshipId): array
{
    if ($friendshipId <= 0) {
        return ['ok' => false, 'message' => tr('Nieprawidłowe zaproszenie.', 'Invalid friend request.'), 'status' => 400];
    }

    $stmt = $pdo->prepare('
        SELECT id, requester_id, addressee_id, status
        FROM friendships
        WHERE id = ?
        LIMIT 1
    ');
    $stmt->execute([$friendshipId]);
    $row = $stmt->fetch();

    if (
        $row === false ||
        ((int) $row['requester_id'] !== $userId && (int) $row['addressee_id'] !== $userId)
    ) {
        return ['ok' => false, 'message' => tr('Zaproszenie nie istnieje.', 'Friend request does not exist.'), 'status' => 404];
    }

    if ($row['status'] !== 'pending') {
        return ['ok' => false, 'message' => 'Zaproszenie zostało już rozpatrzone lub anulowane.', 'status' => 409];
    }

    $deleteStmt = $pdo->prepare('
        DELETE FROM friendships
        WHERE id = ?
          AND status = \'pending\'
          AND (requester_id = ? OR addressee_id = ?)
    ');
    $deleteStmt->execute([$friendshipId, $userId, $userId]);

    if ($deleteStmt->rowCount() === 0) {
        return ['ok' => false, 'message' => 'Zaproszenie zostało już rozpatrzone lub anulowane.', 'status' => 409];
    }

    $message = ((int) $row['requester_id'] === $userId)
        ? tr('Anulowano wysłane zaproszenie.', 'Sent friend request cancelled.')
        : tr('Odrzucono zaproszenie do znajomych.', 'Friend request declined.');

    return ['ok' => true, 'message' => $message];
}

/**
 * Usuwa użytkownika z listy zaakceptowanych znajomych.
 *
 * @return array{ok: bool, message: string, status?: int}
 */
function remove_friend(PDO $pdo, int $userId, int $friendUserId): array
{
    if ($friendUserId <= 0 || $friendUserId === $userId) {
        return ['ok' => false, 'message' => tr('Nieprawidłowy użytkownik.', 'Invalid user.'), 'status' => 400];
    }

    $lowId = min($userId, $friendUserId);
    $highId = max($userId, $friendUserId);

    $stmt = $pdo->prepare('
        DELETE FROM friendships
        WHERE user_low_id = ? AND user_high_id = ? AND status = \'accepted\'
    ');
    $stmt->execute([$lowId, $highId]);

    if ($stmt->rowCount() === 0) {
        return ['ok' => false, 'message' => tr('Ten użytkownik nie znajduje się na Twojej liście znajomych.', 'This user is not on your friends list.'), 'status' => 404];
    }

    return ['ok' => true, 'message' => tr('Usunięto użytkownika ze znajomych.', 'Removed user from friends.')];
}
