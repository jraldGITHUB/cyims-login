<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/app.php';
require_once __DIR__ . '/../includes/session_guard.php';
require_once __DIR__ . '/../includes/supabase_client.php';
require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/dashboard_layout.php';

require_role(['focal_person']);

$accessToken = $_SESSION['user']['access_token'] ?? '';

// Display name for the hero banner greeting only -- falls back gracefully
// if the session doesn't carry a full_name/name field, so this never
// throws even if the auth payload shape changes.
$focalDisplayName = $_SESSION['user']['full_name']
    ?? $_SESSION['user']['name']
    ?? $_SESSION['user']['email']
    ?? 'MSWDO Staff';

$connectionError = null;

$statsResult = supabase_get_dashboard_stats($accessToken);
$stats = $statsResult['stats'];
if (!$statsResult['ok']) {
    $connectionError = $statsResult['error'];
}

$ageBrackets = [
    '15-17' => $stats['age_15_17'],
    '18-24' => $stats['age_18_24'],
    '25-30' => $stats['age_25_30'],
];

// ---- Youth per barangay ----
// Same list as LIBONA_BARANGAYS in youth_records.php, so every barangay shows
// up -- even with 0 youth. Anything typed differently (e.g. from an import) is
// matched ignoring upper/lower case; unknown names get their own row; a blank
// barangay is counted under "Not set".
// Only the short id + barangay columns are read, in keyset-paged chunks (the
// same way youth_records.php does it), so it stays fast with 1,000+ records.
$libonaBarangays = [
    'Capihan', 'Crossing', 'Gango', 'Kiliog', 'Kinawe', 'Laturan', 'Maambong',
    'Nangka', 'Palabucan', 'Poblacion', 'Pongol', 'San Jose', 'Santa Fe', 'Sil-ipon',
];
$brgyLookup = array_change_key_case(array_combine($libonaBarangays, $libonaBarangays), CASE_LOWER);
$brgyCounts = array_fill_keys($libonaBarangays, 0);
$brgyNotSet = 0;
$brgyChunk = 500;
$brgyLastId = null;
for ($brgyRound = 0; $brgyRound < 5000; $brgyRound++) {
    $brgyQuery = 'select=id,barangay&order=id.asc&limit=' . $brgyChunk;
    if ($brgyLastId !== null) {
        $brgyQuery .= '&id=gt.' . urlencode((string) $brgyLastId);
    }
    $brgyResult = supabase_select($accessToken, 'youth_records', $brgyQuery);
    if (!($brgyResult['ok'] ?? false)) {
        if ($connectionError === null) {
            $connectionError = $brgyResult['error'] ?? 'Could not load the barangay totals.';
        }
        break;
    }
    $brgyRows = $brgyResult['rows'] ?? [];
    if (empty($brgyRows)) {
        break;
    }
    foreach ($brgyRows as $brgyRow) {
        $b = trim((string) ($brgyRow['barangay'] ?? ''));
        if ($b === '') {
            $brgyNotSet++;
            continue;
        }
        $brgyName = $brgyLookup[mb_strtolower($b)] ?? $b;
        $brgyCounts[$brgyName] = ($brgyCounts[$brgyName] ?? 0) + 1;
    }
    $brgyLastId = (string) end($brgyRows)['id'];
    if (count($brgyRows) < $brgyChunk) {
        break;
    }
}
// Biggest barangay first; ties A-Z.
$barangayRows = [];
foreach ($brgyCounts as $brgyName => $brgyCount) {
    $barangayRows[] = ['name' => (string) $brgyName, 'count' => (int) $brgyCount];
}
usort($barangayRows, static function (array $a, array $b): int {
    return $b['count'] <=> $a['count'] ?: strcasecmp($a['name'], $b['name']);
});
$brgyTotal = array_sum(array_column($barangayRows, 'count')) + $brgyNotSet;
$brgyMax = max(1, ...array_column($barangayRows, 'count'));

$programsResult = supabase_select(
    $accessToken,
    'training_programs',
    'select=name,status,slots,start_date&order=start_date.asc&limit=6'
);
$programs = array_map(static function (array $row): array {
    $slots = (int) ($row['slots'] ?? 0);
    $scheduleLabel = '—';
    if (!empty($row['start_date'])) {
        $ts = strtotime((string) $row['start_date']);
        if ($ts !== false) {
            $scheduleLabel = ($ts > time() ? 'Starts ' : 'Started ') . date('M j, Y', $ts);
        }
    }
    return [
        'name' => $row['name'] ?? '',
        'status' => $row['status'] ?? 'Upcoming',
        'slots' => $slots,
        'schedule' => $scheduleLabel,
    ];
}, $programsResult['rows']);
if (!$programsResult['ok'] && $connectionError === null) {
    $connectionError = $programsResult['error'];
}

$activityResult = supabase_select(
    $accessToken,
    'activity_log',
    'select=action,color,created_at&order=created_at.desc&limit=5'
);
$activity = array_map(static function (array $row): array {
    return [
        'color' => $row['color'] ?? 'blue',
        'text' => $row['action'] ?? '',
        'time' => relative_time((string) ($row['created_at'] ?? 'now')),
    ];
}, $activityResult['rows']);
if (!$activityResult['ok'] && $connectionError === null) {
    $connectionError = $activityResult['error'];
}

$activeNav = 'dashboard';
dashboard_header('dashboard', 'Dashboard', 'Municipal Social Welfare and Development Office');
?>

      <div class="hero-banner">
        <div
          class="hero-photo-wrap"
          style="background-image: linear-gradient(90deg, rgba(11,42,99,.88) 15%, rgba(15,52,128,.25) 70%), url('<?= htmlspecialchars(BASE_URL) ?>/assets/images/Libona-lgu.png');"
        ></div>
        <div class="hero-content">
          <p class="hero-eyebrow">Good day,</p>
          <p class="hero-name"><?= htmlspecialchars((string) $focalDisplayName) ?></p>
          <p class="hero-office">Municipal Social Welfare and Development Office</p>
          <p class="hero-tagline">Together for a stronger, healthier, and more empowered youth in our community.</p>
        </div>
      </div>

      <?php if ($connectionError): ?>
        <div class="panel" style="border-color:#f3c6c6; background:#fbe9eb; margin-bottom:1.5rem;">
          <p style="margin:0; font-size:0.85rem; color:#a90f21;">
            <strong>Showing partial or empty data.</strong>
            <?= htmlspecialchars($connectionError) ?>
          </p>
        </div>
      <?php endif; ?>

      <div class="stat-grid">
        <div class="stat-card">
          <div class="stat-card-head">
            <span>Total Youth</span>
            <span class="stat-icon blue">
              <svg width="18" height="18" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="7" cy="6.5" r="3"/><path d="M2 17c0-3 2.2-5 5-5s5 2 5 5"/><circle cx="14.5" cy="5.5" r="2.2"/><path d="M12.8 8.8c.5-.2 1.1-.3 1.7-.3 2 0 3.8 1.7 3.8 4"/></svg>
            </span>
          </div>
          <p class="stat-value"><?= number_format((int) $stats['total']) ?></p>
          <p class="stat-foot">All registered</p>
        </div>

        <div class="stat-card">
          <div class="stat-card-head">
            <span>In-School (ISY)</span>
            <span class="stat-icon green">
              <svg width="18" height="18" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M10 3L2 7l8 4 8-4z"/><path d="M5 9v4c0 1.5 2.5 2.5 5 2.5s5-1 5-2.5V9"/></svg>
            </span>
          </div>
          <p class="stat-value"><?= number_format((int) $stats['isy']) ?></p>
          <p class="stat-foot"><?= $stats['total'] > 0 ? round($stats['isy'] / $stats['total'] * 100) : 0 ?>% of total</p>
        </div>

        <div class="stat-card">
          <div class="stat-card-head">
            <span>Out-of-School (OSY)</span>
            <span class="stat-icon gold">
              <svg width="18" height="18" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="8" cy="6.5" r="3"/><path d="M3 17c0-3 2.2-5 5-5s5 2 5 5"/><line x1="14" y1="4" x2="18" y2="8"/><line x1="18" y1="4" x2="14" y2="8"/></svg>
            </span>
          </div>
          <p class="stat-value"><?= number_format((int) $stats['osy']) ?></p>
          <p class="stat-foot"><?= $stats['total'] > 0 ? round($stats['osy'] / $stats['total'] * 100) : 0 ?>% of total</p>
        </div>

        <div class="stat-card">
          <div class="stat-card-head">
            <span>Active Programs</span>
            <span class="stat-icon purple">
              <svg width="18" height="18" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="2.5" y="7" width="15" height="9" rx="1.3"/><path d="M7 7V5.5c0-.9.7-1.5 1.5-1.5h3c.8 0 1.5.6 1.5 1.5V7"/><line x1="2.5" y1="11" x2="17.5" y2="11"/></svg>
            </span>
          </div>
          <p class="stat-value"><?= number_format((int) $stats['active_programs']) ?></p>
          <p class="stat-foot">Currently running</p>
        </div>

        <div class="stat-card">
          <div class="stat-card-head">
            <span>Employed</span>
            <span class="stat-icon pink">
              <svg width="18" height="18" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="10" cy="10" r="7.5"/><path d="M6.5 10.3l2.3 2.3 4.7-5"/></svg>
            </span>
          </div>
          <p class="stat-value"><?= number_format((int) $stats['employed']) ?></p>
          <p class="stat-foot">Youth with work</p>
        </div>

        <div class="stat-card">
          <div class="stat-card-head">
            <span>Unemployed</span>
            <span class="stat-icon red">
              <svg width="18" height="18" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="10" cy="10" r="7.5"/><path d="M10 6v4l3 2"/></svg>
            </span>
          </div>
          <p class="stat-value"><?= number_format((int) $stats['unemployed']) ?></p>
          <p class="stat-foot">Seeking work</p>
        </div>
      </div>

      <div class="content-row">
        <div class="panel">
          <p class="panel-title">
            <svg width="16" height="16" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="10" cy="7" r="3"/><path d="M4 17c0-3.5 2.7-6 6-6s6 2.5 6 6"/></svg>
            Youth profile breakdown
          </p>
          <p class="panel-sub">Share of the <?= number_format((int) $stats['total']) ?> registered youth</p>
          <?php
          $isy = (int) $stats['isy'];
          $osy = (int) $stats['osy'];
          $employed = (int) $stats['employed'];
          $unemployed = (int) $stats['unemployed'];
          $totalYouth = (int) $stats['total'];
          $total = $isy + $osy;
          $isyPct = $total > 0 ? round($isy / $total * 100) : 0;
          $osyPct = 100 - $isyPct;
          ?>
          <?php if ($total === 0): ?>
            <div class="empty-state"><p>No youth data yet.</p></div>
          <?php else: ?>
            <div class="dash-donut-wrap">
              <svg class="dash-donut" viewBox="0 0 120 120" aria-label="<?= $isyPct ?>% ISY, <?= $osyPct ?>% OSY">
                <?php
                  $r = 46; $cx = 60; $cy = 60;
                  $circ = 2 * M_PI * $r;
                  $isyLen = $total > 0 ? ($isy / $total) * $circ : 0;
                  $osyLen = $circ - $isyLen;
                ?>
                <circle cx="<?= $cx ?>" cy="<?= $cy ?>" r="<?= $r ?>" fill="none" stroke="#fcd116" stroke-width="18" />
                <circle cx="<?= $cx ?>" cy="<?= $cy ?>" r="<?= $r ?>" fill="none" stroke="#0038a8" stroke-width="18"
                  stroke-dasharray="<?= round($isyLen, 2) ?> <?= round($osyLen, 2) ?>"
                  stroke-dashoffset="<?= round($circ / 4, 2) ?>" />
                <text x="<?= $cx ?>" y="<?= $cy - 5 ?>" text-anchor="middle" class="dash-donut-val"><?= number_format($totalYouth) ?></text>
                <text x="<?= $cx ?>" y="<?= $cy + 13 ?>" text-anchor="middle" class="dash-donut-lbl">Total Youth</text>
              </svg>
              <ul class="legend-list">
                <li class="legend-row">
                  <span class="legend-dot" style="background:#0038a8;"></span>
                  <span class="legend-label">In-school (ISY)</span>
                  <span class="legend-count"><?= number_format($isy) ?></span>
                  <span class="legend-pct"><?= $isyPct ?>%</span>
                </li>
                <li class="legend-row">
                  <span class="legend-dot" style="background:#fcd116;"></span>
                  <span class="legend-label">Out-of-school (OSY)</span>
                  <span class="legend-count"><?= number_format($osy) ?></span>
                  <span class="legend-pct"><?= $osyPct ?>%</span>
                </li>
                <li class="legend-row">
                  <span class="legend-dot" style="background:#c72f6c;"></span>
                  <span class="legend-label">Employed</span>
                  <span class="legend-count"><?= number_format($employed) ?></span>
                  <span class="legend-pct"><?= $totalYouth > 0 ? round($employed / $totalYouth * 100) : 0 ?>%</span>
                </li>
                <li class="legend-row">
                  <span class="legend-dot" style="background:#ce1126;"></span>
                  <span class="legend-label">Unemployed</span>
                  <span class="legend-count"><?= number_format($unemployed) ?></span>
                  <span class="legend-pct"><?= $totalYouth > 0 ? round($unemployed / $totalYouth * 100) : 0 ?>%</span>
                </li>
              </ul>
            </div>
          <?php endif; ?>
        </div>

        <div class="panel">
          <p class="panel-title">
            <svg width="16" height="16" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="3" y="4" width="14" height="13" rx="1.5"/><path d="M3 8h14"/><path d="M7 2.5v3M13 2.5v3"/></svg>
            Age bracket
          </p>
          <p class="panel-sub">Per the quarterly PSWDO reporting format</p>
          <?php foreach ($ageBrackets as $bracket => $count):
              $pct = $stats['total'] > 0 ? round($count / $stats['total'] * 100) : 0; ?>
            <div class="bracket-row">
              <span class="bracket-label"><?= htmlspecialchars($bracket) ?></span>
              <span class="bracket-track"><span class="bracket-fill" style="width: <?= $pct ?>%;"></span></span>
              <span class="bracket-count"><?= number_format((int) $count) ?></span>
            </div>
          <?php endforeach; ?>
        </div>
      </div>

      <!-- ===== Youth per barangay: total number of youth in each barangay ===== -->
      <style>
        .brgy-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(min(320px, 100%), 1fr)); gap: 0.15rem 2rem; }
        .brgy-grid .bracket-label { flex: 0 0 6.5rem; width: 6.5rem; white-space: nowrap; }
        .brgy-grid .bracket-row.is-empty { opacity: 0.55; }
      </style>
      <div class="panel" style="margin-bottom:1.5rem;">
        <p class="panel-title">
          <svg width="16" height="16" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M10 17s6-5.2 6-9.5A6 6 0 004 7.5C4 11.8 10 17 10 17z"/><circle cx="10" cy="7.5" r="2"/></svg>
          Youth per barangay
        </p>
        <p class="panel-sub"><?= number_format((int) $brgyTotal) ?> registered youth across <?= count($barangayRows) ?> barangays</p>
        <div class="brgy-grid">
          <?php foreach ($barangayRows as $brgy):
              $brgyWidth = (int) round($brgy['count'] / $brgyMax * 100);
              $brgyShare = $brgyTotal > 0 ? round($brgy['count'] / $brgyTotal * 100, 1) : 0; ?>
            <div class="bracket-row<?= $brgy['count'] === 0 ? ' is-empty' : '' ?>" title="<?= htmlspecialchars($brgy['name']) ?>: <?= (int) $brgy['count'] ?> youth (<?= $brgyShare ?>%)">
              <span class="bracket-label"><?= htmlspecialchars($brgy['name']) ?></span>
              <span class="bracket-track"><span class="bracket-fill" style="width: <?= $brgyWidth ?>%;"></span></span>
              <span class="bracket-count"><?= number_format((int) $brgy['count']) ?></span>
            </div>
          <?php endforeach; ?>
          <?php if ($brgyNotSet > 0): ?>
            <div class="bracket-row is-empty" title="Youth records with no barangay filled in">
              <span class="bracket-label">Not set</span>
              <span class="bracket-track"><span class="bracket-fill" style="width: <?= (int) round($brgyNotSet / $brgyMax * 100) ?>%;"></span></span>
              <span class="bracket-count"><?= number_format($brgyNotSet) ?></span>
            </div>
          <?php endif; ?>
        </div>
      </div>

      <div class="section-heading"><h2>Quick actions</h2></div>
      <div class="quick-actions">
        <a class="quick-action" href="<?= htmlspecialchars(BASE_URL) ?>/dashboard/youth_records.php?add=1">
          <span class="quick-action-icon">
            <svg width="17" height="17" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" aria-hidden="true"><line x1="10" y1="4" x2="10" y2="16"/><line x1="4" y1="10" x2="16" y2="10"/></svg>
          </span>
          <span>
            <strong>Add youth record</strong>
            <span>Encode a new profile</span>
          </span>
        </a>
        <a class="quick-action" href="<?= htmlspecialchars(BASE_URL) ?>/dashboard/training_programs.php">
          <span class="quick-action-icon">
            <svg width="17" height="17" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="2.5" y="7" width="15" height="9" rx="1.3"/><path d="M7 7V5.5c0-.9.7-1.5 1.5-1.5h3c.8 0 1.5.6 1.5 1.5V7"/></svg>
          </span>
          <span>
            <strong>Training programs</strong>
            <span>View and manage programs</span>
          </span>
        </a>
        <a class="quick-action" href="<?= htmlspecialchars(BASE_URL) ?>/dashboard/youth_recommend.php">
          <span class="quick-action-icon">
            <svg width="17" height="17" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="10" cy="10" r="7"/><circle cx="10" cy="10" r="3.4"/></svg>
          </span>
          <span>
            <strong>Run recommendation</strong>
            <span>Match youth to programs</span>
          </span>
        </a>
      </div>

      <div class="content-row">
        <div class="panel">
          <div class="section-heading" style="margin-top:0;">
            <h2 style="font-size:0.95rem;">
              <svg width="15" height="15" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="10" cy="10" r="7.5"/><path d="M10 6v4l3 2"/></svg>
              Recent activity
            </h2>
          </div>
          <?php if (empty($activity)): ?>
            <div class="empty-state">
              <svg width="28" height="28" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"><circle cx="10" cy="10" r="7.5"/><path d="M10 6v4l3 2"/></svg>
              <p>No activity logged yet.</p>
            </div>
          <?php else: ?>
            <ul class="activity-list">
              <?php foreach ($activity as $item): ?>
                <li class="activity-item">
                  <span class="activity-dot <?= htmlspecialchars($item['color']) ?>"></span>
                  <span class="activity-text">
                    <p><?= htmlspecialchars($item['text']) ?></p>
                    <span><?= htmlspecialchars($item['time']) ?></span>
                  </span>
                </li>
              <?php endforeach; ?>
            </ul>
          <?php endif; ?>
        </div>

        <div class="panel yr-table-panel">
          <div class="section-heading" style="margin:0; padding:1.3rem 1.4rem 0;">
            <h2 style="font-size:0.95rem;">
              <svg width="15" height="15" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M10 3L2 7l8 4 8-4z"/><path d="M5 9v4c0 1.5 2.5 2.5 5 2.5s5-1 5-2.5V9"/></svg>
              Training programs
            </h2>
            <a href="<?= htmlspecialchars(BASE_URL) ?>/dashboard/training_programs.php">View all</a>
          </div>
          <?php if (empty($programs)): ?>
            <div class="empty-state">
              <svg width="28" height="28" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"><rect x="2.5" y="7" width="15" height="9" rx="1.3"/><path d="M7 7V5.5c0-.9.7-1.5 1.5-1.5h3c.8 0 1.5.6 1.5 1.5V7"/><line x1="2.5" y1="11" x2="17.5" y2="11"/></svg>
              <p>No training programs added yet.</p>
            </div>
          <?php else: ?>
            <div class="yr-table-scroll">
              <table class="yr-table">
                <thead>
                  <tr>
                    <th>Program</th>
                    <th>Schedule</th>
                    <th>Slots</th>
                    <th>Status</th>
                  </tr>
                </thead>
                <tbody>
                  <?php foreach ($programs as $program): ?>
                    <tr>
                      <td class="yr-name"><?= htmlspecialchars($program['name']) ?></td>
                      <td class="program-meta"><?= htmlspecialchars($program['schedule']) ?></td>
                      <td><?= number_format($program['slots']) ?></td>
                      <td>
                        <span class="pill <?= $program['status'] === 'Active' ? 'blue' : ($program['status'] === 'Completed' ? 'green' : 'gold') ?>"><?= htmlspecialchars($program['status']) ?></span>
                      </td>
                    </tr>
                  <?php endforeach; ?>
                </tbody>
              </table>
            </div>
          <?php endif; ?>
        </div>
      </div>

<?php dashboard_footer(); ?>
</body>
</html>