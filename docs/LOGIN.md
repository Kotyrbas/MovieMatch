# Logowanie użytkownika

Otwórz [formularz logowania](../app/pages/login.html) w przeglądarce. Widok korzysta z lokalnego fontu Inter, wspólnych stylów Tailwind CSS v4 i Vanilla JavaScript. Na telefonie formularz jest osadzony bezpośrednio na tle, a od 768 px znajduje się w karcie. Etykiety pól pozostają widoczne po wpisaniu danych. Punktem odniesienia są [plansza komputerowa](atlas_moviematch/03-rejestracja-logowanie-ankieta-desktop.png) i [plansza mobilna](atlas_moviematch/04-rejestracja-logowanie-ankieta-mobile.png).

## Funkcjonalność i pliki

- `app/pages/login.html` zawiera formularz, odnośnik do rejestracji i powrót na stronę główną przez logo.
- `app/js/login.js` sprawdza obecność e-maila lub nazwy użytkownika oraz hasła, pokazuje błędy po polsku i przenosi fokus do pierwszego błędnego pola.
- `app/css/input.css` definiuje wspólne pole obu formularzy i style używane przez widok. Tailwind zapisuje skompilowane style w `app/css/output.css`.
- `app/pages/register.html` prowadzi do logowania przez odnośnik „Zaloguj się”.

[FR-03](PLAN_DZIALANIA.md#zadanie-2-logowanie-i-wylogowanie-fr-03) przewiduje jedno pole na identyfikator i jedno na hasło. Typ tekstowy identyfikatora pozwala wprowadzić oba rodzaje danych. Przeglądarka sprawdza wymagane wartości, a poprawność danych konta oceni PHP. Widok pokazuje informację o dostępności logowania po podłączeniu serwera.

Po zmianie klas uruchom kompilację z głównego katalogu repozytorium.

~~~powershell
.\tools\tailwindcss.exe -i .\app\css\input.css -o .\app\css\output.css
~~~

## Integracja z PHP

W procedurze wysyłki w `app/js/login.js` podłącz obsługę wskazanych w planie pól `login_lub_email` i `password`. Dopiero podczas integracji skonfiguruj przesyłanie formularza i zastąp blokadę `form-action 'none'`. Obecnie formularz anuluje wysyłkę i nie zapisuje danych w pamięci przeglądarki. Blokada formularza i początkowo nieaktywny przycisk działają również przy wyłączonym JavaScripcie.

PHP odpowiada za sprawdzenie konta, weryfikację hasła, sesję i dalsze przekierowanie. Komunikat „Nieprawidłowy login lub hasło” pokaż w `login-status` po odrzuceniu danych przez serwer. Do uzgodnienia przed integracją pozostają sposób wysyłki i prezentacji odpowiedzi oraz docelowe przejście po zalogowaniu, w tym przekierowanie do ankiety po jej wdrożeniu. HTTPS, ochrona sesji, haszowanie haseł i wylogowanie należą do wdrożenia backendowego.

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

