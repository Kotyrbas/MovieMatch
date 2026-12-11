-- MovieMatch — Migracja 011: Customowe profile użytkowników
-- (zdjęcia profilowe, opis/bio, wiek, lokalizacja, odnośniki Facebook / Instagram / Steam / Discord).
-- Bezpieczna do wielokrotnego uruchomienia (idempotentna).

CREATE TABLE IF NOT EXISTS user_profiles (
    user_id INT NOT NULL PRIMARY KEY,
    avatar_path VARCHAR(255) DEFAULT NULL,
    display_name VARCHAR(80) DEFAULT NULL,
    bio TEXT DEFAULT NULL,
    age TINYINT UNSIGNED DEFAULT NULL,
    location VARCHAR(100) DEFAULT NULL,
    favorite_genre VARCHAR(80) DEFAULT NULL,
    facebook_url VARCHAR(255) DEFAULT NULL,
    instagram_url VARCHAR(255) DEFAULT NULL,
    steam_url VARCHAR(255) DEFAULT NULL,
    discord_handle VARCHAR(100) DEFAULT NULL,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT fk_user_profiles_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
