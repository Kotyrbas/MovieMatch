<?php
declare(strict_types=1);
?>
  </main>
  <?php
  require_once __DIR__ . '/browser_settings_dialog.php';
  echo render_browser_settings_dialog();
  ?>
  <?php if (function_exists('render_cookie_consent_ui')): ?>
    <?= render_cookie_consent_ui() ?>
  <?php endif; ?>
</body>
</html>
