<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/app.php';
require_once __DIR__ . '/../includes/session_guard.php';
require_once __DIR__ . '/../includes/supabase_client.php';
require_once __DIR__ . '/../includes/youth_duplicates.php';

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

// Normalizes casing so "juan dela cruz", "JUAN DELA CRUZ", and "juan
// DELA cruz" are all stored the same way: "Juan Dela Cruz". Mirrors
// Postgres' own initcap(), which is what the one-off cleanup query for
// already-mis-capitalized rows uses too.
function format_full_name(string $name): string
{
    $name = trim((string) preg_replace('/\s+/', ' ', $name));
    return $name === '' ? $name : mb_convert_case($name, MB_CASE_TITLE, 'UTF-8');
}

// Initial youth login password = last name only (the final space-separated
// token), e.g. "Juan Dela Cruz" -> "Cruz". Multi-word surnames like "Dela
// Cruz" or "De Guzman" are NOT included in full -- only the last word.
// Call this on an already format_full_name()'d value so casing is
// consistent with what's shown on screen.
function extract_last_name(string $formattedFullName): string
{
    $parts = preg_split('/\s+/', trim($formattedFullName));
    if ($parts === false || $parts === []) {
        return $formattedFullName;
    }
    return (string) end($parts);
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

$fullName = format_full_name((string) ($_POST['full_name'] ?? ''));
$sex = (string) ($_POST['sex'] ?? '');
$ageRaw = trim((string) ($_POST['age'] ?? ''));
$age = (int) $ageRaw;
$barangay = trim((string) ($_POST['barangay'] ?? ''));
$address = trim((string) ($_POST['address'] ?? ''));
$religion = trim((string) ($_POST['religion'] ?? ''));
$civilStatus = (string) ($_POST['civil_status'] ?? '');
$dateOfBirth = trim((string) ($_POST['date_of_birth'] ?? ''));
$fatherName = trim((string) ($_POST['father_name'] ?? ''));
$motherName = trim((string) ($_POST['mother_name'] ?? ''));
$siblings = trim((string) ($_POST['siblings'] ?? ''));
$schoolLastAttended = trim((string) ($_POST['school_last_attended'] ?? ''));
$skills = trim((string) ($_POST['skills'] ?? ''));
$workExperience = trim((string) ($_POST['work_experience'] ?? ''));
$membershipOrgs = trim((string) ($_POST['membership_orgs'] ?? ''));
$category = (string) ($_POST['category'] ?? 'Not set');
$employmentStatus = (string) ($_POST['employment_status'] ?? 'Not set');
$mobileNumber = trim((string) ($_POST['mobile_number'] ?? ''));

// Set to "1" by the Add/Edit form's JavaScript after the person clicked
// "OK" on the "looks like a duplicate -- save anyway?" prompt.
$confirmDuplicate = (string) ($_POST['confirm_duplicate'] ?? '') === '1';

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
if (!in_array($category, ['ISY', 'OSY', 'Graduated', 'Not set'], true)) {
    back_with_error('Please select ISY, OSY, Graduated, or Not set.', $oldInput, $recordId);
}
if (!in_array($employmentStatus, ['Employed', 'Unemployed', 'Not set'], true)) {
    back_with_error('Please select a valid employment status.', $oldInput, $recordId);
}
if ($civilStatus !== '' && !in_array($civilStatus, ['Single', 'Married', 'Widowed', 'Separated'], true)) {
    back_with_error('Please select a valid civil status.', $oldInput, $recordId);
}
if ($dateOfBirth !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateOfBirth)) {
    back_with_error('Date of birth must be a valid date.', $oldInput, $recordId);
}

$accessToken = $_SESSION['user']['access_token'] ?? '';

// ---- Duplicate check (server side) ----
// Compares this record to every existing one using the shared rules in
// includes/youth_duplicates.php. If it looks like a duplicate and the person
// hasn't confirmed yet, send them back to the form with a message. When
// editing, the record itself is ignored. If the existing records can't be
// loaded, the check is skipped so a temporary hiccup never blocks saving.
if (!$confirmDuplicate) {
    $dupFetch = youth_dup_fetch_all($accessToken);
    if ($dupFetch['ok']) {
        $dupHits = youth_dup_find(
            youth_dup_build_index($dupFetch['rows']),
            [
                'full_name' => $fullName,
                'date_of_birth' => $dateOfBirth,
                'mobile_number' => $mobileNumber,
                'barangay' => $barangay,
            ],
            $isEdit ? $recordId : null
        );
        if (!empty($dupHits)) {
            back_with_error(
                'Possible duplicate: ' . youth_dup_describe($dupHits) . '. If this is a different person, click save again and choose "OK" to save anyway.',
                $oldInput,
                $recordId
            );
        }
    }
}

$payload = [
    'full_name' => $fullName,
    'sex' => $sex,
    'age' => $age,
    'barangay' => $barangay !== '' ? $barangay : null,
    'address' => $address !== '' ? $address : null,
    'religion' => $religion !== '' ? $religion : null,
    'civil_status' => $civilStatus !== '' ? $civilStatus : null,
    'date_of_birth' => $dateOfBirth !== '' ? $dateOfBirth : null,
    'father_name' => $fatherName !== '' ? $fatherName : null,
    'mother_name' => $motherName !== '' ? $motherName : null,
    'siblings' => $siblings !== '' ? $siblings : null,
    'school_last_attended' => $schoolLastAttended !== '' ? $schoolLastAttended : null,
    'skills' => $skills !== '' ? $skills : null,
    'work_experience' => $workExperience !== '' ? $workExperience : null,
    'membership_orgs' => $membershipOrgs !== '' ? $membershipOrgs : null,
    'category' => $category,
    'employment_status' => $employmentStatus,
    'mobile_number' => $mobileNumber !== '' ? $mobileNumber : null,
];

// On edit, grab the record's current mobile_number/auth_user_id BEFORE
// overwriting it, so we know (a) whether the mobile number actually
// changed and needs the login's metadata synced, and (b) whether this
// record somehow never got a login account and should get one now.
$existingRecord = null;
if ($isEdit) {
    $existingLookup = supabase_select_one($accessToken, 'youth_records', $recordId, 'mobile_number,auth_user_id');
    $existingRecord = $existingLookup['ok'] ? $existingLookup['row'] : null;
}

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

// ---- Keep the youth's login account in sync with the record. Every
// path here is best-effort: the youth_records row has already been
// saved successfully above, so a login-account hiccup is reported as
// a warning rather than rolled back into a failed save. ----
$loginWarning = '';
$savedRecordId = $isEdit ? $recordId : (string) ($result['row']['id'] ?? '');

if ($mobileNumber !== '' && $savedRecordId !== '') {
    $existingAuthUserId = $existingRecord['auth_user_id'] ?? null;

    if (!$isEdit || empty($existingAuthUserId)) {
        // New record, or an older record that was never given a login
        // (e.g. added before mobile numbers were collected) -- create
        // one now, seeded with the standard initial password.
        $authResult = supabase_admin_create_youth_user($mobileNumber, extract_last_name($fullName), $fullName);
        if ($authResult['ok']) {
            supabase_update($accessToken, 'youth_records', $savedRecordId, ['auth_user_id' => $authResult['user_id']]);
        } else {
            $loginWarning = ' The record was saved, but a login account could not be created: ' . $authResult['error'];
        }
    } elseif ($mobileNumber !== ($existingRecord['mobile_number'] ?? '')) {
        // Mobile number changed on an existing account. The login email
        // is NOT changed anymore -- only the name/mobile metadata is
        // updated. user_metadata updates are a shallow merge server-side,
        // so role/is_first_login (set at account creation) are untouched.
        $syncResult = supabase_admin_update_user($existingAuthUserId, [
            'user_metadata' => ['full_name' => $fullName, 'name' => $fullName, 'display_name' => $fullName, 'mobile_number' => $mobileNumber],
        ]);
        if (!$syncResult['ok']) {
            $loginWarning = ' The record was saved, but the linked login could not be updated: ' . $syncResult['error'];
        }
    } else {
        // Mobile number unchanged -- still refresh the name fields in
        // metadata in case that's what changed on this edit.
        supabase_admin_update_user($existingAuthUserId, ['user_metadata' => ['full_name' => $fullName, 'name' => $fullName, 'display_name' => $fullName, 'mobile_number' => $mobileNumber]]);
    }
}

// Best-effort activity log entry -- a failure here shouldn't undo the
// save that already succeeded, so its result is intentionally ignored.
supabase_insert($accessToken, 'activity_log', [
    'actor_id' => $_SESSION['user']['id'] ?? null,
    'actor_name' => $_SESSION['user']['name'] ?? 'Staff',
    'action' => ($_SESSION['user']['name'] ?? 'A staff member') . ' ' . $actionVerb . ' ' . $fullName,
    'color' => $color,
]);

$_SESSION['flash_success'] = ($isEdit ? 'Youth record updated.' : 'Youth record added.') . $loginWarning;
header('Location: ' . BASE_URL . '/dashboard/youth_records.php');
exit;