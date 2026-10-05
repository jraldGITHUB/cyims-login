<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/app.php';
require_once __DIR__ . '/../includes/session_guard.php';
require_once __DIR__ . '/../includes/supabase_client.php';

// Replaces the old "Focal Person enrolls directly" action. The focal person
// only INVITES (or cancels a pending invitation). The enrollment itself is
// created later, when the youth accepts from their own dashboard
// (see youth/invitation_respond.php + respond_to_invitation() in
// sql/training_invitations.sql).
require_role(['focal_person']);

$accessToken = $_SESSION['user']['access_token'] ?? '';
$userId = $_SESSION['user']['id'] ?? null;

/**
 * Redirects to a local path only. Accepts a path like
 * "/dashboard/training_participants.php?program_id=..." with or without
 * BASE_URL's path prefix already on it (REQUEST_URI includes the prefix,
 * hand-written paths don't).
 */
function invitation_redirect(string $to): void
{
    $fallback = '/dashboard/training_programs.php';
    if (
        $to === '' || $to[0] !== '/' || str_starts_with($to, '//')
        || str_contains($to, "\r") || str_contains($to, "\n") || str_contains($to, '\\')
        || !str_contains($to, '/dashboard/')
    ) {
        $to = $fallback;
    }

    $basePath = rtrim((string) (parse_url(BASE_URL, PHP_URL_PATH) ?? ''), '/');
    if ($basePath !== '' && !str_starts_with($to, $basePath . '/')) {
        $to = $basePath . $to;
    }

    header('Location: ' . $to);
    exit;
}

$redirect = (string) ($_POST['redirect_to'] ?? '/dashboard/training_programs.php');

if (
    $_SERVER['REQUEST_METHOD'] !== 'POST'
    || !hash_equals((string) ($_SESSION['csrf_token'] ?? ''), (string) ($_POST['csrf_token'] ?? ''))
) {
    $_SESSION['flash_error'] = 'Invalid request. Please try again.';
    invitation_redirect($redirect);
}

$action = (string) ($_POST['action'] ?? 'send');
$programId = trim((string) ($_POST['program_id'] ?? ''));
$youthId = trim((string) ($_POST['youth_id'] ?? ''));

if ($programId === '' || $youthId === '') {
    $_SESSION['flash_error'] = 'Missing program or youth.';
    invitation_redirect($redirect);
}

// ---- Cancel a pending invitation ----
if ($action === 'cancel') {
    supabase_request_multi([[
        'method' => 'PATCH',
        'path' => '/rest/v1/training_invitations'
            . '?program_id=eq.' . urlencode($programId)
            . '&youth_id=eq.' . urlencode($youthId)
            . '&status=eq.pending',
        'headers' => ['Authorization: Bearer ' . $accessToken, 'Content-Type: application/json'],
        'body' => ['status' => 'cancelled', 'responded_at' => gmdate('c')],
    ]]);
    $_SESSION['flash_success'] = 'Invitation cancelled.';
    invitation_redirect($redirect);
}

// ---- Send ----
$programResult = supabase_select_one($accessToken, 'training_programs', $programId, 'id,name,status,slots');
$program = $programResult['row'] ?? null;
if (!$programResult['ok'] || $program === null) {
    $_SESSION['flash_error'] = 'That training program could not be found.';
    invitation_redirect($redirect);
}

if (!in_array($program['status'] ?? '', ['Active', 'Upcoming'], true)) {
    $_SESSION['flash_error'] = 'Invitations can only be sent while a program is Active or Upcoming.';
    invitation_redirect($redirect);
}

// Only youth who have a login account can be invited -- otherwise the
// invitation would sit on a dashboard nobody can open. Fails CLOSED: if the
// check itself can't run, nothing is sent. (The database enforces the same
// rule in the insert policy, so this is the friendly message, not the only
// guard.)
$youthResult = supabase_select(
    $accessToken,
    'youth_records',
    'select=id,auth_user_id&id=eq.' . urlencode($youthId)
);
if (!($youthResult['ok'] ?? false)) {
    $_SESSION['flash_error'] = 'Could not verify that this youth has an account, so no invitation was sent. Please try again.';
    invitation_redirect($redirect);
}
if (empty($youthResult['rows'][0]['auth_user_id'])) {
    $_SESSION['flash_error'] = 'This youth does not have an account yet, so they cannot be invited. Create their login under Manage Accounts first.';
    invitation_redirect($redirect);
}

// Already ongoing/completed in this program? (a dropped row doesn't block --
// dropping out isn't a permanent disqualification)
$enrollResult = supabase_select(
    $accessToken,
    'training_enrollments',
    'select=id,status&program_id=eq.' . urlencode($programId) . '&youth_id=eq.' . urlencode($youthId)
);
foreach ($enrollResult['rows'] ?? [] as $e) {
    if (($e['status'] ?? '') !== 'dropped') {
        $_SESSION['flash_error'] = 'That youth is already in this program.';
        invitation_redirect($redirect);
    }
}

$insert = supabase_insert($accessToken, 'training_invitations', [[
    'program_id' => $programId,
    'youth_id' => $youthId,
    'status' => 'pending',
    'invited_by' => $userId,
]]);

if (!($insert['ok'] ?? false)) {
    // The partial unique index (one pending invite per youth per program)
    // is the most likely cause.
    $_SESSION['flash_error'] = 'Could not send the invitation -- one may already be pending for this youth.';
} else {
    $_SESSION['flash_success'] = 'Invitation sent. The youth will see it on their dashboard.';
}

invitation_redirect($redirect);