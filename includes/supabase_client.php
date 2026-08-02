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
 * Sign in with email + password against Supabase Auth.
 *
 * @return array{ok: bool, access_token: ?string, refresh_token: ?string, user_id: ?string, error: ?string}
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
            'error' => $result['error'] ?? 'Invalid email or password.',
        ];
    }

    return [
        'ok' => true,
        'access_token' => $result['data']['access_token'] ?? null,
        'refresh_token' => $result['data']['refresh_token'] ?? null,
        'user_id' => $result['data']['user']['id'] ?? null,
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

    if (!$result['ok']) {
        return ['ok' => false, 'rows' => [], 'error' => $result['error']];
    }

    return ['ok' => true, 'rows' => is_array($result['data']) ? $result['data'] : [], 'error' => null];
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
    $defaults = [
        'total' => 0, 'isy' => 0, 'osy' => 0,
        'employed' => 0, 'unemployed' => 0,
        'active_programs' => 0, 'staff_accounts' => 0,
        'age_15_17' => 0, 'age_18_24' => 0, 'age_25_30' => 0,
    ];

    $result = supabase_rpc($accessToken, 'get_dashboard_stats');

    if (!$result['ok'] || !is_array($result['data'])) {
        return ['ok' => false, 'stats' => $defaults, 'error' => $result['error'] ?? 'Could not load dashboard stats.'];
    }

    return ['ok' => true, 'stats' => array_merge($defaults, $result['data']), 'error' => null];
}