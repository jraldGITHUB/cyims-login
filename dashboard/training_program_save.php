<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/app.php';
require_once __DIR__ . '/../includes/session_guard.php';
require_once __DIR__ . '/../includes/supabase_client.php';

require_role(['focal_person']);

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: ' . BASE_URL . '/dashboard/training_programs.php');
    exit;
}

function tp_fail(string $message, array $oldInput, string $editId): void
{
    $_SESSION['flash_error'] = $message;
    $_SESSION['old_program_input'] = $oldInput;
    $target = $editId !== '' ? '/dashboard/training_programs.php?edit=' . urlencode($editId) : '/dashboard/training_programs.php?add=1';
    header('Location: ' . BASE_URL . $target);
    exit;
}

$submittedToken = $_POST['csrf_token'] ?? '';
if (($_SESSION['csrf_token'] ?? '') === '' || !hash_equals($_SESSION['csrf_token'], $submittedToken)) {
    $_SESSION['flash_error'] = 'Your session expired before the form was submitted. Please try again.';
    header('Location: ' . BASE_URL . '/dashboard/training_programs.php');
    exit;
}

$programId = trim((string) ($_POST['program_id'] ?? ''));
$isEdit = $programId !== '';
$oldInput = $_POST;

$name = trim((string) ($_POST['name'] ?? ''));
$description = trim((string) ($_POST['description'] ?? ''));
$status = (string) ($_POST['status'] ?? 'Upcoming');
$slotsRaw = trim((string) ($_POST['slots'] ?? ''));
$slots = (int) $slotsRaw;
$startDate = trim((string) ($_POST['start_date'] ?? ''));
$endDate = trim((string) ($_POST['end_date'] ?? ''));
$location = trim((string) ($_POST['location'] ?? ''));
$minAgeRaw = trim((string) ($_POST['min_age'] ?? ''));
$maxAgeRaw = trim((string) ($_POST['max_age'] ?? ''));
$educationRequirement = trim((string) ($_POST['education_requirement'] ?? ''));
$focusSkill = trim((string) ($_POST['focus_skill'] ?? ''));

// NEW: daily time + map pin
$startTime = trim((string) ($_POST['start_time'] ?? ''));
$endTime = trim((string) ($_POST['end_time'] ?? ''));
$latRaw = trim((string) ($_POST['latitude'] ?? ''));
$lngRaw = trim((string) ($_POST['longitude'] ?? ''));

if ($name === '') {
    tp_fail('Program name is required.', $oldInput, $programId);
}
if (!in_array($status, ['Upcoming', 'Active', 'Completed', 'Inactive'], true)) {
    tp_fail('Please select a valid status.', $oldInput, $programId);
}
if ($slotsRaw === '' || $slots < 0) {
    tp_fail('Slots must be a number of 0 or more.', $oldInput, $programId);
}
if ($startDate !== '' && $endDate !== '' && strtotime($endDate) < strtotime($startDate)) {
    tp_fail('End date can\'t be before the start date.', $oldInput, $programId);
}
if ($minAgeRaw !== '' && $maxAgeRaw !== '' && (int) $maxAgeRaw < (int) $minAgeRaw) {
    tp_fail('Max age can\'t be less than min age.', $oldInput, $programId);
}

// NEW: validate time (HH:MM) and the map pin
$isValidTime = static fn(string $t): bool => (bool) preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $t);
if ($startTime !== '' && !$isValidTime($startTime)) {
    tp_fail('Start time is not valid.', $oldInput, $programId);
}
if ($endTime !== '' && !$isValidTime($endTime)) {
    tp_fail('End time is not valid.', $oldInput, $programId);
}
if ($startTime !== '' && $endTime !== '' && $endTime <= $startTime) {
    tp_fail('End time must be later than the start time.', $oldInput, $programId);
}

$latitude = null;
$longitude = null;
if ($latRaw !== '' && $lngRaw !== '' && is_numeric($latRaw) && is_numeric($lngRaw)) {
    $latCandidate = (float) $latRaw;
    $lngCandidate = (float) $lngRaw;
    if ($latCandidate >= -90 && $latCandidate <= 90 && $lngCandidate >= -180 && $lngCandidate <= 180) {
        $latitude = $latCandidate;
        $longitude = $lngCandidate;
    }
}

// Inactive = no schedule: don't keep a time or pin for it.
if ($status === 'Inactive') {
    $startTime = '';
    $endTime = '';
    $latitude = null;
    $longitude = null;
}

$accessToken = $_SESSION['user']['access_token'] ?? '';

$payload = [
    'name' => $name,
    'description' => $description !== '' ? $description : null,
    'status' => $status,
    'slots' => $slots,
    'start_date' => $startDate !== '' ? $startDate : null,
    'end_date' => $endDate !== '' ? $endDate : null,
    'start_time' => $startTime !== '' ? $startTime : null,
    'end_time' => $endTime !== '' ? $endTime : null,
    'location' => $location !== '' ? $location : null,
    'latitude' => $latitude,
    'longitude' => $longitude,
    'min_age' => $minAgeRaw !== '' ? (int) $minAgeRaw : null,
    'max_age' => $maxAgeRaw !== '' ? (int) $maxAgeRaw : null,
    'education_requirement' => $educationRequirement !== '' ? $educationRequirement : null,
    'focus_skill' => $focusSkill !== '' ? $focusSkill : null,
];

if ($isEdit) {
    $result = supabase_update($accessToken, 'training_programs', $programId, $payload);
    $actionVerb = 'updated the training program';
} else {
    $result = supabase_insert($accessToken, 'training_programs', $payload);
    $actionVerb = 'added a new training program';
}

if (!$result['ok']) {
    tp_fail($result['error'] ?? 'Could not save the program. Please try again.', $oldInput, $programId);
}

supabase_insert($accessToken, 'activity_log', [
    'actor_id' => $_SESSION['user']['id'] ?? null,
    'actor_name' => $_SESSION['user']['name'] ?? 'Staff',
    'action' => ($_SESSION['user']['name'] ?? 'A staff member') . ' ' . $actionVerb . ': ' . $name,
    'color' => $isEdit ? 'gold' : 'green',
]);

$_SESSION['flash_success'] = $isEdit ? 'Program updated.' : 'Program added.';
header('Location: ' . BASE_URL . '/dashboard/training_programs.php');
exit;