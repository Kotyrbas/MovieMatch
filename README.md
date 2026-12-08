# MovieMatch

Responsywna (*mobile-first*) aplikacja webowa do oceniania filmów (`1,0–10,0`, krok `0,1`) oraz indywidualnego i grupowego dobierania tytułów na podstawie preferencji użytkowników.

Projekt realizowany iteracyjnie (3 sprinty) w ramach przedmiotu **Inżynieria oprogramowania** (UWM w Olsztynie).

---

## Zakres zrealizowany

### Sprint 1 (MVP — ukończony)
- **FR-02 — Rejestracja konta** (`app/register.php`): walidacja formatu e-maila, długości i znaków nazwy użytkownika, minimalnej długości hasła (min. 8 znaków), sprawdzanie unikalności w MariaDB, hashowanie `password_hash()`, ochrona CSRF.
- **FR-03 — Logowanie i wylogowanie** (`app/login.php`, `app/logout.php`): logowanie e-mailem lub nazwą użytkownika, `password_verify()`, `session_regenerate_id(true)`, ciasteczko sesyjne `HttpOnly` + `SameSite=Lax`, ogólny komunikat błędu.
- **FR-04 — Katalog filmów i ocenianie** (`app/movies.php`, `app/movie.php`, `app/rate_movie.php`): paginowany katalog (~8 243 filmy z TMDB), wyszukiwanie po tytule, widok szczegółów (plakat `2:3`, opis, gatunki, reżyser, obsada, czas trwania), wystawianie i edycja oceny `1,0–10,0` (krok `0,1`) jednym zapytaniem `INSERT ... ON DUPLICATE KEY UPDATE`, blokada oceniania dla Gościa (przekierowanie na `login.php` lub HTTP `401` dla `fetch()`).
- **Interfejs *mobile-first***: responsywny układ `320px–1920px` (dolny pasek nawigacji `< 1024px`, sidebar `>= 1024px`), ciemny motyw w **Tailwind CSS v4 (Standalone CLI)**, obsługa klawiatury i ARIA.

### Sprint 2 (ukończony)
- **FR-01 — Ankieta początkowa preferencji** (`app/survey.php`): wybór min. 3 ulubionych gatunków przy pierwszym logowaniu + opcjonalna ocena po 5 najpopularniejszych filmów z każdego wybranego gatunku.
- **FR-09 — Filtrowanie katalogu po gatunkach** (`app/movies.php`, `app/index.php`): wielokrotny wybór gatunków oraz filtr „Tylko nieocenione” (`?unrated=1`).
- **FR-08 — Ranking własnych ocen** (`app/ranking.php`, `app/delete_rating.php`): lista ocenionych filmów z sortowaniem, edycją i usuwaniem ocen.
- **FR-11 — Rekomendacje indywidualne + mikroserwis ML** (`ml-service/`, `app/index.php` podgląd Top 4, `app/recommendations.php` pełna lista, `app/api/recommendation.php`, `app/api/reject_movie.php`): hybrydowy model wektorowy **403D** z ukrywaniem, cofaniem, resetem i fallbackiem SQL.
- **Ustawienia konta** (`app/account.php`) oraz migracja dostawców streamingowych (`005_watch_providers.sql`).

### Sprint 3 (w trakcie)
- **Silnik ML rekomendacji grupowych (FR-10 — gotowy w `ml-service/`):** bezstanowy endpoint `POST /ml/groups/recommend` (*Blended Average + Least Misery*, tryby obejrzanych `smart` / `any` / `all`, zwraca dopasowanie per członek grupy oraz informację, kto już widział film). Warstwa PHP/UI grup (`FR-06`, `FR-07`, `FR-10`, `FR-13`) w trakcie realizacji.

---

## Stos technologiczny

- **Frontend:** HTML5, Tailwind CSS v4 (Standalone CLI — gotowy `app/css/output.css` w repozytorium), Vanilla JS (`fetch`)
- **Backend:** PHP 8.2+ (`PDO` + Prepared Statements, `$_SESSION`, `password_hash`)
- **Baza danych:** MariaDB (`InnoDB`, `utf8mb4_unicode_ci`)
- **Mikroserwis ML *(Sprint 2+)*:** Python 3.11 + FastAPI + `numpy` *(offline: `sentence-transformers`)*

---

## Instrukcja uruchomienia lokalnego (od zera)

Aplikację można uruchomić w pełni lokalnie na dowolnym komputerze (Windows / Linux / macOS) — bez dostępu do serwera zespołowego. Repozytorium zawiera kompletny schemat bazy danych ([`database/schema.sql`](database/schema.sql)) oraz zestaw 30 przykładowych filmów ([`database/seed_sample.sql`](database/seed_sample.sql)).

### Wymagania wstępne
- **PHP 8.2+** z włączonym rozszerzeniem `pdo_mysql` *(w XAMPP/Laragon jest już wbudowane)*
- **MariaDB 10.4+** lub **MySQL 8.0+** *(np. z pakietu XAMPP, MariaDB Server albo Docker)*

### Krok 1: Pobranie repozytorium
```bash
git clone https://github.com/Kotyrbas/MovieMatch.git
cd MovieMatch
```

### Krok 2: Utworzenie bazy danych i załadowanie przykładowych filmów

**Wariant A — w terminalu (Linux / macOS / Windows z `mysql` lub `mariadb` w PATH):**
```bash
mysql -u root -p < database/schema.sql
mysql -u root -p moviematch < database/seed_sample.sql
```
*(Jeśli używasz XAMPP bez hasła dla `root`, pomiń flagę `-p`.)*

**Wariant B — graficznie w phpMyAdmin (np. XAMPP na Windows):**
1. Uruchom moduł **MySQL** w panelu XAMPP i otwórz `http://localhost/phpmyadmin`.
2. Przejdź do zakładki **Import**, wybierz plik `database/schema.sql` i kliknij **Wykonaj** (utworzy bazę `moviematch` i wszystkie tabele).
3. Wybierz bazę `moviematch` po lewej, wejdź ponownie w **Import**, wybierz `database/seed_sample.sql` i kliknij **Wykonaj** (załaduje 19 gatunków, 30 filmów i obsadę — pozwala przetestować katalog, wyszukiwarkę, paginację 20 + 10 oraz ocenianie).

*(Opcjonalnie można też utworzyć dedykowanego użytkownika bazy zamiast `root`:)*
```sql
CREATE USER 'moviematch_user'@'127.0.0.1' IDENTIFIED BY 'haslo_lokalne';
GRANT ALL PRIVILEGES ON moviematch.* TO 'moviematch_user'@'127.0.0.1';
FLUSH PRIVILEGES;
```

### Krok 3: Konfiguracja pliku `.env`
Skopiuj szablon `.env.example` jako `.env` w **katalogu głównym repozytorium** (poziom wyżej niż `app/`):

```bash
# Linux / macOS
cp .env.example .env
```
```powershell
# Windows (PowerShell)
Copy-Item .env.example .env
```

Uzupełnij w `.env` swoje lokalne dane dostępowe do bazy (przykład dla domyślnego XAMPP bez hasła):
```env
DB_HOST=127.0.0.1
DB_PORT=3306
DB_NAME=moviematch
DB_USER=root
DB_PASSWORD=
ML_SERVICE_URL=http://127.0.0.1:8001
```
*(Pole `TMDB_BEARER_TOKEN` może pozostać puste — jest potrzebne wyłącznie skryptom synchronizacji w `scripts/`. Jeśli nie uruchamiasz lokalnie mikroserwisu ML, PHP automatycznie korzysta z trybu fail-safe i fallbacku SQL.)*

### Krok 4: Uruchomienie aplikacji
Z katalogu głównego repozytorium uruchom wbudowany serwer PHP wskazując katalog `app` jako root:

```bash
php -S 127.0.0.1:8000 -t app
```
*(Na Windows z XAMPP, jeśli `php` nie ma w PATH: `C:\xampp\php\php.exe -S 127.0.0.1:8000 -t app`.)*

Następnie otwórz w przeglądarce: **`http://127.0.0.1:8000/index.php`**

Kluczowe adresy:
- Strona główna (podgląd Top 4 polecanych + najpopularniejsze z filtrem „Tylko nieocenione”): `http://127.0.0.1:8000/index.php`
- Polecane dla Ciebie (FR-11 — pełna lista rekomendacji ML): `http://127.0.0.1:8000/recommendations.php`
- Katalog filmów (FR-04, FR-09 — wyszukiwarka, gatunki, „Tylko nieocenione”): `http://127.0.0.1:8000/movies.php`
- Moje recenzje / Ranking ocen (FR-08): `http://127.0.0.1:8000/ranking.php`
- Ankieta preferencji (FR-01): `http://127.0.0.1:8000/survey.php`
- Ustawienia konta: `http://127.0.0.1:8000/account.php`
- Rejestracja konta (FR-02): `http://127.0.0.1:8000/register.php`
- Logowanie (FR-03): `http://127.0.0.1:8000/login.php`

> **Notatka dla członków zespołu (baza produkcyjna ~8 243 filmy + ML z serwera):** członkowie zespołu mający dostęp SSH do serwera projektu mogą jednym poleceniem podpiąć bazę i działający mikroserwis ML bez instalowania Pythona lokalnie:
> ```bash
> ssh -L 3307:127.0.0.1:3306 -L 8001:127.0.0.1:8001 <TWOJ_LOGIN>@<ADRES_SERWERA> -N
> ```
> *(zamiast `<TWOJ_LOGIN>@<ADRES_SERWERA>` można użyć własnego aliasu z `~/.ssh/config`, a przy niestandardowym porcie dodać `-p <PORT>`)* i ustawić w `.env` `DB_PORT=3307`, `DB_USER=moviematch_user` oraz `ML_SERVICE_URL=http://127.0.0.1:8001`.

### Opcjonalnie: Przebudowa stylów Tailwind CSS v4
Skompilowany plik `app/css/output.css` znajduje się już w repozytorium — do uruchomienia aplikacji **nie trzeba instalować Node.js ani Tailwind CLI**.  
W przypadku edycji stylów w `app/css/input.css` lub klas w szablonach użyj binarnego Standalone CLI w katalogu `tools/`:
```powershell
# Windows (PowerShell)
.\tools\tailwindcss.exe -i .\app\css\input.css -o .\app\css\output.css
```
```bash
# Linux / macOS
./tools/tailwindcss -i ./app/css/input.css -o ./app/css/output.css
```

### Weryfikacja składni PHP
```bash
for f in app/*.php app/config/*.php app/templates/*.php app/api/*.php; do php -l "$f"; done
```

---

## Dokumentacja projektu

- **[Jak korzystać z mikroserwisu ML (API)](docs/ML_API.md)** — poradnik integracji dla PHP/Frontendu (rekomendacje indywidualne i grupowe `POST /ml/groups/recommend`), tunel SSH, przykłady `curl` i gotowy klient PHP.
- **[Plan działania i architektura (3 sprinty)](docs/PLAN_DZIALANIA.md)** — diagramy przepływu, aktualny schemat bazy danych (19 tabel w `schema.sql`), roadmapa.
- **[Specyfikacja Sprintu 2 (zrealizowany)](docs/SPRINT_2_SPEC.md)** — zadania z Jiry (`SCRUM-19`, `SCRUM-21`, `SCRUM-14`, `SCRUM-15`), migracja `004` i kryteria akceptacji.
- **[Raport ze Sprintu 1 (Lab 8)](docs/SPRINT_1_RAPORT.md)** — Sprint Goal, Sprint Backlog, dowody weryfikacji i podsumowanie użycia AI.
- **[Instrukcje dla agentów AI](AGENTS.md)** — kontrakt techniczny, design system i zasady bezpieczeństwa.
- **[Mikroserwis ML — administracja i wdrożenie](ml-service/README.md)** — instalacja, generowanie wektorów, CLI porównawcze i usługa `systemd`.
- **[Poradnik Git i GitHub dla zespołu](docs/GIT_TUTORIAL.md)**
- Dokumentacja i wyniki testów widoków: [Strona główna](docs/HOMEPAGE.md) · [Rejestracja](docs/REGISTRATION.md) · [Logowanie](docs/LOGIN.md) · [Katalog i ocenianie (FR-04)](docs/MOVIE_RATING.md) · [Ankieta preferencji (FR-01)](docs/ONBOARDING_SURVEY.md) · [Filtrowanie gatunków (FR-09)](docs/GENRE_FILTER.md) · [Moje recenzje (FR-08)](docs/MOVIE_RANKING.md) · [Rekomendacje indywidualne (FR-11)](docs/PERSONAL_RECOMMENDATIONS.md)
- Makiety referencyjne UI: [`docs/atlas_moviematch/`](docs/atlas_moviematch/)
