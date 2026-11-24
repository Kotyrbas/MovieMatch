from dotenv import load_dotenv
import os
import time
import mysql.connector
import requests

load_dotenv("/srv/projekt/.env")

TMDB_BEARER_TOKEN = os.environ.get("TMDB_BEARER_TOKEN", "")

DB_CONFIG = {
    "host": os.environ.get("DB_HOST", "localhost"),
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

UPSERT_KEYWORD_SQL = """
INSERT INTO keywords (tmdb_keyword_id, name)
VALUES (%s, %s)
ON DUPLICATE KEY UPDATE
    name = VALUES(name);
"""

LINK_MOVIE_KEYWORD_SQL = """
INSERT IGNORE INTO movie_keywords (movie_tmdb_id, keyword_id)
VALUES (%s, %s);
"""


def tmdb_get(url: str) -> dict:
    resp = requests.get(url, headers=HEADERS, timeout=15)
    if resp.status_code == 429:
        retry_after = int(resp.headers.get("Retry-After", "5"))
        print(f"Rate limit (429). Waiting {retry_after}s...")
        time.sleep(retry_after)
        resp = requests.get(url, headers=HEADERS, timeout=15)
    resp.raise_for_status()
    return resp.json()


def fetch_movie_keywords(tmdb_id: int) -> list[tuple[int, str]]:
    data = tmdb_get(f"https://api.themoviedb.org/3/movie/{tmdb_id}/keywords")
    raw_keywords = data.get("keywords", [])

    cleaned: list[tuple[int, str]] = []
    seen_ids: set[int] = set()

    for kw in raw_keywords:
        kw_id = kw.get("id")
        name = (kw.get("name") or "").strip()
        if kw_id is not None and name and kw_id not in seen_ids:
            seen_ids.add(int(kw_id))
            cleaned.append((int(kw_id), name[:150]))

    return cleaned


def load_keyword_map(cursor) -> dict[int, int]:
    cursor.execute("SELECT id, tmdb_keyword_id FROM keywords;")
    return {tmdb_kw_id: local_id for local_id, tmdb_kw_id in cursor.fetchall()}


def sync_keywords(batch_limit: int = 500, commit_every: int = 25) -> None:
    if not TMDB_BEARER_TOKEN:
        raise RuntimeError("Missing TMDB_BEARER_TOKEN environment variable.")
    if not DB_CONFIG["password"]:
        raise RuntimeError("Missing DB_PASSWORD environment variable.")

    conn = mysql.connector.connect(**DB_CONFIG)
    cursor = conn.cursor()

    try:
        # Bierzemy filmy, które nie mają jeszcze żadnych powiązań w movie_keywords
        cursor.execute(
            """
            SELECT m.tmdb_id
            FROM movies m
            LEFT JOIN movie_keywords mk ON m.tmdb_id = mk.movie_tmdb_id
            WHERE mk.movie_tmdb_id IS NULL
            GROUP BY m.tmdb_id
            ORDER BY m.vote_count DESC
            LIMIT %s;
            """,
            (batch_limit,),
        )
        movie_ids = [row[0] for row in cursor.fetchall()]

        if not movie_ids:
            print("All movies already have keywords synced.")
            return

        keyword_map = load_keyword_map(cursor)
        total = len(movie_ids)

        for idx, tmdb_id in enumerate(movie_ids, start=1):
            kw_list = fetch_movie_keywords(tmdb_id)

            if kw_list:
                missing_tmdb_ids = [kw_id for kw_id, _ in kw_list if kw_id not in keyword_map]
                if missing_tmdb_ids:
                    cursor.executemany(
                        UPSERT_KEYWORD_SQL,
                        [(kw_id, name) for kw_id, name in kw_list if kw_id in missing_tmdb_ids],
                    )
                    keyword_map = load_keyword_map(cursor)

                links = [
                    (tmdb_id, keyword_map[kw_id])
                    for kw_id, _ in kw_list
                    if kw_id in keyword_map
                ]
                if links:
                    cursor.executemany(LINK_MOVIE_KEYWORD_SQL, links)

            if idx % commit_every == 0 or idx == total:
                conn.commit()
                print(f"Processed {idx}/{total} movies.")

            time.sleep(0.25)

        print("Done! Keywords synchronization finished.")
    finally:
        cursor.close()
        conn.close()


if __name__ == "__main__":
    sync_keywords(batch_limit=10000, commit_every=25)
