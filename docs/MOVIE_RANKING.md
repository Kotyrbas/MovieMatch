# Ranking własnych ocen (FR-08)

Widok „Moje recenzje” pokazuje ocenione filmy, ocenę w skali 1,0–10,0 i datę wystawienia oceny, gdy jest dostępna. Listę można sortować rosnąco i malejąco według oceny lub daty. Domyślna kolejność to najwyższa ocena. Zmiana oceny zachowuje datę jej wystawienia.

## Uruchomienie demonstracji

Otwórz [ranking](../app/pages/ranking.html) w przeglądarce. Prowadzą do niego też odnośniki „Moje recenzje” na stronie głównej, w katalogu i w szczegółach filmu. Na telefonie odnośnik jest w panelu „Więcej”. Wiersz filmu otwiera jego szczegóły, a przycisk z trzema kropkami udostępnia edycję i usunięcie.

Ranking korzysta z tych samych ocen demonstracyjnych co katalog i szczegóły filmu. Zapis działa w `sessionStorage` w obrębie karty. Jeśli pamięć jest zablokowana, zmiany są widoczne w bieżącym widoku. Dotychczas zapisane oceny liczbowe są nadal odczytywane. Gdy starszy zapis nie zawiera daty i film nie ma daty w danych przykładowych, ranking pokazuje ocenę bez daty i umieszcza ją na końcu sortowania po dacie.

| Adres lub akcja | Oczekiwany wynik |
| --- | --- |
| `ranking.html?demo=guest` | Przejście do demonstracyjnego widoku logowania. |
| `ranking.html?demo=load-error` | Pierwsze wczytanie wyświetla błąd. „Spróbuj ponownie” przywraca listę. |
| `ranking.html?demo=save-error` | Pierwszy zapis oceny wyświetla błąd i zachowuje wpisaną wartość. Kolejny zapis może się udać. |
| `ranking.html?demo=delete-error` | Pierwsze potwierdzenie usunięcia wyświetla błąd i zachowuje ocenę. Ponowienie usuwa ocenę. |
| Usuń wszystkie oceny w bieżącej karcie | Widok pokazuje pustą listę i odnośnik do katalogu. |

## Wspólne komponenty

- [ranking.html](../app/pages/ranking.html) używa klas nagłówka, wyszukiwarki, panelu bocznego i nawigacji mobilnej ze Sprintu 1. Układ przełącza nawigację przy 1024 px.
- [movie-rating-dialog.js](../app/js/movie-rating-dialog.js) obsługuje wspólny dialog demonstracyjnych szczegółów i rankingu. Pole liczbowe akceptuje przecinek i kropkę, suwak ma krok 0,1. Po edycji fokus wraca do wiersza filmu. Po usunięciu przechodzi do następnej lub poprzedniej oceny, a przy pustej liście do odnośnika katalogu.
- [input.css](../app/css/input.css) zawiera klasę `rating-dialog` wspólną dla edycji i potwierdzenia usunięcia. Tailwind Standalone CLI generuje arkusz używany przez przeglądarkę.

## Podłączenie widoku PHP

W docelowym `ranking.php` zespół PHP ochroni stronę istniejącą sesją i osadzi treść `#ranking-content` we wspólnych szablonach aplikacji. Należy zachować identyfikatory kontrolek, szablon `#ranking-row` i symbole używane przez dialogi. Wspólny nagłówek ładuje `movie-posters.js`. Po załadowaniu `movie-rating-dialog.js` i `ranking.js` należy wywołać `initializeMovieRanking(root, dataSource)` z danymi bieżącego użytkownika. Atrybut `data-ranking-demo` uruchamia dane demonstracyjne i jest używany w statycznym widoku.

| Operacja adaptera | Kontrakt frontendu |
| --- | --- |
| `load()` | Zwraca listę z polami `id`, `title`, `meta`, `poster`, `rating` oraz `createdAt`. Ocena jest liczbą, data to ciąg ISO 8601 lub `null`, a brak plakatu to `null`. Pusta lista oznacza brak ocen. Błąd odczytu odrzuca obietnicę. Operacja jest ponawiana po powrocie z pamięci historii przeglądarki. |
| `movieHref(movieId)` | Zwraca lokalny adres szczegółów. Dla danych z MariaDB używa `movie.php?id=…` i wartości `movies.id`. |
| `save(movieId, value, signal)` | Wysyła POST do istniejącego `rate_movie.php` z ID filmu, oceną, tokenem CSRF i nagłówkiem `Accept: application/json`. Po sukcesie zwraca liczbę z odpowiedzi `rating`. |
| `remove(movieId)` | Wysyła POST do przewidzianego w specyfikacji `delete_rating.php` z ID filmu i tokenem CSRF. Obietnica rozwiązuje się po potwierdzonym usunięciu, a przy błędzie jest odrzucana. |

Sprawdzenie sesji i CSRF, ograniczenie odczytu i zapisu do zalogowanego użytkownika, obsługa HTTP 401 i integracja z ML należą do zespołu PHP. Komunikaty przekazane do frontendu są wstawiane jako tekst. Link w nawigacji produkcyjnej należy włączyć po udostępnieniu chronionego widoku. Ścieżki integracji opisuje [specyfikacja Sprintu 2](SPRINT_2_SPEC.md#zadanie-c--scrum-14-ranking-własnych-ocen-filmów-fr-08).

## Weryfikacja frontendu

| Obszar | Wynik w lokalnym Chrome |
| --- | --- |
| Lista i sortowanie | Sprawdzono cztery tryby, wartości ocen, zastępnik plakatu i odczyt wcześniej zapisanej oceny liczbowej. |
| Edycja i usuwanie | Sprawdzono walidację kroku 0,1, synchronizację pola z suwakiem, zapis, anulowanie, błędy z ponowieniem oraz pustą listę po usunięciu ostatniej oceny. |
| Stany i regresja FR-04 | Sprawdzono oczekiwanie i ponowne wczytanie, tryb gościa oraz zgodność ocen między rankingiem, katalogiem i szczegółami filmu. |
| Responsywność | Przy 320, 375, 402, 768, 1024, 1366 i 1920 px lista mieściła się w oknie i przełączała nawigację przy 1024 px. Położenie wspólnych kontrolek porównano z katalogiem przy 402 i 1366 px. |
| Klawiatura i przejścia | Sprawdzono Enter, Escape, Tab, Shift+Tab, powrót fokusu oraz przejścia z menu profilu i mobilnego panelu „Więcej”. |
| Uruchomienie i konsola | Demonstracja działała przez lokalny HTTP i po otwarciu pliku. Konsola testowych widoków nie zgłosiła błędów. Tailwind Standalone CLI 4.3.5 przebudował arkusz. |

Testy dotyczyły wyłącznie frontendu demonstracyjnego. Rzeczywista sesja, odczyt własnych ocen i zapis do bazy wymagają integracji z PHP i osobnych testów.

---

## Docelowe wdrożenie PHP (`app/ranking.php` i `app/my_reviews.php`)

- **Ranking ocen ([`app/ranking.php`](../app/ranking.php) + [`app/js/ranking-php.js`](../app/js/ranking-php.js)):** chroniony widok z sortowaniem po ocenie/dacie, edycją oceny przez `rate_movie.php` i usuwaniem przez [`app/delete_rating.php`](../app/delete_rating.php) (każda zmiana wywołuje fail-safe przeliczenie wektora ML).
- **Moje recenzje ([`app/my_reviews.php`](../app/my_reviews.php) + [`app/js/my-reviews.js`](../app/js/my-reviews.js)):** rozszerzony widok ocen wraz z opcjonalną treścią recenzji (`ratings.review_text`, migracja `008`), filtrem „Tylko z treścią recenzji” (`?with_text=1`) oraz statystykami użytkownika.
