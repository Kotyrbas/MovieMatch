from dotenv import load_dotenv
import json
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

LANGUAGE = "en-US"

UPSERT_GENRE_SQL = """
INSERT INTO genres (tmdb_genre_id, name)
VALUES (%s, %s)
ON DUPLICATE KEY UPDATE
    name = VALUES(name);
"""

UPSERT_MOVIE_SQL = """
INSERT INTO movies (
    tmdb_id, title, overview, release_year, poster_path,
    vote_average, vote_count, original_language, genre_ids
)
VALUES (%s, %s, %s, %s, %s, %s, %s, %s, %s)
ON DUPLICATE KEY UPDATE
    title = VALUES(title),
    overview = VALUES(overview),
    release_year = VALUES(release_year),
    poster_path = VALUES(poster_path),
    vote_average = VALUES(vote_average),
    vote_count = VALUES(vote_count),
    original_language = VALUES(original_language),
    genre_ids = VALUES(genre_ids);
"""

LINK_MOVIE_GENRE_SQL = """
INSERT IGNORE INTO movie_genres (movie_id, genre_id)
VALUES (%s, %s);
"""


def parse_year(release_date: str | None) -> int | None:
    if release_date and len(release_date) >= 4 and release_date[:4].isdigit():
        return int(release_date[:4])
    return None


def tmdb_get(url: str) -> dict:
    resp = requests.get(url, headers=HEADERS, timeout=15)
    if resp.status_code == 429:
        retry_after = int(resp.headers.get("Retry-After", "5"))
        print(f"Rate limit (429). Waiting {retry_after}s...")
        time.sleep(retry_after)
        resp = requests.get(url, headers=HEADERS, timeout=15)
    resp.raise_for_status()
    return resp.json()


def sync_genres(cursor) -> dict[int, int]:
    data = tmdb_get(f"https://api.themoviedb.org/3/genre/movie/list?language={LANGUAGE}")
    tmdb_genres = data.get("genres", [])

    genre_rows = [(g["id"], g["name"]) for g in tmdb_genres]
    if genre_rows:
        cursor.executemany(UPSERT_GENRE_SQL, genre_rows)

    cursor.execute("SELECT id, tmdb_genre_id FROM genres;")
    return {tmdb_id: local_id for local_id, tmdb_id in cursor.fetchall()}


def link_movies_to_genres(cursor, tmdb_ids: list[int], genre_map: dict[int, int]) -> None:
    if not tmdb_ids:
        return

    placeholders = ", ".join(["%s"] * len(tmdb_ids))
    cursor.execute(
        f"SELECT id, genre_ids FROM movies WHERE tmdb_id IN ({placeholders});",
        tmdb_ids,
    )
    rows = cursor.fetchall()

    links = []
    for movie_id, raw_genre_ids in rows:
        if isinstance(raw_genre_ids, str):
            g_ids = json.loads(raw_genre_ids)
        else:
            g_ids = raw_genre_ids or []

        for tmdb_gid in g_ids:
            local_gid = genre_map.get(tmdb_gid)
            if local_gid is not None:
                links.append((movie_id, local_gid))

    if links:
        cursor.executemany(LINK_MOVIE_GENRE_SQL, links)


def sync_movies(cursor, genre_map: dict[int, int], start_page: int = 401, end_page: int = 500) -> None:
    total_movies = 0

    for page in range(start_page, end_page + 1):
        url = (
            "https://api.themoviedb.org/3/discover/movie"
            f"?include_adult=false&include_video=false&language={LANGUAGE}"
            f"&page={page}&sort_by=vote_count.desc&vote_count.gte=500"
        )
        results = tmdb_get(url).get("results", [])
        if not results:
            print(f"No more results on page {page}. Stopping.")
            break

        movie_rows = []
        batch_tmdb_ids = []

        for m in results:
            tmdb_id = m["id"]
            batch_tmdb_ids.append(tmdb_id)
            movie_rows.append((
                tmdb_id,
                (m.get("title") or m.get("original_title") or "")[:255],
                m.get("overview") or "",
                parse_year(m.get("release_date")),
                m.get("poster_path"),
                m.get("vote_average"),
                m.get("vote_count"),
                m.get("original_language"),
                json.dumps(m.get("genre_ids", [])),
            ))

        cursor.executemany(UPSERT_MOVIE_SQL, movie_rows)
        link_movies_to_genres(cursor, batch_tmdb_ids, genre_map)

        total_movies += len(movie_rows)
        if page % 10 == 0 or page == end_page:
            print(f"Page {page}/{end_page} — synced {total_movies} movies.")

        time.sleep(0.25)


def main() -> None:
    conn = mysql.connector.connect(**DB_CONFIG)
    cursor = conn.cursor()
    try:
        genre_map = sync_genres(cursor)
        sync_movies(cursor, genre_map, start_page=401, end_page=500)
        conn.commit()
        print("Done! Genres, movies, and movie_genres are up to date.")
    finally:
        cursor.close()
        conn.close()


if __name__ == "__main__":
    main()
