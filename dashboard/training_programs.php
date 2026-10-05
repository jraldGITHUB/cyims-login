<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/app.php';
require_once __DIR__ . '/../includes/session_guard.php';
require_once __DIR__ . '/../includes/supabase_client.php';
require_once __DIR__ . '/dashboard_layout.php';

require_role(['focal_person', 'head']);

$accessToken = $_SESSION['user']['access_token'] ?? '';
$userRole = $_SESSION['user']['role'] ?? 'focal_person';
$isFocal = $userRole === 'focal_person';

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
$csrfToken = $_SESSION['csrf_token'];

$flashError = $_SESSION['flash_error'] ?? null;
$flashSuccess = $_SESSION['flash_success'] ?? null;
unset($_SESSION['flash_error'], $_SESSION['flash_success']);

$oldInput = $_SESSION['old_program_input'] ?? null;
unset($_SESSION['old_program_input']);

$search = trim((string) ($_GET['search'] ?? ''));
$filterStatus = trim((string) ($_GET['status'] ?? ''));

$connectionError = null;

$allResult = supabase_select(
    $accessToken, 'training_programs',
    'select=id,name,description,status,slots,start_date,end_date,location,focus_skill&order=start_date.asc'
);
$allPrograms = $allResult['rows'];
if (!$allResult['ok']) {
    $connectionError = $allResult['error'];
}

// ---- Auto-manage program status by date ----
// Two background corrections, run once per page load before anything
// renders, so the grid always reflects today's true lifecycle state
// without staff needing to remember to flip the dropdown by hand:
//
//   1. Auto-activate: once a program's start_date has arrived and it's
//      still sitting as Upcoming (and its end_date, if any, hasn't
//      passed yet), flip it to Active. This was the missing half of
//      this logic -- without it, an Upcoming program jumped straight to
//      Completed the moment its end_date passed, never having shown as
//      Active while it was actually running, which is also why staff
//      had no clear "it's running, go enroll people" signal.
//      Inactive is intentionally NOT included here: Inactive now means
//      "no schedule at all" (the Add/Edit form below no longer lets an
//      Inactive program carry a start_date/end_date), so an Inactive
//      program simply never has the dates needed to match this
//      condition in the first place -- it's structurally excluded
//      rather than needing an explicit status check.
//   2. Auto-complete: once a program's end_date has passed, flip it to
//      Completed -- unchanged from before. Still skips Inactive and
//      Completed; same belt-and-suspenders reasoning.
//
// Both write back to Supabase immediately and also update $allPrograms
// in memory so this same render shows the corrected status without a
// reload. Failures on either step are silently skipped on purpose --
// this is a background correction of a cosmetic status field, not
// something that should block the whole page or surface an error
// banner over what's still perfectly viewable data.
if ($allResult['ok']) {
    $today = date('Y-m-d');
    foreach ($allPrograms as &$p) {
        if (
            $p['status'] === 'Upcoming'
            && !empty($p['start_date'])
            && $p['start_date'] <= $today
            && (empty($p['end_date']) || $p['end_date'] >= $today)
        ) {
            $autoActivateResult = supabase_update($accessToken, 'training_programs', $p['id'], ['status' => 'Active']);
            if ($autoActivateResult['ok']) {
                $p['status'] = 'Active';
            }
        }

        if (
            !empty($p['end_date'])
            && $p['end_date'] < $today
            && $p['status'] !== 'Inactive'
            && $p['status'] !== 'Completed'
        ) {
            $autoCompleteResult = supabase_update($accessToken, 'training_programs', $p['id'], ['status' => 'Completed']);
            if ($autoCompleteResult['ok']) {
                $p['status'] = 'Completed';
            }
        }
    }
    unset($p);
}

$summaryResult = supabase_select($accessToken, 'training_participation_summary', 'select=program_name,total_enrolled,active_enrolled,completion_rate_pct');
$summaryByName = [];
foreach ($summaryResult['rows'] ?? [] as $row) {
    $summaryByName[$row['program_name']] = $row;
}

$filtered = array_values(array_filter($allPrograms, static function (array $p) use ($search, $filterStatus): bool {
    if ($search !== '') {
        $haystack = strtolower(($p['name'] ?? '') . ' ' . ($p['description'] ?? '') . ' ' . ($p['location'] ?? '') . ' ' . ($p['focus_skill'] ?? ''));
        if (strpos($haystack, strtolower($search)) === false) {
            return false;
        }
    }
    if ($filterStatus !== '' && ($p['status'] ?? '') !== $filterStatus) {
        return false;
    }
    return true;
}));

$editId = (string) ($_GET['edit'] ?? '');
$editRecord = null;
if ($editId !== '') {
    foreach ($allPrograms as $p) {
        if ($p['id'] === $editId) { $editRecord = $p; break; }
    }
}
$showModal = $isFocal && (!empty($_GET['add']) || $editRecord !== null || $oldInput !== null);
$modalTitle = $editId !== '' ? 'Edit training program' : 'Add training program';
$formValues = $oldInput ?? $editRecord ?? [
    'name' => '', 'description' => '', 'status' => 'Upcoming', 'slots' => '', 'start_date' => '',
    'end_date' => '', 'location' => '', 'focus_skill' => '',
];

$statusColors = ['Upcoming' => 'gold', 'Active' => 'blue', 'Completed' => 'green', 'Inactive' => 'gray'];

/**
 * Purely cosmetic icon + color pairing for a program's avatar square,
 * picked deterministically from keywords in the program's own name so
 * the same program always renders the same way. Never used for matching
 * or scoring -- display only.
 *
 * Kept identical to program_visual() in dashboard/youth_recommend.php on
 * purpose -- the same program should show the same icon and color no
 * matter which page it's viewed from. If you add a keyword here, add it
 * there too (or better: pull this into a shared include both pages
 * require, so the two copies can't drift apart).
 */
function program_visual(string $name): array
{
    $n = strtolower($name);
    $map = [
        'food' => ['🍳', 'tone-orange'], 'cook' => ['🍳', 'tone-orange'], 'bak' => ['🍳', 'tone-orange'],
        'pastry' => ['🍳', 'tone-orange'], 'catering' => ['🍳', 'tone-orange'],
        'electric' => ['⚙️', 'tone-blue'], 'wiring' => ['⚙️', 'tone-blue'],
        'weld' => ['🔧', 'tone-slate'], 'metal' => ['🔧', 'tone-slate'], 'fabrication' => ['🔧', 'tone-slate'],
        'agri' => ['🌾', 'tone-green'], 'farm' => ['🌾', 'tone-green'], 'crop' => ['🌾', 'tone-green'], 'garden' => ['🌾', 'tone-green'],
        'beaut' => ['💇', 'tone-pink'], 'hair' => ['💇', 'tone-pink'], 'salon' => ['💇', 'tone-pink'], 'nail' => ['💇', 'tone-pink'],
        'comput' => ['💻', 'tone-purple'], 'ict' => ['💻', 'tone-purple'], 'office' => ['💻', 'tone-purple'],
        'sew' => ['🧵', 'tone-teal'], 'garment' => ['🧵', 'tone-teal'], 'dress' => ['🧵', 'tone-teal'], 'tailor' => ['🧵', 'tone-teal'],
        'automotive' => ['🚗', 'tone-slate'], 'driv' => ['🚗', 'tone-slate'], 'mechanic' => ['🚗', 'tone-slate'],
        'carpentry' => ['🪚', 'tone-brown'], 'furniture' => ['🪚', 'tone-brown'], 'cabinet' => ['🪚', 'tone-brown'], 'wood' => ['🪚', 'tone-brown'],
    ];
    foreach ($map as $needle => $visual) {
        if (strpos($n, $needle) !== false) {
            return $visual;
        }
    }
    return ['🎓', 'tone-blue'];
}

function qs(array $overrides = []): string
{
    $params = array_merge($_GET, $overrides);
    unset($params['add'], $params['edit']);
    $params = array_filter($params, static fn($v) => $v !== '' && $v !== null);
    return htmlspecialchars('?' . http_build_query($params));
}

$activeNav = 'training_programs';
dashboard_header('training_programs', 'Training Programs', (int) count($filtered) . ' program' . (count($filtered) === 1 ? '' : 's'), ['/dashboard/training_programs.css']);
?>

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
<?php if ($flashError && !$showModal): ?>
  <div class="panel" style="border-color:#f3c6c6; background:#fbe9eb; margin-bottom:1.5rem;">
    <p style="margin:0; font-size:0.85rem; color:#a90f21;"><?= htmlspecialchars($flashError) ?></p>
  </div>
<?php endif; ?>

<div class="panel yr-filters-panel">
  <form method="get" class="yr-filters" action="<?= htmlspecialchars(BASE_URL) ?>/dashboard/training_programs.php">
    <div class="yr-filters-row1">
      <div class="tp-search-wrap">
        <svg class="tp-search-icon" width="15" height="15" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"><circle cx="8.5" cy="8.5" r="5.5"/><path d="M17 17l-4-4"/></svg>
        <input type="text" name="search" value="<?= htmlspecialchars($search) ?>" placeholder="Search programs…" class="yr-search tp-search-input">
      </div>
      <?php if ($isFocal): ?>
        <div class="yr-filters-actions">
          <a class="yr-btn yr-btn-primary" href="<?= htmlspecialchars(BASE_URL) ?>/dashboard/training_programs.php?add=1<?= $search !== '' || $filterStatus !== '' ? '&' . ltrim(qs(), '?') : '' ?>">+ Add Program</a>
        </div>
      <?php endif; ?>
    </div>
    <div class="yr-filters-row2">
      <select name="status">
        <option value="">All status</option>
        <option value="Upcoming" <?= $filterStatus === 'Upcoming' ? 'selected' : '' ?>>Upcoming</option>
        <option value="Active" <?= $filterStatus === 'Active' ? 'selected' : '' ?>>Active</option>
        <option value="Completed" <?= $filterStatus === 'Completed' ? 'selected' : '' ?>>Completed</option>
        <option value="Inactive" <?= $filterStatus === 'Inactive' ? 'selected' : '' ?>>Inactive</option>
      </select>
      <button type="submit" class="yr-btn yr-btn-outline">Apply</button>
      <?php if ($search !== '' || $filterStatus !== ''): ?>
        <a class="yr-btn yr-btn-outline" href="<?= htmlspecialchars(BASE_URL) ?>/dashboard/training_programs.php">Clear</a>
      <?php endif; ?>
    </div>
  </form>
</div>

<?php if (empty($filtered)): ?>
  <div class="panel"><div class="empty-state"><p><?= empty($allPrograms) ? 'No training programs yet.' : 'No programs match your search or filter.' ?></p></div></div>
<?php else: ?>
  <div class="tp-grid">
    <?php foreach ($filtered as $p): ?>
      <?php
        $summary = $summaryByName[$p['name']] ?? null;
        // Two different questions, two different columns -- conflating
        // them into one $enrolled variable was a mistake I made fixing
        // the capacity bar last time:
        //   - active_enrolled (ongoing + completed) answers "how full
        //     is this program RIGHT NOW" -- used for the capacity bar,
        //     since a drop should free up a slot.
        //   - total_enrolled (lifetime, drops included) answers "has
        //     anyone EVER engaged with this program" -- used for the
        //     Implemented badge. A program where everyone dropped was
        //     still implemented; it just didn't go well. Using
        //     active_enrolled here would wrongly flip it back to "Not
        //     yet implemented" the moment the last active participant drops.
        $enrolled = $summary['active_enrolled'] ?? 0;
        $everEnrolled = $summary['total_enrolled'] ?? 0;
        $slots = (int) $p['slots'];
        $pct = $slots > 0 ? min(100, round($enrolled / $slots * 100)) : 0;
        $implemented = $everEnrolled > 0;
        $statusKey = strtolower($p['status'] ?? '');
        $statusColor = $statusColors[$p['status']] ?? 'gray';
        $visual = program_visual($p['name']);
      ?>
      <div class="tp-card tp-status-<?= htmlspecialchars($statusKey) ?>">
        <div class="tp-card-top">
          <div class="tp-badges">
            <span class="pill <?= $statusColor ?>"><?= htmlspecialchars($p['status']) ?></span>
            <?php if (!empty($p['focus_skill'])): ?>
              <span class="tp-focus-pill <?= htmlspecialchars($visual[1]) ?>"><?= htmlspecialchars($p['focus_skill']) ?></span>
            <?php endif; ?>
            <?php if (($p['status'] ?? '') !== 'Completed'): ?>
              <span class="tp-impl-badge <?= $implemented ? 'is-yes' : 'is-no' ?>" title="<?= $implemented ? 'Youth have actually enrolled in this program' : 'No youth have enrolled in this program yet' ?>">
                <?php if ($implemented): ?>
                  <svg width="12" height="12" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="10" cy="10" r="7.5"/><path d="M6.5 10.3l2.3 2.3 4.7-5"/></svg>
                  Implemented
                <?php else: ?>
                  <svg width="12" height="12" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"><circle cx="10" cy="10" r="7.5" stroke-dasharray="2.2 2.2"/></svg>
                  Not yet implemented
                <?php endif; ?>
              </span>
            <?php endif; ?>
          </div>
          <?php if ($isFocal): ?>
            <div class="tp-card-actions">
              <a class="yr-icon-btn" title="Edit" href="<?= htmlspecialchars(BASE_URL) ?>/dashboard/training_programs.php?edit=<?= urlencode($p['id']) ?><?= '&' . ltrim(qs(), '?') ?>">
                <svg width="15" height="15" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"><path d="M13.5 3.5l3 3-9 9-3.5.5.5-3.5z"/></svg>
              </a>
              <form method="post" action="<?= htmlspecialchars(BASE_URL) ?>/dashboard/training_program_delete.php" onsubmit="return confirm('Delete <?= htmlspecialchars(addslashes($p['name'])) ?>? This can\'t be undone.');" style="display:inline;">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
                <input type="hidden" name="program_id" value="<?= htmlspecialchars($p['id']) ?>">
                <input type="hidden" name="name" value="<?= htmlspecialchars($p['name']) ?>">
                <button type="submit" class="yr-icon-btn yr-icon-btn-danger" title="Delete">
                  <svg width="15" height="15" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"><path d="M4 6h12M8 6V4.5a1 1 0 011-1h2a1 1 0 011 1V6M6 6l.6 9.4a1 1 0 001 .9h4.8a1 1 0 001-.9L14 6"/></svg>
                </button>
              </form>
            </div>
          <?php endif; ?>
        </div>

        <div class="tp-title-row">
          <div class="tp-avatar <?= htmlspecialchars($visual[1]) ?>"><?= $visual[0] ?></div>
          <p class="tp-name"><?= htmlspecialchars($p['name']) ?></p>
        </div>
        <?php if (!empty($p['description'])): ?><p class="tp-desc"><?= htmlspecialchars($p['description']) ?></p><?php endif; ?>

        <div class="tp-meta-grid">
          <?php if (!empty($p['start_date'])): ?>
            <div class="tp-meta-item">
              <span class="tp-meta-icon"><svg width="14" height="14" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="4.5" width="14" height="12" rx="1.5"/><path d="M3 8h14M7 2.5v3M13 2.5v3"/></svg></span>
              <span><span class="tp-meta-label">Duration</span><span class="tp-meta-value"><?= htmlspecialchars(date('M j, Y', (int) strtotime($p['start_date']))) ?><?= !empty($p['end_date']) ? ' – ' . htmlspecialchars(date('M j, Y', (int) strtotime($p['end_date']))) : '' ?></span></span>
            </div>
          <?php endif; ?>
          <?php if (!empty($p['location'])): ?>
            <div class="tp-meta-item">
              <span class="tp-meta-icon"><svg width="14" height="14" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"><path d="M10 17s6-5.2 6-9.5A6 6 0 004 7.5C4 11.8 10 17 10 17z"/><circle cx="10" cy="7.5" r="2"/></svg></span>
              <span><span class="tp-meta-label">Location</span><span class="tp-meta-value"><?= htmlspecialchars($p['location']) ?></span></span>
            </div>
          <?php endif; ?>
        </div>

        <div class="tp-progress">
          <div class="tp-progress-head"><span>Participants</span><span><?= (int) $enrolled ?> / <?= $slots ?> <span class="tp-progress-pct">(<?= $pct ?>%)</span></span></div>
          <div class="tp-progress-track"><div class="tp-progress-fill" style="width: <?= $pct ?>%;"></div></div>
        </div>

        <a class="yr-btn yr-btn-outline" style="margin-top:0.9rem; width:100%; justify-content:center;" href="<?= htmlspecialchars(BASE_URL) ?>/dashboard/training_participants.php?program_id=<?= urlencode($p['id']) ?>">
          <svg width="14" height="14" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" style="margin-right:0.35rem;"><circle cx="7" cy="6.5" r="2.6"/><path d="M2.3 16c0-2.7 2.1-4.7 4.7-4.7s4.7 2 4.7 4.7"/><circle cx="14.5" cy="7" r="1.9"/><path d="M12.6 11.9c1.9.4 3.2 1.9 3.2 4.1"/></svg>
          Manage participants
        </a>
      </div>
    <?php endforeach; ?>
  </div>
<?php endif; ?>

<!-- Add / Edit modal -->
<div class="yr-modal-backdrop <?= $showModal ? 'is-open' : '' ?>">
  <div class="yr-modal">
    <div class="yr-modal-head">
      <h2><?= htmlspecialchars($modalTitle) ?></h2>
      <a class="yr-modal-close" href="<?= htmlspecialchars(BASE_URL) ?>/dashboard/training_programs.php<?= qs() ?>">✕</a>
    </div>
    <?php if ($flashError && $showModal): ?><div class="yr-modal-error"><?= htmlspecialchars($flashError) ?></div><?php endif; ?>

    <form method="post" action="<?= htmlspecialchars(BASE_URL) ?>/dashboard/training_program_save.php" class="yr-form">
      <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
      <input type="hidden" name="program_id" value="<?= htmlspecialchars($editId) ?>">

      <div class="yr-form-row"><label>Program name<input type="text" name="name" required value="<?= htmlspecialchars((string) ($formValues['name'] ?? '')) ?>"></label></div>
      <div class="yr-form-row"><label>Description<textarea name="description" rows="2"><?= htmlspecialchars((string) ($formValues['description'] ?? '')) ?></textarea></label></div>

      <div class="yr-form-row yr-form-grid">
        <label>Status<select name="status" id="tp-status-select" required>
          <option value="Upcoming" <?= ($formValues['status'] ?? '') === 'Upcoming' ? 'selected' : '' ?>>Upcoming</option>
          <option value="Active" <?= ($formValues['status'] ?? '') === 'Active' ? 'selected' : '' ?>>Active</option>
          <option value="Completed" <?= ($formValues['status'] ?? '') === 'Completed' ? 'selected' : '' ?>>Completed</option>
          <option value="Inactive" <?= ($formValues['status'] ?? '') === 'Inactive' ? 'selected' : '' ?>>Inactive</option>
        </select></label>
        <label>Slots<input type="number" name="slots" min="0" required value="<?= htmlspecialchars((string) ($formValues['slots'] ?? '')) ?>"></label>
      </div>

      <div class="yr-form-row yr-form-grid">
        <label>Start date<input type="date" name="start_date" id="tp-start-date" value="<?= htmlspecialchars((string) ($formValues['start_date'] ?? '')) ?>"></label>
        <label>End date<input type="date" name="end_date" id="tp-end-date" value="<?= htmlspecialchars((string) ($formValues['end_date'] ?? '')) ?>"></label>
      </div>
      <p class="tp-dates-hint" id="tp-dates-hint" hidden></p>

      <div class="yr-form-row"><label>Location<input type="text" name="location" value="<?= htmlspecialchars((string) ($formValues['location'] ?? '')) ?>"></label></div>

      <div class="yr-form-row"><label>Focus skill tag<input type="text" name="focus_skill" placeholder="e.g. Electrical Wiring" value="<?= htmlspecialchars((string) ($formValues['focus_skill'] ?? '')) ?>"></label></div>

      <div class="yr-modal-actions">
        <a class="yr-btn yr-btn-outline" href="<?= htmlspecialchars(BASE_URL) ?>/dashboard/training_programs.php<?= qs() ?>">Cancel</a>
        <button type="submit" class="yr-btn yr-btn-primary"><?= $editId !== '' ? 'Save changes' : 'Add program' ?></button>
      </div>
    </form>
  </div>
</div>

<script>
// Active/Upcoming programs need a start and end date -- Completed keeps
// them as an optional historical record. Inactive now means "no schedule
// at all": the inputs are disabled (so a disabled field isn't submitted
// with the form, same as the server seeing no start_date/end_date) and
// cleared, rather than letting an Inactive program carry dates that the
// date-based auto-activate/auto-complete logic in training_programs.php
// would otherwise act on. This is UX-side only, enforced with the
// browser's own required/disabled behavior before the form ever submits
// -- the real, authoritative check still belongs in
// training_program_save.php server-side, which should likewise ignore/
// clear start_date and end_date whenever status is Inactive.
(function () {
  var statusSelect = document.getElementById('tp-status-select');
  var startInput = document.getElementById('tp-start-date');
  var endInput = document.getElementById('tp-end-date');
  var hint = document.getElementById('tp-dates-hint');
  if (!statusSelect || !startInput || !endInput) { return; }

  function syncDatesForStatus() {
    var status = statusSelect.value;
    var needsDates = status === 'Active' || status === 'Upcoming';
    var isInactive = status === 'Inactive';

    startInput.required = needsDates;
    endInput.required = needsDates;

    startInput.disabled = isInactive;
    endInput.disabled = isInactive;
    if (isInactive) {
      startInput.value = '';
      endInput.value = '';
    }

    if (hint) {
      if (isInactive) {
        hint.textContent = "Inactive programs don't have a schedule -- change the status to set a start/end date.";
        hint.classList.add('is-info');
        hint.hidden = false;
      } else if (needsDates) {
        hint.textContent = 'Start and end date are required for a program marked Active or Upcoming.';
        hint.classList.remove('is-info');
        hint.hidden = false;
      } else {
        hint.hidden = true;
      }
    }
  }

  statusSelect.addEventListener('change', syncDatesForStatus);
  syncDatesForStatus();
})();
</script>

</body>
</html>