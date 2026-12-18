"""
Silnik codziennej gry kontekstowej (typu Contexto / Contextle) oparty na macierzy
embeddings.npz (403D) z MovieRecommender. Liczy pełny ranking 8 243 filmów w ~0,5 ms
i cache'uje go w pamięci RAM (wątkowo bezpieczne LRU na maks. 32 filmy docelowe).
"""

from __future__ import annotations

from collections import OrderedDict
from dataclasses import dataclass
import threading

import numpy as np

from recommender import MovieRecommender


@dataclass
class _TargetRankingCache:
    target_movie_id: int
    ranks_by_idx: np.ndarray      # int32[N]: 1-based rank (target = 1, closest = 2, ..., farthest = N)
    sims_by_idx: np.ndarray       # float32[N]: cosine similarity in [0.0, 1.0]
    sorted_indices: np.ndarray    # int32[N]: movie indices sorted from rank 1 to N


class DailyGameEngine:
    def __init__(self, recommender: MovieRecommender, cache_size: int = 32) -> None:
        self.rec = recommender
        self._cache_size = max(1, cache_size)
        self._cache: OrderedDict[int, _TargetRankingCache] = OrderedDict()
        self._cache_lock = threading.Lock()

    def _get_ranking(self, target_movie_id: int) -> _TargetRankingCache:
        with self._cache_lock:
            cached = self._cache.get(target_movie_id)
            if cached is not None:
                self._cache.move_to_end(target_movie_id)
                return cached

        target_idx = self.rec.id_to_idx.get(target_movie_id)
        if target_idx is None:
            raise KeyError(f"Film docelowy id={target_movie_id} nie istnieje w embeddings.npz.")

        target_vec = self.rec.movie_matrix[target_idx]
        raw_sims = self.rec.movie_matrix @ target_vec
        sims = np.clip(raw_sims, 0.0, 1.0).astype(np.float32)

        # Zapewnij, że sam film docelowy ma zawsze absolutny priorytet (rank = 1)
        sort_keys = raw_sims.astype(np.float64).copy()
        sort_keys[target_idx] = 2.0

        # Stabilne sortowanie malejąco po podobieństwie kosinusowym
        sorted_indices = np.argsort(-sort_keys, kind="stable").astype(np.int32)
        ranks_by_idx = np.empty(self.rec.num_movies, dtype=np.int32)
        ranks_by_idx[sorted_indices] = np.arange(1, self.rec.num_movies + 1, dtype=np.int32)

        entry = _TargetRankingCache(
            target_movie_id=target_movie_id,
            ranks_by_idx=ranks_by_idx,
            sims_by_idx=sims,
            sorted_indices=sorted_indices,
        )
        with self._cache_lock:
            existing = self._cache.get(target_movie_id)
            if existing is not None:
                self._cache.move_to_end(target_movie_id)
                return existing
            self._cache[target_movie_id] = entry
            while len(self._cache) > self._cache_size:
                self._cache.popitem(last=False)

        return entry

    def score_guess(self, target_movie_id: int, guess_movie_id: int) -> dict:
        ranking = self._get_ranking(target_movie_id)
        guess_idx = self.rec.id_to_idx.get(guess_movie_id)
        if guess_idx is None:
            raise KeyError(f"Zgadywany film id={guess_movie_id} nie istnieje w embeddings.npz.")

        rank = int(ranking.ranks_by_idx[guess_idx])
        similarity = float(ranking.sims_by_idx[guess_idx])
        return {
            "movie_id": int(guess_movie_id),
            "rank": rank,
            "total": int(self.rec.num_movies),
            "similarity": round(similarity, 4),
            "match_percent": int(round(similarity * 100.0)),
            "is_exact": rank == 1,
        }

    def pick_hint(
        self,
        target_movie_id: int,
        best_rank: int | None,
        exclude_movie_ids: set[int] | None = None,
    ) -> dict | None:
        """
        Dobiera podpowiedź w stylu Contexto:
        - Jeśli gracz nie ma strzałów lub best_rank > 300: celuje w rank ~200 (ciepły trop).
        - Jeśli best_rank <= 300: skraca dystans do #1 o połowę (target = max(2, best_rank // 2)).
        - Nigdy nie zwraca samego filmu docelowego (rank == 1) ani już sprawdzonych filmów.
        """
        ranking = self._get_ranking(target_movie_id)
        excluded = set(exclude_movie_ids or set())
        excluded.add(target_movie_id)

        total = self.rec.num_movies
        if total <= 1:
            return None

        if best_rank is None or best_rank > 300:
            desired_rank = min(200, total)
        elif best_rank <= 2:
            desired_rank = 2
        else:
            desired_rank = max(2, best_rank // 2)

        # Szukaj najbliższej nieużytej pozycji: najpierw w przedziale [2, best_rank - 1], potem dalej
        upper_bound = min(total, best_rank - 1) if (best_rank is not None and best_rank > 2) else total
        candidate_ranks: list[int] = []

        if 2 <= desired_rank <= upper_bound:
            for delta in range(0, upper_bound):
                low = desired_rank - delta
                high = desired_rank + delta
                if 2 <= low <= upper_bound:
                    candidate_ranks.append(low)
                if delta > 0 and 2 <= high <= upper_bound:
                    candidate_ranks.append(high)

        # Fallback poza upper_bound, gdyby wszystkie bliższe filmy były już odgadnięte
        if not candidate_ranks or upper_bound < total:
            for r in range(2, total + 1):
                candidate_ranks.append(r)

        seen_ranks: set[int] = set()
        for rank in candidate_ranks:
            if rank in seen_ranks or rank < 2 or rank > total:
                continue
            seen_ranks.add(rank)
            idx = int(ranking.sorted_indices[rank - 1])
            mid = int(self.rec.movie_ids[idx])
            if mid in excluded:
                continue
            sim = float(ranking.sims_by_idx[idx])
            return {
                "movie_id": mid,
                "rank": rank,
                "total": int(total),
                "similarity": round(sim, 4),
                "match_percent": int(round(sim * 100.0)),
                "is_exact": False,
            }

        return None

    def get_closest_movies(self, target_movie_id: int, limit: int = 10) -> list[dict]:
        """Zwraca najbliższe filmy do hasła dnia (miejsca #2..#(limit+1)) do pokazania po zakończeniu gry."""
        ranking = self._get_ranking(target_movie_id)
        clamped = max(1, min(30, limit))
        results: list[dict] = []

        for rank in range(2, min(self.rec.num_movies, clamped + 1) + 1):
            idx = int(ranking.sorted_indices[rank - 1])
            mid = int(self.rec.movie_ids[idx])
            sim = float(ranking.sims_by_idx[idx])
            results.append(
                {
                    "movie_id": mid,
                    "rank": rank,
                    "similarity": round(sim, 4),
                    "match_percent": int(round(sim * 100.0)),
                }
            )

        return results
