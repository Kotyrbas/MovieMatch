"""Jednorazowy skrypt migrujący aktorów z kolumny JSON (movies.cast_members)
do znormalizowanych tabel relacyjnych actors oraz movie_actors.

Skrypt jest idempotentny — można go uruchomić wielokrotnie bez tworzenia duplikatów.
"""

import json
import os
import mysql.connector


def get_connection():
    my_cnf = os.path.expanduser("~/.my.cnf")
    if os.path.exists(my_cnf) and not os.environ.get("DB_PASSWORD"):
        return mysql.connector.connect(
            option_files=my_cnf,
            database=os.environ.get("DB_NAME", "moviematch"),
            charset="utf8mb4",
            use_unicode=True,
        )
    return mysql.connector.connect(
        host=os.environ.get("DB_HOST", "localhost"),
        user=os.environ.get("DB_USER", "moviematch_user"),
        password=os.environ.get("DB_PASSWORD", ""),
        database=os.environ.get("DB_NAME", "moviematch"),
        charset="utf8mb4",
        use_unicode=True,
    )


def migrate():
    conn = get_connection()
    cursor = conn.cursor()

    try:
        cursor.execute(
            "SELECT id, cast_members FROM movies WHERE cast_members IS NOT NULL;"
        )
        rows = cursor.fetchall()

        actors_by_tmdb: dict[int, str] = {}
        movie_links_raw: list[tuple[int, int, int]] = []
        movies_with_cast = 0
        movies_empty_cast = 0

        for movie_id, raw_cast in rows:
            cast_list = json.loads(raw_cast) if isinstance(raw_cast, str) else raw_cast
            if not cast_list:
                movies_empty_cast += 1
                continue

            movies_with_cast += 1
            seen_in_movie: set[int] = set()
            order = 1

            for person in cast_list:
                if not isinstance(person, dict):
                    continue
                tmdb_pid = person.get("tmdb_person_id")
                name = (person.get("name") or "").strip()
                if tmdb_pid is None or not name:
                    continue
                tmdb_pid = int(tmdb_pid)
                if tmdb_pid in seen_in_movie:
                    continue
                seen_in_movie.add(tmdb_pid)

                actors_by_tmdb[tmdb_pid] = name[:150]
                movie_links_raw.append((movie_id, tmdb_pid, order))
                order += 1

        # 1. Wstaw/zaktualizuj unikalnych aktorów
        upsert_actor_sql = """
            INSERT INTO actors (tmdb_person_id, name)
            VALUES (%s, %s)
            ON DUPLICATE KEY UPDATE name = VALUES(name);
        """
        actor_tuples = list(actors_by_tmdb.items())
        batch_size = 1000
        for i in range(0, len(actor_tuples), batch_size):
            cursor.executemany(upsert_actor_sql, actor_tuples[i : i + batch_size])

        # 2. Pobierz mapę tmdb_person_id -> local actors.id
        cursor.execute("SELECT id, tmdb_person_id FROM actors;")
        actor_map = {tmdb_pid: local_id for local_id, tmdb_pid in cursor.fetchall()}

        # 3. Wstaw powiązania movie_actors z zachowaniem kolejności (cast_order)
        upsert_link_sql = """
            INSERT INTO movie_actors (movie_id, actor_id, cast_order)
            VALUES (%s, %s, %s)
            ON DUPLICATE KEY UPDATE cast_order = VALUES(cast_order);
        """
        link_tuples = [
            (movie_id, actor_map[tmdb_pid], order)
            for movie_id, tmdb_pid, order in movie_links_raw
            if tmdb_pid in actor_map
        ]
        for i in range(0, len(link_tuples), batch_size):
            cursor.executemany(upsert_link_sql, link_tuples[i : i + batch_size])

        conn.commit()

        print(f"Przeskanowano filmów z niepustym JSON: {len(rows)}")
        print(f"  - Filmy z aktorami: {movies_with_cast}")
        print(f"  - Filmy z pustą tablicą []: {movies_empty_cast}")
        print(f"Unikalnych aktorów w tabeli actors: {len(actor_map)}")
        print(f"Powiązań w tabeli movie_actors: {len(link_tuples)}")
    except Exception:
        conn.rollback()
        raise
    finally:
        cursor.close()
        conn.close()


if __name__ == "__main__":
    migrate()
