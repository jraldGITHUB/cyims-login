<?php
declare(strict_types=1);

/**
 * Prints the config + script tags for live updates.
 * Call right before the page footer.
 *
 * Needs SUPABASE_URL and SUPABASE_ANON_KEY constants (adjust the names below
 * if your config/app.php uses different ones).
 *
 * @param string[] $tables   tables to watch
 * @param string   $selector CSS selector of the region to swap ('swap' mode)
 * @param string   $mode     'swap' (replace region) or 'banner' (show "Updates available")
 */
function live_refresh_script(array $tables, string $selector = '#live-region', string $mode = 'swap'): void
{
    $accessToken = $_SESSION['user']['access_token'] ?? '';
    if ($accessToken === '' || !defined('SUPABASE_URL') || !defined('SUPABASE_ANON_KEY')) {
        return;
    }
    $cfg = [
        'url' => SUPABASE_URL,
        'anonKey' => SUPABASE_ANON_KEY,
        'accessToken' => $accessToken,
        'tables' => $tables,
        'selector' => $selector,
        'mode' => $mode,
    ];
    echo '<script src="https://cdn.jsdelivr.net/npm/@supabase/supabase-js@2.45.4/dist/umd/supabase.min.js"></script>' . "\n";
    echo '<script>window.LIVE_REFRESH = ' . json_encode($cfg, JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP) . ';</script>' . "\n";
    echo '<script src="' . htmlspecialchars(BASE_URL) . '/assets/js/live_refresh.js"></script>' . "\n";
}
