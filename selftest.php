<?php
declare(strict_types=1);

/**
 * SELF-TEST -- upload this file next to config/, visit it once in your
 * browser to confirm the host can actually reach Supabase, then DELETE
 * it. It reveals whether curl/https work, but not your keys, so leaving
 * it up is a minor information leak rather than a credential leak --
 * still, don't leave it sitting on a public URL indefinitely.
 */

require_once __DIR__ . '/config/supabase.php';

header('Content-Type: text/plain; charset=utf-8');

echo "PHP version:      " . PHP_VERSION . "\n";
echo "curl extension:   " . (function_exists('curl_init') ? 'loaded' : 'MISSING -- ask your host to enable it') . "\n";
echo "HTTPS detected:    " . (!empty($_SERVER['HTTPS']) || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https') ? 'yes' : 'no (check your host\'s SSL setup)') . "\n";
echo "SUPABASE_URL set: " . (str_contains(SUPABASE_URL, 'YOUR-PROJECT-REF') ? 'NO -- still a placeholder' : 'yes') . "\n\n";

if (!function_exists('curl_init')) {
    echo "Stopping here -- enable the curl extension first.\n";
    exit;
}

echo "Calling {$_SERVER['HTTP_HOST']} -> " . SUPABASE_URL . "/auth/v1/settings ...\n\n";

$ch = curl_init(SUPABASE_URL . '/auth/v1/settings');
curl_setopt_array($ch, [
    CURLOPT_HTTPHEADER => ['apikey: ' . SUPABASE_ANON_KEY],
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_CONNECTTIMEOUT => 8,
    CURLOPT_TIMEOUT => 10,
]);
$response = curl_exec($ch);
$status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
$error = curl_error($ch);
curl_close($ch);

if ($response === false) {
    echo "FAILED -- your host is likely blocking or throttling this outbound\n";
    echo "connection. cURL error: {$error}\n\n";
    echo "This means the host works for plain PHP, but not for this app's\n";
    echo "Supabase calls. Try a different host from the README's shortlist.\n";
    exit;
}

echo "HTTP status: {$status}\n";
echo "Response:    " . substr((string) $response, 0, 300) . "\n\n";

echo ($status >= 200 && $status < 300)
    ? "SUCCESS -- this host can reach Supabase. Safe to proceed.\n"
    : "Reached Supabase but got a non-2xx status -- double check SUPABASE_URL and SUPABASE_ANON_KEY in config/supabase.php.\n";
