"""Warstwa dostępu do MariaDB dla mikroserwisu ML (PyMySQL, utf8mb4, Prepared Statements)."""

from __future__ import annotations

from contextlib import contextmanager
from dataclasses import dataclass, field
from pathlib import Path
from typing import Iterator

import numpy as np
import pymysql
from pymysql.cursors import DictCursor

from config import settings


@dataclass
class UserProfileInputs:
    user_id: int
    ratings: list[tuple[int, float]]
    survey_genre_ids: list[int]
    onboarding_movies: list[tuple[int, bool, bool | None]]
    rejected_movie_ids: list[int]
    onboarding_reaction_scores: dict[int, int] = field(default_factory=dict)


def _connect() -> pymysql.Connection:
    my_cnf = Path.home() / ".my.cnf"
    kwargs: dict = {
        "host": settings.db_host,
        "port": settings.db_port,
        "database": settings.db_name,
        "charset": "utf8mb4",
        "cursorclass": DictCursor,
        "autocommit": False,
        "connect_timeout": 5,
        "read_timeout": 15,
        "write_timeout": 15,
    }
    if settings.db_password:
        kwargs["user"] = settings.db_user
        kwargs["password"] = settings.db_password
    elif my_cnf.is_file():
        kwargs["read_default_file"] = str(my_cnf)
    else:
        kwargs["user"] = settings.db_user
        kwargs["password"] = ""
    return pymysql.connect(**kwargs)


@contextmanager
def get_connection() -> Iterator[pymysql.Connection]:
    conn = _connect()
    try:
        yield conn
    finally:
        conn.close()


def fetch_catalog_for_embeddings(conn: pymysql.Connection) -> tuple[list[dict], list[dict]]:
    """
    Pobiera wszystkie gatunki oraz wszystkie filmy wraz z gatunkami, aktorami i słowami kluczowymi.
    Używa 4 osobnych zapytań zamiast GROUP_CONCAT, aby uniknąć obcinania przy group_concat_max_len.
    """
    with conn.cursor() as cur:
        cur.execute("SELECT id, name FROM genres ORDER BY id ASC")
        genres = list(cur.fetchall())

        cur.execute(
            """
            SELECT id, tmdb_id, title, overview, release_year, runtime,
                   director, vote_average, vote_count, weighted_rating
            FROM movies
            ORDER BY id ASC
            """
        )
        movies = list(cur.fetchall())

        cur.execute(
            """
            SELECT mg.movie_id, g.id AS genre_id, g.name
            FROM movie_genres mg
            JOIN genres g ON mg.genre_id = g.id
            ORDER BY mg.movie_id, g.id
            """
        )
        genres_by_movie: dict[int, list[tuple[int, str]]] = {}
        for row in cur.fetchall():
            genres_by_movie.setdefault(int(row["movie_id"]), []).append(
                (int(row["genre_id"]), str(row["name"]))
            )

        cur.execute(
            """
            SELECT ma.movie_id, a.name
            FROM movie_actors ma
            JOIN actors a ON ma.actor_id = a.id
            ORDER BY ma.movie_id, ma.cast_order ASC
            """
        )
        actors_by_movie: dict[int, list[str]] = {}
        for row in cur.fetchall():
            actors_by_movie.setdefault(int(row["movie_id"]), []).append(str(row["name"]))

        # UWAGA: movie_keywords łączy się z movies przez movies.tmdb_id!
        cur.execute(
            """
            SELECT mk.movie_tmdb_id, k.name
            FROM movie_keywords mk
            JOIN keywords k ON mk.keyword_id = k.id
            ORDER BY mk.movie_tmdb_id, k.id
            """
        )
        keywords_by_tmdb: dict[int, list[str]] = {}
        for row in cur.fetchall():
            keywords_by_tmdb.setdefault(int(row["movie_tmdb_id"]), []).append(str(row["name"]))

    for movie in movies:
        mid = int(movie["id"])
        tmdb_id = int(movie["tmdb_id"])
        m_genres = genres_by_movie.get(mid, [])
        movie["genre_ids"] = [gid for gid, _ in m_genres]
        movie["genres"] = [name for _, name in m_genres]
        movie["actors"] = actors_by_movie.get(mid, [])[:5]
        movie["keywords"] = keywords_by_tmdb.get(tmdb_id, [])[:15]

    return genres, movies


def fetch_user_profile_inputs(conn: pymysql.Connection, user_id: int) -> UserProfileInputs:
    with conn.cursor() as cur:
        cur.execute(
            "SELECT movie_id, rating FROM ratings WHERE user_id = %s",
            (user_id,),
        )
        ratings = [(int(r["movie_id"]), float(r["rating"])) for r in cur.fetchall()]

        cur.execute(
            "SELECT genre_id FROM user_onboarding_genres WHERE user_id = %s",
            (user_id,),
        )
        survey_genre_ids = [int(r["genre_id"]) for r in cur.fetchall()]

        onboarding_movies: list[tuple[int, bool, bool | None]] = []
        onboarding_reaction_scores: dict[int, int] = {}
        try:
            cur.execute(
                """
                SELECT movie_id, seen, liked, reaction_score
                FROM user_onboarding_movie_responses
                WHERE user_id = %s
                """,
                (user_id,),
            )
            has_reaction_col = True
        except pymysql.err.OperationalError:
            cur.execute(
                """
                SELECT movie_id, seen, liked
                FROM user_onboarding_movie_responses
                WHERE user_id = %s
                """,
                (user_id,),
            )
            has_reaction_col = False

        for r in cur.fetchall():
            mid = int(r["movie_id"])
            seen = bool(r["seen"])
            liked = None if r["liked"] is None else bool(r["liked"])
            onboarding_movies.append((mid, seen, liked))
            if has_reaction_col and r.get("reaction_score") is not None:
                onboarding_reaction_scores[mid] = int(r["reaction_score"])

        cur.execute(
            "SELECT movie_id FROM user_rejected_movies WHERE user_id = %s",
            (user_id,),
        )
        rejected_movie_ids = [int(r["movie_id"]) for r in cur.fetchall()]

    return UserProfileInputs(
        user_id=user_id,
        ratings=ratings,
        survey_genre_ids=survey_genre_ids,
        onboarding_movies=onboarding_movies,
        rejected_movie_ids=rejected_movie_ids,
        onboarding_reaction_scores=onboarding_reaction_scores,
    )


def save_user_vector(conn: pymysql.Connection, user_id: int, vector: np.ndarray) -> None:
    vec32 = np.asarray(vector, dtype=np.float32)
    blob = vec32.tobytes()
    dim = int(vec32.shape[0])
    with conn.cursor() as cur:
        cur.execute(
            """
            INSERT INTO user_vectors (user_id, vector, vector_dim)
            VALUES (%s, %s, %s)
            ON DUPLICATE KEY UPDATE
                vector = VALUES(vector),
                vector_dim = VALUES(vector_dim),
                updated_at = CURRENT_TIMESTAMP
            """,
            (user_id, blob, dim),
        )
    conn.commit()


def delete_user_vector(conn: pymysql.Connection, user_id: int) -> None:
    with conn.cursor() as cur:
        cur.execute("DELETE FROM user_vectors WHERE user_id = %s", (user_id,))
    conn.commit()


def load_user_vector(conn: pymysql.Connection, user_id: int, expected_dim: int) -> np.ndarray | None:
    with conn.cursor() as cur:
        cur.execute(
            "SELECT vector, vector_dim FROM user_vectors WHERE user_id = %s LIMIT 1",
            (user_id,),
        )
        row = cur.fetchone()
    if not row:
        return None
    if int(row["vector_dim"]) != expected_dim:
        return None
    vec = np.frombuffer(row["vector"], dtype=np.float32).copy()
    if vec.shape[0] != expected_dim:
        return None
    return vec


def fetch_users_profile_inputs_batch(
    conn: pymysql.Connection,
    user_ids: list[int],
) -> dict[int, UserProfileInputs]:
    """
    Wsadowo pobiera dane wejściowe profili dla całej grupy (4 zapytania IN zamiast 4*K — brak N+1).
    Zwraca mapę user_id -> UserProfileInputs dla każdego przekazanego ID.
    """
    unique_ids: list[int] = list(dict.fromkeys(int(uid) for uid in user_ids if int(uid) > 0))
    result: dict[int, UserProfileInputs] = {
        uid: UserProfileInputs(
            user_id=uid,
            ratings=[],
            survey_genre_ids=[],
            onboarding_movies=[],
            rejected_movie_ids=[],
        )
        for uid in unique_ids
    }
    if not unique_ids:
        return result

    placeholders = ", ".join(["%s"] * len(unique_ids))
    with conn.cursor() as cur:
        cur.execute(
            f"SELECT user_id, movie_id, rating FROM ratings WHERE user_id IN ({placeholders})",
            unique_ids,
        )
        for r in cur.fetchall():
            result[int(r["user_id"])].ratings.append((int(r["movie_id"]), float(r["rating"])))

        cur.execute(
            f"SELECT user_id, genre_id FROM user_onboarding_genres WHERE user_id IN ({placeholders})",
            unique_ids,
        )
        for r in cur.fetchall():
            result[int(r["user_id"])].survey_genre_ids.append(int(r["genre_id"]))

        try:
            cur.execute(
                f"""
                SELECT user_id, movie_id, seen, liked, reaction_score
                FROM user_onboarding_movie_responses
                WHERE user_id IN ({placeholders})
                """,
                unique_ids,
            )
            has_reaction_col = True
        except pymysql.err.OperationalError:
            cur.execute(
                f"""
                SELECT user_id, movie_id, seen, liked
                FROM user_onboarding_movie_responses
                WHERE user_id IN ({placeholders})
                """,
                unique_ids,
            )
            has_reaction_col = False

        for r in cur.fetchall():
            uid = int(r["user_id"])
            mid = int(r["movie_id"])
            seen = bool(r["seen"])
            liked = None if r["liked"] is None else bool(r["liked"])
            result[uid].onboarding_movies.append((mid, seen, liked))
            if has_reaction_col and r.get("reaction_score") is not None:
                result[uid].onboarding_reaction_scores[mid] = int(r["reaction_score"])

        cur.execute(
            f"SELECT user_id, movie_id FROM user_rejected_movies WHERE user_id IN ({placeholders})",
            unique_ids,
        )
        for r in cur.fetchall():
            result[int(r["user_id"])].rejected_movie_ids.append(int(r["movie_id"]))

    return result


def load_user_vectors_batch(
    conn: pymysql.Connection,
    user_ids: list[int],
    expected_dim: int,
) -> dict[int, np.ndarray]:
    """Wsadowo wczytuje zapisane wektory użytkowników jednym zapytaniem IN."""
    unique_ids: list[int] = list(dict.fromkeys(int(uid) for uid in user_ids if int(uid) > 0))
    if not unique_ids:
        return {}

    placeholders = ", ".join(["%s"] * len(unique_ids))
    vectors: dict[int, np.ndarray] = {}
    with conn.cursor() as cur:
        cur.execute(
            f"SELECT user_id, vector, vector_dim FROM user_vectors WHERE user_id IN ({placeholders})",
            unique_ids,
        )
        for row in cur.fetchall():
            if int(row["vector_dim"]) != expected_dim:
                continue
            vec = np.frombuffer(row["vector"], dtype=np.float32).copy()
            if vec.shape[0] != expected_dim:
                continue
            vectors[int(row["user_id"])] = vec

    return vectors


def save_user_vectors_batch(
    conn: pymysql.Connection,
    vectors: dict[int, np.ndarray],
) -> None:
    """Wsadowo zapisuje przeliczone wektory użytkowników w jednej transakcji."""
    if not vectors:
        return

    rows: list[tuple[int, bytes, int]] = []
    for uid, vector in vectors.items():
        vec32 = np.asarray(vector, dtype=np.float32)
        rows.append((int(uid), vec32.tobytes(), int(vec32.shape[0])))

    with conn.cursor() as cur:
        cur.executemany(
            """
            INSERT INTO user_vectors (user_id, vector, vector_dim)
            VALUES (%s, %s, %s)
            ON DUPLICATE KEY UPDATE
                vector = VALUES(vector),
                vector_dim = VALUES(vector_dim),
                updated_at = CURRENT_TIMESTAMP
            """,
            rows,
        )
    conn.commit()
