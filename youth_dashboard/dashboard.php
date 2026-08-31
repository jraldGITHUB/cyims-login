<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/app.php';
require_once __DIR__ . '/../includes/session_guard.php';
require_once __DIR__ . '/../includes/supabase_client.php';
require_once __DIR__ . '/youth_layout.php';

// NOTE: assumes require_role() is generic to any role string, matching
// how it's already called elsewhere (require_role(['focal_person', 'head'])
// in dashboard/youth_recommend.php). Also assumes it redirects an
// unauthenticated/unauthorized visitor somewhere sensible for a youth --
// if it's hardcoded to send them to /login.php (the staff form) instead
// of /youth_login.php, that's worth fixing in session_guard.php itself.
require_role(['youth']);

$accessToken = $_SESSION['user']['access_token'] ?? '';
$displayName = $_SESSION['user']['name'] ?? 'there';

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
$csrfToken = $_SESSION['csrf_token'];

// ---- Load everything needed for this page in one round trip ----
// Every path below is deliberately NOT filtered by youth_id in PHP --
// see sql/youth_self_access.sql. RLS scopes each of these tables to
// "current_youth_id()" using this session's own access_token, so the
// same query a staff member's token would run against all rows returns
// only this youth's own data here. If that migration hasn't been run
// yet, these will come back empty (fails safe, not open).
[$youthRaw, $certsRaw, $historyRaw, $matchesRaw] = supabase_request_multi([
    ['method' => 'GET', 'path' => '/rest/v1/youth_records?select=id,full_name,barangay,age,sex,category,employment_status,skills,interests', 'headers' => ['Authorization: Bearer ' . $accessToken]],
    ['method' => 'GET', 'path' => '/rest/v1/youth_certifications_summary?select=certifications', 'headers' => ['Authorization: Bearer ' . $accessToken]],
    ['method' => 'GET', 'path' => '/rest/v1/youth_training_history?select=completed_programs,dropped_programs,ongoing_programs', 'headers' => ['Authorization: Bearer ' . $accessToken]],
    ['method' => 'GET', 'path' => '/rest/v1/recommendation_log?select=program_name,match_percent,mode,created_at&order=match_percent.desc&limit=50', 'headers' => ['Authorization: Bearer ' . $accessToken]],
]);

$youthResult = supabase_select_shape($youthRaw);
$youth = $youthResult['rows'][0] ?? null;
$loadError = !$youthResult['ok'] ? $youthResult['error'] : null;

if ($youth === null && $loadError === null) {
    $loadError = 'Your account isn\'t linked to a youth record yet. Please contact your barangay MSWDO focal person.';
}

$certsResult = supabase_select_shape($certsRaw);
$certifications = $certsResult['rows'][0]['certifications'] ?? [];

$historyResult = supabase_select_shape($historyRaw);
$historyRow = $historyResult['rows'][0] ?? [];
$ongoingPrograms = $historyRow['ongoing_programs'] ?? [];
$completedPrograms = $historyRow['completed_programs'] ?? [];
$droppedPrograms = $historyRow['dropped_programs'] ?? [];

$matchesResult = supabase_select_shape($matchesRaw);
// recommendation_log can hold several historical runs that each touched
// the same program -- collapse to one row per program, keeping the
// strongest match_percent seen, same "best result wins" idea the staff
// ranking table already uses elsewhere in this system.
$bestByProgram = [];
foreach ($matchesResult['rows'] ?? [] as $m) {
    $name = $m['program_name'] ?? null;
    if ($name === null) {
        continue;
    }
    if (!isset($bestByProgram[$name]) || $m['match_percent'] > $bestByProgram[$name]['match_percent']) {
        $bestByProgram[$name] = $m;
    }
}
usort($bestByProgram, static fn($a, $b) => $b['match_percent'] <=> $a['match_percent']);

// ---- Update skills & interests -- the only self-edit this page offers ----
// The RLS policy + trigger in sql/youth_self_access.sql are what actually
// enforce "youth can only touch these two columns" -- this PHP-level
// restriction (only ever sending skills/interests in the update payload)
// is a second layer, not the real boundary.
$updateError = null;
$updateSuccess = false;
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['update_profile']) && $youth !== null) {
    $submittedToken = $_POST['csrf_token'] ?? '';
    if ($csrfToken === '' || !hash_equals($csrfToken, $submittedToken)) {
        $updateError = 'Your session expired. Please try again.';
    } else {
        $newSkills = trim((string) ($_POST['skills'] ?? ''));
        $newInterests = trim((string) ($_POST['interests'] ?? ''));
        $updateResult = supabase_update($accessToken, 'youth_records', $youth['id'], [
            'skills' => $newSkills,
            'interests' => $newInterests,
        ]);
        if ($updateResult['ok']) {
            $youth['skills'] = $newSkills;
            $youth['interests'] = $newInterests;
            $updateSuccess = true;
        } else {
            $updateError = $updateResult['error'] ?? 'Could not save your changes. Please try again.';
        }
    }
}

youth_header('My Dashboard', $displayName);
?>

<div class="yd-page-head">
  <span class="eyebrow-sm">My Dashboard</span>
  <h1>Welcome, <?= htmlspecialchars(explode(' ', trim($displayName))[0] ?: 'there') ?></h1>
  <p>Your profile, matched training programs, and status in one place.</p>
</div>

<?php if ($loadError): ?>
  <div class="flash flash-error" role="alert"><?= htmlspecialchars($loadError) ?></div>
<?php endif; ?>

<?php if ($youth !== null): ?>

  <div class="yd-grid">

    <!-- Left column: profile + editable skills/interests -->
    <div>
      <div class="yd-panel">
        <p class="yd-profile-name"><?= htmlspecialchars($youth['full_name']) ?></p>
        <div class="yd-badge-row">
          <?php if (($youth['category'] ?? '') === 'OSY'): ?>
            <span class="yd-badge gold">Out-of-School Youth</span>
          <?php elseif (!empty($youth['category'])): ?>
            <span class="yd-badge blue"><?= htmlspecialchars($youth['category']) ?></span>
          <?php endif; ?>
          <?php if (!empty($youth['employment_status'])): ?>
            <span class="yd-badge <?= strcasecmp(trim($youth['employment_status']), 'Employed') === 0 ? 'green' : 'blue' ?>"><?= htmlspecialchars($youth['employment_status']) ?></span>
          <?php endif; ?>
        </div>
        <ul class="yd-info-list">
          <li><span class="label">Age</span><span class="value"><?= (int) $youth['age'] ?></span></li>
          <li><span class="label">Sex</span><span class="value"><?= htmlspecialchars($youth['sex'] ?? '—') ?></span></li>
          <li><span class="label">Barangay</span><span class="value"><?= htmlspecialchars($youth['barangay'] ?? '—') ?></span></li>
        </ul>
      </div>

      <div class="yd-panel">
        <p class="yd-panel-title">Skills &amp; interests</p>
        <p class="yd-panel-sub">Keep this up to date — it's what your training matches are based on.</p>

        <?php if ($updateSuccess): ?>
          <div class="flash flash-success" role="status" style="margin-bottom:1rem;">Saved. Your changes will be reflected the next time programs are matched.</div>
        <?php endif; ?>
        <?php if ($updateError): ?>
          <div class="flash flash-error" role="alert" style="margin-bottom:1rem;"><?= htmlspecialchars($updateError) ?></div>
        <?php endif; ?>

        <form method="post">
          <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
          <input type="hidden" name="update_profile" value="1">

          <div class="yd-field">
            <label for="skills">Skills</label>
            <textarea id="skills" name="skills" placeholder="e.g. Cooking, sewing, basic carpentry"><?= htmlspecialchars($youth['skills'] ?? '') ?></textarea>
          </div>

          <div class="yd-field">
            <label for="interests">Interests</label>
            <textarea id="interests" name="interests" placeholder="e.g. Food processing, dressmaking"><?= htmlspecialchars($youth['interests'] ?? '') ?></textarea>
          </div>

          <button type="submit" class="yd-save-btn">Save changes</button>
        </form>
      </div>
    </div>

    <!-- Right column: matches, status, certifications -->
    <div>
      <div class="yd-panel">
        <p class="yd-panel-title">Programs you've been matched to</p>
        <p class="yd-panel-sub">Based on your skills and interests, verified against your profile.</p>
        <?php if (empty($bestByProgram)): ?>
          <p class="yd-empty">No matches yet. Once MSWDO runs a matching analysis, your best-fit programs will show up here.</p>
        <?php else: ?>
          <ul class="yd-match-list">
            <?php foreach ($bestByProgram as $m): ?>
              <li class="yd-match-item">
                <span class="yd-match-name"><?= htmlspecialchars($m['program_name']) ?></span>
                <span class="yd-match-percent"><?= (int) $m['match_percent'] ?>%</span>
              </li>
            <?php endforeach; ?>
          </ul>
        <?php endif; ?>
      </div>

      <div class="yd-panel">
        <p class="yd-panel-title">Training status</p>
        <p class="yd-panel-sub">Programs you're enrolled in, have finished, or didn't complete.</p>
        <div class="yd-status-grid">
          <div class="yd-status-col ongoing">
            <h4>Ongoing</h4>
            <?php if (empty($ongoingPrograms)): ?>
              <p class="yd-empty" style="padding:0.5rem 0;">None</p>
            <?php else: ?>
              <ul class="yd-chip-list"><?php foreach ($ongoingPrograms as $p): ?><li class="yd-chip"><?= htmlspecialchars($p) ?></li><?php endforeach; ?></ul>
            <?php endif; ?>
          </div>
          <div class="yd-status-col completed">
            <h4>Completed</h4>
            <?php if (empty($completedPrograms)): ?>
              <p class="yd-empty" style="padding:0.5rem 0;">None</p>
            <?php else: ?>
              <ul class="yd-chip-list"><?php foreach ($completedPrograms as $p): ?><li class="yd-chip"><?= htmlspecialchars($p) ?></li><?php endforeach; ?></ul>
            <?php endif; ?>
          </div>
          <div class="yd-status-col dropped">
            <h4>Dropped</h4>
            <?php if (empty($droppedPrograms)): ?>
              <p class="yd-empty" style="padding:0.5rem 0;">None</p>
            <?php else: ?>
              <ul class="yd-chip-list"><?php foreach ($droppedPrograms as $p): ?><li class="yd-chip"><?= htmlspecialchars($p) ?></li><?php endforeach; ?></ul>
            <?php endif; ?>
          </div>
        </div>
      </div>

      <div class="yd-panel">
        <p class="yd-panel-title">Certifications</p>
        <?php if (empty($certifications)): ?>
          <p class="yd-empty">No certifications on file yet.</p>
        <?php else: ?>
          <div class="yd-cert-list">
            <?php foreach ($certifications as $cert): ?>
              <span class="yd-cert-chip">
                <svg width="13" height="13" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M4 10.5l3.5 3.5L16 6"/></svg>
                <?= htmlspecialchars($cert) ?>
              </span>
            <?php endforeach; ?>
          </div>
        <?php endif; ?>
      </div>
    </div>

  </div>

<?php endif; ?>

<?php youth_footer(); ?>
