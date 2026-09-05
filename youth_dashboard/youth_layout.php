<?php
declare(strict_types=1);

/**
 * Youth-area header. Self-contained rather than reusing
 * dashboard/dashboard_layout.php, since that file's internals (nav
 * structure, active-tab handling, etc.) are staff-specific and weren't
 * visible when this was written.
 *
 * @param array<string> $extraStyles Extra stylesheet paths (relative to BASE_URL), loaded after youth-dashboard.css
 */
function youth_header(string $pageTitle, string $displayName, array $extraStyles = []): void
{
    ?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= htmlspecialchars($pageTitle) ?> · Youth Livelihood Training Matching System</title>
<meta name="robots" content="noindex, nofollow">
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Fraunces:opsz,wght@9..144,500;9..144,560&family=Public+Sans:wght@400;500;600;700&display=swap" rel="stylesheet">
<link rel="stylesheet" href="<?= htmlspecialchars(BASE_URL) ?>/assets/css/auth.css">
<link rel="stylesheet" href="<?= htmlspecialchars(BASE_URL) ?>/assets/css/youth-dashboard.css">
<?php foreach ($extraStyles as $href): ?>
<link rel="stylesheet" href="<?= htmlspecialchars(BASE_URL . $href) ?>">
<?php endforeach; ?>
</head>
<body class="yd-body">

<header class="yd-topbar">
  <div class="yd-brand">
    <img src="<?= htmlspecialchars(BASE_URL) ?>/assets/images/libona-seal.png" alt="Seal of the Municipality of Libona" width="34" height="34" onerror="this.style.display='none'">
    <span class="yd-brand-text">
      <span class="office">MSWDO Libona</span>
      <span class="school">Youth Livelihood Training Matching System</span>
    </span>
  </div>
  <div class="yd-topbar-right">
    <span class="yd-greeting">Hi, <?= htmlspecialchars(explode(' ', trim($displayName))[0] ?: 'there') ?></span>
    <a class="yd-logout-link" href="<?= htmlspecialchars(BASE_URL) ?>/logout.php">Sign out</a>
  </div>
</header>

<main class="yd-main">
<?php
}

function youth_footer(): void
{
    ?>
</main>

<footer class="yd-footer">
  <p>© 2026 MSWDO Management System – Access restricted to authorized personnel and registered youth, in accordance with the Data Privacy Act of 2012.</p>
</footer>

</body>
</html>
<?php
}
