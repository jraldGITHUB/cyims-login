<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/app.php';
require_once __DIR__ . '/../includes/session_guard.php';
require_once __DIR__ . '/../includes/supabase_client.php';

// Enrolling/updating a participant is Focal Person work, same as every
// other write in this app -- Head stays view-only.
require_role(['focal_person']);

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: ' . BASE_URL . '/dashboard/training_programs.php');
    exit;
}

$submittedToken = $_POST['csrf_token'] ?? '';
$sessionToken = $_SESSION['csrf_token'] ?? '';
if ($sessionToken === '' || !hash_equals($sessionToken, $submittedToken)) {
    $_SESSION['flash_error'] = 'Your session expired before the form was submitted. Please try again.';
    header('Location: ' . BASE_URL . '/dashboard/training_programs.php');
    exit;
}

$programId = trim((string) ($_POST['program_id'] ?? ''));
$youthId = trim((string) ($_POST['youth_id'] ?? ''));
$status = (string) ($_POST['status'] ?? 'ongoing');
$enrollmentId = trim((string) ($_POST['enrollment_id'] ?? '')); // present only when updating an existing row's status

// Where to send the person back to. Defaults to the participants page
// for this program (the normal case, coming from training_participants.php
// itself) -- but a caller elsewhere (e.g. an "Enroll" button on the
// Recommendations page) can pass its own current URL instead, so
// enrolling someone doesn't yank the person away from whatever AI
// results they were looking at. Restricted to a same-site relative
// path (must start with a single "/", never "//" or "http(s)://") so
// this can never be turned into an open redirect.
$redirectToRaw = trim((string) ($_POST['redirect_to'] ?? ''));
$isSafeRelativePath = $redirectToRaw !== ''
    && str_starts_with($redirectToRaw, '/')
    && !str_starts_with($redirectToRaw, '//')
    && !preg_match('#^/\\\\#', $redirectToRaw);
$redirectBack = $isSafeRelativePath
    ? (BASE_URL . $redirectToRaw)
    : (BASE_URL . '/dashboard/training_participants.php?program_id=' . urlencode($programId));

function back_with_error(string $message, string $redirectBack): void
{
    $_SESSION['flash_error'] = $message;
    header('Location: ' . $redirectBack);
    exit;
}

if ($programId === '' || $youthId === '') {
    back_with_error('Missing program or youth.', $redirectBack);
}
if (!in_array($status, ['ongoing', 'completed', 'dropped'], true)) {
    back_with_error('Invalid status.', $redirectBack);
}

$accessToken = $_SESSION['user']['access_token'] ?? '';

// Only NEW enrollments are gated by program status -- someone already
// enrolled can still have their status updated (e.g. marking a final
// Completed once a program wraps up) even after the program itself is
// no longer Active/Upcoming. Active and Upcoming both accept new
// participants -- recruiting people ahead of a program's start date is
// normal, they just wait as "ongoing" until it actually begins.
// Completed and Inactive don't. This check runs here rather than only
// in the UI because two different pages POST to this same file (this
// page's own "Add a participant" form, and the "Enroll in this
// program" button on youth_recommend.php) -- checking it once here
// covers both instead of needing the same rule duplicated (and
// possibly drifting) in two places.
if ($enrollmentId === '') {
    $programCheck = supabase_select_one($accessToken, 'training_programs', $programId, 'status');
    if (!$programCheck['ok'] || $programCheck['row'] === null) {
        back_with_error('That training program could not be found.', $redirectBack);
    }
    if (!in_array($programCheck['row']['status'] ?? '', ['Active', 'Upcoming'], true)) {
        back_with_error('New participants can only be enrolled while a program is Active or Upcoming.', $redirectBack);
    }
}

if ($enrollmentId !== '') {
    // Updating an existing enrollment's status only.
    $result = supabase_update($accessToken, 'training_enrollments', $enrollmentId, [
        'status' => $status,
        'updated_at' => date('c'),
    ]);
} else {
    // Adding a new participant. training_enrollments has a
    // UNIQUE(youth_id, program_id) constraint, so a duplicate (e.g. a
    // double form submit) fails cleanly here rather than creating a
    // second row for the same pairing -- turned into a friendly
    // message below instead of a raw Postgres error.
    $result = supabase_insert($accessToken, 'training_enrollments', [
        'youth_id' => $youthId,
        'program_id' => $programId,
        'status' => $status,
        'created_by' => $_SESSION['user']['id'] ?? null,
    ]);
}

if (!$result['ok']) {
    $error = $result['error'] ?? 'Could not save this participant.';
    if (stripos($error, 'duplicate') !== false || stripos($error, 'unique') !== false) {
        $error = 'That youth is already enrolled in this program.';
    }
    back_with_error($error, $redirectBack);
}

$_SESSION['flash_success'] = $enrollmentId !== '' ? 'Status updated.' : 'Participant added.';
header('Location: ' . $redirectBack);
exit;