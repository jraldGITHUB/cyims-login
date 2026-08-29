<?php
declare(strict_types=1);

require_once __DIR__ . '/config/app.php';
require_once __DIR__ . '/includes/supabase_client.php';

/**
 * Youth sign-in handler.
 *
 * Deliberately mirrors login_process.php line-for-line wherever the
 * logic is identical (CSRF check, session-scoped lockout, Supabase Auth
 * sign-in, profile lookup) so the two flows can't quietly drift apart.
 * The only real differences: this accepts profile role 'youth' instead
 * of 'focal_person'/'head', and sends the youth to /youth/dashboard.php.
 *
 * ASSUMPTION -- confirm before deploying: this expects youth accounts to
 * be regular Supabase Auth users (email + password), with a row in
 * public.profiles carrying role = 'youth'. That means:
 *   1. public.profiles' role check constraint needs 'youth' added
 *      alongside the existing 'focal_person' / 'head' values.
 *   2. Youth accounts get created the same way staff accounts do today
 *      (Supabase Auth user + matching profiles row) -- most likely by a
 *      focal person during registration, not self-signup, so youth_records
 *      and the auth user/profile are probably two separate steps unless
 *      you decide to link them (e.g. a youth_id column on profiles
 *      pointing back to youth_records.id).
 * If youth authentication is meant to work differently (e.g. no
 * passwords, a staff-issued access code instead), this file's Supabase
 * calls stay valid but the "no MSWDO profile yet" / role-check messaging
 * below should be adjusted to match.
 */

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: ' . BASE_URL . '/youth_login.php');
    exit;
}

function fail_youth(string $message, ?string $keepEmail = null): void
{
    if (session_status() === PHP_SESSION_NONE) {
        session_start();
    }
    $_SESSION['flash_error'] = $message;
    if ($keepEmail !== null) {
        $_SESSION['old_email'] = $keepEmail;
    }
    header('Location: ' . BASE_URL . '/youth_login.php');
    exit;
}

session_start();

// ---- CSRF check -----------------------------------------------------
$submittedToken = $_POST['csrf_token'] ?? '';
$sessionToken = $_SESSION['csrf_token'] ?? '';
if ($sessionToken === '' || !hash_equals($sessionToken, $submittedToken)) {
    fail_youth('Your session expired before the form was submitted. Please try again.');
}
unset($_SESSION['csrf_token']); // one-time use

// ---- Basic input handling -------------------------------------------
$email = trim((string) ($_POST['email'] ?? ''));
$password = (string) ($_POST['password'] ?? ''); // never trim a password
$remember = !empty($_POST['remember']);

if ($email === '' || $password === '') {
    fail_youth('Please enter both your email and password.', $email);
}

if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
    fail_youth('That doesn\'t look like a valid email address.', $email);
}

// ---- Basic lockout, scoped to this browser session -------------------
// Same session-scoped throttle as login_process.php uses -- see the note
// there about swapping this for a persistent, IP-aware limiter in
// production. Kept in a separate counter (youth_failed_attempts /
// youth_locked_until) so a youth and a staff member sharing a browser
// don't lock each other out.
$lockedUntil = (int) ($_SESSION['youth_locked_until'] ?? 0);
if ($lockedUntil > time()) {
    $waitMinutes = (int) ceil(($lockedUntil - time()) / 60);
    fail_youth("Too many failed attempts. Please wait about {$waitMinutes} minute(s) and try again.", $email);
}

// ---- Authenticate against Supabase -----------------------------------
$signIn = supabase_sign_in($email, $password);

if (!$signIn['ok'] || !$signIn['access_token'] || !$signIn['user_id']) {
    $_SESSION['youth_failed_attempts'] = (int) ($_SESSION['youth_failed_attempts'] ?? 0) + 1;

    if ($_SESSION['youth_failed_attempts'] >= MAX_LOGIN_ATTEMPTS) {
        $_SESSION['youth_locked_until'] = time() + LOGIN_LOCKOUT_SECONDS;
        $_SESSION['youth_failed_attempts'] = 0;
        fail_youth('Too many failed attempts. Please wait a few minutes and try again.', $email);
    }

    // Generic message on purpose -- never confirm whether the email exists.
    fail_youth('Invalid email or password.', $email);
}

// ---- Load role from public.profiles -----------------------------------
$profileResult = supabase_get_profile($signIn['access_token'], $signIn['user_id']);

if (!$profileResult['ok'] || !$profileResult['profile']) {
    supabase_sign_out($signIn['access_token']);
    fail_youth('Your account has no profile yet. Ask your barangay MSWDO focal person to register you.', $email);
}

$profile = $profileResult['profile'];

if (($profile['status'] ?? 'inactive') !== 'active') {
    supabase_sign_out($signIn['access_token']);
    fail_youth('Your account has been deactivated. Contact your barangay MSWDO focal person.', $email);
}

if (($profile['role'] ?? null) !== 'youth') {
    // A staff account trying to sign in through the youth form -- point
    // them at the right page instead of a generic error.
    supabase_sign_out($signIn['access_token']);
    fail_youth('This looks like a staff account. Please use the staff sign-in page instead.', $email);
}

// ---- Establish the local session --------------------------------------
// Reset every counter now that sign-in succeeded.
unset($_SESSION['youth_failed_attempts'], $_SESSION['youth_locked_until']);

if ($remember) {
    // 30 days, same as the staff login's "keep me signed in" -- only
    // meaningful on a personal device, which the UI already says.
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
    'name' => $profile['full_name'] ?? $email,
    'role' => $profile['role'],
    // Kept for the same reason login_process.php keeps it: so
    // youth-facing modules can call Supabase REST on this user's
    // behalf and stay covered by the same Row Level Security policies
    // enforced here (e.g. a policy scoping youth_records reads to
    // "this youth can only see their own row").
    'access_token' => $signIn['access_token'],
    'refresh_token' => $signIn['refresh_token'],
];
$_SESSION['last_active'] = time();

header('Location: ' . BASE_URL . '/youth/dashboard.php');
exit;
