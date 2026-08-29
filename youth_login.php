<?php
declare(strict_types=1);

require_once __DIR__ . '/config/app.php';

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// Already signed in? Same $_SESSION['user'] shape login_process.php
// writes for staff — youth just carry role 'youth' instead of
// 'focal_person'/'head'. Send them straight to their dashboard instead
// of showing the login form again.
if (!empty($_SESSION['user']['role'])) {
    if ($_SESSION['user']['role'] === 'youth') {
        header('Location: ' . BASE_URL . '/youth/dashboard.php');
        exit;
    }
    // A staff member landed here with their own session still active —
    // send them to their own dashboard instead of a youth-only page.
    $target = $_SESSION['user']['role'] === 'head' ? '/dashboard/head.php' : '/dashboard/focal.php';
    header('Location: ' . BASE_URL . $target);
    exit;
}

// CSRF token for the form below — checked again in youth_login_process.php,
// same pattern as the staff login's csrf_token.
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
$csrfToken = $_SESSION['csrf_token'];

$flashError = $_SESSION['flash_error'] ?? null;
$flashSuccess = $_SESSION['flash_success'] ?? null;
unset($_SESSION['flash_error'], $_SESSION['flash_success']);

// Repopulate the email field after a failed attempt so the youth
// doesn't have to retype it — never do this for the password. Reuses
// the same $_SESSION['old_email'] key login_process.php already writes,
// since both flows share the one login form's worth of session state.
$oldEmail = $_SESSION['old_email'] ?? '';
unset($_SESSION['old_email']);
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Youth sign in · Centralized Youth Information Management System</title>
<meta name="robots" content="noindex, nofollow">
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Fraunces:opsz,wght@9..144,500;9..144,560&family=Public+Sans:wght@400;500;600;700&display=swap" rel="stylesheet">
<link rel="stylesheet" href="<?= htmlspecialchars(BASE_URL) ?>/assets/css/auth.css">
<link rel="stylesheet" href="<?= htmlspecialchars(BASE_URL) ?>/assets/css/youth-login.css">
</head>
<body>
<div class="auth-shell">

  <!-- Branding panel (static — no animation iframe here, that's staff-only) -->
  <section class="brand-panel" aria-hidden="false" style="justify-content: center;">
    <div class="brand-header" style="flex: initial;">
      <div class="emblem">
        <img src="<?= htmlspecialchars(BASE_URL) ?>/assets/images/libona-seal.png" alt="Seal of the Municipality of Libona" width="46" height="46" class="emblem-seal" onerror="this.style.display='none'">
        <span class="emblem-text">
          <span class="office">Republic of the Philippines &middot; Municipality of Libona</span>
          <span class="school">Municipal Social Welfare and Development Office</span>
        </span>
      </div>

      <h1>Your profile, your matched trainings, in one place.</h1>
      <p>Sign in to see which livelihood and skills training programs MSWDO has matched you to, and track where your application stands.</p>
    </div>

    <ul class="brand-feature-list">
      <li>
        <svg width="16" height="16" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M4 10.5l3.5 3.5L16 6"/></svg>
        <span><strong>See your matches.</strong> View the training programs your skills and interests were matched to.</span>
      </li>
      <li>
        <svg width="16" height="16" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M4 10.5l3.5 3.5L16 6"/></svg>
        <span><strong>Track your status.</strong> Know where you stand without needing to visit the office.</span>
      </li>
      <li>
        <svg width="16" height="16" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M4 10.5l3.5 3.5L16 6"/></svg>
        <span><strong>Kept up to date.</strong> Update your own skills and interests any time.</span>
      </li>
    </ul>

    <p class="brand-footer"></p>
  </section>

  <!-- Form panel -->
  <section class="form-panel">
    <div class="form-card accent-gold">
      <a class="form-back-link" href="<?= htmlspecialchars(BASE_URL) ?>/landing.php">
        <svg width="14" height="14" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M12.5 4.5L6 10l6.5 5.5"/></svg>
        Back
      </a>

      <p class="eyebrow">Youth sign in</p>
      <h2>Hey, welcome!</h2>
      <p class="lede">Sign in with the email and password given to you when you registered with MSWDO.</p>

      <?php if ($flashError): ?>
        <div class="flash flash-error" role="alert"><?= htmlspecialchars($flashError) ?></div>
      <?php endif; ?>

      <?php if ($flashSuccess): ?>
        <div class="flash flash-success" role="status"><?= htmlspecialchars($flashSuccess) ?></div>
      <?php endif; ?>

      <form id="login-form" action="<?= htmlspecialchars(BASE_URL) ?>/youth_login_process.php" method="post" novalidate>
        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">

        <div class="field">
          <label for="email">Email address</label>
          <input type="email" id="email" name="email" value="<?= htmlspecialchars($oldEmail) ?>"
                 autocomplete="username" required autofocus placeholder="you@example.com">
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

      <p class="form-alt-link">Don't have an account yet? Ask your barangay MSWDO focal person to register you.</p>

      <p class="form-footer">
        © 2026 MSWDO Management System – Access restricted to authorized personnel and registered youth, in accordance with the Data Privacy Act of 2012.
      </p>
    </div>
  </section>

</div>

<script src="<?= htmlspecialchars(BASE_URL) ?>/assets/js/auth.js"></script>
</body>
</html>
