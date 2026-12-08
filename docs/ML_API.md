# MovieMatch — Jak korzystać z mikroserwisu ML (Poradnik dla zespołu)

> Praktyczna instrukcja użycia mikroserwisu rekomendacji ML (`ml-service/`) dla osób piszących **PHP**, **Frontend** oraz dla **agentów AI** w zespole.  
> Dokument opisuje **jak wywoływać API i jak integrować je z aplikacją** (bez szczegółów implementacji ML).

---

## 1. Najważniejsze zasady (TL;DR)

1. **Przeglądarka (JavaScript) NIGDY nie łączy się z mikroserwisem ML bezpośrednio.**  
   Zawsze idzie ścieżką: **`Przeglądarka → PHP (app/) → ML (http://127.0.0.1:8001)`**.
2. **Mikroserwis działa w tle na serwerze projektowym** (usługa `moviematch-ml`) pod adresem **`http://127.0.0.1:8001`**. Adres czytamy w PHP z `.env` jako `ML_SERVICE_URL` (domyślnie `http://127.0.0.1:8001`).
3. **Nie musisz instalować Pythona lokalnie**, żeby rozwijać PHP/Frontend z prawdziwym ML — wystarczy otworzyć tunel SSH do serwera projektu (Sekcja 2).
4. **Mikroserwis zwraca tylko `movie_id`, metryki dopasowania (`match_percent`, w grupach także `member_scores` i `seen_by`) oraz `reason`** — nie zwraca tytułów ani plakatów. Metadane filmu (tytuł, rok, gatunki, czas trwania, plakat TMDB) PHP dociąga z MariaDB.
5. **Zawsze stosuj krótki timeout (2 s) i tryb *fail-safe*:** jeśli serwis ML akurat nie odpowiada, zapis oceny/ankiety **musi się udać**, a rekomendacje przechodzą na zapasowy fallback SQL.

---

## 2. Jak podłączyć się lokalnie do bazy i ML z serwera (jedna komenda!)

Podczas pracy nad PHP na swoim laptopie odpal w osobnym terminalu **podwójny tunel SSH** — jednym poleceniem dostajesz zarówno bazę MariaDB (`127.0.0.1:3307`), jak i działający mikroserwis ML (`127.0.0.1:8001`):

```bash
ssh -L 3307:127.0.0.1:3306 -L 8001:127.0.0.1:8001 <TWOJ_LOGIN>@<ADRES_SERWERA> -N
```

> **Wskazówka:**
> - Podstaw swój login i adres IP/domenę serwera projektowego (jeśli SSH działa na niestandardowym porcie, dopisz `-p <PORT>`).
> - Jeśli masz zdefiniowany własny alias w `~/.ssh/config` (np. `Host moviematch-srv`), możesz wpisać po prostu: `ssh -L 3307:127.0.0.1:3306 -L 8001:127.0.0.1:8001 <TWOJ_ALIAS> -N`.

W swoim lokalnym `.env` ustaw:
```env
DB_HOST=127.0.0.1
DB_PORT=3307
DB_NAME=moviematch
DB_USER=moviematch_user
DB_PASSWORD=TWOJE_HASLO
ML_SERVICE_URL=http://127.0.0.1:8001
```

Sprawdź w terminalu, czy tunel do ML działa:
```bash
curl -s http://127.0.0.1:8001/ml/health
```
Oczekiwana odpowiedź:
```json
{"status":"ok","movies_loaded":8243,"vector_dim":403}
```

---

## 3. Referencja endpointów HTTP

Mikroserwis wystawia **4 główne endpointy rekomendacyjne** (wszystkie zwracają `application/json`, UTF-8):
`GET /ml/health`, `POST /ml/users/{user_id}/recompute`, `GET /ml/users/{user_id}/recommend` oraz `POST /ml/groups/recommend`.  
*(Dodatkowo działa pomocnicza grupa `/ml/game/rank|hint|closest` dla ukrytej minigry dziennej — widoczna w Swagger UI pod `/docs`.)*

### 3.1. `GET /ml/health` — Sprawdzenie dostępności
Służy do diagnostyki i monitoringu.

**Odpowiedź `200 OK`:**
```json
{
  "status": "ok",
  "movies_loaded": 8243,
  "vector_dim": 403
}
```

---

### 3.2. `POST /ml/users/{user_id}/recompute` — Przeliczenie profilu użytkownika
Przelicza preferencje użytkownika na podstawie jego bieżących danych w MariaDB (`ratings`, `user_onboarding_genres`, `user_onboarding_movie_responses`) i zapisuje zaktualizowany wektor w tabeli `user_vectors`.

**Kiedy PHP POWINNO wywołać ten endpoint:**
1. Po zapisaniu ankiety początkowej (`app/survey.php`) — **najpierw zapisz do MariaDB (`COMMIT`), dopiero potem wywołaj `/recompute`!**
2. Po wystawieniu lub edycji oceny filmu (`app/rate_movie.php`).
3. Po usunięciu oceny w rankingu (`app/delete_rating.php`).

**Ciało żądania:** brak (wystarczy sam `POST` z `user_id` w adresie).

**Odpowiedź `200 OK`:**
```json
{
  "ok": true,
  "user_id": 3,
  "source": "ratings",
  "ratings_count": 4,
  "survey_genres_count": 0,
  "onboarding_movies_count": 0
}
```
Możliwe wartości pola `source`:
- `"ratings"` — profil bazuje na wystawionych ocenach (w połączeniu z ew. ankietą),
- `"survey"` — użytkownik wypełnił ankietę, ale nie ma jeszcze ocen w `ratings`,
- `"popular"` — użytkownik nie ma ani ankiety, ani ocen (wektor w `user_vectors` nie jest tworzony).

**Możliwe błędy:**
- `400 Bad Request` — `user_id <= 0`
- `503 Service Unavailable` — brak połączenia mikroserwisu z MariaDB (zwraca `{"ok": false, "error": "..."}`)

---

### 3.3. `GET /ml/users/{user_id}/recommend?limit=10` — Pobranie rekomendacji dla użytkownika
Zwraca posortowaną listę najlepiej dopasowanych filmów dla użytkownika.

**Parametry zapytania:**
- `user_id` *(ścieżka, `int >= 1`)* — identyfikator zalogowanego użytkownika z `$_SESSION['user_id']`.
- `limit` *(opcjonalnie, `1..50`, domyślnie `10`)* — ile propozycji zwrócić.

**Co mikroserwis sam automatycznie wyklucza (PHP nie musi tego ręcznie filtrować):**
1. Wszystkie filmy już ocenione przez użytkownika w tabeli **`ratings`**.
2. Wszystkie filmy oznaczone w ankiecie jako już obejrzane w **`user_onboarding_movie_responses`** (`seen = 1`).
   *(Filmy z `seen = 0` NIE są wykluczane — nadal mogą zostać polecone!)*
3. Wszystkie filmy odrzucone przez użytkownika w tabeli **`user_rejected_movies`**.

> **Ważne przy odrzucaniu propozycji (FR-11):**  
> Gdy użytkownik kliknie *„Pokaż inną propozycję”*, PHP **najpierw** zapisuje `(user_id, movie_id)` do tabeli `user_rejected_movies` (`INSERT IGNORE`), a **następnie** wywołuje `GET /ml/users/{user_id}/recommend?limit=1` (lub `limit=5`) — odrzucony film natychmiast zniknie z wyników. **Przy samym odrzuceniu NIE trzeba wywoływać `/recompute`!**

**Odpowiedź `200 OK`:**
```json
{
  "ok": true,
  "source": "ratings",
  "items": [
    {
      "movie_id": 3,
      "match_percent": 92,
      "reason": "Na podstawie Twoich ocen"
    },
    {
      "movie_id": 7,
      "match_percent": 92,
      "reason": "Na podstawie Twoich ocen"
    }
  ]
}
```
* Jeśli użytkownik wyczerpał wszystkie filmy (wszystkie ocenione/odrzucone), `items` będzie pustą tablicą `[]`.
* Jeśli w `user_vectors` nie ma jeszcze zapisanego wektora (np. użytkownik miał stare dane sprzed Sprintu 2 albo PHP nie wywołało `/recompute`), endpoint **sam w locie przeliczy i zapisze wektor** przed zwróceniem listy.

---

### 3.4. `POST /ml/groups/recommend` — Rekomendacje grupowe (Sprint 3, FR-10)
Bezstanowy endpoint dobierający wspólne filmy dla grupy **1–50 użytkowników** algorytmem **Blended Average + Least Misery** (`0.85 * (mean_weight * średnia + (1 - mean_weight) * minimum) + 0.15 * jakość`). Dzięki składnikowi *Least Misery* (minimum w grupie) rekomendacje unikają „tyranii większości” — żaden członek grupy nie dostaje filmu zupełnie wbrew swojemu gustowi.

> **Brak nowych tabel SQL po stronie ML:** endpoint odczytuje wyłącznie istniejące tabele (`ratings`, `user_onboarding_*`, `user_rejected_movies`, `user_vectors`) wsadowo (zapytania `IN (...)`, bez N+1). Stan pokoju grupowego, linki zapraszające i listę odrzuconych w grupie filmów (`excluded_movie_ids`) przechowuje PHP.

**Ciało żądania (`application/json`):**
```json
{
  "user_ids": [1, 2, 3],
  "excluded_movie_ids": [42, 108],
  "exclude_seen_mode": "smart",
  "genre_ids": [],
  "limit": 10,
  "mean_weight": 0.55,
  "min_rewatch_rating": 6.0,
  "seen_penalty_max": 0.08,
  "respect_individual_rejections": false
}
```

**Parametry żądania:**

| Pole | Typ | Wymagane | Domyślnie | Zakres / Opis |
| :--- | :--- | :---: | :--- | :--- |
| `user_ids` | `int[]` | **tak** | — | `1–50` ID członków grupy (duplikaty są automatycznie usuwane, ID `<= 0` ignorowane; musi zostać min. 1 dodatnie ID). |
| `excluded_movie_ids` | `int[]` | nie | `[]` | ID filmów odrzuconych w bieżącej sesji grupowej (twardo wykluczane w każdym trybie). |
| `exclude_seen_mode` | `string` | nie | `"smart"` | Tryb obsługi filmów obejrzanych przez członków grupy: `"smart"`, `"any"` lub `"all"` (tabela poniżej). |
| `genre_ids` | `int[]` | nie | `[]` | Opcjonalny filtr gatunków (`genres.id` z MariaDB; pusta lista = wszystkie gatunki). |
| `limit` | `int` | nie | `10` | `1..50` — liczba propozycji do zwrócenia. |
| `mean_weight` | `float` | nie | `0.55` | `0.0..1.0` — waga średniej grupy (`0.0` = czyste *Least Misery*, `0.55` = zalecany kompromis, `1.0` = czysta średnia / „bańka”). |
| `min_rewatch_rating` | `float` | nie | `6.0` | `1.0..10.0` — w trybie `"smart"` film oceniony przez kogokolwiek poniżej tego progu jest twardo wykluczany. |
| `seen_penalty_max` | `float` | nie | `0.08` | `0.0..0.5` — maks. miękka kara dla filmów widzianych przez część grupy (`-seen_penalty_max * (seen_count / group_size)`) w trybach `"smart"` i `"all"`. |
| `respect_individual_rejections` | `bool` | nie | `false` | Czy twardo wykluczać także prywatne odrzucenia członków z `user_rejected_movies`. |

**Porównanie trybów `exclude_seen_mode` (rozwiązanie problemu „kinomana” w grupie):**

| Tryb | Widziany przez wszystkich | Widziany przez część i komuś się nie podobał | Widziany przez część i lubiany (`>= min_rewatch_rating`) | Kiedy używać w UI |
| :--- | :--- | :--- | :--- | :--- |
| **`"smart"`** *(domyślny)* | Wykluczony | **Wykluczony** (`rating < min_rewatch_rating` lub ankieta `seen=1, liked=0`) | Dopuszczony z lekką karą punktową + lista w `seen_by` | Domyślna opcja — kinoman nie wycina całej puli popularnych filmów, ale nikt nie ogląda ponownie słabego filmu. |
| **`"any"`** | Wykluczony | Wykluczony | **Wykluczony** (każdy obejrzany przez kogokolwiek) | Przełącznik „Tylko nowe dla wszystkich”. |
| **`"all"`** | Wykluczony | Dopuszczony z lekką karą | Dopuszczony z lekką karą + lista w `seen_by` | Tryb „powtórka / rewatch”, gdy grupa chce maksymalnie szeroką pulę. |

> **Priorytet oceny nad ankietą:** jeśli użytkownik oznaczył film w ankiecie onboardingowej jako `seen = 1, liked = 0`, ale później wystawił mu w `ratings` ocenę `>= min_rewatch_rating`, **wygrywa ocena z `ratings`** (film nie jest uznawany za nielubiany).

**Odpowiedź `200 OK`:**
```json
{
  "ok": true,
  "source": "group",
  "exclude_seen_mode": "smart",
  "mean_weight": 0.55,
  "group_size": 3,
  "profiled_user_ids": [1, 2],
  "cold_start_user_ids": [3],
  "items": [
    {
      "movie_id": 157,
      "match_percent": 86,
      "min_member_match": 83,
      "mean_member_match": 88,
      "member_scores": {
        "1": 92,
        "2": 83
      },
      "seen_by_user_ids": [1],
      "seen_by": [
        { "user_id": 1, "rating": 8.5 }
      ],
      "reason": "Świetny kompromis dla całej grupy (Sci-Fi, Thriller)"
    }
  ]
}
```
* **Użytkownicy *cold-start* (`cold_start_user_ids`):** osoby bez żadnych ocen i bez ankiety są raportowane osobno i **nie zaniżają** `min_member_match` ani `mean_member_match`. Jeśli **cała** grupa to *cold-start*, endpoint zwraca `"source": "popular"` (ranking wg jakości `weighted_rating`, `member_scores: {}`, `min_member_match: null`, `mean_member_match: null`).
* **Odznaka „widział już X” w UI:** pole `seen_by` zwraca dla każdego widza `{"user_id": int, "rating": float|null}` (`null`, gdy film pochodzi wyłącznie z ankiety onboardingowej `seen = 1`).
* **Brakujące wektory:** tak jak w rekomendacjach indywidualnych, brakujące wpisy w `user_vectors` są automatycznie przeliczane w locie i wsadowo zapisywane w cache (ew. błąd zapisu cache nie przerywa odpowiedzi).
* **Możliwe błędy:**
  * `400 Bad Request` — lista `user_ids` nie zawiera żadnego dodatniego ID (np. `[0, -5]`).
  * `422 Unprocessable Entity` — błąd walidacji Pydantic (np. puste `user_ids`, `limit > 50`, nieznany `exclude_seen_mode`, `mean_weight` spoza `0.0..1.0`).
  * `503 Service Unavailable` — brak połączenia z MariaDB lub model niezaładowany.

---

## 4. Jak wywoływać serwis z PHP (wzorzec dla `app/config/ml_client.php`)

Poniższy wzorzec zapewnia krótki timeout (1 s na połączenie, 2 s na odpowiedź) oraz bezpieczeństwo (*fail-safe* — brak wyjątków blokujących użytkownika):

```php
<?php
declare(strict_types=1);

require_once __DIR__ . '/db.php';

function ml_service_url(): string
{
    return rtrim(env_value('ML_SERVICE_URL', 'http://127.0.0.1:8001'), '/');
}

/**
 * Wysyła żądanie HTTP do lokalnego mikroserwisu ML z krótkim timeoutem.
 * Zwraca zdekodowaną tablicę JSON lub null w razie błędu / niedostępności serwisu.
 *
 * @param array<string, mixed>|null $jsonBody Opcjonalne ciało JSON (np. dla POST /ml/groups/recommend).
 * @return array<string, mixed>|null
 */
function ml_http_request(string $method, string $path, ?array $jsonBody = null): ?array
{
    $url = ml_service_url() . $path;
    $payload = null;
    $headers = ['Accept: application/json'];

    if ($jsonBody !== null) {
        $encoded = json_encode($jsonBody, JSON_UNESCAPED_UNICODE);
        if (!is_string($encoded)) {
            return null;
        }
        $payload = $encoded;
        $headers[] = 'Content-Type: application/json';
    }

    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        if ($ch === false) {
            return null;
        }

        $opts = [
            CURLOPT_CUSTOMREQUEST  => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 1,
            CURLOPT_TIMEOUT        => 2,
            CURLOPT_HTTPHEADER     => $headers,
        ];
        if ($payload !== null) {
            $opts[CURLOPT_POSTFIELDS] = $payload;
        }
        curl_setopt_array($ch, $opts);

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
        $httpOpts = [
            'method'        => $method,
            'timeout'       => 2,
            'ignore_errors' => true,
            'header'        => implode("\r\n", $headers) . "\r\n",
        ];
        if ($payload !== null) {
            $httpOpts['content'] = $payload;
        }
        $stream = @fopen($url, 'rb', false, stream_context_create(['http' => $httpOpts]));
        if ($stream === false) {
            error_log("MovieMatch ML stream error ({$method} {$path}): connection failed");
            return null;
        }
        $body = stream_get_contents($stream);
        $meta = stream_get_meta_data($stream);
        fclose($stream);

        $status = 0;
        $wrapper = is_array($meta['wrapper_data'] ?? null) ? $meta['wrapper_data'] : [];
        if (isset($wrapper[0]) && is_string($wrapper[0]) && preg_match('/\s(\d{3})\b/', $wrapper[0], $m)) {
            $status = (int) $m[1];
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

/** Wywołuj po zapisaniu ankiety, dodaniu/edycji oceny oraz usunięciu oceny. */
function ml_recompute_user(int $userId): bool
{
    $resp = ml_http_request('POST', '/ml/users/' . $userId . '/recompute');
    return is_array($resp) && !empty($resp['ok']);
}

/** Zwraca listę pozycji z ML lub null, gdy serwis nie odpowiada (wtedy użyj fallbacku SQL). */
function ml_get_user_recommendations(int $userId, int $limit = 10): ?array
{
    $limit = max(1, min(50, $limit));
    $resp = ml_http_request('GET', '/ml/users/' . $userId . '/recommend?limit=' . $limit);
    if (!is_array($resp) || empty($resp['ok']) || !isset($resp['items']) || !is_array($resp['items'])) {
        return null;
    }
    return $resp['items'];
}

/**
 * Pobiera rekomendacje grupowe z POST /ml/groups/recommend (Sprint 3, FR-10).
 * Zwraca pełną odpowiedź (source, profiled_user_ids, cold_start_user_ids, items) lub null przy awarii ML.
 *
 * @param list<int> $userIds
 * @param list<int> $excludedMovieIds
 * @param list<int> $genreIds
 * @return array<string, mixed>|null
 */
function ml_get_group_recommendations(
    array $userIds,
    array $excludedMovieIds = [],
    string $excludeSeenMode = 'smart',
    int $limit = 10,
    array $genreIds = [],
    float $meanWeight = 0.55
): ?array {
    $cleanUsers = array_values(array_unique(array_filter(array_map('intval', $userIds), fn (int $id): bool => $id > 0)));
    if ($cleanUsers === []) {
        return null;
    }

    if (!in_array($excludeSeenMode, ['smart', 'any', 'all'], true)) {
        $excludeSeenMode = 'smart';
    }

    $resp = ml_http_request('POST', '/ml/groups/recommend', [
        'user_ids'           => array_slice($cleanUsers, 0, 50),
        'excluded_movie_ids' => array_values(array_unique(array_filter(array_map('intval', $excludedMovieIds), fn (int $id): bool => $id > 0))),
        'exclude_seen_mode'  => $excludeSeenMode,
        'genre_ids'          => array_values(array_unique(array_filter(array_map('intval', $genreIds), fn (int $id): bool => $id > 0))),
        'limit'              => max(1, min(50, $limit)),
        'mean_weight'        => max(0.0, min(1.0, $meanWeight)),
    ]);

    if (!is_array($resp) || empty($resp['ok']) || !isset($resp['items']) || !is_array($resp['items'])) {
        return null;
    }
    return $resp;
}
```

### Co robi PHP po otrzymaniu `items` z `ml_get_user_recommendations()`?
1. Jeśli wynik to **`null`** (serwis ML wyłączony lub timeout) → uruchom zapasowy **fallback SQL** (`fetch_fallback_sql_recommendations()`): wybierz listę filmów z `movies` (preferując gatunki z `user_onboarding_genres`, sortowanie `weighted_rating DESC`) z wykluczeniem `ratings`, `user_onboarding_movie_responses (seen = 1)` i `user_rejected_movies`.
2. Jeśli wynik to **`[]`** (pusta lista — wszystkie filmy wykluczone) → zwróć do widoku `recommendations: [], recommendation: null` (UI pokazuje przycisk przywrócenia odrzuconych propozycji).
3. Jeśli wynik zawiera pozycje (np. `limit=12` dla podglądu Top 4 na `index.php` lub `limit=48` dla pełnej podstrony `recommendations.php`) → dociągnij wsadowo szczegóły filmów z MariaDB jednym zapytaniem `IN (...)` (`fetch_movie_summaries_by_ids()`) i zwróć tablicę `recommendations[]` oraz `rejected_count` zgodnie z [`docs/SPRINT_2_SPEC.md`](SPRINT_2_SPEC.md#zadanie-d--scrum-15-dobieranie-indywidualnie-filmu-fr-11--integracja-z-ml).

*(Analogicznie dla grup: w `ml_get_group_recommendations()` gdy wynik to `null`, PHP przechodzi na fallback SQL wg `weighted_rating DESC` z wykluczeniem `excluded_movie_ids` i obejrzanych filmów; gdy `items` niepuste, dociąga metadane filmów i nazwy użytkowników dla `member_scores` oraz `seen_by` jednym zapytaniem `IN (...)`.)*

---

## 5. Szybkie testowanie z terminala

### Przez `curl` (działa lokalnie przy otwartym tunelu SSH lub bezpośrednio na serwerze projektowym)
```bash
# 1. Status serwisu
curl -s http://127.0.0.1:8001/ml/health

# 2. Przeliczenie wektora (np. user_id = 3)
curl -s -X POST http://127.0.0.1:8001/ml/users/3/recompute

# 3. Pobranie Top 5 rekomendacji indywidualnych
curl -s "http://127.0.0.1:8001/ml/users/3/recommend?limit=5"

# 4. Pobranie Top 5 rekomendacji grupowych (tryb smart, domyślny kompromis 0.55)
curl -s -X POST http://127.0.0.1:8001/ml/groups/recommend \
  -H "Content-Type: application/json" \
  -d '{"user_ids":[1,2,3],"exclude_seen_mode":"smart","limit":5}'
```

### Czytelna tabela z tytułami filmów na serwerze projektowym (lub lokalnie przez tunel SSH)
```bash
cd /srv/projekt/MovieMatch/ml-service

# Rekomendacje indywidualne
.venv/bin/python show_recommendations.py 3 --limit 5

# Rekomendacje grupowe (pojedynczy tryb)
.venv/bin/python show_group_recommendations.py 1 2 3 --mode smart --limit 8

# Porównanie 3 strategii (Blended 55/45 smart vs Blended 55/45 any vs czysta średnia 100/0 smart)
.venv/bin/python show_group_recommendations.py 1 2 3 --compare --limit 5
```

### Interaktywna dokumentacja Swagger UI (przy otwartym tunelu SSH)
Otwórz w przeglądarce: **`http://127.0.0.1:8001/docs`** — można tam przetestować każdy endpoint jednym kliknięciem.

---

## 6. Najczęstsze pułapki i FAQ

- **Kolejność zapisu i `/recompute`:** Zawsze najpierw wykonaj `COMMIT` w MariaDB (zapis oceny/ankiety), a **dopiero potem** wywołaj `POST /ml/users/{id}/recompute`. W przeciwnym razie mikroserwis odczyta stare dane sprzed transakcji!
- **Co jeśli PHP ma otwartą transakcję przy `reject_movie.php`?** Tak samo — najpierw zapisz odrzucenie w `user_rejected_movies` i zatwierdź zapis, dopiero potem poproś o kolejną rekomendację przez `GET /ml/users/{id}/recommend`.
- **Jak działa ankieta z filmami (`user_onboarding_movie_responses`)?**
  - `seen = 1, liked = 1` → film wzmacnia profil **na plus** i jest wykluczany z rekomendacji (już obejrzany).
  - `seen = 1, liked = 0` → film odpycha profil **na minus** i jest wykluczany z rekomendacji.
  - `seen = 0, liked = NULL` → nie wpływa na wektor i **pozostaje** w puli możliwych rekomendacji.
- **Testowanie nowej lokalnej wersji `ml-service/` przed wdrożeniem na serwer:** jeśli masz otwarty podwójny tunel SSH (`-L 8001:...`), port `8001` wskazuje na **serwerową** usługę `moviematch-ml` (nowe endpointy mogą zwrócić `404`). Aby przetestować lokalny kod przeciwko bazie z serwera, użyj flagi `--local` w CLI (`.venv/bin/python show_group_recommendations.py 1 2 3 --local --compare`) albo otwórz sam tunel do bazy (`ssh -L 3307:127.0.0.1:3306 <TWOJ_LOGIN>@<ADRES_SERWERA> -N`) i uruchom lokalnie `uvicorn`.
- **Dodano nowe filmy do bazy `movies`:** trzeba raz uruchomić na serwerze `build_embeddings.py` i zrestartować usługę (`sudo systemctl restart moviematch-ml`) — szczegóły administracyjne w [`ml-service/README.md`](../ml-service/README.md).
