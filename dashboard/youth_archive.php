<?php
declare(strict_types=1);

// Save as: dashboard/youth_archive.php

require_once __DIR__ . '/../config/app.php';
require_once __DIR__ . '/../includes/session_guard.php';
require_once __DIR__ . '/../includes/supabase_client.php';
require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/dashboard_layout.php';

require_role(['focal_person', 'head']);

$accessToken = $_SESSION['user']['access_token'] ?? '';
$h = static fn (?string $v): string => htmlspecialchars((string) $v, ENT_QUOTES);

$search = trim((string) ($_GET['search'] ?? ''));
$page = max(1, (int) ($_GET['page'] ?? 1));
$perPage = 10;

$result = supabase_select(
    $accessToken,
    'youth_archive',
    'select=id,full_name,barangay,age,mobile_number,record,archive_reason,archived_at&order=archived_at.desc&limit=5000'
);
$connectionError = ($result['ok'] ?? false) ? null : ($result['error'] ?? 'Could not load the archive.');
$rows = $result['rows'] ?? [];

if ($search !== '') {
    $needle = mb_strtolower($search);
    $rows = array_values(array_filter($rows, static function (array $r) use ($needle): bool {
        $rec = is_array($r['record'] ?? null) ? $r['record'] : [];
        $hay = mb_strtolower(($r['full_name'] ?? '') . ' ' . ($r['barangay'] ?? '') . ' ' . ($rec['address'] ?? '') . ' ' . ($r['mobile_number'] ?? ''));
        return mb_strpos($hay, $needle) !== false;
    }));
}

$total = count($rows);
$totalPages = max(1, (int) ceil($total / $perPage));
$page = min($page, $totalPages);
$pageRows = array_slice($rows, ($page - 1) * $perPage, $perPage);

$pageUrl = static function (int $p) use ($search): string {
    $q = array_filter(['search' => $search, 'page' => $p > 1 ? $p : ''], static fn ($v) => $v !== '');
    return htmlspecialchars(BASE_URL . '/dashboard/youth_archive.php' . ($q ? '?' . http_build_query($q) : ''));
};
$val = static fn ($v): string => ($v !== null && $v !== '') ? (string) $v : '—';

$activeNav = 'youth_records';
dashboard_header(
    'youth_records',
    'Archived Youth Records',
    $total . ' archived record' . ($total === 1 ? '' : 's'),
    ['/assets/css/youth_records.css']
);
?>

      <?php if ($connectionError): ?>
        <div class="panel" style="border-color:#f3c6c6; background:#fbe9eb; margin-bottom:1.5rem;">
          <p style="margin:0; font-size:0.85rem; color:#a90f21;">
            <strong>Could not load the archive.</strong> <?= $h($connectionError) ?>
            Make sure you ran <code>youth_archive.sql</code> in Supabase.
          </p>
        </div>
      <?php endif; ?>

      <div class="panel yr-filters-panel">
        <form method="get" class="yr-filters" action="<?= $h(BASE_URL) ?>/dashboard/youth_archive.php">
          <div class="yr-filters-row1">
            <input type="text" name="search" value="<?= $h($search) ?>" placeholder="Search by name, barangay, address, or mobile…" class="yr-search">
            <div class="yr-filters-actions">
              <button type="submit" class="yr-btn yr-btn-outline">Search</button>
              <?php if ($search !== ''): ?>
                <a class="yr-btn yr-btn-outline" href="<?= $h(BASE_URL) ?>/dashboard/youth_archive.php">Clear</a>
              <?php endif; ?>
              <a class="yr-btn yr-btn-primary" href="<?= $h(BASE_URL) ?>/dashboard/youth_records.php">← Back to Youth Records</a>
            </div>
          </div>
        </form>
      </div>

      <div class="panel yr-table-panel">
        <?php if (empty($pageRows)): ?>
          <p style="font-size:0.85rem; color:var(--ink-500); margin:0;">
            <?= $search !== '' ? 'No archived records match your search.' : 'No archived records yet. Youth are moved here automatically when they turn 31.' ?>
          </p>
        <?php else: ?>
          <div class="yr-table-scroll">
            <table class="yr-table">
              <thead>
                <tr>
                  <th>Full Name</th>
                  <th>Gender</th>
                  <th>Age at archive</th>
                  <th>Barangay</th>
                  <th>Address</th>
                  <th>Date of Birth</th>
                  <th>Classification</th>
                  <th>Employment</th>
                  <th>Mobile Number</th>
                  <th>Reason</th>
                  <th>Archived on</th>
                </tr>
              </thead>
              <tbody>
                <?php foreach ($pageRows as $r): ?>
                  <?php $rec = is_array($r['record'] ?? null) ? $r['record'] : []; ?>
                  <tr>
                    <td><span class="yr-name"><?= $h($r['full_name']) ?></span></td>
                    <td><?= $h($val($rec['sex'] ?? null)) ?></td>
                    <td><?= (int) ($r['age'] ?? 0) ?> yrs</td>
                    <td><?= $h($val($r['barangay'] ?? null)) ?></td>
                    <td><div class="yr-clamp" title="<?= $h($val($rec['address'] ?? null)) ?>"><?= $h($val($rec['address'] ?? null)) ?></div></td>
                    <td><?= $h(!empty($rec['date_of_birth']) ? date('M j, Y', (int) strtotime((string) $rec['date_of_birth'])) : '—') ?></td>
                    <td><span class="pill gray"><?= $h($val($rec['category'] ?? null)) ?></span></td>
                    <td><span class="pill gray"><?= $h($val($rec['employment_status'] ?? null)) ?></span></td>
                    <td><?= $h($val($r['mobile_number'] ?? null)) ?></td>
                    <td><span class="pill gold"><?= $h($val($r['archive_reason'] ?? null)) ?></span></td>
                    <td><?= $h(!empty($r['archived_at']) ? date('M j, Y', (int) strtotime((string) $r['archived_at'])) : '—') ?></td>
                  </tr>
                <?php endforeach; ?>
              </tbody>
            </table>
          </div>

          <?php if ($totalPages > 1): ?>
            <p style="text-align:center; font-size:0.78rem; color:var(--ink-500); margin:0.9rem 0 0.4rem;">
              Showing <?= ($page - 1) * $perPage + 1 ?>–<?= min($total, $page * $perPage) ?> of <?= $total ?> &middot; page <?= $page ?> of <?= $totalPages ?>
            </p>
            <div class="yr-pagination">
              <div class="yr-pagination-pill">
                <a class="yr-page-link yr-page-arrow<?= $page <= 1 ? ' is-disabled' : '' ?>" href="<?= $page <= 1 ? '#' : $pageUrl($page - 1) ?>" aria-label="Previous page">‹</a>
                <?php
                  $windowStart = (int) (floor(($page - 1) / 5) * 5) + 1;
                  $windowEnd = min($totalPages, $windowStart + 4);
                  for ($p = $windowStart; $p <= $windowEnd; $p++):
                ?>
                  <a class="yr-page-link <?= $p === $page ? 'is-active' : '' ?>" href="<?= $pageUrl($p) ?>"><?= $p ?></a>
                <?php endfor; ?>
                <a class="yr-page-link yr-page-arrow<?= $page >= $totalPages ? ' is-disabled' : '' ?>" href="<?= $page >= $totalPages ? '#' : $pageUrl($page + 1) ?>" aria-label="Next page">›</a>
              </div>
            </div>
          <?php endif; ?>
        <?php endif; ?>
      </div>

<?php dashboard_footer(); ?>
</body>
</html>