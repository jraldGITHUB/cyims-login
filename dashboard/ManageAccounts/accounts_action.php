<?php
declare(strict_types=1);

require_once __DIR__ . '/../../config/app.php';
require_once __DIR__ . '/../../includes/session_guard.php';
require_once __DIR__ . '/../../includes/accounts_helpers.php';

require_role(['head']);

function accounts_back(string $tab, string $type, string $msg): void
{
    $_SESSION['accounts_flash'] = ['type' => $type, 'msg' => $msg];
    header('Location: ' . BASE_URL . '/dashboard/ManageAccounts/accounts.php?tab=' . urlencode($tab));
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    accounts_back('staff', 'error', 'Invalid request.');
}

$action = (string) ($_POST['action'] ?? '');
$tab = str_starts_with($action, 'youth_') ? 'youth' : 'staff';

if (!accounts_csrf_valid($_POST['csrf'] ?? null)) {
    accounts_back($tab, 'error', 'Your form expired. Please try again.');
}

$accessToken = $_SESSION['user']['access_token'] ?? '';
$selfId = (string) ($_SESSION['user']['id'] ?? $_SESSION['user']['user_id'] ?? '');
$userId = trim((string) ($_POST['user_id'] ?? ''));
$isSelf = $selfId !== '' && $userId === $selfId;

$fullName = trim((string) ($_POST['full_name'] ?? ''));
$role = (string) ($_POST['role'] ?? 'focal_person');
$status = (string) ($_POST['status'] ?? 'active');
$email = strtolower(trim((string) ($_POST['email'] ?? '')));
$password = (string) ($_POST['password'] ?? '');

$uuidOk = static fn (string $v): bool => preg_match('/^[0-9a-f-]{36}$/i', $v) === 1;
$roleOk = in_array($role, ['head', 'focal_person'], true);
$statusOk = in_array($status, ['active', 'inactive'], true);

switch ($action) {
    case 'staff_create':
        if ($fullName === '' || !filter_var($email, FILTER_VALIDATE_EMAIL) || !$roleOk) {
            accounts_back('staff', 'error', 'Enter a name, a valid email, and a role.');
        }
        if (strlen($password) < 8) {
            accounts_back('staff', 'error', 'Password must be at least 8 characters.');
        }
        $r = accounts_create_staff($email, $password, $fullName, $role);
        if (!$r['ok']) {
            accounts_back('staff', 'error', 'Could not create account: ' . $r['error']);
        }
        accounts_log_activity($accessToken, 'Created staff account for ' . $fullName, 'green');
        accounts_back('staff', 'ok', $fullName . ' can now sign in with ' . $email . '.');

    case 'staff_update':
        if (!$uuidOk($userId) || $fullName === '' || !$roleOk || !$statusOk) {
            accounts_back('staff', 'error', 'Enter a name, role, and status.');
        }
        if ($isSelf && ($role !== 'head' || $status !== 'active')) {
            accounts_back('staff', 'error', 'You cannot demote or deactivate your own account.');
        }
        $r = accounts_update_staff($userId, $fullName, $role, $status);
        if (!$r['ok']) {
            accounts_back('staff', 'error', 'Could not save changes: ' . $r['error']);
        }
        accounts_log_activity($accessToken, 'Updated staff account of ' . $fullName, 'blue');
        accounts_back('staff', 'ok', 'Saved changes for ' . $fullName . '.');

    case 'staff_reset_password':
    case 'youth_reset_password':
        if (!$uuidOk($userId)) {
            accounts_back($tab, 'error', 'Invalid account.');
        }
        $minLen = $tab === 'youth' ? 6 : 8;
        if (strlen($password) < $minLen) {
            accounts_back($tab, 'error', 'Password must be at least ' . $minLen . ' characters.');
        }
        $fields = ['password' => $password];
        if ($tab === 'youth') {
            // Make the youth see the "change your password" prompt again.
            $fields['user_metadata'] = ['is_first_login' => true];
        }
        $r = supabase_admin_update_user($userId, $fields);
        if (!$r['ok']) {
            accounts_back($tab, 'error', 'Could not reset password: ' . $r['error']);
        }
        accounts_log_activity($accessToken, 'Reset password for ' . ($fullName !== '' ? $fullName : 'an account'), 'gold');
        accounts_back($tab, 'ok', 'Password reset for ' . ($fullName !== '' ? $fullName : 'the account') . '.');

    case 'staff_delete':
        if (!$uuidOk($userId)) {
            accounts_back('staff', 'error', 'Invalid account.');
        }
        if ($isSelf) {
            accounts_back('staff', 'error', 'You cannot delete your own account.');
        }
        $r = accounts_delete_staff($userId);
        if (!$r['ok']) {
            accounts_back('staff', 'error', 'Could not delete account: ' . $r['error']);
        }
        accounts_log_activity($accessToken, 'Deleted staff account of ' . ($fullName !== '' ? $fullName : 'a staff member'), 'red');
        accounts_back('staff', 'ok', 'Account deleted.');

    case 'youth_create':
        $recordId = trim((string) ($_POST['record_id'] ?? ''));
        $mobile = preg_replace('/\s+/', '', (string) ($_POST['mobile_number'] ?? ''));
        if (!$uuidOk($recordId)) {
            accounts_back('youth', 'error', 'Choose a youth record.');
        }
        if (strlen($password) < 6) {
            accounts_back('youth', 'error', 'Password must be at least 6 characters.');
        }
        $r = accounts_create_youth($recordId, $mobile, $password);
        if (!$r['ok']) {
            accounts_back('youth', 'error', 'Could not create youth login: ' . $r['error']);
        }
        accounts_log_activity($accessToken, 'Created youth login for ' . $r['name'], 'green');
        accounts_back('youth', 'ok', $r['name'] . ' can now sign in with ' . $mobile . '.');

    case 'youth_toggle':
        if (!$uuidOk($userId)) {
            accounts_back('youth', 'error', 'Invalid account.');
        }
        $disable = ($_POST['disable'] ?? '') === '1';
        $r = accounts_set_banned($userId, $disable);
        if (!$r['ok']) {
            accounts_back('youth', 'error', 'Could not update account: ' . $r['error']);
        }
        accounts_log_activity(
            $accessToken,
            ($disable ? 'Disabled' : 'Enabled') . ' youth login for ' . ($fullName !== '' ? $fullName : 'a youth'),
            $disable ? 'red' : 'green'
        );
        accounts_back('youth', 'ok', 'Login ' . ($disable ? 'disabled' : 'enabled') . '.');

    default:
        accounts_back('staff', 'error', 'Unknown action.');
}