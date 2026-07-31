<?php
declare(strict_types=1);

require_once __DIR__ . '/config/app.php';

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// Already signed in? Send them straight to their dashboard instead of
// showing the login form again.
if (!empty($_SESSION['user']['role'])) {
    $target = $_SESSION['user']['role'] === 'mswdo_head' ? '/dashboard/head.php' : '/dashboard/focal.php';
    header('Location: ' . BASE_URL . $target);
    exit;
}

// CSRF token for the form below, checked again in login_process.php.
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
$csrfToken = $_SESSION['csrf_token'];

$flashError = $_SESSION['flash_error'] ?? null;
$flashSuccess = $_SESSION['flash_success'] ?? null;
unset($_SESSION['flash_error'], $_SESSION['flash_success']);

// Repopulate the email field after a failed attempt so the user doesn't
// have to retype it -- never do this for the password.
$oldEmail = $_SESSION['old_email'] ?? '';
unset($_SESSION['old_email']);
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Sign in · Centralized Youth Information Management System</title>
<meta name="robots" content="noindex, nofollow">
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Fraunces:opsz,wght@9..144,500;9..144,560&family=Public+Sans:wght@400;500;600;700&display=swap" rel="stylesheet">
<link rel="stylesheet" href="<?= htmlspecialchars(BASE_URL) ?>/assets/css/auth.css">
</head>
<body>
<div class="auth-shell">

  <!-- Branding panel -->
  <section class="brand-panel" aria-hidden="false">
    <iframe class="brand-bg-frame" src="<?= htmlspecialchars(BASE_URL) ?>/assets/anim/mswdo-3d-logo-animation.html" title="" aria-hidden="true" tabindex="-1" loading="lazy"></iframe>

    <div class="brand-header">
      <div class="emblem">
        <img src="<?= htmlspecialchars(BASE_URL) ?>/assets/images/libona-seal.png" alt="Seal of the Municipality of Libona" width="46" height="46" class="emblem-seal" onerror="this.style.display='none'">
        <span class="emblem-text">
          <span class="office">Republic of the Philippines &middot; Municipality of Libona</span>
          <span class="school">Municipal Social Welfare and Development Office</span>
        </span>
      </div>

      <h1></h1>
      <p>  One record per youth, one place to plan their next skills or livelihood training.</p>
    </div>

    <p class="brand-footer">
      
    </p>
  </section>

  <!-- Form panel -->
  <section class="form-panel">
    <div class="form-card">
      <p class="eyebrow">Staff sign in</p>
      <h2>Welcome back</h2>
      <p class="lede">Sign in with the account issued to you by your MSWDO administrator.</p>

      <?php if ($flashError): ?>
        <div class="flash flash-error" role="alert"><?= htmlspecialchars($flashError) ?></div>
      <?php endif; ?>

      <?php if ($flashSuccess): ?>
        <div class="flash flash-success" role="status"><?= htmlspecialchars($flashSuccess) ?></div>
      <?php endif; ?>

      <form id="login-form" action="<?= htmlspecialchars(BASE_URL) ?>/login_process.php" method="post" novalidate>
        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">

        <div class="field">
          <label for="email">Email address</label>
          <input type="email" id="email" name="email" value="<?= htmlspecialchars($oldEmail) ?>"
                 autocomplete="username" required autofocus placeholder="you@libona.gov.ph">
        </div>

        <div class="field">
          <label for="password">Password</label>
          <div class="password-row">
            <input type="password" id="password" name="password"
                   autocomplete="current-password" required placeholder="••••••••">
            <button type="button" id="toggle-password" class="toggle-password" aria-pressed="false">Show</button>
          </div>
        </div>

        <div class="field-row">
          <label class="remember">
            <input type="checkbox" name="remember" value="1">
            Keep me signed in
          </label>
          <span class="contact-note">on a personal device only</span>
        </div>

        <button type="submit" id="submit-btn" class="submit-btn">Sign in</button>
      </form>

      <p class="form-footer">
  © 2026 MSWDO Management System – Access restricted to authorized personnel in accordance with the Data Privacy Act of 2012.
      </p>
    </div>
  </section>

</div>

<script src="<?= htmlspecialchars(BASE_URL) ?>/assets/js/auth.js"></script>
</body>
</html>