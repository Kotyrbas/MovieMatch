# Poradnik Git i GitHub dla zespołu MovieMatch

> Prosty przewodnik krok po kroku dla osób, które wcześniej nie pracowały zespołowo z Gitem.
> Przy każdym kroku masz **dwie wersje**: dla **GitHub Desktop** (klikanie) oraz dla **Terminala** (komendy). Wybierz to, w czym czujesz się wygodniej — oba sposoby robią dokładnie to samo!

---

## 1. Jak pracujemy? (Najprostszy schemat)

W projekcie mamy **jedną główną gałąź `main`** — to jest nasza „oficjalna”, zawsze działająca wersja aplikacji.

**Złota zasada:** Nikt nie wrzuca zmian bezpośrednio na `main`. Zamiast tego, kiedy bierzesz zadanie z Jiry, robisz własną **gałąź (branch)** — taką bezpieczną kopię roboczą — i dopiero gdy kod działa, łączysz go z `main` przez **Pull Request** na GitHubie.

```mermaid
flowchart LR
    M1(["main: stan początkowy"]) --> M2(["main: po połączeniu rejestracji"])
    M2 --> M3(["main: po połączeniu oceniania"])

    M1 --> F1["gałąź: feature/rejestracja"]
    F1 -- "Pull Request + Merge" --> M2

    M1 --> F2["gałąź: feature/ocenianie"]
    F2 -- "Pull Request + Merge" --> M3
```

Dzięki temu dwie osoby mogą jednocześnie pisać zupełnie różne części aplikacji i nie psują sobie nawzajem kodu.

---

## 2. Krótki słowniczek (6 pojęć, które musisz znać)

| Pojęcie | Co to oznacza po ludzku? |
| :--- | :--- |
| **Repozytorium (Repo)** | Folder projektu z całą historią zmian (nasze jest na GitHubie: `Kotyrbas/MovieMatch`). |
| **Clone (Klonowanie)** | Jednorazowe pobranie repozytorium z GitHuba na swój komputer. |
| **Branch (Gałąź)** | Osobna „ścieżka” robocza na Twoje zadanie (np. `feature/rejestracja`), żeby nie psuć `main`. |
| **Commit** | Zapisanie „punktu kontrolnego” (checkpointu) Twoich zmian wraz z krótkim opisem, co zrobiłeś. |
| **Push / Pull** | **Push** = wyślij moje commity na GitHuba. **Pull** = pobierz najnowsze zmiany innych z GitHuba na mój komputer. |
| **Pull Request (PR)** | Prośba na GitHubie o połączenie (*Merge*) Twojej gałęzi z `main`, żeby ktoś z zespołu mógł rzucić okiem na kod. |

---

## 3. Jednorazowa konfiguracja na start (robisz tylko raz)

Adres naszego repozytorium:
`https://github.com/Kotyrbas/MovieMatch.git`

### Wariant A: GitHub Desktop
1. Zaloguj się w GitHub Desktop na swoje konto GitHub.
2. Kliknij **File → Clone Repository...**
3. W zakładce **GitHub.com** znajdź `Kotyrbas/MovieMatch` (albo w zakładce **URL** wklej link powyżej).
4. Wybierz folder na swoim dysku (np. `Dokumenty/MovieMatch`) i kliknij **Clone**.

### Wariant B: Terminal
1. Ustaw swoje imię i e-mail (żeby było widać, czyje są commity):
   ```bash
   git config --global user.name "Twoje Imię"
   git config --global user.email "twoj_email_z_githuba@example.com"
   ```
2. Pobierz projekt i wejdź do folderu:
   ```bash
   git clone https://github.com/Kotyrbas/MovieMatch.git
   cd MovieMatch
   ```

---

## 4. Codzienna praca nad zadaniem (6 kroków)

Za każdym razem, gdy bierzesz **nowe zadanie z Jiry**, przechodzisz dokładnie te 6 kroków.

### Krok 1: Przełącz się na `main` i pobierz najnowsze zmiany
*(Zawsze zaczynaj od najświeższej wersji kodu zespołu!)*

* **GitHub Desktop:**
  1. U góry kliknij **Current Branch** i wybierz **`main`**.
  2. Kliknij **Fetch origin** (po prawej u góry). Jeśli pojawi się przycisk **Pull origin**, kliknij go.
* **Terminal:**
  ```bash
  git checkout main
  git pull origin main
  ```

### Krok 2: Załóż nową gałąź (branch) pod swoje zadanie
Nazwy gałęzi piszemy bez polskich znaków i bez spacji (zamiast spacji dajemy myślnik `-`):
* nowa funkcja: `feature/rejestracja`, `feature/logowanie`, `feature/ocenianie`
* poprawka błędu: `fix/bledny-email`

* **GitHub Desktop:**
  1. Upewnij się, że jesteś na `main`.
  2. Kliknij **Current Branch → New Branch**.
  3. Wpisz nazwę (np. `feature/rejestracja`) i kliknij **Create Branch**.
* **Terminal:**
  ```bash
  git checkout -b feature/rejestracja
  ```

### Krok 3: Napisz kod i sprawdź, co zmieniłeś
Edytuj pliki normalnie w swoim edytorze (VS Code, PhpStorm itp.).
Zanim zapiszesz zmiany w Gicie, **zawsze rzuć okiem na listę zmienionych plików**:
* **Sprawdź, czy przypadkiem nie ma tam pliku `.env` ani żadnych haseł!**

* **GitHub Desktop:** w lewym panelu **Changes** widzisz listę wszystkich zmienionych plików i podgląd różnic (zielone = dodane, czerwone = usunięte).
* **Terminal:**
  ```bash
  git status
  ```

### Krok 4: Zrób Commit (zapisz punkt kontrolny)
Staraj się pisać krótkie, jasne opisy commita — np. `FR-02: Dodanie formularza rejestracji` `Dodano formularz rejestracji` zamiast `zmiany` albo `asdf`.
Możesz (a nawet powinieneś!) robić kilka mniejszych commitów w trakcie pracy nad jednym zadaniem.

* **GitHub Desktop:**
  1. Upewnij się, że zaznaczone są ptaszki przy plikach, które chcesz zapisać.
  2. Na dole po lewej wpisz tytuł w polu **Summary** (np. `FR-02: Dodanie formularza rejestracji`).
  3. Kliknij **Commit to feature/rejestracja**.
* **Terminal:**
  ```bash
  git add .
  git commit -m "FR-02: Dodanie formularza rejestracji"
  ```
  *(Jeśli chcesz dodać tylko jeden konkretny plik, zamiast `git add .` wpisz `git add app/register.php`).*

### Krok 5: Wyślij swoją gałąź na GitHuba (Push)
Sam Commit zapisuje kod **tylko na Twoim komputerze**. Żeby zespół go zobaczył, musisz go wysłać na GitHuba:

* **GitHub Desktop:**
  * Przy pierwszym wysłaniu nowej gałęzi kliknij u góry **Publish branch**.
  * Przy kolejnych commitach na tej samej gałęzi kliknij **Push origin**.
* **Terminal:**
  * Pierwsze wysłanie nowej gałęzi:
    ```bash
    git push -u origin feature/rejestracja
    ```
  * Kolejne wysłania na tej samej gałęzi:
    ```bash
    git push
    ```

### Krok 6: Otwórz Pull Request (PR) i połącz z `main`
Gdy zadanie jest gotowe i przetestowane:
1. Wejdź na stronę repozytorium na GitHubie (`github.com/Kotyrbas/MovieMatch`) — albo w GitHub Desktop kliknij niebieski przycisk **Create Pull Request**.
2. Na GitHubie zobaczysz żółty pasek z nazwą Twojej gałęzi i przyciskiem **Compare & pull request** — kliknij go.
3. Sprawdź u góry, czy kierunek to: `base: main` ← `compare: feature/twoja-galaz`.
4. Wpisz krótki tytuł (np. `FR-02: Rejestracja użytkownika`) i w opisie napisz w 2 zdaniach, co zostało zrobione.
5. Kliknij **Create pull request** i daj znać na czacie zespołu, żeby ktoś zerknął.
6. Gdy druga osoba przejrzy kod (sprawdzi, czy nie ma haseł i oczywistych błędów), klikacie **Merge pull request → Confirm merge**, a potem **Delete branch** (stara gałąź nie jest już potrzebna).
7. Na koniec wróć u siebie na `main` i zrób `Pull` (Krok 1) — gotowe, możesz brać kolejne zadanie!

---

## 5. Co zrobić, gdy ktoś połączył zmiany do `main`, a Ty nadal pracujesz na swojej gałęzi?

Jeśli w trakcie Twojej pracy ktoś zmergował coś ważnego do `main` (np. plik `db.php` albo nowy nagłówek strony) i chcesz mieć te zmiany u siebie na gałęzi:

* **GitHub Desktop:**
  1. Będąc na swojej gałęzi (`feature/...`), kliknij w górnym menu: **Branch → Update from main**.
  2. Jeśli wszystko poszło gładko, kliknij **Push origin**.
* **Terminal:**
  ```bash
  git fetch origin
  git merge origin/main
  ```

---

## 6. Konflikty (Merge Conflicts) — bez paniki!

Konflikt pojawia się wtedy, gdy **dwie osoby zmieniły dokładnie te same linijki w tym samym pliku** i Git nie wie, którą wersję zostawić. To normalna rzecz i nic się nie popsuło.

Jak wygląda konflikt w pliku:
```text
<<<<<<< HEAD
$title = "Moja wersja tytułu";
=======
$title = "Wersja kolegi z main";
>>>>>>> origin/main
```

**Jak go rozwiązać (3 kroki):**
1. Otwórz ten plik w **VS Code** (albo kliknij **Open in Visual Studio Code** w GitHub Desktop). VS Code sam wyświetli wygodne przyciski nad konfliktem:
   * *Accept Current Change* (zostaw moją wersję),
   * *Accept Incoming Change* (weź wersję z `main`),
   * *Accept Both Changes* (zostaw obie).
2. Usuń wszystkie znaczniki `<<<<<<<`, `=======`, `>>>>>>>`, zapisz plik i sprawdź, czy kod nadal działa.
3. Zrób zwykłego commita (np. `Rozwiązanie konfliktu z main`) i zrób **Push**.

*(Najlepszy sposób na unikanie konfliktów: dzielmy zadania tak, żeby dwie osoby nie pisały jednocześnie w tym samym pliku!).*

---

## 7. 5 żelaznych zasad (Czego NIE robić)

1. **Nigdy nie wrzucaj zmian prosto na `main`** — zawsze rób osobną gałąź i Pull Request.
2. **Nigdy nie wrzucaj haseł ani pliku `.env`** — plik `.env` jest wpisany w `.gitignore`, więc Git go ignoruje, ale uważaj, żeby nie wpisać hasła do bazy na sztywno w pliku `.php` lub `.py`!
3. **Nigdy nie używaj `git push --force`** — potrafi skasować cudzą pracę na GitHubie.
4. **Rób małe commity często** — łatwiej cofnąć mały krok niż stracić tydzień pracy.
5. **Zawsze zaczynaj nowe zadanie od `main` + `Pull`** — unikniesz pisania na starej wersji projektu.

---

## 8. Ściągawka ratunkowa („Pomocy, coś zepsułem!”)

* **Chcę zobaczyć, na jakiej gałęzi jestem i jakie pliki zmieniłem:**
  * GitHub Desktop: pasek u góry (**Current Branch**) i lewy panel (**Changes**).
  * Terminal: `git status`
* **Namieszałem w jednym pliku i chcę cofnąć go do ostatniego commita (uwaga: skasuje niezapisane w Gicie zmiany w tym pliku!):**
  * GitHub Desktop: prawy przycisk myszy na pliku w panelu **Changes → Discard changes...**
  * Terminal: `git checkout -- sciezka/do/pliku.php`
* **Zacząłem pisać kod przypadkiem na `main`, ale jeszcze NIE zrobiłem commita:**
  * GitHub Desktop: kliknij **Current Branch → New Branch**, wpisz nazwę (np. `feature/moje-zadanie`) i wybierz **Bring my changes to `feature/moje-zadanie`**.
  * Terminal: po prostu wpisz `git checkout -b feature/moje-zadanie` — Twoje niezacommitowane zmiany bezpiecznie przeniosą się na nową gałąź!
* **Coś poszło grubo nie tak i boisz się, że usuniesz kod:**
  * **Nie panikuj i nie klikaj na ślepo.** Skopiuj swój zmieniony plik gdzieś na Pulpit jako kopię zapasową i napisz na czacie zespołu — z Gitem prawie wszystko da się bezboleśnie odkręcić.

## 9. Pamiętaj o pytaniu o pomoc innych członków zespołu bądź AI

Self-explanatory

I tak, praktycznie cały ten tutorial pisało antigravity xddd
