-- Migracja 014: Poprawki bezpieczeństwa i spójności schematu (M-5, H-4, M-18.4)
-- Wymaga MariaDB 10.6+ (InnoDB, utf8mb4_unicode_ci).
-- Idempotentna — bezpieczna do wielokrotnego uruchomienia na istniejącej i nowej bazie.
--
-- Uruchomienie:
--   mariadb -u moviematch_user -p moviematch < database/migrations/014_security_and_consistency_fixes.sql

-- 1. Wersjonowanie sesji użytkownika (M-5): pozwala unieważnić wszystkie stare sesje po resecie/zmianie hasła
ALTER TABLE users
    ADD COLUMN IF NOT EXISTS session_version INT UNSIGNED NOT NULL DEFAULT 1 AFTER password_hash;

-- 2. Bezpieczne usuwanie konta założyciela grupy (H-4):
--    usunięcie użytkownika ustawia watch_groups.created_by = NULL zamiast kaskadowo usuwać całą grupę
ALTER TABLE watch_groups
    DROP FOREIGN KEY IF EXISTS fk_wg_creator;

ALTER TABLE watch_groups
    MODIFY COLUMN created_by INT DEFAULT NULL,
    ADD INDEX IF NOT EXISTS idx_watch_groups_creator (created_by);

UPDATE watch_groups wg
LEFT JOIN users u ON u.id = wg.created_by
SET wg.created_by = NULL
WHERE wg.created_by IS NOT NULL AND u.id IS NULL;

ALTER TABLE watch_groups
    ADD CONSTRAINT fk_wg_creator FOREIGN KEY (created_by)
        REFERENCES users(id) ON DELETE SET NULL ON UPDATE CASCADE;

-- 3. Indeks na movies.runtime (spójność z schema.sql i migracją 003)
CREATE INDEX IF NOT EXISTS idx_runtime ON movies (runtime);

-- 4. Przeliczenie licznika ocenionych filmów użytkowników (spójność z tabelą ratings)
UPDATE users u
SET rated_movies_count = (
    SELECT COUNT(*) FROM ratings r WHERE r.user_id = u.id
);
