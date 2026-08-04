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
<div class="gov-ribbon" aria-hidden="true"></div>
<div class="app-shell">
  <aside class="sidebar" id="sidebar">
    <div class="sidebar-brand">
      <span class="brand-mark" aria-hidden="true">
        <img src="<?= htmlspecialchars(BASE_URL) ?>/assets/img/libona-seal.png" alt="" width="42" height="42">
      </span>
      <span class="sidebar-brand-text">
        <strong>CYIMS</strong>
        <span>MSWDO Libona</span>
      </span>
      <button class="sidebar-toggle" type="button" aria-label="Toggle menu" onclick="document.getElementById('sidebar').classList.toggle('is-open')">☰</button>
    </div>
    <ul class="sidebar-nav">
      <li>
        <a class="nav-link<?= $activeNav === 'dashboard' ? ' is-active' : '' ?>" href="<?= htmlspecialchars(BASE_URL) ?>/dashboard/<?= $isHead ? 'head' : 'focal' ?>.php">
          <svg class="icon" width="17" height="17" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><rect x="2.5" y="2.5" width="6.5" height="6.5" rx="1.2"/><rect x="11" y="2.5" width="6.5" height="6.5" rx="1.2"/><rect x="2.5" y="11" width="6.5" height="6.5" rx="1.2"/><rect x="11" y="11" width="6.5" height="6.5" rx="1.2"/></svg>
          Dashboard
        </a>
      </li>
      <li>
        <a class="nav-link<?= $activeNav === 'youth_records' ? ' is-active' : '' ?>" href="<?= htmlspecialchars(BASE_URL) ?>/dashboard/youth_records.php">
          <svg class="icon" width="17" height="17" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><rect x="2.5" y="4" width="15" height="12" rx="1.6"/><circle cx="7.3" cy="9" r="1.8"/><path d="M4.6 13.2c.5-1.3 1.5-2 2.7-2s2.2.7 2.7 2"/><line x1="12.3" y1="8" x2="15.2" y2="8"/><line x1="12.3" y1="11" x2="15.2" y2="11"/></svg>
          Youth Records
        </a>
      </li>
      <li>
        <a class="nav-link" href="#" aria-disabled="true" onclick="return false;">
          <svg class="icon" width="17" height="17" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><path d="M3 4.8c0-.7.6-1.2 1.3-1.1 2 .3 4 .9 5.7 2 1.7-1.1 3.7-1.7 5.7-2 .7-.1 1.3.4 1.3 1.1v9.6c0 .6-.5 1-1 1.1-2.1.2-4.1.8-6 1.9-1.9-1.1-3.9-1.7-6-1.9-.5-.1-1-.5-1-1.1z"/><line x1="10" y1="5.7" x2="10" y2="16.4"/></svg>
          Training Programs
          <span class="nav-soon">Soon</span>
        </a>
      </li>
      <li>
        <a class="nav-link<?= $activeNav === 'recommend' ? ' is-active' : '' ?>" href="<?= htmlspecialchars(BASE_URL) ?>/dashboard/youth_recommend.php">
          <svg class="icon" width="17" height="17" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><circle cx="10" cy="10" r="7"/><circle cx="10" cy="10" r="3.6"/><circle cx="10" cy="10" r="0.8" fill="currentColor" stroke="none"/></svg>
          Recommendations
        </a>
      </li>
      <?php if ($isHead): ?>
      <li>
        <a class="nav-link" href="#" aria-disabled="true" onclick="return false;">
          <svg class="icon" width="17" height="17" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><circle cx="6.8" cy="6.3" r="2.7"/><path d="M2.3 16c0-2.7 2-4.6 4.5-4.6s4.5 1.9 4.5 4.6"/><circle cx="14" cy="6" r="2" /><path d="M12.5 8.9c.4-.2 1-.3 1.5-.3 1.8 0 3.5 1.6 3.5 3.7" /></svg>
          Staff Accounts
          <span class="nav-soon">Soon</span>
        </a>
      </li>
      <?php endif; ?>
      <li>
        <a class="nav-link" href="#" aria-disabled="true" onclick="return false;">
          <svg class="icon" width="17" height="17" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><path d="M5.5 2.8h6.2l3.3 3.3v10.4a1 1 0 0 1-1 1h-8.5a1 1 0 0 1-1-1V3.8a1 1 0 0 1 1-1z"/><path d="M11.5 2.8v3.5h3.5"/><line x1="6.7" y1="10.8" x2="12.6" y2="10.8"/><line x1="6.7" y1="13.6" x2="12.6" y2="13.6"/></svg>
          Reports
          <span class="nav-soon">Soon</span>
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
  <div class="app-main">
    <header class="topbar">
      <div class="topbar-title">
        <h1><?= htmlspecialchars($pageTitle) ?></h1>
        <?php if ($pageSubtitle !== ''): ?><p><?= htmlspecialchars($pageSubtitle) ?></p><?php endif; ?>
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