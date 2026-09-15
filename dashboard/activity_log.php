<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/app.php';
require_once __DIR__ . '/../includes/session_guard.php';
require_once __DIR__ . '/../includes/supabase_client.php';
require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/dashboard_layout.php';

// Both roles can view the log -- same access as the dashboard panel this
// page expands on ("Recent activity" is visible to both focal_person and
// head today).
require_role(['focal_person', 'head']);

$accessToken = $_SESSION['user']['access_token'] ?? '';

$connectionError = null;

// ---- Filters, in the URL so they're bookmarkable/shareable -- same
// pattern youth_records.php uses. ----
$search = trim((string) ($_GET['search'] ?? ''));
$colorFilter = trim((string) ($_GET['color'] ?? ''));
$userFilter = trim((string) ($_GET['user'] ?? ''));
$page = max(1, (int) ($_GET['page'] ?? 1));
$perPage = 15;

// ---- Load a generous batch and filter/paginate in PHP -- same
// "fine at municipal scale" approach youth_records.php uses, and avoids
// depending on PostgREST's exact-count header, which nothing else in
// this codebase currently uses. If this table ever grows into the tens
// of thousands of rows, swap this for server-side filtering + a count
// RPC the same way youth_records.php's own comment already flags for
// its own data. ----
$activityResult = supabase_select(
    $accessToken,
    'activity_log',
    'select=action,color,created_at,actor_name&order=created_at.desc&limit=1000'
);
$allActivity = $activityResult['rows'];
if (!$activityResult['ok']) {
    $connectionError = $activityResult['error'];
}

// Color options for the filter dropdown, derived from whatever colors
// actually appear in the data -- never a hardcoded list, so it can't
// drift out of sync with what dashboard/focal.php and dashboard/head.php
// actually log.
$colorOptions = array_values(array_unique(array_filter(array_map(
    static fn(array $r): string => (string) ($r['color'] ?? ''),
    $allActivity
))));
sort($colorOptions);

// Same derive-from-real-data approach for the User filter -- whoever
// has actually logged an action shows up here, nothing hardcoded.
$userOptions = array_values(array_unique(array_filter(array_map(
    static fn(array $r): string => (string) ($r['actor_name'] ?? ''),
    $allActivity
))));
sort($userOptions);

$filtered = array_values(array_filter($allActivity, static function (array $r) use ($search, $colorFilter, $userFilter): bool {
    if ($search !== '') {
        // Matches either what happened OR who did it, so typing a
        // staff member's name in the main search box works the same
        // way as picking them from the User dropdown.
        $haystack = strtolower(($r['action'] ?? '') . ' ' . ($r['actor_name'] ?? ''));
        if (stripos($haystack, strtolower($search)) === false) {
            return false;
        }
    }
    if ($colorFilter !== '' && (string) ($r['color'] ?? '') !== $colorFilter) {
        return false;
    }
    if ($userFilter !== '' && (string) ($r['actor_name'] ?? '') !== $userFilter) {
        return false;
    }
    return true;
}));

$totalFound = count($filtered);
$totalPages = max(1, (int) ceil($totalFound / $perPage));
$page = min($page, $totalPages);

$pageRows = array_map(static function (array $row): array {
    $createdAt = (string) ($row['created_at'] ?? '');
    $ts = $createdAt !== '' ? strtotime($createdAt) : false;
    return [
        'color' => $row['color'] ?? 'blue',
        'actor' => ($row['actor_name'] ?? '') !== '' ? $row['actor_name'] : 'Unknown user',
        'text' => $row['action'] ?? '',
        'time' => relative_time($createdAt !== '' ? $createdAt : 'now'),
        'full_date' => $ts !== false ? date('M j, Y \a\t g:i A', $ts) : '—',
    ];
}, array_slice($filtered, ($page - 1) * $perPage, $perPage));

function alog_query_string(array $overrides = []): string
{
    $params = array_merge($_GET, $overrides);
    $params = array_filter($params, static fn($v) => $v !== '' && $v !== null);
    return '?' . http_build_query($params);
}

$activeNav = 'activity_log';
$subtitle = (int) $totalFound . ' logged event' . ($totalFound === 1 ? '' : 's');
dashboard_header('activity_log', 'Activity Log', $subtitle, ['/assets/css/activity_log.css']);
?>

      <?php if ($connectionError): ?>
        <div class="panel" style="border-color:#f3c6c6; background:#fbe9eb; margin-bottom:1.5rem;">
          <p style="margin:0; font-size:0.85rem; color:#a90f21;">
            <strong>Showing partial or empty data.</strong>
            <?= htmlspecialchars($connectionError) ?>
          </p>
        </div>
      <?php endif; ?>

      <div class="panel yr-filters-panel">
        <form method="get" class="yr-filters" action="<?= htmlspecialchars(BASE_URL) ?>/dashboard/activity_log.php">
          <div class="yr-filters-row1">
            <input type="text" name="search" value="<?= htmlspecialchars($search) ?>" placeholder="Search by activity or user…" class="yr-search">
          </div>
          <div class="yr-filters-row2">
            <select name="user">
              <option value="">All users</option>
              <?php foreach ($userOptions as $u): ?>
                <option value="<?= htmlspecialchars($u) ?>" <?= $userFilter === $u ? 'selected' : '' ?>><?= htmlspecialchars($u) ?></option>
              <?php endforeach; ?>
            </select>
            <select name="color">
              <option value="">All types</option>
              <?php foreach ($colorOptions as $c): ?>
                <option value="<?= htmlspecialchars($c) ?>" <?= $colorFilter === $c ? 'selected' : '' ?>><?= htmlspecialchars(ucfirst($c)) ?></option>
              <?php endforeach; ?>
            </select>
            <button type="submit" class="yr-btn yr-btn-outline">Apply filters</button>
            <?php if ($search !== '' || $colorFilter !== '' || $userFilter !== ''): ?>
              <a class="yr-btn yr-btn-outline" href="<?= htmlspecialchars(BASE_URL) ?>/dashboard/activity_log.php">Clear</a>
            <?php endif; ?>
          </div>
        </form>
      </div>

      <div class="panel">
        <?php if (empty($pageRows)): ?>
          <div class="empty-state">
            <svg width="28" height="28" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"><circle cx="10" cy="10" r="7.5"/><path d="M10 6v4l3 2"/></svg>
            <p><?= $totalFound === 0 && $search === '' && $colorFilter === '' ? 'No activity logged yet.' : 'No activity matches your search or filters.' ?></p>
          </div>
        <?php else: ?>
          <ul class="activity-list">
            <?php foreach ($pageRows as $item): ?>
              <li class="activity-item">
                <span class="activity-dot <?= htmlspecialchars($item['color']) ?>"></span>
                <span class="activity-text">
                  <p><strong class="activity-actor"><?= htmlspecialchars($item['actor']) ?></strong><?= htmlspecialchars($item['text']) ?></p>
                  <span title="<?= htmlspecialchars($item['full_date']) ?>"><?= htmlspecialchars($item['time']) ?></span>
                </span>
              </li>
            <?php endforeach; ?>
          </ul>

          <?php if ($totalPages > 1): ?>
            <!-- Nested inside a normally-padded .panel (not a flush
                 .yr-table-panel like youth_records.php uses), so the
                 left/right padding is zeroed here to avoid doubling up
                 with the panel's own padding -- only the top
                 spacing/divider from .yr-pagination is kept. -->
            <div class="yr-pagination" style="padding: 1rem 0 0;">
              <div class="yr-pagination-pill">
                <a
                  class="yr-page-link yr-page-arrow<?= $page <= 1 ? ' is-disabled' : '' ?>"
                  href="<?= $page <= 1 ? '#' : htmlspecialchars(alog_query_string(['page' => $page - 1])) ?>"
                  aria-label="Previous page"
                  <?= $page <= 1 ? 'aria-disabled="true" tabindex="-1"' : '' ?>
                >‹</a>
                <?php for ($p = 1; $p <= $totalPages; $p++): ?>
                  <a class="yr-page-link <?= $p === $page ? 'is-active' : '' ?>" href="<?= htmlspecialchars(alog_query_string(['page' => $p])) ?>"><?= $p ?></a>
                <?php endfor; ?>
                <a
                  class="yr-page-link yr-page-arrow<?= $page >= $totalPages ? ' is-disabled' : '' ?>"
                  href="<?= $page >= $totalPages ? '#' : htmlspecialchars(alog_query_string(['page' => $page + 1])) ?>"
                  aria-label="Next page"
                  <?= $page >= $totalPages ? 'aria-disabled="true" tabindex="-1"' : '' ?>
                >›</a>
              </div>
            </div>
          <?php endif; ?>
        <?php endif; ?>
      </div>

<?php dashboard_footer(); ?>
</body>
</html>
