<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/app.php';
require_once __DIR__ . '/../includes/session_guard.php';

require_role(['focal_person']);

header('Content-Type: text/csv; charset=utf-8');
header('Content-Disposition: attachment; filename="youth_records_template.csv"');

$out = fopen('php://output', 'w');

// UTF-8 BOM so Excel shows the ✓ mark correctly when the file is opened.
fwrite($out, "\xEF\xBB\xBF");

// Same columns, same order as the paper "PYAP Member Consolidated Data" sheet.
// The last three (Barangay, Mobile Number, Employment Status) are optional extras.
// "No." is ignored by the importer -- the system numbers records itself.
fputcsv($out, [
    'No.', 'Name', 'Gender', 'Age', 'Address', 'Religion', 'Civil Status',
    'Date of Birth', 'Father', 'Mother', 'Siblings', 'School Last Attended',
    'Skills', 'Work Experience', 'Membership in Orgs & Clubs', 'ISY', 'OSY',
    'Barangay', 'Mobile Number', 'Employment Status',
], ',', '"', '');

// Sample rows (fictional) showing the expected formats:
//   Name = "Lastname, First M."   Gender = M or F   Date of Birth = month-day-year
//   ISY / OSY = put a ✓ (or x or /) under ONE of them
fputcsv($out, [
    '1', 'Dela Cruz, Juan M.', 'M', '19', 'Zone 3', 'Roman Catholic', 'S',
    '03-15-2007', 'Pedro Dela Cruz Farmer', 'Maria Dela Cruz (housewife)',
    'Ana Dela Cruz 16F-single-ISY', 'LNHS G-12 2025',
    'Carpentry', 'N/A', 'N/A', '', '✓',
    'San Jose', '09171234567', 'Unemployed',
], ',', '"', '');

fputcsv($out, [
    '2', 'Santos, Maria L.', 'F', '17', 'P-2', 'Roman Catholic', 'S',
    '07-11-2009', 'Jose Santos Laborer', 'Luz Santos (housewife)',
    '', 'Sil-ipon Integrated School G10',
    'Cooking', 'N/A', 'N/A', '✓', '',
    'Sil-ipon', '', 'Unemployed',
], ',', '"', '');

fclose($out);
exit;