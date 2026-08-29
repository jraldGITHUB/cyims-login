<?php
declare(strict_types=1);

require_once __DIR__ . '/config/app.php';

// Public entry point now shows the landing page (program intro + Admin/Youth
// entry points) instead of jumping straight to the staff login form.
// landing.php itself still redirects signed-in users straight to their
// dashboard, so this doesn't add an extra click for returning staff.
header('Location: ' . BASE_URL . '/landing.php');
exit;