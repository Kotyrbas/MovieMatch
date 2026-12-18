-- MovieMatch — Migracja 006: Codzienna gra kontekstowa „Film dnia” (Contextle)
-- Dodaje wyłącznie 3 nowe, niezależne tabele — BEZ zmian w istniejących tabelach projektu.
-- Wymaga MariaDB 10.6+ (InnoDB, utf8mb4_unicode_ci).
--
-- Uruchomienie:
--   mariadb -u moviematch_user -p moviematch < database/migrations/006_daily_game.sql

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
