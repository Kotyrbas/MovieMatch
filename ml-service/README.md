# MovieMatch — Mikroserwis ML (`ml-service/`)

Lekki mikroserwis rekomendacji (**Python 3.11 + FastAPI + `numpy`**), działający lokalnie na serwerze pod `http://127.0.0.1:8001`.  
Przeglądarka **nigdy** nie łączy się z nim bezpośrednio — wszystkie wywołania idą z PHP (`app/config/ml_client.php`).

## Struktura modułu
- `app.py` — API HTTP FastAPI (`/ml/health`, `/ml/users/{user_id}/recompute`, `/ml/users/{user_id}/recommend`, `/ml/groups/recommend`, `/ml/game/*`)
- `recommender.py` — czysty silnik wektorowy w `numpy` (indywidualny + grupowy *Blended Average + Least Misery*; zero PyTorcha w RAM; ~1–10 ms na zapytanie)
- `game.py` — silnik minigry dziennej typu Contexto (`/ml/game/rank`, `/ml/game/hint`, `/ml/game/closest`)
- `db.py` — zapytania MariaDB przez `PyMySQL` (w tym wsadowe `IN (...)` dla grup; `ratings`, `user_onboarding_*`, `user_rejected_movies`, `user_vectors`)
- `config.py` — konfiguracja z głównego pliku `.env` repozytorium (można nadpisać zmienną `ENV_FILE`)
- `build_embeddings.py` — skrypt offline generujący macierz hybrydową **403D** (`data/embeddings.npz`, ~13 MB)
- `show_recommendations.py` — narzędzie CLI do podglądu ładnej tabeli rekomendacji dla wybranego `user_id`
- `show_group_recommendations.py` — narzędzie CLI do podglądu i porównania (`--compare`) rekomendacji grupowych dla listy `user_ids`

> Szukasz instrukcji **jak wywoływać API z PHP / tunelu SSH**? Zobacz **[`docs/ML_API.md`](../docs/ML_API.md)**.

## Uruchomienie na serwerze produkcyjnym (Debian 12)

### 1. Utworzenie środowiska (tylko lekkie zależności online — bez PyTorcha!)
```bash
cd ml-service
python3 -m venv .venv
.venv/bin/pip install --upgrade pip
.venv/bin/pip install -r requirements.txt
```

### 2. Dostarczenie pliku `data/embeddings.npz`
Przy starcie usługa pobiera `movies.id` z MariaDB. Rekomendacje i gra korzystają z tych wierszy pliku, których identyfikatory są w katalogu. Podpięta baza musi używać tego samego przypisania identyfikatorów do filmów co plik. Dla `seed_sample.sql` i pełnego indeksu zespołu pole `movies_loaded` w `GET /ml/health` powinno wynosić 30.

Po wymianie katalogu lub pliku wektorów uruchom usługę ponownie. Jeśli podczas startu MariaDB nie odpowiada, usługa zapisuje ostrzeżenie i wczytuje indeks z pliku. Po odzyskaniu połączenia uruchom ją ponownie, żeby przefiltrować indeks. PHP sprawdza dostępność podpowiedzi przed jej naliczeniem i uzupełnia niepełne listy rekomendacji z bazy.

Testy zgodności indeksu z katalogiem uruchom z katalogu `ml-service` poleceniem `python -m unittest test_catalog`. Używają tymczasowego pliku z czterema filmami i wymagają tylko NumPy.

* **Szybka opcja (bez instalowania PyTorcha na serwerze):** wgraj gotowy plik `embeddings.npz` do `ml-service/data/embeddings.npz` (np. przez `scp`).
* **Opcja pełna (wygenerowanie bezpośrednio na serwerze po dodaniu nowych filmów):**
  ```bash
  .venv/bin/pip install --index-url https://download.pytorch.org/whl/cpu torch
  .venv/bin/pip install -r requirements-offline.txt
  .venv/bin/python build_embeddings.py
  ```

### 3. Uruchomienie ręczne (test)
```bash
.venv/bin/uvicorn app:app --host 127.0.0.1 --port 8001
```

### 4. Uruchomienie jako usługa systemowa (`systemd`)
Przykładowy plik `/etc/systemd/system/moviematch-ml.service`:
```ini
[Unit]
Description=MovieMatch ML Microservice (FastAPI)
After=network.target mariadb.service

[Service]
Type=simple
User=<UZYTKOWNIK_SYSTEMOWY>
Group=projekt
WorkingDirectory=/srv/projekt/MovieMatch/ml-service
Environment="ENV_FILE=/srv/projekt/MovieMatch/.env"
ExecStart=/srv/projekt/MovieMatch/ml-service/.venv/bin/uvicorn app:app --host 127.0.0.1 --port 8001 --workers 1
Restart=on-failure
RestartSec=3

[Install]
WantedBy=multi-user.target
```

Włączenie usługi:
```bash
sudo systemctl daemon-reload
sudo systemctl enable --now moviematch-ml
curl -s http://127.0.0.1:8001/ml/health
```

## Endpointy (szczegóły w [`docs/ML_API.md`](../docs/ML_API.md))
- `GET /ml/health` — status serwisu i liczba załadowanych filmów
- `POST /ml/users/{user_id}/recompute` — przelicza wektor użytkownika (z `ratings`, `user_onboarding_genres`, `user_onboarding_movie_responses`) i zapisuje do `user_vectors`
- `GET /ml/users/{user_id}/recommend?limit=10` — zwraca top rekomendacje indywidualne z wykluczeniem ocenionych, obejrzanych w ankiecie (`seen = 1`) oraz odrzuconych (`user_rejected_movies`)
- `POST /ml/groups/recommend` — bezstanowe rekomendacje grupowe (FR-10, 1–50 użytkowników, *Blended Average + Least Misery*, tryby obejrzanych `smart` / `any` / `all`, zwraca `member_scores` i `seen_by`)
- `GET /ml/game/rank`, `/ml/game/hint`, `/ml/game/closest` — pomocnicze endpointy ukrytej minigry dziennej (Contexto)
