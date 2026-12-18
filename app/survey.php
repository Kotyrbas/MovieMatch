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

    // Opcjonalny podgląd przykładowych filmów dla kroku 2 (JSON — po 5 najpopularniejszych z każdego wybranego gatunku)
    if ($_SERVER['REQUEST_METHOD'] === 'GET' && isset($_GET['sample_movies']) && $_GET['sample_movies'] === '1') {
        $requestedGenres = normalize_genre_ids($_GET['genres'] ?? [], $validGenreIds);
        $sampleMovies = fetch_onboarding_sample_movies($pdo, $requestedGenres, 5);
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
            if ($choiceClean === 'very_liked') {
                $parsedMovieResponses[$movieId] = ['seen' => 1, 'liked' => 1, 'reaction_score' => 2];
                $movieResponsesInput[$movieId] = 'very_liked';
            } elseif ($choiceClean === 'liked') {
                $parsedMovieResponses[$movieId] = ['seen' => 1, 'liked' => 1, 'reaction_score' => 1];
                $movieResponsesInput[$movieId] = 'liked';
            } elseif ($choiceClean === 'disliked') {
                $parsedMovieResponses[$movieId] = ['seen' => 1, 'liked' => 0, 'reaction_score' => -1];
                $movieResponsesInput[$movieId] = 'disliked';
            } elseif ($choiceClean === 'very_disliked') {
                $parsedMovieResponses[$movieId] = ['seen' => 1, 'liked' => 0, 'reaction_score' => -2];
                $movieResponsesInput[$movieId] = 'very_disliked';
            } elseif ($choiceClean === 'unseen' || $choiceClean === 'no_opinion') {
                $parsedMovieResponses[$movieId] = ['seen' => 0, 'liked' => null, 'reaction_score' => 0];
                $movieResponsesInput[$movieId] = 'unseen';
            }
        }

        if (!verify_csrf($csrf)) {
            $statusMessage = tr(
                'Sesja formularza wygasła. Odśwież stronę i spróbuj ponownie.',
                'Your form session has expired. Refresh the page and try again.'
            );
            $statusTone = 'error';
            if (wants_json()) {
                json_response(['ok' => false, 'message' => $statusMessage], 403);
            }
        } elseif (count($selectedGenreIds) < 3) {
            $statusMessage = tr(
                'Wybierz co najmniej 3 ulubione gatunki, aby zapisać preferencje.',
                'Select at least 3 favorite genres to save your preferences.'
            );
            $statusTone = 'error';
            if (wants_json()) {
                json_response(['ok' => false, 'message' => $statusMessage], 422);
            }
        } else {
            save_onboarding_survey($pdo, $user['id'], $selectedGenreIds, $parsedMovieResponses);

            // Fail-safe przeliczenie wektora użytkownika po COMMIT transakcji SQL
            $mlRecomputed = false;
            try {
                $mlRecomputed = ml_recompute_user($user['id']);
            } catch (Throwable $mlException) {
                error_log('MovieMatch survey.php ML recompute error: ' . $mlException->getMessage());
            }
            if (!$mlRecomputed) {
                try {
                    $invalidateStmt = $pdo->prepare('DELETE FROM user_vectors WHERE user_id = ?');
                    $invalidateStmt->execute([$user['id']]);
                } catch (PDOException $invalidateException) {
                    error_log('MovieMatch survey.php user_vectors invalidate error: ' . $invalidateException->getMessage());
                }
            }

            $redirectAfterSurvey = isset($_SESSION['onboarding_next']) && is_string($_SESSION['onboarding_next'])
                ? safe_redirect_target($_SESSION['onboarding_next'], 'index.php')
                : 'index.php';
            unset($_SESSION['onboarding_next']);

            set_flash(
                'survey_success',
                tr(
                    'Preferencje zostały zapisane. Oto dopasowane propozycje dla Ciebie.',
                    'Your preferences have been saved. Here are recommendations tailored for you.'
                )
            );

            if (wants_json()) {
                json_response([
                    'ok' => true,
                    'redirect' => $redirectAfterSurvey,
                ]);
            }

            header('Location: ' . $redirectAfterSurvey);
            exit;
        }
    }
} catch (Throwable $exception) {
    error_log('MovieMatch survey.php error: ' . $exception->getMessage());
    $dbError = true;
    $statusMessage = tr(
        'Nie udało się przetworzyć ankiety. Spróbuj ponownie za chwilę.',
        'Unable to process the survey right now. Please try again in a moment.'
    );
    $statusTone = 'error';
    if (wants_json()) {
        json_response(['ok' => false, 'message' => $statusMessage], 500);
    }
}

$selectedSet = array_flip($selectedGenreIds);
$selectedCount = count($selectedGenreIds);
$statusClass = $statusTone === 'error' ? 'text-error' : 'text-muted';

$pageTitle = tr('Twoje preferencje filmowe — MovieMatch', 'Your movie preferences — MovieMatch');
$authExtraScripts = ($dbError && $genres === [])
    ? []
    : ['js/movie-posters.js', 'js/survey-movie-options.js', 'js/survey.js'];
require __DIR__ . '/templates/auth_header.php';
?>
    <?php if ($dbError && $genres === []): ?>
      <section aria-labelledby="survey-title" class="card-surface auth-card">
        <h1 id="survey-title" class="auth-title"><?= e(tr('Twoje preferencje filmowe', 'Your movie preferences')) ?></h1>
        <p id="survey-status" role="status" class="mt-4 text-sm leading-5 text-error"><?= e($statusMessage) ?></p>
        <a href="survey.php" class="action action-outline mt-4 w-full"><?= e(tr('Spróbuj ponownie', 'Try again')) ?></a>
      </section>
    <?php else: ?>
      <form id="survey-form" action="survey.php" method="post" data-user-id="<?= e((string) $user['id']) ?>">
        <?= csrf_field() ?>

        <section id="survey-genre-step" aria-labelledby="survey-title" class="card-surface auth-card">
          <div class="flex items-center justify-between gap-2">
            <p class="text-sm font-semibold text-accent"><?= e(tr('Krok 1 z 2', 'Step 1 of 2')) ?></p>
            <p class="text-xs text-muted"><?= e(tr('Konto:', 'Account:')) ?> <strong class="text-ink"><?= e($user['username']) ?></strong></p>
          </div>
          <h1 id="survey-title" class="auth-title mt-1.5"><?= e(tr('Twoje ulubione gatunki', 'Your favorite genres')) ?></h1>
          <p id="survey-genre-instruction" class="mt-2 text-muted"><?= e(tr('Wybierz co najmniej 3 gatunki.', 'Select at least 3 genres.')) ?></p>
          <p id="survey-counter" role="status" class="mt-1 text-sm font-semibold text-focus"><?= e(tr('Wybrano :count z 3', 'Selected :count of 3', ['count' => $selectedCount])) ?></p>
          <p id="survey-status" role="alert" class="mt-2 text-sm leading-5 <?= e($statusClass) ?> empty:sr-only"><?= e($statusMessage) ?></p>

          <fieldset class="mt-4 min-w-0" aria-describedby="survey-genre-instruction">
            <legend class="sr-only"><?= e(tr('Ulubione gatunki filmowe', 'Favorite movie genres')) ?></legend>
            <div class="grid grid-cols-2 gap-2 sm:grid-cols-3">
              <?php foreach ($genres as $genre): ?>
                <?php $genreId = (int) $genre['id']; ?>
                <label class="survey-genre">
                  <input
                    type="checkbox"
                    name="genre_ids[]"
                    value="<?= e((string) $genreId) ?>"
                    class="sr-only"
                    <?= isset($selectedSet[$genreId]) ? 'checked' : '' ?>
                  >
                  <span><?= e($genre['name']) ?></span>
                  <span data-genre-check aria-hidden="true">✓</span>
                </label>
              <?php endforeach; ?>
            </div>
          </fieldset>

          <button id="survey-next" type="button" class="action action-primary mt-5 min-h-12 w-full disabled:opacity-60 sm:w-auto sm:min-w-36" disabled hidden><?= e(tr('Dalej', 'Next')) ?></button>
          <noscript>
            <p class="mt-4 text-sm text-muted"><?= e(tr('Włącz JavaScript, aby odpowiedzieć na pytania o filmy. Możesz zapisać same gatunki.', 'Enable JavaScript to rate sample movies. You can still save just your genres.')) ?></p>
            <button type="submit" class="action action-primary mt-3 min-h-12 w-full sm:w-auto"><?= e(tr('Zapisz gatunki', 'Save genres')) ?></button>
          </noscript>
        </section>

        <section id="survey-film-step" aria-labelledby="survey-film-title" class="card-surface auth-card" hidden>
          <p class="mb-1.5 text-sm font-semibold text-accent"><?= e(tr('Krok 2 z 2 · opcjonalny', 'Step 2 of 2 · optional')) ?></p>
          <h1 id="survey-film-title" class="auth-title" tabindex="-1"><?= e(tr('Preferencje filmowe', 'Movie preferences')) ?></h1>
          <p class="mt-2 text-muted"><?= e(tr('Odpowiedz przy dowolnych filmach. Możesz zostawić wszystkie bez odpowiedzi.', 'Rate any movies you know. You can leave all of them unanswered.')) ?></p>
          <div class="mt-4 flex flex-wrap gap-2">
            <button id="survey-back" type="button" class="action action-outline w-full disabled:opacity-60 sm:w-auto"><?= e(tr('Wróć do gatunków', 'Back to genres')) ?></button>
            <button id="survey-skip" type="button" class="action w-full text-focus hover:bg-raised disabled:opacity-60 sm:w-auto"><?= e(tr('Pomiń opinie i zapisz', 'Skip ratings and save')) ?></button>
          </div>
          <p id="survey-save-status" class="mt-2 text-sm text-muted empty:sr-only" role="status" tabindex="-1"></p>
          <p id="survey-save-error" class="mt-2 text-sm text-error empty:sr-only" role="alert" tabindex="-1"></p>
          <p id="survey-movies-status" class="mt-3 text-sm text-muted empty:sr-only" role="status"></p>
          <button id="survey-retry" type="button" class="action action-outline mt-2 disabled:opacity-60" hidden><?= e(tr('Ponów wczytywanie filmów', 'Retry loading movies')) ?></button>
          <fieldset id="survey-film-fields" class="min-w-0">
            <legend class="sr-only"><?= e(tr('Opinie o filmach', 'Movie ratings')) ?></legend>
            <ul id="survey-movies-list" class="mt-4 grid gap-3" aria-label="<?= e(tr('Filmy z wybranych gatunków', 'Movies from selected genres')) ?>"></ul>
            <button id="survey-submit" type="submit" class="action action-primary mt-5 min-h-12 w-full disabled:opacity-60 sm:w-auto"><?= e(tr('Zapisz preferencje', 'Save preferences')) ?></button>
          </fieldset>
        </section>
      </form>
      <div class="mt-4 flex justify-center">
        <form action="logout.php" method="post">
          <?= csrf_field() ?>
          <button type="submit" class="text-sm text-muted underline underline-offset-4 hover:text-accent"><?= e(tr('Wyloguj się i dokończ później', 'Sign out and finish later')) ?></button>
        </form>
      </div>
    <?php endif; ?>
<?php
require __DIR__ . '/templates/auth_footer.php';
