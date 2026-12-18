# Ranking własnych ocen (FR-08)

Zalogowany użytkownik otwiera [„Moje recenzje”](../app/my_reviews.php) z menu profilu. Widok pokazuje filmy od najnowszej oceny. Aby zobaczyć ranking, wybierz „Najwyższa ocena” lub otwórz `my_reviews.php?sort=rating_desc`. Stary adres `ranking.php` przekierowuje na tę samą listę. Parametr `with_text=1` ogranicza wyniki do wpisów z treścią recenzji.

Skrypt [my-reviews.js](../app/js/my-reviews.js) obsługuje sortowanie, edycję i usuwanie. Ocena od 1,0 do 10,0 ma krok 0,1. [rate_movie.php](../app/rate_movie.php) aktualizuje istniejący wpis z zachowaniem daty wystawienia. [delete_rating.php](../app/delete_rating.php) usuwa ocenę razem z recenzją. Po obu operacjach PHP zleca przeliczenie wektora preferencji.

## Archiwalna demonstracja frontendu

Poniższy opis i wyniki testów dotyczą prototypu z etapu 1. Obecna wersja aplikacji używa widoku PHP opisanego powyżej.

Otwórz `ranking.html` w przeglądarce. Prowadzą do niego też odnośniki „Moje recenzje” na stronie głównej, w katalogu i w szczegółach filmu. Na telefonie odnośnik jest w panelu „Więcej”. Wiersz filmu otwiera jego szczegóły, a przycisk z trzema kropkami udostępnia edycję i usunięcie.

Ranking korzysta z tych samych ocen demonstracyjnych co katalog i szczegóły filmu. Zapis działa w `sessionStorage` w obrębie karty. Jeśli pamięć jest zablokowana, zmiany są widoczne w bieżącym widoku. Dotychczas zapisane oceny liczbowe są nadal odczytywane. Gdy starszy zapis nie zawiera daty i film nie ma daty w danych przykładowych, ranking pokazuje ocenę bez daty i umieszcza ją na końcu sortowania po dacie.

| Adres lub akcja | Oczekiwany wynik |
| --- | --- |
| `ranking.html?demo=guest` | Przejście do demonstracyjnego widoku logowania. |
| `ranking.html?demo=load-error` | Pierwsze wczytanie wyświetla błąd. „Spróbuj ponownie” przywraca listę. |
| `ranking.html?demo=save-error` | Pierwszy zapis oceny wyświetla błąd i zachowuje wpisaną wartość. Kolejny zapis może się udać. |
| `ranking.html?demo=delete-error` | Pierwsze potwierdzenie usunięcia wyświetla błąd i zachowuje ocenę. Ponowienie usuwa ocenę. |
| Usuń wszystkie oceny w bieżącej karcie | Widok pokazuje pustą listę i odnośnik do katalogu. |

## Wspólne komponenty

- `ranking.html` używa klas nagłówka, wyszukiwarki, panelu bocznego i nawigacji mobilnej ze Sprintu 1. Układ przełącza nawigację przy 1024 px.
- [movie-rating-dialog.js](../app/js/movie-rating-dialog.js) obsługuje wspólny dialog demonstracyjnych szczegółów i rankingu. Pole liczbowe akceptuje przecinek i kropkę, suwak ma krok 0,1. Po edycji fokus wraca do wiersza filmu. Po usunięciu przechodzi do następnej lub poprzedniej oceny, a przy pustej liście do odnośnika katalogu.
- [input.css](../app/css/input.css) zawiera klasę `rating-dialog` wspólną dla edycji i potwierdzenia usunięcia. Tailwind Standalone CLI generuje arkusz używany przez przeglądarkę.

### Pierwotny plan integracji prototypu z PHP

W prototypie zakładano ochronę strony sesją i osadzenie treść `#ranking-content` we wspólnych szablonach aplikacji. Należy zachować identyfikatory kontrolek, szablon `#ranking-row` i symbole używane przez dialogi. Wspólny nagłówek ładuje `movie-posters.js`. Po załadowaniu `movie-rating-dialog.js` i `ranking.js` należy wywołać `initializeMovieRanking(root, dataSource)` z danymi bieżącego użytkownika. Atrybut `data-ranking-demo` uruchamia dane demonstracyjne i jest używany w statycznym widoku.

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
