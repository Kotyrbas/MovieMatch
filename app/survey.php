<?php
declare(strict_types=1);

require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/config/auth.php';
require_once __DIR__ . '/config/movies_repository.php';
require_once __DIR__ . '/config/ml_client.php';

start_session();
$user = require_login('survey.php');

$genres = [];
$selectedGenreIds = [];
$movieResponsesInput = [];
$statusMessage = '';
$statusTone = 'muted';
$dbError = false;

try {
    $pdo = get_db();

    // Jednorazowość ankiety (FR-01 KA-1): ukończona ankieta przekierowuje na stronę główną.
    if (is_onboarding_completed($pdo, $user['id'])) {
        if (wants_json()) {
            json_response(['ok' => true, 'redirect' => 'index.php']);
        }
        header('Location: index.php');
        exit;
    }

    $genres = fetch_all_genres($pdo);
    $validGenreIds = array_map(static fn(array $genre): int => (int) $genre['id'], $genres);

    // Opcjonalny podgląd przykładowych filmów dla kroku 2 (JSON)
    if ($_SERVER['REQUEST_METHOD'] === 'GET' && isset($_GET['sample_movies']) && $_GET['sample_movies'] === '1') {
        $requestedGenres = normalize_genre_ids($_GET['genres'] ?? [], $validGenreIds);
        $sampleMovies = fetch_onboarding_sample_movies($pdo, $requestedGenres, 6);
        json_response([
            'ok' => true,
            'movies' => $sampleMovies,
        ]);
    }

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $csrf = isset($_POST['csrf_token']) && is_string($_POST['csrf_token']) ? $_POST['csrf_token'] : null;
        $selectedGenreIds = normalize_genre_ids($_POST['genre_ids'] ?? [], $validGenreIds);

        $rawMovieResponses = isset($_POST['movie_responses']) && is_array($_POST['movie_responses'])
            ? $_POST['movie_responses']
            : [];
        $parsedMovieResponses = [];

        foreach ($rawMovieResponses as $rawMovieId => $choice) {
            if (!is_string($choice)) {
                continue;
            }
            $movieIdStr = (string) $rawMovieId;
            if (!ctype_digit($movieIdStr) || (int) $movieIdStr <= 0) {
                continue;
            }
            $movieId = (int) $movieIdStr;
            $choiceClean = trim($choice);
            if ($choiceClean === 'liked') {
                $parsedMovieResponses[$movieId] = ['seen' => 1, 'liked' => 1];
                $movieResponsesInput[$movieId] = 'liked';
            } elseif ($choiceClean === 'disliked') {
                $parsedMovieResponses[$movieId] = ['seen' => 1, 'liked' => 0];
                $movieResponsesInput[$movieId] = 'disliked';
            } elseif ($choiceClean === 'unseen') {
                $parsedMovieResponses[$movieId] = ['seen' => 0, 'liked' => null];
                $movieResponsesInput[$movieId] = 'unseen';
            }
        }

        if (!verify_csrf($csrf)) {
            $statusMessage = 'Sesja formularza wygasła. Odśwież stronę i spróbuj ponownie.';
            $statusTone = 'error';
            if (wants_json()) {
                json_response(['ok' => false, 'message' => $statusMessage], 403);
            }
        } elseif (count($selectedGenreIds) < 3) {
            $statusMessage = 'Wybierz co najmniej 3 ulubione gatunki, aby zapisać preferencje.';
            $statusTone = 'error';
            if (wants_json()) {
                json_response(['ok' => false, 'message' => $statusMessage], 422);
            }
        } else {
            save_onboarding_survey($pdo, $user['id'], $selectedGenreIds, $parsedMovieResponses);

            // Fail-safe przeliczenie wektora użytkownika po COMMIT transakcji SQL
            ml_recompute_user($user['id']);

            set_flash('survey_success', 'Preferencje zostały zapisane. Oto dopasowana propozycja dla Ciebie.');

            if (wants_json()) {
                json_response([
                    'ok' => true,
                    'redirect' => 'index.php',
                ]);
            }

            header('Location: index.php');
            exit;
        }
    }
} catch (Throwable $exception) {
    error_log('MovieMatch survey.php error: ' . $exception->getMessage());
    $dbError = true;
    $statusMessage = 'Nie udało się przetworzyć ankiety. Spróbuj ponownie za chwilę.';
    $statusTone = 'error';
    if (wants_json()) {
        json_response(['ok' => false, 'message' => $statusMessage], 500);
    }
}

$selectedSet = array_flip($selectedGenreIds);
$selectedCount = count($selectedGenreIds);
$statusClass = $statusTone === 'error' ? 'text-error' : 'text-muted';

$pageTitle = 'Twoje ulubione gatunki — MovieMatch';
$authScript = 'js/survey.js';
require __DIR__ . '/templates/auth_header.php';
?>
    <section aria-labelledby="survey-title" class="card-surface auth-card">
      <h1 id="survey-title" class="auth-title">Twoje ulubione gatunki</h1>
      <p id="survey-counter" role="status" class="mt-2 text-base leading-6 text-muted">
        Wybierz co najmniej 3 gatunki (wybrano: <?= e((string) $selectedCount) ?>/3)
      </p>

      <?php if ($dbError && $genres === []): ?>
        <p id="survey-status" role="status" class="mt-4 text-sm leading-5 text-error"><?= e($statusMessage) ?></p>
        <a href="survey.php" class="action action-outline mt-4 w-full">Spróbuj ponownie</a>
      <?php else: ?>
        <form id="survey-form" action="survey.php" method="post" novalidate class="mt-6 grid gap-4 md:mt-8">
          <?= csrf_field() ?>

          <fieldset class="min-w-0">
            <legend class="sr-only">Ulubione gatunki filmów</legend>
            <div id="survey-genre-grid" class="grid grid-cols-2 gap-3">
              <?php foreach ($genres as $genre): ?>
                <?php
                $genreId = (int) $genre['id'];
                $isChecked = isset($selectedSet[$genreId]);
                $tileClasses = $isChecked
                    ? 'border-transparent bg-accent text-on-accent'
                    : 'border-control bg-raised text-ink hover:bg-ink/8';
                ?>
                <label
                  data-genre-tile
                  class="flex min-h-12 cursor-pointer items-center justify-between gap-2 rounded-xl border px-4 py-2 text-base font-semibold <?= $tileClasses ?>"
                >
                  <input
                    type="checkbox"
                    name="genre_ids[]"
                    value="<?= e((string) $genreId) ?>"
                    class="sr-only"
                    data-genre-checkbox
                    <?= $isChecked ? 'checked' : '' ?>
                  >
                  <span class="min-w-0 wrap-anywhere"><?= e($genre['name']) ?></span>
                  <span data-genre-check aria-hidden="true" class="shrink-0 font-bold"<?= $isChecked ? '' : ' hidden' ?>>✓</span>
                </label>
              <?php endforeach; ?>
            </div>
          </fieldset>

          <section id="survey-movies-section" aria-labelledby="survey-movies-title" class="mt-2 rounded-2xl border border-line bg-page p-4" hidden>
            <div class="flex items-start justify-between gap-3">
              <div>
                <h2 id="survey-movies-title" class="text-xl leading-tight font-bold">Znasz któryś z tych filmów?</h2>
                <p class="mt-1 text-sm text-muted">Krok opcjonalny — pomoże jeszcze lepiej dopasować pierwsze propozycje.</p>
              </div>
              <button id="survey-movies-hide" type="button" class="action min-h-11 px-3 text-sm text-focus hover:bg-raised">Ukryj</button>
            </div>
            <p id="survey-movies-status" role="status" class="mt-3 text-sm text-muted empty:sr-only"></p>
            <ul id="survey-movies-list" class="mt-3 grid gap-3"></ul>
          </section>

          <div class="mt-2 grid gap-2.5">
            <button id="survey-submit" type="submit" class="action action-primary min-h-12 w-full text-lg md:min-h-14 disabled:opacity-60">
              Zapisz preferencje
            </button>
            <button id="survey-load-movies" type="button" class="action action-outline min-h-12 w-full text-base">
              Opcjonalnie: oceń kilka przykładowych filmów
            </button>
          </div>
        </form>

        <p id="survey-status" role="status" class="mt-4 text-sm leading-5 <?= e($statusClass) ?> empty:sr-only"><?= e($statusMessage) ?></p>
      <?php endif; ?>
    </section>
<?php
require __DIR__ . '/templates/auth_footer.php';
