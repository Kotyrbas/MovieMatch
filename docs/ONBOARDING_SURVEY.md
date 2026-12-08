# Ankieta początkowa preferencji filmowych (FR‑01)

Po pierwszym logowaniu ankieta SCRUM‑19 prowadzi do wyboru ulubionych gatunków, opcjonalnych opinii o filmach i powrotu na stronę główną. W aplikacji PHP preferencje są zapisywane na koncie. Demonstracja statyczna zapisuje wybory w przeglądarce. [Specyfikacja Sprintu 2](SPRINT_2_SPEC.md#zadanie-a--scrum-19-początkowa-ankieta-preferencji-fr-01)

## Ankieta w aplikacji PHP

1. Zaloguj się na konto z nieukończoną ankietą. [login.php](../app/login.php) przekieruje do [survey.php](../app/survey.php). Gość otwierający ankietę trafia do logowania. Po zakończeniu ankiety logowanie prowadzi na Start lub pod zwalidowany adres `next`, a ponowne wejście na ankietę prowadzi na Start.
2. Wybierz co najmniej trzy gatunki. PHP podaje lokalne identyfikatory `genres.id` i polskie nazwy posortowane alfabetycznie. Formularz ma token CSRF. Przy wyłączonym JavaScripcie można zapisać same gatunki.
3. „Dalej” wywołuje `GET survey.php?sample_movies=1&genres[]=...`. Backend wybiera po **5 najpopularniejszych unikalnych filmów dla każdego wybranego gatunku** (pogrupowanych pod nagłówkami gatunków, np. 3 gatunki → do 15 filmów; film należący do kilku wybranych gatunków pojawia się raz). Kolejność w obrębie gatunku to liczba głosów malejąco, następnie ocena ważona (z oceną średnią jako wartością zapasową) malejąco i identyfikator rosnąco. Za dobór odpowiada [repozytorium filmów](../app/config/movies_repository.php) (`fetch_onboarding_sample_movies()`).
4. [survey.js](../app/js/survey.js) wysyła do `survey.php` formularz z `csrf_token`, `genre_ids[]` i opcjonalnymi `movie_responses[movie_id]`. Wartości to `liked`, `disliked` i `unseen`. Można zmienić odpowiedzi, je usunąć albo zapisać same gatunki. Błąd wczytania listy pozwala ponowić próbę lub zapisać gatunki.
5. PHP waliduje gatunki i zapisuje wybory oraz stan ankiety w jednej transakcji. Po zapisie wywołuje przeliczenie wektora przez usługę ML z krótkim limitem czasu. Awaria ML nie cofa zapisu. Start wyświetla jednorazowe potwierdzenie. [Migracja 004](../database/migrations/004_sprint2_ml_and_onboarding.sql) · [Kontrakt ML](ML_API.md)

## Uruchomienie demonstracji

Uruchom lokalny serwer statyczny w katalogu repozytorium i otwórz `http://127.0.0.1:8000/index.html`.

```powershell
py -m http.server 8000 --bind 127.0.0.1 --directory app
```

1. W menu profilu wybierz **Zaloguj się**, a na ekranie logowania **Uruchom demo logowania**. Odnośnik działa bez podawania danych konta.
2. Wybierz co najmniej trzy z 19 gatunków. „Dalej” aktywuje się po wybraniu trzech różnych opcji. Licznik i znak `✓` pokazują stan wyboru.
3. Wybierz, zmień albo usuń odpowiedzi przy dowolnych filmach. „Wróć do gatunków” zachowuje dotychczasowe wybory. Po zmianie gatunków zapis uwzględnia odpowiedzi na filmy z aktualnej listy.
4. Wybierz „Zapisz preferencje” lub „Pomiń opinie i zapisz”. Po sukcesie Start pokazuje jednorazowe potwierdzenie. Ponowne uruchomienie demo na tym samym hoście i porcie prowadzi od razu do Startu.

| Adres lub wybór | Oczekiwane zachowanie |
| --- | --- |
| `pages/survey.html?demo=guest` | Przekierowanie do demonstracyjnego logowania. |
| `pages/survey.html?demo=survey-save-error` | Pierwszy zapis zgłasza błąd i zachowuje wybory. Ponowienie zapisuje ankietę. Użyj świeżej sesji w oknie prywatnym. |
| Akcja, Kryminał, Sci‑Fi | „Inception” pojawia się raz, mimo że należy do wszystkich trzech gatunków. |
| Animacja, Dokumentalny, Familijny | Dane startowe nie mają pasujących filmów. Użytkownik może zapisać same gatunki. |

## Dane i pliki frontendu

- [survey.html](../app/pages/survey.html) zawiera oba kroki. Widok demonstracyjny i PHP korzystają ze wspólnych przycisków, [kart z opcjami odpowiedzi](../app/js/survey-movie-options.js) i funkcji wyświetlania plakatu lub zastępnika z [movie-posters.js](../app/js/movie-posters.js).
- [survey-demo-ui.js](../app/js/survey-demo-ui.js) obsługuje walidację, wybór i zmianę odpowiedzi, powrót między krokami, zapisywanie i błąd. [survey-demo.js](../app/js/survey-demo.js) udostępnia stan ukończenia ekranowi demonstracyjnego logowania i ankiecie.
- [movie-genres.js](../app/js/movie-genres.js) udostępnia demonstracyjnej ankiecie i katalogowi 19 gatunków. [survey-movies.js](../app/js/survey-movies.js) zawiera 30 filmów z [danych startowych](../database/seed_sample.sql), z oryginalnymi `movies.id` i relacjami `movie_genres`. Demo pokazuje filmy pasujące do co najmniej jednego wybranego gatunku w kolejności danych startowych.
- `localStorage` zapisuje pod kluczem `moviematch:demo-survey` znacznik `is_completed`, datę `completed_at`, listę `genre_ids` i `movie_responses`.

| Odpowiedź | `seen` | `liked` |
| --- | ---: | ---: |
| Podobał mi się | `1` | `1` |
| Nie podobał mi się | `1` | `0` |
| Nie oglądałem | `0` | `null` |
| Pominięta odpowiedź | — | — |

Zapis obejmuje tylko udzielone odpowiedzi z identyfikatorem `movie_id`. Oceny liczbowe pozostają częścią [FR‑04](MOVIE_RATING.md).

## Wyniki weryfikacji

| Obszar | Sprawdzone scenariusze |
| --- | --- |
| Wybór i dostępność | Próg trzech gatunków, wybór wszystkich 19 opcji, 30 unikalnych filmów w seedzie, Tab, spacja, strzałki, Enter i widoczny fokus. Oba kroki sprawdzono przy 320, 375, 402, 768, 1024, 1366 i 1920 px. |
| Zapis | Trzy mapowania odpowiedzi, usuwanie i zmiana wyboru, pominięcie opinii, pusty wynik, błąd i ponowienie, brak dostępu do `localStorage`, wyłączony JavaScript, jednorazowe potwierdzenie i brak ponownej ankiety po zapisie. |
| Regresje demonstracji | Wyszukiwanie i podpowiedzi, plakat i zastępnik, zachowanie filtra po powrocie, ranking i usuwanie oceny, odrzucanie i reset rekomendacji oraz cofnięcie demonstracyjnego usunięcia konta. |
| Aplikacja PHP | Na tymczasowej MariaDB sprawdzono przekierowanie gościa, pierwsze logowanie, 19 gatunków, walidację minimum i CSRF, sześć pasujących unikalnych filmów, zapis czterech gatunków i trzech rodzajów odpowiedzi bez tworzenia ocen oraz pominięcie ankiety po ponownym logowaniu. |
| Przeglądarka | Sprawdzono rzeczywisty formularz na telefonie i komputerze, wybór i czyszczenie odpowiedzi, zachowanie wyboru po powrocie, komunikat po zapisie i przekierowanie po ponownym wejściu. |
| Rekomendacje i kompilacja | Sprawdzono zapis przy niedostępnej usłudze ML, składnię widoku PHP i kompilację Tailwind Standalone CLI. Przeliczenie z działającą usługą ML pozostaje do weryfikacji na serwerze zespołu. |
