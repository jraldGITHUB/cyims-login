<?php
declare(strict_types=1);

require_once __DIR__ . '/supabase_client.php';

/**
 * Helpers for dashboard/accounts.php and dashboard/accounts_action.php.
 *
 * Everything here uses the SERVICE ROLE key (via supabase_admin_request),
 * because managing other people's accounts must not depend on RLS policies
 * written for self-service reads. These functions are only ever called
 * after require_role(['head']) has passed -- never call them from a page
 * that other roles can open.
 *
 * Staff live ONLY in Supabase Auth now (there is no public.profiles table):
 *   app_metadata.role    'head' | 'focal_person'   (only the admin API can change it)
 *   app_metadata.status  'active' | 'inactive'
 *   user_metadata.full_name / name / display_name
 * Inactive staff are also banned in Auth so they cannot sign in.
 */

const ACCOUNTS_BAN_FOREVER = '876000h'; // ~100 years; GoTrue has no "ban forever" keyword
const ACCOUNTS_STAFF_ROLES = ['head', 'focal_person'];

/**
 * Every Supabase Auth user (paged), keyed by user id.
 *
 * @return array{ok: bool, users: array<string,array>, error: ?string}
 */
function accounts_list_auth_users(): array
{
    $users = [];
    $perPage = 200;

    for ($page = 1; $page <= 25; $page++) {
        $r = supabase_admin_request('GET', '/auth/v1/admin/users?page=' . $page . '&per_page=' . $perPage);
        if (!$r['ok']) {
            return ['ok' => false, 'users' => $users, 'error' => $r['error']];
        }
        $batch = $r['data']['users'] ?? [];
        foreach ($batch as $u) {
            if (!empty($u['id'])) {
                $users[$u['id']] = $u;
            }
        }
        if (count($batch) < $perPage) {
            break;
        }
    }

    return ['ok' => true, 'users' => $users, 'error' => null];
}

function accounts_is_banned(array $authUser): bool
{
    $until = $authUser['banned_until'] ?? null;
    if (!$until) {
        return false;
    }
    $ts = strtotime((string) $until);
    return $ts !== false && $ts > time();
}

/**
 * The staff list, built from Auth users: everyone whose app_metadata role is
 * head or focal_person, sorted by name.
 *
 * @param array<string,array> $authUsers from accounts_list_auth_users()['users']
 * @return array<int,array{id:string,name:string,email:string,role:string,status:string,last:?string}>
 */
function accounts_staff_from_auth(array $authUsers): array
{
    $staff = [];
    foreach ($authUsers as $id => $au) {
        $app = $au['app_metadata'] ?? $au['raw_app_meta_data'] ?? [];
        $role = (string) ($app['role'] ?? '');
        if (!in_array($role, ACCOUNTS_STAFF_ROLES, true)) {
            continue;
        }
        $meta = $au['user_metadata'] ?? $au['raw_user_meta_data'] ?? [];
        $email = (string) ($au['email'] ?? '');
        $staff[] = [
            'id' => (string) $id,
            'name' => (string) ($meta['full_name'] ?? $meta['name'] ?? $meta['display_name'] ?? $email),
            'email' => $email !== '' ? $email : '—',
            'role' => $role,
            'status' => accounts_is_banned($au) ? 'inactive' : (string) ($app['status'] ?? 'active'),
            'last' => $au['last_sign_in_at'] ?? null,
        ];
    }
    usort($staff, static fn (array $a, array $b): int => strcasecmp($a['name'], $b['name']));
    return $staff;
}

/**
 * Creates a staff login in Auth with its role and display name.
 *
 * @return array{ok: bool, error: ?string}
 */
function accounts_create_staff(string $email, string $password, string $fullName, string $role): array
{
    $created = supabase_admin_request('POST', '/auth/v1/admin/users', [
        'email' => $email,
        'password' => $password,
        'email_confirm' => true,
        'app_metadata' => ['role' => $role, 'status' => 'active'],
        'user_metadata' => ['full_name' => $fullName, 'name' => $fullName, 'display_name' => $fullName],
    ]);
    if (!$created['ok']) {
        return ['ok' => false, 'error' => $created['error']];
    }

    if (empty($created['data']['id'])) {
        return ['ok' => false, 'error' => 'Supabase did not return the new user id.'];
    }

    return ['ok' => true, 'error' => null];
}

/**
 * Updates a staff member's name, role and status in Auth
 * (inactive staff are also banned so they cannot sign in).
 *
 * @return array{ok: bool, error: ?string}
 */
function accounts_update_staff(string $userId, string $fullName, string $role, string $status): array
{
    return supabase_admin_update_user($userId, [
        'ban_duration' => $status === 'active' ? 'none' : ACCOUNTS_BAN_FOREVER,
        'app_metadata' => ['role' => $role, 'status' => $status],
        'user_metadata' => ['full_name' => $fullName, 'name' => $fullName, 'display_name' => $fullName],
    ]);
}

/** @return array{ok: bool, error: ?string} */
function accounts_delete_staff(string $userId): array
{
    return supabase_admin_delete_user($userId);
}

/** @return array{ok: bool, error: ?string} */
function accounts_set_banned(string $userId, bool $banned): array
{
    return supabase_admin_update_user($userId, [
        'ban_duration' => $banned ? ACCOUNTS_BAN_FOREVER : 'none',
    ]);
}

/**
 * Best-effort entry in the activity feed. Never blocks the real action.
 * Records WHO did it (actor_id / actor_name) so the feed doesn't show
 * "Unknown user".
 */
function accounts_log_activity(string $accessToken, string $text, string $color = 'blue'): void
{
    $actorId = (string) ($_SESSION['user']['id'] ?? $_SESSION['user']['user_id'] ?? '');
    $actorName = (string) ($_SESSION['user']['name'] ?? 'MSWDO Head');

    $row = [
        'action' => $text,
        'color' => $color,
        'actor_name' => $actorName,
    ];
    if ($actorId !== '') {
        $row['actor_id'] = $actorId;
    }

    supabase_insert($accessToken, 'activity_log', $row);
}

function accounts_csrf_token(): string
{
    if (empty($_SESSION['accounts_csrf'])) {
        $_SESSION['accounts_csrf'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['accounts_csrf'];
}

function accounts_csrf_valid(?string $token): bool
{
    return is_string($token)
        && !empty($_SESSION['accounts_csrf'])
        && hash_equals($_SESSION['accounts_csrf'], $token);
}

/**
 * Youth records that do not have a login yet (auth_user_id is null).
 *
 * @return array{ok: bool, rows: array, error: ?string}
 */
function accounts_list_unlinked_youth(): array
{
    $r = supabase_admin_request(
        'GET',
        '/rest/v1/youth_records?select=id,full_name&auth_user_id=is.null&order=full_name.asc&limit=1000'
    );
    return supabase_select_shape($r);
}

/**
 * Creates a youth login for an EXISTING youth record and links the two
 * (youth_records.auth_user_id). An account with no linked record would
 * only show "Your account isn't linked to a youth record yet" on the
 * youth dashboard, so a record is required. Rolls the login back if the
 * link fails.
 *
 * @return array{ok: bool, error: ?string, name: ?string}
 */
function accounts_create_youth(string $recordId, string $mobileNumber, string $password): array
{
    if (preg_match('/^09\d{9}$/', $mobileNumber) !== 1) {
        return ['ok' => false, 'error' => 'Mobile number must look like 09123456789.', 'name' => null];
    }

    $rec = supabase_admin_request(
        'GET',
        '/rest/v1/youth_records?id=eq.' . urlencode($recordId) . '&select=id,full_name,auth_user_id&limit=1'
    );
    $row = $rec['ok'] && is_array($rec['data']) ? ($rec['data'][0] ?? null) : null;
    if ($row === null) {
        return ['ok' => false, 'error' => 'That youth record was not found.', 'name' => null];
    }
    if (!empty($row['auth_user_id'])) {
        return ['ok' => false, 'error' => 'That youth already has a login.', 'name' => (string) $row['full_name']];
    }

    $name = (string) ($row['full_name'] ?? '');
    $created = supabase_admin_create_youth_user($mobileNumber, $password, $name);
    if (!$created['ok'] || empty($created['user_id'])) {
        return ['ok' => false, 'error' => $created['error'] ?? 'Could not create the login.', 'name' => $name];
    }

    $link = supabase_admin_request(
        'PATCH',
        '/rest/v1/youth_records?id=eq.' . urlencode($recordId),
        ['auth_user_id' => $created['user_id']],
        ['Prefer: return=minimal']
    );
    if (!$link['ok']) {
        supabase_admin_delete_user($created['user_id']);
        return ['ok' => false, 'error' => 'Could not link the login to the record: ' . $link['error'], 'name' => $name];
    }

    return ['ok' => true, 'error' => null, 'name' => $name];
}