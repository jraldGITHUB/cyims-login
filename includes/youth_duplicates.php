<?php
declare(strict_types=1);

/*
 * Shared duplicate detection for youth_records.
 * Used by dashboard/youth_save.php (Add/Edit form) and dashboard/youth_import.php (CSV import).
 *
 * Same rules as the flags on the Youth Records page. Two records are possible duplicates when:
 *   1. same name AND same date of birth, or
 *   2. same mobile number, or
 *   3. same name AND same barangay, when neither has a date of birth.
 *
 * REQUIRES includes/supabase_client.php to be loaded first (supabase_select()).
 */

// Turns a name into a comparable form: lowercase, punctuation removed, repeated
// spaces collapsed. Matches the rule used by the Youth Records page and its JavaScript.
if (!function_exists('yr_normalize_name')) {
    function yr_normalize_name(string $name): string
    {
        $name = mb_strtolower($name);
        $name = (string) preg_replace('/[^\p{L}\p{N}\s]/u', '', $name);
        $name = (string) preg_replace('/\s+/u', ' ', $name);
        return trim($name);
    }
}

// Keeps only the digits of a mobile number so "0917-123-4567" equals "09171234567".
if (!function_exists('yr_normalize_mobile')) {
    function yr_normalize_mobile(string $mobile): string
    {
        return (string) preg_replace('/\D+/', '', $mobile);
    }
}

/**
 * Loads every existing youth record (only the columns needed for duplicate
 * checking), paging past PostgREST's 1000-rows-per-request limit.
 *
 * @return array{ok: bool, rows: array<int, array>, error: ?string}
 */
function youth_dup_fetch_all(string $accessToken): array
{
    $rows = [];
    for ($offset = 0; $offset < 50000; $offset += 1000) {
        $res = supabase_select(
            $accessToken,
            'youth_records',
            'select=id,full_name,date_of_birth,mobile_number,barangay&order=id.asc&limit=1000&offset=' . $offset
        );
        if (!($res['ok'] ?? false)) {
            return ['ok' => false, 'rows' => [], 'error' => (string) ($res['error'] ?? 'could not load existing records')];
        }
        $batch = $res['rows'] ?? [];
        $rows = array_merge($rows, $batch);
        if (count($batch) < 1000) {
            break;
        }
    }
    return ['ok' => true, 'rows' => $rows, 'error' => null];
}

/** Creates an empty lookup index (three lookup tables, one per duplicate rule). */
function youth_dup_new_index(): array
{
    return ['name_dob' => [], 'mobile' => [], 'name_brgy' => []];
}

/**
 * Adds one record to the index. Call it for every existing record, and again
 * for each row you insert, so later rows are checked against earlier ones.
 */
function youth_dup_add(array &$index, array $rec): void
{
    $entry = [
        'id' => (string) ($rec['id'] ?? ''),
        'name' => (string) ($rec['full_name'] ?? ''),
    ];
    $n = yr_normalize_name($entry['name']);
    $dob = trim((string) ($rec['date_of_birth'] ?? ''));
    $mob = yr_normalize_mobile((string) ($rec['mobile_number'] ?? ''));
    $brg = mb_strtolower(trim((string) ($rec['barangay'] ?? '')));

    if ($n !== '' && $dob !== '') {
        $index['name_dob'][$n . '|' . $dob][] = $entry;
    }
    if ($mob !== '') {
        $index['mobile'][$mob][] = $entry;
    }
    if ($n !== '' && $dob === '' && $brg !== '') {
        $index['name_brgy'][$n . '|' . $brg][] = $entry;
    }
}

/** Builds an index from a list of existing records (see youth_dup_fetch_all()). */
function youth_dup_build_index(array $records): array
{
    $index = youth_dup_new_index();
    foreach ($records as $rec) {
        youth_dup_add($index, $rec);
    }
    return $index;
}

/**
 * Finds existing records that look like $candidate.
 * $candidate keys: full_name, date_of_birth, mobile_number, barangay.
 * $excludeId: a record id to ignore (the record being edited, so it never matches itself).
 *
 * @return array<int, array{id: string, name: string, reasons: string[]}>
 */
function youth_dup_find(array $index, array $candidate, ?string $excludeId = null): array
{
    $n = yr_normalize_name((string) ($candidate['full_name'] ?? ''));
    $dob = trim((string) ($candidate['date_of_birth'] ?? ''));
    $mob = yr_normalize_mobile((string) ($candidate['mobile_number'] ?? ''));
    $brg = mb_strtolower(trim((string) ($candidate['barangay'] ?? '')));

    $hits = [];
    // Records one matching entry (skipping the excluded one) with its reason.
    $collect = static function (array $entries, string $reason) use (&$hits, $excludeId): void {
        foreach ($entries as $e) {
            if ($excludeId !== null && $excludeId !== '' && $e['id'] === $excludeId) {
                continue;
            }
            $key = $e['id'] . '|' . $e['name'];
            if (!isset($hits[$key])) {
                $hits[$key] = ['id' => $e['id'], 'name' => $e['name'], 'reasons' => []];
            }
            if (!in_array($reason, $hits[$key]['reasons'], true)) {
                $hits[$key]['reasons'][] = $reason;
            }
        }
    };

    if ($n !== '' && $dob !== '') {
        $collect($index['name_dob'][$n . '|' . $dob] ?? [], 'same name and date of birth');
    }
    if ($mob !== '') {
        $collect($index['mobile'][$mob] ?? [], 'same mobile number');
    }
    if ($n !== '' && $dob === '' && $brg !== '') {
        $collect($index['name_brgy'][$n . '|' . $brg] ?? [], 'same name and barangay');
    }
    return array_values($hits);
}

/** Short text for the first match, e.g. 'Juan Cruz (same name and date of birth)'. */
function youth_dup_describe(array $hits): string
{
    if (empty($hits)) {
        return '';
    }
    $first = $hits[0];
    $text = $first['name'] . ' (' . implode(', ', $first['reasons']) . ')';
    if (count($hits) > 1) {
        $text .= ' and ' . (count($hits) - 1) . ' other record' . (count($hits) === 2 ? '' : 's');
    }
    return $text;
}
