<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/app.php';
require_once __DIR__ . '/../includes/session_guard.php';

require_role(['focal_person']);

header('Content-Type: text/csv');
header('Content-Disposition: attachment; filename="youth_records_template.csv"');

$out = fopen('php://output', 'w');
fputcsv($out, ['full_name', 'mobile_number', 'barangay', 'age', 'sex', 'category', 'employment_status', 'skills', 'interests']);
fputcsv($out, ['Juan Dela Cruz', '09171234567', 'Poblacion', '19', 'Male', 'OSY', 'Unemployed', 'Carpentry', 'Interested in NC II training']);
fclose($out);
exit;