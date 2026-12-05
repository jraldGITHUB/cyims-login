<?php
declare(strict_types=1);

require_once __DIR__ . '/config/app.php';
require_once __DIR__ . '/includes/supabase_client.php';

/**
 * Only ever reached via the form POST in youth_login.php. Mirrors
 * login_process.php's conventions (CSRF, session-scoped lockout,
 * $_SESSION['user'] shape) with one structural difference: youth have
 * no staff role, so role/full_name/is_first_login come from Supabase
 * Auth's own user_metadata.
 *
 * TROUBLESHOOTING: to see Supabase's real reason on the sign-in page, add
 *   define('YOUTH_LOGIN_DEBUG', true);
 * to config/app.php, try to sign in, then remove it again.
 */
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: ' . BASE_URL . '/youth_login.php');
    exit;
}

/**
 * Safety net only: the real youth_password_candidates() lives elsewhere in
 * your project and is used when it exists. This simpler copy only runs if
 * that one is missing, so the login page can never crash on it.
 *
 * @return string[]
 */
if (!function_exists('youth_password_candidates')) {
    function youth_password_candidates(string $password): array
    {
        $lower = mb_strtolower($password);
        $candidates = [$password, $lower, mb_convert_case($lower, MB_CASE_TITLE, 'UTF-8')];
        return array_values(array_unique($candidates));
    }
}

function fail(string $message, ?string $keepMobile = null): void
{
    if (session_status() === PHP_SESSION_NONE) {
        session_start();
    }
    $_SESSION['flash_error'] = $message;
    if ($keepMobile !== null) {
        $_SESSION['old_mobile'] = $keepMobile;
    }
    header('Location: ' . BASE_URL . '/youth_login.php');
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
$mobileNumber = trim((string) ($_POST['mobile_number'] ?? ''));
$password = (string) ($_POST['password'] ?? ''); // never trim a password
$remember = !empty($_POST['remember']);

if ($mobileNumber === '' || $password === '') {
    fail('Please enter both your mobile number and password.', $mobileNumber);
}

if (!preg_match('/^09\d{9}$/', $mobileNumber)) {
    fail('That doesn\'t look like a valid mobile number. It should be 11 digits starting with 09.', $mobileNumber);
}

// ---- Basic lockout, scoped to this browser session -------------------
// Same throttle as the staff login (see login_process.php), but under
// its own session keys ('youth_*') so a youth's failed attempts never
// share a counter with a staff member's, even on the same browser.
// Same caveat as login_process.php: this is not a substitute for a
// persistent, IP-aware rate limiter.
$lockedUntil = (int) ($_SESSION['youth_locked_until'] ?? 0);
if ($lockedUntil > time()) {
    $waitMinutes = (int) ceil(($lockedUntil - time()) / 60);
    fail("Too many failed attempts. Please wait about {$waitMinutes} minute(s) and try again.", $mobileNumber);
}

// ---- Authenticate against Supabase -----------------------------------
// Youth type a mobile number; Supabase Auth needs an email-shaped identifier,
// so supabase_sign_in_youth() turns the number into the hidden login key the
// account was created with (see youth_synthetic_email() in supabase_client.php).
// Free: no SMS provider needed. Each password form (as typed, lowercase,
// Title-Case...) is tried in turn and the whole thing still counts as ONE
// attempt toward the lockout below.
$signIn = [
    'ok' => false,
    'access_token' => null,
    'refresh_token' => null,
    'user_id' => null,
    'user_metadata' => [],
    'error' => null,
];
$reasons = [];

foreach (youth_password_candidates($password) as $candidate) {
    $signIn = supabase_sign_in_youth($mobileNumber, $candidate);
    if ($signIn['ok']) {
        break;
    }
    $reasons['login'] = (string) ($signIn['error'] ?? 'unknown');
}

if (!$signIn['ok'] || !$signIn['access_token'] || !$signIn['user_id']) {
    // Server-side log: Supabase's real reasons (never shown to the user unless debugging).
    error_log('Youth login failed for ' . $mobileNumber . ': ' . json_encode($reasons));

    // A disabled youth login is banned in Auth. Say so instead of "invalid".
    foreach ($reasons as $why) {
        if (stripos($why, 'banned') !== false) {
            fail('Your login has been disabled. Please contact the MSWDO office.', $mobileNumber);
        }
    }

    $_SESSION['youth_failed_attempts'] = (int) ($_SESSION['youth_failed_attempts'] ?? 0) + 1;

    if ($_SESSION['youth_failed_attempts'] >= MAX_LOGIN_ATTEMPTS) {
        $_SESSION['youth_locked_until'] = time() + LOGIN_LOCKOUT_SECONDS;
        $_SESSION['youth_failed_attempts'] = 0;
        fail('Too many failed attempts. Please wait 5 minutes and try again.', $mobileNumber);
    }

    // Generic message on purpose -- never confirm whether that mobile
    // number is registered.
    $message = 'Invalid mobile number or password.';
    if (defined('YOUTH_LOGIN_DEBUG') && YOUTH_LOGIN_DEBUG) {
        $message .= ' [debug] ' . json_encode($reasons);
    }
    fail($message, $mobileNumber);
}

// ---- Confirm this is actually a youth account --------------------------
// Defense in depth: RLS policies scope youth_records access by
// auth.jwt()'s user_metadata role claim, not by this check -- but
// rejecting here too means a mis-issued or tampered account can't even
// reach the youth dashboard shell.
$metadata = $signIn['user_metadata'] ?? [];

if (($metadata['role'] ?? null) !== 'youth') {
    supabase_sign_out($signIn['access_token']);
    fail('This sign-in is for registered youth accounts only.', $mobileNumber);
}

// ---- Establish the local session --------------------------------------
// Reset every counter now that sign-in succeeded.
unset($_SESSION['youth_failed_attempts'], $_SESSION['youth_locked_until']);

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
    'name' => $metadata['full_name'] ?? $mobileNumber,
    'role' => 'youth',
    'mobile_number' => $metadata['mobile_number'] ?? $mobileNumber,
    // Kept so the youth dashboard/change-password page can call
    // Supabase REST on this user's behalf and stay covered by RLS,
    // same reasoning as the staff session.
    'access_token' => $signIn['access_token'],
    'refresh_token' => $signIn['refresh_token'],
];
$_SESSION['last_active'] = time();

// ---- One-time "want to change your password?" prompt -------------------
// is_first_login was set true when the account was created
// (supabase_admin_create_youth_user()). It's flipped off HERE, the
// moment the prompt is offered -- not when the youth actually changes
// anything -- so it fires exactly once and never nags them again on
// later logins, whether they use it or skip it that first time.
if (!empty($metadata['is_first_login'])) {
    supabase_admin_update_user($signIn['user_id'], ['user_metadata' => ['is_first_login' => false]]);
    header('Location: ' . BASE_URL . '/youth_dashboard/change_password.php?first_login=1');
    exit;
}

header('Location: ' . BASE_URL . '/youth_dashboard/dashboard.php');
exit;