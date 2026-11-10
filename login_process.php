<?php
declare(strict_types=1);

require_once __DIR__ . '/config/app.php';
require_once __DIR__ . '/includes/supabase_client.php';

/**
 * Only ever reached via the form POST in login.php.
 */
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: ' . BASE_URL . '/login.php');
    exit;
}

function fail(string $message, ?string $keepEmail = null): void
{
    if (session_status() === PHP_SESSION_NONE) {
        session_start();
    }
    $_SESSION['flash_error'] = $message;
    if ($keepEmail !== null) {
        $_SESSION['old_email'] = $keepEmail;
    }
    header('Location: ' . BASE_URL . '/login.php');
    exit;
}

session_start();

// ---- CSRF check -----------------------------------------------------
$submittedToken = $_POST['csrf_token'] ?? '';
$sessionToken = $_SESSION['csrf_token'] ?? '';
if ($sessionToken === '' || !hash_equals($sessionToken, $submittedToken)) {
    fail('Your session expired before the form was submitted. Please try again.');
}
unset($_SESSION['csrf_token']); // one-time use

// ---- Basic input handling -------------------------------------------
$email = trim((string) ($_POST['email'] ?? ''));
$password = (string) ($_POST['password'] ?? ''); // never trim a password
$remember = !empty($_POST['remember']);

if ($email === '' || $password === '') {
    fail('Please enter both your email and password.', $email);
}

if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
    fail('That doesn\'t look like a valid email address.', $email);
}

// ---- Basic lockout, scoped to this browser session -------------------
// This throttles repeated guesses from one browser/tab. It is not a
// substitute for a persistent, IP-aware rate limiter -- for a production
// rollout, track attempts in the database instead of $_SESSION.
$lockedUntil = (int) ($_SESSION['locked_until'] ?? 0);
if ($lockedUntil > time()) {
    $waitMinutes = (int) ceil(($lockedUntil - time()) / 60);
    fail("Too many failed attempts. Please wait about {$waitMinutes} minute(s) and try again.", $email);
}

// ---- Authenticate against Supabase -----------------------------------
$signIn = supabase_sign_in($email, $password);

if (!$signIn['ok'] || !$signIn['access_token'] || !$signIn['user_id']) {
    // Inactive staff are banned in Auth, so Supabase refuses the sign-in
    // itself. Say so clearly instead of "Invalid email or password".
    if (stripos((string) ($signIn['error'] ?? ''), 'banned') !== false) {
        fail('Your account has been deactivated. Contact the MSWDO Head.', $email);
    }

    $_SESSION['failed_attempts'] = (int) ($_SESSION['failed_attempts'] ?? 0) + 1;

    if ($_SESSION['failed_attempts'] >= MAX_LOGIN_ATTEMPTS) {
        $_SESSION['locked_until'] = time() + LOGIN_LOCKOUT_SECONDS;
        $_SESSION['failed_attempts'] = 0;
        fail('Too many failed attempts. Please wait 5 minutes and try again.', $email);
    }

    // Generic message on purpose -- never confirm whether the email exists.
    fail('Invalid email or password.', $email);
}

// ---- Read role + status from the account itself (Auth app_metadata) ----
// app_metadata can only be changed through the admin API, so a signed-in
// user cannot give themselves a role. The same values are inside the access
// token, which is what the database's role checks (is_mswdo_head() etc.) read.
$appMeta = $signIn['app_metadata'] ?? [];
$userMeta = $signIn['user_metadata'] ?? [];
$role = (string) ($appMeta['role'] ?? '');

if (!in_array($role, ['head', 'focal_person'], true)) {
    supabase_sign_out($signIn['access_token']);
    fail('Your account is not set up as MSWDO staff. Contact the system administrator.', $email);
}

if (($appMeta['status'] ?? 'active') !== 'active') {
    supabase_sign_out($signIn['access_token']);
    fail('Your account has been deactivated. Contact the MSWDO Head.', $email);
}

$destination = $role === 'head' ? '/dashboard/head.php' : '/dashboard/focal.php';

// ---- Establish the local session --------------------------------------
// Reset every counter now that sign-in succeeded.
unset($_SESSION['failed_attempts'], $_SESSION['locked_until']);

if ($remember) {
    // 30 days. Only meaningful on a personal device -- the UI already
    // says so next to the checkbox.
    session_set_cookie_params([
        'lifetime' => 60 * 60 * 24 * 30,
        'path' => '/',
        'secure' => !empty($_SERVER['HTTPS']),
        'httponly' => true,
        'samesite' => 'Strict',
    ]);
}

// New session ID on privilege change, to prevent session fixation.
session_regenerate_id(true);

$_SESSION['user'] = [
    'id' => $signIn['user_id'],
    'name' => $userMeta['full_name'] ?? $userMeta['name'] ?? $userMeta['display_name'] ?? $email,
    'role' => $role,
    // Kept so future modules (youth records, program management, etc.)
    // can call Supabase REST on this user's behalf and stay covered by
    // the same Row Level Security policies enforced here.
    'access_token' => $signIn['access_token'],
    'refresh_token' => $signIn['refresh_token'],
];
$_SESSION['last_active'] = time();

header('Location: ' . BASE_URL . $destination);
exit;