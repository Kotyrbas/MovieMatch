# Rekomendacje indywidualne (FR-11)

Karta „Co dziś oglądamy?” na [demonstracyjnej stronie głównej](../app/index.html) pokazuje film, plakat lub zastępnik, metadane, procent dopasowania i powód rekomendacji. „Pokaż film” prowadzi do istniejących szczegółów. „Pokaż inną propozycję” zapisuje odrzucenie i pobiera następny tytuł w tym samym widoku.

W czasie zapisu pierwsze kliknięcie blokuje kolejne. Błąd zapisu zostawia bieżący film i pozwala ponowić akcję. Jeśli odrzucenie zostało zapisane, a odczyt następnej propozycji zawiedzie, poprzednia karta znika. „Spróbuj ponownie” ponawia wtedy sam odczyt. Brak kandydatów pokazuje opcję „Zresetuj odrzucenia”. Reset przywraca do puli odrzucone tytuły z zachowaniem wykluczenia filmów, które użytkownik ocenił.

## Sprawdzenie demonstracji

| Adres lub akcja | Oczekiwany wynik |
| --- | --- |
| `index.html` | Zobacz pierwszą rekomendację i odrzuć ją, aby przejść do następnej. Po wyczerpaniu propozycji możesz zresetować odrzucenia. |
| `index.html?demo=guest` | Karta pokazuje popularny film, przejście do szczegółów i odnośnik rejestracji. |
| `index.html?demo=recommendation-load-error` | Pierwsze pobranie kończy się błędem. Ponowienie pobiera propozycję. |
| `index.html?demo=recommendation-reject-error` | Pierwsza próba odrzucenia kończy się błędem. Karta umożliwia ponowienie. |
| `index.html?demo=recommendation-next-error` | Pierwsze pobranie po odrzuceniu kończy się błędem. Ponowienie pobiera kolejny film z zachowaniem odrzucenia. |
| `index.html?demo=recommendation-reset-error` | Po wyczerpaniu kandydatów pierwsza próba resetu kończy się błędem. Ponowienie przywraca pulę. |
| `index.html?demo=recommendation-no-poster` | Karta używa zastępnika plakatu. |
| Oceń rekomendowany film w szczegółach i wróć | Ranking ocen oraz rekomendacje korzystają z tych samych demonstracyjnych ocen. Oceniony tytuł wypada z puli propozycji. |

Odrzucenia są przechowywane w `sessionStorage` w obrębie karty, podobnie jak oceny demonstracyjne. Przy zablokowanej pamięci odrzucenia działają w bieżącym widoku. Do pierwszego sprawdzenia scenariusza z dwiema propozycjami użyj świeżej karty lub przed testem zresetuj odrzucenia.

## Pliki i wspólny układ

- [personal-recommendations.js](../app/js/personal-recommendations.js) obsługuje kartę, jej stany oraz powrót fokusu po zmianie propozycji. Obraz na telefonie jest nad treścią, od 768 px obok niej.
- [home-data.js](../app/js/home-data.js) rozszerza istniejący adapter o zapis i reset odrzuceń. Źródło demonstracyjne korzysta z istniejących filmów i ocen.
- [main.js](../app/js/main.js) inicjalizuje kartę i renderuje popularne filmy z katalogu demonstracyjnego. Dotychczasowy przycisk „Seans grupowy” znajduje się pod listą grup.

## Podłączenie widoku PHP

Zespół PHP osadza sekcję `#home-recommendations` z [index.html](../app/index.html) w docelowym `index.php`, używając wspólnego nagłówka i nawigacji. Do karty wystarczą skrypty `home-data.js` i `personal-recommendations.js` oraz wywołanie `initializePersonalRecommendations(root, dataSource, options)`. `main.js` inicjalizuje wyłącznie statyczną stronę demonstracyjną. Aplikacja PHP przekazuje `guest`, `guestFilm` i właściwy odnośnik rejestracji oraz buduje `dataSource` przez `createHomeDataSource(requests)`.

| Operacja adaptera | Kontrakt frontendu |
| --- | --- |
| `recommendation(currentId)` | GET `api/recommendation.php`. Funkcja `decode(response)` sprawdza odpowiedź i zwraca dane filmu lub `null`, gdy nie ma kandydatów. Mapowanie obejmuje `poster → cover` oraz `details_url → detailsUrl`. Pola `match`, `meta` i `reason` mogą zostać pominięte. |
| `rejectRecommendation(movieId)` | POST `api/reject_movie.php` z `movie_id` i `csrf_token`. Po potwierdzeniu zwraca opcjonalny następny film, jawne `null` dla pustej puli albo `undefined`, gdy frontend ma wykonać osobny GET. |
| `resetRecommendations()` | POST `api/reject_movie.php` z `action=reset` i `csrf_token`. Interpretacja wyniku jest taka sama jak przy odrzuceniu. |

Odrzucony POST pozostawia możliwość ponowienia akcji. Po potwierdzonym POST i błędzie kolejnego GET widok ponawia wyłącznie GET. HTTP 401 przełącza kartę na kontekst gościa. Odpowiedzi powinny wskazywać szczegóły w obrębie origin aplikacji. Procent dopasowania jest prezentowany z danych serwera, z pominięciem pola, gdy serwer go nie podaje.

Serwer odpowiada za uprawnienia, potwierdzenie odrzuceń i wykluczenie filmów ocenionych, oznaczonych jako obejrzane w ankiecie oraz odrzuconych. PHP uzupełnia metadane i obsługuje niedostępność ML zgodnie ze [specyfikacją Sprintu 2](SPRINT_2_SPEC.md#zadanie-d--scrum-15-dobieranie-indywidualnie-filmu-fr-11--integracja-z-ml). Frontend działa na danych przekazanych przez PHP.

## Weryfikacja frontendu

| Obszar | Wynik w lokalnym Chrome |
| --- | --- |
| Rekomendacje i oceny | Sprawdzono pobranie pierwszej i kolejnej propozycji, zapis odrzucenia po odświeżeniu, reset oraz wykluczenie tytułu ocenionego w szczegółach filmu. |
| Stany i błędy | Sprawdzono oczekiwanie przy odrzucaniu, blokadę podwójnego kliknięcia, brak propozycji, zastępnik plakatu i błędy pobrania, odrzucenia i resetu. Po potwierdzonym odrzuceniu test ponowienia odczytu zachował zapisane odrzucenie. |
| Układ i klawiatura | Karta mieściła się w oknie przy 320, 375, 402, 768, 1024, 1366 i 1920 px. Sprawdzono mobilny kadr, zmianę nawigacji przy 1024 px, Enter i fokus po odrzuceniu oraz przejście fokusu do resetu przy pustej puli. |
| Nawigacja i regresja | Sprawdzono kartę gościa i przejścia do szczegółów, otwarcie dotychczasowego podglądu grupy, menu profilu oraz działanie rankingu. |
| Uruchomienie i konsola | Demonstracja działała przez lokalny HTTP i po otwarciu pliku. Konsola testowych widoków była czysta. Tailwind Standalone CLI 4.3.5 przebudował arkusz. |

Odpowiedzi HTTP 401 i `recommendation: null` sprawdzono na poziomie adaptera przez podstawioną odpowiedź `fetch()`. Połączenie z rzeczywistą sesją PHP, MariaDB i ML pozostaje etapem integracji.

---

## Docelowe wdrożenie PHP (`index.php` + `recommendations.php`)

W produkcyjnej aplikacji PHP rekomendacje indywidualne zostały rozszerzone z pojedynczej karty na **widok listy/siatki** (z wykorzystaniem tego samego silnika ML `ml-service/` zwracającego do 50 posortowanych propozycji w jednym zapytaniu):

- **Strona główna ([app/index.php](../app/index.php)):**
  - Dla zalogowanego użytkownika wyświetla zwarty **podgląd Top 4** najlepiej dopasowanych filmów (siatka `2` kolumny na telefonie, `3` na tablecie, `4` na desktopie; plakaty w pionowych proporcjach `2:3`) oraz przycisk **„Wszystkie polecane”** prowadzący do `recommendations.php`.
  - Dla Gościa wyświetla wyróżniony popularny film z katalogu (plakat `2:3`) i przycisk „Załóż konto”.
- **Podstrona „Polecane” ([app/recommendations.php](../app/recommendations.php)):**
  - Dostępna z paska bocznego na desktopie, z mobilnego menu **„Odkrywaj”** oraz menu profilu; wymaga logowania (`require_login('recommendations.php')`).
  - Wyświetla startowo **8 polecanych filmów** z przyciskiem **„Pokaż więcej polecanych (+8)”** (do 48 pozycji — użytkownik widzi zarówno poprzednie, jak i nowo doładowane propozycje) oraz **„Zwiń listę”**; stan rozwinięcia zapamiętywany jest w `sessionStorage` przy powrocie ze szczegółów filmu.
- **Ukrywanie, cofanie i reset ([app/js/home-php.js](../app/js/home-php.js), [app/api/recommendation.php](../app/api/recommendation.php), [app/api/reject_movie.php](../app/api/reject_movie.php)):**
  - Każda karta ma dyskretny przycisk **`✕`** („Nie interesuje mnie”), który zapisuje odrzucenie w `user_rejected_movies` (`action=reject`), wsuwa kolejny film z puli i wyświetla pasek **„Ukryto film … [Cofnij]”** (`action=unreject`).
  - Gdy użytkownik odrzucił wcześniej filmy, w nagłówku dostępny jest przycisk **„Przywróć odrzucone (N)”** (`action=reset`).
