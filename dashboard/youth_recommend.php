<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/app.php';
require_once __DIR__ . '/../config/gemini.php';
require_once __DIR__ . '/../includes/session_guard.php';
require_once __DIR__ . '/../includes/supabase_client.php';
require_once __DIR__ . '/dashboard_layout.php';

// Read-only for both roles -- this never writes to youth_records or
// training_programs, it only suggests.
require_role(['focal_person', 'head']);

$accessToken = $_SESSION['user']['access_token'] ?? '';
$mode = ($_GET['mode'] ?? 'youth') === 'program' ? 'program' : 'youth';
$youthId = trim((string) ($_GET['youth_id'] ?? ''));
$programName = trim((string) ($_GET['program'] ?? ''));

/**
 * Calls the Gemini API and returns the raw text response.
 *
 * @return array{ok: bool, text: string, error: ?string}
 */
function gemini_generate(string $prompt): array
{
    if (GEMINI_API_KEY === '' || GEMINI_API_KEY === 'AQ.Ab8RN6KRmW7lmz5EvJOnMiqxRYMbXKSIc4Rj0cGsJ_kACpUO_Q') {
        return ['ok' => false, 'text' => '', 'error' => 'Gemini API key is not set. Edit config/gemini.php with your real key from https://aistudio.google.com/apikey.'];
    }

    $url = 'https://generativelanguage.googleapis.com/v1beta/models/' . GEMINI_MODEL . ':generateContent?key=' . urlencode(GEMINI_API_KEY);

    $body = json_encode([
        'contents' => [['parts' => [['text' => $prompt]]]],
        'generationConfig' => ['responseMimeType' => 'application/json', 'temperature' => 0.1],
    ]);

    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
        CURLOPT_POSTFIELDS => $body,
        CURLOPT_CONNECTTIMEOUT => 8,
        CURLOPT_TIMEOUT => 25,
    ]);
    $response = curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curlError = curl_error($ch);
    curl_close($ch);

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
    $parts = preg_split('/\s+/', trim($name)) ?: [];
    $parts = array_filter($parts);
    if (count($parts) === 0) {
        return '?';
    }
    if (count($parts) === 1) {
        return strtoupper(substr($parts[0], 0, 2));
    }
    return strtoupper(substr($parts[0], 0, 1) . substr(end($parts), 0, 1));
}

$connectionError = null;
$youth = null;
$program = null;
$recommendations = null; // list of ['label' => ..., 'meta' => ..., 'match_percent' => int, 'status' => ..., 'reasons' => [...]]

// Always load both lists -- needed for the picker dropdowns regardless of mode.
$youthListResult = supabase_select(
    $accessToken, 'youth_records',
    'select=id,full_name,barangay,age,sex,category,employment_status,skills,interests&order=full_name.asc&limit=200'
);
$youthList = $youthListResult['rows'];
if (!$youthListResult['ok']) {
    $connectionError = $youthListResult['error'];
}

$programsListResult = supabase_select(
    $accessToken, 'training_programs',
    'select=name,status,slots,start_date&order=name.asc'
);
$programsList = $programsListResult['rows'];
if (!$programsListResult['ok'] && $connectionError === null) {
    $connectionError = $programsListResult['error'];
}

if ($mode === 'youth' && $youthId !== '') {
    // ---- "Programs for Youth": one youth, ranked list of best-fit programs ----
    foreach ($youthList as $y) {
        if ($y['id'] === $youthId) {
            $youth = $y;
            break;
        }
    }

    if ($youth === null) {
        $connectionError = 'That youth record could not be found.';
    } elseif (empty($programsList)) {
        $connectionError = 'No training programs exist yet to recommend from.';
    } else {
        $programNames = array_map(static fn(array $p): string => (string) $p['name'], $programsList);

        $prompt = "You are helping a Philippine municipal social welfare office (MSWDO) match a youth "
            . "to a livelihood/skills training program.\n\n"
            . "Youth profile:\n"
            . '- Age: ' . (int) $youth['age'] . "\n"
            . '- Sex: ' . (string) ($youth['sex'] ?? 'not specified') . "\n"
            . '- Classification: ' . (string) ($youth['category'] ?? 'not specified') . ' (ISY = in-school youth, OSY = out-of-school youth)' . "\n"
            . '- Employment status: ' . (string) ($youth['employment_status'] ?? 'not specified') . "\n"
            . '- Skills (verbatim): ' . ((string) ($youth['skills'] ?? '') !== '' ? $youth['skills'] : 'none listed') . "\n"
            . '- Interests (verbatim): ' . ((string) ($youth['interests'] ?? '') !== '' ? $youth['interests'] : 'none listed') . "\n\n"
            . "Available training programs:\n- " . implode("\n- ", $programNames) . "\n\n"
            . "Return a JSON array of the best-fit programs, ranked best first, maximum 3 entries. "
            . "Each entry must be an object with exactly these keys:\n"
            . "\"program\" (copied exactly from the list above, no changes),\n"
            . "\"match_percent\" (integer 0-100),\n"
            . "\"matched_skills\" (array of short substrings COPIED VERBATIM from the youth's Skills field above -- "
            . "only ones actually relevant to this program; empty array if none apply or none were listed),\n"
            . "\"matched_interests\" (array of short substrings COPIED VERBATIM from the youth's Interests field above -- "
            . "only ones actually relevant; empty array if none apply or none were listed),\n"
            . "\"category_relevant\" (true only if the youth's ISY/OSY classification is a meaningful reason this program fits),\n"
            . "\"employment_relevant\" (true only if the youth's employment status is a meaningful reason this program fits).\n"
            . "CRITICAL: matched_skills and matched_interests must be exact substrings that literally appear in the "
            . "Skills/Interests text above -- do not paraphrase, do not invent, do not infer a skill that wasn't listed. "
            . "If the youth has no listed skills or interests relevant to a program, those arrays must be empty -- "
            . "still give a match_percent based on age/classification/employment fit alone. "
            . "If nothing in the list is a reasonable fit, return an empty array []. "
            . "Respond with ONLY the JSON array -- no other text, no markdown formatting.";

        $result = gemini_generate($prompt);

        if (!$result['ok']) {
            $connectionError = $result['error'];
        } else {
            $parsed = json_decode($result['text'], true);
            if (!is_array($parsed)) {
                $connectionError = 'Gemini\'s response could not be understood. Try again.';
            } else {
                $programByName = [];
                foreach ($programsList as $p) {
                    $programByName[$p['name']] = $p;
                }

                $skillsText = (string) ($youth['skills'] ?? '');
                $interestsText = (string) ($youth['interests'] ?? '');

                $recommendations = [];
                foreach ($parsed as $entry) {
                    if (!is_array($entry) || !isset($entry['program']) || !in_array($entry['program'], $programNames, true)) {
                        continue; // skip anything the model invented that isn't a real program
                    }
                    $p = $programByName[$entry['program']];
                    $meta = 'Training program';
                    if (!empty($p['start_date'])) {
                        $ts = strtotime((string) $p['start_date']);
                        if ($ts !== false) {
                            $meta .= ' · ' . (($ts > time()) ? 'starts ' : 'started ') . date('M j, Y', $ts);
                        }
                    }

                    // Build reasons ONLY from claims verified against the real
                    // stored data -- anything Gemini claimed that doesn't
                    // actually appear in this youth's record is dropped here,
                    // never shown to the person as if it were fact.
                    $reasons = [];
                    foreach ((array) ($entry['matched_skills'] ?? []) as $claim) {
                        $claim = trim((string) $claim);
                        if ($claim !== '' && $skillsText !== '' && stripos($skillsText, $claim) !== false) {
                            $reasons[] = 'Has listed skill: ' . $claim;
                        }
                    }
                    foreach ((array) ($entry['matched_interests'] ?? []) as $claim) {
                        $claim = trim((string) $claim);
                        if ($claim !== '' && $interestsText !== '' && stripos($interestsText, $claim) !== false) {
                            $reasons[] = 'Matches stated interest: ' . $claim;
                        }
                    }
                    if (!empty($entry['category_relevant'])) {
                        $reasons[] = 'Classification (' . $youth['category'] . ') fits this program';
                    }
                    if (!empty($entry['employment_relevant'])) {
                        $reasons[] = 'Employment status (' . $youth['employment_status'] . ') fits this program';
                    }

                    $recommendations[] = [
                        'label' => $entry['program'],
                        'meta' => $meta,
                        'match_percent' => max(0, min(100, (int) ($entry['match_percent'] ?? 0))),
                        'status' => $p['status'] ?? 'Upcoming',
                        'reasons' => $reasons,
                    ];
                }
                // Gemini is asked to rank already, but sort defensively by match_percent too.
                usort($recommendations, static fn($a, $b) => $b['match_percent'] <=> $a['match_percent']);
            }
        }
    }
} elseif ($mode === 'program' && $programName !== '') {
    // ---- "Participants for Program": one program, ranked list of best-fit youth ----
    foreach ($programsList as $p) {
        if ($p['name'] === $programName) {
            $program = $p;
            break;
        }
    }

    if ($program === null) {
        $connectionError = 'That training program could not be found.';
    } elseif (empty($youthList)) {
        $connectionError = 'No youth records exist yet to match against.';
    } else {
        $youthById = [];
        $youthLines = [];
        foreach ($youthList as $y) {
            $youthById[$y['id']] = $y;
            $youthLines[] = sprintf(
                '- id: %s | %s | age %d | %s | %s | %s | employment: %s | skills: %s | interests: %s',
                $y['id'],
                $y['full_name'],
                (int) $y['age'],
                $y['sex'] ?? '',
                $y['category'] ?? '',
                $y['barangay'] ?? '',
                $y['employment_status'] ?? '',
                ($y['skills'] ?? '') !== '' ? $y['skills'] : 'none',
                ($y['interests'] ?? '') !== '' ? $y['interests'] : 'none'
            );
        }

        $prompt = "You are helping a Philippine municipal social welfare office (MSWDO) find the best "
            . "candidate youth for a livelihood/skills training program.\n\n"
            . 'Training program: ' . $program['name'] . ' (status: ' . ($program['status'] ?? 'Upcoming') . ")\n\n"
            . "Candidate youth (id | name | age | sex | classification | barangay | employment | skills (verbatim) | interests (verbatim)):\n"
            . implode("\n", $youthLines) . "\n\n"
            . "Return a JSON array of the best-fit candidates, ranked best first, maximum 5 entries. "
            . "Each entry must be an object with exactly these keys:\n"
            . "\"youth_id\" (copied exactly from the id field above, no changes),\n"
            . "\"match_percent\" (integer 0-100),\n"
            . "\"matched_skills\" (array of short substrings COPIED VERBATIM from that youth's skills field above -- "
            . "only ones actually relevant to this program; empty array if none apply or none were listed),\n"
            . "\"matched_interests\" (array of short substrings COPIED VERBATIM from that youth's interests field above -- "
            . "only ones actually relevant; empty array if none apply or none were listed),\n"
            . "\"category_relevant\" (true only if the youth's ISY/OSY classification is a meaningful reason they fit),\n"
            . "\"employment_relevant\" (true only if the youth's employment status is a meaningful reason they fit).\n"
            . "CRITICAL: matched_skills and matched_interests must be exact substrings that literally appear in that "
            . "youth's skills/interests text above -- do not paraphrase, do not invent, do not infer a skill that "
            . "wasn't listed. If a candidate has no listed skills or interests relevant to this program, those arrays "
            . "must be empty -- still give a match_percent based on age/classification/employment fit alone. "
            . "If no one is a reasonable fit, return an empty array []. "
            . "Respond with ONLY the JSON array -- no other text, no markdown formatting.";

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
                    if (!is_array($entry) || !isset($entry['youth_id']) || !isset($youthById[$entry['youth_id']])) {
                        continue; // skip anything that doesn't map to a real youth record
                    }
                    $y = $youthById[$entry['youth_id']];
                    $skillsText = (string) ($y['skills'] ?? '');
                    $interestsText = (string) ($y['interests'] ?? '');

                    // Same verify-before-display rule as the youth-mode branch:
                    // only claims that literally appear in this youth's own
                    // stored data get shown as reasons.
                    $reasons = [];
                    foreach ((array) ($entry['matched_skills'] ?? []) as $claim) {
                        $claim = trim((string) $claim);
                        if ($claim !== '' && $skillsText !== '' && stripos($skillsText, $claim) !== false) {
                            $reasons[] = 'Has listed skill: ' . $claim;
                        }
                    }
                    foreach ((array) ($entry['matched_interests'] ?? []) as $claim) {
                        $claim = trim((string) $claim);
                        if ($claim !== '' && $interestsText !== '' && stripos($interestsText, $claim) !== false) {
                            $reasons[] = 'Matches stated interest: ' . $claim;
                        }
                    }
                    if (!empty($entry['category_relevant'])) {
                        $reasons[] = 'Classification (' . $y['category'] . ') fits this program';
                    }
                    if (!empty($entry['employment_relevant'])) {
                        $reasons[] = 'Employment status (' . $y['employment_status'] . ') fits this program';
                    }

                    $recommendations[] = [
                        'label' => $y['full_name'],
                        'meta' => (int) $y['age'] . ' yrs · ' . ($y['sex'] ?? '—') . ' · ' . ($y['category'] ?? '—') . ' · ' . ($y['employment_status'] ?? '—'),
                        'match_percent' => max(0, min(100, (int) ($entry['match_percent'] ?? 0))),
                        'status' => null,
                        'reasons' => $reasons,
                        'initials' => initials($y['full_name']),
                    ];
                }
                usort($recommendations, static fn($a, $b) => $b['match_percent'] <=> $a['match_percent']);
            }
        }
    }
}

$activeNav = 'recommend';
$subtitle = $mode === 'youth'
    ? ($youth ? 'Suggested programs for ' . $youth['full_name'] : 'Find the best training opportunities for an individual')
    : ($program ? 'Suggested candidates for ' . $program['name'] : 'Find the best youth candidates for a training program');
dashboard_header('recommend', 'Recommendations', $subtitle, ['/dashboard/youth_recommend.css']);
?>

<?php if ($connectionError): ?>
  <div class="panel" style="border-color:#f3c6c6; background:#fbe9eb; margin-bottom:1.5rem;">
    <p style="margin:0; font-size:0.85rem; color:#a90f21;"><strong>Couldn't generate a recommendation.</strong> <?= htmlspecialchars($connectionError) ?></p>
  </div>
<?php endif; ?>

<div class="rec-mode-tabs">
  <a class="rec-mode-tab <?= $mode === 'youth' ? 'is-active' : '' ?>" href="<?= htmlspecialchars(BASE_URL) ?>/dashboard/youth_recommend.php?mode=youth">
    <strong>Programs for Youth</strong>
    <span>Find the best training opportunities for an individual.</span>
  </a>
  <a class="rec-mode-tab <?= $mode === 'program' ? 'is-active' : '' ?>" href="<?= htmlspecialchars(BASE_URL) ?>/dashboard/youth_recommend.php?mode=program">
    <strong>Participants for Program</strong>
    <span>Find the best youth candidates for a training program.</span>
  </a>
</div>

<?php if ($mode === 'youth'): ?>

  <div class="panel">
    <p class="panel-title">Select Youth Profile</p>
    <form method="get" class="rec-picker-form">
      <input type="hidden" name="mode" value="youth">
      <select name="youth_id" onchange="this.form.submit()">
        <option value="">Choose a youth…</option>
        <?php foreach ($youthList as $y): ?>
          <option value="<?= htmlspecialchars($y['id']) ?>" <?= $youthId === $y['id'] ? 'selected' : '' ?>><?= htmlspecialchars($y['full_name']) ?> — <?= htmlspecialchars($y['barangay'] ?? 'no barangay') ?></option>
        <?php endforeach; ?>
      </select>
      <noscript><button type="submit" class="yr-btn yr-btn-primary">Load</button></noscript>
    </form>
  </div>

  <?php if ($youth): ?>
    <div class="rec-profile-card">
      <span class="avatar rec-profile-avatar"><?= htmlspecialchars(initials($youth['full_name'])) ?></span>
      <div class="rec-profile-info">
        <strong><?= htmlspecialchars($youth['full_name']) ?></strong>
        <div class="rec-profile-tags">
          <span class="tag-chip"><?= htmlspecialchars($youth['category'] ?? '—') ?></span>
          <span class="tag-chip"><?= htmlspecialchars($youth['employment_status'] ?? '—') ?></span>
          <span class="tag-chip"><?= htmlspecialchars($youth['sex'] ?? '—') ?></span>
          <span class="tag-chip">Age <?= (int) $youth['age'] ?></span>
        </div>
      </div>
    </div>
  <?php endif; ?>

<?php else: ?>

  <div class="panel">
    <p class="panel-title">Select Training Program</p>
    <form method="get" class="rec-picker-form">
      <input type="hidden" name="mode" value="program">
      <select name="program" onchange="this.form.submit()">
        <option value="">Choose a program…</option>
        <?php foreach ($programsList as $p): ?>
          <option value="<?= htmlspecialchars($p['name']) ?>" <?= $programName === $p['name'] ? 'selected' : '' ?>><?= htmlspecialchars($p['name']) ?> (<?= htmlspecialchars($p['status']) ?>)</option>
        <?php endforeach; ?>
      </select>
      <noscript><button type="submit" class="yr-btn yr-btn-primary">Load</button></noscript>
    </form>
  </div>

  <?php if ($program): ?>
    <div class="rec-profile-card">
      <span class="avatar rec-profile-avatar">
        <svg width="18" height="18" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"><rect x="2.5" y="7" width="15" height="9" rx="1.3"/><path d="M7 7V5.5c0-.9.7-1.5 1.5-1.5h3c.8 0 1.5.6 1.5 1.5V7"/></svg>
      </span>
      <div class="rec-profile-info">
        <strong><?= htmlspecialchars($program['name']) ?></strong>
        <div class="rec-profile-tags">
          <span class="tag-chip"><?= htmlspecialchars($program['status']) ?></span>
          <span class="tag-chip"><?= (int) $program['slots'] ?> slots</span>
          <?php if (!empty($program['start_date'])): ?>
            <span class="tag-chip"><?= htmlspecialchars(date('M j, Y', (int) strtotime((string) $program['start_date']))) ?></span>
          <?php endif; ?>
        </div>
      </div>
    </div>
  <?php endif; ?>

<?php endif; ?>

<?php if ($recommendations !== null): ?>
  <div class="section-heading"><h2>Ranked matches</h2></div>
  <?php if (empty($recommendations)): ?>
    <div class="panel">
      <div class="empty-state">
        <svg width="28" height="28" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"><circle cx="10" cy="10" r="7.5"/><path d="M7 10h6"/></svg>
        <p>No strong match found.</p>
      </div>
    </div>
  <?php else: ?>
    <?php foreach ($recommendations as $i => $rec): ?>
      <div class="rec-result-card">
        <div class="rec-result-head">
          <span class="rec-rank">#<?= $i + 1 ?></span>
          <?php if (isset($rec['initials'])): ?>
            <span class="avatar"><?= htmlspecialchars($rec['initials']) ?></span>
          <?php endif; ?>
          <div class="rec-result-title">
            <strong><?= htmlspecialchars($rec['label']) ?></strong>
            <span><?= htmlspecialchars($rec['meta']) ?></span>
          </div>
          <div class="rec-result-score">
            <span class="rec-match-percent"><?= (int) $rec['match_percent'] ?>%</span>
            <?php if ($rec['status']): ?>
              <span class="pill <?= $rec['status'] === 'Active' ? 'blue' : ($rec['status'] === 'Completed' ? 'green' : 'gold') ?>"><?= htmlspecialchars($rec['status']) ?></span>
            <?php endif; ?>
          </div>
        </div>
        <?php if (!empty($rec['reasons'])): ?>
          <ul class="rec-reasons">
            <?php foreach ($rec['reasons'] as $reason): ?>
              <li>
                <svg width="14" height="14" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M4 10.5l3.5 3.5L16 6"/></svg>
                <span><?= htmlspecialchars($reason) ?></span>
              </li>
            <?php endforeach; ?>
          </ul>
        <?php endif; ?>
      </div>
    <?php endforeach; ?>
    <p class="build-note">AI-generated suggestions based on skills, interests, classification, and employment status — review before acting on them; they're a starting point for staff judgment, not a final decision.</p>
  <?php endif; ?>
<?php endif; ?>

<?php dashboard_footer(); ?>
</body>
</html>