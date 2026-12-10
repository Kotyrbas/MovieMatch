-- Migracja 006: Weryfikacja adresu e-mail (kod XXXX-XXXX), przywracanie hasła
-- oraz treść recenzji użytkownika w tabeli ratings ("Moje recenzje").
-- Idempotentna — bezpieczna do uruchomienia zarówno na nowej, jak i istniejącej bazie.
--
-- UWAGA: Wszystkie istniejące (stare) konta otrzymają email_verified_at = NULL,
-- dzięki czemu dostęp do aplikacji zostanie odcięty do momentu weryfikacji e-maila.
--
-- Uruchomienie:
--   mariadb moviematch < database/migrations/006_email_verification_reset_reviews.sql

-- 1. Kolumny weryfikacji adresu e-mail w tabeli users
ALTER TABLE users
    ADD COLUMN IF NOT EXISTS email_verified_at DATETIME DEFAULT NULL AFTER is_active,
    ADD COLUMN IF NOT EXISTS email_verification_code_hash VARCHAR(255) DEFAULT NULL AFTER email_verified_at,
    ADD COLUMN IF NOT EXISTS email_verification_expires_at DATETIME DEFAULT NULL AFTER email_verification_code_hash,
    ADD COLUMN IF NOT EXISTS email_verification_sent_at DATETIME DEFAULT NULL AFTER email_verification_expires_at;

-- 2. Tokeny i kody przywracania hasła
CREATE TABLE IF NOT EXISTS password_reset_tokens (
    id INT AUTO_INCREMENT PRIMARY KEY,
    user_id INT NOT NULL,
    token_hash CHAR(64) NOT NULL,
    code_hash VARCHAR(255) DEFAULT NULL,
    expires_at DATETIME NOT NULL,
    used_at DATETIME DEFAULT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_prt_token_hash (token_hash),
    INDEX idx_prt_user_created (user_id, created_at),
    INDEX idx_prt_expires (expires_at),
    CONSTRAINT fk_prt_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 3. Tekstowa treść recenzji powiązana z oceną w tabeli ratings
ALTER TABLE ratings
    ADD COLUMN IF NOT EXISTS review_text TEXT DEFAULT NULL AFTER rating;
