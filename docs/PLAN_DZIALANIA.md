# MovieMatch — Plan działania i architektura projektu

> Dokument roboczy dla zespołu projektowego (proces iteracyjny — aktualizowany wraz z kolejnymi sprintami).
> Wersja: **3.0 (Start Sprintu 3 — silnik ML grupowy gotowy)** · Specyfikacja Sprintu 2: [SPRINT_2_SPEC.md](SPRINT_2_SPEC.md) · Kontrakt ML: [ML_API.md](ML_API.md)

---

## 1. Cel projektu

**MovieMatch** to responsywna aplikacja webowa (*mobile-first*) służąca do oceniania filmów oraz rekomendowania tytułów **indywidualnie** i **w grupie znajomych** na podstawie algorytmu uczenia maszynowego (wektorów filmów i wektorów preferencji użytkowników).

**Status sprintów:**
- **Sprint 1 (ukończony — zob. [SPRINT_1_RAPORT.md](SPRINT_1_RAPORT.md)):** rejestracja (**FR-02**), logowanie/wylogowanie (**FR-03**), katalog ~8 243 filmów TMDB + ocenianie `1,0–10,0` krok `0,1` (**FR-04**).
- **Sprint 2 (ukończony — szczegóły w [SPRINT_2_SPEC.md](SPRINT_2_SPEC.md)):**
  1. Początkowa ankieta ulubionych gatunków przy pierwszym logowaniu (**FR-01 / SCRUM-19**, po 5 najpopularniejszych filmów z każdego wybranego gatunku),
  2. Filtrowanie katalogu filmów po gatunkach oraz filtr „Tylko nieocenione” (**FR-09 / SCRUM-21**),
  3. Ranking własnych ocen z sortowaniem, edycją i usuwaniem (**FR-08 / SCRUM-14**),
  4. Dobieranie indywidualne filmu oparte o mikroserwis ML (**FR-11 / SCRUM-15** — podgląd Top 4 na `index.php` + pełna lista na `recommendations.php`),
  5. Dodatkowo: ustawienia konta (`app/account.php`) oraz tabele dostawców streamingowych (`watch_providers`, migracja `005`).
- **Sprint 3 (aktualny):**
  1. **Gotowe w ML (`ml-service/`):** bezstanowy silnik rekomendacji grupowych `POST /ml/groups/recommend` (*Blended Average + Least Misery*, tryby obejrzanych `smart` / `any` / `all` — szczegóły w [ML_API.md](ML_API.md)),
  2. **W realizacji (PHP / Frontend / Infra):** grupy stałe i tymczasowe (**FR-07**), dołączanie linkiem (**FR-06**), zarządzanie grupą (**FR-13**), wspólny widok rekomendacji grupowych (**FR-10**), wymagania **NFR** (HTTPS, backupy `cron`, 24h na cofnięcie usunięcia konta).

---

## 2. Stos technologiczny (Tech Stack)

| Warstwa | Technologia | Rola w projekcie |
| :--- | :--- | :--- |
| **Frontend (Widoki)** | **HTML5 + Tailwind CSS v4 (Standalone CLI) + lekki JS (`fetch`)** | Interfejs *mobile-first* bez ciężkich frameworków SPA. Style kompilujemy z `app/css/input.css` do `app/css/output.css` (który trzymamy w Gicie). JS służy do interakcji, suwaka ocen oraz odświeżania pokoju grupowego. |
| **Backend główny** | **PHP 8.2** (`PDO`, `$_SESSION`, `password_hash`) | Obsługa formularzy, sesji, logowania, rejestracji, katalogu filmów, zapisywania ocen i zarządzania grupami. |
| **Baza danych** | **MariaDB** (`InnoDB`, `utf8mb4_unicode_ci`) | Przechowywanie filmów z TMDB, gatunków, aktorów, słów kluczowych, kont użytkowników, ocen, grup i wektorów. |
| **Mikroserwis ML** *(Sprint 2+ — aktywny)* | **Python 3.11 + FastAPI + `numpy`** *(offline: `sentence-transformers`)* | Generowanie wektorów filmów (raz offline), przeliczanie wektora preferencji użytkownika oraz szybkie dobieranie filmów indywidualnie i grupowo. |
| **Serwer i Infrastruktura** | **Debian 12 (serwer projektowy) + Caddy/Nginx + Cron** | Hostowanie aplikacji, szyfrowanie **HTTPS**, codzienne automatyczne backupy bazy (`mysqldump`) oraz czyszczenie nieaktywnych grup (6h) i usuniętych kont (24h). |

### Dlaczego taki podział?
* **PHP łączy się bezpośrednio z MariaDB** — zespół może od razu budować cały Sprint 1 bez blokowania się na mikroserwis ML.
* **Python (FastAPI)** uruchamiany jest lokalnie na tym samym serwerze (`http://127.0.0.1:8001`) i obsługuje wyłącznie logikę ML. PHP wysyła do niego krótkie lokalne zapytanie HTTP dopiero po zapisaniu oceny lub ankiety oraz przy generowaniu rekomendacji.

---

## 3. Architektura i przepływ danych (Schematy)

### 3.1. Ogólny schemat systemu (Co z czym rozmawia?)

```mermaid
flowchart LR
    subgraph Browser["1. Przeglądarka (Telefon / Komputer)"]
        UI_REG["Formularz rejestracji"]
        UI_LOG["Formularz logowania"]
        UI_MOV["Lista filmów i suwak oceny"]
    end

    subgraph PHP["2. Aplikacja główna (PHP 8.2)"]
        P_REG["register.php"]
        P_LOG["login.php + Sesja"]
        P_MOV["movies.php"]
        P_RATE["rate_movie.php"]
    end

    subgraph DB["3. Baza danych (MariaDB)"]
        T_USERS[("users")]
        T_MOVIES[("movies, genres, actors, keywords")]
        T_RATINGS[("ratings")]
        T_VECTORS[("user_vectors")]
    end

    ML["4. Mikroserwis ML (Python FastAPI)"]

    UI_REG -- "username, email, hasło" --> P_REG
    UI_LOG -- "login lub email, hasło" --> P_LOG
    UI_MOV -- "wyszukiwanie / strona" --> P_MOV
    UI_MOV -- "movie_id + ocena np. 7.4" --> P_RATE

    P_REG -- "Zapis nowego konta" --> T_USERS
    P_LOG -- "Weryfikacja hasła" --> T_USERS
    P_MOV -- "Odczyt filmów i ocen" --> T_MOVIES
    P_MOV --> T_RATINGS
    P_RATE -- "Dodanie lub edycja oceny" --> T_RATINGS

    P_RATE -. "Sygnał: przelicz wektor" .-> ML
    ML -. "Czyta oceny i filmy" .-> T_RATINGS
    ML -. "Zapisuje wektor" .-> T_VECTORS
```

### 3.2. Przebieg krok po kroku: Rejestracja, Logowanie, Dodanie i Aktualizacja oceny

```mermaid
sequenceDiagram
    actor User as Przeglądarka (Użytkownik)
    participant PHP as Backend (PHP)
    participant DB as Baza (MariaDB)
    participant ML as Mikroserwis ML (Python)

    Note over User,DB: 1. REJESTRACJA KONTA (FR-02)
    User->>PHP: POST /register.php (username, email, password)
    PHP->>DB: SELECT id FROM users WHERE email=? OR username=?
    alt Email lub nazwa użytkownika są zajęte
        DB-->>PHP: Znaleziono istniejące konto
        PHP-->>User: Komunikat błędu (blokada rejestracji)
    else Dane są wolne i poprawne
        DB-->>PHP: Brak wyników
        PHP->>PHP: Hashowanie hasła (password_hash)
        PHP->>DB: INSERT INTO users (username, email, password_hash)
        DB-->>PHP: Zapisano konto
        PHP-->>User: Komunikat sukcesu i przekierowanie na /login.php
    end

    Note over User,DB: 2. LOGOWANIE (FR-03)
    User->>PHP: POST /login.php (login_lub_email, password)
    PHP->>DB: SELECT id, username, password_hash FROM users WHERE email=? OR username=?
    DB-->>PHP: Dane użytkownika
    PHP->>PHP: Weryfikacja hasła (password_verify)
    alt Hasło poprawne
        PHP->>PHP: Zapisuje $_SESSION['user_id'] = id
        PHP-->>User: Przekierowanie na ankietę (/survey.php) lub Start (/index.php)
    else Błędny login lub hasło
        PHP-->>User: Komunikat: Nieprawidłowy login lub hasło
    end

    Note over User,ML: 3. DODANIE LUB AKTUALIZACJA OCENY (FR-04)
    User->>PHP: POST /rate_movie.php (movie_id, rating np. 7.4)
    alt Gość (brak $_SESSION['user_id'])
        PHP-->>User: Blokada i przekierowanie na /login.php
    else Zalogowany użytkownik
        PHP->>PHP: Walidacja skali 1.0 - 10.0 (krok 0.1)
        PHP->>DB: INSERT INTO ratings (...) ON DUPLICATE KEY UPDATE rating = VALUES(rating)
        Note right of DB: Nowy film -> dodaje ocenę. Oceniany wcześniej -> aktualizuje ją.
        DB-->>PHP: Zapisano / Zaktualizowano
        PHP-->>User: Potwierdzenie nowej oceny w interfejsie
        PHP--)ML: POST http://127.0.0.1:8001/ml/users/{id}/recompute
    end
```

### Najważniejsze zasady tego przepływu:
1. **Przeglądarka nigdy nie łączy się z bazą bezpośrednio** — zawsze wysyła formularz (lub zapytanie `fetch`) do pliku `.php`.
2. **Dodawanie nowej oceny i edycja starej obsługiwane są jednym plikiem (`rate_movie.php`) i jednym zapytaniem SQL** (`INSERT ... ON DUPLICATE KEY UPDATE`), dzięki ograniczeniu `UNIQUE (user_id, movie_id)` w tabeli `ratings`.
3. **Niezależność od Pythona w Sprincie 1:** w pierwszym sprincie działa wyłącznie ścieżka `Przeglądarka -> PHP -> MariaDB`. Sygnał do Pythona dopniemy w Sprincie 2 z krótkim timeoutem, aby awaria/restart mikroserwisu ML nigdy nie blokował zapisu oceny.

---

## 4. Struktura bazy danych (`moviematch`)

Wszystkie tabele działają na silniku **`InnoDB`** z kodowaniem **`utf8mb4_unicode_ci`**.

### 4.1. Diagram relacji (14 tabel rdzeniowych — pełny `schema.sql` zawiera 19 tabel z migracjami `005` i `006`)

```mermaid
erDiagram
    USERS {
        int id PK
        varchar username UK
        varchar email UK
        varchar password_hash
        tinyint is_active
        int rated_movies_count
        timestamp created_at
        timestamp updated_at
    }

    MOVIES {
        int id PK
        int tmdb_id UK
        varchar title
        text overview
        int release_year
        smallint runtime
        varchar poster_path
        float vote_average
        int vote_count
        decimal weighted_rating
        varchar original_language
        varchar director
    }

    RATINGS {
        int id PK
        int user_id FK
        int movie_id FK
        decimal rating
        timestamp created_at
        timestamp updated_at
    }

    GENRES {
        int id PK
        int tmdb_genre_id UK
        varchar name
    }

    MOVIE_GENRES {
        int movie_id PK
        int genre_id PK
    }

    ACTORS {
        int id PK
        int tmdb_person_id UK
        varchar name
    }

    MOVIE_ACTORS {
        int movie_id PK
        int actor_id PK
        tinyint cast_order
    }

    KEYWORDS {
        int id PK
        int tmdb_keyword_id UK
        varchar name
    }

    MOVIE_KEYWORDS {
        int movie_tmdb_id PK
        int keyword_id PK
    }

    USER_ONBOARDING_SURVEYS {
        int id PK
        int user_id UK
        tinyint is_completed
        datetime completed_at
    }

    USER_ONBOARDING_GENRES {
        int id PK
        int survey_id FK
        int user_id FK
        int genre_id FK
    }

    USER_ONBOARDING_MOVIE_RESPONSES {
        int id PK
        int survey_id FK
        int user_id FK
        int movie_id FK
        tinyint seen
        tinyint liked
    }

    USER_REJECTED_MOVIES {
        int user_id PK
        int movie_id PK
        timestamp rejected_at
    }

    USER_VECTORS {
        int user_id PK
        mediumblob vector
        smallint vector_dim
        timestamp updated_at
    }

    USERS ||--o{ RATINGS : "wystawia"
    MOVIES ||--o{ RATINGS : "otrzymuje"
    MOVIES ||--o{ MOVIE_GENRES : "ma"
    GENRES ||--o{ MOVIE_GENRES : "nalezy"
    MOVIES ||--o{ MOVIE_ACTORS : "wystepuje"
    ACTORS ||--o{ MOVIE_ACTORS : "gra"
    MOVIES ||--o{ MOVIE_KEYWORDS : "opisany przez tmdb_id"
    KEYWORDS ||--o{ MOVIE_KEYWORDS : "nalezy"
    USERS ||--o| USER_ONBOARDING_SURVEYS : "wypelnia"
    USER_ONBOARDING_SURVEYS ||--o{ USER_ONBOARDING_GENRES : "zawiera"
    GENRES ||--o{ USER_ONBOARDING_GENRES : "wybrany"
    USER_ONBOARDING_SURVEYS ||--o{ USER_ONBOARDING_MOVIE_RESPONSES : "zawiera"
    MOVIES ||--o{ USER_ONBOARDING_MOVIE_RESPONSES : "oceniony w ankiecie"
    USERS ||--o{ USER_REJECTED_MOVIES : "odrzuca"
    MOVIES ||--o{ USER_REJECTED_MOVIES : "odrzucony"
    USERS ||--o| USER_VECTORS : "ma wektor ML"
```

### 4.2. Ważne detale techniczne bazy
* **`ratings`**:
  * `rating DECIMAL(3,1)` + `CHECK (rating >= 1.0 AND rating <= 10.0)` — baza sama pilnuje skali `1.0–10.0`.
  * `UNIQUE KEY uq_user_movie (user_id, movie_id)` — gwarancja **jednej oceny na film per użytkownik**.
  * `ON DELETE CASCADE` — usunięcie użytkownika z `users` automatycznie czyści jego oceny.
* **`actors` i `movie_actors`**:
  * Znormalizowane tabele obsady (do 5 głównych aktorów na film z zachowaniem kolejności `cast_order`), połączone po **`movies.id`**.
* **Uwaga przy `JOIN`-ach do `movie_keywords`:**
  * `movie_genres`, `movie_actors` i `ratings` łączą się z `movies` przez **`movies.id`**,
  * natomiast `movie_keywords` łączy się z `movies` przez **`movies.tmdb_id`** (`movie_keywords.movie_tmdb_id = movies.tmdb_id`).
* **Indeksy wyszukiwania:** kolumna `movies.title` posiada indeks (`idx_movies_title`) przyspieszający wyszukiwanie po tytule.

### 4.3. Rozszerzenia bazy w kolejnych sprintach (Plan 3-sprintowy)
| Sprint | Zmiany w MariaDB | Powiązane wymaganie |
| :--- | :--- | :--- |
| **Sprint 2** *(migracje `004`, `005` — aktywne)* | `users.rated_movies_count` (+ triggery na `ratings`), `user_onboarding_surveys`, `user_onboarding_genres`, `user_onboarding_movie_responses`, `user_rejected_movies`, `user_vectors`, `watch_providers`, `movie_watch_providers` *(+ migracja `006`: pomocnicze tabele `daily_game_*` — łącznie **19 tabel** w `schema.sql`)* | FR-01, FR-08, FR-09, FR-11, NFR (Algorytm ML) |
| **Sprint 3** | Tabele warstwy PHP grup: `watch_groups` (`invite_code`, `is_temporary`, `last_activity_at`, `current_movie_id`), `group_members`, `group_rejected_movies`, `users.deleted_at` + zadanie `cron` (backupy, grupy 6h, konta 24h). **Silnik ML (`POST /ml/groups/recommend`) jest bezstanowy i nie wymaga nowych tabel.** | FR-06, FR-07, FR-10, FR-13, NFR (Prywatność, Niezawodność) |
| **Wersja 1.2** *(opcjonalnie)* | `users.friend_code`, tabela `friendships` | FR-05 |

---

## 5. Szczegółowy plan działania — Sprint 1

### Zadanie 0: Setup repozytorium i bazy kodu (Start sprintu)
* [x] Utworzenie pliku `.gitignore` (wykluczenie `.env`, `.venv/`, `__pycache__/`, `vendor/`, `node_modules/`, `tools/`).
* [x] Przygotowanie makiet UI (`docs/atlas_moviematch/`) oraz pierwszego szkicu strony głównej w `app/` (HTML5 + Tailwind CSS v4 CLI + Vanilla JS; szczegóły w [HOMEPAGE.md](HOMEPAGE.md)).
* [x] Utworzenie szablonu `.env.example` (bez prawdziwych haseł) oraz lokalnego `.env` z danymi do MariaDB.
* [x] Przygotowanie wspólnego pliku połączenia z bazą `app/config/db.php` (używającego `PDO` z trybem wyjątków i `utf8mb4`).
* [x] Wydzielenie wspólnego układu strony (*header* + nawigacja *mobile-first* z `app/css/output.css`) do szablonów PHP w `app/templates/` oraz dopisanie `@source "../*.php";` i `@source "../templates";` w `app/css/input.css`.

### Zadanie 1: Rejestracja konta (FR-02)
* [x] Widok i formularz `register.php`: pola `username`, `email`, `password` (+ powtórzenie hasła).
* [x] Walidacja po stronie PHP: poprawność formatu e-maila (`filter_var($email, FILTER_VALIDATE_EMAIL)`), minimalna długość hasła, brak pustych pól.
* [x] Sprawdzenie w `users`, czy `email` lub `username` już istnieją — jeśli tak, wyświetlenie czytelnego błędu.
* [x] Zahaszowanie hasła przez `password_hash($password, PASSWORD_DEFAULT)` i zapis do `users`.
* [x] Komunikat potwierdzający i przekierowanie do `login.php`.

### Zadanie 2: Logowanie i wylogowanie (FR-03)
* [x] Widok i formularz `login.php`: jedno pole **„E-mail lub nazwa użytkownika”** oraz pole **„Hasło”**.
* [x] Wyszukanie konta (`WHERE email = ? OR username = ?`) i weryfikacja hasła przez `password_verify()`.
* [x] Przy błędnych danych: blokada dostępu i ogólny komunikat *„Nieprawidłowy login lub hasło”*.
* [x] Po sukcesie: `session_regenerate_id(true)`, zapisanie `$_SESSION['user_id']` i `$_SESSION['username']`, przekierowanie na ankietę (`survey.php`) przy pierwszym logowaniu lub na stronę główną (`index.php`).
* [x] Akcja `logout.php` czyszcząca sesję i przekierowująca na stronę logowania.

### Zadanie 3: Katalog filmów i Ocenianie (FR-04)
* [x] Widok `movies.php`:
  * Paginowana lista filmów (np. 20 filmów na stronę), domyślnie sortowana po `vote_count DESC` (popularne filmy na górze).
  * Pasek wyszukiwania po tytule (`WHERE title LIKE ?`).
  * Wyświetlanie plakatów z TMDB: `https://image.tmdb.org/t/p/w500` + `poster_path` (z obrazkiem zastępczym, gdy `poster_path` jest `NULL`).
  * Dla zalogowanego użytkownika: dołączenie jego aktualnej oceny (`LEFT JOIN ratings r ON r.movie_id = m.id AND r.user_id = ?`), aby widział, co już ocenił.
* [x] Obsługa oceniania (`rate_movie.php`):
  * Jeśli brak `$_SESSION['user_id']` (Gość) → blokada i przekierowanie na `login.php`.
  * Walidacja oceny w PHP: zakres `1.0–10.0`, zaokrąglenie do 1 miejsca po przecinku (`round($rating, 1)`).
  * Zapis/edycja jednym zapytaniem:
    ```sql
    INSERT INTO ratings (user_id, movie_id, rating)
    VALUES (?, ?, ?)
    ON DUPLICATE KEY UPDATE rating = VALUES(rating);
    ```
* [x] Kontrolka oceniania w interfejsie (*mobile-first*): suwak `<input type="range" min="1" max="10" step="0.1">` zsynchronizowany z polem liczbowym / podglądem wartości (np. `7.4`).

### Zadanie równoległe (ML — Sprint 2 i 3)
* [x] Utworzenie i wdrożenie mikroserwisu `ml-service/` (Python 3.11 + FastAPI + `numpy`, instrukcja użycia w [ML_API.md](ML_API.md)).
* [x] Skrypt offline `ml-service/build_embeddings.py` generujący hybrydowe wektory **403D** dla wszystkich ~8 243 filmów (`overview`, `director`, `release_year`, `actors`, `genres`, `keywords`).
* [x] Bezstanowy silnik rekomendacji grupowych `POST /ml/groups/recommend` (*Blended Average + Least Misery*, tryby `smart`/`any`/`all`, CLI porównawcze `show_group_recommendations.py`).

---

## 6. Struktura plików w repozytorium

```text
MovieMatch/
├── docs/
│   ├── PLAN_DZIALANIA.md        # Ten dokument (architektura i plan 3 sprintów)
│   ├── SPRINT_2_SPEC.md         # Zrealizowany kontrakt zadań Sprintu 2 (Jira + API + ML)
│   ├── ML_API.md                # Jak korzystać z mikroserwisu ML (indywidualny + grupowy)
│   ├── SPRINT_1_RAPORT.md       # Raport z realizacji Sprintu 1 (Lab 8)
│   ├── GIT_TUTORIAL.md          # Poradnik Git i GitHub dla zespołu (Desktop + Terminal)
│   ├── HOMEPAGE.md / LOGIN.md / REGISTRATION.md / MOVIE_RATING.md
│   ├── ONBOARDING_SURVEY.md / GENRE_FILTER.md / MOVIE_RANKING.md / PERSONAL_RECOMMENDATIONS.md
│   └── atlas_moviematch/        # Zaakceptowane makiety referencyjne UI (PNG)
├── database/
│   ├── schema.sql               # Kompletny schemat bazy (19 tabel + triggery)
│   ├── seed_sample.sql          # 30 przykładowych filmów + gatunki + obsada
│   └── migrations/              # Numerowane migracje SQL (002, 003, 004, 005, 006...)
├── scripts/                     # Skrypty synchronizacji danych z TMDB (Python / PHP)
├── app/                         # Aplikacja główna (Frontend + PHP)
│   ├── assets/                  # Font Inter, lokalne grafiki
│   ├── css/
│   │   ├── input.css            # Źródło Tailwind CSS v4 (tokeny motywu, komponenty)
│   │   └── output.css           # Skompilowany arkusz CSS (trzymany w Gicie)
│   ├── js/                      # Skrypty interakcji (home-php.js, account-php.js, survey.js, ranking.js, ocenianie, katalog)
│   ├── config/
│   │   ├── db.php               # Połączenie PDO z MariaDB (czyta z .env)
│   │   ├── auth.php             # Sesje, CSRF, require_login(), e()
│   │   ├── movies_repository.php# Zapytania katalogu, filtrów, ankiety, konta i ocen
│   │   └── ml_client.php        # Klient cURL/stream -> ML z timeoutem 2s i fail-safe
│   ├── templates/               # Wspólne szablony header/footer/auth/icons
│   ├── api/                     # recommendation.php, reject_movie.php (JSON)
│   ├── index.php                # Ekran główny (Top 4 polecane + najpopularniejsze)
│   ├── recommendations.php      # FR-11: Pełna rozwijana lista rekomendacji indywidualnych
│   ├── register.php             # FR-02: Rejestracja
│   ├── login.php / logout.php   # FR-03: Logowanie (z przekierowaniem do survey.php) i wylogowanie
│   ├── survey.php               # FR-01: Początkowa ankieta gatunków i filmów
│   ├── movies.php / movie.php   # FR-04 + FR-09: Katalog, wyszukiwarka, filtry gatunków i szczegóły
│   ├── rate_movie.php           # FR-04: Dodanie i edycja oceny
│   ├── ranking.php / delete_rating.php # FR-08: Ranking własnych ocen + usuwanie
│   └── account.php              # Ustawienia konta i usuwanie konta
├── ml-service/                  # Mikroserwis ML w Pythonie / FastAPI (indywidualny + grupowy)
├── AGENTS.md                    # Twardy kontrakt i instrukcje dla agentów AI zespołu
├── .env.example                 # Szablon zmiennych środowiskowych (bez haseł!)
└── .gitignore
```

---

## 7. Roadmapa 3 sprintów (Wersja 1.0)

| Sprint | Główny cel | Zakres funkcjonalny i techniczny |
| :--- | :--- | :--- |
| **Sprint 1** *(ukończony)* | **Fundamenty, Autoryzacja i Ocenianie** | • **FR-02** Rejestracja konta (walidacja, unikalność, hashowanie haseł)<br>• **FR-03** Logowanie (e-mail lub nazwa użytkownika) i wylogowanie<br>• **FR-04** Katalog/wyszukiwarka filmów + wystawianie i edycja ocen (`1.0–10.0` z krokiem `0.1`)<br>• Responsywny layout *mobile-first*, `database/schema.sql`, `seed_sample.sql`, raport Lab 8 |
| **Sprint 2** *(ukończony)* | **Silnik ML, Ankieta, Filtry, Ranking i Rekomendacje Indywidualne** | • Mikroserwis **ML (`ml-service/` — FastAPI + `numpy`)** i migracja `004` (`user_onboarding_*`, `user_rejected_movies`, `user_vectors`)<br>• **SCRUM-19 (FR-01)** Początkowa ankieta ulubionych gatunków (`survey.php`, min. 3 gatunki + po 5 najpopularniejszych filmów na gatunek)<br>• **SCRUM-21 (FR-09)** Filtrowanie katalogu filmów po gatunkach + filtr „Tylko nieocenione” (`movies.php`, `index.php`)<br>• **SCRUM-14 (FR-08)** Widok rankingu ocenionych filmów użytkownika (`ranking.php` — sortowanie po ocenie/dacie, edycja i usuwanie ocen)<br>• **SCRUM-15 (FR-11)** Dobieranie indywidualne filmu (`index.php` Top 4 + `recommendations.php` do 48 pozycji + `ml_client.php`)<br>• Dodatkowo: `account.php` oraz migracja `005` (`watch_providers`) |
| **Sprint 3** *(aktualny)* | **Sesje Grupowe, Wymagania NFR i Finalizacja v1.0** | • **Gotowe w ML:** bezstanowy silnik rekomendacji grupowych **`POST /ml/groups/recommend`** (*Blended Average + Least Misery*, tryby `smart`/`any`/`all`, ~10 ms dla 10 osób — [ML_API.md](ML_API.md))<br>• **FR-07** Tworzenie grupy (stała lub tymczasowa z automatycznym usuwaniem po 6h nieaktywności)<br>• **FR-06** Dołączanie do grupy linkiem jednym kliknięciem<br>• **FR-13** Zarządzanie grupą przez administratora (usuwanie członków, zmiana nazwy, usuwanie grupy)<br>• **FR-10** Dobieranie grupowe filmu w PHP/UI + synchronizacja widoku w pokoju (polling JS co 1–2s)<br>• **NFR:** szyfrowanie **HTTPS** (Caddy/Nginx + Let's Encrypt), automatyczny codzienny backup bazy (`cron` + `mysqldump`), usuwanie konta z **24h czasem na cofnięcie**, testy mobile-first i wydajności (`< 3s` przy 10 użytkownikach) |

W aplikacji PHP działa już podstrona [`app/account.php`](../app/account.php) (podgląd konta i natychmiastowe usunięcie z potwierdzeniem hasłem). Wersja z 24-godzinnym oknem cofnięcia usunięcia (kolumna `users.deleted_at` + zadanie `cron`) jest pokazana w prototypie [ustawień konta](../app/pages/account.html) i pozostaje w zakresie NFR Sprintu 3.

* **Opcjonalnie (Wersja 1.2 — *Could Have*, jeśli zostanie czas w Sprincie 3):**
  * **FR-05:** Dodawanie znajomych (wyszukiwanie po nazwie użytkownika lub kodzie znajomego).
* **Poza zakresem (*Won't Have*):**
  * **FR-12:** Koło fortuny — odrzucone z zakresu projektu.

---

## 8. Checklista ukończenia Sprintu 1 (Definition of Done)

- [x] Rejestracja waliduje format e-maila i blokuje duplikaty (`email` oraz `username`).
- [x] Wszystkie hasła w tabeli `users` są zahaszowane (`password_hash`).
- [x] Logowanie działa zarówno przez e-mail, jak i przez nazwę użytkownika.
- [x] Gość (niezalogowany) może przeglądać filmy, ale przy próbie oceny zostaje przekierowany na `login.php`.
- [x] Zalogowany użytkownik może wystawić ocenę w skali `1.0–10.0` (np. `7.4`) i później ją edytować — w tabeli `ratings` istnieje zawsze maksymalnie 1 rekord dla pary `(user_id, movie_id)`.
- [x] Widoki są w pełni czytelne i wygodne na ekranie telefonu (*mobile-first*).
- [x] Brak haseł w repozytorium Git (wszystko w `.env`).
- [ ] Publiczne wdrożenie aplikacji WWW z HTTPS na serwerze projektowym *(baza MariaDB i mikroserwis ML już tam działają, aplikacja WWW działa testowo; szyfrowanie HTTPS i cron backupy zgodnie z planem w Sprincie 3)*.

---

## 9. Żelazne zasady dla zespołu (Ściągawka)

1. **Zero haseł w Gicie i czysty `app/`** — hasło do MariaDB trzymamy wyłącznie w lokalnym pliku `.env` w katalogu głównym (poziom wyżej niż publiczny katalog `app/`).
2. **Zawsze `PDO` + Prepared Statements (`?` / `:param`)** — nigdy nie wklejamy danych z `$_POST` / `$_GET` bezpośrednio w zapytanie SQL (ochrona przed *SQL Injection*).
3. **Zawsze escapujemy dane przy wypisywaniu w HTML** — używamy `htmlspecialchars($tekst, ENT_QUOTES, 'UTF-8')` (ochrona przed *XSS*).
4. **Style w Tailwind CSS v4** — edytujemy tylko `app/css/input.css` i klasy w HTML/PHP, a potem przebudowujemy `app/css/output.css` przez CLI (nigdy nie edytujemy `output.css` ręcznie).
5. **Praca na gałęziach (Git) i z AI agentami** — nie wrzucamy niedokończonego kodu prosto na `main` (poradnik w [GIT_TUTORIAL.md](GIT_TUTORIAL.md)). Jeśli pracujesz z agentem AI, wskaż mu plik [`AGENTS.md`](../AGENTS.md) w katalogu głównym repo.
6. **Lokalne połączenie z bazą i mikroserwisem ML na serwerze (jedną komendą):**
   ```bash
   ssh -L 3307:127.0.0.1:3306 -L 8001:127.0.0.1:8001 <TWOJ_LOGIN>@<ADRES_SERWERA> -N
   ```
   *(Zamiast `<TWOJ_LOGIN>@<ADRES_SERWERA>` można użyć własnego aliasu z `~/.ssh/config`, a przy niestandardowym porcie dopisać `-p <PORT>`.)* Po odpaleniu tunelu baza MariaDB jest dostępna lokalnie pod `127.0.0.1:3307`, a mikroserwis ML pod `http://127.0.0.1:8001` (instrukcja użycia w [ML_API.md](ML_API.md)).
