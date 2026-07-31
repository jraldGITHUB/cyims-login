<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/supabase.php';

/**
 * Minimal Supabase REST/Auth wrapper -- just enough for password
 * sign-in, profile lookup, and sign-out. No SDK dependency, so it
 * drops into any PHP 8 host without Composer.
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
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body));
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
