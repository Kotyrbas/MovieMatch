<?php
declare(strict_types=1);

/**
 * Lekki rate limiter (sliding window) oparty na plikach JSON z blokadą flock()
 * przechowywanych poza katalogiem app/ (w logs/rate_limits/).
 * Nie wymaga dodatkowej tabeli w bazie danych ani zewnętrznych usług.
 */

/**
 * Sprawdza, czy podany adres IP (IPv4 lub IPv6) mieści się w pojedynczym adresie lub zakresie CIDR.
 */
function ip_in_cidr(string $ip, string $cidr): bool
{
    $cidr = trim($cidr);
    if ($cidr === '') {
        return false;
    }

    if (!str_contains($cidr, '/')) {
        $ipBin = @inet_pton($ip);
        $cidrBin = @inet_pton($cidr);
        return $ipBin !== false && $cidrBin !== false && $ipBin === $cidrBin;
    }

    [$subnet, $prefixStr] = explode('/', $cidr, 2);
    if (!ctype_digit($prefixStr)) {
        return false;
    }

    $ipBin = @inet_pton($ip);
    $subnetBin = @inet_pton($subnet);
    if ($ipBin === false || $subnetBin === false || strlen($ipBin) !== strlen($subnetBin)) {
        return false;
    }

    $prefixLen = (int) $prefixStr;
    $maxBits = strlen($ipBin) * 8;
    if ($prefixLen < 0 || $prefixLen > $maxBits) {
        return false;
    }

    $fullBytes = intdiv($prefixLen, 8);
    $remBits = $prefixLen % 8;

    if ($fullBytes > 0 && substr($ipBin, 0, $fullBytes) !== substr($subnetBin, 0, $fullBytes)) {
        return false;
    }

    if ($remBits > 0) {
        $mask = (~((1 << (8 - $remBits)) - 1)) & 0xFF;
        if ((ord($ipBin[$fullBytes]) & $mask) !== (ord($subnetBin[$fullBytes]) & $mask)) {
            return false;
        }
    }

    return true;
}

/**
 * Zwraca listę zaufanych adresów/zakresów CIDR serwerów proxy (z .env TRUSTED_PROXIES lub domyślnych lokalnych).
 *
 * @return list<string>
 */
function get_trusted_proxy_cidrs(): array
{
    if (!function_exists('env_value') && is_file(__DIR__ . '/db.php')) {
        require_once __DIR__ . '/db.php';
    }

    $raw = function_exists('env_value') ? trim(env_value('TRUSTED_PROXIES', '')) : '';
    if ($raw !== '') {
        $entries = [];
        foreach (explode(',', $raw) as $part) {
            $clean = trim($part);
            if ($clean !== '') {
                $entries[] = $clean;
            }
        }
        if ($entries !== []) {
            return $entries;
        }
    }

    return [
        '127.0.0.0/8',
        '::1',
        '10.0.0.0/8',
        '172.16.0.0/12',
        '192.168.0.0/16',
        '100.64.0.0/10',
    ];
}

/**
 * Sprawdza, czy podany adres IP należy do zaufanego reverse proxy.
 */
function is_trusted_proxy_ip(string $ip): bool
{
    if (filter_var($ip, FILTER_VALIDATE_IP) === false) {
        return false;
    }

    foreach (get_trusted_proxy_cidrs() as $cidr) {
        if (ip_in_cidr($ip, $cidr)) {
            return true;
        }
    }

    return false;
}

/**
 * Zwraca adres IP klienta (z bezpieczną obsługą X-Forwarded-For / X-Real-IP wyłącznie za zaufanym proxy).
 */
function get_client_ip(): string
{
    $remoteAddr = trim((string) ($_SERVER['REMOTE_ADDR'] ?? '127.0.0.1'));
    $validRemote = filter_var($remoteAddr, FILTER_VALIDATE_IP) !== false ? $remoteAddr : '0.0.0.0';

    if ($validRemote !== '0.0.0.0' && is_trusted_proxy_ip($validRemote)) {
        $xff = trim((string) ($_SERVER['HTTP_X_FORWARDED_FOR'] ?? ''));
        if ($xff !== '') {
            $parts = explode(',', $xff);
            for ($i = count($parts) - 1; $i >= 0; $i--) {
                $candidate = trim($parts[$i]);
                if (filter_var($candidate, FILTER_VALIDATE_IP) === false) {
                    break;
                }
                if (!is_trusted_proxy_ip($candidate)) {
                    return $candidate;
                }
            }
        } else {
            $realIp = trim((string) ($_SERVER['HTTP_X_REAL_IP'] ?? ''));
            if ($realIp !== '' && filter_var($realIp, FILTER_VALIDATE_IP) !== false && !is_trusted_proxy_ip($realIp)) {
                return $realIp;
            }
        }
    }

    return $validRemote;
}

/**
 * Zwraca ścieżkę pliku bucketa dla danego zakresu i klucza.
 */
function rate_limit_bucket_path(string $scope, string $identifier, bool $createDir = true): string
{
    $dir = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'logs' . DIRECTORY_SEPARATOR . 'rate_limits';
    if ($createDir && !is_dir($dir)) {
        @mkdir($dir, 0750, true);
    }

    $safeScope = preg_replace('/[^a-zA-Z0-9_-]/', '_', $scope) ?: 'default';
    $hash = hash('sha256', $safeScope . '|' . strtolower(trim($identifier)));

    return $dir . DIRECTORY_SEPARATOR . $safeScope . '_' . substr($hash, 0, 32) . '.json';
}

/**
 * Lekkie probabilistyczne czyszczenie (1% zapisów) przestarzałych plików bucketów (> 24h).
 */
function rate_limit_maybe_gc(string $dir, int $maxAgeSeconds = 86400): void
{
    try {
        if (random_int(1, 100) !== 1) {
            return;
        }
    } catch (Throwable) {
        return;
    }

    if (!is_dir($dir)) {
        return;
    }

    $cutoff = time() - $maxAgeSeconds;
    $entries = @scandir($dir);
    if (!is_array($entries)) {
        return;
    }

    $checked = 0;
    foreach ($entries as $entry) {
        if (!str_ends_with($entry, '.json')) {
            continue;
        }
        $fullPath = $dir . DIRECTORY_SEPARATOR . $entry;
        $mtime = @filemtime($fullPath);
        if (is_int($mtime) && $mtime < $cutoff) {
            @unlink($fullPath);
        }
        if (++$checked >= 200) {
            break;
        }
    }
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
    $path = rate_limit_bucket_path($scope, $identifier, $recordAttempt);

    if (!$recordAttempt && !is_file($path)) {
        return [
            'allowed' => true,
            'remaining' => $maxAttempts,
            'retry_after' => 0,
            'attempts' => 0,
        ];
    }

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
        if ($recordAttempt) {
            rate_limit_maybe_gc(dirname($path));
        }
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
    $path = rate_limit_bucket_path($scope, $identifier, false);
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
