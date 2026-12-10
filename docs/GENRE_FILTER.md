# Filtrowanie katalogu po gatunkach (FR-09)

Otwórz [katalog demonstracyjny](../app/pages/movies.html) albo wybierz „Kategorie” w nawigacji. Przycisk „Filtry” pokazuje liczbę aktywnych gatunków i otwiera listę wszystkich 19 opcji. Szybkie skróty stosują wybór od razu. W panelu można wybrać kilka gatunków i zatwierdzić je przyciskiem „Pokaż wyniki”. Escape lub „Zamknij filtry” odrzuca niezastosowane zmiany.

Film pojawia się na liście, jeśli pasuje do frazy tytułu i należy do **co najmniej jednego** z wybranych gatunków. Zmiana gatunków wraca na pierwszą stronę. „Wyczyść filtry” zachowuje frazę wyszukiwania. Gdy wybrane gatunki i fraza nie dają dopasowania, przycisk czyszczenia jest dostępny bezpośrednio pod komunikatem. W trybie demonstracyjnego gościa (`?demo=guest`) działają te same filtry.

## Stan katalogu w adresie

| Parametr | Znaczenie |
| --- | --- |
| `q` | Fragment tytułu filmu. Wyszukiwanie uwzględnia wpisy bez polskich znaków. |
| `genres[]` | Powtarzalny identyfikator gatunku. W demonstracji `17` oznacza Thriller, a `7` Dramat. Nieznane i powtórzone wartości są pomijane. |
| `page` | Numer strony wyników. Brak parametru oznacza pierwszą stronę. |
| `#filters` | Otwiera panel gatunków po przejściu z nawigacji. |

Przykładowy [wynik dla „morze” po wybraniu thrillera](../app/pages/movies.html?q=morze&genres%5B%5D=17) zawiera „Zimne morze”. Po wybraniu komedii dla tej samej frazy katalog pokazuje pusty stan. Wyszukiwanie z aktywnym filtrem wysyła wybrane gatunki razem z nową frazą. Szczegóły filmu przekazują frazę, gatunki i numer strony do odnośnika „Wróć do katalogu”.

Przy uruchomieniu przez HTTP zmiany filtrów tworzą wpisy w historii przeglądarki. Wstecz i Dalej odtwarzają wybór i wyniki. Po otwarciu katalogu jako pliku zmiana filtrów otwiera odpowiedni adres katalogu. Układ jest wspólny dla obu trybów.

## Pliki i integracja z PHP

- [catalog-filters.js](../app/js/catalog-filters.js) tworzy skróty, wypełnia formularz panelu, przywraca fokus i przekazuje zatwierdzony wybór. Inicjalizacja `initializeCatalogFilters({ genreOptions, quickGenreIds, onChange })` przyjmuje listę opcji `{ id, name }`, identyfikatory skrótów i procedurę zastosowania filtrów.
- [movies.js](../app/js/movies.js) synchronizuje filtry w adresie, wyszukiwarce, paginacji i linkach do filmów. [movie.js](../app/js/movie.js) odtwarza kontekst katalogu w linku powrotnym i wyszukiwarce szczegółów.
- [movie-genres.js](../app/js/movie-genres.js) udostępnia listę gatunków i ich identyfikatory z danych startowych katalogowi oraz demonstracyjnej ankiecie. [movie-catalog-data.js](../app/js/movie-catalog-data.js) filtruje w `loadCatalogPage(query, requestedPage, genreIds)` przed przeliczeniem liczby stron. Pominięcie trzeciego argumentu pozostawia wyszukiwanie po tytule.

W docelowym widoku `movies.php` zespół PHP przekazuje aktualne `genres.id`, polskie etykiety, frazę, stronę i liczbę dopasowań. Zmiana filtrów i formularz wyszukiwania przekazują `q` oraz `genres[]` metodą GET. Paginacja dodaje `page`, a przejście do `movie.php` zachowuje te trzy parametry na potrzeby powrotu. Serwer waliduje gatunki i filtruje przed paginacją według relacji `movie_genres`. UI panelu i etykiety mogą korzystać z kodu demonstracji po przekazaniu opcji z właściwej bazy. Identyfikatory przykładowe odpowiadają [danym startowym repozytorium](../database/seed_sample.sql). [Specyfikacja Sprintu 2](SPRINT_2_SPEC.md#zadanie-b--scrum-21-filtrowanie-filmów-po-gatunkach-fr-09)

## Weryfikacja frontendu

| Obszar | Wynik w lokalnym Chrome |
| --- | --- |
| Filtrowanie | Sprawdzono siedem skrótów, pełną listę 19 gatunków, wybór kilku opcji, pusty wynik, czyszczenie i tryb gościa. |
| Adres i wyniki | Sprawdzono zachowanie frazy, gatunków i strony przy powrocie ze szczegółów, reset paginacji, historię przeglądarki i wyszukiwanie bez polskich znaków. |
| Układ i klawiatura | Katalog i panel sprawdzono przy 320, 375, 402, 768, 1024, 1366 i 1920 px. Sprawdzono Enter, Escape, Tab, Shift+Tab i powrót fokusu po zamknięciu panelu. |
| Błędy i regresja | Sprawdzono błąd odczytu z ponowieniem, pominięcie spóźnionej odpowiedzi oraz katalog, szczegóły i ranking. |
| Uruchomienie i konsola | Demonstracja działała przez lokalny HTTP i po otwarciu pliku. Konsola testowych widoków była czysta. Tailwind Standalone CLI 4.3.5 przebudował arkusz. |

Testy dotyczyły wyłącznie frontendu demonstracyjnego. Zapytania do PHP i MariaDB pozostają do sprawdzenia podczas integracji.

---

## Docelowe wdrożenie PHP (`app/movies.php`)

- Katalog produkcyjny w [`app/movies.php`](../app/movies.php) (wspierany przez [`app/js/movies-php.js`](../app/js/movies-php.js) i [`app/js/catalog-filters.js`](../app/js/catalog-filters.js)) obsługuje filtrowanie wielogatunkowe (`genres[]`), wyszukiwanie po tytule (`q`), paginację (`page`) oraz przełącznik **„Tylko nieocenione”** (`unrated=1`) dla zalogowanych użytkowników.
- Przycisk **„Filtry”** i szybkie skróty gatunków są dostępne bezpośrednio na stronie katalogu `movies.php` (pozycja „Kategorie” została usunięta z lewego panelu nawigacji, aby nie dublować filtrów).
