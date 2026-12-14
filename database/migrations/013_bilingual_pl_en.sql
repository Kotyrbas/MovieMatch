-- MovieMatch — Migracja 013: Ujednolicenie języka i dwujęzyczne dane filmów oraz gatunków (PL + EN)
-- Dodaje kolumny *_en i *_pl do tabel `genres` oraz `movies` + indeksy pod wyszukiwanie w obu językach.
-- Zachowuje kanoniczne kolumny `movies.title`, `movies.overview` i `genres.name` (EN) dla pełnej
-- zgodności wstecznej z aplikacją PHP i mikroserwisem ML.
-- Bezpieczna do wielokrotnego uruchomienia (idempotentna, MariaDB 10.4+).

USE moviematch;

-- 1. Gatunki / kategorie (genres)
ALTER TABLE genres
    ADD COLUMN IF NOT EXISTS name_en VARCHAR(100) DEFAULT NULL AFTER name,
    ADD COLUMN IF NOT EXISTS name_pl VARCHAR(100) DEFAULT NULL AFTER name_en;

UPDATE genres
SET name_en = name
WHERE name_en IS NULL OR name_en = '';

-- 2. Filmy (movies): tytuły i opisy w dwóch wersjach językowych (EN + PL)
ALTER TABLE movies
    ADD COLUMN IF NOT EXISTS title_en VARCHAR(255) DEFAULT NULL AFTER title,
    ADD COLUMN IF NOT EXISTS title_pl VARCHAR(255) DEFAULT NULL AFTER title_en,
    ADD COLUMN IF NOT EXISTS overview_en TEXT DEFAULT NULL AFTER overview,
    ADD COLUMN IF NOT EXISTS overview_pl TEXT DEFAULT NULL AFTER overview_en,
    ADD COLUMN IF NOT EXISTS i18n_synced_at DATETIME DEFAULT NULL AFTER genre_ids;

-- Indeksy do szybkiego wyszukiwania po polskim i angielskim tytule
ALTER TABLE movies
    ADD INDEX IF NOT EXISTS idx_movies_title_en (title_en),
    ADD INDEX IF NOT EXISTS idx_movies_title_pl (title_pl),
    ADD INDEX IF NOT EXISTS idx_movies_i18n_synced (i18n_synced_at);

-- Wstępne uzupełnienie wersji EN z istniejących kolumn przed pełną synchronizacją z TMDB
UPDATE movies
SET title_en = title
WHERE title_en IS NULL OR title_en = '';

UPDATE movies
SET overview_en = overview
WHERE (overview_en IS NULL OR overview_en = '')
  AND overview IS NOT NULL
  AND overview <> '';
