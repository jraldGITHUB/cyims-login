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

