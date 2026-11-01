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

    case 'youth_bulk_create':
        // Creates a login for every youth record that has NO login yet, using the
        // same convention as the Add Youth form:
        //   username = the mobile number   (youth sign in with it)
        //   starting password = the LAST NAME (they are asked to change it at first sign-in)
        // A record is only used when it has BOTH a valid mobile number (09XXXXXXXXX)
        // and a name with a last name. Others are skipped and counted in the message.
        // Runs in batches so a big list can't time out; click again to continue.
        @set_time_limit(0);
        $bulkBatchLimit = 60;

        $eligible = [];
        $noMobile = 0;
        $badMobile = 0;
        $noLastName = 0;
        $dupMobileInList = 0;
        $seenMobiles = [];

        // Read every record with no login (service role, so it isn't slowed by RLS),
        // keyset-paged so each request stays small and fast.
        $lastSeenId = null;
        for ($round = 0; $round < 500; $round++) {
            $path = '/rest/v1/youth_records?select=id,full_name,mobile_number&auth_user_id=is.null&order=id.asc&limit=500';
            if ($lastSeenId !== null) {
                $path .= '&id=gt.' . urlencode($lastSeenId);
            }
            $res = supabase_admin_request('GET', $path);
            if (!$res['ok']) {
                accounts_back('youth', 'error', 'Could not read the youth records: ' . $res['error']);
            }
            $rows = is_array($res['data']) ? $res['data'] : [];
            if (empty($rows)) {
                break;
            }
            foreach ($rows as $row) {
                $mobileRaw = trim((string) ($row['mobile_number'] ?? ''));
                if ($mobileRaw === '') {
                    $noMobile++;
                    continue;
                }
                $mobileDigits = (string) preg_replace('/\D+/', '', $mobileRaw);
                if (preg_match('/^09\d{9}$/', $mobileDigits) !== 1) {
                    $badMobile++;
                    continue;
                }
                $cleanName = trim((string) preg_replace('/\s+/', ' ', (string) ($row['full_name'] ?? '')));
                $nameParts = $cleanName === '' ? [] : explode(' ', $cleanName);
                if (count($nameParts) < 2) {
                    $noLastName++;
                    continue;
                }
                if (isset($seenMobiles[$mobileDigits])) {
                    $dupMobileInList++;   // two records share a number: a number can only log in one account
                    continue;
                }
                $seenMobiles[$mobileDigits] = true;
                $titleName = mb_convert_case($cleanName, MB_CASE_TITLE, 'UTF-8');
                $titleParts = explode(' ', $titleName);
                $eligible[] = [
                    'id' => (string) $row['id'],
                    'name' => $titleName,
                    'mobile' => $mobileDigits,
                    'password' => (string) end($titleParts),
                ];
            }
            $lastSeenId = (string) end($rows)['id'];
            if (count($rows) < 500) {
                break;
            }
        }

        $created = 0;
        $failed = 0;
        $failSamples = [];
        $processed = 0;
        foreach ($eligible as $cand) {
            if ($processed >= $bulkBatchLimit) {
                break;
            }
            $processed++;

            $auth = supabase_admin_create_youth_user($cand['mobile'], $cand['password'], $cand['name']);
            if (!$auth['ok'] || empty($auth['user_id'])) {
                $failed++;
                if (count($failSamples) < 3) {
                    $failSamples[] = $cand['name'] . ': ' . (string) ($auth['error'] ?? 'unknown error');
                }
                continue;
            }

            // Link the new login to the youth record.
            $link = supabase_admin_request(
                'PATCH',
                '/rest/v1/youth_records?id=eq.' . urlencode($cand['id']),
                ['auth_user_id' => $auth['user_id']],
                ['Prefer: return=minimal']
            );
            if (!$link['ok']) {
                // Don't leave a login that isn't connected to any record.
                supabase_admin_delete_user((string) $auth['user_id']);
                $failed++;
                if (count($failSamples) < 3) {
                    $failSamples[] = $cand['name'] . ': could not link the login to the record';
                }
                continue;
            }
            $created++;
        }

        $remaining = max(0, count($eligible) - $processed);

        $parts = [$created . ' youth login' . ($created === 1 ? '' : 's') . ' created.'];
        if ($remaining > 0) {
            $parts[] = $remaining . ' more are ready — click "Create all missing logins" again to continue.';
        }
        if ($failed > 0) {
            $parts[] = $failed . ' failed (' . implode('; ', $failSamples) . ').';
        }
        $skipBits = [];
        if ($noMobile > 0) {
            $skipBits[] = $noMobile . ' with no mobile number';
        }
        if ($badMobile > 0) {
            $skipBits[] = $badMobile . ' with an invalid mobile number';
        }
        if ($noLastName > 0) {
            $skipBits[] = $noLastName . ' with only one name';
        }
        if ($dupMobileInList > 0) {
            $skipBits[] = $dupMobileInList . ' sharing a mobile number with another record';
        }
        if (!empty($skipBits)) {
            $parts[] = 'Skipped: ' . implode(', ', $skipBits) . '.';
        }

        if ($created > 0) {
            accounts_log_activity($accessToken, 'Bulk-created ' . $created . ' youth login' . ($created === 1 ? '' : 's'), 'green');
        }
        accounts_back('youth', $created > 0 || $failed === 0 ? 'ok' : 'error', implode(' ', $parts));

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