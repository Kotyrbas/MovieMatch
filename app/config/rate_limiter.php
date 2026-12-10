<?php
declare(strict_types=1);

/**
 * Lekki rate limiter (sliding window) oparty na plikach JSON z blokadą flock()
 * przechowywanych poza katalogiem app/ (w logs/rate_limits/).
 * Nie wymaga dodatkowej tabeli w bazie danych ani zewnętrznych usług.
 */

/**
 * Zwraca adres IP klienta (z bezpieczną obsługą X-Forwarded-For tylko za lokalnym proxy).
 */
function get_client_ip(): string
{
    $remoteAddr = trim((string) ($_SERVER['REMOTE_ADDR'] ?? '127.0.0.1'));

    $isLocalProxy = in_array($remoteAddr, ['127.0.0.1', '::1'], true)
        || str_starts_with($remoteAddr, '10.')
        || str_starts_with($remoteAddr, '172.16.')
        || str_starts_with($remoteAddr, '192.168.')
        || str_starts_with($remoteAddr, '100.');

    if ($isLocalProxy && !empty($_SERVER['HTTP_X_FORWARDED_FOR'])) {
        $parts = explode(',', (string) $_SERVER['HTTP_X_FORWARDED_FOR']);
        $candidate = trim($parts[0]);
        if (filter_var($candidate, FILTER_VALIDATE_IP) !== false) {
            return $candidate;
        }
    }

    return filter_var($remoteAddr, FILTER_VALIDATE_IP) !== false ? $remoteAddr : '0.0.0.0';
}

/**
 * Zwraca ścieżkę pliku bucketa dla danego zakresu i klucza.
 */
function rate_limit_bucket_path(string $scope, string $identifier): string
{
    $dir = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'logs' . DIRECTORY_SEPARATOR . 'rate_limits';
    if (!is_dir($dir)) {
        @mkdir($dir, 0750, true);
    }

    $safeScope = preg_replace('/[^a-zA-Z0-9_-]/', '_', $scope) ?: 'default';
    $hash = hash('sha256', $safeScope . '|' . strtolower(trim($identifier)));

    return $dir . DIRECTORY_SEPARATOR . $safeScope . '_' . substr($hash, 0, 32) . '.json';
}

/**
 * Sprawdza lub rejestruje próbę w oknie czasowym (sliding window).
 *
 * @return array{allowed: bool, remaining: int, retry_after: int, attempts: int}
 */
function rate_limit_consume(
    string $scope,
    string $identifier,
    int $maxAttempts,
    int $windowSeconds,
    bool $recordAttempt = true
): array {
    $maxAttempts = max(1, $maxAttempts);
    $windowSeconds = max(1, $windowSeconds);
    $path = rate_limit_bucket_path($scope, $identifier);
    $now = time();
    $cutoff = $now - $windowSeconds;

    $fp = @fopen($path, 'c+b');
    if ($fp === false) {
        // Fail-open, aby brak uprawnień zapisu nie zablokował całej aplikacji
        return [
            'allowed' => true,
            'remaining' => $maxAttempts,
            'retry_after' => 0,
            'attempts' => 0,
        ];
    }

    try {
        if (!flock($fp, LOCK_EX)) {
            return [
                'allowed' => true,
                'remaining' => $maxAttempts,
                'retry_after' => 0,
                'attempts' => 0,
            ];
        }

        $raw = stream_get_contents($fp);
        $timestamps = [];
        if (is_string($raw) && $raw !== '') {
            $decoded = json_decode($raw, true);
            if (is_array($decoded)) {
                foreach ($decoded as $ts) {
                    if (is_int($ts) && $ts > $cutoff) {
                        $timestamps[] = $ts;
                    }
                }
            }
        }

        sort($timestamps);
        $count = count($timestamps);

        if ($count >= $maxAttempts) {
            $oldestRelevant = $timestamps[$count - $maxAttempts];
            $retryAfter = max(1, ($oldestRelevant + $windowSeconds) - $now);

            ftruncate($fp, 0);
            rewind($fp);
            fwrite($fp, json_encode($timestamps));
            fflush($fp);

            return [
                'allowed' => false,
                'remaining' => 0,
                'retry_after' => $retryAfter,
                'attempts' => $count,
            ];
        }

        if ($recordAttempt) {
            $timestamps[] = $now;
            $count++;
            ftruncate($fp, 0);
            rewind($fp);
            fwrite($fp, json_encode($timestamps));
            fflush($fp);
        }

        return [
            'allowed' => true,
            'remaining' => max(0, $maxAttempts - $count),
            'retry_after' => 0,
            'attempts' => $count,
        ];
    } finally {
        flock($fp, LOCK_UN);
        fclose($fp);
    }
}

/**
 * Sprawdza status limitu bez zwiększania licznika prób.
 *
 * @return array{allowed: bool, remaining: int, retry_after: int, attempts: int}
 */
function rate_limit_check(string $scope, string $identifier, int $maxAttempts, int $windowSeconds): array
{
    return rate_limit_consume($scope, $identifier, $maxAttempts, $windowSeconds, false);
}

/**
 * Rejestruje próbę i zwraca aktualny stan limitu.
 *
 * @return array{allowed: bool, remaining: int, retry_after: int, attempts: int}
 */
function rate_limit_hit(string $scope, string $identifier, int $maxAttempts, int $windowSeconds): array
{
    return rate_limit_consume($scope, $identifier, $maxAttempts, $windowSeconds, true);
}

/**
 * Zeruje licznik prób (np. po udanym logowaniu lub weryfikacji e-maila).
 */
function rate_limit_clear(string $scope, string $identifier): void
{
    $path = rate_limit_bucket_path($scope, $identifier);
    if (is_file($path)) {
        @unlink($path);
    }
}

/**
 * Formatuje czas blokady po polsku (np. "14 min 20 s" lub "45 s").
 */
function format_retry_after_pl(int $seconds): string
{
    $seconds = max(1, $seconds);
    if ($seconds < 60) {
        return $seconds . ' s';
    }

    $minutes = intdiv($seconds, 60);
    $rem = $seconds % 60;
    if ($rem === 0) {
        return $minutes . ' min';
    }

    return $minutes . ' min ' . $rem . ' s';
}
