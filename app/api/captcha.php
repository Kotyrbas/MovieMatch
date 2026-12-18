<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/bot_protection.php';

start_session();

$context = isset($_GET['ctx']) && is_string($_GET['ctx'])
    ? normalize_captcha_context($_GET['ctx'])
    : 'login';

$code = generate_local_captcha($context);
$rendered = render_local_captcha_image($code);

header('Content-Type: ' . $rendered['content_type']);
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');
header('X-Content-Type-Options: nosniff');

echo $rendered['body'];
