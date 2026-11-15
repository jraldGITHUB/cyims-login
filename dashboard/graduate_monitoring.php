<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/app.php';
require_once __DIR__ . '/../includes/session_guard.php';
require_once __DIR__ . '/../includes/supabase_client.php';
require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/dashboard_layout.php';

require_role(['head', 'focal_person']);

$accessToken = $_SESSION['user']['access_token'] ?? '';

// Focal person can record/edit follow-ups. Head is view-only.
$canEdit = (($_SESSION['user']['role'] ?? '') === 'focal_person');

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
$csrfToken = $_SESSION['csrf_token'];

const GM_METHODS = ['Phone Call', 'SMS', 'Personal Visit'];
const GM_RESULTS = ['Contacted', 'Unreachable', 'Follow-up Needed'];
const GM_STATUSES = ['upcoming' => 'Upcoming', 'pending' => 'Pending', 'contacted' => 'Contacted', 'unreachable' => 'Unreachable', 'completed' => 'Completed'];

function gm_h($v): string { return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8'); }

function gm_date($v): string
{
    $ts = $v ? strtotime((string) $v) : false;
    return $ts ? date('M j, Y', $ts) : '—';
}

function gm_valid_date(string $v): bool
{
    return (bool) preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $v, $m) && checkdate((int) $m[2], (int) $m[3], (int) $m[1]);
}

function gm_uuid(string $v): bool
{
    return (bool) preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $v);
}

/** Calls a Postgres function through PostgREST with the staff member's own token. */
function gm_rpc_raw(string $token, string $fn, array $body = []): array
{
    return [
        'method' => 'POST',
        'path' => '/rest/v1/rpc/' . $fn,
        'headers' => ['Authorization: Bearer ' . $token, 'Content-Type: application/json'],
        'body' => $body,
    ];
}

function gm_badge(string $status, bool $overdue = false): string
{
    $label = GM_STATUSES[$status] ?? ucfirst($status);
    $html = '<span class="gm-badge gm-' . gm_h($status) . '">' . gm_h($label) . '</span>';
    if ($overdue) {
        $html .= ' <span class="gm-badge gm-overdue">Overdue</span>';
    }
    return $html;
}

$selfUrl = BASE_URL . '/dashboard/graduate_monitoring.php';

// ---------------- flash (post/redirect/get) ----------------
$flashError = $_SESSION['flash_error'] ?? null;
$flashSuccess = $_SESSION['flash_success'] ?? null;
unset($_SESSION['flash_error'], $_SESSION['flash_success']);

// ---------------- save a follow-up attempt ----------------
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    $enrollmentId = (string) ($_POST['enrollment_id'] ?? '');
    $back = $selfUrl . (gm_uuid($enrollmentId) ? '?id=' . urlencode($enrollmentId) : '');
    $err = null;

    $scheduleId = trim((string) ($_POST['schedule_id'] ?? ''));
    $contactDate = trim((string) ($_POST['contact_date'] ?? ''));
    $method = (string) ($_POST['contact_method'] ?? '');
    $result = (string) ($_POST['contact_status'] ?? '');
    $remarks = trim((string) ($_POST['remarks'] ?? ''));
    $nextDate = trim((string) ($_POST['next_followup_date'] ?? ''));
    $markDone = ($_POST['mark_completed'] ?? '') === '1';

    if (!$canEdit) {
        // Server-side enforcement: head is view-only, even if the form is posted manually.
        $err = 'Only the focal person can record follow-ups.';
    } elseif (!hash_equals($csrfToken, (string) ($_POST['csrf_token'] ?? ''))) {
        $err = 'Your session expired. Please try again.';
    } elseif (!gm_uuid($enrollmentId)) {
        $err = 'Invalid training record.';
    } elseif ($scheduleId !== '' && !gm_uuid($scheduleId)) {
        $err = 'Invalid follow-up schedule.';
    } elseif (!gm_valid_date($contactDate) || $contactDate > date('Y-m-d')) {
        $err = 'Enter a valid contact date that is not in the future.';
    } elseif (!in_array($method, GM_METHODS, true)) {
        $err = 'Choose a contact method.';
    } elseif (!in_array($result, GM_RESULTS, true)) {
        $err = 'Choose a contact status.';
    } elseif (mb_strlen($remarks) > 1000) {
        $err = 'Remarks must be 1,000 characters or fewer.';
    } elseif ($nextDate !== '' && (!gm_valid_date($nextDate) || $nextDate < $contactDate)) {
        $err = 'The next follow-up date must be a valid date on or after the contact date.';
    } elseif ($result === 'Follow-up Needed' && $nextDate === '') {
        $err = 'Set the next follow-up date when a follow-up is needed.';
    } elseif ($markDone && ($result !== 'Contacted' || $scheduleId === '')) {
        $err = 'To complete a milestone, pick the scheduled follow-up and set the status to Contacted.';
    }

    if ($err === null) {
        [$raw] = supabase_request_multi([gm_rpc_raw($accessToken, 'record_graduate_followup', [
            'p_enrollment_id' => $enrollmentId,
            'p_schedule_id' => $scheduleId !== '' ? $scheduleId : null,
            'p_contact_date' => $contactDate,
            'p_method' => $method,
            'p_status' => $result,
            'p_remarks' => $remarks !== '' ? $remarks : null,
            'p_next_date' => $nextDate !== '' ? $nextDate : null,
            'p_mark_completed' => $markDone,
        ])]);
        $res = supabase_select_shape($raw);
        if (!($res['ok'] ?? false)) {
            $err = (string) ($res['error'] ?? 'Could not save the follow-up. Please try again.');
        }
    }

    if ($err !== null) {
        $_SESSION['flash_error'] = $err;
    } else {
        $_SESSION['flash_success'] = 'Follow-up recorded.';
    }
    header('Location: ' . $back);
    exit;
}

// ---------------- load data ----------------
$detailId = (string) ($_GET['id'] ?? '');
$isDetail = gm_uuid($detailId);
$loadError = null;

if ($isDetail) {
    [$hRaw, $sRaw, $rRaw, $fbRaw] = supabase_request_multi([
        gm_rpc_raw($accessToken, 'get_graduate_header', ['p_enrollment_id' => $detailId]),
        gm_rpc_raw($accessToken, 'get_graduate_schedules', ['p_enrollment_id' => $detailId]),
        gm_rpc_raw($accessToken, 'get_graduate_records', ['p_enrollment_id' => $detailId]),
        gm_rpc_raw($accessToken, 'get_graduate_feedback', ['p_enrollment_id' => $detailId]),
    ]);
    $fbRes = supabase_select_shape($fbRaw);
    $feedback = ($fbRes['ok'] ?? false) ? ($fbRes['rows'][0] ?? null) : null;
    $hRes = supabase_select_shape($hRaw);
    $sRes = supabase_select_shape($sRaw);
    $rRes = supabase_select_shape($rRaw);
    $header = ($hRes['ok'] ?? false) ? ($hRes['rows'][0] ?? null) : null;
    $schedules = ($sRes['ok'] ?? false) ? ($sRes['rows'] ?? []) : [];
    $records = ($rRes['ok'] ?? false) ? ($rRes['rows'] ?? []) : [];
    if (!($hRes['ok'] ?? false)) {
        $loadError = (string) ($hRes['error'] ?? 'Could not load this graduate.');
    } elseif ($header === null) {
        $loadError = 'Graduate record not found.';
    }
} else {
    [$lRaw] = supabase_request_multi([gm_rpc_raw($accessToken, 'get_graduate_monitoring')]);
    $lRes = supabase_select_shape($lRaw);
    $all = ($lRes['ok'] ?? false) ? ($lRes['rows'] ?? []) : [];
    if (!($lRes['ok'] ?? false)) {
        $loadError = (string) ($lRes['error'] ?? 'Could not load graduates. Has sql/graduate_monitoring.sql been run?');
    }

    // stat cards use ALL graduates (not the filtered view)
    $counts = ['upcoming' => 0, 'pending' => 0, 'contacted' => 0, 'unreachable' => 0, 'completed' => 0];
    foreach ($all as $g) {
        $k = (string) ($g['monitoring_status'] ?? '');
        if (isset($counts[$k])) { $counts[$k]++; }
    }

    // filters
    $fq = trim((string) ($_GET['q'] ?? ''));
    $fProgram = trim((string) ($_GET['program'] ?? ''));
    $fBrgy = trim((string) ($_GET['barangay'] ?? ''));
    $fStatus = trim((string) ($_GET['status'] ?? ''));
    $fFrom = gm_valid_date((string) ($_GET['from'] ?? '')) ? (string) $_GET['from'] : '';
    $fTo = gm_valid_date((string) ($_GET['to'] ?? '')) ? (string) $_GET['to'] : '';

    $programOpts = array_values(array_unique(array_filter(array_map(static fn($g) => (string) ($g['program_name'] ?? ''), $all))));
    $brgyOpts = array_values(array_unique(array_filter(array_map(static fn($g) => (string) ($g['barangay'] ?? ''), $all))));
    sort($programOpts);
    sort($brgyOpts);

    $rows = array_values(array_filter($all, static function (array $g) use ($fq, $fProgram, $fBrgy, $fStatus, $fFrom, $fTo): bool {
        if ($fq !== '' && mb_stripos((string) $g['youth_name'], $fq) === false) { return false; }
        if ($fProgram !== '' && (string) $g['program_name'] !== $fProgram) { return false; }
        if ($fBrgy !== '' && (string) $g['barangay'] !== $fBrgy) { return false; }
        if ($fStatus === 'overdue') {
            if (empty($g['is_overdue'])) { return false; }
        } elseif ($fStatus !== '' && (string) $g['monitoring_status'] !== $fStatus) {
            return false;
        }
        $cd = (string) ($g['completion_date'] ?? '');
        if ($fFrom !== '' && $cd < $fFrom) { return false; }
        if ($fTo !== '' && $cd > $fTo) { return false; }
        return true;
    }));
}

dashboard_header('graduate_monitoring', 'Graduate Monitoring', $canEdit ? 'Follow-up of training graduates' : 'Follow-up of training graduates (view only)');
?>
<style>
  .gm-badge { display:inline-block; padding:.18rem .6rem; border-radius:999px; font-size:.72rem; font-weight:600; white-space:nowrap; }
  .gm-upcoming { background:#e8eefc; color:#0038a8; }
  .gm-pending { background:#fff4cc; color:#7a5b00; }
  .gm-contacted { background:#e1f4e7; color:#17693a; }
  .gm-unreachable { background:#fbe9eb; color:#a90f21; }
  .gm-completed { background:#d6efe0; color:#0f5a30; }
  .gm-overdue { background:#ce1126; color:#fff; }
  .gm-filters { display:grid; grid-template-columns:repeat(auto-fit,minmax(150px,1fr)); gap:.7rem; align-items:end; }
  .gm-filters label, .gm-form label { display:block; font-size:.74rem; font-weight:600; color:#4a5568; margin-bottom:.25rem; }
  .gm-filters input, .gm-filters select, .gm-form input, .gm-form select, .gm-form textarea {
    width:100%; box-sizing:border-box; padding:.5rem .6rem; border:1px solid #cfd6e4; border-radius:6px; font:inherit; font-size:.85rem; background:#fff; }
  .gm-btn { display:inline-block; padding:.5rem .95rem; border-radius:6px; border:1px solid #0038a8; background:#0038a8; color:#fff; font:inherit; font-size:.82rem; font-weight:600; cursor:pointer; text-decoration:none; }
  .gm-btn.ghost { background:#fff; color:#0038a8; }
  .gm-btn:disabled { opacity:.6; cursor:wait; }
  .gm-link { color:#0038a8; font-weight:600; font-size:.8rem; text-decoration:none; margin-right:.7rem; white-space:nowrap; }
  .gm-link:hover { text-decoration:underline; }
  .gm-dl { display:grid; grid-template-columns:repeat(auto-fit,minmax(200px,1fr)); gap:.8rem 1.5rem; margin:0; }
  .gm-dl dt { font-size:.72rem; color:#6b7280; text-transform:uppercase; letter-spacing:.03em; }
  .gm-dl dd { margin:.1rem 0 0; font-size:.9rem; font-weight:500; }
  .gm-two { display:grid; grid-template-columns:repeat(auto-fit,minmax(min(420px,100%),1fr)); gap:1.5rem; margin-bottom:1.5rem; }
  .gm-form .gm-row { display:grid; grid-template-columns:repeat(auto-fit,minmax(170px,1fr)); gap:.8rem; margin-bottom:.8rem; }
  .gm-check { display:flex; gap:.5rem; align-items:center; font-size:.84rem; margin:.4rem 0 .8rem; }
  .gm-check input { width:auto; }
  .gm-banner { padding:.75rem 1rem; border-radius:8px; margin-bottom:1.2rem; font-size:.86rem; }
  .gm-banner.ok { background:#e1f4e7; color:#17693a; border:1px solid #b9e3c8; }
  .gm-banner.err { background:#fbe9eb; color:#a90f21; border:1px solid #f3c6c6; }
  .gm-banner.info { background:#e8eefc; color:#0038a8; border:1px solid #c5d3f5; }
  .gm-muted { color:#6b7280; font-size:.84rem; }
  .gm-row-overdue td { background:#fff8f8; }
  .gm-stat-link { text-decoration:none; color:inherit; }
</style>

<?php if ($flashSuccess): ?><div class="gm-banner ok" role="status"><?= gm_h($flashSuccess) ?></div><?php endif; ?>
<?php if ($flashError): ?><div class="gm-banner err" role="alert"><?= gm_h($flashError) ?></div><?php endif; ?>
<?php if ($loadError): ?><div class="gm-banner err" role="alert"><?= gm_h($loadError) ?></div><?php endif; ?>
<?php if (!$canEdit): ?><div class="gm-banner info" role="status">You have view-only access. Only the focal person can record follow-ups.</div><?php endif; ?>

<?php if ($isDetail): ?>
  <p><a class="gm-link" href="<?= gm_h($selfUrl) ?>">&larr; Back to all graduates</a></p>
  <?php if ($header !== null): ?>
    <?php
      $openSchedules = array_values(array_filter($schedules, static fn($s) => ($s['status'] ?? '') !== 'completed'));
      $today = date('Y-m-d');
    ?>
    <div class="gm-two">
      <div class="panel">
        <p class="panel-title"><?= gm_h($header['full_name']) ?></p>
        <p class="panel-sub">Youth personal information</p>
        <dl class="gm-dl">
          <div><dt>Barangay</dt><dd><?= gm_h($header['barangay'] ?: '—') ?></dd></div>
          <div><dt>Age / Sex</dt><dd><?= gm_h((string) $header['age']) ?> / <?= gm_h($header['sex'] ?: '—') ?></dd></div>
          <div><dt>Mobile</dt><dd><?= gm_h($header['mobile_number'] ?: '—') ?></dd></div>
          <div><dt>Address</dt><dd><?= gm_h($header['address'] ?: '—') ?></dd></div>
          <div><dt>Category</dt><dd><?= gm_h($header['category'] ?: '—') ?></dd></div>
          <div><dt>Employment status</dt><dd><?= gm_h(($header['employment_status'] ?? '') !== 'Not set' && !empty($header['employment_status']) ? $header['employment_status'] : 'Not recorded') ?></dd></div>
          <div><dt>Skills</dt><dd><?= gm_h($header['skills'] ?: '—') ?></dd></div>
        </dl>
      </div>
      <div class="panel">
        <p class="panel-title">Training</p>
        <p class="panel-sub">This record</p>
        <dl class="gm-dl">
          <div><dt>Program</dt><dd><?= gm_h($header['program_name']) ?></dd></div>
          <div><dt>Completion date</dt><dd><?= gm_h(gm_date($header['completion_date'])) ?></dd></div>
          <div><dt>All completed programs</dt><dd><?= gm_h($header['completed_programs'] ?: '—') ?></dd></div>
        </dl>
      </div>
    </div>

    <div class="panel" style="margin-bottom:1.5rem;">
      <p class="panel-title">Graduate feedback</p>
      <?php if ($feedback === null): ?>
        <p class="panel-sub">The graduate hasn't sent feedback for this training yet.</p>
      <?php else: ?>
        <p class="panel-sub">Sent <?= gm_h(gm_date($feedback['updated_at'])) ?></p>
        <dl class="gm-dl">
          <div><dt>Training rating</dt><dd><?= (int) $feedback['rating'] ?> / 5</dd></div>
          <div><dt>Using the skills</dt><dd><?= gm_h($feedback['applying_skills']) ?></dd></div>
          <div><dt>Comments</dt><dd><?= gm_h(trim((string) ($feedback['comments'] ?? '')) !== '' ? $feedback['comments'] : '—') ?></dd></div>
        </dl>
      <?php endif; ?>
    </div>

    <div class="panel yr-table-panel" style="margin-bottom:1.5rem;">
      <div class="section-heading" style="margin:0; padding:1.3rem 1.4rem 0;"><h2 style="font-size:.95rem;">Follow-up schedule</h2></div>
      <div class="yr-table-scroll">
        <table class="yr-table">
          <thead><tr><th>Milestone</th><th>Due date</th><th>Status</th></tr></thead>
          <tbody>
          <?php foreach ($schedules as $s): ?>
            <tr class="<?= !empty($s['is_overdue']) ? 'gm-row-overdue' : '' ?>">
              <td class="yr-name"><?= (int) $s['milestone_months'] ?>-month follow-up</td>
              <td><?= gm_h(gm_date($s['due_date'])) ?></td>
              <td><?= gm_badge((string) $s['effective_status'], !empty($s['is_overdue'])) ?></td>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    </div>

    <?php if ($canEdit): ?>
    <div class="panel" id="record-form" style="margin-bottom:1.5rem;">
      <p class="panel-title">Record a follow-up</p>
      <p class="panel-sub">Log a contact attempt. Leave the schedule on “Additional attempt” to add another contact without creating a new scheduled follow-up.</p>
      <form method="post" class="gm-form" id="gm-record-form" novalidate>
        <input type="hidden" name="csrf_token" value="<?= gm_h($csrfToken) ?>">
        <input type="hidden" name="enrollment_id" value="<?= gm_h($detailId) ?>">
        <div class="gm-row">
          <div>
            <label for="schedule_id">Scheduled follow-up</label>
            <select name="schedule_id" id="schedule_id">
              <option value="">Additional attempt (no schedule)</option>
              <?php foreach ($openSchedules as $s): ?>
                <option value="<?= gm_h($s['id']) ?>"><?= (int) $s['milestone_months'] ?>-month · due <?= gm_h(gm_date($s['due_date'])) ?></option>
              <?php endforeach; ?>
            </select>
          </div>
          <div>
            <label for="contact_date">Contact date</label>
            <input type="date" name="contact_date" id="contact_date" value="<?= gm_h($today) ?>" max="<?= gm_h($today) ?>" required>
          </div>
          <div>
            <label for="contact_method">Contact method</label>
            <select name="contact_method" id="contact_method" required>
              <?php foreach (GM_METHODS as $m): ?><option><?= gm_h($m) ?></option><?php endforeach; ?>
            </select>
          </div>
          <div>
            <label for="contact_status">Contact status</label>
            <select name="contact_status" id="contact_status" required>
              <?php foreach (GM_RESULTS as $m): ?><option><?= gm_h($m) ?></option><?php endforeach; ?>
            </select>
          </div>
          <div>
            <label for="next_followup_date">Next follow-up date <span class="gm-muted">(if needed)</span></label>
            <input type="date" name="next_followup_date" id="next_followup_date" min="<?= gm_h($today) ?>">
          </div>
        </div>
        <label for="remarks">Monitoring remarks</label>
        <textarea name="remarks" id="remarks" rows="3" maxlength="1000" placeholder="Employment, livelihood progress, concerns…"></textarea>
        <label class="gm-check"><input type="checkbox" name="mark_completed" value="1" id="mark_completed"> Mark the selected scheduled follow-up as Completed (successful contact only)</label>
        <button type="submit" class="gm-btn" id="gm-save">Save follow-up</button>
      </form>
    </div>
    <?php endif; ?>

    <div class="panel yr-table-panel">
      <div class="section-heading" style="margin:0; padding:1.3rem 1.4rem 0;"><h2 style="font-size:.95rem;">Contact history</h2></div>
      <?php if (empty($records)): ?>
        <div class="empty-state"><p>No contact attempts recorded yet.</p></div>
      <?php else: ?>
        <div class="yr-table-scroll">
          <table class="yr-table">
            <thead><tr><th>Date</th><th>Milestone</th><th>Method</th><th>Result</th><th>Remarks</th><th>Next follow-up</th><th>Recorded by</th></tr></thead>
            <tbody>
            <?php foreach ($records as $r): ?>
              <tr>
                <td><?= gm_h(gm_date($r['contact_date'])) ?></td>
                <td><?= $r['milestone_months'] ? (int) $r['milestone_months'] . '-month' : 'Additional' ?></td>
                <td><?= gm_h($r['contact_method']) ?></td>
                <td><?= gm_h($r['contact_status']) ?></td>
                <td><?= gm_h($r['remarks'] ?: '—') ?></td>
                <td><?= gm_h(gm_date($r['next_followup_date'])) ?></td>
                <td><?= gm_h($r['recorded_by_name'] ?: '—') ?></td>
              </tr>
            <?php endforeach; ?>
            </tbody>
          </table>
        </div>
      <?php endif; ?>
    </div>

    <?php if ($canEdit): ?>
    <script>
    (function () {
      var f = document.getElementById('gm-record-form');
      var status = document.getElementById('contact_status');
      var next = document.getElementById('next_followup_date');
      var done = document.getElementById('mark_completed');
      var sched = document.getElementById('schedule_id');
      function sync() {
        done.disabled = status.value !== 'Contacted' || sched.value === '';
        if (done.disabled) { done.checked = false; }
        next.required = status.value === 'Follow-up Needed';
      }
      status.addEventListener('change', sync);
      sched.addEventListener('change', sync);
      sync();
      f.addEventListener('submit', function (e) {
        if (!f.checkValidity()) { e.preventDefault(); f.reportValidity(); return; }
        var b = document.getElementById('gm-save'); b.disabled = true; b.textContent = 'Saving…';
      });
    })();
    </script>
    <?php endif; ?>
  <?php endif; ?>

<?php else: ?>

  <div class="stat-grid">
    <?php
    $cards = [
      ['Total Training Graduates', count($all), 'blue', 'All completed trainings', ''],
      ['Upcoming Follow-ups', $counts['upcoming'], 'gold', 'Not yet due', 'upcoming'],
      ['Pending Follow-ups', $counts['pending'], 'purple', 'Due soon or needs follow-up', 'pending'],
      ['Successfully Contacted', $counts['contacted'], 'green', 'Contact made', 'contacted'],
      ['Unreachable Graduates', $counts['unreachable'], 'red', 'Could not be reached', 'unreachable'],
      ['Completed Monitoring', $counts['completed'], 'pink', 'All milestones done', 'completed'],
    ];
    foreach ($cards as [$label, $val, $color, $foot, $filter]): ?>
      <a class="gm-stat-link" href="<?= gm_h($selfUrl . ($filter !== '' ? '?status=' . $filter : '')) ?>">
        <div class="stat-card">
          <div class="stat-card-head">
            <span><?= gm_h($label) ?></span>
            <span class="stat-icon <?= gm_h($color) ?>">
              <svg width="18" height="18" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M10 3L2 7l8 4 8-4z"/><path d="M5 9v4c0 1.5 2.5 2.5 5 2.5s5-1 5-2.5V9"/></svg>
            </span>
          </div>
          <p class="stat-value"><?= number_format((int) $val) ?></p>
          <p class="stat-foot"><?= gm_h($foot) ?></p>
        </div>
      </a>
    <?php endforeach; ?>
  </div>

  <div class="panel" style="margin-bottom:1.5rem;">
    <form method="get" class="gm-filters">
      <div><label for="q">Search youth</label><input type="search" id="q" name="q" value="<?= gm_h($fq) ?>" placeholder="Name"></div>
      <div><label for="program">Training program</label>
        <select id="program" name="program"><option value="">All programs</option>
          <?php foreach ($programOpts as $o): ?><option value="<?= gm_h($o) ?>"<?= $o === $fProgram ? ' selected' : '' ?>><?= gm_h($o) ?></option><?php endforeach; ?>
        </select></div>
      <div><label for="barangay">Barangay</label>
        <select id="barangay" name="barangay"><option value="">All barangays</option>
          <?php foreach ($brgyOpts as $o): ?><option value="<?= gm_h($o) ?>"<?= $o === $fBrgy ? ' selected' : '' ?>><?= gm_h($o) ?></option><?php endforeach; ?>
        </select></div>
      <div><label for="status">Follow-up status</label>
        <select id="status" name="status"><option value="">All statuses</option>
          <?php foreach (GM_STATUSES as $k => $v): ?><option value="<?= gm_h($k) ?>"<?= $k === $fStatus ? ' selected' : '' ?>><?= gm_h($v) ?></option><?php endforeach; ?>
          <option value="overdue"<?= $fStatus === 'overdue' ? ' selected' : '' ?>>Overdue</option>
        </select></div>
      <div><label for="from">Completed from</label><input type="date" id="from" name="from" value="<?= gm_h($fFrom) ?>"></div>
      <div><label for="to">Completed to</label><input type="date" id="to" name="to" value="<?= gm_h($fTo) ?>"></div>
      <div><button class="gm-btn" type="submit">Apply</button> <a class="gm-btn ghost" href="<?= gm_h($selfUrl) ?>">Reset</a></div>
    </form>
  </div>

  <div class="panel yr-table-panel">
    <div class="section-heading" style="margin:0; padding:1.3rem 1.4rem 0;">
      <h2 style="font-size:.95rem;">Graduates <span class="gm-muted">(<?= count($rows) ?> shown)</span></h2>
    </div>
    <?php if (empty($rows)): ?>
      <div class="empty-state"><p><?= empty($all) ? 'No training graduates yet. Schedules appear automatically when a training is marked Completed.' : 'No graduates match these filters.' ?></p></div>
    <?php else: ?>
      <div class="yr-table-scroll">
        <table class="yr-table">
          <thead>
            <tr><th>Youth</th><th>Barangay</th><th>Training program</th><th>Completed</th><th>Last contact</th><th>Next follow-up</th><th>Status</th><th>Action</th></tr>
          </thead>
          <tbody>
          <?php foreach ($rows as $g): ?>
            <tr class="<?= !empty($g['is_overdue']) ? 'gm-row-overdue' : '' ?>">
              <td class="yr-name"><?= gm_h($g['youth_name']) ?></td>
              <td><?= gm_h($g['barangay'] ?: '—') ?></td>
              <td><?= gm_h($g['program_name']) ?></td>
              <td><?= gm_h(gm_date($g['completion_date'])) ?></td>
              <td><?= gm_h(gm_date($g['last_contact_date'])) ?></td>
              <td><?= gm_h(gm_date($g['next_followup_date'])) ?></td>
              <td><?= gm_badge((string) $g['monitoring_status'], !empty($g['is_overdue'])) ?></td>
              <td>
                <a class="gm-link" href="<?= gm_h($selfUrl . '?id=' . urlencode((string) $g['enrollment_id'])) ?>">View Details</a>
                <?php if ($canEdit && $g['monitoring_status'] !== 'completed'): ?>
                  <a class="gm-link" href="<?= gm_h($selfUrl . '?id=' . urlencode((string) $g['enrollment_id'])) ?>#record-form">Record Follow-up</a>
                <?php endif; ?>
              </td>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    <?php endif; ?>
  </div>
<?php endif; ?>

<?php dashboard_footer(); ?>
</body>
</html>