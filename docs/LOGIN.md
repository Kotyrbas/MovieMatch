# Logowanie użytkownika

Otwórz [formularz logowania](../app/pages/login.html) w przeglądarce. Widok korzysta z lokalnego fontu Inter, wspólnych stylów Tailwind CSS v4 i Vanilla JavaScript. Na telefonie formularz jest osadzony bezpośrednio na tle, a od 768 px znajduje się w karcie. Etykiety pól pozostają widoczne po wpisaniu danych. Punktem odniesienia są [plansza komputerowa](atlas_moviematch/03-rejestracja-logowanie-ankieta-desktop.png) i [plansza mobilna](atlas_moviematch/04-rejestracja-logowanie-ankieta-mobile.png).

## Funkcjonalność i pliki

- `app/pages/login.html` zawiera formularz, odnośnik do rejestracji i powrót na stronę główną przez logo.
- `app/js/login.js` sprawdza obecność e-maila lub nazwy użytkownika oraz hasła, pokazuje błędy po polsku i przenosi fokus do pierwszego błędnego pola.
- `app/css/input.css` definiuje wspólne pole obu formularzy i style używane przez widok. Tailwind zapisuje skompilowane style w `app/css/output.css`.
- `app/pages/register.html` prowadzi do logowania przez odnośnik „Zaloguj się”.

Na stronie demonstracyjnej wybierz „Uruchom demo logowania”, aby przejść do [ankiety preferencji](../app/pages/survey.html). Odnośnik działa bez podawania loginu i hasła. Po ukończeniu ankiety prowadzi do Startu na podstawie stanu zapisanego w tej przeglądarce. Przebieg i scenariusze testowe opisuje [dokumentacja FR‑01](ONBOARDING_SURVEY.md).

[FR-03](PLAN_DZIALANIA.md#zadanie-2-logowanie-i-wylogowanie-fr-03) przewiduje jedno pole na identyfikator i jedno na hasło. Typ tekstowy identyfikatora pozwala wprowadzić oba rodzaje danych. Przeglądarka sprawdza wymagane wartości, a poprawność danych konta oceni PHP. Widok pokazuje informację o dostępności logowania po podłączeniu serwera.

Po zmianie klas uruchom kompilację z głównego katalogu repozytorium.

~~~powershell
.\tools\tailwindcss.exe -i .\app\css\input.css -o .\app\css\output.css
~~~

## Integracja z PHP

Statyczny `login.html` używa blokady `form-action 'none'` i nie przekazuje danych logowania. Formularz z `login.php` jest oznaczony jako `data-php-form` i wysyła `login_lub_email`, `password` oraz token CSRF. Skrypt przechodzi pod adres `redirect` zwrócony przez PHP po sukcesie.

PHP odpowiada za weryfikację konta, sesję i dalsze przekierowanie. Integracja FR‑01 wymaga, aby po zalogowaniu `login.php` sprawdził `user_onboarding_surveys.is_completed` i zwrócił `survey.php`, gdy ankieta czeka na ukończenie. Ta decyzja powinna obowiązywać w odpowiedzi JSON i przekierowaniu HTTP. Widok `survey.php` może wykorzystać układ i kontrolki z demonstracji, otrzymując rzeczywiste `genres.id`, polskie nazwy oraz filmy z `movie_genres`. Zapis wymaga tokena CSRF, a użytkownika identyfikuje sesja PHP. Sposób przekazania listy kandydatów i format przesyłania opcjonalnych odpowiedzi pozostają do uzgodnienia. [Specyfikacja FR‑01](SPRINT_2_SPEC.md#zadanie-a--scrum-19-początkowa-ankieta-preferencji-fr-01)

## Testy

Testy wykonano w lokalnym Chrome na Windows. Do sprawdzenia żądań i pamięci przeglądarki użyto lokalnego serwera statycznego oraz danych testowych.

| ID | Test | Sprawdzony wynik | Status |
| --- | --- | --- | --- |
| LG-01 | Responsywność i zasoby | Przy 320, 375, 402, 768, 1024, 1366 i 1920 px formularz mieści się w obszarze widoku, pola mają co najmniej 44 px wysokości, a lokalny Inter i arkusz CSS ładują się. | Zaliczone |
| LG-02 | Walidacja | Puste pola i identyfikator złożony ze spacji pokazują odpowiednie błędy. Poprawienie pola usuwa oznaczenie. Poprawny e-mail oraz nazwa użytkownika z hasłem wywołują komunikat o dostępności logowania po integracji. | Zaliczone |
| LG-03 | Klawiatura i nawigacja | Tab prowadzi przez logo, pola, przycisk i odnośnik rejestracji z widocznym fokusem. Enter uruchamia walidację lub wskazany odnośnik. Rejestracja i logowanie prowadzą do siebie, a logo do strony głównej. | Zaliczone |
| LG-04 | Wysyłka i pamięć | Z danymi testowymi przez HTTP formularz nie wysłał żądania. Local Storage, Session Storage, cookies, IndexedDB i Cache Storage pozostawały puste. Po przeładowaniu pole hasła było puste. | Zaliczone |
| LG-05 | Wyłączony JavaScript | Przycisk pozostał nieaktywny, Enter w wypełnionym formularzu nie wysłał żądania, a odnośnik do rejestracji działał. | Zaliczone |
| LG-06 | Regresja rejestracji | Zrzuty przy 402 i 1366 px są zgodne piksel w piksel z wersją sprzed zmian. Walidacja pustych pól i hasła działa, a odnośnik otwiera logowanie. | Zaliczone |
| LG-07 | Regresja strony głównej | Porównano zrzuty przy 402 i 1366 px. Różnice ograniczyły się do wygładzania krawędzi okładki. Menu profilu, nawigacja mobilna i rekomendacja działają. | Zaliczone |
| LG-08 | Kompilacja i konsola | Tailwind CLI wygenerował arkusz użyty w testach, a Chrome nie zgłosił błędów ani ostrzeżeń przy zwykłym użyciu sprawdzanych widoków. | Zaliczone |

