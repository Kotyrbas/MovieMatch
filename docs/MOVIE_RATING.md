# Ocenianie filmów (FR-04)

FR-04 w Sprincie 1 obejmuje wyszukanie filmu, otwarcie jego szczegółów oraz wystawienie lub zmianę oceny w skali **1,0–10,0**, z krokiem **0,1**. Statyczny frontend pokazuje ten przepływ na 25 filmach demonstracyjnych. Sesja, katalog z bazy i trwały zapis oceny wymagają integracji z PHP i MariaDB. Plan przypisuje aktualizację profilu preferencji przez ML do Sprintu 2. [Plan Sprintu 1](PLAN_DZIALANIA.md#zadanie-3-katalog-filmów-i-ocenianie-fr-04)

## Działanie

- Katalog domyślnie sortuje malejąco według liczby głosów i pokazuje maksymalnie 20 filmów na stronę. Wyszukiwanie po fragmencie tytułu ignoruje wielkość liter i polskie znaki. Nowe wyszukiwanie wraca na pierwszą stronę. Adres zawiera frazę `q`, ewentualne gatunki `genres[]` i, od drugiej strony, numer `page`. [Filtry gatunków](GENRE_FILTER.md)
- Karta wyświetla plakat lub zastępnik, tytuł, dostępne metadane i bieżącą ocenę użytkownika, jeśli jest dostępna. Szczegóły otwierają się według parametru `id`. Wyświetlają opis lub komunikat o jego braku. Powrót do katalogu odtwarza frazę, gatunki i numer strony.
- „Oceń film” otwiera formularz z wartością 5,5. „Edytuj ocenę” pokazuje dotychczasową wartość. Suwak i pole liczbowe są zsynchronizowane. Pole przyjmuje przecinek i kropkę. Błędna wartość blokuje zapis i pozostawia suwak na ostatniej poprawnej pozycji. Anulowanie przed zakończeniem demonstracyjnego zapisu zachowuje poprzednią ocenę.
- Po potwierdzeniu zapisu ocena pojawia się w szczegółach i katalogu. Podczas demonstracji aplikacja używa `sessionStorage`. Gdy przeglądarka blokuje ten zapis, ocena jest dostępna w pamięci bieżącego widoku.
- [Ranking ocen](MOVIE_RANKING.md) korzysta z tych samych ocen demonstracyjnych i tego samego dialogu co szczegóły filmu.
- Domyślnie działa tryb demonstracyjnego użytkownika. W trybie gościa katalog i szczegóły są dostępne, oceny użytkownika są ukryte, a próba wystawienia oceny prowadzi do formularza logowania.

## Pliki i wspólne komponenty

| Plik lub katalog | Zastosowanie |
| --- | --- |
| [`app/pages/movies.html`](../app/pages/movies.html), [`app/js/movies.js`](../app/js/movies.js) | Siatka kart, wyszukiwanie, paginacja, stany katalogu i aktualizacja ocen po powrocie przez historię przeglądarki. |
| [`app/pages/movie.html`](../app/pages/movie.html), [`app/js/movie.js`](../app/js/movie.js) | Szczegóły, stany ładowania i błędów, walidacja ID, powrót do katalogu i struktura dialogu. |
| [`app/js/movie-catalog-data.js`](../app/js/movie-catalog-data.js), [`app/js/movie-rating-data.js`](../app/js/movie-rating-data.js), [`app/js/movie-rating.js`](../app/js/movie-rating.js), [`app/js/movie-rating-dialog.js`](../app/js/movie-rating-dialog.js) | Źródło filmów, zapis demonstracyjny, połączenie ocen z widokiem szczegółów i współdzielony dialog. |
| [`app/js/catalog-navigation.js`](../app/js/catalog-navigation.js), [`app/index.html`](../app/index.html), [`app/js/main.js`](../app/js/main.js), [`app/js/home-data.js`](../app/js/home-data.js) | Obsługa zamykania menu, przejścia z wyszukiwarki strony głównej do katalogu oraz współdzielenie dwóch filmów ze strony głównej. |
| [`app/css/input.css`](../app/css/input.css), [`app/css/output.css`](../app/css/output.css) | Tokeny motywu, klasy wspólnego nagłówka, wyszukiwarki, nawigacji i kontenera oraz reguły suwaka. `output.css` generuje Tailwind CLI. |
| [`app/pages/login.html`](../app/pages/login.html), [`app/pages/register.html`](../app/pages/register.html) | Formularze konta używają tego samego motywu i własnego układu. Przepływ gościa prowadzi do istniejącego logowania. |
| [`app/assets/catalog/`](../app/assets/catalog/) | Sześć lokalnych plakatów. Dwa pozostałe pochodzą z istniejących zasobów strony głównej. |

Widoki przeglądania przełączają dolny pasek na nawigację boczną od 1024 px. Dialog jest panelem dolnym na telefonie i centralnym oknem na komputerze. Ma etykiety pól, widoczny fokus, obsługę klawiatury i przywraca fokus po zamknięciu. Punktem odniesienia są plansze [katalogu](atlas_moviematch/05-katalog-wyszukiwanie-filtry.png), [szczegółów](atlas_moviematch/06-szczegoly-filmu-suwak-ranking-mobile.png) i [oceny mobilnej](atlas_moviematch/07-ranking-desktop-ocena-mobile.png) oraz makiety zaakceptowane w etapie 2.

## Uruchomienie

Otwórz [stronę główną](../app/index.html) lub [katalog](../app/pages/movies.html) bezpośrednio w przeglądarce. Zapisany arkusz CSS i lokalne zasoby wystarczą do uruchomienia demonstracji. Opcjonalnie, jeśli masz Pythona, uruchom z głównego katalogu repozytorium lokalny serwer statyczny.

```powershell
py -m http.server 8000 --bind 127.0.0.1 --directory app
```

Na serwerze statycznym otwórz `http://127.0.0.1:8000/`. Po zmianie stylów uruchom z głównego katalogu repozytorium Tailwind CSS v4 Standalone CLI. Do weryfikacji użyto wersji 4.3.5.

```powershell
.\tools\tailwindcss.exe -i .\app\css\input.css -o .\app\css\output.css
```

## Sprawdzenie demonstracji

1. Otwórz „Filmy” i przejdź na drugą stronę. Otwórz szczegóły i użyj „Wróć do katalogu”. Katalog powinien zachować stronę. Wpisz na stronie głównej `SWIATLO` i naciśnij Enter. Wyniki powinny zawierać „Światło nad zatoką” i „Ostatnie światło”.
2. W świeżej karcie otwórz „Na horyzoncie”, zapisz ocenę `8,3`, wróć do katalogu, a następnie ponownie wejdź w szczegóły. Wybierz „Edytuj ocenę”, zmień wartość i anuluj. Poprzednia ocena powinna pozostać widoczna.
3. Dopisz do adresu katalogu `?demo=guest` i otwórz dowolny film. „Oceń film” powinno otworzyć logowanie. Możesz też dopisać `&demo=guest` do istniejącego adresu szczegółów.
4. Otwórz `pages/movie.html?id=film-cisza-nad-miastem&demo=save-error` na serwerze lokalnym albo dopisz `&demo=save-error` do adresu szczegółów z pliku. Pierwszy zapis po otwarciu widoku zwraca błąd. Ponów zapis bez przeładowywania strony.
5. Otwórz dialog klawiszem Enter. Użyj Tab, Shift+Tab oraz strzałek. Wpisz `10,1` i sprawdź komunikat i blokadę zapisu. Escape powinien zamknąć dialog i przywrócić fokus przyciskowi otwierającemu.

## Integracja z PHP i MariaDB

Poniższe sygnatury opisują funkcje wewnętrzne frontendu. Zespół ustali transport, adresy i format odpowiedzi podczas integracji.

| Funkcja | Dane i odpowiedzialność |
| --- | --- |
| [`loadCatalogPage(query, requestedPage)`](../app/js/movie-catalog-data.js#L62) | PHP sprawdza frazę i numer strony, wyszukuje po tytule, sortuje po liczbie głosów malejąco i zwraca jedną stronę. Widok potrzebuje listy filmów, liczby wszystkich dopasowań i faktycznie wyświetlanej strony. Karta używa ID filmu, tytułu, metadanych, opcjonalnego plakatu i oceny z aktywnej sesji. |
| [`loadMovieDetails(movieId)`](../app/js/movie-catalog-data.js#L77) | PHP sprawdza ID i pobiera film. Widok odczytuje tytuł, metadane, plakat, opis i bieżącą ocenę. Brak filmu mapuje na `null`. Błąd pobrania trafia do stanu z ponowieniem. Uzgodnij mapowanie identyfikatorów demonstracyjnych na identyfikatory z bazy. |
| [`canRateMovies()`](../app/js/movie-rating-data.js#L13) | Produkcyjny interfejs odczytuje stan sesji udostępniony przez PHP. Serwer przy każdej próbie zapisu sprawdza uprawnienia w sesji. Parametr `demo` służy wyłącznie do odtworzenia ścieżek testowych. |
| [`readMovieRating(movie)`](../app/js/movie-rating-data.js#L46) | Ocena pochodzi z rekordów filmu i aktualnego użytkownika. Brak oceny mapuje na `null`. Katalog i szczegóły powinny odczytywać potwierdzony stan z tego samego źródła. |
| [`saveMovieRating(movieId, value, signal)`](../app/js/movie-rating-data.js#L59) | PHP pobiera ID użytkownika z sesji, sprawdza film, waliduje skalę i normalizuje wartość do jednego miejsca po przecinku zgodnie z planem. Dodaje lub aktualizuje jeden rekord dla pary użytkownik–film. Widok ustawia ocenę po potwierdzeniu zapisu i umożliwia ponowienie przy błędzie. `signal` przerywa oczekiwanie po stronie widoku. |

PHP odpowiada za autoryzację, obsługę błędów i dostęp do MariaDB. W bazie obowiązuje unikalność pary `user_id` i `movie_id` w `ratings`. W Sprincie 2 PHP po zapisaniu oceny przekaże sygnał do ML. Awaria przeliczenia preferencji nie powinna blokować zapisu oceny.

## Zgodność i wyniki testów

| Wymaganie lub kryterium | Wynik |
| --- | --- |
| Katalog i szczegóły z planu Sprintu 1 | Weryfikacja na 25 filmach demonstracyjnych. Odczyt produkcyjnego katalogu z bazy pozostaje do integracji. |
| Dodanie i edycja oceny 1,0–10,0 z krokiem 0,1 | Zaliczone na frontendzie. Walidacja serwerowa i trwały zapis pozostają do integracji z PHP. |
| Przeglądanie jako gość i przekierowanie do logowania przy próbie oceny | Zaliczone w demonstracji. Rzeczywista autoryzacja wymaga sesji PHP. |
| Aktualizacja profilu preferencji po zapisie | Kryterium historyjki otwarte. Integracja z ML jest zaplanowana na Sprint 2. |
| Responsywność | Zaliczone dla pięciu istniejących widoków przy siedmiu szerokościach w Chrome. |

Testy wykonano w lokalnym Chrome na Windows, z plików i przez lokalny HTTP. Etap 7 ponownie sprawdził przepływy z etapów 3–6.1.

| ID | Zakres | Sprawdzony wynik | Status |
| --- | --- | --- | --- |
| MR-01 | Etapy 3 i 7, katalog | Sprawdzono sortowanie 25 filmów, paginację 20 + 5, wyszukiwanie z polskimi znakami i bez nich, reset strony oraz brak wyników. Kontrolowane odpowiedzi sprawdziły ładowanie, błąd, ponowienie, pusty katalog i uszkodzony plakat. | Zaliczone |
| MR-02 | Etapy 4 i 7, szczegóły | Sprawdzono dane wszystkich 25 filmów, 8 plakatów, 4 początkowe oceny i 7 czasów trwania. W sześciu wariantach sprawdzono komunikaty dla brakującego, nieprawidłowego lub nieistniejącego ID. Powrót zachował frazę i stronę. Kontrolowane odpowiedzi sprawdziły ładowanie, błąd i ponowienie. | Zaliczone |
| MR-03 | Etapy 5 i 7, oceny | Poprawne wartości 1,0, 5,5, 7,4, 9,9 i 10,0. Odrzucone 0, 0,9, 10,1, 7,45, tekst i puste pole. Sprawdzono oba separatory, zmianę i anulowanie, stan zapisu, błąd, ponowienie i dostęp gościa. | Zaliczone |
| MR-04 | Etapy 6 i 7, nawigacja | Kliknięto wszystkie 25 kart przez HTTP i `file://`. Sprawdzono menu, odnośniki między widokami, bezpośrednie adresy, Wstecz i Dalej oraz spójność oceny po nawigacji. | Zaliczone |
| MR-05 | Etapy 6.1 i 7, UI | Pięć widoków przy 320, 375, 402, 768, 1024, 1366 i 1920 px przy skali 100%. Brak poziomego przewijania. Wszystkie 35 zrzutów z etapu 7 były identyczne z odpowiadającymi zrzutami po etapie 6.1. | Zaliczone |
| MR-06 | Etap 7, dostępność | Sprawdzono etykiety, powiązania ARIA, Tab, Enter, Escape, fokus nad paskiem dolnym oraz jego ograniczenie do dialogu i powrót po zamknięciu. Sprawdzone pary kontrastu obejmowały tekst przycisku, komunikat błędu i tor suwaka. | Zaliczone |
| MR-07 | Etap 7, regresja i kompilacja | Przeszły testy strony głównej, logowania i rejestracji. Formularze z danymi testowymi wykonały 0 żądań i pozostawiły sprawdzone magazyny puste. Wyszukiwarka wyświetliła wpisane znaczniki jako tekst. Chrome bez błędów i ostrzeżeń. Tailwind odtworzył zapisany arkusz. | Zaliczone |
| MR-08 | Weryfikacja systemowa | Produkcyjny katalog, sesja, baza, ML, HTTPS, backup, haszowanie, obciążenie i czytnik ekranu pozostają do oddzielnej weryfikacji. | Nieprzeprowadzone |

## Znane ograniczenia

Zestaw demonstracyjny ma ograniczoną liczbę plakatów i opisów. Oceny dotyczą bieżącej karty przeglądarki, a poprawna sesja i trwały zapis zależą od PHP i MariaDB. Dokumentacja formularzy konta jest dostępna osobno. [Rejestracja](REGISTRATION.md) · [Logowanie](LOGIN.md) · [Strona główna](HOMEPAGE.md)
