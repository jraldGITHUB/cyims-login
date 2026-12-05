<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/app.php';
require_once __DIR__ . '/../includes/session_guard.php';
require_once __DIR__ . '/../includes/supabase_client.php';
require_once __DIR__ . '/../includes/live_refresh.php';
require_once __DIR__ . '/dashboard_layout.php';

// View-only for Head, same convention as youth_records.php and
// training_programs.php -- inviting/removing/changing status is Focal
// Person work.
require_role(['focal_person', 'head']);

$accessToken = $_SESSION['user']['access_token'] ?? '';
$userRole = $_SESSION['user']['role'] ?? 'focal_person';
$isFocal = $userRole === 'focal_person';

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
$csrfToken = $_SESSION['csrf_token'];

// Background refreshes (live_refresh.js) must NOT swallow a one-time message
// that a normal page load is meant to show.
$isLiveRefresh = ($_SERVER['HTTP_X_LIVE_REFRESH'] ?? '') === '1';
if ($isLiveRefresh) {
    $flashError = null;
    $flashSuccess = null;
} else {
    $flashError = $_SESSION['flash_error'] ?? null;
    $flashSuccess = $_SESSION['flash_success'] ?? null;
    unset($_SESSION['flash_error'], $_SESSION['flash_success']);
}

$programId = trim((string) ($_GET['program_id'] ?? ''));
if ($programId === '') {
    header('Location: ' . BASE_URL . '/dashboard/training_programs.php');
    exit;
}

$connectionError = null;

$programResult = supabase_select_one($accessToken, 'training_programs', $programId, 'id,name,status,slots,start_date,end_date');
$program = $programResult['row'];
if (!$programResult['ok'] || $program === null) {
    $_SESSION['flash_error'] = 'That training program could not be found.';
    header('Location: ' . BASE_URL . '/dashboard/training_programs.php');
    exit;
}

// Current participants for this program, and every youth record --
// joined together in PHP since PostgREST doesn't do cross-table joins
// in one call the way a raw SQL query would.
$enrollResult = supabase_select(
    $accessToken, 'training_enrollments',
    'select=id,youth_id,status,enrolled_at&program_id=eq.' . urlencode($programId) . '&order=enrolled_at.asc'
);
$enrollments = $enrollResult['rows'];
if (!$enrollResult['ok']) {
    $connectionError = $enrollResult['error'];
}

// "Already joined" = currently ongoing or completed -- NOT dropped.
// A dropped participant is deliberately still eligible to appear as a
// candidate again below (Recommended Participants / All Youth), since
// dropping out isn't a permanent disqualification -- circumstances
// change and staff may want to invite them again later.
$joinedYouthIds = array_column(
    array_filter($enrollments, static fn(array $e): bool => $e['status'] !== 'dropped'),
    'youth_id'
);

// ---- Invitations for THIS program ----
// Enrolling is no longer something the focal person does directly: they
// INVITE a youth, and the youth accepts or declines from their own
// dashboard (youth/invitation_respond.php). The enrollment row only
// appears once the youth accepts.
//   pending  -> shows an "Invited" pill + Cancel instead of a Send button
//   declined -> shows a small "Declined" pill; staff may still re-invite
$pendingInviteIds = [];
$declinedInviteIds = [];
$invResult = supabase_select(
    $accessToken, 'training_invitations',
    'select=youth_id,status,created_at&program_id=eq.' . urlencode($programId)
        . '&status=in.(pending,declined)&order=created_at.desc'
);
if ($invResult['ok']) {
    foreach ($invResult['rows'] as $inv) {
        if ($inv['status'] === 'pending') {
            $pendingInviteIds[$inv['youth_id']] = true;
        } elseif ($inv['status'] === 'declined') {
            $declinedInviteIds[$inv['youth_id']] = true;
        }
    }
} elseif ($connectionError === null) {
    $connectionError = $invResult['error'];
}

$allYouthResult = supabase_select($accessToken, 'youth_records', 'select=id,full_name,barangay,category,skills,auth_user_id&order=full_name.asc');
$allYouth = $allYouthResult['rows'];
if (!$allYouthResult['ok'] && $connectionError === null) {
    $connectionError = $allYouthResult['error'];
}
$youthById = [];
// A youth "has an account" when youth_records.auth_user_id is set (the same
// link current_youth_id() uses). Read straight from the youth list -- no
// extra request, no role-dependent helper that could silently return nothing.
$accountYouthIds = [];
foreach ($allYouth as $y) {
    $youthById[$y['id']] = $y;
    if (!empty($y['auth_user_id'])) {
        $accountYouthIds[$y['id']] = true;
    }
}

// ---- Recommended participants for THIS program ----
// Read from the saved analyses (recommendation_analysis_runs) through
// get_program_recommended_youth() (8_program_recommendations.sql) -- NOT
// from PHP session data. This means the table is populated correctly
// whether staff arrived here by clicking "Invite" on the Recommendations
// page, or navigated here directly. The function returns each youth's
// single BEST match_percent for this program across all saved analyses
// (programs are matched by NAME, as the analyses store the name).
[$recRaw] = supabase_request_multi([[
    'method' => 'POST',
    'path' => '/rest/v1/rpc/get_program_recommended_youth',
    'headers' => ['Authorization: Bearer ' . $accessToken, 'Content-Type: application/json'],
    'body' => ['p_program_name' => (string) $program['name']],
]]);
$recResult = supabase_select_shape($recRaw);
if (!($recResult['ok'] ?? false) && $connectionError === null) {
    $connectionError = $recResult['error'] ?? 'Could not load the recommended participants.';
}
$bestMatchByYouth = [];
foreach ($recResult['rows'] ?? [] as $row) {
    $yid = $row['youth_id'];
    $pct = (int) $row['match_percent'];
    if (!isset($bestMatchByYouth[$yid]) || $pct > $bestMatchByYouth[$yid]) {
        $bestMatchByYouth[$yid] = $pct;
    }
}

// Recommended, not currently joined (dropped participants ARE eligible
// to reappear here -- see $joinedYouthIds above), and the youth record
// still exists. $recommendedYouthIds is reused below to keep the "All
// Youth" table from repeating anyone already shown here.
$recommendedYouthIds = [];
$recommendedYouth = [];
foreach ($bestMatchByYouth as $yid => $matchPercent) {
    if (in_array($yid, $joinedYouthIds, true)) {
        continue;
    }
    if (!isset($youthById[$yid])) {
        continue;
    }
    $recommendedYouthIds[] = $yid;
    $recommendedYouth[] = $youthById[$yid] + ['match_percent' => $matchPercent];
}
usort($recommendedYouth, static fn($a, $b) => $b['match_percent'] <=> $a['match_percent']);

// Only youth who are NOT currently joined (ongoing/completed) AND NOT
// already listed in the Recommended Participants table above show up
// here. A previously dropped participant is deliberately still shown --
// see $joinedYouthIds above -- so staff can invite them again if
// circumstances change. A name already visible above doesn't need to be
// repeated in this second, unranked list.
$search = trim((string) ($_GET['search'] ?? ''));
$availableYouth = array_values(array_filter($allYouth, static function (array $y) use ($joinedYouthIds, $recommendedYouthIds, $search): bool {
    if (in_array($y['id'], $joinedYouthIds, true)) {
        return false;
    }
    if (in_array($y['id'], $recommendedYouthIds, true)) {
        return false;
    }
    if ($search !== '' && stripos($y['full_name'], $search) === false) {
        return false;
    }
    return true;
}));

$statusLabels = ['ongoing' => 'Ongoing', 'completed' => 'Completed', 'dropped' => 'Dropped'];
$statusColors = ['ongoing' => 'blue', 'completed' => 'green', 'dropped' => 'gold'];

// New invitations are allowed while a program is Active or Upcoming --
// recruiting people ahead of a program's start date is normal.
// training_invitation_send.php enforces the same rule server-side (the
// real boundary, since youth_recommend.php's "Invite" button also posts
// there, and respond_to_invitation() re-checks it again when the youth
// accepts) -- this is just what the UI shows so a focal person sees why
// before they even click.
$programCanEnroll = in_array($program['status'] ?? '', ['Active', 'Upcoming'], true);

// ---- "Do we have enough recommended candidates?" ----
// Free slots = total - enrolled/completed - pending invitations. Recommended
// candidates who can actually be invited = not already invited, haven't
// declined, and have an account. If there are fewer of those than free
// slots, the "All Youth" backup list below shows a "Need N more" hint.
$programSlots = (int) $program['slots'];
$freeSlots = $programSlots > 0 ? max(0, $programSlots - count($joinedYouthIds) - count($pendingInviteIds)) : 0;
$recommendedInvitable = 0;
foreach ($recommendedYouth as $ry) {
    $rid = (string) $ry['id'];
    if (isset($pendingInviteIds[$rid]) || isset($declinedInviteIds[$rid]) || !isset($accountYouthIds[$rid])) {
        continue;
    }
    $recommendedInvitable++;
}
$backupShortfall = ($programCanEnroll && $programSlots > 0) ? max(0, $freeSlots - $recommendedInvitable) : 0;
// The backup list stays collapsed unless the person is searching in it.
$backupOpen = $search !== '';

// ---- Numbers for the capacity strip at the top ----
$enrolledCount = count($joinedYouthIds);       // ongoing + completed (a dropped youth frees a slot)
$pendingCount = count($pendingInviteIds);
$declinedCount = count($declinedInviteIds);
$enrolledPct = $programSlots > 0 ? min(100, (int) round($enrolledCount / $programSlots * 100)) : 0;
$pendingPct = $programSlots > 0 ? min(100 - $enrolledPct, (int) round($pendingCount / $programSlots * 100)) : 0;
$statusPillColor = ['Active' => 'blue', 'Completed' => 'green', 'Upcoming' => 'gold'][$program['status'] ?? ''] ?? 'gray';

/** Two-letter initials for the small avatar circles. */
function tpp_initials(string $name): string
{
    $parts = array_values(array_filter(preg_split('/\s+/', trim($name)) ?: []));
    if (count($parts) === 0) {
        return '?';
    }
    if (count($parts) === 1) {
        return strtoupper(substr($parts[0], 0, 2));
    }
    return strtoupper(substr($parts[0], 0, 1) . substr($parts[count($parts) - 1], 0, 1));
}

/**
 * Renders the action cell for one candidate row (used by both the
 * Recommended Participants and All Youth tables, so the invite UI is
 * defined exactly once):
 *   - invitation pending  -> "Invited" pill + Cancel link
 *   - otherwise           -> "Send invitation" button (disabled with a
 *                            tooltip if the program isn't Active/Upcoming),
 *                            plus a small "Declined" pill if they said no
 *                            to an earlier invitation.
 * Head is view-only: only the invitation STATUS is shown (Invited /
 * Declined), never a button or form. Sending and cancelling are Focal
 * Person only -- training_invitation_send.php enforces that server-side
 * with require_role(['focal_person']); this just keeps the UI honest.
 *
 * $anchor (optional) is appended to the redirect so the page comes back
 * to the same spot -- used by the collapsed "All Youth" list so it stays
 * open after sending an invitation from it.
 */
$renderInviteCell = static function (string $youthId, string $anchor = '') use ($isFocal, $accountYouthIds, $pendingInviteIds, $declinedInviteIds, $programId, $csrfToken, $programCanEnroll): void {
    if (!$isFocal) {
        if (isset($pendingInviteIds[$youthId])) {
            echo '<span class="pill gold" title="Waiting for the youth to accept or decline">Invited</span>';
        } elseif (isset($declinedInviteIds[$youthId])) {
            echo '<span class="pill gray" title="This youth declined an earlier invitation">Declined</span>';
        } elseif (!isset($accountYouthIds[$youthId])) {
            echo '<span class="pill gray" title="This youth has no account yet">No account</span>';
        } else {
            echo '<span class="yr-dash">&mdash;</span>';
        }
        return;
    }

    $action = htmlspecialchars(BASE_URL) . '/dashboard/training_invitation_send.php';
    $redirectTo = htmlspecialchars((string) ($_SERVER['REQUEST_URI'] ?? '') . ($anchor !== '' ? '#' . $anchor : ''));
    $csrf = htmlspecialchars($csrfToken);
    $pid = htmlspecialchars($programId);
    $yid = htmlspecialchars($youthId);

    if (isset($pendingInviteIds[$youthId])) {
        echo '<form method="post" action="' . $action . '" class="tpp-invite-wrap">';
        echo '<input type="hidden" name="csrf_token" value="' . $csrf . '">';
        echo '<input type="hidden" name="action" value="cancel">';
        echo '<input type="hidden" name="program_id" value="' . $pid . '">';
        echo '<input type="hidden" name="youth_id" value="' . $yid . '">';
        echo '<input type="hidden" name="redirect_to" value="' . $redirectTo . '">';
        echo '<span class="pill gold" title="Waiting for the youth to accept or decline">Invited</span>';
        echo '<button type="submit" class="tpp-invite-cancel" onclick="return confirm(\'Cancel this invitation?\');">Cancel</button>';
        echo '</form>';
        return;
    }

    echo '<form method="post" action="' . $action . '" class="tpp-invite-wrap">';
    echo '<input type="hidden" name="csrf_token" value="' . $csrf . '">';
    echo '<input type="hidden" name="program_id" value="' . $pid . '">';
    echo '<input type="hidden" name="youth_id" value="' . $yid . '">';
    echo '<input type="hidden" name="redirect_to" value="' . $redirectTo . '">';
    if (isset($declinedInviteIds[$youthId])) {
        echo '<span class="pill gray" title="This youth declined an earlier invitation">Declined</span>';
    }

    // The button is ALWAYS shown. When it can't be used it is disabled and a
    // hover tooltip says why -- no account, program not Active/Upcoming, or
    // both. (Enforced server-side and in the database as well; this is just
    // what the person sees.)
    $reasons = [];
    if (!isset($accountYouthIds[$youthId])) {
        $reasons[] = 'No account yet';
    }
    if (!$programCanEnroll) {
        $reasons[] = 'Program is not Active or Upcoming';
    }

    if (empty($reasons)) {
        echo '<button type="submit" class="tpp-enroll-btn">&#9993; Send invitation</button>';
    } else {
        echo '<span class="tpp-enroll-tip" data-tooltip="' . htmlspecialchars(implode(' · ', $reasons)) . '" tabindex="0">';
        echo '<button type="submit" class="tpp-enroll-btn" disabled>&#9993; Send invitation</button>';
        echo '</span>';
    }
    echo '</form>';
};

$activeNav = 'training_programs';
dashboard_header('training_programs', 'Manage Participants', $program['name'], ['/assets/css/training_programs.css', '/assets/css/training_participants.css']);
?>

<a class="yr-btn yr-btn-outline" style="margin-bottom:1.25rem;" href="<?= htmlspecialchars(BASE_URL) ?>/dashboard/training_programs.php">&larr; Back to Training Programs</a>

<?php if ($connectionError): ?>
  <div class="panel" style="border-color:#f3c6c6; background:#fbe9eb; margin-bottom:1.5rem;">
    <p style="margin:0; font-size:0.85rem; color:#a90f21;"><?= htmlspecialchars($connectionError) ?></p>
  </div>
<?php endif; ?>
<?php if ($flashSuccess): ?>
  <div class="panel" style="border-color:#bfe0c8; background:#eaf3ec; margin-bottom:1.5rem;">
    <p style="margin:0; font-size:0.85rem; color:#2f6b46;"><?= htmlspecialchars($flashSuccess) ?></p>
  </div>
<?php endif; ?>
<?php if ($flashError): ?>
  <div class="panel" style="border-color:#f3c6c6; background:#fbe9eb; margin-bottom:1.5rem;">
    <p style="margin:0; font-size:0.85rem; color:#a90f21;"><?= htmlspecialchars($flashError) ?></p>
  </div>
<?php endif; ?>

<!-- LIVE REGION: live_refresh.js replaces everything inside this div when an
     invitation or enrollment changes (e.g. a youth joins or declines), so no
     manual refresh is needed. -->
<div id="live-region">

<!-- ===== CAPACITY STRIP: how full is this program, at a glance ===== -->
<section class="tpp-summary" aria-label="Program capacity">
  <div class="tpp-summary-head">
    <span class="pill <?= $statusPillColor ?>"><?= htmlspecialchars((string) ($program['status'] ?? '')) ?></span>
    <?php if (!empty($program['start_date'])): ?>
      <span class="tpp-summary-dates">
        <svg width="14" height="14" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="3" y="4.5" width="14" height="12" rx="1.5"/><path d="M3 8h14M7 2.5v3M13 2.5v3"/></svg>
        <?= htmlspecialchars(date('M j, Y', (int) strtotime((string) $program['start_date']))) ?><?= !empty($program['end_date']) ? ' &ndash; ' . htmlspecialchars(date('M j, Y', (int) strtotime((string) $program['end_date']))) : '' ?>
      </span>
    <?php endif; ?>
  </div>

  <?php if ($programSlots > 0): ?>
    <p class="tpp-cap-line"><strong class="tpp-cap-num"><?= (int) $enrolledCount ?></strong><span class="tpp-cap-of"> of <?= $programSlots ?> slots taken</span></p>
    <div class="tpp-cap-bar" role="img" aria-label="<?= (int) $enrolledCount ?> enrolled, <?= (int) $pendingCount ?> invited, <?= (int) $freeSlots ?> open of <?= $programSlots ?> slots">
      <span class="tpp-seg is-enrolled" style="width:<?= $enrolledPct ?>%"></span><span class="tpp-seg is-invited" style="width:<?= $pendingPct ?>%"></span>
    </div>
  <?php else: ?>
    <p class="tpp-cap-line"><strong class="tpp-cap-num"><?= (int) $enrolledCount ?></strong><span class="tpp-cap-of"> enrolled &mdash; no slot limit set</span></p>
  <?php endif; ?>

  <ul class="tpp-legend">
    <li><span class="tpp-dot is-enrolled"></span>Enrolled <strong><?= (int) $enrolledCount ?></strong></li>
    <li><span class="tpp-dot is-invited"></span>Invited, waiting <strong><?= (int) $pendingCount ?></strong></li>
    <?php if ($programSlots > 0): ?><li><span class="tpp-dot is-open"></span>Open <strong><?= (int) $freeSlots ?></strong></li><?php endif; ?>
    <?php if ($declinedCount > 0): ?><li class="is-muted">Declined <strong><?= (int) $declinedCount ?></strong></li><?php endif; ?>
  </ul>
</section>

<div class="panel yr-table-panel" style="margin-bottom:1.5rem;">
  <p class="panel-title">Enrolled participants <span class="tpp-count"><?= (int) $enrolledCount ?></span></p>

  <?php if (empty($enrollments)): ?>
    <div class="tpp-empty">
      <svg width="26" height="26" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="7" cy="6.5" r="2.6"/><path d="M2.3 16c0-2.7 2.1-4.7 4.7-4.7s4.7 2 4.7 4.7"/><circle cx="14.5" cy="7" r="1.9"/><path d="M12.6 11.9c1.9.4 3.2 1.9 3.2 4.1"/></svg>
      <p>No one has joined yet.<?= $isFocal ? ' Send invitations below &mdash; youth appear here once they accept.' : '' ?></p>
    </div>
  <?php else: ?>
    <div class="yr-table-scroll">
      <table class="yr-table tpp-table">
        <thead>
          <tr>
            <th>Full Name</th>
            <th>Barangay</th>
            <th>Classification</th>
            <th>Status</th>
            <?php if ($isFocal): ?><th></th><?php endif; ?>
          </tr>
        </thead>
        <tbody>
          <?php foreach ($enrollments as $e): ?>
            <?php $y = $youthById[$e['youth_id']] ?? null; ?>
            <tr>
              <td class="tpp-cell-name"><span class="tpp-person"><span class="tpp-avatar" aria-hidden="true"><?= htmlspecialchars(tpp_initials((string) ($y['full_name'] ?? '?'))) ?></span><span class="yr-name"><?= htmlspecialchars($y['full_name'] ?? '(deleted youth record)') ?></span></span></td>
              <td data-label="Barangay"><?= htmlspecialchars($y['barangay'] ?? '—') ?></td>
              <td data-label="Classification"><?php if ($y): ?><span class="pill <?= $y['category'] === 'ISY' ? 'green' : 'gold' ?>"><?= htmlspecialchars($y['category']) ?></span><?php else: ?>—<?php endif; ?></td>
              <td data-label="Status">
                <?php if ($isFocal): ?>
                  <form method="post" action="<?= htmlspecialchars(BASE_URL) ?>/dashboard/training_participant_save.php" style="display:flex; gap:0.4rem; align-items:center;">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
                    <input type="hidden" name="program_id" value="<?= htmlspecialchars($programId) ?>">
                    <input type="hidden" name="youth_id" value="<?= htmlspecialchars($e['youth_id']) ?>">
                    <input type="hidden" name="enrollment_id" value="<?= htmlspecialchars($e['id']) ?>">
                    <select name="status" onchange="this.form.requestSubmit()" class="tpp-status-select">
                      <?php foreach ($statusLabels as $val => $label): ?>
                        <option value="<?= $val ?>" <?= $e['status'] === $val ? 'selected' : '' ?>><?= $label ?></option>
                      <?php endforeach; ?>
                    </select>
                  </form>
                <?php else: ?>
                  <span class="pill <?= $statusColors[$e['status']] ?? 'gray' ?>"><?= htmlspecialchars($statusLabels[$e['status']] ?? $e['status']) ?></span>
                <?php endif; ?>
              </td>
              <?php if ($isFocal): ?>
              <td class="yr-actions tpp-cell-action">
                <form method="post" action="<?= htmlspecialchars(BASE_URL) ?>/dashboard/training_participant_delete.php" onsubmit="return confirm('Remove <?= htmlspecialchars(addslashes($y['full_name'] ?? 'this participant')) ?> from this program?');" style="display:inline;">
                  <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
                  <input type="hidden" name="enrollment_id" value="<?= htmlspecialchars($e['id']) ?>">
                  <input type="hidden" name="program_id" value="<?= htmlspecialchars($programId) ?>">
                  <button type="submit" class="yr-icon-btn yr-icon-btn-danger" title="Remove">
                    <svg width="15" height="15" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"><path d="M4 6h12M8 6V4.5a1 1 0 011-1h2a1 1 0 011 1V6M6 6l.6 9.4a1 1 0 001 .9h4.8a1 1 0 001-.9L14 6"/></svg>
                  </button>
                </form>
              </td>
              <?php endif; ?>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  <?php endif; ?>
</div>

<?php if ($isFocal && !$programCanEnroll): ?>
  <div class="panel" style="border-color:#f3dfa8; background:#fff9e0; margin-bottom:1.5rem;">
    <p style="margin:0; font-size:0.85rem; color:#8a6d00;">
      This program's status is <strong><?= htmlspecialchars($program['status']) ?></strong>. Youth can only be invited while a program is Active or Upcoming -- change its status on the Training Programs page first if it should be accepting participants.
    </p>
  </div>
<?php endif; ?>

<!-- ===== RECOMMENDED PARTICIPANTS (from the saved analyses, shown first) ===== -->
<div class="panel tpp-recommended-panel" style="margin-bottom:1.5rem;">
  <p class="panel-title">
    <svg class="tpp-panel-icon" width="15" height="15" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M10 2l1.4 4.2L16 8l-4.6 1.8L10 14l-1.4-4.2L4 8l4.6-1.8z"/></svg>
    Recommended Participants <span class="tpp-count"><?= count($recommendedYouth) ?></span>
  </p>
  <?php if ($isFocal): ?>
    <p class="panel-sub">AI-matched candidates for this program from your latest analyses, not yet enrolled. Send an invitation &mdash; they can accept or decline it from their own dashboard. Only youth with an account can be invited.</p>
  <?php else: ?>
    <p class="panel-sub">AI-matched candidates for this program from the latest analyses, not yet enrolled. The Focal Person sends invitations; their status is shown here (view only).</p>
  <?php endif; ?>

  <?php if (empty($recommendedYouth)): ?>
    <div class="tpp-empty">
      <svg width="26" height="26" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M10 2l1.4 4.2L16 8l-4.6 1.8L10 14l-1.4-4.2L4 8l4.6-1.8z"/></svg>
      <p>No recommended candidates for this program yet.</p>
      <a class="yr-btn yr-btn-outline" href="<?= htmlspecialchars(BASE_URL) ?>/dashboard/youth_recommend.php">Run an analysis</a>
    </div>
  <?php else: ?>
    <div class="yr-table-scroll">
      <table class="yr-table tpp-table">
        <thead><tr><th>Full Name</th><th>Barangay</th><th>Classification</th><th>Skills</th><th class="tpp-match-col">Match</th><th><?= $isFocal ? '' : 'Invitation' ?></th></tr></thead>
        <tbody>
          <?php foreach ($recommendedYouth as $y): ?>
            <tr>
              <td class="tpp-cell-name"><span class="tpp-person"><span class="tpp-avatar" aria-hidden="true"><?= htmlspecialchars(tpp_initials((string) $y['full_name'])) ?></span><span class="yr-name"><?= htmlspecialchars($y['full_name']) ?></span></span></td>
              <td data-label="Barangay"><?= htmlspecialchars($y['barangay'] ?? '—') ?></td>
              <td data-label="Classification"><span class="pill <?= $y['category'] === 'ISY' ? 'green' : 'gold' ?>"><?= htmlspecialchars($y['category']) ?></span></td>
              <td class="yr-skills" data-label="Skills"><?= htmlspecialchars($y['skills'] !== null && $y['skills'] !== '' ? $y['skills'] : '—') ?></td>
              <td class="tpp-match-col" data-label="Match"><span class="tpp-match"><span class="tpp-match-badge"><?= (int) $y['match_percent'] ?>%</span><span class="tpp-match-bar" role="presentation"><span style="width:<?= max(0, min(100, (int) $y['match_percent'])) ?>%"></span></span></span></td>
              <td class="tpp-cell-action" data-label="Invitation"><?php $renderInviteCell((string) $y['id']); ?></td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  <?php endif; ?>
</div>

<?php if ($isFocal): ?>
<!-- ===== ALL YOUTH -- backup list, collapsed by default ===== -->
<div class="panel tpp-backup-panel" id="all-youth-panel">
  <button type="button" class="tpp-backup-toggle" id="all-youth-toggle" aria-expanded="<?= $backupOpen ? 'true' : 'false' ?>" aria-controls="all-youth-body">
    <span class="tpp-backup-text">
      <span class="tpp-backup-title">All Youth</span>
      <span class="tpp-backup-sub">Backup list &mdash; use it if there aren't enough recommended participants.</span>
    </span>
    <span class="tpp-backup-right">
      <?php if ($backupShortfall > 0): ?>
        <span class="tpp-backup-need" title="<?= (int) $freeSlots ?> free slot<?= $freeSlots === 1 ? '' : 's' ?>, <?= (int) $recommendedInvitable ?> recommended candidate<?= $recommendedInvitable === 1 ? '' : 's' ?> left to invite">Need <?= (int) $backupShortfall ?> more</span>
      <?php endif; ?>
      <svg class="tpp-backup-chevron" width="16" height="16" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M5 8l5 5 5-5"/></svg>
    </span>
  </button>

  <div class="tpp-backup-body" id="all-youth-body" <?= $backupOpen ? '' : 'hidden' ?>>
    <p class="panel-sub" style="margin-top:0;">Everyone else not already enrolled or recommended above.</p>

    <form method="get" action="#all-youth-panel" style="margin-bottom:1rem; display:flex; gap:0.5rem;">
      <input type="hidden" name="program_id" value="<?= htmlspecialchars($programId) ?>">
      <input type="text" name="search" value="<?= htmlspecialchars($search) ?>" placeholder="Search by name…" class="yr-search" style="flex:1;">
      <button type="submit" class="yr-btn yr-btn-outline">Search</button>
    </form>

    <?php if (empty($availableYouth)): ?>
      <p style="font-size:0.85rem; color:var(--ink-500);"><?= empty($allYouth) ? 'No youth records exist yet.' : 'No matching youth found (or everyone matching your search is already enrolled or recommended above).' ?></p>
    <?php else: ?>
      <div class="yr-table-scroll">
        <table class="yr-table tpp-table">
          <thead><tr><th>Full Name</th><th>Barangay</th><th>Classification</th><th>Skills</th><th></th></tr></thead>
          <tbody>
            <?php foreach (array_slice($availableYouth, 0, 50) as $y): ?>
              <tr>
                <td class="tpp-cell-name"><span class="tpp-person"><span class="tpp-avatar" aria-hidden="true"><?= htmlspecialchars(tpp_initials((string) $y['full_name'])) ?></span><span class="yr-name"><?= htmlspecialchars($y['full_name']) ?></span></span></td>
                <td data-label="Barangay"><?= htmlspecialchars($y['barangay'] ?? '—') ?></td>
                <td data-label="Classification"><span class="pill <?= $y['category'] === 'ISY' ? 'green' : 'gold' ?>"><?= htmlspecialchars($y['category']) ?></span></td>
                <td class="yr-skills" data-label="Skills"><?= htmlspecialchars($y['skills'] !== null && $y['skills'] !== '' ? $y['skills'] : '—') ?></td>
                <td class="tpp-cell-action" data-label="Invitation"><?php $renderInviteCell((string) $y['id'], 'all-youth-panel'); ?></td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
      <?php if (count($availableYouth) > 50): ?>
        <p class="build-note" style="margin-top:0.75rem;">Showing the first 50 matches. Use search above to narrow it down.</p>
      <?php endif; ?>
    <?php endif; ?>
  </div>
</div>
<?php endif; ?>

</div><!-- /#live-region -->

<?php if ($isFocal): ?>
<script>
// "All Youth" backup list: collapsed by default. Opens on click, when the
// person is searching, and again after sending/cancelling an invitation from
// inside it (the redirect comes back with #all-youth-panel).
// The click handler is delegated to document so it keeps working after
// live_refresh.js replaces the contents of #live-region.
(function () {
  function setOpen(open) {
    var toggle = document.getElementById('all-youth-toggle');
    var body = document.getElementById('all-youth-body');
    if (!toggle || !body) { return; }
    toggle.setAttribute('aria-expanded', open ? 'true' : 'false');
    body.hidden = !open;
  }

  document.addEventListener('click', function (e) {
    var t = e.target.closest && e.target.closest('#all-youth-toggle');
    if (!t) { return; }
    setOpen(t.getAttribute('aria-expanded') !== 'true');
  });

  if (window.location.hash === '#all-youth-panel') {
    setOpen(true);
    var panel = document.getElementById('all-youth-panel');
    if (panel && panel.scrollIntoView) { panel.scrollIntoView({ block: 'start' }); }
  }
})();
</script>
<?php endif; ?>

<?php dashboard_footer(); ?>

<?php
// Realtime: when a youth joins or declines an invitation (or an enrollment
// changes), this page updates by itself. Falls back to polling if the
// Realtime socket isn't connected.
live_refresh_script(['training_invitations', 'training_enrollments'], '#live-region', 'swap');
?>

</body>
</html>