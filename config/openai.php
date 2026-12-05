<?php
declare(strict_types=1);

/**
 * FALLBACK AI for dashboard/youth_recommend.php -- used ONLY when Gemini fails.
 * Llama via Groq (free tier, OpenAI-compatible API).
 * Free key: https://console.groq.com/keys
 *
 * (The constant names say OPENAI because Groq uses the same API format.)
 * IMPORTANT: skill text sent here leaves this server (Groq, US) -- note it under the Data Privacy Act.
 */

define('OPENAI_API_KEY', getenv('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') ?: '');   // your gsk_... Groq key, via environment variable
define('OPENAI_MODEL', 'llama-3.3-70b-versatile');
define('OPENAI_BASE_URL', 'https://api.groq.com/openai/v1');
