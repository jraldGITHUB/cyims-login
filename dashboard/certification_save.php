<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/app.php';
require_once __DIR__ . '/../includes/session_guard.php';
require_once __DIR__ . '/../includes/supabase_client.php';

// Adding a certification is Focal Person work, same as every other
// write in this app -- Head stays view-only.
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

// Same safe-relative-path pattern as training_participant_save.php --
// lets the caller (training_participants.php) send the person back to
// exactly the program page they were on, without this ever being
// turned into an open redirect.
$redirectToRaw = trim((string) ($_POST['redirect_to'] ?? ''));
$isSafeRelativePath = $redirectToRaw !== ''
    && str_starts_with($redirectToRaw, '/')
    && !str_starts_with($redirectToRaw, '//')
    && !preg_match('#^/\\\\#', $redirectToRaw);
$redirectBack = $isSafeRelativePath ? (BASE_URL . $redirectToRaw) : (BASE_URL . '/dashboard/training_programs.php');

function back_with_error(string $message, string $redirectBack): void
{
    $_SESSION['flash_error'] = $message;
    header('Location: ' . $redirectBack);
    exit;
}

$youthId = trim((string) ($_POST['youth_id'] ?? ''));
$certificationName = trim((string) ($_POST['certification_name'] ?? ''));
$issuedBy = trim((string) ($_POST['issued_by'] ?? ''));
$dateEarned = trim((string) ($_POST['date_earned'] ?? ''));

if ($youthId === '' || $certificationName === '') {
    back_with_error('A youth and a certification name are required.', $redirectBack);
}

$accessToken = $_SESSION['user']['access_token'] ?? '';

$result = supabase_insert($accessToken, 'youth_certifications', [
    'youth_id' => $youthId,
    'certification_name' => $certificationName,
    'issued_by' => $issuedBy !== '' ? $issuedBy : null,
    'date_earned' => $dateEarned !== '' ? $dateEarned : null,
    'created_by' => $_SESSION['user']['id'] ?? null,
]);

if (!$result['ok']) {
    back_with_error($result['error'] ?? 'Could not save this certification.', $redirectBack);
}

$_SESSION['flash_success'] = 'Certification added.';
header('Location: ' . $redirectBack);
exit;
