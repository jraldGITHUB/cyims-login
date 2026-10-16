<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/app.php';
require_once __DIR__ . '/../includes/session_guard.php';
require_once __DIR__ . '/../includes/supabase_client.php';

// Put this file in the SAME folder as your youth dashboard page -- the
// dashboard form posts to "invitation_respond.php" by relative URL.
require_role(['youth']);

$accessToken = $_SESSION['user']['access_token'] ?? '';

/** Only ever bounce back to a local path (the dashboard page that posted here). */
function youth_return_path(string $candidate): string
{
    if (
        $candidate === '' || $candidate[0] !== '/' || str_starts_with($candidate, '//')
        || str_contains($candidate, "\r") || str_contains($candidate, "\n") || str_contains($candidate, '\\')
    ) {
        return '../index.php';
    }
    return $candidate;
}

$back = youth_return_path((string) ($_POST['return_to'] ?? ''));

if (
    $_SERVER['REQUEST_METHOD'] !== 'POST'
    || !hash_equals((string) ($_SESSION['csrf_token'] ?? ''), (string) ($_POST['csrf_token'] ?? ''))
) {
    $_SESSION['flash_error'] = 'Invalid request. Please try again.';
    header('Location: ' . $back);
    exit;
}

$invitationId = trim((string) ($_POST['invitation_id'] ?? ''));
$accept = ($_POST['decision'] ?? '') === 'accept';

if ($invitationId === '') {
    $_SESSION['flash_error'] = 'Missing invitation.';
    header('Location: ' . $back);
    exit;
}

// ---- One program at a time ----
// A youth may hold several pending invitations (staff can invite them to
// other programs at any time), but can only JOIN a new program while they
// have no ongoing one. Declining is always allowed. Fails CLOSED: if the
// check can't run, the join is not attempted.
if ($accept) {
    [$histRaw] = supabase_request_multi([[
        'method' => 'GET',
        'path' => '/rest/v1/youth_training_history?select=ongoing_programs',
        'headers' => ['Authorization: Bearer ' . $accessToken],
    ]]);
    $hist = supabase_select_shape($histRaw);

    if (!($hist['ok'] ?? false)) {
        $_SESSION['flash_error'] = 'Could not check your current program, so nothing was changed. Please try again.';
        header('Location: ' . $back);
        exit;
    }

    $ongoing = $hist['rows'][0]['ongoing_programs'] ?? [];
    if (is_array($ongoing) && !empty($ongoing)) {
        $_SESSION['flash_error'] = 'You are already in "' . (string) reset($ongoing)
            . '". You can only join one program at a time. You can join another after you finish or drop it.';
        header('Location: ' . $back);
        exit;
    }
}

// respond_to_invitation() is SECURITY DEFINER and re-checks everything
// server-side: the invitation must belong to THIS youth (current_youth_id()),
// still be pending, the program must still be Active/Upcoming, and a slot
// must be free. It returns one row: { result: accepted|declined|full|... }.
[$raw] = supabase_request_multi([[
    'method' => 'POST',
    'path' => '/rest/v1/rpc/respond_to_invitation',
    'headers' => ['Authorization: Bearer ' . $accessToken, 'Content-Type: application/json'],
    'body' => ['p_invitation_id' => $invitationId, 'p_accept' => $accept],
]]);

$res = supabase_select_shape($raw);
$outcome = '';
if ($res['ok'] ?? false) {
    $outcome = (string) ($res['rows'][0]['result'] ?? '');
}

$messages = [
    'accepted' => ['flash_success', 'You joined the training program. You can see it under "Ongoing" below.'],
    'declined' => ['flash_success', 'Invitation declined.'],
    'full' => ['flash_error', 'Sorry, this program is already full.'],
    'program_closed' => ['flash_error', 'This program is no longer accepting participants.'],
    'not_found' => ['flash_error', 'That invitation is no longer available.'],
];
[$flashKey, $flashMsg] = $messages[$outcome] ?? ['flash_error', 'Something went wrong. Please try again.'];
$_SESSION[$flashKey] = $flashMsg;

header('Location: ' . $back);
exit;