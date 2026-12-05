<?php
// Docker config: every setting comes from an environment variable.
// Mirrors config.example.php - keep in sync when a change (or a ported upstream change) adds settings.

if (!function_exists('tw_env')) {
    function tw_env($name, $default = null) {
        $value = getenv($name);
        return ($value === false || $value === '') ? $default : $value;
    }
}

if (!function_exists('tw_env_bool')) {
    function tw_env_bool($name, $default) {
        $value = tw_env($name);
        $value = $value === null ? null : filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
        return $value === null ? $default : $value;
    }
}

date_default_timezone_set(tw_env('TZ', 'UTC'));

define('APP_NAME', tw_env('APP_NAME', 'Tripwire'));

// Content file server (Use CDN here if you have one) - used for serving images, css, js files
define('CDN_DOMAIN', tw_env('CDN_DOMAIN', tw_env('TRIPWIRE_DOMAIN', 'localhost')));

// EVE SDE database name (only used by tools/)
define('EVE_DUMP', tw_env('EVE_DUMP', 'eve_dump'));

define('TRIPWIRE_API', tw_env_bool('TRIPWIRE_API', true));
// REST API (docker/README.md#rest-api): personal access tokens always work; the old HTTP Basic login with the account's password only while this is on
define('TRIPWIRE_API_PASSWORD_AUTH', tw_env_bool('TRIPWIRE_API_PASSWORD_AUTH', false));
// requests per token and minute (1-100000)
define('TRIPWIRE_API_RATE_LIMIT', tw_env('TRIPWIRE_API_RATE_LIMIT', 60));

define('USER_AGENT', tw_env('USER_AGENT', 'Tripwire Server - ' . tw_env('ADMIN_EMAIL', 'admin@example.com')));

// EVE SSO info
define('EVE_SSO_CLIENT', tw_env('EVE_SSO_CLIENT', ''));
define('EVE_SSO_SECRET', tw_env('EVE_SSO_SECRET', ''));
define('EVE_SSO_REDIRECT', tw_env('EVE_SSO_REDIRECT',
    (tw_env_bool('TRIPWIRE_HTTPS', true) ? 'https' : 'http') . '://' . tw_env('TRIPWIRE_DOMAIN', 'localhost') . '/index.php?mode=sso'));

define('ENABLE_SEARCH_SCOPE', tw_env_bool('ENABLE_SEARCH_SCOPE', true));
// Fork (auto-mass-logging): ask tracking characters for their assets to read the active ship's fit. Off by default:
// EVE SSO refuses scopes not enabled on the CCP developer application.
define('ENABLE_ASSETS_SCOPE', tw_env_bool('ENABLE_ASSETS_SCOPE', false));

// Discord integration: DISCORD_WEB_HOOK='{"maskID":"https://discord.com/api/webhooks/..."}'
if (tw_env('DISCORD_WEB_HOOK')) {
    define('DISCORD_WEB_HOOK', json_decode(tw_env('DISCORD_WEB_HOOK'), true));
}

// Kill Reporting (fork): zkill_feed.worker.php follows zKillboard's R2Z2 feed once for the instance;
// public/kills.php marks kills by/against these corporations (plus the user's own) as friendly
define('ZKILL_FEED_ENABLED', tw_env_bool('ZKILL_FEED_ENABLED', true));
define('KILL_REPORT_FRIENDLY_CORPORATIONS', tw_env('KILL_REPORT_FRIENDLY_CORPORATIONS', ''));

// zKillboard integration (fork, zkill/): how long stored kills are kept (hours, 1-168) and the minimum
// spacing of zKillboard API requests made by the worker for back-fills (seconds, 1-60)
define('ZKILL_RETENTION_HOURS', tw_env('ZKILL_RETENTION_HOURS', 48));
define('ZKILL_API_INTERVAL', tw_env('ZKILL_API_INTERVAL', 2));
// System Threat 90-day profile (zkill/profile.php): days (0-90, 0 = off) kills of systems people look at are kept
define('ZKILL_THREAT_KEEP_DAYS', tw_env('ZKILL_THREAT_KEEP_DAYS', 90));
// Audit log (fork, audit/audit.inc.php): days (1-3650, default 60) the log of who changed which signature / wormhole is kept; 0 = not recorded
define('AUDIT_LOG_DAYS', tw_env('AUDIT_LOG_DAYS', 60));
// Product analytics (fork, analytics/, docker/README.md#product-analytics): first-party feature usage counters.
// ANALYTICS_ENABLED false = nothing collected; ANALYTICS_DAYS (1-3650) counters kept and how often the pseudonym salt is
// replaced; ANALYTICS_RAW_DAYS (0-90, 0 = off) single events also kept for debugging; ANALYTICS_ADMINS comma-separated
// character IDs that may open the analytics dashboard (empty = nobody)
define('ANALYTICS_ENABLED', tw_env_bool('ANALYTICS_ENABLED', true));
define('ANALYTICS_DAYS', tw_env('ANALYTICS_DAYS', 90));
define('ANALYTICS_RAW_DAYS', tw_env('ANALYTICS_RAW_DAYS', 0));
define('ANALYTICS_ADMINS', tw_env('ANALYTICS_ADMINS', ''));
// Local scans (fork, intel/pilots.inc.php): false = the worker never asks zKillboard for the stats of pilots in shared
// local scans (corporations / alliances from ESI still work)
define('INTEL_ZKILL_THREAT_ENABLED', tw_env_bool('INTEL_ZKILL_THREAT_ENABLED', true));
// Wanderer map sync (fork, wanderer/, docker/README.md#wanderer-map-sync): false = wanderer_sync.worker.php reads no
// Wanderer maps (links stay saved). WANDERER_MIN_INTERVAL (1-15 minutes) is the shortest sync interval admins can pick.
// WANDERER_ALLOW_PRIVATE true lets admins link a Wanderer on a private / local network address (self-hosted next to
// Tripwire); WANDERER_ALLOW_HTTP true also allows plain http:// (dev stack's fake Wanderer). Map API tokens are
// encrypted with WANDERER_SECRET_KEY (else DISCORD_SECRET_KEY), read straight from the environment by wanderer/.
define('WANDERER_SYNC_ENABLED', tw_env_bool('WANDERER_SYNC_ENABLED', true));
define('WANDERER_MIN_INTERVAL', tw_env('WANDERER_MIN_INTERVAL', 1));
define('WANDERER_ALLOW_PRIVATE', tw_env_bool('WANDERER_ALLOW_PRIVATE', false));
define('WANDERER_ALLOW_HTTP', tw_env_bool('WANDERER_ALLOW_HTTP', false));

// Discord notifications (fork, discord/, docker/README.md#discord-notifications). Read straight from the
// environment by discord/ (no constants, so the key never shows up in defined constants):
//   DISCORD_SECRET_KEY  long random string; webhook URLs are stored encrypted with a key derived from it.
//                       Unset = stored in plain text (still never sent to browsers). Changing or removing it
//                       makes stored webhooks unreadable: they are marked broken and must be added again.
//   DISCORD_API_BASE    dev only: base URL of a local fake Discord (local hosts only; ignored otherwise).
