<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../config/auth.php';
require_once __DIR__ . '/../config/movies_repository.php';
require_once __DIR__ . '/../config/ml_client.php';

start_session();

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    json_response(['ok' => false, 'error' => 'Metoda niedozwolona. Użyj żądania GET.'], 405);
}

$user = require_login('index.php', true, 'Zaloguj się, aby pobierać indywidualne rekomendacje.');

try {
    $pdo = get_db();
    $recommendation = fetch_next_recommendation_for_user($pdo, $user['id']);

    json_response([
        'ok' => true,
        'recommendation' => $recommendation,
    ]);
} catch (PDOException $exception) {
    error_log('MovieMatch api/recommendation.php DB error: ' . $exception->getMessage());
    json_response([
        'ok' => false,
        'error' => 'Nie udało się pobrać propozycji. Spróbuj ponownie.',
    ], 500);
}
