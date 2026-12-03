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
 * Wysyła żądanie HTTP do lokalnego mikroserwisu ML z krótkim timeoutem (fail-safe).
 * Zwraca zdekodowaną tablicę JSON lub null w razie błędu / niedostępności serwisu.
 *
 * @return array<string, mixed>|null
 */
function ml_http_request(string $method, string $path): ?array
{
    $url = ml_service_url() . $path;

    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        if ($ch === false) {
            return null;
        }

        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST  => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 1,
            CURLOPT_TIMEOUT        => 2,
            CURLOPT_HTTPHEADER     => ['Accept: application/json'],
        ]);

        $body = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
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
        $context = stream_context_create([
            'http' => [
                'method'        => $method,
                'timeout'       => 2,
                'ignore_errors' => true,
                'header'        => "Accept: application/json\r\n",
            ],
        ]);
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
