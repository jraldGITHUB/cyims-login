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
 * @param string $activeNav Which sidebar item to highlight: 'dashboard' | 'youth_records'
 * @param string $pageTitle Big topbar heading, e.g. "Dashboard" or "Youth Records"
 * @param string $pageSubtitle Small text under the heading (optional)
 * @param array<string> $extraStylesheets Extra CSS paths this page needs, relative to BASE_URL,
 *                                         e.g. ['/dashboard/youth_records.css']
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
<link rel="stylesheet" href="<?= htmlspecialchars(BASE_URL) ?>/dashboard/dashboard.css">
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
      <li><a class="nav-link<?= $activeNav === 'dashboard' ? ' is-active' : '' ?>" href="<?= htmlspecialchars(BASE_URL) ?>/dashboard/<?= $isHead ? 'head' : 'focal' ?>.php">Dashboard</a></li>
      <li><a class="nav-link<?= $activeNav === 'youth_records' ? ' is-active' : '' ?>" href="<?= htmlspecialchars(BASE_URL) ?>/dashboard/youth_records.php">Youth Records</a></li>
      <li><a class="nav-link<?= $activeNav === 'training_programs' ? ' is-active' : '' ?>" href="<?= htmlspecialchars(BASE_URL) ?>/dashboard/training_programs.php">Training Programs</a></li>
      <li><a class="nav-link<?= $activeNav === 'recommend' ? ' is-active' : '' ?>" href="<?= htmlspecialchars(BASE_URL) ?>/dashboard/youth_recommend.php">Recommendations</a></li>
      <?php if ($isHead): ?>
      <li><a class="nav-link" href="#" aria-disabled="true" onclick="return false;">Staff Accounts <span class="nav-soon">Soon</span></a></li>
      <?php endif; ?>
      <li><a class="nav-link" href="#" aria-disabled="true" onclick="return false;">Reports <span class="nav-soon">Soon</span></a></li>
    </ul>
    <div class="sidebar-footer">
      <span class="avatar"><?= $initial ?></span>
      <span class="sidebar-footer-text">
        <strong><?= htmlspecialchars($userName) ?></strong>
        <span><?= $roleLabel ?></span>
      </span>
    </div>
  </aside>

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
<?php
}