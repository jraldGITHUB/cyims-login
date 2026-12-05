<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/app.php';
require_once __DIR__ . '/../includes/session_guard.php';
require_once __DIR__ . '/../includes/supabase_client.php';
require_once __DIR__ . '/../includes/live_refresh.php';
require_once __DIR__ . '/dashboard_layout.php';

require_role(['focal_person', 'head']);

$accessToken = $_SESSION['user']['access_token'] ?? '';
$userRole = $_SESSION['user']['role'] ?? 'focal_person';
$isFocal = $userRole === 'focal_person';

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
$csrfToken = $_SESSION['csrf_token'];

// Background refreshes (live_refresh.js) must NOT swallow a one-time message
// or saved form input that a normal page load is meant to show.
$isLiveRefresh = ($_SERVER['HTTP_X_LIVE_REFRESH'] ?? '') === '1';
if ($isLiveRefresh) {
    $flashError = null;
    $flashSuccess = null;
    $oldInput = null;
} else {
    $flashError = $_SESSION['flash_error'] ?? null;
    $flashSuccess = $_SESSION['flash_success'] ?? null;
    unset($_SESSION['flash_error'], $_SESSION['flash_success']);

    $oldInput = $_SESSION['old_program_input'] ?? null;
    unset($_SESSION['old_program_input']);
}

$search = trim((string) ($_GET['search'] ?? ''));
$filterStatus = trim((string) ($_GET['status'] ?? ''));

$connectionError = null;

// NEW: start_time, end_time, latitude, longitude
$allResult = supabase_select(
    $accessToken, 'training_programs',
    'select=id,name,description,status,slots,start_date,end_date,start_time,end_time,location,latitude,longitude,focus_skill&order=start_date.asc'
);
$allPrograms = $allResult['rows'];
if (!$allResult['ok']) {
    $connectionError = $allResult['error'];
}

// ---- Auto-manage program status by date ----
// 1. Auto-activate: Upcoming + start_date reached (+ end_date not passed) -> Active.
//    Inactive programs have no dates, so they are structurally excluded.
// 2. Auto-complete: end_date passed -> Completed (skips Inactive/Completed).
// Failures are silently skipped: this is a background correction of a
// cosmetic status field and must never block the page.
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
    // Inline function: keeps a program only if it matches the search text
    // (name, description, location or focus skill) and the chosen status.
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
    'end_date' => '', 'start_time' => '', 'end_time' => '', 'location' => '',
    'latitude' => '', 'longitude' => '', 'focus_skill' => '',
];

// ---- Focus skill dropdown options (based on THIS training program) ----
// Only skills that belong to the program being edited are offered, taken from
// the youth records:
//   1. skills the AI analysis ("Find Best Matches") found to be a direct or
//      related match for this program (recommendation_pair_verdicts), and
//   2. skills of the youth currently enrolled in this program.
// e.g. Bread and Pastry -> "baking", "cake decorating" ...
// A new program has no saved data yet, so the dropdown unlocks when it is edited.
const TP_YOUTH_TABLE        = 'youth_records';
const TP_YOUTH_ID_COL       = 'id';
const TP_ENR_TABLE          = 'training_enrollments';
const TP_ENR_YOUTH_COL      = 'youth_id';
const TP_ENR_PROGRAM_COL    = 'program_id';
const TP_ENR_STATUS_COL     = 'status';               // '' = don't filter by status
const TP_ENR_SKIP_STATUSES  = ['dropped'];            // enrollments that should not count

/** Same splitting rules as skill_tokens() in youth_recommend.php: [lowercase skill => skill]. */
function tp_skill_tokens(array $youth): array
{
    $out = [];
    foreach (['skills', 'interests'] as $field) {
        $raw = (string) ($youth[$field] ?? '');
        foreach (preg_split('/[,;\/\n\r|&]+|\band\b/i', $raw) ?: [] as $t) {
            $t = strtolower(trim((string) preg_replace('/\s+/', ' ', $t), " \t.-–—:"));
            if ($t === '' || strlen($t) < 2 || in_array($t, ['n/a', 'na', 'none', 'nil', '-'], true)) {
                continue;
            }
            $t = mb_substr($t, 0, 80);
            $out[$t] = $t;
        }
    }
    return $out;
}

$focusOptions = [];
$focusNote = '';
$focusLocked = ($editId === '');
if ($isFocal && $focusLocked) {
    $focusNote = 'Save the program first, then edit it to choose focus skills from the skills related to this program.';
} elseif ($isFocal) {
    $focusProblems = []; // shown in the dropdown so a wrong table/column name is easy to spot

    // Read ALL youth (PostgREST returns 1000 rows per request, so page through).
    $youthRows = [];
    for ($offset = 0; $offset < 20000; $offset += 1000) {
        $youthRes = supabase_select(
            $accessToken, TP_YOUTH_TABLE,
            'select=' . TP_YOUTH_ID_COL . ',skills,interests&order=' . TP_YOUTH_ID_COL . '.asc&limit=1000&offset=' . $offset
        );
        if (!$youthRes['ok']) {
            $focusProblems[] = 'Could not read ' . TP_YOUTH_TABLE . ' (' . ($youthRes['error'] ?? 'unknown error') . ').';
            break;
        }
        $youthRows = array_merge($youthRows, $youthRes['rows']);
        if (count($youthRes['rows']) < 1000) { break; }
    }

    $youthSkills = [];   // youth id => [skill => skill]
    $overall = [];       // skill => number of youth who have it
    foreach ($youthRows as $row) {
        $skills = tp_skill_tokens($row);
        if (!$skills) { continue; }
        $youthSkills[(string) $row[TP_YOUTH_ID_COL]] = $skills;
        foreach ($skills as $skill) {
            $overall[(string) $skill] = ($overall[(string) $skill] ?? 0) + 1;
        }
    }

    // (1) Skills of the youth enrolled in THIS program.
    $inProgram = [];     // skill => number of enrolled youth who have it
    $enrSelect = 'select=' . TP_ENR_YOUTH_COL . ',' . TP_ENR_PROGRAM_COL . (TP_ENR_STATUS_COL !== '' ? ',' . TP_ENR_STATUS_COL : '');
    $enrRes = supabase_select($accessToken, TP_ENR_TABLE, $enrSelect . '&limit=5000');
    if (!$enrRes['ok']) {
        $focusProblems[] = 'Could not read ' . TP_ENR_TABLE . ' (' . ($enrRes['error'] ?? 'unknown error') . ').';
    }
    $seenYouth = [];
    foreach ($enrRes['rows'] ?? [] as $enr) {
        if ((string) ($enr[TP_ENR_PROGRAM_COL] ?? '') !== $editId) { continue; }
        if (TP_ENR_STATUS_COL !== '' && in_array($enr[TP_ENR_STATUS_COL] ?? '', TP_ENR_SKIP_STATUSES, true)) { continue; }
        $yid = (string) ($enr[TP_ENR_YOUTH_COL] ?? '');
        if ($yid === '' || isset($seenYouth[$yid]) || !isset($youthSkills[$yid])) { continue; }
        $seenYouth[$yid] = true;
        foreach ($youthSkills[$yid] as $skill) {
            $inProgram[(string) $skill] = ($inProgram[(string) $skill] ?? 0) + 1;
        }
    }

    // (2) Skills the saved AI analysis found related to THIS program.
    $claims = [];        // skill text the AI matched to this program
    $verRes = supabase_select(
        $accessToken, 'recommendation_pair_verdicts',
        'select=verdict&program_id=eq.' . urlencode($editId) . '&limit=5000'
    );
    if (!$verRes['ok']) {
        $focusProblems[] = 'Could not read recommendation_pair_verdicts (' . ($verRes['error'] ?? 'unknown error') . ').';
    }
    foreach ($verRes['rows'] ?? [] as $vrow) {
        $v = $vrow['verdict'] ?? null;
        if (is_string($v)) { $v = json_decode($v, true); }
        if (!is_array($v) || !in_array($v['match_type'] ?? '', ['direct', 'related'], true)) { continue; }
        foreach ((array) ($v['matched_skills'] ?? []) as $claim) {
            $claim = is_scalar($claim) ? strtolower(trim((string) $claim)) : '';
            if (strlen($claim) >= 2) { $claims[$claim] = true; }
        }
    }
    $verified = [];      // youth skills that match one of those claims
    foreach (array_keys($overall) as $skill) {
        $skill = (string) $skill;
        foreach (array_keys($claims) as $claim) {
            $claim = (string) $claim;
            if (str_contains($skill, $claim) || (strlen($skill) >= 4 && str_contains($claim, $skill))) {
                $verified[$skill] = true;
                break;
            }
        }
    }

    foreach ($overall as $skill => $count) {
        $skill = (string) $skill;
        if (isset($verified[$skill]) || isset($inProgram[$skill])) {
            $focusOptions[] = ['label' => $skill, 'count' => $count, 'mine' => $inProgram[$skill] ?? 0];
        }
    }
    usort($focusOptions, static fn($a, $b) =>
        [$b['mine'], $b['count'], $a['label']] <=> [$a['mine'], $a['count'], $b['label']]);

    if ($focusProblems) {
        $focusNote = implode(' ', $focusProblems);
    } elseif (empty($focusOptions)) {
        $focusNote = 'No related skills found yet for this program. Run Find Best Matches on the Recommendations page, or enroll youth, then edit again.';
    } else {
        $focusNote = 'Skills of youth).';
    }
}

// Several focus skills are stored in the single focus_skill text column,
// separated by "|" (a skill may contain commas, so a comma can't be the separator).
$currentFocusList = array_values(array_unique(array_filter(
    array_map('trim', explode('|', (string) ($formValues['focus_skill'] ?? ''))),
    static fn($v) => $v !== ''
)));

// Keep already-saved tags selectable even if they are not in the list above.
$knownLabels = array_column($focusOptions, 'label');
foreach ($currentFocusList as $v) {
    if (!in_array($v, $knownLabels, true)) {
        $focusOptions[] = ['label' => $v, 'count' => 0];
    }
}
$currentFocus = implode(' | ', $currentFocusList);

$statusColors = ['Upcoming' => 'gold', 'Active' => 'blue', 'Completed' => 'green', 'Inactive' => 'gray'];

/**
 * FUNCTION SUMMARY: Picks an emoji icon and a color tone for a program's avatar
 * square by looking for keywords (cook, weld, farm...) in the program name.
 *
 * Cosmetic icon + color pairing for a program's avatar square.
 * Keep identical to program_visual() in dashboard/youth_recommend.php.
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

/**
 * FUNCTION SUMMARY: Builds a safe "?search=...&status=..." query string from the
 * current URL parameters (minus add/edit and empty values), with optional
 * overrides. Used so links keep the current search and status filter.
 */
function qs(array $overrides = []): string
{
    $params = array_merge($_GET, $overrides);
    unset($params['add'], $params['edit']);
    $params = array_filter($params, static fn($v) => $v !== '' && $v !== null);
    return htmlspecialchars('?' . http_build_query($params));
}

$activeNav = 'training_programs';
dashboard_header('training_programs', 'Training Programs', (int) count($filtered) . ' program' . (count($filtered) === 1 ? '' : 's'), ['/assets/css/training_programs.css']);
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
        <!-- Search button: submits the same form, so the chosen status filter is kept. -->
        <button type="submit" class="yr-btn yr-btn-primary tp-search-btn">Search</button>
      </div>
      <?php if ($isFocal): ?>
        <div class="yr-filters-actions">
          <a class="yr-btn yr-btn-primary" data-modal-open="tp-modal-backdrop" data-modal-title="Add training program" data-modal-submit="Add program" href="<?= htmlspecialchars(BASE_URL) ?>/dashboard/training_programs.php?add=1<?= $search !== '' || $filterStatus !== '' ? '&' . ltrim(qs(), '?') : '' ?>">+ Add Program</a>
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

<!-- LIVE REGION: live_refresh.js replaces everything inside this div when a
     program (or its enrollments) is added, changed or deleted, so no manual
     refresh is needed. -->
<div id="live-region">
<?php if (empty($filtered)): ?>
  <div class="panel"><div class="empty-state"><p><?= empty($allPrograms) ? 'No training programs yet.' : 'No programs match your search or filter.' ?></p></div></div>
<?php else: ?>
  <div class="tp-grid">
    <?php foreach ($filtered as $p): ?>
      <?php
        $summary = $summaryByName[$p['name']] ?? null;
        // active_enrolled -> capacity bar (a drop frees a slot).
        $enrolled = (int) ($summary['active_enrolled'] ?? 0);
        $slots = (int) $p['slots'];
        $pct = $slots > 0 ? min(100, (int) round($enrolled / $slots * 100)) : 0;
        $slotsLeft = max(0, $slots - $enrolled);
        $isFull = $slots > 0 && $enrolled >= $slots;
        $statusKey = strtolower($p['status'] ?? '');
        $statusColor = $statusColors[$p['status']] ?? 'gray';
        $visual = program_visual($p['name']);

        // Time label + map link for the card
        $timeLabel = '';
        if (!empty($p['start_time'])) {
            $timeLabel = date('g:i A', (int) strtotime($p['start_time']));
            if (!empty($p['end_time'])) {
                $timeLabel .= ' – ' . date('g:i A', (int) strtotime($p['end_time']));
            }
        }
        $hasPin = ($p['latitude'] ?? null) !== null && ($p['longitude'] ?? null) !== null;
        $mapUrl = $hasPin
            ? 'https://www.google.com/maps/search/?api=1&query=' . urlencode($p['latitude'] . ',' . $p['longitude'])
            : '';
        $hasMeta = !empty($p['start_date']) || $timeLabel !== '' || !empty($p['location']);
      ?>
      <div class="tp-card <?= htmlspecialchars($visual[1]) ?> tp-status-<?= htmlspecialchars($statusKey) ?>">

        <!-- Colored banner: status on the left, edit/delete on the right -->
        <div class="tp-banner">
          <div class="tp-card-top">
            <div class="tp-badges">
              <span class="pill <?= $statusColor ?>"><?= htmlspecialchars($p['status']) ?></span>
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
          <span class="tp-banner-art" aria-hidden="true"><?= $visual[0] ?></span>
        </div>

        <div class="tp-body">
          <div class="tp-title-row">
            <div class="tp-avatar"><?= $visual[0] ?></div>
            <div class="tp-title-text">
              <p class="tp-name"><?= htmlspecialchars($p['name']) ?></p>
              <?php foreach (array_filter(array_map('trim', explode('|', (string) ($p['focus_skill'] ?? ''))), static fn($v) => $v !== '') as $focusTag): ?>
                <span class="tp-focus-pill"><?= htmlspecialchars($focusTag) ?></span>
              <?php endforeach; ?>
            </div>
          </div>

          <?php if (!empty($p['description'])): ?><p class="tp-desc"><?= htmlspecialchars($p['description']) ?></p><?php endif; ?>

          <?php if ($hasMeta): ?>
            <div class="tp-meta-grid">
              <?php if (!empty($p['start_date'])): ?>
                <div class="tp-meta-item">
                  <span class="tp-meta-icon"><svg width="14" height="14" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="4.5" width="14" height="12" rx="1.5"/><path d="M3 8h14M7 2.5v3M13 2.5v3"/></svg></span>
                  <span><span class="tp-meta-label">Duration</span><span class="tp-meta-value"><?= htmlspecialchars(date('M j, Y', (int) strtotime($p['start_date']))) ?><?= !empty($p['end_date']) ? ' – ' . htmlspecialchars(date('M j, Y', (int) strtotime($p['end_date']))) : '' ?></span></span>
                </div>
              <?php endif; ?>
              <?php if ($timeLabel !== ''): ?>
                <div class="tp-meta-item">
                  <span class="tp-meta-icon"><svg width="14" height="14" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"><circle cx="10" cy="10" r="7"/><path d="M10 6v4.2l2.8 1.8"/></svg></span>
                  <span><span class="tp-meta-label">Time</span><span class="tp-meta-value"><?= htmlspecialchars($timeLabel) ?></span></span>
                </div>
              <?php endif; ?>
              <?php if (!empty($p['location'])): ?>
                <div class="tp-meta-item is-wide">
                  <span class="tp-meta-icon"><svg width="14" height="14" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"><path d="M10 17s6-5.2 6-9.5A6 6 0 004 7.5C4 11.8 10 17 10 17z"/><circle cx="10" cy="7.5" r="2"/></svg></span>
                  <span>
                    <span class="tp-meta-label">Location</span>
                    <span class="tp-meta-value"><?= htmlspecialchars($p['location']) ?></span>
                    <?php if ($mapUrl !== ''): ?>
                      <a class="tp-map-link" href="<?= htmlspecialchars($mapUrl) ?>" target="_blank" rel="noopener">View on map</a>
                    <?php endif; ?>
                  </span>
                </div>
              <?php endif; ?>
            </div>
          <?php endif; ?>

          <div class="tp-progress">
            <div class="tp-progress-head">
              <span>Participants</span>
              <span><strong><?= $enrolled ?></strong> / <?= $slots ?> <span class="tp-progress-pct">(<?= $pct ?>%)</span></span>
            </div>
            <div class="tp-progress-track"><div class="tp-progress-fill<?= $isFull ? ' is-full' : '' ?>" style="width: <?= $pct ?>%;"></div></div>
            <?php if ($slots > 0): ?>
              <p class="tp-progress-note<?= $isFull ? ' is-full' : '' ?>"><?= $isFull ? 'Fully booked' : $slotsLeft . ' slot' . ($slotsLeft === 1 ? '' : 's') . ' left' ?></p>
            <?php endif; ?>
          </div>

          <a class="yr-btn tp-manage-btn" href="<?= htmlspecialchars(BASE_URL) ?>/dashboard/training_participants.php?program_id=<?= urlencode($p['id']) ?>">
            <svg width="14" height="14" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><circle cx="7" cy="6.5" r="2.6"/><path d="M2.3 16c0-2.7 2.1-4.7 4.7-4.7s4.7 2 4.7 4.7"/><circle cx="14.5" cy="7" r="1.9"/><path d="M12.6 11.9c1.9.4 3.2 1.9 3.2 4.1"/></svg>
            Manage participants
          </a>
        </div>
      </div>
    <?php endforeach; ?>
  </div>
<?php endif; ?>
</div><!-- /#live-region -->

<!-- Leaflet (OpenStreetMap) -- free, no API key -->
<link rel="stylesheet" href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css">
<script src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js"></script>

<!-- Add / Edit modal -->
<div class="yr-modal-backdrop <?= $showModal ? 'is-open' : '' ?>" id="tp-modal-backdrop">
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

      <!-- Daily time -->
      <div class="yr-form-row yr-form-grid">
        <label>Start time<input type="time" name="start_time" id="tp-start-time" value="<?= htmlspecialchars(substr((string) ($formValues['start_time'] ?? ''), 0, 5)) ?>"></label>
        <label>End time<input type="time" name="end_time" id="tp-end-time" value="<?= htmlspecialchars(substr((string) ($formValues['end_time'] ?? ''), 0, 5)) ?>"></label>
      </div>
      <p class="tp-dates-hint" id="tp-dates-hint" hidden></p>

      <!-- Venue name + map picker -->
      <div class="yr-form-row">
        <label>Location
          <input type="text" name="location" id="tp-location" placeholder="e.g. Libona Gymnasium" value="<?= htmlspecialchars((string) ($formValues['location'] ?? '')) ?>">
        </label>
      </div>
      <div class="yr-form-row" id="tp-map-row">
        <label>Pin the venue on the map</label>
        <div class="tp-map-search">
          <input type="text" id="tp-map-q" placeholder="Search a place, then adjust the pin…">
          <button type="button" class="yr-btn yr-btn-outline" id="tp-map-go">Search</button>
          <button type="button" class="yr-btn yr-btn-outline" id="tp-map-clear">Clear pin</button>
        </div>
        <div id="tp-map" class="tp-map" style="height:260px; min-height:220px; width:100%; border:1px solid #dcdfe6; border-radius:8px; isolation:isolate;"></div>
        <p class="tp-map-hint" id="tp-map-hint">Click the map or drag the pin to set the exact spot.</p>
        <input type="hidden" name="latitude" id="tp-lat" value="<?= htmlspecialchars((string) ($formValues['latitude'] ?? '')) ?>">
        <input type="hidden" name="longitude" id="tp-lng" value="<?= htmlspecialchars((string) ($formValues['longitude'] ?? '')) ?>">
      </div>

      <!-- Focus skill tags: multi-select dropdown built from the youth's skills.
           The checked options are joined with " | " into the hidden focus_skill
           field, so training_program_save.php receives one string as before. -->
      <div class="yr-form-row">
        <label for="tp-focus-btn">Focus skill tags</label>
        <div class="tp-multi" id="tp-focus-multi">
          <button type="button" class="tp-multi-btn" id="tp-focus-btn" aria-expanded="false" <?= $focusLocked ? 'disabled data-locked-text="Save the program first, then edit to pick focus skills"' : '' ?>>
            <span id="tp-focus-summary">Select focus skills…</span>
            <span class="tp-multi-caret" aria-hidden="true">▾</span>
          </button>
          <div class="tp-multi-panel" id="tp-focus-panel" hidden>
            <input type="text" class="tp-multi-search" id="tp-focus-search" placeholder="Search skills…" autocomplete="off">
            <?php if ($focusNote !== ''): ?><p class="tp-multi-note"><?= htmlspecialchars($focusNote) ?></p><?php endif; ?>
            
            <?php foreach ($focusOptions as $opt): ?>
              <label class="tp-multi-opt">
                <input type="checkbox" value="<?= htmlspecialchars($opt['label']) ?>" <?= in_array($opt['label'], $currentFocusList, true) ? 'checked' : '' ?>>
                <span><?= htmlspecialchars($opt['label']) ?><?php if (!empty($opt['count'])): ?> <small class="tp-multi-count">(<?= (int) $opt['count'] ?> youth)</small><?php endif; ?></span>
              </label>
            <?php endforeach; ?>
          </div>
        </div>
        <input type="hidden" name="focus_skill" id="tp-focus-value" value="<?= htmlspecialchars($currentFocus) ?>">
      </div>

      <div class="yr-modal-actions">
        <a class="yr-btn yr-btn-outline" href="<?= htmlspecialchars(BASE_URL) ?>/dashboard/training_programs.php<?= qs() ?>">Cancel</a>
        <button type="submit" class="yr-btn yr-btn-primary"><?= $editId !== '' ? 'Save changes' : 'Add program' ?></button>
      </div>
    </form>
  </div>
</div>

<script>
// FUNCTION SUMMARY (status -> date rules): changes the Add/Edit form depending
// on the chosen status. Active/Upcoming make start/end dates required; Inactive
// disables and clears all dates and times and shows an info message.
// Status -> date/time rules. Active/Upcoming need dates; Inactive means no
// schedule at all (dates, times and map pin are disabled and cleared).
// UX only -- training_program_save.php must enforce the same server-side.
(function () {
  var statusSelect = document.getElementById('tp-status-select');
  var startInput = document.getElementById('tp-start-date');
  var endInput = document.getElementById('tp-end-date');
  var startTime = document.getElementById('tp-start-time');
  var endTime = document.getElementById('tp-end-time');
  var hint = document.getElementById('tp-dates-hint');
  if (!statusSelect || !startInput || !endInput) { return; }

  // Applies the date/time rules for the currently selected status
  // (required flags, disabled/cleared fields, and the hint message).
  function syncDatesForStatus() {
    var status = statusSelect.value;
    var needsDates = status === 'Active' || status === 'Upcoming';
    var isInactive = status === 'Inactive';

    startInput.required = needsDates;
    endInput.required = needsDates;

    // For each date/time field: disable and clear it when the program is Inactive.
    [startInput, endInput, startTime, endTime].forEach(function (el) {
      if (!el) { return; }
      el.disabled = isInactive;
      if (isInactive) { el.value = ''; }
    });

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

<script>
// Start/end validation: end date can't be before the start date, and the
// daily end time must be later than the start time. Shows the browser's
// own error bubble on the offending field and blocks submit.
// UX only -- training_program_save.php must enforce the same rule.
(function () {
  var sd = document.getElementById('tp-start-date');
  var ed = document.getElementById('tp-end-date');
  var st = document.getElementById('tp-start-time');
  var et = document.getElementById('tp-end-time');
  if (!sd || !ed || !st || !et) { return; }

  function check() {
    ed.setCustomValidity('');
    et.setCustomValidity('');

    // Stops the end-date picker from offering days before the start date.
    ed.min = sd.value || '';

    if (sd.value && ed.value && ed.value < sd.value) {
      ed.setCustomValidity('End date cannot be earlier than the start date.');
    }
    if (st.value && et.value && et.value <= st.value) {
      et.setCustomValidity('End time must be later than the start time.');
    }
  }

  [sd, ed, st, et].forEach(function (el) {
    el.addEventListener('input', check);
    el.addEventListener('change', check);
  });

  // The modal can open without a reload, so re-check each time.
  var backdrop = document.getElementById('tp-modal-backdrop');
  if (backdrop) {
    backdrop.addEventListener('modal:opened', function () { setTimeout(check, 0); });
  }
  check();
})();
</script>

<script>
// Map picker (Leaflet + OpenStreetMap).
// Starts when the Add/Edit modal opens: on page load if PHP rendered it open
// (Edit), or when the "Add Program" button opens it in the browser.
(function () {
  var backdrop = document.getElementById('tp-modal-backdrop');
  var mapEl = document.getElementById('tp-map');
  var hint = document.getElementById('tp-map-hint');
  var latIn = document.getElementById('tp-lat');
  var lngIn = document.getElementById('tp-lng');
  var statusSelect = document.getElementById('tp-status-select');
  var row = document.getElementById('tp-map-row');
  if (!backdrop || !mapEl || !latIn || !lngIn) { return; }

  var LIBONA = [8.3269, 124.7458];
  var DEFAULT_HINT = 'Click the map or drag the pin to set the exact spot.';
  var map = null, marker = null;

  // Places (or moves) the pin, saves the coordinates into the hidden fields.
  function setPin(lat, lng) {
    latIn.value = lat.toFixed(6);
    lngIn.value = lng.toFixed(6);
    if (!map) { return; }
    if (!marker) {
      marker = L.marker([lat, lng], { draggable: true }).addTo(map);
      // When the pin is dropped after dragging, save its new position.
      marker.on('dragend', function () {
        var p = marker.getLatLng();
        setPin(p.lat, p.lng);
      });
    } else {
      marker.setLatLng([lat, lng]);
    }
    hint.textContent = 'Pin set: ' + lat.toFixed(5) + ', ' + lng.toFixed(5);
  }

  // Removes the pin and empties the hidden latitude/longitude fields.
  function clearPin() {
    if (marker && map) { map.removeLayer(marker); }
    marker = null;
    latIn.value = '';
    lngIn.value = '';
    hint.textContent = 'Pin cleared. Click the map to set a new one.';
  }

  function hasPinInInputs() {
    return latIn.value !== '' && lngIn.value !== '' &&
      !isNaN(parseFloat(latIn.value)) && !isNaN(parseFloat(lngIn.value));
  }

  // Points the map at whatever is in the hidden fields (the edited program's
  // pin, or Libona with no pin for a new program).
  function syncFromInputs() {
    if (marker) { map.removeLayer(marker); marker = null; }
    if (hasPinInInputs()) {
      var la = parseFloat(latIn.value), ln = parseFloat(lngIn.value);
      map.setView([la, ln], 17);
      setPin(la, ln);
    } else {
      map.setView(LIBONA, 13);
      hint.textContent = DEFAULT_HINT;
    }
  }

  // Looks up the typed place on OpenStreetMap (Nominatim, limited to the
  // Philippines / Libona, Bukidnon) and moves the map and pin to the first result.
  function search() {
    var q = document.getElementById('tp-map-q').value.trim();
    if (!q) { return; }
    hint.textContent = 'Searching…';
    fetch('https://nominatim.openstreetmap.org/search?format=json&limit=1&countrycodes=ph&q=' + encodeURIComponent(q + ' Libona Bukidnon'))
      .then(function (r) { return r.json(); })
      .then(function (res) {
        if (!res.length) { hint.textContent = 'No result. Click the map to place the pin manually.'; return; }
        var lat = parseFloat(res[0].lat), lng = parseFloat(res[0].lon);
        map.setView([lat, lng], 17);
        setPin(lat, lng);
      })
      .catch(function () { hint.textContent = 'Search unavailable. Click the map instead.'; });
  }

  // Creates the map the first time, then just re-syncs it on later openings.
  function init() {
    if (typeof L === 'undefined') {
      hint.textContent = 'Map could not load (check your internet connection). You can still save without a pin.';
      return;
    }
    if (!map) {
      map = L.map(mapEl);
      L.tileLayer('https://tile.openstreetmap.org/{z}/{x}/{y}.png', {
        maxZoom: 19,
        attribution: '&copy; OpenStreetMap contributors'
      }).addTo(map);
      // Clicking anywhere on the map drops the pin there.
      map.on('click', function (e) { setPin(e.latlng.lat, e.latlng.lng); });
      document.getElementById('tp-map-go').addEventListener('click', search);
      document.getElementById('tp-map-clear').addEventListener('click', clearPin);
      // Enter in the map search box searches instead of submitting the form.
      document.getElementById('tp-map-q').addEventListener('keydown', function (e) {
        if (e.key === 'Enter') { e.preventDefault(); search(); }
      });
    }
    syncFromInputs();
    // The modal was just revealed, so Leaflet must re-measure its size.
    setTimeout(function () { map.invalidateSize(); }, 250);
  }

  // Inactive programs have no schedule, so hide the map picker for them.
  function syncMapVisibility() {
    if (!statusSelect || !row) { return; }
    var inactive = statusSelect.value === 'Inactive';
    row.style.display = inactive ? 'none' : '';
    if (inactive) { clearPin(); }
    else if (map) { setTimeout(function () { map.invalidateSize(); }, 50); }
  }
  if (statusSelect) { statusSelect.addEventListener('change', syncMapVisibility); }
  syncMapVisibility();

  // Opened by the "Add Program" button (no page reload).
  backdrop.addEventListener('modal:opened', init);
  // Opened by PHP on page load (Edit, or a failed save).
  if (backdrop.classList.contains('is-open')) { init(); }
})();
</script>

<style>
  /* Focus skill multi-select. Move these into training_programs.css if you prefer. */
  .tp-focus-pill { margin: 0 .25rem .25rem 0; }
  .tp-multi { position: relative; }
  .tp-multi-btn {
    width: 100%; display: flex; align-items: center; justify-content: space-between; gap: .5rem;
    padding: .55rem .7rem; font: inherit; text-align: left; cursor: pointer;
    background: #fff; color: inherit; border: 1px solid #dcdfe6; border-radius: 8px;
  }
  .tp-multi-btn:disabled { cursor: not-allowed; opacity: .65; }
  .tp-multi-btn:focus-visible { outline: 2px solid #2f6bd6; outline-offset: 1px; }
  .tp-multi-btn.is-empty #tp-focus-summary { opacity: .6; }
  .tp-multi-panel {
    margin-top: .35rem; max-height: 220px; overflow-y: auto;
    border: 1px solid #dcdfe6; border-radius: 8px; background: #fff; padding: .25rem;
  }
  .tp-multi-opt {
    display: flex; align-items: center; gap: .55rem; padding: .4rem .5rem;
    border-radius: 6px; cursor: pointer; font-size: .9rem;
  }
  .tp-multi-opt:hover { background: #f3f5f9; }
  .tp-multi-opt input { width: auto; margin: 0; }
  .tp-multi-search { width: 100%; box-sizing: border-box; margin: .15rem 0 .3rem; padding: .4rem .55rem; font: inherit; font-size: .85rem; border: 1px solid #dcdfe6; border-radius: 6px; }
  .tp-multi-panel { max-height: 260px; }
  .tp-multi-note { margin: .25rem .5rem .4rem; font-size: .78rem; opacity: .7; }
  .tp-multi-count { opacity: .6; }
</style>

<script>
// Focus skill multi-select: toggles the checkbox panel and keeps the hidden
// focus_skill field in sync ("Food & Baking | Sewing & Garments").
// training_program_save.php just receives that one string.
(function () {
  var SEP = ' | ';
  var btn = document.getElementById('tp-focus-btn');
  var panel = document.getElementById('tp-focus-panel');
  var hidden = document.getElementById('tp-focus-value');
  var summary = document.getElementById('tp-focus-summary');
  var backdrop = document.getElementById('tp-modal-backdrop');
  if (!btn || !panel || !hidden || !summary) { return; }
  var boxes = Array.prototype.slice.call(panel.querySelectorAll('input[type="checkbox"]'));

  function setSummary(list) {
    btn.classList.toggle('is-empty', list.length === 0);
    if (list.length === 0) { summary.textContent = btn.getAttribute('data-locked-text') || 'Select focus skills…'; }
    else if (list.length <= 2) { summary.textContent = list.join(', '); }
    else { summary.textContent = list.length + ' skills selected'; }
  }

  // User ticked/unticked a box: rebuild the hidden value.
  function onChange() {
    var list = boxes.filter(function (b) { return b.checked; }).map(function (b) { return b.value; });
    hidden.value = list.join(SEP);
    setSummary(list);
  }

  // Page load / modal reopened: tick the boxes to match the hidden value.
  function syncFromHidden() {
    var list = hidden.value.split('|').map(function (s) { return s.trim(); }).filter(Boolean);
    boxes.forEach(function (b) { b.checked = list.indexOf(b.value) !== -1; });
    setSummary(list);
  }

  function setOpen(open) {
    panel.hidden = !open;
    btn.setAttribute('aria-expanded', open ? 'true' : 'false');
  }

  // Search box: hides the skills that don't contain the typed text.
  var search = document.getElementById('tp-focus-search');
  if (search) {
    search.addEventListener('input', function () {
      var q = search.value.trim().toLowerCase();
      panel.querySelectorAll('.tp-multi-opt').forEach(function (opt) {
        opt.style.display = q === '' || opt.textContent.toLowerCase().indexOf(q) !== -1 ? '' : 'none';
      });
    });
  }

  btn.addEventListener('click', function () { setOpen(panel.hidden); });
  boxes.forEach(function (b) { b.addEventListener('change', onChange); });
  document.addEventListener('click', function (e) {
    if (!panel.hidden && !document.getElementById('tp-focus-multi').contains(e.target)) { setOpen(false); }
  });
  document.addEventListener('keydown', function (e) {
    if (e.key === 'Escape' && !panel.hidden) { setOpen(false); }
  });
  if (backdrop) {
    backdrop.addEventListener('modal:opened', function () { setOpen(false); syncFromHidden(); });
  }
  syncFromHidden();
})();
</script>

<script src="<?= htmlspecialchars(BASE_URL) ?>/assets/js/modal_actions.js"></script>

<?php live_refresh_script(['training_programs', 'training_enrollments'], '#live-region', 'swap'); ?>

</body>
</html>