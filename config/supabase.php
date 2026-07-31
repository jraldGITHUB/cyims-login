<?php
declare(strict_types=1);

/**
 * Supabase connection settings.
 *
 * Get these from your Supabase project: Project Settings -> API.
 *   SUPABASE_URL       -> "Project URL"
 *   SUPABASE_ANON_KEY  -> "anon" "public" key
 *
 * Only the anon key is used here, on purpose. Row Level Security (see
 * sql/profiles_setup.sql) is what actually restricts each signed-in
 * user to their own profile row -- the anon key alone grants nothing.
 * NEVER put the service_role key in a file the web server can read
 * from a browser-facing request.
 *
 * Recommended: set these as real environment variables on the server
 * (Apache SetEnv / Nginx fastcgi_param / your host's dashboard) so
 * this file never needs to hold a real secret. The getenv() fallback
 * below keeps local development simple.
 */

define('SUPABASE_URL', getenv('SUPABASE_URL') ?: 'https://YOUR-PROJECT-REF.supabase.co');
define('SUPABASE_ANON_KEY', getenv('SUPABASE_ANON_KEY') ?: 'YOUR-SUPABASE-ANON-PUBLIC-KEY');
