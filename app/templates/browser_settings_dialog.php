<?php
declare(strict_types=1);

/**
 * Renderuje okno dialogowe „Ustawienia przeglądarki” (PL / EN):
 * - wybór języka (Polski / English),
 * - wybór motywu (ciemny / jasny),
 * - tryb dla daltonistów (protanopia/deuteranopia, tritanopia, wysoki kontrast),
 * - wyłączenie efektów wizualnych i sezonowych.
 */
function render_browser_settings_dialog(): string
{
    $isEn = is_english();
    $plUrl = e(build_language_switch_url('pl'));
    $enUrl = e(build_language_switch_url('en'));
    $plCurrent = !$isEn ? ' border-accent bg-selected ring-1 ring-accent/70' : '';
    $enCurrent = $isEn ? ' border-accent bg-selected ring-1 ring-accent/70' : '';

    $title = e(tr('Ustawienia przeglądarki', 'Browser settings'));
    $subtitle = e(tr(
        'Dostosuj język, wygląd i efekty MovieMatch w tej przeglądarce. Zmiany zapisują się automatycznie.',
        'Customize MovieMatch language, appearance, and visual effects in this browser. Changes save automatically.'
    ));
    $closeLabel = e(tr('Zamknij ustawienia przeglądarki', 'Close browser settings'));
    $langLegend = e(tr('Język aplikacji i filmów', 'App & movie language'));
    $themeLegend = e(tr('Motyw kolorów', 'Color theme'));
    $darkLabel = e(tr('Ciemny', 'Dark'));
    $darkSub = e(tr('Domyślny', 'Default'));
    $lightLabel = e(tr('Jasny', 'Light'));
    $lightSub = e(tr('Wysoka czytelność w dzień', 'High daytime readability'));
    $cbLabel = e(tr('Tryb dla daltonistów', 'Colorblind mode'));
    $cbDesc = e(tr(
        'Dostosowuje kolory ocen, błędów, dopasowań i etykiet, aby były wyraźnie odróżnialne.',
        'Adjusts colors of ratings, errors, matches, and badges so they are clearly distinguishable.'
    ));
    $cbNone = e(tr('Wyłączony (domyślne kolory)', 'Off (default colors)'));
    $cbDeut = e(tr('Czerwono-zielony (Protanopia / Deuteranopia)', 'Red-green (Protanopia / Deuteranopia)'));
    $cbTrit = e(tr('Niebiesko-żółty (Tritanopia)', 'Blue-yellow (Tritanopia)'));
    $cbHigh = e(tr('Wysoki kontrast / Monochromatyczny', 'High contrast / Monochrome'));
    $fxTitle = e(tr('Wyłącz efekty wizualne i sezonowe', 'Disable visual and seasonal effects'));
    $fxDesc = e(tr(
        'Wyłącza nakładki eventowe (np. padający śnieg, czapkę Mikołaja na logo, lampki świąteczne) oraz zbędne animacje.',
        'Disables event overlays (such as falling snow, Santa hat on the logo, holiday lights) and extra animations.'
    ));
    $resetLabel = e(tr('Przywróć domyślne', 'Reset to defaults'));
    $doneLabel = e(tr('Gotowe', 'Done'));

    return <<<HTML
  <dialog
    id="browser-settings-dialog"
    aria-labelledby="browser-settings-title"
    data-browser-settings-dialog
    class="rating-dialog card-surface"
  >
    <header class="flex items-start justify-between gap-3">
      <div>
        <h2 id="browser-settings-title" class="text-xl font-bold tracking-tight text-ink">
          {$title}
        </h2>
        <p class="mt-1 text-xs leading-5 text-muted">
          {$subtitle}
        </p>
      </div>
      <button
        type="button"
        data-close-browser-settings
        aria-label="{$closeLabel}"
        class="grid size-10 shrink-0 place-items-center rounded-xl border border-control/60 bg-raised text-ink hover:bg-ink/8"
      >
        <span aria-hidden="true">✕</span>
      </button>
    </header>

    <div class="mt-4 grid gap-4">
      <!-- 0. Język interfejsu i bazy filmów -->
      <fieldset class="rounded-xl border border-line/70 bg-page/55 p-3.5">
        <legend class="px-1 text-xs font-semibold tracking-wide text-muted uppercase">{$langLegend}</legend>
        <div class="mt-2 grid grid-cols-2 gap-2">
          <a href="{$plUrl}" data-lang-switch="pl" class="browser-setting-option block{$plCurrent}">
            <span class="block text-sm font-semibold text-ink">Polski (PL)</span>
            <span class="mt-0.5 block text-xs text-muted">Polskie tytuły i opisy</span>
          </a>
          <a href="{$enUrl}" data-lang-switch="en" class="browser-setting-option block{$enCurrent}">
            <span class="block text-sm font-semibold text-ink">English (EN)</span>
            <span class="mt-0.5 block text-xs text-muted">English titles &amp; overviews</span>
          </a>
        </div>
      </fieldset>

      <!-- 1. Motyw kolorów -->
      <fieldset class="rounded-xl border border-line/70 bg-page/55 p-3.5">
        <legend class="px-1 text-xs font-semibold tracking-wide text-muted uppercase">{$themeLegend}</legend>
        <div class="mt-2 grid grid-cols-2 gap-2">
          <label class="browser-setting-option">
            <input type="radio" name="mm_theme" value="dark" checked class="sr-only" data-setting-theme>
            <span class="block text-sm font-semibold text-ink">{$darkLabel}</span>
            <span class="mt-0.5 block text-xs text-muted">{$darkSub}</span>
          </label>
          <label class="browser-setting-option">
            <input type="radio" name="mm_theme" value="light" class="sr-only" data-setting-theme>
            <span class="block text-sm font-semibold text-ink">{$lightLabel}</span>
            <span class="mt-0.5 block text-xs text-muted">{$lightSub}</span>
          </label>
        </div>
      </fieldset>

      <!-- 2. Tryb dla daltonistów -->
      <div class="rounded-xl border border-line/70 bg-page/55 p-3.5">
        <label for="browser-setting-colorblind" class="block text-sm font-semibold text-ink">
          {$cbLabel}
        </label>
        <p class="mt-0.5 text-xs leading-5 text-muted">
          {$cbDesc}
        </p>
        <select
          id="browser-setting-colorblind"
          data-setting-colorblind
          class="auth-input mt-2.5 h-11 text-sm"
        >
          <option value="none">{$cbNone}</option>
          <option value="deuteranopia">{$cbDeut}</option>
          <option value="tritanopia">{$cbTrit}</option>
          <option value="high-contrast">{$cbHigh}</option>
        </select>
      </div>

      <!-- 3. Wyłączenie efektów wizualnych i sezonowych -->
      <label class="flex cursor-pointer items-start justify-between gap-3 rounded-xl border border-line/70 bg-page/55 p-3.5">
        <div>
          <span class="block text-sm font-semibold text-ink">{$fxTitle}</span>
          <span class="mt-0.5 block text-xs leading-5 text-muted">
            {$fxDesc}
          </span>
        </div>
        <input
          type="checkbox"
          data-setting-disable-effects
          class="mt-1 size-5 shrink-0 accent-accent"
        >
      </label>
    </div>

    <p data-browser-settings-status role="status" class="mt-3 text-xs leading-5 text-match empty:sr-only"></p>

    <div class="mt-4 flex flex-wrap items-center justify-between gap-2">
      <button type="button" data-reset-browser-settings class="action action-outline min-h-10 px-3.5 text-xs">
        {$resetLabel}
      </button>
      <button type="button" data-close-browser-settings class="action action-primary min-h-10 px-5 text-xs font-semibold">
        {$doneLabel}
      </button>
    </div>
  </dialog>
HTML;
}
