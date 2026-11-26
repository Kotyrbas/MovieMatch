from dotenv import load_dotenv
from pathlib import Path
import argparse
import os
import time
import mysql.connector
import requests


REPO_ENV = Path(__file__).resolve().parent.parent / ".env"
if REPO_ENV.is_file():
    load_dotenv(REPO_ENV)
else:
    load_dotenv("/srv/projekt/.env")

TMDB_BEARER_TOKEN = os.environ.get("TMDB_BEARER_TOKEN", "")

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

LANGUAGE = "en-US"

UPDATE_MOVIE_RUNTIME_SQL = """
UPDATE movies
SET runtime = %s
WHERE id = %s;
"""


def fetch_movie_runtime(tmdb_id: int) -> int | None:
    url = f"https://api.themoviedb.org/3/movie/{tmdb_id}?language={LANGUAGE}"
    resp = requests.get(url, headers=HEADERS, timeout=15)
    if resp.status_code == 429:
        retry_after = int(resp.headers.get("Retry-After", "5"))
        print(f"Rate limit (429) for tmdb_id={tmdb_id}. Waiting {retry_after}s...")
        time.sleep(retry_after)
        resp = requests.get(url, headers=HEADERS, timeout=15)
    if resp.status_code == 404:
        return None
    resp.raise_for_status()

    data = resp.json()
    raw_runtime = data.get("runtime")
    return int(raw_runtime) if isinstance(raw_runtime, int) and raw_runtime > 0 else None


def populate_runtime(batch_limit: int = 10000, commit_every: int = 25) -> None:
    if not TMDB_BEARER_TOKEN:
        raise RuntimeError("Missing TMDB_BEARER_TOKEN environment variable.")
    if not DB_CONFIG["password"]:
        raise RuntimeError("Missing DB_PASSWORD environment variable.")

    conn = mysql.connector.connect(**DB_CONFIG)
    cursor = conn.cursor()
    try:
        cursor.execute(
            """
            SELECT id, tmdb_id
            FROM movies
            WHERE runtime IS NULL
            ORDER BY COALESCE(vote_count, 0) DESC, id ASC
            LIMIT %s;
            """,
            (batch_limit,),
        )
        movies_to_update = cursor.fetchall()

        if not movies_to_update:
            print("All movies already have runtime populated.")
            return

        total = len(movies_to_update)
        for idx, (movie_id, tmdb_id) in enumerate(movies_to_update, start=1):
            runtime = fetch_movie_runtime(tmdb_id)
            if runtime is not None:
                cursor.execute(UPDATE_MOVIE_RUNTIME_SQL, (runtime, movie_id))

            if idx % commit_every == 0 or idx == total:
                conn.commit()
                print(f"Processed {idx}/{total} movies.")

            time.sleep(0.25)

        print("Done! Runtime synchronization finished.")
    finally:
        cursor.close()
        conn.close()


if __name__ == "__main__":
    parser = argparse.ArgumentParser(
        description="Sync missing movie runtime (minutes) from TMDB."
    )
    parser.add_argument(
        "--limit",
        type=int,
        default=10000,
        help="Maximum number of movies to process in one run (default: 10000)",
    )
    args = parser.parse_args()
    populate_runtime(batch_limit=args.limit)
