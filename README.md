# CYIMS Login Module

A ready-to-wire login system for the **Centralized Youth Information
Management System (MSWDO, LGU Libona)** — PHP 8 + Supabase, with
role-based access for the two roles in your manuscript: **Focal Person**
and **MSWDO Head**.

Open `preview.html` directly in a browser (no server needed) to see the
design first. Everything else needs PHP to actually run.

## What's in here

```
login.php              The sign-in page (what users see)
login_process.php      Handles the POST: talks to Supabase, sets the session
logout.php              Signs out locally and revokes the Supabase session
index.php                Redirects "/" to the login page
preview.html            Static copy of the page, for viewing without a server

config/
  app.php               BASE_URL, session-idle limit, lockout settings
  supabase.php          Your Supabase project URL + anon key
  .htaccess              Blocks direct browser access to this folder

includes/
  supabase_client.php   Small cURL wrapper: sign in, get profile, sign out
  session_guard.php     require_role([...]) — drop into any page that needs auth
  .htaccess              Blocks direct browser access to this folder

dashboard/
  focal.php              Placeholder home page for the Focal Person role
  head.php                Placeholder home page for the MSWDO Head role

assets/css/auth.css      All styling for the login page
assets/js/auth.js        Password show/hide + submit-button loading state

sql/profiles_setup.sql  Run this in Supabase to create the roles table
```

## 1. Set up Supabase

1. Create a project at supabase.com (or use your existing one).
2. **SQL Editor** → paste and run `sql/profiles_setup.sql`. This creates
   a `profiles` table that stores each user's `role`
   (`focal_person` / `mswdo_head`) and `status` (`active` / `inactive`),
   with Row Level Security so a user can only ever read their own row.
3. **Authentication → Users → Add user** — create your first two staff
   accounts (email + a temporary password you share with them directly,
   not by email). There's no public sign-up screen by design, matching
   your manuscript's scope: only the MSWDO Head provisions accounts.
4. Copy each new user's UUID and insert their `profiles` row — the SQL
   file has ready-to-edit `insert` statements at the bottom, pre-filled
   with Karla Jane J. Capuyan as an example Focal Person from your
   Appendix G form.

## 2. Point the app at your project

Edit `config/supabase.php` (or better, set these as real environment
variables on your server so no secret sits in a file):

```php
define('SUPABASE_URL', 'https://your-project-ref.supabase.co');
define('SUPABASE_ANON_KEY', 'your-anon-public-key');
```

Both values are on your Supabase dashboard under **Project Settings → API**.
Only the *anon* key is used — never put the `service_role` key here.

If you're deploying inside a subfolder (e.g. `http://localhost/cyims/`),
set `BASE_URL` in `config/app.php` to `/cyims`.

## 3. Run it locally

```bash
php -S localhost:8000
```

Visit `http://localhost:8000/login.php`. (Requires the `php-curl`
extension — it ships enabled on almost every host, but if you see a
"curl extension is not enabled" message, run `sudo apt install php-curl`
and restart your server, or enable it in `php.ini`.)

## How the pieces fit together

- **login.php** renders the form and a CSRF token, and shows any flash
  message left by a failed attempt.
- **login_process.php** validates the CSRF token, applies a short
  session-scoped lockout after 5 failed tries, calls Supabase Auth to
  verify the password, then reads the user's `role` from `profiles`
  (this second read is what makes the whole thing *role-based* — the
  password alone only proves identity, not which dashboard someone
  belongs in). It regenerates the session ID and redirects to
  `dashboard/focal.php` or `dashboard/head.php` accordingly.
- **includes/session_guard.php** is what every *other* page in your
  system should include. Drop this at the top of any protected page:

  ```php
  require_once __DIR__ . '/../includes/session_guard.php';
  require_role(['focal_person']);              // or ['mswdo_head'], or both
  ```

  It checks the user is signed in, enforces a 30-minute idle timeout,
  and blocks the page if their role isn't in the allowed list.

- **The Supabase access token is kept in the PHP session** (`$_SESSION['user']['access_token']`).
  When you build the real Youth Records, Program Management, and Report
  Generation modules, call Supabase's REST API using that token instead
  of the anon key alone. That keeps Row Level Security enforced at the
  *database* layer for every module, not just at the login screen — so
  a bug in one page's PHP can't accidentally expose another role's data.

## Security notes worth mentioning in your defense

- Passwords never touch your PHP code directly — Supabase Auth handles
  hashing and storage. `login_process.php` only ever forwards them over
  HTTPS to Supabase's password-grant endpoint.
- CSRF token, `httponly` + `SameSite=Strict` session cookie, and
  `session_regenerate_id()` on login guard against the common session
  attacks a panel may ask about.
- Failed logins get a single generic "Invalid email or password"
  message — the app never confirms whether an email exists, which
  supports the Data Privacy Act compliance point in your Chapter 1.
- The session-based lockout (5 tries / 5-minute cool-down) is a
  reasonable classroom-scope defense. If you want to note a production
  upgrade path: move the attempt counter into the database (e.g.
  `failed_attempts` + `locked_until` columns on `profiles`) so it isn't
  reset just by clearing cookies.
- `config/` and `includes/` each carry a `.htaccess` denying direct
  requests, in case they ever end up inside a public web root. That's
  Apache-only — on Nginx, add a `location` block denying `/config/` and
  `/includes/`, and on the PHP built-in dev server it has no effect
  (fine for local testing, not for production).

## What's intentionally left as a placeholder

`dashboard/focal.php` and `dashboard/head.php` only prove the login and
role guard work end to end — swap their contents for the real Youth
Records, Recommendation, Program Management, and Report Generation
screens from your Chapter 3 design as you build them, using
`require_role([...])` the same way at the top of each new file.
