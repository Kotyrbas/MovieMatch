<?php
declare(strict_types=1);

require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/config/auth.php';
require_once __DIR__ . '/config/daily_game_repository.php';

start_session();
$user = current_user();

$rawMode = isset($_GET['mode']) && is_string($_GET['mode']) ? trim($_GET['mode']) : 'context';
$initialMode = $rawMode === 'loldle' ? 'loldle' : 'context';

$gameConfigJson = json_encode(
    [
        'csrfToken' => csrf_token(),
        'authenticated' => $user !== null,
        'apiUrl' => 'api/daily_game.php',
        'initialMode' => $initialMode,
    ],
    JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP
);

$pageTitle = tr('Film dnia — Gra MovieMatch', 'Movie of the Day — MovieMatch Game');
$activeNav = 'game';
$searchQuery = '';
$catalogHref = 'movies.php';
$mainId = 'daily-game-content';
$extraScripts = ['js/daily-game.js'];

ob_start();
?>
  <dialog id="game-rules-dialog" class="rating-dialog card-surface" aria-labelledby="game-rules-title">
    <header class="flex items-start justify-between gap-3">
      <h2 id="game-rules-title" class="text-2xl font-bold tracking-tight"><?= e(tr('Jak grać w Film dnia?', 'How to play Movie of the Day?')) ?></h2>
      <button type="button" class="grid size-11 shrink-0 place-items-center rounded-xl border border-control/60 bg-raised hover:bg-ink/8" aria-label="<?= e(tr('Zamknij zasady', 'Close rules')) ?>" data-close-dialog>
        <svg class="icon size-6" aria-hidden="true"><use href="#icon-close"/></svg>
      </button>
    </header>

    <div id="rules-context-body" class="mt-3 grid gap-3 text-sm leading-6 text-muted">
      <p><strong class="text-ink"><?= e(tr('Tryb 1: Kontekst (Wektory ML)', 'Mode 1: Context (ML Vectors)')) ?></strong> — <?= e(tr('codziennie o północy losowany jest tajny film dnia spośród najpopularniejszych tytułów w bazie.', 'every day at midnight, a secret movie of the day is picked from the most popular titles in the database.')) ?></p>
      <p><?= e(tr('Wpisuj dowolne filmy. Silnik wektorowy porównuje fabułę, klimat, słowa kluczowe, obsadę, reżysera i gatunki — im ', 'Type any movies you like. The vector engine compares plot, mood, keywords, cast, director, and genres — the ')) ?><strong class="text-ink"><?= e(tr('niższy numer miejsca (bliżej #1)', 'lower the rank number (closer to #1)')) ?></strong><?= e(tr(', tym cieplej!', ', the warmer you are!')) ?></p>
      <ul class="grid gap-1.5 rounded-xl border border-line/70 bg-raised/50 p-3 text-xs sm:text-sm">
        <li class="flex items-center justify-between gap-2"><span class="font-semibold text-match">#1</span><span><?= e(tr('Trafiony film dnia!', 'Movie of the day found!')) ?></span></li>
        <li class="flex items-center justify-between gap-2"><span class="font-semibold text-match">#2 – #300</span><span><?= e(tr('Bardzo blisko (gorąco!)', 'Very close (hot!)')) ?></span></li>
        <li class="flex items-center justify-between gap-2"><span class="font-semibold" style="color:var(--color-warm)">#301 – #1500</span><span><?= e(tr('Dobry trop (ciepło)', 'Good track (warm)')) ?></span></li>
        <li class="flex items-center justify-between gap-2"><span class="font-semibold text-error">&gt; #1500</span><span><?= e(tr('Daleko (zimno)', 'Far away (cold)')) ?></span></li>
      </ul>
      <p><?= e(tr('Utknąłeś? Kliknij ', 'Stuck? Click ')) ?><strong class="text-ink"><?= e(tr('Podpowiedź', 'Hint')) ?></strong><?= e(tr(' — system dobierze film w połowie drogi między Twoim najlepszym strzałem a #1.', ' — the system will pick a movie halfway between your best guess and #1.')) ?></p>
    </div>

    <div id="rules-loldle-body" class="mt-3 grid gap-3 text-sm leading-6 text-muted" hidden>
      <p><strong class="text-ink"><?= e(tr('Tryb 2: Atrybuty (LoLdle)', 'Mode 2: Attributes (LoLdle)')) ?></strong> — <?= e(tr('codziennie losowany jest osobny tajny film (inny niż w trybie Kontekst).', 'a separate secret movie is picked every day (different from Context mode).')) ?></p>
      <p><?= e(tr('Po wpisaniu filmu każda cecha (', 'After guessing a movie, each attribute (')) ?><strong class="text-ink"><?= e(tr('Rok, Gatunki, Reżyser, Obsada, Czas trwania, Ocena TMDB', 'Year, Genres, Director, Cast, Runtime, TMDB Rating')) ?></strong><?= e(tr(') podświetla się kolorem porównującym Twój typ z tajnym filmem:', ') lights up with a color comparing your guess against the secret movie:')) ?></p>
      <ul class="grid gap-1.5 rounded-xl border border-line/70 bg-raised/50 p-3 text-xs sm:text-sm">
        <li class="flex items-center justify-between gap-2"><span class="font-semibold text-match"><?= e(tr('Zielony (✓)', 'Green (✓)')) ?></span><span><?= e(tr('Dokładne trafienie!', 'Exact match!')) ?></span></li>
        <li class="flex items-center justify-between gap-2"><span class="font-semibold" style="color:#f5c56b"><?= e(tr('Żółty (~)', 'Yellow (~)')) ?></span><span><?= e(tr('Częściowe trafienie (wspólny gatunek / aktor / współreżyser albo blisko: rok ±5 lat, czas ±15 min, ocena ±0,5)', 'Partial match (shared genre / actor / co-director, or close: year ±5 yrs, runtime ±15 min, rating ±0.5)')) ?></span></li>
        <li class="flex items-center justify-between gap-2"><span class="font-semibold text-error"><?= e(tr('Czerwony (✕)', 'Red (✕)')) ?></span><span><?= e(tr('Brak dopasowania', 'No match')) ?></span></li>
        <li class="flex items-center justify-between gap-2"><span class="font-semibold text-ink"><?= e(tr('Strzałki ↑ / ↓', 'Arrows ↑ / ↓')) ?></span><span><?= e(tr('Szukany film ma wyższą (↑) lub niższą (↓) wartość', 'The secret movie has a higher (↑) or lower (↓) value')) ?></span></li>
      </ul>
      <p><?= e(tr('Możesz odblokować do ', 'You can unlock up to ')) ?><strong class="text-ink"><?= e(tr('3 podpowiedzi', '3 hints')) ?></strong><?= e(tr(' (zarys fabuły, obsada, reżyser i pierwsza litera tytułu).', ' (plot overview, cast, director, and first letter of the title).')) ?></p>
    </div>

    <div class="mt-5">
      <button type="button" class="action action-primary w-full min-h-11" data-close-dialog><?= e(tr('Zaczynamy!', "Let's play!")) ?></button>
    </div>
  </dialog>

  <dialog id="game-giveup-dialog" class="rating-dialog card-surface" aria-labelledby="game-giveup-title" aria-describedby="game-giveup-desc">
    <h2 id="game-giveup-title" class="text-2xl font-bold tracking-tight"><?= e(tr('Poddać dzisiejszą grę?', "Give up today's game?")) ?></h2>
    <p id="game-giveup-desc" class="mt-2 text-sm leading-6 text-muted"><?= e(tr('Odkryjemy dzisiejszy tajny film. Tej rozgrywki nie będzie już można kontynuować.', "We will reveal today's secret movie. You won't be able to continue this round.")) ?></p>
    <div class="mt-5 grid gap-2.5 sm:grid-cols-2">
      <button type="button" class="action action-outline min-h-11" data-close-dialog autofocus><?= e(tr('Wróć do gry', 'Back to game')) ?></button>
      <button id="game-giveup-confirm" type="button" class="action min-h-11 border border-error bg-error text-page hover:bg-error/90"><?= e(tr('Poddaj się', 'Give up')) ?></button>
    </div>
  </dialog>
<?php
$afterFooterHtml = (string) ob_get_clean();

require __DIR__ . '/templates/header.php';
?>
    <section
      id="daily-game"
      aria-labelledby="daily-game-title"
      class="mx-auto <?= $initialMode === 'loldle' ? 'max-w-5xl' : 'max-w-2xl' ?>"
    >
      <header class="flex flex-wrap items-start justify-between gap-3 px-1">
        <div class="min-w-0">
          <div class="flex flex-wrap items-center gap-2">
            <h1 id="daily-game-title" class="app-title"><?= e(tr('Film dnia', 'Movie of the Day')) ?></h1>
            <span id="game-puzzle-badge" class="rounded-full border border-accent/40 bg-selected px-3 py-1 text-xs font-semibold text-focus sm:text-sm" hidden></span>
          </div>
          <p id="game-mode-subtitle" class="mt-1.5 text-sm leading-6 text-muted sm:text-base">
            <?= e($initialMode === 'loldle'
                ? tr('Zgadnij tajny film w stylu LoLdle — porównuj rok, gatunki, reżysera, obsadę, czas i ocenę!', 'Guess the secret movie LoLdle-style — compare year, genres, director, cast, runtime, and rating!')
                : tr('Zgadnij tajny film po bliskości kontekstowej wektorów — im bliżej #1, tym cieplej!', 'Guess the secret movie by contextual vector similarity — the closer to #1, the warmer!')) ?>
          </p>
        </div>

        <div class="flex flex-wrap items-center gap-2">
          <button id="game-rules-open" type="button" class="action action-outline min-h-11 px-3.5 text-sm">
            <?= e(tr('Jak grać?', 'How to play?')) ?>
          </button>
        </div>
      </header>

      <!-- Przełącznik trybów gry w ramach jednej zakładki „Film dnia” -->
      <div
        role="tablist"
        aria-label="<?= e(tr('Wybierz tryb gry Film dnia', 'Choose Movie of the Day game mode')) ?>"
        class="card-surface mt-4 grid grid-cols-2 gap-2 rounded-2xl p-1.5"
      >
        <button
          id="mode-tab-context"
          type="button"
          role="tab"
          data-game-mode="context"
          aria-selected="<?= $initialMode === 'context' ? 'true' : 'false' ?>"
          class="game-mode-tab"
        >
          <span class="flex items-center justify-center gap-1.5 font-bold">
            <span><?= e(tr('Kontekst', 'Context')) ?></span>
            <span id="mode-status-context" class="game-mode-pill" hidden></span>
          </span>
          <span class="mt-0.5 block text-[11px] opacity-80 sm:text-xs"><?= e(tr('Bliskość wektorów ML', 'ML vector similarity')) ?></span>
        </button>

        <button
          id="mode-tab-loldle"
          type="button"
          role="tab"
          data-game-mode="loldle"
          aria-selected="<?= $initialMode === 'loldle' ? 'true' : 'false' ?>"
          class="game-mode-tab"
        >
          <span class="flex items-center justify-center gap-1.5 font-bold">
            <span><?= e(tr('Atrybuty (LoLdle)', 'Attributes (LoLdle)')) ?></span>
            <span id="mode-status-loldle" class="game-mode-pill" hidden></span>
          </span>
          <span class="mt-0.5 block text-[11px] opacity-80 sm:text-xs"><?= e(tr('Reżyser, gatunek, obsada, rok', 'Director, genre, cast, year')) ?></span>
        </button>
      </div>

      <div id="game-metrics" class="card-surface mt-4 flex flex-wrap items-center justify-between gap-3 rounded-2xl px-4 py-3 text-sm" hidden>
        <div class="flex flex-wrap items-center gap-x-4 gap-y-1">
          <span><?= e(tr('Próby:', 'Attempts:')) ?> <strong id="game-attempts" class="text-ink tabular-nums">0</strong></span>
          <span><?= e(tr('Podpowiedzi:', 'Hints:')) ?> <strong id="game-hints" class="text-ink tabular-nums">0</strong></span>
          <span id="game-best-wrap" hidden><?= e(tr('Najlepszy:', 'Best:')) ?> <strong id="game-best" class="text-match tabular-nums"></strong></span>
        </div>
        <div id="game-play-actions" class="flex flex-wrap items-center gap-2">
          <button id="game-hint-btn" type="button" class="action action-outline min-h-9 rounded-lg px-3 py-1.5 text-xs sm:text-sm disabled:opacity-50">
            <?= e(tr('Podpowiedź', 'Hint')) ?>
          </button>
          <button id="game-giveup-open" type="button" class="action min-h-9 rounded-lg px-3 py-1.5 text-xs text-muted hover:bg-raised hover:text-error sm:text-sm disabled:opacity-50">
            <?= e(tr('Poddaj się', 'Give up')) ?>
          </button>
        </div>
      </div>

      <p id="game-error" role="alert" class="mt-3 text-sm text-error empty:sr-only"></p>
      <p id="game-notice" role="status" class="mt-3 text-sm text-match empty:sr-only"></p>

      <div id="game-loading" class="card-surface mt-4 rounded-2xl p-6 text-center text-sm text-muted">
        <?= e(tr('Wczytywanie dzisiejszej zagadki…', "Loading today's puzzle…")) ?>
      </div>

      <section id="game-input-section" aria-label="<?= e(tr('Zgadnij film', 'Guess a movie')) ?>" class="mt-4" hidden>
        <div class="relative">
          <label for="game-guess-input" class="sr-only"><?= e(tr('Wpisz tytuł filmu do sprawdzenia', 'Enter a movie title to check')) ?></label>
          <div class="flex items-center rounded-xl border border-control bg-raised/90 focus-within:border-accent">
            <span class="grid size-12 shrink-0 place-items-center text-muted" aria-hidden="true">
              <svg class="icon size-5"><use href="#icon-search"/></svg>
            </span>
            <input
              id="game-guess-input"
              type="search"
              autocomplete="off"
              maxlength="120"
              role="combobox"
              aria-autocomplete="list"
              aria-expanded="false"
              aria-controls="game-search-dropdown"
              placeholder="<?= e(tr('Wpisz tytuł filmu (np. Inception, Shrek, Matrix)…', 'Enter a movie title (e.g. Inception, Shrek, Matrix)…')) ?>"
              class="h-12 min-w-0 flex-1 bg-transparent pr-4 text-base text-ink placeholder:text-muted/75 focus:outline-none"
            >
          </div>
          <ul id="game-search-dropdown" role="listbox" aria-label="<?= e(tr('Pasujące filmy', 'Matching movies')) ?>" class="game-dropdown" hidden></ul>
        </div>
        <p class="mt-1.5 px-1 text-xs text-muted">
          <?= e(tr('Wybierz tytuł z listy podpowiedzi (strzałki ↑/↓ i Enter albo kliknięcie).', 'Pick a title from the suggestions (↑/↓ arrows and Enter, or click).')) ?>
        </p>
      </section>

      <!-- Podpowiedzi w trybie LoLdle -->
      <section id="loldle-hints-section" aria-label="<?= e(tr('Odblokowane podpowiedzi', 'Unlocked hints')) ?>" class="mt-4 grid gap-2" hidden></section>

      <!-- Karta rozwiązania (wspólna dla obu trybów) -->
      <section id="game-solution-card" aria-labelledby="game-solution-heading" class="card-surface mt-5 overflow-hidden rounded-2xl p-4 sm:p-6" hidden>
        <div class="flex flex-wrap items-center justify-between gap-2">
          <h2 id="game-solution-heading" tabindex="-1" class="text-xl font-bold sm:text-2xl"></h2>
          <p id="game-countdown" class="text-xs font-medium text-muted tabular-nums sm:text-sm"></p>
        </div>

        <div class="mt-4 grid items-start gap-4 sm:grid-cols-[8.5rem_minmax(0,1fr)] sm:gap-5">
          <div class="relative mx-auto grid aspect-[2/3] w-32 shrink-0 place-items-center overflow-hidden rounded-xl bg-raised sm:mx-0 sm:w-full">
            <div id="game-solution-poster-fallback" class="grid justify-items-center gap-1.5 text-xs text-muted">
              <svg class="icon size-7 text-accent" aria-hidden="true"><use href="#icon-film"/></svg>
              <?= e(tr('Brak plakatu', 'No poster')) ?>
            </div>
            <img id="game-solution-poster" alt="" width="200" height="300" class="movie-poster" hidden>
          </div>

          <div class="min-w-0">
            <h3 id="game-solution-title" class="text-xl leading-tight font-bold sm:text-2xl"></h3>
            <p id="game-solution-meta" class="mt-1 text-sm text-muted"></p>
            <p id="game-solution-director" class="mt-1 text-xs text-muted" hidden></p>
            <p id="game-solution-overview" class="mt-2.5 text-sm leading-6 text-ink/90"></p>

            <div class="mt-4 flex flex-wrap gap-2.5">
              <button id="game-share-btn" type="button" class="action action-primary min-h-11 px-4 text-sm">
                <?= e(tr('Udostępnij wynik', 'Share result')) ?>
              </button>
              <a id="game-solution-link" href="movies.php" class="action action-outline min-h-11 px-4 text-sm">
                <?= e(tr('Zobacz film i oceń', 'View movie & rate')) ?>
              </a>
              <button id="game-switch-other-btn" type="button" class="action action-outline min-h-11 px-4 text-sm" hidden></button>
            </div>
          </div>
        </div>

        <details id="game-closest-details" class="mt-5 border-t border-line/70 pt-4" hidden>
          <summary class="cursor-pointer text-sm font-semibold text-focus hover:underline">
            <?= e(tr('Zobacz 10 najbliższych filmów do hasła dnia (wektory ML)', "View 10 closest movies to today's answer (ML vectors)")) ?>
          </summary>
          <ul id="game-closest-list" class="mt-3 grid gap-2"></ul>
        </details>
      </section>

      <!-- Widok trybu 1: Kontekst (Wektory) -->
      <section id="game-latest-section" aria-label="<?= e(tr('Ostatnio sprawdzony film', 'Last guessed movie')) ?>" class="mt-4" hidden>
        <p id="game-latest-label" class="mb-1.5 px-1 text-xs font-semibold tracking-wide text-muted uppercase"><?= e(tr('Ostatni strzał', 'Latest guess')) ?></p>
        <div id="game-latest-slot"></div>
      </section>

      <section id="game-guesses-section" aria-labelledby="game-guesses-heading" class="mt-5" hidden>
        <div class="mb-2 flex items-center justify-between gap-2 px-1">
          <h2 id="game-guesses-heading" class="text-sm font-semibold tracking-wide text-muted uppercase">
            <?= e(tr('Twoje strzały (od najbliższego)', 'Your guesses (closest first)')) ?>
          </h2>
          <span id="game-total-hint" class="text-xs text-muted"></span>
        </div>
        <ul id="game-guesses-list" class="grid gap-2"></ul>
      </section>

      <!-- Widok trybu 2: Atrybuty (LoLdle) -->
      <section id="loldle-board-section" aria-labelledby="loldle-guesses-heading" class="mt-5" hidden>
        <div class="mb-3 flex flex-wrap items-center justify-between gap-2 px-1">
          <h2 id="loldle-guesses-heading" class="text-sm font-semibold tracking-wide text-muted uppercase">
            <?= e(tr('Twoje próby (od najnowszej)', 'Your attempts (newest first)')) ?>
          </h2>
          <div class="flex flex-wrap items-center gap-2 text-xs text-muted" aria-label="<?= e(tr('Legenda kolorów', 'Color legend')) ?>">
            <span class="inline-flex items-center gap-1"><span class="loldle-legend-dot" data-status="correct" aria-hidden="true"></span><?= e(tr('Dobrze', 'Exact')) ?></span>
            <span class="inline-flex items-center gap-1"><span class="loldle-legend-dot" data-status="partial" aria-hidden="true"></span><?= e(tr('Podobnie', 'Close')) ?></span>
            <span class="inline-flex items-center gap-1"><span class="loldle-legend-dot" data-status="wrong" aria-hidden="true"></span><?= e(tr('Źle', 'Miss')) ?></span>
            <span class="inline-flex items-center gap-1"><?= e(tr('↑ Wyżej · ↓ Niżej', '↑ Higher · ↓ Lower')) ?></span>
          </div>
        </div>

        <div id="loldle-header-row" class="loldle-desktop-header" hidden aria-hidden="true">
          <span><?= e(tr('Film', 'Movie')) ?></span>
          <span><?= e(tr('Rok', 'Year')) ?></span>
          <span><?= e(tr('Gatunki', 'Genres')) ?></span>
          <span><?= e(tr('Reżyser', 'Director')) ?></span>
          <span><?= e(tr('Obsada', 'Cast')) ?></span>
          <span><?= e(tr('Czas', 'Runtime')) ?></span>
          <span><?= e(tr('Ocena', 'Rating')) ?></span>
        </div>

        <ul id="loldle-guesses-list" class="grid gap-2.5"></ul>
      </section>

      <section id="game-stats-section" aria-labelledby="game-stats-heading" class="card-surface mt-6 rounded-2xl p-4 sm:p-5" hidden>
        <h2 id="game-stats-heading" class="text-base font-bold"><?= e(tr('Twoje statystyki', 'Your stats')) ?></h2>
        <dl class="mt-3 grid grid-cols-2 gap-2.5 sm:grid-cols-4">
          <div class="rounded-xl border border-line/70 bg-raised/50 px-3 py-2.5 text-center">
            <dt class="text-xs text-muted"><?= e(tr('Rozegrane', 'Played')) ?></dt>
            <dd id="stat-played" class="mt-0.5 text-xl font-bold tabular-nums">0</dd>
          </div>
          <div class="rounded-xl border border-line/70 bg-raised/50 px-3 py-2.5 text-center">
            <dt class="text-xs text-muted"><?= e(tr('Wygrane', 'Won')) ?></dt>
            <dd id="stat-won" class="mt-0.5 text-xl font-bold text-match tabular-nums">0</dd>
          </div>
          <div class="rounded-xl border border-line/70 bg-raised/50 px-3 py-2.5 text-center">
            <dt class="text-xs text-muted"><?= e(tr('Passa dni', 'Day streak')) ?></dt>
            <dd id="stat-streak" class="mt-0.5 text-xl font-bold text-accent tabular-nums">0</dd>
          </div>
          <div class="rounded-xl border border-line/70 bg-raised/50 px-3 py-2.5 text-center">
            <dt class="text-xs text-muted"><?= e(tr('Rekord passy', 'Best streak')) ?></dt>
            <dd id="stat-best-streak" class="mt-0.5 text-xl font-bold tabular-nums">0</dd>
          </div>
        </dl>
      </section>

      <?php if ($user === null): ?>
        <p class="mt-5 px-1 text-center text-xs text-muted">
          <?= e(tr('Grasz jako gość — ', 'Playing as guest — ')) ?><a href="login.php?next=gra.php" class="font-semibold text-focus hover:underline"><?= e(tr('zaloguj się', 'log in')) ?></a><?= e(tr(', aby zapisywać postęp i passę dni na swoim koncie.', ' to save your progress and day streak to your account.')) ?>
        </p>
      <?php endif; ?>

      <noscript>
        <div class="card-surface mt-4 rounded-2xl p-5 text-sm text-muted">
          <?= e(tr('Włącz JavaScript, aby zagrać w grę Film dnia.', 'Enable JavaScript to play Movie of the Day.')) ?>
        </div>
      </noscript>

      <script id="daily-game-config" type="application/json"><?= $gameConfigJson !== false ? $gameConfigJson : '{}' ?></script>
    </section>
<?php
require __DIR__ . '/templates/footer.php';
