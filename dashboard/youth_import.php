<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/app.php';
require_once __DIR__ . '/../includes/session_guard.php';
require_once __DIR__ . '/../includes/supabase_client.php';
require_once __DIR__ . '/../includes/youth_duplicates.php';

// Importing is Focal Person work, same as add/edit/delete -- see
// sql/youth_records_focal_only_policy.sql. This check is defense in
// depth; Postgres RLS is the real boundary (a Head's access token
// would have every insert rejected regardless of this check).
require_role(['focal_person']);

// Big files make a Supabase call per row; don't let PHP's default 30s limit cut the import off halfway.
@set_time_limit(0);

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: ' . BASE_URL . '/dashboard/youth_records.php');
    exit;
}

/*
 * This importer follows the paper "PYAP Member Consolidated Data" sheet:
 *   No. | Name | Gender | Age | Address | Religion | Civil Status |
 *   Date of Birth | Father | Mother | Siblings | School Last Attended |
 *   Skills | Work Experience | Membership in Orgs & Clubs | ISY | OSY
 * plus three optional extras the paper sheet doesn't have:
 *   Barangay | Mobile Number | Employment Status
 *
 * DEFAULTS: if neither ISY nor OSY is ticked (and there is no Category
 * column value), Classification is saved as "Not set". If the Employment
 * Status cell is blank, it is saved as "Not set". Ticking BOTH ISY and
 * OSY is still treated as a mistake and the row is skipped.
 *
 * NOTE: Importing only saves youth records. It does NOT create login
 * accounts (no @youth.mswdo.local emails). Accounts are created
 * individually through the Add Youth form.
 *
 * DUPLICATES: a row that looks like an existing record (or like an
 * earlier row in the same file) is SKIPPED and listed in the "Rows
 * skipped" message. Rules: same name + date of birth, same mobile
 * number, or same name + barangay when there is no date of birth.
 * See includes/youth_duplicates.php.
 */

// Same fixed list/order as youth_reports.php and the Add/Edit form.
const IMPORT_BARANGAYS = [
    'Capihan', 'Crossing', 'Gango', 'Kiliog', 'Kinawe', 'Laturan', 'Maambong',
    'Nangka', 'Palabucan', 'Poblacion', 'Pongol', 'San Jose', 'Santa Fe', 'Sil-ipon',
];

// Maximum number of data rows (not counting the header or blank rows)
// accepted in one import. Larger files must be split into batches.
const IMPORT_MAX_ROWS = 500;

function import_fail(string $message): void
{
    $_SESSION['flash_error'] = $message;
    header('Location: ' . BASE_URL . '/dashboard/youth_records.php?import=1');
    exit;
}

/** Excel on Windows often saves CSV as Windows-1252, not UTF-8. */
function to_utf8(string $s): string
{
    if ($s === '' || mb_check_encoding($s, 'UTF-8')) {
        return $s;
    }
    $o = @mb_convert_encoding($s, 'UTF-8', 'Windows-1252');
    return is_string($o) ? $o : $s;
}

// Same normalization as youth_save.php, so a name typed in lowercase
// (or ALL CAPS) on a spreadsheet ends up stored identically to one
// typed the same way into the Add Youth form.
function format_full_name(string $name): string
{
    $name = trim((string) preg_replace('/\s+/', ' ', $name));
    return $name === '' ? $name : mb_convert_case($name, MB_CASE_TITLE, 'UTF-8');
}

/** The paper sheet writes "Lastname, First M." -- the system stores
 * "First M. Lastname" (its last-name sorting uses the LAST word),
 * so flip it. A name with no comma is assumed to already be in
 * "First Last" order. */
function paper_name_to_full(string $name): string
{
    $name = trim((string) preg_replace('/\s+/', ' ', $name));
    if (strpos($name, ',') !== false) {
        [$last, $rest] = array_map('trim', explode(',', $name, 2));
        $name = ($last !== '' && $rest !== '') ? $rest . ' ' . $last : trim(str_replace(',', ' ', $name));
    }
    return format_full_name($name);
}

/** "N/A", "none", "-" etc. mean "nothing here" on the paper sheet. */
function clean_na(string $v): string
{
    $t = mb_strtolower(trim($v), 'UTF-8');
    return in_array($t, ['n/a', 'na', 'n.a.', 'none', 'nil', '-', '—', '--'], true) ? '' : trim($v);
}

/** True for a tick in an ISY/OSY box: ✓ ✔ √ / x yes 1 true. */
function is_marked(string $v): bool
{
    $t = mb_strtolower(trim($v), 'UTF-8');
    return in_array($t, ['✓', '✔', '√', '/', 'x', 'yes', 'y', '1', 'true', 'check', 'checked'], true);
}

/** Matches a barangay case/punctuation-insensitively ("silipon" = "Sil-ipon"). */
function resolve_barangay(string $raw): ?string
{
    $key = static fn(string $s): string => (string) preg_replace('/[^a-z0-9]/', '', strtolower($s));
    $k = $key($raw);
    if ($k === '') {
        return null;
    }
    foreach (IMPORT_BARANGAYS as $b) {
        if ($key($b) === $k) {
            return $b;
        }
    }
    return null;
}

/** Paper dates are month-first: 1/29/2008, 07-11-2009. Returns Y-m-d,
 * '' for blank, or null if it can't be read as a real date. */
function parse_dob(string $raw): ?string
{
    $raw = trim($raw);
    if ($raw === '') {
        return '';
    }
    if (preg_match('/^(\d{4})-(\d{1,2})-(\d{1,2})$/', $raw, $m)) {
        [$y, $mo, $d] = [(int) $m[1], (int) $m[2], (int) $m[3]];
    } elseif (preg_match('/^(\d{1,2})[\/\-.](\d{1,2})[\/\-.](\d{2,4})$/', $raw, $m)) {
        [$mo, $d, $y] = [(int) $m[1], (int) $m[2], (int) $m[3]];
        if ($y < 100) {
            $y += $y <= 30 ? 2000 : 1900;
        }
        if ($mo > 12 && $d <= 12) { // typed day-first
            [$mo, $d] = [$d, $mo];
        }
    } else {
        return null;
    }
    return checkdate($mo, $d, $y) ? sprintf('%04d-%02d-%02d', $y, $mo, $d) : null;
}

function normalize_civil_status(string $raw): string
{
    $t = strtoupper(trim($raw));
    return match ($t) {
        '' => '',
        'S', 'SINGLE' => 'Single',
        'M', 'MARRIED' => 'Married',
        'W', 'WIDOW', 'WIDOWED', 'WIDOWER' => 'Widowed',
        'SEP', 'SEPARATED' => 'Separated',
        default => ucfirst(strtolower(trim($raw))),
    };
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

// Optional: a barangay picked on the upload form, used for rows whose
// own Barangay cell is blank (the paper sheets are one barangay per page
// and don't repeat it on every row).
$defaultBarangay = resolve_barangay((string) ($_POST['barangay'] ?? ''));

$handle = fopen($_FILES['csv_file']['tmp_name'], 'r');
if ($handle === false) {
    import_fail('Could not read the uploaded file.');
}

$headerRow = fgetcsv($handle, 0, ',', '"', '');
if ($headerRow === false) {
    fclose($handle);
    import_fail('The file appears to be empty.');
}

// Strip the invisible UTF-8 marker Excel's "CSV UTF-8" adds to the first header.
if (isset($headerRow[0])) {
    $headerRow[0] = (string) preg_replace('/^\xEF\xBB\xBF/', '', (string) $headerRow[0]);
}

// Normalize headers so "Full Name", "Civil Status", "Membership in Orgs & Clubs"
// all reduce to plain snake_case: full_name, civil_status, membership_in_orgs_clubs.
$normalize = static function (string $s): string {
    return trim(strtolower((string) preg_replace('/[^a-z0-9]+/i', '_', to_utf8($s))), '_');
};

$headerMap = []; // normalized header => column index
foreach ($headerRow as $i => $col) {
    $headerMap[$normalize((string) $col)] = $i;
}

// Aliases per field: the paper sheet's own headings first, then the older
// template names, so both kinds of file keep working.
$columnAliases = [
    'full_name' => ['name', 'full_name', 'fullname'],
    'sex' => ['gender', 'sex'],
    'age' => ['age'],
    'barangay' => ['barangay', 'brgy'],
    'address' => ['address', 'purok', 'zone', 'purok_zone', 'purok_zone_street'],
    'religion' => ['religion'],
    'civil_status' => ['civil_status', 'civil'],
    'date_of_birth' => ['date_of_birth', 'dob', 'birthdate', 'birth_date', 'birthday'],
    'father_name' => ['father', 'father_name', 'fathers_name'],
    'mother_name' => ['mother', 'mother_name', 'mothers_name'],
    'siblings' => ['siblings'],
    'school_last_attended' => ['school_last_attended', 'school', 'last_school'],
    'skills' => ['skills', 'skillls'], // the printed sheet really spells it "SKILLLS"
    'work_experience' => ['work_experience', 'work', 'experience'],
    'membership_orgs' => ['membership_in_orgs_clubs', 'membership_in_orgs_and_clubs', 'membership_orgs', 'membership', 'orgs'],
    'isy' => ['isy'],
    'osy' => ['osy'],
    'category' => ['category', 'classification', 'isy_osy'],
    'employment_status' => ['employment_status', 'employment'],
    'mobile_number' => ['mobile_number', 'mobile', 'mobile_no', 'phone', 'phone_number', 'contact_number', 'cellphone', 'cp_number'],
    'interests' => ['interests'],
];
// Not imported: the "No." column (the system numbers records itself).

$resolvedIndex = [];
foreach ($columnAliases as $field => $aliases) {
    foreach ($aliases as $alias) {
        if (isset($headerMap[$alias])) {
            $resolvedIndex[$field] = $headerMap[$alias];
            break;
        }
    }
}

// ISY / OSY / Category columns are no longer required: with none of them
// (or with both boxes left empty) Classification is saved as "Not set".
$hasAgeSource = isset($resolvedIndex['age']) || isset($resolvedIndex['date_of_birth']);
if (!isset($resolvedIndex['full_name'], $resolvedIndex['sex']) || !$hasAgeSource) {
    fclose($handle);
    import_fail('The file is missing required columns. It must include: Name, Gender, and Age (or Date of Birth). Download the template for the exact format.');
}

$accessToken = $_SESSION['user']['access_token'] ?? '';
$actorName = $_SESSION['user']['name'] ?? 'A staff member';
$actorId = $_SESSION['user']['id'] ?? null;

// ---- Duplicate detection setup ----
// Load every existing record once and index it. Each row that gets imported
// is added to the same index, so a duplicate WITHIN the file is caught too.
// An import is bulk and hard to undo, so unlike the single Add/Edit form this
// does NOT skip the check on failure: it retries once, and if the existing
// records still can't be loaded, the import stops before saving anything.
$dupFetch = youth_dup_fetch_all($accessToken);
if (!$dupFetch['ok']) {
    sleep(1);
    $dupFetch = youth_dup_fetch_all($accessToken);   // one retry
}
if (!$dupFetch['ok']) {
    fclose($handle);
    import_fail('The import was stopped before saving anything because existing records could not be loaded to check for duplicates (' . $dupFetch['error'] . '). Please try again.');
}
$dupIndex = youth_dup_build_index($dupFetch['rows']);
$dupCheckNote = '';

$imported = 0;
$dataRows = 0; // non-blank data rows seen so far, checked against IMPORT_MAX_ROWS
$skipped = [];
$duplicateSkipped = 0; // rows left out of the import because they duplicate an existing record or an earlier row
$rowNum = 1; // the header row counts as row 1
$consecutiveFailures = 0; // database rejections in a row -- used to stop a doomed import early
$today = new DateTime('today');

while (($row = fgetcsv($handle, 0, ',', '"', '')) !== false) {
    $rowNum++;

    // Quietly ignore fully blank rows -- common at the end of exported sheets.
    if (count(array_filter($row, static fn($v) => trim((string) $v) !== '')) === 0) {
        continue;
    }

    // Row limit: stop before touching row 501 so nothing past the cap is half-processed.
    $dataRows++;
    if ($dataRows > IMPORT_MAX_ROWS) {
        $skipped[] = 'Import stopped at row ' . $rowNum . ' because a single import is limited to '
            . IMPORT_MAX_ROWS . ' records. Rows from row ' . $rowNum . ' onward were NOT imported -- '
            . 'put them in a new file and import it separately.';
        break;
    }

    $get = static function (string $field) use ($row, $resolvedIndex): string {
        return isset($resolvedIndex[$field]) ? trim(to_utf8((string) ($row[$resolvedIndex[$field]] ?? ''))) : '';
    };

    $fullName = paper_name_to_full($get('full_name'));
    $mobileNumber = $get('mobile_number');

    $barangayRaw = $get('barangay');
    $barangay = $barangayRaw !== '' ? resolve_barangay($barangayRaw) : $defaultBarangay;

    $sexRaw = $get('sex');
    $sexKey = strtoupper($sexRaw);
    $sex = in_array($sexKey, ['M', 'MALE'], true) ? 'Male' : (in_array($sexKey, ['F', 'FEMALE'], true) ? 'Female' : ucfirst(strtolower($sexRaw)));

    $dobRaw = $get('date_of_birth');
    $dob = parse_dob($dobRaw);

    $ageRaw = $get('age');
    $age = (int) $ageRaw;
    if ($ageRaw === '' && $dob !== null && $dob !== '') {
        $born = DateTime::createFromFormat('Y-m-d', $dob);
        if ($born !== false) {
            $age = (int) $born->diff($today)->y;
            $ageRaw = (string) $age;
        }
    }

    // Classification: an explicit Category column wins; otherwise read the
    // ISY / OSY tick boxes exactly like the paper sheet. Neither ticked
    // (or no such columns) = "Not set".
    $categoryRaw = $get('category');
    $isyMarked = is_marked($get('isy'));
    $osyMarked = is_marked($get('osy'));
    if ($categoryRaw !== '') {
        $category = strtoupper($categoryRaw);
        if ($category === 'GRADUATED') {
            $category = 'Graduated'; // the Add Youth form allows this value too
        } elseif ($category === 'NOT SET') {
            $category = 'Not set';
        }
    } elseif ($isyMarked && !$osyMarked) {
        $category = 'ISY';
    } elseif ($osyMarked && !$isyMarked) {
        $category = 'OSY';
    } elseif (!$isyMarked && !$osyMarked) {
        $category = 'Not set';
    } else {
        $category = '';   // both ticked: rejected below
    }

    // Employment: a blank cell (or no such column) = "Not set".
    $employmentRaw = $get('employment_status') !== '' ? $get('employment_status') : 'Not set';
    $employmentStatus = ucfirst(strtolower($employmentRaw));

    $address = clean_na($get('address'));
    $religion = clean_na($get('religion'));
    $civilStatus = normalize_civil_status(clean_na($get('civil_status')));
    $father = clean_na($get('father_name'));
    $mother = clean_na($get('mother_name'));
    $siblings = clean_na($get('siblings'));
    $school = clean_na($get('school_last_attended'));
    $skills = clean_na($get('skills'));
    $workExperience = clean_na($get('work_experience'));
    $membership = clean_na($get('membership_orgs'));
    $interests = clean_na($get('interests'));

    // These mirror youth_records' own CHECK constraints -- this is the
    // "only rows that match the table" filter. Anything that fails one
    // of these never reaches supabase_insert().
    $reason = null;
    if ($fullName === '') {
        $reason = 'missing name';
    } elseif ($mobileNumber !== '' && !preg_match('/^09\d{9}$/', $mobileNumber)) {
        $reason = 'mobile number must be 11 digits starting with 09 (got "' . $mobileNumber . '")';
    } elseif ($barangayRaw !== '' && $barangay === null) {
        $reason = 'barangay "' . $barangayRaw . '" is not one of the 14 Libona barangays';
    } elseif ($dob === null) {
        $reason = 'date of birth "' . $dobRaw . '" is not a valid date (use month-day-year, e.g. 03-15-2007)';
    } elseif ($ageRaw === '' || $age < 15 || $age > 30) {
        $reason = 'age must be 15-30 (got "' . $ageRaw . '")';
    } elseif (!in_array($sex, ['Male', 'Female'], true)) {
        $reason = 'gender must be M or F (got "' . $sexRaw . '")';
    } elseif ($categoryRaw === '' && $isyMarked && $osyMarked) {
        $reason = 'both ISY and OSY are ticked -- tick only one (or leave both empty for "Not set")';
    } elseif (!in_array($category, ['ISY', 'OSY', 'Graduated', 'Not set'], true)) {
        $reason = 'category must be ISY, OSY, Graduated or Not set (got "' . $categoryRaw . '")';
    } elseif (!in_array($employmentStatus, ['Employed', 'Unemployed', 'Not set'], true)) {
        $reason = 'employment status must be Employed, Unemployed or Not set (got "' . $employmentRaw . '")';
    }

    if ($reason !== null) {
        $skipped[] = "Row {$rowNum}" . ($fullName !== '' ? " ({$fullName})" : '') . ": {$reason}";
        continue;
    }

    // Duplicate check: skip the row if it looks like an existing record or
    // like a row already imported earlier in this same file.
    $dobForDup = ($dob !== null && $dob !== '') ? $dob : '';
    if ($dupIndex !== null) {
        $dupHits = youth_dup_find($dupIndex, [
            'full_name' => $fullName,
            'date_of_birth' => $dobForDup,
            'mobile_number' => $mobileNumber,
            'barangay' => (string) $barangay,
        ]);
        if (!empty($dupHits)) {
            $duplicateSkipped++;
            $skipped[] = "Row {$rowNum} ({$fullName}): DUPLICATE, not included in the import -- matches " . youth_dup_describe($dupHits);
            continue;
        }
    }

    $result = supabase_insert($accessToken, 'youth_records', [
        'full_name' => $fullName,
        'mobile_number' => $mobileNumber !== '' ? $mobileNumber : null,
        'barangay' => $barangay,
        'address' => $address !== '' ? $address : null,
        'age' => $age,
        'sex' => $sex,
        'category' => $category,
        'employment_status' => $employmentStatus,
        'religion' => $religion !== '' ? $religion : null,
        'civil_status' => $civilStatus !== '' ? $civilStatus : null,
        'date_of_birth' => ($dob !== null && $dob !== '') ? $dob : null,
        'father_name' => $father !== '' ? $father : null,
        'mother_name' => $mother !== '' ? $mother : null,
        'siblings' => $siblings !== '' ? $siblings : null,
        'school_last_attended' => $school !== '' ? $school : null,
        'skills' => $skills !== '' ? $skills : null,
        'work_experience' => $workExperience !== '' ? $workExperience : null,
        'membership_orgs' => $membership !== '' ? $membership : null,
        'interests' => $interests !== '' ? $interests : null,
        'created_by' => $actorId,
    ]);

    if ($result['ok']) {
        $imported++;
        $consecutiveFailures = 0;

        // Remember this row so a later duplicate in the same file is caught.
        if ($dupIndex !== null) {
            youth_dup_add($dupIndex, [
                'id' => (string) ($result['row']['id'] ?? ''),
                'full_name' => $fullName,
                'date_of_birth' => $dobForDup,
                'mobile_number' => $mobileNumber,
                'barangay' => (string) $barangay,
            ]);
        }

        // Imports only save the youth record. No login account is created
        // here; accounts are made individually via the Add Youth form.
    } else {
        $dbError = (string) ($result['error'] ?? 'the database rejected this row');
        $skipped[] = "Row {$rowNum} ({$fullName}): " . $dbError;
        $consecutiveFailures++;

        // An expired login (401) or rate limit (429) will fail every remaining
        // row too -- stop now instead of hammering the server with thousands
        // of doomed requests. 10 rejections in a row stops it for any reason.
        $fatal = preg_match('/401|jwt|expired|unauthori[sz]ed|429|too many|rate limit/i', $dbError) === 1;
        if ($fatal || $consecutiveFailures >= 10) {
            $skipped[] = 'Import stopped at row ' . $rowNum . ($fatal
                ? ' because the login expired or the server is limiting requests. Log out, log back in, and re-import only the rows after this one.'
                : ' because 10 rows in a row were rejected. Fix the cause (see the errors above) and re-import the remaining rows.');
            break;
        }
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
    . (!empty($skipped) ? ' ' . count($skipped) . ' row' . (count($skipped) === 1 ? '' : 's') . ' skipped -- see details below.' : '')
    . ($duplicateSkipped > 0 ? ' Note: ' . $duplicateSkipped . ' duplicate name' . ($duplicateSkipped === 1 ? ' was' : 's were') . ' not included in the import.' : '')
    . $dupCheckNote;

if (!empty($skipped)) {
    $_SESSION['import_skipped'] = $skipped;
}

header('Location: ' . BASE_URL . '/dashboard/youth_records.php');
exit;