<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/app.php';
require_once __DIR__ . '/../includes/session_guard.php';
require_once __DIR__ . '/../includes/supabase_client.php';
require_once __DIR__ . '/youth_layout.php';

require_role(['youth']);

$displayName = $_SESSION['user']['name'] ?? 'there';

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
$csrfToken = $_SESSION['csrf_token'];

$flashError = $_SESSION['flash_error'] ?? null;
$flashSuccess = $_SESSION['flash_success'] ?? null;
unset($_SESSION['flash_error'], $_SESSION['flash_success']);

// Only true immediately after the very first sign-in (see
// youth_login_process.php) -- changes the framing copy from "you asked
// to change your password" to "here's your one-time offer to change it".
$isFirstLogin = !empty($_GET['first_login']);

youth_header('Change Password', $displayName);
?>

<div class="yd-page-head">
  <span class="eyebrow-sm">My Account</span>
  <h1><?= $isFirstLogin ? 'Want to change your password?' : 'Change your password' ?></h1>
  <p>
    <?= $isFirstLogin
      ? 'You signed in with the temporary password MSWDO gave you. You can set your own now, or skip this and do it later.'
      : 'Enter a new password below.' ?>
  </p>
</div>

<?php if ($flashError): ?>
  <div class="flash flash-error" role="alert"><?= htmlspecialchars($flashError) ?></div>
<?php endif; ?>
<?php if ($flashSuccess): ?>
  <div class="flash flash-success" role="status"><?= htmlspecialchars($flashSuccess) ?></div>
<?php endif; ?>

<div class="yd-panel" style="max-width:420px;">
  <form method="post" action="<?= htmlspecialchars(BASE_URL) ?>/youth_dashboard/change_password_process.php" novalidate>
    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">

    <div class="yd-field">
      <label for="new_password">New password</label>
      <input type="password" id="new_password" name="new_password"
             autocomplete="new-password" required minlength="6" placeholder="At least 6 characters">
    </div>

    <div class="yd-field">
      <label for="confirm_password">Confirm new password</label>
      <input type="password" id="confirm_password" name="confirm_password"
             autocomplete="new-password" required minlength="6" placeholder="Type it again">
    </div>

    <button type="submit" class="yd-save-btn">Save new password</button>
  </form>

  <p style="margin-top:1rem; font-size:0.85rem;">
    <a href="<?= htmlspecialchars(BASE_URL) ?>/youth_dashboard/dashboard.php">
      <?= $isFirstLogin ? 'Skip for now, keep my current password' : 'Cancel' ?>
    </a>
  </p>
</div>

<?php youth_footer(); ?>  
