<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/app.php';
require_once __DIR__ . '/../includes/session_guard.php';
require_once __DIR__ . '/../includes/supabase_client.php';

require_role(['youth']);

// This handler serves two forms: the original "change your password" page
// (also shown once after the very first sign-in) and the new Settings page.
// The Settings form sends from=settings so the youth lands back where they
// started; anything else behaves exactly as before. Whitelisted, never used as a URL.
$fromSettings = (($_POST['from'] ?? '') === 'settings');
$errorPage = $fromSettings ? 'settings.php#password' : 'change_password.php';
$successPage = $fromSettings ? 'settings.php#password' : 'dashboard.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: ' . BASE_URL . '/youth_dashboard/change_password.php');
    exit;
}

function back_with_error(string $message, string $errorPage): void
{
    $_SESSION['flash_error'] = $message;
    header('Location: ' . BASE_URL . '/youth_dashboard/' . $errorPage);
    exit;
}

$submittedToken = $_POST['csrf_token'] ?? '';
$sessionToken = $_SESSION['csrf_token'] ?? '';
if ($sessionToken === '' || !hash_equals($sessionToken, $submittedToken)) {
    back_with_error('Your session expired before the form was submitted. Please try again.', $errorPage);
}

$newPassword = (string) ($_POST['new_password'] ?? ''); // never trim a password
$confirmPassword = (string) ($_POST['confirm_password'] ?? '');

if (strlen($newPassword) < 6) {
    back_with_error('Your new password must be at least 6 characters.', $errorPage);
}
if ($newPassword !== $confirmPassword) {
    back_with_error('Those two passwords don\'t match. Please try again.', $errorPage);
}

$accessToken = $_SESSION['user']['access_token'] ?? '';

// Self-service endpoint (the user's own access token), NOT the Admin
// API -- a youth can only ever change their own password this way,
// never anyone else's. See supabase_update_own_password() in
// supabase_client.php.
$result = supabase_update_own_password($accessToken, $newPassword);

if (!$result['ok']) {
    back_with_error($result['error'] ?? 'Could not update your password. Please try again.', $errorPage);
}

$_SESSION['flash_success'] = 'Password updated.';
header('Location: ' . BASE_URL . '/youth_dashboard/' . $successPage);
exit;