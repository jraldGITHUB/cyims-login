<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/app.php';
require_once __DIR__ . '/../includes/session_guard.php';
require_once __DIR__ . '/../includes/supabase_client.php';
require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/../includes/live_refresh.php';
require_once __DIR__ . '/dashboard_layout.php';

require_role(['focal_person', 'head']);

// Fixed list of Libona barangays -- used to populate the Add/Edit
// Barangay dropdown so entries are always spelled/spaced consistently.
// (The filter dropdown above the table stays dynamic -- it only lists
// barangays that already have records, which is a different purpose.)
const LIBONA_BARANGAYS = [
    'Capihan',
    'Crossing',
    'Gango',
    'Kiliog',
    'Kinawe',
    'Laturan',
    'Maambong',
    'Nangka',
    'Palabucan',
    'Poblacion',
    'Pongol',
    'San Jose',
    'Santa Fe',
    'Sil-ipon',
];

// Every column the table / edit form needs. Only fetched for the 10 youth on the
// current page (or the one being edited), never for the whole table.
const YR_FULL_COLUMNS = 'id,full_name,sex,age,barangay,address,religion,civil_status,date_of_birth,father_name,mother_name,siblings,school_last_attended,skills,work_experience,membership_orgs,category,employment_status,mobile_number,created_at';

// Best-effort last name for alphabetical sorting -- takes the final
// whitespace-separated token of a full name, e.g. "Magnus A Clarsen"
// -> "Clarsen", "Hans Nieman" -> "Nieman". Names are free-text (no
// separate first/last columns), so this is a pragmatic approximation
// rather than a guaranteed-correct name parser.
if (!function_exists('yr_last_name')) {
    function yr_last_name(string $fullName): string
    {
        $parts = preg_split('/\s+/', trim($fullName));
        if ($parts === false || empty($parts)) {
            return $fullName;
        }
        return (string) end($parts);
    }
}

// DUPLICATE CHECK helper: turns a name into a comparable form (lowercase,
// punctuation removed, repeated spaces collapsed) so "Juan  Dela-Cruz" and
// "juan dela cruz" count as the same name. The JavaScript in the Add/Edit
// modal below uses the exact same rule.
if (!function_exists('yr_normalize_name')) {
    function yr_normalize_name(string $name): string
    {
        $name = mb_strtolower($name);
        $name = (string) preg_replace('/[^\p{L}\p{N}\s]/u', '', $name);
        $name = (string) preg_replace('/\s+/u', ' ', $name);
        return trim($name);
    }
}

// DUPLICATE CHECK helper: keeps only the digits of a mobile number so
// "0917-123-4567" and "09171234567" compare as equal.
if (!function_exists('yr_normalize_mobile')) {
    function yr_normalize_mobile(string $mobile): string
    {
        return (string) preg_replace('/\D+/', '', $mobile);
    }
}

$accessToken = $_SESSION['user']['access_token'] ?? '';
$userName = $_SESSION['user']['name'] ?? 'Staff';
$userRole = $_SESSION['user']['role'] ?? 'focal_person';
$isHead = $userRole === 'head';
$isFocal = !$isHead;

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
$csrfToken = $_SESSION['csrf_token'];

$flashError = $_SESSION['flash_error'] ?? null;
$flashSuccess = $_SESSION['flash_success'] ?? null;
unset($_SESSION['flash_error'], $_SESSION['flash_success']);

// Repopulated after a failed add/edit so the person doesn't retype everything.
$oldInput = $_SESSION['old_youth_input'] ?? null;
unset($_SESSION['old_youth_input']);

$importSkipped = $_SESSION['import_skipped'] ?? null;
unset($_SESSION['import_skipped']);

// ---- Filters, all in the URL so they're bookmarkable/shareable ----
$search = trim((string) ($_GET['search'] ?? ''));
$filterBarangay = trim((string) ($_GET['barangay'] ?? ''));
$filterCategory = trim((string) ($_GET['category'] ?? ''));
$filterEmployment = trim((string) ($_GET['employment_status'] ?? ''));
$filterDup = (string) ($_GET['duplicates'] ?? '') === '1';   // "Possible duplicates only"
$page = max(1, (int) ($_GET['page'] ?? 1));
$perPage = 10;

// True when ANY filter is on (used for the Clear button, the empty-state
// message, and keeping filters when opening the Add/Import modals).
$hasActiveFilter = $search !== '' || $filterBarangay !== '' || $filterCategory !== '' || $filterEmployment !== '' || $filterDup;

// ---- Load a LIGHT list of every record once ----
// Loading every column of 1,000+ records in one request made Supabase cancel
// the query ("statement timeout"). So this only reads the few SHORT columns that
// the filters, duplicate check, display IDs and name sorting need, in chunks of
// 500 rows. The full details (address, parents, skills...) are then fetched for
// just the 10 youth shown on the current page (see $pageRecords below).
const YR_INDEX_CHUNK = 200;

// ---- AUTO-ARCHIVE ----
// Moves every youth who has reached 30 into the youth_archive table (see
// youth_archive.sql). Runs before the list is loaded, so archived youth never
// show up below. Failures are ignored on purpose -- the page still works.
$archiveRun = supabase_rpc($accessToken, 'archive_aged_out_youth');
$autoArchived = ($archiveRun['ok'] && is_numeric($archiveRun['data'])) ? (int) $archiveRun['data'] : 0;

$connectionError = null;
$allRecords = [];
// Keyset paging (id > last id, ordered by the primary key) instead of OFFSET: every
// request is a cheap index range scan, no sorting and no re-reading earlier rows,
// so it stays fast however many records there are.
$yrLastId = null;
for ($yrRound = 0; $yrRound < 5000; $yrRound++) {
    $yrQuery = 'select=id,full_name,barangay,address,category,employment_status,date_of_birth,mobile_number,created_at'
        . '&order=id.asc&limit=' . YR_INDEX_CHUNK;
    if ($yrLastId !== null) {
        $yrQuery .= '&id=gt.' . urlencode((string) $yrLastId);
    }
    $chunkResult = supabase_select($accessToken, 'youth_records', $yrQuery);
    if (!($chunkResult['ok'] ?? false)) {
        $connectionError = $chunkResult['error'] ?? 'Could not load the youth list.';
        break;
    }
    $chunkRows = $chunkResult['rows'] ?? [];
    if (empty($chunkRows)) {
        break;
    }
    $allRecords = array_merge($allRecords, $chunkRows);
    $yrLastId = (string) end($chunkRows)['id'];
    if (count($chunkRows) < YR_INDEX_CHUNK) {
        break;
    }
}
// Creation order (oldest first) is what the Youth IDs are numbered by.
usort($allRecords, static function (array $a, array $b): int {
    $byTime = strcmp((string) ($a['created_at'] ?? ''), (string) ($b['created_at'] ?? ''));
    return $byTime !== 0 ? $byTime : strcmp((string) $a['id'], (string) $b['id']);
});

// Friendly display ID, stable across the full (unfiltered) creation order.
foreach ($allRecords as $i => &$row) {
    $year = !empty($row['created_at']) ? date('Y', (int) strtotime((string) $row['created_at'])) : date('Y');
    $row['display_id'] = 'YTH-' . $year . '-' . str_pad((string) ($i + 1), 3, '0', STR_PAD_LEFT);
}
unset($row);

// ---- DUPLICATE DETECTION (across ALL records, before any filtering) ----
// A record is flagged as a "possible duplicate" when another record has:
//   1. the same name AND the same date of birth, or
//   2. the same mobile number, or
//   3. the same name AND the same barangay, when neither has a date of birth.
// It only FLAGS them -- nothing is deleted or blocked. Staff decide.
$dupByNameDob = [];
$dupByMobile = [];
$dupByNameBrgy = [];
foreach ($allRecords as $r) {
    $rid = (string) $r['id'];
    $nm = yr_normalize_name((string) ($r['full_name'] ?? ''));
    $dob = trim((string) ($r['date_of_birth'] ?? ''));
    $mob = yr_normalize_mobile((string) ($r['mobile_number'] ?? ''));
    $brg = mb_strtolower(trim((string) ($r['barangay'] ?? '')));
    if ($nm !== '' && $dob !== '') {
        $dupByNameDob[$nm . '|' . $dob][] = $rid;
    }
    if ($mob !== '') {
        $dupByMobile[$mob][] = $rid;
    }
    if ($nm !== '' && $dob === '' && $brg !== '') {
        $dupByNameBrgy[$nm . '|' . $brg][] = $rid;
    }
}

$displayIdById = [];
foreach ($allRecords as $r) {
    $displayIdById[(string) $r['id']] = (string) $r['display_id'];
}

// $dupInfo[recordId] = ['reasons' => [text => true], 'with' => [displayId => true]]
$dupInfo = [];
$markDuplicateGroups = static function (array $groups, string $reason) use (&$dupInfo, $displayIdById): void {
    // Any group holding 2+ records is a set of duplicates of each other.
    foreach ($groups as $ids) {
        if (count($ids) < 2) {
            continue;
        }
        foreach ($ids as $id) {
            foreach ($ids as $other) {
                if ($other === $id) {
                    continue;
                }
                $dupInfo[$id]['reasons'][$reason] = true;
                $dupInfo[$id]['with'][$displayIdById[$other] ?? $other] = true;
            }
        }
    }
};
$markDuplicateGroups($dupByNameDob, 'same name and date of birth');
$markDuplicateGroups($dupByMobile, 'same mobile number');
$markDuplicateGroups($dupByNameBrgy, 'same name and barangay');
$dupCount = count($dupInfo);

$barangayOptions = array_values(array_unique(array_filter(array_map(
    static fn(array $r): string => (string) ($r['barangay'] ?? ''),
    $allRecords
))));
sort($barangayOptions);

// ---- Filter + search in PHP ----
$filtered = array_values(array_filter($allRecords, static function (array $r) use ($search, $filterBarangay, $filterCategory, $filterEmployment, $filterDup, $dupInfo): bool {
    if ($filterDup && !isset($dupInfo[(string) $r['id']])) {
        return false;
    }
    if ($search !== '') {
        // Live search matches the NAME or the Youth ID (not address/barangay),
        // so typing "r" only lists youth with an "r" in their name.
        $haystack = mb_strtolower(($r['full_name'] ?? '') . ' ' . ($r['display_id'] ?? ''));
        if (mb_strpos($haystack, mb_strtolower($search)) === false) {
            return false;
        }
    }
    if ($filterBarangay !== '' && ($r['barangay'] ?? '') !== $filterBarangay) {
        return false;
    }
    if ($filterCategory !== '') {
        // A blank value counts as "Not set", so those records can be filtered too.
        $catCheck = trim((string) ($r['category'] ?? ''));
        if ($catCheck === '') {
            $catCheck = 'Not set';
        }
        if ($catCheck !== $filterCategory) {
            return false;
        }
    }
    if ($filterEmployment !== '') {
        // A blank value counts as "Not set", so those records can be filtered too.
        $empValue = trim((string) ($r['employment_status'] ?? ''));
        if ($empValue === '') {
            $empValue = 'Not set';
        }
        if ($empValue !== $filterEmployment) {
            return false;
        }
    }
    return true;
}));

// Alphabetical by last name (A-Z). Ties (same last name) fall back to
// full name so ordering stays stable and deterministic.
usort($filtered, static function (array $a, array $b): int {
    $lastNameCmp = strcasecmp(
        yr_last_name((string) ($a['full_name'] ?? '')),
        yr_last_name((string) ($b['full_name'] ?? ''))
    );
    if ($lastNameCmp !== 0) {
        return $lastNameCmp;
    }
    return strcasecmp((string) ($a['full_name'] ?? ''), (string) ($b['full_name'] ?? ''));
});

$totalFound = count($filtered);
$totalPages = max(1, (int) ceil($totalFound / $perPage));
$page = min($page, $totalPages);
$pageRecordsLight = array_slice($filtered, ($page - 1) * $perPage, $perPage);

// Full details for ONLY the youth on this page (max 10 rows).
$pageRecords = $pageRecordsLight;
if (!empty($pageRecordsLight)) {
    $pageIdList = implode(',', array_map(static fn(array $r): string => urlencode((string) $r['id']), $pageRecordsLight));
    $fullResult = supabase_select($accessToken, 'youth_records', 'select=' . YR_FULL_COLUMNS . '&id=in.(' . $pageIdList . ')');
    if ($fullResult['ok'] ?? false) {
        $fullById = [];
        foreach ($fullResult['rows'] ?? [] as $fullRow) {
            $fullById[(string) $fullRow['id']] = $fullRow;
        }
        $pageRecords = [];
        foreach ($pageRecordsLight as $lightRow) {
            $fullRow = $fullById[(string) $lightRow['id']] ?? $lightRow;
            $fullRow['display_id'] = $lightRow['display_id'];
            $pageRecords[] = $fullRow;
        }
    } elseif ($connectionError === null) {
        $connectionError = $fullResult['error'] ?? 'Could not load the details for this page.';
    }
}

// Training program enrollment, scoped to only the youth shown on THIS
// page (not the whole dataset) -- same "only fetch what's actually
// displayed" pattern training_participants.php uses for certifications.
// This is the piece connecting Youth Records to the enrollment system
// built in training_participants.php: seeing at a glance which
// program(s) someone is in, without leaving this page.
$pageYouthIds = array_column($pageRecords, 'id');
$programsByYouth = [];
if (!empty($pageYouthIds)) {
    $idList = implode(',', array_map('urlencode', $pageYouthIds));
    $enrollResult = supabase_select(
        $accessToken, 'training_enrollments',
        'select=youth_id,status,program_id&youth_id=in.(' . $idList . ')'
    );
    if ($enrollResult['ok'] && !empty($enrollResult['rows'])) {
        $programNamesResult = supabase_select($accessToken, 'training_programs', 'select=id,name');
        $programNameById = array_column($programNamesResult['rows'] ?? [], 'name', 'id');
        foreach ($enrollResult['rows'] as $en) {
            $programsByYouth[$en['youth_id']][] = [
                'name' => $programNameById[$en['program_id']] ?? '(deleted program)',
                'status' => $en['status'],
            ];
        }
    }
}

// ---- Add/edit modal state ----
$editId = (string) ($_GET['edit'] ?? '');
$editRecord = null;
if ($editId !== '') {
    // Only this one record's full details are needed (the list above is light).
    $editLookup = supabase_select_one($accessToken, 'youth_records', $editId, YR_FULL_COLUMNS);
    if (($editLookup['ok'] ?? false) && is_array($editLookup['row'] ?? null)) {
        $editRecord = $editLookup['row'];
    }
}
$showModal = $isFocal && (!empty($_GET['add']) || $editRecord !== null || $oldInput !== null);
$showImportModal = $isFocal && !empty($_GET['import']);
$modalTitle = $editId !== '' ? 'Edit youth record' : 'Add youth record';

// Values to prefill the form with: failed-submit input takes priority,
// then an existing record being edited, then blank defaults.
$formValues = $oldInput ?? $editRecord ?? [
    'full_name' => '', 'sex' => '', 'age' => '', 'barangay' => '', 'address' => '',
    'religion' => '', 'civil_status' => '', 'date_of_birth' => '',
    'father_name' => '', 'mother_name' => '', 'siblings' => '',
    'school_last_attended' => '', 'skills' => '', 'work_experience' => '', 'membership_orgs' => '',
    'category' => 'Not set', 'employment_status' => 'Not set', 'mobile_number' => '',
];

// Minimal record list for the live duplicate warning in the Add/Edit modal.
// Built for the Focal Person on every load, because the Add modal now opens
// in the browser without reloading the page.
$dupCheckData = [];
if ($isFocal) {
    foreach ($allRecords as $r) {
        $dupCheckData[] = [
            'id' => (string) $r['id'],
            'display_id' => (string) $r['display_id'],
            'name' => (string) ($r['full_name'] ?? ''),
            'n' => yr_normalize_name((string) ($r['full_name'] ?? '')),
            'dob' => trim((string) ($r['date_of_birth'] ?? '')),
            'mob' => yr_normalize_mobile((string) ($r['mobile_number'] ?? '')),
            'brg' => mb_strtolower(trim((string) ($r['barangay'] ?? ''))),
        ];
    }
}

function qs(array $overrides = []): string
{
    $params = array_merge($_GET, $overrides);
    unset($params['add'], $params['edit'], $params['import']);
    $params = array_filter($params, static fn($v) => $v !== '' && $v !== null);
    return htmlspecialchars('?' . http_build_query($params));
}

$activeNav = 'youth_records';
$recordsSubtitle = (int) $totalFound . ' record' . ($totalFound === 1 ? '' : 's') . ' found';
dashboard_header('youth_records', 'Youth Records', $recordsSubtitle, ['/assets/css/youth_records.css']);
?>

      <?php if ($connectionError): ?>
        <div class="panel" style="border-color:#f3c6c6; background:#fbe9eb; margin-bottom:1.5rem;">
          <p style="margin:0; font-size:0.85rem; color:#a90f21;">
            <strong>Showing partial or empty data.</strong>
            Couldn't reach Supabase: <?= htmlspecialchars($connectionError) ?>.
          </p>
        </div>
      <?php endif; ?>

      <?php if ($flashSuccess): ?>
        <div class="panel" style="border-color:#bfe0c8; background:#eaf3ec; margin-bottom:1.5rem;">
          <p style="margin:0; font-size:0.85rem; color:#2f6b46;"><?= htmlspecialchars($flashSuccess) ?></p>
        </div>
      <?php endif; ?>

      <?php if ($autoArchived > 0): ?>
        <div class="panel" style="border-color:#f3dfa8; background:#fff9e0; margin-bottom:1.5rem;">
          <p style="margin:0; font-size:0.85rem; color:#8a6d00;">
           <strong><?= (int) $autoArchived ?> youth turned 31 and moved to the archive.</strong>
            <a href="<?= htmlspecialchars(BASE_URL) ?>/dashboard/youth_archive.php" style="font-weight:700; color:var(--blue-700);">View archived records</a>
          </p>
        </div>
      <?php endif; ?>

      <?php if (!empty($importSkipped)): ?>
        <div class="panel" style="border-color:#f3dfa8; background:#fff9e0; margin-bottom:1.5rem;">
          <p style="margin:0 0 0.5rem; font-size:0.85rem; font-weight:700; color:#8a6d00;">Rows skipped during import:</p>
          <ul style="margin:0; padding-left:1.2rem; font-size:0.8rem; color:#5b6472;">
            <?php foreach ($importSkipped as $line): ?>
              <li><?= htmlspecialchars($line) ?></li>
            <?php endforeach; ?>
          </ul>
        </div>
      <?php endif; ?>

      <?php if ($flashError && !$showModal && !$showImportModal): ?>
        <div class="panel" style="border-color:#f3c6c6; background:#fbe9eb; margin-bottom:1.5rem;">
          <p style="margin:0; font-size:0.85rem; color:#a90f21;"><?= htmlspecialchars($flashError) ?></p>
        </div>
      <?php endif; ?>

      <?php if ($dupCount > 0 && !$filterDup): ?>
        <!-- Duplicate notice: shown whenever the data contains possible duplicates. -->
        <div class="panel" style="border-color:#f3dfa8; background:#fff9e0; margin-bottom:1.5rem;">
          <p style="margin:0; font-size:0.85rem; color:#8a6d00;">
            <strong><?= (int) $dupCount ?> record<?= $dupCount === 1 ? '' : 's' ?> may be duplicates.</strong>
            <a href="<?= htmlspecialchars(BASE_URL) ?>/dashboard/youth_records.php?duplicates=1" style="font-weight:700; color:var(--blue-700);">Review them</a>
          </p>
        </div>
      <?php endif; ?>

      <div class="panel yr-filters-panel">
        <form method="get" class="yr-filters" action="<?= htmlspecialchars(BASE_URL) ?>/dashboard/youth_records.php">
          <div class="yr-filters-row1">
            <!-- Search box, Apply filters and Clear sit together. Results update live while typing. -->
            <div class="yr-search-group">
              <input type="text" name="search" value="<?= htmlspecialchars($search) ?>" placeholder="Search by name or ID…" class="yr-search" autocomplete="off">
              <a class="yr-btn yr-btn-outline" href="<?= htmlspecialchars(BASE_URL) ?>/dashboard/youth_records.php"<?= $hasActiveFilter ? '' : ' style="display:none;"' ?>>Clear</a>
            </div>

            <div class="yr-filters-actions">
              <a class="yr-btn yr-btn-outline" href="<?= htmlspecialchars(BASE_URL) ?>/dashboard/youth_archive.php">🗄 Archived Records</a>
              <?php if ($isFocal): ?>
                <a class="yr-btn yr-btn-outline" data-modal-open="yr-import-modal-backdrop" href="<?= htmlspecialchars(BASE_URL) ?>/dashboard/youth_records.php?import=1<?= $hasActiveFilter ? '&' . ltrim(qs(), '?') : '' ?>">⭱ Import Spreadsheet</a>
                <a class="yr-btn yr-btn-primary" data-modal-open="yr-modal-backdrop" data-modal-title="Add youth record" data-modal-submit="Add youth" href="<?= htmlspecialchars(BASE_URL) ?>/dashboard/youth_records.php?add=1<?= $hasActiveFilter ? '&' . ltrim(qs(), '?') : '' ?>">+ Add Youth</a>
              <?php endif; ?>
            </div>
          </div>

          <div class="yr-filters-row2">
            <select name="barangay">
              <option value="">All barangays</option>
              <?php foreach ($barangayOptions as $b): ?>
                <option value="<?= htmlspecialchars($b) ?>" <?= $filterBarangay === $b ? 'selected' : '' ?>><?= htmlspecialchars($b) ?></option>
              <?php endforeach; ?>
            </select>

            <select name="category">
              <option value="">Any classification</option>
              <option value="ISY" <?= $filterCategory === 'ISY' ? 'selected' : '' ?>>In-School (ISY)</option>
              <option value="OSY" <?= $filterCategory === 'OSY' ? 'selected' : '' ?>>Out-of-School (OSY)</option>
              <option value="Graduated" <?= $filterCategory === 'Graduated' ? 'selected' : '' ?>>Graduated</option>
              <option value="Not set" <?= $filterCategory === 'Not set' ? 'selected' : '' ?>>Not set</option>
            </select>

            <select name="employment_status">
              <option value="">Any employment status</option>
              <option value="Employed" <?= $filterEmployment === 'Employed' ? 'selected' : '' ?>>Employed</option>
              <option value="Unemployed" <?= $filterEmployment === 'Unemployed' ? 'selected' : '' ?>>Unemployed</option>
              <option value="Not set" <?= $filterEmployment === 'Not set' ? 'selected' : '' ?>>Not set</option>
            </select>

            <label style="display:inline-flex; align-items:center; gap:0.35rem; font-size:0.82rem; color:var(--ink-600);">
              <input type="checkbox" name="duplicates" value="1" <?= $filterDup ? 'checked' : '' ?>>
              Possible duplicates only<?= $dupCount > 0 ? ' (' . (int) $dupCount . ')' : '' ?>
            </label>
          </div>
        </form>
      </div>

      <div class="panel yr-table-panel">
        <!-- Live record count: lives inside the panel so it refreshes with the table. -->
        <p class="yr-count"><?= htmlspecialchars($recordsSubtitle) ?></p>

        <?php if (empty($pageRecords)): ?>
          <p style="font-size:0.85rem; color:var(--ink-500); margin:0;">
            <?= $totalFound === 0 && !$hasActiveFilter
                ? ($isFocal ? 'No youth records yet. Click "+ Add Youth" to encode the first one.' : 'No youth records yet.')
                : 'No records match your search or filters.' ?>
          </p>
        <?php else: ?>
          <!-- SCROLL BAR AT THE TOP: this table has 20 columns, so the real
               scrollbar sits far down at the bottom. This copy stays at the top
               (and sticks to the top of the screen while scrolling), with
               left/right buttons. It is kept in sync with the table by the
               script at the bottom of this file. Hidden if the table fits. -->
          <div class="yr-scroll-top" id="yr-scroll-top">
            <div class="yr-scroll-top-row">

              <span class="yr-scroll-btns">
                <button type="button" class="yr-scroll-btn" data-yr-scroll="-1" aria-label="Scroll left" title="Scroll left">&#8249;</button>
                <button type="button" class="yr-scroll-btn" data-yr-scroll="1" aria-label="Scroll right" title="Scroll right">&#8250;</button>
              </span>
            </div>
            <div class="yr-topscroll" id="yr-topscroll" aria-hidden="true"><div class="yr-topscroll-inner"></div></div>
          </div>

          <div class="yr-table-scroll" id="yr-table-scroll">
            <table class="yr-table">
              <thead>
                <tr>
                  <th>Youth ID</th>
                  <th>Full Name</th>
                  <th>Gender</th>
                  <th>Age</th>
                  <th>Barangay</th>
                  <th>Address</th>
                  <th>Religion</th>
                  <th>Civil Status</th>
                  <th>Date of Birth</th>
                  <th>Father</th>
                  <th>Mother</th>
                  <th>Siblings</th>
                  <th>School Last Attended</th>
                  <th>Skills</th>
                  <th>Work Experience</th>
                  <th>Membership in Orgs/Clubs</th>
                  <th>Classification</th>
                  <th>Employment</th>
                  <th>Mobile Number</th>
                  <th>Training Programs</th>
                  <?php if ($isFocal): ?><th></th><?php endif; ?>
                </tr>
              </thead>
              <tbody>
                <?php foreach ($pageRecords as $r): ?>
                  <tr>
                    <td class="yr-id"><?= htmlspecialchars($r['display_id']) ?></td>
                    <td>
                      <span class="yr-name"><?= htmlspecialchars($r['full_name']) ?></span>
                      <?php if (isset($dupInfo[(string) $r['id']])): ?>
                        <?php
                          $dupRow = $dupInfo[(string) $r['id']];
                          $dupTitle = 'Matches ' . implode(', ', array_keys($dupRow['with'])) . ' (' . implode('; ', array_keys($dupRow['reasons'])) . ')';
                        ?>
                        <span class="pill gold" style="margin-left:0.4rem;" title="<?= htmlspecialchars($dupTitle) ?>">Possible duplicate</span>
                      <?php endif; ?>
                    </td>
                    <td><?= htmlspecialchars($r['sex'] !== null && $r['sex'] !== '' ? $r['sex'] : '—') ?></td>
                    <td><?= (int) $r['age'] ?> yrs</td>
                    <td><?= htmlspecialchars($r['barangay'] !== null && $r['barangay'] !== '' ? $r['barangay'] : '—') ?></td>
                    <td><div class="yr-clamp" title="<?= htmlspecialchars(($r['address'] ?? '') !== '' ? $r['address'] : '—') ?>"><?= htmlspecialchars(($r['address'] ?? '') !== '' ? $r['address'] : '—') ?></div></td>
                    <td><?= htmlspecialchars($r['religion'] !== null && $r['religion'] !== '' ? $r['religion'] : '—') ?></td>
                    <td><?= htmlspecialchars($r['civil_status'] !== null && $r['civil_status'] !== '' ? $r['civil_status'] : '—') ?></td>
                    <td><?= htmlspecialchars(!empty($r['date_of_birth']) ? date('M j, Y', (int) strtotime((string) $r['date_of_birth'])) : '—') ?></td>
                    <td><div class="yr-clamp" title="<?= htmlspecialchars($r['father_name'] !== null && $r['father_name'] !== '' ? $r['father_name'] : '—') ?>"><?= htmlspecialchars($r['father_name'] !== null && $r['father_name'] !== '' ? $r['father_name'] : '—') ?></div></td>
                    <td><div class="yr-clamp" title="<?= htmlspecialchars($r['mother_name'] !== null && $r['mother_name'] !== '' ? $r['mother_name'] : '—') ?>"><?= htmlspecialchars($r['mother_name'] !== null && $r['mother_name'] !== '' ? $r['mother_name'] : '—') ?></div></td>
                    <td><div class="yr-clamp" title="<?= htmlspecialchars($r['siblings'] !== null && $r['siblings'] !== '' ? $r['siblings'] : '—') ?>"><?= htmlspecialchars($r['siblings'] !== null && $r['siblings'] !== '' ? $r['siblings'] : '—') ?></div></td>
                    <td><div class="yr-clamp" title="<?= htmlspecialchars($r['school_last_attended'] !== null && $r['school_last_attended'] !== '' ? $r['school_last_attended'] : '—') ?>"><?= htmlspecialchars($r['school_last_attended'] !== null && $r['school_last_attended'] !== '' ? $r['school_last_attended'] : '—') ?></div></td>
                    <td class="yr-skills"><div class="yr-clamp" title="<?= htmlspecialchars($r['skills'] !== null && $r['skills'] !== '' ? $r['skills'] : '—') ?>"><?= htmlspecialchars($r['skills'] !== null && $r['skills'] !== '' ? $r['skills'] : '—') ?></div></td>
                    <td class="yr-skills"><div class="yr-clamp" title="<?= htmlspecialchars($r['work_experience'] !== null && $r['work_experience'] !== '' ? $r['work_experience'] : '—') ?>"><?= htmlspecialchars($r['work_experience'] !== null && $r['work_experience'] !== '' ? $r['work_experience'] : '—') ?></div></td>
                    <td class="yr-skills"><div class="yr-clamp" title="<?= htmlspecialchars($r['membership_orgs'] !== null && $r['membership_orgs'] !== '' ? $r['membership_orgs'] : '—') ?>"><?= htmlspecialchars($r['membership_orgs'] !== null && $r['membership_orgs'] !== '' ? $r['membership_orgs'] : '—') ?></div></td>
                    <?php
                      // Blank or "Not set" shows a gray "Not set" pill.
                      $catValue = trim((string) ($r['category'] ?? ''));
                      if ($catValue === '') {
                          $catValue = 'Not set';
                      }
                    ?>
                    <td><span class="pill <?= $catValue === 'ISY' ? 'green' : ($catValue === 'Graduated' ? 'blue' : ($catValue === 'Not set' ? 'gray' : 'gold')) ?>"><?= htmlspecialchars($catValue) ?></span></td>
                    <?php
                      // Blank or "Not set" shows a gray "Not set" pill.
                      $empStatus = trim((string) ($r['employment_status'] ?? ''));
                      if ($empStatus === '') {
                          $empStatus = 'Not set';
                      }
                    ?>
                    <td><span class="pill <?= $empStatus === 'Employed' ? 'blue' : ($empStatus === 'Not set' ? 'gray' : 'gold') ?>"><?= htmlspecialchars($empStatus) ?></span></td>
                    <td><?= htmlspecialchars($r['mobile_number'] !== null && $r['mobile_number'] !== '' ? $r['mobile_number'] : '—') ?></td>
                    <td>
                      <?php $enrollments = $programsByYouth[$r['id']] ?? []; ?>
                      <?php if (empty($enrollments)): ?>
                        <span class="yr-dash">—</span>
                      <?php else: ?>
                        <div class="yr-program-chip-list">
                          <?php foreach ($enrollments as $en): ?>
                            <span class="pill <?= $en['status'] === 'ongoing' ? 'blue' : ($en['status'] === 'completed' ? 'green' : 'gold') ?>" title="<?= htmlspecialchars(ucfirst($en['status'])) ?>"><?= htmlspecialchars($en['name']) ?></span>
                          <?php endforeach; ?>
                        </div>
                      <?php endif; ?>
                    </td>
                    <?php if ($isFocal): ?>
                    <td class="yr-actions">
                      <a class="yr-icon-btn" title="Edit" href="<?= htmlspecialchars(BASE_URL) ?>/dashboard/youth_records.php?edit=<?= urlencode($r['id']) ?><?= '&' . ltrim(qs(), '?') ?>">
                        <svg width="15" height="15" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"><path d="M13.5 3.5l3 3-9 9-3.5.5.5-3.5z"/></svg>
                      </a>
                      <form method="post" action="<?= htmlspecialchars(BASE_URL) ?>/dashboard/youth_delete.php" onsubmit="return confirm('Delete the record for <?= htmlspecialchars(addslashes($r['full_name'])) ?>? This can\'t be undone.');" style="display:inline;">
                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
                        <input type="hidden" name="record_id" value="<?= htmlspecialchars($r['id']) ?>">
                        <input type="hidden" name="full_name" value="<?= htmlspecialchars($r['full_name']) ?>">
                        <button type="submit" class="yr-icon-btn yr-icon-btn-danger" title="Delete">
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

          <?php if ($totalPages > 1): ?>
            <p style="text-align:center; font-size:0.78rem; color:var(--ink-500); margin:0.9rem 0 0.4rem;">
              Showing <?= ($page - 1) * $perPage + 1 ?>–<?= min($totalFound, $page * $perPage) ?> of <?= (int) $totalFound ?> &middot; page <?= (int) $page ?> of <?= (int) $totalPages ?>
            </p>
            <div class="yr-pagination">
              <div class="yr-pagination-pill">
                <a
                  class="yr-page-link yr-page-arrow<?= $page <= 1 ? ' is-disabled' : '' ?>"
                  href="<?= $page <= 1 ? '#' : htmlspecialchars(BASE_URL) . '/dashboard/youth_records.php' . qs(['page' => 1]) ?>"
                  aria-label="First page"
                  title="First page"
                  <?= $page <= 1 ? 'aria-disabled="true" tabindex="-1"' : '' ?>
                >«</a>
                <a
                  class="yr-page-link yr-page-arrow<?= $page <= 1 ? ' is-disabled' : '' ?>"
                  href="<?= $page <= 1 ? '#' : htmlspecialchars(BASE_URL) . '/dashboard/youth_records.php' . qs(['page' => $page - 1]) ?>"
                  aria-label="Previous page"
                  <?= $page <= 1 ? 'aria-disabled="true" tabindex="-1"' : '' ?>
                >‹</a>
                <?php
                  // Only 5 page numbers at a time (1-5, then 6-10 ...); use the arrows to move on.
                  $windowStart = (int) (floor(($page - 1) / 5) * 5) + 1;
                  $windowEnd = min($totalPages, $windowStart + 4);
                ?>
                <?php for ($p = $windowStart; $p <= $windowEnd; $p++): ?>
                  <a class="yr-page-link <?= $p === $page ? 'is-active' : '' ?>" href="<?= htmlspecialchars(BASE_URL) ?>/dashboard/youth_records.php<?= qs(['page' => $p]) ?>"><?= $p ?></a>
                <?php endfor; ?>
                <a
                  class="yr-page-link yr-page-arrow<?= $page >= $totalPages ? ' is-disabled' : '' ?>"
                  href="<?= $page >= $totalPages ? '#' : htmlspecialchars(BASE_URL) . '/dashboard/youth_records.php' . qs(['page' => $page + 1]) ?>"
                  aria-label="Next page"
                  <?= $page >= $totalPages ? 'aria-disabled="true" tabindex="-1"' : '' ?>
                >›</a>
                <a
                  class="yr-page-link yr-page-arrow<?= $page >= $totalPages ? ' is-disabled' : '' ?>"
                  href="<?= $page >= $totalPages ? '#' : htmlspecialchars(BASE_URL) . '/dashboard/youth_records.php' . qs(['page' => $totalPages]) ?>"
                  aria-label="Last page"
                  title="Last page"
                  <?= $page >= $totalPages ? 'aria-disabled="true" tabindex="-1"' : '' ?>
                >»</a>
              </div>
            </div>
          <?php endif; ?>
        <?php endif; ?>
      </div>

<?php dashboard_footer(); ?>

<!-- Add / Edit modal -->
<div class="yr-modal-backdrop <?= $showModal ? 'is-open' : '' ?>" id="yr-modal-backdrop">
  <div class="yr-modal">
    <div class="yr-modal-head">
      <h2><?= htmlspecialchars($modalTitle) ?></h2>
      <a class="yr-modal-close" href="<?= htmlspecialchars(BASE_URL) ?>/dashboard/youth_records.php<?= qs() ?>">✕</a>
    </div>

    <?php if ($flashError && $showModal): ?>
      <div class="yr-modal-error"><?= htmlspecialchars($flashError) ?></div>
    <?php endif; ?>

    <form method="post" action="<?= htmlspecialchars(BASE_URL) ?>/dashboard/youth_save.php" class="yr-form">
      <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
      <input type="hidden" name="record_id" value="<?= htmlspecialchars($editId) ?>">

      <div class="yr-form-row">
        <label>Full name
          <input type="text" name="full_name" required value="<?= htmlspecialchars((string) ($formValues['full_name'] ?? '')) ?>">
        </label>
      </div>

      <div class="yr-form-row yr-form-grid">
        <label>Gender
          <select name="sex" required>
            <option value="">Select…</option>
            <option value="Male" <?= ($formValues['sex'] ?? '') === 'Male' ? 'selected' : '' ?>>Male</option>
            <option value="Female" <?= ($formValues['sex'] ?? '') === 'Female' ? 'selected' : '' ?>>Female</option>
          </select>
        </label>
        <label>Age
          <input type="number" name="age" id="yr-age" min="15" max="30" required value="<?= htmlspecialchars((string) ($formValues['age'] ?? '')) ?>">
        </label>
      </div>

      <div class="yr-form-row yr-form-grid">
        <label>Barangay
          <select name="barangay" required>
            <option value="">Select…</option>
            <?php foreach (LIBONA_BARANGAYS as $b): ?>
              <option value="<?= htmlspecialchars($b) ?>" <?= ($formValues['barangay'] ?? '') === $b ? 'selected' : '' ?>><?= htmlspecialchars($b) ?></option>
            <?php endforeach; ?>
          </select>
        </label>
        <label>Address
          <input type="text" name="address" placeholder="e.g. Zone 3, Purok 2" value="<?= htmlspecialchars((string) ($formValues['address'] ?? '')) ?>">
        </label>
      </div>

      <div class="yr-form-row yr-form-grid">
        <label>Religion
          <input type="text" name="religion" placeholder="e.g. Roman Catholic" value="<?= htmlspecialchars((string) ($formValues['religion'] ?? '')) ?>">
        </label>
        <label>Civil status
          <select name="civil_status">
            <option value="">Select…</option>
            <option value="Single" <?= ($formValues['civil_status'] ?? '') === 'Single' ? 'selected' : '' ?>>Single</option>
            <option value="Married" <?= ($formValues['civil_status'] ?? '') === 'Married' ? 'selected' : '' ?>>Married</option>
            <option value="Widowed" <?= ($formValues['civil_status'] ?? '') === 'Widowed' ? 'selected' : '' ?>>Widowed</option>
            <option value="Separated" <?= ($formValues['civil_status'] ?? '') === 'Separated' ? 'selected' : '' ?>>Separated</option>
          </select>
        </label>
      </div>

      <div class="yr-form-row">
        <label>Date of birth
          <input type="date" name="date_of_birth" id="yr-dob"
                 max="<?= date('Y-m-d') ?>"
                 min="<?= date('Y-m-d', (int) strtotime('-31 years +1 day')) ?>"
                 value="<?= htmlspecialchars((string) ($formValues['date_of_birth'] ?? '')) ?>">
        </label>
        <p id="yr-age-hint" style="margin:0.35rem 0 0; font-size:0.75rem; color:var(--ink-500);" hidden>Age is calculated automatically from the date of birth.</p>
      </div>

      <div class="yr-form-row yr-form-grid">
        <label>Father's name
          <input type="text" name="father_name" value="<?= htmlspecialchars((string) ($formValues['father_name'] ?? '')) ?>">
        </label>
        <label>Mother's name
          <input type="text" name="mother_name" value="<?= htmlspecialchars((string) ($formValues['mother_name'] ?? '')) ?>">
        </label>
      </div>

      <div class="yr-form-row">
        <label>Siblings
          <textarea name="siblings" rows="2" placeholder="Names of siblings, if any"><?= htmlspecialchars((string) ($formValues['siblings'] ?? '')) ?></textarea>
        </label>
      </div>

      <div class="yr-form-row">
        <label>School last attended
          <input type="text" name="school_last_attended" value="<?= htmlspecialchars((string) ($formValues['school_last_attended'] ?? '')) ?>">
        </label>
      </div>

      <div class="yr-form-row">
        <label>Skills
          <textarea name="skills" rows="2" placeholder="e.g. Carpentry, cooking, computer literacy"><?= htmlspecialchars((string) ($formValues['skills'] ?? '')) ?></textarea>
        </label>
      </div>

      <div class="yr-form-row">
        <label>Work experience
          <textarea name="work_experience" rows="2" placeholder="e.g. Sari-sari store helper, 2024–2025"><?= htmlspecialchars((string) ($formValues['work_experience'] ?? '')) ?></textarea>
        </label>
      </div>

      <div class="yr-form-row">
        <label>Membership in orgs/clubs
          <textarea name="membership_orgs" rows="2" placeholder="e.g. SK Council, Youth for Christ"><?= htmlspecialchars((string) ($formValues['membership_orgs'] ?? '')) ?></textarea>
        </label>
      </div>

      <div class="yr-form-row yr-form-grid">
        <label>Classification
          <select name="category" required>
            <option value="Not set" <?= in_array(($formValues['category'] ?? 'Not set'), ['', 'Not set'], true) ? 'selected' : '' ?>>Not set</option>
            <option value="ISY" <?= ($formValues['category'] ?? '') === 'ISY' ? 'selected' : '' ?>>In-School (ISY)</option>
            <option value="OSY" <?= ($formValues['category'] ?? '') === 'OSY' ? 'selected' : '' ?>>Out-of-School (OSY)</option>
            <option value="Graduated" <?= ($formValues['category'] ?? '') === 'Graduated' ? 'selected' : '' ?>>Graduated</option>
          </select>
        </label>
        <label>Employment status
          <select name="employment_status" required>
            <option value="Not set" <?= in_array(($formValues['employment_status'] ?? 'Not set'), ['', 'Not set'], true) ? 'selected' : '' ?>>Not set</option>
            <option value="Unemployed" <?= ($formValues['employment_status'] ?? '') === 'Unemployed' ? 'selected' : '' ?>>Unemployed</option>
            <option value="Employed" <?= ($formValues['employment_status'] ?? '') === 'Employed' ? 'selected' : '' ?>>Employed</option>
          </select>
        </label>
      </div>

      <div class="yr-form-row">
        <label>Mobile number
          <input type="tel" name="mobile_number" inputmode="numeric" pattern="09[0-9]{9}" maxlength="11" placeholder="09XXXXXXXXX" value="<?= htmlspecialchars((string) ($formValues['mobile_number'] ?? '')) ?>">
        </label>
      </div>

      <!-- Live duplicate warning: filled in by the script at the bottom of
           this file while the person types. Hidden until a match is found. -->
      <div id="yr-dup-warning" hidden style="margin:0 0 1rem; padding:0.7rem 0.85rem; border:1px solid #f3dfa8; background:#fff9e0; border-radius:8px; font-size:0.8rem; color:#8a6d00;"></div>

      <div class="yr-modal-actions">
        <a class="yr-btn yr-btn-outline" href="<?= htmlspecialchars(BASE_URL) ?>/dashboard/youth_records.php<?= qs() ?>">Cancel</a>
        <button type="submit" class="yr-btn yr-btn-primary"><?= $editId !== '' ? 'Save changes' : 'Add youth' ?></button>
      </div>
    </form>
  </div>
</div>

<!-- Import spreadsheet modal -->
<div class="yr-modal-backdrop <?= $showImportModal ? 'is-open' : '' ?>" id="yr-import-modal-backdrop">
  <div class="yr-modal">
    <div class="yr-modal-head">
      <h2>Import spreadsheet</h2>
      <a class="yr-modal-close" href="<?= htmlspecialchars(BASE_URL) ?>/dashboard/youth_records.php<?= qs() ?>">✕</a>
    </div>

    <?php if ($flashError && $showImportModal): ?>
      <div class="yr-modal-error"><?= htmlspecialchars($flashError) ?></div>
    <?php endif; ?>

    <p style="font-size:0.82rem; color:var(--ink-500); margin:0 0 1rem;">
      Upload a <strong>.csv</strong> file laid out like the paper <em>PYAP Member Consolidated Data</em>
      sheet (see the template table below). Each row is checked
      against the same rules as the Add Youth form — required fields, age 15–30, valid gender and
      classification — before it's saved. A blank ISY/OSY or Employment Status is saved as <strong>Not set</strong>. Any row that doesn't match is skipped and listed for you
      afterward; nothing is silently dropped. A single import is limited to <strong>500 records</strong>.
      If your file is an Excel <code>.xlsx</code>, save it as CSV first
      (<em>File → Save As → CSV UTF-8</em>).
    </p>

    <?php
      // Template preview shown in the Import modal: [column heading, kind]
      // kind: 'req' = required, 'opt' = optional (on the paper sheet), 'extra' = optional extra not on the paper sheet.
      $importTemplateCols = [
          ['Name', 'req'], ['Gender', 'req'], ['Age', 'req'], ['Address', 'opt'], ['Religion', 'opt'],
          ['Civil Status', 'opt'], ['Date of Birth', 'opt'], ['Father', 'opt'], ['Mother', 'opt'],
          ['Siblings', 'opt'], ['School Last Attended', 'opt'], ['Skills', 'opt'], ['Work Experience', 'opt'],
          ['Membership', 'opt'], ['ISY', 'opt'], ['OSY', 'opt'],
          ['Barangay', 'extra'], ['Mobile Number', 'extra'], ['Employment Status', 'extra'],
      ];
      // Two example rows (display only -- the downloadable template is the real file).
      $importTemplateRows = [
          ['Cruz, Juan D.', 'M', '19', 'Purok 2', 'Roman Catholic', 'S', '03-15-2007', 'Pedro Cruz', 'Maria Cruz', 'Ana, Leo', 'Libona NHS', 'Cooking, Sewing', 'Store helper', 'SK Council', '', '✓', 'Poblacion', '09171234567', 'Unemployed'],
          ['Reyes, Ana B.', 'F', '17', 'Zone 3', 'Roman Catholic', 'S', '08-02-2009', 'Jose Reyes', 'Luz Reyes', '', 'Libona NHS', 'Dressmaking', '', '', '✓', '', 'Crossing', '', 'Unemployed'],
      ];
      $importKindStyle = [
          'req' => 'background:#e8eefc; color:#0038a8;',
          'opt' => 'background:#f3f5f8; color:#5b6472;',
          'extra' => 'background:#fff9e0; color:#8a6d00;',
      ];
    ?>
    <p style="font-size:0.78rem; font-weight:700; color:var(--ink-700, #2b3340); margin:0 0 0.4rem;">Template preview <span style="font-weight:400; color:var(--ink-500);">(scroll sideways to see every column)</span></p>
    <div style="overflow-x:auto; border:1px solid var(--line); border-radius:8px; margin:0 0 0.5rem;">
      <table style="border-collapse:collapse; font-size:0.7rem; width:max-content; min-width:100%;">
        <thead>
          <tr>
            <?php foreach ($importTemplateCols as [$colName, $colKind]): ?>
              <th style="padding:0.4rem 0.55rem; text-align:left; white-space:nowrap; border-bottom:1px solid var(--line); border-right:1px solid var(--line); <?= $importKindStyle[$colKind] ?>">
                <?= htmlspecialchars($colName) ?><?= $colKind === 'req' ? ' *' : '' ?>
              </th>
            <?php endforeach; ?>
          </tr>
        </thead>
        <tbody>
          <?php foreach ($importTemplateRows as $sampleRow): ?>
            <tr>
              <?php foreach ($sampleRow as $cell): ?>
                <td style="padding:0.35rem 0.55rem; white-space:nowrap; border-bottom:1px solid var(--line); border-right:1px solid var(--line); color:var(--ink-600, #4a5361);"><?= $cell !== '' ? htmlspecialchars($cell) : '<span style="color:#b6bcc6;">—</span>' ?></td>
              <?php endforeach; ?>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
    <p style="margin:0 0 1rem; font-size:0.72rem; color:var(--ink-500); display:flex; flex-wrap:wrap; gap:0.35rem 0.9rem;">
      <span><span style="display:inline-block; width:0.7rem; height:0.7rem; background:#e8eefc; border:1px solid #c5d3f5; border-radius:2px; vertical-align:-1px;"></span> * Required (Age can be replaced by Date of Birth). Leave ISY and OSY empty for "Not set"</span>
      <span><span style="display:inline-block; width:0.7rem; height:0.7rem; background:#f3f5f8; border:1px solid #dde1e8; border-radius:2px; vertical-align:-1px;"></span> Optional</span>
      <span><span style="display:inline-block; width:0.7rem; height:0.7rem; background:#fff9e0; border:1px solid #f3dfa8; border-radius:2px; vertical-align:-1px;"></span> Extra columns not on the paper sheet</span>
    </p>

    <p style="margin:0 0 1.1rem;">
      <a href="<?= htmlspecialchars(BASE_URL) ?>/dashboard/youth_import_template.php" style="font-size:0.82rem; font-weight:600; color:var(--blue-700);">⭳ Download CSV template</a>
    </p>

    <form method="post" action="<?= htmlspecialchars(BASE_URL) ?>/dashboard/youth_import.php" enctype="multipart/form-data" class="yr-form">
      <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">

      <div class="yr-form-row">
        <label>Barangay
          <select name="barangay" id="import-barangay">
            <option value="">Use the Barangay column in the file</option>
            <?php foreach (LIBONA_BARANGAYS as $b): ?>
              <option value="<?= htmlspecialchars($b) ?>"><?= htmlspecialchars($b) ?></option>
            <?php endforeach; ?>
          </select>
        </label>
        <p style="margin:0.35rem 0 0; font-size:0.75rem; color:var(--ink-500);">
          The paper sheets are one barangay per page, so pick it here to apply it to every row whose
          own Barangay cell is blank.
        </p>
      </div>

      <div class="yr-form-row">
        <label>CSV file
          <input type="file" name="csv_file" accept=".csv,text/csv" required>
        </label>
      </div>

      <div class="yr-modal-actions">
        <a class="yr-btn yr-btn-outline" href="<?= htmlspecialchars(BASE_URL) ?>/dashboard/youth_records.php<?= qs() ?>">Cancel</a>
        <button type="submit" class="yr-btn yr-btn-primary">Import</button>
      </div>
    </form>
  </div>
</div>

<!-- Easier sideways scrolling for the wide table (top bar, arrow buttons, drag). -->
<style>
  /* Scroll bar copy that sticks under the top bar while the table is on screen.
     If it leaves a gap or hides under the top bar, change `top` (64px = top bar height). */
  .yr-scroll-top {
    position: sticky;
    top: 64px;
    z-index: 5;
    margin: 0 0 0.35rem;
    padding-top: 0.2rem;
    background: var(--white, #fff);
    border-bottom: 1px solid var(--line, #e3e7ee);
  }
  .yr-scroll-top.is-hidden { display: none; }
  .yr-scroll-top-row {
    display: flex;
    align-items: center;
    justify-content: flex-start;
    gap: 0.75rem;
    margin: 0 0 0.2rem;
  }
  .yr-scroll-hint { font-size: 0.74rem; color: var(--ink-500, #5b6472); }
  .yr-scroll-btns { display: inline-flex; gap: 0.35rem; flex-shrink: 0; }
  .yr-scroll-btn {
    width: 34px;
    height: 28px;
    display: inline-grid;
    place-items: center;
    padding: 0;
    border: 1px solid var(--line, #dcdfe6);
    border-radius: 8px;
    background: var(--white, #fff);
    color: var(--blue-700, #0038a8);
    font-size: 1.15rem;
    line-height: 1;
    cursor: pointer;
    transition: background 0.15s ease, color 0.15s ease;
  }
  .yr-scroll-btn:hover { background: var(--blue-700, #0038a8); color: #fff; }
  .yr-scroll-btn:focus-visible { outline: 3px solid rgba(0, 56, 168, 0.25); outline-offset: 2px; }

  /* The copy of the scrollbar: a thick, easy-to-grab bar. */
  .yr-topscroll { overflow-x: auto; overflow-y: hidden; height: 18px; }
  .yr-topscroll-inner { height: 1px; }

  /* Drag the table sideways with the mouse. */
  .yr-table-scroll { cursor: grab; }
  .yr-table-scroll.is-dragging { cursor: grabbing; user-select: none; }
  .yr-table-scroll a, .yr-table-scroll button, .yr-table-scroll input, .yr-table-scroll select { cursor: pointer; }

  @media screen and (max-width: 720px) {
    .yr-scroll-hint { display: none; }
    .yr-scroll-top-row { justify-content: flex-end; }
  }
</style>

<script>
// Wide-table helper: top scrollbar, arrow buttons and mouse drag.
// window.yrInitScroll() can be called again after the table is replaced.
(function () {
  var dragging = false, moved = false, startX = 0, startLeft = 0;
  var ro = null;

  function els() {
    return {
      wrap: document.getElementById('yr-table-scroll'),
      top: document.getElementById('yr-topscroll'),
      bar: document.getElementById('yr-scroll-top')
    };
  }

  function size() {
    var e = els();
    if (!e.wrap || !e.top || !e.bar) { return; }
    e.top.firstElementChild.style.width = e.wrap.scrollWidth + 'px';
    e.bar.classList.toggle('is-hidden', e.wrap.scrollWidth <= e.wrap.clientWidth + 1);
  }

  // Bound once for the whole page, they always look up the current table.
  document.addEventListener('mousemove', function (ev) {
    if (!dragging) { return; }
    var wrap = els().wrap;
    if (!wrap) { return; }
    var dx = ev.pageX - startX;
    if (!moved && Math.abs(dx) > 4) { moved = true; wrap.classList.add('is-dragging'); }
    if (moved) { wrap.scrollLeft = startLeft - dx; ev.preventDefault(); }
  });
  document.addEventListener('mouseup', function () {
    dragging = false;
    var wrap = els().wrap;
    if (wrap) { wrap.classList.remove('is-dragging'); }
  });
  window.addEventListener('resize', size);
  window.addEventListener('load', size);

  // Binds the (new) table elements. Safe to call after every update.
  window.yrInitScroll = function () {
    var e = els();
    if (ro) { ro.disconnect(); ro = null; }
    if (!e.wrap || !e.top || !e.bar) { return; }

    e.top.addEventListener('scroll', function () {
      if (e.wrap.scrollLeft !== e.top.scrollLeft) { e.wrap.scrollLeft = e.top.scrollLeft; }
    });
    e.wrap.addEventListener('scroll', function () {
      if (e.top.scrollLeft !== e.wrap.scrollLeft) { e.top.scrollLeft = e.wrap.scrollLeft; }
    });
    e.bar.querySelectorAll('[data-yr-scroll]').forEach(function (btn) {
      btn.addEventListener('click', function () {
        var dir = Number(btn.getAttribute('data-yr-scroll')) || 1;
        e.wrap.scrollBy({ left: dir * Math.max(300, e.wrap.clientWidth * 0.8), behavior: 'smooth' });
      });
    });
    e.wrap.addEventListener('mousedown', function (ev) {
      if (ev.button !== 0 || ev.target.closest('a, button, input, select, textarea, label')) { return; }
      dragging = true; moved = false;
      startX = ev.pageX; startLeft = e.wrap.scrollLeft;
    });
    if (window.ResizeObserver) {
      ro = new ResizeObserver(size);
      ro.observe(e.wrap);
      var table = e.wrap.querySelector('table');
      if (table) { ro.observe(table); }
    }
    size();
  };

  window.yrInitScroll();
})();
</script>

<?php if ($isFocal): ?>
<script>
// Keeps Age and Date of birth in step. Once a birthday is picked, Age is
// calculated from it and locked; a future date, or a date that makes the
// youth younger than 15 or older than 30, is rejected. If the birthday is
// cleared, Age can be typed by hand again.
// UX only -- youth_save.php must enforce the same rule server-side.
(function () {
  var dob = document.getElementById('yr-dob');
  var age = document.getElementById('yr-age');
  var hint = document.getElementById('yr-age-hint');
  if (!dob || !age) { return; }

  // Whole years between the picked date and today (null if no valid date).
  function calcAge(v) {
    var m = /^(\d{4})-(\d{2})-(\d{2})$/.exec(v);
    if (!m) { return null; }
    var t = new Date();
    var a = t.getFullYear() - Number(m[1]);
    var tm = t.getMonth() + 1, td = t.getDate();
    if (tm < Number(m[2]) || (tm === Number(m[2]) && td < Number(m[3]))) { a--; }
    return a;
  }

  function sync() {
    var a = calcAge(dob.value);
    dob.setCustomValidity('');
    if (a === null) {                    // no birthday: Age is typed by hand
      age.readOnly = false;
      if (hint) { hint.hidden = true; }
      return;
    }
    if (hint) { hint.hidden = false; }
    if (a < 0) {
      age.readOnly = false;
      dob.setCustomValidity('Date of birth cannot be in the future.');
      return;
    }
    age.value = a;
    age.readOnly = true;
    if (a < 15 || a > 30) {
      dob.setCustomValidity('That date of birth makes the youth ' + a + '. Youth records must be 15\u201330.');
    }
  }

  dob.addEventListener('input', sync);
  dob.addEventListener('change', sync);

  // The Add button opens the modal without a reload, so re-sync each time.
  var backdrop = document.getElementById('yr-modal-backdrop');
  if (backdrop) {
    backdrop.addEventListener('modal:opened', function () { setTimeout(sync, 0); });
  }
  sync();
})();
</script>

<script>
// Live duplicate check for the Add/Edit modal. While the person types, it
// compares the form against every existing record using the same rules as
// the table flags (same name + date of birth, same mobile number, or same
// name + barangay when no date of birth is given). It only WARNS: on save
// the person is asked to confirm, so a real namesake can still be added.
(function () {
  var existing = <?= json_encode($dupCheckData, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
  var form = document.querySelector('#yr-modal-backdrop form.yr-form');
  var box = document.getElementById('yr-dup-warning');
  if (!form || !box) { return; }

  var nameEl = form.querySelector('[name="full_name"]');
  var dobEl = form.querySelector('[name="date_of_birth"]');
  var mobEl = form.querySelector('[name="mobile_number"]');
  var brgEl = form.querySelector('[name="barangay"]');

  // Same cleanup rule as yr_normalize_name() in PHP.
  function normName(s) {
    return String(s || '').toLowerCase().replace(/[^\p{L}\p{N}\s]/gu, '').replace(/\s+/g, ' ').trim();
  }
  // Same cleanup rule as yr_normalize_mobile() in PHP.
  function normMobile(s) {
    return String(s || '').replace(/\D+/g, '');
  }

  // Returns every existing record (other than the one being edited) that
  // looks like the person currently typed into the form, with the reason.
  function findMatches() {
    var editingId = form.querySelector('[name="record_id"]').value;  // read live: the same modal serves Add and Edit
    var n = normName(nameEl.value);
    var dob = dobEl.value.trim();
    var mob = normMobile(mobEl.value);
    var brg = brgEl.value.trim().toLowerCase();
    var out = [];
    existing.forEach(function (r) {
      if (r.id === editingId) { return; }
      var reasons = [];
      if (n !== '' && dob !== '' && r.n === n && r.dob === dob) { reasons.push('same name and date of birth'); }
      if (mob !== '' && r.mob === mob) { reasons.push('same mobile number'); }
      if (n !== '' && dob === '' && r.dob === '' && brg !== '' && r.n === n && r.brg === brg) { reasons.push('same name and barangay'); }
      if (reasons.length) { out.push({ rec: r, reasons: reasons }); }
    });
    return out;
  }

  // Shows or hides the yellow warning box under the form, listing each match.
  function render() {
    var matches = findMatches();
    box.textContent = '';
    if (!matches.length) { box.hidden = true; return matches; }
    var title = document.createElement('strong');
    title.textContent = 'Possible duplicate' + (matches.length === 1 ? '' : 's') + ' found:';
    box.appendChild(title);
    var list = document.createElement('ul');
    list.style.cssText = 'margin:0.35rem 0 0; padding-left:1.1rem;';
    matches.forEach(function (m) {
      var li = document.createElement('li');
      li.textContent = m.rec.name + ' (' + m.rec.display_id + ') \u2014 ' + m.reasons.join(', ');
      list.appendChild(li);
    });
    box.appendChild(list);
    box.hidden = false;
    return matches;
  }

  [nameEl, dobEl, mobEl, brgEl].forEach(function (el) {
    if (!el) { return; }
    el.addEventListener('input', render);
    el.addEventListener('change', render);
  });

  // On save: if there are matches, ask the person to confirm first.
  form.addEventListener('submit', function (e) {
    var matches = render();
    if (matches.length) {
      if (!window.confirm('This looks like a duplicate of ' + matches[0].rec.name + ' (' + matches[0].rec.display_id + '). Save anyway?')) {
        e.preventDefault();
        return;
      }
      // Tell the server the person confirmed, so youth_save.php lets it through.
      var flag = form.querySelector('[name="confirm_duplicate"]');
      if (!flag) {
        flag = document.createElement('input');
        flag.type = 'hidden';
        flag.name = 'confirm_duplicate';
        form.appendChild(flag);
      }
      flag.value = '1';
    }
  });

  // The Add button opens this modal in the browser: start from a clean warning.
  var modalBox = document.getElementById('yr-modal-backdrop');
  if (modalBox) {
    modalBox.addEventListener('modal:opened', function () { render(); });
  }

  render();
})();
</script>
<?php endif; ?>

<script>
// Live filtering: results update as you type or change a dropdown, with no page reload.
(function () {
  var form = document.querySelector('form.yr-filters');
  if (!form) { return; }

  var search = form.querySelector('input[name="search"]');
  var timer = null;
  var controller = null;

  function buildUrl() {
    var params = new URLSearchParams();
    new FormData(form).forEach(function (value, key) {
      value = String(value).trim();
      if (value !== '') { params.append(key, value); }
    });
    var qs = params.toString();
    return form.getAttribute('action') + (qs ? '?' + qs : '');
  }

  function load() {
    var url = buildUrl();
    var panel = document.querySelector('.yr-table-panel');
    if (!panel) { form.submit(); return; }

    // A newer keystroke cancels the older request, so slow replies never overwrite newer ones.
    if (controller) { controller.abort(); }
    controller = new AbortController();
    panel.style.opacity = '0.6';

    fetch(url, { credentials: 'same-origin', signal: controller.signal })
      .then(function (res) { return res.text(); })
      .then(function (html) {
        var doc = new DOMParser().parseFromString(html, 'text/html');
        var fresh = doc.querySelector('.yr-table-panel');
        if (!fresh) { window.location.href = url; return; }   // e.g. session expired
        panel.innerHTML = fresh.innerHTML;
        panel.style.opacity = '';

        // Keep the top-bar "N records found" in step with the table.
        var freshSub = doc.querySelector('.topbar-subtitle');
        var curSub = document.querySelector('.topbar-subtitle');
        if (freshSub && curSub) { curSub.textContent = freshSub.textContent; }

        history.replaceState(null, '', url);                  // keeps the URL shareable
        if (window.yrInitScroll) { window.yrInitScroll(); }

        // Show or hide the Clear button to match the new filters.
        var hasFilter = new URLSearchParams(url.split('?')[1] || '').toString() !== '';
        var clearBtn = form.querySelector('.yr-search-group a.yr-btn-outline');
        if (clearBtn) { clearBtn.style.display = hasFilter ? '' : 'none'; }
      })
      .catch(function (err) {
        if (err.name === 'AbortError') { return; }
        panel.style.opacity = '';
      });
  }

  // Every letter typed updates the results (short pause so we don't send one request per keystroke).
  if (search) {
    search.addEventListener('input', function () {
      clearTimeout(timer);
      timer = setTimeout(load, 250);
    });
  }

  // Dropdowns and the checkbox update immediately.
  form.querySelectorAll('select, input[type="checkbox"]').forEach(function (el) {
    el.addEventListener('change', load);
  });

  // Enter or the Apply button also update in place.
  form.addEventListener('submit', function (e) {
    e.preventDefault();
    clearTimeout(timer);
    load();
  });
})();
</script>

<script src="<?= htmlspecialchars(BASE_URL) ?>/assets/js/modal_actions.js"></script>

<?php
// Realtime: shows a "New updates available -- Refresh" pill when youth records change.
// 'banner' mode on purpose: this page loads every record, and a silent background
// reload could wipe an open Add/Edit form or a duplicate warning.
live_refresh_script(['youth_records'], '#live-region', 'banner');
?>

</body>
</html>