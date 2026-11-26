from dotenv import load_dotenv
import json
import os
import time
import mysql.connector
import requests
import argparse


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

LANGUAGE = "en-US"

UPSERT_MOVIE_SQL = """
INSERT INTO movies (
    tmdb_id, title, overview, release_year, poster_path,
    vote_average, vote_count, original_language, genre_ids,
    director
)
VALUES (%s, %s, %s, %s, %s, %s, %s, %s, %s, %s)
ON DUPLICATE KEY UPDATE
    title = VALUES(title),
    overview = VALUES(overview),
    release_year = VALUES(release_year),
    poster_path = VALUES(poster_path),
    vote_average = VALUES(vote_average),
    vote_count = VALUES(vote_count),
    original_language = VALUES(original_language),
    genre_ids = VALUES(genre_ids),
    director = VALUES(director);
"""

LINK_MOVIE_GENRE_SQL = """
INSERT IGNORE INTO movie_genres (movie_id, genre_id)
VALUES (%s, %s);
"""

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


def parse_year(release_date: str | None) -> int | None:
    if release_date and len(release_date) >= 4 and release_date[:4].isdigit():
        return int(release_date[:4])
    return None


def tmdb_get(url: str, params: dict | None = None) -> dict:
    resp = requests.get(url, headers=HEADERS, params=params, timeout=15)
    if resp.status_code == 429:
        retry_after = int(resp.headers.get("Retry-After", "5"))
        print(f"Rate limit (429). Waiting {retry_after}s...")
        time.sleep(retry_after)
        resp = requests.get(url, headers=HEADERS, params=params, timeout=15)
    resp.raise_for_status()
    return resp.json()


def find_in_db(cursor, title: str, year: int | None = None) -> list[tuple]:
    if year is not None:
        cursor.execute(
            """
            SELECT id, tmdb_id, title, release_year, director
            FROM movies
            WHERE title LIKE %s AND release_year = %s;
            """,
            (f"%{title}%", year),
        )
    else:
        cursor.execute(
            """
            SELECT id, tmdb_id, title, release_year, director
            FROM movies
            WHERE title LIKE %s;
            """,
            (f"%{title}%",),
        )
    return cursor.fetchall()


def search_tmdb_movie(title: str, year: int | None = None) -> list[dict]:
    params = {
        "query": title,
        "include_adult": "false",
        "language": LANGUAGE,
    }
    if year is not None:
        params["year"] = year

    data = tmdb_get("https://api.themoviedb.org/3/search/movie", params=params)
    return data.get("results", [])


def fetch_cast_and_director(tmdb_id: int, cast_limit: int = 5) -> tuple[list[tuple[int, str]], str | None]:
    data = tmdb_get(f"https://api.themoviedb.org/3/movie/{tmdb_id}/credits?language={LANGUAGE}")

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


def fetch_movie_runtime(tmdb_id: int) -> int | None:
    data = tmdb_get(f"https://api.themoviedb.org/3/movie/{tmdb_id}", params={"language": LANGUAGE})
    raw_runtime = data.get("runtime")
    return int(raw_runtime) if isinstance(raw_runtime, int) and raw_runtime > 0 else None


def has_runtime_column(cursor) -> bool:
    cursor.execute("SHOW COLUMNS FROM movies LIKE 'runtime';")
    return cursor.fetchone() is not None


def get_genre_map(cursor) -> dict[int, int]:
    cursor.execute("SELECT id, tmdb_genre_id FROM genres;")
    return {tmdb_id: local_id for local_id, tmdb_id in cursor.fetchall()}


def link_movie_actors(cursor, local_movie_id: int, top_cast: list[tuple[int, str]]) -> int:
    if not top_cast:
        return 0

    cursor.executemany(UPSERT_ACTOR_SQL, top_cast)
    tmdb_pids = [pid for pid, _ in top_cast]
    placeholders = ", ".join(["%s"] * len(tmdb_pids))
    cursor.execute(
        f"SELECT id, tmdb_person_id FROM actors WHERE tmdb_person_id IN ({placeholders});",
        tmdb_pids,
    )
    actor_map = {tmdb_pid: local_id for local_id, tmdb_pid in cursor.fetchall()}

    links = [
        (local_movie_id, actor_map[pid], order)
        for order, (pid, _) in enumerate(top_cast, start=1)
        if pid in actor_map
    ]
    if links:
        cursor.executemany(UPSERT_MOVIE_ACTOR_SQL, links)
    return len(links)


def add_movie_by_title(title: str, year: int | None = None, interactive: bool = True) -> None:
    conn = mysql.connector.connect(**DB_CONFIG)
    cursor = conn.cursor()

    try:
        existing = find_in_db(cursor, title, year)
        if existing:
            print("Movie already found in database:")
            for row in existing:
                print(f"  - db_id={row[0]} | tmdb_id={row[1]} | title={row[2]} ({row[3]}) | director={row[4]}")
            return

        results = search_tmdb_movie(title, year)
        if not results:
            print(f"No results on TMDB for '{title}'.")
            return

        if interactive and len(results) > 1:
            print(f"Found {len(results)} matches on TMDB:")
            for idx, m in enumerate(results[:8], start=1):
                m_year = parse_year(m.get("release_date"))
                print(f"  [{idx}] {m.get('title')} ({m_year}) — tmdb_id={m['id']}")
            choice = input("Pick number (or Enter for #1, 'q' to cancel): ").strip()
            if choice.lower() == "q":
                print("Cancelled.")
                return
            selected_idx = int(choice) - 1 if choice.isdigit() and 1 <= int(choice) <= min(len(results), 8) else 0
            movie = results[selected_idx]
        else:
            movie = results[0]

        tmdb_id = movie["id"]
        top_cast, director_str = fetch_cast_and_director(tmdb_id, cast_limit=5)
        genre_ids_tmdb = movie.get("genre_ids", [])

        cursor.execute(
            UPSERT_MOVIE_SQL,
            (
                tmdb_id,
                (movie.get("title") or movie.get("original_title") or "")[:255],
                movie.get("overview") or "",
                parse_year(movie.get("release_date")),
                movie.get("poster_path"),
                movie.get("vote_average"),
                movie.get("vote_count"),
                movie.get("original_language"),
                json.dumps(genre_ids_tmdb),
                director_str,
            ),
        )

        cursor.execute("SELECT id FROM movies WHERE tmdb_id = %s;", (tmdb_id,))
        local_movie_id = cursor.fetchone()[0]

        if has_runtime_column(cursor):
            runtime = fetch_movie_runtime(tmdb_id)
            if runtime is not None:
                cursor.execute(
                    "UPDATE movies SET runtime = %s WHERE id = %s;",
                    (runtime, local_movie_id),
                )

        genre_map = get_genre_map(cursor)
        genre_links = [
            (local_movie_id, genre_map[gid])
            for gid in genre_ids_tmdb
            if gid in genre_map
        ]
        if genre_links:
            cursor.executemany(LINK_MOVIE_GENRE_SQL, genre_links)

        actor_links_count = link_movie_actors(cursor, local_movie_id, top_cast)

        conn.commit()
        print(
            f"Added '{movie.get('title')}' (tmdb_id={tmdb_id}, db_id={local_movie_id}) "
            f"with {len(genre_links)} genre links and {actor_links_count} actor links."
        )
    finally:
        cursor.close()
        conn.close()


def parse_args() -> argparse.Namespace:
    parser = argparse.ArgumentParser(
        description="Check if a movie exists in MariaDB; if not, fetch from TMDB and add it."
    )
    parser.add_argument("title", help="Movie title to search for (wrap in quotes if it has spaces)")
    parser.add_argument("--year", type=int, default=None, help="Optional release year, e.g. 2006")
    parser.add_argument(
        "--non-interactive",
        action="store_true",
        help="Automatically pick the first TMDB match without prompting",
    )
    return parser.parse_args()


if __name__ == "__main__":
    args = parse_args()
    add_movie_by_title(
        title=args.title,
        year=args.year,
        interactive=not args.non_interactive,
    )
