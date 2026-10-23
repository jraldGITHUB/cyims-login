<?php
declare(strict_types=1);

require_once __DIR__ . '/config/app.php';

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// Already signed in? Skip the landing page entirely and go straight to
// the dashboard — same rule login.php already uses.
if (!empty($_SESSION['user']['role'])) {
    $target = $_SESSION['user']['role'] === 'head' ? '/dashboard/head.php' : '/dashboard/focal.php';
    header('Location: ' . BASE_URL . $target);
    exit;
}

$base = htmlspecialchars(BASE_URL);
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<meta name="theme-color" content="#0b2a63">
<title>Youth Livelihood Training Matching System · MSWDO Libona</title>
<meta name="description" content="Find and get matched to livelihood and skills training programs offered by the Municipal Social Welfare and Development Office of Libona.">
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Fraunces:opsz,wght@9..144,500;9..144,600&family=Public+Sans:wght@400;500;600;700&display=swap" rel="stylesheet">
<link rel="stylesheet" href="<?= $base ?>/assets/css/auth.css">
<link rel="stylesheet" href="<?= $base ?>/assets/css/landing.css">
</head>
<body class="landing-body">

<a class="skip-link" href="#get-started">Skip to sign in</a>

<header class="landing-topbar">
  <div class="landing-topbar-inner">
    <div class="landing-brand">
      <img src="<?= $base ?>/assets/images/libona-seal.png" alt="Seal of the Municipality of Libona" width="42" height="42" onerror="this.style.display='none'">
      <span class="landing-brand-text">
        <span class="office">Republic of the Philippines · Municipality of Libona</span>
        <span class="school">Municipal Social Welfare and Development Office</span>
        <span class="system">Youth Livelihood Training Matching System</span>
      </span>
    </div>
    <nav class="landing-topbar-links" aria-label="Sign in">
      <a class="landing-topbar-link is-youth" href="<?= $base ?>/youth_login.php">Youth<span class="long"> sign in</span></a>
      <a class="landing-topbar-link is-staff" href="<?= $base ?>/login.php">Staff<span class="long"> sign in</span></a>
    </nav>
  </div>
</header>

<main>

<!-- ===== HERO ===== -->
<section class="landing-hero">
  <div class="landing-hero-inner">
    <span class="landing-eyebrow">About Us</span>
    <h1>Livelihood and Skills Training Information System</h1>
    <p class="lede">
      Pursuant to Republic Act No. 7160 (the Local Government Code) and the Municipality's mandate for
      youth development, the Municipal Social Welfare and Development Office (MSWDO) of Libona
      coordinates the matching of registered youth to available livelihood and skills training
      programs, with priority accorded to out-of-school and unemployed youth. Every recommended
      match is verified against the youth's official profile prior to endorsement to a caseworker.
    </p>
    <div class="landing-cta">
      <a class="landing-btn is-gold" href="#get-started">
        Get started
        <svg width="16" height="16" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M10 4v12M5 11l5 5 5-5"/></svg>
      </a>
    </div>
  </div>
</section>

<!-- ===== SIGN IN ===== -->
<section class="landing-section entry-section" id="get-started">
  <div class="landing-section-head">
    <span class="eyebrow-sm">Get started</span>
    <h2>Choose how you're signing in</h2>
    <p>Staff manage records and training matches. Youth check their own profile and matched programs.</p>
  </div>

  <div class="entry-grid">
    <div class="entry-card is-staff">
      <span class="entry-icon">
        <svg width="24" height="24" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="2.5" y="4" width="15" height="12" rx="1.5"/><path d="M6 8h8M6 11h5"/></svg>
      </span>
      <h3>Staff / Admin</h3>
      <p>For MSWDO focal persons and department heads. Manage youth records, training programs, and AI-assisted recommendations.</p>
      <a class="landing-btn" href="<?= $base ?>/login.php">Sign in as staff</a>
    </div>
    <div class="entry-card is-youth">
      <span class="entry-icon">
        <svg width="24" height="24" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="10" cy="7" r="3.2"/><path d="M4 17c0-3.3 2.7-6 6-6s6 2.7 6 6"/></svg>
      </span>
      <h3>Youth</h3>
      <p>For registered youth. View your profile, see which livelihood trainings you've been matched to, and track your status.</p>
      <a class="landing-btn is-gold" href="<?= $base ?>/youth_login.php">Sign in as youth</a>
    </div>
  </div>
</section>

<!-- ===== WHY ===== -->
<section class="landing-section">
  <div class="landing-section-head">
    <span class="eyebrow-sm">Why this system exists</span>
    <h2>Livelihood training only helps if the right youth get into it.</h2>
    <p>
      MSWDO Libona runs multiple livelihood and skills programs at once — garments, welding, food
      processing, electrical installation, and more. This system exists to make sure slots go to the
      youth those programs will actually help, not just whoever applied first.
    </p>
  </div>

  <div class="why-grid">
    <div class="why-card">
      <span class="why-icon">
        <svg width="22" height="22" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="8" cy="6.5" r="3"/><path d="M3 17c0-3 2.2-5 5-5s5 2 5 5"/></svg>
      </span>
      <h3>Out-of-school youth first</h3>
      <p>OSY and unemployed applicants are prioritized in every match, so limited training slots reach the youth who need them most.</p>
    </div>
    <div class="why-card">
      <span class="why-icon">
        <svg width="22" height="22" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M4 15V8a2 2 0 012-2h8a2 2 0 012 2v7"/><rect x="2.5" y="8" width="15" height="9" rx="1.3"/></svg>
      </span>
      <h3>Matched on real skills</h3>
      <p>A youth's actual skills and interests are matched to programs by what genuinely transfers — cooking to food processing, sewing to garments — not just shared keywords.</p>
    </div>
    <div class="why-card">
      <span class="why-icon">
        <svg width="22" height="22" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M4 10.5l3.5 3.5L16 6"/></svg>
      </span>
      <h3>Checked before it's shown</h3>
      <p>Every skill or certification behind a match is verified against the youth's official profile before a caseworker sees the recommendation.</p>
    </div>
  </div>
</section>

</main>

<footer class="landing-footer">
  <p>© 2026 MSWDO Management System – Access restricted to authorized personnel and registered youth, in accordance with the Data Privacy Act of 2012.</p>
</footer>

</body>
</html>