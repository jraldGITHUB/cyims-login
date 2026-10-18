<?php
declare(strict_types=1);

/**
 * Supabase connection settings.
 *
 * Get these from your Supabase project: Project Settings -> API.
 *   SUPABASE_URL       -> "Project URL"
 *   SUPABASE_ANON_KEY  -> "anon" "public" key (shown as "Publishable key" on newer projects)
 *
 * Only the anon/publishable key is used here, on purpose. Row Level
 * Security (see sql/profiles_setup.sql) is what actually restricts each
 * signed-in user to their own profile row -- the anon key alone grants
 * nothing. NEVER put the service_role key in a file the web server can
 * read from a browser-facing request.
 *
 * Recommended: set these as real environment variables on the server
 * (Apache SetEnv / Nginx fastcgi_param / your host's dashboard) so
 * this file never needs to hold a real secret. The getenv() fallback
 * below keeps local development simple.
* $env:SUPABASE_URL="https://paagcxiaxukbukigqtdn.supabase.co"
* $env:SUPABASE_ANON_KEY="sb_publishable_9qcsDg8nuDBrNfXCZ8ZeBg_XndjBokO"
* $env:SUPABASE_SERVICE_ROLE_KEY="sb_secret_Yk4g_fMc7knxV5whNzVLeA_7umaCcQo"
* php -S localhost:8000
 * 
 */

define('SUPABASE_URL', getenv('SUPABASE_URL') ?: 'https://paagcxiaxukbukigqtdn.supabase.co');
define('SUPABASE_ANON_KEY', getenv('SUPABASE_ANON_KEY') ?: 'sb_publishable_9qcsDg8nuDBrNfXCZ8ZeBg_XndjBokO');
define('SUPABASE_SERVICE_ROLE_KEY', getenv('SUPABASE_SERVICE_ROLE_KEY') ?: 'sb_secret_Yk4g_fMc7knxV5whNzVLeA_7umaCcQo');   


 