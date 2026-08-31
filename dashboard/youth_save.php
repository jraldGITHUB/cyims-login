<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/app.php';
require_once __DIR__ . '/../includes/session_guard.php';
require_once __DIR__ . '/../includes/supabase_client.php';

// Adding and editing youth records is Focal Person work; the Head has
// view-only access to this module. See sql/youth_records_focal_only_policy.sql
// for the matching Row Level Security enforcement -- this check is
// defense in depth, not the real security boundary.
require_role(['focal_person']);

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: ' . BASE_URL . '/dashboard/youth_records.php');
    exit;
}

function back_with_error(string $message, array $oldInput, string $editId): void
{
    if (session_status() === PHP_SESSION_NONE) {
        session_start();
    }
    $_SESSION['flash_error'] = $message;
    $_SESSION['old_youth_input'] = $oldInput;
    $target = $editId !== ''
        ? '/dashboard/youth_records.php?edit=' . urlencode($editId)
        : '/dashboard/youth_records.php?add=1';
    header('Location: ' . BASE_URL . $target);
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
$isEdit = $recordId !== '';

$fullName = trim((string) ($_POST['full_name'] ?? ''));
$mobileNumber = trim((string) ($_POST['mobile_number'] ?? ''));
$barangay = trim((string) ($_POST['barangay'] ?? ''));
$ageRaw = trim((string) ($_POST['age'] ?? ''));
$age = (int) $ageRaw;
$sex = (string) ($_POST['sex'] ?? '');
$category = (string) ($_POST['category'] ?? '');
$employmentStatus = (string) ($_POST['employment_status'] ?? 'Unemployed');
$skills = trim((string) ($_POST['skills'] ?? ''));
$interests = trim((string) ($_POST['interests'] ?? ''));

$oldInput = $_POST;

// ---- Validate. These mirror the CHECK constraints on youth_records
// (sql/dashboard_schema.sql) so the person gets a friendly message
// here instead of a raw Postgres constraint-violation error. ----
if ($fullName === '') {
    back_with_error('Full name is required.', $oldInput, $recordId);
}
if ($mobileNumber !== '' && !preg_match('/^09\d{9}$/', $mobileNumber)) {
    back_with_error('Mobile number must be 11 digits starting with 09 (e.g. 09171234567).', $oldInput, $recordId);
}
if ($ageRaw === '' || $age < 15 || $age > 30) {
    back_with_error('Age must be a number between 15 and 30.', $oldInput, $recordId);
}
if (!in_array($sex, ['Male', 'Female'], true)) {
    back_with_error('Please select a sex.', $oldInput, $recordId);
}
if (!in_array($category, ['ISY', 'OSY'], true)) {
    back_with_error('Please select ISY or OSY.', $oldInput, $recordId);
}
if (!in_array($employmentStatus, ['Employed', 'Unemployed'], true)) {
    back_with_error('Please select a valid employment status.', $oldInput, $recordId);
}

$accessToken = $_SESSION['user']['access_token'] ?? '';

$payload = [
    'full_name' => $fullName,
    'mobile_number' => $mobileNumber !== '' ? $mobileNumber : null,
    'barangay' => $barangay !== '' ? $barangay : null,
    'age' => $age,
    'sex' => $sex,
    'category' => $category,
    'employment_status' => $employmentStatus,
    'skills' => $skills !== '' ? $skills : null,
    'interests' => $interests !== '' ? $interests : null,
];

if ($isEdit) {
    $payload['updated_at'] = date('c');
    $result = supabase_update($accessToken, 'youth_records', $recordId, $payload);
    $actionVerb = 'updated the youth record for';
    $color = 'gold';
} else {
    $payload['created_by'] = $_SESSION['user']['id'] ?? null;
    $result = supabase_insert($accessToken, 'youth_records', $payload);
    $actionVerb = 'added a new youth record for';
    $color = 'green';
}

if (!$result['ok']) {
    back_with_error($result['error'] ?? 'Could not save the record. Please try again.', $oldInput, $recordId);
}

// Best-effort activity log entry -- a failure here shouldn't undo the
// save that already succeeded, so its result is intentionally ignored.
supabase_insert($accessToken, 'activity_log', [
    'actor_id' => $_SESSION['user']['id'] ?? null,
    'actor_name' => $_SESSION['user']['name'] ?? 'Staff',
    'action' => ($_SESSION['user']['name'] ?? 'A staff member') . ' ' . $actionVerb . ' ' . $fullName,
    'color' => $color,
]);

$_SESSION['flash_success'] = $isEdit ? 'Youth record updated.' : 'Youth record added.';
header('Location: ' . BASE_URL . '/dashboard/youth_records.php');
exit;