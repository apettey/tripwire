<?php
// Fork-owned: Wanderer map sync, the pure part (no database, no network; tests: wanderer/tests/wanderer_model_test.php).
//
// wanderer_model() turns one snapshot of a Wanderer map (the JSON of GET /api/maps/<map>/systems, /signatures and
// /structures, shapes from Wanderer's source, see changes/2026-12-04-wanderer-map-sync/README.md) into the objects
// Tripwire can hold, each with a stable key and a small "state" array:
//   holes      key = Wanderer connection id   wormhole between two known systems, its two signature IDs, type, life, mass,
//                                             the chain names of its sides (nameA / nameB, see "Chain names")
//   whsigs     key = Wanderer signature id    a wormhole signature not on a connection (far side unknown / a class)
//   sigs       key = Wanderer signature id    a site (combat, data, relic, ore, gas) or an unknown signature
//   notes      key = solar system id          one "From Wanderer" system note (names, tag, status, labels, description)
//   structures key = Wanderer structure id    a row of the Structures panel
//   dropped    key = Wanderer signature id    an unlinked wormhole signature left out on purpose (the pairing in
//                                             wanderer_model): ['why' => 'paired' | 'ambiguous', 'obj' => as a whsig]
//   solo       key = Wanderer signature id    a signature left out because its system has no wormhole connection on the
//                                             map (no solo systems: such a system isn't synced either way, see
//                                             wanderer_push_drop_solo); => true. Its notes and structures still come in
//   connected  key = solar system id          the systems on a wormhole connection on the map (=> true; empty on an answer
//                                             without any: not taken as "nothing connected")
// wanderer_plan() compares that with what the last sync stored (fork_wanderer_objects) and what Tripwire has now, and
// says what to create, adopt, update, delete or leave alone. wanderer/apply.php does it.

require_once(__DIR__ . '/scope.php');   // (the chain around one system: wanderer_model's $opts['scope'])

const WANDERER_GROUPS = [
    // Wanderer stores the group as the game client pasted it (English, Russian, French, German)
    'wormhole' => ['wormhole', 'червоточина', 'trou de ver', 'wurmloch'],
    'combat'   => ['combat site', 'боевой район', 'site de combat', 'kampfgebiet'],
    'data'     => ['data site', 'информационный район', 'site de données', 'datengebiet'],
    'relic'    => ['relic site', 'археологический район', 'site de reliques', 'reliktgebiet'],
    'ore'      => ['ore site', 'астероидный район', 'site de minerai', 'mineraliengebiet'],
    'gas'      => ['gas site', 'газовый район', 'site de collecte de gaz', 'gasgebiet'],
];
const WANDERER_SIGNATURE_KINDS = ['', 'cosmic signature', 'скрытый сигнал', 'signature cosmique (type)', 'kosmische signatur (typ)'];
// Connection enums (lib/wanderer_app/api/map_connection.ex, assets/js/hooks/Mapper/types/connection.ts)
const WANDERER_CONN_WORMHOLE = 0;   // 1 gate, 2 jump bridge: not imported (Tripwire draws gate routes itself)
// time_status: 0 normal, 1 <1h, 2 <4h, 3 4.5h (fresh frigate hole), 4 16h, 5 24h, 6 48h. lifeLength (s) we give each
const WANDERER_LIFE_LENGTH = [0 => 86400, 1 => 86400, 2 => 86400, 3 => 16200, 4 => 57600, 5 => 86400, 6 => 172800];
// time_status is the life LEFT, counted from when it was set (lib/wanderer_app/map/server/map_server_connections_impl.ex:
// get_new_time_status: minutes left = status minutes - minutes since start_time; every change of time_status, by hand or
// by Wanderer's own step-down (24h -> 16h -> 4.5h -> 4h -> EOL as the time passes), resets start_time to now). 0 is
// Wanderer's default, which its clean-up turns into 24h (from then) right away. start_time is internal (not in the API).
const WANDERER_STATUS_HOURS = [1 => 1, 2 => 4, 3 => 4.5, 4 => 16, 5 => 24, 6 => 48];
const WANDERER_SITE_LIFE = 604800;  // sites: 7 days, the fork's site default (sig-expiry.js)
// What the sync keeps listed in Wanderer is never left to expire in Tripwire: a run that finds lifeLeft closer than
// WANDERER_KEEP_ALIVE pushes it to WANDERER_KEEP_PUSH ahead (Tripwire's clean-up removes holes 10% of their life after
// lifeLeft, sites at lifeLeft), so a row is rewritten about every 90 minutes, not on every run (each write makes every
// open browser reload the mask's signatures), and Tripwire's clean-up needs a Wanderer outage of over 2 hours
const WANDERER_KEEP_ALIVE = 1800;
const WANDERER_KEEP_PUSH = 7200;
// A hole that is stable in Wanderer and in Tripwire is kept further out: Tripwire's wormholeCritical event marks a stable
// hole critical (EOL) once lifeLeft is under 4 h. Under 4 h 20 min (so runs up to 20 min apart never let it get there)
// it goes to 5 h 30 min (rewritten about every 70 minutes)
const WANDERER_KEEP_ALIVE_STABLE = 15600;
const WANDERER_KEEP_PUSH_STABLE = 19800;
// A critical (EOL) hole is shown by its life left in bands (life-states.js: <4h, <1h, and EOL at or past 0, which stays
// until wormholeClean removes it 10% of its life later), so it is kept alive against the clean-up, not against now:
// under WANDERER_KEEP_ALIVE past the clean-up deadline it goes to WANDERER_KEEP_PUSH past it, but no later than now (it
// stays EOL), or, where 10% of its life is too short for that, WANDERER_KEEP_CRITICAL_MIN past the deadline
const WANDERER_KEEP_CRITICAL_MIN = 3000;
const WANDERER_HOLE_LIFE = 86400;   // a wormhole signature without a connection
// ship_size_type: 0 frigate, 1 medium, 2 large (Wanderer's default, so it says nothing), 3 freighter, 4 capital
const WANDERER_SIZE_DUMMY = [0 => 'SML', 1 => 'MED', 4 => 'XLG'];
// system status (lib/wanderer_app/api/map_system.ex)
const WANDERER_STATUS = [1 => 'Friendly', 2 => 'Warning', 3 => 'Target (primary)', 4 => 'Target (secondary)',
    5 => 'Dangerous (primary)', 6 => 'Dangerous (secondary)', 7 => 'Looking for', 8 => 'Home'];
// signature custom_info destType / k162Type -> appData.genericSystemTypes index (app/js/tripwire/genericSystemTypes.js);
// Thera is one real system, so the hole leads to it (31000005) rather than to a class
const WANDERER_DEST_GENERIC = ['ns' => 0, 'ls' => 1, 'hs' => 2, 'c1' => 3, 'c2' => 4, 'c3' => 5, 'c4' => 6, 'c5' => 7, 'c6' => 8,
    'c13' => 9, 'pochven' => 10, 'thera' => 31000005];
const WANDERER_UNKNOWN_GENERIC = 11;   // "Unknown"
// Removal safety (Wanderer answers [] on its own database errors): an object gone from Wanderer is removed only when it
// is missing from two successful snapshots in a row. When the removals look like a broken answer (at least
// WANDERER_HOLD_MIN objects and more than WANDERER_HOLD_SHARE of what the sync keeps, or every synced signature with no
// signatures in the answer) they are held: still counted, and removed once the same objects were missing from
// WANDERER_HOLD_RUNS snapshots in a row spanning WANDERER_HOLD_SECONDS (a chain that really collapsed, signatures wiped
// after downtime), or at once when a mask admin approves them. A snapshot with no systems at all removes nothing, ever.
const WANDERER_HOLD_MIN = 5;
const WANDERER_HOLD_SHARE = 0.3;
const WANDERER_HOLD_RUNS = 3;
const WANDERER_HOLD_SECONDS = 900;
// structure status -> fork_structures.state, and the timer it has
const WANDERER_STRUCTURE_STATE = ['powered' => 'online', 'anchoring' => 'anchoring', 'unanchoring' => 'unanchoring',
    'low power' => 'low_power', 'abandoned' => 'abandoned', 'reinforced' => 'reinforced'];
const WANDERER_STRUCTURE_TIMER = ['anchoring' => 'anchoring', 'unanchoring' => 'unanchoring', 'reinforced' => 'other'];

/** "ABC-123" -> "abc123" (Tripwire's signatureID: 3 letters, 3 digits, lower case), null when it isn't one */
function wanderer_sig_id($eveID) {
    $id = strtolower(preg_replace('/[^A-Za-z0-9]/', '', (string) $eveID));
    return preg_match('/^[a-z]{3}[0-9]{3}$/', $id) ? $id : null;
}

/** A hole type code ("H296", "K162"), upper case, or null */
function wanderer_hole_code($type) {
    $t = strtoupper(trim((string) $type));
    return preg_match('/^[A-Z][0-9]{3}$/', $t) ? $t : null;
}

/** Tripwire signature type of a Wanderer group ("Data Site" -> "data"), "unknown" for anything else */
function wanderer_group($group) {
    $g = mb_strtolower(trim((string) $group), 'UTF-8');
    foreach (WANDERER_GROUPS as $type => $names) if (in_array($g, $names, true)) return $type;
    return 'unknown';
}

/** Whether a Wanderer signature row is a scanned signature (not an anomaly, structure or ship from a d-scan paste) */
function wanderer_is_signature(array $s) {
    return in_array(mb_strtolower(trim((string) ($s['kind'] ?? '')), 'UTF-8'), WANDERER_SIGNATURE_KINDS, true);
}

/** custom_info is a JSON string (or already decoded); [] when absent or broken */
function wanderer_custom_info($value) {
    if (is_array($value)) return $value;
    if (!is_string($value) || $value === '') return [];
    $d = json_decode($value, true);
    return is_array($d) ? $d : [];
}

/** ISO time from Wanderer ("2026-12-04T10:00:00.000000Z") -> 'Y-m-d H:i:s' in PHP's time zone (as signatures store it), or null */
function wanderer_time($iso) {
    if (!is_string($iso) || $iso === '') return null;
    $t = strtotime($iso);
    return $t ? date('Y-m-d H:i:s', $t) : null;
}

/** ISO time -> unix, or null */
function wanderer_unix($iso) {
    if (!is_string($iso) || $iso === '') return null;
    $t = strtotime($iso);
    return $t ?: null;
}

function wanderer_clip($text, $max) {
    $text = trim(preg_replace('/\s+/u', ' ', (string) $text));
    return mb_strlen($text, 'UTF-8') > $max ? mb_substr($text, 0, $max, 'UTF-8') : $text;
}

// ---- Chain names ----
// Tripwire's chain names (A, AA, AB6 ...) are the Name a pilot gives a wormhole signature (signatures.name, suggested by
// app/js/fork/hole-naming.js, stored as typed): the name of the hole's side in the system nearer the chain's root, shown
// on the far system's node. Wanderer keeps them as temporary names: on the signature (its temporary_name) and on the
// system it leads to (the system's temporary_name, what Wanderer's map shows; Wanderer copies the signature's there when
// a pilot links it). The sync carries them both ways with wanderer_name_take's rules.
const WANDERER_NAME_MAX = 12;       // Wanderer's temporary names (its system settings dialog takes 12 characters)
const WANDERER_TW_NAME_MAX = 100;   // Tripwire's signature name (signatures.name, the dialog's maxlength)

/** A chain name as a side holds it (spaces collapsed, at most $max characters), null when blank */
function wanderer_name($text, $max) {
    // (trimmed after the cut too: a cut that ends in a space would not compare equal to what the other side reads back)
    $t = rtrim(wanderer_clip(is_string($text) || is_int($text) ? $text : '', $max));
    return $t === '' ? null : $t;
}

/** Whether a name is a return bookmark ("!AA" / "<AA": hole-naming.js RETURN_PREFIXES), not a chain name */
function wanderer_name_return($name) {
    $n = wanderer_name($name, WANDERER_NAME_MAX);
    return $n !== null && strpos('!<', $n[0]) !== false;
}

/** Whether two chain names are the same as Wanderer can hold them (their first WANDERER_NAME_MAX characters; blanks alike) */
function wanderer_name_same($a, $b) {
    return wanderer_name($a, WANDERER_NAME_MAX) === wanderer_name($b, WANDERER_NAME_MAX);
}

/**
 * Whether the sync writes the chain name $new (the other side's now) over $have (what this side has). $old: the other
 * side's name when the sync last looked; $hadOld false: it never looked (a mapping from before names were synced, or a
 * first link). Only a name this side doesn't have yet: at a first look, a blank is filled and a name this side has is
 * kept (each side keeps its own); after that, a name goes over only when the other side changed it since the sync last
 * looked (a name cleared here stays cleared while the other side keeps the same one); a blank clears a name only where
 * this side still has the name the other side had (the sync's own), never one typed here.
 */
function wanderer_name_take($have, $new, $old, $hadOld) {
    if (wanderer_name_same($have, $new)) return false;
    // a return bookmark a pilot gave a hole's way back is never replaced by a chain name, nor cleared
    if (wanderer_name_return($have) && !wanderer_name_return($new)) return false;
    if (wanderer_name($new, WANDERER_NAME_MAX) !== null) {
        if (!$hadOld) return wanderer_name($have, WANDERER_NAME_MAX) === null;
        return !wanderer_name_same($old, $new);
    }
    return $hadOld && wanderer_name($old, WANDERER_NAME_MAX) !== null && wanderer_name_same($have, $old);
}

/**
 * For each system, the connection it is reached through on the way from $home (its chain name belongs on that
 * connection's other end): $edges [[a, b, key], ...]. A system $home reaches: the one connection to a system one jump
 * nearer home (none when there are several: a loop); one $home doesn't reach (no home, another group): its only
 * connection, when it has exactly one. Returns [system => key].
 */
function wanderer_name_parents(array $edges, $home) {
    $adj = [];
    foreach ($edges as [$a, $b, $key]) { $adj[(int) $a][] = [(int) $b, (string) $key]; $adj[(int) $b][] = [(int) $a, (string) $key]; }
    $dist = [];
    $home = (int) $home;
    if ($home && isset($adj[$home])) {
        $dist[$home] = 0;
        $queue = [$home];
        for ($i = 0; $i < count($queue); $i++) foreach ($adj[$queue[$i]] as [$m, $_]) if (!isset($dist[$m])) { $dist[$m] = $dist[$queue[$i]] + 1; $queue[] = $m; }
    }
    $out = [];
    foreach ($adj as $id => $ns) {
        if (isset($dist[$id])) {
            if ($dist[$id] === 0) continue;
            $up = array_values(array_filter($ns, function ($n) use ($dist, $id) { return ($dist[$n[0]] ?? -1) === $dist[$id] - 1; }));
            if (count($up) === 1) $out[$id] = $up[0][1];
        } elseif (count($ns) === 1) {
            $out[$id] = $ns[0][1];
        }
    }
    return $out;
}

/** Labels: {"customLabel":"x","labels":["la","lb"]} or "la,lb" -> ["x", "LA", "LB"] */
function wanderer_labels($raw) {
    if (!is_string($raw) || trim($raw) === '') return [];
    $d = json_decode($raw, true);
    $out = [];
    if (is_array($d)) {
        if (!empty($d['customLabel']) && is_string($d['customLabel'])) $out[] = wanderer_clip($d['customLabel'], 30);
        foreach (($d['labels'] ?? []) as $l) if (is_string($l) && trim($l) !== '') $out[] = strtoupper(wanderer_clip($l, 10));
    } else {
        foreach (explode(',', $raw) as $l) if (trim($l) !== '') $out[] = strtoupper(wanderer_clip($l, 10));
    }
    return array_values(array_unique($out));
}

/**
 * The Wanderer data a system note shows (plain values; the note's HTML is built by wanderer_note_html), or null when
 * there is nothing to show. $original: the system's own name (custom_name equal to it isn't a custom name).
 */
function wanderer_note_fields(array $sys) {
    $f = [];
    $original = (string) ($sys['original_name'] ?? '');
    $custom = wanderer_clip($sys['custom_name'] ?? '', 60);
    if ($custom !== '' && $custom !== $original) $f['name'] = $custom;
    $temp = wanderer_clip($sys['temporary_name'] ?? '', 60);
    if ($temp !== '') $f['temporaryName'] = $temp;
    $tag = wanderer_clip($sys['tag'] ?? '', 20);
    if ($tag !== '') $f['tag'] = $tag;
    $status = (int) ($sys['status'] ?? 0);
    if (isset(WANDERER_STATUS[$status])) $f['status'] = WANDERER_STATUS[$status];
    if (!empty($sys['locked'])) $f['locked'] = true;
    $labels = wanderer_labels($sys['labels'] ?? '');
    if ($labels) $f['labels'] = $labels;
    $desc = trim((string) ($sys['description'] ?? ''));
    if ($desc !== '') $f['description'] = mb_substr($desc, 0, 1000, 'UTF-8');
    return $f ? $f : null;
}

/** A "From Wanderer" note's header line (with the map it is written for, wanderer_note_html) */
function wanderer_note_head($html) {
    $end = strpos((string) $html, '</p>');
    return $end === false ? '' : substr((string) $html, 0, $end);
}

/** The note's HTML: every value escaped (third-party text), a clear "From Wanderer" heading */
function wanderer_note_html(array $f, $mapName) {
    $e = function ($s) { return htmlspecialchars((string) $s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); };
    $lines = ['<p><strong>From Wanderer</strong>' . ($mapName !== '' ? ' (' . $e($mapName) . ')' : '') . ' <em>kept in step by the Wanderer sync; edit it and the sync leaves it alone</em></p>'];
    $bits = [];
    if (isset($f['name'])) $bits[] = 'Name: ' . $e($f['name']);
    if (isset($f['temporaryName'])) $bits[] = 'Temporary name: ' . $e($f['temporaryName']);
    if (isset($f['tag'])) $bits[] = 'Tag: ' . $e($f['tag']);
    if ($bits) $lines[] = '<p>' . implode(' &middot; ', $bits) . '</p>';
    $bits = [];
    if (isset($f['status'])) $bits[] = 'Status: ' . $e($f['status']);
    if (!empty($f['locked'])) $bits[] = 'Locked on the Wanderer map';
    if (isset($f['labels'])) $bits[] = 'Labels: ' . $e(implode(', ', $f['labels']));
    if ($bits) $lines[] = '<p>' . implode(' &middot; ', $bits) . '</p>';
    if (isset($f['description'])) $lines[] = '<p>' . nl2br($e($f['description']), false) . '</p>';
    return implode('', $lines);
}

/** Hours of life left a time_status stands for */
function wanderer_status_hours($timeStatus) {
    return WANDERER_STATUS_HOURS[wanderer_time_status($timeStatus)];
}

/** time_status as Wanderer acts on it: 0 (its default) is 24h */
function wanderer_time_status($timeStatus) {
    $ts = (int) $timeStatus;
    return isset(WANDERER_STATUS_HOURS[$ts]) ? $ts : 5;
}

/**
 * Tripwire's lifeLeft ('Y-m-d H:i:s', PHP time like signatures.php) for a Wanderer time_status set at $from (unix): the
 * status's hours from then; under the keep-alive threshold from now (Wanderer still has the hole) it is the keep-alive
 * push, as wanderer_keep_alive would make it on the next run (so that run doesn't rewrite it). A stable status (4.5 h and
 * up) uses the stable pair, so Tripwire doesn't mark the hole EOL.
 */
function wanderer_hole_left($timeStatus, $from, $now = null) {
    $now = $now ?? time();
    $from = min((int) ($from ?: $now), $now);
    $left = $from + (int) round(wanderer_status_hours($timeStatus) * 3600);
    [$life, , $lifeLength] = wanderer_life($timeStatus);
    // EOL / 4h: never above the status's own band (it can be past now: EOL), only kept clear of the clean-up
    if ($life === 'critical') return date('Y-m-d H:i:s', wanderer_critical_floor($left, $lifeLength, $now));
    [$keep, $push] = wanderer_keep_pair(true);
    return date('Y-m-d H:i:s', $left < $now + $keep ? $now + $push : $left);
}

/** lifeLeft (unix) of a critical hole kept clear of Tripwire's clean-up (deadline: now - 10% of lifeLength), see
 *  WANDERER_KEEP_CRITICAL_MIN; wanderer_keep_alive does the same in SQL */
function wanderer_critical_floor($left, $lifeLength, $now) {
    $deadline = $now - (int) round(0.1 * (int) $lifeLength);
    if ($left >= $deadline + WANDERER_KEEP_ALIVE) return $left;
    return max(min($deadline + WANDERER_KEEP_PUSH, $now - 1), $deadline + WANDERER_KEEP_CRITICAL_MIN);
}

/** [keep-alive threshold, push] in seconds from now: $stable for a hole stable in Wanderer and in Tripwire */
function wanderer_keep_pair($stable) {
    return $stable ? [WANDERER_KEEP_ALIVE_STABLE, WANDERER_KEEP_PUSH_STABLE] : [WANDERER_KEEP_ALIVE, WANDERER_KEEP_PUSH];
}

/**
 * Gone from Tripwire while Wanderer still has it: did Tripwire's own clean-up (signatureClean / wormholeClean, MySQL
 * events that write no audit entry) remove it, rather than a user? Only something that expires (expiresAt known) can be
 * cleaned up. $tw['userDeleted']: deletes by users from the audit log since the last run that planned (plannedAt - 10
 * min, at least a day back; wanderer_user_deletes) (['wh' => [wormhole id => true], 'sig' => ["system:sig id" => true]]),
 * null when the audit log is off: then it is "past the expiry the sync last left it with".
 */
function wanderer_cleaned_up(array $row, array $obj, array $tw, $now) {
    if (!in_array($row['kind'], ['hole', 'whsig', 'sig'], true) || empty($row['expiresAt'])) return false;
    $deleted = $tw['userDeleted'] ?? null;
    if ($deleted === null) return (int) $row['expiresAt'] <= $now;
    if ($row['kind'] === 'sig') {
        $sig = $obj['state']['sig'] ?? null;
        return $sig === null || !isset($deleted['sig'][(int) $obj['systemID'] . ':' . strtolower($sig)]);
    }
    return !isset($deleted['wh'][(int) ($row['ids'][0] ?? 0)]);
}

/** Life of a hole from Wanderer's time_status: [life, eol ('1h' / '4h' / null), lifeLength] */
function wanderer_life($timeStatus) {
    $ts = (int) $timeStatus;
    $eol = $ts === 1 ? '1h' : ($ts === 2 ? '4h' : null);
    return [$eol ? 'critical' : 'stable', $eol, WANDERER_LIFE_LENGTH[$ts] ?? WANDERER_LIFE_LENGTH[0]];
}

/** Mass from mass_status: 0 stable, 1 destab ("less than half"), 2 critical ("verge of collapse") */
function wanderer_mass($massStatus) {
    $m = (int) $massStatus;
    return $m === 2 ? 'critical' : ($m === 1 ? 'destab' : 'stable');
}

/**
 * Type and parent of a hole from its two signatures' types (A = the connection's source side, Tripwire's initial
 * signature) as the signature dialog sets them: the real type where it was scanned; K162 on one side only = '????' with
 * the other side as parent; nothing known = the connection's wormhole_type (side not known) or, from ship_size_type, the
 * size-only dummy type (SML / MED / XLG) Tripwire uses for holes of unknown type.
 */
function wanderer_hole_type($typeA, $typeB, $connType, $shipSize) {
    $a = wanderer_hole_code($typeA);
    $b = wanderer_hole_code($typeB);
    if ($a && $a !== 'K162') return [$a, 'initial'];
    if ($b && $b !== 'K162') return [$b, 'secondary'];
    $dummy = WANDERER_SIZE_DUMMY[(int) $shipSize] ?? null;
    if ($shipSize === null) $dummy = null;
    if ($a === 'K162') return [$dummy ?: '????', 'secondary'];
    if ($b === 'K162') return [$dummy ?: '????', 'initial'];
    $c = wanderer_hole_code($connType);
    if ($c && $c !== 'K162') return [$c, null];
    return [$dummy, null];
}

/** The data part of an answer: {"data": X} -> X; anything else -> [] */
function wanderer_data($json) {
    return is_array($json) && isset($json['data']) && is_array($json['data']) ? $json['data'] : [];
}

/**
 * The objects of a snapshot. $systems: answer of /systems ({data: {systems, connections}}); $signatures: answer of
 * /signatures ({data: [...]}); $structures: answer of /structures ({data: [...]}) or null (not read). $opts['home']: the
 * mask's home system (the chain names' root when it is on the map). A hole's state has nameA / nameB (the chain names of
 * its sides, see "Chain names"), a lone wormhole signature's 'name'. $opts['scope']: a solar system id: only the chain
 * around it (wanderer/scope.php, wanderer_scope_model; the root is synced with no connection too).
 */
function wanderer_model(array $systems, array $signatures, ?array $structures, $mapName = '', array $opts = []) {
    $sysData = wanderer_data($systems);
    $sysList = isset($sysData['systems']) && is_array($sysData['systems']) ? $sysData['systems'] : [];
    $connList = isset($sysData['connections']) && is_array($sysData['connections']) ? $sysData['connections'] : [];
    $sigList = wanderer_data($signatures);
    $out = ['holes' => [], 'whsigs' => [], 'sigs' => [], 'notes' => [], 'structures' => [], 'dropped' => [], 'solo' => [],
        'stats' => ['systems' => 0, 'connections' => 0, 'gates' => 0, 'unconnected' => 0, 'anomalies' => 0, 'signatures' => 0, 'solo' => 0, 'homeSystemID' => null]];

    $onMap = [];
    foreach ($sysList as $s) {
        if (!is_array($s)) continue;
        $id = (int) ($s['solar_system_id'] ?? 0);
        if ($id < 30000000 || $id > 34000000) continue;
        if (array_key_exists('visible', $s) && $s['visible'] === false) continue;
        $onMap[$id] = $s;
        if ((int) ($s['status'] ?? 0) === 8 && $out['stats']['homeSystemID'] === null) $out['stats']['homeSystemID'] = $id;
        // (the root of a link for the chain around it both ways, whose push holds its lock, $opts['pushLocks']: that lock isn't
        // Wanderer's to tell; one Wanderer users set is, wanderer/scope.php)
        $f = wanderer_note_fields(!empty($opts['pushLocks']) && $id === (int) ($opts['scope'] ?? 0) ? ['locked' => false] + $s : $s);
        if ($f) $out['notes'][(string) $id] = ['key' => (string) $id, 'systemID' => $id, 'state' => ['html' => wanderer_note_html($f, (string) $mapName)]];
    }
    $out['stats']['systems'] = count($onMap);

    // Wormhole signatures by (system, the system they lead to)
    $whBy = [];
    $usable = [];
    foreach ($sigList as $s) {
        if (!is_array($s) || !empty($s['deleted'])) continue;
        if (!wanderer_is_signature($s)) { $out['stats']['anomalies']++; continue; }
        $sys = (int) ($s['solar_system_id'] ?? 0);
        $sid = wanderer_sig_id($s['eve_id'] ?? '');
        if ($sys < 30000000 || $sid === null || empty($s['id']) || !isset($onMap[$sys])) continue;   // only systems on the map
        $s['_sid'] = $sid;
        $s['_sys'] = $sys;
        $usable[(string) $s['id']] = $s;
        $linked = (int) ($s['linked_system_id'] ?? 0);
        if (wanderer_group($s['group'] ?? '') === 'wormhole' && $linked > 0) $whBy[$sys . ':' . $linked][] = (string) $s['id'];
    }
    $out['stats']['signatures'] = count($usable);
    foreach ($whBy as &$ids) sort($ids);
    unset($ids);

    $used = [];
    $connected = [];
    $links = [];
    $connRaw = [];
    foreach ($connList as $c) {
        if (!is_array($c) || empty($c['id'])) continue;
        $a = (int) ($c['solar_system_source'] ?? 0);
        $b = (int) ($c['solar_system_target'] ?? 0);
        if ($a < 30000000 || $b < 30000000 || $a === $b) continue;
        $links[] = [$a, $b];   // (any type: what ties systems together on the map, wanderer_scope_model's prune)
        if ((int) ($c['type'] ?? 0) !== WANDERER_CONN_WORMHOLE) { $out['stats']['gates']++; continue; }
        $out['stats']['connections']++;
        $connected[$a] = $connected[$b] = true;
        $pick = function ($key) use (&$whBy, &$used) {
            foreach ($whBy[$key] ?? [] as $id) if (!isset($used[$id])) { $used[$id] = true; return $id; }
            return null;
        };
        $ka = $pick($a . ':' . $b);
        $kb = $pick($b . ':' . $a);
        $sa = $ka ? $usable[$ka] : null;
        $sb = $kb ? $usable[$kb] : null;
        [$type, $parent] = wanderer_hole_type($sa['type'] ?? null, $sb['type'] ?? null, $c['wormhole_type'] ?? null,
            array_key_exists('ship_size_type', $c) ? $c['ship_size_type'] : null);
        [$life, $eol, $length] = wanderer_life($c['time_status'] ?? 0);
        $connRaw[(string) $c['id']] = $c;
        $out['holes'][(string) $c['id']] = [
            'key' => (string) $c['id'], 'a' => $a, 'b' => $b, 'sigKeys' => [$ka, $kb],
            'lifeTime' => wanderer_time($c['inserted_at'] ?? null),
            // when the time_status was set at the latest: updated_at moves with any change to the connection, so it is an
            // upper bound (life is never cut short); only used the first time the sync sees the hole
            'statusFrom' => wanderer_unix($c['updated_at'] ?? null) ?? wanderer_unix($c['inserted_at'] ?? null),
            'state' => ['sigA' => $sa ? $sa['_sid'] : null, 'sigB' => $sb ? $sb['_sid'] : null, 'type' => $type, 'parent' => $parent,
                'life' => $life, 'eol' => $eol, 'lifeLength' => $length, 'mass' => wanderer_mass($c['mass_status'] ?? 0),
                'timeStatus' => wanderer_time_status($c['time_status'] ?? 0)],
        ];
    }
    foreach (array_keys($onMap) as $id) if (!isset($connected[$id])) $out['stats']['unconnected']++;

    // Pilots seldom say in Wanderer which signature leads where (linked_system_id): a connection with no signature on a
    // side, and wormhole signatures linked to nothing in that system, is the usual case. One such side and one such
    // signature in a system: the signature is that side (the hole gets its ID; no second hole to "unknown" with the same
    // ID). More of either: which is which isn't known, so those signatures are left out ('dropped'): the connections come
    // in with that side blank and pilots fill it in Tripwire. A system with no blank side keeps its unlinked wormhole
    // signatures as lone holes. Only the snapshot decides, so the same map plans the same way on every run; a pilot linking
    // the signature in Wanderer later gives the same side the same ID.
    $blankSides = [];   // system => [[connection key, 'A' | 'B']]
    foreach ($out['holes'] as $ck => $h) {
        if ($h['state']['sigA'] === null) $blankSides[$h['a']][] = [(string) $ck, 'A'];
        if ($h['state']['sigB'] === null) $blankSides[$h['b']][] = [(string) $ck, 'B'];
    }
    $unlinked = [];   // system => [Wanderer signature ids]
    $dropWhy = [];
    foreach ($usable as $key => $s) {
        if (isset($used[$key]) || wanderer_group($s['group'] ?? '') !== 'wormhole' || (int) ($s['linked_system_id'] ?? 0) > 0) continue;
        $unlinked[$s['_sys']][] = (string) $key;
    }
    foreach ($blankSides as $sys => $sides) {
        $keys = $unlinked[$sys] ?? [];
        if (!$keys) continue;
        foreach ($keys as $k) $used[$k] = true;
        if (count($sides) !== 1 || count($keys) !== 1) {
            foreach ($keys as $k) $dropWhy[$k] = 'ambiguous';
            continue;
        }
        [$ck, $side] = $sides[0];
        $dropWhy[$keys[0]] = 'paired';
        $h = &$out['holes'][$ck];
        $h['sigKeys'][$side === 'A' ? 0 : 1] = $keys[0];
        $h['state']['sig' . $side] = $usable[$keys[0]]['_sid'];
        $h['inferred']['sig' . $side] = true;   // (a guess: fills a blank side in Tripwire, never replaces a pilot's ID)
        $sa = $h['sigKeys'][0] !== null ? $usable[$h['sigKeys'][0]] : null;
        $sb = $h['sigKeys'][1] !== null ? $usable[$h['sigKeys'][1]] : null;
        $c = $connRaw[$ck];
        [$h['state']['type'], $h['state']['parent']] = wanderer_hole_type($sa['type'] ?? null, $sb['type'] ?? null, $c['wormhole_type'] ?? null,
            array_key_exists('ship_size_type', $c) ? $c['ship_size_type'] : null);
        unset($h);
    }

    // Chain names: each side of a hole gets the name of the system it leads to (its temporary_name, what Wanderer's map
    // shows; blank when it has none, so clearing it there is one) when the hole is the one that system is reached through
    // from home (wanderer_name_parents; home: $opts['home'] when it is on the map, else the system marked Home), else its
    // signature's temporary_name
    $tnames = [];
    foreach ($onMap as $id => $s) if (($n = wanderer_name($s['temporary_name'] ?? '', WANDERER_TW_NAME_MAX)) !== null) $tnames[$id] = $n;
    $edges = [];
    foreach ($out['holes'] as $ck => $h) $edges[] = [$h['a'], $h['b'], (string) $ck];
    $home = (int) ($opts['home'] ?? 0);
    // (Wanderer's Home: of several, the lowest id, as the push takes it: wanderer_push_index)
    $marked = array_keys(array_filter($onMap, function ($s) { return (int) ($s['status'] ?? 0) === 8; }));
    $parents = wanderer_name_parents($edges, isset($onMap[$home]) ? $home : ($marked ? min($marked) : 0));
    foreach ($out['holes'] as $ck => &$h) {
        foreach ([['A', 0, 'b'], ['B', 1, 'a']] as [$side, $i, $far]) {
            $sk = $h['sigKeys'][$i];
            $name = $sk !== null ? wanderer_name($usable[$sk]['temporary_name'] ?? '', WANDERER_TW_NAME_MAX) : null;
            $src = $sk !== null ? 'sig' : null;
            if (($parents[$h[$far]] ?? null) === (string) $ck) { $name = $tnames[$h[$far]] ?? null; $src = 'sys'; }
            // (srcA / srcB: where it was read; read from elsewhere now, e.g. a loop formed, it is a first look, not a change)
            $h['state']['name' . $side] = $name;
            $h['state']['src' . $side] = $src;
        }
    }
    unset($h);
    // a system whose temporary name is carried as the name of the hole it is reached through, or is the name of a hole
    // side leading to it (a loop, a group with no home: the push writes Tripwire's names there): not in its note as well,
    // no note echoing them
    $leading = [];
    foreach ($out['holes'] as $h) foreach ([[0, 'b'], [1, 'a']] as [$i, $far]) {
        $sk = $h['sigKeys'][$i];
        if ($sk !== null && ($n = wanderer_name($usable[$sk]['temporary_name'] ?? '', WANDERER_TW_NAME_MAX)) !== null) $leading[$h[$far]][] = $n;
    }
    $scope = (int) ($opts['scope'] ?? 0);
    foreach (array_keys($out['notes']) as $sysID) {
        $sysID = (int) $sysID;
        if (!isset($onMap[$sysID], $tnames[$sysID])) continue;
        $chain = isset($parents[$sysID]);
        foreach ($leading[$sysID] ?? [] as $n) if (wanderer_name_same($n, $tnames[$sysID])) $chain = true;
        if (!$chain) continue;
        $f = wanderer_note_fields(['temporary_name' => null] + $onMap[$sysID]);
        if ($f) $out['notes'][(string) $sysID]['state']['html'] = wanderer_note_html($f, (string) $mapName);
        else unset($out['notes'][(string) $sysID]);
    }

    foreach ($usable as $key => $s) {
        if (isset($used[$key]) && !isset($dropWhy[$key])) continue;
        // in a system with no wormhole connection (a solo system, gates don't count): not synced; the push doesn't send
        // Tripwire's signatures to such a system either. (Not when the answer has no wormhole connection at all: Wanderer
        // lists [] on its own errors, and a map without any is taken as it was before)
        // (the root of a link for the chain around one system is synced with no connection too)
        if ($connected && !isset($connected[$s['_sys']]) && $s['_sys'] !== $scope) { $out['solo'][$key] = true; $out['soloSys'][$key] = (int) $s['_sys']; $out['stats']['solo']++; continue; }
        $group = wanderer_group($s['group'] ?? '');
        $info = wanderer_custom_info($s['custom_info'] ?? null);
        if ($group === 'wormhole') {
            // linked to a system on the map but no connection to it: the answer is inconsistent (Wanderer lost the
            // connection list?), so not a new hole of its own; it is picked up again once the connection is back
            $linked = (int) ($s['linked_system_id'] ?? 0);
            if ($linked > 0 && isset($onMap[$linked])) continue;
            $code = wanderer_hole_code($s['type'] ?? '');
            $dest = strtolower((string) ($info['destType'] ?? ($info['k162Type'] ?? '')));
            [$life, $eol] = wanderer_life($info['time_status'] ?? 0);
            $whsig = ['key' => $key, 'systemID' => $s['_sys'], 'lifeTime' => wanderer_time($s['inserted_at'] ?? null),
                'statusFrom' => wanderer_unix($s['updated_at'] ?? null) ?? wanderer_unix($s['inserted_at'] ?? null),
                'state' => ['sig' => $s['_sid'], 'type' => $code && $code !== 'K162' ? $code : ($code === 'K162' ? '????' : null),
                    'parent' => $code && $code !== 'K162' ? 'initial' : ($code === 'K162' ? 'secondary' : null),
                    'dest' => WANDERER_DEST_GENERIC[$dest] ?? WANDERER_UNKNOWN_GENERIC, 'life' => $life, 'eol' => $eol,
                    'lifeLength' => WANDERER_HOLE_LIFE, 'mass' => wanderer_mass($info['mass_status'] ?? 0),
                    'timeStatus' => wanderer_time_status($info['time_status'] ?? 0),
                    'name' => wanderer_name($s['temporary_name'] ?? '', WANDERER_TW_NAME_MAX)]];
            if (isset($dropWhy[$key])) $out['dropped'][$key] = ['why' => $dropWhy[$key], 'obj' => $whsig];
            else $out['whsigs'][$key] = $whsig;
        } else {
            $name = wanderer_clip($s['name'] ?? '', 100);
            $out['sigs'][$key] = ['key' => $key, 'systemID' => $s['_sys'], 'lifeTime' => wanderer_time($s['inserted_at'] ?? null),
                'state' => ['sig' => $s['_sid'], 'type' => $group, 'name' => $name === '' ? null : $name, 'lifeLength' => WANDERER_SITE_LIFE]];
        }
    }

    foreach (($structures === null ? [] : wanderer_data($structures)) as $s) {
        if (!is_array($s) || empty($s['id'])) continue;
        $sys = (int) ($s['solar_system_id'] ?? 0);
        if ($sys < 30000000) continue;
        $status = strtolower(trim((string) ($s['status'] ?? '')));
        $end = wanderer_unix($s['end_time'] ?? null);
        $timer = WANDERER_STRUCTURE_TIMER[$status] ?? null;
        $ownerID = (string) ($s['owner_id'] ?? '');
        $out['structures'][(string) $s['id']] = ['key' => (string) $s['id'], 'systemID' => $sys, 'state' => [
            'typeID' => ctype_digit((string) ($s['structure_type_id'] ?? '')) ? (int) $s['structure_type_id'] : null,
            'typeName' => wanderer_clip($s['structure_type'] ?? '', 100),
            'name' => wanderer_clip($s['name'] ?? '', 100),
            'ownerID' => ctype_digit($ownerID) && $ownerID !== '' ? (int) $ownerID : null,
            'ownerName' => wanderer_clip($s['owner_name'] ?? '', 255),
            'ownerTicker' => wanderer_clip($s['owner_ticker'] ?? '', 10),
            'state' => WANDERER_STRUCTURE_STATE[$status] ?? 'unknown',
            'timerKind' => $timer && $end ? $timer : null,
            'timerAt' => $timer && $end ? $end : null,
            'note' => wanderer_clip($s['notes'] ?? '', 450),
        ]];
    }
    $out['connected'] = $connected;
    $out['links'] = $links;
    return $scope ? wanderer_scope_model($out, $scope, $onMap, (int) ($opts['maskHome'] ?? 0)) : $out;
}

// ---- Plan ----

/** The fields of $new that differ from $old (both state arrays); every field when $old is null */
function wanderer_changed(?array $old, array $new) {
    if ($old === null) return array_keys($new);
    $out = [];
    // (a key starting with "_" marks the record, it is no field: wanderer/scope.php's '_scope')
    foreach ($new as $k => $v) if (!(is_string($k) && strpos($k, '_') === 0) && (!array_key_exists($k, $old) || $old[$k] !== $v)) $out[] = $k;
    return $out;
}

/**
 * (both ways) The changed fields of a mapped object that Tripwire doesn't have yet: those it has as Wanderer now does are
 * left out. $row: the mapping (ids: hole, side A, side B / the signature), $tw: wanderer_plan's.
 */
function wanderer_both_fields($kind, array $row, array $obj, array $fields, array $tw) {
    $st = $obj['state'];
    $ids = $row['ids'];
    $drop = [];
    $same = function ($a, $b) { return strtolower(trim((string) $a)) === strtolower(trim((string) $b)); };
    if ($kind === 'hole' || $kind === 'whsig') {
        $h = $tw['holes'][(int) ($ids[0] ?? 0)] ?? null;
        if (!$h) return $fields;
        $sa = $tw['sigs'][(int) ($ids[1] ?? 0)] ?? null;
        $sb = $tw['sigs'][(int) ($ids[2] ?? 0)] ?? null;
        if (($st['mass'] ?? null) === $h['mass']) $drop[] = 'mass';
        if (($st['life'] ?? null) === $h['life']) array_push($drop, 'life', 'eol', 'timeStatus', 'lifeLength');
        if (wanderer_blank_type($st['type'] ?? null) || $same($st['type'], $h['type'])) array_push($drop, 'type', 'parent');
        $sigA = $kind === 'whsig' ? ($st['sig'] ?? null) : ($st['sigA'] ?? null);
        if ($sigA === null || ($sa && $same($sa['signatureID'], $sigA))) $drop[] = $kind === 'whsig' ? 'sig' : 'sigA';
        if ($kind === 'hole' && (($st['sigB'] ?? null) === null || ($sb && $same($sb['signatureID'], $st['sigB'])))) $drop[] = 'sigB';
        if ($kind === 'whsig' && $sb && (int) $sb['systemID'] === (int) ($st['dest'] ?? -1)) $drop[] = 'dest';
    } elseif ($kind === 'sig') {
        $s = $tw['sigs'][(int) ($ids[0] ?? 0)] ?? null;
        if (!$s) return $fields;
        if ($same($s['signatureID'], $st['sig'] ?? '')) $drop[] = 'sig';
        if (($st['type'] ?? null) === $s['type']) $drop[] = 'type';
        // (as the push sends it: Wanderer has Tripwire's name clipped, which is the same name)
        if (wanderer_clip((string) ($s['name'] ?? ''), 100) === (string) ($st['name'] ?? '')) $drop[] = 'name';
    } else {
        return $fields;
    }
    return array_values(array_diff($fields, $drop));
}

/**
 * The chain name fields of a changed hole ('nameA' / 'nameB') or lone wormhole signature ('name') that are written to
 * Tripwire (wanderer_name_take, over the name its side's signature has now); the others are left out of $fields.
 */
function wanderer_name_fields($kind, array $row, array $obj, array $fields, array $tw) {
    $old = is_array($row['state'] ?? null) ? $row['state'] : [];
    $fields = array_values(array_diff($fields, ['srcA', 'srcB']));   // (only recorded)
    foreach ($kind === 'whsig' ? ['name' => 1] : ['nameA' => 1, 'nameB' => 2] as $f => $i) {
        if (!in_array($f, $fields, true)) continue;
        $s = $tw['sigs'][(int) ($row['ids'][$i] ?? 0)] ?? null;
        // (a name read from another place than last time: the system's temporary name or the signature's: a first look)
        $src = 'src' . substr($f, -1);
        $hadOld = array_key_exists($f, $old) && ($kind === 'whsig' || ($old[$src] ?? null) === ($obj['state'][$src] ?? null));
        if (!$s || !wanderer_name_take($s['name'] ?? null, $obj['state'][$f] ?? null, $old[$f] ?? null, $hadOld)) {
            $fields = array_values(array_diff($fields, [$f]));
        }
    }
    return $fields;
}

/** The import's fields that a push's unsent fields (wanderer_push_unsent) stand for */
function wanderer_both_unsent_fields(array $push) {
    $map = ['mass_status' => ['mass'], 'time_status' => ['life', 'eol', 'timeStatus', 'lifeLength'], 'wormhole_type' => ['type', 'parent'],
        'ship_size_type' => ['type', 'parent'], 'type' => ['type', 'parent'], 'group' => ['type'], 'name' => ['name'], 'description' => ['name'],
        'custom_info' => ['dest'], 'linked_system_id' => ['dest'], 'temporary_name' => ['nameA', 'nameB', 'name']];
    $out = [];
    foreach ($push as $f) foreach ($map[$f] ?? [] as $g) $out[$g] = true;
    return array_keys($out);
}

/** A signature ID that says nothing yet (Tripwire's blanks) */
function wanderer_blank_sig($sig) {
    return $sig === null || $sig === '' || $sig === '???';
}

/** A hole type that says nothing yet */
function wanderer_blank_type($type) {
    return $type === null || $type === '' || $type === '????' || in_array($type, ['SML', 'MED', 'LRG', 'XLG'], true);
}

/**
 * What to do. $model: wanderer_model(); $mapping: rows of fork_wanderer_objects ("kind:key" => ['kind', 'key', 'ids' =>
 * [...], 'origin', 'state' (array), 'dismissed' (bool)]); $tw: what Tripwire has now for the mask:
 *   'sigs' => [id => ['id', 'signatureID', 'systemID', 'type']], 'holes' => [id => ['id', 'initialID', 'secondaryID', 'type', 'parent', 'life', 'mass']],
 *   'notes' => [id => ['id', 'systemID', 'own' (still the sync's: nobody edited it)]], 'structures' => [id => ['id', 'systemID', 'typeID', 'name', 'gone']]
 * Returns a list of actions: ['op' => create|adopt|update|delete|dismiss|forget|miss|seen|hold, 'kind', 'key', 'obj' (model
 * object), 'row' (mapping), 'fields' (changed state fields), 'target' (adopted Tripwire object: ['hole' => id] / ['sig' => id]
 * ...), 'absorb' (update: side => id of an unclaimed plain signature with the new ID, taken over as that side)].
 * Mapping rows carry 'missing' (snapshots in a row the object was absent from) and 'missingSince' (unix, the first of
 * them). A mapped object Tripwire's clean-up removed (wanderer_cleaned_up) is looked for and adopted or created again
 * like a new one, with 'quiet' => true (and the mapping's 'origin' when created). $opts['approve']: a mask admin approved removing up to that many held objects (Mask Admin > Wanderer > Remove
 * them now): held removals go now when there are no more than that. $opts['now']: unix time (tests).
 * A 'hold' action: ['op' => 'hold', 'key' => 'empty' | 'share' | 'sigs', 'count' => objects held, 'releaseAt' => unix
 * time they go on their own (null for 'empty')].
 * A 'delete' with 'heal' => true removes a duplicate the sync created earlier (its signature ID is on something else
 * Tripwire holds in that system, or the model now leaves it out): at once, not counted for the holds.
 * $opts['kept']: callable(mapping row) -> whether another linked map of the mask still has it (several maps: it is only
 * forgotten, after the same two snapshots, and not counted for the holds).
 * $opts['soloRemoved'] ([Wanderer signature id => true], both ways: wanderer_push_run's): signatures the push took off the
 * map this run because their system has no connection any more: let go of at once (Tripwire keeps them), not removed.
 * $opts['scope'] (a solar system id, the root of a link for the chain around it, wanderer/scope.php): a mapping of an
 * object the map still has outside that chain ($model['outside']) is removed as one gone from Wanderer when it is pruned
 * off the chain (wanderer_scope_pruned: not tied to the mask's home, a system Wanderer users locked, the chain or a system the link never synced; any origin, also both ways,
 * #226), else let go of (missing first; Tripwire keeps it). A dismissed mapping is kept as it is; on an answer with no wormhole connection at all ('scopeUnsure')
 * every mapping outside is kept as it is; with the root not on the map, every mapping is let go of so, nothing removed.
 * $opts['both'] (a link both ways, wanderer/both.php): a field Tripwire has already as Wanderer now does is not written,
 * and an update with nothing left only takes Wanderer's state as the sync's ('rebase'): what the push just sent comes
 * back from Wanderer as a change, and must not be written again (or, for a hole's life, rewritten from Wanderer's coarser
 * time_status). A hole whose life is the same on both sides keeps Tripwire's life left (Wanderer's step-downs are not
 * taken), so the two never fight over it.
 */
function wanderer_plan(array $model, array $mapping, array $tw, array $opts = []) {
    $now = (int) ($opts['now'] ?? time());
    $actions = [];
    $prunedSet = !empty($opts['scope']) ? wanderer_scope_pruned($model, $mapping, $tw) : [];   // (#226)
    $prunedSys = !empty($opts['scope']) ? wanderer_scope_pruned_systems($model, $mapping, $tw) : [];
    $kinds = ['holes' => 'hole', 'whsigs' => 'whsig', 'sigs' => 'sig', 'notes' => 'note', 'structures' => 'structure'];
    $desired = [];
    foreach ($kinds as $list => $kind) foreach ($model[$list] as $key => $obj) $desired[$kind . ':' . $key] = [$kind, $obj];
    // Both ways, a left-out signature the sync has a mapping for stays as it was (its Tripwire object is what the push keeps
    // on the map: removing it would remove Wanderer's signature too), unless it duplicates another one (removed below,
    // the ID stays in Tripwire). One way, it is removed or forgotten below ('dropped')
    $dropped = $model['dropped'] ?? [];
    if (!empty($opts['both'])) foreach ($dropped as $key => $d) if (isset($mapping['whsig:' . $key])) $desired['whsig:' . $key] = ['whsig', $d['obj']];

    // Which Tripwire objects stay claimed by a mapping that stays
    $claimedSig = [];
    $claimedHole = [];
    $claimedNote = [];
    $claimedStructure = [];
    $holeOfSig = [];
    foreach ($tw['holes'] as $h) { $holeOfSig[(int) $h['initialID']] = (int) $h['id']; $holeOfSig[(int) $h['secondaryID']] = (int) $h['id']; }
    $exists = function ($row) use ($tw) {
        $ids = $row['ids'];
        switch ($row['kind']) {
            case 'hole': case 'whsig': return isset($tw['holes'][(int) ($ids[0] ?? 0)]);
            case 'sig': return isset($tw['sigs'][(int) ($ids[0] ?? 0)]);
            case 'note': return isset($tw['notes'][(int) ($ids[0] ?? 0)]) && !empty($tw['notes'][(int) $ids[0]]['own']);
            case 'structure': return isset($tw['structures'][(int) ($ids[0] ?? 0)]) && empty($tw['structures'][(int) $ids[0]]['gone']);
        }
        return false;
    };
    $claim = function ($row) use (&$claimedSig, &$claimedHole, &$claimedStructure, $tw) {
        $ids = $row['ids'];
        if ($row['kind'] === 'hole' || $row['kind'] === 'whsig') {
            $h = $tw['holes'][(int) ($ids[0] ?? 0)] ?? null;
            if ($h) { $claimedHole[(int) $h['id']] = true; $claimedSig[(int) $h['initialID']] = true; $claimedSig[(int) $h['secondaryID']] = true; }
        } elseif ($row['kind'] === 'sig') {
            $claimedSig[(int) ($ids[0] ?? 0)] = true;
        } elseif ($row['kind'] === 'structure') {
            $claimedStructure[(int) ($ids[0] ?? 0)] = true;
        }
    };
    $leaving = [];
    foreach ($mapping as $mk => $row) {
        if (isset($desired[$mk])) { if (empty($row['dismissed']) && $exists($row)) $claim($row); continue; }
        $leaving[$mk] = $row;
    }

    // Adoption candidates (unclaimed Tripwire objects), indexed
    $sigBy = [];   // "system:signatureID" => [sig ids]
    foreach ($tw['sigs'] as $s) {
        if (isset($claimedSig[(int) $s['id']]) || wanderer_blank_sig($s['signatureID'])) continue;
        $sigBy[(int) $s['systemID'] . ':' . strtolower($s['signatureID'])][] = (int) $s['id'];
    }
    $pairBy = [];   // "low:high" => [hole ids]
    foreach ($tw['holes'] as $h) {
        if (isset($claimedHole[(int) $h['id']])) continue;
        $a = (int) ($tw['sigs'][(int) $h['initialID']]['systemID'] ?? 0);
        $b = (int) ($tw['sigs'][(int) $h['secondaryID']]['systemID'] ?? 0);
        if ($a < 30000000 || $b < 30000000) continue;
        $pairBy[min($a, $b) . ':' . max($a, $b)][] = (int) $h['id'];
    }
    $takeSig = function ($system, $sig) use (&$sigBy, &$claimedSig) {
        if ($sig === null) return null;
        foreach ($sigBy[$system . ':' . $sig] ?? [] as $id) if (!isset($claimedSig[$id])) { $claimedSig[$id] = true; return $id; }
        return null;
    };
    $markHole = function ($holeID) use (&$claimedHole, &$claimedSig, $tw) {
        $h = $tw['holes'][$holeID];
        $claimedHole[$holeID] = true;
        $claimedSig[(int) $h['initialID']] = true;
        $claimedSig[(int) $h['secondaryID']] = true;
    };
    // Every Tripwire signature by "system:signatureID", claimed or not, hole sides too: a Wanderer signature with no
    // adoption target whose ID Tripwire has in that system already (on something else, e.g. the side of a hole a
    // connection adopted) is not added a second time
    $allSig = [];
    foreach ($tw['sigs'] as $s) {
        if (wanderer_blank_sig($s['signatureID'])) continue;
        $allSig[(int) $s['systemID'] . ':' . strtolower($s['signatureID'])][] = (int) $s['id'];
    }

    // An unclaimed plain signature (not a side of a hole) with this ID in this system, for a mapped hole side that gets it
    $plainSig = function ($system, $sig) use (&$sigBy, &$claimedSig, $holeOfSig) {
        if ($sig === null) return null;
        foreach ($sigBy[$system . ':' . $sig] ?? [] as $id) if (!isset($claimedSig[$id]) && !isset($holeOfSig[$id])) { $claimedSig[$id] = true; return $id; }
        return null;
    };

    foreach ($desired as $mk => [$kind, $obj]) {
        $row = $mapping[$mk] ?? null;
        $back = null;   // the mapping of an object Tripwire's clean-up removed: found or created again, quietly
        if ($row) {
            if ((int) ($row['missing'] ?? 0) > 0) $actions[] = ['op' => 'seen', 'kind' => $kind, 'key' => $obj['key'], 'row' => $row];
            if (!empty($row['dismissed'])) continue;
            if (!$exists($row)) {
                // gone from Tripwire: removed by Tripwire's own clean-up (a Wanderer outage) -> back, quietly, through the
                // same search as a new object (pilots may have mapped it again meanwhile); removed by a user -> left gone
                // (both ways, what the push created is Tripwire's own: gone from Tripwire, it is the push's to remove from
                // Wanderer, never brought back by the import; $opts['sent']: the Wanderer ids it created)
                if (!wanderer_cleaned_up($row, $obj, $tw, $now) || isset($opts['sent'][$obj['key']])) {
                    $actions[] = ['op' => 'dismiss', 'kind' => $kind, 'key' => $obj['key'], 'row' => $row, 'obj' => $obj];
                    continue;
                }
                // (one left out of the model is never brought back)
                if ($kind === 'whsig' && isset($dropped[$obj['key']])) { $actions[] = ['op' => 'forget', 'kind' => $kind, 'key' => $obj['key'], 'row' => $row]; continue; }
                $back = $row;
                $row = null;
            }
        }
        if ($row) {
            $fields = wanderer_changed($row['state'], $obj['state']);
            $changed = $fields;
            // what a link for one system (#223, before it synced the chain around it) wrote is kept as it is: its record
            // isn't the one system's any more (its '_scope' marker cleared, the state saved as the chain has it)
            if (!$fields && isset($row['state']['_scope'])) {
                $actions[] = ['op' => 'rebase', 'kind' => $kind, 'key' => $obj['key'], 'row' => $row, 'obj' => $obj];
                continue;
            }
            // a chain name only where wanderer_name_take says so (also one way: never a blank over a pilot's name)
            if ($fields && ($kind === 'hole' || $kind === 'whsig')) $fields = wanderer_name_fields($kind, $row, $obj, $fields, $tw);
            if ($fields && !empty($opts['both'])) {
                $fields = wanderer_both_fields($kind, $row, $obj, $fields, $tw);
                // what Tripwire changed and the push couldn't send yet (Wanderer refused the write): Tripwire's value
                // stays (it goes out on a later run), not Wanderer's older one
                // (a hole: also its two signatures', which its type and side come from)
                $drop = wanderer_both_unsent_fields($opts['unsent'][$obj['key']] ?? []);
                if ($kind === 'hole') {
                    // (a signature's chain name stands for its own side only)
                    foreach (($obj['sigKeys'] ?? []) as $i => $sk) {
                        if ($sk === null) continue;
                        $sf = $opts['unsent'][(string) $sk] ?? [];
                        $drop = array_merge($drop, array_diff(wanderer_both_unsent_fields($sf), ['nameA', 'nameB']));
                        if (in_array('temporary_name', $sf, true)) $drop[] = $i === 0 ? 'nameA' : 'nameB';
                    }
                    // a system's chain name the push couldn't write ('sys:<id>', push.php): the side leading to it
                    if (isset($opts['unsent']['sys:' . $obj['b']])) $drop[] = 'nameA';
                    if (isset($opts['unsent']['sys:' . $obj['a']])) $drop[] = 'nameB';
                }
                if ($drop) $fields = array_values(array_diff($fields, $drop));
                if (!$fields) { $actions[] = ['op' => 'rebase', 'kind' => $kind, 'key' => $obj['key'], 'row' => $row, 'obj' => $obj]; continue; }
            }
            // only a chain name changed, and it isn't written: Wanderer's name is still recorded (so a later change of it
            // is one, wanderer_name_take's $old)
            if (!$fields && $changed && array_diff($changed, ['nameA', 'nameB', 'name', 'srcA', 'srcB']) === []) {
                $actions[] = ['op' => 'rebase', 'kind' => $kind, 'key' => $obj['key'], 'row' => $row, 'obj' => $obj];
                continue;
            }
            // a side's ID only inferred from an unlinked signature (wanderer_model) doesn't replace one Tripwire has
            if ($fields && $kind === 'hole' && !empty($obj['inferred'])) {
                foreach (['sigA' => 1, 'sigB' => 2] as $f => $i) {
                    $tside = $tw['sigs'][(int) ($row['ids'][$i] ?? 0)] ?? null;
                    if (!empty($obj['inferred'][$f]) && $tside && !wanderer_blank_sig($tside['signatureID'])) $fields = array_values(array_diff($fields, [$f]));
                }
            }
            if ($fields) {
                $action = ['op' => 'update', 'kind' => $kind, 'key' => $obj['key'], 'row' => $row, 'obj' => $obj, 'fields' => $fields];
                // A side that gets a signature ID a Tripwire user already scanned there as a plain signature: take that
                // signature over as the side (no second row with the same ID)
                $absorb = [];
                if ($kind === 'hole') {
                    if (in_array('sigA', $fields, true) && ($id = $plainSig($obj['a'], $obj['state']['sigA'])) !== null) $absorb['a'] = $id;
                    if (in_array('sigB', $fields, true) && ($id = $plainSig($obj['b'], $obj['state']['sigB'])) !== null) $absorb['b'] = $id;
                } elseif ($kind === 'whsig' && in_array('sig', $fields, true) && ($id = $plainSig($obj['systemID'], $obj['state']['sig'])) !== null) {
                    $absorb['a'] = $id;
                }
                if ($absorb) $action['absorb'] = $absorb;
                $actions[] = $action;
            }
            continue;
        }
        $target = null;
        $st = $obj['state'];
        if ($kind === 'hole') {
            $pair = min($obj['a'], $obj['b']) . ':' . max($obj['a'], $obj['b']);
            $best = null;
            foreach ($pairBy[$pair] ?? [] as $hid) {
                if (isset($claimedHole[$hid])) continue;
                $h = $tw['holes'][$hid];
                $sigs = [strtolower((string) ($tw['sigs'][(int) $h['initialID']]['signatureID'] ?? '')), strtolower((string) ($tw['sigs'][(int) $h['secondaryID']]['signatureID'] ?? ''))];
                $score = (int) ($st['sigA'] !== null && in_array($st['sigA'], $sigs, true)) + (int) ($st['sigB'] !== null && in_array($st['sigB'], $sigs, true));
                if ($best === null || $score > $best[1]) $best = [$hid, $score];
            }
            if ($best) { $markHole($best[0]); $target = ['hole' => $best[0]]; }
            else {
                // A signature scanned in Tripwire with the same ID (a hole whose far side isn't known yet, or a plain sig)
                foreach ([[$obj['a'], $st['sigA'], 'a'], [$obj['b'], $st['sigB'], 'b']] as [$sys, $sig, $side]) {
                    $sid = $takeSig($sys, $sig);
                    if ($sid === null) continue;
                    $hid = $holeOfSig[$sid] ?? null;
                    if ($hid !== null && isset($claimedHole[$hid])) continue;
                    if ($hid !== null) $markHole($hid);
                    $target = ['sig' => $sid, 'side' => $side, 'hole' => $hid];
                    break;
                }
            }
        } elseif ($kind === 'whsig' || $kind === 'sig') {
            $sid = $takeSig($obj['systemID'], $st['sig']);
            if ($sid !== null) {
                $hid = $holeOfSig[$sid] ?? null;
                if ($hid !== null && isset($claimedHole[$hid])) $hid = null;
                if ($hid !== null) $markHole($hid);
                $target = ['sig' => $sid, 'hole' => $hid];
            }
        } elseif ($kind === 'note') {
            // the sync's own note there for the same map (its header), let go of before (wanderer_tw_state's freeNotes):
            // taken over, not written again; another map's stays as it is
            foreach ($tw['freeNotes'][(int) $obj['systemID']] ?? [] as $nid => $head) {
                if (isset($claimedNote[$nid]) || $head !== wanderer_note_head($obj['state']['html'])) continue;
                $claimedNote[$nid] = true;
                $target = ['note' => $nid, 'origin' => 'created'];   // (the sync's own, as it was)
                break;
            }
        } elseif ($kind === 'structure') {
            foreach ($tw['structures'] as $s) {
                if (isset($claimedStructure[(int) $s['id']]) || !empty($s['gone']) || (int) $s['systemID'] !== (int) $obj['systemID']) continue;
                if ($st['typeID'] === null || (int) $s['typeID'] !== $st['typeID']) continue;
                if ($st['name'] !== '' && $s['name'] !== '' && mb_strtolower($s['name'], 'UTF-8') !== mb_strtolower($st['name'], 'UTF-8')) continue;
                $claimedStructure[(int) $s['id']] = true;
                $target = ['structure' => (int) $s['id']];
                break;
            }
        }
        if (!$target && ($kind === 'whsig' || $kind === 'sig') && isset($allSig[(int) $obj['systemID'] . ':' . strtolower((string) $st['sig'])])) {
            // Tripwire has this ID in this system already, on something another mapping (or an adoption of this run)
            // holds: no second one (re-planned on every run, so it stays skipped while that is so)
            if ($back) $actions[] = ['op' => 'forget', 'kind' => $kind, 'key' => $obj['key'], 'row' => $back];
            continue;
        }
        if ($target) {
            // taken over from a mapping that is leaving (a site that turned out to be a hole): keep that mapping's origin
            foreach ($leaving as $lrow) {
                $lids = array_map('intval', $lrow['ids']);
                if ((isset($target['sig']) && in_array((int) $target['sig'], $lids, true)) || (isset($target['hole']) && $target['hole'] !== null && in_array((int) $target['hole'], $lids, true))
                    || (isset($target['structure']) && in_array((int) $target['structure'], $lids, true))) { $target['origin'] = $lrow['origin']; break; }
            }
        }
        $action = $target ? ['op' => 'adopt', 'kind' => $kind, 'key' => $obj['key'], 'obj' => $obj, 'target' => $target]
            : ['op' => 'create', 'kind' => $kind, 'key' => $obj['key'], 'obj' => $obj];
        // both ways: a hole or signature Tripwire has already is linked as it is (Tripwire's wins; the push sends it)
        if ($target && !empty($opts['both']) && $kind !== 'structure') $action['link'] = true;
        if ($back) { $action['quiet'] = true; $action['origin'] = $back['origin']; }
        $actions[] = $action;
    }

    // Duplicates the sync made earlier (a connection's side adopted from Tripwire's hole, and the same signature again as
    // a hole of its own to "unknown"): a signature or lone wormhole signature the sync CREATED whose Tripwire signature
    // has the ID of another one in the same system, which another mapping or this run's adoptions hold, is removed (the
    // mapping with it; the next run then skips it, above). Never what the sync adopted (pilots'), never a hole's side.
    // Two created duplicates of each other only: the first key stays. Not counted for the holds (nothing went missing).
    $heal = [];
    $healCand = [];   // mapping key => its own Tripwire signature id
    foreach ($desired as $mk => [$kind, $obj]) {
        $row = $mapping[$mk] ?? null;
        if (!$row || ($kind !== 'whsig' && $kind !== 'sig') || ($row['origin'] ?? '') !== 'created' || !empty($row['dismissed']) || !$exists($row)) continue;
        $own = (int) ($row['ids'][$kind === 'whsig' ? 1 : 0] ?? 0);
        if (isset($tw['sigs'][$own]) && !wanderer_blank_sig($tw['sigs'][$own]['signatureID'])) $healCand[$mk] = $own;
    }
    $candOf = array_flip($healCand);
    foreach ($healCand as $mk => $own) {
        $row = $mapping[$mk];
        $s = $tw['sigs'][$own];
        $mine = $row['kind'] === 'whsig' ? [(int) ($row['ids'][1] ?? 0), (int) ($row['ids'][2] ?? 0)] : [(int) $row['ids'][0]];
        foreach ($allSig[(int) $s['systemID'] . ':' . strtolower($s['signatureID'])] ?? [] as $other) {
            if (in_array($other, $mine, true) || !isset($claimedSig[$other])) continue;
            if (isset($candOf[$other]) && strcmp((string) $candOf[$other], (string) $mk) > 0) continue;
            $heal[$mk] = $row;
            break;
        }
    }
    if ($heal) {
        $actions = array_values(array_filter($actions, function ($a) use ($heal) { return !isset($heal[$a['kind'] . ':' . $a['key']]); }));
    }

    // Gone from Wanderer: remove what the sync created or adopted (unless something else adopted it just now), but only
    // once it was missing from two snapshots in a row; removals that look like a broken answer are held (WANDERER_HOLD_*)
    $pending = [];
    foreach ($leaving as $mk => $row) {
        // pruned off the chain around one system (a cut on either side, wanderer_scope_pruned): removed below as
        // one gone from Wanderer, whatever its origin and also both ways (#226)
        // (... or a signature gone from the map whose Tripwire side is in a pruned system: both ways, the push took it off
        // as solo in the same run, wanderer_push_drop_solo; removed, not let go of)
        $ownSig = $row['kind'] === 'sig' ? (int) ($row['ids'][0] ?? 0) : ($row['kind'] === 'whsig' ? (int) ($row['ids'][1] ?? 0) : 0);
        // (... or one whose Tripwire side is in a system gone from the map altogether: Wanderer's clean-up of a system the
        // cut left with no connection, or a Wanderer user's delete; not the mask's home. The map decides.)
        $ownSys = $ownSig ? (int) ($tw['sigs'][$ownSig]['systemID'] ?? 0) : 0;
        $offMap = $ownSys && isset($model['mapSystems']) && !isset($model['mapSystems'][$ownSys]) && $ownSys !== (int) ($model['maskHome'] ?? 0);
        $pruned = !empty($opts['scope']) && empty($model['scopeUnsure']) && !empty($model['scopeOnMap'])
            && (isset($prunedSet[$mk]) || isset($prunedSys[$ownSys]) || $offMap);
        // a link for the chain around one system ($opts['scope'], wanderer/scope.php): a dismissed record of what the map
        // still has outside the chain (a pilot deleted it in Tripwire) is kept as it is, so the delete stays respected if
        // that part of the chain comes back, as on the whole chain while Wanderer lists it
        // (not a signature in a system with no connection: let go of as on the whole chain, below)
        if (!empty($opts['scope']) && !empty($row['dismissed']) && isset($model['outside'][$mk])
            && !(in_array($row['kind'], ['sig', 'whsig'], true) && isset($model['soloSys'][$row['key']]))) continue;
        // ... whose root is gone from the map
        // (Wanderer's clean-up of an unlocked system with no connection, or a Wanderer user): there is no chain to tell
        // what left it, so everything is let go of (missing first), never removed
        if (!empty($opts['scope']) && isset($model['scopeOnMap']) && !$model['scopeOnMap']) {
            $actions[] = ['op' => (int) ($row['missing'] ?? 0) < 1 ? 'miss' : 'forget', 'kind' => $row['kind'], 'key' => $row['key'], 'row' => $row];
            continue;
        }
        // ... with no wormhole connection in the answer at all (Wanderer lists [] on its own errors) the chain can't be
        // told: what is outside it is kept as it is, as the whole chain keeps its rows then
        if (!empty($opts['scope']) && isset($model['outside'][$mk]) && !empty($model['scopeUnsure'])) continue;
        // ... outside the chain in a system that isn't pruned (the mask's home, or one Wanderer users locked): let go of
        // (missing first), never removed
        if (!empty($opts['scope']) && isset($model['outside'][$mk]) && !$pruned) {
            $actions[] = ['op' => (int) ($row['missing'] ?? 0) < 1 ? 'miss' : 'forget', 'kind' => $row['kind'], 'key' => $row['key'], 'row' => $row];
            continue;
        }
        $still = !empty($row['dismissed']) ? false : $exists($row);
        $taken = false;
        if ($still) {
            $ids = $row['ids'];
            if ($row['kind'] === 'hole' || $row['kind'] === 'whsig') $taken = isset($claimedHole[(int) $ids[0]]);
            elseif ($row['kind'] === 'sig') $taken = isset($claimedSig[(int) $ids[0]]);
            elseif ($row['kind'] === 'structure') $taken = isset($claimedStructure[(int) $ids[0]]);
        }
        // its system has no connection on the map any more (wanderer_model 'solo'), or it is gone from the map while its
        // Tripwire signature is in a system with no connection there (the push removed it as solo, wanderer_push_drop_solo;
        // or a Wanderer user did, in a system that isn't synced): let go of once that is so in two snapshots in a row;
        // Tripwire keeps it as it is (not counted for the holds: nothing is removed)
        // (a sig row's Tripwire signature is ids[0]; a whsig row's, the side in Wanderer's system, ids[1])
        $own = $row['kind'] === 'sig' ? (int) ($row['ids'][0] ?? 0) : ($row['kind'] === 'whsig' ? (int) ($row['ids'][1] ?? 0) : 0);
        // (not on an answer without any wormhole connection: taken as before, there only what the push itself took off
        // as solo is let go of, $opts['soloRemoved'] below)
        $soloSys = $own && $still && isset($tw['sigs'][$own]) && $model['connected']
            && !isset($model['connected'][(int) $tw['sigs'][$own]['systemID']]);
        // both ways, the push took it off the map this run, its system having no connection any more: let go of now
        if (($row['kind'] === 'sig' || $row['kind'] === 'whsig') && $still && isset($opts['soloRemoved'][(string) $row['key']]) && !$pruned) {
            $actions[] = ['op' => 'forget', 'kind' => $row['kind'], 'key' => $row['key'], 'row' => $row];
            continue;
        }
        if (($row['kind'] === 'sig' || $row['kind'] === 'whsig') && (isset($model['solo'][$row['key']]) || $soloSys) && !$pruned) {
            $actions[] = ['op' => (int) ($row['missing'] ?? 0) < 1 ? 'miss' : 'forget', 'kind' => $row['kind'], 'key' => $row['key'], 'row' => $row];
            continue;
        }
        $why = $row['kind'] === 'whsig' ? ($dropped[$row['key']]['why'] ?? null) : null;
        if ($why !== null) {
            // still on the map, left out on purpose (wanderer_model: a connection's side, or not known which side): what
            // the sync created for it is removed now (the duplicate hole to "unknown"; for 'ambiguous' only while its far
            // side is as the sync left it, not a system a pilot set), anything else is only forgotten
            $far = $tw['sigs'][(int) ($row['ids'][2] ?? 0)] ?? null;
            // (not one a link for one system wrote, '_scope': that one was no duplicate, it is let go of)
            if ($still && !$taken && ($row['origin'] ?? '') === 'created' && empty($row['state']['_scope'])
                && ($why === 'paired' || ($far && (int) $far['systemID'] === (int) ($row['state']['dest'] ?? -1)))) $heal[$mk] = $row;
            else $actions[] = ['op' => 'forget', 'kind' => $row['kind'], 'key' => $row['key'], 'row' => $row];
            continue;
        }
        if ($taken) { $actions[] = ['op' => 'forget', 'kind' => $row['kind'], 'key' => $row['key'], 'row' => $row]; continue; }
        // another linked map of the mask still has it ($opts['kept'], wanderer_kept_by_other): this link only lets go of it
        // once missing from two snapshots, as a removal (removes nothing, so not counted for the holds)
        if ($still && !empty($opts['kept']) && ($opts['kept'])($row)) {
            $actions[] = ['op' => (int) ($row['missing'] ?? 0) < 1 ? 'miss' : 'forget', 'kind' => $row['kind'], 'key' => $row['key'], 'row' => $row];
            continue;
        }
        // a wormhole signature a link for one system wrote (#223, '_scope') that the chain doesn't have any more (its
        // connection took another Tripwire hole): let go of, never removed
        if ($still && $row['kind'] === 'whsig' && !empty($row['state']['_scope'])) {
            $actions[] = ['op' => (int) ($row['missing'] ?? 0) < 1 ? 'miss' : 'forget', 'kind' => $row['kind'], 'key' => $row['key'], 'row' => $row];
            continue;
        }
        $pending[] = ['then' => $still ? 'delete' : 'forget', 'row' => $row, 'missing' => (int) ($row['missing'] ?? 0),
            'since' => (int) ($row['missingSince'] ?? 0) ?: $now];
    }
    if ($mapping && (int) ($model['stats']['systems'] ?? 0) === 0) {
        return [['op' => 'hold', 'kind' => 'map', 'key' => 'empty', 'count' => count($pending), 'releaseAt' => null]];   // nothing else either
    }
    $act = function ($p, $op) { return ['op' => $op, 'then' => $p['then'], 'kind' => $p['row']['kind'], 'key' => $p['row']['key'], 'row' => $p['row']]; };
    $kept = count(array_filter($mapping, function ($r) { return empty($r['dismissed']); }));
    $deletes = array_values(array_filter($pending, function ($p) { return $p['then'] === 'delete'; }));
    // no signatures at all while signatures the sync keeps would go: as suspicious as a big share
    $sigsGone = (int) ($model['stats']['signatures'] ?? 1) === 0
        && array_filter($deletes, function ($p) { return in_array($p['row']['kind'], ['sig', 'whsig'], true); });
    $big = count($deletes) >= WANDERER_HOLD_MIN && count($deletes) > WANDERER_HOLD_SHARE * $kept;
    if (($big || $sigsGone) && !(!empty($opts['approve']) && count($deletes) <= (int) $opts['approve'])) {
        $held = 0;
        $releaseAt = 0;
        foreach ($pending as $p) {
            // held, but still counted: the same objects missing long enough is a real change (WANDERER_HOLD_RUNS / _SECONDS)
            if ($p['missing'] + 1 >= WANDERER_HOLD_RUNS && $p['since'] <= $now - WANDERER_HOLD_SECONDS) { $actions[] = $act($p, $p['then']); continue; }
            $actions[] = $act($p, 'miss');
            if ($p['then'] === 'delete') { $held++; $releaseAt = max($releaseAt, $p['since'] + WANDERER_HOLD_SECONDS); }
        }
        if ($held) $actions[] = ['op' => 'hold', 'kind' => 'map', 'key' => $big ? 'share' : 'sigs', 'count' => $held, 'releaseAt' => $releaseAt];
    } elseif (!empty($opts['approve']) && ($big || $sigsGone)) {
        foreach ($pending as $p) $actions[] = $act($p, $p['then']);   // approved by a mask admin: now
    } else {
        foreach ($pending as $p) $actions[] = $act($p, $p['missing'] < 1 ? 'miss' : $p['then']);
    }
    foreach ($heal as $row) $actions[] = ['op' => 'delete', 'then' => 'delete', 'kind' => $row['kind'], 'key' => $row['key'], 'row' => $row, 'heal' => true];
    // Deletes last: a signature that becomes part of a hole is taken over (adopt) before its old mapping is looked at
    usort($actions, function ($x, $y) {
        $order = ['forget' => 0, 'dismiss' => 0, 'seen' => 0, 'miss' => 0, 'hold' => 0, 'rebase' => 0, 'adopt' => 1, 'update' => 2, 'create' => 3, 'delete' => 4];
        return $order[$x['op']] - $order[$y['op']];
    });
    return $actions;
}
