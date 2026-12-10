-- Migracja 010: Rozszerzona skala odpowiedzi w ankiecie początkowej (reaction_score: -2..+2)
-- oraz lista 5 proponowanych filmów jednocześnie w pokojach grupowych (watch_groups.current_movies_json).
-- Idempotentna — bezpieczna do uruchomienia wielokrotnie (MariaDB 10.4+).
--
-- Uruchomienie:
--   mariadb -u moviematch_user -p moviematch < database/migrations/010_survey_scale_and_group_list.sql

-- 1. Skala opinii o filmach w ankiecie początkowej:
--    2  = Bardzo mi się podobał (seen=1, liked=1)
--    1  = Podobał mi się        (seen=1, liked=1)
--   -1  = Nie podobał mi się    (seen=1, liked=0)
--   -2  = Bardzo mi się nie podobał (seen=1, liked=0)
--    0 / NULL = Nie oglądałem / nie mam zdania (seen=0, liked=NULL)
ALTER TABLE user_onboarding_movie_responses
    ADD COLUMN IF NOT EXISTS reaction_score TINYINT DEFAULT NULL AFTER liked;

-- 2. Lista aktualnie proponowanych filmów w grupie/lobby (do 5 filmów w formacie JSON)
ALTER TABLE watch_groups
    ADD COLUMN IF NOT EXISTS current_movies_json LONGTEXT DEFAULT NULL AFTER current_match_reason;
