<?php
declare(strict_types=1);

require_once __DIR__ . '/db.php';

/**
 * Zwraca bazowy adres lokalnego mikroserwisu ML z pliku .env.
 */
function ml_service_url(): string
{
    return rtrim(env_value('ML_SERVICE_URL', 'http://127.0.0.1:8001'), '/');
}

/**
 * Zwraca kod statusu HTTP ostatniego żądania wykonanego przez ml_http_request() (0 przy braku odpowiedzi / błędzie połączenia).
 */
function ml_last_http_status(?int $setStatus = null): int
{
    static $lastStatus = 0;
    if ($setStatus !== null) {
        $lastStatus = $setStatus;
    }
    return $lastStatus;
}

/**
 * Wysyła żądanie HTTP do lokalnego mikroserwisu ML z krótkim timeoutem (fail-safe).
 * Zwraca zdekodowaną tablicę JSON lub null w razie błędu / niedostępności serwisu.
 *
 * @param array<string, mixed>|null $jsonBody
 * @return array<string, mixed>|null
 */
function ml_http_request(string $method, string $path, ?array $jsonBody = null): ?array
{
    ml_last_http_status(0);
    $url = ml_service_url() . $path;
    $encodedBody = null;
    if ($jsonBody !== null) {
        $encoded = json_encode($jsonBody, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if (!is_string($encoded)) {
            return null;
        }
        $encodedBody = $encoded;
    }

    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        if ($ch === false) {
            return null;
        }

        $headers = ['Accept: application/json'];
        $options = [
            CURLOPT_CUSTOMREQUEST  => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 1,
            CURLOPT_TIMEOUT        => 2,
        ];

        if ($encodedBody !== null) {
            $headers[] = 'Content-Type: application/json';
            $options[CURLOPT_POSTFIELDS] = $encodedBody;
        }

        $options[CURLOPT_HTTPHEADER] = $headers;
        curl_setopt_array($ch, $options);

        $body = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        ml_last_http_status($status);
        $curlError = curl_error($ch);
        curl_close($ch);

        if (!is_string($body) || $status !== 200) {
            error_log("MovieMatch ML error ({$method} {$path}): HTTP {$status} {$curlError}");
            return null;
        }

        $decoded = json_decode($body, true);
        return is_array($decoded) ? $decoded : null;
    }

    if (ini_get('allow_url_fopen')) {
        $headerLines = "Accept: application/json\r\n";
        $httpOptions = [
            'method'        => $method,
            'timeout'       => 2,
            'ignore_errors' => true,
        ];

        if ($encodedBody !== null) {
            $headerLines .= "Content-Type: application/json\r\n";
            $httpOptions['content'] = $encodedBody;
        }
        $httpOptions['header'] = $headerLines;

        $context = stream_context_create(['http' => $httpOptions]);
        $stream = @fopen($url, 'rb', false, $context);
        if ($stream === false) {
            error_log("MovieMatch ML stream error ({$method} {$path}): connection failed");
            return null;
        }
        $body = stream_get_contents($stream);
        $meta = stream_get_meta_data($stream);
        fclose($stream);

        $status = 0;
        $headers = isset($meta['wrapper_data']) && is_array($meta['wrapper_data']) ? $meta['wrapper_data'] : [];
        if (isset($headers[0]) && is_string($headers[0]) && preg_match('/\s(\d{3})\b/', $headers[0], $matches)) {
            $status = (int) $matches[1];
        }
        ml_last_http_status($status);

        if (!is_string($body) || $status !== 200) {
            error_log("MovieMatch ML stream error ({$method} {$path}): HTTP {$status}");
            return null;
        }

        $decoded = json_decode($body, true);
        return is_array($decoded) ? $decoded : null;
    }

    return null;
}

/**
 * Zwraca status zdrowia mikroserwisu ML lub null, gdy serwis nie odpowiada.
 *
 * @return array<string, mixed>|null
 */
function ml_health(): ?array
{
    return ml_http_request('GET', '/ml/health');
}

/**
 * Zleca przeliczenie wektora preferencji użytkownika w mikroserwisie ML.
 * Wywołuj po zapisaniu ankiety, dodaniu/edycji oceny oraz usunięciu oceny (po COMMIT w bazie).
 */
function ml_recompute_user(int $userId): bool
{
    if ($userId <= 0) {
        return false;
    }

    $resp = ml_http_request('POST', '/ml/users/' . $userId . '/recompute');
    return is_array($resp) && !empty($resp['ok']);
}

/**
 * Pobiera listę rekomendacji z mikroserwisu ML.
 * Zwraca tablicę pozycji (może być pusta, gdy brak kandydatów) lub null, gdy serwis nie odpowiada.
 *
 * @return list<array<string, mixed>>|null
 */
function ml_get_user_recommendations(int $userId, int $limit = 10): ?array
{
    if ($userId <= 0) {
        return null;
    }

    $limit = max(1, min(50, $limit));
    $resp = ml_http_request('GET', '/ml/users/' . $userId . '/recommend?limit=' . $limit);
    if (!is_array($resp) || empty($resp['ok']) || !isset($resp['items']) || !is_array($resp['items'])) {
        return null;
    }

    return array_values($resp['items']);
}

/**
 * Pobiera rekomendacje grupowe (Average + Least Misery) dla listy użytkowników.
 * Zwraca tablicę pozycji (może być pusta) lub null, gdy serwis nie odpowiada (wtedy fallback SQL).
 *
 * @param list<int> $userIds
 * @param list<int> $excludedMovieIds
 * @return list<array<string, mixed>>|null
 */
function ml_get_group_recommendations(array $userIds, array $excludedMovieIds = [], int $limit = 10): ?array
{
    $cleanUserIds = [];
    foreach ($userIds as $uid) {
        $intId = (int) $uid;
        if ($intId > 0) {
            $cleanUserIds[$intId] = $intId;
        }
    }
    if ($cleanUserIds === []) {
        return null;
    }

    $cleanExcluded = [];
    foreach ($excludedMovieIds as $mid) {
        $intId = (int) $mid;
        if ($intId > 0) {
            $cleanExcluded[$intId] = $intId;
        }
    }

    $limit = max(1, min(50, $limit));
    $resp = ml_http_request('POST', '/ml/groups/recommend', [
        'user_ids' => array_values($cleanUserIds),
        'excluded_movie_ids' => array_values($cleanExcluded),
        'limit' => $limit,
    ]);
    if (!is_array($resp) || empty($resp['ok']) || !isset($resp['items']) || !is_array($resp['items'])) {
        return null;
    }

    return array_values($resp['items']);
}

/**
 * Pyta mikroserwis ML o miejsce w rankingu bliskości wektorowej zgadywanego filmu względem filmu dnia.
 *
 * @return array{movie_id: int, rank: int, total: int, similarity: float, match_percent: int, is_exact: bool}|null
 */
function ml_game_rank(int $targetMovieId, int $guessMovieId): ?array
{
    if ($targetMovieId <= 0 || $guessMovieId <= 0) {
        ml_last_http_status(0);
        return null;
    }

    $query = http_build_query([
        'target_movie_id' => $targetMovieId,
        'guess_movie_id' => $guessMovieId,
    ]);
    $resp = ml_http_request('GET', '/ml/game/rank?' . $query);
    if (!is_array($resp) || empty($resp['ok']) || !isset($resp['rank'], $resp['total'])) {
        return null;
    }

    return [
        'movie_id' => (int) ($resp['movie_id'] ?? $guessMovieId),
        'rank' => (int) $resp['rank'],
        'total' => (int) $resp['total'],
        'similarity' => isset($resp['similarity']) ? (float) $resp['similarity'] : 0.0,
        'match_percent' => isset($resp['match_percent']) ? (int) $resp['match_percent'] : 0,
        'is_exact' => !empty($resp['is_exact']) || (int) $resp['rank'] === 1,
    ];
}

/**
 * Pobiera podpowiedź Contexto z mikroserwisu ML (film bliżej hasła dnia, nigdy samo hasło).
 *
 * @param list<int> $excludeMovieIds
 * @return array{movie_id: int, rank: int, total: int, similarity: float, match_percent: int, is_exact: bool}|null
 */
function ml_game_hint(int $targetMovieId, ?int $bestRank = null, array $excludeMovieIds = []): ?array
{
    if ($targetMovieId <= 0) {
        ml_last_http_status(0);
        return null;
    }

    $params = ['target_movie_id' => $targetMovieId];
    if ($bestRank !== null && $bestRank >= 1) {
        $params['best_rank'] = $bestRank;
    }

    $cleanExclude = [];
    foreach ($excludeMovieIds as $id) {
        $intId = (int) $id;
        if ($intId > 0) {
            $cleanExclude[$intId] = $intId;
        }
    }
    if ($cleanExclude !== []) {
        $params['exclude_ids'] = implode(',', array_slice(array_values($cleanExclude), 0, 250));
    }

    $resp = ml_http_request('GET', '/ml/game/hint?' . http_build_query($params));
    if (!is_array($resp) || empty($resp['ok']) || !isset($resp['movie_id'], $resp['rank'])) {
        return null;
    }

    return [
        'movie_id' => (int) $resp['movie_id'],
        'rank' => (int) $resp['rank'],
        'total' => (int) ($resp['total'] ?? 0),
        'similarity' => isset($resp['similarity']) ? (float) $resp['similarity'] : 0.0,
        'match_percent' => isset($resp['match_percent']) ? (int) $resp['match_percent'] : 0,
        'is_exact' => false,
    ];
}

/**
 * Pobiera listę najbliższych filmów do hasła dnia (miejsca #2..#(limit+1)) po zakończeniu rozgrywki.
 *
 * @return list<array{movie_id: int, rank: int, similarity: float, match_percent: int}>|null
 */
function ml_game_closest(int $targetMovieId, int $limit = 10): ?array
{
    if ($targetMovieId <= 0) {
        return null;
    }

    $limit = max(1, min(30, $limit));
    $query = http_build_query([
        'target_movie_id' => $targetMovieId,
        'limit' => $limit,
    ]);
    $resp = ml_http_request('GET', '/ml/game/closest?' . $query);

    if (!is_array($resp) || empty($resp['ok']) || !isset($resp['items']) || !is_array($resp['items'])) {
        return null;
    }

    $items = [];
    foreach ($resp['items'] as $item) {
        if (!is_array($item) || !isset($item['movie_id'], $item['rank'])) {
            continue;
        }
        $items[] = [
            'movie_id' => (int) $item['movie_id'],
            'rank' => (int) $item['rank'],
            'similarity' => isset($item['similarity']) ? (float) $item['similarity'] : 0.0,
            'match_percent' => isset($item['match_percent']) ? (int) $item['match_percent'] : 0,
        ];
    }

    return $items;
}
