# MovieMatch — Plan działania i architektura projektu

> Dokument techniczny i architektoniczny zespołu projektowego (aktualizowany iteracyjnie wraz z kolejnymi sprintami).
> Wersja: **3.0 (Stan stabilny — Sprint 1, 2 i 3 zaimplementowane)** · Zobacz także: [GROUPS_AND_FRIENDS.md](GROUPS_AND_FRIENDS.md), [ACCOUNT_AND_EXTRAS.md](ACCOUNT_AND_EXTRAS.md), [ML_API.md](ML_API.md).

---

## 1. Cel projektu

**MovieMatch** to responsywna aplikacja webowa (*mobile-first*) służąca do oceniania i recenzowania filmów (`1,0–10,0`, krok `0,1`) oraz rekomendowania tytułów **indywidualnie** i **w grupie znajomych** na podstawie algorytmu uczenia maszynowego (hybrydowe wektory filmów 403D i wektory preferencji użytkowników).

**Status sprintów:**
- **Sprint 1 (ukończony — zob. [SPRINT_1_RAPORT.md](SPRINT_1_RAPORT.md)):** rejestracja (**FR-02**), logowanie/wylogowanie (**FR-03**), katalog ~8 243 filmów TMDB + ocenianie `1,0–10,0` krok `0,1` (**FR-04**).
- **Sprint 2 (ukończony — zob. [SPRINT_2_SPEC.md](SPRINT_2_SPEC.md)):** początkowa ankieta preferencji (**FR-01**), filtrowanie katalogu po gatunkach i „Tylko nieocenione” (**FR-09**), ranking ocen (**FR-08**), rekomendacje indywidualne oparte o mikroserwis ML (**FR-11**), dostawcy streamingu (`watch_providers`) oraz minigra **„Film dnia”**.
- **Sprint 3 (zaimplementowany — zob. [GROUPS_AND_FRIENDS.md](GROUPS_AND_FRIENDS.md) i [ACCOUNT_AND_EXTRAS.md](ACCOUNT_AND_EXTRAS.md)):**
  1. Grupy stałe i tymczasowe lobby z wygasaniem po 6h nieaktywności (**FR-07**),
  2. Dołączanie do grupy kodem lub linkiem 1-kliknięciem (**FR-06**),
  3. Zarządzanie grupą przez administratora, prośby członków i zaproszenia wymagające potwierdzenia (**FR-13**),
  4. Dobieranie grupowe **5 filmów naraz w formie listy z plakatami** + synchronizacja na żywo przez polling (**FR-10**),
  5. Znajomi (**FR-05**) oraz **system powiadomień** w nagłówku i nawigacji,
  6. Weryfikacja adresu e-mail kodem `XXXX-XXXX`, reset hasła, tekstowe recenzje (`my_reviews.php`), 5-stopniowa skala opinii w ankiecie startowej oraz wymuszanie ukończenia ankiety między sesjami.

---

## 2. Stos technologiczny (Tech Stack)

| Warstwa | Technologia | Rola w projekcie |
| :--- | :--- | :--- |
| **Frontend (Widoki)** | **HTML5 + Tailwind CSS v4 (Standalone CLI) + lekki JS (`fetch`)** | Interfejs *mobile-first* bez ciężkich frameworków SPA. Style kompilujemy z `app/css/input.css` do `app/css/output.css` (trzymany w Gicie). JS obsługuje interakcje, suwak ocen, polling pokoju grupowego i centrum powiadomień. |
| **Backend główny** | **PHP 8.2+** (`PDO`, `$_SESSION`, `password_hash`) | Sesje, weryfikacja e-mail, wymuszanie ankiety, CSRF, katalog filmów, oceny/recenzje, znajomi, grupy, powiadomienia i pośrednictwo do ML. |
| **Baza danych** | **MariaDB** (`InnoDB`, `utf8mb4_unicode_ci`) | 31 tabel obejmuje katalog, VOD, konta i profile, recenzje, listy do obejrzenia, ankiety, wektory ML, znajomych, grupy i dwa tryby gry dziennej. |
| **Mikroserwis ML** | **Python 3.11 + FastAPI + `numpy`** *(offline: `sentence-transformers`)* | Generowanie macierzy 403D (offline), przeliczanie wektorów użytkowników, rekomendacje indywidualne i grupowe (*Blended Average + Least Misery*) oraz silnik gry „Film dnia”. |
| **Serwer i Infrastruktura** | **Debian 12 (serwer projektowy) + Caddy/Nginx + `systemd` + Cron** | Hostowanie aplikacji, usługa `moviematch-ml` (`127.0.0.1:8001`), HTTPS, backupy bazy (`mysqldump`) i zadania porządkowe. |

### Dlaczego taki podział?
* **Przeglądarka nigdy nie łączy się bezpośrednio z MariaDB ani z mikroserwisem ML** — cała komunikacja idzie przez PHP (`Przeglądarka → PHP → MariaDB / ML`).
* **Python (FastAPI)** działa wyłącznie lokalnie na serwerze (`http://127.0.0.1:8001`). Wywołania z PHP (`app/config/ml_client.php`) mają krótki timeout (1 s połączenie / 2 s odpowiedź) i tryb *fail-safe* — awaria ML nie blokuje zapisów, a rekomendacje przełączają się na fallback SQL.

---

## 3. Architektura i przepływ danych

### 3.1. Ogólny schemat systemu

```mermaid
flowchart LR
    subgraph Browser["1. Przeglądarka (Telefon / Komputer)"]
        UI_AUTH["Rejestracja / Weryfikacja / Logowanie / Ankieta"]
        UI_CAT["Katalog, Filtry, Oceny i Recenzje"]
        UI_GRP["Grupy, Lobby (Top 5), Znajomi, Powiadomienia"]
        UI_GAME["Film dnia (Gra kontekstowa)"]
    end

    subgraph PHP["2. Aplikacja główna (PHP 8.2)"]
        P_AUTH["auth.php, register/verify/login/survey"]
        P_MOV["movies.php, movie.php, rate_movie.php, my_reviews.php"]
        P_SOC["groups.php, group.php, friends.php, api/notifications.php"]
        P_API["api/recommendation.php, api/group_match.php, api/daily_game.php"]
    end

    subgraph DB["3. Baza danych (MariaDB — 31 tabel)"]
        T_CORE[("users, movies, ratings, genres, actors, keywords, watch_providers")]
        T_ML[("user_onboarding_*, user_rejected_movies, user_vectors")]
        T_SOC[("friendships, watch_groups, group_members, group_invitations, group_member_requests, group_rejected_movies")]
        T_GAME[("daily_game_puzzles, daily_game_plays, daily_game_guesses")]
    end

    ML["4. Mikroserwis ML (Python FastAPI :8001)"]

    UI_AUTH --> P_AUTH
    UI_CAT --> P_MOV
    UI_GRP --> P_SOC
    UI_GAME --> P_API

    P_AUTH --> T_CORE
    P_AUTH --> T_ML
    P_MOV --> T_CORE
    P_SOC --> T_SOC
    P_API --> T_CORE
    P_API --> T_SOC
    P_API --> T_GAME

    P_AUTH -. "POST /ml/users/{id}/recompute" .-> ML
    P_MOV -. "POST /ml/users/{id}/recompute" .-> ML
    P_API -. "GET /ml/users/{id}/recommend | POST /ml/groups/recommend | /ml/game/*" .-> ML
    ML -. "Odczyt ocen/ankiet + zapis wektorów" .-> T_ML
```

### 3.2. Przepływ konta: Rejestracja → Weryfikacja e-mail → Ankieta → Aplikacja

```mermaid
sequenceDiagram
    actor User as Przeglądarka
    participant PHP as Backend (PHP)
    participant DB as MariaDB
    participant ML as Mikroserwis ML

    User->>PHP: POST /register.php (email, username, password)
    PHP->>DB: INSERT INTO users + kod weryfikacyjny XXXX-XXXX
    PHP-->>User: Przekierowanie na /verify_email.php

    User->>PHP: POST /verify_email.php (kod XXXX-XXXX)
    PHP->>DB: UPDATE users SET email_verified_at = NOW()
    PHP->>PHP: login_user() + session_regenerate_id(true)
    PHP-->>User: Przekierowanie na /survey.php

    Note over User,PHP: Zamknięcie przeglądarki lub wejście na inną stronę<br/>ponownie kieruje na /survey.php aż do ukończenia ankiety.

    User->>PHP: POST /survey.php (min. 3 gatunki + opcjonalne opinie -2..+2)
    PHP->>DB: Transakcja: user_onboarding_surveys + genres + movie_responses
    PHP--)ML: POST /ml/users/{id}/recompute (timeout 2s, fail-safe)
    PHP-->>User: Przekierowanie na /index.php (lub zapisany cel)
```

---

## 4. Struktura bazy danych (`moviematch`)

Wszystkie tabele działają na silniku **`InnoDB`** z kodowaniem **`utf8mb4_unicode_ci`**. Pełny aktualny schemat zawiera plik [`database/schema.sql`](../database/schema.sql) (**31 tabel** + 3 triggery utrzymujące `users.rated_movies_count`).

### 4.1. Przegląd grup tabel (31 tabel)

| Moduł | Tabele | Opis |
| :--- | :--- | :--- |
| **Katalog filmów i metadane (9)** | `movies`, `genres`, `movie_genres`, `actors`, `movie_actors`, `keywords`, `movie_keywords`, `watch_providers`, `movie_watch_providers` | ~8 243 filmy z TMDB, gatunki, znormalizowana obsada, słowa kluczowe (łączone po `tmdb_id`) oraz dostępność VOD (`flatrate`, `rent`, `buy`). |
| **Użytkownicy, bezpieczeństwo i oceny (3)** | `users`, `password_reset_tokens`, `ratings` | Konta z weryfikacją e-mail (`email_verified_at`, hashe kodu `XXXX-XXXX`), tokeny resetu hasła, oceny `1.0–10.0` z opcjonalną treścią recenzji (`review_text`). |
| **Profile i listy do obejrzenia (2)** | `user_profiles`, `user_watchlist` | Dane profilowe i filmy zapisane przez użytkownika. |
| **Onboarding i silnik ML (5)** | `user_onboarding_surveys`, `user_onboarding_genres`, `user_onboarding_movie_responses`, `user_rejected_movies`, `user_vectors` | Stan ankiety startowej, wybrane gatunki, odpowiedzi na filmy ze skalą `reaction_score` (`-2..+2`), odrzucone rekomendacje indywidualne i cache wektorów 403D (`MEDIUMBLOB`). |
| **Znajomi i grupy / lobby (6)** | `friendships`, `watch_groups`, `group_members`, `group_member_requests`, `group_invitations`, `group_rejected_movies` | Relacje znajomości, grupy stałe i lobby tymczasowe (z `current_movies_json` dla 5 proponowanych filmów i `state_version` dla pollingu), role `admin`/`member`, prośby członków, zaproszenia wymagające akceptacji i grupowe odrzucenia. |
| **Gra dzienna „Film dnia” (3)** | `daily_game_puzzles`, `daily_game_plays`, `daily_game_guesses` | Codziennie losowane hasło dnia, sesje rozgrywki użytkowników/gości oraz historia strzałów i podpowiedzi. |
| **Tryb „Atrybuty” (3)** | `daily_loldle_puzzles`, `daily_loldle_plays`, `daily_loldle_guesses` | Zagadki, rozgrywki i próby odgadnięcia filmu po cechach. |

### 4.2. Diagram relacji kluczowych modułów (ERD)

```mermaid
erDiagram
    USERS {
        int id PK
        varchar username UK
        varchar email UK
        varchar password_hash
        tinyint is_active
        datetime email_verified_at
        int rated_movies_count
    }

    MOVIES {
        int id PK
        int tmdb_id UK
        varchar title
        int release_year
        smallint runtime
        varchar poster_path
        decimal weighted_rating
        varchar director
    }

    RATINGS {
        int id PK
        int user_id FK
        int movie_id FK
        decimal rating
        text review_text
    }

    USER_ONBOARDING_SURVEYS {
        int id PK
        int user_id UK
        tinyint is_completed
        datetime completed_at
    }

    USER_ONBOARDING_MOVIE_RESPONSES {
        int id PK
        int survey_id FK
        int user_id FK
        int movie_id FK
        tinyint seen
        tinyint liked
        tinyint reaction_score
    }

    USER_VECTORS {
        int user_id PK
        mediumblob vector
        smallint vector_dim
    }

    FRIENDSHIPS {
        int id PK
        int user_low_id FK
        int user_high_id FK
        int requester_id FK
        int addressee_id FK
        enum status
    }

    WATCH_GROUPS {
        int id PK
        varchar name
        varchar invite_code UK
        tinyint is_temporary
        int created_by FK
        int current_movie_id FK
        longtext current_movies_json
        int state_version
        timestamp last_activity_at
    }

    GROUP_MEMBERS {
        int group_id PK
        int user_id PK
        enum role
    }

    GROUP_INVITATIONS {
        int id PK
        int group_id FK
        int invited_user_id FK
        int invited_by_user_id FK
        enum status
    }

    GROUP_MEMBER_REQUESTS {
        int id PK
        int group_id FK
        int requested_by_user_id FK
        int target_user_id FK
        enum status
    }

    GROUP_REJECTED_MOVIES {
        int group_id PK
        int movie_id PK
        int rejected_by_user_id FK
    }

    USERS ||--o{ RATINGS : "wystawia"
    MOVIES ||--o{ RATINGS : "otrzymuje"
    USERS ||--o| USER_ONBOARDING_SURVEYS : "wypelnia"
    USER_ONBOARDING_SURVEYS ||--o{ USER_ONBOARDING_MOVIE_RESPONSES : "zawiera"
    MOVIES ||--o{ USER_ONBOARDING_MOVIE_RESPONSES : "oceniony w ankiecie"
    USERS ||--o| USER_VECTORS : "ma wektor ML"
    USERS ||--o{ FRIENDSHIPS : "relacja znajomych"
    USERS ||--o{ WATCH_GROUPS : "tworzy"
    WATCH_GROUPS ||--o{ GROUP_MEMBERS : "uczestnicy"
    USERS ||--o{ GROUP_MEMBERS : "nalezy"
    WATCH_GROUPS ||--o{ GROUP_INVITATIONS : "zaproszenia"
    WATCH_GROUPS ||--o{ GROUP_MEMBER_REQUESTS : "prosby o dodanie"
    WATCH_GROUPS ||--o{ GROUP_REJECTED_MOVIES : "odrzucone w grupie"
```

### 4.3. Ważne detale techniczne i pułapki SQL
* **Pułapka `JOIN`-ów:**
  * `ratings`, `movie_genres`, `movie_actors`, `movie_watch_providers`, `user_onboarding_movie_responses`, `user_rejected_movies`, `group_rejected_movies` łączą się z `movies` przez **`movies.id`**.
  * `movie_keywords` łączy się z `movies` przez **`movies.tmdb_id`** (`movie_keywords.movie_tmdb_id = movies.tmdb_id`).
* **`ratings`:** `DECIMAL(3,1)` + `CHECK (rating >= 1.0 AND rating <= 10.0)` + `UNIQUE (user_id, movie_id)` + triggery `trg_ratings_after_insert/update/delete` aktualizujące `users.rated_movies_count`.
* **`friendships`:** znormalizowana para `(user_low_id, user_high_id)` z kluczem unikalnym gwarantuje brak duplikatów relacji w przeciwnych kierunkach.

### 4.4. Historia migracji SQL (`database/migrations/`)

| Migracja | Zakres zmian w MariaDB | Powiązane funkcje |
| :--- | :--- | :--- |
| `002_normalize_actors.sql` | Znormalizowane tabele `actors` i `movie_actors` (zamiast JSON w `movies.cast_members`) | FR-04, ML |
| `003_add_movie_runtime.sql` | Kolumna `movies.runtime` + indeks `idx_runtime` | FR-04 |
| `004_sprint2_ml_and_onboarding.sql` | `users.rated_movies_count` + triggery, `user_onboarding_*`, `user_rejected_movies`, `user_vectors` | FR-01, FR-08, FR-11 |
| `005_watch_providers.sql` | Tabele `watch_providers` i `movie_watch_providers` (dostępność VOD) | FR-04 (szczegóły filmu) |
| `006_daily_game.sql` | Tabele `daily_game_puzzles`, `daily_game_plays`, `daily_game_guesses` | Gra „Film dnia” |
| `007_friends_groups_lobby.sql` | Tabele `friendships`, `watch_groups`, `group_members`, `group_member_requests`, `group_rejected_movies` | FR-05, FR-06, FR-07, FR-10, FR-13 |
| `008_email_verification_reset_reviews.sql` | Kolumny weryfikacji e-mail w `users`, tabela `password_reset_tokens`, kolumna `ratings.review_text` | FR-02, FR-03, Moje recenzje |
| `009_group_invitations.sql` | Tabela `group_invitations` (zaproszenia do grup wymagające potwierdzenia użytkownika) | FR-07, FR-13, Powiadomienia |
| `010_survey_scale_and_group_list.sql` | `user_onboarding_movie_responses.reaction_score` (`-2..+2`) oraz `watch_groups.current_movies_json` (lista 5 filmów) | FR-01, FR-10 |
| `011_user_profiles.sql` | Tabela `user_profiles` | Profile użytkowników |
| `012_watchlist_and_daily_loldle.sql` | Tabele `user_watchlist` i `daily_loldle_*` | Lista do obejrzenia i gra „Atrybuty” |
| `013_bilingual_pl_en.sql` | Nazwy gatunków, tytuły i opisy filmów po polsku i angielsku | Katalog PL/EN |
| `014_security_and_consistency_fixes.sql` | Wersja sesji, własność grup, indeks czasu trwania i przeliczenie licznika ocen | Konto, grupy, katalog i oceny |

---

## 5. Struktura plików w repozytorium

```text
MovieMatch/
├── docs/
│   ├── PLAN_DZIALANIA.md             # Ten dokument (architektura, ERD, migracje, roadmapa)
│   ├── GROUPS_AND_FRIENDS.md         # Grupy, lobby, dobieranie 5 filmów, znajomi, powiadomienia
│   ├── ACCOUNT_AND_EXTRAS.md         # Weryfikacja e-mail, reset hasła, konto, recenzje, VOD, Film dnia
│   ├── ML_API.md                     # Poradnik mikroserwisu ML (indywidualne, grupowe, tunel SSH)
│   ├── SPRINT_2_SPEC.md              # Kontrakt zadań Sprintu 2 (Jira + API)
│   ├── SPRINT_1_RAPORT.md            # Raport ze Sprintu 1 (Lab 8)
│   ├── GIT_TUTORIAL.md               # Poradnik Git i GitHub dla zespołu
│   ├── HOMEPAGE.md / LOGIN.md / REGISTRATION.md / MOVIE_RATING.md
│   ├── ONBOARDING_SURVEY.md / GENRE_FILTER.md / MOVIE_RANKING.md / PERSONAL_RECOMMENDATIONS.md
│   └── atlas_moviematch/             # Makiety referencyjne UI (PNG)
├── database/
│   ├── schema.sql                    # Kompletny schemat bazy (31 tabel + triggery)
│   ├── seed_sample.sql               # 30 przykładowych filmów + gatunki + obsada
│   └── migrations/                   # Numerowane migracje SQL (002–014)
├── scripts/                          # Skrypty synchronizacji danych z TMDB (Python + PHP)
├── app/                              # Aplikacja główna (DocumentRoot serwera WWW)
│   ├── assets/                       # Font Inter (inter-variable.woff2), grafiki
│   ├── css/
│   │   ├── input.css                 # Źródło Tailwind CSS v4 (tokeny motywu, komponenty)
│   │   └── output.css                # Skompilowany arkusz CSS (trzymany w Gicie)
│   ├── js/                           # Skrypty UI (home-php, survey, group-room, groups, friends, notifications, daily-game, ...)
│   ├── config/
│   │   ├── db.php                    # Połączenie PDO z MariaDB (czyta z .env)
│   │   ├── auth.php                  # Sesje, CSRF, weryfikacja e-mail, wymuszanie ankiety, e()
│   │   ├── account_security.php      # Kody weryfikacyjne XXXX-XXXX i tokeny resetu hasła
│   │   ├── mailer.php                # Wysyłka e-mail (SMTP / mail / log + MAIL_DEV_PREVIEW)
│   │   ├── movies_repository.php     # Katalog, filtry, oceny/recenzje, ankieta, VOD
│   │   ├── ml_client.php             # Klient HTTP -> ML (timeout 2s, fail-safe)
│   │   ├── groups_repository.php     # Grupy, lobby 6h, zaproszenia, prośby, dobieranie Top 5
│   │   ├── social_repository.php     # Znajomi i wyszukiwanie użytkowników
│   │   ├── notifications_repository.php # Agregacja powiadomień (znajomi, grupy, prośby admina)
│   │   └── daily_game_repository.php # Logika gry „Film dnia”
│   ├── templates/                    # header.php (z dzwonkiem powiadomień), footer.php, auth_*, icons.php
│   ├── api/                          # JSON API: recommendation, reject_movie, group_actions, group_match, group_state, friends, notifications, daily_game
│   ├── index.php                     # Strona główna (Top 4 polecane, popularne, skrót grup)
│   ├── recommendations.php           # FR-11: Pełna lista rekomendacji indywidualnych
│   ├── movies.php / movie.php        # FR-04 + FR-09: Katalog, wyszukiwarka, filtry i szczegóły z VOD
│   ├── rate_movie.php / delete_rating.php # FR-04 + FR-08: Zapis/edycja i usuwanie ocen/recenzji
│   ├── ranking.php / my_reviews.php  # FR-08, przekierowanie i widok „Moje recenzje”
│   ├── survey.php                    # FR-01: Ankieta startowa (min. 3 gatunki + 5-stopniowe opinie)
│   ├── groups.php / group.php / group_manage.php / join_group.php # FR-06, FR-07, FR-10, FR-13
│   ├── friends.php                   # FR-05: Znajomi i zaproszenia
│   ├── gra.php                       # Codzienna gra kontekstowa „Film dnia”
│   └── register.php / verify_email.php / login.php / logout.php / forgot_password.php / reset_password.php / account.php
├── ml-service/                       # Mikroserwis ML w Pythonie / FastAPI (403D, rekomendacje + gra)
├── AGENTS.md                         # Kontrakt techniczny i zasady dla agentów AI / zespołu
├── .env.example                      # Szablon zmiennych środowiskowych (bez sekretów)
└── .gitignore
```

---

## 6. Roadmapa 3 sprintów i status realizacji

| Sprint | Główny cel | Zakres funkcjonalny i status |
| :--- | :--- | :--- |
| **Sprint 1** *(ukończony)* | **Fundamenty, Autoryzacja i Ocenianie** | • [x] **FR-02** Rejestracja konta<br>• [x] **FR-03** Logowanie (e-mail/login) i wylogowanie<br>• [x] **FR-04** Katalog/wyszukiwarka + ocenianie `1.0–10.0` (krok `0.1`)<br>• [x] Layout *mobile-first*, `schema.sql`, `seed_sample.sql`, raport Lab 8 |
| **Sprint 2** *(ukończony)* | **Silnik ML, Ankieta, Filtry, Ranking i Rekomendacje** | • [x] Mikroserwis ML (`ml-service/` — FastAPI + `numpy`, wektory 403D)<br>• [x] **FR-01** Ankieta początkowa (rozszerzona o 5-stopniową skalę i wymuszanie przez sesję)<br>• [x] **FR-09** Filtrowanie gatunków + „Tylko nieocenione”<br>• [x] **FR-08** Ranking ocen + widok „Moje recenzje”<br>• [x] **FR-11** Rekomendacje indywidualne (`index.php` + `recommendations.php`)<br>• [x] Bonus: platformy streamingowe (`watch_providers`) + gra **„Film dnia”** |
| **Sprint 3** *(zaimplementowany — finalizacja wdrożenia)* | **Sesje Grupowe, Znajomi, Powiadomienia, Bezpieczeństwo i NFR** | • [x] **FR-07** Grupy stałe i tymczasowe lobby (6h TTL) z wyraźnym wyborem typu pokoju<br>• [x] **FR-06** Dołączanie kodem lub linkiem 1-kliknięciem (`join_group.php`)<br>• [x] **FR-13** Panel administratora (`group_manage.php`), prośby i zaproszenia z potwierdzeniem<br>• [x] **FR-10** Rekomendacje grupowe — **lista 5 filmów z plakatami** + polling na żywo<br>• [x] **FR-05** Znajomi (`friends.php`) + **system powiadomień** w nagłówku<br>• [x] Weryfikacja e-mail `XXXX-XXXX`, reset hasła, ustawienia i usuwanie konta<br>• [ ] **NFR (operacje serwerowe):** finalny deploy nowej wersji kodu na serwer produkcyjny + restart `moviematch-ml`, weryfikacja HTTPS i harmonogramu `cron` (`mysqldump`) |

* **Poza zakresem (*Won't Have*):** **FR-12** Koło fortuny — odrzucone z zakresu projektu.

---

## 7. Żelazne zasady dla zespołu (Ściągawka)

1. **Zero haseł w Gicie i czysty `app/`** — sekrety (MariaDB, TMDB, SMTP) trzymamy wyłącznie w `.env` w katalogu głównym repo.
2. **Zawsze `PDO` + Prepared Statements (`?` / `:param`)** — brak sklejania zmiennych w SQL (ochrona przed *SQL Injection*).
3. **Zawsze escapujemy dane w HTML (`e()`) i używamy `textContent` w JS** — ochrona przed *XSS*.
4. **Każdy formularz/endpoint `POST` weryfikuje CSRF (`csrf_field()` / `verify_csrf()`)**.
5. **Style w Tailwind CSS v4** — edytujemy tylko `app/css/input.css` i klasy w HTML/PHP, a potem przebudowujemy `app/css/output.css` przez CLI.
6. **Lokalne połączenie z bazą i mikroserwisem ML na serwerze:**
   ```bash
   ssh -L 3307:127.0.0.1:3306 -L 8001:127.0.0.1:8001 <TWOJ_LOGIN>@<ADRES_SERWERA> -N
   ```
   *(Szczegóły w [ML_API.md](ML_API.md).)*
