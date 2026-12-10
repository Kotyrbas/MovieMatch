# Bezpieczeństwo konta, recenzje, streaming i gra „Film dnia”

Dokument podsumowuje funkcje bezpieczeństwa konta (migracja `008`), recenzje tekstowe, dostawców VOD (migracja `005`) oraz codzienną grę wektorową **„Film dnia”** (migracja `006`).

---

## 1. Weryfikacja adresu e-mail i przywracanie hasła

- **Pliki:** [`app/config/account_security.php`](../app/config/account_security.php), [`app/config/mailer.php`](../app/config/mailer.php), [`app/verify_email.php`](../app/verify_email.php), [`app/forgot_password.php`](../app/forgot_password.php), [`app/reset_password.php`](../app/reset_password.php), [`app/js/verify-code.js`](../app/js/verify-code.js).
- **Migracja:** [`008_email_verification_reset_reviews.sql`](../database/migrations/008_email_verification_reset_reviews.sql) (kolumny `email_verified_at`, `email_verification_code_hash`, `email_verification_expires_at`, `email_verification_sent_at` w `users` oraz tabela `password_reset_tokens`).
- **Weryfikacja e-mail:**
  - Po rejestracji generowany jest 8-znakowy kod w formacie `XXXX-XXXX` (przechowywany w bazie wyłącznie jako hash).
  - Funkcja `enforce_verified_session_user()` w [`app/config/auth.php`](../app/config/auth.php) weryfikuje przy aktywnej sesji, czy konto ma ustawione `email_verified_at` — niezweryfikowane konta kierowane są do `verify_email.php` (lub otrzymują HTTP `403` dla żądań JSON).
  - Po potwierdzeniu kodu konto jest logowane i kierowane do ankiety początkowej (`survey.php`), jeśli nie została jeszcze ukończona.
- **Konfiguracja poczty w `.env`:**
  - Produkcja: `MAIL_DRIVER=smtp`, `SMTP_HOST`, `SMTP_PORT`, `SMTP_ENCRYPTION`, `SMTP_USER`, `SMTP_PASSWORD`.
  - Środowisko lokalne bez serwera SMTP: `MAIL_DRIVER=log` i `MAIL_DEV_PREVIEW=1` — wiadomości trafiają do `logs/mail_outbox.log`, a kod weryfikacyjny wyświetla się w banerze podglądu na stronie.
- **Przywracanie hasła:** `forgot_password.php` generuje jednorazowy token + kod resetu (hashowane w `password_reset_tokens` z czasem wygaśnięcia), a `reset_password.php` pozwala bezpiecznie ustawić nowe hasło.

---

## 2. Ustawienia i usuwanie konta

- **Pliki:** [`app/account.php`](../app/account.php), [`app/js/account-php.js`](../app/js/account-php.js).
- Dostępne z menu profilu i mobilnego panelu „Więcej” (`require_login('account.php')`).
- Prezentuje informacje o koncie (nazwa użytkownika, e-mail, liczba ocenionych filmów, data utworzenia) oraz formularz usunięcia konta wymagający podania aktualnego hasła i tokenu CSRF.

---

## 3. Recenzje tekstowe („Moje recenzje”)

- **Pliki:** [`app/my_reviews.php`](../app/my_reviews.php), [`app/js/my-reviews.js`](../app/js/my-reviews.js), [`app/movie.php`](../app/movie.php), [`app/rate_movie.php`](../app/rate_movie.php).
- **Migracja:** [`008_email_verification_reset_reviews.sql`](../database/migrations/008_email_verification_reset_reviews.sql) (kolumna `ratings.review_text TEXT DEFAULT NULL`).
- Przy wystawianiu lub edycji oceny `1,0–10,0` użytkownik może dopisać własną recenzję tekstową.
- Widok `my_reviews.php` udostępnia sortowanie po dacie lub ocenie, filtr **„Tylko z treścią recenzji”** (`?with_text=1`), statystyki (liczba ocen, recenzji i średnia) oraz szybką edycję/usuwanie.

---

## 4. Dostawcy streamingu (VOD)

- **Migracja:** [`005_watch_providers.sql`](../database/migrations/005_watch_providers.sql) (tabele `watch_providers` i `movie_watch_providers` z typami `flatrate`, `rent`, `buy`).
- **Skrypt zasilający:** [`scripts/seed_watch_providers.php`](../scripts/seed_watch_providers.php).
- W widoku szczegółów filmu ([`app/movie.php`](../app/movie.php)) prezentowana jest dostępność tytułu w serwisach streamingowych z podziałem na abonament, wypożyczenie i zakup.

---

## 5. Codzienna gra kontekstowa „Film dnia”

- **Widok i API:** [`app/gra.php`](../app/gra.php), [`app/js/daily-game.js`](../app/js/daily-game.js), [`app/api/daily_game.php`](../app/api/daily_game.php), [`app/config/daily_game_repository.php`](../app/config/daily_game_repository.php).
- **Silnik ML:** [`ml-service/game.py`](../ml-service/game.py) (endpointy `/ml/game/rank`, `/ml/game/hint`, `/ml/game/closest`).
- **Migracja:** [`006_daily_game.sql`](../database/migrations/006_daily_game.sql) (`daily_game_puzzles`, `daily_game_plays`, `daily_game_guesses`).
- **Zasady:**
  - Codziennie wybierany jest jeden wspólny tajny film dnia z katalogu MovieMatch.
  - Gracz wpisuje tytuły filmów, a silnik wektorowy 403D zwraca pozycję w rankingu podobieństwa względem hasła dnia (`#1` = trafienie, `#2–#300` = gorąco, `#301–#1500` = ciepło, `> #1500` = zimno).
  - Dostępne są podpowiedzi (wybierające film bliżej `#1` niż najlepszy dotychczasowy strzał), poddanie się oraz lista najbliższych filmów po zakończeniu rozgrywki.
