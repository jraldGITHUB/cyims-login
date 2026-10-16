<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/app.php';
require_once __DIR__ . '/../includes/session_guard.php';
require_once __DIR__ . '/../includes/supabase_client.php';

require_role(['youth']);

// While fixing drop problems, show the technical reason on screen. Set to
// false once dropping works so youth only see the friendly message.
const DROP_DEBUG = true;

$home = BASE_URL . '/youth_dashboard/dashboard.php';

// Only allow redirecting back to a path on this site.
$returnTo = (string) ($_POST['return_to'] ?? '');
$redirect = ($returnTo !== '' && $returnTo[0] === '/' && strpos($returnTo, '//') !== 0) ? $returnTo : $home;

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: ' . $home);
    exit;
}

$submittedToken = $_POST['csrf_token'] ?? '';
if (($_SESSION['csrf_token'] ?? '') === '' || !hash_equals($_SESSION['csrf_token'], $submittedToken)) {
    $_SESSION['flash_error'] = 'Your session expired. Please try again.';
    header('Location: ' . $redirect);
    exit;
}

$programId = trim((string) ($_POST['program_id'] ?? ''));
if (!preg_match('/^[0-9a-fA-F-]{36}$/', $programId)) {
    $_SESSION['flash_error'] = 'Invalid program.';
    header('Location: ' . $redirect);
    exit;
}

$accessToken = $_SESSION['user']['access_token'] ?? '';

[$raw] = supabase_request_multi([
    ['method' => 'POST', 'path' => '/rest/v1/rpc/drop_my_enrollment',
     'headers' => ['Authorization: Bearer ' . $accessToken, 'Content-Type: application/json'],
     'body' => ['p_program_id' => $programId]],
]);
$result = supabase_select_shape($raw);

if (!($result['ok'] ?? false)) {
    $detail = trim((string) ($result['error'] ?? ''));
    error_log('drop_my_enrollment failed: ' . $detail);
    $_SESSION['flash_error'] = 'Could not drop the program. Please try again.'
        . (DROP_DEBUG && $detail !== '' ? ' [' . substr($detail, 0, 240) . ']' : '');
} elseif (!empty($result['rows'][0]['dropped'])) {
    $_SESSION['flash_success'] = 'You dropped the program. Your slot has been freed.';
} else {
    $_SESSION['flash_error'] = 'You are not currently enrolled in that program.';
}

header('Location: ' . $redirect);
exit;