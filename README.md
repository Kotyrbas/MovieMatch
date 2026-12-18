# MovieMatch

Responsywna (*mobile-first*) aplikacja webowa do oceniania i recenzowania filmów (`1,0–10,0`, krok `0,1`) oraz indywidualnego i grupowego dobierania tytułów na podstawie wektorowego silnika ML.

Projekt realizowany iteracyjnie (3 sprinty) w ramach przedmiotu **Inżynieria oprogramowania** (UWM w Olsztynie).

---

## Zakres zrealizowany (Sprint 1–3)

### Sprint 1 — Fundamenty, autoryzacja i ocenianie
- **FR-02 — Rejestracja konta** (`app/register.php`, `app/verify_email.php`): walidacja formatu e-maila, długości i znaków nazwy użytkownika, minimalnej długości hasła (min. 8 znaków), sprawdzanie unikalności w MariaDB, hashowanie `password_hash()`, ochrona CSRF oraz weryfikacja adresu e-mail kodem `XXXX-XXXX`.
- **FR-03 — Logowanie, wylogowanie i przywracanie hasła** (`app/login.php`, `app/logout.php`, `app/forgot_password.php`, `app/reset_password.php`, `app/account.php`): logowanie e-mailem lub nazwą użytkownika, `password_verify()`, `session_regenerate_id(true)`, ciasteczko sesyjne `HttpOnly` + `SameSite=Lax`, ogólny komunikat błędu oraz ustawienia/usuwanie konta.
- **FR-04 — Katalog filmów, ocenianie i recenzje** (`app/movies.php`, `app/movie.php`, `app/rate_movie.php`): paginowany katalog (~8 243 filmy z TMDB), wyszukiwanie po tytule z podpowiedziami, widok szczegółów (plakat, opis, gatunki, reżyser, obsada, czas trwania, platformy streamingowe), wystawianie i edycja oceny `1,0–10,0` (krok `0,1`) oraz opcjonalnej treści recenzji jednym zapytaniem `INSERT ... ON DUPLICATE KEY UPDATE`, blokada oceniania dla Gościa.

### Sprint 2 — Silnik ML, ankieta, filtry, ranking i rekomendacje indywidualne
- **FR-01 — Początkowa ankieta preferencji** (`app/survey.php`): wybór co najmniej 3 ulubionych gatunków oraz opcjonalna 5-stopniowa ocena przykładowych filmów (*Bardzo mi się podobał*, *Podobał mi się*, *Nie podobał mi się*, *Bardzo mi się nie podobał*, *Nie oglądałem / nie mam zdania*). Ankieta jest wymuszana przez sesję aż do ukończenia (nie znika po zamknięciu przeglądarki), a robocze wybory zapamiętywane są lokalnie.
- **FR-09 — Filtrowanie katalogu po gatunkach** (`app/movies.php`, `app/index.php`): filtrowanie wielogatunkowe (dialog „Filtry” + szybkie chipy gatunków) oraz przełącznik **„Tylko nieocenione”** (`?unrated=1`).
- **FR-08 — Ranking własnych ocen i „Moje recenzje”** (`app/my_reviews.php`, `app/delete_rating.php`): lista ocenionych filmów z sortowaniem po ocenie/dacie, podglądem i edycją treści recenzji oraz usuwaniem ocen (z przeliczeniem wektora ML).
- **FR-11 — Rekomendacje indywidualne ML** (`app/index.php`, `app/recommendations.php`, `app/api/recommendation.php`, `app/api/reject_movie.php`, `ml-service/`): podgląd Top 4 na stronie głównej i rozwijana lista do 48 filmów na podstronie „Polecane”, ukrywanie niechcianych tytułów z opcją cofnięcia i resetu oraz zapasowy fallback SQL.

### Sprint 3 — Grupy, lobby, znajomi, powiadomienia i funkcje dodatkowe
- **FR-07 — Grupy stałe i tymczasowe lobby** (`app/groups.php`, `app/group.php`): wyraźny wybór rodzaju pokoju (grupa stała bez limitu czasu vs tymczasowe lobby automatycznie usuwane po 6 godzinach nieaktywności).
- **FR-06 — Dołączanie kodem lub linkiem 1-kliknięciem** (`app/join_group.php`, `app/api/group_actions.php`): losowy 8-znakowy kod zaproszenia i gotowy link do skopiowania.
- **FR-13 — Zarządzanie grupą, prośby i zaproszenia** (`app/group_manage.php`, `app/group.php`): rola administratora, przekazywanie roli, zmiana nazwy, regeneracja kodu, usuwanie członków/grupy, wysyłanie zaproszeń wymagających akceptacji (`group_invitations`) oraz prośby zwykłych członków o dodanie nowych osób (`group_member_requests`).
- **FR-10 — Rekomendacje grupowe (lista 5 filmów z plakatami)** (`app/api/group_match.php`, `app/api/group_state.php`, `POST /ml/groups/recommend`): gdy w grupie są co najmniej dwie aktywne osoby, algorytm *Blended Average + Least Misery* proponuje **5 filmów jednocześnie** w formie listy z plakatami, procentem dopasowania, możliwością odrzucenia pojedynczego tytułu, dobrania kolejnych 5, losowania 5 z top dopasowań oraz synchronizacją na żywo (polling co 2,5 s).
- **FR-05 — Znajomi** (`app/friends.php`, `app/api/friends.php`): wyszukiwanie użytkowników, wysyłanie/akceptowanie/odrzucanie zaproszeń oraz szybkie zapraszanie znajomych do grup.
- **System powiadomień** (`app/api/notifications.php`, `app/js/notifications.js`): ikona dzwonka w nagłówku z licznikiem i panelem popover (zaproszenia do znajomych, zaproszenia do grup, prośby członków dla administratorów) z akcjami **Akceptuj / Dołącz / Odrzuć** bez przeładowania strony oraz licznikami przy pozycjach **Grupy** i **Znajomi**.
- **Codzienna gra wektorowa „Film dnia”** (`app/gra.php`, `app/api/daily_game.php`): minigra kontekstowa typu Contexto oparta o bliskość wektorów 403D z podpowiedziami i rankingiem dziennym.
- **Interfejs *mobile-first***: responsywny układ `320px–1920px` (dolny pasek nawigacji `< 1024px`, uporządkowany sidebar `>= 1024px` bez nieaktywnych pozycji *Seriale* i *Kategorie*), ciemny motyw w **Tailwind CSS v4**, obsługa klawiatury i ARIA.

---

## Stos technologiczny

- **Frontend:** HTML5, Tailwind CSS v4 (Standalone CLI — gotowy `app/css/output.css` w repozytorium), Vanilla JS (`fetch`)
- **Backend:** PHP 8.2+ (`PDO` + Prepared Statements, `$_SESSION`, `password_hash`)
- **Baza danych:** MariaDB (`InnoDB`, `utf8mb4_unicode_ci`, 31 tabel + triggery)
- **Mikroserwis ML:** Python 3.11 + FastAPI + `numpy` *(offline: `sentence-transformers`)*

---

## Instrukcja uruchomienia lokalnego (od zera)

Aplikację można uruchomić w pełni lokalnie na dowolnym komputerze (Windows / Linux / macOS) — bez dostępu do serwera zespołowego. Repozytorium zawiera kompletny schemat bazy danych ([`database/schema.sql`](database/schema.sql)) oraz zestaw 30 przykładowych filmów ([`database/seed_sample.sql`](database/seed_sample.sql)).

### Wymagania wstępne
- **PHP 8.2+** z włączonym rozszerzeniem `pdo_mysql` *(w XAMPP/Laragon jest już wbudowane)*
- **MariaDB 10.6+** zgodnie z wymaganiami `database/schema.sql`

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
2. Przejdź do zakładki **Import**, wybierz plik `database/schema.sql` i kliknij **Wykonaj** (utworzy bazę `moviematch` z 31 tabelami).
3. Wybierz bazę `moviematch` po lewej, wejdź ponownie w **Import**, wybierz `database/seed_sample.sql` i kliknij **Wykonaj** (załaduje 19 gatunków, 30 filmów i obsadę).

> **Aktualizacja istniejącej bazy danych** wymaga uruchomienia brakujących migracji z `database/migrations/` po kolei od `002` do `014`. Dla bazy z migracją `012` wykonaj dwa ostatnie kroki.
> ```bash
> mariadb -u moviematch_user -p moviematch < database/migrations/013_bilingual_pl_en.sql
> mariadb -u moviematch_user -p moviematch < database/migrations/014_security_and_consistency_fixes.sql
> ```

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

Uzupełnij w `.env` swoje lokalne dane dostępowe do bazy (przykład dla lokalnego XAMPP bez serwera SMTP):
```env
DB_HOST=127.0.0.1
DB_PORT=3306
DB_NAME=moviematch
DB_USER=root
DB_PASSWORD=
ML_SERVICE_URL=http://127.0.0.1:8001

# Tryb lokalny bez SMTP — wyświetla kod weryfikacji XXXX-XXXX w UI i zapisuje do logs/mail_outbox.log
MAIL_DRIVER=log
MAIL_DEV_PREVIEW=1
```
*(Pole `TMDB_BEARER_TOKEN` może pozostać puste — jest potrzebne wyłącznie skryptom synchronizacji w `scripts/`. Jeśli nie uruchamiasz lokalnie mikroserwisu ML, PHP automatycznie korzysta z trybu fail-safe i fallbacku SQL.)*

Jeśli korzystasz z ML, uruchom usługę po imporcie katalogu. Przy starcie wybiera ona wektory filmów obecnych w MariaDB. [Instrukcja uruchomienia ML](ml-service/README.md) opisuje również odświeżanie indeksu po wymianie danych. Tryb „Kontekst” w grze wymaga działającego ML.

### Krok 4: Uruchomienie aplikacji
Z katalogu głównego repozytorium uruchom wbudowany serwer PHP wskazując katalog `app` jako root:

```bash
php -S 127.0.0.1:8000 -t app
```
*(Na Windows z XAMPP, jeśli `php` nie ma w PATH: `C:\xampp\php\php.exe -S 127.0.0.1:8000 -t app`.)*

Następnie otwórz w przeglądarce: **`http://127.0.0.1:8000/index.php`**

Kluczowe adresy aplikacji:
- Strona główna (Top 4 polecanych, najpopularniejsze z filtrem „Tylko nieocenione”, skrót grup): `http://127.0.0.1:8000/index.php`
- Polecane dla Ciebie (FR-11 — pełna lista rekomendacji ML): `http://127.0.0.1:8000/recommendations.php`
- Katalog filmów (FR-04, FR-09 — wyszukiwarka, filtry gatunków, „Tylko nieocenione”): `http://127.0.0.1:8000/movies.php`
- Film dnia (codzienna gra wektorowa): `http://127.0.0.1:8000/gra.php`
- Grupy i lobby (FR-06, FR-07, FR-10, FR-13): `http://127.0.0.1:8000/groups.php`
- Znajomi (FR-05): `http://127.0.0.1:8000/friends.php`
- [Moje recenzje](http://127.0.0.1:8000/my_reviews.php) i [ranking według oceny](http://127.0.0.1:8000/my_reviews.php?sort=rating_desc) (FR-08)
- Ankieta preferencji (FR-01): `http://127.0.0.1:8000/survey.php`
- Konto, rejestracja, weryfikacja e-mail, logowanie i reset hasła: `register.php` · `verify_email.php` · `login.php` · `forgot_password.php` · `account.php`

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

### Architektura, plan i wdrożenie
- **[Plan działania i architektura (3 sprinty)](docs/PLAN_DZIALANIA.md)** — architektura systemu, aktualny schemat ERD bazy danych (31 tabel), migracje `002–014`, struktura plików i roadmapa.
- **[Jak korzystać z mikroserwisu ML (API)](docs/ML_API.md)** — poradnik integracji dla PHP/Frontendu (rekomendacje indywidualne, grupowe i gra), tunel SSH, przykłady `curl` i gotowy klient PHP.
- **[Mikroserwis ML — administracja i wdrożenie](ml-service/README.md)** — instalacja, generowanie wektorów 403D i usługa `systemd`.
- **[Instrukcje dla agentów AI](AGENTS.md)** — kontrakt techniczny, design system, schemat bazy i zasady bezpieczeństwa.
- **[Poradnik Git i GitHub dla zespołu](docs/GIT_TUTORIAL.md)**

### Dokumentacja sprintów i funkcji
- **[Grupy, lobby, znajomi i powiadomienia (FR-05, FR-06, FR-07, FR-10, FR-13)](docs/GROUPS_AND_FRIENDS.md)** — tworzenie grup/lobby, kod i link, zarządzanie, lista 5 proponowanych filmów z plakatami, znajomi i centrum powiadomień.
- **[Konto, bezpieczeństwo, recenzje, streaming i „Film dnia”](docs/ACCOUNT_AND_EXTRAS.md)** — weryfikacja e-mail `XXXX-XXXX`, reset hasła, ustawienia konta, „Moje recenzje”, platformy streamingowe i minigra wektorowa.
- **[Specyfikacja Sprintu 2](docs/SPRINT_2_SPEC.md)** — zadania z Jiry (`SCRUM-19`, `SCRUM-21`, `SCRUM-14`, `SCRUM-15`), migracja `004` i kryteria akceptacji.
- **[Raport ze Sprintu 1 (Lab 8)](docs/SPRINT_1_RAPORT.md)** — Sprint Goal, Sprint Backlog, dowody weryfikacji i podsumowanie użycia AI.
- Dokumentacja widoków i testów: [Strona główna](docs/HOMEPAGE.md) · [Rejestracja](docs/REGISTRATION.md) · [Logowanie](docs/LOGIN.md) · [Katalog i ocenianie (FR-04)](docs/MOVIE_RATING.md) · [Ankieta preferencji (FR-01)](docs/ONBOARDING_SURVEY.md) · [Filtrowanie gatunków (FR-09)](docs/GENRE_FILTER.md) · [Ranking ocen (FR-08)](docs/MOVIE_RANKING.md) · [Rekomendacje indywidualne (FR-11)](docs/PERSONAL_RECOMMENDATIONS.md)
- Makiety referencyjne UI: [`docs/atlas_moviematch/`](docs/atlas_moviematch/)
