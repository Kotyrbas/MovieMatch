-- Migracja 007 (Sprint 3): Znajomi (FR-05), Grupy stałe i lobby tymczasowe (FR-06, FR-07),
-- dobieranie grupowe (FR-10) oraz zarządzanie grupą z prośbami o dodanie użytkownika (FR-13).
-- Idempotentna — bezpieczna do uruchomienia zarówno na nowej, jak i istniejącej bazie.
--
-- Uruchomienie:
--   mariadb moviematch < database/migrations/007_friends_groups_lobby.sql

-- 1. Relacje znajomości (FR-05)
-- Znormalizowana para (user_low_id < user_high_id) gwarantuje brak duplikatów w obu kierunkach.
CREATE TABLE IF NOT EXISTS friendships (
    id INT AUTO_INCREMENT PRIMARY KEY,
    user_low_id INT NOT NULL,
    user_high_id INT NOT NULL,
    requester_id INT NOT NULL,
    addressee_id INT NOT NULL,
    status ENUM('pending', 'accepted') NOT NULL DEFAULT 'pending',
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_friendships_pair (user_low_id, user_high_id),
    INDEX idx_friendships_requester (requester_id, status),
    INDEX idx_friendships_addressee (addressee_id, status),
    INDEX idx_friendships_low (user_low_id, status),
    INDEX idx_friendships_high (user_high_id, status),
    CONSTRAINT fk_friendships_low FOREIGN KEY (user_low_id) REFERENCES users(id) ON DELETE CASCADE ON UPDATE CASCADE,
    CONSTRAINT fk_friendships_high FOREIGN KEY (user_high_id) REFERENCES users(id) ON DELETE CASCADE ON UPDATE CASCADE,
    CONSTRAINT fk_friendships_requester FOREIGN KEY (requester_id) REFERENCES users(id) ON DELETE CASCADE ON UPDATE CASCADE,
    CONSTRAINT fk_friendships_addressee FOREIGN KEY (addressee_id) REFERENCES users(id) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 2. Grupy stałe i lobby tymczasowe (FR-06, FR-07, FR-10, FR-13)
CREATE TABLE IF NOT EXISTS watch_groups (
    id INT AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(80) NOT NULL,
    invite_code VARCHAR(16) NOT NULL,
    is_temporary TINYINT(1) NOT NULL DEFAULT 0,
    created_by INT DEFAULT NULL,
    current_movie_id INT DEFAULT NULL,
    current_match_percent TINYINT UNSIGNED DEFAULT NULL,
    current_match_reason VARCHAR(255) DEFAULT NULL,
    current_movie_picked_by INT DEFAULT NULL,
    current_movie_updated_at TIMESTAMP NULL DEFAULT NULL,
    state_version INT UNSIGNED NOT NULL DEFAULT 1,
    last_activity_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_watch_groups_invite_code (invite_code),
    INDEX idx_watch_groups_activity (is_temporary, last_activity_at),
    INDEX idx_watch_groups_creator (created_by),
    CONSTRAINT fk_wg_creator FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL ON UPDATE CASCADE,
    CONSTRAINT fk_wg_current_movie FOREIGN KEY (current_movie_id) REFERENCES movies(id) ON DELETE SET NULL ON UPDATE CASCADE,
    CONSTRAINT fk_wg_picked_by FOREIGN KEY (current_movie_picked_by) REFERENCES users(id) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Uzupełnienie kolumn i indeksów, jeśli tabela watch_groups istniała już wcześniej ze starszej wersji schematu
ALTER TABLE watch_groups
    ADD COLUMN IF NOT EXISTS invite_code VARCHAR(16) DEFAULT NULL,
    ADD COLUMN IF NOT EXISTS is_temporary TINYINT(1) NOT NULL DEFAULT 0,
    ADD COLUMN IF NOT EXISTS created_by INT DEFAULT NULL,
    ADD COLUMN IF NOT EXISTS current_movie_id INT DEFAULT NULL,
    ADD COLUMN IF NOT EXISTS current_match_percent TINYINT UNSIGNED DEFAULT NULL,
    ADD COLUMN IF NOT EXISTS current_match_reason VARCHAR(255) DEFAULT NULL,
    ADD COLUMN IF NOT EXISTS current_movie_picked_by INT DEFAULT NULL,
    ADD COLUMN IF NOT EXISTS current_movie_updated_at TIMESTAMP NULL DEFAULT NULL,
    ADD COLUMN IF NOT EXISTS state_version INT UNSIGNED NOT NULL DEFAULT 1,
    ADD COLUMN IF NOT EXISTS last_activity_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP;

UPDATE watch_groups
SET invite_code = UPPER(CONCAT('G', LPAD(HEX(id), 7, '0')))
WHERE invite_code IS NULL OR invite_code = '';

ALTER TABLE watch_groups
    MODIFY COLUMN invite_code VARCHAR(16) NOT NULL,
    ADD UNIQUE INDEX IF NOT EXISTS uq_watch_groups_invite_code (invite_code),
    ADD INDEX IF NOT EXISTS idx_watch_groups_activity (is_temporary, last_activity_at),
    ADD INDEX IF NOT EXISTS idx_watch_groups_creator (created_by);

-- 3. Członkowie grupy i rola administratora (FR-07, FR-13)
CREATE TABLE IF NOT EXISTS group_members (
    group_id INT NOT NULL,
    user_id INT NOT NULL,
    role ENUM('admin', 'member') NOT NULL DEFAULT 'member',
    joined_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (group_id, user_id),
    INDEX idx_gm_user (user_id, group_id),
    CONSTRAINT fk_gm_group FOREIGN KEY (group_id) REFERENCES watch_groups(id) ON DELETE CASCADE ON UPDATE CASCADE,
    CONSTRAINT fk_gm_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE group_members
    ADD COLUMN IF NOT EXISTS role ENUM('admin', 'member') NOT NULL DEFAULT 'member',
    ADD COLUMN IF NOT EXISTS joined_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    ADD INDEX IF NOT EXISTS idx_gm_user (user_id, group_id);

-- 4. Prośby członków grupy (niebędących administratorami) o dodanie innego użytkownika
CREATE TABLE IF NOT EXISTS group_member_requests (
    id INT AUTO_INCREMENT PRIMARY KEY,
    group_id INT NOT NULL,
    requested_by_user_id INT NOT NULL,
    target_user_id INT NOT NULL,
    status ENUM('pending', 'approved', 'rejected') NOT NULL DEFAULT 'pending',
    reviewed_by_user_id INT DEFAULT NULL,
    reviewed_at TIMESTAMP NULL DEFAULT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX idx_gmr_group_status (group_id, status, created_at),
    INDEX idx_gmr_target (group_id, target_user_id, status),
    INDEX idx_gmr_requester (requested_by_user_id, status),
    CONSTRAINT fk_gmr_group FOREIGN KEY (group_id) REFERENCES watch_groups(id) ON DELETE CASCADE ON UPDATE CASCADE,
    CONSTRAINT fk_gmr_requester FOREIGN KEY (requested_by_user_id) REFERENCES users(id) ON DELETE CASCADE ON UPDATE CASCADE,
    CONSTRAINT fk_gmr_target FOREIGN KEY (target_user_id) REFERENCES users(id) ON DELETE CASCADE ON UPDATE CASCADE,
    CONSTRAINT fk_gmr_reviewer FOREIGN KEY (reviewed_by_user_id) REFERENCES users(id) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 5. Filmy odrzucone / pominięte w ramach dobierania grupowego w danej grupie/lobby (FR-10)
CREATE TABLE IF NOT EXISTS group_rejected_movies (
    group_id INT NOT NULL,
    movie_id INT NOT NULL,
    rejected_by_user_id INT DEFAULT NULL,
    rejected_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (group_id, movie_id),
    INDEX idx_grm_movie (movie_id),
    CONSTRAINT fk_grm_group FOREIGN KEY (group_id) REFERENCES watch_groups(id) ON DELETE CASCADE ON UPDATE CASCADE,
    CONSTRAINT fk_grm_movie FOREIGN KEY (movie_id) REFERENCES movies(id) ON DELETE CASCADE ON UPDATE CASCADE,
    CONSTRAINT fk_grm_user FOREIGN KEY (rejected_by_user_id) REFERENCES users(id) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
