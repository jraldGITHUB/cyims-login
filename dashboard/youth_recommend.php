<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/app.php';
require_once __DIR__ . '/../config/gemini.php';
require_once __DIR__ . '/../includes/session_guard.php';
require_once __DIR__ . '/../includes/supabase_client.php';
require_once __DIR__ . '/dashboard_layout.php';

// Read-only for both roles as far as youth_records/training_programs go
// -- this only writes to recommendation_log (an audit trail), never to
// the actual records.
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

// Single-program search -- separate button/form from "Analyze Top 3
// Trainings" above. Triggered by picking one program from the dropdown
// and submitting; scoped to just that program instead of the whole
// portfolio.
$searchProgramId = $_GET['program_id'] ?? '';
$runProgramSearch = isset($_GET['search_program']) && $searchProgramId !== '';

// ---- Which results section is currently "active" ----
// Both "Analyze Top 3 Trainings" and "Search a Specific Training" keep
// their last result cached in session (see the History fallback further
// down), so without this, running one and then the other would leave
// BOTH sections visible at once -- the old one never goes away just
// because it wasn't touched this request. This tracks whichever the
// person most recently acted on -- clicking a button, a History entry,
// or applying the Top-3 exclusion filter -- and only that section is
// shown below; the other stays cached and reappears if the person
// switches back. This only changes WHICH section is displayed; it
// doesn't touch what data is loaded, computed, matched, or verified.
if ($runAnalysis) {
    $_SESSION['rec_active_mode'] = 'analysis';
} elseif ($runProgramSearch) {
    $_SESSION['rec_active_mode'] = 'search';
} elseif (isset($_GET['history_analysis']) || isset($_GET['update_exclude'])) {
    $_SESSION['rec_active_mode'] = 'analysis';
} elseif (isset($_GET['history_search'])) {
    $_SESSION['rec_active_mode'] = 'search';
}
$activeResultMode = $_SESSION['rec_active_mode'] ?? null;

/**
 * Calls the Gemini API and returns the raw text response.
 *
 * @return array{ok: bool, text: string, error: ?string}
 */
function gemini_generate(string $prompt): array
{
    if (GEMINI_API_KEY === '' || GEMINI_API_KEY === 'YOUR-GEMINI-API-KEY') {
        return ['ok' => false, 'text' => '', 'error' => 'Gemini API key is not set. Edit config/gemini.php with your real key from https://aistudio.google.com/apikey.'];
    }

    // The default php.ini max_execution_time (often 30s) can kill this
    // request out from under curl before the timeout/retry below even gets
    // a chance to finish -- push it out for just this call.
    set_time_limit(90);

    $url = 'https://generativelanguage.googleapis.com/v1beta/models/' . GEMINI_MODEL . ':generateContent?key=' . urlencode(GEMINI_API_KEY);

    $body = json_encode([
        'contents' => [['parts' => [['text' => $prompt]]]],
        'generationConfig' => [
            'responseMimeType' => 'application/json',
            'temperature' => 0.1,
            // Bounds generation length -- 30 short JSON objects fit comfortably
            // under this, and capping it keeps a slow/rambling response from
            // being what pushes a call past the timeout.
            'maxOutputTokens' => 6144,
        ],
    ]);

    // One retry on network-level failure (timeout, DNS blip, etc.) -- the
    // free tier occasionally stalls on the first request; retrying once with
    // a fresh connection resolves most of those without the user needing to
    // click the button again themselves.
    $response = false;
    $status = 0;
    $curlError = '';
    for ($attempt = 1; $attempt <= 2; $attempt++) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_CONNECTTIMEOUT => 8,
            CURLOPT_TIMEOUT => 35,
        ]);
        $response = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlError = curl_error($ch);
        curl_close($ch);

        if ($response !== false) {
            break;
        }
    }

    if ($response === false) {
        return ['ok' => false, 'text' => '', 'error' => $curlError !== '' ? $curlError : 'Could not reach the Gemini API.'];
    }

    $data = json_decode($response, true);

    if ($status === 429) {
        return ['ok' => false, 'text' => '', 'error' => 'Gemini\'s free-tier rate limit was hit. Wait a minute and try again.'];
    }
    if ($status < 200 || $status >= 300) {
        $msg = $data['error']['message'] ?? ('Gemini API returned HTTP ' . $status . '.');
        return ['ok' => false, 'text' => '', 'error' => (string) $msg];
    }

    $text = $data['candidates'][0]['content']['parts'][0]['text'] ?? '';
    if ($text === '') {
        return ['ok' => false, 'text' => '', 'error' => 'Gemini returned an empty response.'];
    }

    return ['ok' => true, 'text' => $text, 'error' => null];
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
 * powers the population-wide ranking table AND the pre-filter for both
 * AI call modes ("Analyze Top 3 Trainings" and the single-program
 * search) -- running Gemini against every youth x every program combo
 * would not scale past a handful of records, so this narrows things
 * down first, for free, before anything gets sent to the model. Returns
 * a plain integer count of overlapping meaningful words.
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
 * Word-frequency count across every youth's skills field, for the "top
 * skills in demand" panel. Skills fields are free text, often written as
 * full sentences ("marunong magluto, mahilig magtahi", "good at cooking
 * and welding") rather than a clean comma list -- so this works by
 * stripping out connector/modal/descriptive filler words and counting
 * whatever's left, rather than trying to match against a fixed list of
 * "real" skills. That filler list covers English, Tagalog, and Bisaya
 * (Cebuano) -- the most common languages skills get entered in here --
 * so a genuine skill word inside a Tagalog or Bisaya sentence surfaces
 * the same way an English one does, instead of being outnumbered by
 * untranslated connector words the old English-only list never caught.
 * Purely a display-panel helper -- entirely separate from keyword_overlap()
 * and the AI matching pipeline, so widening this filter doesn't touch
 * any matching, verification, or scoring logic.
 */
function top_skill_tokens(array $youthList, int $limit = 10): array
{
    static $stop = [
        // English: connectors, pronouns, auxiliary verbs
        'and', 'the', 'with', 'for', 'of', 'in', 'to', 'a', 'an', 'is', 'are', 'was', 'were',
        'be', 'been', 'being', 'he', 'she', 'they', 'we', 'you', 'it', 'his', 'her', 'their',
        'our', 'my', 'your', 'have', 'has', 'had', 'can', 'able', 'also', 'very', 'so', 'as',
        'at', 'on', 'by', 'from', 'that', 'this', 'these', 'those', 'who', 'which',
        // English: filler describing the person rather than a skill
        'none', 'not', 'listed', 'skills', 'skill', 'basic', 'good', 'nice', 'kind',
        'happy', 'person', 'people', 'friendly', 'hardworking', 'honest', 'responsible',
        'active', 'positive', 'polite', 'helpful', 'cheerful', 'motivated', 'reliable',
        'trustworthy', 'diligent', 'smart', 'strong', 'young', 'willing',

        // Tagalog: connectors, pronouns, particles
        'ang', 'ng', 'nang', 'sa', 'na', 'mga', 'at', 'ay', 'ako', 'siya', 'kami', 'kayo',
        'sila', 'ito', 'iyan', 'iyon', 'dito', 'diyan', 'doon', 'kung', 'kasi', 'dahil',
        'pero', 'lang', 'din', 'rin', 'po', 'opo', 'wala', 'meron', 'may', 'mayroon',
        'para', 'upang', 'wag', 'huwag', 'hindi', 'oo', 'yung', 'yun', 'niya', 'nila',
        'namin', 'natin', 'ninyo',
        // Tagalog: modal/descriptive filler, not a skill on its own
        'marunong', 'mahilig', 'kaya', 'alam', 'gawa', 'ginagawa', 'magaling', 'mabait',
        'masipag', 'matulungin', 'masaya', 'tao', 'matalino',

        // Bisaya/Cebuano: connectors, pronouns, particles
        'ug', 'nga', 'kay', 'mao', 'naa', 'ako', 'siya', 'kami', 'kamo',
        'kini', 'kana', 'diri', 'diha', 'didto', 'unsa', 'kinsa', 'asa',
        'usab', 'buot', 'ganahan', 'kon', 'apan', 'iya', 'ila', 'namo', 'nato', 'inyo',
        // Bisaya/Cebuano: modal/descriptive filler, not a skill on its own
        'kabalo', 'nahibalo', 'maayo', 'buotan', 'kugihan', 'malipayon', 'tawo', 'batan',
        // Bisaya/Cebuano: verb prefixes that split off as their own token from
        // hyphenated forms like "mag-drive" or "nag-luto" -- not skills alone
        'mag', 'nag', 'pud', 'gyud', 'jud',
    ];
    $freq = [];
    foreach ($youthList as $y) {
        $text = strtolower((string) ($y['skills'] ?? ''));
        $words = array_filter(
            preg_split('/[^a-zA-Z]+/', $text) ?: [],
            static fn($w) => strlen($w) > 2 && !in_array($w, $stop, true)
        );
        foreach (array_unique($words) as $w) { // count once per youth, not per repetition
            $freq[$w] = ($freq[$w] ?? 0) + 1;
        }
    }
    arsort($freq);
    return array_slice($freq, 0, $limit, true);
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
 * Validates a saved history array from session storage, keeping only
 * well-formed entries (arrays containing every key in $requiredKeys).
 * Needed because an earlier version of the History feature stored a
 * single flat entry directly under the session key (e.g.
 * $_SESSION['rec_analysis_history']['generated_at']) instead of today's
 * list of up to 5 entries. Anyone with that older session data still
 * cached would otherwise hit undefined-key warnings and a fatal count()
 * error the first time the new list-based code tries to read it. This
 * silently drops anything that doesn't match the current shape so a
 * stale session self-heals instead of crashing the page.
 */
function sanitize_rec_history(array $raw, array $requiredKeys): array
{
    $clean = [];
    foreach ($raw as $entry) {
        if (!is_array($entry)) {
            continue;
        }
        $ok = true;
        foreach ($requiredKeys as $key) {
            if (!array_key_exists($key, $entry)) {
                $ok = false;
                break;
            }
        }
        if ($ok) {
            $clean[] = $entry;
        }
    }
    return $clean;
}

/**
 * AI-verified match for ONE specific training program against all youth.
 * Same semantic-matching + verification + OSY/unemployed priority-boost
 * rules as the "Analyze Top 3 Trainings" flow below, just scoped to a
 * single program so it can be triggered from the program picker without
 * touching that flow at all.
 *
 * @return array{ok: bool, recommendations: array, error: ?string}
 */
function gemini_match_single_program(array $program, array $youthList, ?string $userId, string $accessToken): array
{
    $scored = [];
    $programWords = program_keywords($program['name']); // parsed once, reused for every youth below
    foreach ($youthList as $y) {
        $combined = ($y['skills'] ?? '') . ' ' . ($y['interests'] ?? '');
        $scored[] = ['youth' => $y, 'score' => keyword_overlap_from_words($programWords, $combined)];
    }
    usort($scored, static fn($a, $b) => $b['score'] <=> $a['score']);
    // Wider pool than the all-programs pass (40 vs 10) -- only one program
    // per call here, so there's token budget to spare.
    $candidates = array_slice($scored, 0, 40);

    if (empty($candidates)) {
        return ['ok' => false, 'recommendations' => [], 'error' => 'No youth records found to match against.'];
    }

    $youthById = [];
    $lines = [];
    foreach ($candidates as $c) {
        $y = $c['youth'];
        $youthById[$y['id']] = $y;
        $lines[] = sprintf(
            '- youth_id: %s | %s | age %d | %s | %s | %s | employment: %s | skills: %s | interests: %s | certifications: %s | completed: %s',
            $y['id'], $y['full_name'], (int) $y['age'], $y['sex'] ?? '', $y['category'] ?? '', $y['barangay'] ?? '',
            $y['employment_status'] ?? '',
            ($y['skills'] ?? '') !== '' ? $y['skills'] : 'none',
            ($y['interests'] ?? '') !== '' ? $y['interests'] : 'none',
            !empty($y['certifications']) ? implode('; ', $y['certifications']) : 'none',
            !empty($y['completed_programs']) ? implode('; ', $y['completed_programs']) : 'none'
        );
    }

    $prompt = "You are helping a Philippine municipal social welfare office (MSWDO) find the best "
        . "candidate youth for ONE specific livelihood/skills training program: \"" . $program['name'] . "\" "
        . "(status: " . ($program['status'] ?? 'Upcoming') . ").\n\n"
        . "CRITICAL -- SEMANTIC UNDERSTANDING REQUIRED, NOT JUST WORD MATCHING:\n"
        . "Match youth to this program based on real-world meaning and field relationships, NOT just "
        . "whether the same words appear in both the program name and the youth's skills/interests. "
        . "A youth with cooking skills is a strong candidate for a food processing program even though "
        . "'cooking' and 'food processing' share no exact words. Examples: sewing/dressmaking -> Garments; "
        . "carpentry/woodworking -> Furniture/Cabinet Making; electrician/wiring -> Electrical Installation; "
        . "farming/gardening -> Agriculture programs; beauty/hair/salon -> Beauty Care/Hairdressing; "
        . "welding/metal -> Welding; driving/mechanic -> Automotive Servicing. These are examples only -- "
        . "apply the same reasoning to whatever this program actually is.\n\n"
        . "Ranking rules:\n"
        . "- Only include a youth if there is a genuine, real-world connection you could defend to a "
        . "caseworker in one concrete sentence. If nothing genuinely connects, leave them out entirely -- "
        . "do not invent or stretch a link just to give them a score. It is normal for most candidates to "
        . "have no genuine match.\n"
        . "- Prioritize OSY youth positively when relevant, but only among genuine matches.\n"
        . "- Prioritize unemployed youth (including unemployed ISY) over employed when otherwise comparable.\n"
        . "- Use match_percent to reflect real strength of fit: 70-100 direct/obvious, 40-69 solid but "
        . "partial, 15-39 only a real minor connection you can concretely explain. Omit anything weaker.\n\n"
        . "Candidate youth:\n" . implode("\n", $lines) . "\n\n"
        . "Return a JSON array of the best-fit youth for this program, ranked strongest first, at most "
        . "20 entries -- fewer if fewer than 20 have a genuine connection. Never pad the list. Each entry "
        . "must be an object with exactly these keys:\n"
        . "\"youth_id\" (copied exactly from above),\n"
        . "\"match_percent\" (integer 0-100, using SEMANTIC reasoning),\n"
        . "\"matched_skills\" (exact substrings verbatim from that youth's skills field),\n"
        . "\"matched_interests\" (exact substrings verbatim from that youth's interests; empty if none),\n"
        . "\"matched_certifications\" (exact certification names verbatim; empty if none),\n"
        . "\"category_relevant\" (true only if OSY/ISY classification meaningfully affects the fit),\n"
        . "\"employment_relevant\" (true only if employment status meaningfully affects the fit),\n"
        . "\"explanation\" (ONE sentence for a caseworker explaining the semantic connection).\n"
        . "CRITICAL: matched_* arrays must be exact substrings literally from the data above. youth_id "
        . "must exactly match an entry above. If nothing has any relevance return []. Respond with ONLY "
        . "the JSON array.";

    $result = gemini_generate($prompt);
    if (!$result['ok']) {
        return ['ok' => false, 'recommendations' => [], 'error' => $result['error']];
    }

    $parsed = json_decode($result['text'], true);
    if (!is_array($parsed)) {
        return ['ok' => false, 'recommendations' => [], 'error' => 'Gemini\'s response could not be understood. Try again.'];
    }

    $recommendations = [];
    foreach ($parsed as $entry) {
        if (!is_array($entry) || !isset($entry['youth_id']) || !isset($youthById[$entry['youth_id']])) {
            continue;
        }
        $y = $youthById[$entry['youth_id']];
        $skillsText = (string) ($y['skills'] ?? '');
        $interestsText = (string) ($y['interests'] ?? '');
        $realCerts = $y['certifications'] ?? [];

        // Cross-check every claim against the real record before trusting
        // it -- same verification discipline as the all-programs flow.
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

        // Require a genuine, verified skill or interest connection -- same
        // rule as the all-programs flow.
        if (!$verifiedSkillOrInterest) {
            continue;
        }

        foreach ((array) ($entry['matched_certifications'] ?? []) as $claim) {
            $claim = trim((string) $claim);
            if ($claim !== '' && in_array($claim, $realCerts, true)) {
                $verifiedFacts[] = 'the "' . $claim . '" certification';
            }
        }
        if (!empty($entry['category_relevant'])) {
            $verifiedFacts[] = 'their ' . $y['category'] . ' classification';
        }
        if (!empty($entry['employment_relevant'])) {
            $verifiedFacts[] = 'their employment status (' . $y['employment_status'] . ')';
        }

        $explanation = trim((string) ($entry['explanation'] ?? ''));
        if ($explanation === '') {
            $explanation = 'Matched on ' . implode(', ', $verifiedFacts) . '.';
        }

        $employmentStatus = (string) ($y['employment_status'] ?? '');
        $isUnemployed = strcasecmp(trim($employmentStatus), 'Employed') !== 0;
        $isOsy = ($y['category'] ?? '') === 'OSY';

        // Same deterministic priority boost as the all-programs flow: +10
        // for OSY, +5 for not-currently-employed, stacking for both.
        $baseMatchPercent = max(0, min(100, (int) ($entry['match_percent'] ?? 0)));
        $priorityBoost = ($isOsy ? 10 : 0) + ($isUnemployed ? 5 : 0);
        $matchPercent = min(100, $baseMatchPercent + $priorityBoost);
        if ($priorityBoost > 0) {
            $boostReason = $isOsy && $isUnemployed ? 'OSY + unemployed status' : ($isOsy ? 'OSY status' : 'unemployed status');
            $explanation .= ' (Priority-boosted +' . $priorityBoost . '% for ' . $boostReason . '.)';
        }

        $recommendations[] = [
            'label' => $y['full_name'],
            'meta' => (int) $y['age'] . ' yrs · ' . ($y['sex'] ?? '—') . ' · ' . ($y['barangay'] ?? '—') . ' · ' . ($employmentStatus !== '' ? $employmentStatus : '—'),
            'match_percent' => $matchPercent,
            'explanation' => $explanation,
            'initials' => initials($y['full_name']),
            'is_osy' => $isOsy,
            'is_unemployed' => $isUnemployed,
            'age' => (int) $y['age'],
            'barangay' => $y['barangay'] ?? '—',
            'employment_status' => $employmentStatus !== '' ? $employmentStatus : '—',
            'youth_id' => $y['id'],
        ];
    }

    // Rank by match first, then break ties in favor of OSY, then
    // unemployed -- same transparent, deterministic tie-break as the
    // all-programs flow.
    usort($recommendations, static function ($a, $b) {
        if ($a['match_percent'] !== $b['match_percent']) {
            return $b['match_percent'] <=> $a['match_percent'];
        }
        if ($a['is_osy'] !== $b['is_osy']) {
            return $b['is_osy'] <=> $a['is_osy'];
        }
        return $b['is_unemployed'] <=> $a['is_unemployed'];
    });

    if (!empty($recommendations)) {
        $logRows = [];
        foreach ($recommendations as $rec) {
            $logRows[] = [
                'mode' => 'single_program', 'youth_id' => $rec['youth_id'], 'program_name' => $program['name'],
                'match_percent' => $rec['match_percent'], 'created_by' => $userId,
            ];
        }
        supabase_insert($accessToken, 'recommendation_log', $logRows);
    }

    return ['ok' => true, 'recommendations' => $recommendations, 'error' => null];
}

$connectionError = null;
// A fresh analyze/search attempt redirects to a clean URL right after
// running (see the Post-Redirect-Get blocks below) so a page refresh
// can't resubmit ?run=1 or ?search_program=1 and silently trigger
// another Gemini call / another History entry. If that attempt hit an
// error, it's stashed here for exactly one request so it still shows up
// after the redirect.
if (isset($_SESSION['rec_flash_error'])) {
    $connectionError = $_SESSION['rec_flash_error'];
    unset($_SESSION['rec_flash_error']);
}

// ---- Load everything needed for both the analytics panel and the AI matcher ----
// These 6 reads are all independent of each other (none depends on
// another's result), so instead of waiting for each HTTP round trip to
// finish before starting the next one, fire them all at once and wait
// for the slowest -- same tables, same columns, same filters, same
// result shapes as before, just not queued sequentially. See
// supabase_request_multi() in includes/supabase_client.php.
[$youthListRaw, $programsListRaw, $certsRaw, $historyRaw, $successRaw, $statsRaw] = supabase_request_multi([
    ['method' => 'GET', 'path' => '/rest/v1/youth_records?select=id,full_name,barangay,age,sex,category,employment_status,skills,interests&order=full_name.asc&limit=1000', 'headers' => ['Authorization: Bearer ' . $accessToken]],
    ['method' => 'GET', 'path' => '/rest/v1/training_programs?select=id,name,status,slots,start_date&order=name.asc', 'headers' => ['Authorization: Bearer ' . $accessToken]],
    ['method' => 'GET', 'path' => '/rest/v1/youth_certifications_summary?select=youth_id,certifications', 'headers' => ['Authorization: Bearer ' . $accessToken]],
    ['method' => 'GET', 'path' => '/rest/v1/youth_training_history?select=youth_id,completed_programs,dropped_programs,ongoing_programs', 'headers' => ['Authorization: Bearer ' . $accessToken]],
    ['method' => 'GET', 'path' => '/rest/v1/training_participation_summary?select=*', 'headers' => ['Authorization: Bearer ' . $accessToken]],
    ['method' => 'POST', 'path' => '/rest/v1/rpc/get_dashboard_stats', 'headers' => ['Authorization: Bearer ' . $accessToken], 'body' => []],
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

// program name -> id, used only by the "Enroll" buttons on the results
// below (training_enrollments is keyed by program_id, but
// recommendation_log/$recommendations only ever carry the program's
// NAME -- see the comment on training_enrollments in
// sql/certifications_and_training_history.sql for why).
$programIdByName = array_column($programsList, 'id', 'name');
// Same active-status gate as training_participants.php -- a new
// enrollment is only allowed while a program is Active.
// training_participant_save.php enforces this server-side (the real
// boundary); this just decides whether to show the button as clickable
// or disabled, so someone doesn't click Enroll only to get bounced
// back with an error.
$programStatusByName = array_column($programsList, 'status', 'name');

// Certifications + training history, merged into $youthList by id. These
// come from the summary views in sql/certifications_and_training_history.sql
// -- pre-aggregated server-side so this is one lightweight call each,
// not N+1 queries per youth. (Fetched in the concurrent batch above.)
$certsResult = supabase_select_shape($certsRaw);
$historyResult = supabase_select_shape($historyRaw);

$certsById = [];
foreach ($certsResult['rows'] ?? [] as $row) {
    $certsById[$row['youth_id']] = $row['certifications'] ?? [];
}
$historyById = [];
foreach ($historyResult['rows'] ?? [] as $row) {
    $historyById[$row['youth_id']] = $row;
}
foreach ($youthList as &$y) {
    $y['certifications'] = $certsById[$y['id']] ?? [];
    $y['completed_programs'] = $historyById[$y['id']]['completed_programs'] ?? [];
    $y['dropped_programs'] = $historyById[$y['id']]['dropped_programs'] ?? [];
    $y['ongoing_programs'] = $historyById[$y['id']]['ongoing_programs'] ?? [];
}
unset($y);

// Program success rates (real completion/employment-outcome data).
$successResult = supabase_select_shape($successRaw);
$successByProgram = [];
foreach ($successResult['rows'] ?? [] as $row) {
    $successByProgram[$row['program_name']] = $row;
}

// Baseline population stats (reuses the same RPC the main Dashboard uses).
$statsResult = supabase_dashboard_stats_from_rpc_result($statsRaw);
$stats = $statsResult['stats'];

// ---- Population-wide program ranking table (free, instant, no AI) ----
$programRanking = [];
foreach ($programsList as $p) {
    $qualifiedCount = 0;
    $osyQualified = 0;
    $programWords = program_keywords($p['name']); // parsed once per program, not once per youth
    foreach ($youthList as $y) {
        $combined = ($y['skills'] ?? '') . ' ' . ($y['interests'] ?? '');
        if (keyword_overlap_from_words($programWords, $combined) > 0) {
            $qualifiedCount++;
            if (($y['category'] ?? '') === 'OSY') {
                $osyQualified++;
            }
        }
    }
    $success = $successByProgram[$p['name']] ?? null;
    $programRanking[] = [
        'id' => $p['id'],
        'name' => $p['name'],
        'status' => $p['status'],
        'slots' => (int) $p['slots'],
        'qualified_count' => $qualifiedCount,
        'osy_qualified' => $osyQualified,
        'completion_rate' => $success['completion_rate_pct'] ?? null,
        'total_employed_after' => $success['total_employed_after'] ?? null,
    ];
}
usort($programRanking, static fn($a, $b) => $b['qualified_count'] <=> $a['qualified_count']);

$topSkills = top_skill_tokens($youthList, 10);

// ---- AI-verified matching across ALL programs and ALL youth at once ----
// One button ("Analyze Top 3 Trainings") runs a single AI-verified pass
// over the whole dataset and returns the strongest youth-program matches
// overall.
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
                    '- program: %s (status: %s) | youth_id: %s | %s | age %d | %s | %s | %s | employment: %s | skills: %s | interests: %s | certifications: %s | completed: %s',
                    $p['name'], $p['status'] ?? 'Upcoming', $y['id'], $y['full_name'], (int) $y['age'], $y['sex'] ?? '', $y['category'] ?? '', $y['barangay'] ?? '',
                    $y['employment_status'] ?? '',
                    ($y['skills'] ?? '') !== '' ? $y['skills'] : 'none',
                    ($y['interests'] ?? '') !== '' ? $y['interests'] : 'none',
                    !empty($y['certifications']) ? implode('; ', $y['certifications']) : 'none',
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
                . "to a caseworker in one concrete sentence. If a candidate's skills, interests, and "
                . "certifications have NO meaningful connection to a program, leave that pairing out of "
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
                . "\"matched_certifications\" (exact certification names verbatim; empty if none),\n"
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
                        $realCerts = $y['certifications'] ?? [];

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
                        // certifications, OSY category, or employment status alone are
                        // not a skills match and shouldn't get someone recommended.
                        // Semantic matches still count (e.g. "cooking" for a food
                        // processing program), as long as the claimed skill/interest is
                        // really present, verbatim, in that youth's own record.
                        if (!$verifiedSkillOrInterest) {
                            continue;
                        }

                        foreach ((array) ($entry['matched_certifications'] ?? []) as $claim) {
                            $claim = trim((string) $claim);
                            if ($claim !== '' && in_array($claim, $realCerts, true)) {
                                $verifiedFacts[] = 'the "' . $claim . '" certification';
                            }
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
                            'skills' => $skillsText,
                            'age' => (int) $y['age'],
                            'barangay' => $y['barangay'] ?? '—',
                            'employment_status' => $employmentStatus !== '' ? $employmentStatus : '—',
                            'youth_id' => $y['id'],
                        ];
                    }
                    // Rank by match first, then break ties in favor of OSY --
                    // "prioritize OSY while still considering skills," as a
                    // transparent, deterministic tie-break rather than letting
                    // the model silently decide it.
                    usort($recommendations, static function ($a, $b) {
                        if ($a['match_percent'] !== $b['match_percent']) {
                            return $b['match_percent'] <=> $a['match_percent'];
                        }
                        if ($a['is_osy'] !== $b['is_osy']) {
                            return $b['is_osy'] <=> $a['is_osy'];
                        }
                        // Unemployed candidates (including unemployed ISY) are
                        // prioritized over employed ones when everything else ties --
                        // these programs exist to help people without steady income.
                        return $b['is_unemployed'] <=> $a['is_unemployed'];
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

// ---- History: keep up to the last 5 successful analyses so a plain page
// refresh -- or picking an older run from the History list -- doesn't lose
// them. Purely additive session storage -- doesn't touch the matching,
// verification, or scoring logic above. If this request just produced a
// fresh result, push it to the front and keep only the 5 most recent. If
// not, show whichever saved run was explicitly picked (?history_analysis=N)
// or, by default, the most recent one.
if (!isset($_SESSION['rec_analysis_history']) || !is_array($_SESSION['rec_analysis_history'])) {
    $_SESSION['rec_analysis_history'] = [];
}
$_SESSION['rec_analysis_history'] = sanitize_rec_history($_SESSION['rec_analysis_history'], ['recommendations', 'generated_at']);
$recommendationsGeneratedAt = null;
$recommendationsFromHistory = false;
$recommendationsHistoryIndex = null;
if ($recommendations !== null) {
    array_unshift($_SESSION['rec_analysis_history'], [
        'recommendations' => $recommendations,
        'generated_at' => time(),
    ]);
    $_SESSION['rec_analysis_history'] = array_slice($_SESSION['rec_analysis_history'], 0, 5);
    $recommendationsGeneratedAt = $_SESSION['rec_analysis_history'][0]['generated_at'];
    $recommendationsHistoryIndex = 0;
} else {
    $requestedAnalysisIndex = isset($_GET['history_analysis']) ? (int) $_GET['history_analysis'] : 0;
    if (isset($_SESSION['rec_analysis_history'][$requestedAnalysisIndex])) {
        $entry = $_SESSION['rec_analysis_history'][$requestedAnalysisIndex];
        $recommendations = $entry['recommendations'];
        $recommendationsGeneratedAt = $entry['generated_at'];
        $recommendationsFromHistory = true;
        $recommendationsHistoryIndex = $requestedAnalysisIndex;
    }
}

// ---- Post-Redirect-Get: this request just ran a fresh analysis (or
// tried to). Redirect to a clean URL before any HTML is sent so the
// browser's address bar no longer has ?run=1 in it -- refreshing the
// resulting page just reloads the History entry saved above (or, on
// failure, reloads whatever was last saved) instead of silently firing
// another Gemini call and adding another duplicate History entry every
// time the page is reloaded. Any error is preserved across the redirect
// via the one-time flash consumed near the top of the file.
if ($runAnalysis) {
    if ($connectionError !== null) {
        $_SESSION['rec_flash_error'] = $connectionError;
    }
    header('Location: ' . strtok($_SERVER['REQUEST_URI'], '?') . '?history_analysis=0');
    exit;
}

// ---- Single-program search: pick one training, see its recommended participants ----
$selectedProgram = null;
$programSearchResults = null;
if ($runProgramSearch) {
    foreach ($programsList as $p) {
        if ((string) $p['id'] === (string) $searchProgramId) {
            $selectedProgram = $p;
            break;
        }
    }
    if ($selectedProgram === null) {
        $connectionError = $connectionError ?? 'Selected training program was not found.';
    } elseif (empty($youthList)) {
        $connectionError = $connectionError ?? 'No youth records exist yet to match against.';
    } else {
        $singleResult = gemini_match_single_program($selectedProgram, $youthList, $userId, $accessToken);
        if (!$singleResult['ok']) {
            $connectionError = $connectionError ?? $singleResult['error'];
        } else {
            $programSearchResults = $singleResult['recommendations'];
        }
    }
}

// ---- History: same capped-at-5 pattern as the full analysis above, but
// for the single-program search. A fresh, successful search pushes to the
// front; otherwise show whichever saved search was explicitly picked
// (?history_search=N), or fall back to the most recent so results don't
// vanish on refresh.
if (!isset($_SESSION['rec_search_history']) || !is_array($_SESSION['rec_search_history'])) {
    $_SESSION['rec_search_history'] = [];
}
$_SESSION['rec_search_history'] = sanitize_rec_history($_SESSION['rec_search_history'], ['program', 'results', 'generated_at']);
$searchGeneratedAt = null;
$searchFromHistory = false;
$searchHistoryIndex = null;
if ($selectedProgram !== null && $programSearchResults !== null) {
    array_unshift($_SESSION['rec_search_history'], [
        'program' => $selectedProgram,
        'results' => $programSearchResults,
        'generated_at' => time(),
    ]);
    $_SESSION['rec_search_history'] = array_slice($_SESSION['rec_search_history'], 0, 5);
    $searchGeneratedAt = $_SESSION['rec_search_history'][0]['generated_at'];
    $searchHistoryIndex = 0;
} elseif (!$runProgramSearch) {
    $requestedSearchIndex = isset($_GET['history_search']) ? (int) $_GET['history_search'] : 0;
    if (isset($_SESSION['rec_search_history'][$requestedSearchIndex])) {
        $entry = $_SESSION['rec_search_history'][$requestedSearchIndex];
        $selectedProgram = $entry['program'];
        $programSearchResults = $entry['results'];
        $searchGeneratedAt = $entry['generated_at'];
        $searchFromHistory = true;
        $searchHistoryIndex = $requestedSearchIndex;
        $searchProgramId = (string) $selectedProgram['id'];
    }
}

// ---- Post-Redirect-Get: this request just ran a fresh single-program
// search (or tried to). Same reasoning as the analysis redirect above --
// redirect to a clean URL before any HTML is sent so refreshing the
// resulting page reloads the History entry saved above instead of
// resubmitting search_program=1 and firing another Gemini call / adding
// another duplicate History entry on every refresh.
if ($runProgramSearch) {
    if ($connectionError !== null) {
        $_SESSION['rec_flash_error'] = $connectionError;
    }
    header('Location: ' . strtok($_SERVER['REQUEST_URI'], '?') . '?history_search=0');
    exit;
}

// ---- Exclude-from-Top-3 filter ----
// Lets the person pick specific programs to leave out of the "top 3"
// spotlight tables below, even if they'd otherwise have the most
// verified participants -- the next-highest-headcount program takes
// that freed slot instead. This ONLY changes which programs get
// featured in the top-3 tables; it never touches who Gemini matched,
// the verification-against-real-records checks, the OSY/unemployed
// priority boost, or the "Most suitable programs" / full ranking panels
// further down -- those are completely unaffected. Saved in session so
// the choice persists across page loads, same pattern as History.
if (!isset($_SESSION['rec_excluded_programs']) || !is_array($_SESSION['rec_excluded_programs'])) {
    $_SESSION['rec_excluded_programs'] = [];
}
if (isset($_GET['update_exclude'])) {
    $_SESSION['rec_excluded_programs'] = array_values(array_unique(array_map('strval', (array) ($_GET['exclude_programs'] ?? []))));
}
$excludedProgramIds = $_SESSION['rec_excluded_programs'];
$excludedProgramNames = [];
foreach ($programsList as $p) {
    if (in_array((string) $p['id'], $excludedProgramIds, true)) {
        $excludedProgramNames[] = $p['name'];
    }
}

// ---- Distinct-youth counts per program, from the verified $recommendations ----
// Computed once and reused in two places below: (1) to decide which 3
// programs get their own "top livelihood training" table -- and in what
// order -- and (2) to refresh the "Most suitable programs" / full ranking
// panels further down with AI-verified numbers instead of the frozen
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

// ---- Group into up to 3 "top livelihood training" tables ----
// The 3 programs shown are whichever have the MOST verified participants
// -- highest headcount takes the #1 spot -- not whichever program happened
// to contain the single highest match_percent pairing. A program with 4
// genuine matches outranks one with 2, even if that other program's best
// single match scored higher. Within each chosen table, rows stay ordered
// by AI match score (OSY/unemployed boosted higher), since $recommendations
// is already sorted that way. The same youth can legitimately appear in
// more than one table -- that's a real recommendation for a different
// program, not a duplicate -- but within any single table a youth is
// listed only once.
$topProgramTables = [];
if (!empty($aiVerifiedByProgram)) {
    $programsByParticipantCount = $aiVerifiedByProgram;
    // Drop excluded programs from contention before ranking/slicing --
    // whichever program had the next-highest headcount naturally takes
    // the freed spot below. The excluded program's real headcount is
    // untouched in $aiVerifiedByProgram itself, so the ranking panels
    // further down (which reuse this data) still show its true numbers.
    foreach ($excludedProgramNames as $excludedName) {
        unset($programsByParticipantCount[$excludedName]);
    }
    uasort($programsByParticipantCount, static function ($a, $b) {
        return count($b['youth_ids']) <=> count($a['youth_ids']);
    });
    $top3ProgramNames = array_slice(array_keys($programsByParticipantCount), 0, 3);

    foreach ($top3ProgramNames as $tableProgram) {
        $topProgramTables[$tableProgram] = [];
        foreach ($recommendations as $rec) {
            if ($rec['program'] !== $tableProgram) {
                continue;
            }
            $alreadyListed = false;
            foreach ($topProgramTables[$tableProgram] as $existing) {
                if ($existing['youth_id'] === $rec['youth_id']) {
                    $alreadyListed = true;
                    break;
                }
            }
            if ($alreadyListed) {
                continue;
            }
            $topProgramTables[$tableProgram][] = $rec;

        }
    }
}

// ---- Refresh program ranking with AI-verified counts once analysis has run ----
// $programRanking above is built with free, instant keyword overlap --
// useful as a default/starting view, but on its own it never changes no
// matter how many times "Analyze Top 3 Trainings" or "Search a Specific
// Training" is run. Once real AI data exists for a program -- from either
// flow -- replace that program's count with the actual number of distinct
// youth Gemini found a genuine, verified connection for. A single-program
// search only verifies THAT one program, so counts are refreshed per row,
// not as an all-or-nothing switch: a program you've searched shows its
// real verified number even if the other rows are still keyword estimates.
$rankingVerifiedByProgram = $aiVerifiedByProgram;
if ($selectedProgram !== null && $programSearchResults !== null) {
    $searchedYouthIds = [];
    $searchedOsyIds = [];
    foreach ($programSearchResults as $rec) {
        if (!in_array($rec['youth_id'], $searchedYouthIds, true)) {
            $searchedYouthIds[] = $rec['youth_id'];
            if ($rec['is_osy']) {
                $searchedOsyIds[] = $rec['youth_id'];
            }
        }
    }
    // The dedicated single-program search checks a wider candidate pool
    // (40 youth vs. 10 per program in the all-programs pass), so when both
    // exist for the same program, this fresher, more thorough result wins.
    $rankingVerifiedByProgram[$selectedProgram['name']] = ['youth_ids' => $searchedYouthIds, 'osy_ids' => $searchedOsyIds];
}
$aiVerifiedProgramNames = array_keys($rankingVerifiedByProgram);
$usingAiRanking = !empty($rankingVerifiedByProgram);
foreach ($programRanking as &$row) {
    if (in_array($row['name'], $aiVerifiedProgramNames, true)) {
        $verified = $rankingVerifiedByProgram[$row['name']];
        $row['qualified_count'] = count($verified['youth_ids']);
        $row['osy_qualified'] = count($verified['osy_ids']);
        $row['ai_verified'] = true;
    } else {
        $row['ai_verified'] = false;
    }
}
unset($row);
if ($usingAiRanking) {
    usort($programRanking, static fn($a, $b) => $b['qualified_count'] <=> $a['qualified_count']);
}

// Match-quality buckets, for the pie chart -- computed after verification,
// so the chart reflects the same data-checked results shown in the table.
$matchBuckets = ['strong' => 0, 'moderate' => 0, 'weak' => 0];
if ($recommendations !== null) {
    foreach ($recommendations as $rec) {
        if ($rec['match_percent'] >= 80) {
            $matchBuckets['strong']++;
        } elseif ($rec['match_percent'] >= 50) {
            $matchBuckets['moderate']++;
        } else {
            $matchBuckets['weak']++;
        }
    }
}

// Age-bracket buckets, for the "qualified by age" bar chart -- same
// underlying $recommendations data as the pie chart above, just grouped
// by age instead of by match strength.
$ageBucketLabels = ['15-17', '18-20', '21-24', '25-30', '31+'];
$ageBuckets = array_fill_keys($ageBucketLabels, 0);
if ($recommendations !== null) {
    foreach ($recommendations as $rec) {
        $ageBuckets[age_bucket((int) $rec['age'])]++;
    }
}

$activeNav = 'recommend';
$subtitle = $recommendations !== null ? 'Most recommended youth-program matches, across all data' : 'Analyze all youth and programs at once to find the strongest matches';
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

<!-- ===== 1. ANALYZE BUTTON -- primary action ===== -->
<div class="section-heading"><h2>AI-verified recommendations</h2></div>

<div class="panel" style="margin-bottom:1.5rem;">
  <div class="rec-analyze-panel">
    <div class="rec-analyze-info">
      <p class="panel-title" style="margin-bottom:0.3rem;">Analyze Top 3 Trainings</p>
      <p class="panel-sub" style="margin:0;">Uses Gemini AI to semantically match every youth to every program.</p>
    </div>
    <div style="display:flex; align-items:center; gap:0.6rem; flex-shrink:0;">
      <form method="get" style="margin:0;" id="analyze-form">
        <button type="submit" name="run" value="1" class="yr-btn yr-btn-primary rec-analyze-btn">
          <svg width="16" height="16" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" style="margin-right:0.4rem;"><circle cx="8.5" cy="8.5" r="5.5"/><line x1="16" y1="16" x2="12.5" y2="12.5"/></svg>
          Analyze Top 3 Trainings
        </button>
      </form>
      <button type="button" class="rec-history-btn-sm" id="analysis-history-toggle" aria-expanded="false" aria-controls="analysis-history-panel">
        <svg width="14" height="14" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><circle cx="10" cy="10" r="7.5"/><path d="M10 5.5V10l3 2"/></svg>
        History
      </button>
      <button type="button" class="rec-history-btn-sm" id="analysis-filter-toggle" aria-expanded="false" aria-controls="analysis-filter-panel">
        <svg width="14" height="14" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><path d="M3.5 5h13M6.5 10h7M9 15h2"/></svg>
        Filter
        <?php if (!empty($excludedProgramIds)): ?><span class="rec-filter-badge"><?= count($excludedProgramIds) ?></span><?php endif; ?>
      </button>
    </div>
  </div>
  <div class="rec-history-panel" id="analysis-history-panel" hidden>
    <?php if (empty($_SESSION['rec_analysis_history'])): ?>
      <p class="rec-history-empty">No saved analyses yet. Run <strong>Analyze Top 3 Trainings</strong> above to start building history.</p>
    <?php else: ?>
      <ul class="rec-history-list">
        <?php foreach ($_SESSION['rec_analysis_history'] as $idx => $entry): ?>
          <li>
            <a href="?history_analysis=<?= (int) $idx ?>" class="rec-history-item<?= ($activeResultMode === 'analysis' && $idx === $recommendationsHistoryIndex) ? ' is-active' : '' ?>">
              <span class="rec-history-item-main">
                <span class="rec-history-item-date"><?= htmlspecialchars(date('M j, Y · g:i A', $entry['generated_at'])) ?></span>
                <span class="rec-history-item-meta"><?= count($entry['recommendations']) ?> match<?= count($entry['recommendations']) === 1 ? '' : 'es' ?></span>
              </span>
              <?php if ($activeResultMode === 'analysis' && $idx === $recommendationsHistoryIndex): ?><span class="rec-history-item-badge">Showing</span><?php endif; ?>
            </a>
          </li>
        <?php endforeach; ?>
      </ul>
    <?php endif; ?>
  </div>
  <div class="rec-history-panel" id="analysis-filter-panel" hidden>
    <?php if (empty($programsList)): ?>
      <p class="rec-history-empty">No training programs added yet.</p>
    <?php else: ?>
      <form method="get" id="exclude-filter-form">
        <input type="hidden" name="update_exclude" value="1">
        <p class="rec-filter-desc">Check a program to leave it out of the Top 3 tables below — even if it would otherwise have the most matched participants, the next program in line takes its spot instead. This doesn't change who Gemini matches or any score, only which programs get featured here.</p>
        <ul class="rec-filter-list">
          <?php foreach ($programsList as $p): ?>
            <li>
              <label class="rec-filter-item">
                <input type="checkbox" name="exclude_programs[]" value="<?= htmlspecialchars((string) $p['id']) ?>" <?= in_array((string) $p['id'], $excludedProgramIds, true) ? 'checked' : '' ?>>
                <?= htmlspecialchars($p['name']) ?>
              </label>
            </li>
          <?php endforeach; ?>
        </ul>
        <button type="submit" class="yr-btn yr-btn-primary" style="margin-top:0.75rem;">Apply Filter</button>
      </form>
    <?php endif; ?>
  </div>
</div>

<!-- ===== 1b. SEARCH A SPECIFIC TRAINING ===== -->
<div class="panel" style="margin-bottom:1.5rem;">
  <p class="panel-title" style="margin-bottom:0.3rem;">Search a Specific Training</p>
  <p class="panel-sub" style="margin-bottom:0.9rem;">Pick one livelihood training program to see its AI-verified, data-checked recommended participants.</p>
  <form method="get" class="rec-picker-row rec-picker-form" id="search-program-form" style="max-width:680px;">
    <select name="program_id" required>
      <option value="">Select a training program…</option>
      <?php foreach ($programsList as $p): ?>
        <option value="<?= htmlspecialchars((string) $p['id']) ?>" <?= $searchProgramId === (string) $p['id'] ? 'selected' : '' ?>><?= htmlspecialchars($p['name']) ?></option>
      <?php endforeach; ?>
    </select>
    <button type="submit" name="search_program" value="1" class="yr-btn yr-btn-primary">Search Participants</button>
    <button type="button" class="rec-history-btn-sm" id="search-history-toggle" aria-expanded="false" aria-controls="search-history-panel">
      <svg width="14" height="14" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><circle cx="10" cy="10" r="7.5"/><path d="M10 5.5V10l3 2"/></svg>
      History
    </button>
  </form>
  <div class="rec-history-panel" id="search-history-panel" hidden style="max-width:680px;">
    <?php if (empty($_SESSION['rec_search_history'])): ?>
      <p class="rec-history-empty">No saved searches yet. Pick a program above and search to start building history.</p>
    <?php else: ?>
      <ul class="rec-history-list">
        <?php foreach ($_SESSION['rec_search_history'] as $idx => $entry): ?>
          <li>
            <a href="?history_search=<?= (int) $idx ?>" class="rec-history-item<?= ($activeResultMode === 'search' && $idx === $searchHistoryIndex) ? ' is-active' : '' ?>">
              <span class="rec-history-item-main">
                <span class="rec-history-item-date"><?= htmlspecialchars($entry['program']['name']) ?></span>
                <span class="rec-history-item-meta"><?= htmlspecialchars(date('M j, Y · g:i A', $entry['generated_at'])) ?></span>
              </span>
              <?php if ($activeResultMode === 'search' && $idx === $searchHistoryIndex): ?><span class="rec-history-item-badge">Showing</span><?php endif; ?>
            </a>
          </li>
        <?php endforeach; ?>
      </ul>
    <?php endif; ?>
  </div>
</div>

<!-- ===== 2. RESULTS (Analyze Top 3 Trainings) ===== -->
<?php if ($activeResultMode !== 'search'): ?>
<?php if ($recommendations === null): ?>
  <div class="panel" style="margin-bottom:1.5rem; border-style:dashed;">
    <p style="margin:0; font-size:0.85rem; color:var(--ink-500); text-align:center; padding:0.5rem 0;">Click <strong>Analyze Top 3 Trainings</strong> above to generate the AI-verified, data-checked recommendation list.</p>
  </div>
<?php else: ?>
  <?php if (empty($recommendations)): ?>
    <div class="panel" style="margin-bottom:1.5rem;"><div class="empty-state"><p>No strong matches found. Try adding more youth records with skills and interests filled in.</p></div></div>
  <?php else: ?>

    <div class="content-row" style="margin-bottom:1.25rem;">
      <div class="panel">
        <p class="panel-title">Match quality breakdown</p>
        <p class="panel-sub"><?= count($recommendations) ?> match<?= count($recommendations) === 1 ? '' : 'es' ?> analyzed</p>
        <div class="rec-chart-wrap"><canvas id="match-quality-chart"></canvas></div>
      </div>
      <div class="panel">
        <p class="panel-title">Recommended candidates by age</p>
        <p class="panel-sub">How many matched candidates fall in each age bracket</p>
        <div class="rec-chart-wrap"><canvas id="age-distribution-chart"></canvas></div>
      </div>
    </div>

    <?php $tableRank = 0; foreach ($topProgramTables as $tableProgram => $rows): $tableRank++; ?>
      <div class="panel" style="margin-bottom:1.25rem;">
        <p class="panel-title" style="margin-bottom:0.2rem;">#<?= $tableRank ?> — <?= htmlspecialchars($tableProgram) ?></p>
        <p class="panel-sub" style="margin-bottom:0.9rem;"><?= count($rows) ?> recommended youth for this program &middot; no repeated names in this table</p>
        <?php $tableProgramId = $programIdByName[$tableProgram] ?? null; ?>
        <?php $tableProgramCanEnroll = in_array($programStatusByName[$tableProgram] ?? '', ['Active', 'Upcoming'], true); ?>
        <?php foreach ($rows as $i => $rec): ?>
          <div class="rec-result-card">
            <div class="rec-result-head">
              <span class="rec-rank">#<?= $i + 1 ?></span>
              <div class="rec-result-title">
                <strong>
                  <?= htmlspecialchars($rec['label']) ?>
                  <?php if ($rec['is_osy']): ?><span class="pill gold" style="margin-left:0.4rem;">OSY</span><?php endif; ?>
                  <?php if ($rec['is_unemployed']): ?><span class="pill blue" style="margin-left:0.4rem;">Unemployed</span><?php endif; ?>
                </strong>
                <span><?= htmlspecialchars($rec['meta']) ?></span>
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
            <?php if ($isFocal && $tableProgramId !== null): ?>
              <form method="post" action="<?= htmlspecialchars(BASE_URL) ?>/dashboard/training_participant_save.php">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
                <input type="hidden" name="program_id" value="<?= htmlspecialchars($tableProgramId) ?>">
                <input type="hidden" name="youth_id" value="<?= htmlspecialchars($rec['youth_id']) ?>">
                <input type="hidden" name="status" value="ongoing">
                <input type="hidden" name="redirect_to" value="<?= htmlspecialchars($_SERVER['REQUEST_URI']) ?>">
                <button type="submit" class="rec-enroll-btn" <?= $tableProgramCanEnroll ? '' : 'disabled title="This program is not currently Active or Upcoming"' ?>>+ Enroll in this program</button>
              </form>
            <?php endif; ?>
          </div>
        <?php endforeach; ?>
      </div>
    <?php endforeach; ?>
    <?php if ($recommendationsFromHistory && $recommendationsGeneratedAt): ?>
      <p class="build-note" style="background:#fff8e6; border-color:#f3dfa0;">Showing your last saved analysis from <?= htmlspecialchars(date('M j, Y g:i A', $recommendationsGeneratedAt)) ?>. Click <strong>Analyze Top 3 Trainings</strong> above to refresh with current data.</p>
    <?php endif; ?>
    <p class="build-note">The 3 tables below are the programs with the most AI-verified participants overall — highest headcount first. Within each table, candidates are ordered by AI match score with OSY and unemployed youth boosted higher. A name is never repeated within a single table; the same youth can appear in more than one table since that reflects a genuine fit for a different program, not a duplicate. Every skill/interest cited is independently verified against real stored data before display. Click <strong>Enroll in this program</strong> on any candidate to add them directly to that program's participant list.</p>

    <script src="/dashboard/vendor/chart.umd.min.js"></script>
    <script>
      (function () {
        var mqCtx = document.getElementById('match-quality-chart');
        var ageCtx = document.getElementById('age-distribution-chart');
        if (typeof window.Chart === 'undefined') {
          [mqCtx, ageCtx].forEach(function (c) {
            if (!c) { return; }
            var n = document.createElement('p');
            n.textContent = 'Chart library failed to load. Check that /dashboard/vendor/chart.umd.min.js is deployed.';
            n.style.cssText = 'font-size:0.8rem;color:#a90f21;margin:0;';
            c.replaceWith(n);
          });
          return;
        }

        Chart.defaults.font.family = "'Public Sans', sans-serif";
        Chart.defaults.color = '#5b6472';

        if (mqCtx) {
          var mqTotal = <?= (int) $matchBuckets['strong'] ?> + <?= (int) $matchBuckets['moderate'] ?> + <?= (int) $matchBuckets['weak'] ?>;
          new Chart(mqCtx, {
            type: 'doughnut',
            data: {
              labels: ['Strong (80–100%)', 'Moderate (50–79%)', 'Weak (below 50%)'],
              datasets: [{
                data: [<?= (int) $matchBuckets['strong'] ?>, <?= (int) $matchBuckets['moderate'] ?>, <?= (int) $matchBuckets['weak'] ?>],
                backgroundColor: ['#2f6b46', '#d9a300', '#ce1126'],
                hoverBackgroundColor: ['#38835a', '#eab700', '#e01a33'],
                borderColor: '#fff',
                borderWidth: 2,
                hoverOffset: 8,
              }],
            },
            options: {
              maintainAspectRatio: false,
              cutout: '62%',
              animation: { animateRotate: true, animateScale: true, duration: 700, easing: 'easeOutQuart' },
              plugins: {
                legend: {
                  position: 'bottom',
                  labels: { font: { size: 12 }, padding: 14, usePointStyle: true, pointStyle: 'circle' },
                },
                tooltip: {
                  padding: 10,
                  cornerRadius: 8,
                  titleFont: { size: 12, weight: 'bold' },
                  bodyFont: { size: 12 },
                  callbacks: {
                    label: function (ctx) {
                      var pct = mqTotal > 0 ? Math.round((ctx.parsed / mqTotal) * 100) : 0;
                      return ctx.label + ': ' + ctx.parsed + ' (' + pct + '%)';
                    },
                  },
                },
              },
            },
          });
        }

        if (ageCtx) {
          var barGradient = ageCtx.getContext('2d').createLinearGradient(0, 0, 0, 220);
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
                maxBarThickness: 48,
              }],
            },
            options: {
              maintainAspectRatio: false,
              animation: { duration: 700, easing: 'easeOutQuart' },
              plugins: {
                legend: { display: false },
                tooltip: {
                  padding: 10,
                  cornerRadius: 8,
                  titleFont: { size: 12, weight: 'bold' },
                  bodyFont: { size: 12 },
                  callbacks: {
                    label: function (ctx) { return ctx.parsed.y + ' candidate' + (ctx.parsed.y === 1 ? '' : 's'); },
                  },
                },
              },
              scales: {
                y: {
                  beginAtZero: true,
                  grid: { color: '#eef1f5', drawBorder: false },
                  ticks: { precision: 0, font: { size: 12 } },
                },
                x: {
                  grid: { display: false, drawBorder: false },
                  ticks: { font: { size: 12 } },
                },
              },
            },
          });
        }
      })();
    </script>
  <?php endif; ?>
<?php endif; ?>
<?php endif; ?>

<!-- ===== 2b. RESULTS (Search a Specific Training) ===== -->
<?php if ($activeResultMode === 'search' && $selectedProgram !== null): ?>
  <div class="section-heading"><h2>Recommended participants — <?= htmlspecialchars($selectedProgram['name']) ?></h2></div>
  <?php if (empty($programSearchResults)): ?>
    <div class="panel" style="margin-bottom:1.5rem;"><div class="empty-state"><p>No genuine matches found for this program yet. Try adding more youth records with skills and interests filled in.</p></div></div>
  <?php else: ?>
    <div class="panel" style="margin-bottom:1.75rem;">
      <p class="panel-sub" style="margin-bottom:1rem;"><?= count($programSearchResults) ?> recommended participant<?= count($programSearchResults) === 1 ? '' : 's' ?>, ranked strongest match first.</p>
      <?php if ($searchFromHistory && $searchGeneratedAt): ?>
        <p class="build-note" style="background:#fff8e6; border-color:#f3dfa0; margin-bottom:1rem;">Showing your last saved search from <?= htmlspecialchars(date('M j, Y g:i A', $searchGeneratedAt)) ?>. Pick a program and search again to refresh with current data.</p>
      <?php endif; ?>
      <?php foreach ($programSearchResults as $i => $rec): ?>
        <div class="rec-result-card">
          <div class="rec-result-head">
            <span class="rec-rank">#<?= $i + 1 ?></span>
            <div class="rec-result-title">
              <strong>
                <?= htmlspecialchars($rec['label']) ?>
                <?php if ($rec['is_osy']): ?><span class="pill gold" style="margin-left:0.4rem;">OSY</span><?php endif; ?>
                <?php if ($rec['is_unemployed']): ?><span class="pill blue" style="margin-left:0.4rem;">Unemployed</span><?php endif; ?>
              </strong>
              <span><?= htmlspecialchars($rec['meta']) ?></span>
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
            <?php $selectedProgramCanEnroll = in_array($selectedProgram['status'] ?? '', ['Active', 'Upcoming'], true); ?>
            <form method="post" action="<?= htmlspecialchars(BASE_URL) ?>/dashboard/training_participant_save.php">
              <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
              <input type="hidden" name="program_id" value="<?= htmlspecialchars((string) $selectedProgram['id']) ?>">
              <input type="hidden" name="youth_id" value="<?= htmlspecialchars($rec['youth_id']) ?>">
              <input type="hidden" name="status" value="ongoing">
              <input type="hidden" name="redirect_to" value="<?= htmlspecialchars($_SERVER['REQUEST_URI']) ?>">
              <button type="submit" class="rec-enroll-btn" <?= $selectedProgramCanEnroll ? '' : 'disabled title="This program is not currently Active or Upcoming"' ?>>+ Enroll in this program</button>
            </form>
          <?php endif; ?>
        </div>
      <?php endforeach; ?>
    </div>
  <?php endif; ?>
<?php endif; ?>

<!-- ===== 3. STAT CARDS ===== -->
<div class="stat-grid" style="margin-bottom:1.25rem;">
  <div class="stat-card">
    <div class="stat-card-head"><span>Total Youth</span></div>
    <p class="stat-value"><?= number_format((int) $stats['total']) ?></p>
    <p class="stat-foot">All registered</p>
  </div>
  <div class="stat-card">
    <div class="stat-card-head"><span>Out-of-School (OSY)</span><span class="stat-icon gold"><svg width="18" height="18" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"><circle cx="8" cy="6.5" r="3"/><path d="M3 17c0-3 2.2-5 5-5s5 2 5 5"/></svg></span></div>
    <p class="stat-value"><?= number_format((int) $stats['osy']) ?></p>
    <p class="stat-foot"><?= $stats['total'] > 0 ? round($stats['osy'] / $stats['total'] * 100) : 0 ?>% of total</p>
  </div>
  <div class="stat-card">
    <div class="stat-card-head"><span>Employed</span><span class="stat-icon green"><svg width="18" height="18" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"><circle cx="10" cy="10" r="7.5"/><path d="M6.5 10.3l2.3 2.3 4.7-5"/></svg></span></div>
    <p class="stat-value"><?= number_format((int) $stats['employed']) ?></p>
    <p class="stat-foot"><?= $stats['total'] > 0 ? round($stats['employed'] / $stats['total'] * 100) : 0 ?>% of total</p>
  </div>
  <div class="stat-card">
    <div class="stat-card-head"><span>Active Programs</span><span class="stat-icon blue"><svg width="18" height="18" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"><rect x="2.5" y="7" width="15" height="9" rx="1.3"/></svg></span></div>
    <p class="stat-value"><?= number_format((int) $stats['active_programs']) ?></p>
    <p class="stat-foot">Currently running</p>
  </div>
</div>

<!-- ===== 4. SKILLS + PROGRAM RANKING ===== -->
<div class="content-row" style="margin-bottom:1.25rem;">
  <div class="panel">
    <p class="panel-title">Top skills in demand</p>
    <p class="panel-sub">Most common skills across all registered youth</p>
    <?php if (empty($topSkills)): ?>
      <p style="font-size:0.85rem; color:var(--ink-500); margin:0;">No skills data recorded yet.</p>
    <?php else: ?>
      <?php $maxSkillCount = max($topSkills); ?>
      <div class="rec-skill-cloud">
        <?php foreach ($topSkills as $word => $count): ?>
          <?php $skillScale = $maxSkillCount > 0 ? round(0.85 + (($count / $maxSkillCount) * 0.45), 2) : 0.85; ?>
          <span class="rec-skill-chip" style="font-size:<?= $skillScale ?>em;">
            <?= htmlspecialchars(ucfirst($word)) ?>
            <span class="rec-skill-count"><?= (int) $count ?></span>
          </span>
        <?php endforeach; ?>
      </div>
    <?php endif; ?>
  </div>

  <div class="panel">
    <p class="panel-title">Most suitable programs</p>
    <p class="panel-sub"><?= $usingAiRanking ? 'Ranked by qualified youth — AI-verified where you\'ve run an analysis or search, estimated otherwise' : 'Ranked by estimated number of qualified youth, from your database' ?></p>
    <?php if (empty($programRanking)): ?>
      <p style="font-size:0.85rem; color:var(--ink-500); margin:0;">No training programs added yet.</p>
    <?php else: ?>
      <?php $totalYouthCount = count($youthList); ?>
      <ul class="program-list-v2">
        <?php foreach (array_slice($programRanking, 0, 5) as $i => $row): ?>
          <?php $suitablePct = $totalYouthCount > 0 ? min(100, round(($row['qualified_count'] / $totalYouthCount) * 100)) : 0; ?>
          <li class="program-item-v2">
            <span class="program-rank-badge<?= $i === 0 ? ' is-first' : '' ?>">#<?= $i + 1 ?></span>
            <div class="program-item-body">
              <div class="program-item-top">
                <span class="program-name-v2"><?= htmlspecialchars($row['name']) ?></span>
                <span class="pill <?= $row['status'] === 'Active' ? 'blue' : ($row['status'] === 'Completed' ? 'green' : 'gold') ?>"><?= htmlspecialchars($row['status']) ?></span>
              </div>
              <div class="program-progress-track"><div class="program-progress-fill" style="width:<?= $suitablePct ?>%;"></div></div>
              <span class="program-meta-v2">
                <?= (int) $row['qualified_count'] ?> <?= $row['ai_verified'] ? 'AI-verified youth' : 'est. qualified youth' ?>
                &middot; <?= (int) $row['osy_qualified'] ?> OSY
                <?php if ($row['completion_rate'] !== null): ?>
                  &middot; <?= $row['completion_rate'] ?>% completion rate
                <?php endif; ?>
              </span>
            </div>
          </li>
        <?php endforeach; ?>
      </ul>
    <?php endif; ?>
  </div>
</div>

<!-- ===== 5. FULL PROGRAM RANKING TABLE ===== -->
<div class="section-heading"><h2>Livelihood program ranking</h2></div>
<div class="panel yr-table-panel" style="margin-bottom:1.75rem;">
  <?php if (empty($programRanking)): ?>
    <div class="empty-state"><p>No training programs added yet.</p></div>
  <?php else: ?>
    <div class="yr-table-scroll">
      <table class="yr-table">
        <thead>
          <tr><th>#</th><th>Program</th><th>Status</th><th>Qualified youth</th><th>Of which OSY</th><th>Completion rate</th><th>Employed after</th></tr>
        </thead>
        <tbody>
          <?php $totalYouthCount = count($youthList); ?>
          <?php foreach ($programRanking as $i => $row): ?>
            <?php $tablePct = $totalYouthCount > 0 ? min(100, round(($row['qualified_count'] / $totalYouthCount) * 100)) : 0; ?>
            <tr class="<?= $i === 0 ? 'yr-row-top' : '' ?>">
              <td class="yr-id">#<?= $i + 1 ?></td>
              <td><span class="yr-name"><?= htmlspecialchars($row['name']) ?></span></td>
              <td><span class="pill <?= $row['status'] === 'Active' ? 'blue' : ($row['status'] === 'Completed' ? 'green' : 'gold') ?>"><?= htmlspecialchars($row['status']) ?></span></td>
              <td>
                <div class="yr-qualified-cell">
                  <span class="yr-qualified-text"><?= (int) $row['qualified_count'] ?> of <?= (int) $totalYouthCount ?><?php if ($row['ai_verified']): ?> <span class="pill green" style="margin-left:0.3rem; font-size:0.65rem;">AI-verified</span><?php endif; ?></span>
                  <div class="yr-mini-bar-track"><div class="yr-mini-bar-fill" style="width:<?= $tablePct ?>%;"></div></div>
                </div>
              </td>
              <td><?= (int) $row['osy_qualified'] ?></td>
              <td><?= $row['completion_rate'] !== null ? $row['completion_rate'] . '%' : '<span class="yr-dash">—</span>' ?></td>
              <td><?= $row['total_employed_after'] !== null ? (int) $row['total_employed_after'] : '<span class="yr-dash">—</span>' ?></td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
    <?php if ($usingAiRanking): ?>
      <p class="build-note" style="margin:0; border:none; padding:1rem 1.1rem 0;">Rows marked <strong>AI-verified</strong> reflect real, data-checked counts from your latest "Analyze Top 3 Trainings" run or a "Search a Specific Training" lookup. Programs without that badge are still using the fast keyword estimate — run an analysis or search to verify them too.</p>
    <?php else: ?>
      <p class="build-note" style="margin:0; border:none; padding:1rem 1.1rem 0;">"Qualified youth" uses fast keyword + semantic similarity scoring computed instantly from your database — no AI call. Run Analyze Top 3 Trainings or search a specific training above for the AI-verified count.</p>
    <?php endif; ?>
  <?php endif; ?>
</div>

<script>
(function () {
  var analyzeForm = document.getElementById('analyze-form');
  var searchForm = document.getElementById('search-program-form');
  var overlay = document.getElementById('rec-loading-overlay');
  var textEl = document.getElementById('rec-loading-text');
  var iconEl = document.getElementById('rec-loading-icon');
  if (!overlay || (!analyzeForm && !searchForm)) { return; }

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

  [analyzeForm, searchForm].forEach(function (form) {
    if (!form) { return; }
    form.addEventListener('submit', startLoading);
  });
})();

// History panel toggles -- one button each for "Analyze Top 3 Trainings"
// and "Search a Specific Training". Purely a show/hide of the already
// server-rendered list; clicking an entry just follows its normal link
// (?history_analysis=N or ?history_search=N), so no recommendation data
// or logic is touched here, only whether the list is visible.
(function () {
  function setupHistoryToggle(toggleId, panelId) {
    var toggle = document.getElementById(toggleId);
    var panel = document.getElementById(panelId);
    if (!toggle || !panel) { return; }
    toggle.addEventListener('click', function () {
      var isOpen = toggle.getAttribute('aria-expanded') === 'true';
      toggle.setAttribute('aria-expanded', isOpen ? 'false' : 'true');
      panel.hidden = isOpen;
    });
  }
  setupHistoryToggle('analysis-history-toggle', 'analysis-history-panel');
  setupHistoryToggle('analysis-filter-toggle', 'analysis-filter-panel');
  setupHistoryToggle('search-history-toggle', 'search-history-panel');
})();
</script>

<?php dashboard_footer(); ?>
</body>
</html>