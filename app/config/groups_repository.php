<?php
declare(strict_types=1);

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/movies_repository.php';
require_once __DIR__ . '/social_repository.php';
require_once __DIR__ . '/ml_client.php';

const TEMP_GROUP_TTL_HOURS = 6;
const GROUP_INVITE_CODE_LENGTH = 8;
const GROUP_INVITE_CODE_ALPHABET = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
const GROUP_MATCH_LIST_SIZE = 5;
const GROUP_MAX_MEMBERS = 50;

/**
 * Sprawdza raz na żądanie, czy tabela watch_groups ma kolumnę current_movies_json (migracja 010).
 */
function watch_groups_has_movies_json_column(PDO $pdo): bool
{
    static $hasColumn = null;
    if ($hasColumn !== null) {
        return $hasColumn;
    }

    $hasColumn = false;
    try {
        $stmt = $pdo->query("SHOW COLUMNS FROM watch_groups LIKE 'current_movies_json'");
        $hasColumn = $stmt->fetch() !== false;
    } catch (PDOException $exception) {
        error_log('MovieMatch watch_groups_has_movies_json_column error: ' . $exception->getMessage());
    }

    return $hasColumn;
}

/**
 * Parsuje zapisaną listę proponowanych filmów grupy z kolumny current_movies_json
 * (z fallbackiem na pojedynczy current_movie_id dla zgodności wstecznej).
 *
 * @return list<array{movie_id: int, match_percent: ?int, reason: ?string}>
 */
function parse_group_current_movies_raw(
    ?string $json,
    ?int $fallbackMovieId = null,
    ?int $fallbackMatchPercent = null,
    ?string $fallbackReason = null
): array {
    $items = [];
    $seenIds = [];

    if ($json !== null && trim($json) !== '') {
        $decoded = json_decode($json, true);
        if (is_array($decoded)) {
            foreach ($decoded as $entry) {
                if (!is_array($entry) || !isset($entry['movie_id']) || !is_numeric($entry['movie_id'])) {
                    continue;
                }
                $mid = (int) $entry['movie_id'];
                if ($mid <= 0 || isset($seenIds[$mid])) {
                    continue;
                }
                $seenIds[$mid] = true;
                $items[] = [
                    'movie_id' => $mid,
                    'match_percent' => isset($entry['match_percent']) && is_numeric($entry['match_percent'])
                        ? max(0, min(100, (int) round((float) $entry['match_percent'])))
                        : null,
                    'reason' => isset($entry['reason']) && is_string($entry['reason']) && trim($entry['reason']) !== ''
                        ? utf8_substr(trim($entry['reason']), 0, 255)
                        : null,
                ];
                if (count($items) >= GROUP_MATCH_LIST_SIZE) {
                    break;
                }
            }
        }
    }

    if ($items === [] && $fallbackMovieId !== null && $fallbackMovieId > 0) {
        $items[] = [
            'movie_id' => $fallbackMovieId,
            'match_percent' => $fallbackMatchPercent,
            'reason' => $fallbackReason,
        ];
    }

    return $items;
}

/**
 * Usuwa wygasłe grupy tymczasowe (nieaktywne dłużej niż 6 godzin).
 */
function purge_expired_temporary_groups(PDO $pdo): void
{
    static $purgedThisRequest = false;
    if ($purgedThisRequest) {
        return;
    }
    $purgedThisRequest = true;

    try {
        $pdo->exec('
            DELETE FROM watch_groups
            WHERE is_temporary = 1
              AND last_activity_at < (NOW() - INTERVAL 6 HOUR)
        ');
    } catch (PDOException $exception) {
        error_log('MovieMatch purge_expired_temporary_groups error: ' . $exception->getMessage());
    }
}

/**
 * Normalizuje kod zaproszenia — obsługuje zarówno sam kod (np. A7K9-M2PX),
 * jak i wklejony pełny link zaproszeniowy (np. .../join_group.php?code=A7K9M2PX).
 */
function normalize_invite_code(string $rawInput): string
{
    $trimmed = trim($rawInput);
    if ($trimmed === '') {
        return '';
    }

    if (str_contains($trimmed, 'code=')) {
        $queryString = parse_url($trimmed, PHP_URL_QUERY);
        if (is_string($queryString) && $queryString !== '') {
            parse_str($queryString, $parsed);
            if (isset($parsed['code']) && is_string($parsed['code'])) {
                $trimmed = $parsed['code'];
            }
        }
    }

    $upper = strtoupper($trimmed);
    $clean = preg_replace('/[^A-Z0-9]/', '', $upper);
    return is_string($clean) ? substr($clean, 0, 16) : '';
}

/**
 * Generuje kryptograficznie losowy, unikalny kod zaproszenia do lobby/grupy.
 */
function generate_unique_invite_code(PDO $pdo): string
{
    $alphabet = GROUP_INVITE_CODE_ALPHABET;
    $maxIndex = strlen($alphabet) - 1;
    $checkStmt = $pdo->prepare('SELECT 1 FROM watch_groups WHERE invite_code = ? LIMIT 1');

    for ($attempt = 0; $attempt < 20; $attempt++) {
        $code = '';
        for ($i = 0; $i < GROUP_INVITE_CODE_LENGTH; $i++) {
            $code .= $alphabet[random_int(0, $maxIndex)];
        }
        $checkStmt->execute([$code]);
        if ($checkStmt->fetchColumn() === false) {
            return $code;
        }
    }

    throw new RuntimeException(tr('Nie udało się wygenerować unikalnego kodu zaproszenia.', 'Failed to generate a unique invite code.'));
}

/**
 * Buduje pełny adres URL zaproszenia do grupy (do skopiowania 1 kliknięciem).
 */
function build_group_invite_url(string $inviteCode): string
{
    $scheme = is_https_request() ? 'https' : 'http';
    $host = (string) ($_SERVER['HTTP_HOST'] ?? '127.0.0.1:8000');
    $scriptName = str_replace('\\', '/', (string) ($_SERVER['SCRIPT_NAME'] ?? '/index.php'));
    $dir = dirname($scriptName);

    // Jeśli wywołano z /api/*.php, cofamy się do katalogu głównego aplikacji.
    if (str_ends_with($dir, '/api')) {
        $dir = dirname($dir);
    }
    if ($dir === '/' || $dir === '.' || $dir === '\\') {
        $dir = '';
    }

    return $scheme . '://' . $host . $dir . '/join_group.php?code=' . rawurlencode($inviteCode);
}

/**
 * Odmienia słowo "osoba" w języku polskim.
 */
function format_polish_member_count(int $count): string
{
    if (is_english()) {
        return $count === 1 ? '1 member' : $count . ' members';
    }
    if ($count === 1) {
        return '1 osoba';
    }
    $mod100 = $count % 100;
    $mod10 = $count % 10;
    if ($mod10 >= 2 && $mod10 <= 4 && !($mod100 >= 12 && $mod100 <= 14)) {
        return $count . ' osoby';
    }
    return $count . ' osób';
}

/**
 * Formatuje pozostały czas ważności tymczasowego lobby (6h od ostatniej aktywności).
 */
function format_temporary_expiry_label(int $remainingSeconds): string
{
    if ($remainingSeconds <= 0) {
        return tr('Wygasa wkrótce', 'Expires soon');
    }

    $hours = intdiv($remainingSeconds, 3600);
    $minutes = intdiv($remainingSeconds % 3600, 60);

    if (is_english()) {
        if ($hours >= 1) {
            return $minutes > 0
                ? sprintf('Expires in %dh %dm', $hours, $minutes)
                : sprintf('Expires in %dh', $hours);
        }
        return sprintf('Expires in %d min', max(1, $minutes));
    }

    if ($hours >= 1) {
        return $minutes > 0
            ? sprintf('Wygasa za %d godz. %d min', $hours, $minutes)
            : sprintf('Wygasa za %d godz.', $hours);
    }

    return sprintf('Wygasa za %d min', max(1, $minutes));
}

/**
 * Waliduje nazwę grupy/lobby (2–80 znaków).
 */
function validate_group_name(string $rawName): ?string
{
    $clean = trim(preg_replace('/\s+/u', ' ', $rawName) ?? '');
    $len = utf8_strlen($clean);
    if ($len < 2 || $len > 80) {
        return null;
    }
    return $clean;
}

/**
 * Podbija wersję stanu i znacznik aktywności grupy (dla pollingu i 6h TTL).
 */
function touch_watch_group(PDO $pdo, int $groupId): void
{
    $stmt = $pdo->prepare('
        UPDATE watch_groups
        SET state_version = state_version + 1,
            last_activity_at = NOW()
        WHERE id = ?
    ');
    $stmt->execute([$groupId]);
}

/**
 * Tworzy nową grupę stałą lub tymczasowe lobby. Twórca automatycznie zostaje administratorem.
 *
 * @return array{ok: bool, message: string, group_id?: int, invite_code?: string, status?: int}
 */
function create_watch_group(PDO $pdo, int $creatorId, string $rawName, bool $isTemporary): array
{
    purge_expired_temporary_groups($pdo);

    $name = validate_group_name($rawName);
    if ($name === null) {
        return [
            'ok' => false,
            'message' => tr('Nazwa grupy musi mieć od 2 do 80 znaków.', 'Group name must be between 2 and 80 characters.'),
            'status' => 422,
        ];
    }

    $inviteCode = generate_unique_invite_code($pdo);

    $pdo->beginTransaction();
    try {
        $insertGroup = $pdo->prepare('
            INSERT INTO watch_groups (name, invite_code, is_temporary, created_by, state_version, last_activity_at)
            VALUES (?, ?, ?, ?, 1, NOW())
        ');
        $insertGroup->execute([$name, $inviteCode, $isTemporary ? 1 : 0, $creatorId]);
        $groupId = (int) $pdo->lastInsertId();

        $insertAdmin = $pdo->prepare('
            INSERT INTO group_members (group_id, user_id, role)
            VALUES (?, ?, \'admin\')
        ');
        $insertAdmin->execute([$groupId, $creatorId]);

        $pdo->commit();

        return [
            'ok' => true,
            'message' => $isTemporary
                ? tr('Utworzono tymczasowe lobby ":name". Udostępnij kod lub link znajomym.', 'Temporary lobby ":name" created. Share the code or link with your friends.', ['name' => $name])
                : tr('Utworzono grupę ":name". Jesteś jej administratorem.', 'Group ":name" created. You are its admin.', ['name' => $name]),
            'group_id' => $groupId,
            'invite_code' => $inviteCode,
        ];
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $exception;
    }
}

/**
 * Pobiera listę aktywnych grup i lobby, do których należy użytkownik.
 *
 * @return list<array<string, mixed>>
 */
function fetch_user_groups(PDO $pdo, int $userId): array
{
    if ($userId <= 0) {
        return [];
    }

    purge_expired_temporary_groups($pdo);

    $titleExpr = sql_movie_title_expr($pdo, 'm');
    $stmt = $pdo->prepare("
        SELECT
            g.id,
            g.name,
            g.invite_code,
            g.is_temporary,
            g.last_activity_at,
            g.current_movie_id,
            g.current_match_percent,
            GREATEST(0, TIMESTAMPDIFF(SECOND, NOW(), DATE_ADD(g.last_activity_at, INTERVAL 6 HOUR))) AS remaining_seconds,
            gm.role AS my_role,
            {$titleExpr} AS current_movie_title,
            (SELECT COUNT(*) FROM group_members gm2 WHERE gm2.group_id = g.id) AS member_count,
            (SELECT COUNT(*) FROM group_member_requests gmr WHERE gmr.group_id = g.id AND gmr.status = 'pending') AS pending_requests_count
        FROM group_members gm
        INNER JOIN watch_groups g ON g.id = gm.group_id
        LEFT JOIN movies m ON m.id = g.current_movie_id
        WHERE gm.user_id = ?
        ORDER BY g.last_activity_at DESC, g.id DESC
    ");
    $stmt->execute([$userId]);

    $groups = [];
    foreach ($stmt->fetchAll() as $row) {
        $isTemporary = (int) $row['is_temporary'] === 1;
        $memberCount = (int) $row['member_count'];
        $remainingSeconds = (int) $row['remaining_seconds'];
        $myRole = (string) $row['my_role'];

        $summaryParts = [
            $isTemporary ? tr('Lobby tymczasowe', 'Temporary lobby') : tr('Grupa stała', 'Permanent group'),
            format_polish_member_count($memberCount),
        ];
        if ($isTemporary) {
            $summaryParts[] = format_temporary_expiry_label($remainingSeconds);
        }

        $groups[] = [
            'id' => (int) $row['id'],
            'name' => (string) $row['name'],
            'invite_code' => (string) $row['invite_code'],
            'is_temporary' => $isTemporary,
            'role' => $myRole,
            'is_admin' => $myRole === 'admin',
            'member_count' => $memberCount,
            'member_count_label' => format_polish_member_count($memberCount),
            'remaining_seconds' => $isTemporary ? $remainingSeconds : null,
            'expiry_label' => $isTemporary ? format_temporary_expiry_label($remainingSeconds) : null,
            'summary' => implode(' · ', $summaryParts),
            'pending_requests_count' => $myRole === 'admin' ? (int) $row['pending_requests_count'] : 0,
            'current_movie_title' => $row['current_movie_title'] !== null ? (string) $row['current_movie_title'] : null,
            'current_match_percent' => $row['current_match_percent'] !== null ? (int) $row['current_match_percent'] : null,
        ];
    }

    return $groups;
}

/**
 * Wyszukuje grupę po kodzie zaproszenia (do podglądu zaproszenia lub dołączenia).
 *
 * @return array<string, mixed>|null
 */
function fetch_group_by_invite_code(PDO $pdo, string $rawCode): ?array
{
    purge_expired_temporary_groups($pdo);

    $code = normalize_invite_code($rawCode);
    if ($code === '') {
        return null;
    }

    $stmt = $pdo->prepare('
        SELECT
            g.id,
            g.name,
            g.invite_code,
            g.is_temporary,
            GREATEST(0, TIMESTAMPDIFF(SECOND, NOW(), DATE_ADD(g.last_activity_at, INTERVAL 6 HOUR))) AS remaining_seconds,
            u.username AS creator_username,
            (SELECT COUNT(*) FROM group_members gm WHERE gm.group_id = g.id) AS member_count
        FROM watch_groups g
        LEFT JOIN users u ON u.id = g.created_by
        WHERE g.invite_code = ?
        LIMIT 1
    ');
    $stmt->execute([$code]);
    $row = $stmt->fetch();

    if ($row === false) {
        return null;
    }

    $isTemporary = (int) $row['is_temporary'] === 1;
    $memberCount = (int) $row['member_count'];
    $remainingSeconds = (int) $row['remaining_seconds'];

    $summaryParts = [
        $isTemporary ? tr('Lobby tymczasowe', 'Temporary lobby') : tr('Grupa stała', 'Permanent group'),
        format_polish_member_count($memberCount),
    ];
    if ($isTemporary) {
        $summaryParts[] = format_temporary_expiry_label($remainingSeconds);
    }

    return [
        'id' => (int) $row['id'],
        'name' => (string) $row['name'],
        'invite_code' => (string) $row['invite_code'],
        'is_temporary' => $isTemporary,
        'member_count' => $memberCount,
        'creator_username' => $row['creator_username'] !== null ? (string) $row['creator_username'] : 'Administrator',
        'summary' => implode(' · ', $summaryParts),
        'expiry_label' => $isTemporary ? format_temporary_expiry_label($remainingSeconds) : null,
    ];
}

/**
 * Sprawdza członkostwo użytkownika w aktywnej grupie i zwraca dane grupy + rolę.
 *
 * @return array<string, mixed>|null
 */
function fetch_group_membership(PDO $pdo, int $groupId, int $userId): ?array
{
    if ($groupId <= 0 || $userId <= 0) {
        return null;
    }

    purge_expired_temporary_groups($pdo);

    $hasMoviesJson = watch_groups_has_movies_json_column($pdo);
    $selectMoviesJson = $hasMoviesJson ? 'g.current_movies_json,' : 'NULL AS current_movies_json,';

    $stmt = $pdo->prepare("
        SELECT
            g.id,
            g.name,
            g.invite_code,
            g.is_temporary,
            g.created_by,
            g.current_movie_id,
            g.current_match_percent,
            g.current_match_reason,
            $selectMoviesJson
            g.current_movie_picked_by,
            g.current_movie_updated_at,
            g.state_version,
            g.last_activity_at,
            GREATEST(0, TIMESTAMPDIFF(SECOND, NOW(), DATE_ADD(g.last_activity_at, INTERVAL 6 HOUR))) AS remaining_seconds,
            gm.role
        FROM watch_groups g
        INNER JOIN group_members gm ON gm.group_id = g.id AND gm.user_id = ?
        WHERE g.id = ?
        LIMIT 1
    ");
    $stmt->execute([$userId, $groupId]);
    $row = $stmt->fetch();

    if ($row === false) {
        return null;
    }

    $currentMovieId = $row['current_movie_id'] !== null ? (int) $row['current_movie_id'] : null;
    $currentMatchPercent = $row['current_match_percent'] !== null ? (int) $row['current_match_percent'] : null;
    $currentMatchReason = $row['current_match_reason'] !== null ? (string) $row['current_match_reason'] : null;
    $currentMoviesRaw = parse_group_current_movies_raw(
        $row['current_movies_json'] !== null ? (string) $row['current_movies_json'] : null,
        $currentMovieId,
        $currentMatchPercent,
        $currentMatchReason
    );

    return [
        'id' => (int) $row['id'],
        'name' => (string) $row['name'],
        'invite_code' => (string) $row['invite_code'],
        'is_temporary' => (int) $row['is_temporary'] === 1,
        'created_by' => $row['created_by'] !== null ? (int) $row['created_by'] : null,
        'current_movie_id' => $currentMovieId,
        'current_match_percent' => $currentMatchPercent,
        'current_match_reason' => $currentMatchReason,
        'current_movies_raw' => $currentMoviesRaw,
        'current_movie_picked_by' => $row['current_movie_picked_by'] !== null ? (int) $row['current_movie_picked_by'] : null,
        'current_movie_updated_at' => $row['current_movie_updated_at'] !== null ? (string) $row['current_movie_updated_at'] : null,
        'state_version' => (int) $row['state_version'],
        'last_activity_at' => (string) $row['last_activity_at'],
        'remaining_seconds' => (int) $row['remaining_seconds'],
        'role' => (string) $row['role'],
        'is_admin' => (string) $row['role'] === 'admin',
    ];
}

/**
 * Sprawdza raz na żądanie, czy tabela group_invitations istnieje (migracja 009).
 */
function group_invitations_table_exists(PDO $pdo): bool
{
    static $exists = null;
    if ($exists !== null) {
        return $exists;
    }

    $exists = false;
    try {
        $stmt = $pdo->query("SHOW TABLES LIKE 'group_invitations'");
        $exists = $stmt->fetch() !== false;
    } catch (PDOException $exception) {
        error_log('MovieMatch group_invitations_table_exists error: ' . $exception->getMessage());
    }

    return $exists;
}

/**
 * Pobiera oczekujące zaproszenia do grup dla zalogowanego użytkownika (wymagają jego akceptacji).
 *
 * @return list<array<string, mixed>>
 */
function fetch_incoming_group_invitations(PDO $pdo, int $userId): array
{
    if ($userId <= 0 || !group_invitations_table_exists($pdo)) {
        return [];
    }

    purge_expired_temporary_groups($pdo);

    $stmt = $pdo->prepare('
        SELECT
            gi.id AS invitation_id,
            gi.created_at,
            g.id AS group_id,
            g.name AS group_name,
            g.is_temporary,
            GREATEST(0, TIMESTAMPDIFF(SECOND, NOW(), DATE_ADD(g.last_activity_at, INTERVAL 6 HOUR))) AS remaining_seconds,
            u.username AS invited_by_username,
            (SELECT COUNT(*) FROM group_members gm WHERE gm.group_id = g.id) AS member_count
        FROM group_invitations gi
        INNER JOIN watch_groups g ON g.id = gi.group_id
        INNER JOIN users u ON u.id = gi.invited_by_user_id
        WHERE gi.invited_user_id = ?
          AND gi.status = \'pending\'
          AND NOT EXISTS (
              SELECT 1 FROM group_members gm2
              WHERE gm2.group_id = g.id AND gm2.user_id = ?
          )
        ORDER BY gi.created_at DESC
    ');
    $stmt->execute([$userId, $userId]);

    $invites = [];
    foreach ($stmt->fetchAll() as $row) {
        $isTemporary = (int) $row['is_temporary'] === 1;
        $memberCount = (int) $row['member_count'];
        $remainingSeconds = (int) $row['remaining_seconds'];

        $summaryParts = [
            $isTemporary ? tr('Lobby tymczasowe', 'Temporary lobby') : tr('Grupa stała', 'Permanent group'),
            format_polish_member_count($memberCount),
        ];
        if ($isTemporary) {
            $summaryParts[] = format_temporary_expiry_label($remainingSeconds);
        }

        $invites[] = [
            'id' => (int) $row['invitation_id'],
            'group_id' => (int) $row['group_id'],
            'group_name' => (string) $row['group_name'],
            'is_temporary' => $isTemporary,
            'member_count' => $memberCount,
            'summary' => implode(' · ', $summaryParts),
            'invited_by_username' => (string) $row['invited_by_username'],
            'created_at' => format_timestamp_iso($row['created_at'] !== null ? (string) $row['created_at'] : null),
        ];
    }

    return $invites;
}

/**
 * Zaproszony użytkownik potwierdza (akceptuje) lub odrzuca zaproszenie do grupy.
 *
 * @return array{ok: bool, message: string, group_id?: int, status?: int}
 */
function respond_to_group_invitation(PDO $pdo, int $userId, int $invitationId, string $decision): array
{
    if (!group_invitations_table_exists($pdo)) {
        return ['ok' => false, 'message' => tr('Brakuje tabeli zaproszeń. Uruchom migrację 009_group_invitations.sql.', 'Invitations table is missing. Run migration 009_group_invitations.sql.'), 'status' => 500];
    }

    if ($invitationId <= 0 || ($decision !== 'accept' && $decision !== 'decline')) {
        return ['ok' => false, 'message' => tr('Nieprawidłowa akcja zaproszenia.', 'Invalid invitation action.'), 'status' => 400];
    }

    purge_expired_temporary_groups($pdo);

    $pdo->beginTransaction();
    try {
        $findInvStmt = $pdo->prepare('
            SELECT group_id
            FROM group_invitations
            WHERE id = ? AND invited_user_id = ?
            LIMIT 1
        ');
        $findInvStmt->execute([$invitationId, $userId]);
        $invRow = $findInvStmt->fetch();

        if ($invRow === false) {
            $pdo->rollBack();
            return ['ok' => false, 'message' => 'Zaproszenie nie istnieje, wygasło lub zostało już rozpatrzone.', 'status' => 404];
        }

        $groupId = (int) $invRow['group_id'];

        $lockGroupStmt = $pdo->prepare('SELECT id, name FROM watch_groups WHERE id = ? FOR UPDATE');
        $lockGroupStmt->execute([$groupId]);
        $groupRow = $lockGroupStmt->fetch();

        if ($groupRow === false) {
            $pdo->rollBack();
            return ['ok' => false, 'message' => 'Zaproszenie nie istnieje, wygasło lub zostało już rozpatrzone.', 'status' => 404];
        }

        $groupName = (string) $groupRow['name'];

        if ($decision === 'accept') {
            $claimStmt = $pdo->prepare('
                UPDATE group_invitations
                SET status = \'accepted\', responded_at = NOW()
                WHERE id = ? AND invited_user_id = ? AND status = \'pending\'
            ');
            $claimStmt->execute([$invitationId, $userId]);

            if ($claimStmt->rowCount() === 0) {
                $pdo->rollBack();
                return ['ok' => false, 'message' => 'Zaproszenie nie istnieje, wygasło lub zostało już rozpatrzone.', 'status' => 404];
            }

            $alreadyMemberStmt = $pdo->prepare('
                SELECT 1
                FROM group_members
                WHERE group_id = ? AND user_id = ?
                LIMIT 1
            ');
            $alreadyMemberStmt->execute([$groupId, $userId]);
            $alreadyMember = $alreadyMemberStmt->fetchColumn() !== false;

            if (!$alreadyMember) {
                $countStmt = $pdo->prepare('SELECT COUNT(*) FROM group_members WHERE group_id = ?');
                $countStmt->execute([$groupId]);
                $memberCount = (int) $countStmt->fetchColumn();

                if ($memberCount >= GROUP_MAX_MEMBERS) {
                    $pdo->rollBack();
                    return [
                        'ok' => false,
                        'message' => 'Grupa osiągnęła maksymalny limit ' . GROUP_MAX_MEMBERS . ' członków.',
                        'status' => 409,
                    ];
                }

                $pdo->prepare('
                    INSERT IGNORE INTO group_members (group_id, user_id, role)
                    VALUES (?, ?, \'member\')
                ')->execute([$groupId, $userId]);
            }

            $pdo->prepare('
                UPDATE group_invitations
                SET status = \'accepted\', responded_at = NOW()
                WHERE group_id = ? AND invited_user_id = ? AND status = \'pending\'
            ')->execute([$groupId, $userId]);

            touch_watch_group($pdo, $groupId);
            $pdo->commit();

            return [
                'ok' => true,
                'message' => tr('Zaakceptowano zaproszenie — dołączono do grupy ":name".', 'Invitation accepted — you joined ":name".', ['name' => $groupName]),
                'group_id' => $groupId,
            ];
        }

        $statusStmt = $pdo->prepare('
            SELECT status
            FROM group_invitations
            WHERE id = ? AND group_id = ? AND invited_user_id = ?
            LIMIT 1
        ');
        $statusStmt->execute([$invitationId, $groupId, $userId]);
        $invStatus = $statusStmt->fetchColumn();

        if ($invStatus !== 'pending') {
            $pdo->rollBack();
            return ['ok' => false, 'message' => 'Zaproszenie nie istnieje, wygasło lub zostało już rozpatrzone.', 'status' => 404];
        }

        $declineStmt = $pdo->prepare('
            UPDATE group_invitations
            SET status = \'declined\', responded_at = NOW()
            WHERE group_id = ? AND invited_user_id = ? AND status = \'pending\'
        ');
        $declineStmt->execute([$groupId, $userId]);

        if ($declineStmt->rowCount() === 0) {
            $pdo->rollBack();
            return ['ok' => false, 'message' => 'Zaproszenie nie istnieje, wygasło lub zostało już rozpatrzone.', 'status' => 404];
        }

        touch_watch_group($pdo, $groupId);
        $pdo->commit();

        return [
            'ok' => true,
            'message' => tr('Odrzucono zaproszenie do grupy ":name".', 'Declined invitation to ":name".', ['name' => $groupName]),
        ];
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $exception;
    }
}

/**
 * Administrator anuluje wysłane, jeszcze niepotwierdzone zaproszenie do grupy.
 *
 * @return array{ok: bool, message: string, status?: int}
 */
function cancel_group_invitation(PDO $pdo, int $groupId, int $adminUserId, int $invitationId): array
{
    $membership = fetch_group_membership($pdo, $groupId, $adminUserId);
    if ($membership === null) {
        return ['ok' => false, 'message' => tr('Grupa nie istnieje lub nie masz do niej dostępu.', 'Group does not exist or you do not have access to it.'), 'status' => 404];
    }
    if (!$membership['is_admin']) {
        return ['ok' => false, 'message' => tr('Tylko administrator grupy może anulować zaproszenia.', 'Only the group admin can cancel invitations.'), 'status' => 403];
    }
    if (!group_invitations_table_exists($pdo)) {
        return ['ok' => false, 'message' => tr('Brakuje tabeli zaproszeń (migracja 009).', 'Invitations table is missing (migration 009).'), 'status' => 500];
    }

    $del = $pdo->prepare('
        DELETE FROM group_invitations
        WHERE id = ? AND group_id = ? AND status = \'pending\'
    ');
    $del->execute([$invitationId, $groupId]);

    if ($del->rowCount() === 0) {
        return ['ok' => false, 'message' => tr('Nie znaleziono oczekującego zaproszenia do anulowania.', 'No pending invitation found to cancel.'), 'status' => 404];
    }

    touch_watch_group($pdo, $groupId);
    return ['ok' => true, 'message' => tr('Anulowano zaproszenie do grupy.', 'Group invitation cancelled.')];
}

/**
 * Dołącza zalogowanego użytkownika do grupy/lobby po losowym kodzie lub linku.
 *
 * @return array{ok: bool, message: string, group_id?: int, already_member?: bool, status?: int}
 */
function join_group_by_code(PDO $pdo, int $userId, string $rawCode): array
{
    $group = fetch_group_by_invite_code($pdo, $rawCode);
    if ($group === null) {
        return [
            'ok' => false,
            'message' => tr('Nieprawidłowy kod zaproszenia lub lobby wygasło.', 'Invalid invite code or the lobby has expired.'),
            'status' => 404,
        ];
    }

    $groupId = (int) $group['id'];
    $hasInvitationsTable = group_invitations_table_exists($pdo);

    $pdo->beginTransaction();
    try {
        $lockGroupStmt = $pdo->prepare('SELECT id, name FROM watch_groups WHERE id = ? FOR UPDATE');
        $lockGroupStmt->execute([$groupId]);
        $lockedGroup = $lockGroupStmt->fetch();
        if ($lockedGroup === false) {
            $pdo->rollBack();
            return [
                'ok' => false,
                'message' => 'Nieprawidłowy kod zaproszenia lub lobby wygasło.',
                'status' => 404,
            ];
        }

        $groupName = (string) $lockedGroup['name'];

        $existingStmt = $pdo->prepare('
            SELECT 1
            FROM group_members
            WHERE group_id = ? AND user_id = ?
            LIMIT 1
        ');
        $existingStmt->execute([$groupId, $userId]);
        if ($existingStmt->fetchColumn() !== false) {
            $pdo->rollBack();
            return [
                'ok' => true,
                'message' => 'Jesteś już uczestnikiem grupy "' . $groupName . '".',
                'group_id' => $groupId,
                'already_member' => true,
            ];
        }

        $countStmt = $pdo->prepare('SELECT COUNT(*) FROM group_members WHERE group_id = ?');
        $countStmt->execute([$groupId]);
        $memberCount = (int) $countStmt->fetchColumn();
        if ($memberCount >= GROUP_MAX_MEMBERS) {
            $pdo->rollBack();
            return [
                'ok' => false,
                'message' => 'Grupa osiągnęła maksymalny limit ' . GROUP_MAX_MEMBERS . ' członków.',
                'status' => 409,
            ];
        }

        $insert = $pdo->prepare('
            INSERT IGNORE INTO group_members (group_id, user_id, role)
            VALUES (?, ?, \'member\')
        ');
        $insert->execute([$groupId, $userId]);

        // Jeśli istniała oczekująca prośba lub zaproszenie dla tego użytkownika, oznacz je jako zrealizowane.
        $resolveReq = $pdo->prepare('
            UPDATE group_member_requests
            SET status = \'approved\', reviewed_at = NOW()
            WHERE group_id = ? AND target_user_id = ? AND status = \'pending\'
        ');
        $resolveReq->execute([$groupId, $userId]);

        if ($hasInvitationsTable) {
            $resolveInv = $pdo->prepare('
                UPDATE group_invitations
                SET status = \'accepted\', responded_at = NOW()
                WHERE group_id = ? AND invited_user_id = ? AND status = \'pending\'
            ');
            $resolveInv->execute([$groupId, $userId]);
        }

        touch_watch_group($pdo, $groupId);
        $pdo->commit();
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $exception;
    }

    return [
        'ok' => true,
        'message' => tr('Dołączono do grupy ":name".', 'Joined group ":name".', ['name' => $groupName]),
        'group_id' => $groupId,
        'already_member' => false,
    ];
}

/**
 * Administrator wysyła zaproszenie do grupy (po ID lub loginie/nazwie użytkownika).
 * Zaproszona osoba musi potwierdzić zaproszenie, zanim dołączy do grupy.
 *
 * @return array{ok: bool, message: string, status?: int}
 */
function add_member_to_group_as_admin(
    PDO $pdo,
    int $groupId,
    int $adminUserId,
    ?int $targetUserId = null,
    string $identifier = ''
): array {
    $membership = fetch_group_membership($pdo, $groupId, $adminUserId);
    if ($membership === null) {
        return ['ok' => false, 'message' => tr('Grupa nie istnieje lub nie masz do niej dostępu.', 'Group does not exist or you do not have access to it.'), 'status' => 404];
    }
    if (!$membership['is_admin']) {
        return ['ok' => false, 'message' => tr('Tylko administrator grupy może bezpośrednio zapraszać użytkowników.', 'Only the group admin can invite users directly.'), 'status' => 403];
    }
    if (!group_invitations_table_exists($pdo)) {
        return ['ok' => false, 'message' => tr('Brakuje tabeli zaproszeń. Uruchom migrację 009_group_invitations.sql.', 'Invitations table is missing. Run migration 009_group_invitations.sql.'), 'status' => 500];
    }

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

    $pdo->beginTransaction();
    try {
        $lockGroupStmt = $pdo->prepare('SELECT id FROM watch_groups WHERE id = ? FOR UPDATE');
        $lockGroupStmt->execute([$groupId]);
        if ($lockGroupStmt->fetchColumn() === false) {
            $pdo->rollBack();
            return ['ok' => false, 'message' => 'Grupa nie istnieje lub nie masz do niej dostępu.', 'status' => 404];
        }

        $callerRoleStmt = $pdo->prepare('SELECT role FROM group_members WHERE group_id = ? AND user_id = ? LIMIT 1');
        $callerRoleStmt->execute([$groupId, $adminUserId]);
        $callerRole = $callerRoleStmt->fetchColumn();
        if ($callerRole === false) {
            $pdo->rollBack();
            return ['ok' => false, 'message' => 'Grupa nie istnieje lub nie masz do niej dostępu.', 'status' => 404];
        }
        if ($callerRole !== 'admin') {
            $pdo->rollBack();
            return ['ok' => false, 'message' => 'Tylko administrator grupy może bezpośrednio zapraszać użytkowników.', 'status' => 403];
        }

        $targetMemberStmt = $pdo->prepare('
            SELECT 1
            FROM group_members
            WHERE group_id = ? AND user_id = ?
            LIMIT 1
        ');
        $targetMemberStmt->execute([$groupId, $targetId]);
        if ($targetMemberStmt->fetchColumn() !== false) {
            $pdo->rollBack();
            return ['ok' => false, 'message' => 'Użytkownik ' . $targetUser['username'] . ' należy już do tej grupy.', 'status' => 409];
        }

        $countStmt = $pdo->prepare('SELECT COUNT(*) FROM group_members WHERE group_id = ?');
        $countStmt->execute([$groupId]);
        if ((int) $countStmt->fetchColumn() >= GROUP_MAX_MEMBERS) {
            $pdo->rollBack();
            return [
                'ok' => false,
                'message' => 'Grupa osiągnęła maksymalny limit ' . GROUP_MAX_MEMBERS . ' członków.',
                'status' => 409,
            ];
        }

        $dupInvStmt = $pdo->prepare('
            SELECT id
            FROM group_invitations
            WHERE group_id = ? AND invited_user_id = ? AND status = \'pending\'
            LIMIT 1
        ');
        $dupInvStmt->execute([$groupId, $targetId]);
        if ($dupInvStmt->fetch() !== false) {
            $pdo->rollBack();
            return [
                'ok' => false,
                'message' => 'Użytkownik ' . $targetUser['username'] . ' ma już wysłane zaproszenie i musi je potwierdzić.',
                'status' => 409,
            ];
        }

        $insertInv = $pdo->prepare('
            INSERT INTO group_invitations (group_id, invited_user_id, invited_by_user_id, status)
            VALUES (?, ?, ?, \'pending\')
        ');
        $insertInv->execute([$groupId, $targetId, $adminUserId]);

        $resolveReq = $pdo->prepare('
            UPDATE group_member_requests
            SET status = \'approved\', reviewed_by_user_id = ?, reviewed_at = NOW()
            WHERE group_id = ? AND target_user_id = ? AND status = \'pending\'
        ');
        $resolveReq->execute([$adminUserId, $groupId, $targetId]);

        touch_watch_group($pdo, $groupId);
        $pdo->commit();
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $exception;
    }

    return [
        'ok' => true,
        'message' => tr('Wysłano zaproszenie do grupy dla użytkownika :user (czeka na jego potwierdzenie).', 'Group invitation sent to :user (awaiting their confirmation).', ['user' => $targetUser['username']]),
    ];
}

/**
 * Administrator usuwa członka z grupy.
 *
 * @return array{ok: bool, message: string, status?: int}
 */
function remove_member_from_group_as_admin(PDO $pdo, int $groupId, int $adminUserId, int $targetUserId): array
{
    $membership = fetch_group_membership($pdo, $groupId, $adminUserId);
    if ($membership === null) {
        return ['ok' => false, 'message' => tr('Grupa nie istnieje lub nie masz do niej dostępu.', 'Group does not exist or you do not have access to it.'), 'status' => 404];
    }
    if (!$membership['is_admin']) {
        return ['ok' => false, 'message' => tr('Tylko administrator grupy może usuwać użytkowników.', 'Only the group admin can remove members.'), 'status' => 403];
    }

    if ($targetUserId <= 0 || $targetUserId === $adminUserId) {
        return ['ok' => false, 'message' => tr('Nie możesz usunąć samego siebie jako administratora. Usuń grupę lub przekaż uprawnienia.', 'You cannot remove yourself as admin. Delete the group or transfer admin rights first.'), 'status' => 422];
    }

    $targetStmt = $pdo->prepare('
        SELECT gm.role, u.username
        FROM group_members gm
        INNER JOIN users u ON u.id = gm.user_id
        WHERE gm.group_id = ? AND gm.user_id = ?
        LIMIT 1
    ');
    $targetStmt->execute([$groupId, $targetUserId]);
    $target = $targetStmt->fetch();

    if ($target === false) {
        return ['ok' => false, 'message' => tr('Wybrany użytkownik nie jest członkiem tej grupy.', 'Selected user is not a member of this group.'), 'status' => 404];
    }

    if ((string) $target['role'] === 'admin') {
        return ['ok' => false, 'message' => tr('Nie można usunąć administratora grupy.', 'Cannot remove the group admin.'), 'status' => 403];
    }

    $pdo->beginTransaction();
    try {
        $del = $pdo->prepare('DELETE FROM group_members WHERE group_id = ? AND user_id = ?');
        $del->execute([$groupId, $targetUserId]);

        // Usuń oczekujące prośby wysłane przez usuniętego członka.
        $delReqs = $pdo->prepare('
            DELETE FROM group_member_requests
            WHERE group_id = ? AND requested_by_user_id = ? AND status = \'pending\'
        ');
        $delReqs->execute([$groupId, $targetUserId]);

        touch_watch_group($pdo, $groupId);
        $pdo->commit();
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $exception;
    }

    return [
        'ok' => true,
        'message' => tr('Usunięto użytkownika :user z grupy.', 'Removed :user from the group.', ['user' => (string) $target['username']]),
    ];
}

/**
 * Członek grupy (niebędący administratorem) wysyła prośbę do administratora o dodanie innego użytkownika.
 *
 * @return array{ok: bool, message: string, status?: int}
 */
function create_member_add_request(
    PDO $pdo,
    int $groupId,
    int $memberUserId,
    ?int $targetUserId = null,
    string $identifier = ''
): array {
    $membership = fetch_group_membership($pdo, $groupId, $memberUserId);
    if ($membership === null) {
        return ['ok' => false, 'message' => tr('Grupa nie istnieje lub nie jesteś jej uczestnikiem.', 'Group does not exist or you are not a member.'), 'status' => 404];
    }

    if ($membership['is_admin']) {
        // Administrator nie musi wysyłać prośby — może dodać od razu.
        return add_member_to_group_as_admin($pdo, $groupId, $memberUserId, $targetUserId, $identifier);
    }

    $targetUser = null;
    if ($targetUserId !== null && $targetUserId > 0) {
        $targetUser = find_active_user_by_id($pdo, $targetUserId);
    } elseif (trim($identifier) !== '') {
        $targetUser = find_user_by_login_or_username($pdo, $identifier);
    } else {
        return ['ok' => false, 'message' => tr('Podaj login (e-mail) lub nazwę użytkownika, o którego dodanie chcesz poprosić.', 'Enter the email (login) or username of the person you want to request.'), 'status' => 422];
    }

    if ($targetUser === null) {
        return ['ok' => false, 'message' => tr('Nie znaleziono użytkownika o podanym loginie lub nazwie.', 'No user found with that login or username.'), 'status' => 404];
    }

    $targetId = $targetUser['id'];
    $hasInvitationsTable = group_invitations_table_exists($pdo);
    $promotedToAdmin = false;

    $pdo->beginTransaction();
    try {
        $lockGroupStmt = $pdo->prepare('SELECT id FROM watch_groups WHERE id = ? FOR UPDATE');
        $lockGroupStmt->execute([$groupId]);
        if ($lockGroupStmt->fetchColumn() === false) {
            $pdo->rollBack();
            return ['ok' => false, 'message' => 'Grupa nie istnieje lub nie jesteś jej uczestnikiem.', 'status' => 404];
        }

        $callerRoleStmt = $pdo->prepare('SELECT role FROM group_members WHERE group_id = ? AND user_id = ? LIMIT 1');
        $callerRoleStmt->execute([$groupId, $memberUserId]);
        $callerRole = $callerRoleStmt->fetchColumn();
        if ($callerRole === false) {
            $pdo->rollBack();
            return ['ok' => false, 'message' => 'Grupa nie istnieje lub nie jesteś jej uczestnikiem.', 'status' => 404];
        }
        if ($callerRole === 'admin') {
            $pdo->rollBack();
            $promotedToAdmin = true;
        } else {
            $targetMemberStmt = $pdo->prepare('
                SELECT 1
                FROM group_members
                WHERE group_id = ? AND user_id = ?
                LIMIT 1
            ');
            $targetMemberStmt->execute([$groupId, $targetId]);
            if ($targetMemberStmt->fetchColumn() !== false) {
                $pdo->rollBack();
                return ['ok' => false, 'message' => 'Użytkownik ' . $targetUser['username'] . ' należy już do tej grupy.', 'status' => 409];
            }

            $countStmt = $pdo->prepare('SELECT COUNT(*) FROM group_members WHERE group_id = ?');
            $countStmt->execute([$groupId]);
            if ((int) $countStmt->fetchColumn() >= GROUP_MAX_MEMBERS) {
                $pdo->rollBack();
                return [
                    'ok' => false,
                    'message' => 'Grupa osiągnęła maksymalny limit ' . GROUP_MAX_MEMBERS . ' członków.',
                    'status' => 409,
                ];
            }

            if ($hasInvitationsTable) {
                $dupInvStmt = $pdo->prepare('
                    SELECT id
                    FROM group_invitations
                    WHERE group_id = ? AND invited_user_id = ? AND status = \'pending\'
                    LIMIT 1
                ');
                $dupInvStmt->execute([$groupId, $targetId]);
                if ($dupInvStmt->fetch() !== false) {
                    $pdo->rollBack();
                    return [
                        'ok' => false,
                        'message' => 'Użytkownik ' . $targetUser['username'] . ' ma już wysłane zaproszenie do tej grupy i czeka ono na jego potwierdzenie.',
                        'status' => 409,
                    ];
                }
            }

            $dupStmt = $pdo->prepare('
                SELECT id
                FROM group_member_requests
                WHERE group_id = ? AND target_user_id = ? AND status = \'pending\'
                LIMIT 1
            ');
            $dupStmt->execute([$groupId, $targetId]);
            if ($dupStmt->fetch() !== false) {
                $pdo->rollBack();
                return [
                    'ok' => false,
                    'message' => 'Prośba o dodanie użytkownika ' . $targetUser['username'] . ' czeka już na decyzję administratora.',
                    'status' => 409,
                ];
            }

            $insert = $pdo->prepare('
                INSERT INTO group_member_requests (group_id, requested_by_user_id, target_user_id, status)
                VALUES (?, ?, ?, \'pending\')
            ');
            $insert->execute([$groupId, $memberUserId, $targetId]);

            touch_watch_group($pdo, $groupId);
            $pdo->commit();
        }
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $exception;
    }

    if ($promotedToAdmin) {
        return add_member_to_group_as_admin($pdo, $groupId, $memberUserId, $targetId, '');
    }

    return [
        'ok' => true,
        'message' => tr('Wysłano prośbę do administratora o dodanie użytkownika :user.', 'Request sent to the admin to add :user.', ['user' => $targetUser['username']]),
    ];
}

/**
 * Członek grupy anuluje własną oczekującą prośbę o dodanie użytkownika.
 *
 * @return array{ok: bool, message: string, status?: int}
 */
function cancel_member_add_request(PDO $pdo, int $groupId, int $userId, int $requestId): array
{
    $membership = fetch_group_membership($pdo, $groupId, $userId);
    if ($membership === null) {
        return ['ok' => false, 'message' => tr('Brak dostępu do grupy.', 'No access to this group.'), 'status' => 404];
    }

    $stmt = $pdo->prepare('
        DELETE FROM group_member_requests
        WHERE id = ? AND group_id = ? AND requested_by_user_id = ? AND status = \'pending\'
    ');
    $stmt->execute([$requestId, $groupId, $userId]);

    if ($stmt->rowCount() === 0) {
        return ['ok' => false, 'message' => tr('Nie znaleziono oczekującej prośby do anulowania.', 'No pending request found to cancel.'), 'status' => 404];
    }

    touch_watch_group($pdo, $groupId);

    return ['ok' => true, 'message' => tr('Anulowano prośbę o dodanie użytkownika.', 'Member request cancelled.')];
}

/**
 * Administrator akceptuje lub odrzuca prośbę członka o dodanie użytkownika do grupy.
 *
 * @return array{ok: bool, message: string, status?: int}
 */
function review_member_add_request(
    PDO $pdo,
    int $groupId,
    int $adminUserId,
    int $requestId,
    string $decision
): array {
    if ($decision !== 'approve' && $decision !== 'reject') {
        return ['ok' => false, 'message' => 'Nieprawidłowa decyzja.', 'status' => 400];
    }

    if ($requestId <= 0) {
        return ['ok' => false, 'message' => 'Prośba nie istnieje lub została już rozpatrzona.', 'status' => 404];
    }

    $membership = fetch_group_membership($pdo, $groupId, $adminUserId);
    if ($membership === null) {
        return ['ok' => false, 'message' => tr('Grupa nie istnieje lub nie masz do niej dostępu.', 'Group does not exist or you do not have access to it.'), 'status' => 404];
    }
    if (!$membership['is_admin']) {
        return ['ok' => false, 'message' => tr('Tylko administrator grupy może rozpatrywać prośby.', 'Only the group admin can review requests.'), 'status' => 403];
    }

    if ($decision === 'approve' && !group_invitations_table_exists($pdo)) {
        return ['ok' => false, 'message' => tr('Brakuje tabeli zaproszeń. Uruchom migrację 009_group_invitations.sql.', 'Invitations table is missing. Run migration 009_group_invitations.sql.'), 'status' => 500];
    }
    $pdo->beginTransaction();
    try {
        $lockGroupStmt = $pdo->prepare('SELECT id FROM watch_groups WHERE id = ? FOR UPDATE');
        $lockGroupStmt->execute([$groupId]);
        if ($lockGroupStmt->fetchColumn() === false) {
            $pdo->rollBack();
            return ['ok' => false, 'message' => 'Grupa nie istnieje lub nie masz do niej dostępu.', 'status' => 404];
        }

        $callerRoleStmt = $pdo->prepare('SELECT role FROM group_members WHERE group_id = ? AND user_id = ? LIMIT 1');
        $callerRoleStmt->execute([$groupId, $adminUserId]);
        $callerRole = $callerRoleStmt->fetchColumn();
        if ($callerRole === false) {
            $pdo->rollBack();
            return ['ok' => false, 'message' => 'Grupa nie istnieje lub nie masz do niej dostępu.', 'status' => 404];
        }
        if ($callerRole !== 'admin') {
            $pdo->rollBack();
            return ['ok' => false, 'message' => 'Tylko administrator grupy może rozpatrywać prośby.', 'status' => 403];
        }

        $reqStmt = $pdo->prepare('
            SELECT
                r.id,
                r.target_user_id,
                r.status,
                u.username AS target_username
            FROM group_member_requests r
            INNER JOIN users u ON u.id = r.target_user_id
            WHERE r.id = ? AND r.group_id = ?
            LIMIT 1
        ');
        $reqStmt->execute([$requestId, $groupId]);
        $requestRow = $reqStmt->fetch();

        if ($requestRow === false || $requestRow['status'] !== 'pending') {
            $pdo->rollBack();
            return ['ok' => false, 'message' => 'Prośba nie istnieje lub została już rozpatrzona.', 'status' => 404];
        }

        $targetId = (int) $requestRow['target_user_id'];
        $targetUsername = (string) $requestRow['target_username'];

        if ($decision === 'approve') {
            $alreadyMemberStmt = $pdo->prepare('
                SELECT 1
                FROM group_members
                WHERE group_id = ? AND user_id = ?
                LIMIT 1
            ');
            $alreadyMemberStmt->execute([$groupId, $targetId]);
            $alreadyMember = $alreadyMemberStmt->fetchColumn() !== false;

            if (!$alreadyMember) {
                $countStmt = $pdo->prepare('SELECT COUNT(*) FROM group_members WHERE group_id = ?');
                $countStmt->execute([$groupId]);
                if ((int) $countStmt->fetchColumn() >= GROUP_MAX_MEMBERS) {
                    $pdo->rollBack();
                    return [
                        'ok' => false,
                        'message' => 'Grupa osiągnęła maksymalny limit ' . GROUP_MAX_MEMBERS . ' członków.',
                        'status' => 409,
                    ];
                }

                $existsInv = $pdo->prepare('
                    SELECT id FROM group_invitations
                    WHERE group_id = ? AND invited_user_id = ? AND status = \'pending\'
                    LIMIT 1
                ');
                $existsInv->execute([$groupId, $targetId]);
                if ($existsInv->fetch() === false) {
                    $invStmt = $pdo->prepare('
                        INSERT INTO group_invitations (group_id, invited_user_id, invited_by_user_id, status)
                        VALUES (?, ?, ?, \'pending\')
                    ');
                    $invStmt->execute([$groupId, $targetId, $adminUserId]);
                }
            }

            $updateStmt = $pdo->prepare('
                UPDATE group_member_requests
                SET status = \'approved\', reviewed_by_user_id = ?, reviewed_at = NOW()
                WHERE group_id = ? AND target_user_id = ? AND status = \'pending\'
            ');
            $updateStmt->execute([$adminUserId, $groupId, $targetId]);
            if ($updateStmt->rowCount() === 0) {
                $pdo->rollBack();
                return ['ok' => false, 'message' => 'Prośba nie istnieje lub została już rozpatrzona.', 'status' => 409];
            }

            $msg = $alreadyMember
                ? tr('Użytkownik :user jest już w grupie — oznaczono prośbę jako rozpatrzoną.', ':user is already in the group — request marked as resolved.', ['user' => $targetUsername])
                : tr('Zaakceptowano prośbę — wysłano zaproszenie do grupy dla użytkownika :user (czeka na jego potwierdzenie).', 'Request approved — group invitation sent to :user (awaiting their confirmation).', ['user' => $targetUsername]);
        } else {
            $updateStmt = $pdo->prepare('
                UPDATE group_member_requests
                SET status = \'rejected\', reviewed_by_user_id = ?, reviewed_at = NOW()
                WHERE id = ? AND group_id = ? AND status = \'pending\'
            ');
            $updateStmt->execute([$adminUserId, $requestId, $groupId]);
            if ($updateStmt->rowCount() === 0) {
                $pdo->rollBack();
                return ['ok' => false, 'message' => 'Prośba nie istnieje lub została już rozpatrzona.', 'status' => 409];
            }

            $msg = tr('Odrzucono prośbę o dodanie użytkownika :user.', 'Declined request to add :user.', ['user' => $targetUsername]);
        }

        touch_watch_group($pdo, $groupId);
        $pdo->commit();
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $exception;
    }

    return ['ok' => true, 'message' => $msg];
}

/**
 * Członek opuszcza grupę. Jeśli jedyny administrator chce wyjść przy istniejących członkach,
 * musi najpierw przekazać rolę administratora lub usunąć grupę.
 *
 * @return array{ok: bool, message: string, group_deleted?: bool, status?: int}
 */
function leave_watch_group(PDO $pdo, int $groupId, int $userId): array
{
    if ($groupId <= 0 || $userId <= 0) {
        return ['ok' => false, 'message' => tr('Nie należysz do tej grupy lub grupa już nie istnieje.', 'You are not a member of this group or it no longer exists.'), 'status' => 404];
    }

    purge_expired_temporary_groups($pdo);

    $pdo->beginTransaction();
    try {
        $lockGroupStmt = $pdo->prepare('SELECT id, name, created_by FROM watch_groups WHERE id = ? FOR UPDATE');
        $lockGroupStmt->execute([$groupId]);
        $groupRow = $lockGroupStmt->fetch();
        if ($groupRow === false) {
            $pdo->rollBack();
            return ['ok' => false, 'message' => tr('Nie należysz do tej grupy lub grupa już nie istnieje.', 'You are not a member of this group or it no longer exists.'), 'status' => 404];
        }

        $memberStmt = $pdo->prepare('SELECT role FROM group_members WHERE group_id = ? AND user_id = ? LIMIT 1');
        $memberStmt->execute([$groupId, $userId]);
        $role = $memberStmt->fetchColumn();
        if ($role === false) {
            $pdo->rollBack();
            return ['ok' => false, 'message' => 'Nie należysz do tej grupy lub grupa już nie istnieje.', 'status' => 404];
        }

        $groupName = (string) $groupRow['name'];
        $isAdmin = ((string) $role === 'admin');

        $countStmt = $pdo->prepare('SELECT COUNT(*) FROM group_members WHERE group_id = ?');
        $countStmt->execute([$groupId]);
        $totalMembers = (int) $countStmt->fetchColumn();

        if ($totalMembers <= 1) {
            $delGroup = $pdo->prepare('DELETE FROM watch_groups WHERE id = ?');
            $delGroup->execute([$groupId]);
            $pdo->commit();
            return [
                'ok' => true,
                'message' => tr('Opuszczono i usunięto pustą grupę ":name".', 'Left and deleted the empty group ":name".', ['name' => $groupName]),
                'group_deleted' => true,
            ];
        }

        if ($isAdmin) {
            $adminCountStmt = $pdo->prepare('SELECT COUNT(*) FROM group_members WHERE group_id = ? AND role = \'admin\'');
            $adminCountStmt->execute([$groupId]);
            $adminCount = (int) $adminCountStmt->fetchColumn();

            if ($adminCount <= 1) {
                $pdo->rollBack();
                return [
                    'ok' => false,
                    'message' => 'Jesteś jedynym administratorem tej grupy. Przekaż rolę administratora innemu uczestnikowi lub usuń grupę w ustawieniach.',
                    'status' => 409,
                ];
            }
        }

        $delMember = $pdo->prepare('DELETE FROM group_members WHERE group_id = ? AND user_id = ?');
        $delMember->execute([$groupId, $userId]);

        $delReqs = $pdo->prepare('
            DELETE FROM group_member_requests
            WHERE group_id = ? AND requested_by_user_id = ? AND status = \'pending\'
        ');
        $delReqs->execute([$groupId, $userId]);

        if ($groupRow['created_by'] !== null && (int) $groupRow['created_by'] === $userId) {
            $nextOwnerStmt = $pdo->prepare('
                SELECT user_id
                FROM group_members
                WHERE group_id = ?
                ORDER BY CASE WHEN role = \'admin\' THEN 0 ELSE 1 END, joined_at ASC, user_id ASC
                LIMIT 1
            ');
            $nextOwnerStmt->execute([$groupId]);
            $nextOwnerId = $nextOwnerStmt->fetchColumn();
            if ($nextOwnerId !== false) {
                $pdo->prepare('UPDATE watch_groups SET created_by = ? WHERE id = ?')
                    ->execute([(int) $nextOwnerId, $groupId]);
            }
        }

        touch_watch_group($pdo, $groupId);
        $pdo->commit();
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $exception;
    }

    return [
        'ok' => true,
        'message' => tr('Opuszczono grupę ":name".', 'Left group ":name".', ['name' => $groupName]),
        'group_deleted' => false,
    ];
}

/**
 * Administrator przekazuje rolę administratora innemu członkowi grupy.
 *
 * @return array{ok: bool, message: string, status?: int}
 */
function transfer_group_admin(PDO $pdo, int $groupId, int $currentAdminId, int $newAdminUserId): array
{
    $membership = fetch_group_membership($pdo, $groupId, $currentAdminId);
    if ($membership === null || !$membership['is_admin']) {
        return ['ok' => false, 'message' => tr('Tylko administrator może przekazać uprawnienia.', 'Only an admin can transfer admin rights.'), 'status' => 403];
    }

    if ($newAdminUserId <= 0 || $newAdminUserId === $currentAdminId) {
        return ['ok' => false, 'message' => tr('Wybierz innego uczestnika grupy.', 'Choose another group member.'), 'status' => 422];
    }

    $pdo->beginTransaction();
    try {
        $lockGroupStmt = $pdo->prepare('SELECT id FROM watch_groups WHERE id = ? FOR UPDATE');
        $lockGroupStmt->execute([$groupId]);
        if ($lockGroupStmt->fetchColumn() === false) {
            $pdo->rollBack();
            return ['ok' => false, 'message' => 'Grupa nie istnieje.', 'status' => 404];
        }

        $callerRoleStmt = $pdo->prepare('SELECT role FROM group_members WHERE group_id = ? AND user_id = ? LIMIT 1');
        $callerRoleStmt->execute([$groupId, $currentAdminId]);
        if ($callerRoleStmt->fetchColumn() !== 'admin') {
            $pdo->rollBack();
            return ['ok' => false, 'message' => 'Tylko administrator może przekazać uprawnienia.', 'status' => 403];
        }

        $targetStmt = $pdo->prepare('
            SELECT u.username
            FROM group_members gm
            INNER JOIN users u ON u.id = gm.user_id
            WHERE gm.group_id = ? AND gm.user_id = ?
            LIMIT 1
        ');
        $targetStmt->execute([$groupId, $newAdminUserId]);
        $target = $targetStmt->fetch();

        if ($target === false) {
            $pdo->rollBack();
            return ['ok' => false, 'message' => 'Wybrany użytkownik nie należy do tej grupy.', 'status' => 404];
        }

        $pdo->prepare('UPDATE group_members SET role = \'admin\' WHERE group_id = ? AND user_id = ?')
            ->execute([$groupId, $newAdminUserId]);
        $pdo->prepare('UPDATE group_members SET role = \'member\' WHERE group_id = ? AND user_id = ?')
            ->execute([$groupId, $currentAdminId]);
        $pdo->prepare('
            UPDATE watch_groups
            SET created_by = ?, state_version = state_version + 1, last_activity_at = NOW()
            WHERE id = ?
        ')->execute([$newAdminUserId, $groupId]);
        $pdo->commit();
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $exception;
    }

    return [
        'ok' => true,
        'message' => tr('Przekazano rolę administratora użytkownikowi :user.', 'Transferred admin role to :user.', ['user' => (string) $target['username']]),
    ];
}

/**
 * Administrator zmienia nazwę grupy.
 *
 * @return array{ok: bool, message: string, name?: string, status?: int}
 */
function rename_watch_group(PDO $pdo, int $groupId, int $adminUserId, string $rawName): array
{
    $membership = fetch_group_membership($pdo, $groupId, $adminUserId);
    if ($membership === null) {
        return ['ok' => false, 'message' => tr('Grupa nie istnieje.', 'Group does not exist.'), 'status' => 404];
    }
    if (!$membership['is_admin']) {
        return ['ok' => false, 'message' => tr('Tylko administrator może zmienić nazwę grupy.', 'Only the group admin can rename the group.'), 'status' => 403];
    }

    $name = validate_group_name($rawName);
    if ($name === null) {
        return ['ok' => false, 'message' => tr('Nazwa grupy musi mieć od 2 do 80 znaków.', 'Group name must be between 2 and 80 characters.'), 'status' => 422];
    }

    $stmt = $pdo->prepare('
        UPDATE watch_groups
        SET name = ?, state_version = state_version + 1, last_activity_at = NOW()
        WHERE id = ?
    ');
    $stmt->execute([$name, $groupId]);

    return ['ok' => true, 'message' => tr('Zmieniono nazwę grupy na ":name".', 'Group renamed to ":name".', ['name' => $name]), 'name' => $name];
}

/**
 * Administrator generuje nowy kod zaproszenia (unieważnia poprzedni link i kod).
 *
 * @return array{ok: bool, message: string, invite_code?: string, invite_url?: string, status?: int}
 */
function regenerate_group_invite_code(PDO $pdo, int $groupId, int $adminUserId): array
{
    $membership = fetch_group_membership($pdo, $groupId, $adminUserId);
    if ($membership === null) {
        return ['ok' => false, 'message' => tr('Grupa nie istnieje.', 'Group does not exist.'), 'status' => 404];
    }
    if (!$membership['is_admin']) {
        return ['ok' => false, 'message' => tr('Tylko administrator może wygenerować nowy kod zaproszenia.', 'Only the group admin can generate a new invite code.'), 'status' => 403];
    }

    $newCode = generate_unique_invite_code($pdo);
    $stmt = $pdo->prepare('
        UPDATE watch_groups
        SET invite_code = ?, state_version = state_version + 1, last_activity_at = NOW()
        WHERE id = ?
    ');
    $stmt->execute([$newCode, $groupId]);

    return [
        'ok' => true,
        'message' => tr('Wygenerowano nowy kod i link zaproszenia. Poprzedni link przestał działać.', 'New invite code and link generated. The previous link is no longer valid.'),
        'invite_code' => $newCode,
        'invite_url' => build_group_invite_url($newCode),
    ];
}

/**
 * Administrator usuwa grupę.
 *
 * @return array{ok: bool, message: string, status?: int}
 */
function delete_watch_group(PDO $pdo, int $groupId, int $adminUserId): array
{
    $membership = fetch_group_membership($pdo, $groupId, $adminUserId);
    if ($membership === null) {
        return ['ok' => false, 'message' => tr('Grupa nie istnieje.', 'Group does not exist.'), 'status' => 404];
    }
    if (!$membership['is_admin']) {
        return ['ok' => false, 'message' => tr('Tylko administrator może usunąć grupę.', 'Only the group admin can delete the group.'), 'status' => 403];
    }

    $stmt = $pdo->prepare('DELETE FROM watch_groups WHERE id = ?');
    $stmt->execute([$groupId]);

    return [
        'ok' => true,
        'message' => tr('Usunięto grupę ":name".', 'Group ":name" deleted.', ['name' => $membership['name']]),
    ];
}

/**
 * Zapasowy fallback SQL do rekomendacji grupowych (gdy mikroserwis ML nie odpowiada).
 * Wyklucza filmy ocenione/obejrzane przez któregokolwiek członka oraz filmy odrzucone w grupie.
 * Preferuje filmy pasujące do wspólnych gatunków członków (ankieta + wysoko ocenione filmy) i weighted_rating.
 *
 * @param list<int> $memberIds
 * @param list<int> $groupRejectedIds
 * @return list<array{movie_id: int, match_percent: int, reason: string}>
 */
function fetch_fallback_sql_group_recommendations(
    PDO $pdo,
    array $memberIds,
    array $groupRejectedIds = [],
    int $limit = 20
): array {
    $cleanMembers = array_values(array_unique(array_filter(array_map('intval', $memberIds), static fn(int $id): bool => $id > 0)));
    if ($cleanMembers === []) {
        return [];
    }

    $limit = max(1, min(50, $limit));
    $memberPlaceholders = implode(', ', array_fill(0, count($cleanMembers), '?'));

    // Zbierz preferowane gatunki każdego członka (ankieta + filmy ocenione >= 7.0).
    $genreWeightSql = "
        SELECT genre_id, COUNT(DISTINCT user_id) AS member_hits
        FROM (
            SELECT user_id, genre_id
            FROM user_onboarding_genres
            WHERE user_id IN ($memberPlaceholders)
            UNION
            SELECT r.user_id, mg.genre_id
            FROM ratings r
            INNER JOIN movie_genres mg ON mg.movie_id = r.movie_id
            WHERE r.user_id IN ($memberPlaceholders) AND r.rating >= 7.0
        ) prefs
        GROUP BY genre_id
        ORDER BY member_hits DESC
        LIMIT 8
    ";
    $genreStmt = $pdo->prepare($genreWeightSql);
    $genreStmt->execute(array_merge($cleanMembers, $cleanMembers));
    $preferredGenreRows = $genreStmt->fetchAll();

    $preferredGenreIds = [];
    foreach ($preferredGenreRows as $gRow) {
        $preferredGenreIds[] = (int) $gRow['genre_id'];
    }

    $whereClauses = [
        "NOT EXISTS (SELECT 1 FROM ratings r WHERE r.movie_id = m.id AND r.user_id IN ($memberPlaceholders))",
        "NOT EXISTS (SELECT 1 FROM user_onboarding_movie_responses omr WHERE omr.movie_id = m.id AND omr.seen = 1 AND omr.user_id IN ($memberPlaceholders))",
    ];
    $whereParams = array_merge($cleanMembers, $cleanMembers);

    $cleanRejected = array_values(array_unique(array_filter(array_map('intval', $groupRejectedIds), static fn(int $id): bool => $id > 0)));
    if ($cleanRejected !== []) {
        $rejPlaceholders = implode(', ', array_fill(0, count($cleanRejected), '?'));
        $whereClauses[] = "m.id NOT IN ($rejPlaceholders)";
        $whereParams = array_merge($whereParams, $cleanRejected);
    }

    $whereSql = implode(' AND ', $whereClauses);

    if ($preferredGenreIds !== []) {
        $gPlaceholders = implode(', ', array_fill(0, count($preferredGenreIds), '?'));
        $sql = "
            SELECT
                m.id,
                COALESCE(m.weighted_rating, m.vote_average, 6.0) AS quality_score,
                (
                    SELECT COUNT(*)
                    FROM movie_genres mg
                    WHERE mg.movie_id = m.id AND mg.genre_id IN ($gPlaceholders)
                ) AS genre_hits
            FROM movies m
            WHERE $whereSql
            ORDER BY genre_hits DESC, quality_score DESC, COALESCE(m.vote_count, 0) DESC, m.id ASC
            LIMIT ?
        ";
        $stmt = $pdo->prepare($sql);
        $params = array_merge($preferredGenreIds, $whereParams);
        $idx = 1;
        foreach ($params as $val) {
            $stmt->bindValue($idx++, $val, PDO::PARAM_INT);
        }
        $stmt->bindValue($idx, $limit, PDO::PARAM_INT);
        $stmt->execute();
    } else {
        $sql = "
            SELECT
                m.id,
                COALESCE(m.weighted_rating, m.vote_average, 6.0) AS quality_score,
                0 AS genre_hits
            FROM movies m
            WHERE $whereSql
            ORDER BY quality_score DESC, COALESCE(m.vote_count, 0) DESC, m.id ASC
            LIMIT ?
        ";
        $stmt = $pdo->prepare($sql);
        $idx = 1;
        foreach ($whereParams as $val) {
            $stmt->bindValue($idx++, $val, PDO::PARAM_INT);
        }
        $stmt->bindValue($idx, $limit, PDO::PARAM_INT);
        $stmt->execute();
    }

    $results = [];
    foreach ($stmt->fetchAll() as $row) {
        $hits = (int) $row['genre_hits'];
        $quality = (float) $row['quality_score'];
        $matchPercent = (int) round(min(96, max(62, 60 + $hits * 7 + min(10.0, $quality) * 2.2)));
        $reason = $hits > 0
            ? tr('Dopasowane wspólnie do gatunków grupy', 'Matched to the group’s shared genres')
            : tr('Popularny wybór dla grupy', 'Popular pick for the group');

        $results[] = [
            'movie_id' => (int) $row['id'],
            'match_percent' => $matchPercent,
            'reason' => $reason,
        ];
    }

    return $results;
}

/**
 * Wybiera i zapisuje listę 5 wspólnych filmów dla grupy/lobby (FR-10).
 * Tryby:
 * - 'match' / 'next': odrzuca aktualną listę (jeśli istnieje) i dobiera 5 kolejnych najlepszych z ML (lub fallback SQL),
 * - 'random': odrzuca aktualną listę (jeśli istnieje) i losuje 5 filmów z puli top 25 dopasowań grupowych,
 * - 'dismiss_one': odrzuca pojedynczy wskazany film ($dismissMovieId) i dobiera 1 zastępczy, aby utrzymać listę 5 filmów,
 * - 'reset': czyści odrzucone filmy w tej grupie i dobiera nową listę 5 propozycji od nowa.
 *
 * @return array{ok: bool, message: string, exhausted?: bool, state?: array<string, mixed>, status?: int}
 */
function pick_group_movie(
    PDO $pdo,
    int $groupId,
    int $userId,
    string $mode = 'next',
    ?int $dismissMovieId = null
): array {
    if ($mode === 'dismiss_one' && ($dismissMovieId === null || $dismissMovieId <= 0 || !movie_exists($pdo, $dismissMovieId))) {
        return [
            'ok' => false,
            'message' => 'Nieprawidłowy identyfikator filmu do odrzucenia.',
            'status' => 400,
        ];
    }

    $membership = fetch_group_membership($pdo, $groupId, $userId);
    if ($membership === null) {
        return ['ok' => false, 'message' => tr('Grupa nie istnieje lub nie masz do niej dostępu.', 'Group does not exist or you do not have access to it.'), 'status' => 404];
    }

    $hasMoviesJson = watch_groups_has_movies_json_column($pdo);
    $initialMoviesRaw = is_array($membership['current_movies_raw'] ?? null) ? $membership['current_movies_raw'] : [];
    $initialKeptIds = [];

    // Dla trybu reset NIE czyścimy jeszcze bazy ani current_movies_json przed wywołaniem ML,
    // aby inni uczestnicy odpytujący pokój nie zobaczyli chwilowo pustej listy.
    if ($mode === 'dismiss_one') {
        $pdo->prepare('
            INSERT IGNORE INTO group_rejected_movies (group_id, movie_id, rejected_by_user_id)
            VALUES (?, ?, ?)
        ')->execute([$groupId, $dismissMovieId, $userId]);

        foreach ($initialMoviesRaw as $item) {
            $mid = (int) $item['movie_id'];
            if ($mid > 0 && $mid !== $dismissMovieId) {
                $initialKeptIds[] = $mid;
            }
        }
    } elseif ($initialMoviesRaw !== [] && ($mode === 'next' || $mode === 'random')) {
        $rejStmt = $pdo->prepare('
            INSERT IGNORE INTO group_rejected_movies (group_id, movie_id, rejected_by_user_id)
            VALUES (?, ?, ?)
        ');
        foreach ($initialMoviesRaw as $item) {
            $mid = (int) $item['movie_id'];
            if ($mid > 0) {
                $rejStmt->execute([$groupId, $mid, $userId]);
            }
        }
    }

    $membersStmt = $pdo->prepare('SELECT user_id FROM group_members WHERE group_id = ? ORDER BY user_id ASC');
    $membersStmt->execute([$groupId]);
    $memberIds = array_map('intval', $membersStmt->fetchAll(PDO::FETCH_COLUMN));

    if ($mode === 'reset') {
        $excludeForMl = [];
    } else {
        $rejectedStmt = $pdo->prepare('SELECT movie_id FROM group_rejected_movies WHERE group_id = ?');
        $rejectedStmt->execute([$groupId]);
        $groupRejectedIds = array_map('intval', $rejectedStmt->fetchAll(PDO::FETCH_COLUMN));

        $excludeForMl = array_merge($groupRejectedIds, $initialKeptIds);
        $excludeForMl = array_values(array_unique(array_filter($excludeForMl, static fn(int $id): bool => $id > 0)));
    }

    $requestLimit = ($mode === 'random') ? 25 : max(15, GROUP_MATCH_LIST_SIZE * 3);
    $candidates = ml_get_group_recommendations($memberIds, $excludeForMl, $requestLimit);
    if ($candidates === null) {
        $candidates = fetch_fallback_sql_group_recommendations($pdo, $memberIds, $excludeForMl, $requestLimit);
    }

    // Wsadowa weryfikacja istnienia filmów w MariaDB (1 zapytanie zamiast N)
    $candidateIds = [];
    foreach ($candidates as $cand) {
        if (is_array($cand) && isset($cand['movie_id']) && is_numeric($cand['movie_id'])) {
            $cid = (int) $cand['movie_id'];
            if ($cid > 0) {
                $candidateIds[$cid] = $cid;
            }
        }
    }

    $existingSummaries = $candidateIds !== [] ? fetch_movie_summaries_by_ids($pdo, array_values($candidateIds)) : [];
    $validCandidates = [];
    $seenCandidateIds = [];
    foreach ($candidates as $cand) {
        if (!is_array($cand) || !isset($cand['movie_id']) || !is_numeric($cand['movie_id'])) {
            continue;
        }
        $mid = (int) $cand['movie_id'];
        if ($mid <= 0 || isset($seenCandidateIds[$mid]) || !isset($existingSummaries[$mid])) {
            continue;
        }
        $seenCandidateIds[$mid] = true;

        $matchPercent = isset($cand['match_percent']) && is_numeric($cand['match_percent'])
            ? max(0, min(100, (int) round((float) $cand['match_percent'])))
            : null;
        $reason = isset($cand['reason']) && is_string($cand['reason']) && trim($cand['reason']) !== ''
            ? utf8_substr(trim($cand['reason']), 0, 255)
            : 'Dopasowane wspólnie dla grupy';
        if ($mode === 'random') {
            $reason = 'Wylosowane z najlepszych dopasowań grupy';
        }

        $validCandidates[] = [
            'movie_id' => $mid,
            'match_percent' => $matchPercent,
            'reason' => $reason,
        ];
    }

    if ($mode === 'random' && count($validCandidates) > 1) {
        for ($i = count($validCandidates) - 1; $i > 0; $i--) {
            $j = random_int(0, $i);
            $tmp = $validCandidates[$i];
            $validCandidates[$i] = $validCandidates[$j];
            $validCandidates[$j] = $tmp;
        }
    }

    // Atomowy odczyt bieżącego stanu grupy, odfiltrowanie wszystkich odrzuconych filmów i zapis pod FOR UPDATE.
    $selectMoviesJson = $hasMoviesJson ? 'current_movies_json,' : 'NULL AS current_movies_json,';
    $finalMovies = [];
    $addedCount = 0;

    $pdo->beginTransaction();
    try {
        $lockStmt = $pdo->prepare("
            SELECT
                id,
                current_movie_id,
                current_match_percent,
                current_match_reason,
                $selectMoviesJson
                state_version
            FROM watch_groups
            WHERE id = ?
            FOR UPDATE
        ");
        $lockStmt->execute([$groupId]);
        $lockedGroup = $lockStmt->fetch();

        if ($lockedGroup === false) {
            $pdo->rollBack();
            return ['ok' => false, 'message' => 'Grupa nie istnieje lub nie masz do niej dostępu.', 'status' => 404];
        }

        $memberCheckStmt = $pdo->prepare('
            SELECT 1
            FROM group_members
            WHERE group_id = ? AND user_id = ?
            LIMIT 1
        ');
        $memberCheckStmt->execute([$groupId, $userId]);
        if ($memberCheckStmt->fetchColumn() === false) {
            $pdo->rollBack();
            return ['ok' => false, 'message' => 'Grupa nie istnieje lub nie masz do niej dostępu.', 'status' => 404];
        }

        $currentRejectedSet = [];
        $keptMovies = [];

        if ($mode === 'reset') {
            $pdo->prepare('DELETE FROM group_rejected_movies WHERE group_id = ?')->execute([$groupId]);
        } else {
            if ($mode === 'dismiss_one' && $dismissMovieId !== null && $dismissMovieId > 0) {
                $pdo->prepare('
                    INSERT IGNORE INTO group_rejected_movies (group_id, movie_id, rejected_by_user_id)
                    VALUES (?, ?, ?)
                ')->execute([$groupId, $dismissMovieId, $userId]);
            }

            $freshRejectedStmt = $pdo->prepare('SELECT movie_id FROM group_rejected_movies WHERE group_id = ?');
            $freshRejectedStmt->execute([$groupId]);
            foreach ($freshRejectedStmt->fetchAll(PDO::FETCH_COLUMN) as $rejId) {
                $intRejId = (int) $rejId;
                if ($intRejId > 0) {
                    $currentRejectedSet[$intRejId] = true;
                }
            }

            if ($mode === 'dismiss_one') {
                $freshMoviesRaw = parse_group_current_movies_raw(
                    $lockedGroup['current_movies_json'] !== null ? (string) $lockedGroup['current_movies_json'] : null,
                    $lockedGroup['current_movie_id'] !== null ? (int) $lockedGroup['current_movie_id'] : null,
                    $lockedGroup['current_match_percent'] !== null ? (int) $lockedGroup['current_match_percent'] : null,
                    $lockedGroup['current_match_reason'] !== null ? (string) $lockedGroup['current_match_reason'] : null
                );

                foreach ($freshMoviesRaw as $item) {
                    $mid = (int) $item['movie_id'];
                    if ($mid > 0 && !isset($currentRejectedSet[$mid])) {
                        $keptMovies[] = $item;
                    }
                }
            }
        }

        $usedIds = [];
        foreach ($keptMovies as $kept) {
            $mid = (int) $kept['movie_id'];
            if ($mid <= 0 || isset($usedIds[$mid]) || isset($currentRejectedSet[$mid])) {
                continue;
            }
            $usedIds[$mid] = true;
            $finalMovies[] = $kept;
            if (count($finalMovies) >= GROUP_MATCH_LIST_SIZE) {
                break;
            }
        }

        $skippedByConcurrentReject = 0;
        foreach ($validCandidates as $cand) {
            if (count($finalMovies) >= GROUP_MATCH_LIST_SIZE) {
                break;
            }
            $mid = (int) $cand['movie_id'];
            if (isset($usedIds[$mid])) {
                continue;
            }
            if (isset($currentRejectedSet[$mid])) {
                $skippedByConcurrentReject++;
                continue;
            }
            $usedIds[$mid] = true;
            $finalMovies[] = $cand;
            $addedCount++;
        }

        if ($skippedByConcurrentReject > 0 && count($finalMovies) < GROUP_MATCH_LIST_SIZE) {
            $excludeAll = array_values(array_unique(array_merge(array_keys($currentRejectedSet), array_keys($usedIds))));
            $extraNeeded = GROUP_MATCH_LIST_SIZE - count($finalMovies);
            $sqlTopUp = fetch_fallback_sql_group_recommendations($pdo, $memberIds, $excludeAll, $extraNeeded);
            foreach ($sqlTopUp as $extra) {
                if (count($finalMovies) >= GROUP_MATCH_LIST_SIZE) {
                    break;
                }
                $mid = (int) $extra['movie_id'];
                if ($mid <= 0 || isset($usedIds[$mid]) || isset($currentRejectedSet[$mid])) {
                    continue;
                }
                $usedIds[$mid] = true;
                $finalMovies[] = [
                    'movie_id' => $mid,
                    'match_percent' => $extra['match_percent'],
                    'reason' => ($mode === 'random') ? 'Wylosowane z najlepszych dopasowań grupy' : $extra['reason'],
                ];
                $addedCount++;
            }
        }

        if ($finalMovies === []) {
            $clearSql = $hasMoviesJson
                ? 'UPDATE watch_groups SET current_movie_id = NULL, current_match_percent = NULL, current_match_reason = NULL, current_movies_json = NULL, current_movie_picked_by = NULL, current_movie_updated_at = NULL, state_version = state_version + 1, last_activity_at = NOW() WHERE id = ?'
                : 'UPDATE watch_groups SET current_movie_id = NULL, current_match_percent = NULL, current_match_reason = NULL, current_movie_picked_by = NULL, current_movie_updated_at = NULL, state_version = state_version + 1, last_activity_at = NOW() WHERE id = ?';
            $pdo->prepare($clearSql)->execute([$groupId]);
            $pdo->commit();

            $state = fetch_group_room_state($pdo, $groupId, $userId);
            return [
                'ok' => true,
                'exhausted' => true,
                'message' => tr('Wszystkie dostępne propozycje dla tej grupy zostały już sprawdzone.', 'All available suggestions for this group have already been checked.'),
                'state' => $state ?? [],
            ];
        }

        $primary = $finalMovies[0];
        $encodedList = json_encode($finalMovies, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        if ($hasMoviesJson) {
            $updateGroup = $pdo->prepare('
                UPDATE watch_groups
                SET current_movie_id = ?,
                    current_match_percent = ?,
                    current_match_reason = ?,
                    current_movies_json = ?,
                    current_movie_picked_by = ?,
                    current_movie_updated_at = NOW(),
                    state_version = state_version + 1,
                    last_activity_at = NOW()
                WHERE id = ?
            ');
            $updateGroup->execute([
                $primary['movie_id'],
                $primary['match_percent'],
                $primary['reason'],
                is_string($encodedList) ? $encodedList : null,
                $userId,
                $groupId,
            ]);
        } else {
            $updateGroup = $pdo->prepare('
                UPDATE watch_groups
                SET current_movie_id = ?,
                    current_match_percent = ?,
                    current_match_reason = ?,
                    current_movie_picked_by = ?,
                    current_movie_updated_at = NOW(),
                    state_version = state_version + 1,
                    last_activity_at = NOW()
                WHERE id = ?
            ');
            $updateGroup->execute([
                $primary['movie_id'],
                $primary['match_percent'],
                $primary['reason'],
                $userId,
                $groupId,
            ]);
        }

        $pdo->commit();
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $exception;
    }

    $state = fetch_group_room_state($pdo, $groupId, $userId);
    $pickedCount = count($finalMovies);

    $message = match ($mode) {
        'reset' => tr(
            'Zresetowano odrzucone propozycje i dobrano nową listę :count filmów dla grupy.',
            $pickedCount === 1
                ? 'Dismissed suggestions reset and 1 new movie picked for the group.'
                : 'Dismissed suggestions reset and a new list of :count movies picked for the group.',
            ['count' => $pickedCount]
        ),
        'random' => tr(
            'Wylosowano :count filmów z najlepszych dopasowań grupy.',
            $pickedCount === 1
                ? 'Randomly picked 1 movie from the group’s top matches.'
                : 'Randomly picked :count movies from the group’s top matches.',
            ['count' => $pickedCount]
        ),
        'dismiss_one' => $addedCount > 0
            ? tr('Odrzucono film i dobrano nową propozycję na jego miejsce.', 'Movie dismissed and a new suggestion picked in its place.')
            : tr('Odrzucono film z listy propozycji.', 'Movie removed from the suggestions list.'),
        default => tr(
            'Dobrano listę :count filmów dla grupy.',
            $pickedCount === 1
                ? 'Picked 1 movie for the group.'
                : 'Picked a list of :count movies for the group.',
            ['count' => $pickedCount]
        ),
    };

    return [
        'ok' => true,
        'exhausted' => false,
        'message' => $message,
        'state' => $state ?? [],
    ];
}

/**
 * Pobiera kompletny, zsynchronizowany stan pokoju grupy / lobby (dla group.php i api/group_state.php).
 *
 * @return array<string, mixed>|null
 */
function fetch_group_room_state(PDO $pdo, int $groupId, int $userId): ?array
{
    $membership = fetch_group_membership($pdo, $groupId, $userId);
    if ($membership === null) {
        return null;
    }

    // Członkowie grupy (administratorzy na górze, potem kolejność dołączenia)
    $membersStmt = $pdo->prepare('
        SELECT
            u.id,
            u.username,
            gm.role,
            gm.joined_at
        FROM group_members gm
        INNER JOIN users u ON u.id = gm.user_id
        WHERE gm.group_id = ?
        ORDER BY CASE WHEN gm.role = \'admin\' THEN 0 ELSE 1 END, gm.joined_at ASC, u.username ASC
    ');
    $membersStmt->execute([$groupId]);

    $members = [];
    $memberIdSet = [];
    foreach ($membersStmt->fetchAll() as $row) {
        $uid = (int) $row['id'];
        $memberIdSet[$uid] = true;
        $members[] = [
            'id' => $uid,
            'username' => (string) $row['username'],
            'role' => (string) $row['role'],
            'is_admin' => (string) $row['role'] === 'admin',
            'is_me' => $uid === $userId,
            'joined_at' => format_timestamp_iso($row['joined_at'] !== null ? (string) $row['joined_at'] : null),
        ];
    }

    // Liczba odrzuconych filmów w grupie
    $rejCountStmt = $pdo->prepare('SELECT COUNT(*) FROM group_rejected_movies WHERE group_id = ?');
    $rejCountStmt->execute([$groupId]);
    $rejectedCount = (int) $rejCountStmt->fetchColumn();

    // Aktualnie dobrana lista filmów (do 5 pozycji jednocześnie, pobierane wsadowo 1 zapytaniem)
    $currentMovies = [];
    $currentMoviesRaw = is_array($membership['current_movies_raw'] ?? null) ? $membership['current_movies_raw'] : [];
    $pickedByUsername = null;
    if ($membership['current_movie_picked_by'] !== null) {
        $picker = find_active_user_by_id($pdo, $membership['current_movie_picked_by']);
        if ($picker !== null) {
            $pickedByUsername = $picker['username'];
        }
    }
    $pickedUpdatedAt = format_timestamp_iso($membership['current_movie_updated_at']);

    if ($currentMoviesRaw !== []) {
        $rawMovieIds = array_map(static fn(array $item): int => (int) $item['movie_id'], $currentMoviesRaw);
        $summariesById = fetch_movie_summaries_by_ids($pdo, $rawMovieIds);
        $rank = 1;
        foreach ($currentMoviesRaw as $item) {
            $mid = (int) $item['movie_id'];
            if (!isset($summariesById[$mid])) {
                continue;
            }
            $payload = format_recommendation_payload(
                $summariesById[$mid],
                $item['match_percent'],
                $item['reason']
            );
            $payload['rank'] = $rank++;
            $payload['picked_by'] = $pickedByUsername;
            $payload['updated_at'] = $pickedUpdatedAt;
            $currentMovies[] = $payload;
        }
    }
    $currentMovie = $currentMovies[0] ?? null;

    // Prośby o dodanie użytkownika:
    // - Administrator widzi wszystkie oczekujące prośby w grupie.
    // - Zwykły członek widzi swoje prośby (oczekujące + ostatnio rozpatrzone).
    $pendingRequests = [];
    $myRequests = [];
    $pendingRequestedUserIdSet = [];

    if ($membership['is_admin']) {
        $reqStmt = $pdo->prepare('
            SELECT
                r.id,
                r.status,
                r.created_at,
                req.id AS requester_id,
                req.username AS requester_username,
                tgt.id AS target_id,
                tgt.username AS target_username
            FROM group_member_requests r
            INNER JOIN users req ON req.id = r.requested_by_user_id
            INNER JOIN users tgt ON tgt.id = r.target_user_id
            WHERE r.group_id = ? AND r.status = \'pending\'
            ORDER BY r.created_at ASC
        ');
        $reqStmt->execute([$groupId]);
        foreach ($reqStmt->fetchAll() as $rRow) {
            $targetUid = (int) $rRow['target_id'];
            $pendingRequestedUserIdSet[$targetUid] = true;
            $pendingRequests[] = [
                'id' => (int) $rRow['id'],
                'requester_id' => (int) $rRow['requester_id'],
                'requester_username' => (string) $rRow['requester_username'],
                'target_id' => $targetUid,
                'target_username' => (string) $rRow['target_username'],
                'status' => (string) $rRow['status'],
                'created_at' => format_timestamp_iso($rRow['created_at'] !== null ? (string) $rRow['created_at'] : null),
            ];
        }
    } else {
        $pendingReqTargetsStmt = $pdo->prepare('
            SELECT target_user_id
            FROM group_member_requests
            WHERE group_id = ? AND status = \'pending\'
        ');
        $pendingReqTargetsStmt->execute([$groupId]);
        foreach ($pendingReqTargetsStmt->fetchAll(PDO::FETCH_COLUMN) as $targetUid) {
            $pendingRequestedUserIdSet[(int) $targetUid] = true;
        }

        $myReqStmt = $pdo->prepare('
            SELECT
                r.id,
                r.status,
                r.created_at,
                r.reviewed_at,
                tgt.id AS target_id,
                tgt.username AS target_username
            FROM group_member_requests r
            INNER JOIN users tgt ON tgt.id = r.target_user_id
            WHERE r.group_id = ? AND r.requested_by_user_id = ?
            ORDER BY r.created_at DESC
            LIMIT 10
        ');
        $myReqStmt->execute([$groupId, $userId]);
        foreach ($myReqStmt->fetchAll() as $rRow) {
            $myRequests[] = [
                'id' => (int) $rRow['id'],
                'target_id' => (int) $rRow['target_id'],
                'target_username' => (string) $rRow['target_username'],
                'status' => (string) $rRow['status'],
                'created_at' => format_timestamp_iso($rRow['created_at'] !== null ? (string) $rRow['created_at'] : null),
                'reviewed_at' => format_timestamp_iso($rRow['reviewed_at'] !== null ? (string) $rRow['reviewed_at'] : null),
            ];
        }
    }

    // Oczekujące zaproszenia wysłane z tej grupy (do podglądu/anulowania przez administratora)
    $pendingInvitations = [];
    $pendingInvitedUserIdSet = [];
    if (group_invitations_table_exists($pdo)) {
        $invStmt = $pdo->prepare('
            SELECT
                gi.id,
                gi.invited_user_id,
                gi.created_at,
                u_target.username AS invited_username,
                u_by.username AS invited_by_username
            FROM group_invitations gi
            INNER JOIN users u_target ON u_target.id = gi.invited_user_id
            INNER JOIN users u_by ON u_by.id = gi.invited_by_user_id
            WHERE gi.group_id = ? AND gi.status = \'pending\'
            ORDER BY gi.created_at DESC
        ');
        $invStmt->execute([$groupId]);
        foreach ($invStmt->fetchAll() as $invRow) {
            $invUid = (int) $invRow['invited_user_id'];
            $pendingInvitedUserIdSet[$invUid] = true;
            if ($membership['is_admin']) {
                $pendingInvitations[] = [
                    'id' => (int) $invRow['id'],
                    'invited_user_id' => $invUid,
                    'invited_username' => (string) $invRow['invited_username'],
                    'invited_by_username' => (string) $invRow['invited_by_username'],
                    'created_at' => format_timestamp_iso($invRow['created_at'] !== null ? (string) $invRow['created_at'] : null),
                ];
            }
        }
    }

    // Znajomi zalogowanego użytkownika, którzy NIE są jeszcze w tej grupie,
    // ani nie mają oczekującego zaproszenia lub prośby o dodanie
    $allFriends = fetch_accepted_friends_simple($pdo, $userId);
    $invitableFriends = array_values(array_filter(
        $allFriends,
        static fn(array $friend): bool => !isset($memberIdSet[$friend['id']])
            && !isset($pendingInvitedUserIdSet[$friend['id']])
            && !isset($pendingRequestedUserIdSet[$friend['id']])
    ));

    $memberCount = count($members);
    $summaryParts = [
        $membership['is_temporary'] ? tr('Lobby tymczasowe', 'Temporary lobby') : tr('Grupa stała', 'Permanent group'),
        format_polish_member_count($memberCount),
    ];
    if ($membership['is_temporary']) {
        $summaryParts[] = format_temporary_expiry_label($membership['remaining_seconds']);
    }

    return [
        'group' => [
            'id' => $membership['id'],
            'name' => $membership['name'],
            'invite_code' => $membership['invite_code'],
            'invite_url' => build_group_invite_url($membership['invite_code']),
            'is_temporary' => $membership['is_temporary'],
            'role' => $membership['role'],
            'is_admin' => $membership['is_admin'],
            'member_count' => $memberCount,
            'member_count_label' => format_polish_member_count($memberCount),
            'summary' => implode(' · ', $summaryParts),
            'expiry_label' => $membership['is_temporary'] ? format_temporary_expiry_label($membership['remaining_seconds']) : null,
            'state_version' => $membership['state_version'],
            'rejected_count' => $rejectedCount,
        ],
        'current_movie' => $currentMovie,
        'current_movies' => $currentMovies,
        'picked_by' => $pickedByUsername,
        'members' => $members,
        'pending_requests' => $pendingRequests,
        'pending_invitations' => $pendingInvitations,
        'my_requests' => $myRequests,
        'invitable_friends' => $invitableFriends,
    ];
}
