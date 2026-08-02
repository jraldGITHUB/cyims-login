<?php
declare(strict_types=1);

/**
 * Turns a Postgres/Supabase timestamptz string into "2 hours ago" style
 * text for the activity feed. Falls back to the raw string if it can't
 * be parsed, rather than throwing.
 */
function relative_time(string $timestamp): string
{
    $then = strtotime($timestamp);
    if ($then === false) {
        return $timestamp;
    }

    $diff = time() - $then;

    if ($diff < 60) {
        return 'Just now';
    }
    if ($diff < 3600) {
        $m = intdiv($diff, 60);
        return $m . ' minute' . ($m === 1 ? '' : 's') . ' ago';
    }
    if ($diff < 86400) {
        $h = intdiv($diff, 3600);
        return $h . ' hour' . ($h === 1 ? '' : 's') . ' ago';
    }
    if ($diff < 172800) {
        return 'Yesterday';
    }
    if ($diff < 604800) {
        $d = intdiv($diff, 86400);
        return $d . ' days ago';
    }

    return date('M j, Y', $then);
}