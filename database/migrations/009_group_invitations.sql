-- Migracja 009: Zaproszenia do grup wymagające potwierdzenia przez zapraszanego użytkownika
-- Idempotentna — bezpieczna do uruchomienia wielokrotnie (MariaDB 10.4+ / MySQL 8.0+).
--
-- Uruchomienie:
--   mariadb -u moviematch_user -p moviematch < database/migrations/009_group_invitations.sql

CREATE TABLE IF NOT EXISTS group_invitations (
    id INT AUTO_INCREMENT PRIMARY KEY,
    group_id INT NOT NULL,
    invited_user_id INT NOT NULL,
    invited_by_user_id INT NOT NULL,
    status ENUM('pending', 'accepted', 'declined') NOT NULL DEFAULT 'pending',
    responded_at TIMESTAMP NULL DEFAULT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX idx_gi_invited_status (invited_user_id, status, created_at),
    INDEX idx_gi_group_status (group_id, status, created_at),
    CONSTRAINT fk_gi_group FOREIGN KEY (group_id) REFERENCES watch_groups(id) ON DELETE CASCADE ON UPDATE CASCADE,
    CONSTRAINT fk_gi_invited_user FOREIGN KEY (invited_user_id) REFERENCES users(id) ON DELETE CASCADE ON UPDATE CASCADE,
    CONSTRAINT fk_gi_invited_by FOREIGN KEY (invited_by_user_id) REFERENCES users(id) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
