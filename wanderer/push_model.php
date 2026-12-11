<?php
// Fork-owned: Wanderer push (Tripwire -> Wanderer), the pure part (no database, no network; tests:
// wanderer/tests/wanderer_push_model_test.php). See wanderer/wanderer.inc.php for the two directions.
//
// wanderer_push_desired() turns the mask's Tripwire rows (signatures, wormholes) into what the Wanderer map should have,
// each object under a natural key that stays the same from run to run:
//   systems  key = solar system id         a system a connection or signature needs on the map
//   conns    key = "low:high" system ids   a wormhole connection (Wanderer keeps one per pair of systems)
//   sigs     key = "system:abc123"         a signature (Wanderer keeps one per signature ID in a system)
// wanderer_push_index() reads the Wanderer map's snapshot (the same GETs as the import), and wanderer_push_plan()
// compares the two with what earlier runs pushed (fork_wanderer_pushed) and says what to write. wanderer/push.php does it.
//
// Rules (as the import's, the other way round): only fields Tripwire changed are written, so an edit made in Wanderer
// stays until Tripwire changes the same field; only what the push wrote or found is ever removed from Wanderer, once it is
// gone from Tripwire; something the push wrote that a Wanderer user deletes stays deleted while Tripwire keeps it.
// No solo systems (wanderer_push_drop_solo): a system with no wormhole connection is not synced, so a signature goes out
// only where its system is an end of a connection the push keeps or of a wormhole connection on the Wanderer map. A
// system the push added that nothing stands on any more is removed from the map once it is bare (no connection or
// signature left, nobody marked it); any other system is only forgotten. Where the push puts the systems it adds:
// wanderer/push_layout.php.

require_once(__DIR__ . '/model.php');

// Tripwire signature type -> Wanderer group (as the game client pastes it in English)
const WANDERER_PUSH_GROUP = ['combat' => 'Combat Site', 'data' => 'Data Site', 'relic' => 'Relic Site', 'ore' => 'Ore Site',
    'gas' => 'Gas Site', 'wormhole' => 'Wormhole', 'unknown' => ''];
const WANDERER_PUSH_KIND = 'Cosmic Signature';
// Hole size by max jump mass (kg) -> Wanderer ship_size_type (0 frigate, 1 medium, 2 large, 3 freighter, 4 capital), the
// classes of api/v1.inc.php (api_v1_size); Tripwire's size-only dummy types too
const WANDERER_PUSH_SIZES = [[5000000, 0], [62000000, 1], [410000000, 2], [1000000000, 3]];
const WANDERER_PUSH_SIZE_DUMMY = ['SML' => 0, 'MED' => 1, 'LRG' => 2, 'XLG' => 4];
const WANDERER_PUSH_EOL_1H = 3600;           // a critical hole with less than this left is "< 1 h" (time_status 1), else "< 4 h" (2)
const WANDERER_PUSH_MISSING_RUNS = 2;        // a pushed object Wanderer no longer has is left alone after this many snapshots
const WANDERER_PUSH_ATTEMPTS = 5;            // a create Wanderer never shows is given up after this many runs
const WANDERER_PUSH_MISSING_SHARE = 0.5;     // more than this share of the pushed signatures gone at once (and at least
const WANDERER_PUSH_MISSING_MIN = 3;         // this many): taken as a broken answer (Wanderer lists [] on its own errors)
// A signature's fields Wanderer replaces with nothing when a write leaves them out (its upsert sets every field it
// parses): an adopt sends Wanderer's own value where Tripwire has none, and every write sends temporary_name back
const WANDERER_PUSH_KEEP = ['name', 'description', 'type', 'group', 'custom_info', 'temporary_name', 'linked_system_id'];

/** A system Wanderer can hold (k-space, w-space, Pochven); Tripwire's generic far sides (class indexes) are not */
function wanderer_push_real_system($id) {
    $id = (int) $id;
    return $id >= 30000000 && $id < 33000000;
}

/** "abc123" -> "ABC-123" (Wanderer's eve_id), null when it isn't a full signature ID */
function wanderer_push_eve_id($signatureID) {
    $id = wanderer_sig_id($signatureID);
    return $id === null ? null : strtoupper(substr($id, 0, 3)) . '-' . substr($id, 3);
}

/** A hole type that names a real wormhole (not K162, not '????' or a size-only dummy), upper case, or null */
function wanderer_push_real_type($type) {
    $code = wanderer_hole_code($type);
    return $code !== null && $code !== 'K162' ? $code : null;
}

/** Wanderer ship_size_type of a Tripwire hole type, or null when unknown. $holeTypes: code => ['jump' => kg] */
function wanderer_push_ship_size($type, array $holeTypes) {
    $t = strtoupper(trim((string) $type));
    if (isset(WANDERER_PUSH_SIZE_DUMMY[$t])) return WANDERER_PUSH_SIZE_DUMMY[$t];
    $code = wanderer_push_real_type($t);
    $jump = $code !== null ? (float) ($holeTypes[$code]['jump'] ?? 0) : 0;
    if ($jump <= 0) return null;
    foreach (WANDERER_PUSH_SIZES as [$max, $size]) if ($jump <= $max) return $size;
    return 4;
}

/**
 * Wanderer time_status of a Tripwire hole: critical -> 2 (< 4 h) or 1 (< 1 h left); stable -> the shortest of Wanderer's
 * bands that is still at least the life Tripwire has left (6 48 h, 5 24 h, 4 16 h, 3 4.5 h), 0 (Wanderer's "normal")
 * when Tripwire doesn't know. Wanderer counts a band down from when it was set and steps it down on its own (to EOL in
 * the end): "normal" is 24 h from then, so a hole with longer to live would turn EOL in Wanderer early (and, both ways,
 * come back to Tripwire as EOL). A band only changes when Tripwire's life left crosses into the next one.
 */
function wanderer_push_time_status($life, $lifeLeft, $now) {
    $left = $lifeLeft ? strtotime((string) $lifeLeft) : false;
    if ($life === 'critical') return $left !== false && $left - $now < WANDERER_PUSH_EOL_1H ? 1 : 2;
    if ($left === false) return 0;
    $s = $left - $now;
    return $s > 86400 ? 6 : ($s > 57600 ? 5 : ($s > 16200 ? 4 : 3));
}

/**
 * A signature's custom_info as the push writes it: Wanderer's ($have, a JSON text) with only the destination class
 * Tripwire knows ($mine: {"destType"|"k162Type": class}, or null: none) put in. Wanderer keeps more there (a lone
 * wormhole signature's time_status and mass_status, which the import reads): replacing it all lost them. Null when empty.
 */
function wanderer_push_info($mine, $have) {
    $out = is_string($have) ? json_decode($have, true) : null;
    if (!is_array($out)) $out = [];
    unset($out['destType'], $out['k162Type']);
    $add = is_string($mine) ? json_decode($mine, true) : null;
    if (is_array($add)) $out = $add + $out;
    return $out ? json_encode($out) : null;
}

/** Whether writing $mine (wanderer_push_info) would leave Wanderer's custom_info as it is */
function wanderer_push_info_same($mine, $have) {
    $theirs = is_string($have) ? json_decode($have, true) : null;
    $merged = wanderer_push_info($mine, $have);
    return (is_array($theirs) ? $theirs : []) == ($merged === null ? [] : json_decode($merged, true));
}

/**
 * A push run's problem for the link's status ('' when none): $held (the answer had no systems), $errors (writes that
 * failed), $sigsHeld (signatures missing at once, held), $pruneHeld (systems pruned off the chain around one system,
 * held as a big share, #226).
 */
function wanderer_push_problem($held, $errors, $sigsHeld, $pruneHeld) {
    $wait = WANDERER_HOLD_RUNS . ' checks and ' . (WANDERER_HOLD_SECONDS / 60) . ' minutes';
    if ($held) return 'Wanderer returned no systems; not changing anything (if the map really is empty, disconnect and link it again)';
    if ($errors) return $errors . ' change(s) could not be written; see the server log';
    if ($sigsHeld) return 'Wanderer did not list ' . $sigsHeld . ' of the signatures it had; not taking them as deleted yet (only once they stay missing for ' . $wait . ')';
    if ($pruneHeld) return $pruneHeld . ' system(s) fell off the chain; removing them from the map only once that stays so for ' . $wait . ' (many at once)';
    return '';
}

/** Whether a Wanderer time_status is a stable band (not EOL: 1 and 2) */
function wanderer_push_stable_band($status) {
    return in_array((int) $status, [0, 3, 4, 5, 6], true);
}

/**
 * What Tripwire changed that isn't on the Wanderer map yet (a write refused or left for the next run), after a push:
 * [Wanderer id => [push fields]]. $mapping: wanderer_push_mapping() as it is now. Fields as the plan writes them (a value
 * Wanderer has already, or a band it doesn't send, isn't one).
 */
function wanderer_push_unsent(array $desired, array $mapping, array $w) {
    $out = [];
    foreach (['conns' => 'conn', 'sigs' => 'sig'] as $list => $kind) {
        foreach ($desired[$list] as $key => $obj) {
            $row = $mapping[$kind . ':' . $key] ?? null;
            $there = $w[$list][$key] ?? null;
            if (!$row || !$there || $row['dismissed'] || $there['id'] === '') continue;
            $plan = wanderer_push_plan(['conns' => $kind === 'conn' ? [$key => $obj] : [], 'sigs' => $kind === 'sig' ? [$key => $obj] : []],
                [$kind . ':' . $key => $row], ['systems' => $w['systems'], 'conns' => $kind === 'conn' ? [$key => $there] : [], 'others' => [],
                    'links' => [], 'sigs' => $kind === 'sig' ? [$key => $there] : []], null, ['both' => true, 'keepSolo' => true]);
            foreach ($plan as $a) if ($a['op'] === 'update' && $a['key'] === $key) $out[(string) $there['id']] = $a['fields'];
        }
    }
    return $out;
}

/** Wanderer mass_status: 0 stable, 1 destab, 2 critical */
function wanderer_push_mass_status($mass) {
    return $mass === 'critical' ? 2 : ($mass === 'destab' ? 1 : 0);
}

/** Wanderer's destType / k162Type value of a Tripwire generic far side (genericSystemTypes index), or null */
function wanderer_push_dest($generic) {
    static $flip = null;
    if ($flip === null) $flip = array_flip(WANDERER_DEST_GENERIC);
    return $flip[(int) $generic] ?? null;
}

/**
 * What the Wanderer map should have for these Tripwire rows. $sigs: [id => ['id', 'signatureID', 'systemID', 'type', 'name',
 * 'lifeLeft']]; $holes: [id => ['id', 'initialID', 'secondaryID', 'type', 'parent', 'life', 'mass']]; $holeTypes: code =>
 * ['jump' => kg] (api/wormhole-types.json). Returns ['systems' => [id => true], 'conns' => [key => obj], 'sigs' => [key =>
 * obj], 'stats' => [...], 'tw' => ["conn:key" | "sig:key" => ['hole' | 'sig', Tripwire id]]]; an object is ['key', ..., 'state' => the fields written to Wanderer (null: not known, not sent)].
 */
function wanderer_push_desired(array $sigs, array $holes, array $holeTypes, $now) {
    $out = ['systems' => [], 'conns' => [], 'sigs' => [], 'names' => [], 'stats' => ['holes' => 0, 'signatures' => 0, 'skipped' => 0], 'tw' => []];
    $inHole = [];
    ksort($holes);   // the oldest hole wins where two share a pair of systems or a signature
    foreach ($holes as $h) {
        $sa = $sigs[(int) $h['initialID']] ?? null;
        $sb = $sigs[(int) $h['secondaryID']] ?? null;
        if (!$sa || !$sb) continue;
        $inHole[(int) $sa['id']] = $inHole[(int) $sb['id']] = true;
        // a side whose system isn't filled in yet is NULL in Tripwire: not known (0 would be the class index of null-sec)
        $a = $sa['systemID'] === null || $sa['systemID'] === '' ? null : (int) $sa['systemID'];
        $b = $sb['systemID'] === null || $sb['systemID'] === '' ? null : (int) $sb['systemID'];
        $real = wanderer_push_real_type($h['type']);
        $parent = in_array($h['parent'], ['initial', 'secondary'], true) ? $h['parent'] : null;
        if (wanderer_push_real_system($a) && wanderer_push_real_system($b) && $a !== $b) {
            $key = min($a, $b) . ':' . max($a, $b);
            if (!isset($out['conns'][$key])) {
                $out['stats']['holes']++;
                $from = $parent === 'secondary' ? $b : $a;   // the side the hole is on (its real type), Wanderer's source
                $out['conns'][$key] = ['key' => $key, 'source' => $from, 'target' => $from === $a ? $b : $a, 'state' => [
                    'mass_status' => wanderer_push_mass_status($h['mass']),
                    'time_status' => wanderer_push_time_status($h['life'], $sa['lifeLeft'] ?? null, $now),
                    'ship_size_type' => wanderer_push_ship_size($h['type'], $holeTypes),
                    'wormhole_type' => $real,
                ]];
                $out['systems'][$a] = $out['systems'][$b] = true;
                $out['tw']['conn:' . $key] = ['hole', (int) $h['id']];
                // the chain names of its sides, by the system each leads to (also a side with no signature ID yet; of
                // two holes between the same systems, the connection's own, the older: wanderer_push_names)
                foreach ([[$sa, $b], [$sb, $a]] as [$s, $to]) {
                    $n = wanderer_name($s['name'] ?? '', WANDERER_NAME_MAX);
                    if ($n !== null) $out['names'][$key][$to] = $n;
                }
            }
        }
        foreach ([[$sa, $b, 'initial'], [$sb, $a, 'secondary']] as [$s, $other, $side]) {
            $sys = (int) $s['systemID'];
            $eve = wanderer_push_eve_id($s['signatureID']);
            if (!wanderer_push_real_system($sys) || $eve === null) { $out['stats']['skipped']++; continue; }
            $key = $sys . ':' . wanderer_sig_id($s['signatureID']);
            if (isset($out['sigs'][$key])) continue;
            // the real type on the side it was scanned, K162 on the other; side not known: no type
            $type = null;
            if ($real !== null && $parent !== null) $type = $parent === $side ? $real : 'K162';
            $info = null;
            if ($other !== null && !wanderer_push_real_system($other) && ($dest = wanderer_push_dest($other)) !== null) {
                // (the K162 side: also when the type isn't known, from which side the hole is on)
                $info = json_encode([$parent !== null && $parent !== $side ? 'k162Type' : 'destType' => $dest]);
            }
            $name = wanderer_clip($s['name'] ?? '', 100);
            $out['sigs'][$key] = ['key' => $key, 'systemID' => $sys, 'state' => [
                'eve_id' => $eve, 'kind' => WANDERER_PUSH_KIND, 'group' => 'Wormhole', 'name' => '', 'type' => $type,
                'description' => $name === '' ? null : $name,
                'linked_system_id' => wanderer_push_real_system($other) && $other !== $sys ? $other : null,
                'custom_info' => $info,
                // the chain name (model.php "Chain names"), as Wanderer's temporary name
                'temporary_name' => wanderer_name($s['name'] ?? '', WANDERER_NAME_MAX),
            ]];
            $out['tw']['sig:' . $key] = ['sig', (int) $s['id']];
            $out['systems'][$sys] = true;
            $out['stats']['signatures']++;
        }
    }
    ksort($sigs);
    foreach ($sigs as $s) {
        if (isset($inHole[(int) $s['id']])) continue;
        $sys = (int) $s['systemID'];
        $eve = wanderer_push_eve_id($s['signatureID']);
        if (!wanderer_push_real_system($sys) || $eve === null) { $out['stats']['skipped']++; continue; }
        $key = $sys . ':' . wanderer_sig_id($s['signatureID']);
        if (isset($out['sigs'][$key])) continue;
        $group = WANDERER_PUSH_GROUP[$s['type']] ?? '';
        $name = wanderer_clip($s['name'] ?? '', 100);
        $out['sigs'][$key] = ['key' => $key, 'systemID' => $sys, 'state' => [
            'eve_id' => $eve, 'kind' => WANDERER_PUSH_KIND, 'group' => $group,
            // a site's name is its Wanderer name; a lone wormhole signature's (a chain label) goes in the description
            'name' => $group === 'Wormhole' ? '' : $name, 'type' => null,
            'description' => $group === 'Wormhole' && $name !== '' ? $name : null, 'linked_system_id' => null, 'custom_info' => null,
        ] + ($group === 'Wormhole' ? ['temporary_name' => wanderer_name($s['name'] ?? '', WANDERER_NAME_MAX)] : [])];
        $out['tw']['sig:' . $key] = ['sig', (int) $s['id']];
        $out['systems'][$sys] = true;
        $out['stats']['signatures']++;
    }
    ksort($out['systems']);
    return $out;
}

/**
 * A wormhole signature whose far side Tripwire doesn't know (Unknown, or only a class: e.g. a connection's side a link
 * for one system brought in, #223): Wanderer's link along a connection the map has is kept, never sent as
 * null (Tripwire not knowing where it leads takes nothing away from Wanderer). $w: wanderer_push_index().
 */
function wanderer_push_keep_links(array $desired, array $w) {
    foreach ($desired['sigs'] as $key => $s) {
        $sys = (int) $s['systemID'];
        $theirs = (int) ($w['sigs'][$key]['have']['linked_system_id'] ?? 0);
        if (!$theirs || ($s['state']['group'] ?? null) !== 'Wormhole' || !array_key_exists('linked_system_id', $s['state']) || $s['state']['linked_system_id'] !== null) continue;
        if (!isset($w['conns'][min($sys, $theirs) . ':' . max($sys, $theirs)])) continue;
        $desired['sigs'][$key]['state']['linked_system_id'] = $theirs;
    }
    return $desired;
}

/**
 * The Wanderer map as the push needs it, from the snapshot ($systems: answer of /systems, $signatures: answer of
 * /signatures). Returns ['systems' => [id => ['marked' => bool (a Wanderer user marked it: locked, status, tag, name,
 * labels, description)]], 'conns' => ["low:high" => ['id', 'source', 'target', 'have' => its fields as Wanderer has them
 * now]] (wormhole connections), 'others' =>
 * ["low:high" => true] (gates, jump bridges: other connection types), 'links' => [system id => number of connections of
 * any type], 'sigs' => ["system:abc123" => ['id', 'have' => the fields as Wanderer has them now]], 'sigsAt' => [system
 * id => number of signatures there, also ones with an ID Tripwire can't take], 'pos' => [system id =>
 * [x, y]] (where the map shows it: position_x / position_y, the top left of its box, in px; only when both are numbers),
 * 'home' => the system marked Home (status 8; of several, the lowest id, whatever the answer's order) or null].
 */
function wanderer_push_index(array $systems, array $signatures) {
    $data = wanderer_data($systems);
    $out = ['systems' => [], 'conns' => [], 'others' => [], 'links' => [], 'sigs' => [], 'sigsAt' => [], 'pos' => [], 'home' => null];
    foreach ((isset($data['systems']) && is_array($data['systems']) ? $data['systems'] : []) as $s) {
        if (!is_array($s)) continue;
        $id = (int) ($s['solar_system_id'] ?? 0);
        if (!wanderer_push_real_system($id) || (array_key_exists('visible', $s) && $s['visible'] === false)) continue;
        $custom = trim((string) ($s['custom_name'] ?? ''));
        $marked = !empty($s['locked']) || (int) ($s['status'] ?? 0) !== 0 || trim((string) ($s['tag'] ?? '')) !== ''
            || ($custom !== '' && $custom !== (string) ($s['original_name'] ?? '')) || trim((string) ($s['temporary_name'] ?? '')) !== ''
            || trim((string) ($s['description'] ?? '')) !== '' || wanderer_labels($s['labels'] ?? '') !== [];
        // (tname: its temporary name; markedOther: marked by anything else, for a name the push set, wanderer_push_names_unmark)
        $tname = wanderer_name($s['temporary_name'] ?? '', 100);
        $out['systems'][$id] = ['marked' => $marked, 'locked' => !empty($s['locked']), 'tname' => $tname, 'markedOther' => $marked && ($tname === null || !empty($s['locked']) || (int) ($s['status'] ?? 0) !== 0
            || trim((string) ($s['tag'] ?? '')) !== '' || ($custom !== '' && $custom !== (string) ($s['original_name'] ?? ''))
            || trim((string) ($s['description'] ?? '')) !== '' || wanderer_labels($s['labels'] ?? '') !== [])];
        if (is_numeric($s['position_x'] ?? null) && is_numeric($s['position_y'] ?? null)) $out['pos'][$id] = [(int) round($s['position_x']), (int) round($s['position_y'])];
        if ((int) ($s['status'] ?? 0) === 8 && ($out['home'] === null || $id < $out['home'])) $out['home'] = $id;
    }
    foreach ((isset($data['connections']) && is_array($data['connections']) ? $data['connections'] : []) as $c) {
        if (!is_array($c)) continue;
        $a = (int) ($c['solar_system_source'] ?? 0);
        $b = (int) ($c['solar_system_target'] ?? 0);
        if (!$a || !$b || $a === $b) continue;
        $out['links'][$a] = ($out['links'][$a] ?? 0) + 1;
        $out['links'][$b] = ($out['links'][$b] ?? 0) + 1;
        if ((int) ($c['type'] ?? 0) !== WANDERER_CONN_WORMHOLE) { $out['others'][min($a, $b) . ':' . max($a, $b)] = true; continue; }
        $have = [];
        foreach (['mass_status', 'time_status', 'ship_size_type', 'wormhole_type'] as $k) if (isset($c[$k]) && (is_string($c[$k]) || is_int($c[$k])) && $c[$k] !== '') $have[$k] = $c[$k];
        $out['conns'][min($a, $b) . ':' . max($a, $b)] = ['id' => (string) ($c['id'] ?? ''), 'source' => $a, 'target' => $b, 'have' => $have];
    }
    foreach (wanderer_data($signatures) as $s) {
        if (!is_array($s) || !empty($s['deleted'])) continue;
        $sys = (int) ($s['solar_system_id'] ?? 0);
        if ($sys) $out['sigsAt'][$sys] = ($out['sigsAt'][$sys] ?? 0) + 1;
        $sid = wanderer_sig_id($s['eve_id'] ?? '');
        if ($sid === null || !$sys) continue;
        $have = [];
        foreach (WANDERER_PUSH_KEEP as $k) if (isset($s[$k]) && (is_string($s[$k]) || is_int($s[$k])) && $s[$k] !== '') $have[$k] = $s[$k];
        $out['sigs'][$sys . ':' . $sid] = ['id' => (string) ($s['id'] ?? ''), 'have' => $have];
    }
    return $out;
}

/**
 * Whether a Wanderer user moved a system the push placed: it isn't where the push put it ($state: its mapping state,
 * ['x', 'y'] from wanderer_push_layout). One added before the layout (no record): where Wanderer put it is a spot of its
 * own grid (180 x 75 px from 0,0), anywhere else a Wanderer user dragged it. $pos: [x, y] on the map now, or null.
 */
function wanderer_push_dragged(array $state, ?array $pos) {
    if ($pos === null) return false;
    if (isset($state['x'], $state['y'])) return [(int) $state['x'], (int) $state['y']] !== $pos;
    return $pos[0] % 180 !== 0 || $pos[1] % 75 !== 0;
}

/**
 * No solo systems: a system with no wormhole connection is not synced. Leaves out of $desired the signatures whose system
 * is neither an end of a connection Tripwire has ($desired's conns; not one a Wanderer user deleted, 'dismissed', nor one
 * in $opts['gone'], nor one Wanderer has as a gate or jump bridge) nor an end of a wormhole connection on the Wanderer
 * map that stays (not one the push removes this run: its mapping row, not dismissed, gone from Tripwire and not
 * protected). A gate or jump bridge doesn't count. Returns [$desired without them (stats: 'signatures' lowered, 'solo' =
 * how many were left out), ["sig:key" => true] (the keys left out)]. $mapping, $w, $opts: as wanderer_push_plan's.
 */
function wanderer_push_drop_solo(array $desired, array $mapping, array $w, array $opts = []) {
    $anchor = [];
    foreach ($desired['conns'] as $key => $c) {
        // (not one a Wanderer user deleted while Tripwire keeps the hole, or one the import knows is gone from the map)
        if (!empty($mapping['conn:' . $key]['dismissed']) || isset($opts['gone']['conn:' . $key])) continue;
        // (nor one the push leaves alone because Wanderer users have a gate or jump bridge there: a gate doesn't count)
        if (isset($w['others'][$key]) && !isset($w['conns'][$key])) continue;
        $anchor[(int) $c['source']] = $anchor[(int) $c['target']] = true;
    }
    foreach ($w['conns'] ?? [] as $key => $c) {
        $row = $mapping['conn:' . $key] ?? null;
        if ($row && empty($row['dismissed']) && !isset($desired['conns'][$key]) && !isset($opts['protect']['conn:' . $key])) continue;
        $anchor[(int) $c['source']] = $anchor[(int) $c['target']] = true;
    }
    // (the root of a link for the chain around one system is synced with no connection too, wanderer/scope.php)
    if (!empty($opts['scope'])) $anchor[(int) $opts['scope']] = true;
    $solo = [];
    $desired['stats']['solo'] = 0;
    foreach ($desired['sigs'] as $key => $s) {
        if (isset($anchor[(int) $s['systemID']])) continue;
        $solo['sig:' . $key] = true;
        unset($desired['sigs'][$key], $desired['tw']['sig:' . $key]);
        $desired['stats']['signatures']--;
        $desired['stats']['solo']++;
    }
    $systems = [];
    foreach ($desired['conns'] as $c) $systems[(int) $c['source']] = $systems[(int) $c['target']] = true;
    foreach ($desired['sigs'] as $s) $systems[(int) $s['systemID']] = true;
    ksort($systems);
    $desired['systems'] = $systems;
    return [$desired, $solo];
}

/**
 * What to write. $desired: wanderer_push_desired(); $mapping: rows of fork_wanderer_pushed ("kind:key" => ['kind', 'key',
 * 'wid', 'origin', 'seen' (bool), 'attempts', 'missing', 'dismissed' (bool), 'state' (array)]); $w: wanderer_push_index().
 * Returns a list of actions, in the order to carry them out:
 *   ['op' => create|adopt|update|seen|miss|dismiss|forget|delete, 'kind' => sys|conn|sig, 'key', 'obj' (desired object),
 *    'row' (mapping), 'fields' (update: the changed state fields), 'wid' (the Wanderer id, where known)]
 * create / adopt write the whole state (adopt: Wanderer had it already); update writes the changed fields; seen / miss /
 * dismiss / forget only change the mapping; delete removes it from Wanderer. A snapshot without systems while the push
 * keeps something is taken as a broken answer: then nothing is removed, dismissed or created ('hold'). Many pushed
 * signatures missing at once likewise ('holdsigs', first; the rest goes ahead): they are counted missing but left alone
 * (not dismissed) only once they stay missing for WANDERER_HOLD_RUNS snapshots spanning WANDERER_HOLD_SECONDS, as the
 * import's hold. $now: unix time (mapping rows' 'missingSince' is too).
 * A field Wanderer already has as Tripwire does is not written: an update with nothing left to write only takes the new
 * state as what was pushed ('rebase'). $opts['both'] (a link both ways, wanderer/both.php): what Wanderer has already is
 * linked without writing ('link'): it is either from Wanderer (the import brought it to Tripwire) or was there on both
 * sides before; from then on only changes go either way. $opts['protect'] (mapping keys => true): gone from Tripwire but
 * not removed from Wanderer (wanderer_both_protect). $opts['gone'] (mapping keys => true): not on the map, not written as
 * new (wanderer_both_gone).
 * Signatures in a system with no connection are left out first (wanderer_push_drop_solo; not with $opts['keepSolo']):
 * what the push created of them is removed from Wanderer, anything else (adopted, linked: Wanderer users') only forgotten.
 * A system the push created ('created') that nothing needs any more, unmarked and not pinned (a Wanderer user moved it,
 * push_layout.php), is removed ('delete' sys, its Wanderer id is the solar system id) once no connection (of any type) or
 * signature is left on it in Wanderer, in two snapshots in a row ('miss' first: the row's 'missing' counts them); while the push still
 * removes some of them this run, it waits for the next run; with others' connections or signatures it is only forgotten.
 * No system is removed while the answer lists no connections at all but the push has seen some (a broken answer), nor
 * the mask's home ($opts['home']: its solar system id; it is left as it is).
 * $opts['scope'] (the root of a link for the chain around one system, wanderer/scope.php; $desired from
 * wanderer_scope_push_desired): the root is needed with no connection or signature too and added again when it is gone
 * (its create has 'lock': locked right after), and locked once (a 'lock' sys action) when that lock failed. A connection
 * or signature mapping Tripwire still has outside the chain ($opts['outside'], wanderer_scope_push_outside: a cut) goes
 * with its system when that is pruned, else is forgotten (a dismissed one is kept as it is). A system the push has a
 * record of that is pruned off the chain (no longer needed, on the map, not the root, $opts['home'] or locked by Wanderer
 * users, and all it is connected to on the map pruned too) is missed, then removed with its connections and signatures,
 * whoever added them (#226; a big share held as the import's removals, WANDERER_HOLD_*); any other system as on the
 * whole chain. A system the push added or locked for a root that isn't the link's any more is unlocked ('unlock' sys
 * action, then forgotten) or forgotten, also on a whole-chain link.
 */
function wanderer_push_plan(array $desired, array $mapping, array $w, $now = null, array $opts = []) {
    $now = $now ?? time();
    $both = !empty($opts['both']);
    $scope = (int) ($opts['scope'] ?? 0);   // the root of a link for the chain around it (wanderer/scope.php)
    if (!$w['systems'] && array_filter($mapping, function ($r) { return $r['seen'] && !$r['dismissed']; })) {
        // (the chain around one system, on a map that may hold just its root: only the root is added again, nothing else
        // is written or removed; on a broken answer that is a harmless upsert of a system the map has)
        // (locked, as any time the push adds it again below, but not one seen without the push's lock or its add: Wanderer
        // users had locked it, so Wanderer's clean-up can't have removed it and the answer is a broken one; after every
        // attempt with no system seen, held as well)
        $srow = $scope ? ($mapping['sys:' . $scope] ?? null) : null;
        if ($scope && !($srow && !$srow['seen'] && (int) $srow['attempts'] >= WANDERER_PUSH_ATTEMPTS)) {
            $theirs = $srow && $srow['seen'] && empty($srow['state']['locked']) && empty($srow['state']['added']);
            return [['op' => 'create', 'kind' => 'sys', 'key' => (string) $scope, 'obj' => ['key' => (string) $scope, 'state' => []], 'row' => $srow] + ($theirs ? [] : ['lock' => true])];
        }
        return [['op' => 'hold', 'kind' => 'map', 'key' => 'empty']];
    }
    // A system the push added or locked as a root (its record's 'added' / 'locked', wanderer/scope.php) that isn't
    // the link's root (any more): the push's own lock taken off ('unlock', then forgotten), else forgotten, so it is
    // ordinary map data again (Wanderer's clean-up takes it as usual) and never removed by the rules below; its signatures
    // too (a whole-chain link would remove them as solo)
    $pre = [];
    $letGo = [];
    $releasing = [];   // (unlocked this run: not adopted in the same run, its record is let go of after the unlock)
    foreach ($mapping as $mk => $row) {
        $st = is_array($row['state'] ?? null) ? $row['state'] : [];
        if ($row['kind'] !== 'sys' || (int) $row['key'] === $scope || (empty($st['locked']) && empty($st['added']))) continue;
        $on = !empty($st['locked']) && !empty($w['systems'][(int) $row['key']]['locked']);
        $pre[] = ['op' => $on ? 'unlock' : 'forget', 'kind' => 'sys', 'key' => $row['key'], 'row' => $row];
        $letGo[(int) $row['key']] = true;
        if ($on) $releasing[(int) $row['key']] = true;
        unset($mapping[$mk]);
    }
    foreach ($mapping as $mk => $row) {
        if ($row['kind'] !== 'sig' || !isset($letGo[(int) explode(':', (string) $row['key'])[0]])) continue;
        if (!empty($row['dismissed'])) continue;   // (a Wanderer user's delete of what Tripwire still has stays respected)
        $pre[] = ['op' => 'forget', 'kind' => 'sig', 'key' => $row['key'], 'row' => $row];
        unset($mapping[$mk]);
    }
    $solo = [];
    if (empty($opts['keepSolo'])) [$desired, $solo] = wanderer_push_drop_solo($desired, $mapping, $w, $opts);
    // an answer listing systems but no connections at all, while the push has seen some: not trusted for removing systems
    // or signatures in systems it now takes for solo
    $connsListed = !empty($w['conns']) || !empty($w['others'])
        || !array_filter($mapping, function ($r) { return $r['kind'] === 'conn' && $r['seen'] && !$r['dismissed']; });
    $actions = [];
    $needed = [];     // systems the kept connections and signatures stand on
    $holding = [];    // systems of objects missing from this snapshot: neither added nor removed until it is clear why
    // Many pushed signatures missing at once (or all of them) may be a broken answer rather than Wanderer users'
    // deletions: they are left alone only once they stay missing long enough (see above). Only signatures Tripwire still
    // has count (one Tripwire dropped is an expected removal)
    $seenSigs = $missingSigs = 0;
    foreach ($mapping as $r) {
        if ($r['kind'] !== 'sig' || !$r['seen'] || $r['dismissed'] || !isset($desired['sigs'][$r['key']])) continue;
        $seenSigs++;
        if (!isset($w['sigs'][$r['key']])) $missingSigs++;
    }
    $sigsHeld = $missingSigs > 0 && (!$w['sigs'] || ($missingSigs >= WANDERER_PUSH_MISSING_MIN && $missingSigs > WANDERER_PUSH_MISSING_SHARE * $seenSigs));
    if ($sigsHeld) $actions[] = ['op' => 'holdsigs', 'kind' => 'map', 'key' => (string) $missingSigs];
    $actions = array_merge($actions, $pre);   // ('holdsigs' first)
    foreach (['conns' => 'conn', 'sigs' => 'sig'] as $list => $kind) {
        foreach ($desired[$list] as $key => $obj) {
            $mk = $kind . ':' . $key;
            $row = $mapping[$mk] ?? null;
            // a gate or jump bridge Wanderer users put between the same systems: left as it is (an upsert would make it a wormhole)
            if ($kind === 'conn' && isset($w['others'][$key]) && !isset($w['conns'][$key])) {
                $needed[$obj['source']] = $needed[$obj['target']] = true;
                continue;
            }
            $there = $w[$list][$key] ?? null;
            $wid = $there['id'] ?? ($row['wid'] ?? '');
            $stand = function () use ($kind, $obj, &$needed) {
                if ($kind === 'conn') { $needed[$obj['source']] = true; $needed[$obj['target']] = true; }
                else $needed[$obj['systemID']] = true;
            };
            if ($row && $row['dismissed']) {
                // deleted in Wanderer by someone: left so while Tripwire keeps it (its systems neither added nor removed)
                if ($kind === 'conn') $holding[$obj['source']] = $holding[$obj['target']] = true;
                else $holding[$obj['systemID']] = true;
                continue;
            }
            // both ways: removed in Wanderer, still the import's (wanderer_both_gone): not written back
            if (!$row && !$there && isset($opts['gone'][$mk])) continue;
            if (!$row) {
                $actions[] = ['op' => $there ? ($both ? 'link' : 'adopt') : 'create', 'kind' => $kind, 'key' => $key, 'obj' => $obj, 'wid' => $wid, 'have' => $there['have'] ?? []];
                // both ways, linked as it is, except a chain name the Wanderer signature lacks (wanderer_push_link_state)
                if ($there && $both && $kind === 'sig' && ($obj['state']['temporary_name'] ?? null) !== null && wanderer_name($there['have']['temporary_name'] ?? '', WANDERER_NAME_MAX) === null) {
                    $actions[] = ['op' => 'update', 'kind' => $kind, 'key' => $key, 'obj' => $obj, 'row' => null, 'fields' => ['temporary_name'], 'wid' => $wid, 'have' => $there['have'] ?? []];
                }
                $stand();
                continue;
            }
            if (!$there) {
                if (!$row['seen']) {
                    // written but never seen on the map: write it again (an upsert), up to WANDERER_PUSH_ATTEMPTS runs
                    if ((int) $row['attempts'] >= WANDERER_PUSH_ATTEMPTS) { $actions[] = ['op' => 'dismiss', 'kind' => $kind, 'key' => $key, 'row' => $row, 'obj' => $obj]; continue; }
                    $actions[] = ['op' => 'create', 'kind' => $kind, 'key' => $key, 'obj' => $obj, 'row' => $row, 'wid' => ''];
                    $stand();
                    continue;
                }
                // it was on the map and is gone: a Wanderer user (or Wanderer's clean-up) removed it. Its systems are
                // neither added back (the user may have removed the system) nor removed meanwhile
                if ($kind === 'conn') $holding[$obj['source']] = $holding[$obj['target']] = true;
                else $holding[$obj['systemID']] = true;
                $op = (int) $row['missing'] + 1 >= WANDERER_PUSH_MISSING_RUNS ? 'dismiss' : 'miss';
                if ($kind === 'sig' && $sigsHeld && ((int) $row['missing'] + 1 < WANDERER_HOLD_RUNS || empty($row['missingSince'])
                    || $now - (int) $row['missingSince'] < WANDERER_HOLD_SECONDS)) $op = 'miss';
                $actions[] = ['op' => $op, 'kind' => $kind, 'key' => $key, 'row' => $row, 'obj' => $obj];
                continue;
            }
            $stand();
            if (!$row['seen'] || (int) $row['missing'] > 0 || ($wid !== '' && $wid !== $row['wid'])) {
                $actions[] = ['op' => 'seen', 'kind' => $kind, 'key' => $key, 'row' => $row, 'wid' => $wid];
            }
            $fields = wanderer_changed($row['state'], $obj['state']);
            // Wanderer has it already (the import brought it from there, or someone set it there too): nothing to write
            $write = array_values(array_filter($fields, function ($k) use ($obj, $there, $row, $both, $kind) {
                if ($k === 'custom_info') return !wanderer_push_info_same($obj['state'][$k], $there['have'][$k] ?? null);
                // a chain name: only one Wanderer doesn't have (model.php wanderer_name_take: never over a Wanderer user's
                // name at a first link, never a blank over one)
                if ($k === 'temporary_name') return wanderer_name_take($there['have'][$k] ?? null, $obj['state'][$k], $row['state'][$k] ?? null, array_key_exists($k, $row['state']));
                if (wanderer_push_same($obj['state'][$k], $there['have'][$k] ?? null)) return false;
                // a name Wanderer has with extra spaces or over the length is what Tripwire has, as the import clips it
                if (($k === 'name' || $k === 'description') && is_string($there['have'][$k] ?? null)
                    && wanderer_push_same($obj['state'][$k], wanderer_clip($there['have'][$k], 100))) return false;
                // both ways, a hole the push didn't create lives as long as Wanderer says (the import keeps it alive while
                // Wanderer lists it): a stable band isn't sent over Wanderer's stable band, else each keep-alive raised
                // it again and Wanderer's count down to EOL never ended (only stable <-> critical goes out)
                if ($both && $kind === 'conn' && $k === 'time_status' && ($row['origin'] ?? '') !== 'created'
                    && wanderer_push_stable_band($obj['state'][$k]) && wanderer_push_stable_band($there['have'][$k] ?? 0)) return false;
                return true;
            }));
            if ($write) $actions[] = ['op' => 'update', 'kind' => $kind, 'key' => $key, 'obj' => $obj, 'row' => $row, 'fields' => $write, 'wid' => $wid, 'have' => $there['have'] ?? []];
            elseif ($fields) $actions[] = ['op' => 'rebase', 'kind' => $kind, 'key' => $key, 'obj' => $obj, 'row' => $row, 'wid' => $wid];
        }
    }

    // Gone from Tripwire: removed from Wanderer (what the push wrote or found), or just forgotten when Wanderer has it no more
    $deferred = [];   // the chain around one system: what Tripwire still has outside it (decided with the systems, below)
    foreach ($mapping as $mk => $row) {
        if ($row['kind'] === 'sys') continue;
        // the chain around one system: what Tripwire still has outside it now (a cut) is removed with its system when
        // that is pruned off the chain, else let go of (below, #226)
        // (a dismissed one, a Wanderer user's delete of what Tripwire still has, is kept as it is: respected if it comes back)
        if ($scope && isset($opts['outside'][$mk]) && !empty($row['dismissed'])) continue;
        if ($scope && isset($opts['outside'][$mk])) { $deferred[$mk] = $row; continue; }
        $list = $row['kind'] === 'conn' ? 'conns' : 'sigs';
        if (isset($desired[$list][$row['key']])) continue;
        $there = $w[$list][$row['key']] ?? null;
        if (!$there && $row['kind'] === 'sig' && $sigsHeld && !$row['dismissed']) continue;   // (removed next time, if still there)
        if (isset($solo[$mk]) && $row['dismissed']) continue;   // (still in Tripwire: a Wanderer user's delete stays respected)
        if ($row['dismissed'] || !$there) { $actions[] = ['op' => 'forget', 'kind' => $row['kind'], 'key' => $row['key'], 'row' => $row]; continue; }
        // still in Tripwire, in a system with no connection: removed only where the push created it (a Wanderer user's
        // signature the push adopted or linked stays theirs)
        if (isset($solo[$mk]) && !$connsListed) continue;
        if (isset($solo[$mk]) && ($row['origin'] ?? '') !== 'created') { $actions[] = ['op' => 'forget', 'kind' => $row['kind'], 'key' => $row['key'], 'row' => $row]; continue; }
        // both ways: gone from Tripwire through Tripwire's own clean-up, not a pilot's delete: left on the map (the import
        // brings it back; see wanderer_both_protect)
        if (isset($opts['protect'][$mk])) continue;
        $actions[] = ['op' => 'delete', 'kind' => $row['kind'], 'key' => $row['key'], 'row' => $row, 'wid' => $there['id'] ?: $row['wid']];
    }

    // Systems: the needed ones on the map (added when missing). One the push no longer needs (its hole removed or gone
    // in Tripwire, or its signatures now in a system with no connection): removed when the push created it and it is
    // bare, else only forgotten (see above)
    // The root of the chain around one system: on the map with no connection or signature too, and added again whatever
    // took it off (also Wanderer's clean-up of unlocked systems with no connection)
    if ($scope) $needed[$scope] = true;
    foreach (array_keys($needed) as $id) {
        $row = $mapping['sys:' . $id] ?? null;
        $there = isset($w['systems'][$id]);
        if (isset($releasing[$id])) continue;   // (the next run takes it, unlocked)
        // added but never on the map after every attempt (Wanderer won't take it): not asked again
        if (!$there && $row && !$row['seen'] && (int) $row['attempts'] >= WANDERER_PUSH_ATTEMPTS) continue;
        if (!$there && isset($holding[$id]) && $id !== $scope) continue;
        // (the root of a link for the chain around it: locked right after it is added, 'lock')
        if (!$there) $actions[] = ['op' => 'create', 'kind' => 'sys', 'key' => (string) $id, 'obj' => ['key' => (string) $id, 'state' => []], 'row' => $row] + ($id === $scope ? ['lock' => true] : []);
        elseif (!$row) $actions[] = ['op' => 'adopt', 'kind' => 'sys', 'key' => (string) $id, 'obj' => ['key' => (string) $id, 'state' => []]];
        // (needed and on the map: also a system counted bare before is so no more, its count starts again)
        elseif (!$row['seen'] || (int) ($row['missing'] ?? 0) > 0) $actions[] = ['op' => 'seen', 'kind' => 'sys', 'key' => (string) $id, 'row' => $row, 'wid' => ''];
    }
    // what the push removes from Wanderer this run (a system waits for them to go)
    $leavingConn = [];
    $leavingSig = [];
    foreach ($actions as $a) {
        if ($a['op'] !== 'delete') continue;
        if ($a['kind'] === 'conn') foreach (explode(':', $a['key']) as $end) $leavingConn[(int) $end] = ($leavingConn[(int) $end] ?? 0) + 1;
        else $leavingSig[$a['key']] = true;
    }
    // The chain around one system: the systems a cut pruned off the chain (#226). A system the push has a record of that
    // it no longer needs, on the map, not the root or the mask's home, not one Wanderer users locked (the push locks
    // only the root), and only when everything it is still connected to on the map (once this run's removals are done;
    // gates and jump bridges count) is such a system too: one still connected to another chain stays. Removed with
    // what is in it (missing first: in two snapshots in a row; a big share of what the push keeps waits as the
    // import's removals do, WANDERER_HOLD_*)
    $prune = [];
    $pruneNow = [];
    // (else what is outside waits: decided on a full answer, one with wormhole connections, as the import's 'scopeUnsure')
    $pruneRan = $scope && $connsListed && !empty($w['conns']) && !$sigsHeld;
    if ($pruneRan) {
        $cand = [];
        foreach ($mapping as $row) {
            $id = (int) $row['key'];
            if ($row['kind'] !== 'sys' || isset($needed[$id]) || isset($holding[$id]) || !isset($w['systems'][$id])) continue;
            if ($id === $scope || $id === (int) ($opts['home'] ?? 0) || !empty($w['systems'][$id]['locked'])) continue;
            $cand[$id] = true;
        }
        $cut = [];
        foreach ($actions as $a) if ($a['op'] === 'delete' && $a['kind'] === 'conn') $cut[(string) $a['key']] = true;
        $adj = [];
        foreach ([$w['conns'], $w['others']] as $list) foreach ($list as $key => $_) {
            if (isset($cut[(string) $key])) continue;
            [$x, $y] = array_map('intval', explode(':', (string) $key));
            $adj[$x][$y] = $adj[$y][$x] = true;
        }
        foreach ($cand as $id => $_) {
            if (isset($prune[$id])) continue;
            $seen = [$id => true];
            $todo = [$id];
            $all = true;
            while ($todo) {
                $x = array_pop($todo);
                if (!isset($cand[$x])) $all = false;
                foreach ($adj[$x] ?? [] as $y => $__) if (!isset($seen[$y])) { $seen[$y] = true; $todo[] = $y; }
            }
            if ($all) $prune += $seen;
        }
        // (the systems, every signature on them, also one Tripwire can't read, and the connections the push has a record of)
        $objects = count($prune);
        foreach ($prune as $id => $_) $objects += (int) ($w['sigsAt'][$id] ?? 0);
        // both ways: a system waits while Tripwire still has something of it (the import removes that first, so it isn't
        // left in Tripwire when the system goes from the map before the import saw it pruned)
        $tripwireHas = [];
        foreach ($deferred as $row) {
            $ends = $row['kind'] === 'conn' ? array_map('intval', explode(':', (string) $row['key'])) : [(int) explode(':', (string) $row['key'])[0]];
            if ($row['kind'] === 'conn' && array_filter($ends, function ($e) use ($prune) { return isset($prune[$e]); })) $objects++;
            foreach ($ends as $e) $tripwireHas[$e] = true;
        }
        $kept = count(array_filter($mapping, function ($r) { return empty($r['dismissed']); }));
        $pruneHeld = $objects >= WANDERER_HOLD_MIN && $objects > WANDERER_HOLD_SHARE * $kept;
        foreach ($prune as $id => $_) {
            $row = $mapping['sys:' . $id];
            $missing = (int) ($row['missing'] ?? 0);
            $since = (int) ($row['missingSince'] ?? 0);
            $ready = $missing >= 1 && (!$pruneHeld || ($missing + 1 >= WANDERER_HOLD_RUNS && $since && $since <= $now - WANDERER_HOLD_SECONDS));
            $waitTw = $both && isset($tripwireHas[$id]);
            if ($waitTw) $ready = false;
            // (told as held only when the hold is why: not while it waits for the import)
            if (!$ready) { $actions[] = ['op' => 'miss', 'kind' => 'sys', 'key' => $row['key'], 'row' => $row] + ($pruneHeld && !$waitTw ? ['pruneHeld' => count($prune)] : []); continue; }
            $pruneNow[$id] = true;
            $actions[] = ['op' => 'delete', 'kind' => 'sys', 'key' => $row['key'], 'row' => $row, 'wid' => (string) $id];
            // its signatures Wanderer users added go with it (one the push has a record of: below)
            foreach ($w['sigs'] as $sk => $there) {
                if (strpos((string) $sk, $id . ':') !== 0 || isset($mapping['sig:' . $sk]) || (string) ($there['id'] ?? '') === '') continue;
                $actions[] = ['op' => 'delete', 'kind' => 'sig', 'key' => (string) $sk, 'row' => null, 'wid' => (string) $there['id']];
            }
        }
    }
    foreach ($deferred as $mk => $row) {
        if (!$pruneRan) continue;
        $ends = $row['kind'] === 'conn' ? array_map('intval', explode(':', (string) $row['key'])) : [(int) explode(':', (string) $row['key'])[0]];
        $inPrune = array_filter($ends, function ($e) use ($prune) { return isset($prune[$e]); });
        // outside the chain in a system that isn't pruned (still connected to another chain, the mask's home, locked by
        // Wanderer users): let go of, never removed
        if (!$inPrune) { $actions[] = ['op' => 'forget', 'kind' => $row['kind'], 'key' => $row['key'], 'row' => $row]; continue; }
        if (!array_filter($ends, function ($e) use ($pruneNow) { return isset($pruneNow[$e]); })) continue;   // (removed with its system)
        $there = $w[$row['kind'] === 'conn' ? 'conns' : 'sigs'][$row['key']] ?? null;
        $actions[] = $there ? ['op' => 'delete', 'kind' => $row['kind'], 'key' => $row['key'], 'row' => $row, 'wid' => $there['id'] ?: $row['wid']]
            : ['op' => 'forget', 'kind' => $row['kind'], 'key' => $row['key'], 'row' => $row];
    }
    foreach ($mapping as $mk => $row) {
        $id = (int) $row['key'];
        if ($row['kind'] !== 'sys' || isset($needed[$id]) || isset($holding[$id]) || isset($prune[$id])) continue;
        if ($sigsHeld) continue;
        if ($scope && !$pruneRan && isset($w['systems'][$id])) continue;   // (an unsure answer: decided on a full one, the prune above)
        if ($id === (int) ($opts['home'] ?? 0)) continue;   // the mask's home stays on the map (and the push's) without a connection   // its signatures aren't known this time: decided next run
        // (not one a Wanderer user moved: pinned, or dragged since the push placed it, wanderer_push_dragged)
        if (($row['origin'] ?? '') === 'created' && isset($w['systems'][$id]) && empty($w['systems'][$id]['marked']) && empty($row['state']['pin'])
            && !wanderer_push_dragged(is_array($row['state'] ?? null) ? $row['state'] : [], $w['pos'][$id] ?? null)) {
            if (!$connsListed) continue;
            $others = (int) ($w['links'][$id] ?? 0) - (int) ($leavingConn[$id] ?? 0);
            $waiting = !empty($leavingConn[$id]);
            $staying = $leaving = 0;
            foreach ($w['sigs'] as $sk => $_) {
                if (strpos($sk, $id . ':') !== 0) continue;
                if (isset($leavingSig[$sk])) $leaving++;
                else $staying++;
            }
            if ($leaving) $waiting = true;
            // every signature there counts, also one with an ID Tripwire can't take ('sigsAt')
            $others += isset($w['sigsAt']) ? max($staying, (int) ($w['sigsAt'][$id] ?? 0) - $leaving) : $staying;
            if (!$others) {
                // bare once this run's removals are done: removed then; bare now: removed once it is so in two snapshots
                // in a row (a Wanderer user adding something to it meanwhile keeps it)
                if (!$waiting) $actions[] = (int) ($row['missing'] ?? 0) < 1 ? ['op' => 'miss', 'kind' => 'sys', 'key' => $row['key'], 'row' => $row]
                    : ['op' => 'delete', 'kind' => 'sys', 'key' => $row['key'], 'row' => $row, 'wid' => (string) $id];
                elseif ((int) ($row['missing'] ?? 0) > 0) $actions[] = ['op' => 'seen', 'kind' => 'sys', 'key' => $row['key'], 'row' => $row, 'wid' => ''];
                continue;
            }
        }
        $actions[] = ['op' => 'forget', 'kind' => 'sys', 'key' => $row['key'], 'row' => $row];
    }

    // The root on the map and not locked: locked, so Wanderer's clean-up leaves it while it has no connection (the
    // push locks one it adds right after adding it; this is for a lock that failed then, and for one Wanderer users had,
    // unlocked: its record's 'locked' has it unlocked again when the link stops syncing it; one they locked is never
    // the push's). Once: one a Wanderer user unlocks afterwards stays unlocked ('locked' in its record) until the push
    // has to add it again (a new record)
    $srow = $scope ? ($mapping['sys:' . $scope] ?? null) : null;
    // (also in the run that adopts it: Wanderer's clean-up may come before the next run)
    $adoptNow = $scope && !$srow && array_filter($actions, function ($a) use ($scope) { return $a['op'] === 'adopt' && $a['kind'] === 'sys' && (int) $a['key'] === (int) $scope; });
    if (($srow || $adoptNow) && isset($w['systems'][$scope]) && empty($w['systems'][$scope]['locked']) && empty($srow['state']['locked'])) {
        $actions[] = ['op' => 'lock', 'kind' => 'sys', 'key' => (string) $scope, 'row' => $srow];
    }

    // Writes in an order Wanderer can take: systems, then connections, then signatures; removals last, systems after
    // their connections and signatures
    $rank = function ($a) {
        $kinds = ['sys' => 0, 'conn' => 1, 'sig' => 2];
        if ($a['op'] === 'delete') return 10 + ['sig' => 0, 'conn' => 1, 'sys' => 2][$a['kind']];
        if (in_array($a['op'], ['create', 'adopt', 'update'], true)) return 1 + $kinds[$a['kind']];
        return 0;
    };
    usort($actions, function ($x, $y) use ($rank) { return $rank($x) - $rank($y); });
    return $actions;
}

/** Whether a value Tripwire would write is what Wanderer has (null and '' are the same: not set) */
function wanderer_push_same($mine, $theirs) {
    if ($mine === null || $mine === '') return $theirs === null || $theirs === '';
    if ($theirs === null || $theirs === '') return false;
    return (string) $mine === (string) $theirs;
}

/** The JSON a connection is written with: source and target, plus the fields to write that are known */
function wanderer_push_conn_body(array $obj, ?array $fields = null) {
    $body = ['solar_system_source' => (int) $obj['source'], 'solar_system_target' => (int) $obj['target'], 'type' => WANDERER_CONN_WORMHOLE];
    foreach ($obj['state'] as $k => $v) {
        if ($v === null || ($fields !== null && !in_array($k, $fields, true))) continue;
        $body[$k] = $v;
    }
    return $body;
}

/**
 * The JSON a signature is written with: all known fields (create / adopt), or the changed ones (update, $fields). $have:
 * the fields as Wanderer has them now (wanderer_push_index): Wanderer's upsert empties a field a write leaves out, so an
 * adopt sends Wanderer's own value where Tripwire knows none; temporary_name (the chain name) is Tripwire's only where
 * the update writes it, else Wanderer's goes back as is (a create / adopt fills only a blank one).
 */
function wanderer_push_sig_body(array $obj, ?array $fields = null, array $have = []) {
    $body = $fields === null ? ['solar_system_id' => (int) $obj['systemID']] : [];
    foreach ($obj['state'] as $k => $v) {
        if ($k === 'temporary_name' || ($fields !== null && !in_array($k, $fields, true))) continue;
        // only the destination class is Tripwire's: the rest of Wanderer's custom_info stays (a create / adopt with no
        // class known sends Wanderer's as it is, below)
        if ($k === 'custom_info' && ($fields !== null || $v !== null)) $v = wanderer_push_info($v, $have['custom_info'] ?? null);
        if ($fields === null && ($v === null || $v === '') && isset($have[$k])) { $body[$k] = $have[$k]; continue; }
        // a field Tripwire no longer knows is cleared on update; on create it is left out
        if ($v === null) { if ($fields !== null) $body[$k] = $k === 'linked_system_id' ? null : ''; continue; }
        $body[$k] = $v;
    }
    // the chain name: Tripwire's when it is written (an update that has it: wanderer_name_take decided; '' clears the
    // push's own), else Wanderer's as it is (a create / adopt fills only a blank one)
    $mine = $obj['state']['temporary_name'] ?? null;
    if ($fields !== null && in_array('temporary_name', $fields, true)) $body['temporary_name'] = $mine ?? '';
    elseif (isset($have['temporary_name'])) $body['temporary_name'] = $have['temporary_name'];
    elseif ($fields === null && $mine !== null) $body['temporary_name'] = $mine;
    return $body;
}

/**
 * A signature's state as a link both ways records it ('link', wanderer_both_seen / _seed: Wanderer has it, nothing is
 * written): with no chain name where the Wanderer signature has none, so the push still sends Tripwire's (a change, to a
 * blank: wanderer_name_take). $have: its fields in Wanderer (wanderer_push_index).
 */
function wanderer_push_link_state(array $state, array $have) {
    if (array_key_exists('temporary_name', $state) && wanderer_name($have['temporary_name'] ?? '', WANDERER_NAME_MAX) === null) $state['temporary_name'] = null;
    return $state;
}

/**
 * Systems whose 'marked' (wanderer_push_index) only came from a temporary name the push wrote itself ($rows: the push's
 * name records, wanderer_push_names, 'set'; not one a Wanderer user typed, even the same as Tripwire's): not marked (the push may still lay them out and remove them when bare).
 */
function wanderer_push_names_unmark(array $w, array $rows) {
    foreach ($rows as $id => $r) {
        $sys = $w['systems'][(int) $id] ?? null;
        if ($sys && $sys['tname'] !== null && !empty($r['state']['set']) && wanderer_name_same($sys['tname'], $r['state']['name'] ?? null)) $w['systems'][(int) $id]['marked'] = $sys['markedOther'];
    }
    return $w;
}

/**
 * The chain names of the systems on the map (Wanderer shows a system's temporary name in place of its name): a system's
 * is the chain name of the side of the hole it is reached through from home (model.php wanderer_name_parents, over
 * $desired's connections; $home: the mask's home, else the system marked Home), the name of the signature in the other
 * system that leads to it. A system with no such hole (home, a loop, the middle of a group with no home) takes the name
 * all the named signatures leading to it agree on, else it is left as it is. $desired: wanderer_push_desired() without
 * solo signatures (wanderer_push_drop_solo); $rows: the push's name records ([system id => ['state' => ['name' => what
 * it last set or found]]], fork_wanderer_pushed kind 'tname'); $w: wanderer_push_index(); $creating: [system id => true]
 * the push adds this run; $skip: ["low:high" => true] connections Wanderer won't have (a Wanderer user deleted it while
 * Tripwire keeps the hole, one the import knows is gone, a gate or jump bridge there: wanderer_push_drop_solo's), left out
 * as the import's view of the map leaves them out; $extra: ["low:high" => [system, system]] wormhole connections only
 * Wanderer has that stay on the map (a Wanderer user's, one Tripwire's clean-up dropped while Wanderer keeps it): part of
 * the tree, but a system reached through one has no say. Returns [['key' => system id, 'write' => bool (PUT /systems/<id> temporary_name 'value'),
 * 'value' => the name sent ('' clears), 'save' => the name to record (null: none), 'set' => whether it is the push's
 * own (written by it), 'via' => the Wanderer id of the connection it is reached through, 'forget' => drop the record
 * (the system is off the map)], 'pending' => int
 * (named systems not on the map until this run adds them: named next run)].
 */
function wanderer_push_names(array $desired, array $rows, array $w, $home, array $creating, array $skip = [], array $extra = []) {
    $edges = [];
    foreach ($desired['conns'] as $key => $c) if (!isset($skip[$key])) $edges[] = [(int) $c['source'], (int) $c['target'], (string) $key];
    foreach ($extra as $key => [$a, $b]) if (!isset($desired['conns'][$key])) $edges[] = [(int) $a, (int) $b, (string) $key];
    $root = (int) $home;
    // (as the import: the mask's home when it is on the map, else the system marked Home)
    if (!isset($w['systems'][$root])) $root = (int) ($w['home'] ?? 0);
    $parents = wanderer_name_parents($edges, $root);
    // what each system is named from: [system => [connection key => name of the side in the other system]] (the holes'
    // names, wanderer_push_desired; not a return bookmark, "!AA" / "<AA": hole-naming.js RETURN_PREFIXES)
    $from = [];
    foreach ($desired['names'] ?? [] as $key => $ends) {
        if (!isset($desired['conns'][$key]) || isset($skip[$key])) continue;
        foreach ($ends as $to => $n) if (!wanderer_name_return($n)) $from[(int) $to][$key] = $n;
    }
    $want = [];   // system => name (null: none); a system left out has no say
    foreach ($desired['systems'] as $id => $_) {
        $id = (int) $id;
        if (isset($parents[$id])) {
            // (reached through a connection only Wanderer has: no say)
            if (isset($desired['conns'][$parents[$id]]) && !isset($skip[$parents[$id]])) $want[$id] = $from[$id][$parents[$id]] ?? null;
            continue;
        }
        if ($id === $root) { $want[$id] = null; continue; }
        $names = array_values(array_unique(array_filter($from[$id] ?? [], function ($n) { return $n !== null; })));
        if (count($names) === 1) $want[$id] = $names[0];
        elseif (!$names) $want[$id] = null;
    }
    $out = ['actions' => [], 'pending' => 0];
    $touched = [];
    foreach ($edges as [$a, $b]) $touched[$a] = $touched[$b] = true;
    $ids = array_unique(array_merge(array_keys($want), array_map('intval', array_keys($rows))));
    sort($ids);
    foreach ($ids as $id) {
        $row = $rows[$id] ?? null;
        $sys = $w['systems'][$id] ?? null;
        $say = array_key_exists($id, $want);
        $name = $say ? $want[$id] : null;
        if (!$sys) {
            // not on the map: nothing to name (Wanderer clears a system's temporary name when it comes back); the record goes
            if ($say && $name !== null && isset($creating[$id])) $out['pending']++;
            if ($row) $out['actions'][] = ['key' => $id, 'write' => false, 'value' => '', 'save' => null, 'set' => false, 'via' => '', 'forget' => true];
            continue;
        }
        if (!$say) {
            // no say (out of Tripwire's chain: its hole may come back, wanderer_both_protect; a loop): left as it is, but a
            // name the push wrote that stays on a system no connection holds any more (its hole closed) is cleared, so it
            // never comes back on another hole there
            if ($row && !empty($row['state']['set']) && !isset($desired['systems'][$id]) && !isset($touched[$id]) && $sys['tname'] !== null
                && wanderer_name_same($sys['tname'], $row['state']['name'] ?? null)) {
                $out['actions'][] = ['key' => $id, 'write' => true, 'value' => '', 'save' => null, 'set' => false, 'via' => '', 'forget' => false];
            }
            continue;
        }
        // (a blank is recorded too: a name Tripwire gives it later is then a change, not a first look; 'via': the Wanderer id
        // of the connection it is reached through, another one (the system was removed and added back, which clears its
        // temporary name): a first look)
        $via = isset($parents[$id]) ? (string) ($w['conns'][$parents[$id]]['id'] ?? '') : '';
        $rowVia = (string) ($row['state']['via'] ?? '');
        $old = $row['state']['name'] ?? null;
        // (but a name still the push's own on the map is the push's to change: another hole it is reached through now)
        $own = $row && !empty($row['state']['set']) && $sys['tname'] !== null && wanderer_name_same($sys['tname'], $old);
        $write = wanderer_name_take($sys['tname'], $name, $old, $row !== null && ($own || $via === '' || $rowVia === '' || $via === $rowVia));
        $newVia = $via !== '' ? $via : $rowVia;
        if (!$write && $row && $old === $name && $newVia === $rowVia) continue;
        // ('set': the name on the map is one the push wrote, not a Wanderer user's: wanderer_push_names_unmark)
        $set = $write ? $name !== null : ($row && $old === $name && !empty($row['state']['set']));
        $out['actions'][] = ['key' => $id, 'write' => $write, 'value' => $name ?? '', 'save' => $name, 'set' => $set, 'via' => $newVia, 'forget' => false];
    }
    return $out;
}
