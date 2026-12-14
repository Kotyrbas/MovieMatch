<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/auth.php';

start_session();

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$rawLang = null;
$rawReturnUrl = null;

if ($method === 'POST') {
    $payload = $_POST;
    $contentType = strtolower((string) ($_SERVER['CONTENT_TYPE'] ?? ''));
    if (str_contains($contentType, 'application/json')) {
        $rawBody = file_get_contents('php://input');
        $decoded = is_string($rawBody) ? json_decode($rawBody, true) : null;
        if (is_array($decoded)) {
            $payload = $decoded;
        }
    }
    $rawLang = $payload['lang'] ?? null;
    $rawReturnUrl = isset($payload['return_url']) && is_string($payload['return_url']) ? $payload['return_url'] : null;
} else {
    $rawLang = $_GET['lang'] ?? null;
    $rawReturnUrl = isset($_GET['return_url']) && is_string($_GET['return_url']) ? $_GET['return_url'] : null;
}

$normalized = normalize_lang($rawLang);
if ($normalized === null) {
    if (wants_json()) {
        json_response(['ok' => false, 'error' => 'Invalid language code. Use pl or en.'], 400);
    }
    header('Location: ../index.php');
    exit;
}

set_current_lang($normalized);

if (wants_json()) {
    json_response([
        'ok' => true,
        'lang' => $normalized,
    ]);
}

$safeReturn = safe_redirect_target($rawReturnUrl, 'index.php');
$redirectHref = str_starts_with($safeReturn, '../') ? $safeReturn : '../' . ltrim($safeReturn, '/');
header('Location: ' . $redirectHref);
exit;
