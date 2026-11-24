<?php

declare(strict_types=1);

require_once __DIR__ . '/../config/app.php';

require_once __DIR__ . '/../includes/session_guard.php';

require_once __DIR__ . '/../includes/supabase_client.php';

require_once __DIR__ . '/../includes/helpers.php';

require_once __DIR__ . '/dashboard_layout.php';

require_role(['head', 'focal_person']);

$accessToken = $_SESSION['user']['access_token'] ?? '';

// Focal person can record/edit follow-ups and delete graduates. Head is view-only.

$canEdit = (($_SESSION['user']['role'] ?? '') === 'focal_person');

if (empty($_SESSION['csrf_token'])) {

    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));

}

$csrfToken = $_SESSION['csrf_token'];

const GM_METHODS = ['Phone Call', 'SMS', 'Personal Visit'];

const GM_RESULTS = ['Contacted', 'Unreachable', 'Follow-up Needed'];

const GM_STATUSES = ['upcoming' => 'Upcoming', 'pending' => 'Pending', 'contacted' => 'Contacted', 'unreachable' => 'Unreachable', 'completed' => 'Completed'];

function gm_h($v): string { return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8'); }

function gm_date($v): string

{

    $ts = $v ? strtotime((string) $v) : false;

    return $ts ? date('M j, Y', $ts) : '—';

}

function gm_valid_date(string $v): bool

{

    return (bool) preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $v, $m) && checkdate((int) $m[2], (int) $m[3], (int) $m[1]);

}

function gm_uuid(string $v): bool

{

    return (bool) preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $v);

}

/** Calls a Postgres function through PostgREST with the staff member's own token. */

function gm_rpc_raw(string $token, string $fn, array $body = []): array

{

    return [

        'method' => 'POST',

        'path' => '/rest/v1/rpc/' . $fn,

        'headers' => ['Authorization: Bearer ' . $token, 'Content-Type: application/json'],

        'body' => $body,

    ];

}

/** Detect outdated PostgreSQL functions still referencing deleted columns. */
function gm_is_old_column_error(array $result): bool
{
    $message = (string) ($result['error'] ?? '');
    return stripos($message, '42703') !== false
        || (stripos($message, 'column ') !== false && stripos($message, 'does not exist') !== false);
}

/** Read rows in bounded pages using their existing primary key. No SQL functions required. */
function gm_fetch_all(string $token, string $table, string $columns, string $filters = ''): array
{
    $all = [];
    $last = null;
    for ($page = 0; $page < 5000; $page++) {
        $q = 'select=' . $columns . ($filters !== '' ? '&' . $filters : '') . '&order=id.asc&limit=200';
        if ($last !== null) {
            $q .= '&id=gt.' . rawurlencode($last);
        }
        $res = supabase_select($token, $table, $q);
        if (!($res['ok'] ?? false)) {
            return ['ok' => false, 'rows' => [], 'error' => ($res['error'] ?? 'Could not read ' . $table)];
        }
        $rows = $res['rows'] ?? [];
        if (empty($rows)) { return ['ok' => true, 'rows' => $all]; }
        foreach ($rows as $row) { $all[] = $row; }
        $next = (string) (end($rows)['id'] ?? '');
        if (!gm_uuid($next) || $next === $last) {
            return ['ok' => false, 'rows' => [], 'error' => 'Invalid pagination ID from ' . $table];
        }
        $last = $next;
        if (count($rows) < 200) { return ['ok' => true, 'rows' => $all]; }
    }
    return ['ok' => false, 'rows' => [], 'error' => 'Too many rows to read from ' . $table];
}

/** Lookup related rows without requiring an RPC or additional database tables. */
function gm_lookup_ids(string $token, string $table, string $columns, array $ids): array
{
    $result = [];
    $ids = array_values(array_unique(array_filter($ids, 'gm_uuid')));
    foreach (array_chunk($ids, 60) as $batch) {
        $q = 'select=' . $columns . '&id=in.(' . implode(',', $batch) . ')';
        $res = supabase_select($token, $table, $q);
        if (!($res['ok'] ?? false)) {
            return ['ok' => false, 'error' => $res['error'] ?? 'Could not read ' . $table];
        }
        foreach (($res['rows'] ?? []) as $row) { $result[$row['id']] = $row; }
    }
    return ['ok' => true, 'rows' => $result];
}

/** Retrieve graduate details using enrollment_id as the authoritative relationship. */
function gm_load_normalized(string $token, ?string $onlyEnrollment = null): array
{
    $filter = $onlyEnrollment !== null
        ? 'id=eq.' . rawurlencode($onlyEnrollment) . '&status=eq.completed'
        : 'status=eq.completed';
    $enroll = gm_fetch_all($token, 'training_enrollments', 'id,youth_id,program_id,status,enrolled_at,updated_at', $filter);
    if (!($enroll['ok'] ?? false)) { return $enroll; }
    $enrollments = $enroll['rows'];
    if ($onlyEnrollment !== null && !$enrollments) {
        return ['ok' => true, 'list' => [], 'header' => null, 'schedules' => [], 'records' => [], 'feedback' => null];
    }
    $youths = gm_lookup_ids($token, 'youth_records',
        'id,full_name,barangay,age,sex,mobile_number,address,category,employment_status,skills',
        array_column($enrollments, 'youth_id'));
    if (!($youths['ok'] ?? false)) { return $youths; }
    $programs = gm_lookup_ids($token, 'training_programs', 'id,name', array_column($enrollments, 'program_id'));
    if (!($programs['ok'] ?? false)) { return $programs; }
    $enrollmentIds = array_column($enrollments, 'id');
    $schedules = [];
    $records = [];
    $feedbacks = [];
    foreach (array_chunk($enrollmentIds, 60) as $batch) {
        $flt = 'enrollment_id=in.(' . implode(',', $batch) . ')';
        foreach ([
            ['graduate_followup_schedules', 'id,enrollment_id,milestone_months,completion_date,due_date,status,created_at,updated_at', 'schedules'],
            ['graduate_followup_records', 'id,enrollment_id,schedule_id,contact_date,contact_method,contact_status,remarks,next_followup_date,recorded_by_name,created_at', 'records'],
            ['graduate_training_feedback', 'id,enrollment_id,rating,applying_skills,comments,created_at,updated_at', 'feedbacks'],
        ] as [$table, $cols, $group]) {
            $res = gm_fetch_all($token, $table, $cols, $flt);
            if (!($res['ok'] ?? false)) { return $res; }
            foreach ($res['rows'] as $row) {
                if ($group === 'schedules') { $schedules[$row['enrollment_id']][] = $row; }
                elseif ($group === 'records') { $records[$row['enrollment_id']][] = $row; }
                else { $feedbacks[$row['enrollment_id']] = $row; }
            }
        }
    }

    $today = date('Y-m-d');
    $list = [];
    foreach ($enrollments as $e) {
        $eid = $e['id'];
        $youth = $youths['rows'][$e['youth_id']] ?? null;
        $program = $programs['rows'][$e['program_id']] ?? null;
        if ($youth === null || $program === null) { continue; }
        $ss = $schedules[$eid] ?? [];
        $rr = $records[$eid] ?? [];
        usort($ss, static fn($a, $b) => ($a['milestone_months'] ?? 0) <=> ($b['milestone_months'] ?? 0));
        usort($rr, static fn($a, $b) => strcmp((string) ($b['contact_date'] ?? ''), (string) ($a['contact_date'] ?? '')));
        $completion = $ss[0]['completion_date'] ?? substr((string) ($e['updated_at'] ?? ''), 0, 10);
        $lastContact = $rr[0]['contact_date'] ?? null;
        $nextFollow = null;
        $isOverdue = false;
        $allCompleted = count($ss) > 0;
        $hasContacted = false;
        $hasUnreachable = false;
        $hasPending = false;
        $scheduleOutput = [];
        foreach ($ss as $s) {
            $due = (string) ($s['due_date'] ?? '');
            $status = (string) ($s['status'] ?? 'upcoming');
            $overdue = ($status !== 'completed' && $due !== '' && $due < $today);
            $isOverdue = $isOverdue || $overdue;
            if ($status !== 'completed') {
                $allCompleted = false;
                if ($due !== '' && ($nextFollow === null || $due < $nextFollow)) { $nextFollow = $due; }
            }
            if ($status === 'contacted') { $hasContacted = true; }
            if ($status === 'unreachable') { $hasUnreachable = true; }
            if ($status === 'pending' || ($status === 'upcoming' && $due !== '' && $due <= $today)) { $hasPending = true; }
            $s['effective_status'] = ($status === 'upcoming' && $due !== '' && $due <= $today) ? 'pending' : $status;
            $s['is_overdue'] = $overdue;
            $scheduleOutput[] = $s;
        }
        foreach ($rr as $r) {
            if (!empty($r['next_followup_date']) && ($nextFollow === null || $r['next_followup_date'] < $nextFollow)) {
                $nextFollow = $r['next_followup_date'];
            }
        }
        $monitoringStatus = $allCompleted ? 'completed'
            : ($isOverdue || $hasPending || !$ss ? 'pending'
            : ($hasUnreachable ? 'unreachable' : ($hasContacted ? 'contacted' : 'upcoming')));
        $row = [
            'enrollment_id' => $eid,
            'youth_name' => (string) ($youth['full_name'] ?? ''),
            'barangay' => (string) ($youth['barangay'] ?? ''),
            'program_name' => (string) ($program['name'] ?? ''),
            'completion_date' => $completion ?: null,
            'last_contact_date' => $lastContact,
            'next_followup_date' => $nextFollow,
            'monitoring_status' => $monitoringStatus,
            'is_overdue' => $isOverdue,
        ];
        $list[] = $row;
        if ($onlyEnrollment === $eid) {
            $history = [];
            $scheduleById = [];
            foreach ($scheduleOutput as $s) { $scheduleById[$s['id']] = $s; }
            foreach ($rr as $r) {
                $r['milestone_months'] = $scheduleById[$r['schedule_id'] ?? '']['milestone_months'] ?? null;
                $history[] = $r;
            }
            // All programs completed by this same youth, not only the current one.
            $other = gm_fetch_all($token, 'training_enrollments', 'id,program_id,status',
                'youth_id=eq.' . rawurlencode((string) $e['youth_id']) . '&status=eq.completed');
            if (!($other['ok'] ?? false)) { return $other; }
            $allPrograms = gm_lookup_ids($token, 'training_programs', 'id,name', array_column($other['rows'], 'program_id'));
            if (!($allPrograms['ok'] ?? false)) { return $allPrograms; }
            $names = [];
            foreach ($other['rows'] as $item) {
                $name = $allPrograms['rows'][$item['program_id']]['name'] ?? null;
                if ($name !== null) { $names[$name] = true; }
            }
            return [
                'ok' => true,
                'header' => array_merge($youth, [
                    'program_name' => $program['name'],
                    'completion_date' => $completion,
                    'completed_programs' => implode(', ', array_keys($names)),
                ]),
                'schedules' => $scheduleOutput,
                'records' => $history,
                'feedback' => $feedbacks[$eid] ?? null,
                'list' => $list,
            ];
        }
    }
    return ['ok' => true, 'list' => $list, 'header' => null, 'schedules' => [], 'records' => [], 'feedback' => null];
}

/** Save a contact attempt without calling an outdated SQL function. Requires focal RLS policies. */
function gm_record_direct(string $token, array $data): array
{
    $enrollmentId = (string) $data['enrollment_id'];
    $scheduleId = (string) ($data['schedule_id'] ?? '');
    $e = supabase_select($token, 'training_enrollments',
        'select=id,status&id=eq.' . rawurlencode($enrollmentId) . '&status=eq.completed&limit=1');
    if (!($e['ok'] ?? false) || empty($e['rows'])) {
        return ['ok' => false, 'error' => 'Completed training enrollment could not be verified.'];
    }
    if ($scheduleId !== '') {
        $s = supabase_select($token, 'graduate_followup_schedules',
            'select=id,enrollment_id&id=eq.' . rawurlencode($scheduleId) . '&limit=1');
        if (!($s['ok'] ?? false) || empty($s['rows']) || ($s['rows'][0]['enrollment_id'] ?? '') !== $enrollmentId) {
            return ['ok' => false, 'error' => 'The follow-up schedule does not belong to this training enrollment.'];
        }
    }
    $body = [
        'enrollment_id' => $enrollmentId,
        'schedule_id' => $scheduleId !== '' ? $scheduleId : null,
        'contact_date' => $data['contact_date'],
        'contact_method' => $data['method'],
        'contact_status' => $data['status'],
        'remarks' => $data['remarks'],
        'next_followup_date' => $data['next_date'],
        'recorded_by_name' => (string) ($_SESSION['user']['name'] ?? 'Staff'),
    ];
    $result = gm_rest($token, 'POST', 'graduate_followup_records', $body);
    if (!($result['ok'] ?? false)) { return $result; }
    if ($scheduleId !== '') {
        $status = $data['mark_completed'] ? 'completed'
            : ($data['status'] === 'Contacted' ? 'contacted'
            : ($data['status'] === 'Unreachable' ? 'unreachable' : 'pending'));
        $res = gm_rest($token, 'PATCH', 'graduate_followup_schedules?id=eq.' . rawurlencode($scheduleId),
            ['status' => $status, 'updated_at' => gmdate('c')]);
        if (!($res['ok'] ?? false)) {
            return ['ok' => false, 'error' => 'Contact attempt was saved, but the schedule update failed: ' . ($res['error'] ?? 'permission denied')];
        }
    }
    return ['ok' => true];
}

function gm_badge(string $status, bool $overdue = false): string

{

    $label = GM_STATUSES[$status] ?? ucfirst($status);

    $html = '<span class="gm-badge gm-' . gm_h($status) . '">' . gm_h($label) . '</span>';

    if ($overdue) {

        $html .= ' <span class="gm-badge gm-overdue">Overdue</span>';

    }

    return $html;

}

/** Plain PostgREST call (table path + query) with the staff member's own token. */

function gm_rest(string $token, string $method, string $path, array $body = [], string $prefer = 'return=minimal'): array

{

    [$raw] = supabase_request_multi([[

        'method' => $method,

        'path' => '/rest/v1/' . $path,

        'headers' => ['Authorization: Bearer ' . $token, 'Content-Type: application/json', 'Prefer: ' . $prefer],

        'body' => $body,

    ]]);

    return supabase_select_shape($raw);

}

/**

 * Deletes a graduate (the youth and everything tied to them) with no SQL

 * function needed. Graduates only: the enrollment must be completed.

 * A copy goes to youth_archive first. Returns null on success or an error message.

 */

function gm_delete_graduate(string $token, string $enrollmentId): ?string

{

    $e = supabase_select($token, 'training_enrollments', 'select=youth_id&limit=1&status=eq.completed&id=eq.' . urlencode($enrollmentId));

    if (!($e['ok'] ?? false)) { return (string) ($e['error'] ?? 'Could not load the graduate.'); }

    $youthId = (string) ($e['rows'][0]['youth_id'] ?? '');

    if (!gm_uuid($youthId)) { return 'Graduate record not found.'; }

    $y = urlencode($youthId);

    $yr = supabase_select($token, 'youth_records', 'select=*&limit=1&id=eq.' . $y);

    $er = supabase_select($token, 'training_enrollments', 'select=*&youth_id=eq.' . $y);

    $youth = $yr['rows'][0] ?? null;

    if (!($yr['ok'] ?? false) || $youth === null || !($er['ok'] ?? false)) { return 'Could not load the youth record.'; }

    // Resolve enrollment IDs before any writes, so invalid data does not
    // cause an archive entry without deletion.
    // After database normalization the graduate tables no longer have
    // youth_id/program_id columns. Resolve all of this youth's enrollments
    // before deleting any of them, so each graduate row can be removed
    // safely through its enrollment_id.
    $enrollmentIds = [];
    foreach (($er['rows'] ?? []) as $enrollment) {
        $id = (string) ($enrollment['id'] ?? '');
        if (!gm_uuid($id)) {
            return 'Could not identify all training enrollments for this youth.';
        }
        $enrollmentIds[] = $id;
    }
    if (empty($enrollmentIds)) {
        return 'No training enrollments were found for this youth.';
    }

    // 1) archive a copy first; if this fails, nothing is deleted

    $a = gm_rest($token, 'POST', 'youth_archive', [

        'id' => $youth['id'],

        'full_name' => $youth['full_name'] ?? null,

        'barangay' => $youth['barangay'] ?? null,

        'age' => $youth['age'] ?? null,

        'mobile_number' => $youth['mobile_number'] ?? null,

        'auth_user_id' => $youth['auth_user_id'] ?? null,

        'record' => $youth,

        'enrollments' => $er['rows'] ?? [],

        'archive_reason' => 'Deleted from Graduate Monitoring',

    ], 'resolution=merge-duplicates,return=minimal');

    if (!($a['ok'] ?? false)) { return 'Could not archive the youth: ' . (string) ($a['error'] ?? 'unknown error'); }

    // 2) Delete children first, then enrollments, then the youth record.
    // Delete follow-up records first: they reference follow-up schedules.
    // Batch the UUIDs to keep PostgREST URLs reasonably short.
    foreach (array_chunk($enrollmentIds, 50) as $batch) {
        $ids = implode(',', array_map('rawurlencode', $batch));
        foreach ([
            'graduate_followup_records',
            'graduate_followup_schedules',
            'graduate_training_feedback',
        ] as $table) {
            $d = gm_rest($token, 'DELETE', $table . '?enrollment_id=in.(' . $ids . ')');
            if (!($d['ok'] ?? false)) {
                return 'Could not delete from ' . $table . ': ' . (string) ($d['error'] ?? 'unknown error');
            }
        }
    }

    // These tables still have a youth_id column after normalization.
    foreach ([
        'training_invitations',
        'training_waitlist',
        'recommendation_pair_verdicts',
        'training_enrollments',
    ] as $table) {
        $d = gm_rest($token, 'DELETE', $table . '?youth_id=eq.' . $y);
        if (!($d['ok'] ?? false)) {
            return 'Could not delete from ' . $table . ': ' . (string) ($d['error'] ?? 'unknown error');
        }
    }

    $d = gm_rest($token, 'DELETE', 'youth_records?id=eq.' . $y);

    if (!($d['ok'] ?? false)) { return 'Could not delete the youth: ' . (string) ($d['error'] ?? 'unknown error'); }

    // 3) activity log (best effort; never blocks the delete)

    gm_rest($token, 'POST', 'activity_log', [

        'actor_name' => (string) ($_SESSION['user']['name'] ?? 'Staff'),

        'action' => ' deleted the graduate record of ' . (string) ($youth['full_name'] ?? 'a youth'),

        'color' => 'red',

    ]);

    return null;

}

/** Small POST form with a confirm() prompt that deletes a graduate. */

function gm_delete_form(string $csrfToken, string $enrollmentId, string $label = 'Delete', string $class = 'gm-link gm-danger-link'): string

{

    return '<form method="post" class="gm-inline-form" onsubmit="return confirm(\'Delete this graduate permanently? Their youth record, training enrollments, follow-up history and feedback will be removed (a copy is kept in the archive). This cannot be undone.\');">'

        . '<input type="hidden" name="action" value="delete_youth">'

        . '<input type="hidden" name="csrf_token" value="' . gm_h($csrfToken) . '">'

        . '<input type="hidden" name="enrollment_id" value="' . gm_h($enrollmentId) . '">'

        . '<button type="submit" class="' . gm_h($class) . '">' . gm_h($label) . '</button>'

        . '</form>';

}

$selfUrl = BASE_URL . '/dashboard/graduate_monitoring.php';

// ---------------- flash (post/redirect/get) ----------------

$flashError = $_SESSION['flash_error'] ?? null;

$flashSuccess = $_SESSION['flash_success'] ?? null;

unset($_SESSION['flash_error'], $_SESSION['flash_success']);

// ---------------- delete a graduate ----------------

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && ($_POST['action'] ?? '') === 'delete_youth') {

    $enrollmentId = (string) ($_POST['enrollment_id'] ?? '');

    $err = null;

    if (!$canEdit) {

        $err = 'Only the focal person can delete graduates.';

    } elseif (!hash_equals($csrfToken, (string) ($_POST['csrf_token'] ?? ''))) {

        $err = 'Your session expired. Please try again.';

    } elseif (!gm_uuid($enrollmentId)) {

        $err = 'Invalid graduate record.';

    }

    if ($err === null) {

        $err = gm_delete_graduate($accessToken, $enrollmentId);

    }

    if ($err !== null) {

        $_SESSION['flash_error'] = $err;

    } else {

        $_SESSION['flash_success'] = 'Graduate deleted.';

    }

    header('Location: ' . $selfUrl);

    exit;

}

// ---------------- save a follow-up attempt ----------------

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {

    $enrollmentId = (string) ($_POST['enrollment_id'] ?? '');

    $back = $selfUrl . (gm_uuid($enrollmentId) ? '?id=' . urlencode($enrollmentId) : '');

    $err = null;

    $scheduleId = trim((string) ($_POST['schedule_id'] ?? ''));

    $contactDate = trim((string) ($_POST['contact_date'] ?? ''));

    $method = (string) ($_POST['contact_method'] ?? '');

    $result = (string) ($_POST['contact_status'] ?? '');

    $remarks = trim((string) ($_POST['remarks'] ?? ''));

    $nextDate = trim((string) ($_POST['next_followup_date'] ?? ''));

    $markDone = ($_POST['mark_completed'] ?? '') === '1';

    if (!$canEdit) {

        // Server-side enforcement: head is view-only, even if the form is posted manually.

        $err = 'Only the focal person can record follow-ups.';

    } elseif (!hash_equals($csrfToken, (string) ($_POST['csrf_token'] ?? ''))) {

        $err = 'Your session expired. Please try again.';

    } elseif (!gm_uuid($enrollmentId)) {

        $err = 'Invalid training record.';

    } elseif ($scheduleId !== '' && !gm_uuid($scheduleId)) {

        $err = 'Invalid follow-up schedule.';

    } elseif (!gm_valid_date($contactDate) || $contactDate > date('Y-m-d')) {

        $err = 'Enter a valid contact date that is not in the future.';

    } elseif (!in_array($method, GM_METHODS, true)) {

        $err = 'Choose a contact method.';

    } elseif (!in_array($result, GM_RESULTS, true)) {

        $err = 'Choose a contact status.';

    } elseif (mb_strlen($remarks) > 1000) {

        $err = 'Remarks must be 1,000 characters or fewer.';

    } elseif ($nextDate !== '' && (!gm_valid_date($nextDate) || $nextDate < $contactDate)) {

        $err = 'The next follow-up date must be a valid date on or after the contact date.';

    } elseif ($result === 'Follow-up Needed' && $nextDate === '') {

        $err = 'Set the next follow-up date when a follow-up is needed.';

    } elseif ($markDone && ($result !== 'Contacted' || $scheduleId === '')) {

        $err = 'To complete a milestone, pick the scheduled follow-up and set the status to Contacted.';

    }

    if ($err === null) {

        [$raw] = supabase_request_multi([gm_rpc_raw($accessToken, 'record_graduate_followup', [

            'p_enrollment_id' => $enrollmentId,

            'p_schedule_id' => $scheduleId !== '' ? $scheduleId : null,

            'p_contact_date' => $contactDate,

            'p_method' => $method,

            'p_status' => $result,

            'p_remarks' => $remarks !== '' ? $remarks : null,

            'p_next_date' => $nextDate !== '' ? $nextDate : null,

            'p_mark_completed' => $markDone,

        ])]);

        $res = supabase_select_shape($raw);

        if (!($res['ok'] ?? false) && gm_is_old_column_error($res)) {

            // Fallback: current database tables store youth/program through enrollment_id.
            $res = gm_record_direct($accessToken, [
                'enrollment_id' => $enrollmentId,
                'schedule_id' => $scheduleId,
                'contact_date' => $contactDate,
                'method' => $method,
                'status' => $result,
                'remarks' => $remarks !== '' ? $remarks : null,
                'next_date' => $nextDate !== '' ? $nextDate : null,
                'mark_completed' => $markDone,
            ]);

        }

        if (!($res['ok'] ?? false)) {

            $err = (string) ($res['error'] ?? 'Could not save the follow-up. Please try again.');

        }

    }

    if ($err !== null) {

        $_SESSION['flash_error'] = $err;

    } else {

        $_SESSION['flash_success'] = 'Follow-up recorded.';

    }

    header('Location: ' . $back);

    exit;

}

// ---------------- load data ----------------

$detailId = (string) ($_GET['id'] ?? '');

$isDetail = gm_uuid($detailId);

$loadError = null;

if ($isDetail) {

    [$hRaw, $sRaw, $rRaw, $fbRaw] = supabase_request_multi([

        gm_rpc_raw($accessToken, 'get_graduate_header', ['p_enrollment_id' => $detailId]),

        gm_rpc_raw($accessToken, 'get_graduate_schedules', ['p_enrollment_id' => $detailId]),

        gm_rpc_raw($accessToken, 'get_graduate_records', ['p_enrollment_id' => $detailId]),

        gm_rpc_raw($accessToken, 'get_graduate_feedback', ['p_enrollment_id' => $detailId]),

    ]);

    $fbRes = supabase_select_shape($fbRaw);

    $feedback = ($fbRes['ok'] ?? false) ? ($fbRes['rows'][0] ?? null) : null;

    $hRes = supabase_select_shape($hRaw);

    $sRes = supabase_select_shape($sRaw);

    $rRes = supabase_select_shape($rRaw);

    // Legacy Supabase functions may still refer to removed youth_id columns.
    // Only bypass them for missing-column errors; retain other database errors.
    if (gm_is_old_column_error($hRes) || gm_is_old_column_error($sRes)
        || gm_is_old_column_error($rRes) || gm_is_old_column_error($fbRes)) {
        $normalized = gm_load_normalized($accessToken, $detailId);
        if ($normalized['ok'] ?? false) {
            $hRes  = ['ok' => true, 'rows' => $normalized['header'] !== null ? [$normalized['header']] : []];
            $sRes  = ['ok' => true, 'rows' => $normalized['schedules']];
            $rRes  = ['ok' => true, 'rows' => $normalized['records']];
            $fbRes = ['ok' => true, 'rows' => $normalized['feedback'] !== null ? [$normalized['feedback']] : []];
        } else {
            $hRes = ['ok' => false, 'error' => $normalized['error'] ?? 'Could not load normalized graduate details.'];
        }
    }

    $header = ($hRes['ok'] ?? false) ? ($hRes['rows'][0] ?? null) : null;

    $schedules = ($sRes['ok'] ?? false) ? ($sRes['rows'] ?? []) : [];

    $records = ($rRes['ok'] ?? false) ? ($rRes['rows'] ?? []) : [];

    if (!($hRes['ok'] ?? false)) {

        $loadError = (string) ($hRes['error'] ?? 'Could not load this graduate.');

    } elseif ($header === null) {

        $loadError = 'Graduate record not found.';

    } elseif (!($sRes['ok'] ?? false)) {

        $loadError = (string) ($sRes['error'] ?? 'Could not load follow-up schedules.');

    } elseif (!($rRes['ok'] ?? false)) {

        $loadError = (string) ($rRes['error'] ?? 'Could not load follow-up records.');

    } elseif (!($fbRes['ok'] ?? false)) {

        $loadError = (string) ($fbRes['error'] ?? 'Could not load graduate feedback.');

    }

} else {

    [$lRaw] = supabase_request_multi([gm_rpc_raw($accessToken, 'get_graduate_monitoring')]);

    $lRes = supabase_select_shape($lRaw);

    if (gm_is_old_column_error($lRes)) {
        $normalized = gm_load_normalized($accessToken);
        $lRes = ($normalized['ok'] ?? false)
            ? ['ok' => true, 'rows' => $normalized['list']]
            : ['ok' => false, 'error' => $normalized['error'] ?? 'Could not load normalized graduate list.'];
    }

    $all = ($lRes['ok'] ?? false) ? ($lRes['rows'] ?? []) : [];

    if (!($lRes['ok'] ?? false)) {

        $loadError = (string) ($lRes['error'] ?? 'Could not load graduates. Has sql/graduate_monitoring.sql been run?');

    }

    // stat cards use ALL graduates (not the filtered view)

    $counts = ['upcoming' => 0, 'pending' => 0, 'contacted' => 0, 'unreachable' => 0, 'completed' => 0];

    foreach ($all as $g) {

        $k = (string) ($g['monitoring_status'] ?? '');

        if (isset($counts[$k])) { $counts[$k]++; }

    }

    // filters

    $fq = trim((string) ($_GET['q'] ?? ''));

    $fProgram = trim((string) ($_GET['program'] ?? ''));

    $fBrgy = trim((string) ($_GET['barangay'] ?? ''));

    $fStatus = trim((string) ($_GET['status'] ?? ''));

    $fFrom = gm_valid_date((string) ($_GET['from'] ?? '')) ? (string) $_GET['from'] : '';

    $fTo = gm_valid_date((string) ($_GET['to'] ?? '')) ? (string) $_GET['to'] : '';

    $programOpts = array_values(array_unique(array_filter(array_map(static fn($g) => (string) ($g['program_name'] ?? ''), $all))));

    $brgyOpts = array_values(array_unique(array_filter(array_map(static fn($g) => (string) ($g['barangay'] ?? ''), $all))));

    sort($programOpts);

    sort($brgyOpts);

    $rows = array_values(array_filter($all, static function (array $g) use ($fq, $fProgram, $fBrgy, $fStatus, $fFrom, $fTo): bool {

        if ($fq !== '' && mb_stripos((string) $g['youth_name'], $fq) === false) { return false; }

        if ($fProgram !== '' && (string) $g['program_name'] !== $fProgram) { return false; }

        if ($fBrgy !== '' && (string) $g['barangay'] !== $fBrgy) { return false; }

        if ($fStatus === 'overdue') {

            if (empty($g['is_overdue'])) { return false; }

        } elseif ($fStatus !== '' && (string) $g['monitoring_status'] !== $fStatus) {

            return false;

        }

        $cd = (string) ($g['completion_date'] ?? '');

        if ($fFrom !== '' && $cd < $fFrom) { return false; }

        if ($fTo !== '' && $cd > $fTo) { return false; }

        return true;

    }));

}

dashboard_header('graduate_monitoring', 'Graduate Monitoring', $canEdit ? 'Follow-up of training graduates' : 'Follow-up of training graduates (view only)');

?>

<style>

  .gm-badge { display:inline-block; padding:.18rem .6rem; border-radius:999px; font-size:.72rem; font-weight:600; white-space:nowrap; }

  .gm-upcoming { background:#e8eefc; color:#0038a8; }

  .gm-pending { background:#fff4cc; color:#7a5b00; }

  .gm-contacted { background:#e1f4e7; color:#17693a; }

  .gm-unreachable { background:#fbe9eb; color:#a90f21; }

  .gm-completed { background:#d6efe0; color:#0f5a30; }

  .gm-overdue { background:#ce1126; color:#fff; }

  .gm-filters { display:grid; grid-template-columns:repeat(auto-fit,minmax(150px,1fr)); gap:.7rem; align-items:end; }

  .gm-filters label, .gm-form label { display:block; font-size:.74rem; font-weight:600; color:#4a5568; margin-bottom:.25rem; }

  .gm-filters input, .gm-filters select, .gm-form input, .gm-form select, .gm-form textarea {

    width:100%; box-sizing:border-box; padding:.5rem .6rem; border:1px solid #cfd6e4; border-radius:6px; font:inherit; font-size:.85rem; background:#fff; }

  .gm-btn { display:inline-block; padding:.5rem .95rem; border-radius:6px; border:1px solid #0038a8; background:#0038a8; color:#fff; font:inherit; font-size:.82rem; font-weight:600; cursor:pointer; text-decoration:none; }

  .gm-btn.ghost { background:#fff; color:#0038a8; }

  .gm-btn.danger { background:#ce1126; border-color:#ce1126; color:#fff; }

  .gm-btn:disabled { opacity:.6; cursor:wait; }

  .gm-link { color:#0038a8; font-weight:600; font-size:.8rem; text-decoration:none; margin-right:.7rem; white-space:nowrap; }

  .gm-link:hover { text-decoration:underline; }

  .gm-inline-form { display:inline; margin:0; }

  button.gm-link { background:none; border:0; padding:0; font-family:inherit; cursor:pointer; }

  .gm-danger-link { color:#ce1126; }

  .gm-dl { display:grid; grid-template-columns:repeat(auto-fit,minmax(200px,1fr)); gap:.8rem 1.5rem; margin:0; }

  .gm-dl dt { font-size:.72rem; color:#6b7280; text-transform:uppercase; letter-spacing:.03em; }

  .gm-dl dd { margin:.1rem 0 0; font-size:.9rem; font-weight:500; }

  .gm-two { display:grid; grid-template-columns:repeat(auto-fit,minmax(min(420px,100%),1fr)); gap:1.5rem; margin-bottom:1.5rem; }

  .gm-form .gm-row { display:grid; grid-template-columns:repeat(auto-fit,minmax(170px,1fr)); gap:.8rem; margin-bottom:.8rem; }

  .gm-check { display:flex; gap:.5rem; align-items:center; font-size:.84rem; margin:.4rem 0 .8rem; }

  .gm-check input { width:auto; }

  .gm-banner { padding:.75rem 1rem; border-radius:8px; margin-bottom:1.2rem; font-size:.86rem; }

  .gm-banner.ok { background:#e1f4e7; color:#17693a; border:1px solid #b9e3c8; }

  .gm-banner.err { background:#fbe9eb; color:#a90f21; border:1px solid #f3c6c6; }

  .gm-banner.info { background:#e8eefc; color:#0038a8; border:1px solid #c5d3f5; }

  .gm-muted { color:#6b7280; font-size:.84rem; }

  .gm-row-overdue td { background:#fff8f8; }

  .gm-stat-link { text-decoration:none; color:inherit; }

  .gm-danger-panel { border-color:#f3c6c6; }

</style>

<?php if ($flashSuccess): ?><div class="gm-banner ok" role="status"><?= gm_h($flashSuccess) ?></div><?php endif; ?>

<?php if ($flashError): ?><div class="gm-banner err" role="alert"><?= gm_h($flashError) ?></div><?php endif; ?>

<?php if ($loadError): ?><div class="gm-banner err" role="alert"><?= gm_h($loadError) ?></div><?php endif; ?>

<?php if (!$canEdit): ?><div class="gm-banner info" role="status">You have view-only access. Only the focal person can record follow-ups or delete graduates.</div><?php endif; ?>

<?php if ($isDetail): ?>

  <p><a class="gm-link" href="<?= gm_h($selfUrl) ?>">&larr; Back to all graduates</a></p>

  <?php if ($header !== null): ?>

    <?php

      $openSchedules = array_values(array_filter($schedules, static fn($s) => ($s['status'] ?? '') !== 'completed'));

      $today = date('Y-m-d');

    ?>

    <div class="gm-two">

      <div class="panel">

        <p class="panel-title"><?= gm_h($header['full_name']) ?></p>

        <p class="panel-sub">Youth personal information</p>

        <dl class="gm-dl">

          <div><dt>Barangay</dt><dd><?= gm_h($header['barangay'] ?: '—') ?></dd></div>

          <div><dt>Age / Sex</dt><dd><?= gm_h((string) $header['age']) ?> / <?= gm_h($header['sex'] ?: '—') ?></dd></div>

          <div><dt>Mobile</dt><dd><?= gm_h($header['mobile_number'] ?: '—') ?></dd></div>

          <div><dt>Address</dt><dd><?= gm_h($header['address'] ?: '—') ?></dd></div>

          <div><dt>Category</dt><dd><?= gm_h($header['category'] ?: '—') ?></dd></div>

          <div><dt>Employment status</dt><dd><?= gm_h(($header['employment_status'] ?? '') !== 'Not set' && !empty($header['employment_status']) ? $header['employment_status'] : 'Not recorded') ?></dd></div>

          <div><dt>Skills</dt><dd><?= gm_h($header['skills'] ?: '—') ?></dd></div>

        </dl>

      </div>

      <div class="panel">

        <p class="panel-title">Training</p>

        <p class="panel-sub">This record</p>

        <dl class="gm-dl">

          <div><dt>Program</dt><dd><?= gm_h($header['program_name']) ?></dd></div>

          <div><dt>Completion date</dt><dd><?= gm_h(gm_date($header['completion_date'])) ?></dd></div>

          <div><dt>All completed programs</dt><dd><?= gm_h($header['completed_programs'] ?: '—') ?></dd></div>

        </dl>

      </div>

    </div>

    <div class="panel" style="margin-bottom:1.5rem;">

      <p class="panel-title">Graduate feedback</p>

      <?php if ($feedback === null): ?>

        <p class="panel-sub">The graduate hasn't sent feedback for this training yet.</p>

      <?php else: ?>

        <p class="panel-sub">Sent <?= gm_h(gm_date($feedback['updated_at'])) ?></p>

        <dl class="gm-dl">

          <div><dt>Training rating</dt><dd><?= (int) $feedback['rating'] ?> / 5</dd></div>

          <div><dt>Using the skills</dt><dd><?= gm_h($feedback['applying_skills']) ?></dd></div>

          <div><dt>Comments</dt><dd><?= gm_h(trim((string) ($feedback['comments'] ?? '')) !== '' ? $feedback['comments'] : '—') ?></dd></div>

        </dl>

      <?php endif; ?>

    </div>

    <div class="panel yr-table-panel" style="margin-bottom:1.5rem;">

      <div class="section-heading" style="margin:0; padding:1.3rem 1.4rem 0;"><h2 style="font-size:.95rem;">Follow-up schedule</h2></div>

      <div class="yr-table-scroll">

        <table class="yr-table">

          <thead><tr><th>Milestone</th><th>Due date</th><th>Status</th></tr></thead>

          <tbody>

          <?php foreach ($schedules as $s): ?>

            <tr class="<?= !empty($s['is_overdue']) ? 'gm-row-overdue' : '' ?>">

              <td class="yr-name"><?= (int) $s['milestone_months'] ?>-month follow-up</td>

              <td><?= gm_h(gm_date($s['due_date'])) ?></td>

              <td><?= gm_badge((string) $s['effective_status'], !empty($s['is_overdue'])) ?></td>

            </tr>

          <?php endforeach; ?>

          </tbody>

        </table>

      </div>

    </div>

    <?php if ($canEdit): ?>

    <div class="panel" id="record-form" style="margin-bottom:1.5rem;">

      <p class="panel-title">Record a follow-up</p>

      <p class="panel-sub">Log a contact attempt. Leave the schedule on “Additional attempt” to add another contact without creating a new scheduled follow-up.</p>

      <form method="post" class="gm-form" id="gm-record-form" novalidate>

        <input type="hidden" name="csrf_token" value="<?= gm_h($csrfToken) ?>">

        <input type="hidden" name="enrollment_id" value="<?= gm_h($detailId) ?>">

        <div class="gm-row">

          <div>

            <label for="schedule_id">Scheduled follow-up</label>

            <select name="schedule_id" id="schedule_id">

              <option value="">Additional attempt (no schedule)</option>

              <?php foreach ($openSchedules as $s): ?>

                <option value="<?= gm_h($s['id']) ?>"><?= (int) $s['milestone_months'] ?>-month · due <?= gm_h(gm_date($s['due_date'])) ?></option>

              <?php endforeach; ?>

            </select>

          </div>

          <div>

            <label for="contact_date">Contact date</label>

            <input type="date" name="contact_date" id="contact_date" value="<?= gm_h($today) ?>" max="<?= gm_h($today) ?>" required>

          </div>

          <div>

            <label for="contact_method">Contact method</label>

            <select name="contact_method" id="contact_method" required>

              <?php foreach (GM_METHODS as $m): ?><option><?= gm_h($m) ?></option><?php endforeach; ?>

            </select>

          </div>

          <div>

            <label for="contact_status">Contact status</label>

            <select name="contact_status" id="contact_status" required>

              <?php foreach (GM_RESULTS as $m): ?><option><?= gm_h($m) ?></option><?php endforeach; ?>

            </select>

          </div>

          <div>

            <label for="next_followup_date">Next follow-up date <span class="gm-muted">(if needed)</span></label>

            <input type="date" name="next_followup_date" id="next_followup_date" min="<?= gm_h($today) ?>">

          </div>

        </div>

        <label for="remarks">Monitoring remarks</label>

        <textarea name="remarks" id="remarks" rows="3" maxlength="1000" placeholder="Employment, livelihood progress, concerns…"></textarea>

        <label class="gm-check"><input type="checkbox" name="mark_completed" value="1" id="mark_completed"> Mark the selected scheduled follow-up as Completed (successful contact only)</label>

        <button type="submit" class="gm-btn" id="gm-save">Save follow-up</button>

      </form>

    </div>

    <?php endif; ?>

    <div class="panel yr-table-panel" style="margin-bottom:1.5rem;">

      <div class="section-heading" style="margin:0; padding:1.3rem 1.4rem 0;"><h2 style="font-size:.95rem;">Contact history</h2></div>

      <?php if (empty($records)): ?>

        <div class="empty-state"><p>No contact attempts recorded yet.</p></div>

      <?php else: ?>

        <div class="yr-table-scroll">

          <table class="yr-table">

            <thead><tr><th>Date</th><th>Milestone</th><th>Method</th><th>Result</th><th>Remarks</th><th>Next follow-up</th><th>Recorded by</th></tr></thead>

            <tbody>

            <?php foreach ($records as $r): ?>

              <tr>

                <td><?= gm_h(gm_date($r['contact_date'])) ?></td>

                <td><?= $r['milestone_months'] ? (int) $r['milestone_months'] . '-month' : 'Additional' ?></td>

                <td><?= gm_h($r['contact_method']) ?></td>

                <td><?= gm_h($r['contact_status']) ?></td>

                <td><?= gm_h($r['remarks'] ?: '—') ?></td>

                <td><?= gm_h(gm_date($r['next_followup_date'])) ?></td>

                <td><?= gm_h($r['recorded_by_name'] ?: '—') ?></td>

              </tr>

            <?php endforeach; ?>

            </tbody>

          </table>

        </div>

      <?php endif; ?>

    </div>

    <?php if ($canEdit): ?>

    <div class="panel gm-danger-panel">

      <p class="panel-title">Delete graduate</p>

      <p class="panel-sub">Permanently removes this youth, their training enrollments, follow-up history and feedback. A copy is kept in the youth archive.</p>

      <?= gm_delete_form($csrfToken, $detailId, 'Delete this graduate', 'gm-btn danger') ?>

    </div>

    <script>

    (function () {

      var f = document.getElementById('gm-record-form');

      var status = document.getElementById('contact_status');

      var next = document.getElementById('next_followup_date');

      var done = document.getElementById('mark_completed');

      var sched = document.getElementById('schedule_id');

      function sync() {

        done.disabled = status.value !== 'Contacted' || sched.value === '';

        if (done.disabled) { done.checked = false; }

        next.required = status.value === 'Follow-up Needed';

      }

      status.addEventListener('change', sync);

      sched.addEventListener('change', sync);

      sync();

      f.addEventListener('submit', function (e) {

        if (!f.checkValidity()) { e.preventDefault(); f.reportValidity(); return; }

        var b = document.getElementById('gm-save'); b.disabled = true; b.textContent = 'Saving…';

      });

    })();

    </script>

    <?php endif; ?>

  <?php endif; ?>

<?php else: ?>

  <div class="stat-grid">

    <?php

    $cards = [

      ['Total Training Graduates', count($all), 'blue', 'All completed trainings', ''],

      ['Upcoming Follow-ups', $counts['upcoming'], 'gold', 'Not yet due', 'upcoming'],

      ['Pending Follow-ups', $counts['pending'], 'purple', 'Due soon or needs follow-up', 'pending'],

      ['Successfully Contacted', $counts['contacted'], 'green', 'Contact made', 'contacted'],

      ['Unreachable Graduates', $counts['unreachable'], 'red', 'Could not be reached', 'unreachable'],

      ['Completed Monitoring', $counts['completed'], 'pink', 'All milestones done', 'completed'],

    ];

    foreach ($cards as [$label, $val, $color, $foot, $filter]): ?>

      <a class="gm-stat-link" href="<?= gm_h($selfUrl . ($filter !== '' ? '?status=' . $filter : '')) ?>">

        <div class="stat-card">

          <div class="stat-card-head">

            <span><?= gm_h($label) ?></span>

            <span class="stat-icon <?= gm_h($color) ?>">

              <svg width="18" height="18" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M10 3L2 7l8 4 8-4z"/><path d="M5 9v4c0 1.5 2.5 2.5 5 2.5s5-1 5-2.5V9"/></svg>

            </span>

          </div>

          <p class="stat-value"><?= number_format((int) $val) ?></p>

          <p class="stat-foot"><?= gm_h($foot) ?></p>

        </div>

      </a>

    <?php endforeach; ?>

  </div>

  <div class="panel" style="margin-bottom:1.5rem;">

    <form method="get" class="gm-filters">

      <div><label for="q">Search youth</label><input type="search" id="q" name="q" value="<?= gm_h($fq) ?>" placeholder="Name"></div>

      <div><label for="program">Training program</label>

        <select id="program" name="program"><option value="">All programs</option>

          <?php foreach ($programOpts as $o): ?><option value="<?= gm_h($o) ?>"<?= $o === $fProgram ? ' selected' : '' ?>><?= gm_h($o) ?></option><?php endforeach; ?>

        </select></div>

      <div><label for="barangay">Barangay</label>

        <select id="barangay" name="barangay"><option value="">All barangays</option>

          <?php foreach ($brgyOpts as $o): ?><option value="<?= gm_h($o) ?>"<?= $o === $fBrgy ? ' selected' : '' ?>><?= gm_h($o) ?></option><?php endforeach; ?>

        </select></div>

      <div><label for="status">Follow-up status</label>

        <select id="status" name="status"><option value="">All statuses</option>

          <?php foreach (GM_STATUSES as $k => $v): ?><option value="<?= gm_h($k) ?>"<?= $k === $fStatus ? ' selected' : '' ?>><?= gm_h($v) ?></option><?php endforeach; ?>

          <option value="overdue"<?= $fStatus === 'overdue' ? ' selected' : '' ?>>Overdue</option>

        </select></div>

      <div><label for="from">Completed from</label><input type="date" id="from" name="from" value="<?= gm_h($fFrom) ?>"></div>

      <div><label for="to">Completed to</label><input type="date" id="to" name="to" value="<?= gm_h($fTo) ?>"></div>

      <div><button class="gm-btn" type="submit">Apply</button> <a class="gm-btn ghost" href="<?= gm_h($selfUrl) ?>">Reset</a></div>

    </form>

  </div>

  <div class="panel yr-table-panel">

    <div class="section-heading" style="margin:0; padding:1.3rem 1.4rem 0;">

      <h2 style="font-size:.95rem;">Graduates <span class="gm-muted">(<?= count($rows) ?> shown)</span></h2>

    </div>

    <?php if (empty($rows)): ?>

      <div class="empty-state"><p><?= empty($all) ? 'No training graduates yet. Schedules appear automatically when a training is marked Completed.' : 'No graduates match these filters.' ?></p></div>

    <?php else: ?>

      <div class="yr-table-scroll">

        <table class="yr-table">

          <thead>

            <tr><th>Youth</th><th>Barangay</th><th>Training program</th><th>Completed</th><th>Last contact</th><th>Next follow-up</th><th>Status</th><th>Action</th></tr>

          </thead>

          <tbody>

          <?php foreach ($rows as $g): ?>

            <tr class="<?= !empty($g['is_overdue']) ? 'gm-row-overdue' : '' ?>">

              <td class="yr-name"><?= gm_h($g['youth_name']) ?></td>

              <td><?= gm_h($g['barangay'] ?: '—') ?></td>

              <td><?= gm_h($g['program_name']) ?></td>

              <td><?= gm_h(gm_date($g['completion_date'])) ?></td>

              <td><?= gm_h(gm_date($g['last_contact_date'])) ?></td>

              <td><?= gm_h(gm_date($g['next_followup_date'])) ?></td>

              <td><?= gm_badge((string) $g['monitoring_status'], !empty($g['is_overdue'])) ?></td>

              <td>

                <a class="gm-link" href="<?= gm_h($selfUrl . '?id=' . urlencode((string) $g['enrollment_id'])) ?>">View Details</a>

                <?php if ($canEdit && $g['monitoring_status'] !== 'completed'): ?>

                  <a class="gm-link" href="<?= gm_h($selfUrl . '?id=' . urlencode((string) $g['enrollment_id'])) ?>#record-form">Record Follow-up</a>

                <?php endif; ?>

                <?php if ($canEdit): ?>

                  <?= gm_delete_form($csrfToken, (string) $g['enrollment_id']) ?>

                <?php endif; ?>

              </td>

            </tr>

          <?php endforeach; ?>

          </tbody>

        </table>

      </div>

    <?php endif; ?>

  </div>

<?php endif; ?>

<?php dashboard_footer(); ?>

</body>

</html>