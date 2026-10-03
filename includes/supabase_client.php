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
 * (/auth/v1/admin/...) and for server-side REST calls that must bypass
 * Row Level Security. Requires the SERVICE ROLE / secret key instead of
 * the anon key + a user's access token. That key bypasses every RLS
 * policy, so it must never reach the browser -- it is only ever read
 * here, server-side, from the SUPABASE_SERVICE_ROLE_KEY constant.
 *
 * Deliberately does NOT reuse supabase_request()'s header-building --
 * that function always sends the anon apikey, and sending both the
 * anon and service-role keys as duplicate 'apikey' headers on the same
 * request is undefined behavior against Supabase's gateway.
 *
 * Key formats: legacy service_role keys are JWTs and are sent as both
 * apikey and Authorization: Bearer. The newer "sb_secret_..." keys are
 * NOT JWTs, so they are sent as apikey only (no Bearer header).
 *
 * @param array<mixed>|null $body
 * @param array<string> $extraHeaders e.g. ['Prefer: return=minimal']
 * @return array{ok: bool, status: int, data: mixed, error: ?string}
 */
function supabase_admin_request(string $method, string $path, ?array $body = null, array $extraHeaders = []): array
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
            'error' => 'SUPABASE_SERVICE_ROLE_KEY is not configured. Set it as an environment variable or in config/secrets.php.',
        ];
    }

    $ch = curl_init(SUPABASE_URL . $path);
    if ($ch === false) {
        return ['ok' => false, 'status' => 0, 'data' => null, 'error' => 'Could not open a connection to Supabase.'];
    }

    $headers = [
        'apikey: ' . SUPABASE_SERVICE_ROLE_KEY,
        'Content-Type: application/json',
    ];
    if (!str_starts_with(SUPABASE_SERVICE_ROLE_KEY, 'sb_secret_')) {
        $headers[] = 'Authorization: Bearer ' . SUPABASE_SERVICE_ROLE_KEY;
    }

    curl_setopt_array($ch, [
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => array_merge($headers, $extraHeaders),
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
 * Falls back to plain sequential supabase_request() calls if any
 * curl_multi_* function is unavailable on this host (e.g. InfinityFree
 * and other shared hosts that disable curl_multi_exec()).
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
            // Same "empty array becomes a JSON object" fix as supabase_request().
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
 * into the same ['ok','rows','error'] shape supabase_select() returns.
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
        // Youth have no profiles row, so youth_login_process.php reads
        // role/full_name/is_first_login from here. Accepts either key
        // name (user_metadata or raw_user_meta_data).
        'user_metadata' => $user['user_metadata'] ?? $user['raw_user_meta_data'] ?? [],
        'error' => null,
    ];
}

/**
 * Look up the caller's row in public.profiles (full_name, role, status).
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
 * Revoke the current Supabase session. Best-effort.
 */
function supabase_sign_out(string $accessToken): void
{
    supabase_request('POST', '/auth/v1/logout', ['Authorization: Bearer ' . $accessToken]);
}

/**
 * Generic SELECT against any table exposed by PostgREST. $query is the
 * raw query-string part, e.g. "select=name,status&order=name.asc&limit=6".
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
 * Generic INSERT against any table exposed by PostgREST.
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
 * Generic UPDATE (PATCH) of a single row by id.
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
 * Generic DELETE of a single row by id.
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
 * Generic SELECT of a single row by id.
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
 *
 * @param array{ok: bool, data: mixed, error: ?string} $rpcResult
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
 * one round trip via the get_dashboard_stats() SQL function.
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
 * stores for them. Never actually emailed -- purely an internal login key.
 */
function youth_synthetic_email(string $mobileNumber): string
{
    return $mobileNumber . '@youth.mswdo.local';
}

/**
 * Converts a local PH mobile number (09XXXXXXXXX) to E.164 format
 * (+639XXXXXXXXX), which is what Supabase Auth's phone field expects.
 * Only used so the Phone column displays correctly in Studio.
 */
function mobile_to_e164_ph(string $mobileNumber): string
{
    return preg_match('/^09\d{9}$/', $mobileNumber) === 1
        ? '+63' . substr($mobileNumber, 1)
        : $mobileNumber;
}

/**
 * Creates a Supabase Auth account for a newly added youth record, via
 * the Admin API (bypasses email confirmation). Called from
 * youth_save.php (on add) and youth_import.php (per imported row).
 * user_metadata.is_first_login is set to true so youth_login_process.php
 * offers the one-time "change your password?" prompt.
 *
 * @return array{ok: bool, user_id: ?string, error: ?string}
 */
function supabase_admin_create_youth_user(string $mobileNumber, string $initialPassword, string $fullName): array
{
    $result = supabase_admin_request('POST', '/auth/v1/admin/users', [
        'email' => youth_synthetic_email($mobileNumber),
        'password' => $initialPassword,
        'email_confirm' => true,
        'user_metadata' => [
            'role' => 'youth',
            // Studio's "Display name" column reads different keys
            // depending on version -- set all three.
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

    // Best-effort, separate call: populates Studio's "Phone" column.
    // Ignored on failure, on purpose.
    if ($userId !== null) {
        supabase_admin_request('PUT', '/auth/v1/admin/users/' . urlencode($userId), [
            'phone' => mobile_to_e164_ph($mobileNumber),
            'phone_confirm' => true,
        ]);
    }

    return ['ok' => true, 'user_id' => $userId, 'error' => null];
}

/**
 * Deletes a youth's (or staff member's) Supabase Auth account via the
 * Admin API.
 *
 * @return array{ok: bool, error: ?string}
 */
function supabase_admin_delete_user(string $userId): array
{
    $result = supabase_admin_request('DELETE', '/auth/v1/admin/users/' . urlencode($userId));

    return ['ok' => $result['ok'], 'error' => $result['error']];
}

/**
 * Updates a Supabase Auth account (email, password, user_metadata,
 * ban_duration, ...) via the Admin API.
 *
 * @param array<string,mixed> $fields
 * @return array{ok: bool, error: ?string}
 */
function supabase_admin_update_user(string $userId, array $fields): array
{
    $result = supabase_admin_request('PUT', '/auth/v1/admin/users/' . urlencode($userId), $fields);

    return ['ok' => $result['ok'], 'error' => $result['error']];
}

/**
 * Lets a SIGNED-IN user change their own password, using their own
 * access token -- no service-role key involved.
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