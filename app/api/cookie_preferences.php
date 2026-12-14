<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/auth.php';
require_once __DIR__ . '/../config/cookies.php';

start_session();

$method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));

if ($method === 'GET') {
    json_response([
        'ok' => true,
        'consent' => get_cookie_consent(),
        'preferences' => get_user_pref_cookie(),
        'analytics' => get_user_analytics_cookie(),
    ]);
}

if ($method !== 'POST') {
    json_response(['ok' => false, 'error' => tr('Niedozwolona metoda HTTP.', 'HTTP method not allowed.')], 405);
}

$rawBody = file_get_contents('php://input');
$payload = [];
if (is_string($rawBody) && trim($rawBody) !== '') {
    $decoded = json_decode($rawBody, true);
    if (is_array($decoded)) {
        $payload = $decoded;
    }
}
if ($payload === []) {
    $payload = $_POST;
}

$csrf = isset($payload['csrf_token']) && is_string($payload['csrf_token'])
    ? $payload['csrf_token']
    : (isset($_SERVER['HTTP_X_CSRF_TOKEN']) && is_string($_SERVER['HTTP_X_CSRF_TOKEN']) ? $_SERVER['HTTP_X_CSRF_TOKEN'] : null);

if (!verify_csrf($csrf)) {
    json_response(['ok' => false, 'error' => tr('Sesja wygasła. Odśwież stronę i spróbuj ponownie.', 'Session expired. Refresh the page and try again.')], 403);
}

$action = isset($payload['action']) && is_string($payload['action']) ? trim($payload['action']) : 'save';

if ($action === 'clear') {
    clear_tracking_cookies();
    json_response([
        'ok' => true,
        'message' => tr('Wyczyszczono ciasteczka preferencji i aktywności.', 'Preferences and activity cookies cleared.'),
        'consent' => get_cookie_consent(),
        'preferences' => get_user_pref_cookie(),
        'analytics' => get_user_analytics_cookie(),
    ]);
}

$allowPreferences = !empty($payload['preferences']);
$allowAnalytics = !empty($payload['analytics']);
$consent = save_cookie_consent($allowPreferences, $allowAnalytics);

json_response([
    'ok' => true,
    'message' => tr('Zapisano ustawienia plików cookies.', 'Cookie preferences saved.'),
    'consent' => $consent,
    'preferences' => get_user_pref_cookie(),
    'analytics' => get_user_analytics_cookie(),
]);
