<?php
declare(strict_types=1);

// Requires config/gemini.php to already be loaded (for GEMINI_API_KEY,
// GEMINI_MODEL) -- same pattern as includes/supabase_client.php relying
// on config/app.php already being loaded.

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
            // Bounds generation length so a slow/rambling response isn't
            // what pushes a call past the timeout. Callers asking for very
            // long structured output may need to raise this.
            'maxOutputTokens' => 6144,
        ],
    ]);

    // One retry on network-level failure (timeout, DNS blip, etc.) -- the
    // free tier occasionally stalls on the first request; retrying once with
    // a fresh connection resolves most of those without the caller needing
    // to re-trigger the whole flow themselves.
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