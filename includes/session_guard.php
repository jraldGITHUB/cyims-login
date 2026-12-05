<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/app.php';
require_once __DIR__ . '/supabase_client.php';

/**
 * Include this at the very top of any page that requires a signed-in
 * MSWDO user, then call require_role() with the roles allowed on that
 * specific page. Example (top of dashboard/focal.php):
 *
 *   require_once __DIR__ . '/../includes/session_guard.php';
 *   require_role(['focal_person']);
 *
 * A page both roles may see would instead call:
 *   require_role(['focal_person', 'head']);
 */

// Fallback only: normally SESSION_IDLE_LIMIT is set in config/app.php.
if (!defined('SESSION_IDLE_LIMIT')) {
    define('SESSION_IDLE_LIMIT', 3 * 60 * 60); // 3 hours
}

if (session_status() === PHP_SESSION_NONE) {
    // Keep the session alive on the server and in the cookie for as long
    // as the idle limit. Must be set BEFORE session_start().
    ini_set('session.gc_maxlifetime', (string) (SESSION_IDLE_LIMIT + 3600));
    session_set_cookie_params([
        'lifetime' => SESSION_IDLE_LIMIT,
        'path'     => '/',
        'secure'   => !empty($_SERVER['HTTPS']),
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_start();
}

/**
 * @param array<string> $allowedRoles Roles permitted on the calling page,
 *                                     e.g. ['focal_person'] or ['head']
 */
function require_role(array $allowedRoles): void
{
    if (empty($_SESSION['user'])) {
        redirect_to_login('Please sign in to continue.');
    }

    $lastActive = $_SESSION['last_active'] ?? 0;
    if (time() - (int) $lastActive > SESSION_IDLE_LIMIT) {
        session_unset();
        session_destroy();
        redirect_to_login('Your session timed out. Please sign in again.');
    }

    // Keep the Supabase access token fresh: swap the refresh token for a new
    // access token shortly before the old one expires, so active people are
    // never signed out by the 1-hour token expiry.
    $exp = jwt_expiry((string) ($_SESSION['user']['access_token'] ?? ''));
    if ($exp > 0 && $exp - time() < 300) {
        $refreshToken = (string) ($_SESSION['user']['refresh_token'] ?? '');
        $new = $refreshToken !== '' ? supabase_refresh_session($refreshToken) : ['ok' => false];
        if ($new['ok']) {
            $_SESSION['user']['access_token'] = $new['access_token'];
            $_SESSION['user']['refresh_token'] = $new['refresh_token'];
        } elseif ($exp <= time()) {
            // Token already expired and could not be renewed.
            session_unset();
            session_destroy();
            redirect_to_login('Your session expired. Please sign in again.');
        }
        // If it failed but the token is still valid for a few minutes, carry
        // on and try again on the next page view.
    }

    if (!in_array($_SESSION['user']['role'] ?? '', $allowedRoles, true)) {
        render_access_denied();
    }

    // Sliding expiration: every legitimate page view resets the idle clock.
    $_SESSION['last_active'] = time();
}

/** Reads the "exp" (expiry, Unix time) from a JWT. Returns 0 if it can't be read. */
function jwt_expiry(string $jwt): int
{
    $parts = explode('.', $jwt);
    if (count($parts) !== 3) {
        return 0;
    }
    $payload = json_decode((string) base64_decode(strtr($parts[1], '-_', '+/')), true);
    return is_array($payload) ? (int) ($payload['exp'] ?? 0) : 0;
}

function redirect_to_login(string $message): void
{
    if (session_status() === PHP_SESSION_NONE) {
        session_start();
    }
    $_SESSION['flash_error'] = $message;
    header('Location: ' . BASE_URL . '/login.php');
    exit;
}

/**
 * Shows an animated "access denied" page (HTTP 403) with a button back to
 * the login page, then stops the request.
 */
function render_access_denied(): void
{
    // Discard anything already printed so the page is clean.
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    http_response_code(403);
    header('Content-Type: text/html; charset=UTF-8');
    $landingUrl = htmlspecialchars(BASE_URL . '/landing.php', ENT_QUOTES, 'UTF-8');
    ?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title>Access denied · CYIMS</title>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Fraunces:opsz,wght@9..144,560&family=Public+Sans:wght@400;600;700&display=swap" rel="stylesheet">
<style>
  :root { --blue:#0038a8; --blue-dark:#0b2a63; --gold:#fcd116; --red:#ce1126; --ink:#1f2937; --muted:#5b6472; }
  * { box-sizing: border-box; }
  html, body { height: 100%; margin: 0; }
  body {
    font-family: "Public Sans", system-ui, sans-serif;
    color: var(--ink);
    background: linear-gradient(160deg, #eef3ff 0%, #ffffff 55%, #fff9e0 100%);
    display: flex; align-items: center; justify-content: center;
    padding: 1.5rem; overflow: hidden;
  }

  /* Soft floating background circles */
  .bg-dot { position: fixed; border-radius: 50%; opacity: .35; animation: drift 9s ease-in-out infinite; z-index: 0; }
  .bg-dot.d1 { width: 180px; height: 180px; background: var(--blue); top: -50px; left: -40px; }
  .bg-dot.d2 { width: 120px; height: 120px; background: var(--gold); bottom: 8%; right: 6%; animation-delay: -3s; }
  .bg-dot.d3 { width: 80px; height: 80px; background: var(--red); top: 18%; right: 14%; animation-delay: -6s; opacity: .22; }
  @keyframes drift { 0%,100% { transform: translateY(0) } 50% { transform: translateY(-22px) } }

  .card {
    position: relative; z-index: 1; text-align: center; max-width: 460px; width: 100%;
    background: #fff; border-radius: 20px; padding: 2.4rem 2rem 2.2rem;
    box-shadow: 0 20px 50px rgba(11, 42, 99, .14);
    animation: pop .6s cubic-bezier(.2,.9,.3,1.2) both;
  }
  @keyframes pop { from { opacity: 0; transform: translateY(24px) scale(.94) } to { opacity: 1; transform: none } }

  /* 4 [lock] 3 */
  .code { display: flex; align-items: center; justify-content: center; gap: .35rem; margin-bottom: 1rem; }
  .digit {
    font-family: "Fraunces", Georgia, serif; font-weight: 560; font-size: 5.5rem; line-height: 1;
    color: var(--blue); display: inline-block; animation: bounce 2.2s ease-in-out infinite;
  }
  .digit.last { animation-delay: .3s; }
  @keyframes bounce { 0%,100% { transform: translateY(0) } 50% { transform: translateY(-14px) } }

  .lock { width: 84px; height: 96px; position: relative; animation: bounce 2.2s ease-in-out .15s infinite; }
  .lock svg { width: 100%; height: 100%; overflow: visible; }
  .shackle { transform-origin: 18px 36px; animation: rattle 3.2s ease-in-out infinite; }
  @keyframes rattle {
    0%, 60%, 100% { transform: rotate(0) }
    66% { transform: rotate(-9deg) } 72% { transform: rotate(8deg) }
    78% { transform: rotate(-6deg) } 84% { transform: rotate(4deg) } 90% { transform: rotate(0) }
  }

  h1 { font-family: "Fraunces", Georgia, serif; font-weight: 560; font-size: 1.7rem; margin: 0 0 .5rem; color: var(--blue-dark); }
  p { margin: 0 0 1.6rem; font-size: .95rem; line-height: 1.55; color: var(--muted); }

  .btn {
    display: inline-flex; align-items: center; gap: .5rem; text-decoration: none;
    background: var(--blue); color: #fff; font-weight: 700; font-size: .95rem;
    padding: .85rem 1.6rem; border-radius: 999px;
    box-shadow: 0 8px 20px rgba(0, 56, 168, .3);
    transition: transform .15s ease, box-shadow .15s ease, background .15s ease;
  }
  .btn:hover { background: #002f8c; transform: translateY(-2px); box-shadow: 0 12px 26px rgba(0, 56, 168, .38); }
  .btn:active { transform: translateY(0); }
  .btn:focus-visible { outline: 3px solid var(--gold); outline-offset: 3px; }
  .btn svg { transition: transform .15s ease; }
  .btn:hover svg { transform: translateX(3px); }

  @media (max-width: 420px) { .digit { font-size: 4rem } .lock { width: 64px; height: 74px } }
  @media (prefers-reduced-motion: reduce) { *, *::before, *::after { animation: none !important; transition: none !important; } }
</style>
</head>
<body>
  <span class="bg-dot d1"></span><span class="bg-dot d2"></span><span class="bg-dot d3"></span>

  <main class="card" role="alert">
    <div class="code" aria-hidden="true">
      <span class="digit">4</span>
      <span class="lock">
        <svg viewBox="0 0 60 70" fill="none">
          <g class="shackle">
            <path d="M18 36V22a12 12 0 0 1 24 0v14" stroke="#0b2a63" stroke-width="6" stroke-linecap="round"/>
          </g>
          <rect x="6" y="34" width="48" height="32" rx="7" fill="#fcd116" stroke="#0b2a63" stroke-width="3"/>
          <circle cx="30" cy="48" r="4.5" fill="#0b2a63"/>
          <rect x="28" y="50" width="4" height="9" rx="2" fill="#0b2a63"/>
        </svg>
      </span>
      <span class="digit last">3</span>
    </div>

    <h1>Access denied</h1>
    <p>You do not have access to this page. Please sign in with an account that has permission, or go back to the landing page.</p>

    <a class="btn" href="<?= $landingUrl ?>">
      Go to landing page
      <svg width="16" height="16" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M4 10h12M11 5l5 5-5 5"/></svg>
    </a>
  </main>
</body>
</html>
<?php
    exit;
}