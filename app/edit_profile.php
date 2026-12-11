<?php
declare(strict_types=1);

require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/config/auth.php';
require_once __DIR__ . '/config/profile_repository.php';

start_session();
$user = require_login('edit_profile.php', false, 'Zaloguj się, aby edytować swój profil.');

$profile = null;
$dbError = false;
$statusMessage = '';
$statusIsError = false;
$errors = [
    'avatar' => '',
    'display_name' => '',
    'age' => '',
    'location' => '',
    'favorite_genre' => '',
    'bio' => '',
    'facebook_url' => '',
    'instagram_url' => '',
    'steam_url' => '',
    'discord_handle' => '',
];

$formValues = [
    'display_name' => '',
    'age' => '',
    'location' => '',
    'favorite_genre' => '',
    'bio' => '',
    'facebook_url' => '',
    'instagram_url' => '',
    'steam_url' => '',
    'discord_handle' => '',
];

try {
    $pdo = get_db();
    $profile = fetch_user_profile_by_id($pdo, $user['id']);

    if ($profile !== null) {
        $formValues = [
            'display_name' => (string) $profile['display_name'],
            'age' => $profile['age'] !== null ? (string) $profile['age'] : '',
            'location' => (string) $profile['location'],
            'favorite_genre' => (string) $profile['favorite_genre'],
            'bio' => (string) $profile['bio'],
            'facebook_url' => (string) $profile['facebook_url'],
            'instagram_url' => (string) $profile['instagram_url'],
            'steam_url' => (string) $profile['steam_url'],
            'discord_handle' => (string) $profile['discord_handle'],
        ];
    }

    if ($_SERVER['REQUEST_METHOD'] === 'POST' && $profile !== null) {
        $csrf = isset($_POST['csrf_token']) && is_string($_POST['csrf_token']) ? $_POST['csrf_token'] : null;

        foreach (array_keys($formValues) as $fieldKey) {
            if (isset($_POST[$fieldKey]) && is_string($_POST[$fieldKey])) {
                $formValues[$fieldKey] = trim($_POST[$fieldKey]);
            }
        }

        if (!verify_csrf($csrf)) {
            $statusMessage = 'Sesja formularza wygasła. Odśwież stronę i spróbuj ponownie.';
            $statusIsError = true;
        } else {
            $removeAvatar = isset($_POST['remove_avatar']) && $_POST['remove_avatar'] === '1';
            $avatarFile = isset($_FILES['avatar']) && is_array($_FILES['avatar']) ? $_FILES['avatar'] : null;

            $result = validate_and_save_user_profile($pdo, $user['id'], $_POST, $avatarFile, $removeAvatar);
            $errors = $result['errors'];

            if ($result['ok']) {
                set_flash('profile_success', $result['message']);
                header('Location: profile.php');
                exit;
            }

            $statusMessage = $result['message'];
            $statusIsError = true;
            $profile = fetch_user_profile_by_id($pdo, $user['id']);
        }
    }
} catch (PDOException $exception) {
    error_log('MovieMatch edit_profile.php DB error: ' . $exception->getMessage());
    $dbError = true;
    $statusMessage = 'Nie udało się zapisać zmian z powodu błędu bazy danych.';
    $statusIsError = true;
}

$pageTitle = 'Edytuj profil — MovieMatch';
$activeNav = 'account';
$searchQuery = '';
$catalogHref = 'movies.php';
$mainId = 'edit-profile-content';
$extraScripts = ['js/profile-edit.js'];

require __DIR__ . '/templates/header.php';
?>
    <section aria-labelledby="edit-profile-title" class="max-w-3xl">
      <div class="flex flex-wrap items-center justify-between gap-3 px-1 lg:px-2">
        <div>
          <h1 id="edit-profile-title" tabindex="-1" class="app-title">Edytuj profil</h1>
          <p class="mt-1.5 text-sm text-muted lg:text-base">
            Ustaw zdjęcie profilowe, opis, podstawowe informacje oraz odnośniki do swoich kont społecznościowych.
          </p>
        </div>
        <a href="profile.php" class="action action-outline min-h-11 px-4 text-sm">
          <svg class="icon size-4" aria-hidden="true"><use href="#icon-arrow-left"/></svg>
          Zobacz profil
        </a>
      </div>

      <?php if ($statusMessage !== ''): ?>
        <p role="alert" class="mt-4 rounded-xl border <?= $statusIsError ? 'border-error/40 bg-error/10 text-error' : 'border-match/40 bg-match/10 text-match' ?> px-4 py-3 text-sm font-medium">
          <?= e($statusMessage) ?>
        </p>
      <?php endif; ?>

      <?php if ($dbError || $profile === null): ?>
        <div class="card-surface mt-5 rounded-2xl p-5">
          <p class="text-sm text-error">Nie udało się wczytać formularza edycji profilu.</p>
          <a href="profile.php" class="action action-outline mt-3">Wróć do profilu</a>
        </div>
      <?php else: ?>
        <form action="edit_profile.php" method="post" enctype="multipart/form-data" novalidate class="mt-5 grid gap-5 lg:mt-6">
          <?= csrf_field() ?>

          <!-- Zdjęcie profilowe -->
          <section aria-labelledby="edit-avatar-title" class="card-surface rounded-2xl p-5 lg:p-6">
            <h2 id="edit-avatar-title" class="text-lg font-bold text-ink">Zdjęcie profilowe</h2>
            <p class="mt-1 text-xs leading-5 text-muted sm:text-sm">
              Format JPG, PNG lub WebP, maksymalnie 2 MB. Zdjęcie zostanie automatycznie przycięte do kwadratu.
            </p>

            <div class="mt-4 flex flex-col gap-4 sm:flex-row sm:items-center">
              <div class="relative shrink-0">
                <img
                  id="avatar-preview-img"
                  src="<?= $profile['avatar_url'] !== null ? e((string) $profile['avatar_url']) : '' ?>"
                  alt="Podgląd zdjęcia profilowego"
                  width="96"
                  height="96"
                  class="size-24 rounded-full border-2 border-line bg-raised object-cover"<?= $profile['avatar_url'] === null ? ' hidden' : '' ?>
                >
                <div
                  id="avatar-preview-fallback"
                  aria-hidden="true"
                  class="grid size-24 place-items-center rounded-full border-2 border-line bg-selected text-3xl font-bold text-accent"<?= $profile['avatar_url'] !== null ? ' hidden' : '' ?>
                >
                  <?= e((string) $profile['avatar_initial']) ?>
                </div>
              </div>

              <div class="min-w-0 flex-1 grid gap-2.5">
                <label for="profile-avatar-input" class="sr-only">Wybierz zdjęcie profilowe</label>
                <input
                  id="profile-avatar-input"
                  name="avatar"
                  type="file"
                  accept="image/jpeg,image/png,image/webp"
                  class="block w-full cursor-pointer rounded-xl border border-control/70 bg-raised px-3 py-2.5 text-sm text-muted file:mr-3 file:rounded-lg file:border-0 file:bg-accent file:px-3.5 file:py-1.5 file:text-xs file:font-semibold file:text-on-accent hover:file:bg-focus"
                >
                <?php if ($profile['avatar_url'] !== null): ?>
                  <label class="inline-flex cursor-pointer items-center gap-2 text-xs text-muted hover:text-ink">
                    <input id="profile-remove-avatar" type="checkbox" name="remove_avatar" value="1" class="size-4 accent-error">
                    <span>Usuń obecne zdjęcie profilowe po zapisaniu</span>
                  </label>
                <?php endif; ?>
                <p id="avatar-upload-error" role="alert" class="text-sm text-error"<?= $errors['avatar'] === '' ? ' hidden' : '' ?>><?= e($errors['avatar']) ?></p>
              </div>
            </div>
          </section>

          <!-- Podstawowe informacje i opis -->
          <section aria-labelledby="edit-about-title" class="card-surface rounded-2xl p-5 lg:p-6">
            <h2 id="edit-about-title" class="text-lg font-bold text-ink">O Tobie</h2>

            <div class="mt-4 grid gap-4 sm:grid-cols-2">
              <div>
                <label for="profile-display-name" class="mb-1.5 block text-sm font-medium text-muted">Nazwa wyświetlana</label>
                <input
                  id="profile-display-name"
                  name="display_name"
                  type="text"
                  maxlength="80"
                  value="<?= e($formValues['display_name']) ?>"
                  placeholder="<?= e((string) $profile['username']) ?>"
                  class="auth-input"
                >
                <p class="mt-1 text-sm text-error"<?= $errors['display_name'] === '' ? ' hidden' : '' ?>><?= e($errors['display_name']) ?></p>
              </div>

              <div>
                <label for="profile-age" class="mb-1.5 block text-sm font-medium text-muted">Wiek</label>
                <input
                  id="profile-age"
                  name="age"
                  type="number"
                  min="13"
                  max="120"
                  inputmode="numeric"
                  value="<?= e($formValues['age']) ?>"
                  placeholder="np. 22"
                  class="auth-input"
                >
                <p class="mt-1 text-sm text-error"<?= $errors['age'] === '' ? ' hidden' : '' ?>><?= e($errors['age']) ?></p>
              </div>

              <div>
                <label for="profile-location" class="mb-1.5 block text-sm font-medium text-muted">Miasto / lokalizacja</label>
                <input
                  id="profile-location"
                  name="location"
                  type="text"
                  maxlength="100"
                  value="<?= e($formValues['location']) ?>"
                  placeholder="np. Warszawa"
                  class="auth-input"
                >
                <p class="mt-1 text-sm text-error"<?= $errors['location'] === '' ? ' hidden' : '' ?>><?= e($errors['location']) ?></p>
              </div>

              <div>
                <label for="profile-favorite-genre" class="mb-1.5 block text-sm font-medium text-muted">Ulubiony gatunek / klimat</label>
                <input
                  id="profile-favorite-genre"
                  name="favorite_genre"
                  type="text"
                  maxlength="80"
                  value="<?= e($formValues['favorite_genre']) ?>"
                  placeholder="np. Sci-Fi, Thrillery lat 90."
                  class="auth-input"
                >
                <p class="mt-1 text-sm text-error"<?= $errors['favorite_genre'] === '' ? ' hidden' : '' ?>><?= e($errors['favorite_genre']) ?></p>
              </div>
            </div>

            <div class="mt-4">
              <div class="mb-1.5 flex items-center justify-between gap-2">
                <label for="profile-bio" class="block text-sm font-medium text-muted">Opis (O mnie)</label>
                <span id="profile-bio-counter" class="font-mono text-xs text-muted"><?= e((string) utf8_strlen($formValues['bio'])) ?>/500</span>
              </div>
              <textarea
                id="profile-bio"
                name="bio"
                rows="4"
                maxlength="500"
                placeholder="Napisz coś o sobie, jakie filmy lubisz oglądać ze znajomymi..."
                class="auth-input min-h-28 resize-y py-3"
              ><?= e($formValues['bio']) ?></textarea>
              <p class="mt-1 text-sm text-error"<?= $errors['bio'] === '' ? ' hidden' : '' ?>><?= e($errors['bio']) ?></p>
            </div>
          </section>

          <!-- Odnośniki do profili społecznościowych -->
          <section aria-labelledby="edit-socials-title" class="card-surface rounded-2xl p-5 lg:p-6">
            <h2 id="edit-socials-title" class="text-lg font-bold text-ink">Odnośniki do profili</h2>
            <p class="mt-1 text-xs leading-5 text-muted sm:text-sm">
              Możesz wkleić pełny link (np. <code class="font-mono text-ink">https://instagram.com/nick</code>) albo wpisać sam nick / nazwę konta.
            </p>

            <div class="mt-4 grid gap-4 sm:grid-cols-2">
              <div>
                <label for="profile-facebook" class="mb-1.5 flex items-center gap-2 text-sm font-medium text-muted">
                  <svg class="icon size-4 text-accent" aria-hidden="true"><use href="#icon-facebook"/></svg>
                  Facebook
                </label>
                <input
                  id="profile-facebook"
                  name="facebook_url"
                  type="text"
                  maxlength="240"
                  autocomplete="off"
                  value="<?= e($formValues['facebook_url']) ?>"
                  placeholder="https://facebook.com/twoj.profil lub nick"
                  class="auth-input"
                >
                <p class="mt-1 text-sm text-error"<?= $errors['facebook_url'] === '' ? ' hidden' : '' ?>><?= e($errors['facebook_url']) ?></p>
              </div>

              <div>
                <label for="profile-instagram" class="mb-1.5 flex items-center gap-2 text-sm font-medium text-muted">
                  <svg class="icon size-4 text-accent" aria-hidden="true"><use href="#icon-instagram"/></svg>
                  Instagram
                </label>
                <input
                  id="profile-instagram"
                  name="instagram_url"
                  type="text"
                  maxlength="240"
                  autocomplete="off"
                  value="<?= e($formValues['instagram_url']) ?>"
                  placeholder="@twoj_nick lub https://instagram.com/..."
                  class="auth-input"
                >
                <p class="mt-1 text-sm text-error"<?= $errors['instagram_url'] === '' ? ' hidden' : '' ?>><?= e($errors['instagram_url']) ?></p>
              </div>

              <div>
                <label for="profile-steam" class="mb-1.5 flex items-center gap-2 text-sm font-medium text-muted">
                  <svg class="icon size-4 text-accent" aria-hidden="true"><use href="#icon-steam"/></svg>
                  Steam
                </label>
                <input
                  id="profile-steam"
                  name="steam_url"
                  type="text"
                  maxlength="240"
                  autocomplete="off"
                  value="<?= e($formValues['steam_url']) ?>"
                  placeholder="https://steamcommunity.com/id/... lub nick"
                  class="auth-input"
                >
                <p class="mt-1 text-sm text-error"<?= $errors['steam_url'] === '' ? ' hidden' : '' ?>><?= e($errors['steam_url']) ?></p>
              </div>

              <div>
                <label for="profile-discord" class="mb-1.5 flex items-center gap-2 text-sm font-medium text-muted">
                  <svg class="icon size-4 text-accent" aria-hidden="true"><use href="#icon-discord"/></svg>
                  Discord
                </label>
                <input
                  id="profile-discord"
                  name="discord_handle"
                  type="text"
                  maxlength="100"
                  autocomplete="off"
                  value="<?= e($formValues['discord_handle']) ?>"
                  placeholder="twojnick lub link discord.gg / discord.com"
                  class="auth-input"
                >
                <p class="mt-1 text-sm text-error"<?= $errors['discord_handle'] === '' ? ' hidden' : '' ?>><?= e($errors['discord_handle']) ?></p>
              </div>
            </div>
          </section>

          <div class="flex flex-wrap items-center justify-end gap-3">
            <a href="profile.php" class="action action-outline min-h-12 px-5">Anuluj</a>
            <button type="submit" class="action action-primary min-h-12 px-6 text-base">
              Zapisz profil
            </button>
          </div>
        </form>
      <?php endif; ?>
    </section>
<?php
require __DIR__ . '/templates/footer.php';
