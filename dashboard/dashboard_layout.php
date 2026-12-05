<?php
declare(strict_types=1);

/**
 * Shared dashboard chrome -- sidebar, topbar, and the opening/closing of
 * the page shell. dashboard/head.php, dashboard/focal.php, and
 * dashboard/youth_records.php all call dashboard_header() then
 * dashboard_footer() instead of each carrying their own copy of this
 * markup, so a sidebar/topbar change only has to happen in one place.
 *
 * Assumes require_role() (includes/session_guard.php) already ran in
 * the calling page, so $_SESSION['user'] is populated.
 */

/**
 * Opens the document, sidebar, topbar, and <main class="content">.
 * Every dashboard page's own markup goes right after calling this.
 *
 * @param string $activeNav Which sidebar item to highlight: 'dashboard' | 'youth_records' | 'training_programs' | 'recommend' | 'graduate_monitoring' | 'activity_log' | 'accounts' | 'youth_reports'
 * @param string $pageTitle Big topbar heading, e.g. "Dashboard" or "Youth Records"
 * @param string $pageSubtitle Small text under the heading (optional)
 * @param array<string> $extraStylesheets Extra CSS paths this page needs, relative to BASE_URL
 */
function dashboard_header(string $activeNav, string $pageTitle, string $pageSubtitle = '', array $extraStylesheets = []): void
{
    $userName = $_SESSION['user']['name'] ?? 'Staff';
    $userRole = $_SESSION['user']['role'] ?? 'focal_person';
    $isHead = $userRole === 'head';
    $initial = htmlspecialchars(strtoupper(substr($userName, 0, 1)));
    $roleLabel = $isHead ? 'MSWDO Head' : 'Focal Person';
    ?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= htmlspecialchars($pageTitle) ?> · Centralized Youth Information Management System</title>
<meta name="robots" content="noindex, nofollow">
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Fraunces:opsz,wght@9..144,500;9..144,560&family=Public+Sans:wght@400;500;600;700&display=swap" rel="stylesheet">
<link rel="stylesheet" href="<?= htmlspecialchars(BASE_URL) ?>/assets/css/dashboard.css">
<?php foreach ($extraStylesheets as $sheet): ?>
<link rel="stylesheet" href="<?= htmlspecialchars(BASE_URL . $sheet) ?>">
<?php endforeach; ?>
</head>
<body>
<div class="app-shell">

  <!-- Tap-outside overlay: closes the sidebar on mobile without needing
       a close button inside it. Invisible by default; becomes a semi-
       transparent backdrop behind the drawer when sidebar.is-open. -->
  <div class="sidebar-overlay" id="sidebar-overlay" onclick="
    document.getElementById('sidebar').classList.remove('is-open');
    document.getElementById('sidebar-overlay').classList.remove('is-active');
  "></div>

  <aside class="sidebar" id="sidebar">
    <div class="sidebar-brand">
      <img
        src="<?= htmlspecialchars(BASE_URL) ?>/assets/images/libona-seal.png"
        alt="Seal of the Municipality of Libona"
        class="sidebar-seal"
        width="38"
        height="38"
        onerror="this.style.display='none'"
      >
      <span class="sidebar-brand-text">
        <strong>CYIMS</strong>
        <span>MSWDO Libona</span>
      </span>
    </div>
    <ul class="sidebar-nav">
      <li>
        <a class="nav-link<?= $activeNav === 'dashboard' ? ' is-active' : '' ?>" href="<?= htmlspecialchars(BASE_URL) ?>/dashboard/<?= $isHead ? 'head' : 'focal' ?>.php">
          <span class="icon"><svg width="17" height="17" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M3 9.5L10 4l7 5.5"/><path d="M5 8.5V16h10V8.5"/></svg></span>
          Dashboard
        </a>
      </li>
      <li>
        <a class="nav-link<?= $activeNav === 'youth_records' ? ' is-active' : '' ?>" href="<?= htmlspecialchars(BASE_URL) ?>/dashboard/youth_records.php">
          <span class="icon"><svg width="17" height="17" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="7" cy="7" r="2.7"/><path d="M2.3 16c0-2.9 2.1-5 4.7-5s4.7 2.1 4.7 5"/><circle cx="14.3" cy="6.3" r="2"/><path d="M12.6 9.1c.4-.15.9-.25 1.4-.25 1.9 0 3.6 1.6 3.6 3.9"/></svg></span>
          Youth Records
        </a>
      </li>
      <li>
        <a class="nav-link<?= $activeNav === 'training_programs' ? ' is-active' : '' ?>" href="<?= htmlspecialchars(BASE_URL) ?>/dashboard/training_programs.php">
          <span class="icon"><svg width="17" height="17" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="2.5" y="7" width="15" height="9" rx="1.3"/><path d="M7 7V5.5c0-.9.7-1.5 1.5-1.5h3c.8 0 1.5.6 1.5 1.5V7"/></svg></span>
          Training Programs
        </a>
      </li>
      <li>
        <a class="nav-link<?= $activeNav === 'recommend' ? ' is-active' : '' ?>" href="<?= htmlspecialchars(BASE_URL) ?>/dashboard/youth_recommend.php">
          <span class="icon"><svg width="17" height="17" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M10 2.5l1.4 4.1 4.1 1.4-4.1 1.4L10 13.5l-1.4-4.1-4.1-1.4 4.1-1.4z"/><path d="M15.5 12.5l.7 2 2 .7-2 .7-.7 2-.7-2-2-.7 2-.7z"/></svg></span>
          Recommendations
        </a>
      </li>
      <li>
        <a class="nav-link<?= $activeNav === 'graduate_monitoring' ? ' is-active' : '' ?>" href="<?= htmlspecialchars(BASE_URL) ?>/dashboard/graduate_monitoring.php">
          <span class="icon"><svg width="17" height="17" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M10 3L2 7l8 4 8-4z"/><path d="M5 9v4c0 1.5 2.5 2.5 5 2.5s5-1 5-2.5V9"/></svg></span>
          Graduate Monitoring
        </a>
      </li>
        <?php if ($isHead): ?>
      <li>
        <a class="nav-link<?= $activeNav === 'activity_log' ? ' is-active' : '' ?>" href="<?= htmlspecialchars(BASE_URL) ?>/dashboard/activity_log.php">
          <span class="icon"><svg width="17" height="17" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="10" cy="10" r="7.5"/><path d="M10 5.5V10l3 2"/></svg></span>
          Activity Log
        </a>
      </li>
      <?php endif; ?>
      <?php if ($isHead): ?>
      <li>
        <a class="nav-link<?= $activeNav === 'accounts' ? ' is-active' : '' ?>" href="<?= htmlspecialchars(BASE_URL) ?>/dashboard/ManageAccounts/accounts.php">
          <span class="icon"><svg width="17" height="17" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M10 2.5l6 2.2v5c0 4-2.6 6.8-6 7.8-3.4-1-6-3.8-6-7.8v-5z"/><circle cx="10" cy="8.6" r="1.7"/><path d="M7.2 13c.6-1.3 1.7-2 2.8-2s2.2.7 2.8 2"/></svg></span>
          Manage Accounts
        </a>
      </li>
      <?php endif; ?>
      <li>
        <a class="nav-link<?= $activeNav === 'youth_reports' ? ' is-active' : '' ?>" href="<?= htmlspecialchars(BASE_URL) ?>/dashboard/youth_reports.php">
          <span class="icon"><svg width="17" height="17" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M4 16V10M10 16V6M16 16v-4"/></svg></span>
          Reports
        </a>
      </li>
    </ul>
    <div class="sidebar-footer">
      <span class="avatar"><?= $initial ?></span>
      <span class="sidebar-footer-text">
        <strong><?= htmlspecialchars($userName) ?></strong>
        <span><?= $roleLabel ?></span>
      </span>
    </div>
  </aside>

  <script>
(function () {
  var sb = document.getElementById('sidebar');
  if (!sb) { return; }
  var nav = sb.querySelector('.sidebar-nav') || sb;
  try {
    var y = sessionStorage.getItem('sbScroll');
    if (y !== null) { nav.scrollTop = parseInt(y, 10) || 0; }
  } catch (e) {}
  sb.addEventListener('click', function (e) {
    var a = e.target.closest('a.nav-link');
    if (!a) { return; }
    try { sessionStorage.setItem('sbScroll', nav.scrollTop); } catch (e) {}
    sb.querySelectorAll('.nav-link.is-active').forEach(function (n) { n.classList.remove('is-active'); });
    a.classList.add('is-active');
  });
})();
</script>

  <div class="app-main">
    <header class="topbar">
      <!-- Hamburger only visible on mobile, lives in topbar (not sidebar)
           so it's always reachable even when the sidebar is off-screen. -->
      <button
        class="topbar-hamburger"
        type="button"
        aria-label="Open menu"
        onclick="
          document.getElementById('sidebar').classList.toggle('is-open');
          document.getElementById('sidebar-overlay').classList.toggle('is-active');
        "
      >
        <svg width="20" height="20" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round">
          <line x1="3" y1="5" x2="17" y2="5"/>
          <line x1="3" y1="10" x2="17" y2="10"/>
          <line x1="3" y1="15" x2="17" y2="15"/>
        </svg>
      </button>

      <div class="topbar-title">
        <h1><?= htmlspecialchars($pageTitle) ?></h1>
        <?php if ($pageSubtitle !== ''): ?>
          <p class="topbar-subtitle"><?= htmlspecialchars($pageSubtitle) ?></p>
        <?php endif; ?>
      </div>

      <div class="topbar-actions">
        <div class="topbar-user">
          <span class="avatar"><?= $initial ?></span>
          <span class="topbar-user-text">
            <strong><?= htmlspecialchars($userName) ?></strong>
            <span><?= $roleLabel ?></span>
          </span>
        </div>
        <a class="signout-link" href="<?= htmlspecialchars(BASE_URL) ?>/logout.php">Sign out</a>
      </div>
    </header>
    <main class="content">
<?php
}

/**
 * Closes the three tags opened in dashboard_header() (.content, .app-main,
 * .app-shell) -- but deliberately NOT </body></html>. A page that needs
 * to print something after the app shell (youth_records.php's add/edit
 * modal, which must sit outside .app-shell to overlay the whole screen)
 * does so between this call and its own closing </body></html>. Pages
 * with nothing extra just call this and close the document immediately
 * after.
 */
function dashboard_footer(): void
{
    ?>
    </main>
  </div>
</div>
<!-- "Matching in progress" notification for Find Best Matches (shown on every dashboard page) -->
<script src="<?= htmlspecialchars(BASE_URL) ?>/assets/js/rec_background.js" defer></script>
<?php
}