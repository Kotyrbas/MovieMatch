-- MovieMatch — Migracja 005: tabela dostawców streamingowych (watch providers)
-- Źródło danych: TMDB API GET /3/movie/{movie_id}/watch/providers
-- Region: PL (Polska). Wypełniać skryptem scripts/seed_watch_providers.php.
--
-- Uruchomienie:
--   mariadb -u moviematch_user -p moviematch < database/migrations/005_watch_providers.sql

USE moviematch;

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
