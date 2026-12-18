# Grupy, lobby tymczasowe, znajomi i powiadomienia (FR‑05, FR‑06, FR‑07, FR‑10, FR‑13)

Dokument opisuje zaimplementowany w Sprincie 3 moduł społecznościowy, sesje grupowe z dobieraniem listy 5 filmów oraz centrum powiadomień w aplikacji PHP.

---

## 1. Grupy stałe i tymczasowe lobby (FR‑07, FR‑06)

### Widoki i pliki
- [`app/groups.php`](../app/groups.php) + [`app/js/groups.js`](../app/js/groups.js) — lista grup i lobby użytkownika, sekcja oczekujących zaproszeń do grup, formularz dołączania kodem/linkiem oraz okno dialogowe tworzenia pokoju.
- [`app/join_group.php`](../app/join_group.php) — podgląd i dołączenie 1 kliknięciem przez link zaproszeniowy (`join_group.php?code=XXXXXXXX`).
- [`app/group.php`](../app/group.php) + [`app/js/group-room.js`](../app/js/group-room.js) — pokój grupy/lobby ze wspólnym dobieraniem listy 5 filmów, kodem/linkiem zaproszeniowym, listą uczestników, zaproszeniami i prośbami.
- [`app/group_manage.php`](../app/group_manage.php) + [`app/js/group-manage.js`](../app/js/group-manage.js) — panel administracyjny grupy (wyłącznie dla roli `admin`).
- [`app/config/groups_repository.php`](../app/config/groups_repository.php) — logika biznesowa i zapytania PDO.
- API: [`app/api/group_actions.php`](../app/api/group_actions.php), [`app/api/group_match.php`](../app/api/group_match.php), [`app/api/group_state.php`](../app/api/group_state.php).

### Rodzaje pokoi i ich tworzenie
W oknie **„Utwórz grupę”** użytkownik wybiera wyraźnie jeden z dwóch typów pokoju (karty z ikoną, widocznym wskaźnikiem radio, plakietką **„Wybrano”** oraz dynamicznym przyciskiem akcji):
1. **Grupa stała (`is_temporary = 0`)** — pozostaje na koncie bez limitu czasu. Twórca otrzymuje rolę administratora i może zarządzać uczestnikami, zaproszeniami i ustawieniami.
2. **Tymczasowe lobby (`is_temporary = 1`)** — szybki pokój na jeden seans. Automatycznie usuwane po **6 godzinach braku aktywności** (`purge_expired_temporary_groups()` sprawdza `last_activity_at < NOW() - INTERVAL 6 HOUR`, każda akcja w pokoju odświeża znacznik przez `touch_watch_group()`).

Każdy pokój otrzymuje kryptograficznie losowy 8-znakowy kod zaproszenia (`invite_code`) oraz gotowy link (`join_group.php?code=...`).

---

## 2. Dobieranie grupowe — lista 5 filmów z plakatami (FR‑10)

### Jak działa algorytm i synchronizacja
Dobieranie wymaga **co najmniej dwóch aktywnych członków**. Po dołączeniu drugiej osoby pokój automatycznie odblokowuje przyciski. Gdy w grupie zostanie jedna osoba, dotychczasowe propozycje pozostają widoczne.

API zwraca HTTP 400 dla nieznanego trybu lub próby odrzucenia filmu spoza bieżącej listy. Zbyt mała grupa oraz zmiana składu lub wersji pokoju w trakcie doboru skutkują HTTP 409. Serwer zapisuje odrzucenia i nową listę w jednej transakcji po ponownym sprawdzeniu stanu pokoju.

1. Kliknięcie **„Dobierz 5 filmów dla grupy”** (lub **„Dobierz 5 innych filmów”** / **„Losuj 5 z dopasowanych”**) wysyła żądanie `POST app/api/group_match.php` z `group_id`, `csrf_token` i trybem `mode`:
   - `match` — pierwsze dobranie 5 najlepiej dopasowanych filmów dla wszystkich członków pokoju.
   - `next` — zapisuje obecnie wyświetlaną piątkę w `group_rejected_movies` i dobiera kolejne 5 tytułów.
   - `random` — odrzuca bieżącą piątkę i losuje 5 filmów z puli Top 25 najlepszych dopasowań grupowych.
   - `dismiss_one` (wymaga `movie_id`) — odrzuca jeden wskazany film z listy i natychmiast dobiera 1 zastępczy tytuł, utrzymując pełną listę 5 propozycji.
   - `reset` — czyści `group_rejected_movies` dla danej grupy i dobiera świeżą listę 5 filmów od nowa.
2. Backend (`pick_group_movie()`) odpytuje mikroserwis ML przez `POST /ml/groups/recommend` (algorytm *Blended Average + Least Misery*, szczegóły w [ML_API.md](ML_API.md#34-post-mlgroupsrecommend--rekomendacje-grupowe-sprint-3-fr-10)). Gdy ML nie odpowiada lub po sprawdzeniu katalogu brakuje propozycji, PHP uzupełnia listę przez `fetch_fallback_sql_group_recommendations()`. Pomija odrzucone filmy i duplikaty.
3. Wybrana lista 5 pozycji zapisywana jest w kolumnie `watch_groups.current_movies_json` (migracja [`010_survey_scale_and_group_list.sql`](../database/migrations/010_survey_scale_and_group_list.sql)), a pierwszy element dodatkowo aktualizuje `current_movie_id`, `current_match_percent` i `current_match_reason` (dla podglądu na `groups.php` i pełnej zgodności wstecznej).
4. Każdy zapis podbija `watch_groups.state_version`. Skrypt `app/js/group-room.js` odpytuje co **2,5 s** (z pauzą w nieaktywnej karcie) `GET app/api/group_state.php?id=...&since_version=...`. Gdy `state_version` się zmieni, lista 5 filmów z plakatami (`aspect-[2/3]`), uczestnicy, prośby i zaproszenia odświeżają się na żywo u wszystkich osób w pokoju.

---

## 3. Zarządzanie grupą, zaproszenia i prośby (FR‑13)

- **Administrator (`role = 'admin'`):**
  - Zmienia nazwę grupy, regeneruje kod zaproszeniowy, przekazuje rolę administratora innemu członkowi, usuwa członków i usuwa całą grupę (`app/group_manage.php`).
  - Wysyła zaproszenia do grupy po nazwie użytkownika, e-mailu lub z listy znajomych (`group_invitations`, migracja [`009_group_invitations.sql`](../database/migrations/009_group_invitations.sql)). Zaproszona osoba musi potwierdzić dołączenie (na `groups.php`, na stronie głównej lub w centrum powiadomień).
  - Rozpatruje prośby członków o dodanie nowych osób (`group_member_requests`): akceptacja wysyła zaproszenie do wskazanej osoby.
- **Zwykły członek (`role = 'member'`):**
  - Może wysyłać do administratora prośby o zaproszenie wybranej osoby (lub anulować własną oczekującą prośbę).
  - Może opuścić grupę w dowolnym momencie (okno potwierdzenia w `group.php`).

---

## 4. Znajomi (FR‑05)

- Widok: [`app/friends.php`](../app/friends.php) + [`app/js/friends.js`](../app/js/friends.js).
- Backend: [`app/config/social_repository.php`](../app/config/social_repository.php) + [`app/api/friends.php`](../app/api/friends.php).
- Tabela `friendships` (migracja [`007_friends_groups_lobby.sql`](../database/migrations/007_friends_groups_lobby.sql)) przechowuje znormalizowaną parę `(user_low_id, user_high_id)` z unikalnym indeksem — uniemożliwia duplikaty i automatycznie spina wzajemne zaproszenia.
- Obsługiwane akcje: wyszukiwanie aktywnych użytkowników, wysyłanie zaproszenia (`send_request`), akceptacja (`accept`), odrzucenie/anulowanie (`decline` / `cancel`) oraz usunięcie ze znajomych (`remove`).
- Zaakceptowani znajomi pojawiają się w pokoju grupy jako przyciski szybkiego zaproszenia (dla admina) lub wysłania prośby (dla członka).

---

## 5. System powiadomień

- Backend: [`app/config/notifications_repository.php`](../app/config/notifications_repository.php) + [`app/api/notifications.php`](../app/api/notifications.php).
- Frontend: [`app/templates/header.php`](../app/templates/header.php), [`app/templates/footer.php`](../app/templates/footer.php), [`app/js/notifications.js`](../app/js/notifications.js).

### Źródła powiadomień (agregacja na żywo)
1. **Przychodzące zaproszenia do znajomych** (`friendships` ze statusem `pending` dla `addressee_id = user_id`) — z akcjami **Akceptuj** / **Odrzuć** bezpośrednio w panelu powiadomień.
2. **Przychodzące zaproszenia do grup** (`group_invitations` ze statusem `pending` dla `invited_user_id = user_id`) — z akcjami **Dołącz** / **Odrzuć** bezpośrednio w panelu powiadomień.
3. **Oczekujące prośby członków w grupach administrowanych przez użytkownika** (`group_member_requests` ze statusem `pending`) — z akcją **Zaproś** lub linkiem **Otwórz grupę**.

### Interfejs i odświeżanie
- W nagłówku obok ikony profilu znajduje się przycisk dzwonka (`#icon-bell`) z licznikiem aktywnych powiadomień (np. `1`, `2`, `9+`).
- Dodatkowo liczniki wyświetlają się przy pozycjach **Grupy** (zaproszenia + prośby admina) oraz **Znajomi** (zaproszenia do znajomych) w nawigacji.
- `app/js/notifications.js` odświeża stan co **15 sekund** (wstrzymywane przy ukrytej karcie przeglądarki) oraz natychmiast po otwarciu panelu lub wykonaniu akcji.
