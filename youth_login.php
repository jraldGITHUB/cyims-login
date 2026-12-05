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
        header('Location: ' . BASE_URL . '/youth_dashboard/dashboard.php');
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

// Repopulate the mobile number field after a failed attempt so the
// youth doesn't have to retype it — never do this for the password.
// youth_login_process.php must write $_SESSION['old_mobile'] (renamed
// from the email-based 'old_email' this used to read) on a failed
// attempt for this to keep working.
$oldMobile = $_SESSION['old_mobile'] ?? '';
unset($_SESSION['old_mobile']);

// The year shown in the starting-password hint. Same rule as the system that
// creates the passwords: YOUTH_PASSWORD_YEAR (config/app.php) if set, else the current year.
$passwordYear = defined('YOUTH_PASSWORD_YEAR') ? (string) YOUTH_PASSWORD_YEAR : date('Y');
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
<link rel="stylesheet" href="<?= htmlspecialchars(BASE_URL) ?>/assets/css/youth-login.css">
</head>
<body>
<div class="auth-shell">

  <!-- Branding panel — animated bg-frame + skeleton loader, styled
       independently in youth-login.css (no dependency on the staff
       login's auth.css). -->
  <section class="brand-panel" aria-hidden="false">
    <iframe class="brand-bg-frame" src="<?= htmlspecialchars(BASE_URL) ?>/assets/anim/mswdo-3d-logo-animation-youth.html" title="" aria-hidden="true" tabindex="-1"></iframe>

    <!-- Skeleton shown until the animation iframe finishes loading.
         JS removes this once the iframe fires 'load' (with a fallback timeout). -->
    <div class="brand-skeleton" id="brandSkeleton" aria-hidden="true">
      <div class="sk-mark"></div>
      <div class="sk-line sk-w1"></div>
      <div class="sk-line sk-w2"></div>
      <div class="sk-line sk-w3"></div>
    </div>

    <div class="brand-header">
      <div class="emblem">
        <img src="<?= htmlspecialchars(BASE_URL) ?>/assets/images/libona-seal.png" alt="Seal of the Municipality of Libona" width="46" height="46" class="emblem-seal" onerror="this.style.display='none'">
        <span class="emblem-text">
          <span class="office">Republic of the Philippines &middot; Municipality of Libona</span>
          <span class="school">Municipal Social Welfare and Development Office</span>
        </span>
      </div>

      <h1></h1>

    </div>

    <p class="brand-footer">

    </p>
  </section>

  <!-- Form panel -->
  <section class="form-panel">
    <div class="form-card">
  <a class="form-back-link" href="<?= htmlspecialchars(BASE_URL) ?>/landing.php">
    <svg width="14" height="14" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M12.5 4.5L6 10l6.5 5.5"/></svg>
    Back
  </a>

  <p class="eyebrow">Youth sign in</p>
  <h2>Hey, welcome!</h2>
  <p class="lede">Sign in with your mobile number and the password MSWDO gave you. Your starting password is your <strong>last name followed by the year</strong>, in small letters, for example <strong>cruz<?= htmlspecialchars($passwordYear) ?></strong>. You can change it after signing in.</p>

  <?php if ($flashError): ?>
    <div class="flash flash-error" role="alert"><?= htmlspecialchars($flashError) ?></div>
  <?php endif; ?>

  <?php if ($flashSuccess): ?>
    <div class="flash flash-success" role="status"><?= htmlspecialchars($flashSuccess) ?></div>
  <?php endif; ?>

  <form id="login-form" action="<?= htmlspecialchars(BASE_URL) ?>/youth_login_process.php" method="post" novalidate>
        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">

        <div class="field">
          <label for="mobile_number">Mobile number</label>
          <input type="tel" id="mobile_number" name="mobile_number" value="<?= htmlspecialchars($oldMobile) ?>"
                 inputmode="numeric" pattern="09[0-9]{9}" maxlength="11"
                 autocomplete="username" required autofocus placeholder="09XXXXXXXXX">
        </div>

        <div class="field">
          <label for="password">Password</label>
          <div class="password-row">
            <input type="password" id="password" name="password"
                   autocomplete="current-password" required placeholder="Last name + year, e.g. cruz<?= htmlspecialchars($passwordYear) ?>">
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
<script>
  // Fades out the brand-panel skeleton once the animation iframe has
  // loaded. Falls back to a hard timeout so it can never get stuck
  // (e.g. slow network, blocked iframe, ad blocker, etc.).
  (function () {
    var frame = document.querySelector('.brand-bg-frame');
    var skeleton = document.getElementById('brandSkeleton');
    if (!skeleton) return;

    var hidden = false;
    function hideSkeleton() {
      if (hidden) return;
      hidden = true;
      skeleton.classList.add('is-hidden');
      skeleton.addEventListener('transitionend', function () {
        skeleton.remove();
      }, { once: true });
    }

    if (frame) {
      frame.addEventListener('load', function () {
        // Small buffer so the animation's first frame has time to paint
        // before the skeleton disappears underneath it.
        setTimeout(hideSkeleton, 250);
      });
    }

    // Safety net: never let the skeleton block the panel indefinitely.
    setTimeout(hideSkeleton, 4000);
  })();
</script>
</body>
</html>