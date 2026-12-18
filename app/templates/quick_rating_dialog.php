<?php
declare(strict_types=1);

/**
 * Renderuje współdzielone okno dialogowe szybkiego oceniania filmu (1.0–10.0, krok 0.1).
 */
function render_quick_rating_dialog(string $returnUrl = 'movies.php'): string
{
    $safeReturn = e(safe_redirect_target($returnUrl, 'movies.php'));
    $csrf = csrf_field();
    $defaultVal = e(format_rating_pl(5.5));
    $minLabel = e(format_rating_pl(1.0));
    $maxLabel = e(format_rating_pl(10.0));
    $heading = e(tr('Oceń film', 'Rate movie'));
    $closeLabel = e(tr('Zamknij', 'Close'));
    $yourRating = e(tr('Twoja ocena', 'Your rating'));
    $rangeLabel = e(tr('Ustaw ocenę od 1,0 do 10,0', 'Set rating from 1.0 to 10.0'));
    $reviewLabel = e(tr('Krótka recenzja', 'Short review'));
    $optionalLabel = e(tr('(opcjonalnie)', '(optional)'));
    $reviewPlaceholder = e(tr('Opcjonalnie dopisz kilka zdań o tym filmie...', 'Optionally write a few words about this movie...'));
    $cancelLabel = e(tr('Anuluj', 'Cancel'));
    $saveLabel = e(tr('Zapisz ocenę', 'Save rating'));

    return <<<HTML
  <dialog
    id="quick-rating-dialog"
    aria-labelledby="quick-rating-title"
    aria-describedby="quick-rating-movie-title"
    class="card-surface fixed inset-x-0 top-auto bottom-0 mx-auto mb-[max(0.625rem,env(safe-area-inset-bottom))] max-h-[calc(100dvh-1.25rem)] w-[calc(100%-1.25rem)] max-w-[33.125rem] overflow-y-auto overscroll-contain rounded-[1.125rem] border-control/70 p-[1.125rem] text-ink shadow-2xl lg:inset-0 lg:m-auto lg:max-h-[calc(100dvh-2rem)] lg:rounded-[1.3125rem] lg:p-7"
  >
    <header class="flex items-start justify-between gap-3">
      <div class="min-w-0">
        <h2 id="quick-rating-title" class="text-[1.625rem] leading-tight font-bold tracking-tight lg:text-[1.875rem]">
          {$heading}
        </h2>
        <p id="quick-rating-movie-title" class="mt-1.5 text-sm text-muted wrap-anywhere lg:text-[0.9375rem]"></p>
      </div>
      <button id="quick-rating-close" type="button" aria-label="{$closeLabel}" class="grid size-11 shrink-0 place-items-center rounded-xl border border-control/60 bg-raised hover:bg-ink/8">
        <svg class="icon size-[1.4375rem]" aria-hidden="true"><use href="#icon-close"/></svg>
      </button>
    </header>

    <form id="quick-rating-form" action="rate_movie.php" method="post" class="mt-5 lg:mt-[1.375rem]">
      {$csrf}
      <input id="quick-rating-movie-id" type="hidden" name="movie_id" value="">
      <input type="hidden" name="return_url" value="{$safeReturn}">

      <label for="quick-rating-number" class="block font-semibold">{$yourRating}</label>
      <div class="mt-2 flex items-center gap-2.5">
        <input
          id="quick-rating-number"
          name="rating"
          type="text"
          inputmode="decimal"
          autocomplete="off"
          value="{$defaultVal}"
          class="auth-input h-[2.875rem] w-[7.5rem] px-3 text-[1.375rem] font-bold tabular-nums"
          aria-describedby="quick-rating-error"
        >
        <span class="text-muted">/ 10</span>
      </div>

      <label for="quick-rating-range" class="sr-only">{$rangeLabel}</label>
      <input
        id="quick-rating-range"
        type="range"
        min="1"
        max="10"
        step="0.1"
        value="5.5"
        style="--rating-fill: 50%;"
        class="rating-range mt-3.5 block h-11 w-full cursor-pointer rounded-lg disabled:cursor-default"
      >
      <div class="mt-1.5 flex justify-between px-2 text-sm text-muted" aria-hidden="true"><span>{$minLabel}</span><span>{$maxLabel}</span></div>

      <div class="mt-4">
        <label for="quick-rating-review" class="mb-1.5 block text-sm font-semibold">
          {$reviewLabel} <span class="font-normal text-muted">{$optionalLabel}</span>
        </label>
        <textarea
          id="quick-rating-review"
          name="review_text"
          rows="2"
          maxlength="2000"
          placeholder="{$reviewPlaceholder}"
          class="block w-full rounded-xl border border-control bg-raised/80 px-3.5 py-2.5 text-sm text-ink placeholder:text-muted/80"
        ></textarea>
      </div>

      <p id="quick-rating-error" role="alert" class="mt-3 text-sm leading-5 text-error empty:sr-only"></p>
      <p id="quick-rating-status" role="status" class="mt-3 text-sm leading-5 text-muted empty:sr-only"></p>

      <div class="mt-5 grid grid-cols-[1fr_1.3fr] gap-2.5 lg:mt-6 lg:gap-3">
        <button id="quick-rating-cancel" type="button" class="action action-outline min-h-12 px-2">{$cancelLabel}</button>
        <button id="quick-rating-save" type="submit" class="action action-primary min-h-12 px-2 transition-none disabled:border disabled:border-line disabled:bg-raised disabled:bg-none disabled:text-muted disabled:opacity-75">{$saveLabel}</button>
      </div>
    </form>
  </dialog>
HTML;
}
