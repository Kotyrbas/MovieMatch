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
ONBOARDING_REACTION_WEIGHTS: dict[int, float] = {
    2: 4.0,   # Bardzo mi się podobał
    1: 2.0,   # Podobał mi się
    -1: -2.0, # Nie podobał mi się
    -2: -4.0, # Bardzo mi się nie podobał
}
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
    def __init__(self, embeddings_path: Path, catalog_ids: list[int] | None = None) -> None:
        if not embeddings_path.is_file():
            raise FileNotFoundError(
                f"Brak pliku wektorów: {embeddings_path}. Uruchom najpierw: python build_embeddings.py"
            )

        with np.load(embeddings_path, allow_pickle=False) as data:
            self.movie_matrix = np.ascontiguousarray(data["vectors"], dtype=np.float32)
            self.movie_ids = data["movie_ids"].astype(np.int32)
            self.norm_quality = data["norm_quality"].astype(np.float32)
            self.genre_ids = data["genre_ids"].astype(np.int32)
            self.genre_names = [str(g) for g in data["genre_names"]]
            self.genre_vectors = data["genre_vectors"].astype(np.float32)
            self.movie_genre_mask = data["movie_genre_mask"].astype(np.uint8)

        # Ten sam wybór wierszy dla rankingu, rekomendacji i gry. Gatunki mają osobny indeks.
        if catalog_ids is not None:
            keep = np.isin(self.movie_ids, catalog_ids)
            if not keep.all():
                self.movie_matrix = self.movie_matrix[keep]
                self.movie_ids = self.movie_ids[keep]
                self.norm_quality = self.norm_quality[keep]
                self.movie_genre_mask = self.movie_genre_mask[keep]

        self.num_movies, self.vector_dim = self.movie_matrix.shape
        self.id_to_idx: dict[int, int] = {int(mid): idx for idx, mid in enumerate(self.movie_ids)}
        self.genre_id_to_col: dict[int, int] = {int(gid): col for col, gid in enumerate(self.genre_ids)}

    def compute_user_vector(
        self,
        ratings: list[tuple[int, float]],
        survey_genre_ids: list[int],
        onboarding_movies: list[tuple[int, bool, bool | None]],
        onboarding_reaction_scores: dict[int, int] | None = None,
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

        # 3. Odpowiedzi na filmy z ankiety onboardingowej (seen=1 i liked=1/0, z wagą wg reaction_score)
        reaction_map = onboarding_reaction_scores or {}
        for movie_id, seen, liked in onboarding_movies:
            if not seen or liked is None or movie_id in rated_movie_ids:
                continue
            idx = self.id_to_idx.get(movie_id)
            if idx is None:
                continue
            reaction = reaction_map.get(movie_id)
            if reaction in ONBOARDING_REACTION_WEIGHTS:
                weight = ONBOARDING_REACTION_WEIGHTS[reaction]
            else:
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

    def _movie_genres_pl(self, movie_idx: int, limit: int = 2) -> list[str]:
        cols = np.flatnonzero(self.movie_genre_mask[movie_idx])
        names: list[str] = []
        for col in cols[:limit]:
            eng_name = self.genre_names[int(col)]
            names.append(GENRE_PL_MAP.get(eng_name, eng_name))
        return names

    def _build_group_reason(
        self,
        movie_idx: int,
        has_profiles: bool,
        member_pcts: list[int],
        shared_genre_ids: list[int],
    ) -> str:
        if not has_profiles:
            return "Popularny w katalogu (brak profili w grupie)"

        matched_pl: list[str] = []
        for gid in shared_genre_ids:
            col = self.genre_id_to_col.get(gid)
            if col is not None and self.movie_genre_mask[movie_idx, col] == 1:
                eng_name = self.genre_names[col]
                pl = GENRE_PL_MAP.get(eng_name, eng_name)
                if pl not in matched_pl:
                    matched_pl.append(pl)
        if not matched_pl:
            matched_pl = self._movie_genres_pl(movie_idx, limit=2)

        genre_suffix = f" ({', '.join(matched_pl[:2])})" if matched_pl else ""
        if len(member_pcts) >= 2 and min(member_pcts) >= 74 and (max(member_pcts) - min(member_pcts)) <= 12:
            return f"Świetny kompromis dla całej grupy{genre_suffix}"
        return f"Dopasowane wspólnie dla grupy{genre_suffix}"

    def recommend_for_group(
        self,
        member_vectors: dict[int, np.ndarray],
        all_user_ids: list[int],
        seen_by_movie: dict[int, list[tuple[int, float | None]]] | None = None,
        disliked_movie_ids: set[int] | None = None,
        excluded_movie_ids: set[int] | None = None,
        exclude_seen_mode: str = "smart",
        genre_ids: list[int] | None = None,
        shared_genre_ids: list[int] | None = None,
        limit: int = 10,
        mean_weight: float = 0.55,
        seen_penalty_max: float = 0.08,
    ) -> list[dict]:
        """
        Rekomendacja grupowa (Blended Average + Least Misery) — Sprint 3 (FR-10).

        Tryby `exclude_seen_mode`:
          - "smart" (domyślny): wyklucza filmy widziane przez WSZYSTKICH oraz słabo ocenione
            przez kogokolwiek (`disliked_movie_ids`); filmom widzianym i polubionym przez
            część osób daje lekką karę proporcjonalną do odsetka osób, które je widziały.
          - "any": twardo wyklucza każdy film widziany przez KTÓRĄKOLWIEK osobę w grupie.
          - "all": wyklucza tylko filmy widziane przez WSZYSTKICH (z lekką karą za obejrzane).

        Parametry:
          - member_vectors: mapa {user_id: znormalizowany wektor 403D} dla członków z profilem.
          - all_user_ids: pełna lista unikalnych user_id w grupie (wraz z cold-start).
          - seen_by_movie: mapa {movie_id: [(user_id, rating_or_none), ...]}.
          - disliked_movie_ids: zbiór filmów źle ocenionych przez kogokolwiek (używany w trybie "smart").
          - excluded_movie_ids: filmy odrzucone (np. w bieżącej sesji grupowej).
          - genre_ids: opcjonalny filtr gatunków (OR — film ma co najmniej jeden z wybranych gatunków).
          - mean_weight: waga średniej (0.0–1.0); waga minimum (Least Misery) = 1.0 - mean_weight.
        """
        limit = max(1, min(50, int(limit)))
        mode = exclude_seen_mode if exclude_seen_mode in ("smart", "any", "all") else "smart"
        mean_w = float(min(1.0, max(0.0, mean_weight)))
        min_w = 1.0 - mean_w
        group_size = max(1, len(all_user_ids))

        seen_map = seen_by_movie or {}
        disliked = disliked_movie_ids or set()
        excluded = set(excluded_movie_ids or set())
        shared_genres = shared_genre_ids or []

        profiled_ids = [uid for uid in all_user_ids if uid in member_vectors]
        has_profiles = len(profiled_ids) > 0

        if has_profiles:
            member_mat = np.stack([member_vectors[uid] for uid in profiled_ids], axis=0)  # (K_prof, D)
            all_cos = member_mat @ self.movie_matrix.T                                    # (K_prof, N)
            all_scores = COSINE_SCORE_WEIGHT * all_cos + QUALITY_SCORE_WEIGHT * self.norm_quality[None, :]
            mean_scores = np.mean(all_scores, axis=0)
            min_scores = np.min(all_scores, axis=0)
            group_scores = (mean_w * mean_scores + min_w * min_scores).astype(np.float32)
        else:
            all_scores = None
            group_scores = self.norm_quality.copy()

        # Opcjonalny filtr gatunków (np. „dziś chcemy tylko Komedię lub Sci-Fi”)
        if genre_ids:
            valid_cols = [self.genre_id_to_col[int(gid)] for gid in genre_ids if int(gid) in self.genre_id_to_col]
            if not valid_cols:
                return []
            genre_mask = np.any(self.movie_genre_mask[:, valid_cols] == 1, axis=1)
            group_scores[~genre_mask] = -np.inf

        # Twarde wykluczenie odrzuconych filmów (oraz źle ocenionych w trybie "smart")
        hard_exclude = set(excluded)
        if mode == "smart":
            hard_exclude.update(disliked)

        # Obsługa filmów obejrzanych przez członków grupy
        penalty_max = float(max(0.0, min(0.5, seen_penalty_max)))
        for mid, viewers in seen_map.items():
            idx = self.id_to_idx.get(mid)
            if idx is None:
                continue
            seen_count = len(viewers)
            if seen_count == 0:
                continue
            if mode == "any" or seen_count >= group_size:
                hard_exclude.add(mid)
            elif penalty_max > 0.0 and np.isfinite(group_scores[idx]):
                # Lekka kara proporcjonalna do odsetka osób, które już widziały ten tytuł
                group_scores[idx] -= penalty_max * (seen_count / group_size)

        excluded_indices = [self.id_to_idx[mid] for mid in hard_exclude if mid in self.id_to_idx]
        if excluded_indices:
            group_scores[excluded_indices] = -np.inf

        available = int(np.sum(np.isfinite(group_scores)))
        if available == 0:
            return []

        k = min(limit, available)
        if k < self.num_movies:
            top_idx = np.argpartition(group_scores, -k)[-k:]
            top_idx = top_idx[np.argsort(group_scores[top_idx])[::-1]]
        else:
            top_idx = np.argsort(group_scores)[::-1][:k]

        items: list[dict] = []
        for raw_idx in top_idx:
            i = int(raw_idx)
            score_val = float(group_scores[i])
            if not np.isfinite(score_val):
                continue

            mid = int(self.movie_ids[i])
            viewers = seen_map.get(mid, [])
            seen_by_entries = [
                {
                    "user_id": int(uid),
                    "rating": round(float(rating), 1) if rating is not None else None,
                }
                for uid, rating in viewers
            ]

            member_scores_map: dict[str, int] = {}
            member_pcts: list[int] = []
            if all_scores is not None:
                for row_k, uid in enumerate(profiled_ids):
                    pct = _score_to_match_percent(float(all_scores[row_k, i]))
                    member_scores_map[str(uid)] = pct
                    member_pcts.append(pct)
                match_pct = _score_to_match_percent(score_val)
                min_member_pct: int | None = min(member_pcts) if member_pcts else None
                mean_member_pct: int | None = int(round(sum(member_pcts) / len(member_pcts))) if member_pcts else None
            else:
                match_pct = int(round(70.0 + float(max(0.0, score_val)) * 25.0))
                min_member_pct = None
                mean_member_pct = None

            items.append(
                {
                    "movie_id": mid,
                    "match_percent": match_pct,
                    "min_member_match": min_member_pct,
                    "mean_member_match": mean_member_pct,
                    "member_scores": member_scores_map,
                    "seen_by_user_ids": [entry["user_id"] for entry in seen_by_entries],
                    "seen_by": seen_by_entries,
                    "reason": self._build_group_reason(i, has_profiles, member_pcts, shared_genres),
                }
            )

        return items
