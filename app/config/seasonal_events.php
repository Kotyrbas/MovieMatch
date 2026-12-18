<?php
declare(strict_types=1);

/**
 * System sezonowych nakładek eventowych dla MovieMatch (np. święta Bożego Narodzenia).
 * Sterowany automatycznie na podstawie daty (1 grudnia – 6 stycznia) albo przez zmienną .env SEASONAL_EVENT.
 */

/**
 * Zwraca nazwę aktywnego eventu ('christmas') lub null, gdy brak aktywnej nakładki.
 */
function get_active_seasonal_event(?DateTimeInterface $now = null): ?string
{
    $configured = 'auto';
    if (function_exists('env_value')) {
        $configured = strtolower(trim(env_value('SEASONAL_EVENT', 'auto')));
    } elseif (isset($_ENV['SEASONAL_EVENT']) && is_string($_ENV['SEASONAL_EVENT'])) {
        $configured = strtolower(trim($_ENV['SEASONAL_EVENT']));
    }

    if (in_array($configured, ['none', 'off', '0', 'false', 'disabled'], true)) {
        return null;
    }

    if ($configured === 'christmas') {
        return 'christmas';
    }

    // Tryb automatyczny ('auto' lub pusta wartość)
    $date = $now ?? new DateTimeImmutable('now', new DateTimeZone('Europe/Warsaw'));
    $month = (int) $date->format('n');
    $day = (int) $date->format('j');

    // Okres świąteczno-zimowy: 1 grudnia – 6 stycznia
    if ($month === 12 || ($month === 1 && $day <= 6)) {
        return 'christmas';
    }

    return null;
}

/**
 * Renderuje świąteczną czapkę Mikołaja nakładaną na ikonę logo MovieMatch.
 */
function render_brand_event_accessory(?string $event = null): string
{
    if ($event !== 'christmas') {
        return '';
    }

    return <<<'HTML'
<svg class="brand-santa-hat" width="26" height="20" viewBox="0 0 40 30" aria-hidden="true" focusable="false">
  <defs>
    <linearGradient id="mm-santa-red" x1="0" y1="0" x2="1" y2="1">
      <stop offset="0%" stop-color="#f04754"/>
      <stop offset="100%" stop-color="#b91c2b"/>
    </linearGradient>
  </defs>
  <!-- Czerwona część czapki z miękkim zagięciem -->
  <path d="M7 20 C9 9, 18 3, 28 6 C32 7.2, 34.5 10.5, 34 14.5 C31 12.2, 27.5 11.8, 24.5 13 C26.5 15.5, 27 18, 27.5 20 Z" fill="url(#mm-santa-red)"/>
  <!-- Delikatny błysk na czapce -->
  <path d="M11 16 C12.5 10.5, 17 7.5, 22.5 8" fill="none" stroke="#ff9da8" stroke-width="1.5" stroke-linecap="round" opacity="0.55"/>
  <!-- Biały puszysty otok -->
  <rect x="4.5" y="18.2" width="25" height="6.2" rx="3.1" fill="#f5f5fa"/>
  <rect x="5.5" y="21.4" width="23" height="2.4" rx="1.2" fill="#d9dcf0" opacity="0.65"/>
  <!-- Pompon -->
  <circle cx="34.2" cy="14.8" r="3.7" fill="#f5f5fa"/>
  <circle cx="33.2" cy="13.7" r="1.3" fill="#ffffff"/>
</svg>
HTML;
}

/**
 * Renderuje subtelny świąteczny pasek lampek na górnej krawędzi widoku.
 */
function render_seasonal_header_garland(?string $event = null): string
{
    if ($event !== 'christmas') {
        return '';
    }

    $colors = ['gold', 'red', 'mint', 'lavender', 'gold', 'red', 'mint', 'lavender', 'gold', 'red', 'mint', 'lavender'];
    $bulbs = '';
    foreach ($colors as $idx => $color) {
        $delay = number_format(($idx % 4) * 0.55, 2, '.', '');
        $bulbs .= '<span class="seasonal-bulb seasonal-bulb--' . $color . '" style="animation-delay:' . $delay . 's"></span>';
    }

    return '<div class="seasonal-garland" data-seasonal-garland aria-hidden="true">' . $bulbs . '</div>';
}

/**
 * Renderuje pełnoekranową warstwę canvas dla efektu padającego śniegu (pointer-events: none).
 */
function render_seasonal_snow_layer(?string $event = null): string
{
    if ($event !== 'christmas') {
        return '';
    }

    return '<canvas id="seasonal-snow-canvas" class="seasonal-snow-canvas" style="position:fixed;inset:0;width:100%;height:100%;pointer-events:none;z-index:35" aria-hidden="true"></canvas>';
}

/**
 * Renderuje przycisk przełączania efektu świątecznego (śnieg + lampki).
 */
function render_seasonal_toggle_button(?string $event = null, string $extraClass = ''): string
{
    if ($event !== 'christmas') {
        return '';
    }

    $classAttr = trim('app-seasonal-trigger ' . $extraClass);
    $ariaLabel = e(tr('Wyłącz efekt śniegu i lampek', 'Turn off snow and lights effect'));
    $titleAttr = e(tr('Efekt świąteczny (śnieg)', 'Holiday effect (snow)'));

    return '<button type="button" class="' . e($classAttr) . '" data-seasonal-toggle aria-pressed="true" aria-label="' . $ariaLabel . '" title="' . $titleAttr . '">'
        . '<svg class="icon size-5" viewBox="0 0 24 24" aria-hidden="true"><path d="M12 2v20M4.93 4.93l14.14 14.14M2 12h20M4.93 19.07 19.07 4.93M9.5 4.5 12 7l2.5-2.5M9.5 19.5 12 17l2.5 2.5M4.5 9.5 7 12l-2.5 2.5M19.5 9.5 17 12l2.5 2.5"/></svg>'
        . '</button>';
}
