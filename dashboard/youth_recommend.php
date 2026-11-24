<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/app.php';
require_once __DIR__ . '/../config/gemini.php';
require_once __DIR__ . '/../includes/session_guard.php';
require_once __DIR__ . '/../includes/supabase_client.php';
require_once __DIR__ . '/../includes/skill_groups.php';
require_once __DIR__ . '/dashboard_layout.php';

// Read-only for both roles as far as youth_records/training_programs go
// -- this only writes to recommendation_pair_verdicts (the AI verdict cache)
// and recommendation_analysis_runs (the History of each analysis), never to
// the actual records. The focal person's "Invite" button posts to
// training_invitation_send.php, which creates an INVITATION the youth
// answers from their own dashboard 
require_role(['focal_person', 'head']);

$accessToken = $_SESSION['user']['access_token'] ?? '';
$userId = $_SESSION['user']['id'] ?? null;
$userRole = $_SESSION['user']['role'] ?? 'focal_person';
$isFocal = $userRole === 'focal_person';
// CHANGED: the head is VIEW ONLY on this page.
$isHead = $userRole === 'head';
// CHANGED: only the focal person may run Gemini. A head hitting ?run=1 just sees the saved results.
$runAnalysis = isset($_GET['run']) && $isFocal;

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
$csrfToken = $_SESSION['csrf_token'];

// =====================================================================
// BACKGROUND RUN ("Find Best Matches" no longer blocks the page)
//
// The button now starts a job and the page stays usable. The analysis is done by
// this same page, one time-limited step per request (exactly the same step the old
// ?run=1 flow ran), driven by assets/js/rec_background.js. Every step keeps running
// on the server even if the person closes or changes the page
// (ignore_user_abort), and the job's state lives in the session
// ($_SESSION['rec_bg_job']): pending -> running -> pending ... -> done | error.
//
// The session is RELEASED before any slow work, so other pages are never locked
// while the analysis runs. Only one request at a time may work on the job; any
// other request just reports its state. A step that died is picked up again after
// REC_BG_STALE_SECONDS.
//
// POST fields: rec_bg=1, op=start|poll|clear, csrf_token
//   start -> create a job (state pending) unless one is already active
//   poll  -> report the job; if it needs work and nobody is on it, do ONE step now
//   clear -> forget a finished job (after the person saw the notification)
// The old synchronous ?run=1 path below is untouched and still works as a fallback.
// =====================================================================
const REC_BG_STALE_SECONDS = 200;

$bgMode = false;          // true while THIS request is doing one background step
$bgFreshResult = false;   // true when this request just produced a new set of recommendations
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['rec_bg'])) {
    header('Content-Type: application/json');
    header('Cache-Control: no-store');
    if (!hash_equals((string) $csrfToken, (string) ($_POST['csrf_token'] ?? ''))) {
        http_response_code(403);
        echo json_encode(['ok' => false, 'state' => 'idle', 'error' => 'Session expired. Reload the page.']);
        exit;
    }
    if (!$isFocal) {
        echo json_encode(['ok' => false, 'state' => 'idle', 'error' => 'Only the focal person can run an analysis.']);
        exit;
    }

    $bgOp = (string) ($_POST['op'] ?? 'poll');
    $bgJob = is_array($_SESSION['rec_bg_job'] ?? null) ? $_SESSION['rec_bg_job'] : null;
    $bgNow = time();
    $bgState = (string) ($bgJob['state'] ?? 'idle');
    $bgFresh = $bgJob !== null && $bgState === 'running' && ($bgNow - (int) ($bgJob['started'] ?? 0)) < REC_BG_STALE_SECONDS;

    if ($bgOp === 'clear') {
        unset($_SESSION['rec_bg_job']);
        session_write_close();
        echo json_encode(['ok' => true, 'state' => 'idle']);
        exit;
    }

    if ($bgOp === 'start') {
        if ($bgJob === null || !($bgState === 'pending' || $bgFresh)) {
            // No job in progress: create a new one (replaces an old finished job).
            $bgJob = ['id' => bin2hex(random_bytes(8)), 'state' => 'pending', 'started' => 0, 'run_id' => null, 'error' => null];
            $_SESSION['rec_bg_job'] = $bgJob;
        }
        session_write_close();
        echo json_encode(rec_bg_public($bgJob));
        exit;
    }

    // op = poll
    if ($bgJob === null) {
        session_write_close();
        echo json_encode(['ok' => true, 'state' => 'idle']);
        exit;
    }
    if ($bgState === 'done' || $bgState === 'error' || ($bgState === 'running' && $bgFresh)) {
        session_write_close();
        echo json_encode(rec_bg_public($bgJob));   // finished, or someone else is working on it
        exit;
    }

    // pending (or a stale 'running'): claim it, release the session, and do one step here.
    $bgJob['state'] = 'running';
    $bgJob['started'] = $bgNow;
    $_SESSION['rec_bg_job'] = $bgJob;
    session_write_close();
    ignore_user_abort(true);   // keep going (and save the result) even if the person left the page
    set_time_limit(180);
    $bgMode = true;
    $runAnalysis = true;       // from here the request runs the normal analysis step
}

/**
 * Public (JSON) view of the background job state.
 */
function rec_bg_public(array $job): array
{
    return [
        'ok' => true,
        'state' => (string) ($job['state'] ?? 'idle'),
        'job' => (string) ($job['id'] ?? ''),
        'run_id' => $job['run_id'] ?? null,
        'error' => $job['error'] ?? null,
    ];
}

/**
 * Ends a background step: re-opens the (released) session just long enough to store the
 * job state, answers the poll with JSON, and stops. $state is 'pending' (more to do),
 * 'done' or 'error'.
 */
function rec_bg_finish_step(string $state, array $patch = []): void
{
    // A "results are not being saved" notice raised during the step is kept for the results page.
    $notice = isset($_SESSION['flash_error']) ? (string) $_SESSION['flash_error'] : null;
    if (session_status() !== PHP_SESSION_ACTIVE) {
        @session_start();
    }
    $job = is_array($_SESSION['rec_bg_job'] ?? null) ? $_SESSION['rec_bg_job'] : [];
    $job = array_merge($job, ['run_id' => null, 'error' => null], $patch, ['state' => $state, 'started' => 0]);
    $_SESSION['rec_bg_job'] = $job;
    if ($state === 'done') {
        $_SESSION['rec_active_mode'] = 'analysis';
        if ($notice !== null && $notice !== '') {
            $_SESSION['flash_error'] = $notice;
        }
    }
    session_write_close();
    echo json_encode(rec_bg_public($job));
    exit;
}

// One-time messages: results of "Invite top N" / "Invite selected"
// (training_invitation_bulk.php) and of the waitlist buttons
// (training_waitlist_action.php).
$flashSuccess = $_SESSION['flash_success'] ?? null;
$flashError = $_SESSION['flash_error'] ?? null;
unset($_SESSION['flash_success'], $_SESSION['flash_error']);

// "View Details" on a Recommended Programs row does NOT call Gemini.
// It just filters the results of the latest "Find Best Matches" run (fresh
// this request, or the last saved one from History) down to that one
// program, so it's instant. It renders as an inline dropdown right under
// each row (see filter_recommendations_for_program() and the per-row panel
// markup below), so every row's panel is simply pre-rendered, hidden, and
// toggled client-side exactly like the "History" dropdown.
//
// ---- Which results section is currently "active" ----
if ($runAnalysis || isset($_GET['history_run'])) {
    $_SESSION['rec_active_mode'] = 'analysis';
}
$activeResultMode = $_SESSION['rec_active_mode'] ?? null;

/**
 * FUNCTION SUMMARY: Sends one prompt to Google's Gemini API and returns the
 * raw JSON text it answers with (or a plain-English error). Retries busy /
 * rate-limited responses up to 3 times before giving up.
 *
 * Calls the Gemini API (the single model named by GEMINI_MODEL in
 * config/gemini.php) and returns the raw text response.
 *
 * There is no backup model: if GEMINI_MODEL is busy, this retries the SAME
 * model up to 3 times with growing pauses (503/500/502/504/429 and network
 * hiccups are usually short-lived), then gives up with a plain-English error
 * that includes Google's own message. Errors that retrying can't fix (wrong
 * model name, bad key, bad request) are returned immediately.
 *
 * @return array{ok: bool, text: string, error: ?string}
 */
function gemini_generate(string $prompt, ?float $deadline = null): array
{
    if (GEMINI_API_KEY === '' || GEMINI_API_KEY === 'YOUR-GEMINI-API-KEY') {
        return ['ok' => false, 'text' => '', 'error' => 'Gemini API key is not set. Edit config/gemini.php with your real key from https://aistudio.google.com/apikey.'];
    }

    // 3 attempts x up to 35s each, plus pauses -- the default php.ini
    // max_execution_time (often 30s) would kill the request mid-retry.
    set_time_limit(150);

    $body = json_encode([
        'contents' => [['parts' => [['text' => $prompt]]]],
        'generationConfig' => [
            'responseMimeType' => 'application/json',
            // No temperature / top_p / top_k on purpose: Google recommends leaving
            // them at their defaults for all Gemini 3.x models (changing them can
            // hurt output quality). Accuracy is protected downstream instead --
            // every claim the model makes is verified against the real youth record.
            // Newer Gemini models can "think" before answering and thinking tokens
            // count toward this cap, so a small cap could cut the JSON answer off
            // mid-array. 30 short objects are small; this leaves room.
            'maxOutputTokens' => 16384,
        ],
    ]);

    // Key goes in a header, not the URL, so it can't leak into web-server
    // or proxy access logs.
    $url = 'https://generativelanguage.googleapis.com/v1beta/models/' . GEMINI_MODEL . ':generateContent';
    $pauses = [0, 3, 6]; // seconds to wait before attempt #1, #2, #3
    $retryableStatuses = [429, 500, 502, 503, 504];

    $lastStatus = 0;
    $lastMessage = '';
    $lastCurlError = '';

    foreach ($pauses as $pause) {
        if ($deadline !== null && microtime(true) + $pause + 3 >= $deadline) {
            return ['ok' => false, 'text' => '', 'error' => $lastMessage ?: 'Analysis step time budget reached.', 'deferred' => true];
        }
        if ($pause > 0) {
            sleep($pause);
        }
        $timeout = $deadline === null ? 35 : max(1, min(35, (int) floor($deadline - microtime(true))));
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'x-goog-api-key: ' . GEMINI_API_KEY],
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_CONNECTTIMEOUT => min(8, $timeout),
            CURLOPT_TIMEOUT => $timeout,
        ]);
        $response = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlError = curl_error($ch);
        curl_close($ch);

        // Network-level failure (timeout etc.) -> try again.
        if ($response === false) {
            $lastCurlError = $curlError;
            continue;
        }

        $data = json_decode($response, true);
        $message = (string) ($data['error']['message'] ?? '');
        $lastStatus = $status;
        $lastMessage = $message;

        // Busy / rate-limited -> try again.
        if (in_array($status, $retryableStatuses, true)) {
            continue;
        }

        // Anything else that isn't success (404 model not found, 400 bad request,
        // 403 key problem...) won't fix itself -- show Google's real message now.
        if ($status < 200 || $status >= 300) {
            return ['ok' => false, 'text' => '', 'error' => ($message !== '' ? $message : ('Gemini API returned HTTP ' . $status . '.'))
                . ' (model: ' . GEMINI_MODEL . ')'];
        }

        $text = $data['candidates'][0]['content']['parts'][0]['text'] ?? '';
        if ($text === '') {
            $lastStatus = 0;
            $lastMessage = 'Gemini returned an empty response.';
            continue;
        }

        return ['ok' => true, 'text' => $text, 'error' => null, 'status' => $status];
    }

    // All attempts failed -- explain it in plain English.
    if ($lastStatus === 429) {
        return ['ok' => false, 'text' => '', 'error' => 'Gemini\'s rate limit was hit on ' . GEMINI_MODEL . '. Wait a minute and click Find Best Matches again.'];
    }
    if (in_array($lastStatus, [500, 502, 503, 504], true)) {
        return ['ok' => false, 'text' => '', 'status' => $lastStatus, 'error' => 'Google\'s ' . GEMINI_MODEL . ' is overloaded right now (HTTP ' . $lastStatus . ': '
            . ($lastMessage !== '' ? $lastMessage : 'no details given')
            . '). The system retried 3 times. This is on Google\'s side and usually clears within a few minutes -- wait a moment and click Find Best Matches again.'];
    }
    if ($lastMessage !== '') {
        return ['ok' => false, 'text' => '', 'error' => $lastMessage . ' (model: ' . GEMINI_MODEL . ')'];
    }
    return ['ok' => false, 'text' => '', 'error' => $lastCurlError !== '' ? $lastCurlError : 'Could not reach the Gemini API.'];
}

/**
 * Bump this whenever the AI prompt or scoring rules below change: it is part of
 * every saved verdict's fingerprint, so a new version makes the next analysis
 * re-judge everything with the new rules instead of reusing old verdicts.
 */
const REC_RULES_VERSION = 'competency-integrity-v3';
const REC_PROMPT_VERSION = 'skill-v5'; // CHANGED: bumped (new match_type "minor" + stricter rules)

/** Judgments scored per Gemini call (keeps each answer small and reliable). */
const REC_PAIRS_PER_CALL = 24;
/** Hard cap on actual UTF-8 prompt bytes, including unchanged instructions. */
const REC_MAX_PROMPT_BYTES = 12000;

/** A verdict below this match % means "unrelated" and is never recommended. */
const REC_MIN_MATCH_PERCENT = 15;

/** CHANGED: score bands per match type. The code enforces them, whatever the AI answers. */
const REC_DIRECT_MIN = 70;    // direct  : 70-100
const REC_RELATED_MIN = 40;   // related : 40-69
const REC_RELATED_MAX = 69;
const REC_MINOR_MAX = 39;     // minor   : 15-39

/** Percentage points subtracted from the final score when the skill is only RELATED (not a direct match). */
const REC_RELATED_PENALTY = 5; // CHANGED: new

/** CHANGED: points subtracted when PICKING a youth's best skill, so a direct skill beats an equal minor one. */
const REC_MINOR_PENALTY = 10;

/** CHANGED: highest % a youth can DISPLAY per match type (applied after the priority boost). */
const REC_TYPE_CEILING = ['direct' => 100, 'related' => REC_RELATED_MAX, 'minor' => REC_MINOR_MAX];

/** Seconds one request may spend on the AI (kept under typical 60s web-server timeouts). */
const REC_AI_TIME_BUDGET = 45;

/** An analysis older than this many days gets the "days old" notice. */
const REC_STALE_AFTER_DAYS = 7;

/**
 * FUNCTION SUMMARY: Turns a youth's "skills" and "interests" text into a clean
 * list of individual lowercase skills, dropping blanks and "n/a"/"none" entries.
 *
 * Splits a youth's skills + interests into individual normalized skills
 * ("Cooking, Sewing" -> cooking, sewing). The AI judges each SKILL against
 * each program once, and every youth who lists that skill reuses the answer --
 * so cost grows with the number of DISTINCT skills in the municipality, not
 * with the number of youth.
 *
 * @return string[]
 */
function skill_tokens(array $youth): array
{
    $out = [];
    foreach (['skills', 'interests'] as $field) {
        $raw = (string) ($youth[$field] ?? '');
        foreach (preg_split('/[,;\/\n\r|&]+|\band\b/i', $raw) ?: [] as $t) {
            $t = strtolower(trim((string) preg_replace('/\s+/', ' ', $t), " \t.-–—:"));
            if ($t === '' || strlen($t) < 2 || in_array($t, ['n/a', 'na', 'none', 'nil', '-'], true)) {
                continue;
            }
            $out[mb_substr($t, 0, 80)] = true;
        }
    }
    return array_map('strval', array_keys($out));
}

/** Matching uses demonstrated skills only; preserve conjunctions within phrases.
 * The separate Suggest Programs feature keeps its original skill_tokens() behavior.
 * Only explicit list delimiters split a skill. No silent truncation.
 */
function rec_matching_tokens(array $youth): array
{
    $out = [];
    $raw = (string) ($youth['skills'] ?? '');
    foreach (preg_split('/[,;\n\r|]+/u', $raw) ?: [] as $piece) {
        $t = (string) preg_replace('/^[\s.\-–—:]+|[\s.\-–—:]+$/u', '', (string) preg_replace('/\s+/u', ' ', $piece));
        $t = function_exists('mb_strtolower') ? mb_strtolower($t, 'UTF-8') : strtolower($t);
        if (strlen($t) < 2 || in_array($t, ['n/a', 'na', 'none', 'nil', '-'], true)) continue;
        $out[$t] = true;
    }
    return array_map('strval', array_keys($out));
}

/**
 * FUNCTION SUMMARY: Builds the unique ID (an md5 hash) used to look up a saved
 * AI verdict for one program + one skill, so the same question is never asked twice.
 *
 * Fingerprint of everything an AI verdict for one (program, single skill)
 * judgment depends on. If none of it changed, the saved verdict is reused --
 * which is what makes repeated analyses identical and fast.
 */
function token_fingerprint(string $programName, string $token): string
{
    $norm = static fn($v): string => strtolower(trim((string) preg_replace('/\s+/', ' ', (string) $v)));
    static $promptHash = null;
    $promptHash ??= hash('sha256', build_pair_prompt([]));
    return md5(implode("\x1f", [REC_PROMPT_VERSION, REC_RULES_VERSION, $promptHash, GEMINI_MODEL, $norm($programName), $norm($token)]));
}

/**
 * FUNCTION SUMMARY: Takes one raw answer from the AI and cleans it into a safe,
 * fixed shape (percent clamped to 0-100, lists of strings, trimmed explanation).
 *
 * Cleans one AI answer into the exact shape that is saved and later verified.
 */
function normalize_verdict(array $entry): array
{
    $strings = static function ($value): array {
        $out = [];
        foreach ((array) $value as $item) {
            if (!is_scalar($item)) {
                continue;
            }
            $item = trim((string) $item);
            if ($item !== '') {
                $out[] = $item;
            }
        }
        return array_values(array_unique($out));
    };

    // CHANGED: match_type is now "direct", "related" or "minor". Unrelated = percent 0 / type "none" (never recommended).
    $percent = max(0, min(100, (int) ($entry['match_percent'] ?? 0)));
    $type = strtolower(trim((string) ($entry['match_type'] ?? '')));
    if (!in_array($type, ['direct', 'related', 'minor', 'none'], true)) {
        // Malformed verdicts are rejected before caching. Fail closed here too.
        $type = 'none';
    }
    if ($type === 'none' || $percent < REC_MIN_MATCH_PERCENT) {
        // Unrelated: never recommended.
        $percent = 0;
        $type = 'none';
    } else {
        // Force the score and the type to agree (the AI may not push a weak match up).
        if ($type === 'direct' && $percent < REC_DIRECT_MIN) {
            $type = 'related';
        }
        if ($type === 'related' && $percent < REC_RELATED_MIN) {
            $type = 'minor';
        }
        if ($type === 'related') {
            $percent = min($percent, REC_RELATED_MAX);
        }
        if ($type === 'minor') {
            $percent = min($percent, REC_MINOR_MAX);
        }
    }

    return [
        'match_percent' => $percent,
        'match_type' => $type,
        'matched_skills' => $type === 'none' ? [] : $strings($entry['matched_skills'] ?? []),
        'matched_interests' => $type === 'none' ? [] : $strings($entry['matched_interests'] ?? []),
        'category_relevant' => !empty($entry['category_relevant']),
        'employment_relevant' => !empty($entry['employment_relevant']),
        'explanation' => $type === 'none' ? '' : trim((string) ($entry['explanation'] ?? '')),
    ];
}

/**
 * FUNCTION SUMMARY: Writes the full instruction text sent to Gemini for one
 * batch: the judging rules, the numbered program/skill entries, and the exact
 * JSON format the AI must answer in.
 *
 * The prompt for one batch of numbered judgments. The AI is asked for a verdict on
 * EVERY numbered entry (0 = no genuine connection) instead of "pick and rank the
 * best N" -- scoring each fixed entry on its own is far more repeatable than a
 * free choice of which matches to include. Only the program and the skill are
 * sent: names, ages, sex, barangay, category and employment play no part in
 * judging skills-to-program fit.
 *
 * @param string[] $lines
 */
function build_pair_prompt(array $lines): string
{
    return "You are helping a Philippine municipal social welfare office (MSWDO) judge how well each candidate "
        . "youth skill fits each TESDA-style livelihood/skills training program.\n\n"
        . "WHAT COUNTS AS A SKILL:\n"
        . "Judge only recognizable abilities a person can actually perform (baking, sewing, welding, repairing motorcycles, "
        . "planting vegetables, cutting hair, wiring). Skills may be in English, Filipino/Tagalog, or a mix "
        . "(e.g. 'pagbe-bake ng tinapay', 'nagre-repair ng motorcycle engine'). Some entries are written as a whole sentence "
        . "(e.g. 'I help my mother bake cakes at home'): find the ability inside the sentence (baking cakes) and judge that ability. "
        . "Broad topics or traits that do not describe an ability ('hardworking', 'likes food', 'interested in technology', "
        . "'good with people', 'business', 'livelihood') have NO connection. Return none.\n\n"
        . "STEP 1 - Think about what the program ACTUALLY TEACHES (its TESDA qualification content), then compare the ability to that.\n"
        . "Program scopes to keep in mind:\n"
        . "- Bread and Pastry Production NC II: baking bread, cakes, pastries, cake decorating, desserts.\n"
        . "- Food Processing NC II: preserving, canning, drying, curing, packaging and processing meat, fish, fruit, vegetables "
        . "(NOT baking). Baking/cake/dessert abilities are only RELATED to it, never obvious.\n"
        . "- Welding NC I/II: welding, metal cutting, metal fabrication. Engine, motorcycle or bicycle repair is NOT welding "
        . "(at most a minor connection through general metal/mechanical work).\n"
        . "- Motorcycle/Small Engine Servicing, Automotive Servicing: engine, motorcycle, vehicle repair.\n"
        . "- Organic Agriculture / Crop Production: farming, planting, gardening, soil, composting.\n"
        . "- Dressmaking / Garments: sewing, tailoring. Beauty Care / Hairdressing: hair, nails, salon. "
        . "Electrical Installation: wiring. Carpentry / Furniture: woodwork.\n"
        . "Apply the same reasoning to every other program.\n\n"
        . "STEP 2 - Choose ONE match_type (obvious connection ranks highest, then related, then minor):\n"
        . "- \"direct\" (OBVIOUS connection): the ability IS the program's own core craft (baking -> Bread and Pastry, "
        . "sewing -> Dressmaking, welding -> Welding NC II, motorcycle repair -> Motorcycle/Small Engine Servicing). "
        . "match_percent 70-100.\n"
        . "- \"related\": a real, adjacent ability whose know-how clearly transfers to the program (cooking -> Bread and Pastry, "
        . "baking -> Food Processing, carpentry -> Construction). match_percent 40-69.\n"
        . "- \"minor\": only a small connection that you can still explain in one concrete sentence "
        . "(e.g. using hand tools -> Welding or Carpentry; general mechanical repair -> Welding). match_percent 15-39.\n"
        . "- \"none\": NO CONNECTION to this program. match_percent 0, matched_skills empty, explanation empty. These entries are dropped.\n\n"
        . "STRICT RULES:\n"
        . "- Generic commerce or household activities are not abilities of a craft program: 'helping in a family store', "
        . "'selling products', 'sari-sari store', 'vending', 'customer service', 'household chores'. Return none.\n"
        . "- 'Using hand tools' (generic) is at most \"minor\", and ONLY for trades programs (Welding, Carpentry, Construction, "
        . "Electrical, Mechanic, Furniture). Return none for Bread and Pastry, Food Processing, Organic Agriculture, Beauty Care "
        . "and other non-trade programs.\n"
        . "- Baking, cake decorating, desserts and pastry are obvious ONLY for Bread and Pastry Production, and RELATED for "
        . "Food Processing or Catering. Never obvious for Food Processing.\n"
        . "- Engine, motorcycle, bicycle or machine repair is obvious ONLY for Motorcycle/Small Engine/Automotive Servicing. "
        . "For Welding it is at most \"minor\", and for Food Processing, Agriculture, Beauty Care etc. it is none.\n"
        . "- If you cannot name the specific ability and defend the link to a caseworker in one concrete sentence, return none. "
        . "When unsure between minor and none, choose none.\n"
        . "- Judge EACH numbered entry on its own. Do not skip any entry.\n\n"
        . "ENTRIES:\n" . implode("\n", $lines) . "\n\n"
        . "Return a JSON array with EXACTLY one object per entry, in the same order. Each object has exactly these keys:\n"
        . "\"i\" (the entry number in square brackets),\n"
        . "\"match_type\" (\"direct\", \"related\", \"minor\" or \"none\" as described above),\n"
        . "\"match_percent\" (integer: direct 70-100, related 40-69, minor 15-39, none 0),\n"
        . "\"matched_skills\" (exact substrings copied verbatim from THAT entry's skills text that show the ability; "
        . "for a sentence, copy the part that names the ability; empty array if none),\n"
        . "\"matched_interests\" (exact substrings copied verbatim from THAT entry's interests text; empty array if none),\n"
        . "\"explanation\" (ONE sentence for a caseworker naming the ability and why it connects, e.g. 'Baking cakes is directly "
        . "applicable to bread and pastry production.'; an empty string when match_type is none).\n"
        . "CRITICAL: matched_skills and matched_interests must be exact substrings literally present in that entry's "
        . "text. Respond with ONLY the JSON array.";
}

/**
 * FUNCTION SUMMARY: Asks Gemini to judge a whole batch of (program, skill) pairs
 * and collects the verdicts, re-asking once for any entries the AI skipped.
 *
 * Gets an AI verdict for every judgment in $batch. If the answer comes back
 * missing some entries, asks once more for just those. Returns whatever verdicts
 * were obtained (so completed work can still be saved) and ok=false if any
 * entry is still without one.
 *
 * @param array<int, array{program: array, youth: array}> $batch
 * @return array{ok: bool, verdicts: array<int, array>, error: ?string}  verdicts are keyed by $batch index
 */
/** Build numbered entries using exactly the existing prompt format. */
function rec_pair_lines(array $batch): array
{
    $lines = [];
    foreach (array_values($batch) as $n => $pair) {
        $lines[] = sprintf('[%d] program: %s | skills: %s | interests: %s', $n + 1,
            $pair['program']['name'], $pair['youth']['skills'] !== '' ? $pair['youth']['skills'] : 'none',
            ($pair['youth']['interests'] ?? '') !== '' ? $pair['youth']['interests'] : 'none');
    }
    return $lines;
}

/** Keep programs separate and cap the complete prompt size. Oversize single
 * entries are rejected by analyze_pair_batch, not silently truncated. */
function rec_program_batches(array $todo): Generator
{
    $groups = [];
    foreach ($todo as $pair) $groups[(string) $pair['program']['id']][] = $pair;
    foreach ($groups as $group) {
        $batch = [];
        foreach ($group as $pair) {
            $next = array_merge($batch, [$pair]);
            if ($batch && (count($next) > REC_PAIRS_PER_CALL || strlen(build_pair_prompt(rec_pair_lines($next))) > REC_MAX_PROMPT_BYTES)) {
                yield $batch;
                $batch = [];
            }
            $batch[] = $pair;
        }
        if ($batch) yield $batch;
    }
}

/** Verify a judgment before caching it, and again when it is read from cache.
 * Explicit none remains none. Invalid data is unresolved, never fabricated.
 */
function rec_validate_pair_verdict(array $pair, array $entry): ?array
{
    if (!is_string($entry['match_type'] ?? null)) return null;
    $type = strtolower(trim($entry['match_type']));
    if (!in_array($type, ['none', 'minor', 'related', 'direct'], true)) return null;
    if (!isset($entry['match_percent']) || !is_numeric($entry['match_percent'])) return null;
    $score = (float) $entry['match_percent'];
    if (!is_finite($score) || floor($score) !== $score || $score < 0 || $score > 100) return null;
    // Explicit none wins even if a scorer incorrectly gave it a positive percentage.
    if ($type !== 'none') {
        $bounds = ['direct' => [70,100], 'related' => [40,69], 'minor' => [15,39]];
        if ($score < $bounds[$type][0] || $score > $bounds[$type][1]) return null;
        if (!is_array($entry['matched_skills'] ?? null) || !is_string($entry['explanation'] ?? null)) return null;
        $skill = (string) ($pair['youth']['skills'] ?? '');
        $claims = $entry['matched_skills'];
        if (!$claims || trim($entry['explanation']) === '') return null;
        // Every claim must be text copied from this skill; no interest-derived evidence.
        foreach ($claims as $claim) {
            if (!is_string($claim) || strlen(trim($claim)) < 2 || stripos($skill, trim($claim)) === false) return null;
        }
        if (!empty($entry['matched_interests'])) return null;
        // Catch explicit other-program names in the explanation. This is a
        // mismatch signal, not a general semantic classifier. Multiple named
        // programs are allowed when the requested one is also named.
        $target = competency_program_id((string) $pair['program']['name']);
        $mentioned = rec_explanation_programs($entry['explanation']);
        if ($target !== null && $mentioned && !in_array($target, $mentioned, true)) return null;
    }
    $verdict = normalize_verdict($entry);
    $verdict['_pair_key'] = (string) ($pair['key'] ?? '');
    return $verdict;
}

function rec_explanation_programs(string $explanation): array
{
    // Use distinctive program titles rather than generic words such as "food".
    $aliases = [
        'barber' => '~\bbarber(?:ing|\s+training)\b~iu',
        'organic' => '~\borganic\s+agriculture(?:\s+production)?\b~iu',
        'digital' => '~\bcanva\s+(?:and|&)\s+(?:photoshop|photshop|photo\s+shop)(?:\s+training)?\b~iu',
        'processing' => '~\bfood\s+processing\s+nc\s*(?:ii|2)\b|\bfood\s+processing\s+(?:training\s+)?program\b~iu',
        'rug' => '~\brug\s*making\b~iu',
        'pastry' => '~\bbread\s+(?:and|&)\s+pastry(?:\s+production)?\b~iu',
        'business' => '~\bentrepreneurship\s+development\b~iu',
    ];
    $found = [];
    foreach ($aliases as $id => $regex) if (preg_match($regex, $explanation) === 1) $found[] = $id;
    return $found;
}

/** Retry only unresolved entries, with smaller sub-batches. An optional
 * transport is for offline tests; deployed code calls the real Gemini API. */
function analyze_pair_batch(array $batch, ?float $deadline = null, ?callable $transport = null): array
{
    $transport ??= 'gemini_generate';
    $verdicts = [];
    $pending = array_keys($batch);
    $lastError = null;
    for ($round = 0; $round < 3 && $pending; $round++) {
        // First call uses the bounded batch; retries reduce the number of entries.
        $limit = $round === 0 ? REC_PAIRS_PER_CALL : ($round === 1 ? 8 : 1);
        foreach (array_chunk($pending, $limit) as $indices) {
            if ($deadline !== null && microtime(true) + 3 >= $deadline) {
                return ['ok' => false, 'verdicts' => $verdicts, 'error' => 'Analysis step time budget reached.', 'deferred' => true];
            }
            $subset = [];
            foreach ($indices as $idx) $subset[] = $batch[$idx];
            $prompt = build_pair_prompt(rec_pair_lines($subset));
            if (strlen($prompt) > REC_MAX_PROMPT_BYTES) {
                return ['ok' => false, 'verdicts' => $verdicts, 'error' => 'A skill description is too long for the safe Gemini request limit. Separate it into shorter complete skills.'];
            }
            $result = $transport($prompt, $deadline);
            if (!$result['ok']) {
                // Service overload/rate limit: existing bounded transport retries apply.
                // Keep completed pairs; do not flood the API or invent none judgments.
                return ['ok' => false, 'verdicts' => $verdicts, 'error' => $result['error'], 'deferred' => !empty($result['deferred'])];
            }
            $parsed = json_decode($result['text'], true);
            if (!is_array($parsed) || array_values($parsed) !== $parsed) {
                $lastError = 'Gemini returned malformed JSON.';
                continue;
            }
            // Reject duplicate IDs entirely, rather than accepting whichever appeared first.
            $byNo = []; $dupes = [];
            foreach ($parsed as $entry) {
                if (!is_array($entry)) continue;
                $id = $entry['i'] ?? null;
                if (!is_int($id) || $id < 1 || $id > count($indices)) continue;
                if (isset($byNo[$id])) $dupes[$id] = true;
                $byNo[$id] = $entry;
            }
            foreach ($byNo as $id => $entry) {
                if (isset($dupes[$id])) continue;
                $idx = $indices[$id - 1];
                $verified = rec_validate_pair_verdict($batch[$idx], $entry);
                if ($verified !== null) $verdicts[$idx] = $verified;
            }
        }
        $pending = array_values(array_filter($pending, static fn($idx) => !isset($verdicts[$idx])));
    }
    return ['ok' => !$pending, 'verdicts' => $verdicts, 'error' => $pending ? ($lastError ?? 'Some Gemini judgments could not be verified. Completed judgments were retained; run again to retry unresolved entries.') : null];
}

/**
 * FUNCTION SUMMARY: Formats a saved timestamp as Philippine time (UTC+8) so
 * History dates always read correctly regardless of the server's timezone.
 *
 * Formats a Unix timestamp in Philippine time (Asia/Manila, UTC+8, no daylight
 * saving), whatever timezone the server itself runs in. History times come from
 * Supabase as UTC; date() would print them in the server's own timezone
 * (usually UTC), i.e. 8 hours behind.
 */
function ph_date(string $format, int $timestamp): string
{
    return (new DateTimeImmutable('@' . $timestamp))
        ->setTimezone(new DateTimeZone('Asia/Manila'))
        ->format($format);
}

/**
 * FUNCTION SUMMARY: Makes the 1-2 letter initials shown in a person's avatar circle.
 *
 * Two-letter initials for an avatar circle, e.g. "Kevin Alvarado" -> "KA".
 */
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
 * FUNCTION SUMMARY: Breaks a program name (e.g. "Food Processing NC II") into
 * its meaningful keywords, ignoring filler words like "and", "training", "NC".
 *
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
 * FUNCTION SUMMARY: Counts how many of a program's keywords appear in a block
 * of text (a youth's skills + interests). More hits = stronger word overlap.
 *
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
 * FUNCTION SUMMARY: One-call convenience version of the keyword overlap score:
 * takes a program NAME and a text block, returns the number of shared keywords.
 *
 * Free, instant, deterministic keyword-overlap score between a program
 * name and a block of youth text (skills + interests). This is what
 * powers the "Recommended Programs" demand list AND the sort hint for
 * the AI call (which judgments to ask about first). Returns a plain
 * integer count of overlapping meaningful words.
 *
 * Kept as-is for any single-shot callers; the hot loops below call
 * program_keywords() + keyword_overlap_from_words() directly instead so
 * the program name isn't re-parsed on every youth iteration.
 */
function keyword_overlap(string $programName, string $combinedText): int
{
    return keyword_overlap_from_words(program_keywords($programName), $combinedText);
}

/**
 * FUNCTION SUMMARY: Puts an age into one of the page's brackets
 * (15-17, 18-20, 21-24, 25-30, 31+).
 *
 * Buckets an age into the standard youth-program brackets used throughout this page.
 */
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
 * FUNCTION SUMMARY: Applies the sidebar filters (category, employment, barangay,
 * age range, skills text) and returns only the youth who pass all of them.
 *
 * Powers the "Filter Recommendations" panel. Narrows the youth pool used
 * only by the free, instant "Recommended Programs" demand list (and its
 * supporting age chart) below. This is entirely additive, standalone
 * logic: it never touches $youthList itself or the Gemini prompt in the
 * AI-verified pipeline -- that pipeline keeps matching against the full,
 * unfiltered youth population exactly as before, since it must not change.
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
 * FUNCTION SUMMARY: Converts a program's demand percentage into the
 * High / Moderate / Low Demand badge (80%+ / 50%+ / below 50%).
 *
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
 * FUNCTION SUMMARY: Picks an emoji icon and a color tone for a program's avatar
 * square by looking for keywords (cook, weld, farm...) in the program name.
 *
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
 * FUNCTION SUMMARY: Works out a youth's priority tier (Very High ... Minimal)
 * from their category (OSY/ISY/Graduated) and whether they are unemployed.
 *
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

/**
 * FUNCTION SUMMARY: Returns the highest match % a youth is allowed to display,
 * based on their priority tier (higher-priority tiers can show higher scores).
 *
 * Highest match % a candidate may DISPLAY, by priority tier (rank from
 * priority_tier(): 0 = Very High ... 5 = Minimal, 99 = Unranked).
 * Applied AFTER the AI verdict, so it never changes what is sent to Gemini,
 * what is cached, or which candidates are considered. Edit the numbers freely.
 */
function priority_percent_cap(int $rank): int
{
    $caps = [
        0 => 100, // OSY + Unemployed       (Very High)
        1 => 95,  // OSY + Employed         (High)
        2 => 90,  // ISY + Unemployed       (Moderate)
        3 => 85,  // ISY + Employed         (Low)
        4 => 80,  // Graduated + Unemployed (Very Low)
        5 => 75,  // Graduated + Employed   (Minimal)
    ];
    return $caps[$rank] ?? 75; // Unranked / data gap: same as the lowest tier
}

/**
 * FUNCTION SUMMARY: Builds a "?key=value&..." URL query string for the sort
 * dropdown and pagination links.
 *
 * Small helper for building pagination/sort/filter links on the demand list.
 */
function rec_query_string(array $params): string
{
    return '?' . http_build_query($params);
}

/**
 * FUNCTION SUMMARY: Returns the list of recommended youth for ONE program
 * (one entry per youth, strongest match first), optionally limited to the
 * youth who pass the sidebar filters. Used by each row's "View Details" dropdown.
 *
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

// =====================================================================
// ADD-ON: "Suggest Programs" (display only, one button for ALL youth)
// Reads the skills already loaded from youth_records, groups them (same
// skill_tokens() splitting the analysis uses), and asks Gemini for the 3
// best training PROGRAM NAMES per distinct skill -- even if those programs
// don't exist in training_programs yet. Writes nothing to the database and
// does not touch any matching logic. Answers are cached per skill in the
// session so repeat clicks are instant.
// =====================================================================

/**
 * Asks Gemini for 3 program names for each skill in $skills (one call).
 * @param string[] $skills
 * @return array{ok: bool, programs: array<string, string[]>, error: ?string}
 */
function suggest_programs_for_skill_batch(array $skills): array
{
    $lines = [];
    $byNo = [];
    foreach (array_values($skills) as $n => $skill) {
        $lines[] = '[' . ($n + 1) . '] ' . $skill;
        $byNo[$n + 1] = (string) $skill;
    }
    $prompt = "A Philippine municipal youth office wants to suggest livelihood/skills training programs for youth "
        . "based ONLY on a listed skill. For EACH numbered skill below, suggest the 3 best training programs, "
        . "using TESDA-style program names (for example: \"Dressmaking NC II\", \"Bread and Pastry Production NC II\", "
        . "\"Welding NC I\"). The programs do NOT need to exist locally; pick the most fitting real-world programs, "
        . "best first. Program names only, no explanations.\n\n"
        . "SKILLS:\n" . implode("\n", $lines) . "\n\n"
        . "Return a JSON array with EXACTLY one object per skill, each with exactly these keys: "
        . "\"i\" (the number in square brackets) and \"programs\" (array of exactly 3 short strings). "
        . "Respond with ONLY the JSON array.";

    $result = gemini_generate($prompt);
    if (!$result['ok']) {
        return ['ok' => false, 'programs' => [], 'error' => $result['error']];
    }
    $parsed = json_decode($result['text'], true);
    if (!is_array($parsed)) {
        return ['ok' => false, 'programs' => [], 'error' => 'Gemini\'s response could not be understood. Try again.'];
    }
    $out = [];
    foreach ($parsed as $entry) {
        if (!is_array($entry) || !isset($entry['i']) || !is_numeric($entry['i']) || !isset($byNo[(int) $entry['i']])) {
            continue;
        }
        $names = [];
        foreach ((array) ($entry['programs'] ?? []) as $item) {
            if (is_string($item) && trim($item) !== '') {
                $names[] = mb_substr(trim($item), 0, 70);
            }
        }
        $names = array_slice(array_values(array_unique($names)), 0, 3);
        if (!empty($names)) {
            $out[$byNo[(int) $entry['i']]] = $names;
        }
    }
    return ['ok' => true, 'programs' => $out, 'error' => null];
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
// These 7 reads are all independent of each other (none depends on
// another's result), so instead of waiting for each HTTP round trip to
// finish before starting the next one, fire them all at once and wait
// for the slowest -- same tables, same columns, same filters, same
// result shapes as before, just not queued sequentially. See
// supabase_request_multi() in includes/supabase_client.php.
//
// training_invitations (pending only) lets each candidate card show
// "Invitation pending" instead of an Invite button that would just bounce
// off the one-pending-invite-per-youth rule.
//
// training_waitlist is optional: if the table does not exist yet, that read
// simply fails and the waitlist buttons stay hidden (see $waitlistAvailable).
[$youthListRaw, $programsListRaw, $historyRaw, $statsRaw, $invRaw, $enrollRaw, $waitRaw] = supabase_request_multi([
    ['method' => 'GET', 'path' => '/rest/v1/youth_records?select=id,full_name,barangay,age,sex,category,employment_status,skills,interests,auth_user_id,mobile_number&order=full_name.asc,id.asc&limit=1000', 'headers' => ['Authorization: Bearer ' . $accessToken]],
    ['method' => 'GET', 'path' => '/rest/v1/training_programs?select=id,name,status,slots,start_date&order=name.asc', 'headers' => ['Authorization: Bearer ' . $accessToken]],
    ['method' => 'GET', 'path' => '/rest/v1/youth_training_history?select=youth_id,completed_programs,dropped_programs,ongoing_programs', 'headers' => ['Authorization: Bearer ' . $accessToken]],
    ['method' => 'POST', 'path' => '/rest/v1/rpc/get_dashboard_stats', 'headers' => ['Authorization: Bearer ' . $accessToken], 'body' => []],
    ['method' => 'GET', 'path' => '/rest/v1/training_invitations?select=program_id,youth_id,status,created_at&order=created_at.desc&limit=5000', 'headers' => ['Authorization: Bearer ' . $accessToken]],
    ['method' => 'GET', 'path' => '/rest/v1/training_enrollments?select=program_id,youth_id,status&limit=5000', 'headers' => ['Authorization: Bearer ' . $accessToken]],
    ['method' => 'GET', 'path' => '/rest/v1/training_waitlist?select=id,program_id,youth_id,created_at&order=created_at.asc&limit=5000', 'headers' => ['Authorization: Bearer ' . $accessToken]],
]);

$youthListResult = supabase_select_shape($youthListRaw);
$youthList = $youthListResult['rows'];
if (!$youthListResult['ok']) {
    $connectionError = $youthListResult['error'];
}

// PostgREST returns at most 1000 rows per request -- keep fetching pages until everyone is loaded.
if ($youthListResult['ok'] && count($youthList) >= 1000) {
    for ($offset = 1000; $offset < 20000; $offset += 1000) {
        $more = supabase_select(
            $accessToken, 'youth_records',
            'select=id,full_name,barangay,age,sex,category,employment_status,skills,interests,auth_user_id,mobile_number&order=full_name.asc,id.asc&limit=1000&offset=' . $offset
        );
        if (!($more['ok'] ?? false) || empty($more['rows'])) {
            break;
        }
        $youthList = array_merge($youthList, $more['rows']);
        if (count($more['rows']) < 1000) {
            break;
        }
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['suggest_all'])) {
    header('Content-Type: application/json');
    header('Cache-Control: no-store');
    if (!hash_equals((string) ($_SESSION['csrf_token'] ?? ''), (string) ($_POST['csrf_token'] ?? ''))) {
        http_response_code(403);
        echo json_encode(['ok' => false, 'rows' => [], 'remaining' => 0, 'error' => 'Session expired. Reload the page.']);
        exit;
    }
    ignore_user_abort(true);   // keep working (and save results) even if the person leaves the page
    set_time_limit(150);

    // Copy the cache out of the session, then RELEASE the session so other pages never wait on this request.
    $suggestCache = is_array($_SESSION['rec_skill_program_suggestions'] ?? null) ? $_SESSION['rec_skill_program_suggestions'] : [];
    session_write_close();

    $skillCounts = [];
    $skillYouthIds = [];
    foreach ($youthList as $sy) {
        foreach (skill_tokens($sy) as $tok) {
            $tok = (string) $tok;
            $skillCounts[$tok] = ($skillCounts[$tok] ?? 0) + 1;
            $skillYouthIds[$tok][(string) ($sy['id'] ?? '')] = true;
        }
    }
    arsort($skillCounts);

    $cacheKeyFor = static fn(string $skill): string => md5(GEMINI_MODEL . '|suggest-all-v1|' . $skill);
    $todoSkills = [];
    foreach (array_keys($skillCounts) as $sk) {
        $sk = (string) $sk;
        if (empty($suggestCache[$cacheKeyFor($sk)])) {
            $todoSkills[] = $sk;
        }
    }

    $suggestError = null;
    $newlyCached = [];
    $suggestDeadline = microtime(true) + 40;
    foreach (array_chunk($todoSkills, 40) as $chunk) {
        if (microtime(true) > $suggestDeadline) {
            break;
        }
        $res = suggest_programs_for_skill_batch($chunk);
        foreach ($res['programs'] as $sk => $names) {
            $k = $cacheKeyFor((string) $sk);
            $suggestCache[$k] = $names;
            $newlyCached[$k] = $names;
        }
        if (!$res['ok']) {
            $suggestError = $res['error'];
            break;
        }
    }

    // Briefly re-open the session ONLY to save what was learned, then release it again.
    if (!empty($newlyCached)) {
        @session_start();
        $_SESSION['rec_skill_program_suggestions'] = array_merge(
            is_array($_SESSION['rec_skill_program_suggestions'] ?? null) ? $_SESSION['rec_skill_program_suggestions'] : [],
            $newlyCached
        );
        session_write_close();
    }

    $normProgram = static fn($v): string => strtolower(trim((string) preg_replace('/\s+/', ' ', (string) $v)));
    $existingProgramNames = [];
    $existingRes = supabase_select($accessToken, 'training_programs', 'select=name');
    foreach ($existingRes['rows'] ?? [] as $exRow) {
        $existingProgramNames[$normProgram($exRow['name'] ?? '')] = true;
    }

    $suggestRows = [];
    $suggestRemaining = 0;
    $programDemand = [];
    foreach ($skillCounts as $sk => $n) {
        $names = $suggestCache[$cacheKeyFor((string) $sk)] ?? null;   // read from the local copy, not $_SESSION
        if (empty($names)) {
            $suggestRemaining++;
            continue;
        }
        $names = array_values(array_filter($names, static fn($nm) => !isset($existingProgramNames[$normProgram($nm)])));
        if (empty($names)) {
            continue;
        }
        $gIds = skill_group_ids((string) $sk);
        $suggestRows[] = ['skill' => (string) $sk, 'youth' => (int) $n, 'programs' => $names,
            'group' => $gIds ? skill_group_icon($gIds[0]) . ' ' . skill_group_label($gIds[0]) : ''];

        foreach ($names as $pos => $pname) {
            $pk = strtolower(trim((string) preg_replace('/\s+/', ' ', $pname)));
            if (!isset($programDemand[$pk])) {
                $programDemand[$pk] = ['name' => $pname, 'youth' => [], 'rank' => 0];
            }
            foreach (array_keys($skillYouthIds[(string) $sk] ?? []) as $yid) {
                $programDemand[$pk]['youth'][$yid] = true;
            }
            $programDemand[$pk]['rank'] += $pos;
        }
    }
    uasort($programDemand, static function ($a, $b) {
        $byYouth = count($b['youth']) <=> count($a['youth']);
        return $byYouth !== 0 ? $byYouth : $a['rank'] <=> $b['rank'];
    });
    $topPrograms = [];
    foreach (array_slice($programDemand, 0, 3) as $pd) {
        $topPrograms[] = ['name' => $pd['name'], 'youth' => count($pd['youth'])];
    }
    echo json_encode(['ok' => $suggestError === null, 'rows' => $suggestRows, 'top' => $topPrograms, 'remaining' => $suggestRemaining, 'error' => $suggestError]);
    exit;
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

// ---- Invitation + enrollment state, per program ----
// Used for: the slots-left bar, the invitation progress line, the state shown
// on each candidate card (Enrolled / Invited / Declined), the bulk-invite
// controls, and keeping people who DECLINED a program out of its next analysis.
//
// Latest invitation per (program, youth). Rows arrive newest-first, so the first
// one seen wins; cancelled invitations are ignored (they never happened, as far
// as the youth is concerned).
$invResult = supabase_select_shape($invRaw);
$inviteStateByProgram = [];   // programId => youthId => 'pending' | 'accepted' | 'declined'
$inviteCountsByProgram = [];  // programId => ['pending' => n, 'accepted' => n, 'declined' => n]
foreach ($invResult['rows'] ?? [] as $invRow) {
    $invStatus = (string) ($invRow['status'] ?? '');
    if ($invStatus === 'cancelled' || $invStatus === '') {
        continue;
    }
    $invProgram = (string) $invRow['program_id'];
    $invYouth = (string) $invRow['youth_id'];
    if (isset($inviteStateByProgram[$invProgram][$invYouth])) {
        continue;
    }
    $inviteStateByProgram[$invProgram][$invYouth] = $invStatus;
    $inviteCountsByProgram[$invProgram][$invStatus] = ($inviteCountsByProgram[$invProgram][$invStatus] ?? 0) + 1;
}

// Who is currently in each program (ongoing or completed -- not dropped).
$enrollResult = supabase_select_shape($enrollRaw);
$enrolledByProgram = [];      // programId => youthId => true
foreach ($enrollResult['rows'] ?? [] as $enrRow) {
    if (($enrRow['status'] ?? '') !== 'dropped') {
        $enrolledByProgram[(string) $enrRow['program_id']][(string) $enrRow['youth_id']] = true;
    }
}

// ---- Waitlist, per program ----
// Oldest first, so position #1 is who has waited longest. Anyone who has since
// been invited (pending/accepted) or enrolled is no longer waiting: they are
// left out here and their old waitlist row is deleted in the background.
$waitResult = supabase_select_shape($waitRaw);
$waitlistAvailable = $waitResult['ok'];
$waitlistByProgram = [];      // programId => youthId => position (1-based)
if ($waitlistAvailable) {
    $waitPositions = [];
    $staleWaitRowIds = [];
    foreach ($waitResult['rows'] as $waitRow) {
        $wPid = (string) ($waitRow['program_id'] ?? '');
        $wYid = (string) ($waitRow['youth_id'] ?? '');
        if ($wPid === '' || $wYid === '') {
            continue;
        }
        $wState = (string) ($inviteStateByProgram[$wPid][$wYid] ?? '');
        if (isset($enrolledByProgram[$wPid][$wYid]) || $wState === 'pending' || $wState === 'accepted') {
            if (!empty($waitRow['id'])) {
                $staleWaitRowIds[] = (string) $waitRow['id'];
            }
            continue;
        }
        $waitPositions[$wPid] = ($waitPositions[$wPid] ?? 0) + 1;
        $waitlistByProgram[$wPid][$wYid] = $waitPositions[$wPid];
    }
    // CHANGED: the head is view only, so only the focal person cleans up stale waitlist rows.
    if ($isFocal) {
        foreach (array_slice($staleWaitRowIds, 0, 25) as $staleId) {
            supabase_delete($accessToken, 'training_waitlist', $staleId);
        }
    }
}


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
    // Inline function: counts a filter as "active" when it holds any non-empty value.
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
// Completed programs are never recommended, so they are left out of the list.
$programsForRanking = array_values(array_filter($programsList, static fn($p) => ($p['status'] ?? '') !== 'Completed'));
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
// One button ("Find Best Matches") runs a single AI-verified pass
// over the whole dataset and returns the strongest youth-program matches
// overall.
//
// HOW IT SCALES: the AI judges each distinct SKILL against each program (not
// each youth), and the answers are saved in recommendation_pair_verdicts. Every
// youth who lists that skill reuses the saved answer, so EVERY youth with a
// related skill is recommended, and the cost depends on how many different
// skills exist -- not on how many youth there are. Youth with no skills or
// interests, or none related to a program, are not listed for that program.
//
// NOTHING IN THIS BLOCK IS TOUCHED BY THE "VIEW DETAILS" CHANGE FURTHER
// DOWN -- View Details only reads $recommendations after it's built here;
// it never changes how it's computed.
//
// (BACKGROUND RUN: when $bgMode is true this same block is one step of a background
// job. The only differences are at its two exits: instead of redirecting, the step
// reports 'pending' / 'done' / 'error' as JSON via rec_bg_finish_step().)
$recommendations = null;

if ($runAnalysis) {
    if (empty($youthList)) {
        $connectionError = 'No youth records exist yet to match against.';
    } elseif (empty($programsList)) {
        $connectionError = 'No training programs exist yet to match against.';
    } else {
        // ---- 1. Distinct (program, skill) judgments ----
        $youthTokens = [];   // youth id => [skill, ...]
        $tokenOwner = [];    // skill => first youth who has it (stored with the saved verdict)
        foreach ($youthList as $y) {
            $toks = rec_matching_tokens($y);
            if (empty($toks)) {
                continue;    // no demonstrated skills: nothing to match
            }
            $youthTokens[(string) $y['id']] = $toks;
            foreach ($toks as $t) {
                if (!isset($tokenOwner[$t])) {
                    $tokenOwner[$t] = $y['id'];
                }
            }
        }
        $pairs = [];
        foreach ($programsList as $p) {
            if (($p['status'] ?? '') === 'Completed') {
                continue;   // completed programs are never recommended
            }
            $pw = program_keywords($p['name']);
            $pg = program_group_ids((string) $p['name']);   // skill-type groups of this program (ordering hint only)
            foreach ($tokenOwner as $token => $ownerId) {
                $token = (string) $token;
                $fp = token_fingerprint((string) $p['name'], $token);
                $pairs[] = [
                    'program' => $p,
                    'youth' => ['skills' => $token, 'interests' => ''],   // what the AI is shown
                    'youth_id' => $ownerId,
                    'fp' => $fp,
                    'key' => $p['id'] . '|' . $fp,
                    'score' => keyword_overlap_from_words($pw, $token) + skill_group_affinity($pg, (string) $token),
                ];
            }
        }

        // ---- 2. Reuse saved verdicts ----
        // A judgment whose inputs haven't changed already has a verdict from an
        // earlier analysis. Reusing it is what makes repeated analyses identical
        // -- and fast, and gentle on the AI quota.
        $verdicts = [];        // key => normalized verdict
        $cacheReadable = true;
        $pairByKey = array_column($pairs, null, 'key');
        $fingerprints = array_values(array_unique(array_column($pairs, 'fp')));
        foreach (array_chunk($fingerprints, 100) as $fpChunk) {
            $cacheRes = supabase_select(
                $accessToken, 'recommendation_pair_verdicts',
                'select=program_id,fingerprint,verdict&fingerprint=in.(' . implode(',', $fpChunk) . ')'
            );
            if (!($cacheRes['ok'] ?? false)) {
                $cacheReadable = false;
                break;
            }
            foreach ($cacheRes['rows'] as $cacheRow) {
                $key = ($cacheRow['program_id'] ?? '') . '|' . ($cacheRow['fingerprint'] ?? '');
                $pair = $pairByKey[$key] ?? null;
                $candidate = $cacheRow['verdict'] ?? null;
                if ($pair === null || !is_array($candidate)) continue;
                if (($candidate['_pair_key'] ?? null) !== $key) continue;
                $verified = rec_validate_pair_verdict($pair, $candidate);
                if ($verified !== null) $verdicts[$key] = $verified;
            }
        }

        // ---- 3. Ask the AI only about judgments with no saved verdict ----
        $todo = [];
        foreach ($pairs as $pair) {
            if (!isset($verdicts[$pair['key']])) {
                $todo[] = $pair;
            }
        }
        // Likeliest matches first, so a time-limited run still covers the important ones.
        usort($todo, static function ($a, $b) {
            // Inline function: sorts by keyword score (highest first), then by key for a stable order.
            return $a['score'] !== $b['score'] ? $b['score'] <=> $a['score'] : strcmp($a['key'], $b['key']);
        });

        $newCacheRows = [];
        $aiError = null;
        $unjudged = 0;
        $aiDeadline = microtime(true) + REC_AI_TIME_BUDGET;
        foreach (rec_program_batches($todo) as $batch) {
            if (microtime(true) > $aiDeadline) {
                $unjudged += count($batch);
                continue;
            }
            $got = analyze_pair_batch($batch, $aiDeadline);
            foreach ($got['verdicts'] as $batchIdx => $verdict) {
                $pair = $batch[$batchIdx];
                $verdicts[$pair['key']] = $verdict;
                $newCacheRows[] = [
                    'program_id' => $pair['program']['id'],
                    'youth_id' => $pair['youth_id'],
                    'fingerprint' => $pair['fp'],
                    'verdict' => $verdict,
                    'model' => GEMINI_MODEL,
                ];
            }
            if (!$got['ok']) {
                if (!empty($got['deferred']) && !empty($newCacheRows)) {
                    // No verdict was fabricated; resume unresolved pairs from the cache.
                    $unjudged += count($batch) - count($got['verdicts']);
                    break;
                }
                $aiError = $got['error'];
                break;
            }
        }

        $unjudged = 0;
        foreach ($pairs as $pair) {
            if (!isset($verdicts[$pair['key']])) $unjudged++;
        }

        // Save what was learned -- even on a partial failure, so retrying is quick
        // and gives the same answers for everything already judged.
        $cacheWritable = true;
        foreach (array_chunk($newCacheRows, 100) as $rowsChunk) {
            $saveRes = supabase_insert($accessToken, 'recommendation_pair_verdicts', $rowsChunk);
            if (!($saveRes['ok'] ?? false)) {
                $cacheWritable = false;
                break;
            }
        }
        if (!$cacheReadable || !$cacheWritable) {
            // One-time notice shown after the redirect below.
            $_SESSION['flash_error'] = 'Analysis results are not being saved, so running Find Best Matches again may give different matches. Run sql/recommendation_verdict_cache.sql in Supabase to fix this.';
        }

        // Out of time but still making progress: carry straight on in a fresh request
        // (the loading screen stays up) instead of making the user click again.
        if ($aiError === null && $unjudged > 0 && !empty($newCacheRows) && $cacheWritable && $cacheReadable) {
            if ($bgMode) {
                // Background run: report "more to do"; the next poll continues from the saved verdicts.
                rec_bg_finish_step('pending');
            }
            header('Location: ' . strtok($_SERVER['REQUEST_URI'], '?') . '?run=1');
            exit;
        }

        if ($aiError !== null) {
            $connectionError = $aiError;
        } elseif ($unjudged > 0) {
            $connectionError = 'Analysis could not finish because results are not being saved. Run sql/recommendation_verdict_cache.sql in Supabase, then click Find Best Matches again.';
        } else {
            // ---- 4. Recommend every youth who has at least one skill with a verified genuine match ----
            $recommendations = [];
            foreach ($programsList as $p) {
                if (($p['status'] ?? '') === 'Completed') {
                    continue;   // completed programs are never recommended
                }
                $pid = (string) $p['id'];
                $programName = (string) $p['name'];
                foreach ($youthList as $y) {
                    $yid = (string) $y['id'];
                    if (!isset($youthTokens[$yid])) {
                        continue;
                    }
                    // (Declined youth are NOT skipped any more: a youth who declined
                    // an invitation can be recommended again in the next run.)

                    // Best verified skill for this program.
                    $bestPercent = 0;
                    $bestAdjusted = 0;        // CHANGED: score used to pick the best skill (related -5, minor -10)
                    $bestType = 'direct';     // CHANGED: direct | related | minor
                    $bestToken = '';
                    $bestExplanation = '';
                    foreach ($youthTokens[$yid] as $token) {
                        $entry = $verdicts[$pid . '|' . token_fingerprint($programName, $token)] ?? null;
                        if ($entry === null
                            || ($entry['match_type'] ?? 'none') === 'none'          // CHANGED: unrelated -> skip
                            || (int) $entry['match_percent'] < REC_MIN_MATCH_PERCENT) {
                            continue;
                        }
                        // Cross-check the AI's claim against the real skill text.
                        $claimed = false;
                        foreach (array_merge($entry['matched_skills'], $entry['matched_interests']) as $claim) {
                            if (stripos($token, $claim) !== false) {
                                $claimed = true;
                                break;
                            }
                        }
                        if (!$claimed) {
                            continue;   // the AI's claim isn't in the real skill text: ignore it
                        }
                        // Apply local competency review to both fresh and cached Gemini verdicts.
                        // Never create a match from no verdict or an explicit none.
                        $entry = competency_finalize_verdict($programName, (string) $token, $entry, false, false);
                        if ($entry === null || ($entry['match_type'] ?? 'none') === 'none'
                            || (int) $entry['match_percent'] < REC_MIN_MATCH_PERCENT) continue;
                        // CHANGED: a direct skill beats an equally-scored related or minor one
                        $entryType = (string) ($entry['match_type'] ?? 'minor');
                        $entryPenalty = $entryType === 'related' ? REC_RELATED_PENALTY : ($entryType === 'minor' ? REC_MINOR_PENALTY : 0);
                        $entryAdjusted = (int) $entry['match_percent'] - $entryPenalty;
                        if ($entryAdjusted > $bestAdjusted) {
                            $bestAdjusted = $entryAdjusted;
                            $bestPercent = (int) $entry['match_percent'];
                            $bestType = $entryType;
                            $bestToken = $token;
                            $bestExplanation = $entry['explanation'];
                        }
                    }
                    if ($bestPercent === 0) {
                        continue;   // unrelated: not listed
                    }

                    $baseMatchPercent = $bestPercent;
                    $explanation = $bestExplanation !== '' ? $bestExplanation : 'Matched on the listed skill "' . $bestToken . '".';
                    $skillsText = (string) ($y['skills'] ?? '');
                    $employmentStatus = (string) ($y['employment_status'] ?? '');
                    // "Not employed" (anything other than exactly "Employed" --
                    // Unemployed, Underemployed, Student, etc.) is prioritized below,
                    // regardless of OSY/ISY classification.
                    $isUnemployed = strcasecmp(trim($employmentStatus), 'Employed') !== 0;
                    $isOsy = ($y['category'] ?? '') === 'OSY';
                    $category = (string) ($y['category'] ?? '');

                    // Six-tier priority (see priority_tier() above). Computed first now
                    // because it also sets the display cap below.
                    $tier = priority_tier($category, $isUnemployed);

                    // Deterministic priority boost on top of the AI's semantic score:
                    // +10 for OSY, +5 for not-currently-employed, stacking for youth who
                    // are both, so priority candidates consistently rank and score higher.
                    $priorityBoost = ($isOsy ? 10 : 0) + ($isUnemployed ? 5 : 0);
                    $matchPercent = min(100, $baseMatchPercent + $priorityBoost);
                    if ($priorityBoost > 0) {
                        $boostReason = $isOsy && $isUnemployed ? 'OSY + unemployed status' : ($isOsy ? 'OSY status' : 'unemployed status');
                        $explanation .= ' (Priority-boosted +' . $priorityBoost . '% for ' . $boostReason . '.)';
                    }

                    // Lower priority tiers can't display above their cap, however strong
                    // the skills match. The tier tie-break below still orders equal scores.
                    $tierCap = priority_percent_cap($tier['rank']);
                    if ($matchPercent > $tierCap) {
                        $matchPercent = $tierCap;
                        $explanation .= ' (Capped at ' . $tierCap . '% for ' . $tier['label'] . ' priority.)';
                    }

                    // CHANGED: the priority boost can never lift a weaker match type into a higher band
                    // (a minor match stays <= 39%, a related one <= 69%).
                    $typeCeiling = REC_TYPE_CEILING[$bestType] ?? 100;
                    if ($matchPercent > $typeCeiling) {
                        $matchPercent = $typeCeiling;
                        $explanation .= ' (Limited to ' . $typeCeiling . '% because this is a ' . $bestType . ' match.)';
                    }

                    // CHANGED: a RELATED (non-obvious) skill shows lower than a DIRECT one.
                    // Applied last, after boost and cap, so e.g. baking = 100% and cooking = 95%.
                    // A MINOR connection is labelled as such (its ceiling already keeps it low).
                    if ($bestType === 'related') {
                        $matchPercent = max(REC_MIN_MATCH_PERCENT, $matchPercent - REC_RELATED_PENALTY);
                        $explanation .= ' (Related skill, not a direct match: -' . REC_RELATED_PENALTY . '%.)';
                    } elseif ($bestType === 'minor') {
                        $explanation .= ' (Minor connection only.)';
                    }

                    $recommendations[] = [
                        'label' => $y['full_name'],
                        'program' => $programName,
                        'meta' => (int) $y['age'] . ' yrs · ' . ($y['sex'] ?? '—') . ' · ' . ($y['barangay'] ?? '—') . ' · ' . ($employmentStatus !== '' ? $employmentStatus : '—'),
                        'match_percent' => $matchPercent,
                        'base_match_percent' => $baseMatchPercent,
                        'match_type' => $bestType, // CHANGED: direct | related | minor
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
            }

            // Rank by match_percent, then the six-tier priority table. Youth tied on
            // BOTH are ordered randomly, so nobody is favored by name. The random
            // number is drawn once per entry BEFORE sorting (drawing it inside the
            // comparison would make the sort inconsistent), and the finished order is
            // saved in History, so viewing an old run always shows the same order.
            foreach ($recommendations as &$recTie) {
                $recTie['tie_break'] = random_int(0, PHP_INT_MAX);
            }
            unset($recTie);

            usort($recommendations, static function ($a, $b) {
                // Inline function: orders by match %, then priority tier, then the random tie-break.
                if ($a['match_percent'] !== $b['match_percent']) {
                    return $b['match_percent'] <=> $a['match_percent'];
                }
                if ($a['priority_rank'] !== $b['priority_rank']) {
                    return $a['priority_rank'] <=> $b['priority_rank'];
                }
                return $a['tie_break'] <=> $b['tie_break'];
            });

            // (The separate recommendation_log audit insert that used to be here was
            // removed: the analysis is saved to recommendation_analysis_runs just below,
            // and the youth dashboard now reads its matches from that table.)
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
$bgFreshResult = false;
$historySaved = false;
if ($recommendations !== null) {
    $encoded = json_encode($recommendations);
    $saveRun = $encoded === false ? ['ok' => false] : supabase_insert($accessToken, 'recommendation_analysis_runs', [[
        'created_by' => $userId,
        'recommendations' => $encoded,
    ]]);
    $historySaved = !empty($saveRun['ok']);
    if (!$historySaved) {
        $connectionError = 'The analysis finished but could not be saved to History. Previous results have not been changed. Check Supabase and run again.';
    }
}

// CHANGED: focal person sees only their own runs; the head (view only) sees the
// latest runs by anyone, i.e. the focal staff's. The head needs a SELECT policy
// on recommendation_analysis_runs for this to return rows.
$historyOwnerFilter = $isFocal ? '&created_by=eq.' . urlencode((string) $userId) : '';
$historyRunsResult = supabase_select(
    $accessToken, 'recommendation_analysis_runs',
    'select=id,recommendations,created_at,created_by' . $historyOwnerFilter . '&order=created_at.desc&limit=10'
);
$historyRuns = [];
if ($historyRunsResult['ok']) {
    foreach ($historyRunsResult['rows'] as $row) {
        $decodedRecs = is_array($row['recommendations']) ? $row['recommendations'] : json_decode((string) $row['recommendations'], true);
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
    // Verify this exact saved result, not simply whichever row is newest.
    if ($historySaved) {
        foreach ($historyRuns as $run) {
            if ($run['recommendations'] == $recommendations) {
                $recommendationsGeneratedAt = $run['generated_at'];
                $recommendationsHistoryRunId = $run['id'];
                $bgFreshResult = true;
                break;
            }
        }
        if (!$bgFreshResult) {
            $connectionError = 'The new analysis was saved but could not be verified in History. Reload History before starting another run.';
        }
    }
    $recommendationsGeneratedAt ??= time();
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
    if ($bgMode) {
        // Background run: finish the job and answer the poll with JSON (no redirect).
        if ($bgFreshResult) {
            rec_bg_finish_step('done', ['run_id' => $recommendationsHistoryRunId !== null ? (string) $recommendationsHistoryRunId : null]);
        }
        rec_bg_finish_step('error', ['error' => $connectionError ?? 'The analysis could not be completed. Please try again.']);
    }
    if ($connectionError !== null) {
        $_SESSION['rec_flash_error'] = $connectionError;
    }
    $redirectQuery = $recommendationsHistoryRunId !== null ? '?history_run=' . urlencode((string) $recommendationsHistoryRunId) : '';
    header('Location: ' . strtok($_SERVER['REQUEST_URI'], '?') . $redirectQuery);
    exit;
}

// ---- Never show recommendations for Completed programs (also cleans old History runs) ----
// Older saved runs were made before Completed programs were excluded, so they
// still contain them. Filtering here, at display time, hides those rows without
// touching the saved History itself.
if ($recommendations !== null) {
    $openProgramNames = [];
    foreach ($programsList as $p) {
        if (($p['status'] ?? '') !== 'Completed') {
            $openProgramNames[(string) $p['name']] = true;
        }
    }
    $recommendations = array_values(array_filter($recommendations, static function ($rec) use ($openProgramNames): bool {
        return isset($openProgramNames[(string) ($rec['program'] ?? '')]);
    }));
}

// ---- Leave out youth who are already in a DIFFERENT program ----
// A youth who is enrolled in (ongoing) or has completed any program is not
// recommended for another one -- they stay listed only under the program they
// are actually in (shown there with the "Enrolled" tag). Dropped enrollments
// don't count. Done here, at display time, rather than when the analysis runs:
// the saved History keeps the full AI-verified list, and what's shown always
// reflects who is enrolled TODAY (enrollments change after an analysis ran).
// Because the demand counts, the age chart and the pie chart below are all built
// from $recommendations, they automatically follow this filter too.
$excludedElsewhereByProgram = [];   // program name => how many youth were hidden for it
if ($recommendations !== null) {
    $programIdByName = [];
    foreach ($programsList as $p) {
        if (!isset($programIdByName[(string) $p['name']])) {
            $programIdByName[(string) $p['name']] = (string) $p['id'];
        }
    }
    $enrolledProgramsByYouth = [];  // youth id => [program id => true]
    foreach ($enrolledByProgram as $enrPid => $enrYouthSet) {
        foreach ($enrYouthSet as $enrYid => $_unused) {
            $enrolledProgramsByYouth[(string) $enrYid][(string) $enrPid] = true;
        }
    }
    $recommendations = array_values(array_filter($recommendations, static function ($rec) use ($programIdByName, $enrolledProgramsByYouth, &$excludedElsewhereByProgram): bool {
        // Inline function: keeps a recommendation only if the youth isn't enrolled in a DIFFERENT
        // program; otherwise counts them as "hidden elsewhere" for that program and drops them.
        $recPid = $programIdByName[(string) ($rec['program'] ?? '')] ?? null;
        foreach ($enrolledProgramsByYouth[(string) ($rec['youth_id'] ?? '')] ?? [] as $enrolledPid => $_unused) {
            if ($recPid === null || (string) $enrolledPid !== $recPid) {
                $name = (string) ($rec['program'] ?? '');
                $excludedElsewhereByProgram[$name] = ($excludedElsewhereByProgram[$name] ?? 0) + 1;
                return false;
            }
        }
        return true;
    }));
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
// matter how many times "Find Best Matches" is run. Once real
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
// shown inside the "Recommended Programs" panel itself, only once an
// analysis has actually been run (see the chart markup further down).
// The 31+ bracket is not charted.
$ageBucketLabels = ['15-17', '18-20', '21-24', '25-30'];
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
        $bucket = age_bucket((int) $rec['age']);
        if (!isset($ageBuckets[$bucket])) {
            continue;   // 31+ is not charted
        }
        $ageBuckets[$bucket]++;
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

// ---- Last-analysis notice, "Youth without a match" list, barangay chart ----
// All display-only aggregates on top of the already-built $recommendations;
// nothing here changes matching, scoring, or verification.
$newYouthCount = null;        // youth added after the shown analysis (null = could not be checked)
$newerYouthIds = [];
$analysisAgeDays = null;
$missingYouth = [];
$missingCounts = ['no_skills' => 0, 'added' => 0, 'no_match' => 0, 'in_program' => 0];
$missingLabels = [
    'no_skills' => 'No skills or interests',
    'added' => 'Added after analysis',
    'no_match' => 'No matching program',
    'in_program' => 'Already in a program',
];
$barangayLabels = [];
$barangayValues = [];

if ($recommendations !== null) {
    if ($recommendationsGeneratedAt !== null) {
        $analysisAgeDays = (int) floor((time() - (int) $recommendationsGeneratedAt) / 86400);
        // Best effort: if youth_records has no created_at column this just fails quietly
        // and the "new youth" notice is left out.
        $newerRes = supabase_select(
            $accessToken, 'youth_records',
            'select=id&created_at=gt.' . urlencode(gmdate('Y-m-d\TH:i:s\Z', (int) $recommendationsGeneratedAt)) . '&limit=1000'
        );
        if ($newerRes['ok'] ?? false) {
            foreach ($newerRes['rows'] as $newerRow) {
                $newerYouthIds[(string) $newerRow['id']] = true;
            }
            $newYouthCount = count($newerYouthIds);
        }
    }

    // Youth in the (filtered) pool who appear under no program at all.
    $recommendedIds = [];
    foreach ($recommendations as $rec) {
        $recommendedIds[(string) ($rec['youth_id'] ?? '')] = true;
    }
    $enrolledAnyProgram = [];
    foreach ($enrolledByProgram as $enrSetAny) {
        foreach ($enrSetAny as $enrYidAny => $_unused) {
            $enrolledAnyProgram[(string) $enrYidAny] = true;
        }
    }
    foreach ($filteredYouthList as $missY) {
        $missId = (string) $missY['id'];
        if (isset($recommendedIds[$missId])) {
            continue;
        }
        if (isset($enrolledAnyProgram[$missId])) {
            $missReason = 'in_program';
        } elseif (isset($newerYouthIds[$missId])) {
            $missReason = 'added';
        } elseif (empty(rec_matching_tokens($missY))) {
            $missReason = 'no_skills';
        } else {
            $missReason = 'no_match';
        }
        $missingCounts[$missReason]++;
        $missingYouth[] = [
            'name' => (string) ($missY['full_name'] ?? ''),
            'barangay' => (string) ($missY['barangay'] ?? ''),
            'category' => (string) ($missY['category'] ?? ''),
            'mobile' => (string) ($missY['mobile_number'] ?? ''),
            'reason' => $missReason,
        ];
    }
    $missingOrder = array_flip(array_keys($missingLabels));
    usort($missingYouth, static function ($a, $b) use ($missingOrder) {
        // Inline function: groups by reason (follow-up reasons first), then by name.
        if ($a['reason'] !== $b['reason']) {
            return $missingOrder[$a['reason']] <=> $missingOrder[$b['reason']];
        }
        return strcasecmp($a['name'], $b['name']);
    });

    // Distinct recommended youth per barangay (same filtered pool as the other charts), top 10.
    $filteredIdSet = array_flip(array_map('strval', $filteredYouthIds));
    $barangayCounts = [];
    $barangaySeen = [];
    foreach ($recommendations as $rec) {
        $bYid = (string) ($rec['youth_id'] ?? '');
        if ($bYid === '' || isset($barangaySeen[$bYid]) || !isset($filteredIdSet[$bYid])) {
            continue;
        }
        $barangaySeen[$bYid] = true;
        $bName = trim((string) ($rec['barangay'] ?? ''));
        if ($bName === '' || $bName === '—') {
            $bName = 'Unspecified';
        }
        $barangayCounts[$bName] = ($barangayCounts[$bName] ?? 0) + 1;
    }
    arsort($barangayCounts);
    $barangayCounts = array_slice($barangayCounts, 0, 10, true);
    $barangayLabels = array_map('strval', array_keys($barangayCounts));
    $barangayValues = array_values($barangayCounts);
}
$analysisIsStale = ($newYouthCount !== null && $newYouthCount > 0) || ($analysisAgeDays !== null && $analysisAgeDays >= REC_STALE_AFTER_DAYS);

$activeNav = 'recommend';
$subtitle = $recommendations !== null ? 'Most recommended youth-program matches, across all data' : 'AI-powered matching to connect youth with the right training and livelihood programs';
dashboard_header('recommend', 'Recommendations', $subtitle, ['/assets/css/youth_recommend.css']);
?>

<style>
  .rec-stale-bar { display:flex; flex-wrap:wrap; align-items:center; gap:0.5rem; margin:0 0 1rem; }
  .rec-stale-chip { display:inline-block; padding:0.2rem 0.65rem; border-radius:999px; font-size:0.75rem; font-weight:600; border:1px solid #d7dde8; background:#f7f9fc; color:#3a4352; }
  .rec-stale-chip.is-warn { background:#fdf3dc; border-color:#f0d9a0; color:#8a5a00; }
  .rec-next-strip { display:flex; flex-wrap:wrap; align-items:center; gap:0.6rem; margin:0.7rem 0 0; padding:0.5rem 0.7rem; border:1px dashed #9db6e8; border-radius:10px; background:#f1f5fd; font-size:0.8rem; }
  .rec-next-label { font-size:0.68rem; font-weight:700; letter-spacing:0.04em; text-transform:uppercase; color:#0038a8; }
  .rec-next-pct { font-weight:700; color:#0038a8; }
  .rec-wait-actions { display:flex; flex-wrap:wrap; align-items:center; gap:0.5rem; margin-top:0.6rem; }
  .rec-wait-actions form { margin:0; }
  .rec-missing-chips { display:flex; flex-wrap:wrap; gap:0.4rem; margin-bottom:0.75rem; }
  .rec-missing-chip { padding:0.25rem 0.7rem; border:1px solid #d7dde8; border-radius:999px; background:#fff; color:#3a4352; font-size:0.75rem; font-weight:600; cursor:pointer; }
  .rec-missing-chip.is-active { background:#0038a8; border-color:#0038a8; color:#fff; }
  .rec-missing-scroll { overflow-x:auto; }
  .rec-missing-table { width:100%; border-collapse:collapse; font-size:0.82rem; }
  .rec-missing-table th { text-align:left; padding:0.5rem 0.6rem; font-size:0.7rem; letter-spacing:0.04em; text-transform:uppercase; color:#5b6472; border-bottom:1px solid #e3e8ef; }
  .rec-missing-table td { padding:0.5rem 0.6rem; border-bottom:1px solid #eef1f5; }
</style>

<?php if ($connectionError): ?>
  <div class="panel" style="border-color:#f3c6c6; background:#fbe9eb; margin-bottom:1.5rem;">
    <p style="margin:0; font-size:0.85rem; color:#a90f21;"><strong>Heads up:</strong> <?= htmlspecialchars($connectionError) ?></p>
  </div>
<?php endif; ?>
<?php if ($flashSuccess): ?>
  <div class="panel" style="border-color:#bfe0c8; background:#eaf3ec; margin-bottom:1.5rem;">
    <p style="margin:0; font-size:0.85rem; color:#2f6b46;"><?= htmlspecialchars($flashSuccess) ?></p>
  </div>
<?php endif; ?>
<?php if ($flashError): ?>
  <div class="panel" style="border-color:#f3c6c6; background:#fbe9eb; margin-bottom:1.5rem;">
    <p style="margin:0; font-size:0.85rem; color:#a90f21;"><?= htmlspecialchars($flashError) ?></p>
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
            <p class="panel-title" style="margin:0;">Recommended Programs</p>
          </div>
        </div>
        <div class="rec-programs-head-actions">
          <?php if ($isFocal): ?>
          <form method="get" class="rec-ai-trigger" style="margin:0;">
            <button type="submit" name="run" value="1" class="yr-btn yr-btn-primary rec-analyze-btn">
              <svg width="15" height="15" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" style="margin-right:0.35rem;"><path d="M10 2l1.4 4.2L16 8l-4.6 1.8L10 14l-1.4-4.2L4 8l4.6-1.8z"/></svg>
              Find Best Matches
            </button>
          </form>
          <?php else: ?>
            <span class="rec-stale-chip" title="Only the focal person can run a new analysis">View only</span>
          <?php endif; ?>
           <button type="button" class="rec-history-btn-sm" id="rec-suggest-all-btn" aria-expanded="false">✨ Suggest Programs</button>
          <button type="button" class="rec-history-btn-sm" data-toggle-panel="analysis-history-panel" aria-expanded="false">
            <svg width="14" height="14" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><circle cx="10" cy="10" r="7.5"/><path d="M10 5.5V10l3 2"/></svg>
            History
          </button>
         
        </div>
      </div>

      <?php if ($recommendations !== null && $recommendationsGeneratedAt !== null): ?>
        <div class="rec-stale-bar">
          <span class="rec-stale-chip">Last analyzed: <?= htmlspecialchars(ph_date('M j, Y · g:i A', (int) $recommendationsGeneratedAt)) ?></span>
          <?php if ($newYouthCount !== null && $newYouthCount > 0): ?>
            <span class="rec-stale-chip is-warn"><?= (int) $newYouthCount ?> new youth since</span>
          <?php endif; ?>
          <?php if ($analysisAgeDays !== null && $analysisAgeDays >= REC_STALE_AFTER_DAYS): ?>
            <span class="rec-stale-chip is-warn"><?= (int) $analysisAgeDays ?> days old</span>
          <?php endif; ?>
          <?php if ($analysisIsStale): ?>
            <span class="rec-stale-chip is-warn"><?= $isFocal ? 'Run Find Best Matches again' : 'Focal person should re-run the analysis' ?></span>
          <?php endif; ?>
        </div>
      <?php endif; ?>

      <div class="rec-history-panel" id="analysis-history-panel" hidden>
        <?php if (empty($historyRuns)): ?>
          <p class="rec-history-empty"><?= $isFocal
              ? 'No saved analyses yet. Run <strong>Find Best Matches</strong> above to start building history.'
              : 'No saved analyses yet. The focal person has not run an analysis.' ?></p>
        <?php else: ?>
          <ul class="rec-history-list">
            <?php foreach ($historyRuns as $run): ?>
              <li>
                <a href="?history_run=<?= htmlspecialchars((string) $run['id']) ?>" class="rec-history-item<?= ($activeResultMode === 'analysis' && (string) $run['id'] === (string) $recommendationsHistoryRunId) ? ' is-active' : '' ?>">
                  <span class="rec-history-item-main">
                    <span class="rec-history-item-date"><?= htmlspecialchars(ph_date('M j, Y · g:i A', (int) $run['generated_at'])) ?></span>
                    <span class="rec-history-item-meta"><?= count($run['recommendations']) ?> match<?= count($run['recommendations']) === 1 ? '' : 'es' ?></span>
                  </span>
                  <?php if ($activeResultMode === 'analysis' && (string) $run['id'] === (string) $recommendationsHistoryRunId): ?><span class="rec-history-item-badge">Showing</span><?php endif; ?>
                </a>
              </li>
            <?php endforeach; ?>
          </ul>
        <?php endif; ?>
      </div>

      <!-- "Suggest Programs": its own table, separate from the participants.
           Filled by the script at the bottom of the page. -->
      <div class="rec-history-panel rec-suggest-panel" id="rec-suggest-panel" hidden>
        <p class="panel-sub rec-suggest-status" id="rec-suggest-status" style="margin:0 0 0.6rem;"></p>
        <div class="rec-suggest-top" id="rec-suggest-top" hidden></div>
        <div class="rec-suggest-table-wrap">
          <table class="rec-suggest-table" id="rec-suggest-table" hidden>
            <thead><tr><th class="col-rank">Skill rank</th><th class="col-skill">Skill</th><th class="col-demand">Demand</th><th>Suggested training programs</th></tr></thead>
            <tbody id="rec-suggest-body"></tbody>
          </table>
        </div>
        <button type="button" class="rec-history-btn-sm rec-see-more-btn" id="rec-suggest-more" hidden></button>
      </div>

      <!-- Charts live at the TOP of the table now, right above the sort/list
           controls, so they read as a summary of the AI-verified results
           before you scan the rows below. Hidden until an analysis has
           actually produced results -- same gating the age chart always used. -->
      <?php if ($recommendations !== null && !empty($recommendations)): ?>
        <div class="rec-charts-row">
          <div class="rec-chart-card">
            <p class="panel-title" style="margin:0 0 0.4rem;">Recommended candidates by age</p>
            <div class="rec-chart-wrap rec-chart-wrap-sm"><canvas id="age-distribution-chart"></canvas></div>
          </div>
          <div class="rec-chart-card">
            <p class="panel-title" style="margin:0 0 0.4rem;">Participants per program</p>
            <?php if (empty($programParticipantLabels)): ?>
              <div class="rec-chart-empty"><p>No AI-verified participants match your current filters.</p></div>
            <?php else: ?>
              <div class="rec-chart-wrap rec-chart-wrap-sm"><canvas id="program-participants-chart"></canvas></div>
            <?php endif; ?>
          </div>
        </div>
        <div class="rec-charts-row" style="grid-template-columns:1fr;">
          <div class="rec-chart-card">
            <p class="panel-title" style="margin:0 0 0.4rem;">Candidates per barangay</p>
            <?php if (empty($barangayLabels)): ?>
              <div class="rec-chart-empty"><p>No candidates match your current filters.</p></div>
            <?php else: ?>
              <div class="rec-chart-wrap" style="position:relative; height:<?= max(180, count($barangayLabels) * 30 + 40) ?>px;"><canvas id="barangay-chart"></canvas></div>
            <?php endif; ?>
          </div>
        </div>
        <script src="/dashboard/vendor/chart.umd.min.js"></script>
        <script>
          // FUNCTION SUMMARY (chart setup): draws the "candidates by age" bar chart, the
          // "participants per program" pie chart and the "candidates per barangay" bar chart
          // using Chart.js, or shows an error note if the Chart.js file failed to load.
          (function () {
            var ageCtx = document.getElementById('age-distribution-chart');
            var programCtx = document.getElementById('program-participants-chart');
            var barangayCtx = document.getElementById('barangay-chart');
            if (!ageCtx && !programCtx && !barangayCtx) { return; }
            if (typeof window.Chart === 'undefined') {
              // Chart.js isn't available: replace each chart canvas with a red error message.
              [ageCtx, programCtx, barangayCtx].forEach(function (ctx) {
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
                    data: [<?= (int) $ageBuckets['15-17'] ?>, <?= (int) $ageBuckets['18-20'] ?>, <?= (int) $ageBuckets['21-24'] ?>, <?= (int) $ageBuckets['25-30'] ?>],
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
                      // Tooltip text for the bar chart: "N candidate(s)".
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
              // Gives each pie slice a color from the palette, repeating if there are more slices than colors.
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
                    legend: { position: window.matchMedia('(max-width: 640px)').matches ? 'bottom' : 'right', labels: { boxWidth: 10, font: { size: 10.5 }, padding: 8 } },
                    tooltip: {
                      padding: 10, cornerRadius: 8, titleFont: { size: 12, weight: 'bold' }, bodyFont: { size: 12 },
                      callbacks: {
                        // Tooltip text for the pie chart: "Program: N participant(s) (P%)".
                        label: function (ctx) {
                          // Adds up all slices so the percentage can be calculated.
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

            if (barangayCtx) {
              new Chart(barangayCtx, {
                type: 'bar',
                data: {
                  labels: <?= json_encode($barangayLabels) ?>,
                  datasets: [{
                    label: 'Candidates',
                    data: <?= json_encode($barangayValues) ?>,
                    backgroundColor: '#0038a8',
                    hoverBackgroundColor: '#274b9c',
                    borderRadius: 6,
                    borderSkipped: false,
                    maxBarThickness: 22,
                  }],
                },
                options: {
                  indexAxis: 'y',
                  maintainAspectRatio: false,
                  animation: { duration: 700, easing: 'easeOutQuart' },
                  plugins: {
                    legend: { display: false },
                    tooltip: {
                      padding: 10, cornerRadius: 8, titleFont: { size: 12, weight: 'bold' }, bodyFont: { size: 12 },
                      // Tooltip text for the barangay chart: "N candidate(s)".
                      callbacks: { label: function (ctx) { return ctx.parsed.x + ' candidate' + (ctx.parsed.x === 1 ? '' : 's'); } },
                    },
                  },
                  scales: {
                    x: { beginAtZero: true, grid: { color: '#eef1f5', drawBorder: false }, ticks: { precision: 0, font: { size: 11 } } },
                    y: { grid: { display: false, drawBorder: false }, ticks: { font: { size: 11 } } },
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
              // ---- Slots, invitations and per-candidate state for THIS program ----
              $rowPid = (string) $row['id'];
              $rowEnrolledSet = $enrolledByProgram[$rowPid] ?? [];
              $rowInviteStates = $inviteStateByProgram[$rowPid] ?? [];
              $rowCounts = $inviteCountsByProgram[$rowPid] ?? [];
              $rowPendingN = (int) ($rowCounts['pending'] ?? 0);
              $rowAcceptedN = (int) ($rowCounts['accepted'] ?? 0);
              $rowDeclinedN = (int) ($rowCounts['declined'] ?? 0);
              $rowEnrolledN = count($rowEnrolledSet);
              $rowSlotsTotal = (int) $row['slots'];
              // Waitlist for this program (youthId => position).
              $rowWaitSet = $waitlistByProgram[$rowPid] ?? [];
              $rowWaitN = count($rowWaitSet);
              // Free slots = total - enrolled - pending invitations (a pending
              // invitation holds a slot until the youth answers). null = the
              // program has no slot limit configured.
              $rowSlotsLeft = $rowSlotsTotal > 0 ? max(0, $rowSlotsTotal - $rowEnrolledN - $rowPendingN) : null;
              $rowEnrolledPct = $rowSlotsTotal > 0 ? min(100, (int) round($rowEnrolledN / $rowSlotsTotal * 100)) : 0;
              $rowPendingPct = $rowSlotsTotal > 0 ? min(100 - $rowEnrolledPct, (int) round($rowPendingN / $rowSlotsTotal * 100)) : 0;

              // One entry per recommended candidate, with what can be done with them.
              // A candidate is "actionable" when they're neither enrolled nor holding a
              // pending invitation. The list shows the top-ranked actionable candidates
              // that fit the FREE slots; the rest fold behind "Show more", which reveals
              // them one batch (= this program's slot count) at a time.
              $rowCards = [];
              $rowThresholdIdx = null;
              $rowInvitableCount = 0;   // can be invited right now (checkbox shown)
              $rowTopEligible = 0;      // invitable and haven't declined (what "Invite top N" picks from)
              $rowNotYetInvited = 0;    // no invitation of any kind, not enrolled
              if ($rowDetailRecs !== null) {
                  $shownActionable = 0;
                  foreach ($rowDetailRecs as $cardIdx => $cardRec) {
                      $cardYid = (string) $cardRec['youth_id'];
                      $cardEnrolled = isset($rowEnrolledSet[$cardYid]);
                      $cardState = (string) ($rowInviteStates[$cardYid] ?? '');
                      $cardPending = $cardState === 'pending';
                      $cardDeclined = $cardState === 'declined';
                      $cardHasAccount = isset($accountYouthIds[$cardYid]);
                      $cardActionable = !$cardEnrolled && !$cardPending;
                      $cardCanInvite = $isFocal && $rowCanEnroll && $cardHasAccount && $cardActionable;
                      $cardWaitPos = $rowWaitSet[$cardYid] ?? null;
                      // Can be added to the waitlist: program is full, candidate is still
                      // actionable, hasn't declined, and isn't already waiting.
                      $cardCanWait = $isFocal && $waitlistAvailable && $rowCanEnroll && $rowSlotsLeft === 0
                          && $cardActionable && !$cardDeclined && $cardWaitPos === null;
                      if ($cardCanInvite) {
                          $rowInvitableCount++;
                          if (!$cardDeclined) {
                              $rowTopEligible++;
                          }
                      }
                      if (!$cardEnrolled && $cardState === '') {
                          $rowNotYetInvited++;
                      }
                      if ($cardActionable && $rowThresholdIdx === null) {
                          if ($rowSlotsLeft !== null && $shownActionable >= $rowSlotsLeft) {
                              $rowThresholdIdx = $cardIdx;
                          } else {
                              $shownActionable++;
                          }
                      }
                      $rowCards[] = [
                          'rec' => $cardRec,
                          'enrolled' => $cardEnrolled,
                          'pending' => $cardPending,
                          'declined' => $cardDeclined,
                          'has_account' => $cardHasAccount,
                          'can_invite' => $cardCanInvite,
                          'waitpos' => $cardWaitPos,
                          'can_wait' => $cardCanWait,
                      ];
                  }
              }
              $rowHiddenCount = $rowThresholdIdx !== null ? count($rowCards) - $rowThresholdIdx : 0;
              $rowMoreBatch = $rowSlotsTotal > 0 ? $rowSlotsTotal : 10;   // each "Show more" reveals one program's worth of slots
              $rowTopN = $rowSlotsLeft === null ? $rowTopEligible : min($rowSlotsLeft, $rowTopEligible);
              $rowExtraPanelId = 'rec-extra-panel-' . $rowPid;
              $rowBulkFormId = 'bulk-form-' . $rowPid;
              $rowRedirectTo = (string) ($_SERVER['REQUEST_URI'] ?? '') . '#' . $rowDetailPanelId;

              // ---- "Next in line": one-click refill of an open slot ----
              // Shown when the program has a free slot and someone declined or is
              // waiting. The longest-waiting waitlisted candidate comes first; if no
              // one is waiting, the highest-ranked candidate who can still be invited.
              $rowNextIdx = null;
              $rowNextFromWait = false;
              if ($isFocal && $rowCanEnroll && $rowSlotsLeft !== 0 && !empty($rowCards) && ($rowDeclinedN > 0 || $rowWaitN > 0)) {
                  $rowCardByYouth = [];
                  foreach ($rowCards as $ci => $cardItem) {
                      $rowCardByYouth[(string) $cardItem['rec']['youth_id']] = $ci;
                  }
                  foreach ($rowWaitSet as $waitYid => $waitPos) {
                      $wi = $rowCardByYouth[(string) $waitYid] ?? null;
                      if ($wi !== null && $rowCards[$wi]['can_invite']) {
                          $rowNextIdx = $wi;
                          $rowNextFromWait = true;
                          break;
                      }
                  }
                  if ($rowNextIdx === null) {
                      foreach ($rowCards as $ci => $cardItem) {
                          if ($cardItem['can_invite'] && !$cardItem['declined']) {
                              $rowNextIdx = $ci;
                              break;
                          }
                      }
                  }
              }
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

                <?php if ($rowSlotsTotal > 0): ?>
                  <div class="rec-slots" title="<?= $rowEnrolledN ?> enrolled, <?= $rowPendingN ?> pending invitation<?= $rowPendingN === 1 ? '' : 's' ?>, <?= (int) $rowSlotsLeft ?> free of <?= $rowSlotsTotal ?>">
                    <div class="rec-slots-bar" role="img" aria-label="<?= (int) $rowSlotsLeft ?> of <?= $rowSlotsTotal ?> slots free">
                      <span class="rec-slots-seg is-enrolled" style="width:<?= $rowEnrolledPct ?>%"></span><span class="rec-slots-seg is-invited" style="width:<?= $rowPendingPct ?>%"></span>
                    </div>
                    <span class="rec-slots-text">
                      <strong class="<?= $rowSlotsLeft === 0 ? 'is-full' : '' ?>"><?= $rowSlotsLeft === 0 ? 'Full' : (int) $rowSlotsLeft . ' slot' . ($rowSlotsLeft === 1 ? '' : 's') . ' left' ?></strong>
                      of <?= $rowSlotsTotal ?> &middot; <?= $rowEnrolledN ?> enrolled &middot; <?= $rowPendingN ?> invited<?php if ($rowWaitN > 0): ?> &middot; <?= $rowWaitN ?> waitlisted<?php endif; ?>
                    </span>
                  </div>
                <?php else: ?>
                  <div class="rec-slots"><span class="rec-slots-text">No slot limit set &middot; <?= $rowEnrolledN ?> enrolled &middot; <?= $rowPendingN ?> invited<?php if ($rowWaitN > 0): ?> &middot; <?= $rowWaitN ?> waitlisted<?php endif; ?></span></div>
                <?php endif; ?>

                <div class="rec-invite-progress">
                  <?php if ($rowPendingN + $rowAcceptedN + $rowDeclinedN === 0 && $rowDetailRecs === null): ?>
                    <span class="rec-prog-chip is-muted">No invitations sent yet</span>
                  <?php else: ?>
                    <span class="rec-prog-chip is-invited" title="Invitations waiting for the youth to answer"><?= $rowPendingN ?> invited</span>
                    <span class="rec-prog-chip is-accepted" title="Youth who accepted and joined"><?= $rowAcceptedN ?> accepted</span>
                    <span class="rec-prog-chip is-declined" title="Youth who declined"><?= $rowDeclinedN ?> declined</span>
                    <?php if ($rowDetailRecs !== null): ?>
                      <span class="rec-prog-chip is-new" title="Recommended candidates with no invitation yet"><?= $rowNotYetInvited ?> not yet invited</span>
                    <?php endif; ?>
                  <?php endif; ?>
                </div>

                <?php if ($rowNextIdx !== null): ?>
                  <?php $nextRec = $rowCards[$rowNextIdx]['rec']; ?>
                  <form method="post" class="rec-next-strip" action="<?= htmlspecialchars(BASE_URL) ?>/dashboard/training_invitation_bulk.php">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
                    <input type="hidden" name="program_id" value="<?= htmlspecialchars($rowPid) ?>">
                    <input type="hidden" name="youth_ids[]" value="<?= htmlspecialchars((string) $nextRec['youth_id']) ?>">
                    <input type="hidden" name="redirect_to" value="<?= htmlspecialchars($rowRedirectTo) ?>">
                    <span class="rec-next-label"><?= $rowNextFromWait ? 'Waitlist #' . (int) ($rowWaitSet[(string) $nextRec['youth_id']] ?? 0) : 'Next in line' ?></span>
                    <strong><?= htmlspecialchars((string) $nextRec['label']) ?></strong>
                    <span class="rec-next-pct"><?= (int) $nextRec['match_percent'] ?>%</span>
                    <button type="submit" class="rec-bulk-btn rec-bulk-btn-solid">&#9993; Invite next</button>
                  </form>
                <?php endif; ?>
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
                  <p class="rec-history-empty">View Details shows this program's participants straight from your latest AI-verified analysis — it doesn't run a new AI call. <?= $isFocal ? 'Run <strong>Find Best Matches</strong> above first.' : 'The focal person has not run an analysis yet.' ?></p>
                </div>
              <?php elseif (empty($rowDetailRecs)): ?>
                <div class="rec-history-panel" style="margin-top:0;">
                  <p class="rec-history-empty">No genuine AI-verified matches for this program in the latest analysis.</p>
                </div>
              <?php else: ?>
                <div class="rec-history-panel" style="margin-top:0; background:var(--white);">
                  <p class="panel-sub" style="margin:0 0 0.75rem;">
                    <?= count($rowDetailRecs) ?> recommended participant<?= count($rowDetailRecs) === 1 ? '' : 's' ?>, ranked strongest match first<?php if ($rowSlotsLeft !== null): ?> &middot; <?= $rowSlotsLeft ?> free slot<?= $rowSlotsLeft === 1 ? '' : 's' ?> (enrolled and pending invitations already counted)<?php endif; ?><?php $exN = (int) ($excludedElsewhereByProgram[$row['name']] ?? 0); if ($exN > 0): ?> &middot; <?= $exN ?> more hidden because they are already enrolled in or completed another program<?php endif; ?>.
                  </p>

                  <?php if ($isFocal): ?>
                    <?php
                      // Why "Invite top N" can't be used right now (shown as a hover message
                      // on the disabled button, same pattern as the single Invite button).
                      $bulkReason = '';
                      if (!$rowCanEnroll) {
                          $bulkReason = 'This program is not currently Active or Upcoming';
                      } elseif ($rowTopEligible === 0) {
                          $bulkReason = 'No one left to invite (everyone is invited, enrolled, has no account, or declined)';
                      } elseif ($rowTopN === 0) {
                          $bulkReason = 'No free slots left in this program';
                      }
                    ?>
                    <form method="post" id="<?= htmlspecialchars($rowBulkFormId) ?>" action="<?= htmlspecialchars(BASE_URL) ?>/dashboard/training_invitation_bulk.php"
                          class="rec-bulk-bar" data-topn="<?= (int) $rowTopN ?>" data-locked="<?= $rowCanEnroll ? '0' : '1' ?>">
                      <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
                      <input type="hidden" name="program_id" value="<?= htmlspecialchars($rowPid) ?>">
                      <!-- Come back to THIS program's open panel afterwards, so staff can see the new state. -->
                      <input type="hidden" name="redirect_to" value="<?= htmlspecialchars($rowRedirectTo) ?>">
                      <label class="rec-bulk-all">
                        <input type="checkbox" data-bulk-all <?= ($rowInvitableCount === 0 || !$rowCanEnroll) ? 'disabled' : '' ?>>
                        Select all invitable
                      </label>
                      <span class="rec-bulk-count" data-bulk-count>0 selected</span>
                      <span class="rec-bulk-actions">
                        <?php if ($bulkReason === ''): ?>
                          <button type="button" class="rec-bulk-btn" data-bulk-top>&#9993; Invite top <?= (int) $rowTopN ?></button>
                        <?php else: ?>
                          <span class="rec-enroll-tip" data-tooltip="<?= htmlspecialchars($bulkReason) ?>" tabindex="0">
                            <button type="button" class="rec-bulk-btn" disabled>&#9993; Invite top <?= (int) $rowTopN ?></button>
                          </span>
                        <?php endif; ?>
                        <button type="submit" class="rec-bulk-btn rec-bulk-btn-solid" data-bulk-submit disabled>&#9993; Invite selected</button>
                      </span>
                    </form>
                  <?php endif; ?>

                  <?php foreach ($rowCards as $di => $card): ?>
                    <?php $rec = $card['rec']; ?>
                    <?php if ($rowThresholdIdx !== null && $di === $rowThresholdIdx): ?>
                      <div id="<?= htmlspecialchars($rowExtraPanelId) ?>" class="rec-extra-list">
                    <?php endif; ?>
                    <?php $cardIsExtra = $rowThresholdIdx !== null && $di >= $rowThresholdIdx; ?>
                    <div class="rec-result-card<?= $card['enrolled'] ? ' is-enrolled' : '' ?><?= $cardIsExtra ? ' rec-extra-card' : '' ?>" style="<?= $di === count($rowCards) - 1 ? 'margin-bottom:0;' : '' ?><?= $cardIsExtra ? 'display:none;' : '' ?>">
                      <div class="rec-result-head">
                        <?php if ($isFocal && $card['can_invite']): ?>
                          <input type="checkbox" class="rec-bulk-check" name="youth_ids[]" value="<?= htmlspecialchars((string) $rec['youth_id']) ?>"
                                 form="<?= htmlspecialchars($rowBulkFormId) ?>" data-top="<?= $card['declined'] ? '0' : '1' ?>"
                                 aria-label="Select <?= htmlspecialchars((string) $rec['label']) ?> for invitation">
                        <?php endif; ?>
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
                            <?php if ($card['enrolled']): ?>
                              <span class="pill green" style="margin-left:0.4rem;">Enrolled</span>
                            <?php elseif ($card['pending']): ?>
                              <span class="pill gold" style="margin-left:0.4rem;">Invited</span>
                            <?php elseif ($card['declined']): ?>
                              <span class="pill gray" style="margin-left:0.4rem;" title="This youth declined an earlier invitation to this program">Declined</span>
                            <?php endif; ?>
                            <?php if ($card['waitpos'] !== null && !$card['enrolled'] && !$card['pending']): ?>
                              <span class="pill gray" style="margin-left:0.4rem;">Waitlisted #<?= (int) $card['waitpos'] ?></span>
                            <?php endif; ?>
                            <?php /* CHANGED: match type pill (direct / related / minor connection) */ ?>
                            <?php $recType = (string) ($rec['match_type'] ?? ''); ?>
                            <?php if ($recType === 'direct'): ?>
                              <span class="pill green" style="margin-left:0.4rem;" title="The skill is this program's own core craft">Direct</span>
                            <?php elseif ($recType === 'related'): ?>
                              <span class="pill gold" style="margin-left:0.4rem;" title="Adjacent skill that transfers to this program">Related</span>
                            <?php elseif ($recType === 'minor'): ?>
                              <span class="pill gray" style="margin-left:0.4rem;" title="Only a small, general connection">Minor connection</span>
                            <?php endif; ?>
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
                      <?php if ($isFocal && !$card['enrolled']): ?>
                        <?php if ($card['pending']): ?>
                          <!-- Already invited -- the youth hasn't answered yet. -->
                          <span class="pill gold" style="margin-top:0.9rem; display:inline-block;" title="Waiting for the youth to accept or decline from their dashboard">&#9993; Invitation pending</span>
                        <?php else: ?>
                          <?php
                            // The Invite button is always shown. If it can't be used it is
                            // disabled and the hover message says why: no account, program
                            // not Active/Upcoming, or both.
                            $inviteReasons = [];
                            if (!$card['has_account']) {
                                $inviteReasons[] = 'No account yet';
                            }
                            if (!$rowCanEnroll) {
                                $inviteReasons[] = 'This program is not currently Active or Upcoming';
                            }
                          ?>
                          <form method="post" action="<?= htmlspecialchars(BASE_URL) ?>/dashboard/training_invitation_send.php">
                            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
                            <input type="hidden" name="program_id" value="<?= htmlspecialchars($rowPid) ?>">
                            <input type="hidden" name="youth_id" value="<?= htmlspecialchars((string) $rec['youth_id']) ?>">
                            <!-- After sending, land on this program's own Manage
                                 Participants page -- it shows the flash message and
                                 marks this youth as "Invited" there. The youth is
                                 only enrolled once THEY accept from their dashboard. -->
                            <input type="hidden" name="redirect_to" value="<?= htmlspecialchars('/dashboard/training_participants.php?program_id=' . urlencode($rowPid)) ?>">
                            <?php if (empty($inviteReasons)): ?>
                              <button type="submit" class="rec-enroll-btn">&#9993; <?= $card['declined'] ? 'Invite again' : 'Invite to this program' ?></button>
                            <?php else: ?>
                              <!-- A disabled <button> doesn't reliably fire native title
                                   tooltips on hover in most browsers, so the message is
                                   attached to a wrapping span instead (see .rec-enroll-tip
                                   in the CSS). -->
                              <span class="rec-enroll-tip" data-tooltip="<?= htmlspecialchars(implode(' · ', $inviteReasons)) ?>" tabindex="0">
                                <button type="submit" class="rec-enroll-btn" disabled>&#9993; <?= $card['declined'] ? 'Invite again' : 'Invite to this program' ?></button>
                              </span>
                            <?php endif; ?>
                          </form>
                        <?php endif; ?>
                      <?php endif; ?>

                      <?php if ($isFocal && $waitlistAvailable && !$card['enrolled'] && !$card['pending'] && ($card['can_wait'] || $card['waitpos'] !== null)): ?>
                        <div class="rec-wait-actions">
                          <form method="post" action="<?= htmlspecialchars(BASE_URL) ?>/dashboard/training_waitlist_action.php">
                            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
                            <input type="hidden" name="program_id" value="<?= htmlspecialchars($rowPid) ?>">
                            <input type="hidden" name="youth_id" value="<?= htmlspecialchars((string) $rec['youth_id']) ?>">
                            <input type="hidden" name="redirect_to" value="<?= htmlspecialchars($rowRedirectTo) ?>">
                            <?php if ($card['waitpos'] !== null): ?>
                              <input type="hidden" name="action" value="remove">
                              <button type="submit" class="rec-enroll-btn">Remove from waitlist</button>
                            <?php else: ?>
                              <input type="hidden" name="action" value="add">
                              <button type="submit" class="rec-enroll-btn">Add to waitlist</button>
                            <?php endif; ?>
                          </form>
                        </div>
                      <?php endif; ?>
                    </div>
                  <?php endforeach; ?>
                  <?php if ($rowThresholdIdx !== null): ?>
                    </div> <!-- close #<?= htmlspecialchars($rowExtraPanelId) ?> -->
                    <button type="button" class="rec-history-btn-sm rec-see-more-btn" data-show-more="<?= htmlspecialchars($rowExtraPanelId) ?>" data-batch="<?= (int) $rowMoreBatch ?>">
                      <span data-more-label>Show <?= min((int) $rowMoreBatch, (int) $rowHiddenCount) ?> more (<?= (int) $rowHiddenCount ?> remaining)</span>
                      <svg width="13" height="13" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M5 8l5 5 5-5"/></svg>
                    </button>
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
      <?php endif; ?>

    </div>

    <!-- ===== YOUTH WITHOUT A MATCH ===== -->
    <?php if ($recommendations !== null && !empty($missingYouth)): ?>
      <div class="panel" style="margin-top:1.25rem;">
        <div class="rec-programs-head">
          <div class="rec-programs-head-title">
            <div>
              <p class="panel-title" style="margin:0;">Youth without a match (<?= count($missingYouth) ?>)</p>
            </div>
          </div>
          <div class="rec-programs-head-actions">
            <button type="button" class="rec-history-btn-sm" data-toggle-panel="rec-missing-panel" aria-expanded="false">View list</button>
          </div>
        </div>
        <div class="rec-history-panel" id="rec-missing-panel" hidden>
          <div class="rec-missing-chips">
            <button type="button" class="rec-missing-chip is-active" data-missing-filter="">All (<?= count($missingYouth) ?>)</button>
            <?php foreach ($missingLabels as $missKey => $missLabel): ?>
              <?php if ($missingCounts[$missKey] > 0): ?>
                <button type="button" class="rec-missing-chip" data-missing-filter="<?= htmlspecialchars($missKey) ?>"><?= htmlspecialchars($missLabel) ?> (<?= (int) $missingCounts[$missKey] ?>)</button>
              <?php endif; ?>
            <?php endforeach; ?>
          </div>
          <div class="rec-missing-scroll">
            <table class="rec-missing-table">
              <thead><tr><th>Name</th><th>Barangay</th><th>Category</th><th>Mobile</th><th>Reason</th></tr></thead>
              <tbody>
                <?php foreach ($missingYouth as $miss): ?>
                  <tr data-reason="<?= htmlspecialchars($miss['reason']) ?>">
                    <td><strong><?= htmlspecialchars($miss['name']) ?></strong></td>
                    <td><?= htmlspecialchars($miss['barangay'] !== '' ? $miss['barangay'] : '—') ?></td>
                    <td><?= htmlspecialchars($miss['category'] !== '' ? $miss['category'] : '—') ?></td>
                    <td><?= htmlspecialchars($miss['mobile'] !== '' ? $miss['mobile'] : '—') ?></td>
                    <td><?= htmlspecialchars($missingLabels[$miss['reason']]) ?></td>
                  </tr>
                <?php endforeach; ?>
              </tbody>
            </table>
          </div>
          <button type="button" class="rec-history-btn-sm rec-see-more-btn" id="rec-missing-more" hidden></button>
        </div>
      </div>
    <?php endif; ?>

    <!-- If the analysis ran but found genuinely nothing, say so here.
         Per-program results otherwise live entirely in each row's own
         "View Details" dropdown above -- no separate summary needed. -->
    <?php if ($recommendations !== null && empty($recommendations)): ?>
      <div class="section-heading" style="margin-top:1.75rem;"><h2>AI-verified recommendations</h2></div>
      <div class="panel" style="margin-bottom:1.5rem;"><div class="empty-state"><p>No strong matches found. Try adding more youth records with skills and interests filled in. (Youth who are already enrolled in or completed another program are not listed.)</p></div></div>
    <?php endif; ?>

  </div>

  <!-- ===== SIDEBAR ===== -->
  <div class="rec-sidebar">
    <div class="panel rec-filter-panel" id="rec-filter-panel">
      <details class="rec-filter-details" open>
      <summary class="rec-filter-panel-head">
        <p class="panel-title" style="margin:0;"><svg width="15" height="15" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" style="margin-right:0.35rem; vertical-align:-2px;"><path d="M3 4h14l-5.5 6.5V16l-3-1.5v-4z"/></svg>Filter Recommendations</p>
        <span class="rec-filter-summary-right">
          <?php if (!empty($demandFiltersActive)): ?>
            <span class="rec-filter-badge"><?= count($demandFiltersActive) ?> active</span>
            <a href="?reset_filters=1#rec-filter-panel" class="rec-filter-reset">Reset</a>
          <?php endif; ?>
          <svg class="rec-filter-chevron" width="14" height="14" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M5 8l5 5 5-5"/></svg>
        </span>
      </summary>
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
      </details>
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

<!-- "Matching in progress" notification (also loaded on the other dashboard pages). -->
<script src="<?= htmlspecialchars(BASE_URL) ?>/assets/js/rec_background.js"></script>
<script>
// FUNCTION SUMMARY (panel toggle): makes every button with data-toggle-panel
// (the "History" button and each row's "View Details" button) open/close its
// matching hidden panel. Purely a show/hide of already server-rendered content;
// clicking an entry inside just follows its normal link, so no recommendation
// data or matching logic is touched here.
(function () {
  document.querySelectorAll('[data-toggle-panel]').forEach(function (btn) {
    // Click handler: flips the panel between shown and hidden and updates aria-expanded.
    btn.addEventListener('click', function () {
      var panel = document.getElementById(btn.getAttribute('data-toggle-panel'));
      if (!panel) { return; }
      var isOpen = btn.getAttribute('aria-expanded') === 'true';
      btn.setAttribute('aria-expanded', isOpen ? 'false' : 'true');
      panel.hidden = isOpen;
    });
  });
})();

// FUNCTION SUMMARY (bulk invite controls): wires up each program's
// "Select all invitable", "Invite top N" and "Invite selected" controls.
// Bulk invite controls (one bar per program). The per-card checkboxes live
// outside the bar's <form> and are tied to it with the form="" attribute, so
// the cards' own single-invite forms don't end up nested inside another form.
// "Invite top N" ticks the first N eligible boxes (those that are invitable
// and haven't declined) and submits; the server re-checks everything.
// "Select all invitable" only ticks the cards currently visible (cards still
// folded behind "Show more" are skipped).
(function () {
  // Returns every candidate checkbox that belongs to the given bulk form.
  function boxesFor(formId) {
    return Array.prototype.slice.call(document.querySelectorAll('input.rec-bulk-check[form="' + formId + '"]'));
  }

  document.querySelectorAll('form.rec-bulk-bar').forEach(function (bar) {
    var countEl = bar.querySelector('[data-bulk-count]');
    var submitBtn = bar.querySelector('[data-bulk-submit]');
    var allBox = bar.querySelector('[data-bulk-all]');
    var topBtn = bar.querySelector('[data-bulk-top]');
    var locked = bar.getAttribute('data-locked') === '1';

    // Returns how many of this program's candidate checkboxes are currently ticked.
    function selectedCount() {
      return boxesFor(bar.id).filter(function (c) { return c.checked; }).length;
    }
    // Updates the "N selected" label, enables/disables "Invite selected",
    // and keeps the "Select all" box in sync with the visible checkboxes.
    function refresh() {
      var n = selectedCount();
      if (countEl) { countEl.textContent = n + ' selected'; }
      if (submitBtn) { submitBtn.disabled = locked || n === 0; }
      if (allBox) {
        var visible = boxesFor(bar.id).filter(function (c) { return c.offsetParent !== null; });
        allBox.checked = visible.length > 0 && visible.every(function (c) { return c.checked; });
      }
    }

    // Any candidate checkbox change for this program refreshes the count/buttons.
    document.addEventListener('change', function (e) {
      if (e.target && e.target.matches && e.target.matches('input.rec-bulk-check[form="' + bar.id + '"]')) {
        refresh();
      }
    });
    if (allBox) {
      // "Select all invitable": ticks or unticks every currently visible candidate.
      allBox.addEventListener('change', function () {
        boxesFor(bar.id).forEach(function (c) { if (c.offsetParent !== null) { c.checked = allBox.checked; } });
        refresh();
      });
    }
    if (topBtn) {
      // "Invite top N": ticks the first N eligible candidates, then submits the form.
      topBtn.addEventListener('click', function () {
        var n = parseInt(bar.getAttribute('data-topn'), 10) || 0;
        var picked = 0;
        boxesFor(bar.id).forEach(function (c) {
          var take = picked < n && c.getAttribute('data-top') === '1';
          c.checked = take;
          if (take) { picked++; }
        });
        refresh();
        if (picked > 0) { bar.requestSubmit(); }
      });
    }
    // Submit handler: blocks an empty submit and asks for confirmation before sending invitations.
    bar.addEventListener('submit', function (e) {
      var n = selectedCount();
      if (n === 0) { e.preventDefault(); return; }
      if (!window.confirm('Send ' + n + ' invitation' + (n === 1 ? '' : 's') + ' to this program?')) {
        e.preventDefault();
      }
    });
    refresh();
  });

  // After a bulk invite the page reloads with #rec-details-panel-<id>; reopen
  // that program's panel so the result is right in front of the user.
  if (window.location.hash.indexOf('#rec-details-panel-') === 0) {
    var panelId = window.location.hash.slice(1);
    var opener = document.querySelector('[data-toggle-panel="' + panelId + '"]');
    if (opener) {
      opener.click();
      var panelEl = document.getElementById(panelId);
      if (panelEl && panelEl.scrollIntoView) { panelEl.scrollIntoView({ block: 'start' }); }
    }
  }
})();

// FUNCTION SUMMARY (show more / show less): controls the button under each
// program's participant list. It reveals hidden candidates one batch at a time,
// and once all are visible the same button becomes "Show less".
// "Show more" / "Show less" under each program's participant list.
// Reveals the next batch (= the program's slot count) of recommended
// participants beyond the free slots. Once everything is visible the same
// button becomes "Show less" and folds the extra cards back up.
document.querySelectorAll('[data-show-more]').forEach(function (btn) {
  var list = document.getElementById(btn.getAttribute('data-show-more'));
  var batch = parseInt(btn.getAttribute('data-batch'), 10) || 10;
  var label = btn.querySelector('[data-more-label]');
  var chevron = btn.querySelector('svg');
  if (!list || !label) { return; }

  var extraCards = Array.prototype.slice.call(list.querySelectorAll('.rec-extra-card'));

  // Returns the extra candidate cards that are still hidden.
  function hiddenCards() {
    return extraCards.filter(function (c) { return c.style.display === 'none'; });
  }

  // Refreshes the button text ("Show N more (M remaining)" or "Show less")
  // and flips the chevron arrow to match.
  function updateButton() {
    var left = hiddenCards().length;
    if (left === 0) {
      label.textContent = 'Show less';
      btn.setAttribute('data-state', 'less');
      if (chevron) { chevron.style.transform = 'rotate(180deg)'; }
    } else {
      label.textContent = 'Show ' + Math.min(batch, left) + ' more (' + left + ' remaining)';
      btn.setAttribute('data-state', 'more');
      if (chevron) { chevron.style.transform = ''; }
    }
  }

  // Click handler: either collapses all extra cards ("Show less") or reveals the next batch.
  btn.addEventListener('click', function () {
    var panel = btn.closest('.rec-row-history-panel');

    if (btn.getAttribute('data-state') === 'less') {
      // Collapse: hide the extra cards again, and untick any that were
      // selected so hidden people can't be invited by accident.
      extraCards.forEach(function (c) {
        c.style.display = 'none';
        var box = c.querySelector('input.rec-bulk-check');
        if (box && box.checked) {
          box.checked = false;
          box.dispatchEvent(new Event('change', { bubbles: true }));
        }
      });
      if (panel && panel.scrollIntoView) { panel.scrollIntoView({ block: 'nearest' }); }
    } else {
      hiddenCards().slice(0, batch).forEach(function (c) { c.style.display = ''; });
    }

    updateButton();

    var allBox = panel && panel.querySelector('[data-bulk-all]');
    if (allBox) { allBox.checked = false; }
  });

  updateButton();
});

// FUNCTION SUMMARY ("Youth without a match" list): filters the list by reason
// when a reason chip is clicked, and shows 25 rows at a time with a
// "Show more" button.
(function () {
  var panel = document.getElementById('rec-missing-panel');
  if (!panel) { return; }
  var rows = Array.prototype.slice.call(panel.querySelectorAll('tbody tr'));
  var chips = Array.prototype.slice.call(panel.querySelectorAll('[data-missing-filter]'));
  var more = document.getElementById('rec-missing-more');
  var STEP = 25;
  var limit = STEP;
  var reason = '';

  // Shows only the rows that match the chosen reason, up to the current limit.
  function render() {
    var matched = 0;
    rows.forEach(function (tr) {
      var ok = reason === '' || tr.getAttribute('data-reason') === reason;
      if (ok) {
        matched++;
        tr.style.display = matched <= limit ? '' : 'none';
      } else {
        tr.style.display = 'none';
      }
    });
    if (more) {
      more.hidden = matched <= limit;
      if (matched > limit) {
        more.textContent = 'Show ' + Math.min(STEP, matched - limit) + ' more (' + (matched - limit) + ' remaining)';
      }
    }
  }

  chips.forEach(function (chip) {
    // Click handler: applies this chip's reason filter and restarts from the first 25 rows.
    chip.addEventListener('click', function () {
      reason = chip.getAttribute('data-missing-filter');
      limit = STEP;
      chips.forEach(function (c) { c.classList.toggle('is-active', c === chip); });
      render();
    });
  });
  if (more) {
    more.addEventListener('click', function () { limit += STEP; render(); });
  }
  render();
})();

// FUNCTION SUMMARY (filter panel behavior): on small screens the Filter
// Recommendations panel is a collapsible bar (closed by default); on desktop
// it is always open and can't be collapsed.
// Filter panel: a collapsible bar on small screens (collapsed by default so the
// list comes first), a normal always-open panel on desktop.
(function () {
  var details = document.querySelector('.rec-filter-details');
  if (!details || !window.matchMedia) { return; }
  var narrow = window.matchMedia('(max-width: 980px)');
  if (narrow.matches) { details.open = false; }
  var summary = details.querySelector('summary');
  if (summary) {
    // Click handler: lets the "Reset" link work, and stops the panel from collapsing on desktop.
    summary.addEventListener('click', function (e) {
      if (e.target && e.target.closest && e.target.closest('a')) { return; } // let "Reset" work
      if (!narrow.matches) { e.preventDefault(); }                          // desktop: not collapsible
    });
  }
  // Keeps the panel open whenever the screen grows wide enough to count as desktop.
  var sync = function () { if (!narrow.matches) { details.open = true; } };
  if (narrow.addEventListener) { narrow.addEventListener('change', sync); } else if (narrow.addListener) { narrow.addListener(sync); }
})();

// FUNCTION SUMMARY ("Find Best Matches" in the background): clicking the button no longer
// freezes the page behind a loading screen. It starts the analysis on the server and
// shows the "Matching in progress" notification (assets/js/rec_background.js). The person
// can keep working or open other pages; the notification follows them and turns into
// "Matches ready" with a button that opens the new results.
// If rec_background.js is not available, the form simply falls back to the old
// full-page ?run=1 request, so the button never stops working.
(function () {
  var form = document.querySelector('.rec-ai-trigger');
  if (!form || !window.RecBackground) { return; }
  var btn = form.querySelector('button');

  // Disables the button while a run is active so a second run can't be started by accident.
  function setBusy(busy) {
    if (!btn) { return; }
    btn.disabled = busy;
    btn.style.opacity = busy ? '0.65' : '';
    btn.style.cursor = busy ? 'progress' : '';
    btn.title = busy ? 'Matching in progress' : '';
  }

  // Submit handler: starts the background run instead of reloading the page.
  form.addEventListener('submit', function (e) {
    e.preventDefault();
    window.RecBackground.start({ url: window.location.pathname, csrf: <?= json_encode($csrfToken) ?> });
  });

  // Notification state changes (running / done / error / idle) toggle the button.
  document.addEventListener('recbg:state', function (e) {
    var state = e && e.detail ? e.detail.state : '';
    setBusy(state === 'running');
  });
})();

// "Suggest Programs": one button for ALL youth. Asks Gemini (via this same page) for the
// 3 best training program names per distinct skill and lists them in its own table.
// Display only; it keeps asking until every skill has an answer.
(function () {
  var csrf = <?= json_encode($csrfToken) ?>;
  var btn = document.getElementById('rec-suggest-all-btn');
  var panel = document.getElementById('rec-suggest-panel');
  var statusEl = document.getElementById('rec-suggest-status');
  var table = document.getElementById('rec-suggest-table');
  var body = document.getElementById('rec-suggest-body');
  var moreBtn = document.getElementById('rec-suggest-more');
  var topEl = document.getElementById('rec-suggest-top');
  if (!btn || !panel) { return; }

  var rows = [];
  var shown = 0;
  var STEP = 10;
  var loaded = false;
  var running = false;

  // Adds the next batch of rows to the table and updates the "Show more" button.
  function renderMore() {
    var maxYouth = rows.length ? Math.max.apply(null, rows.map(function (r) { return r.youth; })) : 1;
    rows.slice(shown, shown + STEP).forEach(function (r, k) {
      var tr = document.createElement('tr');

      var c1 = document.createElement('td');
      c1.className = 'col-rank';
      var badge = document.createElement('span');
      badge.className = 'rec-suggest-rank';
      badge.textContent = String(shown + k + 1);
      c1.appendChild(badge);

      var c2 = document.createElement('td');
      c2.className = 'col-skill rec-suggest-skill';
      c2.textContent = r.skill;
      if (r.group) {
        var g = document.createElement('div');
        g.style.cssText = 'font-size:0.7rem;color:#5b6472;margin-top:2px;';
        g.textContent = r.group;
        c2.appendChild(g);
      }

      var c3 = document.createElement('td');
      c3.className = 'col-demand';
      var num = document.createElement('span');
      num.className = 'rec-suggest-demand-num';
      num.textContent = r.youth + (r.youth === 1 ? ' youth' : ' youth');
      var bar = document.createElement('span');
      bar.className = 'rec-suggest-demand-bar';
      var fill = document.createElement('span');
      fill.style.width = Math.max(4, Math.round(r.youth / maxYouth * 100)) + '%';
      bar.appendChild(fill);
      c3.appendChild(num); c3.appendChild(bar);

      var c4 = document.createElement('td');
      var wrap = document.createElement('div');
      wrap.className = 'rec-suggest-chips';
      r.programs.forEach(function (name, idx) {
        var chip = document.createElement('span');
        chip.className = 'rec-suggest-chip' + (idx === 0 ? ' is-best' : '');
        chip.textContent = name;
        if (idx === 0) { chip.title = 'Best fit'; }
        wrap.appendChild(chip);
      });
      c4.appendChild(wrap);

      tr.appendChild(c1); tr.appendChild(c2); tr.appendChild(c3); tr.appendChild(c4);
      body.appendChild(tr);
    });
    shown = Math.min(rows.length, shown + STEP);
    var left = rows.length - shown;
    moreBtn.hidden = left <= 0;
    if (left > 0) { moreBtn.textContent = 'Show ' + Math.min(STEP, left) + ' more (' + left + ' remaining)'; }
  }

  // Draws the overall top 3 (by number of youth whose skills point to each program).
  function showTop(top) {
    topEl.innerHTML = '';
    topEl.hidden = !top || top.length === 0;
    var maxYouth = top && top.length ? top[0].youth : 1;
    (top || []).forEach(function (t, k) {
      var card = document.createElement('div');
      card.className = 'rec-suggest-top-card place-' + (k + 1);

      var head = document.createElement('div');
      head.className = 'rec-suggest-top-head';
      var rank = document.createElement('span');
      rank.className = 'rec-suggest-top-rank';
      rank.textContent = String(k + 1);
      var label = document.createElement('span');
      label.className = 'rec-suggest-top-label';
      label.textContent = k === 0 ? 'Most in demand' : (k === 1 ? 'Second' : 'Third');
      head.appendChild(rank); head.appendChild(label);

      var name = document.createElement('strong');
      name.className = 'rec-suggest-top-name';
      name.textContent = t.name;

      var stat = document.createElement('div');
      stat.className = 'rec-suggest-top-stat';
      var big = document.createElement('span');
      big.className = 'rec-suggest-top-num';
      big.textContent = String(t.youth);
      var unit = document.createElement('span');
      unit.className = 'rec-suggest-top-unit';
      unit.textContent = 'youth with matching skills';
      stat.appendChild(big); stat.appendChild(unit);

      var bar = document.createElement('span');
      bar.className = 'rec-suggest-top-bar';
      var fill = document.createElement('span');
      fill.style.width = Math.max(6, Math.round(t.youth / maxYouth * 100)) + '%';
      bar.appendChild(fill);

      card.appendChild(head); card.appendChild(name); card.appendChild(stat); card.appendChild(bar);
      topEl.appendChild(card);
    });
  }

  // Replaces the table contents with the newest rows.
  function showRows(newRows) {
    rows = newRows;
    shown = 0;
    body.innerHTML = '';
    table.hidden = rows.length === 0;
    renderMore();
  }

  // Calls the server; repeats while skills are still waiting for an answer.
  function run(prevRemaining) {
    var data = new URLSearchParams();
    data.set('suggest_all', '1');
    data.set('csrf_token', csrf);
    fetch(window.location.pathname, { method: 'POST', body: data, credentials: 'same-origin' })
      .then(function (r) { return r.json(); })
      .then(function (res) {
        showRows(res.rows || []);
        showTop(res.top || []);
        if (!res.ok) {
          statusEl.textContent = res.error || 'Could not get suggestions.';
          finish(false);
        } else if (res.remaining > 0 && (prevRemaining === null || res.remaining < prevRemaining)) {
          statusEl.textContent = 'Thinking… ' + rows.length + ' skills done, ' + res.remaining + ' to go.';
          run(res.remaining);
        } else if (res.remaining > 0) {
          statusEl.textContent = rows.length + ' skills suggested. ' + res.remaining + ' could not be answered — click Suggest Programs again to retry.';
          finish(false);
        } else {
          statusEl.textContent = rows.length + ' skill' + (rows.length === 1 ? '' : 's') + ' from your youth records, most common first. Suggestions are display only; these programs don\'t need to exist yet.';
          finish(true);
        }
      })
      .catch(function () {
        statusEl.textContent = 'Network error. Click Suggest Programs to try again.';
        finish(false);
      });
  }

  // Re-enables the button once a run has ended.
  function finish(ok) {
    running = false;
    loaded = ok;
    btn.disabled = false;
    btn.textContent = '✨ Suggest Programs';
  }

  // Button: first click (or retry) runs it; later clicks just show/hide the table.
  btn.addEventListener('click', function () {
    if (running) { return; }
    if (loaded) {
      var open = btn.getAttribute('aria-expanded') === 'true';
      btn.setAttribute('aria-expanded', open ? 'false' : 'true');
      panel.hidden = open;
      return;
    }
    running = true;
    btn.disabled = true;
    btn.textContent = 'Thinking…';
    btn.setAttribute('aria-expanded', 'true');
    panel.hidden = false;
    statusEl.textContent = 'Reading skills from your youth records…';
    run(null);
  });

  moreBtn.addEventListener('click', renderMore);
})();
</script>

<?php dashboard_footer(); ?>
</body>
</html>