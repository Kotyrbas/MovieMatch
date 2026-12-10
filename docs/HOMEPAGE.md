# MovieMatch — strona główna

## Aktualna wersja produkcyjna PHP (`app/index.php`)

Docelowy ekran główny działa w [`app/index.php`](../app/index.php) na wspólnych szablonach [`app/templates/header.php`](../app/templates/header.php) oraz [`app/templates/footer.php`](../app/templates/footer.php):
- **Rekomendacje indywidualne (`#home-recommendations`, [`app/js/home-php.js`](../app/js/home-php.js)):** dla zalogowanego użytkownika wyświetla podgląd **Top 4** najlepiej dopasowanych filmów (z możliwością odrzucenia, cofnięcia i resetu oraz linkiem do pełnej listy [`app/recommendations.php`](../app/recommendations.php)); dla gościa prezentuje wyróżniony popularny film i zachętę do rejestracji.
- **Najpopularniejsze filmy (`#popular-movies`):** 4 popularne tytuły z katalogu MariaDB z przełącznikiem **„Tylko nieocenione”** (`?unrated=1`) dla zalogowanych użytkowników.
- **Twoje grupy i lobby (`#groups`):** baner oczekujących zaproszeń do grup, podgląd do 4 aktywnych grup/lobby z bezpośrednim wejściem do pokoju oraz skróty do [`app/groups.php`](../app/groups.php) i [`app/friends.php`](../app/friends.php) (szczegóły w [GROUPS_AND_FRIENDS.md](GROUPS_AND_FRIENDS.md)).
- **Nagłówek i uproszczona nawigacja:**
  - Pasek górny zawiera logo, wspólną wyszukiwarkę z podpowiedziami na żywo (`movies.php`), **ikonę powiadomień (dzwonek z licznikiem i panelem popover)** dla zalogowanych użytkowników ([`app/js/notifications.js`](../app/js/notifications.js)) oraz menu profilu.
  - Lewy sidebar (`>= 1024 px`) zawiera aktywne sekcje: **Start**, **Polecane**, **Filmy**, **Film dnia**, **Grupy** (z licznikiem zaproszeń/próśb) i **Znajomi** (z licznikiem zaproszeń). Nieaktywna pozycja **Seriale** oraz dublująca filtry pozycja **Kategorie** zostały usunięte z bocznej i mobilnej nawigacji (filtry gatunków pozostają bezpośrednio w katalogu `movies.php`).

---

## Wersja demonstracyjna prototypu (etap 1 — archiwum)

Poniższy opis i wyniki testów dotyczą statycznego prototypu `app/index.html` z pierwszego etapu prac.

### Opis

Strona umożliwia przeglądanie przykładowych propozycji filmowych, wyszukiwanie tytułów i podgląd grup. Układ ma nawigację boczną na komputerze i dolny pasek na węższych ekranach.

Wspólna wyszukiwarka pokazuje do pięciu tytułów podczas pisania. Strzałki wybierają propozycję, Enter otwiera wybrany film, a Escape zamyka listę. Enter bez zaznaczenia otwiera pełne wyniki w katalogu. Widoki PHP korzystają z istniejącej odpowiedzi JSON `movies.php`. Wersja demonstracyjna wyszukuje w lokalnym katalogu i uwzględnia wybrane gatunki. Plakaty są wyświetlane w całości. Przy ładowaniu, braku lub błędzie obrazu widoczny jest zastępnik.

## Technologie i pliki

Frontend używa HTML5, Tailwind CSS v4 (Standalone CLI) i Vanilla JavaScript. Strona i jej zasoby działają lokalnie.

| Plik lub katalog | Przeznaczenie |
| --- | --- |
| [`app/index.html`](../app/index.html) | Semantyczny układ, formularz wyszukiwania, menu, szablon kart grup i wspólne okno dialogowe. Jeden dokument obsługuje widok mobilny i desktopowy. |
| [`app/css/input.css`](../app/css/input.css) | Źródło Tailwinda, zmienne motywu, style współdzielonych komponentów i odstęp przewijania nad dolną nawigacją. |
| [`app/css/output.css`](../app/css/output.css) | Arkusz generowany z kodu źródłowego i ładowany przez przeglądarkę. Edycje stylów wprowadza się w `input.css` lub klasach komponentów. |
| [`app/js/home-data.js`](../app/js/home-data.js) | Dane demo, stałe identyfikatory filmów i grup oraz adapter `fetch()`. Oddziela źródło danych od widoku. |
| [`app/js/main.js`](../app/js/main.js) | Inicjalizacja widoku demonstracyjnego, nawigacja, karty katalogu i podglądy grup. |
| [`app/js/personal-recommendations.js`](../app/js/personal-recommendations.js) | Karta FR-11, odrzucenie i reset propozycji oraz komunikaty i fokus. |
| [`app/assets/`](../app/assets/) | Lokalne kadry, font Inter i jego licencja. |
| `tools/tailwindcss.exe` | Lokalny CLI do kompilacji arkusza. Projektowy `.gitignore` wyklucza katalog `tools/`. |
| [`docs/atlas_moviematch/`](atlas_moviematch/) | Zaakceptowane makiety referencyjne. |

## Wspólny układ aplikacji

Strona główna, katalog i szczegóły filmu korzystają z klas `app-*` w `app/css/input.css` dla nagłówka, wyszukiwarki, panelu bocznego, dolnej nawigacji i kontenera treści. Nawigacja boczna zaczyna się od 1024 px. Przeglądarka rezerwuje miejsce na klasyczny pionowy pasek przewijania, żeby nagłówek i nawigacja zachowały położenie na krótkiej stronie szczegółów. Logowanie i rejestracja korzystają z własnego układu `auth-*` i tego samego motywu.

## Uruchomienie

Otwórz `app/index.html` w przeglądarce. Gotowy `app/css/output.css` wystarcza do uruchomienia. Po zmianie stylów uruchom z katalogu głównego projektu, w PowerShell, samodzielny CLI umieszczony w `tools/`. Weryfikację przeprowadzono wersją 4.3.5.

```powershell
.\tools\tailwindcss.exe -i .\app\css\input.css -o .\app\css\output.css
```

## Działające funkcje

- Odrzucanie i ponowne uwzględnianie filmów w demonstracyjnej puli rekomendacji. Wyszukiwanie po tytule prowadzi do [katalogu filmów](../app/pages/movies.html), który wyświetla wyniki także po wpisaniu frazy bez polskich znaków.
- Wyświetlanie kart grup z podglądem danych, wyborem grupy do seansu i podglądem typu grupy.
- Przejścia do katalogu i sekcji Start oraz Grupy. Menu profilu prowadzi do logowania i rejestracji. Na telefonie „Filmy” i „Kategorie” znajdują się w panelu „Odkrywaj”. „Kategorie” otwierają [filtry gatunków](GENRE_FILTER.md) w katalogu.
- Komunikaty oczekiwania, braku danych i błędów dla demonstracyjnych rekomendacji i grup. Katalog obsługuje odrębne stany wyników wyszukiwania.
- Obsługa Tab, Enter i Escape, odnośnik pomijający nawigację, powrót fokusu po zamknięciu okna i przewijanie nad dolnym paskiem.

## Punkty integracji z backendem

Strona `app/index.html` jest demonstracją frontendu. [Plan działania](PLAN_DZIALANIA.md) opisuje docelowe widoki PHP w katalogu `app/`. Plan przewiduje przejście do `movies.php` po logowaniu, a `index.php` opisuje jako ekran główny lub przekierowanie. Rolę obecnej strony w tym przepływie ustali zespół podczas integracji.

- `createHomeDataSource(requests)` przyjmuje konfigurację odczytu rekomendacji, odrzucenia i resetu. W demonstracji te operacje korzystają z lokalnych danych. Szczegóły integracji i scenariusze są w [dokumentacji FR-11](PERSONAL_RECOMMENDATIONS.md).
- Funkcja `decode(response)` mapuje odpowiedź na dane karty albo listy. Brak rekomendacji to `null`, a brak grup to pusta tablica. Integracja rzeczywistych grup należy do Sprintu 3.
- Formularz `#title-search` przekazuje frazę `q` metodą GET do katalogu. Katalog odczytuje ją z adresu i korzysta z `loadCatalogPage(query, page)` w `app/js/movie-catalog-data.js`. `showCreateGroup()` jest punktem podłączenia formularza tworzenia. `showGroup()` i obsługa `#group-session` są punktami przejścia do pokoju po identyfikatorze.
- Przeglądarka wysyła żądania do PHP. PHP obsługuje sesję, uprawnienia i dostęp do MariaDB oraz pośredniczy w komunikacji z mikroserwisem rekomendacji. Frontend wstawia teksty do DOM przez `textContent`. W szablonach PHP obowiązuje escapowanie danych zgodnie z planem.
- Bieżąca dokumentacja obejmuje stronę demonstracyjną. Opis rejestracji, logowania i oceniania jest w dokumentacji poszczególnych widoków.

## Wyniki testów prototypu przed integracją nawigacji

Wyniki poniżej opisują stronę główną w stanie sprzed podłączenia katalogu i odnośników do formularzy konta.

Chrome 157.0.8103.80 na Windows, Playwright oraz lokalny Tailwind CLI. Szerokości dotyczą obszaru widoku w pikselach CSS. Dotyk emulowano w przeglądarce. Porównanie z atlasem wykonano wizualnie na zrzutach 402 i 1366 px.

| ID testu | Opis testu | Oczekiwany wynik | Rzeczywisty wynik | Status |
| --- | --- | --- | --- | --- |
| HP-01 | Uruchomienie lokalne | Strona, skrypty, style, font i kadr są dostępne. | Plik otworzył się przez `file://`. Dwa skrypty, CSS, Inter i kadr załadowały się poprawnie. Powiązania etykiet i identyfikatorów są poprawne. | Zaliczone |
| HP-02 | Tailwind CLI | Wynik kompilacji zgadza się z zapisanym arkuszem. | CLI 4.3.5 wygenerował taką samą treść `output.css`. Sprawdzono też składnię obu skryptów. | Zaliczone |
| HP-03 | Układ 320 px | Szerokość treści mieści się w oknie. Elementy układu nie kolidują. | Szerokość przewijania 320 px. Pasek dolny, kadr nad treścią. Obie propozycje mieszczą się w karcie. | Zaliczone |
| HP-04 | Układ 390 px | Układ mobilny mieści się w oknie. | Szerokość przewijania 390 px. Pasek dolny, kadr nad treścią. Sprawdzone elementy bez kolizji. | Zaliczone |
| HP-05 | Układ 402 px | Układ mobilny mieści się w oknie. | Szerokość przewijania 402 px. Pasek dolny, kadr nad treścią. Sprawdzone elementy bez kolizji. | Zaliczone |
| HP-06 | Układ 768 px | Kadr i treść mieszczą się obok siebie przy nawigacji dolnej. | Szerokość przewijania 768 px. Kadr obok treści, pasek dolny. Sprawdzone elementy bez kolizji. | Zaliczone |
| HP-07 | Układ 1024 px | Układ przełącza się na nawigację boczną. | Szerokość przewijania 1024 px. Nawigacja boczna, kadr obok treści. Sprawdzone elementy bez kolizji. | Zaliczone |
| HP-08 | Układ 1366 px | Układ desktopowy mieści się w oknie. | Szerokość przewijania 1366 px. Nawigacja boczna, kadr obok treści. Sprawdzone elementy bez kolizji. | Zaliczone |
| HP-09 | Układ 1920 px | Układ desktopowy mieści się w oknie. | Szerokość przewijania 1920 px. Nawigacja boczna, kadr obok treści. Sprawdzone elementy bez kolizji. | Zaliczone |
| HP-10 | Porównanie z makietą | Hierarchia, motyw i położenie nawigacji odpowiadają atlasowi. | Potwierdzono układ, kolejność sekcji, kadry i styl kontrolek w obu wariantach. Kadrowanie na desktopie dostosowuje się do szerokości. | Zaliczone |
| HP-11 | Nawigacja desktopowa | Start i Grupy przewijają stronę. Pozostałe akcje komunikują stan demo. | Sprawdzono oba odnośniki i komunikaty wszystkich pięciu pozostałych pozycji. | Zaliczone |
| HP-12 | Nawigacja mobilna | Panele otwierają się przez dotyk, a odnośniki prowadzą do sekcji. | „Odkrywaj” i „Więcej” otworzyły się i zamknęły. Start i Grupy prowadzą do właściwych sekcji. | Zaliczone |
| HP-13 | Menu profilu | Menu obsługuje poziomy i zamykanie. | Trzy panele na desktopie i jeden poziom naraz na telefonie. Zadziałały „Wstecz”, Escape i kliknięcie poza menu. | Zaliczone |
| HP-14 | Wyszukiwanie demo | Dopasowanie po fragmencie, wybór karty i komunikat o braku wyników. | `swiatlo` zwróciło dwa tytuły. Wybór zmienił kartę. Pustą frazę pominięto, a niedopasowaną obsłużono komunikatem. | Zaliczone |
| HP-15 | Karty filmów i grup | Propozycje i grupy wyświetlają właściwe dane. | Sprawdzono cykl dwóch filmów, obie grupy z odrębnymi ID, wybór seansu i podgląd grupy tymczasowej. | Zaliczone |
| HP-16 | Klawiatura i dialog | Odnośnik pomijający, fokus, Enter i Escape działają. | Fokus przeszedł do treści i przycisków. Obrys miał 2 px. Escape zamknął dialog, a fokus wrócił do przycisku. | Zaliczone |
| HP-17 | Fokus nad dolnym paskiem | Tab i Shift+Tab pozostawiają aktywną kartę widoczną. | Przy 320, 390, 402 i 768 px karta i obrys były nad paskiem. Przy 402 px dolna krawędź karty była na 682 px, a pasek zaczynał się od 810 px. | Zaliczone |
| HP-18 | Konsola i zasoby | Typowe interakcje przebiegają bez błędów wykonania. | W ścieżkach demonstracyjnych zarejestrowano 0 błędów JavaScript, błędów konsoli i nieudanych wczytań zasobów. | Zaliczone |
| HP-19 | Stan ładowania | Opóźnione odpowiedzi wyświetlają odpowiedni komunikat. | Przy kontrolowanym opóźnieniu pojawiły się komunikaty dla propozycji, listy grup, wyboru grupy i wyszukiwania. | Zaliczone |
| HP-20 | Brak danych | Puste odpowiedzi dają komunikaty zamiast pustych lub błędnych kart. | Zweryfikowano brak propozycji, brak grup i brak wyników wyszukiwania. | Zaliczone |
| HP-21 | Błędy pobierania | Błąd HTTP, połączenia lub dekodowania jest obsłużony. | Symulowane HTTP 503, przerwanie połączenia i niepoprawny JSON dały komunikaty w odpowiednich widokach. | Zaliczone |
| HP-22 | Opóźniona odpowiedź | Starsza odpowiedź nie przejmuje aktualnego widoku. | Spóźnione dane nie zastąpiły innego okna dialogowego ani świeżo wybranej karty filmu. | Zaliczone |
| HP-23 | Adapter danych | Symulowane żądania są mapowane na dane widoku. | Adapter wyrenderował rekomendację i wyniki, przekazał dokładną frazę i rozróżnił grupy o tej samej nazwie po ID. | Zaliczone |
| HP-24 | Rzeczywiste połączenie z PHP | Przepływ działa z uzgodnionym API i sesją. | Brak podłączonego API oraz sesji w zakresie strony głównej. Adapter sprawdzono na symulowanych odpowiedziach w HP-19–23. | Nieprzeprowadzony |
| HP-25 | Fokus po wyjściu z panelu mobilnego | Panel zamyka się po opuszczeniu go klawiaturą i odsłania przycisk w treści. | Przy 320, 390, 402, 667 i 768 px Shift+Tab przeszedł z obu paneli do widocznego przycisku „Utwórz grupę”. Enter otworzył podgląd. | Zaliczone |

**Podsumowanie** — 25 pozycji, 24 przeprowadzone i zaliczone, 0 niepowodzeń, 1 nieprzeprowadzony.

## Znane ograniczenia

- Wyniki dopasowania i dane grup są przykładowe. Tworzenie grupy i seans grupowy otwierają podglądy. Pozycje niegotowych widoków są nieaktywne. Operacje zapisu i uprawnień będą wymagały integracji.
- Adapter i stany interfejsu są przygotowane do podłączenia danych. Test całości będzie możliwy po ustaleniu adresów, formatu odpowiedzi i zasad sesji. Weryfikacja dostępności obejmowała klawiaturę, fokus i powiązania etykiet w Chrome.

