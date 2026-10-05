<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/app.php';
require_once __DIR__ . '/../config/gemini.php';
require_once __DIR__ . '/../includes/session_guard.php';
require_once __DIR__ . '/../includes/supabase_client.php';
require_once __DIR__ . '/dashboard_layout.php';

// Read-only for both roles as far as youth_records/training_programs go
// -- this only writes to recommendation_log (an audit trail), never to
// the actual records. The focal person's "Invite" button posts to
// training_invitation_send.php, which creates an INVITATION the youth
// answers from their own dashboard -- nothing here enrolls anyone.
require_role(['focal_person', 'head']);

$accessToken = $_SESSION['user']['access_token'] ?? '';
$userId = $_SESSION['user']['id'] ?? null;
$userRole = $_SESSION['user']['role'] ?? 'focal_person';
$isFocal = $userRole === 'focal_person';
$runAnalysis = isset($_GET['run']);

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
$csrfToken = $_SESSION['csrf_token'];

// "View Details" on a Recommended Programs row does NOT call Gemini.
// It just filters the results of the latest "Analyze Recommended
// Programs" run (fresh this request, or the last saved one from
// History) down to that one program, so it's instant. It now renders as
// an inline dropdown right under each row (see filter_recommendations_for_program()
// and the per-row panel markup below) instead of navigating anywhere, so
// there's no GET param or session mode for it anymore -- every row's
// panel is simply pre-rendered, hidden, and toggled client-side exactly
// like the "History" dropdown already was.
//
// ---- Which results section is currently "active" ----
// "Analyze Recommended Programs" is the only action left that swaps in a
// whole new section below the always-visible "Recommended Programs"
// list. This only changes WHICH extra section is displayed; it doesn't
// touch what data is loaded, computed, matched, or verified.
if ($runAnalysis || isset($_GET['history_run'])) {
    $_SESSION['rec_active_mode'] = 'analysis';
}
$activeResultMode = $_SESSION['rec_active_mode'] ?? null;

/**
 * Calls the Gemini API and returns the raw text response.
 *
 * Gemini sometimes answers 503 ("model is experiencing high demand") or
 * 500/502/504 for a few seconds at a time -- that's Google's side, not a
 * bug here, and it usually clears on its own. So instead of failing on the
 * first one, this makes up to 4 attempts: the main model twice, then (if
 * GEMINI_FALLBACK_MODEL is defined in config/gemini.php) a backup model
 * twice, pausing briefly between tries. Only after all of those fail does
 * the user see an error -- and then a plain-English one.
 *
 * Network failures (timeout, DNS blip) are retried the same way.
 *
 * @return array{ok: bool, text: string, error: ?string}
 */
function gemini_generate(string $prompt): array
{
    if (GEMINI_API_KEY === '' || GEMINI_API_KEY === 'YOUR-GEMINI-API-KEY') {
        return ['ok' => false, 'text' => '', 'error' => 'Gemini API key is not set. Edit config/gemini.php with your real key from https://aistudio.google.com/apikey.'];
    }

    // 4 attempts x up to 35s each, plus pauses -- the default php.ini
    // max_execution_time (often 30s) would kill the request mid-retry.
    set_time_limit(180);

    $body = json_encode([
        'contents' => [['parts' => [['text' => $prompt]]]],
        'generationConfig' => [
            'responseMimeType' => 'application/json',
            'temperature' => 0.1,
            // Bounds generation length. Gemini 3.x Flash models "think" by
            // default and thinking tokens count toward this cap, so 6144 could
            // cut the JSON answer off mid-array. 30 short objects are small;
            // this just leaves room for the model's thinking as well.
            'maxOutputTokens' => 16384,
        ],
    ]);

    // Attempt plan: main model x2 then backup model x2 (if GEMINI_FALLBACK_MODEL
    // is set), otherwise the main model x3. Overloads usually last minutes,
    // not seconds, so the pauses between tries are deliberately longer.
    $models = [GEMINI_MODEL, GEMINI_MODEL];
    if (defined('GEMINI_FALLBACK_MODEL') && GEMINI_FALLBACK_MODEL !== '' && GEMINI_FALLBACK_MODEL !== GEMINI_MODEL) {
        $models[] = GEMINI_FALLBACK_MODEL;
        $models[] = GEMINI_FALLBACK_MODEL;
    } else {
        $models[] = GEMINI_MODEL;
    }
    $pauses = [0, 3, 6, 4]; // seconds to wait before attempt #1, #2, #3, #4
    $lastModel = GEMINI_MODEL;

    $retryableStatuses = [429, 500, 502, 503, 504];
    $lastStatus = 0;
    $lastMessage = '';
    $lastCurlError = '';

    foreach ($models as $attemptIndex => $model) {
        if (($pauses[$attemptIndex] ?? 0) > 0) {
            sleep($pauses[$attemptIndex]);
        }
        $lastModel = $model;

        // Key goes in a header, not the URL, so it can't leak into web-server
        // or proxy access logs.
        $url = 'https://generativelanguage.googleapis.com/v1beta/models/' . $model . ':generateContent';
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'x-goog-api-key: ' . GEMINI_API_KEY],
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_CONNECTTIMEOUT => 8,
            CURLOPT_TIMEOUT => 35,
        ]);
        $response = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlError = curl_error($ch);
        curl_close($ch);

        // Network-level failure (timeout etc.) -> try the next attempt.
        if ($response === false) {
            $lastCurlError = $curlError;
            continue;
        }

        $data = json_decode($response, true);
        $lastStatus = $status;
        $lastMessage = (string) ($data['error']['message'] ?? '');

        // Busy / rate-limited -> try the next attempt (backup model next, if set).
        if (in_array($status, $retryableStatuses, true)) {
            continue;
        }

        // Any other error (bad key, bad request...) won't fix itself by retrying.
        if ($status < 200 || $status >= 300) {
            return ['ok' => false, 'text' => '', 'error' => $lastMessage !== '' ? $lastMessage : ('Gemini API returned HTTP ' . $status . '.')];
        }

        $text = $data['candidates'][0]['content']['parts'][0]['text'] ?? '';
        if ($text === '') {
            return ['ok' => false, 'text' => '', 'error' => 'Gemini returned an empty response.'];
        }

        return ['ok' => true, 'text' => $text, 'error' => null];
    }

    // Every attempt failed -- explain it in plain English.
    if ($lastStatus === 429) {
        return ['ok' => false, 'text' => '', 'error' => 'Gemini\'s rate limit was hit. Wait a minute and click Analyze again.'];
    }
    if (in_array($lastStatus, [500, 502, 503, 504], true)) {
        return ['ok' => false, 'text' => '', 'error' => 'Google\'s Gemini service returned a server error (HTTP ' . $lastStatus . ' on model ' . $lastModel . ': '
            . ($lastMessage !== '' ? $lastMessage : 'no details given')
            . '). This is on Google\'s side and usually clears within a few minutes. The system already retried automatically -- wait a moment and click Analyze Recommended Programs again.'];
    }
    return ['ok' => false, 'text' => '', 'error' => $lastCurlError !== '' ? $lastCurlError : 'Could not reach the Gemini API.'];
}

/** Two-letter initials for an avatar circle, e.g. "Kevin Alvarado" -> "KA". */
function initials(string $name): string
{
    $parts = array_filter(preg_split('/\s+/', trim($name)) ?: []);
    if (count($parts) === 0) {
        return '?';
    }
    if (count($parts) === 1) {
        return strtoupper(substr(reset($parts), 0, 2));
    }
    return strtoupper(substr(reset($parts), 0, 1) . substr(end($parts), 0, 1));
}

/**
 * Splits a program name into its significant keywords (same stopword
 * filtering keyword_overlap() always used). Pulled out on its own so it
 * can be computed ONCE per program and reused across every youth checked
 * against that program, instead of being redundantly re-parsed on every
 * single youth comparison -- with N youth and M programs that redundant
 * parsing used to happen N*M times instead of just M. Purely a speed
 * change: byte-for-byte the same word list keyword_overlap() always
 * produced internally, verified against the original implementation
 * across 100 fuzz-tested inputs before this was applied.
 */
function program_keywords(string $programName): array
{
    static $stop = ['and', 'the', 'with', 'for', 'of', 'in', 'to', 'a', 'an', 'nc', 'training', 'program', 'workshop', 'livelihood', 'skills', 'none'];
    return array_filter(
        preg_split('/[^a-zA-Z]+/', strtolower($programName)) ?: [],
        static fn($w) => strlen($w) > 2 && !in_array($w, $stop, true)
    );
}

/**
 * Same overlap-counting rule keyword_overlap() always used, just taking
 * the already-split program keyword list as input instead of re-deriving
 * it from the program name on every call. See program_keywords() above.
 */
function keyword_overlap_from_words(array $programWords, string $combinedText): int
{
    $text = strtolower(trim($combinedText));
    if (empty($programWords) || $text === '') {
        return 0;
    }
    $hits = 0;
    foreach ($programWords as $w) {
        if (stripos($text, $w) !== false) {
            $hits++;
        }
    }
    return $hits;
}

/**
 * Free, instant, deterministic keyword-overlap score between a program
 * name and a block of youth text (skills + interests). This is what
 * powers the "Recommended Programs" demand list AND the pre-filter for
 * the "Analyze Recommended Programs" AI call -- running Gemini against
 * every youth x every program combo would not scale past a handful of
 * records, so this narrows things down first, for free, before anything
 * gets sent to the model. Returns a plain integer count of overlapping
 * meaningful words.
 *
 * Kept as-is for any single-shot callers; the hot loops below call
 * program_keywords() + keyword_overlap_from_words() directly instead so
 * the program name isn't re-parsed on every youth iteration.
 */
function keyword_overlap(string $programName, string $combinedText): int
{
    return keyword_overlap_from_words(program_keywords($programName), $combinedText);
}

/** Buckets an age into the standard youth-program brackets used throughout this page. */
function age_bucket(int $age): string
{
    if ($age <= 17) {
        return '15-17';
    }
    if ($age <= 20) {
        return '18-20';
    }
    if ($age <= 24) {
        return '21-24';
    }
    if ($age <= 30) {
        return '25-30';
    }
    return '31+';
}

/**
 * Powers the "Filter Recommendations" panel. Narrows the youth pool used
 * only by the free, instant "Recommended Programs" demand list (and its
 * supporting age chart) below. This is entirely additive, standalone
 * logic: it never touches $youthList itself or the Gemini prompt in the
 * "Analyze Recommended Programs" AI-verified pipeline -- that pipeline
 * keeps matching against the full, unfiltered youth population exactly
 * as before, since it must not change.
 */
function apply_demand_filters(array $youthList, array $filters): array
{
    $category = trim((string) ($filters['category'] ?? ''));
    $employment = trim((string) ($filters['employment'] ?? ''));
    $barangay = trim((string) ($filters['barangay'] ?? ''));
    $ageBracket = trim((string) ($filters['age'] ?? ''));
    $skillsQuery = strtolower(trim((string) ($filters['skills'] ?? '')));

    return array_values(array_filter($youthList, static function ($y) use ($category, $employment, $barangay, $ageBracket, $skillsQuery) {
        if ($category !== '' && ($y['category'] ?? '') !== $category) {
            return false;
        }
        if ($employment !== '') {
            $isUnemployed = strcasecmp(trim((string) ($y['employment_status'] ?? '')), 'Employed') !== 0;
            if ($employment === 'Employed' && $isUnemployed) {
                return false;
            }
            if ($employment === 'Not Employed' && !$isUnemployed) {
                return false;
            }
        }
        if ($barangay !== '' && ($y['barangay'] ?? '') !== $barangay) {
            return false;
        }
        if ($ageBracket !== '' && age_bucket((int) ($y['age'] ?? 0)) !== $ageBracket) {
            return false;
        }
        if ($skillsQuery !== '') {
            $combined = strtolower(($y['skills'] ?? '') . ' ' . ($y['interests'] ?? ''));
            if (stripos($combined, $skillsQuery) === false) {
                return false;
            }
        }
        return true;
    }));
}

/**
 * Cosmetic-only bucketing of a program's demand percentage into the
 * High/Moderate/Low badge shown on each "Recommended Programs" row. Purely
 * a display threshold: it never changes qualified_count, match_percent, or
 * any AI-verified value, only which colored badge wraps the same number.
 */
function demand_label(int $pct): array
{
    if ($pct >= 80) {
        return ['text' => 'High Demand', 'tone' => 'high'];
    }
    if ($pct >= 50) {
        return ['text' => 'Moderate Demand', 'tone' => 'moderate'];
    }
    return ['text' => 'Low Demand', 'tone' => 'low'];
}

/**
 * Purely cosmetic icon + color pairing for a program's avatar square in
 * the "Recommended Programs" list, picked deterministically from
 * keywords in the program's own name so the same program always renders
 * the same way. Never used for matching or scoring -- display only.
 */
function program_visual(string $name): array
{
    $n = strtolower($name);
    $map = [
        'food' => ['🍳', 'tone-orange'], 'cook' => ['🍳', 'tone-orange'], 'bak' => ['🍳', 'tone-orange'],
        'pastry' => ['🍳', 'tone-orange'], 'catering' => ['🍳', 'tone-orange'],
        'electric' => ['⚙️', 'tone-blue'], 'wiring' => ['⚙️', 'tone-blue'],
        'weld' => ['🔧', 'tone-slate'], 'metal' => ['🔧', 'tone-slate'], 'fabrication' => ['🔧', 'tone-slate'],
        'agri' => ['🌾', 'tone-green'], 'farm' => ['🌾', 'tone-green'], 'crop' => ['🌾', 'tone-green'], 'garden' => ['🌾', 'tone-green'],
        'beaut' => ['💇', 'tone-pink'], 'hair' => ['💇', 'tone-pink'], 'salon' => ['💇', 'tone-pink'], 'nail' => ['💇', 'tone-pink'],
        'comput' => ['💻', 'tone-purple'], 'ict' => ['💻', 'tone-purple'], 'office' => ['💻', 'tone-purple'],
        'sew' => ['🧵', 'tone-teal'], 'garment' => ['🧵', 'tone-teal'], 'dress' => ['🧵', 'tone-teal'], 'tailor' => ['🧵', 'tone-teal'],
        'automotive' => ['🚗', 'tone-slate'], 'driv' => ['🚗', 'tone-slate'], 'mechanic' => ['🚗', 'tone-slate'],
        'carpentry' => ['🪚', 'tone-brown'], 'furniture' => ['🪚', 'tone-brown'], 'cabinet' => ['🪚', 'tone-brown'], 'wood' => ['🪚', 'tone-brown'],
    ];
    foreach ($map as $needle => $visual) {
        if (strpos($n, $needle) !== false) {
            return $visual;
        }
    }
    return ['🎓', 'tone-blue'];
}

/**
 * Six-tier staff priority ranking, used to break ties in match_percent
 * when ordering recommended participants (and shown on each card so the
 * ordering isn't a black box). Mirrors the program's own priority table
 * exactly:
 *   OSY + Unemployed        -> Very High
 *   OSY + Employed          -> High
 *   ISY + Unemployed        -> Moderate
 *   ISY + Employed          -> Low
 *   Graduated + Unemployed  -> Very Low
 *   Graduated + Employed    -> Minimal
 * A category outside these three (blank, a typo, a future value) sorts
 * last -- after Minimal -- so a data gap never silently outranks a real
 * classification. Lower rank = higher priority.
 */
function priority_tier(string $category, bool $isUnemployed): array
{
    $tiers = [
        'OSY' => ['Very High', 'High'],
        'ISY' => ['Moderate', 'Low'],
        'Graduated' => ['Very Low', 'Minimal'],
    ];
    $order = array_keys($tiers);
    $idx = array_search($category, $order, true);
    if ($idx === false) {
        return ['rank' => 99, 'label' => 'Unranked'];
    }
    $rank = $idx * 2 + ($isUnemployed ? 0 : 1);
    return ['rank' => $rank, 'label' => $tiers[$category][$isUnemployed ? 0 : 1]];
}

/** Small helper for building pagination/sort/filter links on the demand list. */
function rec_query_string(array $params): string
{
    return '?' . http_build_query($params);
}

/**
 * Powers the "View Details" dropdown on each Recommended Programs row.
 * NOT an AI call and touches nothing about how matches were computed or
 * verified -- it's the exact same filter the old separate "Program
 * detail" section used (filter the already-built, already-verified
 * $recommendations list down to one program, keeping only the first --
 * i.e. highest-ranked, since $recommendations is pre-sorted -- occurrence
 * of each youth). Pulled out into its own function so it can be called
 * once per visible row instead of once for a single hard-coded
 * "currently selected" program.
 *
 * $allowedYouthIds is the currently filtered youth pool (from the sidebar's
 * Filter Recommendations panel), when given. This still doesn't touch
 * matching or verification -- $recommendations itself is untouched -- it
 * only decides which of the already-verified rows get displayed, the same
 * way the "Recommended Programs" qualified_count already does. Without
 * this, the row's count could say e.g. "2 qualified" under an Age Range
 * filter while the dropdown underneath it still listed every age.
 */
function filter_recommendations_for_program(array $recommendations, string $programName, ?array $allowedYouthIds = null): array
{
    $seenYouthIds = [];
    $filtered = [];
    foreach ($recommendations as $rec) {
        if ($rec['program'] !== $programName) {
            continue;
        }
        if ($allowedYouthIds !== null && !in_array($rec['youth_id'], $allowedYouthIds, true)) {
            continue;
        }
        if (in_array($rec['youth_id'], $seenYouthIds, true)) {
            continue;
        }
        $seenYouthIds[] = $rec['youth_id'];
        $filtered[] = $rec;
    }
    return $filtered;
}

$connectionError = null;
// A fresh analyze attempt redirects to a clean URL right after running
// (see the Post-Redirect-Get block further down) so a page refresh can't
// resubmit ?run=1 and silently trigger another Gemini call / another
// History entry. If that attempt hit an error, it's stashed here for
// exactly one request so it still shows up after the redirect.
if (isset($_SESSION['rec_flash_error'])) {
    $connectionError = $_SESSION['rec_flash_error'];
    unset($_SESSION['rec_flash_error']);
}

// ---- Load everything needed for both the analytics panel and the AI matcher ----
// These 5 reads are all independent of each other (none depends on
// another's result), so instead of waiting for each HTTP round trip to
// finish before starting the next one, fire them all at once and wait
// for the slowest -- same tables, same columns, same filters, same
// result shapes as before, just not queued sequentially. See
// supabase_request_multi() in includes/supabase_client.php.
//
// training_invitations (pending only) lets each candidate card show
// "Invitation pending" instead of an Invite button that would just bounce
// off the one-pending-invite-per-youth rule.
[$youthListRaw, $programsListRaw, $historyRaw, $statsRaw, $invRaw] = supabase_request_multi([
    ['method' => 'GET', 'path' => '/rest/v1/youth_records?select=id,full_name,barangay,age,sex,category,employment_status,skills,interests,auth_user_id&order=full_name.asc&limit=1000', 'headers' => ['Authorization: Bearer ' . $accessToken]],
    ['method' => 'GET', 'path' => '/rest/v1/training_programs?select=id,name,status,slots,start_date&order=name.asc', 'headers' => ['Authorization: Bearer ' . $accessToken]],
    ['method' => 'GET', 'path' => '/rest/v1/youth_training_history?select=youth_id,completed_programs,dropped_programs,ongoing_programs', 'headers' => ['Authorization: Bearer ' . $accessToken]],
    ['method' => 'POST', 'path' => '/rest/v1/rpc/get_dashboard_stats', 'headers' => ['Authorization: Bearer ' . $accessToken], 'body' => []],
    ['method' => 'GET', 'path' => '/rest/v1/training_invitations?select=program_id,youth_id&status=eq.pending', 'headers' => ['Authorization: Bearer ' . $accessToken]],
]);

$youthListResult = supabase_select_shape($youthListRaw);
$youthList = $youthListResult['rows'];
if (!$youthListResult['ok']) {
    $connectionError = $youthListResult['error'];
}

$programsListResult = supabase_select_shape($programsListRaw);
$programsList = $programsListResult['rows'];
if (!$programsListResult['ok'] && $connectionError === null) {
    $connectionError = $programsListResult['error'];
}

// Youth with a login account = youth_records.auth_user_id is set (the same
// link current_youth_id() uses). Read from the youth list itself, so there's
// no extra request and nothing role-dependent that could silently return
// nothing. Youth without one get a disabled Invite button with a hover
// message, never a missing button.
$accountYouthIds = [];
foreach ($youthList as $acc) {
    if (!empty($acc['auth_user_id'])) {
        $accountYouthIds[(string) $acc['id']] = true;
    }
}

// Pending invitations, keyed "programId|youthId" for O(1) lookups in the
// per-candidate cards below. A failed/missing read just means no card
// shows "Invitation pending" -- the server still refuses a duplicate.
$invResult = supabase_select_shape($invRaw);
$pendingInvites = [];
foreach ($invResult['rows'] ?? [] as $invRow) {
    $pendingInvites[$invRow['program_id'] . '|' . $invRow['youth_id']] = true;
}

// Training history, merged into $youthList by id. This comes from the
// summary view in sql/certifications_and_training_history.sql --
// pre-aggregated server-side so this is one lightweight call, not N+1
// queries per youth. (Fetched in the concurrent batch above.)
$historyResult = supabase_select_shape($historyRaw);

$historyById = [];
foreach ($historyResult['rows'] ?? [] as $row) {
    $historyById[$row['youth_id']] = $row;
}
foreach ($youthList as &$y) {
    $y['completed_programs'] = $historyById[$y['id']]['completed_programs'] ?? [];
    $y['dropped_programs'] = $historyById[$y['id']]['dropped_programs'] ?? [];
    $y['ongoing_programs'] = $historyById[$y['id']]['ongoing_programs'] ?? [];
}
unset($y);

// Baseline population stats (reuses the same RPC the main Dashboard uses).
$statsResult = supabase_dashboard_stats_from_rpc_result($statsRaw);
$stats = $statsResult['stats'];

// ---- Options for the "Filter Recommendations" panel, derived from
// whatever categories/barangays actually exist in the data (never a
// hardcoded list, so it never drifts out of sync with real records). ----
$categoryOptions = array_values(array_unique(array_filter(array_map(
    static fn($y) => (string) ($y['category'] ?? ''),
    $youthList
))));
sort($categoryOptions);
$barangayOptions = array_values(array_unique(array_filter(array_map(
    static fn($y) => (string) ($y['barangay'] ?? ''),
    $youthList
))));
sort($barangayOptions);
$ageBracketOptions = ['15-17', '18-20', '21-24', '25-30', '31+'];

// ---- "Filter Recommendations" panel state ----
// Session-persisted so choices survive pagination, View Details, etc.
// "category" / "employment" / "barangay" / "age" / "skills" narrow the
// youth pool behind the free, instant "Recommended Programs" demand list
// and its age chart (via apply_demand_filters() above). None of these ever
// reach the Gemini prompt or the AI-verified pipeline, which keeps
// matching against the full, unfiltered youth population and every
// program exactly as before -- this only ever changes what gets
// displayed afterward.
if (!isset($_SESSION['rec_demand_filters']) || !is_array($_SESSION['rec_demand_filters'])) {
    $_SESSION['rec_demand_filters'] = ['category' => '', 'employment' => '', 'barangay' => '', 'age' => '', 'skills' => '', 'program' => '', 'program_status' => ''];
}
if (isset($_GET['reset_filters'])) {
    $_SESSION['rec_demand_filters'] = ['category' => '', 'employment' => '', 'barangay' => '', 'age' => '', 'skills' => '', 'program' => '', 'program_status' => ''];
}
if (isset($_GET['apply_filters'])) {
    $_SESSION['rec_demand_filters'] = [
        'category' => (string) ($_GET['filter_category'] ?? ''),
        'employment' => (string) ($_GET['filter_employment'] ?? ''),
        'barangay' => (string) ($_GET['filter_barangay'] ?? ''),
        'age' => (string) ($_GET['filter_age'] ?? ''),
        'skills' => trim((string) ($_GET['filter_skills'] ?? '')),
        'program' => (string) ($_GET['filter_program'] ?? ''),
        'program_status' => (string) ($_GET['filter_program_status'] ?? ''),
    ];
}
$demandFilters = $_SESSION['rec_demand_filters'];
// Backfills sessions saved before "program_status" existed, so an older
// session self-heals instead of an undefined-key notice below.
if (!isset($demandFilters['program_status'])) {
    $demandFilters['program_status'] = '';
}
$filteredYouthList = apply_demand_filters($youthList, $demandFilters);
$demandFiltersActive = array_filter($demandFilters, static function ($v) {
    return is_array($v) ? !empty($v) : $v !== '';
});

// ---- "Recommended Programs" demand ranking (free, instant, no AI) ----
// Reuses program_keywords()/keyword_overlap_from_words() exactly as they
// always worked; the only difference from the original implementation is
// that it now scores against $filteredYouthList (narrowed by the Filter
// Recommendations panel above) instead of the unfiltered population, and
// additionally tracks which keywords actually matched so each row can show
// its "Matched skills" chips. "Demand" here is literally how many of the
// (filtered) youth pool have skills/interests connecting to that program --
// that's why the program with the most matching youth is the one ranked #1.
$programsForRanking = $programsList;
if ($demandFilters['program'] !== '') {
    $programsForRanking = array_values(array_filter($programsForRanking, static fn($p) => (string) $p['id'] === $demandFilters['program']));
}
// "Uncompleted" = anything other than Completed (Upcoming/Active/Inactive)
// -- the practical distinction a focal person cares about here is "can I
// still do something with this program" vs. "this one's already done."
if ($demandFilters['program_status'] === 'completed') {
    $programsForRanking = array_values(array_filter($programsForRanking, static fn($p) => ($p['status'] ?? '') === 'Completed'));
} elseif ($demandFilters['program_status'] === 'uncompleted') {
    $programsForRanking = array_values(array_filter($programsForRanking, static fn($p) => ($p['status'] ?? '') !== 'Completed'));
}


$programRanking = [];
foreach ($programsForRanking as $p) {
    $qualifiedCount = 0;
    $osyQualified = 0;
    $programWords = program_keywords($p['name']); // parsed once per program, not once per youth
    $matchedWordFreq = [];
    foreach ($filteredYouthList as $y) {
        $combined = ($y['skills'] ?? '') . ' ' . ($y['interests'] ?? '');
        $overlap = keyword_overlap_from_words($programWords, $combined);
        if ($overlap > 0) {
            $qualifiedCount++;
            if (($y['category'] ?? '') === 'OSY') {
                $osyQualified++;
            }
            $lowerCombined = strtolower($combined);
            foreach ($programWords as $w) {
                if (stripos($lowerCombined, $w) !== false) {
                    $matchedWordFreq[$w] = ($matchedWordFreq[$w] ?? 0) + 1;
                }
            }
        }
    }
    arsort($matchedWordFreq);
    $programRanking[] = [
        'id' => $p['id'],
        'name' => $p['name'],
        'status' => $p['status'],
        'slots' => (int) $p['slots'],
        'start_date' => $p['start_date'] ?? null,
        'qualified_count' => $qualifiedCount,
        'osy_qualified' => $osyQualified,
        'matched_words' => array_keys($matchedWordFreq),
    ];
}
usort($programRanking, static fn($a, $b) => $b['qualified_count'] <=> $a['qualified_count']);

// ---- AI-verified matching across ALL programs and ALL youth at once ----
// One button ("Analyze Recommended Programs") runs a single AI-verified pass
// over the whole dataset and returns the strongest youth-program matches
// overall.
//
// NOTHING IN THIS BLOCK IS TOUCHED BY THE "VIEW DETAILS" CHANGE FURTHER
// DOWN -- View Details only reads $recommendations after it's built here;
// it never changes how it's computed.
$recommendations = null;

if ($runAnalysis) {
    if (empty($youthList)) {
        $connectionError = 'No youth records exist yet to match against.';
    } elseif (empty($programsList)) {
        $connectionError = 'No training programs exist yet to match against.';
    } else {
        $programsByName = [];
        foreach ($programsList as $p) {
            $programsByName[$p['name']] = $p;
        }

        // Pre-filter: for each program, build a ranked candidate pool using
        // keyword overlap as a SORT HINT only -- not a hard gate. The old
        // "if ($score > 0)" gate is intentionally removed: a youth with
        // "cooking" skills scores 0 for "Food Processing Livelihood" (no
        // shared word) and would have been silently dropped before Gemini
        // ever saw them. Now ALL youth are included for every program,
        // sorted so keyword-matching ones float to the top (higher priority
        // in the cap), but zero-score youth -- who may be semantically
        // relevant -- are still in the pool for Gemini to judge.
        $globalCandidates = [];
        foreach ($programsList as $p) {
            $scored = [];
            $programWords = program_keywords($p['name']); // parsed once per program, not once per youth
            foreach ($youthList as $y) {
                $combined = ($y['skills'] ?? '') . ' ' . ($y['interests'] ?? '');
                $score = keyword_overlap_from_words($programWords, $combined);
                // No gate -- include everyone; 0-score youth still reach Gemini.
                $scored[] = ['youth' => $y, 'score' => $score];
            }
            // Sort: keyword-matching youth first (Gemini sees the strongest
            // hints first), zero-overlap youth after (Gemini still considers them
            // for semantic fit, e.g. "cooking" -> "Food Processing Livelihood").
            usort($scored, static fn($a, $b) => $b['score'] <=> $a['score']);
            // Take top 10 per program (was 15) -- still wide enough for
            // semantic (word-dissimilar) matches to surface, while trimming
            // prompt size for a faster, less timeout-prone Gemini call.
            foreach (array_slice($scored, 0, 10) as $s) {
                $globalCandidates[] = ['program' => $p, 'youth' => $s['youth'], 'score' => $s['score']];
            }
        }
        // Deduplicate -- same youth can appear for multiple programs; keep
        // every pairing but cap the total lines sent to Gemini to avoid
        // token limit issues (and, in practice, to keep the call fast enough
        // not to time out). Pairs with higher keyword overlap stay in.
        usort($globalCandidates, static fn($a, $b) => $b['score'] <=> $a['score']);
        $globalCandidates = array_slice($globalCandidates, 0, 120);

        if (empty($globalCandidates)) {
            $connectionError = 'No youth records or training programs found to analyze.';
        } else {
            $youthById = [];
            $lines = [];
            foreach ($globalCandidates as $c) {
                $p = $c['program'];
                $y = $c['youth'];
                $youthById[$y['id']] = $y;
                $lines[] = sprintf(
                    '- program: %s (status: %s) | youth_id: %s | %s | age %d | %s | %s | %s | employment: %s | skills: %s | interests: %s | completed: %s',
                    $p['name'], $p['status'] ?? 'Upcoming', $y['id'], $y['full_name'], (int) $y['age'], $y['sex'] ?? '', $y['category'] ?? '', $y['barangay'] ?? '',
                    $y['employment_status'] ?? '',
                    ($y['skills'] ?? '') !== '' ? $y['skills'] : 'none',
                    ($y['interests'] ?? '') !== '' ? $y['interests'] : 'none',
                    !empty($y['completed_programs']) ? implode('; ', $y['completed_programs']) : 'none'
                );
            }

            $prompt = "You are helping a Philippine municipal social welfare office (MSWDO) find the best "
                . "youth-to-program matches across its ENTIRE livelihood/skills training portfolio.\n\n"
                . "CRITICAL -- SEMANTIC UNDERSTANDING REQUIRED, NOT JUST WORD MATCHING:\n"
                . "You must match skills to programs based on real-world meaning and field relationships, "
                . "NOT just whether the same words appear in both. A youth with cooking skills is a strong "
                . "candidate for food processing programs even though 'cooking' and 'food processing' share "
                . "no exact words. Apply the same reasoning to all fields. Common examples:\n"
                . "- cooking / baking / food preparation -> Food Processing, Bread and Pastry, Catering\n"
                . "- sewing / dressmaking / tailoring -> Garments NC II, Dressmaking, Fashion Design\n"
                . "- carpentry / woodworking / construction -> Furniture Making, Cabinet Making, Construction NC\n"
                . "- electrician / wiring -> Electrical Installation NC II\n"
                . "- farming / agriculture / gardening -> Organic Farming, Crop Production\n"
                . "- beauty / hair / salon / nails -> Beauty Care NC II, Hairdressing\n"
                . "- welding / metal / fabrication -> Welding NC I or II\n"
                . "- driving / mechanic / automotive -> Automotive Servicing NC II\n"
                . "These are examples only -- apply the same semantic reasoning to every skill and program "
                . "in the data below, even ones not listed here.\n\n"
                . "Ranking rules:\n"
                . "- Only include a pairing if there is a genuine, real-world connection you could defend "
                . "to a caseworker in one concrete sentence. If a candidate's skills and interests "
                . "have NO meaningful connection to a program, leave that pairing out of "
                . "the results entirely -- do not invent, stretch, or force a tenuous link just to give "
                . "them a score. It is normal, and expected, for most candidates in the pool below to have "
                . "zero genuine matches and be excluded from the result entirely.\n"
                . "- Example of what NOT to do: do not connect carpentry to organic farming, welding to "
                . "food processing, or cooking to crop production. Being generically 'a livelihood skill' "
                . "is not a connection -- the actual craft, material, or knowledge must genuinely transfer "
                . "from the skill to the program's subject matter.\n"
                . "- Prioritize OSY youth positively when relevant, but only among genuine matches.\n"
                . "- Prioritize unemployed youth (including unemployed ISY) over employed when otherwise comparable.\n"
                . "- A youth may appear for multiple programs if they genuinely fit multiple fields.\n"
                . "- Use match_percent to reflect the real strength of fit: 70-100 for a direct, obvious "
                . "match; 40-69 for a solid but partial fit (e.g. a closely adjacent skill); 15-39 only for "
                . "a real, minor connection you can concretely explain in one sentence. A pairing with no "
                . "real connection should be omitted, never scored low just to include it.\n\n"
                . "Programs and candidate youth:\n" . implode("\n", $lines) . "\n\n"
                . "Return a JSON array covering the best youth-program pairs, ranked strongest first, "
                . "at most 30 entries -- return FEWER than 30 if fewer than 30 pairings have a genuine "
                . "connection. Never pad the list with forced or invented matches just to reach this "
                . "number; an empty or short array is a correct answer if that's what the data supports. "
                . "Each entry must be an object with exactly these keys:\n"
                . "\"program_name\" (copied exactly from the program field above),\n"
                . "\"youth_id\" (copied exactly from the youth_id field above),\n"
                . "\"match_percent\" (integer 0-100, using SEMANTIC reasoning -- a cooking skill matching "
                . "a food processing program should score high even with zero word overlap),\n"
                . "\"matched_skills\" (exact substrings verbatim from that youth's skills field that are "
                . "relevant -- include conceptually related skills even if words differ),\n"
                . "\"matched_interests\" (exact substrings verbatim from that youth's interests; empty if none),\n"
                . "\"category_relevant\" (true only if OSY/ISY classification meaningfully affects the fit),\n"
                . "\"employment_relevant\" (true only if employment status meaningfully affects the fit),\n"
                . "\"explanation\" (ONE sentence for a caseworker explaining the semantic connection -- "
                . "e.g. 'Cooking skills are directly applicable to bread and pastry production.' or "
                . "'Recommended because sewing experience aligns with garments and dressmaking programs.').\n"
                . "CRITICAL: matched_* arrays must be exact substrings literally from the data above. "
                . "program_name and youth_id must exactly match entries above. "
                . "If nothing has any relevance return []. Respond with ONLY the JSON array.";


            $result = gemini_generate($prompt);

            if (!$result['ok']) {
                $connectionError = $result['error'];
            } else {
                $parsed = json_decode($result['text'], true);
                if (!is_array($parsed)) {
                    $connectionError = 'Gemini\'s response could not be understood. Try again.';
                } else {
                $recommendations = [];
                foreach ($parsed as $entry) {
                    if (!is_array($entry) || !isset($entry['youth_id'], $entry['program_name'])) {
                        continue;
                    }
                    if (!isset($youthById[$entry['youth_id']]) || !isset($programsByName[$entry['program_name']])) {
                        continue;
                    }
                    $y = $youthById[$entry['youth_id']];
                    $programName = (string) $entry['program_name'];
                    $skillsText = (string) ($y['skills'] ?? '');
                    $interestsText = (string) ($y['interests'] ?? '');

                    // Cross-check every claim against the real record before trusting
                    // it -- same verification discipline as before, it just now backs
                    // the AI-written explanation sentence (below) instead of a
                    // hardcoded bullet list. Unverifiable claims are dropped and can
                    // never appear in the fallback sentence either.
                    $verifiedFacts = [];
                    $verifiedSkillOrInterest = false;
                    foreach ((array) ($entry['matched_skills'] ?? []) as $claim) {
                        $claim = trim((string) $claim);
                        if ($claim !== '' && $skillsText !== '' && stripos($skillsText, $claim) !== false) {
                            $verifiedFacts[] = 'the listed skill "' . $claim . '"';
                            $verifiedSkillOrInterest = true;
                        }
                    }
                    foreach ((array) ($entry['matched_interests'] ?? []) as $claim) {
                        $claim = trim((string) $claim);
                        if ($claim !== '' && $interestsText !== '' && stripos($interestsText, $claim) !== false) {
                            $verifiedFacts[] = 'a stated interest in "' . $claim . '"';
                            $verifiedSkillOrInterest = true;
                        }
                    }

                    // Require a genuine, verified skill or interest connection --
                    // OSY category or employment status alone are
                    // not a skills match and shouldn't get someone recommended.
                    // Semantic matches still count (e.g. "cooking" for a food
                    // processing program), as long as the claimed skill/interest is
                    // really present, verbatim, in that youth's own record.
                    if (!$verifiedSkillOrInterest) {
                        continue;
                    }

                    if (!empty($entry['category_relevant'])) {
                        $verifiedFacts[] = 'their ' . $y['category'] . ' classification';
                    }
                    if (!empty($entry['employment_relevant'])) {
                        $verifiedFacts[] = 'their employment status (' . $y['employment_status'] . ')';
                    }

                    // The model writes the actual "why this match" sentence; we only
                    // assemble a fallback from verified facts if it left the field
                    // blank, so the caseworker never sees an empty explanation.
                    $explanation = trim((string) ($entry['explanation'] ?? ''));
                    if ($explanation === '') {
                        $explanation = 'Matched on ' . implode(', ', $verifiedFacts) . '.';
                    }

                    $employmentStatus = (string) ($y['employment_status'] ?? '');
                    // "Not employed" (anything other than exactly "Employed" --
                    // Unemployed, Underemployed, Student, etc.) is prioritized below,
                    // regardless of OSY/ISY classification.
                    $isUnemployed = strcasecmp(trim($employmentStatus), 'Employed') !== 0;
                    $isOsy = ($y['category'] ?? '') === 'OSY';
                    $category = (string) ($y['category'] ?? '');

                    // Deterministic priority boost on top of Gemini's semantic score.
                    // The prompt only asks the model to "prioritize... when relevant,"
                    // which isn't reliable enough to actually move match_percent on
                    // its own -- this adds a fixed, auditable bump instead: +10 for
                    // OSY, +5 for not-currently-employed, stacking for youth who are
                    // both, so priority candidates consistently rank and score higher.
                    $baseMatchPercent = max(0, min(100, (int) ($entry['match_percent'] ?? 0)));
                    $priorityBoost = ($isOsy ? 10 : 0) + ($isUnemployed ? 5 : 0);
                    $matchPercent = min(100, $baseMatchPercent + $priorityBoost);
                    if ($priorityBoost > 0) {
                        $boostReason = $isOsy && $isUnemployed ? 'OSY + unemployed status' : ($isOsy ? 'OSY status' : 'unemployed status');
                        $explanation .= ' (Priority-boosted +' . $priorityBoost . '% for ' . $boostReason . '.)';
                    }

                    // Six-tier priority (see priority_tier() above) -- used below to
                    // break ties when two candidates land on the exact same
                    // match_percent, and shown on each card so staff can see WHY
                    // one candidate outranks another at the same percentage instead
                    // of it looking arbitrary.
                    $tier = priority_tier($category, $isUnemployed);

                    $recommendations[] = [
                        'label' => $y['full_name'],
                        'program' => $programName,
                        'meta' => (int) $y['age'] . ' yrs · ' . ($y['sex'] ?? '—') . ' · ' . ($y['barangay'] ?? '—') . ' · ' . ($employmentStatus !== '' ? $employmentStatus : '—'),
                        'match_percent' => $matchPercent,
                        'base_match_percent' => $baseMatchPercent,
                        'explanation' => $explanation,
                        'initials' => initials($y['full_name']),
                        'is_osy' => $isOsy,
                        'is_unemployed' => $isUnemployed,
                        'category' => $category,
                        'priority_rank' => $tier['rank'],
                        'priority_label' => $tier['label'],
                        'skills' => $skillsText,
                        'age' => (int) $y['age'],
                        'barangay' => $y['barangay'] ?? '—',
                        'employment_status' => $employmentStatus !== '' ? $employmentStatus : '—',
                        'youth_id' => $y['id'],
                    ];
                }
                // Rank by match_percent first; ties are broken by the six-tier
                // priority table (priority_tier()) instead of the old two-flag
                // (is_osy, is_unemployed) comparison -- that only distinguished 4
                // combinations and silently treated a "Graduated" youth the same
                // as ISY. priority_rank is a single, total ordering across all six
                // tiers (plus a last-place fallback for anything unrecognized), so
                // every tie now resolves the same, deterministic way.
                usort($recommendations, static function ($a, $b) {
                    if ($a['match_percent'] !== $b['match_percent']) {
                        return $b['match_percent'] <=> $a['match_percent'];
                    }
                    return $a['priority_rank'] <=> $b['priority_rank'];
                });

                // Batch the audit-log insert into ONE request instead of one HTTP
                // round trip per recommendation. With up to 30 recommendations, the
                // old per-row loop meant up to 30 sequential calls to Supabase --
                // AFTER Gemini had already responded -- each blocking the page from
                // rendering. PostgREST (Supabase's REST API) accepts an array of rows
                // in a single POST and inserts them all at once, so this makes the
                // exact same inserts, just in 1 round trip instead of up to 30.
                if (!empty($recommendations)) {
                    $logRows = [];
                    foreach ($recommendations as $rec) {
                        $logRows[] = [
                            'mode' => 'all_data', 'youth_id' => $rec['youth_id'], 'program_name' => $rec['program'],
                            'match_percent' => $rec['match_percent'], 'created_by' => $userId,
                        ];
                    }
                    supabase_insert($accessToken, 'recommendation_log', $logRows);
                }
                }
            }
        }
    }
}

// ---- History: persisted in recommendation_analysis_runs so it survives
// logout/login, tied to the account that ran it (created_by) instead of
// the browser session. Doesn't touch the matching, verification, or
// scoring logic above -- purely additive. If this request just produced
// a fresh result, save it as a new run. Either way, fetch this user's 10
// most recent runs (RLS scopes this to THEIR OWN runs only) to power the
// History list and, if requested, show whichever run was picked
// (?history_run=<id>) or default to the most recent one.
if ($recommendations !== null) {
    // Failure here doesn't block anything -- this run's results still
    // show on THIS page load either way (from $recommendations already
    // in memory); it just wouldn't be saved to History if the insert
    // failed. Same "don't block on this" philosophy the audit-log insert
    // above already uses.
    supabase_insert($accessToken, 'recommendation_analysis_runs', [[
        'created_by' => $userId,
        'recommendations' => json_encode($recommendations),
    ]]);
}

$historyRunsResult = supabase_select(
    $accessToken, 'recommendation_analysis_runs',
    'select=id,recommendations,created_at&created_by=eq.' . urlencode((string) $userId) . '&order=created_at.desc&limit=10'
);
$historyRuns = [];
if ($historyRunsResult['ok']) {
    foreach ($historyRunsResult['rows'] as $row) {
        $decodedRecs = json_decode($row['recommendations'], true);
        if (is_array($decodedRecs)) {
            $historyRuns[] = [
                'id' => $row['id'],
                'recommendations' => $decodedRecs,
                'generated_at' => strtotime($row['created_at']),
            ];
        }
    }
} elseif ($connectionError === null) {
    $connectionError = $historyRunsResult['error'];
}

$recommendationsGeneratedAt = null;
$recommendationsFromHistory = false;
$recommendationsHistoryRunId = null;
if ($recommendations !== null) {
    // Just ran -- the run we just inserted should now be the first
    // (most recent) entry after the re-fetch above.
    if (!empty($historyRuns)) {
        $recommendationsGeneratedAt = $historyRuns[0]['generated_at'];
        $recommendationsHistoryRunId = $historyRuns[0]['id'];
    } else {
        $recommendationsGeneratedAt = time();
    }
} else {
    $requestedRunId = (string) ($_GET['history_run'] ?? '');
    $selectedRun = null;
    foreach ($historyRuns as $run) {
        if ($requestedRunId !== '' && (string) $run['id'] === $requestedRunId) {
            $selectedRun = $run;
            break;
        }
    }
    if ($selectedRun === null) {
        $selectedRun = $historyRuns[0] ?? null; // default to most recent
    }
    if ($selectedRun !== null) {
        $recommendations = $selectedRun['recommendations'];
        $recommendationsGeneratedAt = $selectedRun['generated_at'];
        $recommendationsFromHistory = true;
        $recommendationsHistoryRunId = $selectedRun['id'];
    }
}

// ---- Post-Redirect-Get: this request just ran a fresh analysis (or
// tried to). Redirect to a clean URL before any HTML is sent so the
// browser's address bar no longer has ?run=1 in it -- refreshing the
// resulting page just reloads the History run saved above (or, on
// failure, reloads whatever was last saved) instead of silently firing
// another Gemini call and adding another duplicate History entry every
// time the page is reloaded. Any error is preserved across the redirect
// via the one-time flash consumed near the top of the file.
if ($runAnalysis) {
    if ($connectionError !== null) {
        $_SESSION['rec_flash_error'] = $connectionError;
    }
    $redirectQuery = $recommendationsHistoryRunId !== null ? '?history_run=' . urlencode((string) $recommendationsHistoryRunId) : '';
    header('Location: ' . strtok($_SERVER['REQUEST_URI'], '?') . $redirectQuery);
    exit;
}

// ---- Distinct-youth counts per program, from the verified $recommendations ----
// Computed once and reused in two places below: (1) to decide which
// (up to 5) programs get their own "top livelihood training" table -- and
// in what order -- and (2) to refresh the "Recommended Programs" demand
// list further down with AI-verified numbers instead of the frozen
// keyword estimate.
$aiVerifiedByProgram = [];
if ($recommendations !== null) {
    foreach ($recommendations as $rec) {
        $pname = $rec['program'];
        if (!isset($aiVerifiedByProgram[$pname])) {
            $aiVerifiedByProgram[$pname] = ['youth_ids' => [], 'osy_ids' => []];
        }
        if (!in_array($rec['youth_id'], $aiVerifiedByProgram[$pname]['youth_ids'], true)) {
            $aiVerifiedByProgram[$pname]['youth_ids'][] = $rec['youth_id'];
            if ($rec['is_osy']) {
                $aiVerifiedByProgram[$pname]['osy_ids'][] = $rec['youth_id'];
            }
        }
    }
}

// ---- Refresh the demand ranking with AI-verified counts once analysis has run ----
// $programRanking above is built with free, instant keyword overlap --
// useful as a default/starting view, but on its own it never changes no
// matter how many times "Analyze Recommended Programs" is run. Once real
// AI data exists for a program, replace that program's count with the
// actual number of distinct youth Gemini found a genuine, verified
// connection for.
//
// BUG FIX: this used to count every AI-verified youth for a program
// regardless of the "Filter Recommendations" sidebar, so as soon as one
// analysis had ever been run, Category/Employment/Barangay/Age/Skills
// filters stopped visibly changing anything -- the AI-verified number
// silently replaced the filtered one every time. It's still the same
// verified youth ids Gemini found (nothing about matching or verification
// changes here), but now only the ones who are ALSO in the currently
// filtered youth pool get counted, so the filters actually affect what's
// on screen again.
$filteredYouthIds = array_column($filteredYouthList, 'id');
$rankingVerifiedByProgram = $aiVerifiedByProgram;
$aiVerifiedProgramNames = array_keys($rankingVerifiedByProgram);
$usingAiRanking = !empty($rankingVerifiedByProgram);
foreach ($programRanking as &$row) {
    if (in_array($row['name'], $aiVerifiedProgramNames, true)) {
        $verified = $rankingVerifiedByProgram[$row['name']];
        $verifiedIdsInFilter = array_intersect($verified['youth_ids'], $filteredYouthIds);
        $verifiedOsyIdsInFilter = array_intersect($verified['osy_ids'], $filteredYouthIds);
        $row['qualified_count'] = count($verifiedIdsInFilter);
        $row['osy_qualified'] = count($verifiedOsyIdsInFilter);
        $row['ai_verified'] = true;
    } else {
        $row['ai_verified'] = false;
    }
}
unset($row);
if ($usingAiRanking) {
    usort($programRanking, static fn($a, $b) => $b['qualified_count'] <=> $a['qualified_count']);
}

// ---- User-selected sort for the "Recommended Programs" list ----
// Defaulting to 'demand_desc' reproduces exactly the ordering the ranking
// already had above, so this is purely additive on top of it.
$sortBy = (string) ($_GET['sort'] ?? ($_SESSION['rec_demand_sort'] ?? 'demand_desc'));
if (!in_array($sortBy, ['demand_desc', 'demand_asc', 'name_asc'], true)) {
    $sortBy = 'demand_desc';
}
$_SESSION['rec_demand_sort'] = $sortBy;
if ($sortBy === 'demand_asc') {
    usort($programRanking, static fn($a, $b) => $a['qualified_count'] <=> $b['qualified_count']);
} elseif ($sortBy === 'name_asc') {
    usort($programRanking, static fn($a, $b) => strcasecmp($a['name'], $b['name']));
}

// ---- Pagination for the "Recommended Programs" list (5 per page) ----
$demandPoolSize = count($filteredYouthList) > 0 ? count($filteredYouthList) : max(1, count($youthList));
$perPage = 5;
$totalProgramsCount = count($programRanking);
$totalPages = max(1, (int) ceil($totalProgramsCount / $perPage));
$currentPage = isset($_GET['page']) ? max(1, min($totalPages, (int) $_GET['page'])) : 1;
$pagedPrograms = array_slice($programRanking, ($currentPage - 1) * $perPage, $perPage);

// Age-bracket buckets, for the "Recommended candidates by age" bar chart --
// now shown inside the "Recommended Programs" panel itself, only once an
// analysis has actually been run (see the chart markup further down).
$ageBucketLabels = ['15-17', '18-20', '21-24', '25-30', '31+'];
$ageBuckets = array_fill_keys($ageBucketLabels, 0);
if ($recommendations !== null) {
    // $recommendations has one row per youth-PROGRAM pair, so a youth who fits
    // three programs appears three times. This chart is about people, so each
    // youth is counted ONCE, in their age bracket (the bar totals now add up to
    // the number of distinct recommended youth, not the number of pairings).
    $countedYouthIds = [];
    foreach ($recommendations as $rec) {
        $yid = (string) ($rec['youth_id'] ?? '');
        if ($yid === '' || isset($countedYouthIds[$yid]) || !isset($rec['age'])) {
            continue;
        }
        $countedYouthIds[$yid] = true;
        $ageBuckets[age_bucket((int) $rec['age'])]++;
    }
}

// ---- Pie chart: distinct AI-verified participants per program ----
// Purely a display aggregate on top of the already-built $recommendations /
// $aiVerifiedByProgram -- no new matching, scoring, or verification here.
// Counts each program's distinct verified youth, intersected with the
// current Filter Recommendations selection (same convention the demand
// list refresh above already uses) so the chart matches what's on screen.
$programParticipantLabels = [];
$programParticipantValues = [];
if ($recommendations !== null && !empty($aiVerifiedByProgram)) {
    $participantCounts = [];
    foreach ($aiVerifiedByProgram as $pname => $verified) {
        $count = count(array_intersect($verified['youth_ids'], $filteredYouthIds));
        if ($count > 0) {
            $participantCounts[$pname] = $count;
        }
    }
    arsort($participantCounts);
    $programParticipantLabels = array_keys($participantCounts);
    $programParticipantValues = array_values($participantCounts);
}

$activeNav = 'recommend';
$subtitle = $recommendations !== null ? 'Most recommended youth-program matches, across all data' : 'AI-powered matching to connect youth with the right training and livelihood programs';
dashboard_header('recommend', 'Recommendations', $subtitle, ['/dashboard/youth_recommend.css']);
?>

<!-- Loading overlay -->
<div class="rec-loading-overlay" id="rec-loading-overlay">
  <div class="rec-loading-ring">
    <span class="rec-loading-icon" id="rec-loading-icon">
      <svg width="34" height="34" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"><circle cx="8.5" cy="8.5" r="5.5"/><line x1="16" y1="16" x2="12.5" y2="12.5"/></svg>
    </span>
  </div>
  <p class="rec-loading-text" id="rec-loading-text">Scanning youth records&hellip;</p>
  <div class="rec-loading-dots"><span></span><span></span><span></span></div>
  <p class="rec-loading-sub">AI matching in progress &mdash; usually takes a few seconds</p>
</div>

<?php if ($connectionError): ?>
  <div class="panel" style="border-color:#f3c6c6; background:#fbe9eb; margin-bottom:1.5rem;">
    <p style="margin:0; font-size:0.85rem; color:#a90f21;"><strong>Heads up:</strong> <?= htmlspecialchars($connectionError) ?></p>
  </div>
<?php endif; ?>

<!-- ===== HERO BANNER ===== -->
<div class="rec-hero">
  <div class="rec-hero-icon">
    <svg width="30" height="30" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"><circle cx="10" cy="10" r="8"/><circle cx="10" cy="10" r="4.2"/><circle cx="10" cy="10" r="0.6" fill="currentColor"/></svg>
  </div>
  <div class="rec-hero-copy">
    <h1>Youth Recommendation</h1>
    <p class="rec-hero-lead">AI-powered matching to connect youth with the right training and livelihood programs.</p>
    <p class="rec-hero-sub">Based on the youth's skills, interests, profile, and program demand.</p>
  </div>
  <div class="rec-hero-tagline">
    <span>Right Skills</span>
    <span>Right Program</span>
    <span>Brighter Future</span>
  </div>
</div>

<!-- ===== STAT CARDS ===== -->
<div class="stat-grid" style="margin-bottom:1.25rem;">
  <div class="stat-card">
    <div class="stat-card-head"><span>Total Youth</span><span class="stat-icon blue"><svg width="18" height="18" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"><circle cx="7" cy="6" r="2.6"/><circle cx="14" cy="7" r="2.1"/><path d="M2.5 17c0-3 2-4.8 4.5-4.8s4.5 1.8 4.5 4.8M12.2 12.6c2 .3 3.3 1.8 3.3 4.1"/></svg></span></div>
    <p class="stat-value"><?= number_format((int) $stats['total']) ?></p>
    <p class="stat-foot">All registered</p>
  </div>
  <div class="stat-card">
    <div class="stat-card-head"><span>Out-of-School (OSY)</span><span class="stat-icon green"><svg width="18" height="18" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"><circle cx="8" cy="6.5" r="3"/><path d="M3 17c0-3 2.2-5 5-5s5 2 5 5"/></svg></span></div>
    <p class="stat-value"><?= number_format((int) $stats['osy']) ?></p>
    <p class="stat-foot"><?= $stats['total'] > 0 ? round($stats['osy'] / $stats['total'] * 100) : 0 ?>% of total</p>
  </div>
  <div class="stat-card">
    <div class="stat-card-head"><span>Employed</span><span class="stat-icon purple"><svg width="18" height="18" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"><circle cx="10" cy="10" r="7.5"/><path d="M6.5 10.3l2.3 2.3 4.7-5"/></svg></span></div>
    <p class="stat-value"><?= number_format((int) $stats['employed']) ?></p>
    <p class="stat-foot"><?= $stats['total'] > 0 ? round($stats['employed'] / $stats['total'] * 100) : 0 ?>% of total</p>
  </div>
  <div class="stat-card">
    <div class="stat-card-head"><span>Active Programs</span><span class="stat-icon blue"><svg width="18" height="18" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"><rect x="2.5" y="7" width="15" height="9" rx="1.3"/></svg></span></div>
    <p class="stat-value"><?= number_format((int) $stats['active_programs']) ?></p>
    <p class="stat-foot">Currently running</p>
  </div>
</div>

<!-- ===== MAIN 2-COLUMN LAYOUT ===== -->
<div class="rec-layout">
  <div class="rec-main">

    <!-- ===== RECOMMENDED PROGRAMS (primary panel) ===== -->
    <div class="panel rec-programs-panel">
      <div class="rec-programs-head">
        <div class="rec-programs-head-title">
          <span class="rec-flame">🔥</span>
          <div>
            <p class="panel-title" style="margin-bottom:0.15rem;">Recommended Programs</p>
            <p class="panel-sub" style="margin:0;">Based on youth skills and interests — high-demand programs are prioritized.</p>
          </div>
        </div>
        <div class="rec-programs-head-actions">
          <form method="get" class="rec-ai-trigger" style="margin:0;">
            <button type="submit" name="run" value="1" class="yr-btn yr-btn-primary rec-analyze-btn">
              <svg width="15" height="15" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" style="margin-right:0.35rem;"><path d="M10 2l1.4 4.2L16 8l-4.6 1.8L10 14l-1.4-4.2L4 8l4.6-1.8z"/></svg>
              Analyze Recommended Programs
            </button>
          </form>
          <button type="button" class="rec-history-btn-sm" data-toggle-panel="analysis-history-panel" aria-expanded="false">
            <svg width="14" height="14" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><circle cx="10" cy="10" r="7.5"/><path d="M10 5.5V10l3 2"/></svg>
            History
          </button>
        </div>
      </div>

      <div class="rec-history-panel" id="analysis-history-panel" hidden>
        <?php if (empty($historyRuns)): ?>
          <p class="rec-history-empty">No saved analyses yet. Run <strong>Analyze Recommended Programs</strong> above to start building history.</p>
        <?php else: ?>
          <ul class="rec-history-list">
            <?php foreach ($historyRuns as $run): ?>
              <li>
                <a href="?history_run=<?= htmlspecialchars((string) $run['id']) ?>" class="rec-history-item<?= ($activeResultMode === 'analysis' && (string) $run['id'] === (string) $recommendationsHistoryRunId) ? ' is-active' : '' ?>">
                  <span class="rec-history-item-main">
                    <span class="rec-history-item-date"><?= htmlspecialchars(date('M j, Y · g:i A', $run['generated_at'])) ?></span>
                    <span class="rec-history-item-meta"><?= count($run['recommendations']) ?> match<?= count($run['recommendations']) === 1 ? '' : 'es' ?></span>
                  </span>
                  <?php if ($activeResultMode === 'analysis' && (string) $run['id'] === (string) $recommendationsHistoryRunId): ?><span class="rec-history-item-badge">Showing</span><?php endif; ?>
                </a>
              </li>
            <?php endforeach; ?>
          </ul>
        <?php endif; ?>
      </div>

      <!-- Charts live at the TOP of the table now, right above the sort/list
           controls, so they read as a summary of the AI-verified results
           before you scan the rows below. Hidden until an analysis has
           actually produced results -- same gating the age chart always used. -->
      <?php if ($recommendations !== null && !empty($recommendations)): ?>
        <div class="rec-charts-row">
          <div class="rec-chart-card">
            <p class="panel-title" style="margin:0 0 0.15rem;">Recommended candidates by age</p>
            <p class="panel-sub" style="margin:0 0 0.5rem;">How many AI-verified candidates fall in each age bracket</p>
            <div class="rec-chart-wrap rec-chart-wrap-sm"><canvas id="age-distribution-chart"></canvas></div>
          </div>
          <div class="rec-chart-card">
            <p class="panel-title" style="margin:0 0 0.15rem;">Participants per program</p>
            <p class="panel-sub" style="margin:0 0 0.5rem;">Distinct AI-verified candidates recommended for each program</p>
            <?php if (empty($programParticipantLabels)): ?>
              <div class="rec-chart-empty"><p>No AI-verified participants match your current filters.</p></div>
            <?php else: ?>
              <div class="rec-chart-wrap rec-chart-wrap-sm"><canvas id="program-participants-chart"></canvas></div>
            <?php endif; ?>
          </div>
        </div>
        <script src="/dashboard/vendor/chart.umd.min.js"></script>
        <script>
          (function () {
            var ageCtx = document.getElementById('age-distribution-chart');
            var programCtx = document.getElementById('program-participants-chart');
            if (!ageCtx && !programCtx) { return; }
            if (typeof window.Chart === 'undefined') {
              [ageCtx, programCtx].forEach(function (ctx) {
                if (!ctx) { return; }
                var n = document.createElement('p');
                n.textContent = 'Chart library failed to load. Check that /dashboard/vendor/chart.umd.min.js is deployed.';
                n.style.cssText = 'font-size:0.8rem;color:#a90f21;margin:0;';
                ctx.replaceWith(n);
              });
              return;
            }
            Chart.defaults.font.family = "'Public Sans', sans-serif";
            Chart.defaults.color = '#5b6472';

            if (ageCtx) {
              var barGradient = ageCtx.getContext('2d').createLinearGradient(0, 0, 0, 200);
              barGradient.addColorStop(0, '#0038a8');
              barGradient.addColorStop(1, '#274b9c');
              new Chart(ageCtx, {
                type: 'bar',
                data: {
                  labels: <?= json_encode($ageBucketLabels) ?>,
                  datasets: [{
                    label: 'Candidates',
                    data: [<?= (int) $ageBuckets['15-17'] ?>, <?= (int) $ageBuckets['18-20'] ?>, <?= (int) $ageBuckets['21-24'] ?>, <?= (int) $ageBuckets['25-30'] ?>, <?= (int) $ageBuckets['31+'] ?>],
                    backgroundColor: barGradient,
                    hoverBackgroundColor: '#0038a8',
                    borderRadius: 6,
                    borderSkipped: false,
                    maxBarThickness: 40,
                  }],
                },
                options: {
                  maintainAspectRatio: false,
                  animation: { duration: 700, easing: 'easeOutQuart' },
                  plugins: {
                    legend: { display: false },
                    tooltip: {
                      padding: 10, cornerRadius: 8, titleFont: { size: 12, weight: 'bold' }, bodyFont: { size: 12 },
                      callbacks: { label: function (ctx) { return ctx.parsed.y + ' candidate' + (ctx.parsed.y === 1 ? '' : 's'); } },
                    },
                  },
                  scales: {
                    y: { beginAtZero: true, grid: { color: '#eef1f5', drawBorder: false }, ticks: { precision: 0, font: { size: 11 } } },
                    x: { grid: { display: false, drawBorder: false }, ticks: { font: { size: 11 } } },
                  },
                },
              });
            }

            if (programCtx) {
              var palette = ['#0038a8', '#ce1126', '#b3760a', '#2f6b46', '#6b4fbb', '#c2185b', '#00796b', '#8d6e63', '#546174', '#e07b39'];
              var pLabels = <?= json_encode($programParticipantLabels) ?>;
              var pValues = <?= json_encode($programParticipantValues) ?>;
              var pColors = pLabels.map(function (_, idx) { return palette[idx % palette.length]; });
              new Chart(programCtx, {
                type: 'pie',
                data: {
                  labels: pLabels,
                  datasets: [{
                    data: pValues,
                    backgroundColor: pColors,
                    borderColor: '#ffffff',
                    borderWidth: 2,
                  }],
                },
                options: {
                  maintainAspectRatio: false,
                  animation: { duration: 700, easing: 'easeOutQuart' },
                  plugins: {
                    legend: { position: 'right', labels: { boxWidth: 10, font: { size: 10.5 }, padding: 8 } },
                    tooltip: {
                      padding: 10, cornerRadius: 8, titleFont: { size: 12, weight: 'bold' }, bodyFont: { size: 12 },
                      callbacks: {
                        label: function (ctx) {
                          var total = ctx.dataset.data.reduce(function (a, b) { return a + b; }, 0);
                          var pct = total > 0 ? Math.round((ctx.parsed / total) * 100) : 0;
                          return ctx.label + ': ' + ctx.parsed + ' participant' + (ctx.parsed === 1 ? '' : 's') + ' (' + pct + '%)';
                        },
                      },
                    },
                  },
                },
              });
            }
          })();
        </script>
      <?php endif; ?>

      <div class="rec-sort-row">
        <span class="rec-sort-count"><?= (int) $totalProgramsCount ?> program<?= $totalProgramsCount === 1 ? '' : 's' ?> matching<?php if (!empty($demandFiltersActive)): ?> your filters<?php endif; ?></span>
        <label class="rec-sort-control">
          Sort by:
          <select onchange="location.href=this.value">
            <option value="<?= htmlspecialchars(rec_query_string(['sort' => 'demand_desc', 'page' => 1])) ?>" <?= $sortBy === 'demand_desc' ? 'selected' : '' ?>>Demand (High to Low)</option>
            <option value="<?= htmlspecialchars(rec_query_string(['sort' => 'demand_asc', 'page' => 1])) ?>" <?= $sortBy === 'demand_asc' ? 'selected' : '' ?>>Demand (Low to High)</option>
            <option value="<?= htmlspecialchars(rec_query_string(['sort' => 'name_asc', 'page' => 1])) ?>" <?= $sortBy === 'name_asc' ? 'selected' : '' ?>>Name (A–Z)</option>
          </select>
        </label>
      </div>

      <?php if (empty($pagedPrograms)): ?>
        <div class="empty-state"><p>No training programs match your current filters. Try widening them in the Filter Recommendations panel.</p></div>
      <?php else: ?>
        <div class="rec-program-list">
          <?php foreach ($pagedPrograms as $i => $row): ?>
            <?php
              $globalRank = ($currentPage - 1) * $perPage + $i + 1;
              $demandPct = min(100, (int) round(($row['qualified_count'] / $demandPoolSize) * 100));
              $demand = demand_label($demandPct);
              $visual = program_visual($row['name']);
              $metaBits = [];
              if ($row['slots'] > 0) {
                  $metaBits[] = $row['slots'] . ' slots';
              }
              if (!empty($row['start_date'])) {
                  $metaBits[] = 'Starts ' . htmlspecialchars((string) $row['start_date']);
              }
              $matchedWords = $row['matched_words'];
              $shownWords = array_slice($matchedWords, 0, 2);
              $extraWords = count($matchedWords) - count($shownWords);
              // Same filter the old separate "Program detail" section used --
              // just run per-row now instead of for one hard-coded program.
              // null means "no analysis has been run yet"; [] means "analysis
              // ran, but found no genuine match for this program".
              $rowDetailRecs = $recommendations !== null ? filter_recommendations_for_program($recommendations, $row['name'], $filteredYouthIds) : null;
              $rowDetailPanelId = 'rec-details-panel-' . (string) $row['id'];
              $rowCanEnroll = in_array($row['status'] ?? '', ['Active', 'Upcoming'], true);
              // How many of this program's recommended candidates to show
              // before folding the rest behind "See more" -- capped to the
              // program's own slot count, since that's the real-world limit
              // on how many of them can actually be enrolled. A program with
              // no slots configured (0) shows everyone; nothing to cap against.
              $rowSlotCap = $row['slots'] > 0 ? $row['slots'] : ($rowDetailRecs !== null ? count($rowDetailRecs) : 0);
              $rowExtraPanelId = 'rec-extra-panel-' . (string) $row['id'];
            ?>
            <div class="rec-program-row">
              <span class="rec-program-rank"><?= $globalRank ?></span>
              <div class="rec-program-avatar <?= htmlspecialchars($visual[1]) ?>"><?= $visual[0] ?></div>
              <div class="rec-program-body">
                <div class="rec-program-title-row">
                  <strong><?= htmlspecialchars($row['name']) ?></strong>
                  <span class="rec-demand-badge tone-<?= $demand['tone'] ?>">
                    <?= $demand['tone'] === 'high' ? '🔥' : ($demand['tone'] === 'moderate' ? '🟠' : '🔵') ?>
                    <?= htmlspecialchars($demand['text']) ?>
                  </span>
                </div>
                <?php if (!empty($metaBits)): ?>
                  <p class="rec-program-desc"><?= implode(' · ', $metaBits) ?></p>
                <?php endif; ?>
                <div class="rec-program-tags">
                  <span class="pill <?= $row['status'] === 'Active' ? 'blue' : ($row['status'] === 'Completed' ? 'green' : 'gold') ?>"><?= htmlspecialchars($row['status']) ?></span>
                  <?php if ($row['osy_qualified'] > 0): ?><span class="tag-chip osy">OSY Friendly</span><?php endif; ?>
                  <?php if ($row['ai_verified']): ?><span class="tag-chip verified">AI-verified</span><?php endif; ?>
                </div>
              </div>
              <div class="rec-program-skills">
                <span class="rec-program-skills-label">Matched skills</span>
                <div class="rec-program-skills-chips">
                  <?php if (empty($shownWords)): ?>
                    <span class="skill-chip muted">No keyword match yet</span>
                  <?php else: ?>
                    <?php foreach ($shownWords as $w): ?><span class="skill-chip"><?= htmlspecialchars(ucfirst($w)) ?></span><?php endforeach; ?>
                    <?php if ($extraWords > 0): ?><span class="skill-chip more">+<?= $extraWords ?></span><?php endif; ?>
                  <?php endif; ?>
                </div>
                <div class="rec-program-row-actions">
                  <button type="button" class="rec-history-btn-sm rec-view-details-btn" data-toggle-panel="<?= htmlspecialchars($rowDetailPanelId) ?>" aria-expanded="false">
                    View Details <svg width="13" height="13" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M7 4l6 6-6 6"/></svg>
                  </button>
                </div>
              </div>
            </div>

            <!-- Inline "View Details" dropdown -- same instant filter of the
                 already-verified $recommendations the old separate section
                 used; toggled the exact same way the History panel is. -->
            <div class="rec-row-history-panel" id="<?= htmlspecialchars($rowDetailPanelId) ?>" hidden>
              <?php if ($rowDetailRecs === null): ?>
                <div class="rec-history-panel" style="margin-top:0;">
                  <p class="rec-history-empty">View Details shows this program's participants straight from your latest AI-verified analysis — it doesn't run a new AI call. Run <strong>Analyze Recommended Programs</strong> above first.</p>
                </div>
              <?php elseif (empty($rowDetailRecs)): ?>
                <div class="rec-history-panel" style="margin-top:0;">
                  <p class="rec-history-empty">No genuine AI-verified matches for this program in the latest analysis.</p>
                </div>
              <?php else: ?>
                <div class="rec-history-panel" style="margin-top:0; background:var(--white);">
                  <p class="panel-sub" style="margin:0 0 0.75rem;">
                    <?= count($rowDetailRecs) ?> recommended participant<?= count($rowDetailRecs) === 1 ? '' : 's' ?>, ranked strongest match first<?php if ($row['slots'] > 0 && count($rowDetailRecs) > $rowSlotCap): ?> — top <?= $rowSlotCap ?> shown to match this program's <?= $rowSlotCap ?> slot<?= $rowSlotCap === 1 ? '' : 's' ?><?php endif; ?>.
                  </p>
                  <?php foreach ($rowDetailRecs as $di => $rec): ?>
                    <?php if ($di === $rowSlotCap): ?>
                      <button type="button" class="rec-history-btn-sm rec-see-more-btn" data-toggle-panel="<?= htmlspecialchars($rowExtraPanelId) ?>" aria-expanded="false">
                        See <?= count($rowDetailRecs) - $rowSlotCap ?> more beyond this program's <?= $rowSlotCap ?> slot<?= $rowSlotCap === 1 ? '' : 's' ?>
                        <svg width="13" height="13" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M5 8l5 5 5-5"/></svg>
                      </button>
                      <div id="<?= htmlspecialchars($rowExtraPanelId) ?>" hidden>
                    <?php endif; ?>
                    <div class="rec-result-card" style="<?= $di === count($rowDetailRecs) - 1 ? 'margin-bottom:0;' : '' ?>">
                      <div class="rec-result-head">
                        <span class="rec-rank">#<?= $di + 1 ?></span>
                        <div class="rec-result-title">
                          <strong>
                            <?= htmlspecialchars($rec['label']) ?>
                            <?php $recCategory = (string) ($rec['category'] ?? ''); ?>
                            <?php if ($recCategory !== ''): ?>
                              <?php $categoryPillColor = ['OSY' => 'gold', 'ISY' => 'blue', 'Graduated' => 'green'][$recCategory] ?? 'gray'; ?>
                              <span class="pill <?= $categoryPillColor ?>" style="margin-left:0.4rem;"><?= htmlspecialchars($recCategory) ?></span>
                            <?php endif; ?>
                            <?php if ($rec['is_unemployed']): ?><span class="pill blue" style="margin-left:0.4rem;">Unemployed</span><?php endif; ?>
                          </strong>
                          <span><?= htmlspecialchars($rec['meta']) ?><?php if (!empty($rec['priority_label'])): ?> · Priority: <?= htmlspecialchars($rec['priority_label']) ?><?php endif; ?></span>
                        </div>
                        <div class="rec-result-score">
                          <span class="rec-match-percent"><?= (int) $rec['match_percent'] ?>%</span>
                        </div>
                      </div>
                      <?php if (!empty($rec['explanation'])): ?>
                        <details class="rec-why-match">
                          <summary>Why this match</summary>
                          <p><?= htmlspecialchars($rec['explanation']) ?></p>
                        </details>
                      <?php endif; ?>
                      <?php if ($isFocal): ?>
                        <?php if (isset($pendingInvites[(string) $row['id'] . '|' . (string) $rec['youth_id']])): ?>
                          <!-- Already invited -- the youth hasn't answered yet. -->
                          <span class="pill gold" style="margin-top:0.9rem; display:inline-block;" title="Waiting for the youth to accept or decline from their dashboard">&#9993; Invitation pending</span>
                        <?php else: ?>
                          <?php
                            // The Invite button is always shown. If it can't be used it is
                            // disabled and the hover message says why: no account, program
                            // not Active/Upcoming, or both.
                            $inviteReasons = [];
                            if (!isset($accountYouthIds[(string) $rec['youth_id']])) {
                                $inviteReasons[] = 'No account yet';
                            }
                            if (!$rowCanEnroll) {
                                $inviteReasons[] = 'This program is not currently Active or Upcoming';
                            }
                          ?>
                          <form method="post" action="<?= htmlspecialchars(BASE_URL) ?>/dashboard/training_invitation_send.php">
                            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
                            <input type="hidden" name="program_id" value="<?= htmlspecialchars((string) $row['id']) ?>">
                            <input type="hidden" name="youth_id" value="<?= htmlspecialchars($rec['youth_id']) ?>">
                            <!-- After sending, land on this program's own Manage
                                 Participants page -- it shows the flash message and
                                 marks this youth as "Invited" there. The youth is
                                 only enrolled once THEY accept from their dashboard. -->
                            <input type="hidden" name="redirect_to" value="<?= htmlspecialchars('/dashboard/training_participants.php?program_id=' . urlencode((string) $row['id'])) ?>">
                            <?php if (empty($inviteReasons)): ?>
                              <button type="submit" class="rec-enroll-btn">&#9993; Invite to this program</button>
                            <?php else: ?>
                              <!-- A disabled <button> doesn't reliably fire native title
                                   tooltips on hover in most browsers, so the message is
                                   attached to a wrapping span instead (see .rec-enroll-tip
                                   in the CSS). -->
                              <span class="rec-enroll-tip" data-tooltip="<?= htmlspecialchars(implode(' · ', $inviteReasons)) ?>" tabindex="0">
                                <button type="submit" class="rec-enroll-btn" disabled>&#9993; Invite to this program</button>
                              </span>
                            <?php endif; ?>
                          </form>
                        <?php endif; ?>
                      <?php endif; ?>
                    </div>
                  <?php endforeach; ?>
                  <?php if ($row['slots'] > 0 && count($rowDetailRecs) > $rowSlotCap): ?>
                    </div> <!-- close #<?= htmlspecialchars($rowExtraPanelId) ?> -->
                  <?php endif; ?>
                </div>
              <?php endif; ?>
            </div>
          <?php endforeach; ?>
        </div>

        <div class="rec-pagination">
          <p class="rec-pagination-note">Showing <?= ($currentPage - 1) * $perPage + 1 ?>–<?= min($totalProgramsCount, $currentPage * $perPage) ?> of <?= $totalProgramsCount ?> recommended program<?= $totalProgramsCount === 1 ? '' : 's' ?></p>
          <div class="rec-pagination-controls">
            <a class="rec-page-btn<?= $currentPage <= 1 ? ' is-disabled' : '' ?>" href="<?= htmlspecialchars(rec_query_string(['page' => max(1, $currentPage - 1), 'sort' => $sortBy])) ?>" aria-label="Previous page">‹</a>
            <?php for ($p = 1; $p <= $totalPages; $p++): ?>
              <a class="rec-page-btn<?= $p === $currentPage ? ' is-active' : '' ?>" href="<?= htmlspecialchars(rec_query_string(['page' => $p, 'sort' => $sortBy])) ?>"><?= $p ?></a>
            <?php endfor; ?>
            <a class="rec-page-btn<?= $currentPage >= $totalPages ? ' is-disabled' : '' ?>" href="<?= htmlspecialchars(rec_query_string(['page' => min($totalPages, $currentPage + 1), 'sort' => $sortBy])) ?>" aria-label="Next page">›</a>
          </div>
        </div>
        <?php if ($usingAiRanking): ?>
          <p class="build-note">Rows marked <strong>AI-verified</strong> reflect real, data-checked counts from your latest analysis. Others still use the instant keyword estimate — analyze or view details to see them verified too.</p>
        <?php else: ?>
          <p class="build-note">Demand is computed instantly from keyword + semantic overlap with youth skills/interests — no AI call yet. Click <strong>Analyze Recommended Programs</strong> for an AI-verified count.</p>
        <?php endif; ?>
      <?php endif; ?>

    </div>

    <!-- If the analysis ran but found genuinely nothing, say so here.
         Per-program results otherwise live entirely in each row's own
         "View Details" dropdown above -- no separate summary needed. -->
    <?php if ($recommendations !== null && empty($recommendations)): ?>
      <div class="section-heading" style="margin-top:1.75rem;"><h2>AI-verified recommendations</h2></div>
      <div class="panel" style="margin-bottom:1.5rem;"><div class="empty-state"><p>No strong matches found. Try adding more youth records with skills and interests filled in.</p></div></div>
    <?php endif; ?>

  </div>

  <!-- ===== SIDEBAR ===== -->
  <div class="rec-sidebar">
    <div class="panel rec-filter-panel" id="rec-filter-panel">
      <div class="rec-filter-panel-head">
        <p class="panel-title" style="margin:0;"><svg width="15" height="15" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" style="margin-right:0.35rem; vertical-align:-2px;"><path d="M3 4h14l-5.5 6.5V16l-3-1.5v-4z"/></svg>Filter Recommendations</p>
        <?php if (!empty($demandFiltersActive)): ?><a href="?reset_filters=1#rec-filter-panel" class="rec-filter-reset">Reset</a><?php endif; ?>
      </div>
      <form method="get" id="demand-filter-form" action="#rec-filter-panel">
        <input type="hidden" name="apply_filters" value="1">
        <div class="filter-field">
          <label>Category</label>
          <select name="filter_category">
            <option value="">All Categories</option>
            <?php foreach ($categoryOptions as $c): ?>
              <option value="<?= htmlspecialchars($c) ?>" <?= $demandFilters['category'] === $c ? 'selected' : '' ?>><?= htmlspecialchars($c) ?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="filter-field">
          <label>Employment Status</label>
          <select name="filter_employment">
            <option value="">All Status</option>
            <option value="Employed" <?= $demandFilters['employment'] === 'Employed' ? 'selected' : '' ?>>Employed</option>
            <option value="Not Employed" <?= $demandFilters['employment'] === 'Not Employed' ? 'selected' : '' ?>>Not Employed</option>
          </select>
        </div>
        <div class="filter-field">
          <label>Barangay</label>
          <select name="filter_barangay">
            <option value="">All Barangays</option>
            <?php foreach ($barangayOptions as $b): ?>
              <option value="<?= htmlspecialchars($b) ?>" <?= $demandFilters['barangay'] === $b ? 'selected' : '' ?>><?= htmlspecialchars($b) ?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="filter-field">
          <label>Age Range</label>
          <select name="filter_age">
            <option value="">All Ages</option>
            <?php foreach ($ageBracketOptions as $a): ?>
              <option value="<?= htmlspecialchars($a) ?>" <?= $demandFilters['age'] === $a ? 'selected' : '' ?>><?= htmlspecialchars($a) ?> yrs</option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="filter-field">
          <label>Skills / Interests</label>
          <input type="text" name="filter_skills" placeholder="e.g. computer, cooking, agriculture" value="<?= htmlspecialchars($demandFilters['skills']) ?>">
        </div>
        <div class="filter-field">
          <label>Training Program</label>
          <select name="filter_program">
            <option value="">All Training Programs</option>
            <?php foreach ($programsList as $p): ?>
              <option value="<?= htmlspecialchars((string) $p['id']) ?>" <?= $demandFilters['program'] === (string) $p['id'] ? 'selected' : '' ?>><?= htmlspecialchars($p['name']) ?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="filter-field">
          <label>Program Status</label>
          <select name="filter_program_status">
            <option value="" <?= $demandFilters['program_status'] === '' ? 'selected' : '' ?>>All Programs</option>
            <option value="uncompleted" <?= $demandFilters['program_status'] === 'uncompleted' ? 'selected' : '' ?>>Uncompleted Programs</option>
            <option value="completed" <?= $demandFilters['program_status'] === 'completed' ? 'selected' : '' ?>>Completed Programs</option>
          </select>
        </div>
        <button type="submit" class="yr-btn yr-btn-primary rec-filter-submit">
          <svg width="15" height="15" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" style="margin-right:0.35rem;"><circle cx="8.5" cy="8.5" r="5.5"/><line x1="16" y1="16" x2="12.5" y2="12.5"/></svg>
          Apply Filters
        </button>
      </form>
    </div>

    <div class="rec-tip-box">
      <span class="rec-tip-icon">💡</span>
      <div>
        <p class="rec-tip-title">Tip</p>
        <p class="rec-tip-body">Programs with higher demand have more interested youth and better chances of a strong turnout once enrollment opens. Invited youth confirm from their own dashboard.</p>
      </div>
    </div>
  </div>
</div>

<script>
// Generic toggle for the "History" fold-out panel on this page. Purely a
// show/hide of already server-rendered content; clicking an entry inside
// just follows its normal link, so no recommendation data or matching
// logic is touched here.
(function () {
  document.querySelectorAll('[data-toggle-panel]').forEach(function (btn) {
    btn.addEventListener('click', function () {
      var panel = document.getElementById(btn.getAttribute('data-toggle-panel'));
      if (!panel) { return; }
      var isOpen = btn.getAttribute('aria-expanded') === 'true';
      btn.setAttribute('aria-expanded', isOpen ? 'false' : 'true');
      panel.hidden = isOpen;
    });
  });
})();

// Loading overlay -- shown only for "Analyze Recommended Programs", the
// one action left on this page that triggers a real Gemini call and can
// take a few seconds. View Details, pagination, sorting, and filtering
// are all instant PHP-side operations and don't need it.
(function () {
  var overlay = document.getElementById('rec-loading-overlay');
  var textEl = document.getElementById('rec-loading-text');
  var iconEl = document.getElementById('rec-loading-icon');
  var forms = document.querySelectorAll('.rec-ai-trigger');
  if (!overlay || !forms.length) { return; }

  var steps = [
    { text: 'Scanning youth records…', icon: '<svg width="34" height="34" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"><circle cx="8.5" cy="8.5" r="5.5"/><line x1="16" y1="16" x2="12.5" y2="12.5"/></svg>' },
    { text: 'Applying semantic skill matching…', icon: '<svg width="34" height="34" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"><path d="M4 15V8a2 2 0 012-2h8a2 2 0 012 2v7"/><rect x="2.5" y="8" width="15" height="9" rx="1.3"/></svg>' },
    { text: 'Prioritizing OSY & unemployed youth…', icon: '<svg width="34" height="34" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"><circle cx="7" cy="6.5" r="3"/><path d="M2 17c0-3 2.2-5 5-5s5 2 5 5"/></svg>' },
    { text: 'Ranking best-fit programs…', icon: '<svg width="34" height="34" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"><path d="M4 17V9M10 17V4M16 17v-6"/></svg>' },
    { text: 'Verifying every match against real records…', icon: '<svg width="34" height="34" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"><path d="M4 10.5l3.5 3.5L16 6"/></svg>' }
  ];
  var i = 0;
  var timer = null;

  function startLoading() {
    overlay.classList.add('is-active');
    i = 0;
    if (textEl) { textEl.textContent = steps[0].text; }
    if (iconEl) { iconEl.innerHTML = steps[0].icon; }
    if (timer) { clearInterval(timer); }
    timer = setInterval(function () {
      i = (i + 1) % steps.length;
      if (textEl) {
        textEl.style.opacity = '0';
        setTimeout(function () { textEl.textContent = steps[i].text; textEl.style.opacity = '1'; }, 150);
      }
      if (iconEl) {
        iconEl.classList.remove('rec-loading-icon-pop');
        void iconEl.offsetWidth;
        iconEl.innerHTML = steps[i].icon;
        iconEl.classList.add('rec-loading-icon-pop');
      }
    }, 1100);
  }

  forms.forEach(function (form) { form.addEventListener('submit', startLoading); });
})();
</script>

<?php dashboard_footer(); ?>
</body>
</html>