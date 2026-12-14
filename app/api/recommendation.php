<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../config/auth.php';
require_once __DIR__ . '/../config/movies_repository.php';
require_once __DIR__ . '/../config/watchlist_repository.php';
require_once __DIR__ . '/../config/ml_client.php';

start_session();

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    json_response(['ok' => false, 'error' => tr('Metoda niedozwolona. Użyj żądania GET.', 'Method not allowed. Use a GET request.')], 405);
}

$user = require_login('index.php', true, tr('Zaloguj się, aby pobierać indywidualne rekomendacje.', 'Log in to fetch personalized recommendations.'));

$rawLimit = isset($_GET['limit']) && is_string($_GET['limit']) ? trim($_GET['limit']) : '48';
$limit = ctype_digit($rawLimit) ? max(1, min(50, (int) $rawLimit)) : 48;

try {
    $pdo = get_db();
    $recommendations = fetch_recommendations_for_user($pdo, $user['id'], $limit);
    $recommendations = attach_watchlist_flags($pdo, $user['id'], $recommendations);
    $rejectedCount = count_rejected_movies_for_user($pdo, $user['id']);

    json_response([
        'ok' => true,
        'recommendations' => $recommendations,
        'recommendation' => $recommendations[0] ?? null,
        'rejected_count' => $rejectedCount,
    ]);
} catch (PDOException $exception) {
    error_log('MovieMatch api/recommendation.php DB error: ' . $exception->getMessage());
    json_response([
        'ok' => false,
        'error' => tr('Nie udało się pobrać propozycji. Spróbuj ponownie.', 'Failed to fetch recommendations. Please try again.'),
    ], 500);
}
