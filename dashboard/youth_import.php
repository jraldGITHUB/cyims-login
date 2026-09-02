<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/app.php';
require_once __DIR__ . '/../includes/session_guard.php';
require_once __DIR__ . '/../includes/supabase_client.php';

// Importing is Focal Person work, same as add/edit/delete -- see
// sql/youth_records_focal_only_policy.sql. This check is defense in
// depth; Postgres RLS is the real boundary (a Head's access token
// would have every insert rejected regardless of this check).
require_role(['focal_person']);

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: ' . BASE_URL . '/dashboard/youth_records.php');
    exit;
}

function import_fail(string $message): void
{
    $_SESSION['flash_error'] = $message;
    header('Location: ' . BASE_URL . '/dashboard/youth_records.php?import=1');
    exit;
}

// Same normalization as youth_save.php, so a name typed in lowercase
// (or ALL CAPS) on a spreadsheet ends up stored identically to one
// typed the same way into the Add Youth form.
function format_full_name(string $name): string
{
    $name = trim((string) preg_replace('/\s+/', ' ', $name));
    return $name === '' ? $name : mb_convert_case($name, MB_CASE_TITLE, 'UTF-8');
}

// Same convention as youth_save.php: initial login password is just the
// last (space-separated) word of the formatted full name.
function extract_last_name(string $formattedFullName): string
{
    $parts = preg_split('/\s+/', trim($formattedFullName));
    if ($parts === false || $parts === []) {
        return $formattedFullName;
    }
    return (string) end($parts);
}

$submittedToken = $_POST['csrf_token'] ?? '';
$sessionToken = $_SESSION['csrf_token'] ?? '';
if ($sessionToken === '' || !hash_equals($sessionToken, $submittedToken)) {
    import_fail('Your session expired before the form was submitted. Please try again.');
}

if (empty($_FILES['csv_file']) || $_FILES['csv_file']['error'] !== UPLOAD_ERR_OK) {
    import_fail('Please choose a CSV file to upload.');
}

$originalName = (string) $_FILES['csv_file']['name'];
if (strtolower((string) pathinfo($originalName, PATHINFO_EXTENSION)) !== 'csv') {
    import_fail('That doesn\'t look like a .csv file. If it\'s an Excel file, use File → Save As → CSV first, then upload the .csv.');
}

$handle = fopen($_FILES['csv_file']['tmp_name'], 'r');
if ($handle === false) {
    import_fail('Could not read the uploaded file.');
}

$headerRow = fgetcsv($handle);
if ($headerRow === false) {
    fclose($handle);
    import_fail('The file appears to be empty.');
}

// Normalize headers so "Full Name", "full-name", " full_name " all match.
$normalize = static function (string $s): string {
    return strtolower(trim((string) preg_replace('/[\s\-]+/', '_', $s)));
};

$headerMap = []; // normalized header => column index
foreach ($headerRow as $i => $col) {
    $headerMap[$normalize((string) $col)] = $i;
}

// A few common aliases per column, so slightly different spreadsheet
// headers still match instead of forcing an exact name.
$columnAliases = [
    'full_name' => ['full_name', 'name', 'fullname'],
    'mobile_number' => ['mobile_number', 'mobile', 'mobile_no', 'phone', 'phone_number', 'contact_number', 'cellphone', 'cp_number'],
    'barangay' => ['barangay'],
    'age' => ['age'],
    'sex' => ['sex', 'gender'],
    'category' => ['category', 'classification', 'isy_osy'],
    'employment_status' => ['employment_status', 'employment'],
    'skills' => ['skills'],
    'interests' => ['interests'],
];

$resolvedIndex = [];
foreach ($columnAliases as $field => $aliases) {
    foreach ($aliases as $alias) {
        if (isset($headerMap[$alias])) {
            $resolvedIndex[$field] = $headerMap[$alias];
            break;
        }
    }
}

if (!isset($resolvedIndex['full_name'], $resolvedIndex['age'], $resolvedIndex['sex'], $resolvedIndex['category'])) {
    fclose($handle);
    import_fail('The file is missing required columns. It must include at least: full_name, age, sex, category. Download the template for the exact format.');
}

$accessToken = $_SESSION['user']['access_token'] ?? '';
$actorName = $_SESSION['user']['name'] ?? 'A staff member';
$actorId = $_SESSION['user']['id'] ?? null;

$imported = 0;
$skipped = [];
$rowNum = 1; // the header row counts as row 1

while (($row = fgetcsv($handle)) !== false) {
    $rowNum++;

    // Quietly ignore fully blank rows -- common at the end of exported sheets.
    if (count(array_filter($row, static fn($v) => trim((string) $v) !== '')) === 0) {
        continue;
    }

    $get = static function (string $field) use ($row, $resolvedIndex): string {
        return isset($resolvedIndex[$field]) ? trim((string) ($row[$resolvedIndex[$field]] ?? '')) : '';
    };

    $fullName = format_full_name($get('full_name'));
    $mobileNumber = $get('mobile_number');
    $barangay = $get('barangay');
    $ageRaw = $get('age');
    $age = (int) $ageRaw;
    $sexRaw = $get('sex');
    $sex = ucfirst(strtolower($sexRaw));
    $categoryRaw = $get('category');
    $category = strtoupper($categoryRaw);
    $employmentRaw = $get('employment_status') !== '' ? $get('employment_status') : 'unemployed';
    $employmentStatus = ucfirst(strtolower($employmentRaw));
    $skills = $get('skills');
    $interests = $get('interests');

    // These mirror youth_records' own CHECK constraints -- this is the
    // "only rows that match the table" filter. Anything that fails one
    // of these never reaches supabase_insert().
    $reason = null;
    if ($fullName === '') {
        $reason = 'missing full name';
    } elseif ($mobileNumber !== '' && !preg_match('/^09\d{9}$/', $mobileNumber)) {
        $reason = 'mobile number must be 11 digits starting with 09 (got "' . $mobileNumber . '")';
    } elseif ($ageRaw === '' || $age < 15 || $age > 30) {
        $reason = 'age must be 15-30 (got "' . $ageRaw . '")';
    } elseif (!in_array($sex, ['Male', 'Female'], true)) {
        $reason = 'sex must be Male or Female (got "' . $sexRaw . '")';
    } elseif (!in_array($category, ['ISY', 'OSY'], true)) {
        $reason = 'category must be ISY or OSY (got "' . $categoryRaw . '")';
    } elseif (!in_array($employmentStatus, ['Employed', 'Unemployed'], true)) {
        $reason = 'employment status must be Employed or Unemployed (got "' . $employmentRaw . '")';
    }

    if ($reason !== null) {
        $skipped[] = "Row {$rowNum}" . ($fullName !== '' ? " ({$fullName})" : '') . ": {$reason}";
        continue;
    }

    $result = supabase_insert($accessToken, 'youth_records', [
        'full_name' => $fullName,
        'mobile_number' => $mobileNumber !== '' ? $mobileNumber : null,
        'barangay' => $barangay !== '' ? $barangay : null,
        'age' => $age,
        'sex' => $sex,
        'category' => $category,
        'employment_status' => $employmentStatus,
        'skills' => $skills !== '' ? $skills : null,
        'interests' => $interests !== '' ? $interests : null,
        'created_by' => $actorId,
    ]);

    if ($result['ok']) {
        $imported++;

        // Every imported row with a mobile number gets a login account
        // too, same as the manual Add Youth form. Failure here doesn't
        // undo the import -- it's noted alongside the "skipped" rows so
        // it's still visible, even though the record itself was saved.
        if ($mobileNumber !== '') {
            $authResult = supabase_admin_create_youth_user($mobileNumber, extract_last_name($fullName), $fullName);
            $newRecordId = $result['row']['id'] ?? null;
            if ($authResult['ok'] && $newRecordId) {
                supabase_update($accessToken, 'youth_records', (string) $newRecordId, ['auth_user_id' => $authResult['user_id']]);
            } elseif (!$authResult['ok']) {
                $skipped[] = "Row {$rowNum} ({$fullName}): record saved, but a login account could not be created: " . $authResult['error'];
            }
        }
    } else {
        $skipped[] = "Row {$rowNum} ({$fullName}): " . ($result['error'] ?? 'the database rejected this row');
    }

    // Guard against an accidentally enormous file locking up the request.
    if ($rowNum > 5000) {
        $skipped[] = 'Stopped after 5000 rows -- split larger files into smaller batches.';
        break;
    }
}

fclose($handle);

if ($imported > 0) {
    supabase_insert($accessToken, 'activity_log', [
        'actor_id' => $actorId,
        'actor_name' => $actorName,
        'action' => $actorName . ' imported ' . $imported . ' youth record' . ($imported === 1 ? '' : 's') . ' from a spreadsheet',
        'color' => 'green',
    ]);
}

$_SESSION['flash_success'] = $imported . ' record' . ($imported === 1 ? '' : 's') . ' imported.'
    . (!empty($skipped) ? ' ' . count($skipped) . ' row' . (count($skipped) === 1 ? '' : 's') . ' skipped -- see details below.' : '');

if (!empty($skipped)) {
    $_SESSION['import_skipped'] = $skipped;
}

header('Location: ' . BASE_URL . '/dashboard/youth_records.php');
exit;