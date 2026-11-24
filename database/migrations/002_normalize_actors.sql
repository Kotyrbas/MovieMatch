-- Migracja: Normalizacja aktorów z JSON (movies.cast_members) do tabel relacyjnych actors i movie_actors
-- Spójna z tabelami genres / movie_genres (InnoDB, utf8mb4_unicode_ci, relacja po movies.id)

CREATE TABLE IF NOT EXISTS actors (
    id INT AUTO_INCREMENT PRIMARY KEY,
    tmdb_person_id INT NOT NULL,
    name VARCHAR(150) NOT NULL,
    UNIQUE KEY uq_tmdb_person_id (tmdb_person_id),
    INDEX idx_actor_name (name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS movie_actors (
    movie_id INT NOT NULL,
    actor_id INT NOT NULL,
    cast_order TINYINT UNSIGNED NOT NULL DEFAULT 0,
    PRIMARY KEY (movie_id, actor_id),
    INDEX idx_ma_actor (actor_id),
    CONSTRAINT fk_ma_movie FOREIGN KEY (movie_id) REFERENCES movies(id) ON DELETE CASCADE,
    CONSTRAINT fk_ma_actor FOREIGN KEY (actor_id) REFERENCES actors(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
