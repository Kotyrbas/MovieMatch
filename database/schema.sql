-- MovieMatch — Kompletny schemat bazy danych (Sprint 2)
-- Kompatybilny z MariaDB 10.4+ oraz MySQL 8.0+ (UTF-8 / utf8mb4, InnoDB).
--
-- Uruchomienie w terminalu:
--   mysql -u root -p < database/schema.sql
-- (lub import tego pliku w phpMyAdmin)

CREATE DATABASE IF NOT EXISTS moviematch
    CHARACTER SET utf8mb4
    COLLATE utf8mb4_unicode_ci;

USE moviematch;

CREATE TABLE IF NOT EXISTS users (
    id INT AUTO_INCREMENT PRIMARY KEY,
    username VARCHAR(50) NOT NULL,
    email VARCHAR(255) NOT NULL,
    password_hash VARCHAR(255) NOT NULL,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    rated_movies_count INT UNSIGNED NOT NULL DEFAULT 0,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_users_username (username),
    UNIQUE KEY uq_users_email (email)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS movies (
    id INT AUTO_INCREMENT PRIMARY KEY,
    tmdb_id INT NOT NULL,
    title VARCHAR(255) NOT NULL,
    overview TEXT DEFAULT NULL,
    release_year INT DEFAULT NULL,
    runtime SMALLINT UNSIGNED DEFAULT NULL,
    poster_path VARCHAR(255) DEFAULT NULL,
    vote_average FLOAT DEFAULT NULL,
    vote_count INT DEFAULT NULL,
    weighted_rating DECIMAL(6,4) DEFAULT NULL,
    original_language VARCHAR(10) DEFAULT NULL,
    director VARCHAR(255) DEFAULT NULL,
    genre_ids TEXT DEFAULT NULL,
    UNIQUE KEY uq_movies_tmdb_id (tmdb_id),
    INDEX idx_vote_count (vote_count),
    INDEX idx_vote_average (vote_average),
    INDEX idx_weighted_rating (weighted_rating),
    INDEX idx_movies_title (title),
    INDEX idx_runtime (runtime)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS ratings (
    id INT AUTO_INCREMENT PRIMARY KEY,
    user_id INT NOT NULL,
    movie_id INT NOT NULL,
    rating DECIMAL(3,1) NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_user_movie (user_id, movie_id),
    INDEX idx_ratings_user_score (user_id, rating),
    INDEX idx_ratings_user_date (user_id, created_at),
    CONSTRAINT fk_ratings_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
    CONSTRAINT fk_ratings_movie FOREIGN KEY (movie_id) REFERENCES movies(id) ON DELETE CASCADE,
    CONSTRAINT chk_rating_range CHECK (rating >= 1.0 AND rating <= 10.0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS genres (
    id INT AUTO_INCREMENT PRIMARY KEY,
    tmdb_genre_id INT NOT NULL,
    name VARCHAR(100) NOT NULL,
    UNIQUE KEY uq_genres_tmdb_id (tmdb_genre_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS movie_genres (
    movie_id INT NOT NULL,
    genre_id INT NOT NULL,
    PRIMARY KEY (movie_id, genre_id),
    INDEX idx_mg_genre (genre_id),
    CONSTRAINT fk_mg_movie FOREIGN KEY (movie_id) REFERENCES movies(id) ON DELETE CASCADE,
    CONSTRAINT fk_mg_genre FOREIGN KEY (genre_id) REFERENCES genres(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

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

CREATE TABLE IF NOT EXISTS keywords (
    id INT AUTO_INCREMENT PRIMARY KEY,
    tmdb_keyword_id INT NOT NULL,
    name VARCHAR(150) NOT NULL,
    UNIQUE KEY uq_keywords_tmdb_id (tmdb_keyword_id),
    INDEX idx_keyword_name (name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS movie_keywords (
    movie_tmdb_id INT NOT NULL,
    keyword_id INT NOT NULL,
    PRIMARY KEY (movie_tmdb_id, keyword_id),
    INDEX idx_mk_keyword (keyword_id),
    CONSTRAINT fk_mk_movie FOREIGN KEY (movie_tmdb_id) REFERENCES movies(tmdb_id) ON DELETE CASCADE ON UPDATE CASCADE,
    CONSTRAINT fk_mk_keyword FOREIGN KEY (keyword_id) REFERENCES keywords(id) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS user_onboarding_surveys (
    id INT AUTO_INCREMENT PRIMARY KEY,
    user_id INT NOT NULL,
    is_completed TINYINT(1) NOT NULL DEFAULT 0,
    completed_at DATETIME DEFAULT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY user_id (user_id),
    CONSTRAINT fk_onboarding_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS user_onboarding_genres (
    id INT AUTO_INCREMENT PRIMARY KEY,
    survey_id INT NOT NULL,
    user_id INT NOT NULL,
    genre_id INT NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_onboarding_user_genre (user_id, genre_id),
    KEY fk_uog_survey (survey_id),
    KEY fk_uog_genre (genre_id),
    CONSTRAINT fk_uog_survey FOREIGN KEY (survey_id) REFERENCES user_onboarding_surveys(id) ON DELETE CASCADE ON UPDATE CASCADE,
    CONSTRAINT fk_uog_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE ON UPDATE CASCADE,
    CONSTRAINT fk_uog_genre FOREIGN KEY (genre_id) REFERENCES genres(id) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS user_onboarding_movie_responses (
    id INT AUTO_INCREMENT PRIMARY KEY,
    survey_id INT NOT NULL,
    user_id INT NOT NULL,
    movie_id INT NOT NULL,
    seen TINYINT(1) NOT NULL,
    liked TINYINT(1) DEFAULT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_onboarding_user_movie (user_id, movie_id),
    KEY fk_uomr_survey (survey_id),
    KEY fk_uomr_movie (movie_id),
    CONSTRAINT fk_uomr_survey FOREIGN KEY (survey_id) REFERENCES user_onboarding_surveys(id) ON DELETE CASCADE ON UPDATE CASCADE,
    CONSTRAINT fk_uomr_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE ON UPDATE CASCADE,
    CONSTRAINT fk_uomr_movie FOREIGN KEY (movie_id) REFERENCES movies(id) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS user_rejected_movies (
    user_id INT NOT NULL,
    movie_id INT NOT NULL,
    rejected_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (user_id, movie_id),
    INDEX idx_urm_movie (movie_id),
    CONSTRAINT fk_urm_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE ON UPDATE CASCADE,
    CONSTRAINT fk_urm_movie FOREIGN KEY (movie_id) REFERENCES movies(id) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS user_vectors (
    user_id INT NOT NULL PRIMARY KEY,
    vector MEDIUMBLOB NOT NULL,
    vector_dim SMALLINT UNSIGNED NOT NULL DEFAULT 403,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT fk_uv_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DELIMITER $$

DROP TRIGGER IF EXISTS trg_ratings_after_insert$$
CREATE TRIGGER trg_ratings_after_insert
AFTER INSERT ON ratings
FOR EACH ROW
BEGIN
    UPDATE users
    SET rated_movies_count = (
        SELECT COUNT(*) FROM ratings WHERE user_id = NEW.user_id
    )
    WHERE id = NEW.user_id;
END$$

DROP TRIGGER IF EXISTS trg_ratings_after_update$$
CREATE TRIGGER trg_ratings_after_update
AFTER UPDATE ON ratings
FOR EACH ROW
BEGIN
    UPDATE users
    SET rated_movies_count = (
        SELECT COUNT(*) FROM ratings WHERE user_id = NEW.user_id
    )
    WHERE id = NEW.user_id;

    IF OLD.user_id <> NEW.user_id THEN
        UPDATE users
        SET rated_movies_count = (
            SELECT COUNT(*) FROM ratings WHERE user_id = OLD.user_id
        )
        WHERE id = OLD.user_id;
    END IF;
END$$

DROP TRIGGER IF EXISTS trg_ratings_after_delete$$
CREATE TRIGGER trg_ratings_after_delete
AFTER DELETE ON ratings
FOR EACH ROW
BEGIN
    UPDATE users
    SET rated_movies_count = (
        SELECT COUNT(*) FROM ratings WHERE user_id = OLD.user_id
    )
    WHERE id = OLD.user_id;
END$$

DELIMITER ;

-- ---------------------------------------------------------------------------
-- Tabele dostawców streamingowych (Sprint 2 — migracja 005)
-- ---------------------------------------------------------------------------

CREATE TABLE IF NOT EXISTS watch_providers (
    id INT AUTO_INCREMENT PRIMARY KEY,
    tmdb_provider_id INT NOT NULL,
    provider_name VARCHAR(150) NOT NULL,
    logo_path VARCHAR(255) DEFAULT NULL,
    UNIQUE KEY uq_wp_tmdb_id (tmdb_provider_id),
    INDEX idx_wp_name (provider_name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS movie_watch_providers (
    movie_id INT NOT NULL,
    provider_id INT NOT NULL,
    type ENUM('flatrate', 'rent', 'buy') NOT NULL,
    PRIMARY KEY (movie_id, provider_id, type),
    INDEX idx_mwp_provider (provider_id),
    CONSTRAINT fk_mwp_movie FOREIGN KEY (movie_id) REFERENCES movies(id) ON DELETE CASCADE ON UPDATE CASCADE,
    CONSTRAINT fk_mwp_provider FOREIGN KEY (provider_id) REFERENCES watch_providers(id) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------------
-- Tabele codziennej gry kontekstowej „Film dnia” (migracja 006)
-- ---------------------------------------------------------------------------

CREATE TABLE IF NOT EXISTS daily_game_puzzles (
    puzzle_date DATE NOT NULL PRIMARY KEY,
    puzzle_number INT UNSIGNED NOT NULL,
    movie_id INT NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_dgp_number (puzzle_number),
    INDEX idx_dgp_movie (movie_id),
    CONSTRAINT fk_dgp_movie FOREIGN KEY (movie_id) REFERENCES movies(id) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS daily_game_plays (
    id INT AUTO_INCREMENT PRIMARY KEY,
    puzzle_date DATE NOT NULL,
    user_id INT NOT NULL,
    status ENUM('playing', 'won', 'gave_up') NOT NULL DEFAULT 'playing',
    attempts_count SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    hints_count SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    best_rank INT UNSIGNED DEFAULT NULL,
    finished_at DATETIME DEFAULT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_dgpl_date_user (puzzle_date, user_id),
    INDEX idx_dgpl_user_status (user_id, status, puzzle_date),
    CONSTRAINT fk_dgpl_puzzle FOREIGN KEY (puzzle_date) REFERENCES daily_game_puzzles(puzzle_date) ON DELETE CASCADE ON UPDATE CASCADE,
    CONSTRAINT fk_dgpl_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS daily_game_guesses (
    id INT AUTO_INCREMENT PRIMARY KEY,
    play_id INT NOT NULL,
    movie_id INT NOT NULL,
    rank_position INT UNSIGNED NOT NULL,
    similarity_score FLOAT NOT NULL DEFAULT 0,
    is_hint TINYINT(1) NOT NULL DEFAULT 0,
    attempt_order SMALLINT UNSIGNED NOT NULL DEFAULT 1,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_dgg_play_movie (play_id, movie_id),
    INDEX idx_dgg_play_rank (play_id, rank_position),
    CONSTRAINT fk_dgg_play FOREIGN KEY (play_id) REFERENCES daily_game_plays(id) ON DELETE CASCADE ON UPDATE CASCADE,
    CONSTRAINT fk_dgg_movie FOREIGN KEY (movie_id) REFERENCES movies(id) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
