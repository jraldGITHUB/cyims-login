<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/app.php';
require_once __DIR__ . '/../includes/session_guard.php';
require_once __DIR__ . '/../includes/supabase_client.php';
require_once __DIR__ . '/youth_layout.php';

require_role(['youth']);

$accessToken = $_SESSION['user']['access_token'] ?? '';
$displayName = $_SESSION['user']['name'] ?? 'there';

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
$csrfToken = $_SESSION['csrf_token'];
$flashError = $_SESSION['flash_error'] ?? null;
$flashSuccess = $_SESSION['flash_success'] ?? null;
unset($_SESSION['flash_error'], $_SESSION['flash_success']);

// ---- Load everything needed for this page in one round trip ----
// RLS scopes each table to this youth via their own access_token.
// get_my_invitations()       -> pending invitations (sql/training_invitations.sql)
// get_my_program_schedule()  -> THEIR ongoing programs with venue/time/pin (1_migration.sql)
[$youthRaw, $historyRaw, $matchesRaw, $invRaw, $schedRaw] = supabase_request_multi([
    ['method' => 'GET', 'path' => '/rest/v1/youth_records?select=id,full_name,barangay,age,sex,category,employment_status,skills,interests', 'headers' => ['Authorization: Bearer ' . $accessToken]],
    ['method' => 'GET', 'path' => '/rest/v1/youth_training_history?select=completed_programs,dropped_programs,ongoing_programs', 'headers' => ['Authorization: Bearer ' . $accessToken]],
    ['method' => 'GET', 'path' => '/rest/v1/recommendation_log?select=program_name,match_percent,mode,created_at&order=match_percent.desc&limit=50', 'headers' => ['Authorization: Bearer ' . $accessToken]],
    ['method' => 'POST', 'path' => '/rest/v1/rpc/get_my_invitations', 'headers' => ['Authorization: Bearer ' . $accessToken, 'Content-Type: application/json'], 'body' => []],
    ['method' => 'POST', 'path' => '/rest/v1/rpc/get_my_program_schedule', 'headers' => ['Authorization: Bearer ' . $accessToken, 'Content-Type: application/json'], 'body' => []],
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
// Collapse to one row per program, keeping the strongest match_percent.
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

// A failed read just hides the panel; it never blocks the dashboard.
$invitationsResult = supabase_select_shape($invRaw);
$invitations = ($invitationsResult['ok'] ?? false) ? ($invitationsResult['rows'] ?? []) : [];

$scheduleResult = supabase_select_shape($schedRaw);
$schedule = ($scheduleResult['ok'] ?? false) ? ($scheduleResult['rows'] ?? []) : [];

/**
 * Google Maps directions link. Uses the exact pin when MSWDO set one,
 * otherwise falls back to searching the venue name. Empty string = no venue.
 * (No API key needed for this URL format.)
 */
function directions_url(array $s): string
{
    $lat = $s['latitude'] ?? null;
    $lng = $s['longitude'] ?? null;
    if ($lat !== null && $lng !== null && $lat !== '' && $lng !== '') {
        $dest = $lat . ',' . $lng;
    } else {
        $dest = trim((string) ($s['location'] ?? ''));
        if ($dest === '') {
            return '';
        }
        $dest .= ', Libona, Bukidnon';
    }
    return 'https://www.google.com/maps/dir/?api=1&destination=' . urlencode($dest) . '&travelmode=driving';
}

/**
 * Drop button form. Only rendered for programs the youth is currently
 * enrolled in as ongoing. The server re-checks ownership and status
 * (drop_my_enrollment() in SQL), so this is just the UI.
 */
function drop_form(string $programId, string $programName, string $csrfToken): string
{
    return '<form method="post" action="enrollment_drop.php" class="yd-drop-form" data-drop-name="' . htmlspecialchars($programName) . '">'
        . '<input type="hidden" name="csrf_token" value="' . htmlspecialchars($csrfToken) . '">'
        . '<input type="hidden" name="program_id" value="' . htmlspecialchars($programId) . '">'
        . '<input type="hidden" name="return_to" value="' . htmlspecialchars((string) ($_SERVER['REQUEST_URI'] ?? '')) . '">'
        . '<button type="submit" class="yd-drop-btn">Drop</button>'
        . '</form>';
}

// program name -> program id, for programs the youth is ongoing in
$dropIdByName = [];
foreach ($schedule as $s) {
    if (!empty($s['program_id']) && !empty($s['program_name'])) {
        $dropIdByName[$s['program_name']] = (string) $s['program_id'];
    }
}

youth_header('My Dashboard', $displayName);
?>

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

    <!-- Right column: invitations, schedule, matches, status -->
    <div>

      <?php if (!empty($invitations)): ?>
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

      <?php if (!empty($schedule)): ?>
      <!-- NEW: where & when for programs this youth has joined -->
      <div class="yd-panel">
        <p class="yd-panel-title">Where &amp; when</p>
        <p class="yd-panel-sub">Your programs. Tap Get directions to open Google Maps.</p>
        <ul class="yd-loc-list">
          <?php foreach ($schedule as $s): ?>
            <?php
              $dates = '';
              if (!empty($s['start_date'])) {
                  $dates = date('M j, Y', (int) strtotime((string) $s['start_date']));
                  if (!empty($s['end_date'])) {
                      $dates .= ' – ' . date('M j, Y', (int) strtotime((string) $s['end_date']));
                  }
              }
              $time = '';
              if (!empty($s['start_time'])) {
                  $time = date('g:i A', (int) strtotime((string) $s['start_time']));
                  if (!empty($s['end_time'])) {
                      $time .= ' – ' . date('g:i A', (int) strtotime((string) $s['end_time']));
                  }
              }
              $dirUrl = directions_url($s);
            ?>
            <li class="yd-loc-item">
              <div class="yd-loc-head">
                <strong><?= htmlspecialchars((string) ($s['program_name'] ?? 'Training program')) ?></strong>
                <?php if (!empty($s['program_id'])): ?>
                  <?= drop_form((string) $s['program_id'], (string) ($s['program_name'] ?? 'this program'), $csrfToken) ?>
                <?php endif; ?>
              </div>
              <?php if ($dates !== ''): ?><span class="yd-loc-line">📅 <?= htmlspecialchars($dates) ?></span><?php endif; ?>
              <?php if ($time !== ''): ?><span class="yd-loc-line">🕒 <?= htmlspecialchars($time) ?></span><?php endif; ?>
              <?php if (!empty($s['location'])): ?><span class="yd-loc-line">📍 <?= htmlspecialchars((string) $s['location']) ?></span><?php endif; ?>
              <?php if ($dirUrl !== ''): ?>
                <a class="yd-loc-btn" href="<?= htmlspecialchars($dirUrl) ?>" target="_blank" rel="noopener noreferrer">
                  <svg width="16" height="16" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M10 17s6-5.2 6-9.5A6 6 0 004 7.5C4 11.8 10 17 10 17z"/><circle cx="10" cy="7.5" r="2"/></svg>
                  Get directions
                </a>
              <?php else: ?>
                <span class="yd-empty yd-empty-sm">Venue not set yet. Ask your MSWDO focal person.</span>
              <?php endif; ?>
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
              <ul class="yd-chip-list">
                <?php foreach ($ongoingPrograms as $p): ?>
                  <li class="yd-chip yd-chip-row">
                    <span><?= htmlspecialchars($p) ?></span>
                    <?php if (isset($dropIdByName[$p])): ?><?= drop_form($dropIdByName[$p], (string) $p, $csrfToken) ?><?php endif; ?>
                  </li>
                <?php endforeach; ?>
              </ul>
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

<!-- Drop confirmation dialog -->
<div class="yd-modal-backdrop" id="yd-drop-modal" hidden>
  <div class="yd-modal" role="dialog" aria-modal="true" aria-labelledby="yd-drop-title" aria-describedby="yd-drop-text">
    <div class="yd-modal-icon" aria-hidden="true">
      <svg width="26" height="26" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M10 3.5l7.2 12.5H2.8z"/><path d="M10 8.5v3.2M10 14h.01"/></svg>
    </div>
    <h2 id="yd-drop-title">Drop this program?</h2>
    <p id="yd-drop-text"></p>
    <div class="yd-modal-actions">
      <button type="button" class="yd-modal-cancel" id="yd-drop-cancel">Keep my slot</button>
      <button type="button" class="yd-modal-confirm" id="yd-drop-confirm">Yes, drop</button>
    </div>
  </div>
</div>

<script>
(function () {
  var modal = document.getElementById('yd-drop-modal');
  if (!modal) { return; }
  var text = document.getElementById('yd-drop-text');
  var cancelBtn = document.getElementById('yd-drop-cancel');
  var confirmBtn = document.getElementById('yd-drop-confirm');
  var pendingForm = null, lastFocus = null;

  function open(form) {
    pendingForm = form;
    lastFocus = document.activeElement;
    text.textContent = 'You are about to leave "' + (form.getAttribute('data-drop-name') || 'this program') + '". Your slot will be freed for another youth.';
    modal.hidden = false;
    document.body.classList.add('yd-modal-open');
    cancelBtn.focus();
  }
  function close() {
    modal.hidden = true;
    document.body.classList.remove('yd-modal-open');
    pendingForm = null;
    if (lastFocus && lastFocus.focus) { lastFocus.focus(); }
  }

  document.querySelectorAll('form.yd-drop-form').forEach(function (f) {
    f.addEventListener('submit', function (e) { e.preventDefault(); open(f); });
  });
  cancelBtn.addEventListener('click', close);
  confirmBtn.addEventListener('click', function () {
    if (!pendingForm) { return; }
    confirmBtn.disabled = true;
    confirmBtn.textContent = 'Dropping…';
    pendingForm.submit();
  });
  modal.addEventListener('click', function (e) { if (e.target === modal) { close(); } });
  document.addEventListener('keydown', function (e) {
    if (modal.hidden) { return; }
    if (e.key === 'Escape') { close(); }
    if (e.key === 'Tab') { // keep focus inside the dialog
      var items = [cancelBtn, confirmBtn];
      var i = items.indexOf(document.activeElement);
      e.preventDefault();
      items[(i + (e.shiftKey ? -1 : 1) + items.length) % items.length].focus();
    }
  });
})();
</script>

<?php youth_footer(); ?>