<?php
// Fork-owned: Wanderer map sync (docs: docker/README.md#wanderer-map-sync, changes/2026-12-04-wanderer-map-sync).
//
// A mask admin links Wanderer maps (wanderer.ltd or a self-hosted Wanderer; up to WANDERER_MAX_LINKS per mask, each a
// row of fork_wanderer_maps with its own linkID) to the mask in Mask Admin > Wanderer, each in one of three directions
// (fork_wanderer_maps.direction):
//   'pull' (import, Wanderer -> Tripwire): wanderer_sync.worker.php keeps the mask's map in step with Wanderer, whether
//          or not anyone has Tripwire open: a full snapshot (systems with connections, signatures, structures) every few
//          minutes, and at once when Wanderer's event stream (SSE, where the map offers it) says something changed.
//          Nothing is written to Wanderer. Pieces: model.php (pure: snapshot -> objects -> plan), apply.php (writes,
//          through signatures.php), sse.php (event stream), refresh.inc.php (the "from Wanderer" marks for the browser).
//   'push' (export, Tripwire -> Wanderer): the worker keeps the Wanderer map in step with the mask's chain: holes,
//          signatures and the systems they need are written to Wanderer's Map API seconds after they change in
//          Tripwire (no solo systems: only systems on a connection, and so only their signatures; the systems it adds
//          are laid out by the mask's chain, push_layout.php). Nothing is written to Tripwire. Pieces: push_model.php
//          (pure: Tripwire rows -> objects -> plan), push_layout.php (pure: where systems go), push.php (one run, the
//          Wanderer writes).
//   'both' (Tripwire <-> Wanderer): each run is a push, then an import (both.php), so a change on either side reaches the
//          other; Tripwire's wins where both changed the same field between two runs. Each half leaves out what the
//          other side already has, so what one half writes doesn't come back as a change. Structures and system notes
//          come from Wanderer only.
// Shared: http.php (requests with the SSRF guard), public/wanderer.php (Mask Admin endpoint), history.php (each link's
// last problems and recoveries, fork_wanderer_history, and the Discord alert when a link fails for a while and when it
// works again: once per outage, per link alertDiscord / alertWebhookID, state in alertedAt).
//
// The chain around one system (fork_wanderer_maps.scopeSystemID, wanderer/scope.php): a link may sync the chain around
// one solar system instead of the whole chain, in its direction: the systems its wormholes lead to, any number of jumps
// away, with their connections and signatures (the push adds the root with no connection too), never another chain.
// What later leaves the chain (a connection cut) is pruned: removed on the Wanderer map and, importing, in Tripwire (not
// the root, the mask's home or a system Wanderer users locked); what it synced before the root changed is let go of.
//
// Several links of one mask: each keeps its own mappings (fork_wanderer_objects / fork_wanderer_pushed, by linkID) and
// status, and runs on its own schedule; runs of one mask take turns (the mask's lock), so two never write its chain at
// once. What an import link brings in is an ordinary part of the chain for the mask's other links: a push link sends it
// to its map too (a relay), and an import link finding it in Tripwire adopts it rather than adding a copy. The chain is
// the union of the maps: an object stays in Tripwire while any import link still has it from its own map
// (wanderer_kept_by_other), and a removal from Tripwire goes out to the push links' maps as any other.

require_once(__DIR__ . '/model.php');
require_once(__DIR__ . '/http.php');

const WANDERER_DDL = [
    "CREATE TABLE IF NOT EXISTS `fork_wanderer_maps` (
      `linkID` int unsigned NOT NULL AUTO_INCREMENT,
      `maskID` decimal(12,1) NOT NULL,
      `baseUrl` varchar(255) NOT NULL,
      `mapSlug` varchar(100) NOT NULL,
      `direction` varchar(4) NOT NULL DEFAULT 'pull',
      `token` text NOT NULL,
      `tokenHint` varchar(8) NOT NULL DEFAULT '',
      `intervalMin` tinyint unsigned NOT NULL DEFAULT 2,
      `enabled` tinyint(1) NOT NULL DEFAULT 1,
      `live` tinyint(1) NOT NULL DEFAULT 1,
      `mapName` varchar(100) NOT NULL DEFAULT '',
      `mode` varchar(16) NOT NULL DEFAULT 'polling',
      `sseStatus` varchar(120) NOT NULL DEFAULT '',
      `lastEventID` varchar(40) NOT NULL DEFAULT '',
      `lastEventAt` datetime DEFAULT NULL,
      `lastRunAt` datetime DEFAULT NULL,
      `lastSuccessAt` datetime DEFAULT NULL,
      `plannedAt` datetime DEFAULT NULL,
      `lastError` varchar(255) NOT NULL DEFAULT '',
      `lastErrorAt` datetime DEFAULT NULL,
      `failures` smallint unsigned NOT NULL DEFAULT 0,
      `removeHeld` int DEFAULT NULL,
      `lastCounts` text,
      `nextRunAt` datetime DEFAULT NULL,
      `requestedAt` datetime DEFAULT NULL,
      `firstImportAt` datetime DEFAULT NULL,
      `homeSystemID` int NOT NULL DEFAULT 0,
      `unconnected` int NOT NULL DEFAULT 0,
      `alertDiscord` tinyint(1) NOT NULL DEFAULT 1,
      `alertWebhookID` int unsigned NOT NULL DEFAULT 0,
      `alertedAt` datetime DEFAULT NULL,
      `createdBy` varchar(100) NOT NULL DEFAULT '',
      `updatedBy` varchar(100) NOT NULL DEFAULT '',
      `updatedAt` datetime NOT NULL,
      PRIMARY KEY (`linkID`),
      KEY `maskID` (`maskID`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci",
    "CREATE TABLE IF NOT EXISTS `fork_wanderer_objects` (
      `linkID` int unsigned NOT NULL,
      `kind` varchar(10) NOT NULL,
      `wandererKey` varchar(64) NOT NULL,
      `ids` varchar(64) NOT NULL DEFAULT '',
      `origin` varchar(8) NOT NULL DEFAULT 'created',
      `quiet` tinyint(1) NOT NULL DEFAULT 0,
      `dismissed` tinyint(1) NOT NULL DEFAULT 0,
      `missing` tinyint unsigned NOT NULL DEFAULT 0,
      `missingSince` datetime DEFAULT NULL,
      `expiresAt` int unsigned DEFAULT NULL,
      `state` text NOT NULL,
      `updatedAt` datetime NOT NULL,
      PRIMARY KEY (`linkID`, `kind`, `wandererKey`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci",
    // Push (Tripwire -> Wanderer): what the push wrote to (or found on) the Wanderer map, by Tripwire's natural key
    // (push_model.php): kind 'sys' (key system id), 'conn' (key "low:high" system ids), 'sig' (key "system:abc123");
    // and 'tname' (key system id, state {name}): the chain name the push last set or found as a system's temporary name
    // (wanderer_push_names; not part of the push's mapping)
    "CREATE TABLE IF NOT EXISTS `fork_wanderer_pushed` (
      `linkID` int unsigned NOT NULL,
      `kind` varchar(8) NOT NULL,
      `pushKey` varchar(40) NOT NULL,
      `wandererID` varchar(64) NOT NULL DEFAULT '',
      `origin` varchar(8) NOT NULL DEFAULT 'created',
      `seen` tinyint(1) NOT NULL DEFAULT 0,
      `attempts` tinyint unsigned NOT NULL DEFAULT 0,
      `missing` tinyint unsigned NOT NULL DEFAULT 0,
      `missingSince` datetime DEFAULT NULL,
      `dismissed` tinyint(1) NOT NULL DEFAULT 0,
      `state` text NOT NULL,
      `updatedAt` datetime NOT NULL,
      PRIMARY KEY (`linkID`, `kind`, `pushKey`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci",
    // A link's problems and recoveries (wanderer/history.php), the newest WANDERER_HISTORY_KEEP per link: source 'run' (a
    // sync run) or 'live' (the event stream); dir 'import' or 'send' ('' for a recovery); repeats of one problem are one
    // row (repeats, firstAt, lastAt); a recovery's firstAt is when the problems it ends began. Times UTC.
    "CREATE TABLE IF NOT EXISTS `fork_wanderer_history` (
      `id` bigint unsigned NOT NULL AUTO_INCREMENT,
      `linkID` int unsigned NOT NULL,
      `source` varchar(4) NOT NULL DEFAULT 'run',
      `dir` varchar(6) NOT NULL DEFAULT '',
      `kind` varchar(9) NOT NULL DEFAULT 'problem',
      `error` varchar(255) NOT NULL DEFAULT '',
      `repeats` int unsigned NOT NULL DEFAULT 1,
      `partial` tinyint(1) NOT NULL DEFAULT 0,
      `firstAt` datetime NOT NULL,
      `lastAt` datetime NOT NULL,
      PRIMARY KEY (`id`),
      KEY `linkID` (`linkID`, `id`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci",
];

// Columns added after the first version (tables made by it get them here)
const WANDERER_COLUMNS = [
    ['fork_wanderer_objects', 'missing', '`missing` tinyint unsigned NOT NULL DEFAULT 0 AFTER `dismissed`'],     // snapshots in a row it was missing from
    ['fork_wanderer_objects', 'missingSince', '`missingSince` datetime DEFAULT NULL AFTER `missing`'],
    ['fork_wanderer_objects', 'expiresAt', '`expiresAt` int unsigned DEFAULT NULL AFTER `missingSince`'],    // when Tripwire's clean-up would remove it (unix)
    ['fork_wanderer_maps', 'plannedAt', '`plannedAt` datetime DEFAULT NULL AFTER `lastSuccessAt`'],             // the last run that planned (wanderer_user_deletes)
    ['fork_wanderer_maps', 'removeHeld', '`removeHeld` int DEFAULT NULL AFTER `failures`'],                    // a mask admin approved removing that many held objects
    ['fork_wanderer_pushed', 'missingSince', '`missingSince` datetime DEFAULT NULL AFTER `missing`'],     // when it was first missing (UTC)
    ['fork_wanderer_maps', 'direction', '`direction` varchar(4) NOT NULL DEFAULT \'pull\' AFTER `mapSlug`'],     // pull (Wanderer -> Tripwire), push (Tripwire -> Wanderer) or both
    // Discord alerts (wanderer/history.php): on/off (on unless an admin unticked it), the webhook (0: the mask's first
    // working one) and when the outage's alert was queued (NULL: none yet; the outage itself is in fork_wanderer_history)
    ['fork_wanderer_maps', 'alertDiscord', '`alertDiscord` tinyint(1) NOT NULL DEFAULT 1 AFTER `unconnected`'],
    ['fork_wanderer_maps', 'alertWebhookID', '`alertWebhookID` int unsigned NOT NULL DEFAULT 0 AFTER `alertDiscord`'],
    // a history row from a run that worked with one half's problem (an outage with one is "has problems", not "failing")
    ['fork_wanderer_history', 'partial', '`partial` tinyint(1) NOT NULL DEFAULT 0 AFTER `repeats`'],
    ['fork_wanderer_maps', 'alertedAt', '`alertedAt` datetime DEFAULT NULL AFTER `alertWebhookID`'],
    // what the link syncs: 0 the whole chain, else the chain around that solar system (wanderer/scope.php)
    ['fork_wanderer_maps', 'scopeSystemID', '`scopeSystemID` int NOT NULL DEFAULT 0 AFTER `direction`'],
];

const WANDERER_DIRECTIONS = ['pull', 'push', 'both'];
const WANDERER_MAX_LINKS = 5;             // Wanderer maps one mask may link
const WANDERER_KEEP_FRESH = 3600;        // another link keeps an object in Tripwire only if it synced this recently (s): a map that
                                          // stopped answering (token revoked, map gone) no longer holds the chain

const WANDERER_INTERVALS = [1, 2, 5, 10, 15];
const WANDERER_DEFAULT_URL = 'https://wanderer.ltd';
const WANDERER_ACTOR = 'Wanderer sync';   // author name of every synced change (character id 0, as Tripwire's own clean-ups)
const WANDERER_LIVE_RECONCILE = 900;      // with the event stream up, a full snapshot at least this often (s)
const WANDERER_DEBOUNCE = 5;              // an event triggers a snapshot this many seconds later (more events: still one)
const WANDERER_EVENT_GAP = 30;             // event snapshots of a mask at most this often (s)
const WANDERER_RUN_BUDGET = 25;            // a run skips its optional requests after this long (s); each request has a 10 s timeout
const WANDERER_MAX_BACKOFF = 1800;        // failing maps are retried at most this far apart (s)

/** Setting from config.php / the environment ('' when unset) */
function wanderer_config($name) {
    $value = defined($name) ? constant($name) : getenv($name);
    return ($value === false || $value === null) ? '' : trim((string) $value);
}

function wanderer_config_bool($name, $default) {
    if (defined($name) && is_bool(constant($name))) return constant($name);   // docker/config.php defines real booleans
    $v = wanderer_config($name);
    if ($v === '') return $default;
    $b = filter_var($v, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
    return $b === null ? $default : $b;
}

/** WANDERER_SYNC_ENABLED (default on): off = the worker idles and Mask Admin says so */
function wanderer_enabled() { return wanderer_config_bool('WANDERER_SYNC_ENABLED', true); }

/** Shortest interval admins may pick, minutes (WANDERER_MIN_INTERVAL, default 1) */
function wanderer_min_interval() {
    $v = (int) wanderer_config('WANDERER_MIN_INTERVAL');
    return $v >= 1 && $v <= 15 ? $v : 1;
}

/** The intervals offered */
function wanderer_intervals() {
    $min = wanderer_min_interval();
    $out = array_values(array_filter(WANDERER_INTERVALS, function ($m) use ($min) { return $m >= $min; }));
    return $out ?: [15];
}

function wanderer_log($message) {
    $sink = wanderer_log_sink();
    if ($sink) $sink($message); else error_log('[wanderer] ' . $message);
}

function wanderer_log_sink(?callable $set = null) {
    static $sink = null;
    if ($set !== null) $sink = $set;
    return $sink;
}

function wanderer_ensure_schema(PDO $db) {
    static $done = false;
    if ($done) return;
    foreach (WANDERER_DDL as $ddl) $db->exec($ddl);
    wanderer_add_columns($db);
    wanderer_migrate_links($db);
    $done = true;
}

/**
 * Tables from before several maps per mask (one link per mask, keyed by maskID): each link gets its linkID, and its
 * mappings are keyed by it. Every step checks whether it is still to do, so a migration cut short finishes on the next
 * start; a named lock keeps two processes from running it at once.
 */
function wanderer_migrate_links(PDO $db) {
    $has = function ($table, $column) use ($db) { return (bool) $db->query("SHOW COLUMNS FROM `$table` LIKE '$column'")->fetch(); };
    if ($has('fork_wanderer_maps', 'linkID') && !$has('fork_wanderer_objects', 'maskID') && !$has('fork_wanderer_pushed', 'maskID')) return;
    $got = $db->query("SELECT GET_LOCK(CONCAT(LEFT(DATABASE(), 40), '.wanderer-schema'), 30)")->fetchColumn();
    if ((int) $got !== 1) throw new RuntimeException('Wanderer sync: the table upgrade is running elsewhere');
    try {
        if (!$has('fork_wanderer_maps', 'linkID')) {
            $db->exec('ALTER TABLE `fork_wanderer_maps` DROP PRIMARY KEY, ADD COLUMN `linkID` int unsigned NOT NULL AUTO_INCREMENT PRIMARY KEY FIRST, ADD KEY `maskID` (`maskID`)');
        }
        foreach (['fork_wanderer_objects' => 'wandererKey', 'fork_wanderer_pushed' => 'pushKey'] as $table => $key) {
            if (!$has($table, 'maskID')) continue;
            if (!$has($table, 'linkID')) $db->exec("ALTER TABLE `$table` ADD COLUMN `linkID` int unsigned NOT NULL DEFAULT 0 FIRST");
            // (one link per mask until now: the mask names it)
            $db->exec("UPDATE `$table` t JOIN `fork_wanderer_maps` m ON m.maskID = t.maskID SET t.linkID = m.linkID WHERE t.linkID = 0");
            $db->exec("DELETE FROM `$table` WHERE linkID = 0");   // of no link (left over)
            $db->exec("ALTER TABLE `$table` DROP PRIMARY KEY, ADD PRIMARY KEY (`linkID`, `kind`, `$key`), DROP COLUMN `maskID`, ALTER COLUMN `linkID` DROP DEFAULT");
        }
    } finally {
        $db->query("SELECT RELEASE_LOCK(CONCAT(LEFT(DATABASE(), 40), '.wanderer-schema'))");
    }
}

/** Adds WANDERER_COLUMNS a table lacks. Two processes may both see a column missing: the second's "duplicate column"
 *  (MySQL 1060) is fine. $assumeMissing: skip the check (tests: that race). */
function wanderer_add_columns(PDO $db, $assumeMissing = false) {
    foreach (WANDERER_COLUMNS as [$table, $column, $ddl]) {
        if (!$assumeMissing && $db->query("SHOW COLUMNS FROM `$table` LIKE '$column'")->fetch()) continue;
        try {
            $db->exec("ALTER TABLE `$table` ADD COLUMN $ddl");
        } catch (PDOException $e) {
            if ((int) ($e->errorInfo[1] ?? 0) !== 1060) throw $e;
        }
    }
}

// ---- Token at rest ----
// The Map API token reads the whole map: stored encrypted (libsodium secretbox, as Discord webhook URLs) with
// WANDERER_SECRET_KEY, or DISCORD_SECRET_KEY when that isn't set; without either 'plain:<token>' (never sent to a browser).

function wanderer_secret_key() {
    $secret = wanderer_config('WANDERER_SECRET_KEY');
    if ($secret === '') $secret = wanderer_config('DISCORD_SECRET_KEY');
    if ($secret === '') return null;
    return sodium_crypto_generichash('wanderer:' . $secret, '', SODIUM_CRYPTO_SECRETBOX_KEYBYTES);
}

function wanderer_seal($token, $key = false) {
    if ($key === false) $key = wanderer_secret_key();
    if ($key === null) return 'plain:' . $token;
    $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
    return 'v1:' . base64_encode($nonce . sodium_crypto_secretbox($token, $nonce, $key));
}

/** The token, or null when it can't be read (key changed or removed) */
function wanderer_unseal($stored, $key = false) {
    $stored = (string) $stored;
    if (strpos($stored, 'plain:') === 0) return substr($stored, 6);
    if (strpos($stored, 'v1:') !== 0) return null;
    if ($key === false) $key = wanderer_secret_key();
    if ($key === null) return null;
    $raw = base64_decode(substr($stored, 3), true);
    if ($raw === false || strlen($raw) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES) return null;
    $plain = sodium_crypto_secretbox_open(substr($raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES), substr($raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES), $key);
    return $plain === false ? null : $plain;
}

/** The last 4 characters of a token, for "saved, ends ...abcd" */
function wanderer_token_hint($token) {
    return substr(preg_replace('/[^A-Za-z0-9_-]/', '', (string) $token), -4);
}

// ---- Config rows ----

/** A link (row of fork_wanderer_maps), or null. $maskID: only when it is that mask's */
function wanderer_link_row(PDO $db, $linkID, $maskID = null) {
    $stmt = $db->prepare('SELECT * FROM fork_wanderer_maps WHERE linkID = ?');
    $stmt->execute([(int) $linkID]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    return $row && ($maskID === null || (string) $row['maskID'] === (string) $maskID) ? $row : null;
}

/** A mask's links, oldest first */
function wanderer_mask_links(PDO $db, $maskID) {
    $stmt = $db->prepare('SELECT * FROM fork_wanderer_maps WHERE maskID = ? ORDER BY linkID');
    $stmt->execute([(string) $maskID]);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

/** How a link is named in logs: "mask 123.4 link 5" */
function wanderer_link_label(array $row) {
    return 'mask ' . $row['maskID'] . ' link ' . (int) $row['linkID'];
}

/** A map slug or id as Wanderer's URLs take it ("my-map" or a UUID), or null */
function wanderer_clean_slug($slug) {
    $slug = trim((string) $slug);
    if (preg_match('~/(?:[a-z]{2}/)?([A-Za-z0-9_-]{1,100})/?$~', $slug, $m) && strpos($slug, '://') !== false) $slug = $m[1];   // a pasted map URL
    return preg_match('/^[A-Za-z0-9_-]{1,100}$/', $slug) ? $slug : null;
}

/** A link's direction: 'push' (Tripwire -> Wanderer), 'both' or 'pull' (Wanderer -> Tripwire, also for rows from before directions) */
function wanderer_direction(?array $row) {
    $d = $row['direction'] ?? '';
    return $row && ($d === 'push' || $d === 'both') ? $d : 'pull';
}

/** Status of a mask's link as Mask Admin shows it (never the token) */
function wanderer_public_state(?array $row, $now = null) {
    if (!$row) return null;
    $now = $now ?? time();
    $iso = function ($v) { return $v === null || $v === '' ? null : str_replace(' ', 'T', (string) $v) . 'Z'; };
    $counts = json_decode((string) ($row['lastCounts'] ?? ''), true);
    return [
        'linkID' => (int) $row['linkID'], 'baseUrl' => $row['baseUrl'], 'mapSlug' => $row['mapSlug'], 'direction' => wanderer_direction($row), 'tokenHint' => $row['tokenHint'], 'hasToken' => $row['token'] !== '',
        'intervalMin' => (int) $row['intervalMin'], 'enabled' => (bool) $row['enabled'], 'live' => (bool) $row['live'],
        'mapName' => $row['mapName'], 'mode' => $row['mode'], 'sseStatus' => $row['sseStatus'],
        'lastEventAt' => $iso($row['lastEventAt']), 'lastRunAt' => $iso($row['lastRunAt']), 'lastSuccessAt' => $iso($row['lastSuccessAt']),
        'lastError' => $row['lastError'], 'lastErrorAt' => $iso($row['lastErrorAt']), 'failures' => (int) $row['failures'],
        'counts' => is_array($counts) ? $counts : null, 'nextRunAt' => $iso($row['nextRunAt']), 'requestedAt' => $iso($row['requestedAt']),
        'firstImportAt' => $iso($row['firstImportAt']), 'homeSystemID' => (int) $row['homeSystemID'], 'unconnected' => (int) $row['unconnected'],
        'updatedBy' => $row['updatedBy'], 'updatedAt' => $iso($row['updatedAt']),
        'alertDiscord' => (bool) ($row['alertDiscord'] ?? 1), 'alertWebhookID' => (int) ($row['alertWebhookID'] ?? 0),
        'alertedAt' => $iso($row['alertedAt'] ?? null), 'scopeSystemID' => wanderer_scope($row),
    ];
}

/**
 * The last run that changed something, for the status: this run's change counts with 'at' (now) when it changed
 * something, else the previous one's ($prev: the stored lastCounts; stored before 'lastChange' existed, its counts with
 * 'changedAt'). null when no run changed anything yet.
 */
function wanderer_last_change(array $counts, $prev) {
    $keys = ['created', 'adopted', 'updated', 'removed', 'dismissed', 'errors', 'byKind', 'first'];
    $changed = 0;
    foreach (['created', 'adopted', 'updated', 'removed', 'dismissed', 'errors'] as $k) $changed += (int) ($counts[$k] ?? 0);
    if ($changed) {
        $out = [];
        foreach ($keys as $k) if (array_key_exists($k, $counts)) $out[$k] = $counts[$k];
        return $out + ['at' => gmdate('Y-m-d\TH:i:s\Z')];
    }
    if (!is_array($prev)) return null;
    if (isset($prev['lastChange'])) return is_array($prev['lastChange']) ? $prev['lastChange'] : null;
    if (!isset($prev['changedAt'])) return null;
    $out = [];
    foreach ($keys as $k) if (array_key_exists($k, $prev)) $out[$k] = $prev[$k];
    return $out + ['at' => $prev['changedAt']];
}

/** UTC 'Y-m-d H:i:s' (the tables' datetimes are UTC) */
function wanderer_utc($unix = null) {
    return gmdate('Y-m-d H:i:s', $unix === null ? time() : (int) $unix);
}

/**
 * The mask's home system (the push's layout, the chain names' root both ways): Mask Admin > Discord's home
 * (discord_settings.homeSystemID), or 0 (none, or no Discord settings table)
 */
function wanderer_push_home(PDO $db, $maskID) {
    try {
        $stmt = $db->prepare('SELECT settings FROM discord_settings WHERE maskID = ?');
        $stmt->execute([(string) $maskID]);
        $settings = json_decode((string) $stmt->fetchColumn(), true);
        return is_array($settings) ? max(0, (int) ($settings['homeSystemID'] ?? 0)) : 0;
    } catch (Throwable $e) {
        return 0;
    }
}

/** Requests "Sync now" of a link: the worker picks it up within seconds */
function wanderer_request_run(PDO $db, $linkID) {
    $db->prepare('UPDATE fork_wanderer_maps SET requestedAt = UTC_TIMESTAMP() WHERE linkID = ?')->execute([(int) $linkID]);
}

/**
 * The marks the browser shows on synced signatures and holes (refresh.php): {map, synced, s: {sigRowID: 1 created |
 * 2 adopted | 3 created by the quiet first import}, l: {sigRowID: index in maps}, maps: [{map, synced}]}: maps are the
 * mask's links that import (import or both ways), in Mask Admin's order, so a map's number (W1, W2...) stays the same
 * whatever has marks; l says which map each mark is from; map and synced are the first map's (one with marks, if any).
 * null when the mask has no link that imports. Cheap: two indexed reads.
 */
function wanderer_marks(PDO $db, $maskID) {
    try {
        $stmt = $db->prepare('SELECT * FROM fork_wanderer_maps WHERE maskID = ? ORDER BY linkID');   // (*: also before the direction column exists)
        $stmt->execute([(string) $maskID]);
        $links = $maps = $index = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $map) {
            if (wanderer_direction($map) === 'push') continue;   // a push link imports nothing: no W marks
            $links[(int) $map['linkID']] = $map;
            $index[(int) $map['linkID']] = count($maps);
            $maps[] = ['map' => (string) ($map['mapName'] !== '' ? $map['mapName'] : $map['mapSlug']), 'synced' => $map['lastSuccessAt'] ? str_replace(' ', 'T', $map['lastSuccessAt']) . 'Z' : null];
        }
        if (!$links) return null;
        $stmt = $db->prepare("SELECT linkID, kind, ids, origin, quiet FROM fork_wanderer_objects WHERE linkID IN (" . implode(',', array_keys($links)) . ") AND dismissed = 0 AND kind IN ('hole', 'whsig', 'sig') ORDER BY linkID");
        $stmt->execute();
        $s = $l = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $map = $links[(int) $r['linkID']];
            // both ways: only what came from Wanderer (created); what Tripwire's pilots had is theirs, even once linked
            if (wanderer_direction($map) === 'both' && $r['origin'] === 'adopted') continue;
            $ids = array_map('intval', array_filter(explode(',', (string) $r['ids']), 'strlen'));
            $v = $r['origin'] === 'adopted' ? 2 : ((int) $r['quiet'] ? 3 : 1);
            foreach ($r['kind'] === 'sig' ? array_slice($ids, 0, 1) : array_slice($ids, 1) as $id) {
                if (isset($s[$id])) continue;   // (on two maps: the first link's)
                $s[$id] = $v;
                $l[$id] = $index[(int) $r['linkID']];
            }
        }
        $first = $l ? $maps[min($l)] : $maps[0];
        return ['map' => $first['map'], 'synced' => $first['synced'], 's' => (object) $s, 'l' => (object) $l, 'maps' => $maps];
    } catch (Throwable $e) {
        return null;   // no table yet
    }
}
