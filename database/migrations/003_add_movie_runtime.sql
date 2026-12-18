-- Migracja 003: Dodanie czasu trwania filmu (runtime w minutach) do tabeli movies
-- Uruchomienie:
--   mysql -u moviematch_user -p moviematch < database/migrations/003_add_movie_runtime.sql

ALTER TABLE movies
    ADD COLUMN IF NOT EXISTS runtime SMALLINT UNSIGNED NULL AFTER release_year;

CREATE INDEX IF NOT EXISTS idx_runtime ON movies (runtime);
