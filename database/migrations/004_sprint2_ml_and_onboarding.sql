-- Migracja 004 (Sprint 2): Ankieta startowa (onboarding), licznik ocen, odrzucone propozycje i wektory ML
-- Idempotentna — bezpieczna do uruchomienia zarówno na nowej bazie, jak i na bazie z istniejącymi tabelami onboardingowymi.
--
-- Uruchomienie:
--   mariadb moviematch < database/migrations/004_sprint2_ml_and_onboarding.sql

-- 1. Licznik ocenionych filmów na koncie użytkownika + triggery utrzymujące spójność
ALTER TABLE users
    ADD COLUMN IF NOT EXISTS rated_movies_count INT UNSIGNED NOT NULL DEFAULT 0 AFTER is_active;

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

-- Przeliczenie licznika dla ocen istniejących przed utworzeniem triggerów
UPDATE users u
SET rated_movies_count = (
    SELECT COUNT(*) FROM ratings r WHERE r.user_id = u.id
);

-- 2. Status początkowej ankiety użytkownika (FR-01 / SCRUM-19)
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

-- 3. Ulubione gatunki wybrane w ankiecie startowej (FR-01 / SCRUM-19)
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

-- 4. Odpowiedzi na przykładowe filmy w ankiecie startowej (seen + liked)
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

-- 5. Odrzucone indywidualne rekomendacje (FR-11 / SCRUM-15)
CREATE TABLE IF NOT EXISTS user_rejected_movies (
    user_id INT NOT NULL,
    movie_id INT NOT NULL,
    rejected_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (user_id, movie_id),
    INDEX idx_urm_movie (movie_id),
    CONSTRAINT fk_urm_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE ON UPDATE CASCADE,
    CONSTRAINT fk_urm_movie FOREIGN KEY (movie_id) REFERENCES movies(id) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 6. Zapisany wektor preferencji użytkownika (NFR Algorytm ML)
CREATE TABLE IF NOT EXISTS user_vectors (
    user_id INT NOT NULL PRIMARY KEY,
    vector MEDIUMBLOB NOT NULL,
    vector_dim SMALLINT UNSIGNED NOT NULL DEFAULT 403,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT fk_uv_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
