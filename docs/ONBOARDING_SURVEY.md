# Ankieta początkowa preferencji filmowych (FR‑01)

Demonstracja SCRUM‑19 prowadzi od pierwszego uruchomienia do wyboru ulubionych gatunków, opcjonalnych opinii o filmach i powrotu na stronę główną. Stan ukończenia jest zapisywany w przeglądarce. Docelowy przebieg po zalogowaniu i zapis na koncie opisuje [specyfikacja Sprintu 2](SPRINT_2_SPEC.md#zadanie-a--scrum-19-początkowa-ankieta-preferencji-fr-01).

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

- [survey.html](../app/pages/survey.html) zawiera oba kroki. Wykorzystuje układ logowania, wspólne przyciski i funkcję wyświetlania plakatu lub zastępnika z [movie-posters.js](../app/js/movie-posters.js).
- [survey-demo-ui.js](../app/js/survey-demo-ui.js) obsługuje walidację, wybór i zmianę odpowiedzi, powrót między krokami, zapisywanie i błąd. [survey-demo.js](../app/js/survey-demo.js) udostępnia stan ukończenia ekranowi demonstracyjnego logowania i ankiecie.
- [movie-genres.js](../app/js/movie-genres.js) udostępnia ankiecie i katalogowi 19 gatunków. [survey-movies.js](../app/js/survey-movies.js) zawiera 30 filmów z [danych startowych](../database/seed_sample.sql), z oryginalnymi `movies.id` i relacjami `movie_genres`. Demo pokazuje filmy pasujące do co najmniej jednego wybranego gatunku w kolejności danych startowych. Docelowa liczba, kolejność i reguły doboru wymagają uzgodnienia z zespołem PHP.
- `localStorage` zapisuje pod kluczem `moviematch:demo-survey` znacznik `is_completed`, datę `completed_at`, listę `genre_ids` i `movie_responses`. To struktura pamięci demonstracji. Format żądania do PHP pozostaje do uzgodnienia.

| Odpowiedź | `seen` | `liked` |
| --- | ---: | ---: |
| Podobał mi się | `1` | `1` |
| Nie podobał mi się | `1` | `0` |
| Nie oglądałem | `0` | `null` |
| Pominięta odpowiedź | — | — |

Zapis obejmuje tylko udzielone odpowiedzi z identyfikatorem `movie_id`. Oceny liczbowe pozostają częścią [FR‑04](MOVIE_RATING.md).

## Podłączenie PHP

1. Po zalogowaniu PHP sprawdza `user_onboarding_surveys.is_completed` dla użytkownika z sesji. Brak rekordu lub wartość `0` prowadzi do `survey.php`. Przy wartości `1` logowanie kieruje do `index.php` albo pod zwalidowany `next`. Podejmij tę samą decyzję w przekierowaniu HTTP i w polu `redirect` odpowiedzi JSON. W `survey.php` gość trafia do logowania, a użytkownik z ukończoną ankietą do `index.php`. [Logowanie](LOGIN.md#integracja-z-php)
2. Osadź widok w `auth_header.php` i `auth_footer.php`. Przekaż rzeczywiste `genres.id`, polskie etykiety, oraz filmy z `movies.id` i relacją `movie_genres`. Identyfikatory z seeda służą demonstracji. Ustal sposób dostarczenia filmów po wyborze gatunków i format przesyłania opcjonalnych odpowiedzi.
3. Dołącz token CSRF. PHP waliduje co najmniej trzy różne `genre_ids[]` i zapisuje wybory oraz stan ankiety w jednej transakcji. Po `COMMIT` wywołuje `POST /ml/users/{user_id}/recompute`. Limit czasu dla wywołania ML wynosi 2 s. Awaria ML nie cofa zapisu. Po sukcesie PHP przekierowuje na `index.php` z komunikatem flash. [Migracja `004`](../database/migrations/004_sprint2_ml_and_onboarding.sql) · [Kontrakt ML](ML_API.md)

## Wyniki weryfikacji

| Obszar | Sprawdzone scenariusze |
| --- | --- |
| Wybór i dostępność | Próg trzech gatunków, wybór wszystkich 19 opcji, 30 unikalnych filmów w seedzie, Tab, spacja, strzałki, Enter i widoczny fokus. Oba kroki sprawdzono przy 320, 375, 402, 768, 1024, 1366 i 1920 px. |
| Zapis | Trzy mapowania odpowiedzi, usuwanie i zmiana wyboru, pominięcie opinii, pusty wynik, błąd i ponowienie, brak dostępu do `localStorage`, wyłączony JavaScript, jednorazowe potwierdzenie i brak ponownej ankiety po zapisie. |
| Regresje demonstracji | Wyszukiwanie i podpowiedzi, plakat i zastępnik, zachowanie filtra po powrocie, ranking i usuwanie oceny, odrzucanie i reset rekomendacji oraz cofnięcie demonstracyjnego usunięcia konta. |
| PHP i kompilacja | Rejestracja, odrzucenie błędnego hasła, logowanie z `next`, wylogowanie i trwały zapis oceny na tymczasowej MariaDB. Składnia plików PHP i odtworzenie `app/css/output.css` przez Tailwind Standalone CLI przeszły kontrolę. |

Testy FR‑01 obejmują demonstrację. Weryfikacja zapisu ankiety do MariaDB, przekierowania po rzeczywistym logowaniu i przeliczenia profilu wymaga dostarczenia `survey.php` i integracji PHP z ML.
