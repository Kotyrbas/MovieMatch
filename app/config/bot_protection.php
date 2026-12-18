<?php
declare(strict_types=1);

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/rate_limiter.php';

const CAPTCHA_TTL_SECONDS = 600; // 10 minut
const CAPTCHA_ALPHABET = '23456789ABCDEFGHJKLMNPQRSTUVWXYZ'; // bez mylących 0, O, 1, I
const CAPTCHA_ALLOWED_CONTEXTS = ['login', 'register', 'forgot', 'verify'];

/**
 * Sprawdza, czy skonfigurowano Cloudflare Turnstile w pliku .env.
 */
function is_turnstile_enabled(): bool
{
    return trim(env_value('TURNSTILE_SITE_KEY', '')) !== ''
        && trim(env_value('TURNSTILE_SECRET_KEY', '')) !== '';
}

/**
 * Normalizuje nazwę kontekstu formularza CAPTCHA.
 */
function normalize_captcha_context(string $context): string
{
    $clean = strtolower(trim($context));
    return in_array($clean, CAPTCHA_ALLOWED_CONTEXTS, true) ? $clean : 'login';
}

/**
 * Zwraca klucz HMAC przypisany do bieżącej sesji (do podpisywania znaczników czasu i kodów).
 */
function bot_protection_session_secret(): string
{
    start_session();
    if (empty($_SESSION['_mm_bot_secret']) || !is_string($_SESSION['_mm_bot_secret'])) {
        $_SESSION['_mm_bot_secret'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['_mm_bot_secret'];
}

/**
 * Generuje nowy 5-znakowy kod CAPTCHA, zapisuje jego hash w sesji i zwraca jawny tekst do wyrenderowania jako SVG.
 */
function generate_local_captcha(string $context): string
{
    start_session();
    $ctx = normalize_captcha_context($context);
    $alphabet = CAPTCHA_ALPHABET;
    $maxIdx = strlen($alphabet) - 1;

    $code = '';
    for ($i = 0; $i < 5; $i++) {
        $code .= $alphabet[random_int(0, $maxIdx)];
    }

    $secret = bot_protection_session_secret();
    if (!isset($_SESSION['_mm_captcha']) || !is_array($_SESSION['_mm_captcha'])) {
        $_SESSION['_mm_captcha'] = [];
    }

    $_SESSION['_mm_captcha'][$ctx] = [
        'hash' => hash_hmac('sha256', $code, $secret),
        'expires_at' => time() + CAPTCHA_TTL_SECONDS,
    ];

    return $code;
}

/**
 * Zwraca znormalizowane odcinki wektorowe (współrzędne [0..1, 0..1]) dla pojedynczego znaku CAPTCHA.
 *
 * @return list<list<array{0: float, 1: float}>>
 */
function captcha_glyph_strokes(string $char): array
{
    return match (strtoupper($char)) {
        '2' => [
            [[0.12, 0.22], [0.28, 0.06], [0.72, 0.06], [0.88, 0.22], [0.84, 0.40], [0.12, 0.94], [0.90, 0.94]],
        ],
        '3' => [
            [[0.14, 0.16], [0.32, 0.06], [0.72, 0.06], [0.86, 0.20], [0.82, 0.40], [0.56, 0.48], [0.38, 0.48]],
            [[0.56, 0.48], [0.84, 0.58], [0.88, 0.78], [0.72, 0.94], [0.30, 0.94], [0.12, 0.82]],
        ],
        '4' => [
            [[0.72, 0.94], [0.72, 0.06], [0.10, 0.66], [0.92, 0.66]],
        ],
        '5' => [
            [[0.84, 0.06], [0.18, 0.06], [0.14, 0.46], [0.64, 0.42], [0.86, 0.56], [0.88, 0.78], [0.70, 0.94], [0.28, 0.94], [0.12, 0.82]],
        ],
        '6' => [
            [[0.80, 0.12], [0.54, 0.06], [0.24, 0.18], [0.12, 0.46], [0.14, 0.78], [0.34, 0.94], [0.68, 0.94], [0.86, 0.78], [0.86, 0.56], [0.66, 0.44], [0.34, 0.44], [0.14, 0.56]],
        ],
        '7' => [
            [[0.12, 0.06], [0.88, 0.06], [0.34, 0.94]],
        ],
        '8' => [
            [[0.50, 0.48], [0.22, 0.38], [0.18, 0.20], [0.34, 0.06], [0.66, 0.06], [0.82, 0.20], [0.78, 0.38], [0.50, 0.48], [0.18, 0.60], [0.14, 0.78], [0.32, 0.94], [0.68, 0.94], [0.86, 0.78], [0.82, 0.60], [0.50, 0.48]],
        ],
        '9' => [
            [[0.86, 0.44], [0.66, 0.56], [0.32, 0.56], [0.14, 0.42], [0.14, 0.22], [0.32, 0.06], [0.68, 0.06], [0.86, 0.22], [0.86, 0.54], [0.74, 0.82], [0.46, 0.94], [0.20, 0.88]],
        ],
        'A' => [
            [[0.10, 0.94], [0.50, 0.06], [0.90, 0.94]],
            [[0.26, 0.64], [0.74, 0.64]],
        ],
        'B' => [
            [[0.16, 0.94], [0.16, 0.06], [0.64, 0.06], [0.82, 0.18], [0.82, 0.36], [0.64, 0.48], [0.16, 0.48]],
            [[0.64, 0.48], [0.86, 0.58], [0.86, 0.80], [0.66, 0.94], [0.16, 0.94]],
        ],
        'C' => [
            [[0.86, 0.22], [0.68, 0.06], [0.34, 0.06], [0.14, 0.24], [0.14, 0.76], [0.34, 0.94], [0.68, 0.94], [0.86, 0.78]],
        ],
        'D' => [
            [[0.16, 0.94], [0.16, 0.06], [0.56, 0.06], [0.82, 0.22], [0.86, 0.50], [0.82, 0.78], [0.56, 0.94], [0.16, 0.94]],
        ],
        'E' => [
            [[0.84, 0.06], [0.16, 0.06], [0.16, 0.94], [0.86, 0.94]],
            [[0.16, 0.48], [0.72, 0.48]],
        ],
        'F' => [
            [[0.86, 0.06], [0.16, 0.06], [0.16, 0.94]],
            [[0.16, 0.48], [0.74, 0.48]],
        ],
        'G' => [
            [[0.86, 0.22], [0.68, 0.06], [0.34, 0.06], [0.14, 0.24], [0.14, 0.76], [0.34, 0.94], [0.70, 0.94], [0.86, 0.78], [0.86, 0.52], [0.52, 0.52]],
        ],
        'H' => [
            [[0.16, 0.06], [0.16, 0.94]],
            [[0.84, 0.06], [0.84, 0.94]],
            [[0.16, 0.48], [0.84, 0.48]],
        ],
        'J' => [
            [[0.36, 0.06], [0.84, 0.06]],
            [[0.70, 0.06], [0.70, 0.74], [0.54, 0.94], [0.28, 0.94], [0.14, 0.78]],
        ],
        'K' => [
            [[0.16, 0.06], [0.16, 0.94]],
            [[0.86, 0.06], [0.20, 0.52], [0.88, 0.94]],
        ],
        'L' => [
            [[0.18, 0.06], [0.18, 0.94], [0.86, 0.94]],
        ],
        'M' => [
            [[0.12, 0.94], [0.12, 0.06], [0.50, 0.58], [0.88, 0.06], [0.88, 0.94]],
        ],
        'N' => [
            [[0.16, 0.94], [0.16, 0.06], [0.84, 0.94], [0.84, 0.06]],
        ],
        'P' => [
            [[0.16, 0.94], [0.16, 0.06], [0.66, 0.06], [0.86, 0.20], [0.86, 0.40], [0.66, 0.54], [0.16, 0.54]],
        ],
        'Q' => [
            [[0.34, 0.06], [0.66, 0.06], [0.86, 0.24], [0.86, 0.72], [0.66, 0.90], [0.34, 0.90], [0.14, 0.72], [0.14, 0.24], [0.34, 0.06]],
            [[0.56, 0.68], [0.92, 0.96]],
        ],
        'R' => [
            [[0.16, 0.94], [0.16, 0.06], [0.66, 0.06], [0.84, 0.18], [0.84, 0.38], [0.66, 0.50], [0.16, 0.50]],
            [[0.52, 0.50], [0.88, 0.94]],
        ],
        'S' => [
            [[0.84, 0.20], [0.68, 0.06], [0.32, 0.06], [0.14, 0.20], [0.16, 0.38], [0.34, 0.46], [0.68, 0.54], [0.86, 0.66], [0.84, 0.82], [0.66, 0.94], [0.30, 0.94], [0.12, 0.80]],
        ],
        'T' => [
            [[0.10, 0.06], [0.90, 0.06]],
            [[0.50, 0.06], [0.50, 0.94]],
        ],
        'U' => [
            [[0.16, 0.06], [0.16, 0.72], [0.34, 0.94], [0.66, 0.94], [0.84, 0.72], [0.84, 0.06]],
        ],
        'V' => [
            [[0.12, 0.06], [0.50, 0.94], [0.88, 0.06]],
        ],
        'W' => [
            [[0.08, 0.06], [0.26, 0.94], [0.50, 0.42], [0.74, 0.94], [0.92, 0.06]],
        ],
        'X' => [
            [[0.14, 0.06], [0.86, 0.94]],
            [[0.86, 0.06], [0.14, 0.94]],
        ],
        'Y' => [
            [[0.12, 0.06], [0.50, 0.50], [0.88, 0.06]],
            [[0.50, 0.50], [0.50, 0.94]],
        ],
        'Z' => [
            [[0.14, 0.06], [0.86, 0.06], [0.14, 0.94], [0.86, 0.94]],
        ],
        default => [
            [[0.20, 0.20], [0.80, 0.80]],
            [[0.80, 0.20], [0.20, 0.80]],
        ],
    };
}

/**
 * Transformuje znaki CAPTCHA do zniekształconych ścieżek z losowym obrotem, pochyleniem i mikro-drganiem punktów.
 *
 * @return list<array{points: list<array{0: float, 1: float}>, color: string, rgb: array{0: int, 1: int, 2: int}, width: float}>
 */
function captcha_build_transformed_strokes(string $code, int $width, int $height): array
{
    $palette = [
        ['hex' => '#f5f5fa', 'rgb' => [245, 245, 250]],
        ['hex' => '#e5d9ff', 'rgb' => [229, 217, 255]],
        ['hex' => '#b8a5ff', 'rgb' => [184, 165, 255]],
        ['hex' => '#87e2b6', 'rgb' => [135, 226, 182]],
        ['hex' => '#f5f5fa', 'rgb' => [245, 245, 250]],
    ];

    $len = strlen($code);
    $marginX = 28;
    $stepX = $len > 1 ? ($width - (2 * $marginX)) / ($len - 1) : 0.0;
    $allStrokes = [];

    for ($i = 0; $i < $len; $i++) {
        $cx = $marginX + ($i * $stepX) + (random_int(-30, 30) / 10.0);
        $cy = ($height / 2.0) + (random_int(-45, 45) / 10.0);
        $gw = random_int(21, 25);
        $gh = random_int(28, 34);
        $angle = deg2rad(random_int(-18, 18));
        $cosA = cos($angle);
        $sinA = sin($angle);
        $shear = random_int(-12, 12) / 100.0;
        $swatch = $palette[random_int(0, count($palette) - 1)];
        $strokeWidth = random_int(28, 35) / 10.0;

        foreach (captcha_glyph_strokes($code[$i]) as $stroke) {
            $transformed = [];
            foreach ($stroke as $pt) {
                $dx = ($pt[0] - 0.5) * $gw;
                $dy = ($pt[1] - 0.5) * $gh;
                $dx += $dy * $shear;
                $rx = ($dx * $cosA) - ($dy * $sinA);
                $ry = ($dx * $sinA) + ($dy * $cosA);
                $jx = random_int(-7, 7) / 10.0;
                $jy = random_int(-7, 7) / 10.0;
                $transformed[] = [
                    round($cx + $rx + $jx, 2),
                    round($cy + $ry + $jy, 2),
                ];
            }
            $allStrokes[] = [
                'points' => $transformed,
                'color' => $swatch['hex'],
                'rgb' => $swatch['rgb'],
                'width' => $strokeWidth,
            ];
        }
    }

    return $allStrokes;
}

/**
 * Rysuje pogrubiony odcinek z zaokrąglonymi końcami w obrazie GD (bez potrzeby zewnętrznego pliku TTF).
 */
function captcha_gd_draw_thick_line(
    GdImage $img,
    float $x1,
    float $y1,
    float $x2,
    float $y2,
    float $thickness,
    int $color
): void {
    $radius = max(1.0, $thickness / 2.0);
    $diam = max(2, (int) round($thickness));
    imagefilledellipse($img, (int) round($x1), (int) round($y1), $diam, $diam, $color);
    imagefilledellipse($img, (int) round($x2), (int) round($y2), $diam, $diam, $color);

    $dx = $x2 - $x1;
    $dy = $y2 - $y1;
    $dist = hypot($dx, $dy);
    if ($dist < 0.01) {
        return;
    }

    $nx = (-$dy / $dist) * $radius;
    $ny = ($dx / $dist) * $radius;

    $polygon = [
        (int) round($x1 + $nx),
        (int) round($y1 + $ny),
        (int) round($x2 + $nx),
        (int) round($y2 + $ny),
        (int) round($x2 - $nx),
        (int) round($y2 - $ny),
        (int) round($x1 - $nx),
        (int) round($y1 - $ny),
    ];

    imagefilledpolygon($img, $polygon, $color);
}

/**
 * Renderuje zniekształcony rastrowy obrazek PNG CAPTCHA przez GD (gdy rozszerzenie GD jest dostępne).
 */
function render_png_captcha_image(string $code): ?string
{
    if (!function_exists('imagecreatetruecolor') || !function_exists('imagepng')) {
        return null;
    }

    $width = 216;
    $height = 64;
    $img = @imagecreatetruecolor($width, $height);
    if ($img === false) {
        return null;
    }

    imagealphablending($img, true);
    if (function_exists('imageantialias')) {
        @imageantialias($img, true);
    }

    $bg = imagecolorallocate($img, 16, 17, 22);       // #101116
    $border = imagecolorallocate($img, 53, 57, 74);   // #35394a
    $noiseMuted = imagecolorallocatealpha($img, 109, 115, 137, 75);
    $noiseAccent = imagecolorallocatealpha($img, 184, 165, 255, 82);
    $noiseLineMuted = imagecolorallocatealpha($img, 109, 115, 137, 68);
    $noiseLineAccent = imagecolorallocatealpha($img, 184, 165, 255, 76);

    imagefilledrectangle($img, 0, 0, $width - 1, $height - 1, $bg);

    // Szum punktowy w tle
    for ($i = 0; $i < 65; $i++) {
        $cx = random_int(4, $width - 5);
        $cy = random_int(4, $height - 5);
        $d = random_int(2, 4);
        imagefilledellipse($img, $cx, $cy, $d, $d, $i % 3 === 0 ? $noiseAccent : $noiseMuted);
    }

    // Zakłócające krzywe faliste w tle
    for ($i = 0; $i < 5; $i++) {
        $lineColor = $i % 2 === 0 ? $noiseLineAccent : $noiseLineMuted;
        $baseY = random_int(10, $height - 10);
        $amp = random_int(4, 12);
        $freq = random_int(12, 28) / 1000.0;
        $phase = random_int(0, 628) / 100.0;
        $prevX = 0.0;
        $prevY = $baseY + ($amp * sin($phase));
        for ($x = 6; $x <= $width; $x += 6) {
            $ny = $baseY + ($amp * sin(($x * $freq) + $phase));
            imageline($img, (int) round($prevX), (int) round($prevY), $x, (int) round($ny), $lineColor);
            $prevX = (float) $x;
            $prevY = $ny;
        }
    }

    // Zniekształcone znaki rysowane ścieżkami wektorowymi (bez tekstu)
    $strokes = captcha_build_transformed_strokes($code, $width, $height);
    foreach ($strokes as $stroke) {
        [$r, $g, $b] = $stroke['rgb'];
        $color = imagecolorallocate($img, $r, $g, $b);
        $pts = $stroke['points'];
        $ptCount = count($pts);
        for ($j = 0; $j < $ptCount - 1; $j++) {
            captcha_gd_draw_thick_line(
                $img,
                $pts[$j][0],
                $pts[$j][1],
                $pts[$j + 1][0],
                $pts[$j + 1][1],
                $stroke['width'],
                $color
            );
        }
    }

    // Delikatne linie zakłócające na pierwszym planie
    for ($i = 0; $i < 2; $i++) {
        $fgColor = imagecolorallocatealpha($img, 184, 165, 255, 86);
        imageline(
            $img,
            random_int(0, 30),
            random_int(8, $height - 8),
            random_int($width - 30, $width - 1),
            random_int(8, $height - 8),
            $fgColor
        );
    }

    imagerectangle($img, 0, 0, $width - 1, $height - 1, $border);

    ob_start();
    $ok = @imagepng($img);
    $bytes = ob_get_clean();
    imagedestroy($img);

    if (!$ok || !is_string($bytes) || $bytes === '') {
        return null;
    }

    return $bytes;
}

/**
 * Renderuje ciemny obrazek SVG CAPTCHA wyłącznie przy użyciu ścieżek <path> (ZERO węzłów <text>).
 */
function render_svg_captcha_image(string $code): string
{
    $width = 216;
    $height = 64;

    $dots = '';
    for ($i = 0; $i < 46; $i++) {
        $cx = random_int(4, $width - 4);
        $cy = random_int(4, $height - 4);
        $r = number_format(random_int(10, 22) / 10, 1, '.', '');
        $opacity = number_format(random_int(16, 42) / 100, 2, '.', '');
        $dotColor = $i % 3 === 0 ? '#b8a5ff' : '#6d7389';
        $dots .= '<circle cx="' . $cx . '" cy="' . $cy . '" r="' . $r . '" fill="' . $dotColor . '" opacity="' . $opacity . '"/>';
    }

    $bgCurves = '';
    for ($i = 0; $i < 5; $i++) {
        $x1 = random_int(0, 35);
        $y1 = random_int(6, $height - 6);
        $cx1 = random_int(50, 108);
        $cy1 = random_int(2, $height - 2);
        $cx2 = random_int(110, 170);
        $cy2 = random_int(2, $height - 2);
        $x2 = random_int($width - 35, $width);
        $y2 = random_int(6, $height - 6);
        $stroke = $i % 2 === 0 ? '#b8a5ff' : '#6d7389';
        $strokeWidth = number_format(random_int(11, 19) / 10, 1, '.', '');
        $opacity = number_format(random_int(32, 52) / 100, 2, '.', '');
        $bgCurves .= sprintf(
            '<path d="M %d %d C %d %d, %d %d, %d %d" fill="none" stroke="%s" stroke-width="%s" opacity="%s"/>',
            $x1,
            $y1,
            $cx1,
            $cy1,
            $cx2,
            $cy2,
            $x2,
            $y2,
            $stroke,
            $strokeWidth,
            $opacity
        );
    }

    $strokes = captcha_build_transformed_strokes($code, $width, $height);
    $glyphPaths = [];

    foreach ($strokes as $stroke) {
        $pts = $stroke['points'];
        if (count($pts) < 2) {
            continue;
        }
        $dParts = [sprintf('M %.2f %.2f', $pts[0][0], $pts[0][1])];
        for ($j = 1; $j < count($pts); $j++) {
            $prev = $pts[$j - 1];
            $curr = $pts[$j];
            $ctrlX = (($prev[0] + $curr[0]) / 2.0) + (random_int(-6, 6) / 10.0);
            $ctrlY = (($prev[1] + $curr[1]) / 2.0) + (random_int(-6, 6) / 10.0);
            $dParts[] = sprintf('Q %.2f %.2f %.2f %.2f', $ctrlX, $ctrlY, $curr[0], $curr[1]);
        }
        $glyphPaths[] = sprintf(
            '<path d="%s" fill="none" stroke="%s" stroke-width="%.1f" stroke-linecap="round" stroke-linejoin="round"/>',
            implode(' ', $dParts),
            $stroke['color'],
            $stroke['width']
        );
    }

    // Mieszamy kolejność ścieżek w DOM, aby utrudnić proste parsowanie sekwencyjne
    for ($i = count($glyphPaths) - 1; $i > 0; $i--) {
        $j = random_int(0, $i);
        [$glyphPaths[$i], $glyphPaths[$j]] = [$glyphPaths[$j], $glyphPaths[$i]];
    }

    $fgCurves = '';
    for ($i = 0; $i < 2; $i++) {
        $x1 = random_int(2, 40);
        $y1 = random_int(8, $height - 8);
        $cx1 = random_int(70, 145);
        $cy1 = random_int(4, $height - 4);
        $x2 = random_int($width - 40, $width - 2);
        $y2 = random_int(8, $height - 8);
        $stroke = $i === 0 ? '#b8a5ff' : '#6d7389';
        $fgCurves .= sprintf(
            '<path d="M %d %d Q %d %d %d %d" fill="none" stroke="%s" stroke-width="1.3" opacity="0.34"/>',
            $x1,
            $y1,
            $cx1,
            $cy1,
            $x2,
            $y2,
            $stroke
        );
    }

    $svgAriaLabel = e(tr('Kod weryfikacyjny CAPTCHA', 'CAPTCHA verification code'));

    return '<?xml version="1.0" encoding="UTF-8"?>'
        . '<svg xmlns="http://www.w3.org/2000/svg" width="' . $width . '" height="' . $height . '" viewBox="0 0 ' . $width . ' ' . $height . '" role="img" aria-label="' . $svgAriaLabel . '">'
        . '<rect width="' . $width . '" height="' . $height . '" rx="10" fill="#101116"/>'
        . '<rect x="0.5" y="0.5" width="' . ($width - 1) . '" height="' . ($height - 1) . '" rx="10" fill="none" stroke="#35394a"/>'
        . $dots
        . $bgCurves
        . implode('', $glyphPaths)
        . $fgCurves
        . '</svg>';
}

/**
 * Renderuje lokalną CAPTCHA jako rastrowy PNG (gdy dostępne GD) lub bezpieczny SVG ze ścieżkami <path>.
 *
 * @return array{content_type: string, body: string}
 */
function render_local_captcha_image(string $code): array
{
    $png = render_png_captcha_image($code);
    if ($png !== null) {
        return [
            'content_type' => 'image/png',
            'body' => $png,
        ];
    }

    return [
        'content_type' => 'image/svg+xml; charset=UTF-8',
        'body' => render_svg_captcha_image($code),
    ];
}

/**
 * Weryfikuje jednorazowy kod lokalnej CAPTCHA z sesji i natychmiast go unieważnia.
 */
function verify_local_captcha_code(string $context, string $input): bool
{
    start_session();
    $ctx = normalize_captcha_context($context);
    $stored = $_SESSION['_mm_captcha'][$ctx] ?? null;
    unset($_SESSION['_mm_captcha'][$ctx]); // jednorazowy kod — natychmiastowe unieważnienie

    if (!is_array($stored) || empty($stored['hash']) || empty($stored['expires_at'])) {
        return false;
    }

    if (time() > (int) $stored['expires_at']) {
        return false;
    }

    $normalized = strtoupper(preg_replace('/\s+/', '', trim($input)) ?? '');
    if ($normalized === '' || strlen($normalized) !== 5) {
        return false;
    }

    $secret = bot_protection_session_secret();
    $expectedHash = hash_hmac('sha256', $normalized, $secret);

    return hash_equals((string) $stored['hash'], $expectedHash);
}

/**
 * Weryfikuje token Cloudflare Turnstile po stronie serwera.
 */
function verify_turnstile_token(string $token): bool
{
    $secret = trim(env_value('TURNSTILE_SECRET_KEY', ''));
    if ($secret === '' || trim($token) === '') {
        return false;
    }

    $postFields = http_build_query([
        'secret' => $secret,
        'response' => trim($token),
        'remoteip' => get_client_ip(),
    ]);

    $url = 'https://challenges.cloudflare.com/turnstile/v0/siteverify';
    $raw = false;

    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        if ($ch !== false) {
            curl_setopt_array($ch, [
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => $postFields,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT => 4,
                CURLOPT_CONNECTTIMEOUT => 3,
                CURLOPT_HTTPHEADER => ['Content-Type: application/x-www-form-urlencoded'],
            ]);
            $result = curl_exec($ch);
            curl_close($ch);
            if (is_string($result)) {
                $raw = $result;
            }
        }
    } else {
        $context = stream_context_create([
            'http' => [
                'method' => 'POST',
                'header' => "Content-Type: application/x-www-form-urlencoded\r\n",
                'content' => $postFields,
                'timeout' => 4,
            ],
        ]);
        $result = @file_get_contents($url, false, $context);
        if (is_string($result)) {
            $raw = $result;
        }
    }

    if (!is_string($raw) || $raw === '') {
        error_log('MovieMatch Turnstile verification request failed.');
        return false;
    }

    $decoded = json_decode($raw, true);
    return is_array($decoded) && !empty($decoded['success']);
}

/**
 * Tworzy ukryte pola honeypot + podpisany znacznik czasu otwarcia formularza.
 */
function render_bot_trap_fields(string $context): string
{
    $ctx = normalize_captcha_context($context);
    $ts = (string) time();
    $sig = hash_hmac('sha256', $ctx . '|' . $ts, bot_protection_session_secret());

    return '<div class="sr-only" aria-hidden="true">'
        . '<label for="hp-website-' . e($ctx) . '">' . e(tr('Zostaw to pole puste', 'Leave this field empty')) . '</label>'
        . '<input id="hp-website-' . e($ctx) . '" name="website_hp" type="text" value="" tabindex="-1" autocomplete="off">'
        . '</div>'
        . '<input type="hidden" name="form_ts" value="' . e($ts) . '">'
        . '<input type="hidden" name="form_ts_sig" value="' . e($sig) . '">';
}

/**
 * Renderuje kompletny widget ochrony przed botami (Turnstile albo wbudowana CAPTCHA SVG + honeypot).
 */
function render_bot_protection_widget(string $context, string $error = ''): string
{
    $ctx = normalize_captcha_context($context);
    $traps = render_bot_trap_fields($ctx);
    $errorId = 'captcha-error-' . $ctx;
    $errorHtml = '<p id="' . e($errorId) . '" class="mt-1.5 text-sm leading-5 text-error"' . ($error === '' ? ' hidden' : '') . '>' . e($error) . '</p>';

    if (is_turnstile_enabled()) {
        $siteKey = e(trim(env_value('TURNSTILE_SITE_KEY', '')));
        return $traps
            . '<div data-bot-widget="' . e($ctx) . '" data-captcha-mode="turnstile">'
            . '<p class="mb-2 block text-base leading-6 text-muted">' . e(tr('Weryfikacja antybotowa', 'Bot verification')) . '</p>'
            . '<div class="cf-turnstile" data-sitekey="' . $siteKey . '" data-theme="dark"></div>'
            . $errorHtml
            . '</div>';
    }

    $imgUrl = 'api/captcha.php?ctx=' . rawurlencode($ctx) . '&t=' . time();
    $inputId = 'captcha-code-' . $ctx;

    return $traps
        . '<div data-bot-widget="' . e($ctx) . '" data-captcha-mode="local">'
        . '<label for="' . e($inputId) . '" class="mb-2 block text-base leading-6 text-muted">' . e(tr('Przepisz kod z obrazka', 'Enter the code from the image')) . '</label>'
        . '<div class="flex flex-wrap items-center gap-2.5">'
        . '<img src="' . e($imgUrl) . '" width="216" height="64" alt="' . e(tr('Kod weryfikacyjny CAPTCHA', 'CAPTCHA verification code')) . '" data-captcha-img data-captcha-ctx="' . e($ctx) . '" class="h-16 w-[216px] rounded-xl border border-line bg-page object-contain select-none">'
        . '<button type="button" data-captcha-refresh class="action action-outline min-h-11 px-3.5 text-sm">' . e(tr('Odśwież kod', 'Refresh code')) . '</button>'
        . '</div>'
        . '<input id="' . e($inputId) . '" name="captcha_code" type="text" maxlength="5" autocomplete="off" autocapitalize="characters" spellcheck="false" placeholder="' . e(tr('5 znaków z obrazka', '5 characters from image')) . '" required aria-describedby="' . e($errorId) . '" ' . ($error !== '' ? 'aria-invalid="true" ' : '') . 'class="auth-input mt-2.5 font-mono uppercase tracking-[0.22em]">'
        . $errorHtml
        . '</div>';
}

/**
 * Weryfikuje komplet zabezpieczeń antybotowych: honeypot, minimalny czas wypełnienia oraz CAPTCHA.
 *
 * @param array<string, mixed> $post
 * @return array{ok: bool, error: string, field: string}
 */
function verify_bot_protection(string $context, array $post, int $minSubmitSeconds = 0): array
{
    $ctx = normalize_captcha_context($context);

    // 1. Honeypot — człowiek nigdy nie wypełnia ukrytego pola
    $honeypot = isset($post['website_hp']) && is_string($post['website_hp']) ? trim($post['website_hp']) : '';
    if ($honeypot !== '') {
        return [
            'ok' => false,
            'error' => tr(
                'Wykryto automatyczne wysłanie formularza. Odśwież stronę i spróbuj ponownie.',
                'Automated form submission detected. Refresh the page and try again.'
            ),
            'field' => 'form',
        ];
    }

    // 2. Minimalny czas wysłania formularza (opcjonalny — np. 2s dla rejestracji/resetu)
    if ($minSubmitSeconds > 0) {
        $rawTs = isset($post['form_ts']) && is_string($post['form_ts']) ? trim($post['form_ts']) : '';
        $rawSig = isset($post['form_ts_sig']) && is_string($post['form_ts_sig']) ? trim($post['form_ts_sig']) : '';
        $expectedSig = hash_hmac('sha256', $ctx . '|' . $rawTs, bot_protection_session_secret());

        if ($rawTs === '' || !ctype_digit($rawTs) || !hash_equals($expectedSig, $rawSig)) {
            return [
                'ok' => false,
                'error' => tr(
                    'Sesja formularza wygasła. Odśwież stronę i spróbuj ponownie.',
                    'Your form session has expired. Refresh the page and try again.'
                ),
                'field' => 'form',
            ];
        }

        $elapsed = time() - (int) $rawTs;
        if ($elapsed < $minSubmitSeconds) {
            return [
                'ok' => false,
                'error' => tr(
                    'Formularz został wysłany zbyt szybko. Odczekaj chwilę i spróbuj ponownie.',
                    'The form was submitted too quickly. Wait a moment and try again.'
                ),
                'field' => 'form',
            ];
        }
    }

    // 3. CAPTCHA (Cloudflare Turnstile lub lokalna CAPTCHA SVG)
    if (is_turnstile_enabled()) {
        $token = isset($post['cf-turnstile-response']) && is_string($post['cf-turnstile-response'])
            ? trim($post['cf-turnstile-response'])
            : '';
        if ($token === '' || !verify_turnstile_token($token)) {
            return [
                'ok' => false,
                'error' => tr(
                    'Potwierdź, że nie jesteś robotem (CAPTCHA).',
                    'Please confirm that you are not a robot (CAPTCHA).'
                ),
                'field' => 'captcha',
            ];
        }
        return ['ok' => true, 'error' => '', 'field' => ''];
    }

    $captchaInput = isset($post['captcha_code']) && is_string($post['captcha_code'])
        ? $post['captcha_code']
        : '';
    if (trim($captchaInput) === '') {
        return [
            'ok' => false,
            'error' => tr(
                'Przepisz 5-znakowy kod z obrazka.',
                'Enter the 5-character code from the image.'
            ),
            'field' => 'captcha',
        ];
    }

    if (!verify_local_captcha_code($ctx, $captchaInput)) {
        return [
            'ok' => false,
            'error' => tr(
                'Nieprawidłowy lub wygasły kod z obrazka. Wpisz nowy kod.',
                'Invalid or expired image code. Please enter the new code.'
            ),
            'field' => 'captcha',
        ];
    }

    return ['ok' => true, 'error' => '', 'field' => ''];
}
