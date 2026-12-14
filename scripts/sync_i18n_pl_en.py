"""
MovieMatch — Synchronizacja dwujęzycznych danych (PL + EN) z TMDB do MariaDB.

Ujednolica język w bazie danych (bez zmian w strukturze istniejących kolumn):
  - genres: name (EN), name_en (EN), name_pl (PL)
  - movies: title (kanoniczny EN), title_en (EN), title_pl (PL),
            overview (kanoniczny EN), overview_en (EN), overview_pl (PL),
            i18n_synced_at (znacznik zakończenia synchronizacji wiersza)

Wykorzystuje pojedyncze zapytanie TMDB na film:
  GET /3/movie/{tmdb_id}?language=en-US&append_to_response=translations
dzięki czemu pobiera jednocześnie wersję angielską i polską w 1 wywołaniu HTTP.

Przykłady uruchomienia:
  python3 scripts/sync_i18n_pl_en.py --limit 10 --dry-run
  python3 scripts/sync_i18n_pl_en.py --workers 12
  python3 scripts/sync_i18n_pl_en.py --force --workers 12
"""

from __future__ import annotations

import argparse
from concurrent.futures import ThreadPoolExecutor, as_completed
import os
from pathlib import Path
import threading
import time
from typing import Any

from dotenv import load_dotenv
import mysql.connector
import requests
from requests.adapters import HTTPAdapter


def load_project_env() -> None:
    repo_env = Path(__file__).resolve().parent.parent / ".env"
    candidates = [
        repo_env,
        Path("/srv/projekt/MovieMatch/.env"),
        Path("/srv/projekt/.env"),
    ]
    for path in candidates:
        if path.is_file():
            load_dotenv(path, override=False)


load_project_env()

TMDB_BEARER_TOKEN = os.environ.get("TMDB_BEARER_TOKEN", "").strip()

DB_CONFIG = {
    "host": os.environ.get("DB_HOST", "localhost"),
    "port": int(os.environ.get("DB_PORT", "3306")),
    "user": os.environ.get("DB_USER", "moviematch_user"),
    "password": os.environ.get("DB_PASSWORD", ""),
    "database": os.environ.get("DB_NAME", "moviematch"),
    "charset": "utf8mb4",
    "use_unicode": True,
}

HEADERS = {
    "Authorization": f"Bearer {TMDB_BEARER_TOKEN}",
    "accept": "application/json",
}

POLISH_GENRE_OVERRIDES = {
    "film TV": "Film TV",
    "Science Fiction": "Sci-Fi",
}

UPSERT_GENRE_I18N_SQL = """
INSERT INTO genres (tmdb_genre_id, name, name_en, name_pl)
VALUES (%s, %s, %s, %s)
ON DUPLICATE KEY UPDATE
    name = VALUES(name),
    name_en = VALUES(name_en),
    name_pl = VALUES(name_pl);
"""

UPDATE_MOVIE_I18N_SQL = """
UPDATE movies
SET title = %s,
    title_en = %s,
    title_pl = %s,
    overview = %s,
    overview_en = %s,
    overview_pl = %s,
    i18n_synced_at = NOW()
WHERE id = %s;
"""

_thread_local = threading.local()


def get_http_session() -> requests.Session:
    session = getattr(_thread_local, "session", None)
    if session is None:
        session = requests.Session()
        adapter = HTTPAdapter(pool_connections=32, pool_maxsize=32)
        session.mount("https://", adapter)
        session.headers.update(HEADERS)
        _thread_local.session = session
    return session


def clean_str(value: Any, max_len: int | None = None) -> str | None:
    if not isinstance(value, str):
        return None
    cleaned = value.strip()
    if not cleaned:
        return None
    if max_len is not None:
        cleaned = cleaned[:max_len]
    return cleaned


def normalize_polish_genre(name: str) -> str:
    cleaned = name.strip()
    if not cleaned:
        return cleaned
    if cleaned in POLISH_GENRE_OVERRIDES:
        return POLISH_GENRE_OVERRIDES[cleaned]
    # Zachowaj akronimy typu "Sci-Fi", ale popraw małe litery na początku (np. "akcja" -> "Akcja")
    if cleaned[0].islower():
        return cleaned[0].upper() + cleaned[1:]
    return cleaned


def tmdb_get_json(url: str, max_retries: int = 4) -> dict[str, Any] | None:
    session = get_http_session()
    last_exc: Exception | None = None

    for attempt in range(1, max_retries + 1):
        try:
            resp = session.get(url, timeout=15)
            if resp.status_code == 404:
                return None
            if resp.status_code == 429:
                retry_after = int(resp.headers.get("Retry-After", "3"))
                time.sleep(max(1, min(retry_after, 15)))
                continue
            if resp.status_code >= 500:
                time.sleep(min(2.0 * attempt, 8.0))
                continue
            resp.raise_for_status()
            return resp.json()
        except requests.RequestException as exc:
            last_exc = exc
            time.sleep(min(1.5 * attempt, 6.0))

    if last_exc is not None:
        raise last_exc
    return None


def sync_genres_i18n(cursor, dry_run: bool = False) -> int:
    en_data = tmdb_get_json("https://api.themoviedb.org/3/genre/movie/list?language=en-US")
    pl_data = tmdb_get_json("https://api.themoviedb.org/3/genre/movie/list?language=pl-PL")

    if not en_data or not pl_data:
        raise RuntimeError("Nie udało się pobrać listy gatunków z TMDB.")

    en_map: dict[int, str] = {}
    for g in en_data.get("genres", []):
        gid = g.get("id")
        name = clean_str(g.get("name"), 100)
        if gid is not None and name:
            en_map[int(gid)] = name

    pl_map: dict[int, str] = {}
    for g in pl_data.get("genres", []):
        gid = g.get("id")
        name = clean_str(g.get("name"), 100)
        if gid is not None and name:
            pl_map[int(gid)] = normalize_polish_genre(name)

    all_ids = sorted(set(en_map.keys()) | set(pl_map.keys()))
    rows: list[tuple[int, str, str, str]] = []
    for gid in all_ids:
        name_en = en_map.get(gid) or pl_map.get(gid) or ""
        name_pl = pl_map.get(gid) or name_en
        if name_en:
            rows.append((gid, name_en, name_en, name_pl))

    if dry_run:
        print(f"[DRY-RUN] Gatunki ({len(rows)}):")
        for gid, _, n_en, n_pl in rows:
            print(f"  tmdb_genre_id={gid:<6} EN={n_en:<18} PL={n_pl}")
        return len(rows)

    if rows:
        cursor.executemany(UPSERT_GENRE_I18N_SQL, rows)
    print(f"Zsynchronizowano {len(rows)} gatunków (EN + PL).")
    return len(rows)


def pick_translation_data(
    translations: list[dict[str, Any]],
    lang: str,
    preferred_region: str | None = None,
) -> dict[str, Any]:
    """Wybiera najlepszy blok tłumaczenia dla danego języka (najpierw preferowany region, potem dowolny)."""
    exact_region: dict[str, Any] | None = None
    any_lang: list[dict[str, Any]] = []

    for item in translations:
        if not isinstance(item, dict):
            continue
        if (item.get("iso_639_1") or "").lower() != lang:
            continue
        data = item.get("data")
        if not isinstance(data, dict):
            continue
        region = (item.get("iso_3166_1") or "").upper()
        if preferred_region and region == preferred_region:
            exact_region = data
            break
        any_lang.append(data)

    if exact_region is not None:
        return exact_region
    if any_lang:
        # Preferuj wpis, który ma niepusty opis lub tytuł
        for candidate in any_lang:
            if clean_str(candidate.get("overview")) or clean_str(candidate.get("title")):
                return candidate
        return any_lang[0]
    return {}


def fetch_movie_bilingual(
    movie_id: int,
    tmdb_id: int,
    fallback_title: str,
    fallback_overview: str | None,
) -> dict[str, Any]:
    url = f"https://api.themoviedb.org/3/movie/{tmdb_id}?language=en-US&append_to_response=translations"
    data = tmdb_get_json(url)

    if data is None:
        # Film usunięty z TMDB (404) — zachowaj istniejące dane i oznacz jako przetworzony
        safe_title = clean_str(fallback_title, 255) or f"Movie #{tmdb_id}"
        safe_ov = clean_str(fallback_overview)
        return {
            "movie_id": movie_id,
            "tmdb_id": tmdb_id,
            "not_found": True,
            "title_en": safe_title,
            "title_pl": safe_title,
            "overview_en": safe_ov,
            "overview_pl": None,
            "has_pl_title_distinct": False,
            "has_pl_overview": False,
        }

    translations_raw = (data.get("translations") or {}).get("translations") or []
    en_tr = pick_translation_data(translations_raw, "en", "US")
    pl_tr = pick_translation_data(translations_raw, "pl", "PL")

    orig_lang = (data.get("original_language") or "").lower().strip()
    orig_title = clean_str(data.get("original_title"), 255)

    title_en = (
        clean_str(data.get("title"), 255)
        or clean_str(en_tr.get("title"), 255)
        or orig_title
        or clean_str(fallback_title, 255)
        or f"Movie #{tmdb_id}"
    )

    overview_en = (
        clean_str(data.get("overview"))
        or clean_str(en_tr.get("overview"))
        or clean_str(fallback_overview)
    )

    pl_title_raw = clean_str(pl_tr.get("title"), 255)
    if pl_title_raw:
        title_pl = pl_title_raw
    elif orig_lang == "pl" and orig_title:
        title_pl = orig_title
    else:
        # Gdy brak osobnego polskiego tytułu dystrybucyjnego (np. Interstellar, Avatar), użyj tytułu EN
        title_pl = title_en

    overview_pl = clean_str(pl_tr.get("overview"))

    return {
        "movie_id": movie_id,
        "tmdb_id": tmdb_id,
        "not_found": False,
        "title_en": title_en,
        "title_pl": title_pl,
        "overview_en": overview_en,
        "overview_pl": overview_pl,
        "has_pl_title_distinct": bool(pl_title_raw and pl_title_raw != title_en),
        "has_pl_overview": overview_pl is not None,
    }


def format_eta(seconds: float) -> str:
    secs = max(0, int(round(seconds)))
    mins, rem = divmod(secs, 60)
    hours, mins = divmod(mins, 60)
    if hours > 0:
        return f"{hours}h {mins:02d}m {rem:02d}s"
    return f"{mins}m {rem:02d}s"


def sync_movies_i18n(
    conn,
    cursor,
    limit: int | None = None,
    workers: int = 12,
    commit_every: int = 100,
    force: bool = False,
    dry_run: bool = False,
) -> None:
    where_clause = "" if force else "WHERE i18n_synced_at IS NULL"
    limit_clause = f"LIMIT {int(limit)}" if limit is not None and limit > 0 else ""

    cursor.execute(
        f"""
        SELECT id, tmdb_id, title, overview
        FROM movies
        {where_clause}
        ORDER BY COALESCE(vote_count, 0) DESC, id ASC
        {limit_clause};
        """
    )
    movies = cursor.fetchall()
    total = len(movies)

    if total == 0:
        print("Wszystkie filmy są już zsynchronizowane (EN + PL).")
        return

    print(
        f"Rozpoczynam synchronizację {total} filmów (workers={workers}, force={force}, dry_run={dry_run})...",
        flush=True,
    )

    started_at = time.monotonic()
    processed = 0
    errors = 0
    not_found_count = 0
    pl_overview_count = 0
    pl_distinct_title_count = 0
    pending_updates: list[tuple[Any, ...]] = []

    def flush_batch() -> None:
        nonlocal pending_updates
        if not pending_updates or dry_run:
            pending_updates = []
            return
        cursor.executemany(UPDATE_MOVIE_I18N_SQL, pending_updates)
        conn.commit()
        pending_updates = []

    with ThreadPoolExecutor(max_workers=max(1, min(workers, 24))) as executor:
        # Przetwarzaj w oknach po 500 filmów, aby nie trzymać tysięcy obiektów Future naraz
        chunk_size = 500
        for chunk_start in range(0, total, chunk_size):
            chunk = movies[chunk_start : chunk_start + chunk_size]
            future_map = {
                executor.submit(fetch_movie_bilingual, mid, tid, title or "", ov): (mid, tid)
                for mid, tid, title, ov in chunk
            }

            for future in as_completed(future_map):
                mid, tid = future_map[future]
                processed += 1
                try:
                    res = future.result()
                except Exception as exc:
                    errors += 1
                    print(f"[BŁĄD] movie_id={mid} tmdb_id={tid}: {exc}", flush=True)
                    continue

                if res["not_found"]:
                    not_found_count += 1
                if res["has_pl_overview"]:
                    pl_overview_count += 1
                if res["has_pl_title_distinct"]:
                    pl_distinct_title_count += 1

                if dry_run:
                    ov_pl_preview = (res["overview_pl"] or "BRAK")[:70]
                    print(
                        f"  id={res['movie_id']} tmdb={res['tmdb_id']} | "
                        f"EN='{res['title_en']}' | PL='{res['title_pl']}' | "
                        f"OV_PL='{ov_pl_preview}...'",
                        flush=True,
                    )
                else:
                    pending_updates.append(
                        (
                            res["title_en"],
                            res["title_en"],
                            res["title_pl"],
                            res["overview_en"],
                            res["overview_en"],
                            res["overview_pl"],
                            res["movie_id"],
                        )
                    )
                    if len(pending_updates) >= commit_every:
                        flush_batch()

                if processed % 250 == 0 or processed == total:
                    elapsed = max(0.001, time.monotonic() - started_at)
                    rate = processed / elapsed
                    eta = (total - processed) / rate if rate > 0 else 0.0
                    pct = (processed / total) * 100.0
                    print(
                        f"[{processed}/{total}] {pct:5.1f}% | {rate:5.1f} film/s | "
                        f"ETA {format_eta(eta)} | PL opisy: {pl_overview_count} | "
                        f"PL inne tytuły: {pl_distinct_title_count} | 404: {not_found_count} | błędy: {errors}",
                        flush=True,
                    )

        flush_batch()

    elapsed_total = time.monotonic() - started_at
    print(
        f"Zakończono w {format_eta(elapsed_total)}! "
        f"Przetworzono: {processed}, PL opisy: {pl_overview_count}/{processed}, "
        f"PL odrębne tytuły: {pl_distinct_title_count}, 404: {not_found_count}, błędy: {errors}.",
        flush=True,
    )


def main() -> None:
    parser = argparse.ArgumentParser(
        description="Synchronize bilingual (EN + PL) genres, movie titles, and overviews from TMDB."
    )
    parser.add_argument("--limit", type=int, default=None, help="Maksymalna liczba filmów w tym uruchomieniu")
    parser.add_argument("--workers", type=int, default=12, help="Liczba równoległych wątków HTTP (domyślnie 12)")
    parser.add_argument("--commit-every", type=int, default=100, help="Commit do MariaDB co N filmów (domyślnie 100)")
    parser.add_argument("--force", action="store_true", help="Przesynchronizuj również filmy już oznaczone i18n_synced_at")
    parser.add_argument("--genres-only", action="store_true", help="Zsynchronizuj wyłącznie gatunki (genres)")
    parser.add_argument("--dry-run", action="store_true", help="Tylko podgląd — bez zapisu do bazy danych")
    args = parser.parse_args()

    if not TMDB_BEARER_TOKEN:
        raise RuntimeError("Brak zmiennej środowiskowej TMDB_BEARER_TOKEN.")
    if not DB_CONFIG["password"]:
        raise RuntimeError("Brak zmiennej środowiskowej DB_PASSWORD.")

    conn = mysql.connector.connect(**DB_CONFIG)
    cursor = conn.cursor()
    try:
        sync_genres_i18n(cursor, dry_run=args.dry_run)
        if not args.dry_run:
            conn.commit()

        if not args.genres_only:
            sync_movies_i18n(
                conn=conn,
                cursor=cursor,
                limit=args.limit,
                workers=args.workers,
                commit_every=args.commit_every,
                force=args.force,
                dry_run=args.dry_run,
            )
    finally:
        cursor.close()
        conn.close()


if __name__ == "__main__":
    main()
