<?php
declare(strict_types=1);

require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/movies_repository.php';

const PROFILE_AVATAR_MAX_BYTES = 2097152; // 2 MB
const PROFILE_AVATAR_SIZE_PX = 256;
const PROFILE_BIO_MAX_LENGTH = 500;
const PROFILE_AGE_MIN = 13;
const PROFILE_AGE_MAX = 120;

/**
 * Sprawdza, czy tabela user_profiles istnieje (i opcjonalnie tworzy ją automatycznie, jeśli brak).
 */
function ensure_user_profiles_table(PDO $pdo): bool
{
    static $ready = null;
    if ($ready === true) {
        return true;
    }

    try {
        $stmt = $pdo->query("SHOW TABLES LIKE 'user_profiles'");
        if ($stmt !== false && $stmt->fetchColumn() !== false) {
            $ready = true;
            return true;
        }

        // Automatyczne utworzenie tabeli, jeśli serwer ma uprawnienia CREATE TABLE
        $pdo->exec('
            CREATE TABLE IF NOT EXISTS user_profiles (
                user_id INT NOT NULL PRIMARY KEY,
                avatar_path VARCHAR(255) DEFAULT NULL,
                display_name VARCHAR(80) DEFAULT NULL,
                bio TEXT DEFAULT NULL,
                age TINYINT UNSIGNED DEFAULT NULL,
                location VARCHAR(100) DEFAULT NULL,
                favorite_genre VARCHAR(80) DEFAULT NULL,
                facebook_url VARCHAR(255) DEFAULT NULL,
                instagram_url VARCHAR(255) DEFAULT NULL,
                steam_url VARCHAR(255) DEFAULT NULL,
                discord_handle VARCHAR(100) DEFAULT NULL,
                updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                CONSTRAINT fk_user_profiles_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ');
        $ready = true;
        return true;
    } catch (PDOException $exception) {
        error_log('MovieMatch ensure_user_profiles_table error: ' . $exception->getMessage());
        $ready = false;
        return false;
    }
}

/**
 * Zwraca ścieżkę względną (URL) awatara, jeśli plik istnieje w app/uploads/avatars/.
 */
function user_avatar_url(?string $avatarPath): ?string
{
    if (!is_string($avatarPath)) {
        return null;
    }

    $clean = ltrim(str_replace('\\', '/', trim($avatarPath)), '/');
    if ($clean === '' || !preg_match('#^uploads/avatars/u[0-9]+_[a-f0-9]{16}\.(jpg|jpeg|png|webp)$#', $clean)) {
        return null;
    }

    $fullPath = dirname(__DIR__) . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $clean);
    if (!is_file($fullPath)) {
        return null;
    }

    return $clean;
}

/**
 * Zwraca inicjał użytkownika do zastępczego awatara (gdy brak zdjęcia).
 */
function user_avatar_initial(string $username, ?string $displayName = null): string
{
    $source = trim((string) ($displayName !== null && trim($displayName) !== '' ? $displayName : $username));
    if ($source === '') {
        return 'U';
    }
    $first = utf8_substr($source, 0, 1);
    return function_exists('mb_strtoupper') ? mb_strtoupper($first, 'UTF-8') : strtoupper($first);
}

/**
 * Waliduje i normalizuje link lub nick dla danej platformy społecznościowej.
 *
 * @return array{ok: bool, value: ?string, error: string}
 */
function normalize_social_link(string $platform, string $raw): array
{
    $trimmed = trim($raw);
    if ($trimmed === '') {
        return ['ok' => true, 'value' => null, 'error' => ''];
    }

    if (strlen($trimmed) > 240) {
        return [
            'ok' => false,
            'value' => null,
            'error' => tr('Adres lub nazwa profilu jest zbyt długa.', 'Profile URL or handle is too long.'),
        ];
    }

    // Ochrona przed znakami kontrolnymi, ukośnikami odwrotnymi oraz schematami javascript:, data:, vbscript: itp.
    if (preg_match('/[\x00-\x1F\x7F\\\\]/', $trimmed) || preg_match('/^\s*(javascript|data|vbscript|file):/i', $trimmed)) {
        return [
            'ok' => false,
            'value' => null,
            'error' => tr('Nieprawidłowy adres linku.', 'Invalid link URL.'),
        ];
    }

    if ($platform === 'discord') {
        if (preg_match('#^https?://#i', $trimmed)) {
            if (preg_match('/[\s\x00-\x1F\x7F\\\\]/', $trimmed)) {
                return ['ok' => false, 'value' => null, 'error' => 'Nieprawidłowy adres linku Discord.'];
            }
            $parsed = parse_url($trimmed);
            if ($parsed === false || isset($parsed['user']) || isset($parsed['pass']) || isset($parsed['port'])) {
                return ['ok' => false, 'value' => null, 'error' => 'Nieprawidłowy adres linku Discord.'];
            }
            $scheme = strtolower((string) ($parsed['scheme'] ?? ''));
            $host = strtolower((string) ($parsed['host'] ?? ''));
            $allowed = ['discord.com', 'www.discord.com', 'discord.gg', 'discordapp.com', 'www.discordapp.com'];
            if (!in_array($scheme, ['http', 'https'], true) || !in_array($host, $allowed, true)) {
                return [
                    'ok' => false,
                    'value' => null,
                    'error' => tr(
                        'Link Discord musi prowadzić do domeny discord.com lub discord.gg.',
                        'Discord link must point to discord.com or discord.gg.'
                    ),
                ];
            }
            $rawPath = trim((string) ($parsed['path'] ?? ''), '/');
            $path = $rawPath !== '' ? (preg_replace('#/+#', '/', $rawPath) ?? $rawPath) : '';
            $httpsUrl = 'https://' . $host . ($path !== '' ? '/' . $path : '');
            if (utf8_strlen($httpsUrl) > 100) {
                return ['ok' => false, 'value' => null, 'error' => 'Link Discord może mieć maksymalnie 100 znaków.'];
            }
            return ['ok' => true, 'value' => $httpsUrl, 'error' => ''];
        }

        $handle = ltrim($trimmed, '@');
        if (utf8_strlen($handle) < 2 || utf8_strlen($handle) > 64 || !preg_match('/^[a-zA-Z0-9._#\- ]+$/', $handle)) {
            return [
                'ok' => false,
                'value' => null,
                'error' => tr(
                    'Podaj poprawny nick Discord (np. twojnick) albo link discord.com / discord.gg.',
                    'Enter a valid Discord handle (e.g. yourhandle) or a discord.com / discord.gg link.'
                ),
            ];
        }

        return ['ok' => true, 'value' => $handle, 'error' => ''];
    }

    $platformRules = [
        'facebook' => [
            'label' => 'Facebook',
            'hosts' => ['facebook.com', 'www.facebook.com', 'm.facebook.com', 'fb.com', 'www.fb.com'],
            'base' => 'https://www.facebook.com/',
            'handle_re' => '/^[a-zA-Z0-9._\-]{2,80}$/',
        ],
        'instagram' => [
            'label' => 'Instagram',
            'hosts' => ['instagram.com', 'www.instagram.com', 'instagr.am'],
            'base' => 'https://www.instagram.com/',
            'handle_re' => '/^[a-zA-Z0-9._]{1,60}$/',
        ],
        'steam' => [
            'label' => 'Steam',
            'hosts' => ['steamcommunity.com', 'www.steamcommunity.com', 's.team'],
            'base' => 'https://steamcommunity.com/id/',
            'handle_re' => '/^[a-zA-Z0-9._\-]{2,64}$/',
        ],
    ];

    if (!isset($platformRules[$platform])) {
        return ['ok' => false, 'value' => null, 'error' => tr('Nieznana platforma.', 'Unknown platform.')];
    }

    $rule = $platformRules[$platform];

    // Pełny adres URL (z https:// lub z domeną bez protokołu np. instagram.com/nick)
    $looksLikeUrl = (bool) preg_match('#^https?://#i', $trimmed);
    if (!$looksLikeUrl) {
        foreach ($rule['hosts'] as $h) {
            if (stripos($trimmed, $h . '/') === 0 || strcasecmp($trimmed, $h) === 0) {
                $trimmed = 'https://' . $trimmed;
                $looksLikeUrl = true;
                break;
            }
        }
    }

    if ($looksLikeUrl) {
        if (preg_match('/[\s\x00-\x1F\x7F\\\\]/', $trimmed)) {
            return [
                'ok' => false,
                'value' => null,
                'error' => 'Link ' . $rule['label'] . ' zawiera niedozwolone znaki.',
            ];
        }

        $parsed = parse_url($trimmed);
        if ($parsed === false || isset($parsed['user']) || isset($parsed['pass']) || isset($parsed['port'])) {
            return [
                'ok' => false,
                'value' => null,
                'error' => 'Nieprawidłowy adres linku ' . $rule['label'] . '.',
            ];
        }

        $scheme = strtolower((string) ($parsed['scheme'] ?? ''));
        $host = strtolower((string) ($parsed['host'] ?? ''));
        $rawPath = trim((string) ($parsed['path'] ?? ''), '/');
        $path = $rawPath !== '' ? (preg_replace('#/+#', '/', $rawPath) ?? $rawPath) : '';

        if (!in_array($scheme, ['http', 'https'], true) || !in_array($host, $rule['hosts'], true)) {
            return [
                'ok' => false,
                'value' => null,
                'error' => tr(
                    'Link :label musi wskazywać na oficjalną domenę :label.',
                    ':label link must point to an official :label domain.',
                    ['label' => $rule['label']]
                ),
            ];
        }

        if ($path === '') {
            return [
                'ok' => false,
                'value' => null,
                'error' => tr(
                    'Podaj pełny link do swojego profilu :label (nie samą stronę główną).',
                    'Enter the full link to your :label profile (not just the homepage).',
                    ['label' => $rule['label']]
                ),
            ];
        }

        $httpsUrl = 'https://' . $host . '/' . $path;
        if ($platform === 'facebook' && strcasecmp($path, 'profile.php') === 0 && isset($parsed['query'])) {
            parse_str((string) $parsed['query'], $queryParams);
            if (isset($queryParams['id']) && is_string($queryParams['id']) && ctype_digit($queryParams['id'])) {
                $httpsUrl .= '?id=' . $queryParams['id'];
            }
        }

        if (utf8_strlen($httpsUrl) > 255) {
            return [
                'ok' => false,
                'value' => null,
                'error' => 'Adres linku ' . $rule['label'] . ' jest zbyt długi.',
            ];
        }

        return ['ok' => true, 'value' => $httpsUrl, 'error' => ''];
    }

    // Skrócony nick / handle (np. @jan_kowalski lub jan.kowalski)
    $handle = ltrim($trimmed, '@/');
    if (!preg_match($rule['handle_re'], $handle)) {
        return [
            'ok' => false,
            'value' => null,
            'error' => tr(
                'Podaj poprawny link do profilu :label lub samą nazwę użytkownika.',
                'Enter a valid :label profile link or just your username.',
                ['label' => $rule['label']]
            ),
        ];
    }

    // Dla Steam: jeśli użytkownik wpisał 17-cyfrowy SteamID64, budujemy /profiles/<id>
    if ($platform === 'steam' && preg_match('/^[0-9]{17}$/', $handle)) {
        return ['ok' => true, 'value' => 'https://steamcommunity.com/profiles/' . $handle, 'error' => ''];
    }

    return ['ok' => true, 'value' => $rule['base'] . rawurlencode($handle), 'error' => ''];
}

/**
 * Zwraca krótki, czytelny opis linku społecznościowego do wyświetlenia na karcie profilu.
 */
function format_social_display_label(string $platform, string $value): string
{
    if ($platform === 'discord' && !preg_match('#^https?://#i', $value)) {
        return $value;
    }

    $parsed = parse_url($value);
    $path = trim((string) ($parsed['path'] ?? ''), '/');
    if ($path === '') {
        return $value;
    }

    if ($platform === 'steam') {
        $path = preg_replace('#^(id|profiles)/#', '', $path) ?? $path;
    }

    $decoded = rawurldecode($path);
    return $platform === 'instagram' ? '@' . ltrim($decoded, '@') : $decoded;
}

/**
 * Pobiera pełny profil użytkownika po ID (z bezpiecznym fallbackiem, gdy brak rekordu w user_profiles).
 *
 * @return array<string, mixed>|null
 */
function fetch_user_profile_by_id(PDO $pdo, int $userId): ?array
{
    $hasTable = ensure_user_profiles_table($pdo);

    if ($hasTable) {
        $stmt = $pdo->prepare('
            SELECT
                u.id,
                u.username,
                u.email,
                (SELECT COUNT(*) FROM ratings r WHERE r.user_id = u.id) AS rated_movies_count,
                u.created_at,
                p.avatar_path,
                p.display_name,
                p.bio,
                p.age,
                p.location,
                p.favorite_genre,
                p.facebook_url,
                p.instagram_url,
                p.steam_url,
                p.discord_handle,
                p.updated_at AS profile_updated_at
            FROM users u
            LEFT JOIN user_profiles p ON p.user_id = u.id
            WHERE u.id = ? AND u.is_active = 1
            LIMIT 1
        ');
    } else {
        $stmt = $pdo->prepare('
            SELECT
                u.id,
                u.username,
                u.email,
                (SELECT COUNT(*) FROM ratings r WHERE r.user_id = u.id) AS rated_movies_count,
                u.created_at
            FROM users u
            WHERE u.id = ? AND u.is_active = 1
            LIMIT 1
        ');
    }

    $stmt->execute([$userId]);
    $row = $stmt->fetch();
    if ($row === false) {
        return null;
    }

    return map_user_profile_row($row);
}

/**
 * Pobiera profil użytkownika po nazwie użytkownika (dla widoku publicznego profile.php?u=...).
 *
 * @return array<string, mixed>|null
 */
function fetch_user_profile_by_username(PDO $pdo, string $username): ?array
{
    $clean = trim($username);
    if ($clean === '') {
        return null;
    }

    $hasTable = ensure_user_profiles_table($pdo);

    if ($hasTable) {
        $stmt = $pdo->prepare('
            SELECT
                u.id,
                u.username,
                u.email,
                (SELECT COUNT(*) FROM ratings r WHERE r.user_id = u.id) AS rated_movies_count,
                u.created_at,
                p.avatar_path,
                p.display_name,
                p.bio,
                p.age,
                p.location,
                p.favorite_genre,
                p.facebook_url,
                p.instagram_url,
                p.steam_url,
                p.discord_handle,
                p.updated_at AS profile_updated_at
            FROM users u
            LEFT JOIN user_profiles p ON p.user_id = u.id
            WHERE u.username = ? AND u.is_active = 1
            LIMIT 1
        ');
    } else {
        $stmt = $pdo->prepare('
            SELECT
                u.id,
                u.username,
                u.email,
                (SELECT COUNT(*) FROM ratings r WHERE r.user_id = u.id) AS rated_movies_count,
                u.created_at
            FROM users u
            WHERE u.username = ? AND u.is_active = 1
            LIMIT 1
        ');
    }

    $stmt->execute([$clean]);
    $row = $stmt->fetch();
    if ($row === false) {
        return null;
    }

    return map_user_profile_row($row);
}

/**
 * Mapuje wiersz SQL na ustandaryzowaną tablicę profilu.
 *
 * @param array<string, mixed> $row
 * @return array<string, mixed>
 */
function map_user_profile_row(array $row): array
{
    $avatarPath = isset($row['avatar_path']) && is_string($row['avatar_path']) ? $row['avatar_path'] : null;
    $displayName = isset($row['display_name']) && is_string($row['display_name']) ? trim($row['display_name']) : '';
    $username = (string) $row['username'];

    return [
        'id' => (int) $row['id'],
        'username' => $username,
        'email' => (string) $row['email'],
        'rated_movies_count' => (int) ($row['rated_movies_count'] ?? 0),
        'created_at' => (string) ($row['created_at'] ?? ''),
        'avatar_path' => $avatarPath,
        'avatar_url' => user_avatar_url($avatarPath),
        'avatar_initial' => user_avatar_initial($username, $displayName),
        'display_name' => $displayName,
        'bio' => isset($row['bio']) && is_string($row['bio']) ? trim($row['bio']) : '',
        'age' => isset($row['age']) && is_numeric($row['age']) ? (int) $row['age'] : null,
        'location' => isset($row['location']) && is_string($row['location']) ? trim($row['location']) : '',
        'favorite_genre' => isset($row['favorite_genre']) && is_string($row['favorite_genre']) ? trim($row['favorite_genre']) : '',
        'facebook_url' => isset($row['facebook_url']) && is_string($row['facebook_url']) ? trim($row['facebook_url']) : '',
        'instagram_url' => isset($row['instagram_url']) && is_string($row['instagram_url']) ? trim($row['instagram_url']) : '',
        'steam_url' => isset($row['steam_url']) && is_string($row['steam_url']) ? trim($row['steam_url']) : '',
        'discord_handle' => isset($row['discord_handle']) && is_string($row['discord_handle']) ? trim($row['discord_handle']) : '',
        'profile_updated_at' => isset($row['profile_updated_at']) && is_string($row['profile_updated_at']) ? $row['profile_updated_at'] : '',
    ];
}

/**
 * Pobiera mapę ścieżek awatarów [user_id => avatar_url] dla podanej listy ID użytkowników.
 *
 * @param list<int> $userIds
 * @return array<int, string>
 */
function fetch_avatar_urls_for_users(PDO $pdo, array $userIds): array
{
    $cleanIds = array_values(array_unique(array_filter(
        array_map('intval', $userIds),
        static fn(int $id): bool => $id > 0
    )));
    if ($cleanIds === [] || !ensure_user_profiles_table($pdo)) {
        return [];
    }

    $placeholders = implode(', ', array_fill(0, count($cleanIds), '?'));
    $stmt = $pdo->prepare("SELECT user_id, avatar_path FROM user_profiles WHERE user_id IN ({$placeholders}) AND avatar_path IS NOT NULL");
    $stmt->execute($cleanIds);

    $result = [];
    foreach ($stmt->fetchAll() as $row) {
        $url = user_avatar_url(is_string($row['avatar_path']) ? $row['avatar_path'] : null);
        if ($url !== null) {
            $result[(int) $row['user_id']] = $url;
        }
    }

    return $result;
}

/**
 * Pobiera ostatnio ocenione filmy użytkownika (z plakatami i ewentualnym fragmentem recenzji) na jego profil.
 *
 * @return list<array<string, mixed>>
 */
function fetch_user_recent_ratings_for_profile(PDO $pdo, int $userId, int $limit = 6): array
{
    $safeLimit = max(1, min(12, $limit));
    $titleExpr = sql_movie_title_expr($pdo, 'm');
    $stmt = $pdo->prepare("
        SELECT
            r.rating,
            r.review_text,
            r.updated_at,
            m.id AS movie_id,
            {$titleExpr} AS title,
            m.release_year,
            m.poster_path
        FROM ratings r
        INNER JOIN movies m ON m.id = r.movie_id
        WHERE r.user_id = ?
        ORDER BY r.updated_at DESC, r.id DESC
        LIMIT ?
    ");
    $stmt->bindValue(1, $userId, PDO::PARAM_INT);
    $stmt->bindValue(2, $safeLimit, PDO::PARAM_INT);
    $stmt->execute();

    $items = [];
    foreach ($stmt->fetchAll() as $row) {
        $items[] = [
            'movie_id' => (int) $row['movie_id'],
            'title' => (string) $row['title'],
            'release_year' => $row['release_year'] !== null ? (int) $row['release_year'] : null,
            'poster_url' => build_poster_url(is_string($row['poster_path']) ? $row['poster_path'] : null),
            'rating' => (float) $row['rating'],
            'rating_formatted' => format_rating_pl((float) $row['rating']),
            'review_text' => isset($row['review_text']) && is_string($row['review_text']) ? trim($row['review_text']) : '',
            'updated_at' => (string) ($row['updated_at'] ?? ''),
        ];
    }

    return $items;
}

/**
 * Usuwa plik poprzedniego awatara z dysku (bezpiecznie, wyłącznie w app/uploads/avatars/).
 */
function delete_avatar_file(?string $avatarPath): void
{
    $valid = user_avatar_url($avatarPath);
    if ($valid === null) {
        return;
    }

    $fullPath = dirname(__DIR__) . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $valid);
    if (is_file($fullPath)) {
        @unlink($fullPath);
    }
}

/**
 * Waliduje i zapisuje przesłane zdjęcie profilowe (JPEG / PNG / WebP, maks. 2 MB).
 * Gdy dostępne jest rozszerzenie GD, docina do kwadratu 256×256 i re-koduje obraz (usuwa metadane EXIF).
 *
 * @param array<string, mixed> $file
 * @return array{ok: bool, path: ?string, error: string}
 */
function process_avatar_upload(int $userId, array $file): array
{
    $errorCode = (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE);
    if ($errorCode === UPLOAD_ERR_NO_FILE) {
        return ['ok' => true, 'path' => null, 'error' => ''];
    }

    if ($errorCode === UPLOAD_ERR_INI_SIZE || $errorCode === UPLOAD_ERR_FORM_SIZE) {
        return [
            'ok' => false,
            'path' => null,
            'error' => tr('Zdjęcie jest zbyt duże. Maksymalny rozmiar to 2 MB.', 'Image is too large. Maximum size is 2 MB.'),
        ];
    }

    if ($errorCode !== UPLOAD_ERR_OK) {
        return [
            'ok' => false,
            'path' => null,
            'error' => tr('Nie udało się przesłać pliku zdjęcia. Spróbuj ponownie.', 'Failed to upload the image file. Please try again.'),
        ];
    }

    $tmpPath = isset($file['tmp_name']) && is_string($file['tmp_name']) ? $file['tmp_name'] : '';
    $size = (int) ($file['size'] ?? 0);
    if ($tmpPath === '' || !is_file($tmpPath) || $size <= 0) {
        return [
            'ok' => false,
            'path' => null,
            'error' => tr('Przesłany plik jest pusty lub nieprawidłowy.', 'The uploaded file is empty or invalid.'),
        ];
    }

    if ($size > PROFILE_AVATAR_MAX_BYTES) {
        return [
            'ok' => false,
            'path' => null,
            'error' => tr('Zdjęcie jest zbyt duże. Maksymalny rozmiar to 2 MB.', 'Image is too large. Maximum size is 2 MB.'),
        ];
    }

    $imageInfo = @getimagesize($tmpPath);
    if ($imageInfo === false || empty($imageInfo[0]) || empty($imageInfo[1])) {
        return [
            'ok' => false,
            'path' => null,
            'error' => tr('Plik nie jest prawidłowym obrazem (dozwolone: JPG, PNG, WebP).', 'The file is not a valid image (allowed: JPG, PNG, WebP).'),
        ];
    }

    $width = (int) $imageInfo[0];
    $height = (int) $imageInfo[1];
    $mime = strtolower((string) ($imageInfo['mime'] ?? ''));

    if ($width < 32 || $height < 32 || $width > 4096 || $height > 4096) {
        return [
            'ok' => false,
            'path' => null,
            'error' => tr(
                'Wymiary zdjęcia muszą mieścić się między 32×32 a 4096×4096 px.',
                'Image dimensions must be between 32×32 and 4096×4096 px.'
            ),
        ];
    }

    $mimeToExt = [
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/webp' => 'webp',
    ];
    if (!isset($mimeToExt[$mime])) {
        return [
            'ok' => false,
            'path' => null,
            'error' => tr(
                'Dozwolone są wyłącznie zdjęcia w formacie JPG, PNG lub WebP.',
                'Only JPG, PNG, or WebP images are allowed.'
            ),
        ];
    }

    $avatarsDir = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'uploads' . DIRECTORY_SEPARATOR . 'avatars';
    if (!is_dir($avatarsDir) && !@mkdir($avatarsDir, 0755, true)) {
        return [
            'ok' => false,
            'path' => null,
            'error' => tr(
                'Brak uprawnień zapisu w katalogu awatarów na serwerze.',
                'Missing write permissions for the server avatars directory.'
            ),
        ];
    }

    $randomToken = bin2hex(random_bytes(8));

    // Re-kodowanie i kadrowanie do 256×256 przez GD (czyści EXIF i usuwa potencjalne złośliwe bloki)
    $gdAvailable = function_exists('imagecreatetruecolor')
        && (($mime === 'image/jpeg' && function_exists('imagecreatefromjpeg'))
            || ($mime === 'image/png' && function_exists('imagecreatefrompng'))
            || ($mime === 'image/webp' && function_exists('imagecreatefromwebp')));

    if ($gdAvailable) {
        $srcImage = match ($mime) {
            'image/jpeg' => @imagecreatefromjpeg($tmpPath),
            'image/png' => @imagecreatefrompng($tmpPath),
            'image/webp' => @imagecreatefromwebp($tmpPath),
            default => false,
        };

        if ($srcImage === false) {
            return [
                'ok' => false,
                'path' => null,
                'error' => 'Nie udało się bezpiecznie przetworzyć pliku obrazu. Wybierz poprawny plik JPG, PNG lub WebP.',
            ];
        }

        $side = min($width, $height);
        $srcX = intdiv($width - $side, 2);
        $srcY = intdiv($height - $side, 2);

        $dstSize = PROFILE_AVATAR_SIZE_PX;
        $dstImage = imagecreatetruecolor($dstSize, $dstSize);
        imagealphablending($dstImage, false);
        imagesavealpha($dstImage, true);
        $transparent = imagecolorallocatealpha($dstImage, 0, 0, 0, 127);
        imagefilledrectangle($dstImage, 0, 0, $dstSize, $dstSize, $transparent);

        imagecopyresampled($dstImage, $srcImage, 0, 0, $srcX, $srcY, $dstSize, $dstSize, $side, $side);

        $useWebp = function_exists('imagewebp');
        $ext = $useWebp ? 'webp' : ($mime === 'image/png' ? 'png' : 'jpg');
        $filename = 'u' . $userId . '_' . $randomToken . '.' . $ext;
        $destPath = $avatarsDir . DIRECTORY_SEPARATOR . $filename;

        $saved = false;
        if ($useWebp) {
            $saved = @imagewebp($dstImage, $destPath, 86);
        } elseif ($ext === 'png') {
            $saved = @imagepng($dstImage, $destPath, 6);
        } else {
            $saved = @imagejpeg($dstImage, $destPath, 88);
        }

        imagedestroy($srcImage);
        imagedestroy($dstImage);

        if ($saved && is_file($destPath)) {
            return ['ok' => true, 'path' => 'uploads/avatars/' . $filename, 'error' => ''];
        }

        if (is_file($destPath)) {
            @unlink($destPath);
        }

        return [
            'ok' => false,
            'path' => null,
            'error' => 'Nie udało się bezpiecznie przetworzyć pliku obrazu. Wybierz poprawny plik JPG, PNG lub WebP.',
        ];
    }

    // Fallback gdy brak rozszerzenia GD — akceptujemy wyłącznie prawdziwy plik z uploadu HTTP
    if (!is_uploaded_file($tmpPath)) {
        return ['ok' => false, 'path' => null, 'error' => 'Nieprawidłowe źródło pliku zdjęcia.'];
    }

    $ext = $mimeToExt[$mime];
    $filename = 'u' . $userId . '_' . $randomToken . '.' . $ext;
    $destPath = $avatarsDir . DIRECTORY_SEPARATOR . $filename;

    $moved = @move_uploaded_file($tmpPath, $destPath);
    if (!$moved || !is_file($destPath)) {
        return [
            'ok' => false,
            'path' => null,
            'error' => tr(
                'Nie udało się zapisać zdjęcia profilowego na serwerze.',
                'Failed to save the profile picture on the server.'
            ),
        ];
    }

    return ['ok' => true, 'path' => 'uploads/avatars/' . $filename, 'error' => ''];
}

/**
 * Waliduje dane formularza profilu i zapisuje je do tabeli user_profiles.
 *
 * @param array<string, mixed> $post
 * @param array<string, mixed>|null $avatarFile
 * @return array{ok: bool, errors: array<string, string>, message: string}
 */
function validate_and_save_user_profile(
    PDO $pdo,
    int $userId,
    array $post,
    ?array $avatarFile = null,
    bool $removeAvatar = false
): array {
    $errors = [
        'avatar' => '',
        'display_name' => '',
        'age' => '',
        'location' => '',
        'favorite_genre' => '',
        'bio' => '',
        'facebook_url' => '',
        'instagram_url' => '',
        'steam_url' => '',
        'discord_handle' => '',
    ];

    if (!ensure_user_profiles_table($pdo)) {
        return [
            'ok' => false,
            'errors' => $errors,
            'message' => tr(
                'Tabela profili nie istnieje. Uruchom migrację 011_user_profiles.sql.',
                'Profiles table does not exist. Run migration 011_user_profiles.sql.'
            ),
        ];
    }

    $displayName = trim((string) ($post['display_name'] ?? ''));
    if (utf8_strlen($displayName) > 80) {
        $errors['display_name'] = tr(
            'Nazwa wyświetlana może mieć maksymalnie 80 znaków.',
            'Display name can be at most 80 characters.'
        );
    }

    $rawAge = trim((string) ($post['age'] ?? ''));
    $ageValue = null;
    if ($rawAge !== '') {
        if (!ctype_digit($rawAge)) {
            $errors['age'] = tr('Wiek musi być liczbą całkowitą.', 'Age must be a whole number.');
        } else {
            $ageInt = (int) $rawAge;
            if ($ageInt < PROFILE_AGE_MIN || $ageInt > PROFILE_AGE_MAX) {
                $errors['age'] = tr(
                    'Wiek musi mieścić się w przedziale :min–:max lat.',
                    'Age must be between :min and :max years.',
                    ['min' => PROFILE_AGE_MIN, 'max' => PROFILE_AGE_MAX]
                );
            } else {
                $ageValue = $ageInt;
            }
        }
    }

    $location = trim((string) ($post['location'] ?? ''));
    if (utf8_strlen($location) > 100) {
        $errors['location'] = tr(
            'Lokalizacja może mieć maksymalnie 100 znaków.',
            'Location can be at most 100 characters.'
        );
    }

    $favoriteGenre = trim((string) ($post['favorite_genre'] ?? ''));
    if (utf8_strlen($favoriteGenre) > 80) {
        $errors['favorite_genre'] = tr(
            'Ulubiony gatunek / motto może mieć maksymalnie 80 znaków.',
            'Favorite genre / vibe can be at most 80 characters.'
        );
    }

    $bio = trim(str_replace(["\r\n", "\r"], "\n", (string) ($post['bio'] ?? '')));
    if (utf8_strlen($bio) > PROFILE_BIO_MAX_LENGTH) {
        $errors['bio'] = tr(
            'Opis może mieć maksymalnie :max znaków.',
            'Bio can be at most :max characters.',
            ['max' => PROFILE_BIO_MAX_LENGTH]
        );
    }

    $fbCheck = normalize_social_link('facebook', (string) ($post['facebook_url'] ?? ''));
    if (!$fbCheck['ok']) {
        $errors['facebook_url'] = $fbCheck['error'];
    }

    $igCheck = normalize_social_link('instagram', (string) ($post['instagram_url'] ?? ''));
    if (!$igCheck['ok']) {
        $errors['instagram_url'] = $igCheck['error'];
    }

    $steamCheck = normalize_social_link('steam', (string) ($post['steam_url'] ?? ''));
    if (!$steamCheck['ok']) {
        $errors['steam_url'] = $steamCheck['error'];
    }

    $discordCheck = normalize_social_link('discord', (string) ($post['discord_handle'] ?? ''));
    if (!$discordCheck['ok']) {
        $errors['discord_handle'] = $discordCheck['error'];
    }

    $hasErrors = array_filter($errors, static fn(string $e): bool => $e !== '') !== [];
    if ($hasErrors) {
        return [
            'ok' => false,
            'errors' => $errors,
            'message' => tr('Popraw oznaczone pola profilu.', 'Please fix the highlighted profile fields.'),
        ];
    }

    $currentProfile = fetch_user_profile_by_id($pdo, $userId);
    $oldAvatarPath = $currentProfile !== null ? ($currentProfile['avatar_path'] ?? null) : null;
    $newAvatarPath = is_string($oldAvatarPath) ? $oldAvatarPath : null;
    $uploadedNewPath = null;

    if ($removeAvatar) {
        $newAvatarPath = null;
    }

    if (is_array($avatarFile) && (int) ($avatarFile['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
        $uploadResult = process_avatar_upload($userId, $avatarFile);
        if (!$uploadResult['ok']) {
            $errors['avatar'] = $uploadResult['error'];
            return [
                'ok' => false,
                'errors' => $errors,
                'message' => $uploadResult['error'],
            ];
        }
        if ($uploadResult['path'] !== null) {
            $uploadedNewPath = $uploadResult['path'];
            $newAvatarPath = $uploadedNewPath;
        }
    }

    try {
        $stmt = $pdo->prepare('
            INSERT INTO user_profiles (
                user_id,
                avatar_path,
                display_name,
                bio,
                age,
                location,
                favorite_genre,
                facebook_url,
                instagram_url,
                steam_url,
                discord_handle
            ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
            ON DUPLICATE KEY UPDATE
                avatar_path = VALUES(avatar_path),
                display_name = VALUES(display_name),
                bio = VALUES(bio),
                age = VALUES(age),
                location = VALUES(location),
                favorite_genre = VALUES(favorite_genre),
                facebook_url = VALUES(facebook_url),
                instagram_url = VALUES(instagram_url),
                steam_url = VALUES(steam_url),
                discord_handle = VALUES(discord_handle)
        ');

        $stmt->execute([
            $userId,
            $newAvatarPath,
            $displayName !== '' ? $displayName : null,
            $bio !== '' ? $bio : null,
            $ageValue,
            $location !== '' ? $location : null,
            $favoriteGenre !== '' ? $favoriteGenre : null,
            $fbCheck['value'],
            $igCheck['value'],
            $steamCheck['value'],
            $discordCheck['value'],
        ]);
    } catch (Throwable $exception) {
        if ($uploadedNewPath !== null) {
            delete_avatar_file($uploadedNewPath);
        }
        throw $exception;
    }

    // Usuń stary plik awatara dopiero po udanym zapisie do bazy
    if (is_string($oldAvatarPath) && $oldAvatarPath !== '' && $oldAvatarPath !== $newAvatarPath) {
        delete_avatar_file($oldAvatarPath);
    }

    return [
        'ok' => true,
        'errors' => $errors,
        'message' => tr('Twój profil został zaktualizowany.', 'Your profile has been updated.'),
    ];
}
