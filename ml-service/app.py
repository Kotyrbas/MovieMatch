"""
Mikroserwis ML dla MovieMatch (FastAPI + NumPy + PyMySQL).
Działa lokalnie na http://127.0.0.1:8001 — przeglądarka nigdy nie łączy się z nim bezpośrednio.
Kontrakt HTTP zgodny z docs/SPRINT_2_SPEC.md.
"""

from __future__ import annotations

import logging
from collections import Counter
from contextlib import asynccontextmanager
from datetime import datetime
from typing import Literal

import numpy as np
import pymysql
from fastapi import FastAPI, HTTPException, Query, Request
from fastapi.responses import JSONResponse
from pydantic import BaseModel, Field

from config import settings
from db import (
    StoredUserVector,
    UserProfileInputs,
    delete_user_vector,
    delete_user_vectors_batch,
    fetch_catalog_movie_ids,
    fetch_user_profile_inputs,
    fetch_users_profile_inputs_batch,
    get_connection,
    load_user_vector_with_meta,
    load_user_vectors_with_meta_batch,
    save_user_vector,
    save_user_vectors_batch,
)
from recommender import MovieRecommender
from game import DailyGameEngine


class GroupRecommendRequest(BaseModel):
    user_ids: list[int] = Field(..., min_length=1, max_length=50, description="Lista ID członków grupy (1–50)")
    excluded_movie_ids: list[int] = Field(default_factory=list, description="Filmy odrzucone w sesji grupowej")
    exclude_seen_mode: Literal["smart", "any", "all"] = Field(
        default="smart",
        description="Tryb obejrzanych: smart (domyślny), any (tylko nowe dla wszystkich), all (pomiń tylko obejrzane przez wszystkich)",
    )
    genre_ids: list[int] = Field(default_factory=list, description="Opcjonalny filtr gatunków (genres.id)")
    limit: int = Field(default=10, ge=1, le=50, description="Liczba rekomendacji do zwrócenia (1–50)")
    mean_weight: float = Field(
        default=0.55,
        ge=0.0,
        le=1.0,
        description="Waga średniej grupy (0.0 = czyste Least Misery, 0.55 = kompromis, 1.0 = czysta średnia/bańka)",
    )
    min_rewatch_rating: float = Field(
        default=6.0,
        ge=1.0,
        le=10.0,
        description="Minimalna ocena (w trybie smart), poniżej której obejrzany film jest twardo wykluczany",
    )
    seen_penalty_max: float = Field(
        default=0.08,
        ge=0.0,
        le=0.5,
        description="Maksymalna miękka kara dla filmów widzianych przez część grupy (w trybach smart/all)",
    )
    respect_individual_rejections: bool = Field(
        default=False,
        description="Czy wykluczać również prywatne odrzucenia członków z user_rejected_movies",
    )


logger = logging.getLogger("moviematch.ml")
_recommender: MovieRecommender | None = None
_game_engine: DailyGameEngine | None = None


def get_recommender() -> MovieRecommender:
    if _recommender is None:
        raise HTTPException(status_code=503, detail="Model wektorowy nie został jeszcze załadowany.")
    return _recommender


def get_game_engine() -> DailyGameEngine:
    if _game_engine is None:
        raise HTTPException(status_code=503, detail="Silnik gry dziennej nie został jeszcze załadowany.")
    return _game_engine


@asynccontextmanager
async def lifespan(_app: FastAPI):
    global _recommender, _game_engine
    try:
        with get_connection() as conn:
            catalog_ids = fetch_catalog_movie_ids(conn)
    except pymysql.MySQLError:
        # Gra może korzystać z pliku wektorów również podczas przerwy w dostępie do bazy.
        logger.warning("Nie udało się odczytać katalogu. Po przywróceniu bazy uruchom ponownie usługę ML.")
        catalog_ids = None
    _recommender = MovieRecommender(settings.embeddings_path, catalog_ids)
    _game_engine = DailyGameEngine(_recommender)
    yield
    _game_engine = None
    _recommender = None


app = FastAPI(
    title="MovieMatch ML Service",
    version="1.2.0",
    lifespan=lifespan,
)


@app.exception_handler(pymysql.MySQLError)
async def handle_db_error(_request: Request, exc: pymysql.MySQLError) -> JSONResponse:
    logger.error("MariaDB error in ml-service: %s", exc)
    return JSONResponse(
        status_code=503,
        content={
            "ok": False,
            "error": "Brak połączenia z bazą danych MariaDB. Sprawdź plik .env oraz czy baza / tunel SSH działa.",
        },
    )


@app.get("/ml/health")
def health() -> dict:
    rec = get_recommender()
    return {
        "status": "ok",
        "movies_loaded": rec.num_movies,
        "vector_dim": rec.vector_dim,
    }


@app.post("/ml/users/{user_id}/recompute")
def recompute_user_vector(user_id: int) -> dict:
    if user_id <= 0:
        raise HTTPException(status_code=400, detail="Nieprawidłowe user_id.")

    rec = get_recommender()
    with get_connection() as conn:
        inputs = fetch_user_profile_inputs(conn, user_id)
        user_vec, source = rec.compute_user_vector(
            ratings=inputs.ratings,
            survey_genre_ids=inputs.survey_genre_ids,
            onboarding_movies=inputs.onboarding_movies,
            onboarding_reaction_scores=inputs.onboarding_reaction_scores,
        )
        if user_vec is not None:
            save_user_vector(conn, user_id, user_vec)
        else:
            delete_user_vector(conn, user_id)

    return {
        "ok": True,
        "user_id": user_id,
        "source": source,
        "ratings_count": len(inputs.ratings),
        "survey_genres_count": len(inputs.survey_genre_ids),
        "onboarding_movies_count": len(inputs.onboarding_movies),
    }


def _safe_rollback(conn: pymysql.Connection) -> None:
    if conn.open:
        try:
            conn.rollback()
        except pymysql.MySQLError:
            pass


def _is_vector_cache_fresh(
    stored: StoredUserVector | None,
    computed_vec: np.ndarray,
    profile_updated_at: datetime | None,
) -> bool:
    if stored is None or stored.vector is None:
        return False
    if stored.vector.shape != computed_vec.shape:
        return False
    if not bool(np.allclose(stored.vector, computed_vec, rtol=1e-4, atol=1e-5)):
        return False
    if (
        profile_updated_at is not None
        and stored.updated_at is not None
        and (stored.updated_at.tzinfo is None) == (profile_updated_at.tzinfo is None)
        and stored.updated_at < profile_updated_at
    ):
        return False
    return True


def _resolve_user_vector(
    rec: MovieRecommender,
    inputs: UserProfileInputs,
    stored: StoredUserVector | None,
) -> tuple[np.ndarray | None, str, bool, bool]:
    """
    Zwraca (user_vec, source, needs_save, needs_delete).
    Przelicza aktualny wektor w pamięci (<0.1 ms) z bieżących ocen/ankiety,
    eliminując permanentne rozjazdy i osierocone wiersze w user_vectors.
    Zapis/usunięcie w bazie następuje tylko wtedy, gdy cache odbiega od stanu bieżącego.
    """
    computed_vec, source = rec.compute_user_vector(
        ratings=inputs.ratings,
        survey_genre_ids=inputs.survey_genre_ids,
        onboarding_movies=inputs.onboarding_movies,
        onboarding_reaction_scores=inputs.onboarding_reaction_scores,
    )
    if computed_vec is None:
        return None, "popular", False, stored is not None

    is_fresh = _is_vector_cache_fresh(stored, computed_vec, inputs.profile_updated_at)
    return computed_vec, source, not is_fresh, False


@app.get("/ml/users/{user_id}/recommend")
def recommend_for_user(
    user_id: int,
    limit: int = Query(default=10, ge=1, le=50),
) -> dict:
    if user_id <= 0:
        raise HTTPException(status_code=400, detail="Nieprawidłowe user_id.")

    rec = get_recommender()
    with get_connection() as conn:
        inputs = fetch_user_profile_inputs(conn, user_id)
        stored = load_user_vector_with_meta(conn, user_id, expected_dim=rec.vector_dim)
        user_vec, source, needs_save, needs_delete = _resolve_user_vector(rec, inputs, stored)

        if needs_save and user_vec is not None:
            try:
                save_user_vector(conn, user_id, user_vec)
            except pymysql.MySQLError as exc:
                _safe_rollback(conn)
                logger.warning("Nie udało się zapisać cache wektora user_id=%s (kontynuuję): %s", user_id, exc)
        elif needs_delete:
            try:
                delete_user_vector(conn, user_id)
            except pymysql.MySQLError as exc:
                _safe_rollback(conn)
                logger.warning("Nie udało się usunąć osieroconego wektora user_id=%s (kontynuuję): %s", user_id, exc)

    excluded_ids: set[int] = set(inputs.rejected_movie_ids)
    excluded_ids.update(mid for mid, _ in inputs.ratings)
    excluded_ids.update(mid for mid, seen, _ in inputs.onboarding_movies if seen)

    items = rec.recommend_for_user(
        user_vec=user_vec,
        source=source,
        excluded_movie_ids=excluded_ids,
        survey_genre_ids=inputs.survey_genre_ids,
        limit=limit,
    )

    return {
        "ok": True,
        "source": source,
        "items": items,
    }


@app.post("/ml/groups/recommend")
def recommend_for_group(payload: GroupRecommendRequest) -> dict:
    """
    Rekomendacje grupowe (Sprint 3 — FR-10).
    Bezstanowy endpoint: PHP przekazuje listę `user_ids`, opcjonalne `excluded_movie_ids`
    oraz `exclude_seen_mode` ("smart" | "any" | "all"). Nie wymaga żadnych nowych tabel SQL.
    """
    unique_user_ids = list(dict.fromkeys(int(uid) for uid in payload.user_ids if int(uid) > 0))
    if not unique_user_ids:
        raise HTTPException(status_code=400, detail="Lista user_ids musi zawierać co najmniej jedno dodatnie ID.")

    rec = get_recommender()
    with get_connection() as conn:
        inputs_by_user = fetch_users_profile_inputs_batch(conn, unique_user_ids)
        cached_vectors = load_user_vectors_with_meta_batch(conn, unique_user_ids, expected_dim=rec.vector_dim)

        member_vectors: dict[int, np.ndarray] = {}
        vectors_to_save: dict[int, np.ndarray] = {}
        vectors_to_delete: list[int] = []
        cold_start_user_ids: list[int] = []

        for uid in unique_user_ids:
            inputs = inputs_by_user[uid]
            stored = cached_vectors.get(uid)
            vec, _, needs_save, needs_delete = _resolve_user_vector(rec, inputs, stored)
            if vec is not None:
                member_vectors[uid] = vec
                if needs_save:
                    vectors_to_save[uid] = vec
            else:
                if needs_delete:
                    vectors_to_delete.append(uid)
                cold_start_user_ids.append(uid)

        if vectors_to_save:
            try:
                save_user_vectors_batch(conn, vectors_to_save)
            except pymysql.MySQLError as exc:
                _safe_rollback(conn)
                logger.warning("Nie udało się zapisać cache wektorów grupy (kontynuuję): %s", exc)

        if vectors_to_delete:
            try:
                delete_user_vectors_batch(conn, vectors_to_delete)
            except pymysql.MySQLError as exc:
                _safe_rollback(conn)
                logger.warning("Nie udało się usunąć osieroconych wektorów grupy (kontynuuję): %s", exc)

    # Zbuduj mapę obejrzanych filmów, listę słabo ocenionych (dla trybu "smart") oraz wspólne gatunki z ankiet
    seen_by_movie: dict[int, list[tuple[int, float | None]]] = {}
    disliked_movie_ids: set[int] = set()
    excluded_ids: set[int] = {int(mid) for mid in payload.excluded_movie_ids if int(mid) > 0}
    genre_counter: Counter[int] = Counter()

    for uid in unique_user_ids:
        inputs = inputs_by_user[uid]
        genre_counter.update(inputs.survey_genre_ids)

        if payload.respect_individual_rejections:
            excluded_ids.update(inputs.rejected_movie_ids)

        # Pełne oceny z ratings zawsze mają wyższy priorytet niż ankieta onboardingowa
        rated_map: dict[int, float] = {mid: rating for mid, rating in inputs.ratings}
        for mid, rating in rated_map.items():
            seen_by_movie.setdefault(mid, []).append((uid, rating))
            if rating < payload.min_rewatch_rating:
                disliked_movie_ids.add(mid)

        for mid, seen, liked in inputs.onboarding_movies:
            if not seen or mid in rated_map:
                continue
            seen_by_movie.setdefault(mid, []).append((uid, None))
            if liked is False:
                disliked_movie_ids.add(mid)

    shared_genre_ids = [gid for gid, _ in genre_counter.most_common(5)]
    profiled_user_ids = [uid for uid in unique_user_ids if uid in member_vectors]

    items = rec.recommend_for_group(
        member_vectors=member_vectors,
        all_user_ids=unique_user_ids,
        seen_by_movie=seen_by_movie,
        disliked_movie_ids=disliked_movie_ids,
        excluded_movie_ids=excluded_ids,
        exclude_seen_mode=payload.exclude_seen_mode,
        genre_ids=[int(gid) for gid in payload.genre_ids if int(gid) > 0] or None,
        shared_genre_ids=shared_genre_ids,
        limit=payload.limit,
        mean_weight=payload.mean_weight,
        seen_penalty_max=payload.seen_penalty_max,
    )

    return {
        "ok": True,
        "source": "group" if profiled_user_ids else "popular",
        "exclude_seen_mode": payload.exclude_seen_mode,
        "mean_weight": payload.mean_weight,
        "group_size": len(unique_user_ids),
        "profiled_user_ids": profiled_user_ids,
        "cold_start_user_ids": cold_start_user_ids,
        "items": items,
    }


@app.get("/ml/game/rank")
def game_rank(
    target_movie_id: int = Query(..., ge=1),
    guess_movie_id: int = Query(..., ge=1),
) -> dict:
    engine = get_game_engine()
    try:
        scored = engine.score_guess(target_movie_id, guess_movie_id)
    except KeyError as exc:
        raise HTTPException(status_code=404, detail=str(exc)) from exc
    return {"ok": True, **scored}


@app.get("/ml/game/hint")
def game_hint(
    target_movie_id: int = Query(..., ge=1),
    best_rank: int | None = Query(default=None, ge=1),
    exclude_ids: str = Query(default=""),
) -> dict:
    engine = get_game_engine()
    excluded: set[int] = set()
    if exclude_ids.strip():
        for part in exclude_ids.split(","):
            part = part.strip()
            if part.isdigit():
                excluded.add(int(part))

    try:
        hint = engine.pick_hint(
            target_movie_id=target_movie_id,
            best_rank=best_rank,
            exclude_movie_ids=excluded,
        )
    except KeyError as exc:
        raise HTTPException(status_code=404, detail=str(exc)) from exc

    if hint is None:
        raise HTTPException(status_code=404, detail="Brak dostępnych podpowiedzi.")
    return {"ok": True, **hint}


@app.get("/ml/game/closest")
def game_closest(
    target_movie_id: int = Query(..., ge=1),
    limit: int = Query(default=10, ge=1, le=30),
) -> dict:
    engine = get_game_engine()
    try:
        items = engine.get_closest_movies(target_movie_id, limit=limit)
    except KeyError as exc:
        raise HTTPException(status_code=404, detail=str(exc)) from exc
    return {"ok": True, "items": items}
