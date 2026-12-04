"""
Mikroserwis ML dla MovieMatch (FastAPI + NumPy + PyMySQL).
Działa lokalnie na http://127.0.0.1:8001 — przeglądarka nigdy nie łączy się z nim bezpośrednio.
Kontrakt HTTP zgodny z docs/SPRINT_2_SPEC.md.
"""

from __future__ import annotations

import logging
from contextlib import asynccontextmanager

import pymysql
from fastapi import FastAPI, HTTPException, Query, Request
from fastapi.responses import JSONResponse

from config import settings
from db import (
    delete_user_vector,
    fetch_user_profile_inputs,
    get_connection,
    load_user_vector,
    save_user_vector,
)
from recommender import MovieRecommender
from game import DailyGameEngine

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
    _recommender = MovieRecommender(settings.embeddings_path)
    _game_engine = DailyGameEngine(_recommender)
    yield
    _game_engine = None
    _recommender = None


app = FastAPI(
    title="MovieMatch ML Service",
    version="1.1.0",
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

        # Określ źródło profilu i pobierz zapisany wektor (lub policz i zapisz, jeśli jeszcze go nie ma)
        has_ratings = len(inputs.ratings) > 0
        has_survey = len(inputs.survey_genre_ids) > 0 or any(
            seen and liked is not None for _, seen, liked in inputs.onboarding_movies
        )

        user_vec = load_user_vector(conn, user_id, expected_dim=rec.vector_dim)
        if user_vec is not None and (has_ratings or has_survey):
            source = "ratings" if has_ratings else "survey"
        else:
            user_vec, source = rec.compute_user_vector(
                ratings=inputs.ratings,
                survey_genre_ids=inputs.survey_genre_ids,
                onboarding_movies=inputs.onboarding_movies,
            )
            if user_vec is not None:
                save_user_vector(conn, user_id, user_vec)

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
