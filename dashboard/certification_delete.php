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

$redirectToRaw = trim((string) ($_POST['redirect_to'] ?? ''));
$isSafeRelativePath = $redirectToRaw !== ''
    && str_starts_with($redirectToRaw, '/')
    && !str_starts_with($redirectToRaw, '//')
    && !preg_match('#^/\\\\#', $redirectToRaw);
$redirectBack = $isSafeRelativePath ? (BASE_URL . $redirectToRaw) : (BASE_URL . '/dashboard/training_programs.php');

$certificationId = trim((string) ($_POST['certification_id'] ?? ''));
if ($certificationId === '') {
    $_SESSION['flash_error'] = 'No certification was specified to remove.';
    header('Location: ' . $redirectBack);
    exit;
}

$accessToken = $_SESSION['user']['access_token'] ?? '';
$result = supabase_delete($accessToken, 'youth_certifications', $certificationId);

if (!$result['ok']) {
    $_SESSION['flash_error'] = $result['error'] ?? 'Could not remove this certification.';
    header('Location: ' . $redirectBack);
    exit;
}

$_SESSION['flash_success'] = 'Certification removed.';
header('Location: ' . $redirectBack);
exit;
