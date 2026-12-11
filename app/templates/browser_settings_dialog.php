<?php
declare(strict_types=1);

/**
 * Renderuje okno dialogowe „Ustawienia przeglądarki” (zapisywane lokalnie w przeglądarce):
 * - wybór motywu (ciemny / jasny),
 * - tryb dla daltonistów (protanopia/deuteranopia, tritanopia, wysoki kontrast),
 * - wyłączenie wszelkich efektów wizualnych i sezonowych (np. świątecznych: śnieg, czapka Mikołaja, lampki).
 */
function render_browser_settings_dialog(): string
{
    return <<<'HTML'
  <dialog
    id="browser-settings-dialog"
    aria-labelledby="browser-settings-title"
    data-browser-settings-dialog
    class="rating-dialog card-surface"
  >
    <header class="flex items-start justify-between gap-3">
      <div>
        <h2 id="browser-settings-title" class="text-xl font-bold tracking-tight text-ink">
          Ustawienia przeglądarki
        </h2>
        <p class="mt-1 text-xs leading-5 text-muted">
          Dostosuj wygląd i efekty MovieMatch w tej przeglądarce. Zmiany zapisują się automatycznie.
        </p>
      </div>
      <button
        type="button"
        data-close-browser-settings
        aria-label="Zamknij ustawienia przeglądarki"
        class="grid size-10 shrink-0 place-items-center rounded-xl border border-control/60 bg-raised text-ink hover:bg-ink/8"
      >
        <span aria-hidden="true">✕</span>
      </button>
    </header>

    <div class="mt-4 grid gap-4">
      <!-- 1. Motyw kolorów -->
      <fieldset class="rounded-xl border border-line/70 bg-page/55 p-3.5">
        <legend class="px-1 text-xs font-semibold tracking-wide text-muted uppercase">Motyw kolorów</legend>
        <div class="mt-2 grid grid-cols-2 gap-2">
          <label class="browser-setting-option">
            <input type="radio" name="mm_theme" value="dark" checked class="sr-only" data-setting-theme>
            <span class="block text-sm font-semibold text-ink">Ciemny</span>
            <span class="mt-0.5 block text-xs text-muted">Domyślny</span>
          </label>
          <label class="browser-setting-option">
            <input type="radio" name="mm_theme" value="light" class="sr-only" data-setting-theme>
            <span class="block text-sm font-semibold text-ink">Jasny</span>
            <span class="mt-0.5 block text-xs text-muted">Wysoka czytelność w dzień</span>
          </label>
        </div>
      </fieldset>

      <!-- 2. Tryb dla daltonistów -->
      <div class="rounded-xl border border-line/70 bg-page/55 p-3.5">
        <label for="browser-setting-colorblind" class="block text-sm font-semibold text-ink">
          Tryb dla daltonistów
        </label>
        <p class="mt-0.5 text-xs leading-5 text-muted">
          Dostosowuje kolory ocen, błędów, dopasowań i etykiet, aby były wyraźnie odróżnialne.
        </p>
        <select
          id="browser-setting-colorblind"
          data-setting-colorblind
          class="auth-input mt-2.5 h-11 text-sm"
        >
          <option value="none">Wyłączony (domyślne kolory)</option>
          <option value="deuteranopia">Czerwono-zielony (Protanopia / Deuteranopia)</option>
          <option value="tritanopia">Niebiesko-żółty (Tritanopia)</option>
          <option value="high-contrast">Wysoki kontrast / Monochromatyczny</option>
        </select>
      </div>

      <!-- 3. Wyłączenie efektów wizualnych i sezonowych -->
      <label class="flex cursor-pointer items-start justify-between gap-3 rounded-xl border border-line/70 bg-page/55 p-3.5">
        <div>
          <span class="block text-sm font-semibold text-ink">Wyłącz efekty wizualne i sezonowe</span>
          <span class="mt-0.5 block text-xs leading-5 text-muted">
            Wyłącza nakładki eventowe (np. padający śnieg, czapkę Mikołaja na logo, lampki świąteczne) oraz zbędne animacje.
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
        Przywróć domyślne
      </button>
      <button type="button" data-close-browser-settings class="action action-primary min-h-10 px-5 text-xs font-semibold">
        Gotowe
      </button>
    </div>
  </dialog>
HTML;
}
