<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/app.php';
require_once __DIR__ . '/../includes/session_guard.php';
require_once __DIR__ . '/../includes/supabase_client.php';
require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/dashboard_layout.php';

require_role(['head']);

$accessToken = $_SESSION['user']['access_token'] ?? '';

/**
 * Live data from Supabase -- see the matching comment in
 * dashboard/focal.php. $connectionError surfaces the first real error
 * (unreachable host, missing schema, etc.) instead of hiding it.
 */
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

$staffResult = supabase_select(
    $accessToken,
    'profiles',
    'select=full_name,role,status&order=full_name.asc&limit=10'
);
$staff = array_map(static function (array $row): array {
    return [
        'name' => $row['full_name'] ?? '',
        'role' => ($row['role'] ?? '') === 'head' ? 'MSWDO Head' : 'Focal Person',
        'status' => ucfirst((string) ($row['status'] ?? 'active')),
    ];
}, $staffResult['rows']);
if (!$staffResult['ok'] && $connectionError === null) {
    $connectionError = $staffResult['error'];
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
      <?php if ($connectionError): ?>
        <div class="alert-banner" role="alert">
          <span class="alert-icon" aria-hidden="true">
            <svg width="15" height="15" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M10 2.5l8.2 14.2a1 1 0 0 1-.87 1.5H2.67a1 1 0 0 1-.87-1.5L10 2.5z"/><line x1="10" y1="8" x2="10" y2="11.5"/><circle cx="10" cy="14.3" r="0.9" fill="currentColor" stroke="none"/></svg>
          </span>
          <p>
            <strong>Showing partial or empty data.</strong>
            Couldn't reach Supabase or the dashboard schema isn't set up yet:
            <?= htmlspecialchars($connectionError) ?>.
            Run <code>sql/dashboard_schema.sql</code> in the Supabase SQL Editor if you haven't, and
            double-check <code>config/supabase.php</code>.
          </p>
        </div>
      <?php endif; ?>

      <div class="stat-grid">
        <div class="stat-card">
          <div class="stat-card-head">
            <span>Total Youth</span>
            <span class="stat-icon blue">
              <svg width="18" height="18" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"><circle cx="7" cy="6.5" r="3"/><path d="M2 17c0-3 2.2-5 5-5s5 2 5 5"/><circle cx="14.5" cy="5.5" r="2.2"/><path d="M12.8 8.8c.5-.2 1.1-.3 1.7-.3 2 0 3.8 1.7 3.8 4"/></svg>
            </span>
          </div>
          <p class="stat-value"><?= (int) $stats['total'] ?></p>
          <p class="stat-foot">All registered</p>
        </div>

        <div class="stat-card">
          <div class="stat-card-head">
            <span>In-School (ISY)</span>
            <span class="stat-icon green">
              <svg width="18" height="18" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"><path d="M10 3L2 7l8 4 8-4z"/><path d="M5 9v4c0 1.5 2.5 2.5 5 2.5s5-1 5-2.5V9"/></svg>
            </span>
          </div>
          <p class="stat-value"><?= (int) $stats['isy'] ?></p>
          <p class="stat-foot"><?= $stats['total'] > 0 ? round($stats['isy'] / $stats['total'] * 100) : 0 ?>% of total</p>
        </div>

        <div class="stat-card">
          <div class="stat-card-head">
            <span>Out-of-School (OSY)</span>
            <span class="stat-icon gold">
              <svg width="18" height="18" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"><circle cx="8" cy="6.5" r="3"/><path d="M3 17c0-3 2.2-5 5-5s5 2 5 5"/><line x1="14" y1="4" x2="18" y2="8"/><line x1="18" y1="4" x2="14" y2="8"/></svg>
            </span>
          </div>
          <p class="stat-value"><?= (int) $stats['osy'] ?></p>
          <p class="stat-foot"><?= $stats['total'] > 0 ? round($stats['osy'] / $stats['total'] * 100) : 0 ?>% of total</p>
        </div>

        <div class="stat-card">
          <div class="stat-card-head">
            <span>Active Programs</span>
            <span class="stat-icon blue">
              <svg width="18" height="18" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"><rect x="2.5" y="7" width="15" height="9" rx="1.3"/><path d="M7 7V5.5c0-.9.7-1.5 1.5-1.5h3c.8 0 1.5.6 1.5 1.5V7"/><line x1="2.5" y1="11" x2="17.5" y2="11"/></svg>
            </span>
          </div>
          <p class="stat-value"><?= (int) $stats['active_programs'] ?></p>
          <p class="stat-foot">Currently running</p>
        </div>

        <div class="stat-card">
          <div class="stat-card-head">
            <span>Staff Accounts</span>
            <span class="stat-icon green">
              <svg width="18" height="18" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"><path d="M10 2.5l6 2.2v5c0 4-2.6 6.8-6 7.8-3.4-1-6-3.8-6-7.8v-5z"/><circle cx="10" cy="8.6" r="1.7"/><path d="M7.2 13c.6-1.3 1.7-2 2.8-2s2.2.7 2.8 2"/></svg>
            </span>
          </div>
          <p class="stat-value"><?= (int) $stats['staff_accounts'] ?></p>
          <p class="stat-foot">MSWDO personnel</p>
        </div>

        <div class="stat-card">
          <div class="stat-card-head">
            <span>Unemployed</span>
            <span class="stat-icon red">
              <svg width="18" height="18" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"><circle cx="10" cy="10" r="7.5"/><path d="M10 6v4l3 2"/></svg>
            </span>
          </div>
          <p class="stat-value"><?= (int) $stats['unemployed'] ?></p>
          <p class="stat-foot">Seeking work</p>
        </div>
      </div>

      <div class="section-heading"><h2>Youth profile breakdown</h2></div>
      <div class="content-row">
        <div class="panel">
          <p class="panel-title">In-school vs. out-of-school</p>
          <p class="panel-sub">Share of the <?= (int) $stats['total'] ?> registered youth</p>
          <canvas id="isy-osy-chart" height="170" role="img" aria-label="Donut chart: <?= (int) $stats['isy'] ?> in-school youth, <?= (int) $stats['osy'] ?> out-of-school youth"></canvas>
        </div>

        <div class="panel">
          <p class="panel-title">Age bracket</p>
          <p class="panel-sub">Per the quarterly PSWDO reporting format</p>
          <?php foreach ($ageBrackets as $bracket => $count):
              $pct = $stats['total'] > 0 ? round($count / $stats['total'] * 100) : 0; ?>
            <div class="bracket-row">
              <span class="bracket-label"><?= htmlspecialchars($bracket) ?></span>
              <span class="bracket-track"><span class="bracket-fill" style="width: <?= $pct ?>%;"></span></span>
              <span class="bracket-count"><?= (int) $count ?></span>
            </div>
          <?php endforeach; ?>
        </div>
      </div>

      <div class="section-heading"><h2>Quick actions</h2></div>
      <div class="quick-actions">
        <a class="quick-action" href="#" aria-disabled="true" onclick="return false;">
          <span class="quick-action-icon">
            <svg width="17" height="17" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"><line x1="10" y1="4" x2="10" y2="16"/><line x1="4" y1="10" x2="16" y2="10"/></svg>
          </span>
          <span>
            <strong>Create staff account</strong>
            <span>Add a Focal Person or Head</span>
          </span>
        </a>
        <a class="quick-action" href="#" aria-disabled="true" onclick="return false;">
          <span class="quick-action-icon">
            <svg width="17" height="17" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><line x1="3" y1="17" x2="3" y2="9"/><line x1="9.5" y1="17" x2="9.5" y2="4"/><line x1="16" y1="17" x2="16" y2="11"/></svg>
          </span>
          <span>
            <strong>Review reports</strong>
            <span>Quarterly Youth Profile for PSWDO</span>
          </span>
        </a>
        <a class="quick-action" href="#" aria-disabled="true" onclick="return false;">
          <span class="quick-action-icon">
            <svg width="17" height="17" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><circle cx="10" cy="10" r="7"/><path d="M10 6v4l3 2"/></svg>
          </span>
          <span>
            <strong>View audit log</strong>
            <span>Every encode, update, and report</span>
          </span>
        </a>
      </div>

      <div class="content-row">
        <div class="panel">
          <div class="section-heading" style="margin-top:0;">
            <h2 style="font-size:0.95rem;">Recent activity</h2>
          </div>
          <?php if (empty($activity)): ?>
            <p class="empty-state">No activity logged yet.</p>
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

        <div class="panel">
          <div class="section-heading" style="margin-top:0;">
            <h2 style="font-size:0.95rem;">MSWDO staff</h2>
          </div>
          <?php if (empty($staff)): ?>
            <p class="empty-state">No staff profiles found.</p>
          <?php else: ?>
            <ul class="program-list">
              <?php foreach ($staff as $person): ?>
                <li class="program-item">
                  <span>
                    <span class="program-name"><?= htmlspecialchars($person['name']) ?></span><br>
                    <span class="program-meta"><?= htmlspecialchars($person['role']) ?></span>
                  </span>
                  <span class="pill <?= $person['status'] === 'Active' ? 'blue' : 'gold' ?>"><?= htmlspecialchars($person['status']) ?></span>
                </li>
              <?php endforeach; ?>
            </ul>
          <?php endif; ?>
        </div>
      </div>

      <p class="build-note">
        Stat cards, the age-bracket panel, the staff list, and recent activity are now live Supabase
        queries (see the top of this file and <code>sql/dashboard_schema.sql</code>). User Management is
        the next module worth building — it's what turns the staff list above into something you can
        actually create and deactivate accounts from, instead of a read-only view.
      </p>

<script src="https://cdnjs.cloudflare.com/ajax/libs/Chart.js/4.4.4/chart.umd.min.js"></script>
<script>
  var ctx = document.getElementById('isy-osy-chart');
  if (ctx && window.Chart) {
    new Chart(ctx, {
      type: 'doughnut',
      data: {
        labels: ['In-School (ISY)', 'Out-of-School (OSY)'],
        datasets: [{
          data: [<?= (int) $stats['isy'] ?>, <?= (int) $stats['osy'] ?>],
          backgroundColor: ['#0038a8', '#fcd116'],
          borderWidth: 0,
        }],
      },
      options: {
        cutout: '68%',
        plugins: { legend: { position: 'bottom', labels: { font: { family: "'Public Sans', sans-serif", size: 12 }, padding: 14 } } },
      },
    });
  }
</script>

<?php dashboard_footer(); ?>
</body>
</html>