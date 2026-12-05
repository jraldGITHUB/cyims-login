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
 * Sign in with email + password against Supabase Auth (staff).
 *
 * @return array{ok: bool, access_token: ?string, refresh_token: ?string, user_id: ?string, user_metadata: array, app_metadata: array, error: ?string}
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
            'app_metadata' => [],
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
        // Staff role + status live here (app_metadata can only be changed by the
        // admin API, never by the signed-in user).
        'app_metadata' => $user['app_metadata'] ?? $user['raw_app_meta_data'] ?? [],
        'error' => null,
    ];
}

/**
 * Sign in with mobile number + password against Supabase Auth (youth).
 * Accepts 09XXXXXXXXX or +639XXXXXXXXX. Same return shape as
 * supabase_sign_in(), so youth_login_process.php only needs to swap the call.
 *
 * @return array{ok: bool, access_token: ?string, refresh_token: ?string, user_id: ?string, user_metadata: array, error: ?string}
 */
function supabase_sign_in_phone(string $mobileNumber, string $password): array
{
    $clean = preg_replace('/[\s-]+/', '', $mobileNumber);
    $result = supabase_request('POST', '/auth/v1/token?grant_type=password', [], [
        'phone' => mobile_to_e164_ph((string) $clean),
        'password' => $password,
    ]);

    if (!$result['ok']) {
        return [
            'ok' => false,
            'access_token' => null,
            'refresh_token' => null,
            'user_id' => null,
            'user_metadata' => [],
            'error' => $result['error'] ?? 'Invalid mobile number or password.',
        ];
    }

    $user = $result['data']['user'] ?? [];

    return [
        'ok' => true,
        'access_token' => $result['data']['access_token'] ?? null,
        'refresh_token' => $result['data']['refresh_token'] ?? null,
        'user_id' => $user['id'] ?? null,
        'user_metadata' => $user['user_metadata'] ?? $user['raw_user_meta_data'] ?? [],
        'error' => null,
    ];
}

/**
 * Sign in a youth with their mobile number + password. Supabase needs an
 * email-shaped identifier, so the mobile number is turned into the hidden
 * login key (see youth_synthetic_email()). Same return shape as
 * supabase_sign_in().
 *
 * @return array{ok: bool, access_token: ?string, refresh_token: ?string, user_id: ?string, user_metadata: array, app_metadata: array, error: ?string}
 */
function supabase_sign_in_youth(string $mobileNumber, string $password): array
{
    $clean = (string) preg_replace('/[\s-]+/', '', $mobileNumber);
    return supabase_sign_in(youth_synthetic_email($clean), $password);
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
 * Converts a local PH mobile number (09XXXXXXXXX) to E.164 format
 * (+639XXXXXXXXX), which is what Supabase Auth's phone field expects.
 * This is now the youth's login identifier (no email is used).
 */
function mobile_to_e164_ph(string $mobileNumber): string
{
    return preg_match('/^09\d{9}$/', $mobileNumber) === 1
        ? '+63' . substr($mobileNumber, 1)
        : $mobileNumber;
}

/**
 * The hidden login key Supabase Auth stores for a youth (their mobile number
 * plus a fixed made-up domain). Youth never see it or type it: they sign in
 * with their mobile number and password, and the system builds this behind
 * the scenes. It is never emailed. Using it keeps youth logins free, because
 * phone logins in Supabase need a paid SMS provider.
 */
function youth_synthetic_email(string $mobileNumber): string
{
    return $mobileNumber . '@youth.mswdo.local';
}

/**
 * Creates a Supabase Auth account for a newly added youth record, via the
 * Admin API (no confirmation email is sent). Called from youth_save.php (on
 * add), youth_import.php (per imported row) and accounts_helpers.php.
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
    if ($userId === null) {
        return ['ok' => false, 'user_id' => null, 'error' => 'Supabase did not return the new user id.'];
    }

    // Best-effort, separate call: shows the number in Studio's "Phone" column.
    // Ignored on failure, on purpose (nobody signs in with it).
    supabase_admin_request('PUT', '/auth/v1/admin/users/' . urlencode((string) $userId), [
        'phone' => mobile_to_e164_ph($mobileNumber),
        'phone_confirm' => true,
    ]);

    return ['ok' => true, 'user_id' => (string) $userId, 'error' => null];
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

/*
 * ---- Youth starting-password rule ----
 * Shared by Manage Accounts (single + bulk create, resets), the Add Youth form
 * and the youth login. Each function is declared only if it does not already
 * exist, so a copy defined elsewhere in your project is never duplicated.
 *
 * Rule: the youth's LAST NAME (lowercase, accents removed, letters/digits only)
 * followed by the YEAR, e.g.
 *   "Juan Dela Cruz" -> cruz2026     "Ana Reyes Jr." -> reyes2026
 * The year is the current year unless you set it yourself, once, in config/app.php:
 *   define('YOUTH_PASSWORD_YEAR', '2026');
 * Anything shorter than 6 characters is padded with 0s (Supabase's minimum).
 */

if (!function_exists('youth_ascii_lower')) {
    /** Lowercase, accents removed, everything except a-z and 0-9 dropped. */
    function youth_ascii_lower(string $s): string
    {
        $s = mb_strtolower($s, 'UTF-8');
        if (class_exists('Normalizer')) {
            $d = \Normalizer::normalize($s, \Normalizer::FORM_D);
            if (is_string($d)) {
                $s = (string) preg_replace('/\p{Mn}+/u', '', $d);
            }
        } else {
            $s = strtr($s, [
                'á' => 'a', 'à' => 'a', 'â' => 'a', 'ä' => 'a', 'ã' => 'a',
                'é' => 'e', 'è' => 'e', 'ê' => 'e', 'ë' => 'e',
                'í' => 'i', 'ì' => 'i', 'î' => 'i', 'ï' => 'i',
                'ó' => 'o', 'ò' => 'o', 'ô' => 'o', 'ö' => 'o', 'õ' => 'o',
                'ú' => 'u', 'ù' => 'u', 'û' => 'u', 'ü' => 'u',
                'ñ' => 'n', 'ç' => 'c',
            ]);
        }
        return (string) preg_replace('/[^a-z0-9]/', '', $s);
    }
}

if (!function_exists('youth_last_name_of')) {
    /** Last word of a full name, ignoring a trailing Jr/Sr/II/III/IV and any "Last, First" comma part. */
    function youth_last_name_of(string $fullName): string
    {
        $name = trim((string) preg_replace('/\s+/', ' ', $fullName));
        if (strpos($name, ',') !== false) {
            $name = trim((string) explode(',', $name, 2)[0]);
        }
        $parts = $name === '' ? [] : explode(' ', $name);
        $suffixes = ['jr', 'sr', 'ii', 'iii', 'iv'];
        while (count($parts) > 1 && in_array(rtrim(mb_strtolower((string) end($parts), 'UTF-8'), '.'), $suffixes, true)) {
            array_pop($parts);
        }
        return $parts === [] ? '' : (string) end($parts);
    }
}

if (!function_exists('youth_password_year')) {
    /** The year added to every starting password (YOUTH_PASSWORD_YEAR if set, else the current year). */
    function youth_password_year(): string
    {
        return defined('YOUTH_PASSWORD_YEAR') ? (string) YOUTH_PASSWORD_YEAR : date('Y');
    }
}

if (!function_exists('youth_default_password')) {
    /** The starting password for a youth, from their full name: last name + year (see the rule above). */
    function youth_default_password(string $fullName): string
    {
        $last = youth_ascii_lower(youth_last_name_of($fullName));
        if ($last === '') {
            $last = 'youth';
        }
        return str_pad($last . youth_password_year(), 6, '0');
    }
}

if (!function_exists('youth_normalize_default_password')) {
    /**
     * A password typed as a plain last name (letters only) becomes the standard
     * form (cruz -> cruz2026). Anything with digits or symbols is left exactly as typed.
     */
    function youth_normalize_default_password(string $typed): string
    {
        $t = trim($typed);
        if ($t !== '' && preg_match('/^[\p{L}\s\'.\-]+$/u', $t) === 1) {
            $norm = youth_ascii_lower($t);
            if ($norm !== '') {
                return str_pad($norm . youth_password_year(), 6, '0');
            }
        }
        return $typed;
    }
}

if (!function_exists('youth_password_candidates')) {
    /**
     * Every form of a typed password the youth login should try. A password with
     * digits/symbols (like cruz2026) is tried exactly as typed. A plain last name
     * is tried as typed, with the year added, lowercase, Title-Case, and in the
     * older zero-padded form (cruz00) so accounts made before the year rule still work.
     *
     * @return string[]
     */
    function youth_password_candidates(string $typed): array
    {
        if (preg_match('/^[\p{L}\s\'.\-]+$/u', trim($typed)) !== 1) {
            return [$typed];
        }
        $lower = mb_strtolower($typed, 'UTF-8');
        $plain = youth_ascii_lower($typed);
        $candidates = [
            $typed,
            youth_normalize_default_password($typed),
            $lower,
            mb_convert_case($lower, MB_CASE_TITLE, 'UTF-8'),
            $plain !== '' ? str_pad($plain, 6, '0') : '',
        ];
        return array_values(array_unique(array_filter($candidates, static fn (string $v): bool => $v !== '')));
    }
}