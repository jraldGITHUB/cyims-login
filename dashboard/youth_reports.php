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
 * Reads EVERY row of a table, not just the first 1,000 (the most Supabase
 * returns per request). Keyset paging on the primary key: each request is a
 * cheap index scan, so it stays fast and never times out however many
 * records there are.
 *
 * @return array{ok: bool, rows: array, error: ?string}
 */
function rpt_select_all(string $accessToken, string $table, string $columns): array
{
    $rows = [];
    $lastId = null;
    for ($round = 0; $round < 2000; $round++) {
        $query = 'select=id,' . $columns . '&order=id.asc&limit=500';
        if ($lastId !== null) {
            $query .= '&id=gt.' . urlencode($lastId);
        }
        $res = supabase_select($accessToken, $table, $query);
        if (!($res['ok'] ?? false)) {
            // Keep what was read so far, and report the error.
            return ['ok' => false, 'rows' => $rows, 'error' => $res['error'] ?? 'Could not load the records.'];
        }
        $chunk = $res['rows'] ?? [];
        if (empty($chunk)) {
            break;
        }
        $rows = array_merge($rows, $chunk);
        $lastId = (string) end($chunk)['id'];
        if (count($chunk) < 500) {
            break;
        }
    }
    return ['ok' => true, 'rows' => $rows, 'error' => null];
}

/**
 * ---- Download helpers (CSV and Word) ----
 * No Composer packages or PHP extensions needed. CSV is plain text; the
 * "Word" file is an HTML document saved with a .doc extension, which
 * Word (and LibreOffice) open and let you edit. PDF is handled in the
 * browser via the print dialog's "Save as PDF" (see rptDownload() below).
 */

/** Streams rows as a CSV download and ends the request. Includes a UTF-8
 * BOM so Excel reads characters like "—" and "ñ" correctly. */
function csv_response(string $filename, array $rows): void
{
    // Throw away anything already buffered (stray whitespace, layout
    // output) so it can't end up inside the file.
    while (ob_get_level() > 0) {
        ob_end_clean();
    }

    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('Pragma: no-cache');
    header('Expires: 0');

    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");
    foreach ($rows as $row) {
        fputcsv($out, $row, ',', '"', '');
    }
    fclose($out);
    exit;
}

/** Streams a Word-openable .doc download and ends the request. The file is
 * a "web archive" (MIME HTML) so logos can be embedded right inside it;
 * Word and LibreOffice open it and let you edit everything. */
function word_response(string $filename, string $innerHtml, bool $landscape, array $images = []): void
{
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    $page = $landscape
        ? 'size:841.9pt 595.3pt; mso-page-orientation:landscape; margin:36pt;'
        : 'size:595.3pt 841.9pt; margin:54pt;';
    $html = '<html xmlns:o="urn:schemas-microsoft-com:office:office" xmlns:w="urn:schemas-microsoft-com:office:word" xmlns="http://www.w3.org/TR/REC-html40">'
        . '<head><meta charset="UTF-8"><title>Report</title>'
        . '<style>@page Section1 {' . $page . '} div.Section1 {page:Section1;} '
        . 'body{font-family:Calibri,Arial,sans-serif;font-size:10pt;} '
        . 'table.t{border-collapse:collapse;width:100%;} '
        . 'table.t th,table.t td{border:1px solid #1f2937;padding:3pt 5pt;font-size:8pt;text-align:center;} '
        . 'p.c{text-align:center;margin:1pt 0;}</style></head>'
        . '<body><div class="Section1">' . $innerHtml . '</div></body></html>';

    $boundary = '----=_NextPart_' . md5((string) microtime(true));
    $mht = "MIME-Version: 1.0\r\n"
        . 'Content-Type: multipart/related; boundary="' . $boundary . '"; type="text/html"' . "\r\n\r\n"
        . '--' . $boundary . "\r\n"
        . "Content-Type: text/html; charset=\"utf-8\"\r\n"
        . "Content-Transfer-Encoding: base64\r\n"
        . "Content-Location: file:///C:/report/report.htm\r\n\r\n"
        . chunk_split(base64_encode($html)) . "\r\n";
    foreach ($images as $name => $logo) {
        $mht .= '--' . $boundary . "\r\n"
            . "Content-Type: image/jpeg\r\n"
            . "Content-Transfer-Encoding: base64\r\n"
            . 'Content-Location: file:///C:/report/' . $name . ".jpg\r\n\r\n"
            . chunk_split(base64_encode($logo['bytes'])) . "\r\n";
    }
    $mht .= '--' . $boundary . "--\r\n";

    header('Content-Type: application/msword');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('Content-Length: ' . strlen($mht));
    echo $mht;
    exit;
}

/**
 * ---- Dependency-free PDF writer ----
 * Builds a real PDF (tables, wrapped text, repeated header rows, page
 * numbers) with plain PHP -- no Composer, no dompdf. Uses the built-in
 * Helvetica fonts, so characters outside Windows-1252 print as "?".
 */

/** UTF-8 -> Windows-1252 single-byte string (what the PDF fonts expect). */
function pdf_enc(string $s): string
{
    $s = str_replace(["\r", "\n", "\t"], ' ', $s);
    $o = null;
    if (function_exists('mb_convert_encoding')) {
        $o = @mb_convert_encoding($s, 'Windows-1252', 'UTF-8');
    } elseif (function_exists('iconv')) {
        $o = @iconv('UTF-8', 'Windows-1252//TRANSLIT//IGNORE', $s);
    }
    if (!is_string($o)) {
        $o = (string) preg_replace('/[^\x20-\x7E]/', '?', $s);
    }
    return $o;
}

function pdf_esc(string $s): string
{
    return str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], $s);
}

/** Approximate Helvetica text width in points (input already encoded). */
function pdf_text_width(string $s, float $size, bool $bold = false): float
{
    $w = 0.0;
    $n = strlen($s);
    for ($i = 0; $i < $n; $i++) {
        $c = $s[$i];
        if (strpos("iljtfI.,;:'|!()[]- ", $c) !== false) {
            $w += 0.30;
        } elseif (strpos('mwMW@%', $c) !== false) {
            $w += 0.85;
        } elseif (ctype_upper($c)) {
            $w += 0.68;
        } elseif (ctype_digit($c)) {
            $w += 0.556;
        } else {
            $w += 0.52;
        }
    }
    return $w * $size * ($bold ? 1.08 : 1.0);
}

/** Word-wraps encoded text into lines no wider than $maxW. */
function pdf_wrap(string $s, float $maxW, float $size, bool $bold = false): array
{
    $lines = [];
    $cur = '';
    foreach (explode(' ', $s) as $word) {
        if ($word === '') {
            continue;
        }
        while (strlen($word) > 1 && pdf_text_width($word, $size, $bold) > $maxW) {
            $k = 1;
            while ($k < strlen($word) - 1 && pdf_text_width(substr($word, 0, $k + 1), $size, $bold) <= $maxW) {
                $k++;
            }
            if ($cur !== '') {
                $lines[] = $cur;
                $cur = '';
            }
            $lines[] = substr($word, 0, $k);
            $word = substr($word, $k);
        }
        $test = $cur === '' ? $word : $cur . ' ' . $word;
        if ($cur === '' || pdf_text_width($test, $size, $bold) <= $maxW) {
            $cur = $test;
        } else {
            $lines[] = $cur;
            $cur = $word;
        }
    }
    if ($cur !== '' || empty($lines)) {
        $lines[] = $cur;
    }
    return $lines;
}

/** Cleans a posted text value: plain text only, trimmed, length-limited. */
function rpt_clean_text($v, int $max = 200): string
{
    if (!is_string($v)) {
        return '';
    }
    $v = trim(strip_tags($v));
    $v = preg_replace('/\s+/', ' ', $v) ?? '';
    return function_exists('mb_substr') ? mb_substr($v, 0, $max, 'UTF-8') : substr($v, 0, $max);
}

/** Reads a logo the page posted as a "data:image/jpeg;base64,..." string.
 * Returns null if it's missing or isn't a real JPEG. */
function rpt_parse_logo($dataUrl): ?array
{
    $prefix = 'data:image/jpeg;base64,';
    if (!is_string($dataUrl) || strpos($dataUrl, $prefix) !== 0 || strlen($dataUrl) > 900000) {
        return null;
    }
    $bytes = base64_decode(substr($dataUrl, strlen($prefix)), true);
    if ($bytes === false || $bytes === '') {
        return null;
    }
    $info = @getimagesizefromstring($bytes);
    if (!$info || ($info[2] ?? 0) !== IMAGETYPE_JPEG) {
        return null;
    }
    return ['bytes' => $bytes, 'w' => (int) $info[0], 'h' => (int) $info[1], 'channels' => (int) ($info['channels'] ?? 3)];
}

/** Builds and streams a styled PDF (letterhead with logos, blue/orange
 * table like the SK sheets, signature block), then ends the request. */
function pdf_table_response(
    string $filename,
    array $lh,
    array $header,
    array $rows,
    ?array $totalRow,
    ?string $emptyMsg,
    array $notes,
    string $generated,
    bool $landscape,
    array $osyCols,
    array $signNames
): void {
    while (ob_get_level() > 0) {
        ob_end_clean();
    }

    [$pw, $ph] = $landscape ? [841.89, 595.28] : [595.28, 841.89];
    $m = 36.0;
    $avail = $pw - 2 * $m;
    $bottom = $m + 14;

    $pages = [];
    $cur = '';
    $y = $ph - $m;

    $T = static function (float $x, float $yy, string $s, float $size, string $font) use (&$cur): void {
        $cur .= sprintf("BT /%s %.2F Tf %.2F %.2F Td (%s) Tj ET\n", $font, $size, $x, $yy, pdf_esc($s));
    };
    $newPage = static function () use (&$pages, &$cur, &$y, $ph, $m): void {
        $pages[] = $cur;
        $cur = '';
        $y = $ph - $m;
    };

    // ---- Letterhead: logo left, logo right, centered text ----
    $logoBox = 64.0;
    $imgs = [];
    if (!empty($lh['logoL'])) {
        $imgs['ImL'] = $lh['logoL'];
    }
    if (!empty($lh['logoR'])) {
        $imgs['ImR'] = $lh['logoR'];
    }
    $top0 = $y;
    foreach ([['ImL', $m], ['ImR', $pw - $m - $logoBox]] as [$imName, $lx]) {
        if (!isset($imgs[$imName])) {
            continue;
        }
        $lg = $imgs[$imName];
        $sc = min($logoBox / max(1, $lg['w']), $logoBox / max(1, $lg['h']));
        $dw = $lg['w'] * $sc;
        $dh = $lg['h'] * $sc;
        $cur .= sprintf(
            "q %.2F 0 0 %.2F %.2F %.2F cm /%s Do Q\n",
            $dw,
            $dh,
            $lx + ($logoBox - $dw) / 2,
            $top0 - $logoBox + ($logoBox - $dh) / 2,
            $imName
        );
    }

    $textW = $avail - 2 * ($logoBox + 12);
    $cx = $pw / 2;
    $lhLines = [
        [pdf_enc($lh['l1']), 10.0, 'F1', 0.0, false],
        [pdf_enc($lh['l2']), 10.0, 'F3', 0.0, false],
        [pdf_enc($lh['l3']), 10.0, 'F3', 0.0, false],
    ];
    if (($lh['bold'] ?? '') !== '') {
        $lhLines[] = [pdf_enc($lh['bold']), 10.5, 'F2', 1.0, false];
    }
    if (($lh['office'] ?? '') !== '') {
        $lhLines[] = [pdf_enc($lh['office']), 10.0, 'F2', 5.0, false];
    }
    $lhLines[] = [pdf_enc($lh['title']), 14.0, 'F4', 9.0, true];
    $lhLines[] = [pdf_enc($lh['asof']), 8.5, 'F1', 2.0, false];

    $yt = $y;
    foreach ($lhLines as [$txt, $size, $font, $gap, $ul]) {
        $yt -= $gap;
        $isB = $font === 'F2' || $font === 'F4';
        foreach (pdf_wrap($txt, $textW, $size, $isB) as $line) {
            $yt -= $size + 3;
            $lw = pdf_text_width($line, $size, $isB);
            $T($cx - $lw / 2, $yt, $line, $size, $font);
            if ($ul) {
                $cur .= sprintf("0.12 0.16 0.22 RG 0.8 w %.2F %.2F m %.2F %.2F l S\n", $cx - $lw / 2, $yt - 2, $cx + $lw / 2, $yt - 2);
            }
        }
    }
    $y = min($yt, $top0 - $logoBox) - 12;

    // ---- Table (or empty message) ----
    if ($emptyMsg !== null) {
        $y -= 10;
        $T($m, $y, pdf_enc($emptyMsg), 9.0, 'F1');
        $y -= 6;
    } else {
        $cols = count($header);
        $fs = $cols > 10 ? 6.0 : ($cols > 6 ? 7.0 : 8.5);
        $lineH = $fs + 2.2;
        $pad = 3.0;

        $encRow = static fn(array $r): array => array_map(static fn($v) => pdf_enc((string) $v), array_values($r));
        $hdr = $encRow($header);
        $body = array_map($encRow, $rows);
        $tot = $totalRow !== null ? $encRow($totalRow) : null;

        // Column widths: natural width (capped), then scaled to fill the page.
        $nat = [];
        for ($c = 0; $c < $cols; $c++) {
            $mx = pdf_text_width($hdr[$c] ?? '', $fs, true);
            foreach ($body as $r) {
                $mx = max($mx, pdf_text_width($r[$c] ?? '', $fs));
            }
            if ($tot !== null) {
                $mx = max($mx, pdf_text_width($tot[$c] ?? '', $fs, true));
            }
            $nat[$c] = max(18.0, min($mx, 130.0)) + 2 * $pad;
        }
        $sum = array_sum($nat);
        $w = [];
        foreach ($nat as $c => $v) {
            $w[$c] = $v * $avail / $sum;
        }

        // Colors from the paper SK sheets: blue table, orange OSY columns.
        $palette = [
            'head' => [[0.812, 0.890, 0.953], [0.953, 0.710, 0.584]],
            'body' => [[0.863, 0.922, 0.965], [0.976, 0.863, 0.804]],
            'total' => [[0.725, 0.831, 0.918], [0.953, 0.710, 0.584]],
        ];
        $osySet = array_flip($osyCols);

        $measure = static function (array $cells, bool $bold) use ($cols, $w, $pad, $fs, $lineH): array {
            $wrapped = [];
            $maxL = 1;
            for ($c = 0; $c < $cols; $c++) {
                $wrapped[$c] = pdf_wrap($cells[$c] ?? '', max(4.0, $w[$c] - 2 * $pad), $fs, $bold);
                $maxL = max($maxL, count($wrapped[$c]));
            }
            return [$wrapped, $maxL * $lineH + 2 * $pad];
        };
        $draw = static function (array $wrapped, float $h, string $kind) use ($cols, $w, $fs, $lineH, $m, $palette, $osySet, &$cur, &$y, $T): void {
            $top = $y;
            $bold = $kind !== 'body';
            $xs = [];
            $x = $m;
            for ($c = 0; $c < $cols; $c++) {
                $xs[$c] = $x;
                [$r, $g, $b] = $palette[$kind][isset($osySet[$c]) ? 1 : 0];
                $cur .= sprintf("%.3F %.3F %.3F rg %.2F %.2F %.2F %.2F re f\n", $r, $g, $b, $x, $top - $h, $w[$c], $h);
                $x += $w[$c];
            }
            $cur .= "0 g 0.122 0.161 0.216 RG 0.6 w\n";
            for ($c = 0; $c < $cols; $c++) {
                $cur .= sprintf("%.2F %.2F %.2F %.2F re S\n", $xs[$c], $top - $h, $w[$c], $h);
            }
            for ($c = 0; $c < $cols; $c++) {
                $oy = ($h - count($wrapped[$c]) * $lineH) / 2;
                foreach ($wrapped[$c] as $li => $line) {
                    $lw = pdf_text_width($line, $fs, $bold);
                    $T($xs[$c] + ($w[$c] - $lw) / 2, $top - $oy - $fs - $li * $lineH + 1.8, $line, $fs, $bold ? 'F2' : 'F1');
                }
            }
            $y = $top - $h;
        };

        $specs = [[$hdr, 'head']];
        foreach ($body as $r) {
            $specs[] = [$r, 'body'];
        }
        if ($tot !== null) {
            $specs[] = [$tot, 'total'];
        }
        foreach ($specs as $idx => [$cells, $kind]) {
            [$wrapped, $h] = $measure($cells, $kind !== 'body');
            if ($idx > 0 && $y - $h < $bottom) {
                $newPage();
                [$hw, $hh] = $measure($hdr, true);
                $draw($hw, $hh, 'head');
            }
            $draw($wrapped, $h, $kind);
        }
    }

    // ---- Notes ----
    $y -= 4;
    foreach ($notes as $n) {
        foreach (pdf_wrap(pdf_enc($n), $avail, 7.5) as $line) {
            if ($y - 11 < $bottom) {
                $newPage();
            }
            $y -= 11;
            $T($m, $y, $line, 7.5, 'F1');
        }
    }

    // ---- Signature block ----
    if ($y - 80 < $bottom) {
        $newPage();
    }
    $y -= 22;
    $colW = $avail / 3;
    $roles = [['Prepared by:', 'Youth Focal Person'], ['Noted by:', 'MSWDO'], ['Approved by:', 'Municipal Mayor']];
    foreach ($roles as $i => [$cap, $role]) {
        $x0 = $m + $i * $colW + 16;
        $x1 = $m + ($i + 1) * $colW - 16;
        $mid = ($x0 + $x1) / 2;
        $T($x0, $y, $cap, 8.0, 'F1');
        $ly = $y - 34;
        $nm = pdf_enc((string) ($signNames[$i] ?? ''));
        if ($nm !== '') {
            $nw = pdf_text_width($nm, 9.0, true);
            $T($mid - $nw / 2, $ly + 4, $nm, 9.0, 'F2');
        }
        $cur .= sprintf("0.2 0.2 0.2 RG 0.6 w %.2F %.2F m %.2F %.2F l S\n", $x0, $ly, $x1, $ly);
        $rw = pdf_text_width($role, 8.0);
        $T($mid - $rw / 2, $ly - 11, $role, 8.0, 'F1');
    }
    $y -= 58;

    // ---- Generated stamp ----
    if ($y - 14 < $bottom) {
        $newPage();
    }
    $gen = pdf_enc($generated);
    $y -= 12;
    $T($pw - $m - pdf_text_width($gen, 7.5), $y, $gen, 7.5, 'F1');
    $pages[] = $cur;

    // ---- Page numbers ----
    $count = count($pages);
    foreach ($pages as $i => $content) {
        $label = 'Page ' . ($i + 1) . ' of ' . $count;
        $pages[$i] = $content . sprintf(
            "BT /F1 7.00 Tf %.2F %.2F Td (%s) Tj ET\n",
            ($pw - pdf_text_width($label, 7.0)) / 2,
            20.0,
            pdf_esc($label)
        );
    }

    // ---- Assemble the PDF file ----
    $objs = [
        1 => '<< /Type /Catalog /Pages 2 0 R >>',
        3 => '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>',
        4 => '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding >>',
        5 => '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Oblique /Encoding /WinAnsiEncoding >>',
        6 => '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-BoldOblique /Encoding /WinAnsiEncoding >>',
    ];
    $nextId = 7;
    $xobj = '';
    foreach ($imgs as $imName => $lg) {
        $id = $nextId++;
        $cs = $lg['channels'] === 1 ? '/DeviceGray' : ($lg['channels'] === 4 ? '/DeviceCMYK' : '/DeviceRGB');
        $objs[$id] = sprintf(
            '<< /Type /XObject /Subtype /Image /Width %d /Height %d /ColorSpace %s /BitsPerComponent 8 /Filter /DCTDecode /Length %d >>',
            $lg['w'],
            $lg['h'],
            $cs,
            strlen($lg['bytes'])
        ) . "\nstream\n" . $lg['bytes'] . "\nendstream";
        $xobj .= '/' . $imName . ' ' . $id . ' 0 R ';
    }
    $kids = [];
    foreach ($pages as $i => $content) {
        $pageId = $nextId + 2 * $i;
        $contId = $nextId + 1 + 2 * $i;
        $kids[] = $pageId . ' 0 R';
        $objs[$pageId] = sprintf(
            '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 %.2F %.2F] /Resources << /Font << /F1 3 0 R /F2 4 0 R /F3 5 0 R /F4 6 0 R >> /XObject << %s>> >> /Contents %d 0 R >>',
            $pw,
            $ph,
            $xobj,
            $contId
        );
        $objs[$contId] = '<< /Length ' . strlen($content) . " >>\nstream\n" . $content . "endstream";
    }
    $objs[2] = '<< /Type /Pages /Kids [' . implode(' ', $kids) . '] /Count ' . $count . ' >>';
    ksort($objs);

    $out = "%PDF-1.4\n";
    $offsets = [];
    foreach ($objs as $id => $body) {
        $offsets[$id] = strlen($out);
        $out .= $id . " 0 obj\n" . $body . "\nendobj\n";
    }
    $maxId = max(array_keys($objs));
    $xref = strlen($out);
    $out .= "xref\n0 " . ($maxId + 1) . "\n0000000000 65535 f \n";
    for ($id = 1; $id <= $maxId; $id++) {
        $out .= sprintf("%010d 00000 n \n", $offsets[$id]);
    }
    $out .= 'trailer << /Size ' . ($maxId + 1) . " /Root 1 0 R >>\nstartxref\n" . $xref . "\n%%EOF";

    header('Content-Type: application/pdf');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('Content-Length: ' . strlen($out));
    echo $out;
    exit;
}

// Reading all records takes a few requests; don't let PHP's default time limit cut it short.
@set_time_limit(120);

$accessToken = $_SESSION['user']['access_token'] ?? '';
$userName = $_SESSION['user']['full_name'] ?? $_SESSION['user']['name'] ?? 'Staff';

$connectionError = null;

// ---- One lean query for every aggregate number on this page. Keeping
// a single source of truth here means the KPI cards, the per-barangay
// tables, and every chart can never quietly disagree with each other.
// Read in chunks (see rpt_select_all()) so it isn't cut off at 1,000 rows. ----
$recordsResult = rpt_select_all($accessToken, 'youth_records', 'barangay,sex,category,employment_status');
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
    $detailResult = rpt_select_all(
        $accessToken,
        'youth_records',
        'full_name,sex,age,barangay,address,religion,civil_status,date_of_birth,father_name,mother_name,siblings,school_last_attended,skills,work_experience,membership_orgs,category'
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

// Hoisted above the download block -- the CSV/Word downloads need the
// report title and dates, and neither depends on anything computed later.
$reportDate = date('F j, Y');
$generatedAt = date('F j, Y g:i A');

$printTitles = [
    'monitoring' => 'Monitoring Tool (Youth Sector)',
    'osy_profile' => 'Youth Profile Update: Data Collection on Out-of-School Youth',
    'osy_names' => 'Out-of-School Youth' . ($selectedBarangay !== '' ? ' — Barangay ' . $selectedBarangay : ' — All Barangays'),
    'listing' => 'Youth Listing' . ($selectedBarangay !== '' ? ' — Barangay ' . $selectedBarangay : ' — All Barangays'),
];

// ---- Download (CSV or Word): bypasses dashboard chrome, matches whatever
// the person is looking at ($reportType / $selectedBarangay). The table is
// built once, then written out in the requested format. ----
$downloadFormat = (string) ($_GET['download'] ?? '');
if (in_array($downloadFormat, ['csv', 'word', 'pdf'], true)) {
    $header = [];
    $dataRows = [];
    $totalRow = null;
    $emptyMsg = null;

    if ($reportType === 'osy_profile') {
        $cfg = $seriesConfig['osy_profile'];
        $header = ['Barangay', $cfg['labelA'], $cfg['labelB'], 'Total'];
        foreach ($barangayStats as $barangay => $s) {
            $dataRows[] = [$barangay, $s[$cfg['a']], $s[$cfg['b']], $s['osy_male'] + $s['osy_female']];
        }
        $totalRow = ['TOTAL', $grand[$cfg['a']], $grand[$cfg['b']], $grand['osy_male'] + $grand['osy_female']];
    } elseif ($reportType === 'monitoring') {
        $header = ['Barangay', 'Male', 'Female', 'ISY', 'OSY', 'Total', 'OSY Employed (M)', 'OSY Employed (F)', 'OSY Unemployed (M)', 'OSY Unemployed (F)'];
        foreach ($barangayStats as $barangay => $s) {
            $dataRows[] = [
                $barangay, $s['male'], $s['female'], $s['isy'], $s['osy'], $s['total'],
                $s['osy_employed_male'], $s['osy_employed_female'], $s['osy_unemployed_male'], $s['osy_unemployed_female'],
            ];
        }
        $totalRow = [
            'GRAND TOTAL', $grand['male'], $grand['female'], $grand['isy'], $grand['osy'], $grand['total'],
            $grand['osy_employed_male'], $grand['osy_employed_female'], $grand['osy_unemployed_male'], $grand['osy_unemployed_female'],
        ];
    } elseif ($reportType === 'osy_names') {
        $header = ['No.', 'Name', 'Age'];
        if ($selectedBarangay === '') {
            $header[] = 'Barangay';
        }
        $header[] = 'Purok / Address';
        $header[] = 'OSY';
        foreach ($detailRecords as $i => $r) {
            $row = [$i + 1, (string) ($r['full_name'] ?? ''), (int) ($r['age'] ?? 0)];
            if ($selectedBarangay === '') {
                $row[] = (string) ($r['barangay'] ?? '');
            }
            $row[] = (string) ($r['address'] ?? '');
            $row[] = 'Yes';
            $dataRows[] = $row;
        }
        if (empty($detailRecords)) {
            $emptyMsg = 'No out-of-school youth records' . ($selectedBarangay !== '' ? ' for ' . $selectedBarangay : '') . ' yet.';
        }
    } elseif ($reportType === 'listing') {
        $header = ['No.', 'Name', 'Gender', 'Age'];
        if ($selectedBarangay === '') {
            $header[] = 'Barangay';
        }
        $header = array_merge($header, ['Address', 'Religion', 'Civil Status', 'Date of Birth', 'Father', 'Mother', 'Siblings', 'School Last Attended', 'Skills', 'Work Experience', 'Membership in Orgs/Clubs', 'ISY', 'OSY']);
        foreach ($detailRecords as $i => $r) {
            $row = [$i + 1, (string) ($r['full_name'] ?? ''), (string) ($r['sex'] ?? ''), (int) ($r['age'] ?? 0)];
            if ($selectedBarangay === '') {
                $row[] = (string) ($r['barangay'] ?? '');
            }
            $row = array_merge($row, [
                (string) ($r['address'] ?? ''), (string) ($r['religion'] ?? ''), (string) ($r['civil_status'] ?? ''), (string) ($r['date_of_birth'] ?? ''),
                (string) ($r['father_name'] ?? ''), (string) ($r['mother_name'] ?? ''), (string) ($r['siblings'] ?? ''),
                (string) ($r['school_last_attended'] ?? ''), (string) ($r['skills'] ?? ''), (string) ($r['work_experience'] ?? ''), (string) ($r['membership_orgs'] ?? ''),
                ($r['category'] ?? '') === 'ISY' ? 'Yes' : '', ($r['category'] ?? '') === 'OSY' ? 'Yes' : '',
            ]);
            $dataRows[] = $row;
        }
        if (empty($detailRecords)) {
            $emptyMsg = 'No youth records' . ($selectedBarangay !== '' ? ' for ' . $selectedBarangay : '') . ' yet.';
        }
    }

    $notes = [];
    if ($unplaced > 0 && in_array($reportType, ['osy_profile', 'monitoring'], true)) {
        $notes[] = '* ' . $unplaced . ' record' . ($unplaced === 1 ? '' : 's') . ' with a missing or unrecognized barangay ' . ($unplaced === 1 ? 'is' : 'are') . ' included in the totals, but not in the per-barangay table.';
    }
    if ($reportType === 'osy_profile') {
        $notes[] = 'The information presented herein is based on the profiled data encoded in this system for the fourteen (14) barangays of Libona, covering the period up to ' . $reportDate . '. Notwithstanding, this document reflects an ongoing data collection process.';
    }

    // Plain title lines -- used by the CSV only.
    $titleLines = [
        'Republic of the Philippines · Province of Bukidnon · Municipality of Libona',
        'Pag-asa Youth Association of the Philippines Incorporated (PYAP – Libona)',
        $printTitles[$reportType],
        'As of ' . $reportDate,
    ];
    $baseName = 'youth_report_' . $reportType . '_' . date('Y-m-d');

    $isWide = in_array($reportType, ['monitoring', 'listing'], true);

    // ---- Letterhead details for the styled PDF / Word files. The page
    // posts the logos (as JPEG), any text the user retyped in the
    // letterhead, and the signature names; CSV ignores all of this. ----
    $isNameReportDl = in_array($reportType, ['osy_names', 'listing'], true);
    $lhBold = ($isNameReportDl && $selectedBarangay !== '')
        ? 'BARANGAY ' . $selectedBarangay
        : 'Pag-asa Youth Association of the Philippines Incorporated (PYAP – Libona)';
    $lhOffice = ($isNameReportDl && $selectedBarangay !== '') ? 'Office of the Sangguniang Kabataan' : '';
    if (rpt_clean_text($_POST['lh_bold'] ?? null) !== '') {
        $lhBold = rpt_clean_text($_POST['lh_bold']);
    }
    if (isset($_POST['lh_office'])) {
        $lhOffice = rpt_clean_text($_POST['lh_office']);
    }
    $lhBold = function_exists('mb_strtoupper') ? mb_strtoupper($lhBold, 'UTF-8') : strtoupper($lhBold);
    $pick = static function (string $key, string $default): string {
        $v = rpt_clean_text($_POST[$key] ?? null);
        return $v !== '' ? $v : $default;
    };
    $lh = [
        'l1' => $pick('lh_l1', 'Republic of the Philippines'),
        'l2' => $pick('lh_l2', 'Province of Bukidnon'),
        'l3' => $pick('lh_l3', 'Municipality of Libona'),
        'bold' => $lhBold,
        'office' => $lhOffice,
        'title' => $pick('lh_title', $printTitles[$reportType]),
        'asof' => $pick('lh_asof', 'As of ' . $reportDate),
        'logoL' => rpt_parse_logo($_POST['logo_left'] ?? null),
        'logoR' => rpt_parse_logo($_POST['logo_right'] ?? null),
    ];
    $signNames = [
        isset($_POST['sign_prepared']) ? rpt_clean_text($_POST['sign_prepared'], 120) : (string) $userName,
        rpt_clean_text($_POST['sign_noted'] ?? null, 120),
        rpt_clean_text($_POST['sign_approved'] ?? null, 120),
    ];

    // Which columns get the orange "OSY" color.
    if ($reportType === 'monitoring') {
        $osyCols = [4, 6, 7, 8, 9];
    } elseif ($reportType === 'osy_profile') {
        $osyCols = [3];
    } else {
        $osyCols = [max(0, count($header) - 1)];
    }

    if ($downloadFormat === 'pdf') {
        pdf_table_response($baseName . '.pdf', $lh, $header, $dataRows, $totalRow, $emptyMsg, $notes, 'Generated ' . $generatedAt, $isWide, $osyCols, $signNames);
    }

    if ($downloadFormat === 'csv') {
        $out = [];
        foreach ($titleLines as $t) {
            $out[] = [$t];
        }
        $out[] = [];
        if ($emptyMsg !== null) {
            $out[] = [$emptyMsg];
        } else {
            $out[] = $header;
            foreach ($dataRows as $row) {
                $out[] = $row;
            }
            if ($totalRow !== null) {
                $out[] = $totalRow;
            }
        }
        if ($notes) {
            $out[] = [];
            foreach ($notes as $n) {
                $out[] = [$n];
            }
        }
        $out[] = [];
        $out[] = ['Generated ' . $generatedAt];
        csv_response($baseName . '.csv', $out);
    }

    // ---- Word ----
    $e = static fn($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
    $images = [];
    if ($lh['logoL']) {
        $images['logoL'] = $lh['logoL'];
    }
    if ($lh['logoR']) {
        $images['logoR'] = $lh['logoR'];
    }
    $logoTag = static function (?array $lg, string $name): string {
        if ($lg === null) {
            return '&nbsp;';
        }
        $sc = 80 / max(1, $lg['w'], $lg['h']);
        return '<img src="' . $name . '.jpg" width="' . (int) round($lg['w'] * $sc) . '" height="' . (int) round($lg['h'] * $sc) . '">';
    };

    $html = '<table border="0" cellspacing="0" cellpadding="0" style="width:100%;border:none;border-collapse:collapse"><tr>'
        . '<td style="width:90pt;border:none;text-align:center">' . $logoTag($lh['logoL'], 'logoL') . '</td>'
        . '<td style="border:none;text-align:center">'
        . '<p class="c" style="font-size:10pt">' . $e($lh['l1']) . '</p>'
        . '<p class="c" style="font-size:10pt"><i>' . $e($lh['l2']) . '</i></p>'
        . '<p class="c" style="font-size:10pt"><i>' . $e($lh['l3']) . '</i></p>'
        . ($lh['bold'] !== '' ? '<p class="c" style="font-size:10.5pt"><b>' . $e($lh['bold']) . '</b></p>' : '')
        . ($lh['office'] !== '' ? '<p class="c" style="font-size:10pt;margin-top:6pt"><b>' . $e($lh['office']) . '</b></p>' : '')
        . '<p class="c" style="font-size:15pt;margin-top:10pt"><b><i><u>' . $e($lh['title']) . '</u></i></b></p>'
        . '<p class="c" style="font-size:9pt;color:#5b6472">' . $e($lh['asof']) . '</p>'
        . '</td>'
        . '<td style="width:90pt;border:none;text-align:center">' . $logoTag($lh['logoR'], 'logoR') . '</td>'
        . '</tr></table><p>&nbsp;</p>';

    if ($emptyMsg !== null) {
        $html .= '<p>' . $e($emptyMsg) . '</p>';
    } else {
        // Same blue table / orange OSY columns as the paper sheets.
        $bg = ['head' => ['#cfe3f3', '#f3b595'], 'body' => ['#dcebf6', '#f9dccd'], 'total' => ['#b9d4ea', '#f3b595']];
        $cell = static function (string $tag, $value, string $kind, bool $osy) use ($bg, $e): string {
            $c = $bg[$kind][$osy ? 1 : 0];
            return '<' . $tag . ' bgcolor="' . $c . '" style="background:' . $c . ';text-align:center;border:1px solid #1f2937;'
                . ($kind === 'body' ? '' : 'font-weight:bold;') . '">' . $e($value) . '</' . $tag . '>';
        };
        $html .= '<table class="t"><tr>';
        foreach ($header as $ci => $h) {
            $html .= $cell('th', $h, 'head', in_array($ci, $osyCols, true));
        }
        $html .= '</tr>';
        foreach ($dataRows as $row) {
            $html .= '<tr>';
            foreach (array_values($row) as $ci => $c) {
                $html .= $cell('td', $c, 'body', in_array($ci, $osyCols, true));
            }
            $html .= '</tr>';
        }
        if ($totalRow !== null) {
            $html .= '<tr>';
            foreach (array_values($totalRow) as $ci => $c) {
                $html .= $cell('td', $c, 'total', in_array($ci, $osyCols, true));
            }
            $html .= '</tr>';
        }
        $html .= '</table>';
    }
    foreach ($notes as $n) {
        $html .= '<p style="font-size:8pt">' . $e($n) . '</p>';
    }

    $html .= '<p>&nbsp;</p><table border="0" cellspacing="0" style="width:100%;border:none"><tr>';
    foreach ([['Prepared by:', 'Youth Focal Person'], ['Noted by:', 'MSWDO'], ['Approved by:', 'Municipal Mayor']] as $si => [$cap, $role]) {
        $nm = (string) ($signNames[$si] ?? '');
        $html .= '<td style="width:33%;border:none;padding:0 14pt;text-align:center">'
            . '<p style="text-align:left;font-size:9pt;margin:0">' . $e($cap) . '</p>'
            . '<p style="font-size:10pt;margin:14pt 0 0 0"><b>' . ($nm !== '' ? $e($nm) : '&nbsp;') . '</b></p>'
            . '<p style="border-top:1px solid #1f2937;font-size:9pt;margin:0">' . $e($role) . '</p>'
            . '</td>';
    }
    $html .= '</tr></table>';
    $html .= '<p style="font-size:8pt;text-align:right">Generated ' . $e($generatedAt) . '</p>';

    word_response($baseName . '.doc', $html, $isWide, $images);
}

function rpt_query_string(array $overrides = []): string
{
    $params = array_merge($_GET, $overrides);
    unset($params['download']);
    // Re-add download only if the caller explicitly asked for it.
    if (isset($overrides['download'])) {
        $params['download'] = $overrides['download'];
    }
    $params = array_filter($params, static fn($v) => $v !== '' && $v !== null);
    return '?' . http_build_query($params);
}

dashboard_header('youth_reports', 'Youth Reports', 'Printable summary of encoded youth records, as of ' . $reportDate, ['/assets/css/youth_reports.css', '/assets/css/youth_reports_letterhead.css']);
?>

<?php if ($connectionError): ?>
  <div class="panel no-print" style="border-color:#f3c6c6; background:#fbe9eb; margin-bottom:1.5rem;">
    <p style="margin:0; font-size:0.85rem; color:#a90f21;"><strong>Showing partial or empty data.</strong> Couldn't reach Supabase: <?= htmlspecialchars($connectionError) ?>.</p>
  </div>
<?php endif; ?>

<!-- ===== KPI CARDS ===== -->
<div class="stat-grid no-print" style="margin-bottom:1.25rem;">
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
      <select id="rpt-format" class="yr-btn yr-btn-outline" aria-label="Download format"
              data-word="<?= htmlspecialchars(rpt_query_string(['download' => 'word'])) ?>"
              data-csv="<?= htmlspecialchars(rpt_query_string(['download' => 'csv'])) ?>"
              data-pdf="<?= htmlspecialchars(rpt_query_string(['download' => 'pdf'])) ?>">
        <option value="pdf">PDF</option>
        <option value="word">Word</option>
        <option value="csv">CSV</option>
      </select>
      <button type="button" class="yr-btn yr-btn-primary" onclick="rptDownload()">⭳ Download</button>
      <button type="button" class="yr-btn yr-btn-outline" onclick="window.print()">🖶 Print</button>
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

  <?php if (in_array($reportType, ['monitoring', 'listing'], true)): ?>
    <style media="print">@page { size: landscape; margin: 1.4cm; }</style>
  <?php endif; ?>

  <!-- ===== LETTERHEAD (all four reports) =====
       Logo slots left and right. Users click "+ Add logo" to pick an
       image; it is remembered in their browser. The barangay/office
       lines are editable in place before printing. -->
  <?php
    $isNameReport = in_array($reportType, ['osy_names', 'listing'], true);
    $lhBarangayLine = $selectedBarangay !== '' ? 'BARANGAY ' . strtoupper($selectedBarangay) : '';
  ?>
  <div class="rpt-letterhead">
    <div class="rpt-logo-slot" data-slot="left">
      <img alt="Logo" hidden>
      <label class="rpt-logo-pick no-print">＋ Add logo
        <input type="file" accept="image/*" hidden>
      </label>
      <button type="button" class="rpt-logo-clear no-print" title="Remove logo" hidden>✕</button>
    </div>

    <div class="rpt-letterhead-text">
      <p class="rpt-lh-l1" contenteditable="true">Republic of the Philippines</p>
      <p class="rpt-lh-l2" contenteditable="true"><em>Province of Bukidnon</em></p>
      <p class="rpt-lh-l3" contenteditable="true"><em>Municipality of Libona</em></p>
      <?php if ($isNameReport && $lhBarangayLine !== ''): ?>
        <p class="rpt-lh-bold" contenteditable="true"><?= htmlspecialchars($lhBarangayLine) ?></p>
        <p class="rpt-lh-office" contenteditable="true">Office of the Sangguniang Kabataan</p>
      <?php else: ?>
        <p class="rpt-lh-bold" contenteditable="true">Pag-asa Youth Association of the Philippines Incorporated (PYAP – Libona)</p>
      <?php endif; ?>
      <p class="rpt-lh-title" contenteditable="true"><?= htmlspecialchars($printTitles[$reportType]) ?></p>
      <p class="rpt-lh-asof" contenteditable="true">As of <?= htmlspecialchars($reportDate) ?></p>
    </div>

    <div class="rpt-logo-slot" data-slot="right">
      <img alt="Logo" hidden>
      <label class="rpt-logo-pick no-print">＋ Add logo
        <input type="file" accept="image/*" hidden>
      </label>
      <button type="button" class="rpt-logo-clear no-print" title="Remove logo" hidden>✕</button>
    </div>
  </div>

  <?php if ($reportType === 'osy_profile'): ?>
    <?php
      $cfg = $seriesConfig['osy_profile'];
      $chartGrandTotal = $grand['osy_male'] + $grand['osy_female'];
    ?>

    <div class="rpt-chart-row no-print">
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

    <table class="rpt-table rpt-table-sk">
      <thead>
        <tr>
          <th>Barangay</th>
          <th><?= htmlspecialchars($cfg['labelA']) ?></th>
          <th><?= htmlspecialchars($cfg['labelB']) ?></th>
          <th class="rpt-osy-col">Total OSY</th>
        </tr>
      </thead>
      <tbody>
        <?php foreach ($barangayStats as $barangay => $s): ?>
          <tr>
            <td class="rpt-barangay"><?= htmlspecialchars($barangay) ?></td>
            <td><?= number_format($s[$cfg['a']]) ?></td>
            <td><?= number_format($s[$cfg['b']]) ?></td>
            <td class="rpt-osy-col"><?= number_format($s['osy_male'] + $s['osy_female']) ?></td>
          </tr>
        <?php endforeach; ?>
        <tr class="rpt-total-row">
          <td>TOTAL</td>
          <td><?= number_format($grand[$cfg['a']]) ?></td>
          <td><?= number_format($grand[$cfg['b']]) ?></td>
          <td class="rpt-osy-col"><?= number_format($chartGrandTotal) ?></td>
        </tr>
      </tbody>
    </table>

    <p class="rpt-note">The information presented herein is based on the profiled data encoded in this system for the fourteen (14) barangays of Libona, covering the period up to <?= htmlspecialchars($reportDate) ?>. Notwithstanding, this document reflects an ongoing data collection process.</p>

  <?php elseif ($reportType === 'monitoring'): ?>

    <div class="rpt-chart-row rpt-chart-row-single no-print">
      <div class="rpt-chart-card">
        <p class="panel-title" style="margin:0 0 0.15rem;">ISY vs OSY per barangay</p>
        <p class="panel-sub" style="margin:0 0 0.5rem;">Feeds the Total No. of ISY/OSY column below</p>
        <div class="rpt-chart-wrap"><canvas id="rpt-chart-bar"></canvas></div>
      </div>
    </div>

    <div class="rpt-table-scroll">
      <table class="rpt-table rpt-table-wide rpt-table-sk">
        <thead>
          <tr>
            <th rowspan="2">Barangay</th>
            <th colspan="2">No. of Members</th>
            <th colspan="2">Classification</th>
            <th rowspan="2">Total</th>
            <th colspan="2" class="rpt-osy-col">OSY &mdash; Employed</th>
            <th colspan="2" class="rpt-osy-col">OSY &mdash; Unemployed</th>
          </tr>
          <tr>
            <th>Male</th><th>Female</th>
            <th>ISY</th><th class="rpt-osy-col">OSY</th>
            <th class="rpt-osy-col">Male</th><th class="rpt-osy-col">Female</th>
            <th class="rpt-osy-col">Male</th><th class="rpt-osy-col">Female</th>
          </tr>
        </thead>
        <tbody>
          <?php foreach ($barangayStats as $barangay => $s): ?>
            <tr>
              <td class="rpt-barangay"><?= htmlspecialchars($barangay) ?></td>
              <td><?= number_format($s['male']) ?></td>
              <td><?= number_format($s['female']) ?></td>
              <td><?= number_format($s['isy']) ?></td>
              <td class="rpt-osy-col"><?= number_format($s['osy']) ?></td>
              <td><?= number_format($s['total']) ?></td>
              <td class="rpt-osy-col"><?= number_format($s['osy_employed_male']) ?></td>
              <td class="rpt-osy-col"><?= number_format($s['osy_employed_female']) ?></td>
              <td class="rpt-osy-col"><?= number_format($s['osy_unemployed_male']) ?></td>
              <td class="rpt-osy-col"><?= number_format($s['osy_unemployed_female']) ?></td>
            </tr>
          <?php endforeach; ?>
          <tr class="rpt-total-row">
            <td>GRAND TOTAL</td>
            <td><?= number_format($grand['male']) ?></td>
            <td><?= number_format($grand['female']) ?></td>
            <td><?= number_format($grand['isy']) ?></td>
            <td class="rpt-osy-col"><?= number_format($grand['osy']) ?></td>
            <td><?= number_format($grand['total']) ?></td>
            <td class="rpt-osy-col"><?= number_format($grand['osy_employed_male']) ?></td>
            <td class="rpt-osy-col"><?= number_format($grand['osy_employed_female']) ?></td>
            <td class="rpt-osy-col"><?= number_format($grand['osy_unemployed_male']) ?></td>
            <td class="rpt-osy-col"><?= number_format($grand['osy_unemployed_female']) ?></td>
          </tr>
        </tbody>
      </table>
    </div>

  <?php elseif ($reportType === 'osy_names'): ?>

    <?php if (empty($detailRecords)): ?>
      <div class="empty-state"><p>No out-of-school youth records<?= $selectedBarangay !== '' ? ' for ' . htmlspecialchars($selectedBarangay) : '' ?> yet.</p></div>
    <?php else: ?>
      <table class="rpt-table rpt-table-sk">
        <thead>
          <tr>
            <th>No.</th>
            <th>Name</th>
            <th>Age</th>
            <?php if ($selectedBarangay === ''): ?><th>Barangay</th><?php endif; ?>
            <th>Purok / Address</th>
            <th class="rpt-osy-col">OSY</th>
          </tr>
        </thead>
        <tbody>
          <?php foreach ($detailRecords as $i => $r): ?>
            <tr>
              <td><?= $i + 1 ?></td>
              <td class="rpt-barangay"><?= htmlspecialchars($r['full_name']) ?></td>
              <td><?= (int) $r['age'] ?></td>
              <?php if ($selectedBarangay === ''): ?><td><?= htmlspecialchars($r['barangay'] ?? '—') ?></td><?php endif; ?>
              <td><?= htmlspecialchars(($r['address'] ?? '') !== '' ? $r['address'] : '—') ?></td>
              <td class="rpt-osy-col">&#10003;</td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
      <p class="rpt-note">
        <?= count($detailRecords) ?> out-of-school youth<?= $selectedBarangay !== '' ? ' in ' . htmlspecialchars($selectedBarangay) : '' ?>.
      </p>
    <?php endif; ?>

  <?php elseif ($reportType === 'listing'): ?>

    <?php if (empty($detailRecords)): ?>
      <div class="empty-state"><p>No youth records<?= $selectedBarangay !== '' ? ' for ' . htmlspecialchars($selectedBarangay) : '' ?> yet.</p></div>
    <?php else: ?>
      <div class="rpt-table-scroll">
        <table class="rpt-table rpt-table-wide rpt-table-sk">
          <thead>
            <tr>
              <th>No.</th><th>Name</th><th>Gender</th><th>Age</th>
              <?php if ($selectedBarangay === ''): ?><th>Barangay</th><?php endif; ?>
              <th>Address</th><th>Religion</th><th>Civil Status</th><th>Date of Birth</th>
              <th>Father</th><th>Mother</th><th>Siblings</th>
              <th>School Last Attended</th><th>Skills</th><th>Work Experience</th>
              <th>Membership in Orgs/Clubs</th><th>ISY</th><th class="rpt-osy-col">OSY</th>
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
                <td><?= htmlspecialchars(($r['address'] ?? '') !== '' ? $r['address'] : '—') ?></td>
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
                <td class="rpt-osy-col"><?= ($r['category'] ?? '') === 'OSY' ? '✓' : '' ?></td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    <?php endif; ?>

  <?php endif; ?>

  <?php if ($unplaced > 0 && in_array($reportType, ['osy_profile', 'monitoring'], true)): ?>
    <p class="rpt-note">* <?= $unplaced ?> record<?= $unplaced === 1 ? '' : 's' ?> with a missing or unrecognized barangay <?= $unplaced === 1 ? 'is' : 'are' ?> included in the KPI cards and municipality-wide chart above, but not in the per-barangay table.</p>
  <?php endif; ?>

  <div class="rpt-footer">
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

<script>
// Download chooser. CSV downloads directly. PDF and Word are sent as a small
// form post so the server can include the logos you added, any text you
// retyped in the letterhead, and the signature names.
function rptDownload() {
  var sel = document.getElementById('rpt-format');
  if (!sel) { return; }
  var url = sel.getAttribute('data-' + sel.value);
  if (sel.value === 'csv') { window.location.href = url; return; }
  rptPost(url);
}

// Logos are stored as PNG in the browser; the server wants JPEG (white background).
function rptToJpeg(src, done) {
  if (!src) { done(''); return; }
  var im = new Image();
  im.onload = function () {
    var c = document.createElement('canvas');
    c.width = im.width; c.height = im.height;
    var x = c.getContext('2d');
    x.fillStyle = '#ffffff'; x.fillRect(0, 0, c.width, c.height);
    x.drawImage(im, 0, 0);
    done(c.toDataURL('image/jpeg', 0.92));
  };
  im.onerror = function () { done(''); };
  im.src = src;
}

function rptText(sel) {
  var el = document.querySelector(sel);
  return el ? el.innerText : '';
}

// Editable letterhead lines: Enter finishes the line instead of adding a new one.
document.querySelectorAll('.rpt-letterhead-text [contenteditable]').forEach(function (el) {
  el.addEventListener('keydown', function (ev) {
    if (ev.key === 'Enter') { ev.preventDefault(); el.blur(); }
  });
});

function rptPost(url) {
  var left = '', right = '';
  try {
    left = localStorage.getItem('rptLogo_left') || '';
    right = localStorage.getItem('rptLogo_right') || '';
  } catch (e) {}
  rptToJpeg(left, function (l) {
    rptToJpeg(right, function (r) {
      var bold = document.querySelector('.rpt-lh-bold');
      var office = document.querySelector('.rpt-lh-office');
      var names = document.querySelectorAll('.rpt-sign-input');
      var data = {
        logo_left: l,
        logo_right: r,
        lh_l1: rptText('.rpt-lh-l1'),
        lh_l2: rptText('.rpt-lh-l2'),
        lh_l3: rptText('.rpt-lh-l3'),
        lh_title: rptText('.rpt-lh-title'),
        lh_asof: rptText('.rpt-lh-asof'),
        lh_bold: bold ? bold.innerText : '',
        lh_office: office ? office.innerText : '',
        sign_prepared: names[0] ? names[0].value : '',
        sign_noted: names[1] ? names[1].value : '',
        sign_approved: names[2] ? names[2].value : ''
      };
      var f = document.createElement('form');
      f.method = 'post'; f.action = url; f.style.display = 'none';
      Object.keys(data).forEach(function (k) {
        var i = document.createElement('input');
        i.type = 'hidden'; i.name = k; i.value = data[k];
        f.appendChild(i);
      });
      document.body.appendChild(f);
      f.submit();
    });
  });
}
</script>

<script>
// Logo slots: pick an image, shrink it, remember it in this browser.
(function () {
  var MAX = 320;
  ['left', 'right'].forEach(function (side) {
    var key = 'rptLogo_' + side;
    var slot = document.querySelector('.rpt-logo-slot[data-slot="' + side + '"]');
    if (!slot) { return; }
    var img = slot.querySelector('img');
    var pick = slot.querySelector('.rpt-logo-pick');
    var input = pick.querySelector('input');
    var clear = slot.querySelector('.rpt-logo-clear');

    function show(src) {
      if (src) { img.src = src; img.hidden = false; pick.hidden = true; clear.hidden = false; }
      else { img.removeAttribute('src'); img.hidden = true; pick.hidden = false; clear.hidden = true; }
    }
    try { show(localStorage.getItem(key)); } catch (e) { show(null); }

    input.addEventListener('change', function () {
      var f = input.files && input.files[0];
      if (!f) { return; }
      var reader = new FileReader();
      reader.onload = function () {
        var im = new Image();
        im.onload = function () {
          var s = Math.min(1, MAX / Math.max(im.width, im.height));
          var c = document.createElement('canvas');
          c.width = Math.round(im.width * s);
          c.height = Math.round(im.height * s);
          c.getContext('2d').drawImage(im, 0, 0, c.width, c.height);
          var data = c.toDataURL('image/png');
          try { localStorage.setItem(key, data); } catch (e) {}
          show(data);
        };
        im.src = reader.result;
      };
      reader.readAsDataURL(f);
      input.value = '';
    });

    clear.addEventListener('click', function () {
      try { localStorage.removeItem(key); } catch (e) {}
      show(null);
    });
  });
})();
</script>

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