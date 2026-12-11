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

$pageTitle = 'Film dnia — Gra MovieMatch';
$activeNav = 'game';
$searchQuery = '';
$catalogHref = 'movies.php';
$mainId = 'daily-game-content';
$extraScripts = ['js/daily-game.js'];

$afterFooterHtml = <<<'HTML'
  <dialog id="game-rules-dialog" class="rating-dialog card-surface" aria-labelledby="game-rules-title">
    <header class="flex items-start justify-between gap-3">
      <h2 id="game-rules-title" class="text-2xl font-bold tracking-tight">Jak grać w Film dnia?</h2>
      <button type="button" class="grid size-11 shrink-0 place-items-center rounded-xl border border-control/60 bg-raised hover:bg-ink/8" aria-label="Zamknij zasady" data-close-dialog>
        <svg class="icon size-6" aria-hidden="true"><use href="#icon-close"/></svg>
      </button>
    </header>

    <div id="rules-context-body" class="mt-3 grid gap-3 text-sm leading-6 text-muted">
      <p><strong class="text-ink">Tryb 1: Kontekst (Wektory ML)</strong> — codziennie o północy losowany jest tajny film dnia spośród najpopularniejszych tytułów w bazie.</p>
      <p>Wpisuj dowolne filmy. Silnik wektorowy porównuje fabułę, klimat, słowa kluczowe, obsadę, reżysera i gatunki — im <strong class="text-ink">niższy numer miejsca (bliżej #1)</strong>, tym cieplej!</p>
      <ul class="grid gap-1.5 rounded-xl border border-line/70 bg-raised/50 p-3 text-xs sm:text-sm">
        <li class="flex items-center justify-between gap-2"><span class="font-semibold text-match">#1</span><span>Trafiony film dnia!</span></li>
        <li class="flex items-center justify-between gap-2"><span class="font-semibold text-match">#2 – #300</span><span>Bardzo blisko (gorąco!)</span></li>
        <li class="flex items-center justify-between gap-2"><span class="font-semibold" style="color:#f5c56b">#301 – #1500</span><span>Dobry trop (ciepło)</span></li>
        <li class="flex items-center justify-between gap-2"><span class="font-semibold text-error">&gt; #1500</span><span>Daleko (zimno)</span></li>
      </ul>
      <p>Utknąłeś? Kliknij <strong class="text-ink">Podpowiedź</strong> — system dobierze film w połowie drogi między Twoim najlepszym strzałem a #1.</p>
    </div>

    <div id="rules-loldle-body" class="mt-3 grid gap-3 text-sm leading-6 text-muted" hidden>
      <p><strong class="text-ink">Tryb 2: Atrybuty (LoLdle)</strong> — codziennie losowany jest osobny tajny film (inny niż w trybie Kontekst).</p>
      <p>Po wpisaniu filmu każda cecha (<strong class="text-ink">Rok, Gatunki, Reżyser, Obsada, Czas trwania, Ocena TMDB</strong>) podświetla się kolorem porównującym Twój typ z tajnym filmem:</p>
      <ul class="grid gap-1.5 rounded-xl border border-line/70 bg-raised/50 p-3 text-xs sm:text-sm">
        <li class="flex items-center justify-between gap-2"><span class="font-semibold text-match">Zielony (✓)</span><span>Dokładne trafienie!</span></li>
        <li class="flex items-center justify-between gap-2"><span class="font-semibold" style="color:#f5c56b">Żółty (~)</span><span>Częściowe trafienie (wspólny gatunek / aktor / współreżyser albo blisko: rok ±5 lat, czas ±15 min, ocena ±0,5)</span></li>
        <li class="flex items-center justify-between gap-2"><span class="font-semibold text-error">Czerwony (✕)</span><span>Brak dopasowania</span></li>
        <li class="flex items-center justify-between gap-2"><span class="font-semibold text-ink">Strzałki ↑ / ↓</span><span>Szukany film ma wyższą (↑) lub niższą (↓) wartość</span></li>
      </ul>
      <p>Możesz odblokować do <strong class="text-ink">3 podpowiedzi</strong> (zarys fabuły, obsada, reżyser i pierwsza litera tytułu).</p>
    </div>

    <div class="mt-5">
      <button type="button" class="action action-primary w-full min-h-11" data-close-dialog>Zaczynamy!</button>
    </div>
  </dialog>

  <dialog id="game-giveup-dialog" class="rating-dialog card-surface" aria-labelledby="game-giveup-title" aria-describedby="game-giveup-desc">
    <h2 id="game-giveup-title" class="text-2xl font-bold tracking-tight">Poddać dzisiejszą grę?</h2>
    <p id="game-giveup-desc" class="mt-2 text-sm leading-6 text-muted">Odkryjemy dzisiejszy tajny film. Tej rozgrywki nie będzie już można kontynuować.</p>
    <div class="mt-5 grid gap-2.5 sm:grid-cols-2">
      <button type="button" class="action action-outline min-h-11" data-close-dialog autofocus>Wróć do gry</button>
      <button id="game-giveup-confirm" type="button" class="action min-h-11 border border-error bg-error text-page hover:bg-error/90">Poddaj się</button>
    </div>
  </dialog>
HTML;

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
            <h1 id="daily-game-title" class="app-title">Film dnia</h1>
            <span id="game-puzzle-badge" class="rounded-full border border-accent/40 bg-selected px-3 py-1 text-xs font-semibold text-focus sm:text-sm" hidden></span>
          </div>
          <p id="game-mode-subtitle" class="mt-1.5 text-sm leading-6 text-muted sm:text-base">
            <?= $initialMode === 'loldle'
                ? 'Zgadnij tajny film w stylu LoLdle — porównuj rok, gatunki, reżysera, obsadę, czas i ocenę!'
                : 'Zgadnij tajny film po bliskości kontekstowej wektorów — im bliżej #1, tym cieplej!' ?>
          </p>
        </div>

        <div class="flex flex-wrap items-center gap-2">
          <button id="game-rules-open" type="button" class="action action-outline min-h-11 px-3.5 text-sm">
            Jak grać?
          </button>
        </div>
      </header>

      <!-- Przełącznik trybów gry w ramach jednej zakładki „Film dnia” -->
      <div
        role="tablist"
        aria-label="Wybierz tryb gry Film dnia"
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
            <span>Kontekst</span>
            <span id="mode-status-context" class="game-mode-pill" hidden></span>
          </span>
          <span class="mt-0.5 block text-[11px] opacity-80 sm:text-xs">Bliskość wektorów ML</span>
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
            <span>Atrybuty (LoLdle)</span>
            <span id="mode-status-loldle" class="game-mode-pill" hidden></span>
          </span>
          <span class="mt-0.5 block text-[11px] opacity-80 sm:text-xs">Reżyser, gatunek, obsada, rok</span>
        </button>
      </div>

      <div id="game-metrics" class="card-surface mt-4 flex flex-wrap items-center justify-between gap-3 rounded-2xl px-4 py-3 text-sm" hidden>
        <div class="flex flex-wrap items-center gap-x-4 gap-y-1">
          <span>Próby: <strong id="game-attempts" class="text-ink tabular-nums">0</strong></span>
          <span>Podpowiedzi: <strong id="game-hints" class="text-ink tabular-nums">0</strong></span>
          <span id="game-best-wrap" hidden>Najlepszy: <strong id="game-best" class="text-match tabular-nums"></strong></span>
        </div>
        <div id="game-play-actions" class="flex flex-wrap items-center gap-2">
          <button id="game-hint-btn" type="button" class="action action-outline min-h-9 rounded-lg px-3 py-1.5 text-xs sm:text-sm disabled:opacity-50">
            Podpowiedź
          </button>
          <button id="game-giveup-open" type="button" class="action min-h-9 rounded-lg px-3 py-1.5 text-xs text-muted hover:bg-raised hover:text-error sm:text-sm disabled:opacity-50">
            Poddaj się
          </button>
        </div>
      </div>

      <p id="game-error" role="alert" class="mt-3 text-sm text-error empty:sr-only"></p>
      <p id="game-notice" role="status" class="mt-3 text-sm text-match empty:sr-only"></p>

      <div id="game-loading" class="card-surface mt-4 rounded-2xl p-6 text-center text-sm text-muted">
        Wczytywanie dzisiejszej zagadki…
      </div>

      <section id="game-input-section" aria-label="Zgadnij film" class="mt-4" hidden>
        <div class="relative">
          <label for="game-guess-input" class="sr-only">Wpisz tytuł filmu do sprawdzenia</label>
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
              placeholder="Wpisz tytuł filmu (np. Inception, Shrek, Matrix)…"
              class="h-12 min-w-0 flex-1 bg-transparent pr-4 text-base text-ink placeholder:text-muted/75 focus:outline-none"
            >
          </div>
          <ul id="game-search-dropdown" role="listbox" aria-label="Pasujące filmy" class="game-dropdown" hidden></ul>
        </div>
        <p class="mt-1.5 px-1 text-xs text-muted">
          Wybierz tytuł z listy podpowiedzi (strzałki ↑/↓ i Enter albo kliknięcie).
        </p>
      </section>

      <!-- Podpowiedzi w trybie LoLdle -->
      <section id="loldle-hints-section" aria-label="Odblokowane podpowiedzi" class="mt-4 grid gap-2" hidden></section>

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
              Brak plakatu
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
                Udostępnij wynik
              </button>
              <a id="game-solution-link" href="movies.php" class="action action-outline min-h-11 px-4 text-sm">
                Zobacz film i oceń
              </a>
              <button id="game-switch-other-btn" type="button" class="action action-outline min-h-11 px-4 text-sm" hidden></button>
            </div>
          </div>
        </div>

        <details id="game-closest-details" class="mt-5 border-t border-line/70 pt-4" hidden>
          <summary class="cursor-pointer text-sm font-semibold text-focus hover:underline">
            Zobacz 10 najbliższych filmów do hasła dnia (wektory ML)
          </summary>
          <ul id="game-closest-list" class="mt-3 grid gap-2"></ul>
        </details>
      </section>

      <!-- Widok trybu 1: Kontekst (Wektory) -->
      <section id="game-latest-section" aria-label="Ostatnio sprawdzony film" class="mt-4" hidden>
        <p id="game-latest-label" class="mb-1.5 px-1 text-xs font-semibold tracking-wide text-muted uppercase">Ostatni strzał</p>
        <div id="game-latest-slot"></div>
      </section>

      <section id="game-guesses-section" aria-labelledby="game-guesses-heading" class="mt-5" hidden>
        <div class="mb-2 flex items-center justify-between gap-2 px-1">
          <h2 id="game-guesses-heading" class="text-sm font-semibold tracking-wide text-muted uppercase">
            Twoje strzały (od najbliższego)
          </h2>
          <span id="game-total-hint" class="text-xs text-muted"></span>
        </div>
        <ul id="game-guesses-list" class="grid gap-2"></ul>
      </section>

      <!-- Widok trybu 2: Atrybuty (LoLdle) -->
      <section id="loldle-board-section" aria-labelledby="loldle-guesses-heading" class="mt-5" hidden>
        <div class="mb-3 flex flex-wrap items-center justify-between gap-2 px-1">
          <h2 id="loldle-guesses-heading" class="text-sm font-semibold tracking-wide text-muted uppercase">
            Twoje próby (od najnowszej)
          </h2>
          <div class="flex flex-wrap items-center gap-2 text-xs text-muted" aria-label="Legenda kolorów">
            <span class="inline-flex items-center gap-1"><span class="loldle-legend-dot" data-status="correct" aria-hidden="true"></span>Dobrze</span>
            <span class="inline-flex items-center gap-1"><span class="loldle-legend-dot" data-status="partial" aria-hidden="true"></span>Podobnie</span>
            <span class="inline-flex items-center gap-1"><span class="loldle-legend-dot" data-status="wrong" aria-hidden="true"></span>Źle</span>
            <span class="inline-flex items-center gap-1">↑ Wyżej · ↓ Niżej</span>
          </div>
        </div>

        <div id="loldle-header-row" class="loldle-desktop-header" hidden aria-hidden="true">
          <span>Film</span>
          <span>Rok</span>
          <span>Gatunki</span>
          <span>Reżyser</span>
          <span>Obsada</span>
          <span>Czas</span>
          <span>Ocena</span>
        </div>

        <ul id="loldle-guesses-list" class="grid gap-2.5"></ul>
      </section>

      <section id="game-stats-section" aria-labelledby="game-stats-heading" class="card-surface mt-6 rounded-2xl p-4 sm:p-5" hidden>
        <h2 id="game-stats-heading" class="text-base font-bold">Twoje statystyki</h2>
        <dl class="mt-3 grid grid-cols-2 gap-2.5 sm:grid-cols-4">
          <div class="rounded-xl border border-line/70 bg-raised/50 px-3 py-2.5 text-center">
            <dt class="text-xs text-muted">Rozegrane</dt>
            <dd id="stat-played" class="mt-0.5 text-xl font-bold tabular-nums">0</dd>
          </div>
          <div class="rounded-xl border border-line/70 bg-raised/50 px-3 py-2.5 text-center">
            <dt class="text-xs text-muted">Wygrane</dt>
            <dd id="stat-won" class="mt-0.5 text-xl font-bold text-match tabular-nums">0</dd>
          </div>
          <div class="rounded-xl border border-line/70 bg-raised/50 px-3 py-2.5 text-center">
            <dt class="text-xs text-muted">Passa dni</dt>
            <dd id="stat-streak" class="mt-0.5 text-xl font-bold text-accent tabular-nums">0</dd>
          </div>
          <div class="rounded-xl border border-line/70 bg-raised/50 px-3 py-2.5 text-center">
            <dt class="text-xs text-muted">Rekord passy</dt>
            <dd id="stat-best-streak" class="mt-0.5 text-xl font-bold tabular-nums">0</dd>
          </div>
        </dl>
      </section>

      <?php if ($user === null): ?>
        <p class="mt-5 px-1 text-center text-xs text-muted">
          Grasz jako gość — <a href="login.php?next=gra.php" class="font-semibold text-focus hover:underline">zaloguj się</a>, aby zapisywać postęp i passę dni na swoim koncie.
        </p>
      <?php endif; ?>

      <noscript>
        <div class="card-surface mt-4 rounded-2xl p-5 text-sm text-muted">
          Włącz JavaScript, aby zagrać w grę Film dnia.
        </div>
      </noscript>

      <script id="daily-game-config" type="application/json"><?= $gameConfigJson !== false ? $gameConfigJson : '{}' ?></script>
    </section>
<?php
require __DIR__ . '/templates/footer.php';
