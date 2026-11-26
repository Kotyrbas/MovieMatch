-- MovieMatch — Kompletny schemat bazy danych (Sprint 1)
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
