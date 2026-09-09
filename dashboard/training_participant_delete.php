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

$submittedToken = $_POST['csrf_token'] ?? '';
$sessionToken = $_SESSION['csrf_token'] ?? '';
if ($sessionToken === '' || !hash_equals($sessionToken, $submittedToken)) {
    $_SESSION['flash_error'] = 'Your session expired before the form was submitted. Please try again.';
    header('Location: ' . BASE_URL . '/dashboard/training_programs.php');
    exit;
}

$enrollmentId = trim((string) ($_POST['enrollment_id'] ?? ''));
$programId = trim((string) ($_POST['program_id'] ?? ''));
$redirectBack = BASE_URL . '/dashboard/training_participants.php?program_id=' . urlencode($programId);

if ($enrollmentId === '') {
    $_SESSION['flash_error'] = 'No participant was specified to remove.';
    header('Location: ' . $redirectBack);
    exit;
}

$accessToken = $_SESSION['user']['access_token'] ?? '';
$result = supabase_delete($accessToken, 'training_enrollments', $enrollmentId);

if (!$result['ok']) {
    $_SESSION['flash_error'] = $result['error'] ?? 'Could not remove this participant.';
    header('Location: ' . $redirectBack);
    exit;
}

$_SESSION['flash_success'] = 'Participant removed.';
header('Location: ' . $redirectBack);
exit;
