<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/app.php';

/**
 * Include this at the very top of any page that requires a signed-in
 * MSWDO user, then call require_role() with the roles allowed on that
 * specific page. Example (top of dashboard/focal.php):
 *
 *   require_once __DIR__ . '/../includes/session_guard.php';
 *   require_role(['focal_person']);
 *
 * A page both roles may see would instead call:
 *   require_role(['focal_person', 'mswdo_head']);
 */

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

/**
 * @param array<string> $allowedRoles Roles permitted on the calling page,
 *                                     e.g. ['focal_person'] or ['mswdo_head']
 */
function require_role(array $allowedRoles): void
{
    if (empty($_SESSION['user'])) {
        redirect_to_login('Please sign in to continue.');
    }

    $lastActive = $_SESSION['last_active'] ?? 0;
    if (time() - (int) $lastActive > SESSION_IDLE_LIMIT) {
        session_unset();
        session_destroy();
        redirect_to_login('Your session timed out. Please sign in again.');
    }

    if (!in_array($_SESSION['user']['role'], $allowedRoles, true)) {
        http_response_code(403);
        echo 'You do not have access to this page.';
        exit;
    }

    // Sliding expiration: every legitimate page view resets the idle clock.
    $_SESSION['last_active'] = time();
}

function redirect_to_login(string $message): void
{
    if (session_status() === PHP_SESSION_NONE) {
        session_start();
    }
    $_SESSION['flash_error'] = $message;
    header('Location: ' . BASE_URL . '/login.php');
    exit;
}
