<?php
declare(strict_types=1);

/**
 * Application-wide settings.
 *
 * BASE_URL: leave as '' if the app lives at the domain root
 * (e.g. https://libona-cyims.gov.ph/login.php). If it lives in a
 * subfolder instead (e.g. https://example.com/cyims/login.php),
 * set it to '/cyims'.
 */
define('BASE_URL', 'https://libona-youth-livelihood-programs.great-site.net/landing.php');

/**
 * How long a signed-in session may sit idle before the user is
 * required to sign in again. MSWDO office computers are often shared,
 * so this is intentionally short.
 */
define('SESSION_IDLE_LIMIT', 3 * 60 * 60); // 3 hours

/**
 * How many failed sign-in attempts (within one browser session) are
 * allowed before a temporary cool-down is applied.
 */
define('MAX_LOGIN_ATTEMPTS', 5);
define('LOGIN_LOCKOUT_SECONDS', 5 * 60); // 5 minutes