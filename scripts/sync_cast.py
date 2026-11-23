from dotenv import load_dotenv
import argparse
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

UPSERT_ACTOR_SQL = """
INSERT INTO actors (tmdb_person_id, name)
VALUES (%s, %s)
ON DUPLICATE KEY UPDATE
    name = VALUES(name);
"""

UPSERT_MOVIE_ACTOR_SQL = """
INSERT INTO movie_actors (movie_id, actor_id, cast_order)
VALUES (%s, %s, %s)
ON DUPLICATE KEY UPDATE
    cast_order = VALUES(cast_order);
"""

UPDATE_DIRECTOR_SQL = """
UPDATE movies
SET director = %s
WHERE id = %s;
"""


def fetch_cast_and_director(
    tmdb_id: int, headers: dict, cast_limit: int = 5
) -> tuple[list[tuple[int, str]], str | None]:
    url = f"https://api.themoviedb.org/3/movie/{tmdb_id}/credits?language=en-US"
    resp = requests.get(url, headers=headers, timeout=15)
    if resp.status_code == 429:
        retry_after = int(resp.headers.get("Retry-After", "5"))
        print(f"Rate limit (429) for tmdb_id={tmdb_id}. Waiting {retry_after}s...")
        time.sleep(retry_after)
        resp = requests.get(url, headers=headers, timeout=15)
    resp.raise_for_status()

    data = resp.json()

    cast = data.get("cast", [])
    cast_sorted = sorted(cast, key=lambda x: x.get("order", 999))
    top_cast: list[tuple[int, str]] = []
    seen_ids: set[int] = set()
    for person in cast_sorted:
        if len(top_cast) >= cast_limit:
            break
        pid = person.get("id")
        name = (person.get("name") or "").strip()
        if pid is not None and name and int(pid) not in seen_ids:
            seen_ids.add(int(pid))
            top_cast.append((int(pid), name[:150]))

    crew = data.get("crew", [])
    director_names = [
        member.get("name")
        for member in crew
        if member.get("job") == "Director" and member.get("name")
    ]
    unique_directors = list(dict.fromkeys(director_names))
    director_str = ", ".join(unique_directors)[:255] if unique_directors else None

    return top_cast, director_str


def load_actor_map(cursor, tmdb_person_ids: list[int] | None = None) -> dict[int, int]:
    if tmdb_person_ids is not None:
        if not tmdb_person_ids:
            return {}
        placeholders = ", ".join(["%s"] * len(tmdb_person_ids))
        cursor.execute(
            f"SELECT id, tmdb_person_id FROM actors WHERE tmdb_person_id IN ({placeholders});",
            tmdb_person_ids,
        )
    else:
        cursor.execute("SELECT id, tmdb_person_id FROM actors;")
    return {tmdb_pid: local_id for local_id, tmdb_pid in cursor.fetchall()}


def populate_cast_and_director(batch_limit: int = 10000, commit_every: int = 25) -> None:
    if not TMDB_BEARER_TOKEN:
        raise RuntimeError("Missing TMDB_BEARER_TOKEN environment variable.")
    if not DB_CONFIG["password"]:
        raise RuntimeError("Missing DB_PASSWORD environment variable.")

    conn = mysql.connector.connect(**DB_CONFIG)
    cursor = conn.cursor()
    try:
        # Filmy, które nie mają jeszcze ani aktorów w movie_actors, ani reżysera
        cursor.execute(
            """
            SELECT m.id, m.tmdb_id
            FROM movies m
            LEFT JOIN movie_actors ma ON m.id = ma.movie_id
            WHERE ma.movie_id IS NULL AND m.director IS NULL
            GROUP BY m.id, m.tmdb_id
            ORDER BY m.vote_count DESC
            LIMIT %s;
            """,
            (batch_limit,),
        )
        movies_to_update = cursor.fetchall()

        if not movies_to_update:
            print("All movies already have actors and director populated.")
            return

        actor_map = load_actor_map(cursor)
        total = len(movies_to_update)

        for idx, (movie_id, tmdb_id) in enumerate(movies_to_update, start=1):
            top_cast, director_str = fetch_cast_and_director(
                tmdb_id, HEADERS, cast_limit=5
            )

            cursor.execute(UPDATE_DIRECTOR_SQL, (director_str, movie_id))

            if top_cast:
                missing_actors = [
                    (pid, name) for pid, name in top_cast if pid not in actor_map
                ]
                if missing_actors:
                    cursor.executemany(UPSERT_ACTOR_SQL, missing_actors)
                    new_ids = [pid for pid, _ in missing_actors]
                    actor_map.update(load_actor_map(cursor, new_ids))

                links = [
                    (movie_id, actor_map[pid], order)
                    for order, (pid, _) in enumerate(top_cast, start=1)
                    if pid in actor_map
                ]
                if links:
                    cursor.executemany(UPSERT_MOVIE_ACTOR_SQL, links)

            if idx % commit_every == 0 or idx == total:
                conn.commit()
                print(f"Processed {idx}/{total} movies.")

            time.sleep(0.25)

        print("Done! Actors and directors synchronization finished.")
    finally:
        cursor.close()
        conn.close()


if __name__ == "__main__":
    parser = argparse.ArgumentParser(
        description="Sync missing actors (actors + movie_actors) and directors from TMDB."
    )
    parser.add_argument(
        "--limit",
        type=int,
        default=10000,
        help="Maximum number of movies to process in one run (default: 10000)",
    )
    args = parser.parse_args()
    populate_cast_and_director(batch_limit=args.limit)
