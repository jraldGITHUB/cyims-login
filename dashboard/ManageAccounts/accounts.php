<?php
declare(strict_types=1);

require_once __DIR__ . '/../../config/app.php';
require_once __DIR__ . '/../../includes/session_guard.php';
require_once __DIR__ . '/../../includes/supabase_client.php';
require_once __DIR__ . '/../../includes/helpers.php';
require_once __DIR__ . '/../../includes/accounts_helpers.php';
require_once __DIR__ . '/../dashboard_layout.php';

require_role(['head']);

$tab = ($_GET['tab'] ?? 'staff') === 'youth' ? 'youth' : 'staff';
$csrf = accounts_csrf_token();
$selfId = (string) ($_SESSION['user']['id'] ?? $_SESSION['user']['user_id'] ?? '');

$flash = $_SESSION['accounts_flash'] ?? null;
unset($_SESSION['accounts_flash']);

$loadError = null;

$authResult = accounts_list_auth_users();
$authUsers = $authResult['users'];
if (!$authResult['ok']) {
    $loadError = $authResult['error'];
}

// Youth records still waiting for a login (only needed on the Youth tab).
$unlinkedYouth = [];
if ($tab === 'youth') {
    $unlinkedResult = accounts_list_unlinked_youth();
    $unlinkedYouth = $unlinkedResult['rows'];
    if (!$unlinkedResult['ok'] && $loadError === null) {
        $loadError = $unlinkedResult['error'];
    }
}

// Staff = Auth users whose app_metadata role is head / focal_person.
$staff = accounts_staff_from_auth($authUsers);
$staffIds = array_fill_keys(array_column($staff, 'id'), true);

// Youth = auth users whose metadata role is "youth".
$youth = [];
$emailFixBudget = 40;   // max accounts repaired per page load
foreach ($authUsers as $id => $au) {
    $meta = $au['user_metadata'] ?? $au['raw_user_meta_data'] ?? [];
    if (($meta['role'] ?? '') !== 'youth' || isset($staffIds[$id])) {
        continue;
    }
    // Self-repair: a youth account created while the system was phone-only has no
    // hidden login email and cannot sign in. Opening the Youth tab gives each such
    // account its login key (accounts that already have one are never touched).
    if ($tab === 'youth' && empty($au['email']) && $emailFixBudget > 0) {
        $fixMobile = (string) ($meta['mobile_number'] ?? preg_replace('/^\+?63/', '0', (string) ($au['phone'] ?? '')));
        if (preg_match('/^09\d{9}$/', $fixMobile) === 1) {
            $emailFixBudget--;
            supabase_admin_update_user((string) $id, ['email' => youth_synthetic_email($fixMobile), 'email_confirm' => true]);
        }
    }
    $youth[] = [
        'id' => (string) $id,
        'name' => (string) ($meta['full_name'] ?? $meta['name'] ?? '—'),
        'mobile' => (string) ($meta['mobile_number'] ?? preg_replace('/^\+63/', '0', (string) ($au['phone'] ?? ''))),
        'disabled' => accounts_is_banned($au),
        'last' => $au['last_sign_in_at'] ?? null,
        'first_login' => !empty($meta['is_first_login']),
    ];
}
usort($youth, static fn (array $a, array $b): int => strcasecmp($a['name'], $b['name']));

$activeStaff = count(array_filter($staff, static fn (array $s): bool => $s['status'] === 'active'));
$disabledYouth = count(array_filter($youth, static fn (array $y): bool => $y['disabled']));

$h = static fn (string $v): string => htmlspecialchars($v, ENT_QUOTES);
$when = static fn (?string $ts): string => $ts ? relative_time($ts) : 'Never';
$pwYear = youth_password_year();

$activeNav = 'accounts';
dashboard_header('accounts', 'Manage Accounts', 'Staff and youth logins', ['/assets/css/accounts.css']);
?>

      <?php if ($flash): ?>
        <div class="acc-flash acc-flash-<?= $flash['type'] === 'ok' ? 'ok' : 'error' ?>" role="status">
          <?= $h((string) $flash['msg']) ?>
        </div>
      <?php endif; ?>

      <?php if ($loadError): ?>
        <div class="acc-flash acc-flash-error">
          <strong>Some account data could not be loaded.</strong>
          <?= $h((string) $loadError) ?>
          Check <code>SUPABASE_SERVICE_ROLE_KEY</code> in <code>config/supabase.php</code>.
        </div>
      <?php endif; ?>

      <div class="stat-grid">
        <div class="stat-card">
          <div class="stat-card-head"><span>Staff accounts</span></div>
          <p class="stat-value"><?= count($staff) ?></p>
          <p class="stat-foot"><?= $activeStaff ?> active</p>
        </div>
        <div class="stat-card">
          <div class="stat-card-head"><span>Youth logins</span></div>
          <p class="stat-value"><?= count($youth) ?></p>
          <p class="stat-foot"><?= $disabledYouth ?> disabled</p>
        </div>
      </div>

      <div class="panel acc-panel">
        <div class="acc-toolbar">
          <div class="acc-tabs" role="tablist">
            <a class="acc-tab<?= $tab === 'staff' ? ' is-active' : '' ?>" href="?tab=staff" role="tab">Staff (<?= count($staff) ?>)</a>
            <a class="acc-tab<?= $tab === 'youth' ? ' is-active' : '' ?>" href="?tab=youth" role="tab">Youth (<?= count($youth) ?>)</a>
          </div>
          <input class="acc-search" id="acc-search" type="search" placeholder="Search by name or <?= $tab === 'staff' ? 'email' : 'mobile' ?>" aria-label="Search accounts">
          <?php if ($tab === 'staff'): ?>
            <button class="acc-btn acc-btn-primary" type="button" onclick="document.getElementById('dlg-create').showModal()">Add staff account</button>
          <?php else: ?>
            <button class="acc-btn acc-btn-primary" type="button" onclick="document.getElementById('dlg-youth-create').showModal()">Add youth account</button>
            <?php if (!empty($unlinkedYouth)): ?>
              <button class="acc-btn" type="button" onclick="document.getElementById('dlg-youth-bulk').showModal()">Create all missing logins (<?= count($unlinkedYouth) ?>)</button>
            <?php endif; ?>
            <?php if (!empty($youth)): ?>
              <button class="acc-btn" type="button" onclick="document.getElementById('dlg-youth-reset-all').showModal()">Reset all passwords to last name</button>
            <?php endif; ?>
          <?php endif; ?>
        </div>

        <?php if ($tab === 'staff'): ?>
          <?php if (empty($staff)): ?>
            <div class="empty-state"><p>No staff accounts yet. Add the first one.</p></div>
          <?php else: ?>
            <div class="yr-table-scroll">
              <table class="yr-table" id="acc-table">
                <thead><tr><th>Name</th><th>Email</th><th>Role</th><th>Status</th><th>Last sign-in</th><th class="acc-right">Actions</th></tr></thead>
                <tbody>
                <?php foreach ($staff as $s): $isSelf = $selfId !== '' && $s['id'] === $selfId; ?>
                  <tr data-search="<?= $h(strtolower($s['name'] . ' ' . $s['email'])) ?>">
                    <td class="yr-name"><?= $h($s['name']) ?><?= $isSelf ? ' <span class="acc-you">You</span>' : '' ?></td>
                    <td class="program-meta"><?= $h($s['email']) ?></td>
                    <td class="program-meta"><?= $s['role'] === 'head' ? 'MSWDO Head' : 'Focal Person' ?></td>
                    <td><span class="pill <?= $s['status'] === 'active' ? 'blue' : 'gold' ?>"><?= $h(ucfirst($s['status'])) ?></span></td>
                    <td class="program-meta"><?= $h($when($s['last'])) ?></td>
                    <td class="acc-right acc-actions">
                      <button class="acc-btn" type="button"
                        data-id="<?= $h($s['id']) ?>" data-name="<?= $h($s['name']) ?>"
                        data-role="<?= $h($s['role']) ?>" data-status="<?= $h($s['status']) ?>"
                        data-self="<?= $isSelf ? '1' : '0' ?>" onclick="accEdit(this)">Edit</button>
                      <button class="acc-btn" type="button"
                        data-id="<?= $h($s['id']) ?>" data-name="<?= $h($s['name']) ?>"
                        data-action="staff_reset_password" onclick="accReset(this)">Reset password</button>
                      <?php if (!$isSelf): ?>
                        <button class="acc-btn acc-btn-danger" type="button"
                          data-id="<?= $h($s['id']) ?>" data-name="<?= $h($s['name']) ?>" onclick="accDelete(this)">Delete</button>
                      <?php endif; ?>
                    </td>
                  </tr>
                <?php endforeach; ?>
                </tbody>
              </table>
            </div>
          <?php endif; ?>

        <?php else: ?>
          <?php if (empty($youth)): ?>
            <div class="empty-state"><p>No youth logins yet. Use "Add youth account" to create one.</p></div>
          <?php else: ?>
            <div class="yr-table-scroll">
              <table class="yr-table" id="acc-table">
                <thead><tr><th>Name</th><th>Mobile number</th><th>Login</th><th>Last sign-in</th><th class="acc-right">Actions</th></tr></thead>
                <tbody>
                <?php foreach ($youth as $y): ?>
                  <tr data-search="<?= $h(strtolower($y['name'] . ' ' . $y['mobile'])) ?>">
                    <td class="yr-name"><?= $h($y['name']) ?></td>
                    <td class="program-meta"><?= $h($y['mobile']) ?></td>
                    <td>
                      <span class="pill <?= $y['disabled'] ? 'gold' : 'blue' ?>"><?= $y['disabled'] ? 'Disabled' : 'Enabled' ?></span>
                      <?php if ($y['first_login']): ?><span class="acc-note">Not yet signed in / default password</span><?php endif; ?>
                    </td>
                    <td class="program-meta"><?= $h($when($y['last'])) ?></td>
                    <td class="acc-right acc-actions">
                      <button class="acc-btn" type="button"
                        data-id="<?= $h($y['id']) ?>" data-name="<?= $h($y['name']) ?>"
                        data-action="youth_reset_password" onclick="accReset(this)">Reset password</button>
                      <form method="post" action="<?= $h(BASE_URL) ?>/dashboard/ManageAccounts/accounts_action.php" class="acc-inline">
                        <input type="hidden" name="csrf" value="<?= $h($csrf) ?>">
                        <input type="hidden" name="action" value="youth_toggle">
                        <input type="hidden" name="user_id" value="<?= $h($y['id']) ?>">
                        <input type="hidden" name="full_name" value="<?= $h($y['name']) ?>">
                        <input type="hidden" name="disable" value="<?= $y['disabled'] ? '0' : '1' ?>">
                        <button class="acc-btn<?= $y['disabled'] ? '' : ' acc-btn-danger' ?>" type="submit"
                          <?= $y['disabled'] ? '' : 'onclick="return confirm(\'Disable this youth\\\'s login? They will not be able to sign in.\')"' ?>>
                          <?= $y['disabled'] ? 'Enable' : 'Disable' ?>
                        </button>
                      </form>
                    </td>
                  </tr>
                <?php endforeach; ?>
                </tbody>
              </table>
            </div>
            <p class="acc-foot">To remove a youth and their login together, delete the record in Youth Records.</p>
          <?php endif; ?>
        <?php endif; ?>
      </div>

      <!-- Add staff -->
      <dialog class="acc-dialog" id="dlg-create">
        <form method="post" action="<?= $h(BASE_URL) ?>/dashboard/ManageAccounts/accounts_action.php">
          <input type="hidden" name="csrf" value="<?= $h($csrf) ?>">
          <input type="hidden" name="action" value="staff_create">
          <h2>Add staff account</h2>
          <label>Full name <input name="full_name" required maxlength="120"></label>
          <label>Email <input name="email" type="email" required></label>
          <label>Role
            <select name="role"><option value="focal_person">Focal Person</option><option value="head">MSWDO Head</option></select>
          </label>
          <label>Temporary password <input name="password" type="text" minlength="8" required autocomplete="off">
            <small>At least 8 characters. Share it with the staff member directly.</small></label>
          <div class="acc-dialog-actions">
            <button class="acc-btn" type="button" onclick="this.closest('dialog').close()">Cancel</button>
            <button class="acc-btn acc-btn-primary" type="submit">Create account</button>
          </div>
        </form>
      </dialog>

      <!-- Add youth login -->
      <dialog class="acc-dialog" id="dlg-youth-create">
        <form method="post" action="<?= $h(BASE_URL) ?>/dashboard/ManageAccounts/accounts_action.php">
          <input type="hidden" name="csrf" value="<?= $h($csrf) ?>">
          <input type="hidden" name="action" value="youth_create">
          <h2>Add youth account</h2>
          <?php if (empty($unlinkedYouth)): ?>
            <p>Every youth record already has a login. To add a new youth, create the record in Youth Records and the login is made automatically.</p>
            <div class="acc-dialog-actions">
              <button class="acc-btn" type="button" onclick="this.closest('dialog').close()">Close</button>
              <a class="acc-btn acc-btn-primary" href="<?= $h(BASE_URL) ?>/dashboard/youth_records.php">Go to Youth Records</a>
            </div>
          <?php else: ?>
            <label>Youth record
              <select name="record_id" required>
                <option value="">Choose a youth…</option>
                <?php foreach ($unlinkedYouth as $u): ?>
                  <option value="<?= $h((string) $u['id']) ?>"><?= $h((string) ($u['full_name'] ?? '')) ?></option>
                <?php endforeach; ?>
              </select>
              <small><?= count($unlinkedYouth) ?> record(s) without a login.</small>
            </label>
            <label>Mobile number (used to sign in)
              <input name="mobile_number" required inputmode="numeric" pattern="09[0-9]{9}" placeholder="09123456789">
            </label>
            <label>Starting password
              <input name="password" type="text" minlength="6" required autocomplete="off">
              <small>At least 6 characters. Type the youth's last name and it is saved as the last name plus the year (for example <code>cruz<?= $h($pwYear) ?></code>). They'll be asked to change it on first sign-in.</small>
            </label>
            <div class="acc-dialog-actions">
              <button class="acc-btn" type="button" onclick="this.closest('dialog').close()">Cancel</button>
              <button class="acc-btn acc-btn-primary" type="submit">Create login</button>
            </div>
          <?php endif; ?>
        </form>
      </dialog>

      <!-- Create logins for every youth record that has none yet -->
      <dialog class="acc-dialog" id="dlg-youth-bulk">
        <form method="post" action="<?= $h(BASE_URL) ?>/dashboard/ManageAccounts/accounts_action.php">
          <input type="hidden" name="csrf" value="<?= $h($csrf) ?>">
          <input type="hidden" name="action" value="youth_bulk_create">
          <h2>Create all missing logins</h2>
          <p>This creates a login for every youth record that has none yet and has both a valid mobile number and a last name.</p>
          <p><strong>Username:</strong> the mobile number<br><strong>Starting password:</strong> the last name plus the year, e.g. <code>cruz<?= $h($pwYear) ?></code> (they are asked to change it at first sign-in)</p>
          <small>Records without a mobile number are skipped. Up to 60 logins are created per click; click again if more are waiting.</small>
          <div class="acc-dialog-actions">
            <button class="acc-btn" type="button" onclick="this.closest('dialog').close()">Cancel</button>
            <button class="acc-btn acc-btn-primary" type="submit">Create logins</button>
          </div>
        </form>
      </dialog>

      <!-- Reset every youth password back to the last name + year -->
      <dialog class="acc-dialog" id="dlg-youth-reset-all">
        <form method="post" action="<?= $h(BASE_URL) ?>/dashboard/ManageAccounts/accounts_action.php">
          <input type="hidden" name="csrf" value="<?= $h($csrf) ?>">
          <input type="hidden" name="action" value="youth_bulk_reset_passwords">
          <h2>Reset all passwords to last name</h2>
          <p>Sets each youth's password to their last name plus the year (for example <code>cruz<?= $h($pwYear) ?></code>) and asks them to change it at their next sign-in.</p>
          <p><small>By default, youth who already signed in and changed their own password are skipped, so nobody's chosen password is overwritten. Up to 40 are reset per click; click again if more are waiting.</small></p>
          <label style="display:flex; align-items:center; gap:0.45rem;">
            <input type="checkbox" name="include_changed" value="1">
            Also reset youth who changed their own password
          </label>
          <div class="acc-dialog-actions">
            <button class="acc-btn" type="button" onclick="this.closest('dialog').close()">Cancel</button>
            <button class="acc-btn acc-btn-danger" type="submit">Reset passwords</button>
          </div>
        </form>
      </dialog>

      <!-- Edit staff -->
      <dialog class="acc-dialog" id="dlg-edit">
        <form method="post" action="<?= $h(BASE_URL) ?>/dashboard/ManageAccounts/accounts_action.php">
          <input type="hidden" name="csrf" value="<?= $h($csrf) ?>">
          <input type="hidden" name="action" value="staff_update">
          <input type="hidden" name="user_id" id="edit-id">
          <h2>Edit staff account</h2>
          <label>Full name <input name="full_name" id="edit-name" required maxlength="120"></label>
          <label>Role
            <select name="role" id="edit-role"><option value="focal_person">Focal Person</option><option value="head">MSWDO Head</option></select>
          </label>
          <label>Status
            <select name="status" id="edit-status"><option value="active">Active</option><option value="inactive">Inactive (cannot sign in)</option></select>
          </label>
          <small id="edit-self-note" hidden>This is your account, so you can't change its role or status.</small>
          <div class="acc-dialog-actions">
            <button class="acc-btn" type="button" onclick="this.closest('dialog').close()">Cancel</button>
            <button class="acc-btn acc-btn-primary" type="submit">Save changes</button>
          </div>
        </form>
      </dialog>

      <!-- Reset password (staff + youth) -->
      <dialog class="acc-dialog" id="dlg-reset">
        <form method="post" action="<?= $h(BASE_URL) ?>/dashboard/ManageAccounts/accounts_action.php">
          <input type="hidden" name="csrf" value="<?= $h($csrf) ?>">
          <input type="hidden" name="action" id="reset-action">
          <input type="hidden" name="user_id" id="reset-id">
          <input type="hidden" name="full_name" id="reset-name">
          <h2>Reset password</h2>
          <p id="reset-who" class="acc-who"></p>
          <label>New password <input name="password" id="reset-pw" type="text" minlength="8" required autocomplete="off">
            <small id="reset-hint">At least 8 characters. Share it with the account owner directly.</small></label>
          <div class="acc-dialog-actions">
            <button class="acc-btn" type="button" onclick="this.closest('dialog').close()">Cancel</button>
            <button class="acc-btn acc-btn-primary" type="submit">Reset password</button>
          </div>
        </form>
      </dialog>

      <!-- Delete staff -->
      <dialog class="acc-dialog" id="dlg-delete">
        <form method="post" action="<?= $h(BASE_URL) ?>/dashboard/ManageAccounts/accounts_action.php">
          <input type="hidden" name="csrf" value="<?= $h($csrf) ?>">
          <input type="hidden" name="action" value="staff_delete">
          <input type="hidden" name="user_id" id="delete-id">
          <input type="hidden" name="full_name" id="delete-name">
          <h2>Delete staff account</h2>
          <p id="delete-who" class="acc-who"></p>
          <p>This removes their login permanently. To keep the record but block access, set the account to Inactive instead.</p>
          <div class="acc-dialog-actions">
            <button class="acc-btn" type="button" onclick="this.closest('dialog').close()">Cancel</button>
            <button class="acc-btn acc-btn-danger" type="submit">Delete account</button>
          </div>
        </form>
      </dialog>

      <script>
        function accEdit(b) {
          document.getElementById('edit-id').value = b.dataset.id;
          document.getElementById('edit-name').value = b.dataset.name;
          document.getElementById('edit-role').value = b.dataset.role;
          document.getElementById('edit-status').value = b.dataset.status;
          var self = b.dataset.self === '1';
          document.getElementById('edit-role').disabled = self;
          document.getElementById('edit-status').disabled = self;
          document.getElementById('edit-self-note').hidden = !self;
          document.getElementById('dlg-edit').showModal();
        }
        // Disabled selects aren't submitted; mirror them into the form on submit.
        document.querySelector('#dlg-edit form').addEventListener('submit', function () {
          document.getElementById('edit-role').disabled = false;
          document.getElementById('edit-status').disabled = false;
        });
        function accReset(b) {
          var isYouth = b.dataset.action === 'youth_reset_password';
          var min = isYouth ? 6 : 8;
          document.getElementById('reset-action').value = b.dataset.action;
          document.getElementById('reset-id').value = b.dataset.id;
          document.getElementById('reset-name').value = b.dataset.name;
          document.getElementById('reset-who').textContent = b.dataset.name;
          document.getElementById('reset-pw').minLength = min;
          document.getElementById('reset-hint').textContent = 'At least ' + min + ' characters. '
            + (isYouth ? 'A plain last name is saved as the last name plus the year. ' : '')
            + 'Share it with the account owner directly.';
          document.getElementById('dlg-reset').showModal();
        }
        function accDelete(b) {
          document.getElementById('delete-id').value = b.dataset.id;
          document.getElementById('delete-name').value = b.dataset.name;
          document.getElementById('delete-who').textContent = b.dataset.name;
          document.getElementById('dlg-delete').showModal();
        }
        document.getElementById('acc-search').addEventListener('input', function (e) {
          var q = e.target.value.trim().toLowerCase();
          document.querySelectorAll('#acc-table tbody tr').forEach(function (tr) {
            tr.style.display = tr.dataset.search.indexOf(q) === -1 ? 'none' : '';
          });
        });
      </script>

<?php dashboard_footer(); ?>
</body>
</html>