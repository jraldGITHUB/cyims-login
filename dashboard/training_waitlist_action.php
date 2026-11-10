<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/app.php';
require_once __DIR__ . '/../includes/session_guard.php';
require_once __DIR__ . '/../includes/supabase_client.php';

/**
 * Add / remove a youth on a program's waitlist. Only reached from the
 * Recommendations page. Uses the signed-in staff member's own access token,
 * so the training_waitlist RLS policies apply.
 */
require_role(['focal_person']);

$fallback = BASE_URL . '/dashboard/';

/** Sends the user back to the page they came from, with a one-time message. */
function waitlist_back(string $to, string $type, string $msg): void
{
    $_SESSION[$type === 'ok' ? 'flash_success' : 'flash_error'] = $msg;
    header('Location: ' . $to);
    exit;
}

// Only local paths are accepted as a return address.
$to = (string) ($_POST['redirect_to'] ?? '');
if (preg_match('#^/(?!/)[^\r\n]*$#', $to) !== 1) {
    $to = $fallback;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    waitlist_back($to, 'error', 'Invalid request.');
}

if (!hash_equals((string) ($_SESSION['csrf_token'] ?? ''), (string) ($_POST['csrf_token'] ?? ''))) {
    waitlist_back($to, 'error', 'Your session expired. Please try again.');
}

$accessToken = (string) ($_SESSION['user']['access_token'] ?? '');
$userId = (string) ($_SESSION['user']['id'] ?? '');
$action = (string) ($_POST['action'] ?? '');
$programId = trim((string) ($_POST['program_id'] ?? ''));
$youthId = trim((string) ($_POST['youth_id'] ?? ''));

$uuidOk = static fn (string $v): bool => preg_match('/^[0-9a-f-]{36}$/i', $v) === 1;
if (!$uuidOk($programId) || !$uuidOk($youthId)) {
    waitlist_back($to, 'error', 'Invalid program or youth.');
}

if ($action === 'add') {
    $prog = supabase_select_one($accessToken, 'training_programs', $programId, 'id,status');
    $status = (string) ($prog['row']['status'] ?? '');
    if (!$prog['ok'] || $prog['row'] === null || !in_array($status, ['Active', 'Upcoming'], true)) {
        waitlist_back($to, 'error', 'This program is not open for the waitlist.');
    }

    $r = supabase_insert($accessToken, 'training_waitlist', [
        'program_id' => $programId,
        'youth_id' => $youthId,
        'created_by' => $userId !== '' ? $userId : null,
    ]);
    if (!$r['ok']) {
        $already = stripos((string) $r['error'], 'duplicate') !== false;
        waitlist_back($to, $already ? 'ok' : 'error', $already ? 'Already on the waitlist.' : 'Could not update the waitlist: ' . $r['error']);
    }
    waitlist_back($to, 'ok', 'Added to the waitlist.');
}

if ($action === 'remove') {
    $r = supabase_request(
        'DELETE',
        '/rest/v1/training_waitlist?program_id=eq.' . urlencode($programId) . '&youth_id=eq.' . urlencode($youthId),
        ['Authorization: Bearer ' . $accessToken]
    );
    if (!$r['ok']) {
        waitlist_back($to, 'error', 'Could not update the waitlist: ' . $r['error']);
    }
    waitlist_back($to, 'ok', 'Removed from the waitlist.');
}

waitlist_back($to, 'error', 'Unknown action.');
