<?php
declare(strict_types=1);

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/movies_repository.php';
require_once __DIR__ . '/ml_client.php';

const TMDB_SERIES_CACHE_TTL_SECONDS = 2592000; // 30 dni

/**
 * Zwraca ścieżkę katalogu cache (poza app/) dla odpowiedzi TMDB o kolekcjach filmowych.
 */
function tmdb_series_cache_dir(): string
{
    $dir = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'logs' . DIRECTORY_SEPARATOR . 'tmdb_series_cache';
    if (!is_dir($dir)) {
        @mkdir($dir, 0750, true);
    }
    return $dir;
}

/**
 * Wykonuje krótkie żądanie GET do TMDB API v3 z cache plikowym (fail-safe, timeout 1.5s).
 *
 * @return array<string, mixed>|null
 */
function tmdb_api_get_cached(string $cacheKey, string $endpointPath): ?array
{
    $token = trim(env_value('TMDB_BEARER_TOKEN', ''));
    if ($token === '') {
        return null;
    }

    $safeKey = preg_replace('/[^a-zA-Z0-9_-]/', '_', $cacheKey) ?: 'item';
    $cacheFile = tmdb_series_cache_dir() . DIRECTORY_SEPARATOR . $safeKey . '.json';

    if (is_file($cacheFile)) {
        $mtime = @filemtime($cacheFile);
        if (is_int($mtime) && (time() - $mtime) < TMDB_SERIES_CACHE_TTL_SECONDS) {
            $raw = @file_get_contents($cacheFile);
            if (is_string($raw) && $raw !== '') {
                $decoded = json_decode($raw, true);
                if (is_array($decoded)) {
                    return $decoded;
                }
            }
        }
    }

    $url = 'https://api.themoviedb.org/3' . $endpointPath;
    $body = null;

    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        if ($ch !== false) {
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_CONNECTTIMEOUT => 1,
                CURLOPT_TIMEOUT => 2,
                CURLOPT_HTTPHEADER => [
                    'Accept: application/json',
                    'Authorization: Bearer ' . $token,
                ],
            ]);
            $resp = curl_exec($ch);
            $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);
            if (is_string($resp) && $status === 200) {
                $body = $resp;
            }
        }
    } elseif (ini_get('allow_url_fopen')) {
        $context = stream_context_create([
            'http' => [
                'method' => 'GET',
                'header' => "Accept: application/json\r\nAuthorization: Bearer {$token}\r\n",
                'timeout' => 2,
            ],
        ]);
        $resp = @file_get_contents($url, false, $context);
        if (is_string($resp) && $resp !== '') {
            $body = $resp;
        }
    }

    if ($body === null) {
        return null;
    }

    $decoded = json_decode($body, true);
    if (!is_array($decoded)) {
        return null;
    }

    @file_put_contents($cacheFile, $body, LOCK_EX);
    return $decoded;
}

/**
 * Ekstrahuje bazową nazwę serii (franczyzy) z tytułu filmu, aby wykryć potencjalne części serii w katalogu SQL.
 */
function extract_franchise_base_title(string $title): string
{
    $clean = trim(preg_replace('/\s+/', ' ', $title) ?? $title);
    if ($clean === '') {
        return '';
    }

    // Usuń podtytuł po dwukropku lub myślniku (np. "Dune: Part Two", "John Wick: Chapter 4", "Mission: Impossible - Fallout")
    if (preg_match('/^(.{4,}?)(?:\s*:\s+|\s+[–—-]\s+).+$/u', $clean, $m)) {
        $candidate = trim($m[1]);
        // Zachowaj pełną nazwę "Mission: Impossible" dla filmów ze znakiem dwukropka w głównej nazwie
        if (stripos($clean, 'Mission: Impossible') === 0) {
            $candidate = 'Mission: Impossible';
        }
        $clean = $candidate;
    }

    // Usuń "Part 2", "Part II", "Chapter 3", "Volume 2", "Vol. 2", "Episode IV"
    $clean = preg_replace('/\s+(?:Part|Chapter|Volume|Vol\.?|Episode|Book|Act)\s+(?:\d+|One|Two|Three|Four|Five|Six|Seven|Eight|Nine|Ten|[IVX]{1,4})$/iu', '', $clean) ?? $clean;

    // Usuń końcowy numer części arabski (np. "Toy Story 3", "Shrek 2") lub rzymski ("Rocky III", "Godfather II")
    $clean = preg_replace('/\s+(?:[2-9]|1[0-5]|[IVX]{2,4})$/u', '', $clean) ?? $clean;

    // Usuń popularne sufiksy sequeli/prequeli
    $clean = preg_replace(
        '/\s+(?:Reloaded|Revolutions|Resurrections|Returns|Forever|Begins|Rises|Endgame|Infinity War|Origins|Awakens|Revenge|Resurrection|Reborn|Legacy|Afterlife|Homecoming|Far From Home|No Way Home)$/iu',
        '',
        $clean
    ) ?? $clean;

    return trim($clean, " \t\n\r\0\x0B:-–—");
}

/**
 * Sprawdza, czy tytuł kandydata wygląda jak część tej samej serii co $baseTitle
 * (zapobiega fałszywym dopasowaniom słów z zupełnie innych tytułów).
 */
function is_likely_same_franchise_title(string $baseTitle, string $candidateTitle): bool
{
    $normBase = strtolower(strip_title_article(trim($baseTitle)));
    $normCand = strtolower(strip_title_article(trim($candidateTitle)));

    if ($normBase === '' || strlen($normBase) < 4) {
        return false;
    }

    if ($normCand === $normBase) {
        return true;
    }

    if (!str_starts_with($normCand, $normBase)) {
        return false;
    }

    $rest = substr($normCand, strlen($normBase));
    if ($rest === '' || $rest === false) {
        return true;
    }

    // Dozwolone separatory kolejnej części serii
    if (preg_match('/^\s*(?::|\-|–|—)\s*\S/u', $rest)) {
        return true;
    }
    if (preg_match('/^\s+(?:[2-9]|1[0-5]|ii|iii|iv|v|vi|vii|viii|ix|x)\b/iu', $rest)) {
        return true;
    }
    if (preg_match('/^\s+(?:part|chapter|volume|vol\.?|episode|book|reloaded|revolutions|resurrections|returns|forever|begins|rises|origins|awakens|legacy|afterlife|reborn|resurrection)\b/iu', $rest)) {
        return true;
    }

    return false;
}

/**
 * Formatuje wiersz filmu na kompaktową kartę (do sekcji Sequel/Prequel oraz Podobne filmy).
 *
 * @param array<string, mixed> $row
 * @param list<string> $genres
 * @return array<string, mixed>
 */
function map_compact_related_movie(array $row, array $genres = [], ?int $matchPercent = null, ?string $releaseDate = null): array
{
    $releaseYear = $row['release_year'] !== null ? (int) $row['release_year'] : null;
    $runtime = isset($row['runtime']) && $row['runtime'] !== null ? (int) $row['runtime'] : null;
    $voteAvg = isset($row['vote_average']) && $row['vote_average'] !== null ? round((float) $row['vote_average'], 1) : null;

    return [
        'id' => (int) $row['id'],
        'tmdb_id' => isset($row['tmdb_id']) ? (int) $row['tmdb_id'] : 0,
        'title' => (string) $row['title'],
        'release_year' => $releaseYear,
        'release_date' => $releaseDate ?? ($releaseYear !== null ? $releaseYear . '-01-01' : ''),
        'runtime' => $runtime,
        'poster' => build_poster_url(isset($row['poster_path']) && is_string($row['poster_path']) ? $row['poster_path'] : null),
        'vote_average' => $voteAvg,
        'vote_average_formatted' => $voteAvg !== null ? format_rating_pl($voteAvg) : null,
        'genres' => $genres,
        'meta' => format_movie_meta($releaseYear, $genres, $runtime),
        'match_percent' => $matchPercent,
        'in_catalog' => true,
    ];
}

/**
 * Wyznacza prequel, sequel oraz pozostałe części serii z posortowanej chronologicznie listy części.
 *
 * @param list<array<string, mixed>> $orderedParts
 * @return array{
 *     has_prequel: bool,
 *     has_sequel: bool,
 *     collection_name: ?string,
 *     prequel: ?array<string, mixed>,
 *     sequel: ?array<string, mixed>,
 *     earlier_parts: list<array<string, mixed>>,
 *     later_parts: list<array<string, mixed>>,
 *     source: string
 * }
 */
function split_series_around_movie(array $orderedParts, int $currentMovieId, ?string $collectionName, string $source): array
{
    $empty = [
        'has_prequel' => false,
        'has_sequel' => false,
        'collection_name' => $collectionName,
        'prequel' => null,
        'sequel' => null,
        'earlier_parts' => [],
        'later_parts' => [],
        'source' => $source,
    ];

    $currentIdx = null;
    foreach ($orderedParts as $idx => $part) {
        if ((int) ($part['id'] ?? 0) === $currentMovieId) {
            $currentIdx = $idx;
            break;
        }
    }

    if ($currentIdx === null || count($orderedParts) <= 1) {
        return $empty;
    }

    $before = array_slice($orderedParts, 0, $currentIdx);
    $after = array_slice($orderedParts, $currentIdx + 1);

    $prequel = $before !== [] ? array_pop($before) : null;
    $sequel = $after !== [] ? array_shift($after) : null;

    return [
        'has_prequel' => $prequel !== null,
        'has_sequel' => $sequel !== null,
        'collection_name' => $collectionName,
        'prequel' => $prequel,
        'sequel' => $sequel,
        'earlier_parts' => array_values($before),
        'later_parts' => array_values($after),
        'source' => $source,
    ];
}

/**
 * Sprawdza, czy dany film ma prequel i/lub sequel (najpierw po oficjalnej kolekcji TMDB z cache,
 * a jeśli brak tokenu TMDB lub błąd sieci — po inteligentnej analizie tytułów i gatunków w katalogu MariaDB).
 *
 * @param array<string, mixed> $movie
 * @return array<string, mixed>
 */
function fetch_movie_series_relations(PDO $pdo, array $movie): array
{
    $movieId = (int) ($movie['id'] ?? 0);
    $tmdbId = (int) ($movie['tmdb_id'] ?? 0);
    $title = (string) ($movie['title'] ?? '');
    $hasRuntime = movies_has_runtime_column($pdo);
    $selectRuntime = $hasRuntime ? 'm.runtime' : 'NULL AS runtime';
    $titleExpr = sql_movie_title_expr($pdo, 'm');
    $tmdbLang = is_english() ? 'en-US' : 'pl-PL';
    $langSuffix = is_english() ? '_en' : '_pl';

    // 1. Oficjalna kolekcja TMDB (gdy TMDB_BEARER_TOKEN jest skonfigurowany)
    if ($tmdbId > 0) {
        $tmdbMovie = tmdb_api_get_cached('m_' . $tmdbId . $langSuffix, '/movie/' . $tmdbId . '?language=' . $tmdbLang);
        if (is_array($tmdbMovie)) {
            $collection = $tmdbMovie['belongs_to_collection'] ?? null;
            if (!is_array($collection) || empty($collection['id'])) {
                return [
                    'has_prequel' => false,
                    'has_sequel' => false,
                    'collection_name' => null,
                    'prequel' => null,
                    'sequel' => null,
                    'earlier_parts' => [],
                    'later_parts' => [],
                    'source' => 'tmdb',
                ];
            }

            $collectionId = (int) $collection['id'];
            $collectionName = is_string($collection['name'] ?? null) ? trim($collection['name']) : null;
            $tmdbCollection = tmdb_api_get_cached('c_' . $collectionId . $langSuffix, '/collection/' . $collectionId . '?language=' . $tmdbLang);

            if (is_array($tmdbCollection) && isset($tmdbCollection['parts']) && is_array($tmdbCollection['parts'])) {
                $partDatesByTmdb = [];
                $partMetaByTmdb = [];
                $tmdbIds = [];

                foreach ($tmdbCollection['parts'] as $part) {
                    if (!is_array($part) || empty($part['id'])) {
                        continue;
                    }
                    $pTmdbId = (int) $part['id'];
                    $tmdbIds[] = $pTmdbId;
                    $rDate = is_string($part['release_date'] ?? null) ? trim($part['release_date']) : '';
                    $partDatesByTmdb[$pTmdbId] = $rDate !== '' ? $rDate : '9999-12-31';
                    $partMetaByTmdb[$pTmdbId] = $part;
                }

                $tmdbIds = array_values(array_unique($tmdbIds));
                if (count($tmdbIds) >= 2) {
                    $placeholders = implode(', ', array_fill(0, count($tmdbIds), '?'));
                    $stmt = $pdo->prepare("
                        SELECT m.id, m.tmdb_id, {$titleExpr} AS title, m.release_year, {$selectRuntime}, m.poster_path, m.vote_average
                        FROM movies m
                        WHERE m.tmdb_id IN ({$placeholders})
                    ");
                    $stmt->execute($tmdbIds);
                    $rows = $stmt->fetchAll();

                    $localIds = array_map(static fn(array $r): int => (int) $r['id'], $rows);
                    $genresMap = fetch_genres_for_movies($pdo, $localIds);

                    $orderedParts = [];
                    foreach ($rows as $row) {
                        $rTmdb = (int) $row['tmdb_id'];
                        $orderedParts[] = map_compact_related_movie(
                            $row,
                            $genresMap[(int) $row['id']] ?? [],
                            null,
                            $partDatesByTmdb[$rTmdb] ?? null
                        );
                    }

                    usort($orderedParts, static function (array $a, array $b): int {
                        $cmp = strcmp((string) $a['release_date'], (string) $b['release_date']);
                        return $cmp !== 0 ? $cmp : ((int) $a['id'] <=> (int) $b['id']);
                    });

                    return split_series_around_movie($orderedParts, $movieId, $collectionName, 'tmdb');
                }
            }
        }
    }

    // 2. Fallback SQL oparty na nazwie serii + wspólnych gatunkach / twórcach
    $baseTitle = extract_franchise_base_title($title);
    $strippedBase = strip_title_article($baseTitle);
    if (utf8_strlen($strippedBase) < 4) {
        return [
            'has_prequel' => false,
            'has_sequel' => false,
            'collection_name' => null,
            'prequel' => null,
            'sequel' => null,
            'earlier_parts' => [],
            'later_parts' => [],
            'source' => 'catalog',
        ];
    }

    $patterns = [
        escape_like($strippedBase) . '%',
        'The ' . escape_like($strippedBase) . '%',
    ];
    if ($baseTitle !== $strippedBase) {
        $patterns[] = escape_like($baseTitle) . '%';
    }
    $patterns = array_values(array_unique($patterns));

    $likeSql = implode(' OR ', array_fill(0, count($patterns), "{$titleExpr} LIKE ?"));
    $stmt = $pdo->prepare("
        SELECT m.id, m.tmdb_id, {$titleExpr} AS title, m.release_year, {$selectRuntime}, m.poster_path, m.vote_average, m.director
        FROM movies m
        WHERE {$likeSql}
        ORDER BY COALESCE(m.release_year, 9999) ASC, m.id ASC
        LIMIT 25
    ");
    $stmt->execute($patterns);
    $candidates = $stmt->fetchAll();

    if (count($candidates) <= 1) {
        return [
            'has_prequel' => false,
            'has_sequel' => false,
            'collection_name' => null,
            'prequel' => null,
            'sequel' => null,
            'earlier_parts' => [],
            'later_parts' => [],
            'source' => 'catalog',
        ];
    }

    $candidateIds = array_map(static fn(array $r): int => (int) $r['id'], $candidates);
    $genresMap = fetch_genres_for_movies($pdo, $candidateIds);
    $currentGenres = $genresMap[$movieId] ?? [];
    $currentDirector = strtolower(trim((string) ($movie['director'] ?? '')));

    $matchedParts = [];
    foreach ($candidates as $row) {
        $candId = (int) $row['id'];
        $candTitle = (string) $row['title'];

        if ($candId !== $movieId) {
            if (!is_likely_same_franchise_title($baseTitle, $candTitle)) {
                continue;
            }
            $candGenres = $genresMap[$candId] ?? [];
            $candDirector = strtolower(trim((string) ($row['director'] ?? '')));
            $sharesGenre = $currentGenres === [] || $candGenres === [] || array_intersect($currentGenres, $candGenres) !== [];
            $sameDirector = $currentDirector !== '' && $currentDirector === $candDirector;

            if (!$sharesGenre && !$sameDirector) {
                continue;
            }
        }

        $matchedParts[] = map_compact_related_movie($row, $genresMap[$candId] ?? []);
    }

    if (count($matchedParts) <= 1) {
        return [
            'has_prequel' => false,
            'has_sequel' => false,
            'collection_name' => null,
            'prequel' => null,
            'sequel' => null,
            'earlier_parts' => [],
            'later_parts' => [],
            'source' => 'catalog',
        ];
    }

    usort($matchedParts, static function (array $a, array $b): int {
        $yearA = $a['release_year'] ?? 9999;
        $yearB = $b['release_year'] ?? 9999;
        if ($yearA !== $yearB) {
            return $yearA <=> $yearB;
        }
        return ((int) $a['id']) <=> ((int) $b['id']);
    });

    return split_series_around_movie($matchedParts, $movieId, $baseTitle, 'catalog');
}

/**
 * Pobiera podobne filmy dla danego filmu:
 * 1. Najpierw z mikroserwisu ML (podobieństwo kosinusowe 403D z /ml/game/closest),
 * 2. Fallback SQL po wspólnych gatunkach, reżyserze, obsadzie i weighted_rating.
 *
 * @param array<string, mixed> $movie
 * @param list<int> $excludeMovieIds
 * @return array{source: string, items: list<array<string, mixed>>}
 */
function fetch_similar_movies(PDO $pdo, array $movie, array $excludeMovieIds = [], int $limit = 6): array
{
    $movieId = (int) ($movie['id'] ?? 0);
    if ($movieId <= 0) {
        return ['source' => 'none', 'items' => []];
    }

    $limit = max(1, min(12, $limit));
    $excludedSet = [$movieId => true];
    foreach ($excludeMovieIds as $exId) {
        $intId = (int) $exId;
        if ($intId > 0) {
            $excludedSet[$intId] = true;
        }
    }

    $hasRuntime = movies_has_runtime_column($pdo);
    $selectRuntime = $hasRuntime ? 'm.runtime' : 'NULL AS runtime';
    $titleExpr = sql_movie_title_expr($pdo, 'm');

    // 1. Mikroserwis ML (403D embeddings)
    $mlLimit = min(30, $limit + count($excludedSet) + 6);
    $mlItems = ml_game_closest($movieId, $mlLimit);
    if (is_array($mlItems) && $mlItems !== []) {
        $orderedIds = [];
        $matchById = [];

        foreach ($mlItems as $item) {
            $candId = (int) ($item['movie_id'] ?? 0);
            if ($candId <= 0 || isset($excludedSet[$candId])) {
                continue;
            }
            $orderedIds[] = $candId;
            $matchById[$candId] = isset($item['match_percent']) ? (int) $item['match_percent'] : null;
            if (count($orderedIds) >= $limit) {
                break;
            }
        }

        if ($orderedIds !== []) {
            $placeholders = implode(', ', array_fill(0, count($orderedIds), '?'));
            $stmt = $pdo->prepare("
                SELECT m.id, m.tmdb_id, {$titleExpr} AS title, m.release_year, {$selectRuntime}, m.poster_path, m.vote_average
                FROM movies m
                WHERE m.id IN ({$placeholders})
            ");
            $stmt->execute($orderedIds);

            $rowsById = [];
            foreach ($stmt->fetchAll() as $row) {
                $rowsById[(int) $row['id']] = $row;
            }

            $genresMap = fetch_genres_for_movies($pdo, array_keys($rowsById));
            $hydrated = [];
            foreach ($orderedIds as $cid) {
                if (!isset($rowsById[$cid])) {
                    continue;
                }
                $hydrated[] = map_compact_related_movie(
                    $rowsById[$cid],
                    $genresMap[$cid] ?? [],
                    $matchById[$cid] ?? null
                );
            }

            if ($hydrated !== []) {
                return ['source' => 'ml', 'items' => $hydrated];
            }
        }
    }

    // 2. Fallback SQL: wspólne gatunki + ten sam reżyser + wspólna obsada
    $excludedIds = array_keys($excludedSet);
    $exclPlaceholders = implode(', ', array_fill(0, count($excludedIds), '?'));
    $director = trim((string) ($movie['director'] ?? ''));

    $groupByRuntime = $hasRuntime ? ', m.runtime' : '';

    $groupByTitleCols = movies_has_i18n_columns($pdo) ? ', m.title_pl, m.title_en' : '';
    $sql = "
        SELECT
            m.id,
            m.tmdb_id,
            {$titleExpr} AS title,
            m.release_year,
            {$selectRuntime},
            m.poster_path,
            m.vote_average,
            (
                COUNT(DISTINCT mg2.genre_id) * 3
                + CASE WHEN ? <> '' AND m.director = ? THEN 4 ELSE 0 END
                + (
                    SELECT COUNT(*) * 2
                    FROM movie_actors ma1
                    INNER JOIN movie_actors ma2 ON ma2.actor_id = ma1.actor_id
                    WHERE ma1.movie_id = ? AND ma2.movie_id = m.id
                )
            ) AS sim_score
        FROM movies m
        INNER JOIN movie_genres mg2 ON mg2.movie_id = m.id
        INNER JOIN movie_genres mg1 ON mg1.genre_id = mg2.genre_id AND mg1.movie_id = ?
        WHERE m.id NOT IN ({$exclPlaceholders})
        GROUP BY m.id, m.tmdb_id, m.title{$groupByTitleCols}, m.release_year{$groupByRuntime}, m.poster_path, m.vote_average, m.director, m.weighted_rating, m.vote_count
        ORDER BY sim_score DESC, COALESCE(m.weighted_rating, 0) DESC, COALESCE(m.vote_count, 0) DESC
        LIMIT ?
    ";

    $stmt = $pdo->prepare($sql);
    $pos = 1;
    $stmt->bindValue($pos++, $director, PDO::PARAM_STR);
    $stmt->bindValue($pos++, $director, PDO::PARAM_STR);
    $stmt->bindValue($pos++, $movieId, PDO::PARAM_INT);
    $stmt->bindValue($pos++, $movieId, PDO::PARAM_INT);
    foreach ($excludedIds as $exId) {
        $stmt->bindValue($pos++, $exId, PDO::PARAM_INT);
    }
    $stmt->bindValue($pos, $limit, PDO::PARAM_INT);
    $stmt->execute();

    $rows = $stmt->fetchAll();
    $foundIds = array_map(static fn(array $r): int => (int) $r['id'], $rows);
    $genresMap = fetch_genres_for_movies($pdo, $foundIds);

    $items = [];
    foreach ($rows as $row) {
        $items[] = map_compact_related_movie($row, $genresMap[(int) $row['id']] ?? []);
    }

    return ['source' => 'sql', 'items' => $items];
}
