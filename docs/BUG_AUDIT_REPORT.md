# Raport audytu błędów — MovieMatch

Audyt został przeprowadzony równolegle przez **5 wyspecjalizowanych agentów** obejmujących całą aplikację (`app/`, `ml-service/`, `database/`), a krytyczne i wysokie znaleziska zostały dodatkowo zweryfikowane bezpośrednio w kodzie źródłowym.

> **Weryfikacja bazowa (czysta):**
> - Składnia wszystkich plików PHP (`php -l`): **0 błędów**.
> - Kompilacja wszystkich plików Pythona (`ml-service/*.py`): **0 błędów**.
> - Ochrona przed SQL Injection (PDO `ATTR_EMULATE_PREPARES => false`), podstawowe escapowanie HTML (`e()`), CSRF na endpointach mutujących oraz `movie_keywords` JOIN (`movies.tmdb_id`) są spójne.
> - Klasy Tailwind CSS v4 w `app/css/output.css` oraz ikony `#icon-*` w `app/templates/icons.php` są aktualne i kompletne.
> - Brak wycieku odpowiedzi w grze „Film dnia” (`app/gra.php`, `app/api/daily_game.php`).

## Podsumowanie znalezisk (po deduplikacji)

| Priorytet | Liczba | Główne obszary |
| :--- | :---: | :--- |
| **Critical** | **1** | Przejęcie dowolnego konta bez hasła (`verify_email.php`) |
| **High** | **8** | Bezpieczeństwo sesji/resetu/rate-limitu, utrata grup przy usunięciu konta, race condition w ML i zaproszeniach, eksponowany prototyp HTML |
| **Medium** | **18** | Logika grup/znajomych/gry dnia, upload awatarów, walidacja social linków, UX modali/ocen/popoverów/motywów |
| **Low** | **14** | Drobne niespójności UI, komunikaty, tryb jasny, cache-busting, migracje/ML edge-case'y |

---

## Critical (natychmiastowa naprawa)

### C-1. Przejęcie dowolnego zweryfikowanego konta bez hasła przez `verify_email.php`
- **Pliki:** `app/verify_email.php` (linie 39–51, 64–80, 107–115), `app/config/account_security.php` (linie 283–289)
- **Przyczyna:**
  1. Przy `POST /verify_email.php` bez aktywnego `pending_verification_user_id` w sesji kod szuka **dowolnego aktywnego użytkownika** po `email` lub `username` (bez warunku `email_verified_at IS NULL`) i zapisuje jego ID w `$_SESSION['pending_verification_user_id']`.
  2. Następnie `verify_user_email_code()` w `app/config/account_security.php` dla już zweryfikowanego konta zwraca `['ok' => true, 'user' => [...]]` **bez sprawdzania kodu**, po czym `app/verify_email.php:114` natychmiast wywołuje `login_user(...)`.
  3. Druga ścieżka: samo wysłanie `action=resend` lub błędnego kodu zapisuje ID ofiary w sesji, a kolejne `GET /verify_email.php` w linii 46 loguje na to konto (dla konta już zweryfikowanego lub w momencie, gdy prawowity właściciel je zweryfikuje). Dodatkowo strona od razu ujawnia zamaskowany e-mail i `username` ofiary, a `action=resend` nie ma rate-limitu IP ani CAPTCHA.
- **Skutek:** Każdy niezalogowany użytkownik znający publiczny `username` (widoczny np. w profilach/rankingach) może w **jednym żądaniu POST** (`action=verify`, `identifier=<ofiara>`, `code=AAAA-AAAA`) zalogować się na konto ofiary.
- **Naprawa:**
  - Nigdy nie wywoływać `login_user()` w `app/verify_email.php:45-49` — dla już zweryfikowanego konta wyczyścić sesję weryfikacji i przekierować na `login.php`.
  - W `verify_user_email_code()` dla `email_verified_at !== null` zwrócić `['ok' => false, ...]` bez pola `user`.
  - W lookupie po `identifier` dodać `AND email_verified_at IS NULL`, nie wiązać `pending_verification_user_id` ani nie wyświetlać danych konta z nieautoryzowanego `POST`, logować automatycznie tylko jeśli `pending_verification_user_id` zostało ustawione w trakcie tej samej sesji po rejestracji/logowaniu hasłem (w przeciwnym razie oznaczyć e-mail jako zweryfikowany i przekierować na `login.php`), oraz dodać rate limit IP + CAPTCHA do `action=resend`.

---

## High (poważne błędy bezpieczeństwa, danych i stabilności)

### H-1. Password Reset Poisoning przez niezweryfikowany nagłówek `HTTP_HOST`
- **Plik:** `app/config/account_security.php` (linie 72–87, użyte w liniach 210 i 378)
- **Przyczyna:** `build_app_absolute_url()` buduje link resetu hasła bezpośrednio z `$_SERVER['HTTP_HOST']`.
- **Skutek:** Sfałszowanie nagłówka `Host: attacker.example` przy `POST /forgot_password.php` powoduje wysłanie do ofiary e-maila z prawdziwym tokenem resetu skierowanym na domenę atakującego.
- **Naprawa:** Dodać kanoniczne `APP_URL` w `.env` / `.env.example` i używać go w `build_app_absolute_url()` zamiast surowego `HTTP_HOST`.

### H-2. Całkowite obejście rate-limitera przez `X-Forwarded-For` i wyczerpywanie dysku plikami bucketów
- **Pliki:** `app/config/rate_limiter.php` (linie 13–32, 68–151)
- **Przyczyna:**
  1. Za lokalnym proxy (Caddy/Nginx na `127.0.0.1`/`::1`) `get_client_ip()` bierze **pierwszy** (kontrolowany przez klienta) adres z `HTTP_X_FORWARDED_FOR` zamiast ostatniego niezaufanego. Dodatkowo `str_starts_with($remoteAddr, '100.')` traktuje całą publiczną sieć `100.0.0.0/8` jako zaufane proxy zamiast CGNAT `100.64.0.0/10`.
  2. Klucze limitów (`login_account`, `verify_email_code`, `reset_password_ip`) zawierają IP klienta bez osobnego limitu niezależnego od IP.
  3. `rate_limit_check()` otwiera plik z trybem `'c+b'`, tworząc trwały plik w `logs/rate_limits/` dla każdego unikalnego IP bez sprzątania (GC).
- **Skutek:** Zmiana nagłówka `X-Forwarded-For` w każdym żądaniu omija wszystkie limity brute-force i może zapełnić dysk/inody serwera.
- **Naprawa:** Czytać `X-Forwarded-For` od prawej (lub nadpisywany przez proxy `X-Real-IP`) na podstawie jawnej listy zaufanych proxy; dodać limity per konto/kod niezależne od IP; nie tworzyć plików przy `rate_limit_check()` gdy `!is_file($path)` oraz usuwać wygasłe pliki.

### H-3. Polling w tle unieważnia 2-godzinny idle timeout sesji
- **Pliki:** `app/config/auth.php` (linie 100–115), `app/api/notifications.php` (linia 8), `app/api/group_state.php` (linia 8), `app/js/notifications.js` (linie 214–237), `app/js/group-room.js` (linie 652–683)
- **Przyczyna:** `start_session()` bezwarunkowo nadpisuje `$_SESSION['_last_activity'] = $now`. Ponieważ `notifications.js` (ładowany na każdej zalogowanej stronie) odpytuje `api/notifications.php` co 15 s (a `group-room.js` co 2,5 s), znacznik aktywności resetuje się bez przerwy.
- **Skutek:** Pozostawiona otwarta karta przeglądarki nigdy nie wygasa po `SESSION_IDLE_TIMEOUT_SECONDS` (7200 s).
- **Naprawa:** Dodać parametr `start_session(bool $touchActivity = true)` i wywoływać `start_session(false)` w pasywnych endpointach pollingowych (`api/notifications.php`, `api/group_state.php`).

### H-4. Przekazanie admina grupy nie aktualizuje `watch_groups.created_by` — usunięcie konta niszczy aktywne grupy lub zostawia grupy bez admina
- **Pliki:** `database/schema.sql` (linie 219–246), `app/config/groups_repository.php` (linie 1157–1268), `app/config/movies_repository.php` (linie 1635–1663)
- **Przyczyna:**
  1. `transfer_group_admin()` zmienia `group_members.role`, ale nie aktualizuje `watch_groups.created_by`.
  2. Klucz obcy `fk_wg_creator` ma `ON DELETE CASCADE`, a `delete_user_account()` wykonuje bezpośrednio `DELETE FROM users WHERE id = ?`.
  3. W `leave_watch_group()` usuwanie pustej grupy (`$totalMembers <= 1`) jest zagnieżdżone wewnątrz `if ($membership['is_admin'])`.
- **Skutek:** Jeśli założyciel przekaże admina komuś innemu, opuści grupę i później usunie swoje konto — **aktywna grupa innych użytkowników zostaje trwale usunięta**. Z kolei usunięcie konta przez jedynego admina (niebędącego `created_by`) zostawia grupę z **0 administratorami** (niezarządzalną i niemożliwą do usunięcia przy wyjściu ostatniego członka).
- **Naprawa:** Aktualizować `created_by` przy transferze admina (oraz zmienić `created_by` na `INT DEFAULT NULL` + `ON DELETE SET NULL`), w `delete_user_account()` przed usunięciem użytkownika przekazywać rolę `admin` kolejnemu członkowi / usuwać grupy 1-osobowe, oraz wynieść warunek `$totalMembers <= 1` poza gałąź `is_admin`.

### H-5. Nieatomowe akceptowanie zaproszenia do grupy pozwala dołączyć po anulowaniu zaproszenia przez admina
- **Plik:** `app/config/groups_repository.php` (linie 607–651, `respond_to_group_invitation`)
- **Przyczyna:** `SELECT` sprawdzający `status = 'pending'` odbywa się poza transakcją i bez `FOR UPDATE`. Wewnątrz transakcji `INSERT IGNORE INTO group_members` wykonuje się **przed** `UPDATE group_invitations`, a `rowCount()` z `UPDATE` nie jest sprawdzany.
- **Skutek:** W wyścigu między anulowaniem zaproszenia przez admina a kliknięciem „Dołącz” użytkownik trafia do `group_members` mimo cofniętego zaproszenia.
- **Naprawa:** Rozpocząć transakcję, najpierw wykonać `UPDATE group_invitations SET status = 'accepted', responded_at = NOW() WHERE id = ? AND invited_user_id = ? AND status = 'pending'`, przerwać z 404 jeśli `rowCount() === 0`, i dopiero wtedy wykonać `INSERT IGNORE INTO group_members`.

### H-6. Race condition w cache LRU (`OrderedDict`) w `ml-service/game.py` zwraca fałszywe HTTP 404 → 503
- **Pliki:** `ml-service/game.py` (linie 25–64), `ml-service/app.py` (linie 312–363), `app/config/related_movies.php` (linia 483)
- **Przyczyna:** Synchroniczne endpointy `def` w FastAPI wykonują się równolegle w puli wątków AnyIO, a `DailyGameEngine._cache` (`OrderedDict`, rozmiar 8) jest mutowany bez blokady (`move_to_end` / `popitem`). Ponieważ każde wyświetlenie `movie.php` odpytuje `/ml/game/closest`, 8-elementowy cache jest stale nadpisywany.
- **Skutek:** Wątek A po trafieniu w cache dostaje `KeyError` z `move_to_end()`, gdy wątek B w tym samym momencie usunął wpis. `app.py` łapie `KeyError` jako HTTP 404, a PHP zamienia go na HTTP 503 (*„Mikroserwis ML jest chwilowo niedostępny”*) w grze dnia i na stronach filmów.
- **Naprawa:** Zabezpieczyć dostęp do `self._cache` za pomocą `threading.Lock` (ciężkie obliczenia poza lockiem) i zwiększyć `cache_size`.

### H-7. Trwała nieaktualność cache `user_vectors` po chwilowej awarii `ml_recompute_user()`
- **Pliki:** `ml-service/app.py` (linie 165–183, 223–249), `app/rate_movie.php` (linia 121), `app/delete_rating.php` (linia 71), `app/survey.php` (linia 97)
- **Przyczyna:** Gdy wywołanie `ml_recompute_user()` nie powiedzie się (restart serwisu ML lub timeout 2 s), stary wiersz w `user_vectors` pozostaje w bazie. Przy kolejnych rekomendacjach `ml-service/app.py` i tak pobiera z MariaDB aktualne oceny/ankietę, ale bez sprawdzania `updated_at` ufa staremu wpisowi z `user_vectors` (a po usunięciu wszystkich ocen nie usuwa osieroconego wektora).
- **Skutek:** Rekomendacje indywidualne i grupowe mogą na stałe ignorować nowe/usunięte oceny użytkownika aż do kolejnego udanego `recompute`.
- **Naprawa:** Usuwać wpis z `user_vectors` po stronie PHP przy zmianie ocen/ankiety (lub gdy `ml_recompute_user()` zwróci `false`), oraz weryfikować aktualność / usuwać osierocone wektory w `app.py`.

### H-8. Stary prototyp z etapu 1 (`app/index.html` i `app/pages/*.html`) wystawiony w produkcyjnym `DocumentRoot`
- **Pliki:** `app/index.html`, `app/pages/*.html` (7 plików)
- **Przyczyna:** Katalog `app/` jest `DocumentRoot` serwera WWW. Domyślne konfiguracje Nginx/Apache/Caddy preferują `index.html` przed `index.php`, a wszystkie 8 statycznych plików HTML pozostaje publicznie dostępnych.
- **Skutek:** Na domyślnej konfiguracji `/` serwuje stary prototyp (z odrzuconym „Kołem fortuny” i nieaktywnymi „Serialami”), a statyczne `.html` omijają nagłówki bezpieczeństwa z `send_security_headers()` (CSP, `X-Frame-Options`, HSTS).
- **Naprawa:** Przenieść stary prototyp HTML poza `app/` (lub usunąć z `DocumentRoot`) oraz zaktualizować dyrektywy `@source` w `app/css/input.css`.

---

## Medium (istotne błędy funkcjonalne, UX i spójności danych)

### Bezpieczeństwo i konta
- **M-1. Lokalna CAPTCHA SVG zwraca jawny tekst kodu w znacznikach `<text>`** — `app/config/bot_protection.php` (121–140), `app/api/captcha.php` (12–20). *Naprawa:* renderować raster PNG przez GD z zakłóceniami (lub ścieżki `<path>` z jitterem jako fallback bez GD, nigdy plaintext `<text>`).
- **M-2. Obejście allowlisty domen social linków przez `\` i userinfo w `parse_url()`** — `app/config/profile_repository.php` (113–123, 172–196). *Naprawa:* odrzucać `\`, `user`, `pass`, `port`, spacje/znaki kontrolne i składać URL wyłącznie z `'https://' . $host . '/' . $path`.
- **M-3. Niezgodność długości `discord_handle` (`VARCHAR(100)` vs walidacja do 240/241 znaków) → błąd DB `22001` i osierocone awatary** — `app/config/profile_repository.php` (104–123, 725–769), `database/schema.sql` (428). *Naprawa:* walidować długość po normalizacji `<= 100` (oraz dodać bezpieczny `try/catch` usuwający `$uploadedNewPath` przy błędzie DB).
- **M-4. Upload awatara zapisuje surowy plik, gdy GD odrzuci spreparowany/uszkodzony obraz (poliglot)** — `app/config/profile_repository.php` (548–603), `app/uploads/avatars/.htaccess`. *Naprawa:* zwrócić błąd przy porażce GD zamiast fallbacku do surowego pliku i odrzucić `!is_uploaded_file()`.
- **M-5. Reset hasła nie unieważnia istniejących aktywnych sesji** — `app/config/account_security.php` (577–599), `app/config/auth.php` (171–252). *Naprawa:* dodać `session_version` w `users` (migracja `012`), inkrementować w `complete_password_reset()` i weryfikować w `enforce_verified_session_user()` (z łagodnym fallbackiem przed migracją).

### Grupy, znajomi i powiadomienia
- **M-6. Zatwierdzenie prośby o dodanie do grupy z dzwonka powiadomień wymusza niechciane przekierowanie na `group.php`** — `app/js/notifications.js` (88–91, 177–194), `app/api/group_actions.php` (42–47). *Naprawa:* podążać za `data.redirect` tylko przy `respond_group_invite` z `decision === 'accept'`.
- **M-7. Wyścigi i błędy walidacji w dobieraniu filmów grupowych (`pick_group_movie` i polling `group-room.js`)** — `app/config/groups_repository.php` (1492–1677), `app/js/group-room.js` (523–546, 652–683). *Naprawa:* walidacja `$dismissMovieId > 0`, brak przedwczesnego zerowania w `reset`, atomowy merge/zapis z `FOR UPDATE`, sprawdzenie `incomingVersion < stateVersion` i blokada nakładających się zapytań w `pollGroupState()`.
- **M-8. Wyścig przy zaproszeniach do znajomych (HTTP 500) i nieatomowe anulowanie potrafiące usunąć zaakceptowaną znajomość** — `app/config/social_repository.php` (288–325, 371–402). *Naprawa:* obsłużyć `SQLSTATE 23000 (1062)` i dodać `AND status = 'pending'` w `DELETE`.
- **M-9. Brak atomowości duplikatów zaproszeń/próśb do grupy oraz niepełne zamykanie duplikatów przy `decline`** — `app/config/groups_repository.php` (653–657, 817–839, 983–1007, 1129–1135). *Naprawa:* blokować wiersz grupy `FOR UPDATE` w transakcji, dodać `AND status = 'pending'` w `reject` i aktualizować wszystkie `pending` dla `(group_id, invited_user_id)` w `decline`; dodać blokadę `postGroupAction` w `group-room.js`.
- **M-10. `friends.js` czyści pole wyszukiwania po błędzie i ma wyścig z trwającym wyszukiwaniem** — `app/js/friends.js` (238–326). *Naprawa:* zwracać `boolean` z `performFriendAction()`, anulować timer/AbortController przy submit i porównywać `clean === lastQuery`.

### Filmy, oceny, recenzje i rekomendacje
- **M-11. Link „Spróbuj ponownie” na `movie.php` przy błędzie bazy prowadzi do `movies.php` zamiast `movie.php?id=...`** — `app/movie.php` (66–71, 142–145, 259–261).
- **M-12. Rozwinięcie/zwinięcie listy polecanych usuwa oceny zapisane przed chwilą przez Quick Rating** — `app/js/home-php.js` (177–182, 395–415), `app/js/quick-rating.js` (235–244).
- **M-13. Anulowana edycja recenzji na `movie.php` pozostaje w `#rating-review-text` i może nadpisać/skasować recenzję** — `app/js/movie-rating-php.js` (88–108).
- **M-14. Błąd CSRF (HTTP 403) w `my-reviews.js` przekierowuje zalogowanego użytkownika na `login.php` i kasuje niezapisaną edycję** — `app/js/my-reviews.js` (372–375, 426–429).

### Gra „Film dnia”, UI/CSS i baza danych
- **M-15. Gra dnia: `current_streak` nie zeruje się tego samego dnia po kliknięciu „Poddaj się”** — `app/config/daily_game_repository.php` (462–513).
- **M-16. Gra dnia: `input.focus()` wywoływany przy `input.disabled === true` + race `give_up`/`guess` i HTTP 500 przy duplikacie strzału** — `app/js/daily-game.js` (96–102, 524–557), `app/config/daily_game_repository.php` (347–422).
- **M-17. Trzy modale `<dialog>` zamykają się po kliknięciu w ich własny padding lub odstęp między sekcjami** — `app/js/quick-rating.js` (169–173), `app/js/browser-settings.js` (135–139), `app/js/cookies-consent.js` (122–126).
- **M-18. Defekty layoutu, ustawień przeglądarki i schematu DB:**
  1. Popover profilu na desktopie (`app/css/input.css:185-188`, `app/templates/header.php:229-256`).
  2. Baner cookies nachodzi na mobilny pasek nawigacji (`app/css/input.css:571-577`).
  3. Konflikt Ustawień przeglądarki z efektami sezonowymi i `prefers-reduced-motion` (`app/js/browser-settings.js:45-66`, `app/js/seasonal-effects.js:188-194`).
  4. Rozjazd `users.rated_movies_count` i dryf migracji SQL (`003`, `004`, `005`, `006`, `007`, nowa migracja `012` + synchronizacja `database/schema.sql`).

---

## Low (drobne błędy i usprawnienia)

| ID | Lokalizacja | Opis błędu |
| :--- | :--- | :--- |
| **L-1** | `app/account.php` (54–61) | Usunięcie konta nie usuwa pliku awatara z dysku (`uploads/avatars/`) oraz weryfikacja hasła przy usuwaniu konta nie ma rate-limitu. |
| **L-2** | `app/login.php` (181–188), `app/verify_email.php` (110–124) | Parametr `next` ginie przy przekierowaniu do nieukończonej ankiety `survey.php` (nie jest zapisywany w `$_SESSION['onboarding_next']`). |
| **L-3** | `app/profile.php` (74, 222–231) | Wysłanie zaproszenia do znajomych z `profile.php` nie wyświetla komunikatów flash `friends_notice` / `friends_error` (wyciekają później na `friends.php`). |
| **L-4** | `app/api/group_state.php` (39–48), `app/js/group-room.js` (664–674), `app/js/notifications.js` (224) | Licznik wygasania lobby 6h (`expiry_label`) nie aktualizuje się przy odpowiedzi `unchanged: true`; po wygaśnięciu sesji (401) polling kręci się w nieskończoność. |
| **L-5** | `app/config/groups_repository.php` (1874–1879) | Lista „Twoi znajomi (szybkie zaproszenie)” nie wyklucza znajomych z oczekującą prośbą `group_member_requests`, co pozwala kliknąć ich ponownie i dostać 409. |
| **L-6** | `app/my_reviews.php` (45–53), `app/js/my-reviews.js` (164–175) | Przy błędzie bazy danych strona jednocześnie pokazuje banner błędu i pusty stan „Nie masz jeszcze żadnych recenzji”. |
| **L-7** | `app/survey.php` (206–208) | Skrypty ankiety nie używają `asset_url()` (brak cache-bustingu `?v=<mtime>` po wdrożeniu zmian). |
| **L-8** | `app/movie.php` (235–236), `app/js/movie-rating-php.js` (172–181) | Błędy zapisu oceny po stronie serwera wyświetlają się na szaro (`text-muted`) zamiast na czerwono (`text-error`). |
| **L-9** | `app/ranking.php` (52–62), `app/js/ranking.js` (123–130) | Strona „Ranking ocen” ma błędny tytuł i nagłówek `<h1>` „Moje recenzje”, a inicjalizacja JS od razu nadpisuje komunikaty flash z PHP. |
| **L-10** | `app/rate_movie.php` (139–141) | Komunikat „Zapisano recenzję i ocenę.” wyświetla się nawet wtedy, gdy tekst recenzji jest pusty lub został usunięty. |
| **L-11** | `app/css/input.css` (114, 444), `app/templates/quick_rating_dialog.php` (84), `app/js/seasonal-effects.js` (66) | Defekty kontrastu w **Light Mode** (sztywno wpisane kolory ciemnego motywu: placeholder wyszukiwarki `#c9cbdc`, żółty `#f5c56b` w grze dnia, nieczytelny disabled przycisk zapisu oceny, białe płatki śniegu na białym tle). |
| **L-12** | `app/config/ml_client.php` (60–63), `app/js/daily-game.js` (189–205), `app/config/seasonal_events.php` (30) | HTTP 404 z ML (film spoza `embeddings.npz`) zamieniane na mylący błąd 503; o północy licznik pokazuje `24:00:00`; `seasonal_events.php` używa strefy serwera zamiast `Europe/Warsaw`. |
| **L-13** | `ml-service/app.py` (36), `app/config/groups_repository.php` (1539–1561) | Niezgodność limitu wielkości grupy: ML ma `max_length=50` dla `user_ids`, PHP nie ma limitu (grupy >50 osób dostają 422 i cichy fallback SQL). |
| **L-14** | `ml-service/db.py` (51–57, 146–166), `ml-service/config.py` (21–29) | `conn.close()` w `finally` bez sprawdzenia `conn.open` maskuje błędy połączenia; `except OperationalError` łapie błędy sieciowe zamiast kodu `1054`; puste `DB_PORT=` / `ML_PORT=` w `.env` wywala start ML (`ValueError`). |


---

## Status wdrożenia poprawek

Wszystkie pozycje z raportu (**C-1**, **H-1–H-8**, **M-1–M-18**, **L-1–L-14**) zostały naprawione w kodzie aplikacji, mikroserwisie ML oraz migracjach SQL:
- Dodano idempotentną migrację `database/migrations/014_security_and_consistency_fixes.sql` i zsynchronizowano `database/schema.sql`.
- Przeniesiono stary prototyp HTML z etapu 1 z `app/` do `docs/archive_stage1_prototype/`.
- Przebudowano `app/css/output.css` przy użyciu Tailwind CLI v4.
- Zweryfikowano składnię wszystkich plików PHP (`php -l`: 0 błędów) i Pythona (`py_compile`: 0 błędów).

### Wymagane kroki przy wdrożeniu na serwerze
1. Wykonać migrację bazy danych:
   ```bash
   mariadb -u moviematch_user -p moviematch < database/migrations/014_security_and_consistency_fixes.sql
   ```
2. Uzupełnić w produkcyjnym `.env` kanoniczny adres aplikacji `APP_URL=https://twoja-domena.pl` (oraz opcjonalnie `TRUSTED_PROXIES=`, jeśli ruch idzie przez niestandardowe proxy).
3. Zrestartować mikroserwis `moviematch-ml` (zmiany w `ml-service/game.py`, `app.py`, `db.py`, `config.py`).
