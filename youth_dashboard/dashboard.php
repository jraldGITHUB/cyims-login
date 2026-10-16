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

// CSRF token for the Join / Decline buttons, plus one-time flash messages
// set by invitation_respond.php.
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
$csrfToken = $_SESSION['csrf_token'];
$flashError = $_SESSION['flash_error'] ?? null;
$flashSuccess = $_SESSION['flash_success'] ?? null;
unset($_SESSION['flash_error'], $_SESSION['flash_success']);

// ---- Load everything needed for this page in one round trip ----
// Every path below is deliberately NOT filtered by youth_id in PHP --
// see sql/youth_self_access.sql. RLS scopes each of these tables to
// "current_youth_id()" using this session's own access_token, so the
// same query a staff member's token would run against all rows returns
// only this youth's own data here. If that migration hasn't been run
// yet, these will come back empty (fails safe, not open).
//
// Invitations come from get_my_invitations() (sql/training_invitations.sql),
// a SECURITY DEFINER function that returns only THIS youth's pending
// invitations already joined with program name/dates/slots -- so this page
// doesn't depend on the youth being allowed to read training_programs.
[$youthRaw, $historyRaw, $matchesRaw, $invRaw] = supabase_request_multi([
    ['method' => 'GET', 'path' => '/rest/v1/youth_records?select=id,full_name,barangay,age,sex,category,employment_status,skills,interests', 'headers' => ['Authorization: Bearer ' . $accessToken]],
    ['method' => 'GET', 'path' => '/rest/v1/youth_training_history?select=completed_programs,dropped_programs,ongoing_programs', 'headers' => ['Authorization: Bearer ' . $accessToken]],
    ['method' => 'GET', 'path' => '/rest/v1/recommendation_log?select=program_name,match_percent,mode,created_at&order=match_percent.desc&limit=50', 'headers' => ['Authorization: Bearer ' . $accessToken]],
    ['method' => 'POST', 'path' => '/rest/v1/rpc/get_my_invitations', 'headers' => ['Authorization: Bearer ' . $accessToken, 'Content-Type: application/json'], 'body' => []],
]);

$youthResult = supabase_select_shape($youthRaw);
$youth = $youthResult['rows'][0] ?? null;
$loadError = !$youthResult['ok'] ? $youthResult['error'] : null;

if ($youth === null && $loadError === null) {
    $loadError = 'Your account isn\'t linked to a youth record yet. Please contact your barangay MSWDO focal person.';
}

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

// Pending invitations from MSWDO. A failed read just hides the panel;
// it never blocks the rest of the dashboard.
$invitationsResult = supabase_select_shape($invRaw);
$invitations = ($invitationsResult['ok'] ?? false) ? ($invitationsResult['rows'] ?? []) : [];

youth_header('My Dashboard', $displayName);
?>

<!-- Applies the youth's saved text size (Settings page) before the rest of the page draws. -->
<script src="<?= htmlspecialchars(BASE_URL) ?>/youth_dashboard/youth_prefs.js"></script>

<div class="yd-page-head yd-page-head-row">
  <div>
    <h1>Hi, <?= htmlspecialchars(explode(' ', trim($displayName))[0] ?: 'there') ?>!</h1>
    <p>Here's your profile, the training programs that fit you best, and where you stand.</p>
  </div>
  <a class="yd-settings-link" href="<?= htmlspecialchars(BASE_URL) ?>/youth_dashboard/settings.php">
    <svg width="16" height="16" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="10" cy="10" r="2.6"/><path d="M10 2.5v2M10 15.5v2M2.5 10h2M15.5 10h2M4.7 4.7l1.4 1.4M13.9 13.9l1.4 1.4M4.7 15.3l1.4-1.4M13.9 6.1l1.4-1.4"/></svg>
    Settings
  </a>
</div>

<?php if ($flashSuccess): ?>
  <div class="flash flash-success" role="status"><?= htmlspecialchars($flashSuccess) ?></div>
<?php endif; ?>
<?php if ($flashError): ?>
  <div class="flash flash-error" role="alert"><?= htmlspecialchars($flashError) ?></div>
<?php endif; ?>
<?php if ($loadError): ?>
  <div class="flash flash-error" role="alert"><?= htmlspecialchars($loadError) ?></div>
<?php endif; ?>

<?php if ($youth !== null): ?>

  <div class="yd-grid">

    <!-- Left column: profile + skills/interests (view-only) -->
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
        <p class="yd-panel-sub">Used to match you to training programs. Set by your MSWDO focal person.</p>

        <ul class="yd-info-list yd-info-list-stacked">
          <li>
            <span class="label">Skills</span>
            <span class="value"><?= trim((string) ($youth['skills'] ?? '')) !== '' ? nl2br(htmlspecialchars($youth['skills'])) : 'Not on file yet' ?></span>
          </li>
          <li>
            <span class="label">Interests</span>
            <span class="value"><?= trim((string) ($youth['interests'] ?? '')) !== '' ? nl2br(htmlspecialchars($youth['interests'])) : 'Not on file yet' ?></span>
          </li>
        </ul>
        <p class="yd-readonly-note">Want to change these? Ask your MSWDO focal person.</p>
      </div>
    </div>

    <!-- Right column: invitations, matches, status -->
    <div>

      <?php if (!empty($invitations)): ?>
      <!-- Shown only when MSWDO has invited this youth to a program. The
           youth decides -- nothing enrolls them until they press Join. -->
      <div class="yd-panel yd-invite-panel">
        <p class="yd-panel-title">
          Training invitations
          <span class="yd-invite-count"><?= count($invitations) ?></span>
        </p>
        <p class="yd-panel-sub">MSWDO invited you to join the programs below. Would you like to join?</p>
        <ul class="yd-invite-list">
          <?php foreach ($invitations as $inv): ?>
            <?php
              $metaBits = [];
              if (!empty($inv['start_date'])) {
                  $metaBits[] = 'Starts ' . htmlspecialchars((string) $inv['start_date']);
              }
              if (!empty($inv['end_date'])) {
                  $metaBits[] = 'Ends ' . htmlspecialchars((string) $inv['end_date']);
              }
              if ((int) ($inv['slots'] ?? 0) > 0) {
                  $metaBits[] = (int) $inv['slots'] . ' slots';
              }
            ?>
            <li class="yd-invite-item">
              <div class="yd-invite-info">
                <strong><?= htmlspecialchars((string) ($inv['program_name'] ?? 'Training program')) ?></strong>
                <?php if (!empty($metaBits)): ?><span><?= implode(' · ', $metaBits) ?></span><?php endif; ?>
              </div>
              <form method="post" action="invitation_respond.php" class="yd-invite-actions">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
                <input type="hidden" name="invitation_id" value="<?= htmlspecialchars((string) $inv['id']) ?>">
                <input type="hidden" name="return_to" value="<?= htmlspecialchars((string) ($_SERVER['REQUEST_URI'] ?? '')) ?>">
                <button type="submit" name="decision" value="accept" class="yd-invite-accept">Join</button>
                <button type="submit" name="decision" value="decline" class="yd-invite-decline"
                        onclick="return confirm('Decline this invitation?');">Decline</button>
              </form>
            </li>
          <?php endforeach; ?>
        </ul>
      </div>
      <?php endif; ?>

      <div class="yd-panel">
        <p class="yd-panel-title">Programs you've been matched to</p>
        <p class="yd-panel-sub">Based on your skills and interests, verified against your profile.</p>
        <?php if (empty($bestByProgram)): ?>
          <p class="yd-empty">No matches yet. Once MSWDO runs a matching analysis, your best-fit programs will show up here.</p>
        <?php else: ?>
          <ul class="yd-match-list">
            <?php foreach ($bestByProgram as $m): ?>
              <?php $pct = max(0, min(100, (int) $m['match_percent'])); ?>
              <li class="yd-match-item">
                <span class="yd-match-name"><?= htmlspecialchars($m['program_name']) ?></span>
                <span class="yd-match-percent"><?= $pct ?>%</span>
                <span class="yd-match-bar" role="presentation"><span style="width: <?= $pct ?>%"></span></span>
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
              <p class="yd-empty yd-empty-sm">None</p>
            <?php else: ?>
              <ul class="yd-chip-list"><?php foreach ($ongoingPrograms as $p): ?><li class="yd-chip"><?= htmlspecialchars($p) ?></li><?php endforeach; ?></ul>
            <?php endif; ?>
          </div>
          <div class="yd-status-col completed">
            <h4>Completed</h4>
            <?php if (empty($completedPrograms)): ?>
              <p class="yd-empty yd-empty-sm">None</p>
            <?php else: ?>
              <ul class="yd-chip-list"><?php foreach ($completedPrograms as $p): ?><li class="yd-chip"><?= htmlspecialchars($p) ?></li><?php endforeach; ?></ul>
            <?php endif; ?>
          </div>
          <div class="yd-status-col dropped">
            <h4>Dropped</h4>
            <?php if (empty($droppedPrograms)): ?>
              <p class="yd-empty yd-empty-sm">None</p>
            <?php else: ?>
              <ul class="yd-chip-list"><?php foreach ($droppedPrograms as $p): ?><li class="yd-chip"><?= htmlspecialchars($p) ?></li><?php endforeach; ?></ul>
            <?php endif; ?>
          </div>
        </div>
      </div>
    </div>

  </div>

<?php endif; ?>

<?php youth_footer(); ?>