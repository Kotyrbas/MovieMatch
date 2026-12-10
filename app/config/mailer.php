<?php
declare(strict_types=1);

require_once __DIR__ . '/db.php';

/**
 * Sprawdza, czy włączony jest lokalny podgląd kodów (tylko do celów deweloperskich w .env).
 */
function is_mail_dev_preview_enabled(): bool
{
    $val = strtolower(trim(env_value('MAIL_DEV_PREVIEW', '0')));
    return in_array($val, ['1', 'true', 'yes', 'on'], true);
}

/**
 * Określa aktywny sterownik poczty: smtp | mail | log.
 */
function resolve_mail_driver(): string
{
    $configured = strtolower(trim(env_value('MAIL_DRIVER', '')));
    if (in_array($configured, ['smtp', 'mail', 'log'], true)) {
        return $configured;
    }

    if (trim(env_value('SMTP_HOST', '')) !== '') {
        return 'smtp';
    }

    return 'log';
}

/**
 * Zapisuje wiadomość do lokalnej skrzynki wyjściowej (logs/mail_outbox.log poza katalogiem app/)
 * oraz opcjonalnie podgląd HTML do logs/mail_preview_latest.html.
 */
function log_outgoing_email(string $to, string $subject, string $plainBody, ?string $htmlBody = null): bool
{
    $logsDir = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'logs';
    if (!is_dir($logsDir)) {
        @mkdir($logsDir, 0750, true);
    }

    $logFile = $logsDir . DIRECTORY_SEPARATOR . 'mail_outbox.log';
    $entry = sprintf(
        "========================================\nDate: %s\nTo: %s\nSubject: %s\nFormat: %s\n----------------------------------------\n%s\n\n",
        date('Y-m-d H:i:s'),
        $to,
        $subject,
        $htmlBody !== null ? 'multipart/alternative (text + html)' : 'text/plain',
        $plainBody
    );

    $written = @file_put_contents($logFile, $entry, FILE_APPEND | LOCK_EX);

    if ($htmlBody !== null) {
        $previewHtml = $htmlBody;
        $logoPath = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'assets' . DIRECTORY_SEPARATOR . 'email-logo.png';
        if (is_file($logoPath)) {
            $logoRaw = @file_get_contents($logoPath);
            if (is_string($logoRaw)) {
                $previewHtml = str_replace(
                    'cid:moviematch-logo',
                    'data:image/png;base64,' . base64_encode($logoRaw),
                    $previewHtml
                );
            }
        }
        @file_put_contents($logsDir . DIRECTORY_SEPARATOR . 'mail_preview_latest.html', $previewHtml, LOCK_EX);
    }

    if ($written === false) {
        error_log("MovieMatch mail log fallback -> To: {$to} | Subject: {$subject}");
        return false;
    }

    return true;
}

/**
 * Koduje nagłówek UTF-8 zgodnie z RFC 2047 (Base64).
 */
function encode_mime_header_utf8(string $value): string
{
    $clean = str_replace(["\r", "\n"], '', $value);
    return '=?UTF-8?B?' . base64_encode($clean) . '?=';
}

/**
 * Buduje kompletną strukturę MIME (nagłówki Content-Type + ciało) dla wiadomości plain-text
 * albo HTML + plain-text + opcjonalne załączniki inline (CID).
 *
 * @param list<array{cid: string, filename: string, mime: string, data: string}> $inlineAttachments
 * @return array{content_headers: list<string>, body: string}
 */
function build_mime_message_parts(string $plainBody, ?string $htmlBody = null, array $inlineAttachments = []): array
{
    $normalizedPlain = str_replace(["\r\n", "\r"], "\n", $plainBody);
    $crlfPlain = str_replace("\n", "\r\n", $normalizedPlain);

    if ($htmlBody === null || trim($htmlBody) === '') {
        return [
            'content_headers' => [
                'Content-Type: text/plain; charset=UTF-8',
                'Content-Transfer-Encoding: base64',
            ],
            'body' => chunk_split(base64_encode($crlfPlain), 76, "\r\n"),
        ];
    }

    $normalizedHtml = str_replace(["\r\n", "\r"], "\n", $htmlBody);
    $crlfHtml = str_replace("\n", "\r\n", $normalizedHtml);

    $altBoundary = 'mm_alt_' . bin2hex(random_bytes(12));
    $altParts = [
        '--' . $altBoundary,
        'Content-Type: text/plain; charset=UTF-8',
        'Content-Transfer-Encoding: base64',
        '',
        rtrim(chunk_split(base64_encode($crlfPlain), 76, "\r\n")),
        '--' . $altBoundary,
        'Content-Type: text/html; charset=UTF-8',
        'Content-Transfer-Encoding: base64',
        '',
        rtrim(chunk_split(base64_encode($crlfHtml), 76, "\r\n")),
        '--' . $altBoundary . '--',
    ];
    $altBody = implode("\r\n", $altParts) . "\r\n";

    if ($inlineAttachments === []) {
        return [
            'content_headers' => [
                'Content-Type: multipart/alternative; boundary="' . $altBoundary . '"',
            ],
            'body' => $altBody,
        ];
    }

    $relBoundary = 'mm_rel_' . bin2hex(random_bytes(12));
    $relParts = [
        '--' . $relBoundary,
        'Content-Type: multipart/alternative; boundary="' . $altBoundary . '"',
        '',
        rtrim($altBody, "\r\n"),
    ];

    foreach ($inlineAttachments as $attachment) {
        $cid = preg_replace('/[^a-zA-Z0-9._@-]/', '', (string) ($attachment['cid'] ?? '')) ?: 'inline-asset';
        $filename = preg_replace('/[^a-zA-Z0-9._-]/', '', (string) ($attachment['filename'] ?? 'asset.png')) ?: 'asset.png';
        $mime = preg_replace('/[^a-zA-Z0-9\/.+-]/', '', (string) ($attachment['mime'] ?? 'application/octet-stream')) ?: 'application/octet-stream';
        $data = (string) ($attachment['data'] ?? '');
        if ($data === '') {
            continue;
        }

        $relParts[] = '--' . $relBoundary;
        $relParts[] = 'Content-Type: ' . $mime . '; name="' . $filename . '"';
        $relParts[] = 'Content-Transfer-Encoding: base64';
        $relParts[] = 'Content-ID: <' . $cid . '>';
        $relParts[] = 'Content-Disposition: inline; filename="' . $filename . '"';
        $relParts[] = '';
        $relParts[] = rtrim(chunk_split(base64_encode($data), 76, "\r\n"));
    }

    $relParts[] = '--' . $relBoundary . '--';

    return [
        'content_headers' => [
            'Content-Type: multipart/related; boundary="' . $relBoundary . '"',
        ],
        'body' => implode("\r\n", $relParts) . "\r\n",
    ];
}

/**
 * Czyta pełną odpowiedź SMTP (obsługuje odpowiedzi wieloliniowe np. 250-...).
 *
 * @param resource $socket
 */
function smtp_read_response($socket): string
{
    $response = '';
    while (($line = fgets($socket, 515)) !== false) {
        $response .= $line;
        if (strlen($line) >= 4 && $line[3] === ' ') {
            break;
        }
    }
    return $response;
}

/**
 * Wysyła komendę SMTP i weryfikuje oczekiwany kod statusu (np. 250, 235, 354).
 *
 * @param resource $socket
 * @param list<int> $expectedCodes
 */
function smtp_send_command($socket, string $command, array $expectedCodes): bool
{
    if (fwrite($socket, $command . "\r\n") === false) {
        return false;
    }
    $response = smtp_read_response($socket);
    $code = (int) substr(trim($response), 0, 3);
    if (!in_array($code, $expectedCodes, true)) {
        error_log('MovieMatch SMTP unexpected response: ' . trim($response));
        return false;
    }
    return true;
}

/**
 * Wysyła wiadomość przez SMTP (TLS/STARTTLS, SSL, AUTH LOGIN, MIME HTML + inline CID).
 *
 * @param list<array{cid: string, filename: string, mime: string, data: string}> $inlineAttachments
 */
function send_email_via_smtp(
    string $to,
    string $subject,
    string $plainBody,
    string $fromAddress,
    string $fromName,
    ?string $htmlBody = null,
    array $inlineAttachments = []
): bool {
    $host = trim(env_value('SMTP_HOST', ''));
    $port = (int) env_value('SMTP_PORT', '587');
    $encryption = strtolower(trim(env_value('SMTP_ENCRYPTION', 'tls')));
    $user = env_value('SMTP_USER', '');
    $pass = env_value('SMTP_PASSWORD', '');

    if ($host === '' || $port <= 0) {
        return false;
    }

    $remote = ($encryption === 'ssl' ? 'ssl://' : 'tcp://') . $host . ':' . $port;
    $errno = 0;
    $errstr = '';
    $socket = @stream_socket_client($remote, $errno, $errstr, 5);
    if (!is_resource($socket)) {
        error_log("MovieMatch SMTP connect failed ({$remote}): {$errno} {$errstr}");
        return false;
    }

    stream_set_timeout($socket, 6);

    try {
        $greeting = smtp_read_response($socket);
        if ((int) substr(trim($greeting), 0, 3) !== 220) {
            error_log('MovieMatch SMTP bad greeting: ' . trim($greeting));
            return false;
        }

        $ehloHost = preg_replace('/[^a-zA-Z0-9.-]/', '', (string) ($_SERVER['SERVER_NAME'] ?? 'localhost')) ?: 'localhost';
        if (!smtp_send_command($socket, 'EHLO ' . $ehloHost, [250])) {
            return false;
        }

        if ($encryption === 'tls') {
            if (!smtp_send_command($socket, 'STARTTLS', [220])) {
                return false;
            }
            $cryptoOk = @stream_socket_enable_crypto($socket, true, STREAM_CRYPTO_METHOD_TLS_CLIENT);
            if ($cryptoOk !== true) {
                error_log('MovieMatch SMTP STARTTLS handshake failed.');
                return false;
            }
            if (!smtp_send_command($socket, 'EHLO ' . $ehloHost, [250])) {
                return false;
            }
        }

        if ($user !== '') {
            if (!smtp_send_command($socket, 'AUTH LOGIN', [334])) {
                return false;
            }
            if (!smtp_send_command($socket, base64_encode($user), [334])) {
                return false;
            }
            if (!smtp_send_command($socket, base64_encode($pass), [235])) {
                return false;
            }
        }

        $safeFrom = str_replace(["\r", "\n", '<', '>'], '', $fromAddress);
        $safeTo = str_replace(["\r", "\n", '<', '>'], '', $to);

        if (!smtp_send_command($socket, 'MAIL FROM:<' . $safeFrom . '>', [250])) {
            return false;
        }
        if (!smtp_send_command($socket, 'RCPT TO:<' . $safeTo . '>', [250, 251])) {
            return false;
        }
        if (!smtp_send_command($socket, 'DATA', [354])) {
            return false;
        }

        $mime = build_mime_message_parts($plainBody, $htmlBody, $inlineAttachments);
        $fromDomain = str_contains($safeFrom, '@') ? substr(strrchr($safeFrom, '@'), 1) : 'moviematch.pl';
        $messageId = '<' . bin2hex(random_bytes(16)) . '@' . $fromDomain . '>';

        $headers = array_merge(
            [
                'Date: ' . date(DATE_RFC2822),
                'Message-ID: ' . $messageId,
                'From: ' . encode_mime_header_utf8($fromName) . ' <' . $safeFrom . '>',
                'To: <' . $safeTo . '>',
                'Subject: ' . encode_mime_header_utf8($subject),
                'MIME-Version: 1.0',
            ],
            $mime['content_headers']
        );

        // Dot-stuffing zgodnie z RFC 5321
        $stuffedBody = preg_replace('/^\./m', '..', $mime['body']) ?? $mime['body'];
        $rawData = implode("\r\n", $headers) . "\r\n\r\n" . rtrim($stuffedBody, "\r\n") . "\r\n.";

        if (!smtp_send_command($socket, $rawData, [250])) {
            return false;
        }

        @smtp_send_command($socket, 'QUIT', [221]);
        return true;
    } finally {
        fclose($socket);
    }
}

/**
 * Wysyła wiadomość e-mail zgodnie z konfiguracją .env (smtp / mail / log).
 * Obsługuje zarówno zwykły tekst, jak i elegancki szablon HTML + inline CID logo.
 *
 * @param list<array{cid: string, filename: string, mime: string, data: string}> $inlineAttachments
 * @return array{ok: bool, driver: string, logged_fallback: bool}
 */
function send_app_email(
    string $to,
    string $subject,
    string $plainBody,
    ?string $htmlBody = null,
    array $inlineAttachments = []
): array {
    $cleanTo = trim(str_replace(["\r", "\n"], '', $to));
    $fromAddress = trim(env_value('MAIL_FROM_ADDRESS', 'no-reply@moviematch.local'));
    $fromName = trim(env_value('MAIL_FROM_NAME', 'MovieMatch'));
    $driver = resolve_mail_driver();

    if ($driver === 'smtp') {
        $sent = send_email_via_smtp($cleanTo, $subject, $plainBody, $fromAddress, $fromName, $htmlBody, $inlineAttachments);
        if ($sent) {
            return ['ok' => true, 'driver' => 'smtp', 'logged_fallback' => false];
        }
        log_outgoing_email($cleanTo, $subject, $plainBody, $htmlBody);
        return ['ok' => false, 'driver' => 'smtp', 'logged_fallback' => true];
    }

    if ($driver === 'mail' && function_exists('mail')) {
        $mime = build_mime_message_parts($plainBody, $htmlBody, $inlineAttachments);
        $headers = array_merge(
            [
                'From: ' . encode_mime_header_utf8($fromName) . ' <' . $fromAddress . '>',
                'MIME-Version: 1.0',
            ],
            $mime['content_headers']
        );
        $sent = @mail($cleanTo, encode_mime_header_utf8($subject), $mime['body'], implode("\r\n", $headers));
        if ($sent) {
            return ['ok' => true, 'driver' => 'mail', 'logged_fallback' => false];
        }
        log_outgoing_email($cleanTo, $subject, $plainBody, $htmlBody);
        return ['ok' => false, 'driver' => 'mail', 'logged_fallback' => true];
    }

    log_outgoing_email($cleanTo, $subject, $plainBody, $htmlBody);
    return ['ok' => true, 'driver' => 'log', 'logged_fallback' => false];
}
