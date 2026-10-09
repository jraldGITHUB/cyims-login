<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/app.php';
require_once __DIR__ . '/../includes/session_guard.php';
require_once __DIR__ . '/../includes/supabase_client.php';
require_once __DIR__ . '/youth_layout.php';

require_role(['youth']);

$accessToken = $_SESSION['user']['access_token'] ?? '';
$displayName = $_SESSION['user']['name'] ?? 'there';

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
$csrfToken = $_SESSION['csrf_token'];

$flashError = $_SESSION['flash_error'] ?? null;
$flashSuccess = $_SESSION['flash_success'] ?? null;
unset($_SESSION['flash_error'], $_SESSION['flash_success']);

// ---- Load this youth's own data (RLS scopes both to the signed-in youth) ----
// The history comes from get_my_invitation_history() (sql/youth_invitation_history.sql):
// a SECURITY DEFINER function that returns only THIS youth's past invitations
// (accepted / declined / cancelled) already joined with the program name.
[$youthRaw, $historyRaw] = supabase_request_multi([
    ['method' => 'GET', 'path' => '/rest/v1/youth_records?select=full_name,barangay,category,employment_status', 'headers' => ['Authorization: Bearer ' . $accessToken]],
    ['method' => 'POST', 'path' => '/rest/v1/rpc/get_my_invitation_history', 'headers' => ['Authorization: Bearer ' . $accessToken, 'Content-Type: application/json'], 'body' => []],
]);

$youthResult = supabase_select_shape($youthRaw);
$youth = $youthResult['rows'][0] ?? null;

$historyResult = supabase_select_shape($historyRaw);
// null = couldn't be loaded (e.g. the SQL hasn't been run yet) -> shown as a calm message,
// never an error that blocks the rest of the page.
$history = ($historyResult['ok'] ?? false) ? ($historyResult['rows'] ?? []) : null;

/** Times are stored in UTC; show them in Philippine time whatever the server's timezone is. */
function settings_ph_time(?string $timestamp): string
{
    if ($timestamp === null || $timestamp === '' || strtotime($timestamp) === false) {
        return '';
    }
    return (new DateTimeImmutable('@' . strtotime($timestamp)))
        ->setTimezone(new DateTimeZone('Asia/Manila'))
        ->format('M j, Y');
}

$statusLabels = [
    'accepted' => ['Joined', 'is-joined'],
    'declined' => ['Declined', 'is-declined'],
    'cancelled' => ['Cancelled by MSWDO', 'is-cancelled'],
];

youth_header('Settings', $displayName);
?>

<script src="<?= htmlspecialchars(BASE_URL) ?>/youth_dashboard/youth_prefs.js"></script>

<div class="yd-page-head">
  <a class="yd-back-link" href="<?= htmlspecialchars(BASE_URL) ?>/youth_dashboard/dashboard.php">&larr; Back to dashboard</a>
  <h1>Settings</h1>
  <p>Change your password, choose a text size that's easy to read, and look back at your invitations.</p>
</div>

<?php if ($flashSuccess): ?>
  <div class="flash flash-success" role="status"><?= htmlspecialchars($flashSuccess) ?></div>
<?php endif; ?>
<?php if ($flashError): ?>
  <div class="flash flash-error" role="alert"><?= htmlspecialchars($flashError) ?></div>
<?php endif; ?>

<div class="yd-settings-grid">

  <!-- ===== Left column: account + password ===== -->
  <div class="yd-settings-col">

    <!-- ===== My account (read-only) ===== -->
    <div class="yd-panel">
      <p class="yd-panel-title">My account</p>
      <p class="yd-panel-sub">What MSWDO has on file for you.</p>
      <?php if ($youth === null): ?>
        <p class="yd-empty">Your details couldn't be loaded right now. Please try again in a moment.</p>
      <?php else: ?>
        <ul class="yd-info-list">
          <li><span class="label">Name</span><span class="value"><?= htmlspecialchars((string) ($youth['full_name'] ?? '—')) ?></span></li>
          <li><span class="label">Barangay</span><span class="value"><?= htmlspecialchars((string) ($youth['barangay'] ?? '—')) ?></span></li>
          <li><span class="label">Classification</span><span class="value"><?= htmlspecialchars((string) (($youth['category'] ?? '') !== '' ? $youth['category'] : '—')) ?></span></li>
          <li><span class="label">Employment</span><span class="value"><?= htmlspecialchars((string) (($youth['employment_status'] ?? '') !== '' ? $youth['employment_status'] : '—')) ?></span></li>
        </ul>
      <?php endif; ?>
      <p class="yd-readonly-note">Something wrong, or your mobile number changed? Ask your MSWDO focal person to update it.</p>
    </div>

    <!-- ===== Change password ===== -->
    <div class="yd-panel" id="password">
      <p class="yd-panel-title">Change password</p>
      <p class="yd-panel-sub">Pick something only you would know &mdash; not your name or birthday.</p>

      <form method="post" id="pw-form" action="<?= htmlspecialchars(BASE_URL) ?>/youth_dashboard/change_password_process.php" novalidate>
        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
        <input type="hidden" name="from" value="settings">

        <div class="yd-field">
          <label for="new_password">New password</label>
          <input type="password" id="new_password" name="new_password"
                 autocomplete="new-password" required minlength="6" placeholder="At least 6 characters">
        </div>

        <div class="yd-field">
          <label for="confirm_password">Confirm new password</label>
          <input type="password" id="confirm_password" name="confirm_password"
                 autocomplete="new-password" required minlength="6" placeholder="Type it again">
        </div>

        <label class="yd-check"><input type="checkbox" id="pw-show"> Show passwords</label>
        <p class="yd-field-hint" id="pw-hint" aria-live="polite">At least 6 characters.</p>

        <button type="submit" class="yd-save-btn">Save new password</button>
      </form>
    </div>

  </div>

  <!-- ===== Right column: text size + history ===== -->
  <div class="yd-settings-col">

    <!-- ===== Text size (this device only) ===== -->
    <div class="yd-panel">
      <p class="yd-panel-title">Text size</p>
      <p class="yd-panel-sub">Make everything bigger if it's hard to read. Saved on this phone or computer only.</p>

      <div class="yd-size-options" role="radiogroup" aria-label="Text size">
        <label class="yd-size-opt">
          <input type="radio" name="text_size" value="normal">
          <span class="yd-size-sample" style="font-size:1rem;">Aa</span>
          <span class="yd-size-name">Normal</span>
        </label>
        <label class="yd-size-opt">
          <input type="radio" name="text_size" value="large">
          <span class="yd-size-sample" style="font-size:1.2rem;">Aa</span>
          <span class="yd-size-name">Large</span>
        </label>
        <label class="yd-size-opt">
          <input type="radio" name="text_size" value="xlarge">
          <span class="yd-size-sample" style="font-size:1.4rem;">Aa</span>
          <span class="yd-size-name">Extra large</span>
        </label>
      </div>
    </div>

    <!-- ===== Past invitations ===== -->
    <div class="yd-panel">
      <p class="yd-panel-title">My invitation history</p>
      <p class="yd-panel-sub">Invitations you've already answered. New ones appear on your dashboard.</p>
      <?php if ($history === null): ?>
        <p class="yd-empty">Your invitation history isn't available right now.</p>
      <?php elseif (empty($history)): ?>
        <p class="yd-empty">No past invitations yet. When you accept or decline one, it will show up here.</p>
      <?php else: ?>
        <ul class="yd-hist-list">
          <?php foreach ($history as $item): ?>
            <?php
              $statusKey = (string) ($item['status'] ?? '');
              [$statusText, $statusClass] = $statusLabels[$statusKey] ?? [ucfirst($statusKey), 'is-cancelled'];
              $when = settings_ph_time($item['responded_at'] ?? null) ?: settings_ph_time($item['created_at'] ?? null);
            ?>
            <li class="yd-hist-item">
              <div class="yd-hist-info">
                <strong><?= htmlspecialchars((string) ($item['program_name'] ?? 'Training program')) ?></strong>
                <?php if ($when !== ''): ?><span><?= htmlspecialchars($when) ?></span><?php endif; ?>
              </div>
              <span class="yd-hist-status <?= $statusClass ?>"><?= htmlspecialchars($statusText) ?></span>
            </li>
          <?php endforeach; ?>
        </ul>
      <?php endif; ?>
    </div>

  </div>

</div>

<script>
(function () {
  // ---- Password form: show/hide + friendly live checks ----
  var form = document.getElementById('pw-form');
  var pw = document.getElementById('new_password');
  var cf = document.getElementById('confirm_password');
  var show = document.getElementById('pw-show');
  var hint = document.getElementById('pw-hint');

  function check() {
    var a = pw.value, b = cf.value;
    if (a === '' && b === '') { hint.textContent = 'At least 6 characters.'; hint.className = 'yd-field-hint'; return false; }
    if (a.length < 6) { hint.textContent = 'Too short -- use at least 6 characters.'; hint.className = 'yd-field-hint is-bad'; return false; }
    if (b === '') { hint.textContent = 'Now type it again to confirm.'; hint.className = 'yd-field-hint'; return false; }
    if (a !== b) { hint.textContent = 'The two passwords don\u2019t match yet.'; hint.className = 'yd-field-hint is-bad'; return false; }
    hint.textContent = 'Looks good.'; hint.className = 'yd-field-hint is-good';
    return true;
  }

  if (form && pw && cf) {
    pw.addEventListener('input', check);
    cf.addEventListener('input', check);
    if (show) {
      show.addEventListener('change', function () {
        var type = show.checked ? 'text' : 'password';
        pw.type = type;
        cf.type = type;
      });
    }
    form.addEventListener('submit', function (e) {
      if (!check()) { e.preventDefault(); pw.focus(); }
    });
  }

  // ---- Text size (stored on this device by youth_prefs.js) ----
  var radios = document.querySelectorAll('input[name="text_size"]');
  if (radios.length && window.ydPrefs) {
    var current = window.ydPrefs.get();
    radios.forEach(function (r) {
      r.checked = r.value === current;
      r.addEventListener('change', function () {
        if (r.checked) { window.ydPrefs.set(r.value); }
      });
    });
  }
})();
</script>

<?php youth_footer(); ?>