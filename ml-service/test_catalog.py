"""Spójność indeksu ML z mniejszym katalogiem, bez połączenia z MariaDB."""

import unittest
from pathlib import Path
from tempfile import TemporaryDirectory

import numpy as np

from game import DailyGameEngine
from recommender import MovieRecommender


class CatalogTests(unittest.TestCase):
    def setUp(self):
        directory = TemporaryDirectory()
        self.addCleanup(directory.cleanup)
        self.path = Path(directory.name) / "embeddings.npz"
        np.savez(
            self.path,
            movie_ids=[7, 42, 105, 201],
            vectors=[[1, 0], [1, 0], [0, 1], [0.8, 0.6]],
            norm_quality=[0.6, 1.0, 0.8, 0.5],
            genre_ids=[1, 2],
            genre_names=["Action", "Drama"],
            genre_vectors=np.eye(2),
            movie_genre_mask=[[1, 0], [1, 0], [0, 1], [1, 1]],
        )

    def test_subset_preserves_quality_and_genres(self):
        model = MovieRecommender(self.path, [201, 7, 105, 999])
        items = model.recommend_for_user(None, "popular", excluded_movie_ids={7})
        self.assertEqual([item["movie_id"] for item in items], [105, 201])
        group = model.recommend_for_group({}, [1, 2], genre_ids=[1])
        self.assertEqual([item["movie_id"] for item in group], [7, 201])

    def test_game_uses_only_catalog_movies(self):
        game = DailyGameEngine(MovieRecommender(self.path, [201, 105, 7]))
        hint = game.pick_hint(7, best_rank=3, exclude_movie_ids={105})
        self.assertEqual(hint["movie_id"], 201)
        self.assertEqual(hint["total"], 3)
        self.assertEqual(hint["rank"], 2)
        self.assertIsNone(game.pick_hint(7, best_rank=2, exclude_movie_ids={105, 201}))
        with self.assertRaises(KeyError):
            game.score_guess(7, 42)

    def test_empty_catalog_and_unavailable_database_are_distinct(self):
        self.assertEqual(MovieRecommender(self.path).num_movies, 4)
        empty = MovieRecommender(self.path, [])
        self.assertEqual(empty.recommend_for_user(None, "popular", set()), [])
        self.assertEqual(empty.recommend_for_group({}, [1, 2]), [])
