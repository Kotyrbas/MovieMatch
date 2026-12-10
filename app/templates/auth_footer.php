<?php
declare(strict_types=1);
?>
  </main>
  <?php if (function_exists('render_cookie_consent_ui')): ?>
    <?= render_cookie_consent_ui() ?>
  <?php endif; ?>
</body>
</html>
