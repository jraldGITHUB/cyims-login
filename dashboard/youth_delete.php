<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/app.php';
require_once __DIR__ . '/../includes/session_guard.php';
require_once __DIR__ . '/../includes/supabase_client.php';

// Deleting a youth record is Focal Person work; the Head has view-only
// access to this module. This check is defense in depth -- the real
// enforcement is sql/youth_records_focal_only_policy.sql, which means
// even a forged request with a Head's access token would be rejected
// by Postgres itself, not just by this page.
require_role(['focal_person']);

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: ' . BASE_URL . '/dashboard/youth_records.php');
    exit;
}

$submittedToken = $_POST['csrf_token'] ?? '';
$sessionToken = $_SESSION['csrf_token'] ?? '';
if ($sessionToken === '' || !hash_equals($sessionToken, $submittedToken)) {
    $_SESSION['flash_error'] = 'Your session expired before the form was submitted. Please try again.';
    header('Location: ' . BASE_URL . '/dashboard/youth_records.php');
    exit;
}

$recordId = trim((string) ($_POST['record_id'] ?? ''));
$fullName = trim((string) ($_POST['full_name'] ?? 'this record'));

if ($recordId === '') {
    $_SESSION['flash_error'] = 'No record was specified to delete.';
    header('Location: ' . BASE_URL . '/dashboard/youth_records.php');
    exit;
}

$accessToken = $_SESSION['user']['access_token'] ?? '';

// Grab the linked login account's id BEFORE the record is deleted --
// once the row is gone, there's no way to look this up again.
$existingLookup = supabase_select_one($accessToken, 'youth_records', $recordId, 'auth_user_id');
$authUserId = $existingLookup['ok'] ? ($existingLookup['row']['auth_user_id'] ?? null) : null;

$result = supabase_delete($accessToken, 'youth_records', $recordId);

if (!$result['ok']) {
    $_SESSION['flash_error'] = $result['error'] ?? 'Could not delete the record. Have you run sql/youth_records_delete_policy.sql yet?';
    header('Location: ' . BASE_URL . '/dashboard/youth_records.php');
    exit;
}

// Best-effort: the record is already gone at this point, so a failure
// here shouldn't be reported as the delete having failed -- it's a
// separate warning about a login account that may need manual cleanup.
$loginWarning = '';
if (!empty($authUserId)) {
    $authDelete = supabase_admin_delete_user($authUserId);
    if (!$authDelete['ok']) {
        $loginWarning = ' The linked login account could not be removed automatically: ' . $authDelete['error'];
    }
}

supabase_insert($accessToken, 'activity_log', [
    'actor_id' => $_SESSION['user']['id'] ?? null,
    'actor_name' => $_SESSION['user']['name'] ?? 'Staff',
    'action' => ($_SESSION['user']['name'] ?? 'The Head') . ' deleted the youth record for ' . $fullName,
    'color' => 'red',
]);

$_SESSION['flash_success'] = 'Youth record deleted.' . $loginWarning;
header('Location: ' . BASE_URL . '/dashboard/youth_records.php');
exit;