<?php
declare(strict_types=1);

/**
 * Skrypt jednorazowy: pobiera dostawców streamingowych (JustWatch/TMDB) dla wszystkich filmów
 * z regionu PL i zapisuje je do tabel watch_providers i movie_watch_providers.
 *
 * Uruchomienie (z katalogu głównego projektu):
 *   php scripts/seed_watch_providers.php
 *
 * Opcje:
 *   --batch=200     liczba filmów na jedną serię (domyślnie 200)
 *   --sleep=300     przerwa w ms między żądaniami TMDB (domyślnie 300)
 *   --region=PL     kod regionu ISO 3166-1 (domyślnie PL)
 */

require_once __DIR__ . '/../app/config/db.php';

// ----- konfiguracja -----
$options  = getopt('', ['batch::', 'sleep::', 'region::']);
$batchSize = isset($options['batch']) ? max(1, (int) $options['batch']) : 200;
$sleepMs   = isset($options['sleep']) ? max(0, (int) $options['sleep']) : 300;
$region    = isset($options['region']) && preg_match('/^[A-Z]{2}$/', (string) $options['region'])
    ? (string) $options['region']
    : 'PL';

$token = env_value('TMDB_BEARER_TOKEN', '');
if ($token === '') {
    fwrite(STDERR, "Błąd: brak TMDB_BEARER_TOKEN w pliku .env\n");
    exit(1);
}

$pdo = get_db();

// Utwórz tabele jeśli nie istnieją (bezpieczne uruchomienie przed migracją)
$pdo->exec("
    CREATE TABLE IF NOT EXISTS watch_providers (
        id INT AUTO_INCREMENT PRIMARY KEY,
        tmdb_provider_id INT NOT NULL,
        provider_name VARCHAR(150) NOT NULL,
        logo_path VARCHAR(255) DEFAULT NULL,
        UNIQUE KEY uq_wp_tmdb_id (tmdb_provider_id),
        INDEX idx_wp_name (provider_name)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
");

$pdo->exec("
    CREATE TABLE IF NOT EXISTS movie_watch_providers (
        movie_id INT NOT NULL,
        provider_id INT NOT NULL,
        type ENUM('flatrate', 'rent', 'buy') NOT NULL,
        PRIMARY KEY (movie_id, provider_id, type),
        INDEX idx_mwp_provider (provider_id),
        CONSTRAINT fk_mwp_movie FOREIGN KEY (movie_id) REFERENCES movies(id) ON DELETE CASCADE ON UPDATE CASCADE,
        CONSTRAINT fk_mwp_provider FOREIGN KEY (provider_id) REFERENCES watch_providers(id) ON DELETE CASCADE ON UPDATE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
");

// Pobierz wszystkie filmy (id + tmdb_id)
$allMovies = $pdo->query('SELECT id, tmdb_id FROM movies ORDER BY id ASC')->fetchAll();
$total = count($allMovies);
echo "Filmów do przetworzenia: {$total}\n";

$processed = 0;
$withProviders = 0;
$errors = 0;

$upsertProvider = $pdo->prepare('
    INSERT INTO watch_providers (tmdb_provider_id, provider_name, logo_path)
    VALUES (?, ?, ?)
    ON DUPLICATE KEY UPDATE provider_name = VALUES(provider_name), logo_path = VALUES(logo_path)
');

$getProviderId = $pdo->prepare('
    SELECT id FROM watch_providers WHERE tmdb_provider_id = ? LIMIT 1
');

$upsertLink = $pdo->prepare('
    INSERT IGNORE INTO movie_watch_providers (movie_id, provider_id, type)
    VALUES (?, ?, ?)
');

$deleteOld = $pdo->prepare('
    DELETE FROM movie_watch_providers WHERE movie_id = ?
');

foreach ($allMovies as $movie) {
    $movieId = (int) $movie['id'];
    $tmdbId  = (int) $movie['tmdb_id'];

    if ($tmdbId <= 0) {
        $processed++;
        continue;
    }

    $url = "https://api.themoviedb.org/3/movie/{$tmdbId}/watch/providers";
    $rawBody = null;

    $ch = curl_init($url);
    if ($ch !== false) {
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 3,
            CURLOPT_TIMEOUT        => 5,
            CURLOPT_HTTPHEADER     => [
                'Authorization: Bearer ' . $token,
                'Accept: application/json',
            ],
        ]);
        $response   = curl_exec($ch);
        $statusCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if (is_string($response) && $statusCode === 200) {
            $rawBody = $response;
        } elseif ($statusCode === 429) {
            // Rate limit — dłuższa przerwa i ponów
            usleep(2_000_000);
            $ch2 = curl_init($url);
            if ($ch2 !== false) {
                curl_setopt_array($ch2, [
                    CURLOPT_RETURNTRANSFER => true,
                    CURLOPT_CONNECTTIMEOUT => 3,
                    CURLOPT_TIMEOUT        => 5,
                    CURLOPT_HTTPHEADER     => ['Authorization: Bearer ' . $token, 'Accept: application/json'],
                ]);
                $r2 = curl_exec($ch2);
                $s2 = (int) curl_getinfo($ch2, CURLINFO_HTTP_CODE);
                curl_close($ch2);
                if (is_string($r2) && $s2 === 200) {
                    $rawBody = $r2;
                }
            }
        }
    }

    if ($rawBody === null) {
        $errors++;
        $processed++;
        if ($sleepMs > 0) {
            usleep($sleepMs * 1000);
        }
        continue;
    }

    $data = json_decode($rawBody, true);
    $plData = $data['results'][$region] ?? null;

    // Wyczyść poprzednie wpisy dla tego filmu
    $deleteOld->execute([$movieId]);

    if (!is_array($plData)) {
        $processed++;
        if ($sleepMs > 0) {
            usleep($sleepMs * 1000);
        }
        continue;
    }

    $foundAny = false;
    foreach (['flatrate', 'rent', 'buy'] as $type) {
        $providers = $plData[$type] ?? [];
        if (!is_array($providers)) {
            continue;
        }

        foreach ($providers as $p) {
            if (!isset($p['provider_id'], $p['provider_name'])) {
                continue;
            }
            $tmdbProviderId = (int) $p['provider_id'];
            $providerName   = trim((string) $p['provider_name']);
            $logoPath       = isset($p['logo_path']) ? trim((string) $p['logo_path']) : null;

            // Upsert dostawca
            $upsertProvider->execute([$tmdbProviderId, $providerName, $logoPath]);

            // Pobierz wewnętrzne id
            $getProviderId->execute([$tmdbProviderId]);
            $providerId = (int) $getProviderId->fetchColumn();

            if ($providerId > 0) {
                $upsertLink->execute([$movieId, $providerId, $type]);
                $foundAny = true;
            }
        }
    }

    if ($foundAny) {
        $withProviders++;
    }

    $processed++;

    if ($processed % $batchSize === 0) {
        echo "  [{$processed}/{$total}] dostawcy znalezieni: {$withProviders}, błędy: {$errors}\n";
    }

    if ($sleepMs > 0) {
        usleep($sleepMs * 1000);
    }
}

echo "\nGotowe! Przetworzono: {$processed}, z dostawcami: {$withProviders}, błędy HTTP: {$errors}\n";
