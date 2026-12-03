# MovieMatch — Jak korzystać z mikroserwisu ML (Poradnik dla zespołu)

> Praktyczna instrukcja użycia mikroserwisu rekomendacji ML (`ml-service/`) dla osób piszących **PHP**, **Frontend** oraz dla **agentów AI** w zespole.  
> Dokument opisuje **jak wywoływać API i jak integrować je z aplikacją** (bez szczegółów implementacji ML).

---

## 1. Najważniejsze zasady (TL;DR)

1. **Przeglądarka (JavaScript) NIGDY nie łączy się z mikroserwisem ML bezpośrednio.**  
   Zawsze idzie ścieżką: **`Przeglądarka → PHP (app/) → ML (http://127.0.0.1:8001)`**.
2. **Mikroserwis działa w tle na serwerze projektowym** (usługa `moviematch-ml`) pod adresem **`http://127.0.0.1:8001`**. Adres czytamy w PHP z `.env` jako `ML_SERVICE_URL` (domyślnie `http://127.0.0.1:8001`).
3. **Nie musisz instalować Pythona lokalnie**, żeby rozwijać PHP/Frontend z prawdziwym ML — wystarczy otworzyć tunel SSH do serwera projektu (Sekcja 2).
4. **Mikroserwis zwraca tylko `movie_id`, `match_percent` i `reason`** — nie zwraca tytułów ani plakatów. Metadane filmu (tytuł, rok, gatunki, czas trwania, plakat TMDB) PHP dociąga z MariaDB.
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

Mikroserwis wystawia dokładnie **3 endpointy** (wszystkie zwracają `application/json`, UTF-8):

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
 */
function ml_http_request(string $method, string $path): ?array
{
    if (!function_exists('curl_init')) {
        return null;
    }

    $ch = curl_init(ml_service_url() . $path);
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
```

### Co robi PHP po otrzymaniu `items` z `ml_get_user_recommendations()`?
1. Jeśli wynik to **`null`** (serwis ML wyłączony lub timeout) → uruchom zapasowy **fallback SQL** (`fetch_fallback_sql_recommendations()`): wybierz listę filmów z `movies` (preferując gatunki z `user_onboarding_genres`, sortowanie `weighted_rating DESC`) z wykluczeniem `ratings`, `user_onboarding_movie_responses (seen = 1)` i `user_rejected_movies`.
2. Jeśli wynik to **`[]`** (pusta lista — wszystkie filmy wykluczone) → zwróć do widoku `recommendations: [], recommendation: null` (UI pokazuje przycisk przywrócenia odrzuconych propozycji).
3. Jeśli wynik zawiera pozycje (np. `limit=12` dla podglądu Top 4 na `index.php` lub `limit=48` dla pełnej podstrony `recommendations.php`) → dociągnij wsadowo szczegóły filmów z MariaDB jednym zapytaniem `IN (...)` (`fetch_movie_summaries_by_ids()`) i zwróć tablicę `recommendations[]` oraz `rejected_count` zgodnie z [`docs/SPRINT_2_SPEC.md`](SPRINT_2_SPEC.md#zadanie-d--scrum-15-dobieranie-indywidualnie-filmu-fr-11--integracja-z-ml).

---

## 5. Szybkie testowanie z terminala

### Przez `curl` (działa lokalnie przy otwartym tunelu SSH lub bezpośrednio na serwerze projektowym)
```bash
# 1. Status serwisu
curl -s http://127.0.0.1:8001/ml/health

# 2. Przeliczenie wektora (np. user_id = 3)
curl -s -X POST http://127.0.0.1:8001/ml/users/3/recompute

# 3. Pobranie Top 5 rekomendacji
curl -s "http://127.0.0.1:8001/ml/users/3/recommend?limit=5"
```

### Czytelna tabela z tytułami filmów na serwerze projektowym
```bash
cd /srv/projekt/MovieMatch/ml-service
.venv/bin/python show_recommendations.py 3 --limit 5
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
- **Dodano nowe filmy do bazy `movies`:** trzeba raz uruchomić na serwerze `build_embeddings.py` i zrestartować usługę (`sudo systemctl restart moviematch-ml`) — szczegóły administracyjne w [`ml-service/README.md`](../ml-service/README.md).
