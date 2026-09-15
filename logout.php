<?php
declare(strict_types=1);

require_once __DIR__ . '/config/app.php';
require_once __DIR__ . '/includes/supabase_client.php';

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

if (!empty($_SESSION['user']['access_token'])) {
    supabase_sign_out($_SESSION['user']['access_token']);
}

session_unset();
session_destroy();

session_start();
$_SESSION['flash_success'] = 'You have been signed out.';
header('Location: ' . BASE_URL . '/landing.php');
exit;