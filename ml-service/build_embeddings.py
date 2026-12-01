"""
Część A (OFFLINE): Budowanie hybrydowych wektorów (403D) dla wszystkich filmów z MariaDB.

Struktura wektora filmu (float32, znormalizowany do długości 1.0):
  - 384D (waga 70%): embedding semantyczny z SentenceTransformer('all-MiniLM-L6-v2')
                     (tytuł, rok, gatunki, reżyser, obsada, słowa kluczowe, opis)
  -  19D (waga 30%): znormalizowany wektor gatunków (multi-hot z tabeli genres)

Uruchomienie:
  python build_embeddings.py
"""

from __future__ import annotations

import argparse
import math
import time
from pathlib import Path

import numpy as np
from sentence_transformers import SentenceTransformer

from config import settings
from db import fetch_catalog_for_embeddings, get_connection

TEXT_WEIGHT = 0.70
GENRE_WEIGHT = 0.30


def build_movie_text(movie: dict) -> str:
    """Skleja metadane filmu w jeden opis wejściowy dla modelu NLP."""
    title = movie.get("title") or ""
    year = movie.get("release_year") or "unknown"
    parts = [f"Title: {title} ({year})."]

    genres = movie.get("genres") or []
    if genres:
        parts.append(f"Genres: {', '.join(genres)}.")

    director = movie.get("director")
    if director:
        parts.append(f"Director: {director}.")

    actors = movie.get("actors") or []
    if actors:
        parts.append(f"Cast: {', '.join(actors)}.")

    keywords = movie.get("keywords") or []
    if keywords:
        parts.append(f"Keywords: {', '.join(keywords)}.")

    overview = movie.get("overview")
    if overview:
        parts.append(f"Overview: {overview}")

    return " ".join(parts)


def compute_hybrid_embeddings(
    genres: list[dict],
    movies: list[dict],
    model_name: str,
    batch_size: int = 128,
) -> dict[str, np.ndarray]:
    if not movies:
        raise RuntimeError("Brak filmów do wektoryzacji.")

    genre_ids = np.array([int(g["id"]) for g in genres], dtype=np.int32)
    genre_names = np.array([str(g["name"]) for g in genres], dtype="<U64")
    genre_id_to_col = {int(gid): col for col, gid in enumerate(genre_ids)}
    num_genres = len(genre_ids)
    num_movies = len(movies)

    texts = [build_movie_text(m) for m in movies]

    t0 = time.perf_counter()
    print(f"Ładowanie modelu '{model_name}'...")
    model = SentenceTransformer(model_name)
    print(f"Model załadowany w {time.perf_counter() - t0:.2f}s")

    t1 = time.perf_counter()
    print(f"Kodowanie {num_movies} filmów (batch_size={batch_size})...")
    text_vecs = model.encode(
        texts,
        batch_size=batch_size,
        normalize_embeddings=True,
        show_progress_bar=True,
        convert_to_numpy=True,
    ).astype(np.float32)
    print(f"Wektory tekstowe {text_vecs.shape} wygenerowane w {time.perf_counter() - t1:.2f}s")

    # Multi-hot gatunków + normalizacja wierszowa
    movie_genre_mask = np.zeros((num_movies, num_genres), dtype=np.uint8)
    genre_vecs = np.zeros((num_movies, num_genres), dtype=np.float32)
    for row_idx, movie in enumerate(movies):
        cols = [genre_id_to_col[int(gid)] for gid in (movie.get("genre_ids") or []) if int(gid) in genre_id_to_col]
        if cols:
            movie_genre_mask[row_idx, cols] = 1
            genre_vecs[row_idx, cols] = 1.0 / math.sqrt(len(cols))

    # Złożenie wektora hybrydowego i końcowa normalizacja L2
    sqrt_text = math.sqrt(TEXT_WEIGHT)
    sqrt_genre = math.sqrt(GENRE_WEIGHT)
    hybrid = np.concatenate([text_vecs * sqrt_text, genre_vecs * sqrt_genre], axis=1).astype(np.float32)
    norms = np.linalg.norm(hybrid, axis=1, keepdims=True)
    norms = np.where(norms > 0, norms, 1.0)
    hybrid /= norms

    movie_ids = np.array([int(m["id"]) for m in movies], dtype=np.int32)

    # Znormalizowana jakość TMDB (weighted_rating w [0, 1])
    raw_quality = np.array(
        [float(m.get("weighted_rating") or m.get("vote_average") or 6.0) for m in movies],
        dtype=np.float32,
    )
    q_min, q_max = float(np.min(raw_quality)), float(np.max(raw_quality))
    if q_max > q_min:
        norm_quality = np.clip((raw_quality - q_min) / (q_max - q_min), 0.0, 1.0).astype(np.float32)
    else:
        norm_quality = np.full(num_movies, 0.5, dtype=np.float32)

    # Centroid każdego gatunku (ważony jakością filmu — pod ankietę startową FR-01)
    dim = hybrid.shape[1]
    genre_centroids = np.zeros((num_genres, dim), dtype=np.float32)
    sample_weights = 0.5 + norm_quality  # wagi z zakresu [0.5, 1.5]
    for col in range(num_genres):
        mask = movie_genre_mask[:, col] == 1
        if np.any(mask):
            w = sample_weights[mask][:, None]
            centroid = np.sum(hybrid[mask] * w, axis=0).astype(np.float32)
            c_norm = float(np.linalg.norm(centroid))
            if c_norm > 0:
                centroid /= c_norm
            genre_centroids[col] = centroid

    return {
        "vectors": hybrid,
        "movie_ids": movie_ids,
        "norm_quality": norm_quality,
        "genre_ids": genre_ids,
        "genre_names": genre_names,
        "genre_vectors": genre_centroids,
        "movie_genre_mask": movie_genre_mask,
    }


def main() -> None:
    parser = argparse.ArgumentParser(description="Budowanie hybrydowych wektorów filmów MovieMatch (403D)")
    parser.add_argument(
        "--output",
        type=Path,
        default=settings.embeddings_path,
        help=f"Ścieżka wyjściowa .npz (domyślnie: {settings.embeddings_path})",
    )
    parser.add_argument("--batch-size", type=int, default=128)
    args = parser.parse_args()

    with get_connection() as conn:
        genres, movies = fetch_catalog_for_embeddings(conn)
    print(f"Pobrano z MariaDB: {len(movies)} filmów, {len(genres)} gatunków")

    arrays = compute_hybrid_embeddings(
        genres=genres,
        movies=movies,
        model_name=settings.model_name,
        batch_size=args.batch_size,
    )

    args.output.parent.mkdir(parents=True, exist_ok=True)
    np.savez(args.output, **arrays)
    size_mb = args.output.stat().st_size / (1024 * 1024)
    print(
        f"Zapisano {args.output} ({size_mb:.2f} MB, kształt={arrays['vectors'].shape}, gatunków={len(arrays['genre_ids'])})"
    )


if __name__ == "__main__":
    main()
