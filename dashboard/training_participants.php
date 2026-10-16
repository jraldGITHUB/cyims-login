<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/app.php';
require_once __DIR__ . '/../includes/session_guard.php';
require_once __DIR__ . '/../includes/supabase_client.php';
require_once __DIR__ . '/dashboard_layout.php';

// View-only for Head, same convention as youth_records.php and
// training_programs.php -- adding/removing/changing status is Focal
// Person work.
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

// Certification-eligible participants -- deliberately ONLY status
// 'completed', not 'ongoing' or 'dropped' (or any unrecognized status,
// which would otherwise render as the catch-all gray pill). A
// certification represents actually finishing the program; someone
// still in progress or who dropped out hasn't earned one for THIS
// program. Used both to gate the "Add a certification" panel itself and
// to populate its Youth picker below.
$completedEnrollments = array_values(array_filter(
    $enrollments,
    static fn(array $e): bool => $e['status'] === 'completed'
));

$enrolledYouthIds = array_column($enrollments, 'youth_id');

// "Already joined" = currently ongoing or completed -- NOT dropped.
// A dropped participant is deliberately still eligible to appear as a
// candidate again below (Recommended Participants / All Youth), since
// dropping out isn't a permanent disqualification -- circumstances
// change and staff may want to re-enroll them later. $enrolledYouthIds
// above (all statuses, dropped included) is kept as-is for the
// certifications lookup right below -- a dropped participant may still
// have genuinely earned a certification before dropping, that shouldn't
// disappear.
$joinedYouthIds = array_column(
    array_filter($enrollments, static fn(array $e): bool => $e['status'] !== 'dropped'),
    'youth_id'
);

// Certifications for this program's participants only -- scoped here
// rather than fetched for every youth in the system, since this page
// is specifically about managing THIS program's people. Skipped
// entirely if no one's enrolled yet (an empty "in.()" filter is
// malformed against PostgREST).
$certsByYouth = [];
if (!empty($enrolledYouthIds)) {
    $idList = implode(',', array_map('urlencode', $enrolledYouthIds));
    $certsResult = supabase_select(
        $accessToken, 'youth_certifications',
        'select=id,youth_id,certification_name,issued_by,date_earned&youth_id=in.(' . $idList . ')&order=date_earned.desc.nullslast'
    );
    if ($certsResult['ok']) {
        foreach ($certsResult['rows'] as $cert) {
            $certsByYouth[$cert['youth_id']][] = $cert;
        }
    } elseif ($connectionError === null) {
        $connectionError = $certsResult['error'];
    }
}

$allYouthResult = supabase_select($accessToken, 'youth_records', 'select=id,full_name,barangay,category,skills&order=full_name.asc');
$allYouth = $allYouthResult['rows'];
if (!$allYouthResult['ok'] && $connectionError === null) {
    $connectionError = $allYouthResult['error'];
}
$youthById = [];
foreach ($allYouth as $y) {
    $youthById[$y['id']] = $y;
}

// ---- Recommended participants for THIS program ----
// Pulled from recommendation_log -- the persisted audit trail every
// "Analyze Recommended Programs" run writes to (see youth_recommend.php)
// -- NOT from PHP session data. This is deliberate: it means this table
// is populated correctly whether staff arrived here by clicking "Enroll"
// on the Recommendations page, or navigated here directly without ever
// touching that page in this session. recommendation_log stores the
// program by NAME, not id (see sql/certifications_and_training_history.sql),
// so this is scoped the same way.
//
// A youth can appear multiple times here across different analysis runs
// -- collapse to their single BEST match_percent seen, same "best result
// wins" idea youth_dashboard.php already uses for its own read of this
// same table.
$recLogResult = supabase_select(
    $accessToken, 'recommendation_log',
    'select=youth_id,match_percent&program_name=eq.' . urlencode($program['name'])
);
if (!$recLogResult['ok'] && $connectionError === null) {
    $connectionError = $recLogResult['error'];
}
$bestMatchByYouth = [];
foreach ($recLogResult['rows'] ?? [] as $row) {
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
// see $joinedYouthIds above -- so staff can re-enroll them if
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

// New enrollments are allowed while a program is Active or Upcoming --
// recruiting people ahead of a program's start date is normal.
// training_participant_save.php enforces the same rule server-side
// (the real boundary, since youth_recommend.php's "Enroll" button also
// posts there) -- this is just what the UI shows so a focal person
// sees why before they even click, instead of clicking Enroll and only
// then getting bounced back with an error.
$programCanEnroll = in_array($program['status'] ?? '', ['Active', 'Upcoming'], true);

$activeNav = 'training_programs';
dashboard_header('training_programs', 'Manage Participants', $program['name'], ['/dashboard/training_programs.css', '/dashboard/training_participants.css']);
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

<div class="panel yr-table-panel" style="margin-bottom:1.5rem;">
  <p class="panel-title"><?= htmlspecialchars($program['name']) ?> &mdash; <?= count($enrollments) ?> / <?= (int) $program['slots'] ?> enrolled</p>

  <?php if (empty($enrollments)): ?>
    <div class="empty-state"><p>No one is enrolled in this program yet. Add a participant below.</p></div>
  <?php else: ?>
    <div class="yr-table-scroll">
      <table class="yr-table">
        <thead>
          <tr>
            <th>Full Name</th>
            <th>Barangay</th>
            <th>Classification</th>
            <th>Status</th>
            <th>Certifications</th>
            <?php if ($isFocal): ?><th></th><?php endif; ?>
          </tr>
        </thead>
        <tbody>
          <?php foreach ($enrollments as $e): ?>
            <?php $y = $youthById[$e['youth_id']] ?? null; ?>
            <tr>
              <td><span class="yr-name"><?= htmlspecialchars($y['full_name'] ?? '(deleted youth record)') ?></span></td>
              <td><?= htmlspecialchars($y['barangay'] ?? '—') ?></td>
              <td><?php if ($y): ?><span class="pill <?= $y['category'] === 'ISY' ? 'green' : 'gold' ?>"><?= htmlspecialchars($y['category']) ?></span><?php else: ?>—<?php endif; ?></td>
              <td>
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
              <td>
                <?php $youthCerts = $certsByYouth[$e['youth_id']] ?? []; ?>
                <?php if (empty($youthCerts)): ?>
                  <span class="yr-dash">—</span>
                <?php else: ?>
                  <div class="tpp-cert-list">
                    <?php foreach ($youthCerts as $cert): ?>
                      <span class="tpp-cert-chip">
                        <?= htmlspecialchars($cert['certification_name']) ?>
                        <?php if ($isFocal): ?>
                          <form method="post" action="<?= htmlspecialchars(BASE_URL) ?>/dashboard/certification_delete.php" onsubmit="return confirm('Remove this certification?');" style="display:inline;">
                            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
                            <input type="hidden" name="certification_id" value="<?= htmlspecialchars($cert['id']) ?>">
                            <input type="hidden" name="redirect_to" value="<?= htmlspecialchars($_SERVER['REQUEST_URI']) ?>">
                            <button type="submit" class="tpp-cert-remove" title="Remove certification" aria-label="Remove certification">&times;</button>
                          </form>
                        <?php endif; ?>
                      </span>
                    <?php endforeach; ?>
                  </div>
                <?php endif; ?>
              </td>
              <?php if ($isFocal): ?>
              <td class="yr-actions">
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

<?php if ($isFocal && $program['status'] === 'Completed' && !empty($completedEnrollments)): ?>
<div class="panel" style="margin-bottom:1.5rem;">
  <p class="panel-title">Add a certification</p>
  <p class="panel-sub">Log a certification earned by one of this program's participants. Defaults to this program's own name, since that's usually the qualification completing it actually earns -- edit it if the certification is called something else.</p>

  <form method="post" action="<?= htmlspecialchars(BASE_URL) ?>/dashboard/certification_save.php" class="yr-form">
    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
    <input type="hidden" name="redirect_to" value="<?= htmlspecialchars($_SERVER['REQUEST_URI']) ?>">

    <div class="yr-form-row yr-form-grid">
      <label>Youth
        <select name="youth_id" required>
          <option value="">Select…</option>
          <?php foreach ($completedEnrollments as $e): ?>
            <?php $y = $youthById[$e['youth_id']] ?? null; ?>
            <?php if ($y): ?>
              <option value="<?= htmlspecialchars($e['youth_id']) ?>"><?= htmlspecialchars($y['full_name']) ?></option>
            <?php endif; ?>
          <?php endforeach; ?>
        </select>
      </label>
      <label>Certification name
        <input type="text" name="certification_name" required value="<?= htmlspecialchars($program['name']) ?>">
      </label>
    </div>

    <div class="yr-form-row yr-form-grid">
      <label>Issued by <span style="font-weight:400; color:var(--ink-500);">(optional)</span>
        <input type="text" name="issued_by" placeholder="e.g. TESDA">
      </label>
      <label>Date earned <span style="font-weight:400; color:var(--ink-500);">(optional)</span>
        <input type="date" name="date_earned">
      </label>
    </div>

    <button type="submit" class="yr-btn yr-btn-primary">Add certification</button>
  </form>
</div>
<?php endif; ?>

<?php if ($isFocal): ?>

<?php if (!$programCanEnroll): ?>
  <div class="panel" style="border-color:#f3dfa8; background:#fff9e0; margin-bottom:1.5rem;">
    <p style="margin:0; font-size:0.85rem; color:#8a6d00;">
      This program's status is <strong><?= htmlspecialchars($program['status']) ?></strong>. New participants can only be enrolled while a program is Active or Upcoming -- change its status on the Training Programs page first if it should be accepting participants.
    </p>
  </div>
<?php endif; ?>

<!-- ===== RECOMMENDED PARTICIPANTS (from recommendation_log, shown first) ===== -->
<div class="panel tpp-recommended-panel" style="margin-bottom:1.5rem;">
  <p class="panel-title">
    <svg class="tpp-panel-icon" width="15" height="15" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M10 2l1.4 4.2L16 8l-4.6 1.8L10 14l-1.4-4.2L4 8l4.6-1.8z"/></svg>
    Recommended Participants
  </p>
  <p class="panel-sub">AI-matched candidates for this program from your latest analyses, not yet enrolled.</p>

  <?php if (empty($recommendedYouth)): ?>
    <p style="font-size:0.85rem; color:var(--ink-500);">No AI-recommended candidates for this program yet. Run <strong>Analyze Recommended Programs</strong> on the Recommendations page to find good-fit candidates.</p>
  <?php else: ?>
    <div class="yr-table-scroll">
      <table class="yr-table">
        <thead><tr><th>Full Name</th><th>Barangay</th><th>Classification</th><th>Skills</th><th class="tpp-match-col">Match</th><th></th></tr></thead>
        <tbody>
          <?php foreach ($recommendedYouth as $y): ?>
            <tr>
              <td><span class="yr-name"><?= htmlspecialchars($y['full_name']) ?></span></td>
              <td><?= htmlspecialchars($y['barangay'] ?? '—') ?></td>
              <td><span class="pill <?= $y['category'] === 'ISY' ? 'green' : 'gold' ?>"><?= htmlspecialchars($y['category']) ?></span></td>
              <td class="yr-skills"><?= htmlspecialchars($y['skills'] !== null && $y['skills'] !== '' ? $y['skills'] : '—') ?></td>
              <td class="tpp-match-col"><span class="tpp-match-badge"><?= (int) $y['match_percent'] ?>%</span></td>
              <td>
                <form method="post" action="<?= htmlspecialchars(BASE_URL) ?>/dashboard/training_participant_save.php">
                  <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
                  <input type="hidden" name="program_id" value="<?= htmlspecialchars($programId) ?>">
                  <input type="hidden" name="youth_id" value="<?= htmlspecialchars($y['id']) ?>">
                  <input type="hidden" name="status" value="ongoing">
                  <?php if ($programCanEnroll): ?>
                    <button type="submit" class="tpp-enroll-btn">+ Enroll</button>
                  <?php else: ?>
                    <span class="tpp-enroll-tip" data-tooltip="Program is not Active or Upcoming">
                      <button type="submit" class="tpp-enroll-btn" disabled>+ Enroll</button>
                    </span>
                  <?php endif; ?>
                </form>
              </td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  <?php endif; ?>
</div>

<!-- ===== ALL YOUTH (everyone else -- excludes anyone already shown above) ===== -->
<div class="panel">
  <p class="panel-title">All Youth</p>
  <p class="panel-sub">Everyone else not already enrolled or recommended above.</p>

  <form method="get" style="margin-bottom:1rem; display:flex; gap:0.5rem;">
    <input type="hidden" name="program_id" value="<?= htmlspecialchars($programId) ?>">
    <input type="text" name="search" value="<?= htmlspecialchars($search) ?>" placeholder="Search by name…" class="yr-search" style="flex:1;">
    <button type="submit" class="yr-btn yr-btn-outline">Search</button>
  </form>

  <?php if (empty($availableYouth)): ?>
    <p style="font-size:0.85rem; color:var(--ink-500);"><?= empty($allYouth) ? 'No youth records exist yet.' : 'No matching youth found (or everyone matching your search is already enrolled or recommended above).' ?></p>
  <?php else: ?>
    <div class="yr-table-scroll">
      <table class="yr-table">
        <thead><tr><th>Full Name</th><th>Barangay</th><th>Classification</th><th>Skills</th><th></th></tr></thead>
        <tbody>
          <?php foreach (array_slice($availableYouth, 0, 50) as $y): ?>
            <tr>
              <td><span class="yr-name"><?= htmlspecialchars($y['full_name']) ?></span></td>
              <td><?= htmlspecialchars($y['barangay'] ?? '—') ?></td>
              <td><span class="pill <?= $y['category'] === 'ISY' ? 'green' : 'gold' ?>"><?= htmlspecialchars($y['category']) ?></span></td>
              <td class="yr-skills"><?= htmlspecialchars($y['skills'] !== null && $y['skills'] !== '' ? $y['skills'] : '—') ?></td>
              <td>
                <form method="post" action="<?= htmlspecialchars(BASE_URL) ?>/dashboard/training_participant_save.php">
                  <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
                  <input type="hidden" name="program_id" value="<?= htmlspecialchars($programId) ?>">
                  <input type="hidden" name="youth_id" value="<?= htmlspecialchars($y['id']) ?>">
                  <input type="hidden" name="status" value="ongoing">
                  <?php if ($programCanEnroll): ?>
                    <button type="submit" class="tpp-enroll-btn">+ Enroll</button>
                  <?php else: ?>
                    <span class="tpp-enroll-tip" data-tooltip="Program is not Active or Upcoming">
                      <button type="submit" class="tpp-enroll-btn" disabled>+ Enroll</button>
                    </span>
                  <?php endif; ?>
                </form>
              </td>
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
<?php endif; ?>

<?php dashboard_footer(); ?>
</body>
</html>