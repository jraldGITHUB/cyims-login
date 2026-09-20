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

// The real program categories this system matches youth against (see
// program_keywords()/the Gemini prompts in dashboard/youth_recommend.php)
// — used below as the skill-ribbon content instead of stock copy.
$skillCategories = [
    'Garments & Dressmaking', 'Furniture & Cabinet Making', 'Electrical Installation NC II',
    'Agriculture & Crop Production', 'Beauty Care & Hairdressing', 'Welding NC I/II',
    'Automotive Servicing NC II', 'Food Processing & Bread and Pastry', 'Bookkeeping & Office Skills',
];
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Youth Livelihood Training Matching System · MSWDO Libona</title>
<meta name="description" content="Find and get matched to livelihood and skills training programs offered by the Municipal Social Welfare and Development Office of Libona.">
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Fraunces:opsz,wght@9..144,500;9..144,560&family=Public+Sans:wght@400;500;600;700&display=swap" rel="stylesheet">
<link rel="stylesheet" href="<?= htmlspecialchars(BASE_URL) ?>/assets/css/auth.css">
<link rel="stylesheet" href="<?= htmlspecialchars(BASE_URL) ?>/assets/css/landing.css">
</head>
<body class="landing-body">

<div class="landing-topbar">
  <div class="landing-brand">
    <img src="<?= htmlspecialchars(BASE_URL) ?>/assets/images/libona-seal.png" alt="Seal of the Municipality of Libona" width="38" height="38" onerror="this.style.display='none'">
    <span class="landing-brand-text">
      <span class="office">Republic of the Philippines · Municipality of Libona</span>
      <span class="school">Municipal Social Welfare and Development Office</span>
      <span class="system">Youth Livelihood Training Matching System</span>
    </span>
  </div>
  <div class="landing-topbar-links">
    <a class="landing-topbar-link is-youth" href="<?= htmlspecialchars(BASE_URL) ?>/youth_login.php">Youth sign in</a>
    <a class="landing-topbar-link is-staff" href="<?= htmlspecialchars(BASE_URL) ?>/login.php">Staff sign in</a>
  </div>
</div>

<section class="landing-hero">
  <div class="landing-hero-inner">
    <div class="landing-hero-text">
      <span class="landing-eyebrow">About Us</span>
      <h1>Livelihood and Skills Training Information System</h1>
      <p class="lede">
        Pursuant to Republic Act No. 7160 (the Local Government Code) and the Municipality's mandate for
        youth development, the Municipal Social Welfare and Development Office (MSWDO) of Libona
        coordinates the matching of registered youth to available livelihood and skills training
        programs, with priority accorded to out-of-school and unemployed youth. Every recommended
        match is verified against the youth's official profile prior to endorsement to a caseworker.
      </p>
    </div>

    <div class="skill-ribbon" aria-label="Livelihood training categories offered">
      <div class="skill-ribbon-track">
        <?php
        // Rendered twice back-to-back so the marquee loops seamlessly
        // (translateX(-50%) lands exactly on the duplicate's start).
        for ($rep = 0; $rep < 2; $rep++):
            foreach ($skillCategories as $cat): ?>
              <span class="skill-chip"><span class="dot"></span><?= htmlspecialchars($cat) ?></span>
        <?php endforeach;
        endfor; ?>
      </div>
    </div>
  </div>
</section>

<section class="landing-section entry-section">
  <div class="landing-section-head">
    <span class="eyebrow-sm">Get started</span>
    <h2>Choose how you're signing in</h2>
    <p>Staff manage records and training matches. Youth check their own profile and matched programs.</p>
  </div>

  <div class="entry-grid">
    <div class="entry-card is-staff">
      <span class="entry-icon">
        <svg width="22" height="22" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><rect x="2.5" y="4" width="15" height="12" rx="1.5"/><path d="M6 8h8M6 11h5"/></svg>
      </span>
      <h3>Staff / Admin</h3>
      <p>For MSWDO focal persons and department heads. Manage youth records, training programs, and AI-assisted recommendations.</p>
      <a class="landing-btn" href="<?= htmlspecialchars(BASE_URL) ?>/login.php">Sign in as staff</a>
    </div>
    <div class="entry-card is-youth">
      <span class="entry-icon">
        <svg width="22" height="22" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><circle cx="10" cy="7" r="3.2"/><path d="M4 17c0-3.3 2.7-6 6-6s6 2.7 6 6"/></svg>
      </span>
      <h3>Youth</h3>
      <p>For registered youth. View your profile, see which livelihood trainings you've been matched to, and track your status.</p>
      <a class="landing-btn" href="<?= htmlspecialchars(BASE_URL) ?>/youth_login.php">Sign in as youth</a>
    </div>
  </div>
</section>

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
        <svg width="20" height="20" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><circle cx="8" cy="6.5" r="3"/><path d="M3 17c0-3 2.2-5 5-5s5 2 5 5"/></svg>
      </span>
      <h3>Out-of-school youth first</h3>
      <p>OSY and unemployed applicants are prioritized in every match, so limited training slots reach the youth who need them most.</p>
    </div>
    <div class="why-card">
      <span class="why-icon">
        <svg width="20" height="20" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><path d="M4 15V8a2 2 0 012-2h8a2 2 0 012 2v7"/><rect x="2.5" y="8" width="15" height="9" rx="1.3"/></svg>
      </span>
      <h3>Matched on real skills</h3>
      <p>A youth's actual skills and interests are matched to programs by what genuinely transfers — cooking to food processing, sewing to garments — not just shared keywords.</p>
    </div>
    <div class="why-card">
      <span class="why-icon">
        <svg width="20" height="20" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><path d="M4 10.5l3.5 3.5L16 6"/></svg>
      </span>
      <h3>Checked before it's shown</h3>
      <p>Every skill or certification behind a match is verified against the youth's official profile before a caseworker sees the recommendation.</p>
    </div>
  </div>
</section>

<footer class="landing-footer">
  <p>© 2026 MSWDO Management System – Access restricted to authorized personnel and registered youth, in accordance with the Data Privacy Act of 2012.</p>
</footer>

</body>
</html>