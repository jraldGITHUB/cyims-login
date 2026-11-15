<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/app.php';
require_once __DIR__ . '/../includes/session_guard.php';
require_once __DIR__ . '/../includes/supabase_client.php';
require_once __DIR__ . '/../includes/live_refresh.php';
require_once __DIR__ . '/youth_layout.php';

require_role(['youth']);

$accessToken = $_SESSION['user']['access_token'] ?? '';
$displayName = $_SESSION['user']['name'] ?? 'there';

const MF_STATUSES = ['upcoming' => 'Upcoming', 'pending' => 'Pending', 'contacted' => 'Contacted', 'unreachable' => 'Unreachable', 'completed' => 'Completed'];

function mf_h($v): string { return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8'); }

function mf_date($v): string
{
    $ts = $v ? strtotime((string) $v) : false;
    return $ts ? date('M j, Y', $ts) : '—';
}

function mf_badge(string $status, bool $overdue = false): string
{
    $html = '<span class="mf-badge mf-' . mf_h($status) . '">' . mf_h(MF_STATUSES[$status] ?? ucfirst($status)) . '</span>';
    return $overdue ? $html . ' <span class="mf-badge mf-overdue">Overdue</span>' : $html;
}

function mf_rpc(string $token, string $fn, array $body = []): array
{
    return [
        'method' => 'POST',
        'path' => '/rest/v1/rpc/' . $fn,
        'headers' => ['Authorization: Bearer ' . $token, 'Content-Type: application/json'],
        'body' => $body,
    ];
}

const MF_APPLYING = ['Employed', 'Own business or livelihood', 'Looking for work', 'Not using the skills'];

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
$csrfToken = $_SESSION['csrf_token'];

$isLiveRefresh = ($_SERVER['HTTP_X_LIVE_REFRESH'] ?? '') === '1';
$flashError = $flashSuccess = null;
if (!$isLiveRefresh) {
    $flashError = $_SESSION['flash_error'] ?? null;
    $flashSuccess = $_SESSION['flash_success'] ?? null;
    unset($_SESSION['flash_error'], $_SESSION['flash_success']);
}

// ---- Feedback submit (youth can only write feedback, never monitoring records) ----
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    $enrollmentId = (string) ($_POST['enrollment_id'] ?? '');
    $rating = (int) ($_POST['rating'] ?? 0);
    $applying = (string) ($_POST['applying_skills'] ?? '');
    $comments = trim((string) ($_POST['comments'] ?? ''));
    $err = null;

    if (!hash_equals($csrfToken, (string) ($_POST['csrf_token'] ?? ''))) {
        $err = 'Your session expired. Please try again.';
    } elseif (!preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $enrollmentId)) {
        $err = 'Invalid training record.';
    } elseif ($rating < 1 || $rating > 5) {
        $err = 'Please choose a rating from 1 to 5.';
    } elseif (!in_array($applying, MF_APPLYING, true)) {
        $err = 'Please tell us how you are using your training.';
    } elseif (mb_strlen($comments) > 1000) {
        $err = 'Comments must be 1,000 characters or fewer.';
    }

    if ($err === null) {
        [$raw] = supabase_request_multi([mf_rpc($accessToken, 'submit_training_feedback', [
            'p_enrollment_id' => $enrollmentId,
            'p_rating' => $rating,
            'p_applying' => $applying,
            'p_comments' => $comments !== '' ? $comments : null,
        ])]);
        $res = supabase_select_shape($raw);
        if (!($res['ok'] ?? false)) {
            $err = (string) ($res['error'] ?? 'Could not save your feedback. Please try again.');
        }
    }
    if ($err !== null) {
        $_SESSION['flash_error'] = $err;
    } else {
        $_SESSION['flash_success'] = 'Thank you! Your feedback was sent to MSWDO.';
    }
    header('Location: ' . BASE_URL . '/youth_dashboard/my_followup.php#feedback');
    exit;
}

// Read-only for monitoring: youth can only SELECT through functions that filter on auth.uid().
[$gRaw, $sRaw, $hRaw, $fRaw] = supabase_request_multi([
    mf_rpc($accessToken, 'get_my_graduations'),
    mf_rpc($accessToken, 'get_my_followup_schedules'),
    mf_rpc($accessToken, 'get_my_followup_history'),
    mf_rpc($accessToken, 'get_my_feedback'),
]);
$fRes = supabase_select_shape($fRaw);
$feedbackByEnr = [];
foreach (($fRes['ok'] ?? false) ? ($fRes['rows'] ?? []) : [] as $f) {
    $feedbackByEnr[(string) $f['enrollment_id']] = $f;
}
$gRes = supabase_select_shape($gRaw);
$sRes = supabase_select_shape($sRaw);
$hRes = supabase_select_shape($hRaw);

$loadError = null;
if (!($gRes['ok'] ?? false)) {
    $loadError = 'We couldn\'t load your follow-up information right now. Please try again later.';
}
$graduations = ($gRes['ok'] ?? false) ? ($gRes['rows'] ?? []) : [];
$schedules = ($sRes['ok'] ?? false) ? ($sRes['rows'] ?? []) : [];
$history = ($hRes['ok'] ?? false) ? ($hRes['rows'] ?? []) : [];

$schedByEnr = [];
foreach ($schedules as $s) { $schedByEnr[(string) $s['enrollment_id']][] = $s; }
$histByEnr = [];
foreach ($history as $h) { $histByEnr[(string) $h['enrollment_id']][] = $h; }

// ---- Notifications, derived from the same shared records ----
$tz = new DateTimeZone('Asia/Manila');
$today = new DateTimeImmutable('today', $tz);
$notes = [];
foreach ($schedules as $s) {
    $label = (int) $s['milestone_months'] . '-month follow-up';
    $due = new DateTimeImmutable((string) $s['due_date'], $tz);
    $days = (int) $today->diff($due)->format('%r%a');
    if (in_array($s['status'], ['upcoming', 'pending'], true) && $days >= 0 && $days <= 14) {
        $notes[] = ['gold', 'Your ' . $label . ' is coming up on ' . mf_date($s['due_date']) . ($days === 0 ? ' (today).' : ' (in ' . $days . ' day' . ($days === 1 ? '' : 's') . ').')];
    }
    if ($s['status'] === 'completed' && !empty($s['updated_at']) && strtotime((string) $s['updated_at']) > time() - 7 * 86400) {
        $notes[] = ['green', 'Your ' . $label . ' has been completed. Thank you!'];
    }
}
foreach ($history as $h) {
    if (!empty($h['created_at']) && strtotime((string) $h['created_at']) > time() - 7 * 86400) {
        $notes[] = ['blue', 'MSWDO updated your monitoring record on ' . mf_date($h['contact_date']) . '.'];
        break; // one "updated" notice is enough
    }
}

youth_header('My Follow-up', $displayName);
?>
<style>
  .mf-badge { display:inline-block; padding:.18rem .6rem; border-radius:999px; font-size:.74rem; font-weight:600; white-space:nowrap; }
  .mf-upcoming { background:#e8eefc; color:#0038a8; }
  .mf-pending { background:#fff4cc; color:#7a5b00; }
  .mf-contacted { background:#e1f4e7; color:#17693a; }
  .mf-unreachable { background:#fbe9eb; color:#a90f21; }
  .mf-completed { background:#d6efe0; color:#0f5a30; }
  .mf-overdue { background:#ce1126; color:#fff; }
  .mf-note { padding:.7rem 1rem; border-radius:8px; margin-bottom:.6rem; font-size:.88rem; border:1px solid; }
  .mf-note.gold { background:#fff9e0; border-color:#f3e2a0; color:#6b5200; }
  .mf-note.green { background:#e8f6ed; border-color:#b9e3c8; color:#17693a; }
  .mf-note.blue { background:#eaf0fd; border-color:#c3d3f6; color:#0b2a63; }
  .mf-facts { display:grid; grid-template-columns:repeat(auto-fit,minmax(170px,1fr)); gap:.8rem 1.2rem; margin:.6rem 0 0; }
  .mf-facts dt { font-size:.72rem; color:#6b7280; text-transform:uppercase; letter-spacing:.03em; }
  .mf-facts dd { margin:.1rem 0 0; font-size:.92rem; font-weight:500; }
  .mf-sched { list-style:none; margin:.8rem 0 0; padding:0; display:grid; gap:.5rem; }
  .mf-sched li { display:flex; justify-content:space-between; gap:1rem; flex-wrap:wrap; align-items:center; padding:.6rem .8rem; border:1px solid #e3e8f2; border-radius:8px; }
  .mf-scroll { overflow-x:auto; margin-top:.6rem; }
  .mf-table { width:100%; border-collapse:collapse; font-size:.85rem; }
  .mf-table th, .mf-table td { text-align:left; padding:.5rem .6rem; border-bottom:1px solid #e3e8f2; vertical-align:top; }
  .mf-table th { font-size:.72rem; text-transform:uppercase; color:#6b7280; }
  .mf-form label { display:block; font-size:.8rem; font-weight:600; margin:.8rem 0 .25rem; }
  .mf-form select, .mf-form textarea { width:100%; box-sizing:border-box; padding:.5rem .6rem; border:1px solid #cfd6e4; border-radius:6px; font:inherit; font-size:.88rem; background:#fff; }
  .mf-form button { margin-top:.9rem; }
  .mf-sub { font-size:.78rem; color:#6b7280; margin:.9rem 0 .2rem; font-weight:600; text-transform:uppercase; letter-spacing:.03em; }
</style>

<?php
// CHANGE THIS to the filename of your youth dashboard page (the one you pasted),
// e.g. 'index.php' or 'dashboard.php'. Check the address bar while on that page.
$dashboardFile = 'dashboard.php';
?>
<p><a class="yd-settings-link" href="<?= mf_h(BASE_URL) ?>/youth_dashboard/<?= mf_h($dashboardFile) ?>">&larr; Back to my dashboard</a></p>

<div class="yd-page-head">
  <h1>My Follow-up</h1>
  <p>After you finish a training, MSWDO checks in at 3, 6 and 12 months to see how you're doing.</p>
</div>

<?php if ($flashSuccess): ?>
  <div class="flash flash-success" role="status"><?= mf_h($flashSuccess) ?></div>
<?php endif; ?>
<?php if ($flashError): ?>
  <div class="flash flash-error" role="alert"><?= mf_h($flashError) ?></div>
<?php endif; ?>
<?php if ($loadError): ?>
  <div class="flash flash-error" role="alert"><?= mf_h($loadError) ?></div>
<?php endif; ?>

<div id="live-region">
<?php foreach ($notes as [$tone, $msg]): ?>
  <div class="mf-note <?= mf_h($tone) ?>" role="status"><?= mf_h($msg) ?></div>
<?php endforeach; ?>

<?php if (empty($graduations) && !$loadError): ?>
  <div class="yd-panel">
    <p class="yd-empty">You don't have a completed training yet. Once MSWDO marks a training as completed, your follow-up schedule will appear here.</p>
  </div>
<?php endif; ?>

<?php foreach ($graduations as $g):
    $eid = (string) $g['enrollment_id'];
    $scheds = $schedByEnr[$eid] ?? [];
    $hist = $histByEnr[$eid] ?? [];
    $latest = $hist[0] ?? null; // history is ordered newest first
?>
  <div class="yd-panel">
    <p class="yd-panel-title"><?= mf_h($g['program_name']) ?></p>
    <p class="yd-panel-sub">Training information</p>
    <dl class="mf-facts">
      <div><dt>Completed training</dt><dd><?= mf_h($g['program_name']) ?></dd></div>
      <div><dt>Completion date</dt><dd><?= mf_h(mf_date($g['completion_date'])) ?></dd></div>
      <div><dt>Training status</dt><dd><?= mf_h($g['training_status']) ?></dd></div>
    </dl>

    <p class="mf-sub">Follow-up schedule</p>
    <ul class="mf-sched">
      <?php foreach ($scheds as $s): ?>
        <li>
          <span><strong><?= (int) $s['milestone_months'] ?>-month follow-up</strong> · <?= mf_h(mf_date($s['due_date'])) ?></span>
          <?= mf_badge((string) $s['status'], !empty($s['is_overdue'])) ?>
        </li>
      <?php endforeach; ?>
    </ul>

    <p class="mf-sub">Latest monitoring update</p>
    <?php if ($latest === null): ?>
      <p class="yd-empty yd-empty-sm">No contact yet. MSWDO will reach out as your follow-up dates approach.</p>
    <?php else: ?>
      <dl class="mf-facts">
        <div><dt>Last contact</dt><dd><?= mf_h(mf_date($latest['contact_date'])) ?></dd></div>
        <div><dt>Contact method</dt><dd><?= mf_h($latest['contact_method']) ?></dd></div>
        <div><dt>Monitoring status</dt><dd><?= mf_h($latest['contact_status']) ?></dd></div>
        <div><dt>Remarks from MSWDO</dt><dd><?= mf_h(trim((string) ($latest['remarks'] ?? '')) !== '' ? $latest['remarks'] : 'No remarks') ?></dd></div>
      </dl>
    <?php endif; ?>

    <p class="mf-sub">Monitoring history</p>
    <?php if (empty($hist)): ?>
      <p class="yd-empty yd-empty-sm">No previous records.</p>
    <?php else: ?>
      <div class="mf-scroll">
        <table class="mf-table">
          <thead><tr><th>Follow-up date</th><th>Milestone</th><th>Method</th><th>Status</th><th>Remarks</th></tr></thead>
          <tbody>
            <?php foreach ($hist as $h): ?>
              <tr>
                <td><?= mf_h(mf_date($h['contact_date'])) ?></td>
                <td><?= !empty($h['milestone_months']) ? (int) $h['milestone_months'] . '-month' : 'Additional contact' ?></td>
                <td><?= mf_h($h['contact_method']) ?></td>
                <td><?= mf_h($h['contact_status']) ?></td>
                <td><?= mf_h(trim((string) ($h['remarks'] ?? '')) !== '' ? $h['remarks'] : '—') ?></td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    <?php endif; ?>
  </div>
<?php endforeach; ?>
</div><!-- /#live-region -->

<?php if (!empty($graduations)): ?>
<!-- Outside #live-region on purpose: a live refresh must not wipe what the youth is typing. -->
<div id="feedback">
  <div class="yd-page-head" style="margin-top:1.5rem;">
    <h1 style="font-size:1.15rem;">Training feedback</h1>
    <p>Tell MSWDO how your training went and how you're using what you learned.</p>
  </div>
  <?php foreach ($graduations as $g):
      $eid = (string) $g['enrollment_id'];
      $fb = $feedbackByEnr[$eid] ?? null;
  ?>
    <div class="yd-panel">
      <p class="yd-panel-title"><?= mf_h($g['program_name']) ?></p>
      <?php if ($fb !== null): ?>
        <p class="yd-panel-sub">You sent feedback on <?= mf_h(mf_date($fb['updated_at'])) ?>. You can update it below.</p>
      <?php else: ?>
        <p class="yd-panel-sub">No feedback sent yet.</p>
      <?php endif; ?>
      <form method="post" class="mf-form">
        <input type="hidden" name="csrf_token" value="<?= mf_h($csrfToken) ?>">
        <input type="hidden" name="enrollment_id" value="<?= mf_h($eid) ?>">
        <label for="rating-<?= mf_h($eid) ?>">How would you rate the training?</label>
        <select name="rating" id="rating-<?= mf_h($eid) ?>" required>
          <option value="">Choose…</option>
          <?php foreach ([5 => '5 – Excellent', 4 => '4 – Good', 3 => '3 – Okay', 2 => '2 – Poor', 1 => '1 – Very poor'] as $v => $lbl): ?>
            <option value="<?= $v ?>"<?= $fb !== null && (int) $fb['rating'] === $v ? ' selected' : '' ?>><?= mf_h($lbl) ?></option>
          <?php endforeach; ?>
        </select>
        <label for="apply-<?= mf_h($eid) ?>">Are you using your new skills?</label>
        <select name="applying_skills" id="apply-<?= mf_h($eid) ?>" required>
          <option value="">Choose…</option>
          <?php foreach (MF_APPLYING as $opt): ?>
            <option<?= $fb !== null && $fb['applying_skills'] === $opt ? ' selected' : '' ?>><?= mf_h($opt) ?></option>
          <?php endforeach; ?>
        </select>
        <label for="comments-<?= mf_h($eid) ?>">Comments or suggestions <span style="font-weight:400;">(optional)</span></label>
        <textarea name="comments" id="comments-<?= mf_h($eid) ?>" rows="3" maxlength="1000"><?= mf_h($fb['comments'] ?? '') ?></textarea>
        <button type="submit" class="yd-invite-accept"><?= $fb !== null ? 'Update feedback' : 'Send feedback' ?></button>
      </form>
    </div>
  <?php endforeach; ?>
</div>
<script>
document.querySelectorAll('form.mf-form').forEach(function (f) {
  f.addEventListener('submit', function () {
    var b = f.querySelector('button[type=submit]'); b.disabled = true; b.textContent = 'Sending…';
  });
});
</script>
<?php endif; ?>

<?php live_refresh_script(['graduate_followup_schedules', 'graduate_followup_records'], '#live-region', 'swap'); ?>

<?php youth_footer(); ?>