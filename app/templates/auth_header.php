<?php
declare(strict_types=1);

$pageTitle = $pageTitle ?? 'MovieMatch';
$authScript = $authScript ?? '';
$authExtraScripts = isset($authExtraScripts) && is_array($authExtraScripts) ? $authExtraScripts : [];
require_once __DIR__ . '/../config/cookies.php';
require_once __DIR__ . '/../config/seasonal_events.php';
$activeSeasonalEvent = get_active_seasonal_event();
?>
<!doctype html>
<html lang="<?= e(current_lang()) ?>" class="scroll-pb-4">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="theme-color" content="#101116">
  <title><?= e($pageTitle) ?></title>
  <link rel="icon" type="image/svg+xml" href="<?= e(asset_url('assets/favicon.svg')) ?>">
  <script src="<?= e(asset_url('js/browser-settings-init.js')) ?>"></script>
  <script src="<?= e(asset_url('js/i18n.js')) ?>"></script>
  <link rel="stylesheet" href="<?= e(asset_url('css/output.css')) ?>">
  <script src="<?= e(asset_url('js/cookies-consent.js')) ?>" defer></script>
  <script src="<?= e(asset_url('js/browser-settings.js')) ?>" defer></script>
  <?php if ($activeSeasonalEvent !== null): ?>
    <script src="<?= e(asset_url('js/seasonal-effects.js')) ?>" defer></script>
  <?php endif; ?>
  <?php if (function_exists('is_turnstile_enabled') && is_turnstile_enabled()): ?>
    <script src="https://challenges.cloudflare.com/turnstile/v0/api.js" async defer></script>
  <?php endif; ?>
  <?php foreach ($authExtraScripts as $extraScript): ?>
    <?php if (is_string($extraScript) && $extraScript !== ''): ?>
      <script src="<?= e(asset_url($extraScript)) ?>" defer></script>
    <?php endif; ?>
  <?php endforeach; ?>
  <?php if ($authScript !== ''): ?>
    <script src="<?= e(asset_url($authScript)) ?>" defer></script>
  <?php endif; ?>
</head>
<body class="page-shell"<?= $activeSeasonalEvent !== null ? ' data-seasonal-event="' . e($activeSeasonalEvent) . '"' : '' ?>>
  <header class="auth-header flex flex-wrap items-center justify-between gap-2.5">
    <a href="index.php" aria-label="<?= e(tr('MovieMatch — strona główna', 'MovieMatch — Home')) ?>" class="brand-link shrink-0">
      <span class="brand-icon-wrap">
        <svg class="brand-icon" aria-hidden="true" viewBox="0 0 28 28">
          <defs>
            <linearGradient id="brand-gradient" x2="1" y2="1">
              <stop/>
              <stop offset="1"/>
            </linearGradient>
          </defs>
          <path fill="url(#brand-gradient)" d="M3 3.8c0-2.1 2.3-3.4 4.1-2.3l18 10.2c1.8 1 1.8 3.6 0 4.6L7.1 26.5C5.3 27.6 3 26.3 3 24.2z"/>
        </svg>
        <?= render_brand_event_accessory($activeSeasonalEvent) ?>
      </span>
      MovieMatch
    </a>
    <div class="flex shrink-0 items-center gap-2">
      <div class="app-lang-switch" role="group" aria-label="<?= e(tr('Wybór języka', 'Language selector')) ?>">
        <a
          href="<?= e(build_language_switch_url('pl')) ?>"
          data-lang-switch="pl"
          aria-current="<?= !is_english() ? 'true' : 'false' ?>"
          class="app-lang-btn"
        >PL</a>
        <a
          href="<?= e(build_language_switch_url('en')) ?>"
          data-lang-switch="en"
          aria-current="<?= is_english() ? 'true' : 'false' ?>"
          class="app-lang-btn"
        >EN</a>
      </div>
      <?= render_seasonal_toggle_button($activeSeasonalEvent) ?>
      <button
        type="button"
        data-open-browser-settings
        class="action action-outline min-h-10 shrink-0 px-3 text-xs whitespace-nowrap sm:px-3.5 sm:text-sm"
      >
        <span class="sm:hidden"><?= e(tr('Ustawienia', 'Settings')) ?></span>
        <span class="hidden sm:inline"><?= e(tr('Ustawienia przeglądarki', 'Browser settings')) ?></span>
      </button>
    </div>
  </header>

  <main class="auth-main">
