<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/app.php';
require_once __DIR__ . '/../includes/session_guard.php';
require_once __DIR__ . '/../includes/supabase_client.php';

// "Invite top N" / "Invite selected" on the Recommendations page.
// Focal Person only (Head is view-only).
//
// The browser only says WHICH youth were ticked, in ranked order. Everything
// that decides whether an invitation actually goes out is re-checked here, so
// a doctored form can't get around it:
//   - the program must exist and be Active or Upcoming
//   - the youth must have a login account (youth_records.auth_user_id)
//   - not already enrolled (ongoing/completed) or holding a pending invitation
//   - never more invitations than the program has FREE slots
//     (slots - enrolled - pending; 0 slots configured = no limit)
// The database enforces the focal-only and has-an-account rules again in the
// insert policy (sql/training_invitations.sql).
require_role(['focal_person']);

$accessToken = $_SESSION['user']['access_token'] ?? '';
$userId = $_SESSION['user']['id'] ?? null;

/** Redirects to a local /dashboard/ path only (a #fragment is allowed). */
function bulk_redirect(string $to): void
{
    $fallback = '/dashboard/youth_recommend.php';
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

$redirect = (string) ($_POST['redirect_to'] ?? '/dashboard/youth_recommend.php');

if (
    $_SERVER['REQUEST_METHOD'] !== 'POST'
    || !hash_equals((string) ($_SESSION['csrf_token'] ?? ''), (string) ($_POST['csrf_token'] ?? ''))
) {
    $_SESSION['flash_error'] = 'Invalid request. Please try again.';
    bulk_redirect($redirect);
}

$programId = trim((string) ($_POST['program_id'] ?? ''));
if (preg_match('/^[0-9a-f-]{36}$/i', $programId) !== 1) {
    $_SESSION['flash_error'] = 'Missing or invalid program.';
    bulk_redirect($redirect);
}

// The ticked youth, in the order they were submitted (= ranked order on the page).
$submitted = $_POST['youth_ids'] ?? [];
$youthIds = [];
if (is_array($submitted)) {
    foreach ($submitted as $candidate) {
        $candidate = trim((string) $candidate);
        if (preg_match('/^[0-9a-f-]{36}$/i', $candidate) === 1 && !in_array($candidate, $youthIds, true)) {
            $youthIds[] = $candidate;
        }
    }
}
$youthIds = array_slice($youthIds, 0, 100);
if (empty($youthIds)) {
    $_SESSION['flash_error'] = 'Select at least one youth to invite.';
    bulk_redirect($redirect);
}

// ---- Program ----
$programResult = supabase_select_one($accessToken, 'training_programs', $programId, 'id,name,status,slots');
$program = $programResult['row'] ?? null;
if (!($programResult['ok'] ?? false) || $program === null) {
    $_SESSION['flash_error'] = 'That training program could not be found.';
    bulk_redirect($redirect);
}
if (!in_array($program['status'] ?? '', ['Active', 'Upcoming'], true)) {
    $_SESSION['flash_error'] = 'Invitations can only be sent while a program is Active or Upcoming.';
    bulk_redirect($redirect);
}

// ---- Facts needed to decide who is eligible (fails CLOSED if any read fails) ----
$idList = implode(',', array_map('urlencode', $youthIds));
$youthResult = supabase_select($accessToken, 'youth_records', 'select=id,auth_user_id&id=in.(' . $idList . ')');
$enrollResult = supabase_select(
    $accessToken,
    'training_enrollments',
    'select=youth_id,status&program_id=eq.' . urlencode($programId)
);
$pendingResult = supabase_select(
    $accessToken,
    'training_invitations',
    'select=youth_id&program_id=eq.' . urlencode($programId) . '&status=eq.pending'
);
if (!($youthResult['ok'] ?? false) || !($enrollResult['ok'] ?? false) || !($pendingResult['ok'] ?? false)) {
    $_SESSION['flash_error'] = 'Could not check who can be invited, so no invitations were sent. Please try again.';
    bulk_redirect($redirect);
}

$hasAccount = [];
foreach ($youthResult['rows'] as $row) {
    if (!empty($row['auth_user_id'])) {
        $hasAccount[(string) $row['id']] = true;
    }
}
$enrolled = [];
foreach ($enrollResult['rows'] as $row) {
    if (($row['status'] ?? '') !== 'dropped') {
        $enrolled[(string) $row['youth_id']] = true;
    }
}
$pending = [];
foreach ($pendingResult['rows'] as $row) {
    $pending[(string) $row['youth_id']] = true;
}

// Free slots = total - (enrolled + pending, each youth counted once).
$slots = (int) ($program['slots'] ?? 0);
$used = count($enrolled + $pending);
$free = $slots > 0 ? max(0, $slots - $used) : PHP_INT_MAX;

// ---- Decide, in ranked order ----
$toInsert = [];
$skippedNoAccount = 0;
$skippedAlready = 0;
$skippedFull = 0;
foreach ($youthIds as $yid) {
    if (!isset($hasAccount[$yid])) {
        $skippedNoAccount++;
        continue;
    }
    if (isset($enrolled[$yid]) || isset($pending[$yid])) {
        $skippedAlready++;
        continue;
    }
    if ($free <= 0) {
        $skippedFull++;
        continue;
    }
    $toInsert[] = [
        'program_id' => $programId,
        'youth_id' => $yid,
        'status' => 'pending',
        'invited_by' => $userId,
    ];
    $free--;
}

$sent = 0;
if (!empty($toInsert)) {
    // One request for all rows (PostgREST inserts an array atomically).
    $insert = supabase_insert($accessToken, 'training_invitations', $toInsert);
    if (!($insert['ok'] ?? false)) {
        $_SESSION['flash_error'] = 'Could not send the invitations (someone may have been invited a moment ago). Nothing was sent -- please reload and try again.';
        bulk_redirect($redirect);
    }
    $sent = count($toInsert);
}

// ---- Result message ----
$skipBits = [];
if ($skippedNoAccount > 0) {
    $skipBits[] = $skippedNoAccount . ' without an account';
}
if ($skippedAlready > 0) {
    $skipBits[] = $skippedAlready . ' already invited or enrolled';
}
if ($skippedFull > 0) {
    $skipBits[] = $skippedFull . ' over the program\'s free slots';
}
$skipText = empty($skipBits) ? '' : ' Skipped: ' . implode(', ', $skipBits) . '.';

if ($sent > 0) {
    $_SESSION['flash_success'] = 'Sent ' . $sent . ' invitation' . ($sent === 1 ? '' : 's') . ' for ' . (string) ($program['name'] ?? 'this program') . '.' . $skipText;
} else {
    $_SESSION['flash_error'] = 'No invitations were sent.' . $skipText;
}

bulk_redirect($redirect);
