<?php
declare(strict_types=1);

/**
 * Google Gemini API key -- powers dashboard/youth_recommend.php
 * (AI-assisted training program matching).
 *
 * Get a free key at https://aistudio.google.com/apikey -- no credit
 * card required. Free tier has real limits (requests per minute/day),
 * but for occasional single-youth lookups by office staff, the daily
 * cap is far more than you'll realistically hit.
 *
 * IMPORTANT: prompts sent on the free tier may be used by Google to
 * improve their models. This sends youth skills/interests/category --
 * not full identifying records -- but it's still data leaving this
 * server, worth being aware of under the Data Privacy Act.
 */

define('GEMINI_API_KEY', getenv('GEMINI_API_KEY') ?: 'AQ.Ab8RN6JzN8117xpBvlARC9PBSvWAB01-t0wJzbI3Qg3CW5v6rg');
define('GEMINI_MODEL', 'gemini-3.5-flash-lite');