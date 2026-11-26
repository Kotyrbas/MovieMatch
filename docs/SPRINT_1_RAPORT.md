
Product owner: Szymon Kotyrba
Scrum master: Maurycy Górski
Deweloperzy: Krystian Opoński, Wiktor Groch, Kacper Grzybowiński


Link do repozytorium (repozytorium jest prywatne) 

https://github.com/Kotyrbas/MovieMatch 

 

Zakres pomocy AI: 

  - przygotowanie szablonów widoków *mobile-first* w HTML5 + Tailwind CSS v4 zgodnie z makietami `docs/atlas_moviematch/`, 

  - wygenerowanie szkieletu backendu PHP 8.2 (`PDO`, obsługa sesji, CSRF, walidacja formularzy i repozytorium filmów), 

  - przygotowanie skryptów migracyjnych Pythona/SQL (normalizacja obsady do `actors`/`movie_actors`, synchronizacja `runtime`), 

  - pomoc w opracowaniu dokumentacji technicznej. 

 

Zmiany UML 

 

1. Model kontekstowy (01_context_diagram) 

- Było: zewnętrzna baza filmów oznaczona jako „np. TMDB — do potwierdzenia z PO”; dla aktora Gość wykazano wyłącznie rejestrację (FR-02). 

- Zmieniono na: potwierdzono TMDB (The Movie Database) jako źródło katalogu (~8 244 filmy, gatunki, obsada, słowa kluczowe, plakaty). Rozszerzono relację Gościa o przeglądanie i wyszukiwanie katalogu oraz przekierowanie do logowania przy próbie oceny (FR-02, FR-04). W granicy systemu doprecyzowano katalog/wyszukiwanie oraz podział backendu (PHP / ML). 

- Uzasadnienie: pełne odzwierciedlenie wybranego źródła danych (TMDB) oraz zaimplementowanego dostępu Gościa w app/movies.php, app/movie.php i app/rate_movie.php. 

2. Diagram przebiegu (03_sequence_diagram) 

- Było: ogólne nazwy komponentów (Serwis Grup, Silnik ML, Baza Danych), parametr tokenSesji, brak wskazania mechanizmu synchronizacji pokoju i wygasania sesji. 

- Zmieniono na: uściślono linie życia zgodnie ze stosem technologicznym: Aplikacja Web (HTML/JS, HTTPS), Backend PHP (Serwis Grup), Mikroserwis ML (Python FastAPI, POST 127.0.0.1:8001, timeout 2s), Baza MariaDB. Zamieniono tokenSesji na sesję PHP, doprecyzowano synchronizację pokoju przez polling JS (current_movie_id), metodę ML (Average + Least Misery) oraz usuwanie nieaktywnych grup tymczasowych po 6h przez zadanie Cron. 

- Uzasadnienie: zgodność modelu z rzeczywistą architekturą komunikacji Przeglądarka -> PHP -> MariaDB / FastAPI oraz obsługą sesji w app/config/auth.php. 

3. Diagram stanu (04_state_diagram) 

- Było: przy warunku [aktywni uczestnicy >= 2] widniała gwiazdka oraz techniczna notatka robocza na dole diagramu. 

- Zmieniono na: zatwierdzono warunek [aktywni uczestnicy >= 2] i usunięto roboczą notatkę. Sam cykl życia obiektu Grupa nie wymagał zmian. 

- Uzasadnienie: uporządkowanie finalnej wersji diagramu stanu. 

4. Diagram klas (05_class_diagram) 

- Było: wszystkie 6 klas miało klucze główne typu UUID; brakowało {unique} dla Uzytkownik.nazwaUzytkownika oraz pola aktywny; klasa Film zawierała jedynie 5 podstawowych pól. 

- Zmieniono na: zmieniono typ kluczy głównych id z UUID na Integer (INT AUTO_INCREMENT). W klasie Uzytkownik dodano {unique} przy nazwaUzytkownika oraz atrybut aktywny : Boolean. W klasie Ocena doprecyzowano typ Decimal(3,1) {1.0..10.0, krok 0.1}. W klasie Film dodano realne atrybuty z bazy i widoków (tmdbId {unique}, opis, czasTrwaniaMin, rezyser, obsada, plakatUrl, sredniaTmdb, liczbaGlosow) przy zachowaniu 6 klas głównych. 

- Uzasadnienie: pełna zgodność ze schematem MariaDB (database/schema.sql, migracje 002 i 003) oraz walidacją w app/register.php, app/login.php, app/movie.php i app/rate_movie.php. 

5. Diagram czynności (02_activity_diagram) 

- Status: bez zmian — model pozostał w pełni spójny z wymaganiami i planem wdrożenia. 