"""
Część B (ONLINE): Czysty silnik rekomendacji w NumPy (ZERO PyTorcha w RAM!).
Wczytuje macierz embeddings.npz (~13 MB) i liczy rekomendacje w ~1 ms.
"""

from __future__ import annotations

from pathlib import Path

import numpy as np

# Wspólna mapa polskich nazw gatunków zgodna z docs/SPRINT_2_SPEC.md
GENRE_PL_MAP: dict[str, str] = {
    "Action": "Akcja",
    "Adventure": "Przygodowy",
    "Animation": "Animacja",
    "Comedy": "Komedia",
    "Crime": "Kryminał",
    "Documentary": "Dokumentalny",
    "Drama": "Dramat",
    "Family": "Familijny",
    "Fantasy": "Fantasy",
    "History": "Historyczny",
    "Horror": "Horror",
    "Music": "Muzyczny",
    "Mystery": "Tajemnica",
    "Romance": "Romans",
    "Science Fiction": "Sci-Fi",
    "TV Movie": "Film TV",
    "Thriller": "Thriller",
    "War": "Wojenny",
    "Western": "Western",
}

SURVEY_GENRES_WEIGHT = 3.0
ONBOARDING_MOVIE_WEIGHT = 2.5
RATING_NEUTRAL_POINT = 5.5
COSINE_SCORE_WEIGHT = 0.85
QUALITY_SCORE_WEIGHT = 0.15


def _l2_normalize(vec: np.ndarray) -> np.ndarray | None:
    norm = float(np.linalg.norm(vec))
    if norm <= 1e-8:
        return None
    return (vec / norm).astype(np.float32)


def _score_to_match_percent(final_score: float) -> int:
    """
    Przelicza wynik końcowy (0.85 * cosine + 0.15 * norm_quality, typowo 0.15–0.85)
    na czytelny i monotoniczny wskaźnik procentowy (50%–98%).
    """
    scaled = 48.0 + max(0.0, final_score) * 60.0
    return int(round(min(98.0, max(50.0, scaled))))


class MovieRecommender:
    def __init__(self, embeddings_path: Path) -> None:
        if not embeddings_path.is_file():
            raise FileNotFoundError(
                f"Brak pliku wektorów: {embeddings_path}. Uruchom najpierw: python build_embeddings.py"
            )

        data = np.load(embeddings_path, allow_pickle=False)
        self.movie_matrix: np.ndarray = np.ascontiguousarray(data["vectors"], dtype=np.float32)
        self.movie_ids: np.ndarray = data["movie_ids"].astype(np.int32)
        self.norm_quality: np.ndarray = data["norm_quality"].astype(np.float32)
        self.genre_ids: np.ndarray = data["genre_ids"].astype(np.int32)
        self.genre_names: list[str] = [str(g) for g in data["genre_names"]]
        self.genre_vectors: np.ndarray = data["genre_vectors"].astype(np.float32)
        self.movie_genre_mask: np.ndarray = data["movie_genre_mask"].astype(np.uint8)

        self.num_movies, self.vector_dim = self.movie_matrix.shape
        self.id_to_idx: dict[int, int] = {int(mid): idx for idx, mid in enumerate(self.movie_ids)}
        self.genre_id_to_col: dict[int, int] = {int(gid): col for col, gid in enumerate(self.genre_ids)}

    def compute_user_vector(
        self,
        ratings: list[tuple[int, float]],
        survey_genre_ids: list[int],
        onboarding_movies: list[tuple[int, bool, bool | None]],
    ) -> tuple[np.ndarray | None, str]:
        """
        Buduje znormalizowany wektor preferencji użytkownika na podstawie:
          1. Ulubionych gatunków z ankiety (user_onboarding_genres),
          2. Odpowiedzi na przykładowe filmy (user_onboarding_movie_responses: seen=1, liked=1/0),
          3. Pełnych ocen użytkownika (ratings: waga = rating - 5.5).

        Zwraca (user_vec | None, source: 'ratings' | 'survey' | 'popular').
        """
        user_vec = np.zeros(self.vector_dim, dtype=np.float32)
        has_ratings = False
        has_survey = False

        # 1. Centroid wybranych gatunków z ankiety startowej (FR-01)
        g_cols = [self.genre_id_to_col[gid] for gid in survey_genre_ids if gid in self.genre_id_to_col]
        if g_cols:
            survey_centroid = _l2_normalize(np.mean(self.genre_vectors[g_cols], axis=0))
            if survey_centroid is not None:
                user_vec += SURVEY_GENRES_WEIGHT * survey_centroid
                has_survey = True

        # 2. Pełne oceny z tabeli ratings (nadpisują odpowiedzi z ankiety dla tego samego filmu)
        rated_movie_ids: set[int] = set()
        for movie_id, rating in ratings:
            idx = self.id_to_idx.get(movie_id)
            if idx is None:
                continue
            rated_movie_ids.add(movie_id)
            weight = float(rating) - RATING_NEUTRAL_POINT
            if abs(weight) > 1e-6:
                user_vec += weight * self.movie_matrix[idx]
            has_ratings = True

        # 3. Odpowiedzi na filmy z ankiety onboardingowej (seen=1 i liked=1/0)
        for movie_id, seen, liked in onboarding_movies:
            if not seen or liked is None or movie_id in rated_movie_ids:
                continue
            idx = self.id_to_idx.get(movie_id)
            if idx is None:
                continue
            weight = ONBOARDING_MOVIE_WEIGHT if liked else -ONBOARDING_MOVIE_WEIGHT
            user_vec += weight * self.movie_matrix[idx]
            has_survey = True

        normalized = _l2_normalize(user_vec)
        if normalized is None:
            return None, "popular"

        source = "ratings" if has_ratings else ("survey" if has_survey else "popular")
        return normalized, source

    def _build_reason(self, movie_idx: int, source: str, survey_genre_ids: list[int]) -> str:
        if source == "ratings":
            return "Na podstawie Twoich ocen"
        if source == "survey":
            # Spróbuj wskazać konkretny pasujący gatunek z ankiety
            matched_pl: list[str] = []
            for gid in survey_genre_ids:
                col = self.genre_id_to_col.get(gid)
                if col is not None and self.movie_genre_mask[movie_idx, col] == 1:
                    eng_name = self.genre_names[col]
                    matched_pl.append(GENRE_PL_MAP.get(eng_name, eng_name))
            if matched_pl:
                return f"Na podstawie ankiety ({', '.join(matched_pl[:2])})"
            return "Na podstawie ankiety preferencji"
        return "Popularny w katalogu"

    def recommend_for_user(
        self,
        user_vec: np.ndarray | None,
        source: str,
        excluded_movie_ids: set[int],
        survey_genre_ids: list[int] | None = None,
        limit: int = 10,
    ) -> list[dict]:
        """Zwraca listę top `limit` rekomendacji z wykluczeniem ocenionych, widzianych i odrzuconych."""
        limit = max(1, min(50, int(limit)))
        survey_genre_ids = survey_genre_ids or []

        if user_vec is not None and source != "popular":
            cos_scores = self.movie_matrix @ user_vec
            final_scores = COSINE_SCORE_WEIGHT * cos_scores + QUALITY_SCORE_WEIGHT * self.norm_quality
        else:
            cos_scores = None
            final_scores = self.norm_quality.copy()

        # Wykluczamy filmy ocenione, obejrzane w ankiecie (seen=1) i odrzucone
        excluded_indices = [self.id_to_idx[mid] for mid in excluded_movie_ids if mid in self.id_to_idx]
        if excluded_indices:
            final_scores[excluded_indices] = -np.inf

        available = int(np.sum(np.isfinite(final_scores)))
        if available == 0:
            return []

        k = min(limit, available)
        if k < self.num_movies:
            top_idx = np.argpartition(final_scores, -k)[-k:]
            top_idx = top_idx[np.argsort(final_scores[top_idx])[::-1]]
        else:
            top_idx = np.argsort(final_scores)[::-1][:k]

        items: list[dict] = []
        for idx in top_idx:
            i = int(idx)
            if not np.isfinite(final_scores[i]):
                continue
            if cos_scores is not None:
                match_pct = _score_to_match_percent(float(final_scores[i]))
            else:
                match_pct = int(round(70.0 + float(self.norm_quality[i]) * 25.0))

            items.append(
                {
                    "movie_id": int(self.movie_ids[i]),
                    "match_percent": match_pct,
                    "reason": self._build_reason(i, source, survey_genre_ids),
                }
            )
        return items

    def recommend_for_group(
        self,
        member_vectors: list[np.ndarray],
        excluded_movie_ids: set[int],
        limit: int = 10,
        mean_weight: float = 0.70,
        min_weight: float = 0.30,
    ) -> list[dict]:
        """Rekomendacja grupowa (Average + Least Misery) — gotowa pod Sprint 3 (FR-10)."""
        if not member_vectors:
            return self.recommend_for_user(None, "popular", excluded_movie_ids, limit=limit)

        limit = max(1, min(50, int(limit)))
        member_mat = np.stack(member_vectors, axis=0)  # (K, D)
        all_cos = member_mat @ self.movie_matrix.T     # (K, N)
        all_scores = COSINE_SCORE_WEIGHT * all_cos + QUALITY_SCORE_WEIGHT * self.norm_quality[None, :]

        group_scores = mean_weight * np.mean(all_scores, axis=0) + min_weight * np.min(all_scores, axis=0)

        excluded_indices = [self.id_to_idx[mid] for mid in excluded_movie_ids if mid in self.id_to_idx]
        if excluded_indices:
            group_scores[excluded_indices] = -np.inf

        available = int(np.sum(np.isfinite(group_scores)))
        if available == 0:
            return []

        k = min(limit, available)
        top_idx = np.argpartition(group_scores, -k)[-k:]
        top_idx = top_idx[np.argsort(group_scores[top_idx])[::-1]]

        return [
            {
                "movie_id": int(self.movie_ids[int(i)]),
                "match_percent": _score_to_match_percent(float(group_scores[int(i)])),
                "reason": "Dopasowane wspólnie dla grupy",
            }
            for i in top_idx
            if np.isfinite(group_scores[int(i)])
        ]
