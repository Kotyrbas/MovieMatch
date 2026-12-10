# AGENTS.md — Instrukcje dla agentów AI w projekcie MovieMatch

Ten plik stanowi główne źródło prawdy technicznej dla każdego agenta AI (oraz programisty) pracującego nad repozytorium **MovieMatch**. Przed wprowadzeniem zmian zapoznaj się z tym dokumentem oraz z powiązaną dokumentacją w katalogu `docs/`.

---

## 1. Przegląd projektu i dokumentacja źródłowa

**MovieMatch** to responsywna (*mobile-first*) aplikacja webowa do oceniania filmów (`1.0–10.0`, krok `0.1`) oraz dobierania filmów **indywidualnie** i **grupowo** z użyciem wektorów ML.

Kluczowe dokumenty w repozytorium:
- `docs/PLAN_DZIALANIA.md` — architektura, diagramy przepływu, aktualny schemat ERD (26 tabel), historia migracji (`002–010`) i roadmapa 3 sprintów.
- `docs/GROUPS_AND_FRIENDS.md` — dokumentacja Sprintu 3: grupy stałe i lobby 6h (`FR-07`), dołączanie kodem/linkiem (`FR-06`), zarządzanie i zaproszenia (`FR-13`), dobieranie listy 5 filmów z plakatami (`FR-10`), znajomi (`FR-05`) oraz system powiadomień.
- `docs/ACCOUNT_AND_EXTRAS.md` — weryfikacja e-mail `XXXX-XXXX`, reset hasła, ustawienia konta, „Moje recenzje”, platformy streamingowe (`watch_providers`) i gra „Film dnia”.
- `docs/ML_API.md` — poradnik użycia mikroserwisu ML dla zespołu PHP/Frontend (endpointy indywidualne i grupowe, JSON, podwójny tunel SSH, gotowy wzorzec `ml_client.php`).
- `docs/SPRINT_2_SPEC.md` — specyfikacja Sprintu 2 (`SCRUM-19`, `SCRUM-21`, `SCRUM-14`, `SCRUM-15`, migracja `004`).
- `docs/SPRINT_1_RAPORT.md` — podsumowanie zrealizowanego Sprintu 1 (`FR-02`, `FR-03`, `FR-04`).
- `docs/HOMEPAGE.md`, `docs/REGISTRATION.md`, `docs/LOGIN.md`, `docs/MOVIE_RATING.md`, `docs/ONBOARDING_SURVEY.md`, `docs/GENRE_FILTER.md`, `docs/MOVIE_RANKING.md`, `docs/PERSONAL_RECOMMENDATIONS.md` — dokumentacja widoków i testów.
- `docs/atlas_moviematch/` — zaakceptowane makiety referencyjne UI (12 plansz PNG). Wszystkie nowe widoki mają być spójne wizualnie z tymi makietami.
- `docs/GIT_TUTORIAL.md` — zasady pracy z Gitem i GitHubem dla zespołu.

**Język:** interfejs użytkownika (UI), komunikaty błędów, komentarze w dokumentacji i opisy PR-ów piszemy po **polsku**. Nazwy w kodzie (tabele SQL, kolumny, nazwy plików, funkcje, zmienne) piszemy po **angielsku**.

---

## 2. Zatwierdzony stos technologiczny (NIE zmieniać bez uzgodnienia)

| Warstwa | Technologia | Zasady |
| :--- | :--- | :--- |
| **Frontend** | **HTML5 + Tailwind CSS v4 (Standalone CLI) + Vanilla JS (`fetch`)** | **Zakaz** dodawania Reacta, Vue, Angulara, Vite, Webpacka, jQuery ani frameworków CSS poza Tailwindem. |
| **Backend główny** | **PHP 8.2** (`PDO`, `$_SESSION`, `password_hash`) | Czysty, prosty PHP bez ciężkich frameworków (bez Laravela/Symfony). |
| **Baza danych** | **MariaDB** (`InnoDB`, `utf8mb4_unicode_ci`) | PHP łączy się bezpośrednio z MariaDB przez `PDO`. |
| **Mikroserwis ML** *(Sprint 2+ — gotowy)* | **Python 3.11 + FastAPI + `numpy`** *(offline: `sentence-transformers`)* | Działa lokalnie na serwerze (`http://127.0.0.1:8001`). Przeglądarka **nigdy** nie łączy się bezpośrednio z Pythonem — zawsze przez PHP. |
| **Serwer** | **Debian 12 (serwer projektowy) + Caddy/Nginx + Cron** | Środowisko produkcyjne ma PHP 8.2, Python 3.11 i MariaDB (bez Node.js). |

---

## 3. Struktura katalogów repozytorium

```text
MovieMatch/
├── app/                     # Cała aplikacja webowa (DocumentRoot serwera WWW)
│   ├── assets/              # Font Inter (inter-variable.woff2), grafiki
│   ├── css/
│   │   ├── input.css        # Źródło Tailwind CSS v4 (tokeny motywu, komponenty)
│   │   └── output.css       # Skompilowany CSS — TRZYMAMY W GICIE
│   ├── js/                  # Logika UI (home-data.js, main.js, ocenianie, katalog)
│   ├── pages/               # Statyczne podstrony prototypu z etapu 1
│   ├── config/              # db.php (PDO + .env), auth.php (sesje/CSRF), movies_repository.php, (Sprint 2) ml_client.php
│   ├── templates/           # header.php, footer.php, auth_header.php, auth_footer.php, icons.php
│   └── *.php                # Widoki i endpointy aplikacji (index.php, movies.php, movie.php, rate_movie.php, ...)
├── database/
│   ├── schema.sql           # Kompletny schemat bazy (14 tabel + triggery)
│   ├── seed_sample.sql      # 30 przykładowych filmów do uruchomienia lokalnego
│   └── migrations/          # Numerowane migracje SQL (002, 003, 004...)
├── scripts/                 # Skrypty Pythona do synchronizacji danych z TMDB
├── ml-service/              # Mikroserwis ML (Python/FastAPI — gotowy na main)
├── docs/                    # Dokumentacja + makiety docs/atlas_moviematch/
├── .env.example             # Szablon konfiguracji (BEZ prawdziwych haseł)
└── .gitignore               # Ignoruje m.in. .env, tools/, node_modules/, .venv/, ml-service/data/, ml-prototype/
```

**Uwaga:** katalog `app/` będzie wystawiany publicznie przez serwer WWW. Nie umieszczaj w nim dokumentacji, makiet ani pliku `.env` (`.env` trzymamy w katalogu głównym repo, poziom wyżej niż `app/`).

---

## 4. Frontend, Design System i Tailwind CSS v4

Wszystkie widoki muszą być **mobile-first** (poprawne od `320px` w górę: dolny pasek nawigacji `< 1024px`, boczny sidebar `>= 1024px`) i utrzymane w ciemnym motywie z `app/css/input.css`.

### Tokeny motywu (z `app/css/input.css`)
- **Font:** `Inter` (`--font-sans`), ładowany lokalnie z `app/assets/inter-variable.woff2`.
- **Kolory:**
  - `--color-page: #101116` (tło strony)
  - `--color-surface: #1a1d27` (karty, panele)
  - `--color-raised: #20232e` (elementy podniesione, hover)
  - `--color-line: #35394a` (obramowania)
  - `--color-control: #6d7389` (kontrolki / ramki pól)
  - `--color-ink: #f5f5fa` (główny tekst)
  - `--color-muted: #b5b8c9` (tekst pomocniczy)
  - `--color-accent: #b8a5ff` / `--color-on-accent: #1d1630` (główny akcent fioletowy)
  - `--color-focus: #e5d9ff` (obrys fokusu klawiatury)
  - `--color-match: #87e2b6` (wskaźnik dopasowania / sukces)
  - `--color-selected: #2a2342` (aktywny stan elementu)
- **Gotowe klasy komponentów w `app/css/input.css`:** `.page-shell`, `.card-surface`, `.action`, `.action-primary`, `.action-outline`, `.side-link`, `.mobile-link`, `.panel-action`, `.icon`. Reużywaj ich zamiast dublować style.

### Zasady pracy z Tailwind CLI v4
1. **Edytuj tylko `app/css/input.css` i klasy w HTML/PHP** — nigdy nie edytuj ręcznie `app/css/output.css`.
2. **Dodając nowe pliki `.php`**, upewnij się, że `app/css/input.css` zawiera dyrektywy `@source` obejmujące te pliki (np. `@source "../*.php";` oraz `@source "../templates";`), inaczej Tailwind v4 nie wygeneruje użytych klas.
3. **Po zmianie klas/styli przebuduj `app/css/output.css`** i dołącz go do commita (serwer produkcyjny i część zespołu nie wymaga CLI):
   - Windows (PowerShell): `.\tools\tailwindcss.exe -i .\app\css\input.css -o .\app\css\output.css`
   - Linux/macOS: `./tools/tailwindcss -i ./app/css/input.css -o ./app/css/output.css`
4. **Dostępność i bezpieczeństwo DOM:** w JS wstawiaj dane użytkownika/API wyłącznie przez `textContent` (nie `innerHTML` z niezaufanymi danymi), zachowuj obsługę klawiatury (`Tab`, `Enter`, `Escape`) i czytelny `:focus-visible`.

---

## 5. Schemat bazy danych MariaDB (`moviematch`)

Wszystkie tabele używają silnika `InnoDB` oraz `utf8mb4_unicode_ci`.

### Istniejące tabele (stan aktualny — 26 tabel, migracje `002–010`)
- **`users`**: `id` (PK), `username` (UNIQUE), `email` (UNIQUE), `password_hash`, `is_active`, `email_verified_at`, `email_verification_code_hash`, `email_verification_expires_at`, `email_verification_sent_at`, `rated_movies_count` (utrzymywane automatycznie przez triggery na `ratings`), `created_at`, `updated_at`.
- **`password_reset_tokens`**: `id` (PK), `user_id` (FK → `users.id`), `token_hash` (UNIQUE), `code_hash`, `expires_at`, `used_at`, `created_at`.
- **`movies`** (~8 243 filmy z TMDB): `id` (PK), `tmdb_id` (UNIQUE), `title` (INDEX `idx_movies_title`), `overview`, `release_year`, `runtime` (`SMALLINT UNSIGNED`, INDEX `idx_runtime`), `poster_path`, `vote_average` (INDEX), `vote_count` (INDEX), `weighted_rating` (DECIMAL(6,4), INDEX DESC), `original_language`, `director`, `genre_ids` *(surowy JSON z TMDB — do zapytań SQL używaj relacji `movie_genres` + `genres`)*.
  - **UWAGA:** kolumna `cast_members` została **usunięta** — obsada jest w tabelach `actors` i `movie_actors`.
- **`ratings`**: `id` (PK), `user_id` (FK → `users.id` ON DELETE CASCADE), `movie_id` (FK → `movies.id` ON DELETE CASCADE), `rating` (`DECIMAL(3,1)`, `CHECK (rating >= 1.0 AND rating <= 10.0)`), `review_text` (`TEXT DEFAULT NULL`), `created_at`, `updated_at`, `UNIQUE KEY uq_user_movie (user_id, movie_id)`.
- **`genres`**, **`movie_genres`**, **`actors`**, **`movie_actors`**, **`keywords`**, **`movie_keywords`** (`movie_tmdb_id` → `movies.tmdb_id`).
- **`watch_providers`** & **`movie_watch_providers`** *(migracja 005)*: dostępność streamingowa (`flatrate`, `rent`, `buy`).
- **`user_onboarding_surveys`**, **`user_onboarding_genres`**, **`user_onboarding_movie_responses`** (`seen`, `liked`, `reaction_score` `-2..+2` z migracji 010), **`user_rejected_movies`**, **`user_vectors`** (`MEDIUMBLOB`, 403D).
- **`friendships`** *(migracja 007)*: relacje znajomości (`user_low_id`, `user_high_id`, `requester_id`, `addressee_id`, `status`).
- **`watch_groups`** *(migracje 007, 010)*: grupy stałe i lobby tymczasowe (`name`, `invite_code`, `is_temporary`, `created_by`, `current_movie_id`, `current_match_percent`, `current_match_reason`, `current_movies_json`, `current_movie_picked_by`, `current_movie_updated_at`, `state_version`, `last_activity_at`).
- **`group_members`**, **`group_member_requests`**, **`group_invitations`** *(migracja 009)*, **`group_rejected_movies`** (`rejected_by_user_id`).
- **`daily_game_puzzles`**, **`daily_game_plays`**, **`daily_game_guesses`** *(migracja 006)*: codzienna gra „Film dnia”.

### Krytyczne zasady SQL
1. **Pułapka `JOIN`-ów:**
   - `ratings`, `movie_genres`, `movie_actors`, `user_onboarding_movie_responses`, `user_rejected_movies` łączą się z `movies` przez **`movies.id`**.
   - `movie_keywords` łączy się z `movies` przez **`movies.tmdb_id`** (`movie_keywords.movie_tmdb_id = movies.tmdb_id`).
2. **Dodawanie i edycja oceny (FR-04)** zawsze jednym zapytaniem upsert:
   ```sql
   INSERT INTO ratings (user_id, movie_id, rating)
   VALUES (?, ?, ?)
   ON DUPLICATE KEY UPDATE rating = VALUES(rating);
   ```
3. **Plakaty TMDB:** URL to `https://image.tmdb.org/t/p/w500` + `poster_path`. Zawsze obsługuj przypadek `poster_path IS NULL` (placeholder).
4. **Migracje:** każdą zmianę schematu zapisuj jako numerowany plik SQL w `database/migrations/` (np. `004_sprint2_ml_and_onboarding.sql`) i synchronizuj z `database/schema.sql`, nigdy nie polegaj wyłącznie na ręcznych zmianach w bazie.

---

## 6. Bezpieczeństwo i standardy Backendu PHP

1. **Zero sekretów w repozytorium:** dane logowania do MariaDB i klucze API czytamy wyłącznie z pliku `.env` (poza Gitem). Zmiany wymaganych zmiennych zawsze dopisuj do `.env.example` (z pustymi/przykładowymi wartościami).
2. **Ochrona przed SQL Injection:** używaj wyłącznie **`PDO` z Prepared Statements** (`?` lub `:param`) oraz `PDO::ATTR_EMULATE_PREPARES => false`. Nigdy nie sklejaj zmiennych z `$_GET` / `$_POST` bezpośrednio w SQL.
3. **Ochrona przed XSS:** każdą dynamiczną wartość w szablonach PHP wypisuj przez `htmlspecialchars((string)$val, ENT_QUOTES, 'UTF-8')` (helper `e()`).
4. **Autoryzacja i hasła:**
   - Hashowanie: `password_hash($password, PASSWORD_DEFAULT)` oraz weryfikacja `password_verify()`.
   - Po udanym logowaniu zawsze wywołaj `session_regenerate_id(true)`.
   - Błąd logowania zwraca ogólny komunikat (*„Nieprawidłowy login lub hasło”*) — nie zdradzaj, czy konto istnieje.
   - Niezalogowany użytkownik (Gość) próbujący ocenić film lub wejść na chronioną stronę musi zostać zablokowany i przekierowany do `login.php` (lub otrzymać HTTP `401` dla wywołań `fetch()`).
   - Każdy formularz i endpoint `POST` musi weryfikować token CSRF (`csrf_field()` / `verify_csrf()`).
5. **Walidacja ocen (FR-04):** sprawdzaj po stronie PHP zakres `1.0 <= $rating <= 10.0` i normalizuj do 1 miejsca po przecinku (`round($rating, 1)`).
6. **Komunikacja PHP → ML (Sprint 2+):** wywołania cURL do `ML_SERVICE_URL` (`http://127.0.0.1:8001`) muszą mieć krótki timeout (ok. 2s) i tryb *fail-safe* — niedostępność serwisu ML nie może blokować zapisu ankiety, oceny ani usunięcia oceny, a rekomendacje mają fallback SQL (poradnik i gotowy wzorzec klienta w `docs/ML_API.md`, kontrakt w `docs/SPRINT_2_SPEC.md`).
7. **Rekomendacje w aplikacji PHP (`app/js/home-php.js`):** strona główna (`app/index.php`) wyświetla podgląd Top 4, a dedykowana podstrona `app/recommendations.php` („Polecane”) — pełną rozwijaną listę (do 48 pozycji z `GET app/api/recommendation.php?limit=...` oraz `POST app/api/reject_movie.php` z akcjami `reject`, `unreject`, `reset`). Katalog (`app/movies.php`) i sekcja „Najpopularniejsze filmy” (`app/index.php`) obsługują przełącznik „Tylko nieocenione” (`?unrated=1`). Plakaty TMDB używają pionowych proporcji `aspect-[2/3]` + `.movie-poster` (`object-cover`).

---

## 7. Granice zakresu (Plan 3-sprintowy)

Nie implementuj funkcji z przyszłych sprintów ani odrzuconych wymagań, chyba że użytkownik wyraźnie o to poprosi. Szczegółowe wymagania i kontrakty dla bieżącego sprintu znajdują się w `docs/SPRINT_2_SPEC.md` oraz `docs/ML_API.md`.

| Sprint | Wymagania w zakresie |
| :--- | :--- |
| **Sprint 1 (ukończony)** | **FR-02** Rejestracja, **FR-03** Logowanie + wylogowanie, **FR-04** Katalog/wyszukiwarka filmów + ocenianie (`1.0–10.0`, krok `0.1`), `app/config/`, `app/templates/`, `database/schema.sql` i `seed_sample.sql`. |
| **Sprint 2 (ukończony)** | Mikroserwis ML (`ml-service/`) + migracja `004`, **FR-01** Ankieta preferencji (`app/survey.php`, rozszerzona o 5-stopniową skalę `reaction_score` i wymuszanie przez sesję w `auth.php`), **FR-09** Filtrowanie po gatunkach + „Tylko nieocenione” (`app/movies.php`, `app/index.php`), **FR-08** Ranking ocen i „Moje recenzje” (`app/ranking.php`, `app/my_reviews.php`, `app/delete_rating.php`), **FR-11** Rekomendacje indywidualne (`app/index.php`, `app/recommendations.php`), platformy VOD (`005`) oraz gra „Film dnia” (`app/gra.php`, `006`). |
| **Sprint 3 (zaimplementowany)** | **FR-07** Grupy stałe i tymczasowe lobby 6h (`app/groups.php`, `app/group.php`), **FR-06** Dołączanie kodem i linkiem 1-kliknięciem (`app/join_group.php`), **FR-13** Zarządzanie grupą, prośby i zaproszenia z potwierdzeniem (`app/group_manage.php`, migracje `007`, `009`), **FR-10** Rekomendacje grupowe — lista 5 filmów z plakatami i pollingiem (`app/api/group_match.php`, `app/api/group_state.php`, migracja `010`), **FR-05** Znajomi (`app/friends.php`), **System powiadomień** (dzwonek w `header.php`, `app/api/notifications.php`, `app/js/notifications.js`), weryfikacja e-mail `XXXX-XXXX` i reset hasła (`008`), uproszczona nawigacja (bez *Seriale* i *Kategorie*). Do finalizacji operacyjnej na serwerze: deploy nowej wersji kodu + restart `moviematch-ml` + weryfikacja HTTPS/backupów. |
| **Won't Have (ZAKAZ)** | **FR-12** Koło fortuny — odrzucone z zakresu projektu. |

---

## 8. Zasady Git i PR dla agentów

- **Nigdy** nie rób commitów bezpośrednio na `main` ani nie używaj `git push --force` na wspólnych gałęziach.
- Pracuj na małych, tematycznych gałęziach (`feature/...`, `fix/...`, `docs/...`), jedna gałąź = jedno zadanie z planu.
- Przed zakończeniem zadania sprawdź `git status` i `git diff`, upewnij się, że nie dodajesz przypadkowych plików (`.env`, `tools/`, `.venv/`, `ml-prototype/`, logów) oraz przetestuj zmiany lokalnie (składnia PHP `php -l`, kompilacja Tailwinda, brak błędów w konsoli przeglądarki).
- Przy większych zmianach w zachowaniu lub strukturze zaktualizuj odpowiedni plik w `docs/` (np. `docs/PLAN_DZIALANIA.md` lub `docs/HOMEPAGE.md`).
