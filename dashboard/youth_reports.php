<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/app.php';
require_once __DIR__ . '/../includes/session_guard.php';
require_once __DIR__ . '/../includes/supabase_client.php';
require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/dashboard_layout.php';

// Read-only for both roles -- same spirit as the Head's view-only access
// to Youth Records itself. This page never writes to youth_records.
require_role(['focal_person', 'head']);

// Same fixed list and order as the Add/Edit Barangay dropdown in
// youth_records.php, and the order the paper "Youth Profile Update"
// tally sheet uses -- so every barangay shows even with zero records,
// and rows land in a familiar order for anyone comparing this against
// the paper version.
const LIBONA_BARANGAYS = [
    'Capihan',
    'Crossing',
    'Gango',
    'Kiliog',
    'Kinawe',
    'Laturan',
    'Maambong',
    'Nangka',
    'Palabucan',
    'Poblacion',
    'Pongol',
    'San Jose',
    'Santa Fe',
    'Sil-ipon',
];

/** A fresh, zeroed tally row -- one shared shape used for $overall, every
 * barangay's row, and $grand, so a key added to one is never missing
 * from another. */
function empty_stat_row(): array
{
    return [
        'male' => 0, 'female' => 0, 'isy' => 0, 'osy' => 0,
        'employed' => 0, 'unemployed' => 0, 'total' => 0,
        'osy_male' => 0, 'osy_female' => 0,
        'osy_employed_male' => 0, 'osy_employed_female' => 0,
        'osy_unemployed_male' => 0, 'osy_unemployed_female' => 0,
    ];
}

/** Applies one youth_records row's sex/category/employment_status to a
 * tally row (by reference) -- called once per record against $overall,
 * and again against that record's barangay row, so the two can never
 * drift out of sync with each other. */
function tally_stat_row(array &$row, string $sex, string $category, string $employment): void
{
    $row['total']++;
    if ($sex === 'Male') {
        $row['male']++;
    } elseif ($sex === 'Female') {
        $row['female']++;
    }
    if ($category === 'ISY') {
        $row['isy']++;
    } elseif ($category === 'OSY') {
        $row['osy']++;
    }
    if ($employment === 'Employed') {
        $row['employed']++;
    } else {
        $row['unemployed']++;
    }
    if ($category === 'OSY') {
        if ($sex === 'Male') {
            $row['osy_male']++;
        } elseif ($sex === 'Female') {
            $row['osy_female']++;
        }
        if ($employment === 'Employed') {
            if ($sex === 'Male') {
                $row['osy_employed_male']++;
            } elseif ($sex === 'Female') {
                $row['osy_employed_female']++;
            }
        } else {
            if ($sex === 'Male') {
                $row['osy_unemployed_male']++;
            } elseif ($sex === 'Female') {
                $row['osy_unemployed_female']++;
            }
        }
    }
}

/** Best-effort last name for alphabetical sorting -- same convention
 * youth_records.php's yr_last_name() uses, duplicated here on purpose
 * (see youth_records.css's own top comment on why this page doesn't
 * lean on other pages' code). */
function rpt_last_name(string $fullName): string
{
    $parts = preg_split('/\s+/', trim($fullName));
    if ($parts === false || empty($parts)) {
        return $fullName;
    }
    return (string) end($parts);
}

/**
 * ---- Minimal, dependency-free .docx (Word) writer ----
 * A .docx is just a zip of a handful of small XML parts, and PHP's
 * built-in Zip extension (ext-zip) is enough to build one -- no
 * PHPWord/Composer package needed. These helpers only build the parts
 * Word actually requires to open the file (document.xml + the two rels
 * that point to it -- no styles.xml/theme/docProps). Formatting is
 * applied directly on each run/cell instead of through named styles,
 * which keeps this self-contained.
 */

/** Escapes plain text for safe use inside a Word run's <w:t>. */
function docx_text(string $text): string
{
    return htmlspecialchars($text, ENT_QUOTES | ENT_XML1, 'UTF-8');
}

/** One paragraph of plain text, with optional bold / size (pt) / alignment. */
function docx_p(string $text, array $opts = []): string
{
    $rPr = '';
    if (!empty($opts['bold'])) {
        $rPr .= '<w:b/>';
    }
    if (isset($opts['size'])) {
        $rPr .= '<w:sz w:val="' . ((int) $opts['size'] * 2) . '"/>';
    }
    $rPr = $rPr !== '' ? '<w:rPr>' . $rPr . '</w:rPr>' : '';
    $pPr = isset($opts['align']) ? '<w:pPr><w:jc w:val="' . htmlspecialchars((string) $opts['align'], ENT_QUOTES | ENT_XML1, 'UTF-8') . '"/></w:pPr>' : '';
    return '<w:p>' . $pPr . '<w:r>' . $rPr . '<w:t xml:space="preserve">' . docx_text($text) . '</w:t></w:r></w:p>';
}

/** One table cell (always bordered; header cells get bold text + a light fill). */
function docx_tc(string $text, bool $header = false): string
{
    $shd = $header ? '<w:shd w:val="clear" w:color="auto" w:fill="E7EBF1"/>' : '';
    $tcPr = '<w:tcPr><w:tcBorders>'
        . '<w:top w:val="single" w:sz="4" w:color="AAB2BD"/>'
        . '<w:left w:val="single" w:sz="4" w:color="AAB2BD"/>'
        . '<w:bottom w:val="single" w:sz="4" w:color="AAB2BD"/>'
        . '<w:right w:val="single" w:sz="4" w:color="AAB2BD"/>'
        . '</w:tcBorders>' . $shd . '</w:tcPr>';
    return '<w:tc>' . $tcPr . docx_p($text, $header ? ['bold' => true, 'size' => 8] : ['size' => 8]) . '</w:tc>';
}

/** One table row from a flat list of cell values. */
function docx_tr(array $cells, bool $header = false): string
{
    $xml = '';
    foreach ($cells as $c) {
        $xml .= docx_tc((string) $c, $header);
    }
    return '<w:tr>' . $xml . '</w:tr>';
}

/** A bordered table: header row, data rows, and an optional bold total row. */
function docx_table(array $headerCells, array $rows, ?array $totalCells = null): string
{
    $tblPr = '<w:tblPr>'
        . '<w:tblW w:w="0" w:type="auto"/>'
        . '<w:tblBorders>'
        . '<w:top w:val="single" w:sz="4" w:color="AAB2BD"/>'
        . '<w:left w:val="single" w:sz="4" w:color="AAB2BD"/>'
        . '<w:bottom w:val="single" w:sz="4" w:color="AAB2BD"/>'
        . '<w:right w:val="single" w:sz="4" w:color="AAB2BD"/>'
        . '<w:insideH w:val="single" w:sz="4" w:color="AAB2BD"/>'
        . '<w:insideV w:val="single" w:sz="4" w:color="AAB2BD"/>'
        . '</w:tblBorders>'
        . '<w:tblCellMar>'
        . '<w:top w:w="40" w:type="dxa"/><w:left w:w="80" w:type="dxa"/>'
        . '<w:bottom w:w="40" w:type="dxa"/><w:right w:w="80" w:type="dxa"/>'
        . '</w:tblCellMar>'
        . '</w:tblPr>';
    $xml = '<w:tbl>' . $tblPr . docx_tr($headerCells, true);
    foreach ($rows as $row) {
        $xml .= docx_tr($row, false);
    }
    if ($totalCells !== null) {
        $xml .= docx_tr($totalCells, true);
    }
    $xml .= '</w:tbl>';
    return $xml;
}

/** Page size/margins -- landscape for the wide tables (Monitoring Tool,
 * Full Youth Listing), portrait for everything else. */
function docx_sect_pr(bool $landscape): string
{
    return $landscape
        ? '<w:sectPr><w:pgSz w:w="15840" w:h="12240" w:orient="landscape"/><w:pgMar w:top="720" w:right="720" w:bottom="720" w:left="720" w:header="720" w:footer="720" w:gutter="0"/></w:sectPr>'
        : '<w:sectPr><w:pgSz w:w="12240" w:h="15840"/><w:pgMar w:top="1080" w:right="1080" w:bottom="1080" w:left="1080" w:header="720" w:footer="720" w:gutter="0"/></w:sectPr>';
}

/** Zips up the handful of XML parts a .docx needs and streams the result
 * as a download. Exits the request, same as the CSV path used to. */
function docx_response(string $filename, string $bodyXml, bool $landscape): void
{
    $documentXml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main">'
        . '<w:body>' . $bodyXml . docx_sect_pr($landscape) . '</w:body>'
        . '</w:document>';

    $contentTypes = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
        . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
        . '<Default Extension="xml" ContentType="application/xml"/>'
        . '<Override PartName="/word/document.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml"/>'
        . '</Types>';

    $rootRels = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
        . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="word/document.xml"/>'
        . '</Relationships>';

    $tmpPath = tempnam(sys_get_temp_dir(), 'rpt_docx_');
    $zip = new ZipArchive();
    $zip->open($tmpPath, ZipArchive::OVERWRITE);
    $zip->addFromString('[Content_Types].xml', $contentTypes);
    $zip->addFromString('_rels/.rels', $rootRels);
    $zip->addFromString('word/document.xml', $documentXml);
    $zip->close();

    header('Content-Type: application/vnd.openxmlformats-officedocument.wordprocessingml.document');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('Content-Length: ' . (string) filesize($tmpPath));
    readfile($tmpPath);
    unlink($tmpPath);
    exit;
}

$accessToken = $_SESSION['user']['access_token'] ?? '';
$userName = $_SESSION['user']['full_name'] ?? $_SESSION['user']['name'] ?? 'Staff';

$connectionError = null;

// ---- One lean query for every aggregate number on this page. Keeping
// a single source of truth here means the KPI cards, the per-barangay
// tables, and every chart can never quietly disagree with each other. ----
$recordsResult = supabase_select(
    $accessToken,
    'youth_records',
    'select=barangay,sex,category,employment_status'
);
$records = $recordsResult['rows'];
if (!$recordsResult['ok']) {
    $connectionError = $recordsResult['error'];
}

$overall = empty_stat_row();

$barangayStats = [];
foreach (LIBONA_BARANGAYS as $b) {
    $barangayStats[$b] = empty_stat_row();
}

// Records with a blank barangay, or one that doesn't match the fixed
// list, still count toward the KPI cards and municipality-wide numbers
// (via $overall) but can't be placed in a barangay row -- tallied here
// so the page says so instead of silently dropping them.
$unplaced = 0;

foreach ($records as $r) {
    $barangay = (string) ($r['barangay'] ?? '');
    $sex = (string) ($r['sex'] ?? '');
    $category = (string) ($r['category'] ?? '');
    $employment = (string) ($r['employment_status'] ?? '');

    tally_stat_row($overall, $sex, $category, $employment);

    if (!isset($barangayStats[$barangay])) {
        $unplaced++;
        continue;
    }
    tally_stat_row($barangayStats[$barangay], $sex, $category, $employment);
}

$grand = empty_stat_row();
foreach ($barangayStats as $row) {
    foreach ($grand as $key => $value) {
        $grand[$key] += $row[$key];
    }
}

$activeProgramsResult = supabase_select($accessToken, 'training_programs', 'select=id&status=eq.Active');
$activeProgramsCount = $activeProgramsResult['ok'] ? count($activeProgramsResult['rows']) : 0;
if (!$activeProgramsResult['ok'] && $connectionError === null) {
    $connectionError = $activeProgramsResult['error'];
}

// ---- Report types ----
$reportGroups = [
    'Official SK forms' => [
        'monitoring' => 'Monitoring Tool',
        'osy_profile' => 'OSY Profile Update',
        'osy_names' => 'OSY Names by Barangay',
        'listing' => 'Full Youth Listing',
    ],
];
$reportTypeLabels = [];
foreach ($reportGroups as $group) {
    $reportTypeLabels += $group;
}

$reportType = (string) ($_GET['type'] ?? 'monitoring');
if (!array_key_exists($reportType, $reportTypeLabels)) {
    $reportType = 'monitoring';
}

// "classification" isn't a selectable report on its own anymore, but its
// ISY/OSY colors are still reused by the Monitoring Tool's chart below --
// kept here rather than hardcoding the same two hex codes a second time.
$seriesConfig = [
    'classification' => ['a' => 'isy', 'b' => 'osy', 'labelA' => 'ISY', 'labelB' => 'OSY', 'colorA' => '#0038a8', 'colorB' => '#cf9f00'],
    'osy_profile' => ['a' => 'osy_male', 'b' => 'osy_female', 'labelA' => 'Male', 'labelB' => 'Female', 'colorA' => '#0038a8', 'colorB' => '#c72f6c'],
];

// ---- Name-level reports (Full Youth Listing / OSY Names by Barangay)
// need a barangay picker and the person's actual fields, not just tallies. ----
$needsBarangayFilter = in_array($reportType, ['listing', 'osy_names'], true);
$selectedBarangay = '';
if ($needsBarangayFilter) {
    $selectedBarangay = (string) ($_GET['barangay'] ?? '');
    if (!in_array($selectedBarangay, LIBONA_BARANGAYS, true)) {
        $selectedBarangay = '';
    }
}

$detailRecords = [];
if ($needsBarangayFilter) {
    $detailResult = supabase_select(
        $accessToken,
        'youth_records',
        'select=full_name,sex,age,barangay,religion,civil_status,date_of_birth,father_name,mother_name,siblings,school_last_attended,skills,work_experience,membership_orgs,category'
    );
    $detailRecords = $detailResult['rows'];
    if (!$detailResult['ok'] && $connectionError === null) {
        $connectionError = $detailResult['error'];
    }
    if ($selectedBarangay !== '') {
        $detailRecords = array_values(array_filter($detailRecords, static fn($r) => (string) ($r['barangay'] ?? '') === $selectedBarangay));
    }
    if ($reportType === 'osy_names') {
        $detailRecords = array_values(array_filter($detailRecords, static fn($r) => (string) ($r['category'] ?? '') === 'OSY'));
    }
    // Barangay first (only matters when "All" is selected), then last
    // name -- same alphabetization convention youth_records.php uses.
    usort($detailRecords, static function ($a, $b) {
        $barangayCmp = strcasecmp((string) ($a['barangay'] ?? ''), (string) ($b['barangay'] ?? ''));
        if ($barangayCmp !== 0) {
            return $barangayCmp;
        }
        $lastCmp = strcasecmp(rpt_last_name((string) ($a['full_name'] ?? '')), rpt_last_name((string) ($b['full_name'] ?? '')));
        return $lastCmp !== 0 ? $lastCmp : strcasecmp((string) ($a['full_name'] ?? ''), (string) ($b['full_name'] ?? ''));
    });
}

// Moved up from below the old CSV block -- the Word download right below
// needs the report title and dates, and neither depends on anything
// computed after this point, so hoisting them here is safe.
$reportDate = date('F j, Y');
$generatedAt = date('F j, Y g:i A');

$printTitles = [
    'monitoring' => 'Monitoring Tool (Youth Sector)',
    'osy_profile' => 'Youth Profile Update: Data Collection on Out-of-School Youth',
    'osy_names' => 'Out-of-School Youth' . ($selectedBarangay !== '' ? ' — Barangay ' . $selectedBarangay : ' — All Barangays'),
    'listing' => 'Youth Listing' . ($selectedBarangay !== '' ? ' — Barangay ' . $selectedBarangay : ' — All Barangays'),
];

// ---- Word (.docx) download: bypass dashboard chrome entirely, matching
// whatever the person is currently looking at (same $reportType /
// $selectedBarangay). Built with the docx_* helpers above -- same
// underlying numbers as the on-screen table and KPI cards, just handed
// over as an editable, printable Word document instead of a CSV.
if (isset($_GET['download']) && $_GET['download'] === 'docx') {
    $landscape = in_array($reportType, ['monitoring', 'listing'], true);

    $body = '';
    $body .= docx_p('Republic of the Philippines · Province of Bukidnon · Municipality of Libona', ['size' => 9, 'align' => 'center']);
    $body .= docx_p('Pag-asa Youth Association of the Philippines Incorporated (PYAP – Libona)', ['size' => 9, 'align' => 'center']);
    $body .= docx_p($printTitles[$reportType], ['bold' => true, 'size' => 16, 'align' => 'center']);
    $body .= docx_p('As of ' . $reportDate, ['size' => 9, 'align' => 'center']);
    $body .= docx_p('', []);

    if ($reportType === 'osy_profile') {
        $cfg = $seriesConfig['osy_profile'];
        $header = ['Barangay', $cfg['labelA'], $cfg['labelB'], 'Total'];
        $rows = [];
        foreach ($barangayStats as $barangay => $s) {
            $rows[] = [$barangay, (string) $s[$cfg['a']], (string) $s[$cfg['b']], (string) ($s['osy_male'] + $s['osy_female'])];
        }
        $total = ['TOTAL', (string) $grand[$cfg['a']], (string) $grand[$cfg['b']], (string) ($grand['osy_male'] + $grand['osy_female'])];
        $body .= docx_table($header, $rows, $total);
        $body .= docx_p('', []);
        $body .= docx_p('The information presented herein is based on the profiled data encoded in this system for the fourteen (14) barangays of Libona, covering the period up to ' . $reportDate . '. Notwithstanding, this document reflects an ongoing data collection process.', ['size' => 8]);
    } elseif ($reportType === 'monitoring') {
        $header = ['Barangay', 'Male', 'Female', 'ISY', 'OSY', 'Total', 'OSY Employed (M)', 'OSY Employed (F)', 'OSY Unemployed (M)', 'OSY Unemployed (F)'];
        $rows = [];
        foreach ($barangayStats as $barangay => $s) {
            $rows[] = [
                $barangay, (string) $s['male'], (string) $s['female'], (string) $s['isy'], (string) $s['osy'], (string) $s['total'],
                (string) $s['osy_employed_male'], (string) $s['osy_employed_female'], (string) $s['osy_unemployed_male'], (string) $s['osy_unemployed_female'],
            ];
        }
        $total = [
            'GRAND TOTAL', (string) $grand['male'], (string) $grand['female'], (string) $grand['isy'], (string) $grand['osy'], (string) $grand['total'],
            (string) $grand['osy_employed_male'], (string) $grand['osy_employed_female'], (string) $grand['osy_unemployed_male'], (string) $grand['osy_unemployed_female'],
        ];
        $body .= docx_table($header, $rows, $total);
    } elseif ($reportType === 'osy_names') {
        if (empty($detailRecords)) {
            $body .= docx_p('No out-of-school youth records' . ($selectedBarangay !== '' ? ' for ' . $selectedBarangay : '') . ' yet.', []);
        } else {
            $header = $selectedBarangay === '' ? ['No.', 'Name', 'Age', 'Barangay', 'OSY'] : ['No.', 'Name', 'Age', 'OSY'];
            $rows = [];
            foreach ($detailRecords as $i => $r) {
                $row = [(string) ($i + 1), (string) $r['full_name'], (string) (int) $r['age']];
                if ($selectedBarangay === '') {
                    $row[] = (string) ($r['barangay'] ?? '');
                }
                $row[] = 'Yes';
                $rows[] = $row;
            }
            $body .= docx_table($header, $rows);
            $body .= docx_p('', []);
            $body .= docx_p(count($detailRecords) . ' out-of-school youth' . ($selectedBarangay !== '' ? ' in ' . $selectedBarangay : '') . '.', ['size' => 8]);
        }
    } elseif ($reportType === 'listing') {
        if (empty($detailRecords)) {
            $body .= docx_p('No youth records' . ($selectedBarangay !== '' ? ' for ' . $selectedBarangay : '') . ' yet.', []);
        } else {
            $header = ['No.', 'Name', 'Gender', 'Age'];
            if ($selectedBarangay === '') {
                $header[] = 'Barangay';
            }
            $header = array_merge($header, ['Religion', 'Civil Status', 'Date of Birth', 'Father', 'Mother', 'Siblings', 'School Last Attended', 'Skills', 'Work Experience', 'Membership', 'ISY', 'OSY']);
            $rows = [];
            foreach ($detailRecords as $i => $r) {
                $row = [(string) ($i + 1), (string) $r['full_name'], (string) ($r['sex'] ?? ''), (string) (int) $r['age']];
                if ($selectedBarangay === '') {
                    $row[] = (string) ($r['barangay'] ?? '');
                }
                $row = array_merge($row, [
                    (string) ($r['religion'] ?? ''), (string) ($r['civil_status'] ?? ''), (string) ($r['date_of_birth'] ?? ''),
                    (string) ($r['father_name'] ?? ''), (string) ($r['mother_name'] ?? ''), (string) ($r['siblings'] ?? ''),
                    (string) ($r['school_last_attended'] ?? ''), (string) ($r['skills'] ?? ''), (string) ($r['work_experience'] ?? ''), (string) ($r['membership_orgs'] ?? ''),
                    ($r['category'] ?? '') === 'ISY' ? 'Yes' : '', ($r['category'] ?? '') === 'OSY' ? 'Yes' : '',
                ]);
                $rows[] = $row;
            }
            $body .= docx_table($header, $rows);
            $body .= docx_p('', []);
            $body .= docx_p(count($detailRecords) . ' record' . (count($detailRecords) === 1 ? '' : 's') . ($selectedBarangay !== '' ? ' in ' . $selectedBarangay : ' across all barangays') . '. "Barangay" is the finest location this system tracks; more specific Purok/Zone/Sitio addresses aren\'t captured here.', ['size' => 8]);
        }
    }

    if ($unplaced > 0 && in_array($reportType, ['osy_profile', 'monitoring'], true)) {
        $body .= docx_p('* ' . $unplaced . ' record' . ($unplaced === 1 ? '' : 's') . ' with a missing or unrecognized barangay ' . ($unplaced === 1 ? 'is' : 'are') . ' included in the totals above, but not in the per-barangay table.', ['size' => 8]);
    }

    $body .= docx_p('', []);
    $body .= docx_p('Generated ' . $generatedAt, ['size' => 8, 'align' => 'right']);

    docx_response('youth_report_' . $reportType . '_' . date('Y-m-d') . '.docx', $body, $landscape);
}

function rpt_query_string(array $overrides = []): string
{
    $params = array_merge($_GET, $overrides);
    unset($params['download']);
    $params = array_filter($params, static fn($v) => $v !== '' && $v !== null);
    return '?' . http_build_query($params);
}

dashboard_header('youth_reports', 'Youth Reports', 'Printable summary of encoded youth records, as of ' . $reportDate, ['/assets/css/youth_reports.css']);
?>

<?php if ($connectionError): ?>
  <div class="panel no-print" style="border-color:#f3c6c6; background:#fbe9eb; margin-bottom:1.5rem;">
    <p style="margin:0; font-size:0.85rem; color:#a90f21;"><strong>Showing partial or empty data.</strong> Couldn't reach Supabase: <?= htmlspecialchars($connectionError) ?>.</p>
  </div>
<?php endif; ?>

<!-- ===== KPI CARDS ===== -->
<div class="stat-grid" style="margin-bottom:1.25rem;">
  <div class="stat-card">
    <div class="stat-card-head"><span>Total Youth</span><span class="stat-icon blue"><svg width="18" height="18" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"><circle cx="7" cy="6.5" r="3"/><path d="M2 17c0-3 2.2-5 5-5s5 2 5 5"/><circle cx="14.5" cy="5.5" r="2.2"/><path d="M12.8 8.8c.5-.2 1.1-.3 1.7-.3 2 0 3.8 1.7 3.8 4"/></svg></span></div>
    <p class="stat-value"><?= number_format($overall['total']) ?></p>
    <p class="stat-foot">All registered</p>
  </div>
  <div class="stat-card">
    <div class="stat-card-head"><span>In-School (ISY)</span><span class="stat-icon green"><svg width="18" height="18" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"><path d="M10 3L2 7l8 4 8-4z"/><path d="M5 9v4c0 1.5 2.5 2.5 5 2.5s5-1 5-2.5V9"/></svg></span></div>
    <p class="stat-value"><?= number_format($overall['isy']) ?></p>
    <p class="stat-foot"><?= $overall['total'] > 0 ? round($overall['isy'] / $overall['total'] * 100) : 0 ?>% of total</p>
  </div>
  <div class="stat-card">
    <div class="stat-card-head"><span>Out-of-School (OSY)</span><span class="stat-icon gold"><svg width="18" height="18" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"><circle cx="8" cy="6.5" r="3"/><path d="M3 17c0-3 2.2-5 5-5s5 2 5 5"/></svg></span></div>
    <p class="stat-value"><?= number_format($overall['osy']) ?></p>
    <p class="stat-foot"><?= $overall['total'] > 0 ? round($overall['osy'] / $overall['total'] * 100) : 0 ?>% of total</p>
  </div>
  <div class="stat-card">
    <div class="stat-card-head"><span>Active Programs</span><span class="stat-icon purple"><svg width="18" height="18" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"><rect x="2.5" y="7" width="15" height="9" rx="1.3"/></svg></span></div>
    <p class="stat-value"><?= number_format($activeProgramsCount) ?></p>
    <p class="stat-foot">Currently running</p>
  </div>
</div>

<!-- ===== REPORT PANEL ===== -->
<div class="panel rpt-panel">

  <div class="rpt-head no-print">
    <div>
      <p class="panel-title" style="margin-bottom:0.15rem;">Youth Profile Report</p>
      <p class="panel-sub" style="margin:0;">Choose a report, then print or download it.</p>
    </div>
    <div class="rpt-actions">
      <button type="button" class="yr-btn yr-btn-outline" onclick="window.print()">🖶 Print</button>
      <a class="yr-btn yr-btn-outline" href="<?= htmlspecialchars(rpt_query_string(['download' => 'docx'])) ?>">⭳ Download Word</a>
    </div>
  </div>

  <div class="rpt-tabs no-print">
    <?php foreach ($reportGroups as $groupLabel => $types): ?>
      <div class="rpt-tab-group">
        <span class="rpt-tab-group-label"><?= htmlspecialchars($groupLabel) ?></span>
        <div class="rpt-tab-row">
          <?php foreach ($types as $key => $label): ?>
            <a class="yr-btn <?= $reportType === $key ? 'yr-btn-primary' : 'yr-btn-outline' ?>" href="<?= htmlspecialchars(rpt_query_string(['type' => $key, 'barangay' => null])) ?>"><?= htmlspecialchars($label) ?></a>
          <?php endforeach; ?>
        </div>
      </div>
    <?php endforeach; ?>
  </div>

  <?php if ($needsBarangayFilter): ?>
    <form method="get" class="rpt-barangay-filter no-print">
      <input type="hidden" name="type" value="<?= htmlspecialchars($reportType) ?>">
      <label for="rpt-barangay-select">Barangay</label>
      <select name="barangay" id="rpt-barangay-select" onchange="this.form.submit()">
        <option value="">All barangays</option>
        <?php foreach (LIBONA_BARANGAYS as $b): ?>
          <option value="<?= htmlspecialchars($b) ?>" <?= $selectedBarangay === $b ? 'selected' : '' ?>><?= htmlspecialchars($b) ?></option>
        <?php endforeach; ?>
      </select>
      <noscript><button type="submit" class="yr-btn yr-btn-outline">Go</button></noscript>
    </form>
  <?php endif; ?>

  <!-- Print-only heading -- the tabs above say the same thing but are
       hidden on paper (there's nothing to click on a printed page), so
       this spells out which report it is instead. -->
  <div class="rpt-print-heading">
    <p class="rpt-eyebrow">Republic of the Philippines &middot; Province of Bukidnon &middot; Municipality of Libona</p>
    <p class="rpt-org">Pag-asa Youth Association of the Philippines Incorporated (PYAP &ndash; Libona)</p>
    <h1><?= htmlspecialchars($printTitles[$reportType]) ?></h1>
    <p class="rpt-sub">As of <?= htmlspecialchars($reportDate) ?></p>
  </div>

  <?php if ($reportType === 'osy_profile'): ?>
    <?php
      $cfg = $seriesConfig['osy_profile'];
      $chartGrandTotal = $grand['osy_male'] + $grand['osy_female'];
    ?>

    <div class="rpt-chart-row">
      <div class="rpt-chart-card rpt-chart-card-wide">
        <p class="panel-title" style="margin:0 0 0.15rem;">Per-barangay breakdown</p>
        <p class="panel-sub" style="margin:0 0 0.5rem;"><?= htmlspecialchars($cfg['labelA']) ?> vs <?= htmlspecialchars($cfg['labelB']) ?>, all 14 barangays</p>
        <div class="rpt-chart-wrap"><canvas id="rpt-chart-bar"></canvas></div>
      </div>
      <div class="rpt-chart-card">
        <p class="panel-title" style="margin:0 0 0.15rem;">Municipality-wide share</p>
        <p class="panel-sub" style="margin:0 0 0.5rem;"><?= number_format($chartGrandTotal) ?> out-of-school youth</p>
        <div class="rpt-chart-wrap"><canvas id="rpt-chart-donut"></canvas></div>
      </div>
    </div>

    <table class="rpt-table">
      <thead>
        <tr>
          <th>Barangay</th>
          <th><?= htmlspecialchars($cfg['labelA']) ?></th>
          <th><?= htmlspecialchars($cfg['labelB']) ?></th>
          <th>Total</th>
        </tr>
      </thead>
      <tbody>
        <?php foreach ($barangayStats as $barangay => $s): ?>
          <tr>
            <td class="rpt-barangay"><?= htmlspecialchars($barangay) ?></td>
            <td><?= number_format($s[$cfg['a']]) ?></td>
            <td><?= number_format($s[$cfg['b']]) ?></td>
            <td><?= number_format($s['osy_male'] + $s['osy_female']) ?></td>
          </tr>
        <?php endforeach; ?>
        <tr class="rpt-total-row">
          <td>TOTAL</td>
          <td><?= number_format($grand[$cfg['a']]) ?></td>
          <td><?= number_format($grand[$cfg['b']]) ?></td>
          <td><?= number_format($chartGrandTotal) ?></td>
        </tr>
      </tbody>
    </table>

    <p class="rpt-note">The information presented herein is based on the profiled data encoded in this system for the fourteen (14) barangays of Libona, covering the period up to <?= htmlspecialchars($reportDate) ?>. Notwithstanding, this document reflects an ongoing data collection process.</p>

  <?php elseif ($reportType === 'monitoring'): ?>

    <div class="rpt-chart-row rpt-chart-row-single">
      <div class="rpt-chart-card">
        <p class="panel-title" style="margin:0 0 0.15rem;">ISY vs OSY per barangay</p>
        <p class="panel-sub" style="margin:0 0 0.5rem;">Feeds the Total No. of ISY/OSY column below</p>
        <div class="rpt-chart-wrap"><canvas id="rpt-chart-bar"></canvas></div>
      </div>
    </div>

    <div class="rpt-table-scroll">
      <table class="rpt-table rpt-table-wide">
        <thead>
          <tr>
            <th rowspan="2">Barangay</th>
            <th colspan="2">No. of Members</th>
            <th colspan="2">Classification</th>
            <th rowspan="2">Total</th>
            <th colspan="2">OSY &mdash; Employed</th>
            <th colspan="2">OSY &mdash; Unemployed</th>
          </tr>
          <tr>
            <th>Male</th><th>Female</th>
            <th>ISY</th><th>OSY</th>
            <th>Male</th><th>Female</th>
            <th>Male</th><th>Female</th>
          </tr>
        </thead>
        <tbody>
          <?php foreach ($barangayStats as $barangay => $s): ?>
            <tr>
              <td class="rpt-barangay"><?= htmlspecialchars($barangay) ?></td>
              <td><?= number_format($s['male']) ?></td>
              <td><?= number_format($s['female']) ?></td>
              <td><?= number_format($s['isy']) ?></td>
              <td><?= number_format($s['osy']) ?></td>
              <td><?= number_format($s['total']) ?></td>
              <td><?= number_format($s['osy_employed_male']) ?></td>
              <td><?= number_format($s['osy_employed_female']) ?></td>
              <td><?= number_format($s['osy_unemployed_male']) ?></td>
              <td><?= number_format($s['osy_unemployed_female']) ?></td>
            </tr>
          <?php endforeach; ?>
          <tr class="rpt-total-row">
            <td>GRAND TOTAL</td>
            <td><?= number_format($grand['male']) ?></td>
            <td><?= number_format($grand['female']) ?></td>
            <td><?= number_format($grand['isy']) ?></td>
            <td><?= number_format($grand['osy']) ?></td>
            <td><?= number_format($grand['total']) ?></td>
            <td><?= number_format($grand['osy_employed_male']) ?></td>
            <td><?= number_format($grand['osy_employed_female']) ?></td>
            <td><?= number_format($grand['osy_unemployed_male']) ?></td>
            <td><?= number_format($grand['osy_unemployed_female']) ?></td>
          </tr>
        </tbody>
      </table>
    </div>

  <?php elseif ($reportType === 'osy_names'): ?>

    <?php if (empty($detailRecords)): ?>
      <div class="empty-state"><p>No out-of-school youth records<?= $selectedBarangay !== '' ? ' for ' . htmlspecialchars($selectedBarangay) : '' ?> yet.</p></div>
    <?php else: ?>
      <table class="rpt-table">
        <thead>
          <tr>
            <th>No.</th>
            <th>Name</th>
            <th>Age</th>
            <?php if ($selectedBarangay === ''): ?><th>Barangay</th><?php endif; ?>
            <th>OSY</th>
          </tr>
        </thead>
        <tbody>
          <?php foreach ($detailRecords as $i => $r): ?>
            <tr>
              <td><?= $i + 1 ?></td>
              <td class="rpt-barangay"><?= htmlspecialchars($r['full_name']) ?></td>
              <td><?= (int) $r['age'] ?></td>
              <?php if ($selectedBarangay === ''): ?><td><?= htmlspecialchars($r['barangay'] ?? '—') ?></td><?php endif; ?>
              <td>&#10003;</td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
      <p class="rpt-note">
        <?= count($detailRecords) ?> out-of-school youth<?= $selectedBarangay !== '' ? ' in ' . htmlspecialchars($selectedBarangay) : '' ?>.
        The paper version of this list also has a Purok column; this system currently only tracks Barangay (not a separate Purok/Zone field), so it's left out here.
      </p>
    <?php endif; ?>

  <?php elseif ($reportType === 'listing'): ?>

    <?php if (empty($detailRecords)): ?>
      <div class="empty-state"><p>No youth records<?= $selectedBarangay !== '' ? ' for ' . htmlspecialchars($selectedBarangay) : '' ?> yet.</p></div>
    <?php else: ?>
      <div class="rpt-table-scroll">
        <table class="rpt-table rpt-table-wide">
          <thead>
            <tr>
              <th>No.</th><th>Name</th><th>Gender</th><th>Age</th>
              <?php if ($selectedBarangay === ''): ?><th>Barangay</th><?php endif; ?>
              <th>Religion</th><th>Civil Status</th><th>Date of Birth</th>
              <th>Father</th><th>Mother</th><th>Siblings</th>
              <th>School Last Attended</th><th>Skills</th><th>Work Experience</th>
              <th>Membership in Orgs/Clubs</th><th>ISY</th><th>OSY</th>
            </tr>
          </thead>
          <tbody>
            <?php foreach ($detailRecords as $i => $r): ?>
              <tr>
                <td><?= $i + 1 ?></td>
                <td class="rpt-barangay"><?= htmlspecialchars($r['full_name']) ?></td>
                <td><?= htmlspecialchars(($r['sex'] ?? '') !== '' ? $r['sex'] : '—') ?></td>
                <td><?= (int) $r['age'] ?></td>
                <?php if ($selectedBarangay === ''): ?><td><?= htmlspecialchars($r['barangay'] ?? '—') ?></td><?php endif; ?>
                <td><?= htmlspecialchars(($r['religion'] ?? '') !== '' ? $r['religion'] : '—') ?></td>
                <td><?= htmlspecialchars(($r['civil_status'] ?? '') !== '' ? $r['civil_status'] : '—') ?></td>
                <td><?= htmlspecialchars(!empty($r['date_of_birth']) ? date('M j, Y', (int) strtotime((string) $r['date_of_birth'])) : '—') ?></td>
                <td><?= htmlspecialchars(($r['father_name'] ?? '') !== '' ? $r['father_name'] : '—') ?></td>
                <td><?= htmlspecialchars(($r['mother_name'] ?? '') !== '' ? $r['mother_name'] : '—') ?></td>
                <td><?= htmlspecialchars(($r['siblings'] ?? '') !== '' ? $r['siblings'] : '—') ?></td>
                <td><?= htmlspecialchars(($r['school_last_attended'] ?? '') !== '' ? $r['school_last_attended'] : '—') ?></td>
                <td><?= htmlspecialchars(($r['skills'] ?? '') !== '' ? $r['skills'] : '—') ?></td>
                <td><?= htmlspecialchars(($r['work_experience'] ?? '') !== '' ? $r['work_experience'] : '—') ?></td>
                <td><?= htmlspecialchars(($r['membership_orgs'] ?? '') !== '' ? $r['membership_orgs'] : '—') ?></td>
                <td><?= ($r['category'] ?? '') === 'ISY' ? '✓' : '' ?></td>
                <td><?= ($r['category'] ?? '') === 'OSY' ? '✓' : '' ?></td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
      <p class="rpt-note">
        <?= count($detailRecords) ?> record<?= count($detailRecords) === 1 ? '' : 's' ?><?= $selectedBarangay !== '' ? ' in ' . htmlspecialchars($selectedBarangay) : ' across all barangays' ?>.
        "Barangay" is the finest location this system tracks; the paper ledger's more specific Purok/Zone/Sitio addresses (e.g. "Zone 3", "Tigbao") aren't captured here.
        This table is wide &mdash; choosing Landscape in the print dialog will fit it better on paper.
      </p>
    <?php endif; ?>

  <?php endif; ?>

  <?php if ($unplaced > 0 && in_array($reportType, ['osy_profile', 'monitoring'], true)): ?>
    <p class="rpt-note">* <?= $unplaced ?> record<?= $unplaced === 1 ? '' : 's' ?> with a missing or unrecognized barangay <?= $unplaced === 1 ? 'is' : 'are' ?> included in the KPI cards and municipality-wide chart above, but not in the per-barangay table.</p>
  <?php endif; ?>

  <div class="rpt-footer">
    <p class="rpt-sign-hint no-print">✏️ These names are editable &mdash; click a field to fill it in before printing.</p>
    <div class="rpt-sign-grid">
      <div class="rpt-sign">
        <p class="rpt-sign-caption">Prepared by:</p>
        <div class="rpt-sign-line"></div>
        <input type="text" class="rpt-sign-input" value="<?= htmlspecialchars($userName) ?>" placeholder="Full name">
        <p class="rpt-sign-role">Youth Focal Person</p>
      </div>
      <div class="rpt-sign">
        <p class="rpt-sign-caption">Noted by:</p>
        <div class="rpt-sign-line"></div>
        <input type="text" class="rpt-sign-input" value="" placeholder="Full name">
        <p class="rpt-sign-role">MSWDO</p>
      </div>
      <div class="rpt-sign">
        <p class="rpt-sign-caption">Approved by:</p>
        <div class="rpt-sign-line"></div>
        <input type="text" class="rpt-sign-input" value="" placeholder="Full name">
        <p class="rpt-sign-role">Municipal Mayor</p>
      </div>
    </div>
    <p class="rpt-generated">Generated <?= htmlspecialchars($generatedAt) ?></p>
  </div>

</div>

<script src="/dashboard/vendor/chart.umd.min.js"></script>
<script>
(function () {
  if (typeof window.Chart === 'undefined') { return; }
  Chart.defaults.font.family = "'Public Sans', sans-serif";
  Chart.defaults.color = '#5b6472';

  <?php if ($reportType === 'osy_profile'): ?>
    <?php $cfg = $seriesConfig['osy_profile']; ?>
    var barCtx = document.getElementById('rpt-chart-bar');
    var donutCtx = document.getElementById('rpt-chart-donut');
    var labels = <?= json_encode(array_keys($barangayStats)) ?>;
    var dataA = <?= json_encode(array_values(array_column($barangayStats, $cfg['a']))) ?>;
    var dataB = <?= json_encode(array_values(array_column($barangayStats, $cfg['b']))) ?>;
    var colorA = <?= json_encode($cfg['colorA']) ?>;
    var colorB = <?= json_encode($cfg['colorB']) ?>;
    var labelA = <?= json_encode($cfg['labelA']) ?>;
    var labelB = <?= json_encode($cfg['labelB']) ?>;
    var totalA = <?= (int) $grand[$cfg['a']] ?>;
    var totalB = <?= (int) $grand[$cfg['b']] ?>;

    if (barCtx) {
      new Chart(barCtx, {
        type: 'bar',
        data: {
          labels: labels,
          datasets: [
            { label: labelA, data: dataA, backgroundColor: colorA, borderRadius: 4, maxBarThickness: 22 },
            { label: labelB, data: dataB, backgroundColor: colorB, borderRadius: 4, maxBarThickness: 22 },
          ],
        },
        options: {
          maintainAspectRatio: false,
          animation: { duration: 700, easing: 'easeOutQuart' },
          plugins: {
            legend: { position: 'top', align: 'end', labels: { boxWidth: 10, font: { size: 11 }, padding: 12 } },
            tooltip: { padding: 10, cornerRadius: 8, titleFont: { size: 12, weight: 'bold' }, bodyFont: { size: 12 } },
          },
          scales: {
            y: { beginAtZero: true, grid: { color: '#eef1f5', drawBorder: false }, ticks: { precision: 0, font: { size: 10.5 } } },
            x: { grid: { display: false, drawBorder: false }, ticks: { font: { size: 10 } } },
          },
        },
      });
    }

    if (donutCtx) {
      new Chart(donutCtx, {
        type: 'doughnut',
        data: {
          labels: [labelA, labelB],
          datasets: [{ data: [totalA, totalB], backgroundColor: [colorA, colorB], borderColor: '#ffffff', borderWidth: 2 }],
        },
        options: {
          maintainAspectRatio: false,
          animation: { duration: 700, easing: 'easeOutQuart' },
          plugins: {
            legend: { position: 'bottom', labels: { boxWidth: 10, font: { size: 11 }, padding: 10 } },
            tooltip: {
              padding: 10, cornerRadius: 8, titleFont: { size: 12, weight: 'bold' }, bodyFont: { size: 12 },
              callbacks: {
                label: function (ctx) {
                  var total = ctx.dataset.data.reduce(function (a, b) { return a + b; }, 0);
                  var pct = total > 0 ? Math.round((ctx.parsed / total) * 100) : 0;
                  return ctx.label + ': ' + ctx.parsed + ' (' + pct + '%)';
                },
              },
            },
          },
        },
      });
    }
  <?php elseif ($reportType === 'monitoring'): ?>
    <?php $cfg = $seriesConfig['classification']; ?>
    var barCtx = document.getElementById('rpt-chart-bar');
    if (barCtx) {
      new Chart(barCtx, {
        type: 'bar',
        data: {
          labels: <?= json_encode(array_keys($barangayStats)) ?>,
          datasets: [
            { label: 'ISY', data: <?= json_encode(array_values(array_column($barangayStats, 'isy'))) ?>, backgroundColor: <?= json_encode($cfg['colorA']) ?>, borderRadius: 4, maxBarThickness: 22 },
            { label: 'OSY', data: <?= json_encode(array_values(array_column($barangayStats, 'osy'))) ?>, backgroundColor: <?= json_encode($cfg['colorB']) ?>, borderRadius: 4, maxBarThickness: 22 },
          ],
        },
        options: {
          maintainAspectRatio: false,
          animation: { duration: 700, easing: 'easeOutQuart' },
          plugins: {
            legend: { position: 'top', align: 'end', labels: { boxWidth: 10, font: { size: 11 }, padding: 12 } },
            tooltip: { padding: 10, cornerRadius: 8, titleFont: { size: 12, weight: 'bold' }, bodyFont: { size: 12 } },
          },
          scales: {
            y: { beginAtZero: true, grid: { color: '#eef1f5', drawBorder: false }, ticks: { precision: 0, font: { size: 10.5 } } },
            x: { grid: { display: false, drawBorder: false }, ticks: { font: { size: 10 } } },
          },
        },
      });
    }
  <?php endif; ?>
})();
</script>

<?php dashboard_footer(); ?>
</body>
</html>