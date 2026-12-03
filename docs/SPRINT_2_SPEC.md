# MovieMatch — Specyfikacja Sprintu 2 (29.11 – 04.12)

> Dokument roboczy dla całego zespołu oraz agentów AI. Definiuje dokładny zakres zadań z Jiry, schemat migracji bazy `004`, adresy plików PHP, kontrakty JSON oraz kryteria akceptacji, aby Frontend, Backend PHP i Mikroserwis ML mogły powstawać równolegle bez konfliktów.

---

## 1. Sprint Goal i zadania z Jiry

### Sprint Goal
> **Zalogowany użytkownik po pierwszym logowaniu określa preferencje w ankiecie gatunków, może filtrować katalog filmów po gatunkach, zarządzać rankingiem swoich ocen oraz otrzymywać indywidualne rekomendacje filmów dopasowane przez silnik ML (z możliwością odrzucenia propozycji).**

### Zakres Sprintu 2 (4 Work Items z Jiry + Mikroserwis ML)

| Jira | Wymaganie | Nazwa zadania | Docelowe pliki | Makiety referencyjne (`docs/atlas_moviematch/`) |
| :--- | :--- | :--- | :--- | :--- |
| **SCRUM-19** | **FR-01** (`US-2`) | Wypełnienie początkowej ankiety preferencji | `app/survey.php`, `app/login.php` *(przekierowanie)*, `app/js/survey.js` | `03-rejestracja-logowanie-ankieta-desktop.png`, `04-rejestracja-logowanie-ankieta-mobile.png` |
| **SCRUM-21** | **FR-09** (`US-10`) | Filtrowanie filmów po gatunkach | `app/movies.php`, `app/config/movies_repository.php`, `app/templates/header.php`, `app/templates/footer.php` | `05-katalog-wyszukiwanie-filtry.png` |
| **SCRUM-14** | **FR-08** (`US-8`) | Przeglądanie rankingu własnych ocen filmów | `app/ranking.php`, `app/delete_rating.php`, `app/js/ranking.js` | `07-ranking-desktop-ocena-mobile.png`, `06-szczegoly-filmu-suwak-ranking-mobile.png` |
| **SCRUM-15** | **FR-11** (`US-9`) | Dobieranie indywidualnie filmu (+ mikroserwis ML) | `app/index.php`, `app/api/recommendation.php`, `app/api/reject_movie.php`, `app/config/ml_client.php`, `ml-service/` | `01-start-desktop-mobile.png` |

> **Zakres wykluczony (NIE robić w Sprincie 2):** grupy (`FR-06`, `FR-07`, `FR-10`, `FR-13` — Sprint 3), znajomi (`FR-05` — v1.2), Koło fortuny (`FR-12` — **Won't Have / ZAKAZ**), seriale (poza zakresem bazy).

---

## 2. Kontrakt bazy danych — Migracja `004` (stan aktywny na serwerze projektowym)

Migracja **`database/migrations/004_sprint2_ml_and_onboarding.sql`** (zsynchronizowana z `database/schema.sql` i aktywna na serwerze projektowym) definiuje dokładne nazwy tabel i kolumn dla Sprintu 2:

1. **`users.rated_movies_count`** (`INT UNSIGNED NOT NULL DEFAULT 0`) — automatycznie utrzymywane przez 3 triggery na `ratings` (`trg_ratings_after_insert`, `trg_ratings_after_update`, `trg_ratings_after_delete`).
2. **`user_onboarding_surveys`** — status ankiety startowej (1 rekord na użytkownika, `UNIQUE(user_id)`):
   - `id`, `user_id` (FK → `users.id`), `is_completed TINYINT(1) DEFAULT 0`, `completed_at DATETIME NULL`, `created_at`, `updated_at`.
3. **`user_onboarding_genres`** — ulubione gatunki wybrane w ankiecie (`UNIQUE(user_id, genre_id)`):
   - `id`, `survey_id` (FK → `user_onboarding_surveys.id`), `user_id` (FK → `users.id`), `genre_id` (FK → `genres.id`), `created_at`.
4. **`user_onboarding_movie_responses`** — opcjonalne odpowiedzi na przykładowe filmy w ankiecie (`UNIQUE(user_id, movie_id)`):
   - `id`, `survey_id` (FK → `user_onboarding_surveys.id`), `user_id` (FK → `users.id`), `movie_id` (FK → `movies.id`), **`seen TINYINT(1) NOT NULL`** (`1` = widział, `0` = nie widział), **`liked TINYINT(1) NULL`** (`1` = podobał się, `0` = nie podobał się, `NULL` gdy `seen = 0`), `created_at`.
5. **`user_rejected_movies`** — odrzucone indywidualne rekomendacje (FR-11 KA-2):
   - `user_id` (FK → `users.id`), `movie_id` (FK → `movies.id`), `rejected_at TIMESTAMP`, `PRIMARY KEY (user_id, movie_id)`.
6. **`user_vectors`** — zapisany wektor preferencji użytkownika (NFR Algorytm ML):
   - `user_id` (PK, FK → `users.id`), `vector MEDIUMBLOB NOT NULL`, `vector_dim SMALLINT UNSIGNED DEFAULT 403`, `updated_at TIMESTAMP`.

> Pełny kod SQL znajduje się w [`database/migrations/004_sprint2_ml_and_onboarding.sql`](../database/migrations/004_sprint2_ml_and_onboarding.sql).

### Wspólna mapa polskich nazw gatunków (UI)
W bazie `genres.name` przechowuje angielskie nazwy z TMDB. W całym UI (ankieta `survey.php`, filtry `movies.php`, karty filmów, szczegóły `movie.php`, ranking `ranking.php`) tłumaczymy je wspólną funkcją pomocniczą (np. `translate_genre_pl()` w `app/config/movies_repository.php`):

| TMDB (`genres.name`) | UI (PL) | TMDB (`genres.name`) | UI (PL) |
| :--- | :--- | :--- | :--- |
| `Action` | Akcja | `History` | Historyczny |
| `Adventure` | Przygodowy | `Horror` | Horror |
| `Animation` | Animacja | `Music` | Muzyczny |
| `Comedy` | Komedia | `Mystery` | Tajemnica |
| `Crime` | Kryminał | `Romance` | Romans |
| `Documentary` | Dokumentalny | `Science Fiction` | Sci-Fi |
| `Drama` | Dramat | `TV Movie` | Film TV |
| `Family` | Familijny | `Thriller` | Thriller |
| `Fantasy` | Fantasy | `War` | Wojenny |
| | | `Western` | Western |

---

## 3. Szczegółowe wymagania zadań (do realizacji równoległej)

### Zadanie A — `SCRUM-19`: Początkowa ankieta preferencji (FR-01)

* **Widok i endpoint:** `app/survey.php` (layout z `auth_header.php` / `auth_footer.php`, spójny z planszami `03` i `04` z atlasu).
* **Dostęp i jednorazowość (KA-1):**
  * Gość → przekierowanie na `login.php`.
  * W `app/login.php`: po poprawnym zalogowaniu sprawdź stan w `user_onboarding_surveys` (`SELECT is_completed FROM user_onboarding_surveys WHERE user_id = ?`). Jeśli brak rekordu lub `is_completed = 0` → przekieruj na `survey.php`; jeśli `is_completed = 1` → przekieruj na `index.php` (lub zwalidowany `next`).
  * Jeśli użytkownik z `is_completed = 1` wejdzie ręcznie na `survey.php` → przekieruj na `index.php`.
* **Formularz (KA-2):**
  * **Krok 1 (wymagany):** siatka klikalnych kafelków (`<input type="checkbox" name="genre_ids[]" value="...">`) dla wszystkich gatunków z tabeli `genres` (posortowanych alfabetycznie po nazwie PL) + znacznik `✓` na zaznaczonych (`bg-accent text-on-accent`). **Minimum: `3` gatunki** (walidacja JS + PHP).
  * **Krok 2 (opcjonalny, wspierany w bazie przez `user_onboarding_movie_responses`):** prezentacja kilku znanych filmów z wybranych gatunków z 3 szybkimi opcjami: *Podobał mi się* (`seen=1, liked=1`), *Nie podobał mi się* (`seen=1, liked=0`), *Nie widziałem* (`seen=0, liked=NULL`). Można pominąć lub uzupełnić wybrane tytuły.
  * Licznik wyboru w UI (np. *„Wybierz co najmniej 3 gatunki (wybrano: 2/3)”*) i komunikat błędu przy próbie zapisu `< 3` gatunków.
  * Obowiązkowy `csrf_field()`.
* **Zapis (KA-3):**
  * PHP weryfikuje, że wszystkie przesłane `genre_ids[]` istnieją w `genres` i jest ich `>= 3`.
  * W transakcji SQL:
    1. Tworzy lub aktualizuje rekord w `user_onboarding_surveys` (`is_completed = 1`, `completed_at = NOW()`), pobierając `survey_id`.
    2. Zapisuje wybrane gatunki w `user_onboarding_genres (survey_id, user_id, genre_id)`.
    3. Jeśli przesłano odpowiedzi na przykładowe filmy — zapisuje je w `user_onboarding_movie_responses (survey_id, user_id, movie_id, seen, liked)`.
  * Wywołuje fail-safe `ml_recompute_user($user['id'])` (timeout 2s — błąd sieci nie blokuje zapisu!).
  * Przekierowuje na `index.php` z komunikatem flash (gdzie od razu wyświetla się pierwsza rekomendacja).

---

### Zadanie B — `SCRUM-21`: Filtrowanie filmów po gatunkach (FR-09) + filtr nieocenionych

* **Zakres zmian:** rozszerzenie `app/movies.php`, `app/index.php` (sekcja „Najpopularniejsze filmy”), `app/config/movies_repository.php`, powrotu w `app/movie.php` oraz nawigacji w `app/templates/header.php` i `app/templates/footer.php` *(zbędny przycisk „Kategorie” został usunięty z paska bocznego i menu mobilnego — na jego miejscu jest „Polecane” → `recommendations.php`, a filtry gatunków są dostępne bezpośrednio w katalogu)*.
* **Makieta:** `docs/atlas_moviematch/05-katalog-wyszukiwanie-filtry.png`.
* **Parametry URL (`GET`):**
  * `genres[]` — tablica identyfikatorów `genres.id` (np. `movies.php?genres[]=15&genres[]=17`), współpracująca jednocześnie z wyszukiwarką `q=...`, filtrem `unrated=1` i paginacją `page=...`.
  * `unrated=1` — opcjonalny przełącznik **„Tylko nieocenione”** (dla zalogowanych użytkowników, dostępny zarówno w `app/movies.php`, jak i w sekcji „Najpopularniejsze filmy” na `app/index.php`), ukrywający filmy ocenione już w tabeli `ratings`.
  * Zmiana filtrów zawsze resetuje `page` na `1`.
  * Powrót z `movie.php` (*„Wróć do katalogu”*) oraz wyszukiwarka w nagłówku zachowują `q`, `page`, `genres[]` oraz `unrated=1`.
* **Logika SQL (KA-1):**
  * Zawsze używamy relacji `movie_genres` (NIGDY `movies.genre_ids`!).
  * Dla wybranych gatunków filtrujemy filmy należące do któregokolwiek z wybranych gatunków (`EXISTS (SELECT 1 FROM movie_genres mg WHERE mg.movie_id = m.id AND mg.genre_id IN (?, ...))` z `PDO` Prepared Statements).
  * Dla `unrated=1` (zalogowany użytkownik) dokładamy warunek `NOT EXISTS (SELECT 1 FROM ratings ur WHERE ur.movie_id = m.id AND ur.user_id = ?)` zarówno dla `COUNT(*)`, jak i stronicowanego `SELECT`.
* **UI (KA-1, KA-2, KA-3):**
  * Na górze katalogu: przełącznik **„Tylko nieocenione”** (dla zalogowanych), przycisk **„Filtry”** (z licznikiem aktywnych gatunków, np. `Filtry (2)`) + szybkie pigułki popularnych gatunków (`Thriller`, `Dramat`, `Komedia`, `Sci-Fi`, `Akcja`, `Horror`, `Animacja`).
  * Okno dialogowe / panel dolny (na telefonie) **„Gatunki”** z pełną listą 19 gatunków (checkboxy), przyciskiem **„Pokaż wyniki”** i przyciskiem 1-kliknięciem **„Wyczyść filtry”** (KA-2 — zeruje gatunki i `unrated=1`).
  * Karty filmów wyświetlają plakaty TMDB w naturalnych pionowych proporcjach **`2:3`** (`aspect-[2/3]` + `object-cover`, 2 kolumny na mobile, 3 na tablecie, 4 na desktopie).
  * Gdy żaden film nie pasuje do kombinacji `q` + `genres[]` + `unrated=1` → czytelny komunikat *„Brak filmów spełniających wybrane kryteria.”* + przycisk **„Wyczyść filtry”** (KA-3).
* **Dostępność:** filtrowanie gatunków działa zarówno dla zalogowanego użytkownika, jak i Gościa; przełącznik „Tylko nieocenione” jest widoczny wyłącznie dla zalogowanych; pełna obsługa klawiatury (`Tab`, `Enter`, `Escape`).

---

### Zadanie C — `SCRUM-14`: Ranking własnych ocen filmów (FR-08)

* **Widoki i endpointy:**
  * `app/ranking.php` — widok **„Moje recenzje”** (odblokować link w `header.php`, `footer.php` oraz menu profilu).
  * `app/delete_rating.php` — endpoint `POST` usuwający ocenę użytkownika.
* **Makiety:** `docs/atlas_moviematch/07-ranking-desktop-ocena-mobile.png` i `06-szczegoly-filmu-suwak-ranking-mobile.png`.
* **Dostęp:** tylko zalogowany użytkownik (`require_login('ranking.php')`).
* **Lista ocenionych filmów (KA-1):**
  * Pobiera wszystkie filmy ocenione przez bieżącego użytkownika (`ratings JOIN movies`), pokazuje: miniaturę plakatu TMDB w proporcjach `2:3` (lub placeholder), tytuł (link do `movie.php?id=...`), rok/gatunki, ocenę w formacie polskim (np. **`9,2 / 10`** w kolorze `text-match`) oraz datę dodania/aktualizacji.
  * Pusty stan: gdy użytkownik nie ocenił jeszcze żadnego filmu → komunikat *„Nie masz jeszcze żadnych ocen.”* + przycisk przejścia do katalogu `movies.php`.
* **Sortowanie (KA-2):**
  * Kontrolka `<select name="sort">` z opcjami:
    * `rating_desc` — *Najwyższa ocena* *(domyślne)*,
    * `rating_asc` — *Najniższa ocena*,
    * `date_desc` — *Najnowsze*,
    * `date_asc` — *Najstarsze*.
  * Whitelist wartości sortowania w PHP (nigdy nie wklejać parametru bezpośrednio do `ORDER BY`!).
* **Edycja i usuwanie bezpośrednio z rankingu (KA-3):**
  * **Edytuj ocenę:** otwiera dialog z suwakiem `1,0–10,0` (krok `0,1`, spójny z `movie.php`), wysyła `POST app/rate_movie.php` (ten sam endpoint co w Sprincie 1!). Po zapisie `rate_movie.php` wywołuje też fail-safe `ml_recompute_user($user['id'])`.
  * **Usuń ocenę:** po potwierdzeniu wysyła `POST app/delete_rating.php` (`movie_id`, `csrf_token`), wykonuje `DELETE FROM ratings WHERE user_id = ? AND movie_id = ?` (trigger automatycznie aktualizuje `users.rated_movies_count`), wywołuje fail-safe `ml_recompute_user($user['id'])` i zwraca JSON (`fetch`) lub przekierowuje na `ranking.php` z komunikatem flash.

---

### Zadanie D — `SCRUM-15`: Dobieranie indywidualnie filmu (FR-11) + Integracja z ML

* **Widoki i endpointy:**
  * `app/index.php` — strona główna **„Co dziś oglądamy?”**: dla zalogowanego użytkownika pokazuje zwarty **podgląd Top 4** polecanych filmów (z możliwością ukrycia karty `✕`, cofnięcia i przejścia przyciskiem **„Wszystkie polecane”** do `recommendations.php`), poniżej „Najpopularniejsze filmy” (Top 4 + „Tylko nieocenione”) i sekcję grup.
  * `app/recommendations.php` — dedykowana podstrona **„Polecane”** (dostępna z paska bocznego na desktopie oraz z mobilnego menu „Odkrywaj” i menu profilu; chroniona `require_login('recommendations.php')`). Wyświetla pełną listę polecanych filmów (startowo 8 kart + **„Pokaż więcej polecanych (+8)”** aż do 48 tytułów, **„Zwiń listę”**, zapamiętywanie rozwinięcia w `sessionStorage` podczas powrotu ze szczegółów filmu).
  * `app/api/recommendation.php` (`GET`, opcjonalnie `?limit=1..50`, domyślnie `48`) — zwraca posortowaną listę rekomendacji `recommendations[]` (oraz pole `recommendation` z pierwszą pozycją dla kompatybilności wstecznej) i licznik `rejected_count`.
  * `app/api/reject_movie.php` (`POST`, CSRF) — obsługuje akcje:
    * `action=reject` (`movie_id`) — zapisuje odrzucenie w `user_rejected_movies`,
    * `action=unreject` (`movie_id`) — cofa pojedyncze odrzucenie (przycisk **„Cofnij”**),
    * `action=reset` — przywraca wszystkie odrzucone filmy użytkownika,
    * każda z akcji zwraca od razu zaktualizowaną listę `recommendations[]` oraz `rejected_count`.
  * `app/config/ml_client.php` — wspólny klient cURL / stream do mikroserwisu ML (`http://127.0.0.1:8001`, timeout **2s**, tryb *fail-safe*).
* **Zachowanie dla Gościa i zalogowanego użytkownika:**
  * **Gość (`index.php`):** widzi wyróżniony popularny film z katalogu (z plakatem `2:3`) i zachętę do rejestracji/logowania. Próba wejścia na `recommendations.php` przekierowuje na `login.php?next=recommendations.php`, a wywołania `api/*.php` zwracają HTTP `401`.
  * **Zalogowany użytkownik (KA-1, KA-2, KA-3):**
    * Każda karta polecanego filmu pokazuje plakat TMDB (`2:3`), procent dopasowania **`XX% dopasowania`** (`text-match`), tytuł, metadane (`rok · czas min · gatunki`), powód (*„Na podstawie Twoich ocen”* lub *„Na podstawie ankiety preferencji”*), przycisk **„Pokaż film”** oraz dyskretny przycisk **`✕`** („Nie interesuje mnie”).
    * Ukrycie filmu wsuwa kolejny tytuł z kolejki i pokazuje pasek **„Ukryto film … [Cofnij]”**; w nagłówku dostępny jest też przycisk **„Przywróć odrzucone (N)”**.
    * **Wykluczenia (KA-3):** system **nigdy** nie proponuje filmów już ocenionych w `ratings`, oznaczonych jako obejrzane w `user_onboarding_movie_responses` (`seen = 1`), ani odrzuconych w `user_rejected_movies`.
    * Gdy brak dostępnych propozycji → czytelny komunikat + przycisk **„Przywróć odrzucone”** (`action=reset`).
* **Format JSON dla `GET app/api/recommendation.php?limit=48`:**
  ```json
  {
    "ok": true,
    "recommendations": [
      {
        "id": 2,
        "title": "Inception",
        "match_percent": 94,
        "match": "94% dopasowania",
        "meta": "2010 · 148 min · Akcja, Sci-Fi",
        "reason": "Na podstawie Twoich ocen",
        "poster": "https://image.tmdb.org/t/p/w500/xlaY2zyzMfkhk0HSC5VUwzoZPU1.jpg",
        "details_url": "movie.php?id=2"
      }
    ],
    "recommendation": { "...pierwszy element lub null..." },
    "rejected_count": 0
  }
  ```
  *(Brak propozycji: `{"ok": true, "recommendations": [], "recommendation": null, "rejected_count": N}`; Gość: HTTP `401`.)*

---

## 4. Kontrakt HTTP: PHP ↔ Mikroserwis ML (`ml-service/`)

> **Status:** mikroserwis `ml-service/` jest już **zaimplementowany i zmergowany na `main`** (PR #13, #14). Pełny poradnik użycia z gotowym kodem PHP cURL, tunelem SSH i przykładami `curl` znajduje się w **[`docs/ML_API.md`](ML_API.md)**.

Mikroserwis działa wyłącznie lokalnie na serwerze pod adresem **`http://127.0.0.1:8001`** (konfigurowalnym w `.env` jako `ML_SERVICE_URL=http://127.0.0.1:8001`). Przeglądarka **nigdy** nie łączy się z Pythonem bezpośrednio.

| Metoda i ścieżka | Wywoływane przez | Odpowiedź JSON (HTTP 200) |
| :--- | :--- | :--- |
| `GET /ml/health` | diagnostyka / monitoring | `{"status": "ok", "movies_loaded": 8243, "vector_dim": 403}` |
| `POST /ml/users/{user_id}/recompute` | PHP po: zapisie ankiety (`survey.php`), dodaniu/edycji oceny (`rate_movie.php`), usunięciu oceny (`delete_rating.php`) | `{"ok": true, "user_id": 1, "source": "ratings" \| "survey" \| "popular", "ratings_count": 5, "survey_genres_count": 3, "onboarding_movies_count": 4}` |
| `GET /ml/users/{user_id}/recommend?limit=48` | PHP w `app/api/recommendation.php` i `app/api/reject_movie.php` (używane przez `index.php` i `recommendations.php`) | `{"ok": true, "source": "ratings" \| "survey" \| "popular", "items": [{"movie_id": 2, "match_percent": 94, "reason": "Na podstawie Twoich ocen"}]}` |

### Zasada *Fail-Safe* w `app/config/ml_client.php` (kluczowa dla niezależnej pracy zespołu!)
1. Każde wywołanie cURL do `ML_SERVICE_URL` ma `CURLOPT_CONNECTTIMEOUT => 1`, `CURLOPT_TIMEOUT => 2`.
2. Jeśli mikroserwis ML jest wyłączony lub nie odpowiada:
   * zapis ankiety (`survey.php`), oceny (`rate_movie.php`) i usunięcia oceny (`delete_rating.php`) **zawsze się udaje** (błąd ML jest tylko logowany przez `error_log()`),
   * rekomendacje (`app/api/recommendation.php` / `app/api/reject_movie.php`) automatycznie używają **zapasowego fallbacku SQL w PHP** (`fetch_fallback_sql_recommendations()`): wybierają listę najwyżej ocenianych filmów (`weighted_rating DESC`) z ulubionych gatunków użytkownika (`user_onboarding_genres`), wykluczając `ratings`, `user_onboarding_movie_responses (seen = 1)` oraz `user_rejected_movies`.
3. Dzięki temu frontend i PHP mogą w 100% implementować i testować wszystkie 4 zadania Sprintu 2 nawet bez lokalnej instalacji Pythona.

---

## 5. Zasady wspólne (dla ludzi i agentów AI)

1. **Tailwind CSS v4:** po każdej zmianie klas w nowych plikach `.php` (upewnij się, że `app/css/input.css` obejmuje `@source "../*.php";`, `@source "../templates";`, `@source "../js";`) przebuduj `app/css/output.css` i dołącz go do commita.
2. **Bezpieczeństwo:** `PDO` Prepared Statements (`ATTR_EMULATE_PREPARES => false`), `e()` / `htmlspecialchars()` w HTML, `textContent` w JS, `csrf_field()` + `verify_csrf()` dla każdego `POST`, `require_login()` na stronach chronionych.
3. **Praca na gałęziach (1 zadanie z Jiry = 1 gałąź + 1 PR):**
   * `feature/scrum-19-survey`
   * `feature/scrum-21-genre-filter`
   * `feature/scrum-14-ranking`
   * `feature/scrum-15-recommendations`
   * `feature/ml-service`
4. **Migracja bazy i `schema.sql`:** migracja `database/migrations/004_sprint2_ml_and_onboarding.sql` jest już zsynchronizowana z `database/schema.sql` oraz z bazą na serwerze projektowym.
