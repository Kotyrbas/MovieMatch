-- MovieMatch — Migracja 012: Watchlista („Do obejrzenia”) oraz tryb Atrybuty (LoLdle) w grze „Film dnia”
-- Dodaje wyłącznie 4 nowe, niezależne tabele — BEZ zmian w istniejących tabelach projektu.
-- Kompatybilne z MariaDB 10.4+ / MySQL 8.0+ (InnoDB, utf8mb4_unicode_ci).
-- Bezpieczna do wielokrotnego uruchomienia (idempotentna).

USE moviematch;

CREATE TABLE IF NOT EXISTS user_watchlist (
    id INT AUTO_INCREMENT PRIMARY KEY,
    user_id INT NOT NULL,
    movie_id INT NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_watchlist_user_movie (user_id, movie_id),
    INDEX idx_watchlist_user_date (user_id, created_at),
    INDEX idx_watchlist_movie (movie_id),
    CONSTRAINT fk_watchlist_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE ON UPDATE CASCADE,
    CONSTRAINT fk_watchlist_movie FOREIGN KEY (movie_id) REFERENCES movies(id) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS daily_loldle_puzzles (
    puzzle_date DATE NOT NULL PRIMARY KEY,
    puzzle_number INT UNSIGNED NOT NULL,
    movie_id INT NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_dlp_number (puzzle_number),
    INDEX idx_dlp_movie (movie_id),
    CONSTRAINT fk_dlp_movie FOREIGN KEY (movie_id) REFERENCES movies(id) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS daily_loldle_plays (
    id INT AUTO_INCREMENT PRIMARY KEY,
    puzzle_date DATE NOT NULL,
    user_id INT NOT NULL,
    status ENUM('playing', 'won', 'gave_up') NOT NULL DEFAULT 'playing',
    attempts_count SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    hints_count SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    finished_at DATETIME DEFAULT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_dlpl_date_user (puzzle_date, user_id),
    INDEX idx_dlpl_user_status (user_id, status, puzzle_date),
    CONSTRAINT fk_dlpl_puzzle FOREIGN KEY (puzzle_date) REFERENCES daily_loldle_puzzles(puzzle_date) ON DELETE CASCADE ON UPDATE CASCADE,
    CONSTRAINT fk_dlpl_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS daily_loldle_guesses (
    id INT AUTO_INCREMENT PRIMARY KEY,
    play_id INT NOT NULL,
    movie_id INT NOT NULL,
    attempt_order SMALLINT UNSIGNED NOT NULL DEFAULT 1,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_dlg_play_movie (play_id, movie_id),
    INDEX idx_dlg_play_order (play_id, attempt_order),
    CONSTRAINT fk_dlg_play FOREIGN KEY (play_id) REFERENCES daily_loldle_plays(id) ON DELETE CASCADE ON UPDATE CASCADE,
    CONSTRAINT fk_dlg_movie FOREIGN KEY (movie_id) REFERENCES movies(id) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
