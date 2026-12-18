<?php
declare(strict_types=1);

require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/config/auth.php';
require_once __DIR__ . '/config/profile_repository.php';
require_once __DIR__ . '/config/social_repository.php';
require_once __DIR__ . '/config/watchlist_repository.php';

start_session();
$viewer = current_user();

$requestedUsername = isset($_GET['u']) && is_string($_GET['u']) ? trim($_GET['u']) : '';
$requestedId = isset($_GET['id']) && is_string($_GET['id']) && ctype_digit(trim($_GET['id'])) ? (int) trim($_GET['id']) : 0;

if ($requestedUsername === '' && $requestedId <= 0) {
    $viewer = require_login(
        'profile.php',
        false,
        tr('Zaloguj się, aby zobaczyć swój profil.', 'Sign in to view your profile.')
    );
}

$profile = null;
$recentRatings = [];
$watchlistPreview = [];
$watchlistCount = 0;
$friendStatus = null; // null | 'friends' | 'outgoing' | 'incoming' | 'none'
$loadError = null;
$notFound = false;

try {
    $pdo = get_db();

    if ($requestedUsername !== '') {
        $profile = fetch_user_profile_by_username($pdo, $requestedUsername);
    } elseif ($requestedId > 0) {
        $profile = fetch_user_profile_by_id($pdo, $requestedId);
    } elseif ($viewer !== null) {
        $profile = fetch_user_profile_by_id($pdo, $viewer['id']);
    }

    if ($profile === null) {
        $notFound = true;
        http_response_code(404);
    } else {
        $recentRatings = fetch_user_recent_ratings_for_profile($pdo, (int) $profile['id'], 6);
        try {
            $watchlistCount = count_user_watchlist($pdo, (int) $profile['id']);
            $watchlistPreview = fetch_user_watchlist($pdo, (int) $profile['id'], 'date_desc', false, 6);
        } catch (Throwable) {
            $watchlistCount = 0;
            $watchlistPreview = [];
        }

        if ($viewer !== null && (int) $viewer['id'] !== (int) $profile['id']) {
            try {
                $low = min((int) $viewer['id'], (int) $profile['id']);
                $high = max((int) $viewer['id'], (int) $profile['id']);
                $fStmt = $pdo->prepare('
                    SELECT status, requester_id
                    FROM friendships
                    WHERE user_low_id = ? AND user_high_id = ?
                    LIMIT 1
                ');
                $fStmt->execute([$low, $high]);
                $fRow = $fStmt->fetch();
                if ($fRow === false) {
                    $friendStatus = 'none';
                } elseif ((string) $fRow['status'] === 'accepted') {
                    $friendStatus = 'friends';
                } elseif ((int) $fRow['requester_id'] === (int) $viewer['id']) {
                    $friendStatus = 'outgoing';
                } else {
                    $friendStatus = 'incoming';
                }
            } catch (PDOException) {
                $friendStatus = null;
            }
        }
    }
} catch (PDOException $exception) {
    error_log('MovieMatch profile.php DB error: ' . $exception->getMessage());
    $loadError = tr(
        'Nie udało się wczytać profilu użytkownika. Spróbuj ponownie za chwilę.',
        'Unable to load the user profile. Please try again in a moment.'
    );
}

$isOwnProfile = $viewer !== null && $profile !== null && (int) $viewer['id'] === (int) $profile['id'];
$flashSuccess = get_flash('profile_success');
$flashFriendsNotice = get_flash('friends_notice');
$flashFriendsError = get_flash('friends_error');

$joinedFormatted = '';
if ($profile !== null && $profile['created_at'] !== '') {
    try {
        $joinedFormatted = (new DateTimeImmutable((string) $profile['created_at']))->format(is_english() ? 'M j, Y' : 'd.m.Y');
    } catch (Exception) {
        $joinedFormatted = (string) $profile['created_at'];
    }
}

$socialCards = [];
if ($profile !== null) {
    if ($profile['facebook_url'] !== '') {
        $socialCards[] = [
            'platform' => 'facebook',
            'name' => 'Facebook',
            'icon' => '#icon-facebook',
            'url' => (string) $profile['facebook_url'],
            'label' => format_social_display_label('facebook', (string) $profile['facebook_url']),
            'copy_only' => false,
        ];
    }
    if ($profile['instagram_url'] !== '') {
        $socialCards[] = [
            'platform' => 'instagram',
            'name' => 'Instagram',
            'icon' => '#icon-instagram',
            'url' => (string) $profile['instagram_url'],
            'label' => format_social_display_label('instagram', (string) $profile['instagram_url']),
            'copy_only' => false,
        ];
    }
    if ($profile['steam_url'] !== '') {
        $socialCards[] = [
            'platform' => 'steam',
            'name' => 'Steam',
            'icon' => '#icon-steam',
            'url' => (string) $profile['steam_url'],
            'label' => format_social_display_label('steam', (string) $profile['steam_url']),
            'copy_only' => false,
        ];
    }
    if ($profile['discord_handle'] !== '') {
        $discordVal = (string) $profile['discord_handle'];
        $isDiscordUrl = (bool) preg_match('#^https?://#i', $discordVal);
        $socialCards[] = [
            'platform' => 'discord',
            'name' => 'Discord',
            'icon' => '#icon-discord',
            'url' => $isDiscordUrl ? $discordVal : '',
            'label' => format_social_display_label('discord', $discordVal),
            'copy_only' => !$isDiscordUrl,
        ];
    }
}

$headingName = $profile !== null
    ? ($profile['display_name'] !== '' ? (string) $profile['display_name'] : (string) $profile['username'])
    : tr('Profil użytkownika', 'User profile');

$pageTitle = $profile !== null
    ? tr(':name — Profil MovieMatch', ':name — MovieMatch Profile', ['name' => $headingName])
    : tr('Profil — MovieMatch', 'Profile — MovieMatch');
$activeNav = $isOwnProfile ? 'profile' : 'friends';
$searchQuery = '';
$catalogHref = 'movies.php';
$mainId = 'profile-content';
$extraScripts = ['js/profile-edit.js'];

require __DIR__ . '/templates/header.php';
?>
    <section aria-labelledby="profile-title" class="max-w-4xl">
      <?php if ($flashSuccess !== null): ?>
        <p role="status" class="mb-4 rounded-xl border border-match/40 bg-match/10 px-4 py-3 text-sm font-medium text-match">
          <?= e($flashSuccess) ?>
        </p>
      <?php endif; ?>

      <?php if ($flashFriendsNotice !== null): ?>
        <p role="status" class="mb-4 rounded-xl border border-match/40 bg-match/10 px-4 py-3 text-sm font-medium text-match">
          <?= e($flashFriendsNotice) ?>
        </p>
      <?php endif; ?>

      <?php if ($flashFriendsError !== null): ?>
        <p role="alert" class="mb-4 rounded-xl border border-error/40 bg-error/10 px-4 py-3 text-sm font-medium text-error">
          <?= e($flashFriendsError) ?>
        </p>
      <?php endif; ?>

      <?php if ($loadError !== null): ?>
        <div class="card-surface rounded-2xl p-5">
          <h1 id="profile-title" class="app-title"><?= e(tr('Profil', 'Profile')) ?></h1>
          <p class="mt-3 text-sm text-error"><?= e($loadError) ?></p>
          <a href="index.php" class="action action-outline mt-4"><?= e(tr('Wróć na stronę główną', 'Back to home')) ?></a>
        </div>
      <?php elseif ($notFound || $profile === null): ?>
        <div class="card-surface rounded-2xl p-6 text-center">
          <h1 id="profile-title" class="app-title"><?= e(tr('Nie znaleziono profilu', 'Profile not found')) ?></h1>
          <p class="mt-2 text-sm text-muted"><?= e(tr('Taki użytkownik nie istnieje lub jego konto zostało dezaktywowane.', 'This user does not exist or their account has been deactivated.')) ?></p>
          <div class="mt-5 flex justify-center gap-3">
            <a href="friends.php" class="action action-outline"><?= e(tr('Przejdź do znajomych', 'Go to friends')) ?></a>
            <a href="index.php" class="action action-primary"><?= e(tr('Strona główna', 'Home')) ?></a>
          </div>
        </div>
      <?php else: ?>
        <!-- Główna karta profilu -->
        <article class="card-surface overflow-hidden rounded-2xl">
          <div class="h-24 bg-gradient-to-r from-selected via-raised to-selected/70 sm:h-28"></div>
          <div class="px-5 pb-6 sm:px-6">
            <div class="-mt-12 flex flex-col gap-4 sm:-mt-14 sm:flex-row sm:items-end sm:justify-between">
              <div class="flex flex-col gap-3 sm:flex-row sm:items-end sm:gap-4">
                <?php if ($profile['avatar_url'] !== null): ?>
                  <img
                    src="<?= e((string) $profile['avatar_url']) ?>"
                    alt="<?= e(tr('Zdjęcie profilowe: :name', 'Profile picture: :name', ['name' => $headingName])) ?>"
                    width="112"
                    height="112"
                    class="size-24 shrink-0 rounded-full border-4 border-surface bg-raised object-cover shadow-lg sm:size-28"
                  >
                <?php else: ?>
                  <div
                    aria-hidden="true"
                    class="grid size-24 shrink-0 place-items-center rounded-full border-4 border-surface bg-selected text-3xl font-bold text-accent shadow-lg sm:size-28 sm:text-4xl"
                  >
                    <?= e((string) $profile['avatar_initial']) ?>
                  </div>
                <?php endif; ?>

                <div class="min-w-0 pb-1">
                  <h1 id="profile-title" tabindex="-1" class="text-2xl font-bold tracking-tight text-ink wrap-anywhere sm:text-3xl">
                    <?= e($headingName) ?>
                  </h1>
                  <p class="text-sm text-muted wrap-anywhere">@<?= e((string) $profile['username']) ?></p>
                </div>
              </div>

              <div class="flex flex-wrap items-center gap-2 pb-1">
                <?php if ($isOwnProfile): ?>
                  <a href="edit_profile.php" class="action action-primary min-h-11 px-4 text-sm">
                    <svg class="icon size-4" aria-hidden="true"><use href="#icon-edit"/></svg>
                    <?= e(tr('Edytuj profil', 'Edit profile')) ?>
                  </a>
                  <a href="account.php" class="action action-outline min-h-11 px-3.5 text-sm">
                    <svg class="icon size-4" aria-hidden="true"><use href="#icon-settings"/></svg>
                    <?= e(tr('Konto', 'Account')) ?>
                  </a>
                <?php elseif ($viewer !== null): ?>
                  <?php if ($friendStatus === 'friends'): ?>
                    <span class="rounded-xl border border-match/40 bg-selected px-3.5 py-2 text-xs font-semibold text-match">
                      <?= e(tr('Znajomy', 'Friend')) ?>
                    </span>
                  <?php elseif ($friendStatus === 'outgoing'): ?>
                    <span class="rounded-xl border border-line bg-raised px-3.5 py-2 text-xs text-muted">
                      <?= e(tr('Zaproszenie wysłane', 'Request sent')) ?>
                    </span>
                  <?php elseif ($friendStatus === 'incoming'): ?>
                    <a href="friends.php" class="action action-primary min-h-10 px-4 text-xs">
                      <?= e(tr('Odpowiedz na zaproszenie', 'Respond to request')) ?>
                    </a>
                  <?php elseif ($friendStatus === 'none'): ?>
                    <form action="api/friends.php" method="post">
                      <?= csrf_field() ?>
                      <input type="hidden" name="action" value="send_request">
                      <input type="hidden" name="identifier" value="<?= e((string) $profile['username']) ?>">
                      <input type="hidden" name="return_to" value="<?= e('profile.php?u=' . rawurlencode((string) $profile['username'])) ?>">
                      <button type="submit" class="action action-primary min-h-10 px-4 text-xs">
                        <svg class="icon size-4" aria-hidden="true"><use href="#icon-user-plus"/></svg>
                        <?= e(tr('Dodaj do znajomych', 'Add friend')) ?>
                      </button>
                    </form>
                  <?php endif; ?>
                <?php endif; ?>
              </div>
            </div>

            <!-- Szybkie dane / tagi profilu -->
            <dl class="mt-5 flex flex-wrap gap-2.5 text-xs sm:text-sm">
              <?php if ($profile['age'] !== null): ?>
                <div class="rounded-full border border-line bg-raised/80 px-3.5 py-1.5">
                  <dt class="inline text-muted"><?= e(tr('Wiek: ', 'Age: ')) ?></dt>
                  <dd class="inline font-semibold text-ink"><?= e(tr(':age lat', ':age years old', ['age' => (string) $profile['age']])) ?></dd>
                </div>
              <?php endif; ?>

              <?php if ($profile['location'] !== ''): ?>
                <div class="rounded-full border border-line bg-raised/80 px-3.5 py-1.5">
                  <dt class="inline text-muted"><?= e(tr('Lokalizacja: ', 'Location: ')) ?></dt>
                  <dd class="inline font-semibold text-ink"><?= e((string) $profile['location']) ?></dd>
                </div>
              <?php endif; ?>

              <?php if ($profile['favorite_genre'] !== ''): ?>
                <div class="rounded-full border border-accent/40 bg-selected/70 px-3.5 py-1.5">
                  <dt class="inline text-muted"><?= e(tr('Klimat filmowy: ', 'Movie vibe: ')) ?></dt>
                  <dd class="inline font-semibold text-focus"><?= e((string) $profile['favorite_genre']) ?></dd>
                </div>
              <?php endif; ?>

              <div class="rounded-full border border-line bg-raised/80 px-3.5 py-1.5">
                <dt class="inline text-muted"><?= e(tr('Ocenione filmy: ', 'Rated movies: ')) ?></dt>
                <dd class="inline font-semibold text-ink"><?= e(format_int_localized((int) $profile['rated_movies_count'])) ?></dd>
              </div>

              <div class="rounded-full border border-line bg-raised/80 px-3.5 py-1.5">
                <dt class="inline text-muted"><?= e(tr('Do obejrzenia: ', 'Watchlist: ')) ?></dt>
                <dd class="inline font-semibold text-ink"><?= e(format_int_localized((int) $watchlistCount)) ?></dd>
              </div>

              <?php if ($joinedFormatted !== ''): ?>
                <div class="rounded-full border border-line bg-raised/80 px-3.5 py-1.5">
                  <dt class="inline text-muted"><?= e(tr('W MovieMatch od: ', 'Member since: ')) ?></dt>
                  <dd class="inline font-semibold text-ink"><?= e($joinedFormatted) ?></dd>
                </div>
              <?php endif; ?>
            </dl>

            <!-- Opis / O mnie -->
            <div class="mt-6 border-t border-line/70 pt-5">
              <h2 class="text-sm font-semibold tracking-wide text-muted uppercase"><?= e(tr('O mnie', 'About me')) ?></h2>
              <?php if ($profile['bio'] !== ''): ?>
                <p class="mt-2 whitespace-pre-line text-sm leading-6 text-ink sm:text-base"><?= e((string) $profile['bio']) ?></p>
              <?php else: ?>
                <p class="mt-2 text-sm text-muted">
                  <?= e($isOwnProfile
                      ? tr(
                          'Nie dodałeś/aś jeszcze opisu. Kliknij „Edytuj profil”, aby napisać kilka słów o sobie i swoich ulubionych filmach.',
                          'You haven’t added a bio yet. Click "Edit profile" to share a few words about yourself and your favorite movies.'
                      )
                      : tr(
                          'Ten użytkownik nie uzupełnił jeszcze swojego opisu.',
                          'This user hasn’t added a bio yet.'
                      )) ?>
                </p>
              <?php endif; ?>
            </div>

            <!-- Odnośniki społecznościowe (Facebook, Instagram, Steam, Discord) -->
            <div class="mt-6 border-t border-line/70 pt-5">
              <h2 class="text-sm font-semibold tracking-wide text-muted uppercase"><?= e(tr('Profile i kontakt', 'Profiles & contact')) ?></h2>
              <?php if ($socialCards !== []): ?>
                <div class="mt-3 grid gap-2.5 sm:grid-cols-2">
                  <?php foreach ($socialCards as $card): ?>
                    <?php if ($card['copy_only']): ?>
                      <button
                        type="button"
                        data-copy-social="<?= e($card['label']) ?>"
                        class="flex items-center justify-between gap-3 rounded-xl border border-line bg-raised/80 px-4 py-3 text-left transition hover:border-accent/60 hover:bg-raised"
                      >
                        <span class="flex min-w-0 items-center gap-3">
                          <svg class="icon size-5 shrink-0 text-accent" aria-hidden="true"><use href="<?= e($card['icon']) ?>"/></svg>
                          <span class="min-w-0">
                            <span class="block text-xs text-muted"><?= e($card['name']) ?></span>
                            <span class="block truncate text-sm font-semibold text-ink"><?= e($card['label']) ?></span>
                          </span>
                        </span>
                        <span data-copy-feedback class="shrink-0 text-xs font-medium text-accent"><?= e(tr('Kopiuj', 'Copy')) ?></span>
                      </button>
                    <?php else: ?>
                      <a
                        href="<?= e($card['url']) ?>"
                        target="_blank"
                        rel="noopener noreferrer"
                        class="flex items-center justify-between gap-3 rounded-xl border border-line bg-raised/80 px-4 py-3 transition hover:border-accent/60 hover:bg-raised"
                      >
                        <span class="flex min-w-0 items-center gap-3">
                          <svg class="icon size-5 shrink-0 text-accent" aria-hidden="true"><use href="<?= e($card['icon']) ?>"/></svg>
                          <span class="min-w-0">
                            <span class="block text-xs text-muted"><?= e($card['name']) ?></span>
                            <span class="block truncate text-sm font-semibold text-ink"><?= e($card['label']) ?></span>
                          </span>
                        </span>
                        <svg class="icon size-4 shrink-0 text-muted" aria-hidden="true"><use href="#icon-chevron"/></svg>
                      </a>
                    <?php endif; ?>
                  <?php endforeach; ?>
                </div>
              <?php else: ?>
                <p class="mt-2 text-sm text-muted">
                  <?= e($isOwnProfile
                      ? tr(
                          'Dodaj linki do Facebooka, Instagrama, Steama lub swój nick Discord w edycji profilu.',
                          'Add links to Facebook, Instagram, Steam, or your Discord handle in Edit profile.'
                      )
                      : tr(
                          'Brak podpiętych linków społecznościowych.',
                          'No social links connected.'
                      )) ?>
                </p>
              <?php endif; ?>
            </div>
          </div>
        </article>

        <!-- Lista do obejrzenia (Watchlista) -->
        <section aria-labelledby="profile-watchlist-title" class="card-surface mt-5 rounded-2xl p-5 sm:p-6">
          <div class="flex flex-wrap items-center justify-between gap-2">
            <h2 id="profile-watchlist-title" class="text-xl font-bold text-ink"><?= e(tr('Do obejrzenia (:count)', 'Watchlist (:count)', ['count' => format_int_localized((int) $watchlistCount)])) ?></h2>
            <?php if ($isOwnProfile): ?>
              <a href="watchlist.php" class="text-sm font-semibold text-accent hover:underline"><?= e(tr('Zobacz całą listę', 'View full list')) ?></a>
            <?php endif; ?>
          </div>

          <?php if ($watchlistPreview === []): ?>
            <p class="mt-3 text-sm text-muted">
              <?= e($isOwnProfile
                  ? tr(
                      'Nie masz jeszcze żadnych filmów na liście do obejrzenia. Dodaj je w katalogu lub na stronie filmu.',
                      'You don’t have any movies on your watchlist yet. Add some from the catalog or a movie page.'
                  )
                  : tr(
                      'Ten użytkownik nie ma jeszcze żadnych filmów na liście do obejrzenia.',
                      'This user doesn’t have any movies on their watchlist yet.'
                  )) ?>
            </p>
          <?php else: ?>
            <ul class="mt-4 grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
              <?php foreach ($watchlistPreview as $wItem): ?>
                <li class="rounded-xl border border-line/80 bg-raised/60 p-3">
                  <a href="<?= e('movie.php?id=' . $wItem['id']) ?>" class="flex items-start gap-3">
                    <?php if ($wItem['poster'] !== null): ?>
                      <img
                        src="<?= e((string) $wItem['poster']) ?>"
                        alt="<?= e($wItem['title']) ?>"
                        loading="lazy"
                        decoding="async"
                        class="aspect-[2/3] w-14 shrink-0 rounded-lg border border-line/70 object-cover object-center"
                      >
                    <?php else: ?>
                      <div class="grid aspect-[2/3] w-14 shrink-0 place-items-center rounded-lg border border-line/70 bg-page text-xs text-muted">
                        <?= e(tr('Brak', 'N/A')) ?>
                      </div>
                    <?php endif; ?>
                    <div class="min-w-0 flex-1">
                      <p class="line-clamp-2 text-sm font-semibold text-ink"><?= e($wItem['title']) ?></p>
                      <?php if ($wItem['release_year'] !== null): ?>
                        <p class="mt-0.5 text-xs text-muted"><?= e((string) $wItem['release_year']) ?></p>
                      <?php endif; ?>
                      <?php if ($wItem['vote_average_formatted'] !== null && $wItem['vote_count'] > 0): ?>
                        <p class="mt-1.5 inline-flex items-center gap-1 rounded-md bg-selected px-2 py-0.5 text-xs font-bold text-accent">
                          TMDB ★ <?= e($wItem['vote_average_formatted']) ?>
                        </p>
                      <?php endif; ?>
                    </div>
                  </a>
                </li>
              <?php endforeach; ?>
            </ul>
          <?php endif; ?>
        </section>

        <!-- Ostatnio ocenione filmy -->
        <section aria-labelledby="profile-ratings-title" class="card-surface mt-5 rounded-2xl p-5 sm:p-6">
          <div class="flex flex-wrap items-center justify-between gap-2">
            <h2 id="profile-ratings-title" class="text-xl font-bold text-ink"><?= e(tr('Ostatnio ocenione filmy', 'Recently rated movies')) ?></h2>
            <?php if ($isOwnProfile): ?>
              <a href="my_reviews.php" class="text-sm font-semibold text-accent hover:underline"><?= e(tr('Zobacz moje recenzje', 'View my reviews')) ?></a>
            <?php endif; ?>
          </div>

          <?php if ($recentRatings === []): ?>
            <p class="mt-3 text-sm text-muted"><?= e(tr('Brak ocenionych filmów.', 'No rated movies yet.')) ?></p>
          <?php else: ?>
            <ul class="mt-4 grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
              <?php foreach ($recentRatings as $item): ?>
                <li class="rounded-xl border border-line/80 bg-raised/60 p-3">
                  <a href="<?= e('movie.php?id=' . $item['movie_id']) ?>" class="flex items-start gap-3">
                    <?php if ($item['poster_url'] !== null): ?>
                      <img
                        src="<?= e((string) $item['poster_url']) ?>"
                        alt="<?= e($item['title']) ?>"
                        loading="lazy"
                        decoding="async"
                        class="aspect-[2/3] w-14 shrink-0 rounded-lg border border-line/70 object-cover object-center"
                      >
                    <?php else: ?>
                      <div class="grid aspect-[2/3] w-14 shrink-0 place-items-center rounded-lg border border-line/70 bg-page text-xs text-muted">
                        <?= e(tr('Brak', 'N/A')) ?>
                      </div>
                    <?php endif; ?>
                    <div class="min-w-0 flex-1">
                      <p class="line-clamp-2 text-sm font-semibold text-ink"><?= e($item['title']) ?></p>
                      <?php if ($item['release_year'] !== null): ?>
                        <p class="mt-0.5 text-xs text-muted"><?= e((string) $item['release_year']) ?></p>
                      <?php endif; ?>
                      <p class="mt-1.5 inline-flex items-center gap-1 rounded-md bg-selected px-2 py-0.5 text-xs font-bold text-accent">
                        ★ <?= e($item['rating_formatted']) ?>/10
                      </p>
                      <?php if ($item['review_text'] !== ''): ?>
                        <p class="mt-1.5 line-clamp-2 text-xs leading-5 text-muted"><?= e($item['review_text']) ?></p>
                      <?php endif; ?>
                    </div>
                  </a>
                </li>
              <?php endforeach; ?>
            </ul>
          <?php endif; ?>
        </section>
      <?php endif; ?>
    </section>
<?php
require __DIR__ . '/templates/footer.php';
