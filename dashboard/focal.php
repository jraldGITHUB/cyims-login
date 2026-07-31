<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/app.php';
require_once __DIR__ . '/../includes/session_guard.php';

require_role(['focal_person']);
$user = $_SESSION['user'];
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Focal Person Dashboard - CYIMS</title>
<link href="https://fonts.googleapis.com/css2?family=Public+Sans:wght@400;600;700&display=swap" rel="stylesheet">
<style>
  body { margin:0; font-family:'Public Sans',system-ui,sans-serif; background:#f7f8fa; color:#10182b; }
  .bar { display:flex; align-items:center; justify-content:space-between; padding:1rem 2rem; background:#0b2a63; color:#eef3fc; }
  .bar a { color:#eef3fc; text-decoration:none; font-size:0.85rem; border:1px solid rgba(238,243,252,.35); padding:.4rem .8rem; border-radius:6px; }
  main { max-width:760px; margin:3rem auto; padding:0 1.5rem; }
  .badge { display:inline-block; font-size:.72rem; letter-spacing:.08em; text-transform:uppercase; background:#e4ecfb; color:#0038a8; padding:.3rem .6rem; border-radius:20px; font-weight:700; margin-bottom:1rem; }
  h1 { font-size:1.6rem; margin:.2rem 0 .5rem; }
  ul { line-height:1.9; }
  .todo { color:#5b6472; font-size:.9rem; margin-top:2rem; padding-top:1.5rem; border-top:1px solid #e1e5ec; }
</style>
</head>
<body>
<div class="bar">
  <strong>CYIMS - MSWDO Libona</strong>
  <a href="<?= htmlspecialchars(BASE_URL) ?>/logout.php">Sign out</a>
</div>
<main>
  <span class="badge">Focal Person</span>
  <h1>Welcome, <?= htmlspecialchars($user['name']) ?>.</h1>
  <p>You're signed in with day-to-day encoding access. This is a placeholder home page, wire it up to the actual modules next:</p>
  <ul>
    <li>Youth Records Management - encode, search, and update profiles</li>
    <li>Skills and Livelihood Training Recommendation - profile-to-program and program-to-participants matching</li>
    <li>Program Management - maintain the training offerings youth get matched against</li>
    <li>Report Generation - quarterly, age-disaggregated Youth Profile report</li>
  </ul>
  <p class="todo">This page only proves the login and role guard work end to end. Replace this markup with the real dashboard once those modules exist.</p>
</main>
</body>
</html>
