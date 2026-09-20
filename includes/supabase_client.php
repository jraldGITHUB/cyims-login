<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/supabase.php';

/**
 * Minimal Supabase REST/Auth wrapper -- just enough for password
 * sign-in, profile lookup, sign-out, and CRUD against any PostgREST
 * table (select/insert/update/delete). No SDK dependency, so it drops
 * into any PHP 8 host without Composer.
 */

/**
 * Low-level request helper shared by every call below.
 *
 * @param array<string> $headers Extra headers for this call
 * @param array<mixed>|null $body Request body, JSON-encoded automatically
 * @return array{ok: bool, status: int, data: mixed, error: ?string}
 */
function supabase_request(string $method, string $path, array $headers = [], ?array $body = null): array
{
    if (!function_exists('curl_init')) {
        return [
            'ok' => false,
            'status' => 0,
            'data' => null,
            'error' => 'Server misconfiguration: the PHP curl extension is not enabled.',
        ];
    }

    $ch = curl_init(SUPABASE_URL . $path);
    if ($ch === false) {
        return ['ok' => false, 'status' => 0, 'data' => null, 'error' => 'Could not open a connection to Supabase.'];
    }

    $defaultHeaders = [
        'apikey: ' . SUPABASE_ANON_KEY,
        'Content-Type: application/json',
    ];

    curl_setopt_array($ch, [
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => array_merge($defaultHeaders, $headers),
        CURLOPT_CONNECTTIMEOUT => 8,
        CURLOPT_TIMEOUT => 10,
    ]);

    if ($body !== null) {
        // json_encode([]) produces "[]", but PostgREST's /rpc/ endpoint
        // expects a JSON *object* even for a function with no arguments
        // (get_dashboard_stats() is called with $args = []). Without this,
        // every RPC call with no arguments would fail even once Supabase
        // is properly connected.
        curl_setopt($ch, CURLOPT_POSTFIELDS, empty($body) ? '{}' : json_encode($body));
    }

    $response = curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curlError = curl_error($ch);
    curl_close($ch);

    if ($response === false) {
        return [
            'ok' => false,
            'status' => 0,
            'data' => null,
            'error' => $curlError !== '' ? $curlError : 'Could not reach Supabase. Check SUPABASE_URL and your connection.',
        ];
    }

    $decoded = json_decode((string) $response, true);
    $ok = $status >= 200 && $status < 300;

    return [
        'ok' => $ok,
        'status' => $status,
        'data' => $decoded,
        'error' => $ok ? null : (
            $decoded['error_description']
            ?? $decoded['msg']
            ?? $decoded['message']
            ?? $decoded['hint']
            ?? 'Request to Supabase failed.'
        ),
    ];
}

/**
 * Low-level request helper for Supabase's ADMIN API
 * (/auth/v1/admin/...), which requires the SERVICE ROLE key instead of
 * the anon key + a user's access token. The service role key bypasses
 * every Row Level Security policy, so it must never reach the browser
 * -- it is only ever read here, server-side, from the
 * SUPABASE_SERVICE_ROLE_KEY constant (add it to config/supabase.php,
 * right next to SUPABASE_URL / SUPABASE_ANON_KEY).
 *
 * Deliberately does NOT reuse supabase_request()'s header-building --
 * that function always sends the anon apikey, and sending both the
 * anon and service-role keys as duplicate 'apikey' headers on the same
 * request is undefined behavior against Supabase's gateway. Keeping
 * this as its own small curl call avoids that entirely.
 *
 * @param array<mixed>|null $body
 * @return array{ok: bool, status: int, data: mixed, error: ?string}
 */
function supabase_admin_request(string $method, string $path, ?array $body = null): array
{
    if (!function_exists('curl_init')) {
        return [
            'ok' => false,
            'status' => 0,
            'data' => null,
            'error' => 'Server misconfiguration: the PHP curl extension is not enabled.',
        ];
    }

    if (!defined('SUPABASE_SERVICE_ROLE_KEY') || SUPABASE_SERVICE_ROLE_KEY === '') {
        return [
            'ok' => false,
            'status' => 0,
            'data' => null,
            'error' => 'SUPABASE_SERVICE_ROLE_KEY is not configured. Add it to config/supabase.php.',
        ];
    }

    $ch = curl_init(SUPABASE_URL . $path);
    if ($ch === false) {
        return ['ok' => false, 'status' => 0, 'data' => null, 'error' => 'Could not open a connection to Supabase.'];
    }

    curl_setopt_array($ch, [
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => [
            'apikey: ' . SUPABASE_SERVICE_ROLE_KEY,
            'Authorization: Bearer ' . SUPABASE_SERVICE_ROLE_KEY,
            'Content-Type: application/json',
        ],
        CURLOPT_CONNECTTIMEOUT => 8,
        CURLOPT_TIMEOUT => 10,
    ]);

    if ($body !== null) {
        curl_setopt($ch, CURLOPT_POSTFIELDS, empty($body) ? '{}' : json_encode($body));
    }

    $response = curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curlError = curl_error($ch);
    curl_close($ch);

    if ($response === false) {
        return [
            'ok' => false,
            'status' => 0,
            'data' => null,
            'error' => $curlError !== '' ? $curlError : 'Could not reach Supabase. Check SUPABASE_URL and your connection.',
        ];
    }

    $decoded = json_decode((string) $response, true);
    $ok = $status >= 200 && $status < 300;

    return [
        'ok' => $ok,
        'status' => $status,
        'data' => $decoded,
        'error' => $ok ? null : (
            $decoded['msg']
            ?? $decoded['message']
            ?? $decoded['error_description']
            ?? 'Admin request to Supabase failed.'
        ),
    ];
}

/**
 * Fires several independent Supabase REST calls CONCURRENTLY instead of
 * one after another, using PHP's curl_multi_* functions. Each entry in
 * $requests is ['method' => ..., 'path' => ..., 'headers' => [...] (optional),
 * 'body' => array|null (optional)] -- the same parameters supabase_request()
 * takes for a single call. Results come back in the SAME order the
 * requests were submitted (not completion order), each shaped exactly
 * like a single supabase_request() call: ['ok','status','data','error'].
 *
 * This only changes HOW independent, unrelated reads are sent over the
 * wire (all at once instead of queued one-by-one) -- it doesn't change
 * what gets requested, how auth/headers are built, or how responses are
 * interpreted, so it's safe to use anywhere a page currently makes
 * several supabase_select()/supabase_rpc() calls that don't depend on
 * each other's results.
 *
 * Falls back to plain sequential supabase_request() calls if curl_multi
 * isn't available on this host for some reason -- same requests, same
 * results, just without the concurrency win.
 *
 * FIX: the availability check used to only test curl_multi_init(), which
 * stays enabled on hosts (e.g. InfinityFree and other free/shared hosts)
 * that specifically disable curl_multi_exec() instead. That let this
 * function walk straight into calling a disabled function and fatal-error
 * the whole page (PHP 8 throws on calling a disabled/undefined function).
 * Now checks every curl_multi_* function actually used below, so the
 * fallback triggers correctly no matter which specific one a host has
 * blocked.
 *
 * @param array<int,array{method:string,path:string,headers?:array<string>,body?:?array}> $requests
 * @return array<int,array{ok: bool, status: int, data: mixed, error: ?string}>
 */
function supabase_request_multi(array $requests): array
{
    if (empty($requests)) {
        return [];
    }

    $curlMultiFunctions = [
        'curl_multi_init',
        'curl_multi_add_handle',
        'curl_multi_exec',
        'curl_multi_select',
        'curl_multi_getcontent',
        'curl_multi_remove_handle',
        'curl_multi_close',
    ];
    $curlMultiAvailable = true;
    foreach ($curlMultiFunctions as $fn) {
        if (!function_exists($fn)) {
            $curlMultiAvailable = false;
            break;
        }
    }

    if (!$curlMultiAvailable) {
        $results = [];
        foreach ($requests as $req) {
            $results[] = supabase_request($req['method'], $req['path'], $req['headers'] ?? [], $req['body'] ?? null);
        }
        return $results;
    }

    $multiHandle = curl_multi_init();
    $handles = [];
    $defaultHeaders = [
        'apikey: ' . SUPABASE_ANON_KEY,
        'Content-Type: application/json',
    ];

    foreach ($requests as $i => $req) {
        $ch = curl_init(SUPABASE_URL . $req['path']);
        $opts = [
            CURLOPT_CUSTOMREQUEST => $req['method'],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => array_merge($defaultHeaders, $req['headers'] ?? []),
            CURLOPT_CONNECTTIMEOUT => 8,
            CURLOPT_TIMEOUT => 10,
        ];
        $body = $req['body'] ?? null;
        if ($body !== null) {
            // Same "empty array becomes a JSON object" fix as supabase_request()
            // -- PostgREST's /rpc/ endpoint expects {} not [] for no-argument calls.
            $opts[CURLOPT_POSTFIELDS] = empty($body) ? '{}' : json_encode($body);
        }
        curl_setopt_array($ch, $opts);
        curl_multi_add_handle($multiHandle, $ch);
        $handles[$i] = $ch;
    }

    $running = null;
    do {
        $status = curl_multi_exec($multiHandle, $running);
        if ($running) {
            curl_multi_select($multiHandle, 1.0);
        }
    } while ($running && $status === CURLM_OK);

    $results = [];
    foreach ($handles as $i => $ch) {
        $response = curl_multi_getcontent($ch);
        $httpStatus = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlError = curl_error($ch);
        curl_multi_remove_handle($multiHandle, $ch);
        curl_close($ch);

        if ($response === false && $httpStatus === 0) {
            $results[$i] = [
                'ok' => false,
                'status' => 0,
                'data' => null,
                'error' => $curlError !== '' ? $curlError : 'Could not reach Supabase. Check SUPABASE_URL and your connection.',
            ];
            continue;
        }

        $decoded = json_decode((string) $response, true);
        $ok = $httpStatus >= 200 && $httpStatus < 300;
        $results[$i] = [
            'ok' => $ok,
            'status' => $httpStatus,
            'data' => $decoded,
            'error' => $ok ? null : (
                $decoded['error_description']
                ?? $decoded['msg']
                ?? $decoded['message']
                ?? $decoded['hint']
                ?? 'Request to Supabase failed.'
            ),
        ];
    }
    curl_multi_close($multiHandle);

    ksort($results);
    return array_values($results);
}

/**
 * Converts one raw supabase_request()-shaped result (ok/status/data/error)
 * into the same ['ok','rows','error'] shape supabase_select() returns --
 * byte-for-byte the same conversion supabase_select() does internally.
 * Used to unpack a SELECT-style entry out of supabase_request_multi()'s
 * batched results without re-fetching it.
 *
 * @param array{ok: bool, status?: int, data: mixed, error: ?string} $rawResult
 * @return array{ok: bool, rows: array, error: ?string}
 */
function supabase_select_shape(array $rawResult): array
{
    if (!$rawResult['ok']) {
        return ['ok' => false, 'rows' => [], 'error' => $rawResult['error']];
    }

    return ['ok' => true, 'rows' => is_array($rawResult['data']) ? $rawResult['data'] : [], 'error' => null];
}

/**
 * Sign in with email + password against Supabase Auth.
 *
 * @return array{ok: bool, access_token: ?string, refresh_token: ?string, user_id: ?string, user_metadata: array, error: ?string}
 */
function supabase_sign_in(string $email, string $password): array
{
    $result = supabase_request('POST', '/auth/v1/token?grant_type=password', [], [
        'email' => $email,
        'password' => $password,
    ]);

    if (!$result['ok']) {
        return [
            'ok' => false,
            'access_token' => null,
            'refresh_token' => null,
            'user_id' => null,
            'user_metadata' => [],
            'error' => $result['error'] ?? 'Invalid email or password.',
        ];
    }

    $user = $result['data']['user'] ?? [];

    return [
        'ok' => true,
        'access_token' => $result['data']['access_token'] ?? null,
        'refresh_token' => $result['data']['refresh_token'] ?? null,
        'user_id' => $user['id'] ?? null,
        // Staff login (login_process.php) ignores this and looks up
        // public.profiles instead -- youth have no profiles row (that
        // table is staff-only, see profiles_role_check), so
        // youth_login_process.php reads role/full_name/is_first_login
        // from here instead. Accepts either key name -- Supabase Studio's
        // own "Raw JSON" user view displays this as raw_user_meta_data,
        // while the /token endpoint's documented response uses
        // user_metadata; checking both means this works regardless of
        // which one this project's Auth version actually returns.
        'user_metadata' => $user['user_metadata'] ?? $user['raw_user_meta_data'] ?? [],
        'error' => null,
    ];
}

/**
 * Look up the caller's row in public.profiles (full_name, role, status).
 *
 * The access token is required so Row Level Security scopes the read to
 * "auth.uid() = id" -- with the anon key alone, a signed-in user can only
 * ever fetch their OWN profile through this call. See sql/profiles_setup.sql.
 *
 * @return array{ok: bool, profile: ?array, error: ?string}
 */
function supabase_get_profile(string $accessToken, string $userId): array
{
    $result = supabase_request(
        'GET',
        '/rest/v1/profiles?id=eq.' . urlencode($userId) . '&select=full_name,role,status',
        ['Authorization: Bearer ' . $accessToken]
    );

    if (!$result['ok'] || empty($result['data'][0])) {
        return ['ok' => false, 'profile' => null, 'error' => 'No profile is linked to this account yet.'];
    }

    return ['ok' => true, 'profile' => $result['data'][0], 'error' => null];
}

/**
 * Revoke the current Supabase session. Best-effort: logout proceeds
 * locally on the PHP side regardless of whether this call succeeds.
 */
function supabase_sign_out(string $accessToken): void
{
    supabase_request('POST', '/auth/v1/logout', ['Authorization: Bearer ' . $accessToken]);
}

/**
 * Generic SELECT against any table exposed by PostgREST. $query is the
 * raw query-string part, e.g. "select=name,status&order=name.asc&limit=6".
 * Row Level Security still applies -- this only ever sees what the
 * signed-in user's policies allow.
 *
 * @return array{ok: bool, rows: array, error: ?string}
 */
function supabase_select(string $accessToken, string $table, string $query = ''): array
{
    $path = '/rest/v1/' . $table . ($query !== '' ? '?' . $query : '');
    $result = supabase_request('GET', $path, ['Authorization: Bearer ' . $accessToken]);

    return supabase_select_shape($result);
}

/**
 * Generic INSERT against any table exposed by PostgREST. Row Level
 * Security still applies -- an insert this user's policies don't allow
 * comes back as ok=false with Postgres's own error message.
 *
 * @param array<string,mixed> $data Column => value for the new row
 * @return array{ok: bool, row: ?array, error: ?string}
 */
function supabase_insert(string $accessToken, string $table, array $data): array
{
    $result = supabase_request(
        'POST',
        '/rest/v1/' . $table,
        [
            'Authorization: Bearer ' . $accessToken,
            'Prefer: return=representation',
        ],
        $data
    );

    if (!$result['ok']) {
        return ['ok' => false, 'row' => null, 'error' => $result['error']];
    }

    $row = is_array($result['data']) ? ($result['data'][0] ?? null) : null;
    return ['ok' => true, 'row' => $row, 'error' => null];
}

/**
 * Generic UPDATE (PATCH) of a single row by id. Row Level Security still
 * applies -- an update this user's policies don't allow comes back as
 * ok=false rather than silently doing nothing.
 *
 * @param array<string,mixed> $data Column => new value
 * @return array{ok: bool, row: ?array, error: ?string}
 */
function supabase_update(string $accessToken, string $table, string $id, array $data): array
{
    $result = supabase_request(
        'PATCH',
        '/rest/v1/' . $table . '?id=eq.' . urlencode($id),
        [
            'Authorization: Bearer ' . $accessToken,
            'Prefer: return=representation',
        ],
        $data
    );

    if (!$result['ok']) {
        return ['ok' => false, 'row' => null, 'error' => $result['error']];
    }

    $row = is_array($result['data']) ? ($result['data'][0] ?? null) : null;
    return ['ok' => true, 'row' => $row, 'error' => null];
}

/**
 * Generic DELETE of a single row by id. Row Level Security still
 * applies -- see sql/youth_records_delete_policy.sql for the one table
 * that currently allows it (youth_records, Head only).
 *
 * @return array{ok: bool, error: ?string}
 */
function supabase_delete(string $accessToken, string $table, string $id): array
{
    $result = supabase_request(
        'DELETE',
        '/rest/v1/' . $table . '?id=eq.' . urlencode($id),
        ['Authorization: Bearer ' . $accessToken]
    );

    return ['ok' => $result['ok'], 'error' => $result['error']];
}

/**
 * Generic SELECT of a single row by id. Thin wrapper over
 * supabase_select() for the common "load one record to edit" case.
 *
 * @return array{ok: bool, row: ?array, error: ?string}
 */
function supabase_select_one(string $accessToken, string $table, string $id, string $columns = '*'): array
{
    $result = supabase_select($accessToken, $table, 'id=eq.' . urlencode($id) . '&select=' . $columns);

    if (!$result['ok']) {
        return ['ok' => false, 'row' => null, 'error' => $result['error']];
    }

    return ['ok' => true, 'row' => $result['rows'][0] ?? null, 'error' => null];
}

/**
 * Call a Postgres function exposed via PostgREST's /rpc/ endpoint.
 *
 * @param array<mixed> $args Named arguments for the function, if any
 * @return array{ok: bool, data: mixed, error: ?string}
 */
function supabase_rpc(string $accessToken, string $function, array $args = []): array
{
    $result = supabase_request(
        'POST',
        '/rest/v1/rpc/' . $function,
        ['Authorization: Bearer ' . $accessToken],
        $args
    );

    return ['ok' => $result['ok'], 'data' => $result['data'], 'error' => $result['error']];
}

/**
 * Shared default-merging logic behind supabase_get_dashboard_stats().
 * Pulled into its own function so a batched/concurrent RPC result (from
 * supabase_request_multi()) can be turned into the same ['ok','stats','error']
 * shape without making a second, redundant request. supabase_get_dashboard_stats()
 * below is unchanged in behavior -- it just calls this instead of inlining it.
 *
 * @param array{ok: bool, data: mixed, error: ?string} $rpcResult Shaped like supabase_rpc()'s return (a raw supabase_request_multi() entry also fits, since it has the same ok/data/error keys plus an unused 'status')
 * @return array{ok: bool, stats: array<string,int>, error: ?string}
 */
function supabase_dashboard_stats_from_rpc_result(array $rpcResult): array
{
    $defaults = [
        'total' => 0, 'isy' => 0, 'osy' => 0,
        'employed' => 0, 'unemployed' => 0,
        'active_programs' => 0, 'staff_accounts' => 0,
        'age_15_17' => 0, 'age_18_24' => 0, 'age_25_30' => 0,
    ];

    if (!$rpcResult['ok'] || !is_array($rpcResult['data'])) {
        return ['ok' => false, 'stats' => $defaults, 'error' => $rpcResult['error'] ?? 'Could not load dashboard stats.'];
    }

    return ['ok' => true, 'stats' => array_merge($defaults, $rpcResult['data']), 'error' => null];
}

/**
 * Everything the dashboard's stat cards and age-bracket panel need, in
 * one round trip via the get_dashboard_stats() SQL function (see
 * sql/dashboard_schema.sql). Falls back to all-zero counts -- rather
 * than a fatal error -- if the RPC isn't reachable yet or the schema
 * hasn't been created, so the page still renders during setup.
 *
 * @return array{ok: bool, stats: array<string,int>, error: ?string}
 */
function supabase_get_dashboard_stats(string $accessToken): array
{
    $result = supabase_rpc($accessToken, 'get_dashboard_stats');

    return supabase_dashboard_stats_from_rpc_result($result);
}

/**
 * Turns a youth's mobile number into the synthetic email Supabase Auth
 * stores for them. Auth requires an email-shaped identifier even though
 * youth only ever type their mobile number -- this address is never
 * actually emailed to anyone, it's purely an internal login key. Used
 * on both sides: here when creating the account, and in
 * youth_login_process.php when translating what the youth typed into
 * something supabase_sign_in() can check.
 */
function youth_synthetic_email(string $mobileNumber): string
{
    return $mobileNumber . '@youth.mswdo.local';
}

/**
 * Creates a Supabase Auth account for a newly added youth record, via
 * the Admin API (bypasses email confirmation, which a synthetic address
 * could never receive anyway). Called from youth_save.php (on add) and
 * youth_import.php (per imported row) right after the youth_records
 * insert succeeds.
 *
 * The initial password is whatever the caller decided on (last name,
 * per the current convention) -- this function doesn't choose it, so
 * that policy can change in one place without touching this helper.
 * user_metadata.is_first_login is set to true so
 * youth_login_process.php knows to offer the one-time "want to change
 * your password?" prompt after the very first successful sign-in.
 *
 * @return array{ok: bool, user_id: ?string, error: ?string}
 */
/**
 * Converts a local PH mobile number (09XXXXXXXXX) to E.164 format
 * (+639XXXXXXXXX), which is the format Supabase Auth's phone field
 * expects. Used only to make the account's Phone column display
 * correctly in Studio -- sign-in itself never touches this, it's
 * still entirely email+password against the synthetic address.
 */
function mobile_to_e164_ph(string $mobileNumber): string
{
    return preg_match('/^09\d{9}$/', $mobileNumber) === 1
        ? '+63' . substr($mobileNumber, 1)
        : $mobileNumber;
}

function supabase_admin_create_youth_user(string $mobileNumber, string $initialPassword, string $fullName): array
{
    $result = supabase_admin_request('POST', '/auth/v1/admin/users', [
        'email' => youth_synthetic_email($mobileNumber),
        'password' => $initialPassword,
        'email_confirm' => true,
        'user_metadata' => [
            'role' => 'youth',
            // Supabase Studio's "Display name" column reads a few
            // different possible keys depending on version -- setting
            // all three means it shows up regardless of which one this
            // project's Studio actually checks.
            'full_name' => $fullName,
            'name' => $fullName,
            'display_name' => $fullName,
            'mobile_number' => $mobileNumber,
            'is_first_login' => true,
        ],
    ]);

    if (!$result['ok']) {
        return ['ok' => false, 'user_id' => null, 'error' => $result['error']];
    }

    $userId = $result['data']['id'] ?? null;

    // Best-effort, separate call: populates Studio's "Phone" column so
    // it doesn't look like the mobile number ended up in the wrong
    // field. Deliberately AFTER account creation and its own request,
    // not merged into the create call above -- if Supabase ever
    // rejects this specific number for phone-format reasons, it can
    // only leave the Phone column blank (same as today), never break
    // account creation itself. Ignored on failure, on purpose.
    if ($userId !== null) {
        supabase_admin_request('PUT', '/auth/v1/admin/users/' . urlencode($userId), [
            'phone' => mobile_to_e164_ph($mobileNumber),
            'phone_confirm' => true,
        ]);
    }

    return ['ok' => true, 'user_id' => $userId, 'error' => null];
}

/**
 * Deletes a youth's Supabase Auth account via the Admin API. Called
 * from youth_delete.php right before the youth_records row itself is
 * deleted (using the auth_user_id column that links the two), so a
 * removed record never leaves behind a still-working login.
 *
 * @return array{ok: bool, error: ?string}
 */
function supabase_admin_delete_user(string $userId): array
{
    $result = supabase_admin_request('DELETE', '/auth/v1/admin/users/' . urlencode($userId));

    return ['ok' => $result['ok'], 'error' => $result['error']];
}

/**
 * Updates a youth's Supabase Auth account (email and/or metadata and/or
 * password) via the Admin API. Used when a focal person edits a
 * youth's mobile number or last name in youth_save.php, so the
 * synthetic login email and the default password an unused account
 * would fall back to both stay in sync with the record -- and to flip
 * is_first_login back to false once the change-password prompt has
 * been shown (or skipped).
 *
 * @param array<string,mixed> $fields Any of: email, password, user_metadata
 * @return array{ok: bool, error: ?string}
 */
function supabase_admin_update_user(string $userId, array $fields): array
{
    $result = supabase_admin_request('PUT', '/auth/v1/admin/users/' . urlencode($userId), $fields);

    return ['ok' => $result['ok'], 'error' => $result['error']];
}

/**
 * Lets a SIGNED-IN user change their own password, using their own
 * access token -- the normal Supabase Auth self-service endpoint, not
 * the Admin API. This is what the youth "change your password" page
 * uses: no service-role key involved, so a youth can only ever change
 * their own password, never anyone else's.
 *
 * @return array{ok: bool, error: ?string}
 */
function supabase_update_own_password(string $accessToken, string $newPassword): array
{
    $result = supabase_request('PUT', '/auth/v1/user', ['Authorization: Bearer ' . $accessToken], [
        'password' => $newPassword,
    ]);

    return ['ok' => $result['ok'], 'error' => $result['error']];
}