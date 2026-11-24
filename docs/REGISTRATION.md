# Rejestracja użytkownika

Otwórz [formularz](../app/pages/register.html) w przeglądarce. Katalog `app/pages/` zawiera statyczne podstrony. Skrypty, style i zasoby pozostają odpowiednio w `app/js/`, `app/css/` i `app/assets/`. Widok korzysta z lokalnego Tailwind CSS i fontu Inter. Punktem odniesienia są [plansza komputerowa](atlas_moviematch/03-rejestracja-logowanie-ankieta-desktop.png), [plansza mobilna](atlas_moviematch/04-rejestracja-logowanie-ankieta-mobile.png) i [FR-02 w planie](PLAN_DZIALANIA.md#zadanie-1-rejestracja-konta-fr-02).

Formularz sprawdza obecność danych, format e-maila i zgodność haseł. Powtórzenie hasła wynika z planu. Minimalną długość hasła ma ustalić zespół. Poprawne dane wywołują komunikat o gotowości formularza.

W `app/js/register.js` po walidacji podłącz uzgodnioną wysyłkę danych `email`, `username` i `password`. Powtórzenie służy do porównania w widoku. Błędy przypisane do pól pokaż funkcją `showFieldError`, a komunikat ogólny w `registration-status`. PHP odpowiada za walidację, unikalność konta i potwierdzenie rejestracji. Automatyczne przejście do logowania zależy od potwierdzonego wyniku. Link „Zaloguj się” otwiera [widok logowania](../app/pages/login.html).

Po zmianie klas zbuduj CSS z głównego katalogu repozytorium.

```powershell
.\tools\tailwindcss.exe -i .\app\css\input.css -o .\app\css\output.css
```

## Bezpieczeństwo formularza

W trybie demonstracyjnym aplikacja sprawdza dane wewnątrz formularza. Przy wyłączonym JavaScripcie przycisk wysyłki pozostaje nieaktywny. Weryfikacja unikalności konta i potwierdzenie rejestracji wymagają integracji z PHP.

## Testy przeglądu końcowego

Testy przeprowadzono w lokalnym Chrome na Windows. Formularz otwarto z pliku, a test przechowywania danych powtórzono przez lokalny serwer statyczny z danymi testowymi.

| ID | Test | Sprawdzony wynik | Status |
| --- | --- | --- | --- |
| RG-01 | Pola FR-02 i planu | Adres e-mail, nazwa użytkownika, hasło i potwierdzenie mają unikalne ID, etykiety i powiązane komunikaty. Dane formularza zawierają `email`, `username` i `password`. | Zaliczone |
| RG-02 | Responsywność | Przy 320, 390, 402, 768, 1024, 1366 i 1920 px pola mieszczą się w obszarze widoku, mają co najmniej 44 px wysokości, a lokalny Inter jest załadowany. | Zaliczone |
| RG-03 | Walidacja | Puste pola, błędny e-mail i różne hasła pokazują polskie komunikaty. Fokus trafia do pierwszego błędu, a poprawienie wartości usuwa oznaczenie. | Zaliczone |
| RG-04 | Klawiatura i logowanie | Link „Zaloguj się” przyjmuje fokus i otwiera widok logowania po naciśnięciu Enter. Po zmianie odnośnika ponowiono testy walidacji i porównano zrzuty rejestracji przy 402 i 1366 px. | Zaliczone |
| RG-05 | Wysyłka i przechowywanie danych | Po poprawnym wypełnieniu formularza przez lokalny HTTP zarejestrowano 0 żądań. Local Storage, Session Storage, cookies, IndexedDB i Cache Storage były puste. Po przeładowaniu pola haseł były puste. | Zaliczone |
| RG-06 | Wyłączony JavaScript | Przycisk pozostał nieaktywny. Enter w wypełnionym formularzu nie wysłał żądania. | Zaliczone |
| RG-07 | Regresja strony głównej | Zrzuty przy 402 i 1366 px były zgodne piksel w piksel z wersją sprzed dodania rejestracji. Przełączenie rekomendacji działało. | Zaliczone |
| RG-08 | Kompilacja i konsola | Tailwind CLI 4.3.5 odtworzył zapisany CSS. Konsola Chrome podczas testów rejestracji i strony głównej była czysta. | Zaliczone |
