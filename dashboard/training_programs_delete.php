<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/app.php';
require_once __DIR__ . '/../includes/session_guard.php';
require_once __DIR__ . '/../includes/supabase_client.php';

require_role(['focal_person']);

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: ' . BASE_URL . '/dashboard/training_programs.php');
    exit;
}

if (($_SESSION['csrf_token'] ?? '') === '' || !hash_equals($_SESSION['csrf_token'], $_POST['csrf_token'] ?? '')) {
    $_SESSION['flash_error'] = 'Your session expired before the form was submitted. Please try again.';
    header('Location: ' . BASE_URL . '/dashboard/training_programs.php');
    exit;
}

$programId = trim((string) ($_POST['program_id'] ?? ''));
$name = trim((string) ($_POST['name'] ?? 'this program'));

if ($programId === '') {
    $_SESSION['flash_error'] = 'No program was specified to delete.';
    header('Location: ' . BASE_URL . '/dashboard/training_programs.php');
    exit;
}

$accessToken = $_SESSION['user']['access_token'] ?? '';
$result = supabase_delete($accessToken, 'training_programs', $programId);

if (!$result['ok']) {
    $_SESSION['flash_error'] = $result['error'] ?? 'Could not delete the program.';
    header('Location: ' . BASE_URL . '/dashboard/training_programs.php');
    exit;
}

supabase_insert($accessToken, 'activity_log', [
    'actor_id' => $_SESSION['user']['id'] ?? null,
    'actor_name' => $_SESSION['user']['name'] ?? 'Staff',
    'action' => ($_SESSION['user']['name'] ?? 'A staff member') . ' deleted the training program: ' . $name,
    'color' => 'red',
]);

$_SESSION['flash_success'] = 'Program deleted.';
header('Location: ' . BASE_URL . '/dashboard/training_programs.php');
exit;