<?php
// Fork-owned: Wanderer push (Tripwire -> Wanderer), one run of a mask (wanderer/wanderer.inc.php): read the mask's chain,
// read the Wanderer map, plan (push_model.php), write to Wanderer's Map API, record the status. Nothing is written to
// Tripwire's own tables. Wanderer's write endpoints (lib/wanderer_app_web/router.ex, /api/maps/<map>/...):
//   POST   /systems                 {systems: [{solar_system_id, position_x, position_y}], connections: [{solar_system_source,
//                                    ..._target, ...}]} upserts both (a connection is found by its two systems, either way
//                                    round); a new system goes where position_x / position_y say (push_layout.php), with
//                                    update_existing false (one a Wanderer user added meanwhile stays where they put it); a
//                                    system the push moves is sent with its new position only
//   POST   /signatures              one signature; upserts by signature ID in its system; answers it with its id
//   PUT    /signatures/<id>         the fields given (the rest stay as Wanderer has them; temporary_name sent whenever
//                                    Wanderer has one or the update writes it: the API's update would empty it)
//   PUT    /systems/<solar system id>  {temporary_name}: the chain name of the system (wanderer_push_names; Wanderer's
//                                    map shows it in place of the system's name); {locked: true}: the root of a link
//                                    for the chain around one system, unless Wanderer users locked it; {locked: false}
//                                    when the link stops syncing it (wanderer/scope.php)
//   DELETE /signatures/<id>, /connections/<id>, /systems/<solar system id> (only a bare system the push added)
// Every write is made as the map's owner (Wanderer has no other author for Map API writes).

require_once(__DIR__ . '/sync.php');
require_once(__DIR__ . '/push_model.php');
require_once(__DIR__ . '/push_layout.php');

const WANDERER_PUSH_MAX_WRITES = 120;   // requests a run may write; the rest are planned again by the next run
const WANDERER_PUSH_DEBOUNCE = 3;       // a change in Tripwire is pushed this many seconds later (more changes: still one run)
const WANDERER_PUSH_GAP = 10;           // change-driven runs of a mask at most this often (s)

/** Hole types (api/wormhole-types.json): code => ['jump' => kg, ...] */
function wanderer_push_hole_types() {
    static $types = null;
    if ($types === null) {
        $json = @file_get_contents(__DIR__ . '/../api/wormhole-types.json');
        $types = $json === false ? [] : (json_decode($json, true) ?: []);
    }
    return $types;
}

/**
 * A cheap fingerprint of the mask's chain (signatures and wormholes): it changes with any add, edit or removal, also by
 * Tripwire's own clean-up. The worker reads it every few seconds and runs a push when it changes.
 */
function wanderer_push_fingerprint(PDO $db, $maskID) {
    $s = $db->prepare("SELECT COUNT(*), COALESCE(BIT_XOR(CRC32(CONCAT_WS('|', id, IFNULL(signatureID, ''), IFNULL(systemID, ''), type, IFNULL(name, ''), lifeLeft))), 0)
        FROM signatures WHERE maskID = ?");
    $s->execute([(string) $maskID]);
    $sigs = $s->fetch(PDO::FETCH_NUM);
    $w = $db->prepare("SELECT COUNT(*), COALESCE(BIT_XOR(CRC32(CONCAT_WS('|', id, initialID, secondaryID, IFNULL(type, ''), IFNULL(parent, ''), life, mass))), 0)
        FROM wormholes WHERE maskID = ?");
    $w->execute([(string) $maskID]);
    $holes = $w->fetch(PDO::FETCH_NUM);
    return implode(':', array_merge($sigs, $holes));
}

/** The mask's chain as wanderer_push_desired() takes it */
function wanderer_push_tw_rows(PDO $db, $maskID) {
    $sigs = [];
    $stmt = $db->prepare('SELECT id, signatureID, systemID, type, name, lifeLeft FROM signatures WHERE maskID = ?');
    $stmt->execute([(string) $maskID]);
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) $sigs[(int) $r['id']] = $r;
    $holes = [];
    $stmt = $db->prepare('SELECT id, initialID, secondaryID, type, parent, life, mass FROM wormholes WHERE maskID = ?');
    $stmt->execute([(string) $maskID]);
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) $holes[(int) $r['id']] = $r;
    return [$sigs, $holes];
}

/**
 * A save changed what a link syncs (another root of the chain around one system, or from or to the whole chain;
 * wanderer/scope.php): everything it synced is let go of, the import's records and the push's (not a system record the
 * push added or locked for a root, 'added' / 'locked': unlocked after the save, then let go of by the next push run;
 * nor its chain names' records): nothing is removed on either side, and the next run takes over again what is in the new
 * chain. A dismissed record on either side (a pilot or a Wanderer user deleted what the other side still has) is kept,
 * so that delete stays respected. Run under the mask's lock.
 */
function wanderer_push_scope_left(PDO $db, $linkID) {
    $db->prepare('DELETE FROM fork_wanderer_objects WHERE linkID = ? AND dismissed = 0')->execute([(int) $linkID]);
    foreach (wanderer_push_mapping($db, (int) $linkID) as $m) {
        if ($m['kind'] === 'sys' && (!empty($m['state']['locked']) || !empty($m['state']['added']))) continue;
        if (!empty($m['dismissed'])) continue;
        wanderer_push_forget($db, $linkID, $m['kind'], $m['key']);
    }
}

/**
 * The systems the push locked as the root of a link for the chain around one system (wanderer/scope.php; a sys record
 * with 'locked'), but $keep (the root the link keeps; 0: none). Read before a save or Disconnect changes the link, for wanderer_push_unlock_systems.
 */
function wanderer_push_locked_systems(PDO $db, $linkID, $keep = 0) {
    $ids = [];
    foreach (wanderer_push_mapping($db, (int) $linkID) as $m) {
        if ($m['kind'] === 'sys' && !empty($m['state']['locked']) && (int) $m['key'] !== (int) $keep) $ids[] = (int) $m['key'];
    }
    return $ids;
}

/**
 * Takes the push's lock off those systems (Mask Admin: the scope moved or cleared, the direction or map changed, or
 * Disconnect; called after the mask's lock is let go of): PUT /systems/<id> {locked: false}. A record still there loses
 * 'locked' and is marked 'added' (also one the push created before it had a scope, locked then: the next push run lets go
 * of it and its signatures, wanderer_push_plan, never removes it). Returns the ids it
 * couldn't unlock (logged) and those past the fifth (not tried; a record still there keeps 'locked', so a push run tries again).
 */
function wanderer_push_unlock_systems(PDO $db, $linkID, $base, $slug, $token, array $ids) {
    $failed = [];
    foreach (array_slice($ids, 0, 5) as $id) {
        $r = $token !== null && $token !== '' ? wanderer_request('PUT', $base, '/api/maps/' . rawurlencode($slug) . '/systems/' . (int) $id, $token, ['locked' => false])
            : ['error' => 'no token', 'status' => 0];
        // (Wanderer unlocks a system it hid as well, and answers 500 for one it has no record of: reported; a 404, from a
        // server in between, is taken as nothing to unlock)
        if ($r['error'] !== null && (int) $r['status'] !== 404) {
            $failed[] = (int) $id;
            wanderer_log('link ' . (int) $linkID . ': unlocking system ' . (int) $id . ' failed: ' . $r['error'] . ' (HTTP ' . (int) $r['status'] . ')');
            continue;
        }
        $row = wanderer_push_mapping($db, (int) $linkID)['sys:' . (int) $id] ?? null;
        if ($row) {
            $state = $row['state'];
            unset($state['locked']);
            $state['added'] = true;
            wanderer_push_save($db, $linkID, 'sys', (string) (int) $id, ['state' => $state]);
        }
    }
    return array_merge($failed, array_map('intval', array_slice($ids, 5)));
}

/** A link's rows of fork_wanderer_pushed: "kind:key" => [...] (wanderer_push_plan's $mapping; not the chain names' records) */
function wanderer_push_mapping(PDO $db, $linkID) {
    $stmt = $db->prepare("SELECT kind, pushKey, wandererID, origin, seen, attempts, missing, missingSince, dismissed, state FROM fork_wanderer_pushed WHERE linkID = ? AND kind <> 'tname'");
    $stmt->execute([(int) $linkID]);
    $out = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $state = json_decode((string) $r['state'], true);
        $out[$r['kind'] . ':' . $r['pushKey']] = ['kind' => $r['kind'], 'key' => $r['pushKey'], 'wid' => $r['wandererID'], 'origin' => $r['origin'],
            'seen' => (bool) $r['seen'], 'attempts' => (int) $r['attempts'], 'missing' => (int) $r['missing'],
            'missingSince' => $r['missingSince'] !== null ? strtotime($r['missingSince'] . ' UTC') : null, 'dismissed' => (bool) $r['dismissed'],
            'state' => is_array($state) ? $state : []];
    }
    return $out;
}

/** The push's records of system chain names (kind 'tname', key system id): [system id => ['state' => ['name' => ...]]] */
function wanderer_push_name_rows(PDO $db, $linkID) {
    $stmt = $db->prepare("SELECT pushKey, state FROM fork_wanderer_pushed WHERE linkID = ? AND kind = 'tname'");
    $stmt->execute([(int) $linkID]);
    $out = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $state = json_decode((string) $r['state'], true);
        $out[(int) $r['pushKey']] = ['state' => is_array($state) ? $state : []];
    }
    return $out;
}

/** Saves a mapping row ($set: the columns to write; a new row gets the defaults for the rest) */
function wanderer_push_save(PDO $db, $linkID, $kind, $key, array $set) {
    $cols = ['wandererID' => '', 'origin' => 'created', 'seen' => 0, 'attempts' => 0, 'missing' => 0, 'missingSince' => null, 'dismissed' => 0, 'state' => '{}'];
    foreach ($set as $k => $v) $cols[$k] = $k === 'state' ? json_encode($v) : $v;
    $names = array_keys($cols);
    $update = implode(', ', array_map(function ($c) { return "`$c` = VALUES(`$c`)"; }, array_keys($set))) ?: '`kind` = `kind`';
    $db->prepare('INSERT INTO fork_wanderer_pushed (linkID, kind, pushKey, `' . implode('`, `', $names) . '`, updatedAt) VALUES (?, ?, ?' . str_repeat(', ?', count($names)) . ', UTC_TIMESTAMP())
            ON DUPLICATE KEY UPDATE ' . $update . ', updatedAt = VALUES(updatedAt)')
        ->execute(array_merge([(int) $linkID, $kind, (string) $key], array_values($cols)));
}

function wanderer_push_forget(PDO $db, $linkID, $kind, $key) {
    $db->prepare('DELETE FROM fork_wanderer_pushed WHERE linkID = ? AND kind = ? AND pushKey = ?')->execute([(int) $linkID, $kind, (string) $key]);
}

/** An answer that ends the run (the server or the token is the problem, not this one object) */
function wanderer_push_fatal(array $r) {
    $s = (int) $r['status'];
    return $s === 0 || $s === 401 || $s === 403 || $s === 429 || $s >= 500;
}

/**
 * Carries out wanderer_push_plan()'s actions for a link. Returns the counts ['created', 'adopted', 'updated', 'removed',
 * 'dismissed', 'moved' (systems the layout moved), 'errors', 'pending' (left for the next run), 'byKind' => [...], 'fatal' => null | the answer that stopped it].
 */
function wanderer_push_apply(PDO $db, $linkID, $base, $slug, $token, array $actions, array $names = []) {
    $path = '/api/maps/' . rawurlencode($slug);
    $counts = ['created' => 0, 'adopted' => 0, 'updated' => 0, 'removed' => 0, 'dismissed' => 0, 'moved' => 0, 'errors' => 0, 'pending' => 0, 'byKind' => [], 'fatal' => null];
    $bump = function ($op, $kind) use (&$counts) {
        $counts[$op]++;
        $counts['byKind'][$kind][$op] = ($counts['byKind'][$kind][$op] ?? 0) + 1;
    };
    $writes = 0;
    $fail = function ($a, array $r) use (&$counts, $linkID) {
        $counts['errors']++;
        wanderer_log('link ' . (int) $linkID . ': push ' . $a['op'] . ' ' . $a['kind'] . ' ' . $a['key'] . ' failed: ' . ($r['error'] ?? 'no answer') . ' (HTTP ' . (int) $r['status'] . ')');
        if (wanderer_push_fatal($r)) $counts['fatal'] = $r;
    };

    // Mapping-only actions
    foreach ($actions as $a) {
        $row = $a['row'] ?? null;
        switch ($a['op']) {
            case 'seen':
                wanderer_push_save($db, $linkID, $a['kind'], $a['key'], ['seen' => 1, 'missing' => 0, 'missingSince' => null, 'attempts' => 0, 'wandererID' => $a['wid'] !== '' ? $a['wid'] : $row['wid']]);
                break;
            case 'miss':
                wanderer_push_save($db, $linkID, $a['kind'], $a['key'], ['missing' => min(250, (int) $row['missing'] + 1),
                    'missingSince' => gmdate('Y-m-d H:i:s', !empty($row['missingSince']) ? (int) $row['missingSince'] : time())]);
                break;
            case 'dismiss':
                wanderer_push_save($db, $linkID, $a['kind'], $a['key'], ['dismissed' => 1, 'state' => $a['obj']['state']]);
                $bump('dismissed', $a['kind']);
                break;
            case 'forget':
                wanderer_push_forget($db, $linkID, $a['kind'], $a['key']);
                break;
            case 'link':
                // (both ways) on the map already: linked as it is, nothing written
                wanderer_push_save($db, $linkID, $a['kind'], $a['key'], ['origin' => 'adopted', 'seen' => 1, 'state' => wanderer_push_link_state($a['obj']['state'], $a['have'] ?? []), 'wandererID' => (string) ($a['wid'] ?? '')]);
                $bump('adopted', $a['kind']);
                break;
            case 'place':
                // the layout's record of a system (where the push placed it, or 'pin': a Wanderer user moved it)
                wanderer_push_save($db, $linkID, 'sys', $a['key'], ['state' => $a['state']]);
                break;
            case 'rebase':
                // changed in Tripwire to what Wanderer has already: nothing to write
                wanderer_push_save($db, $linkID, $a['kind'], $a['key'], ['state' => $a['obj']['state'], 'wandererID' => $a['wid'] !== '' ? $a['wid'] : $row['wid']]);
                break;
        }
    }

    // Systems and connections: one batch upsert (it answers counts, not one result per item: the next snapshot shows what
    // it took, and anything not taken is written again, see wanderer_push_plan's 'seen')
    $batch = array_values(array_filter($actions, function ($a) { return in_array($a['op'], ['create', 'adopt', 'update', 'move'], true) && $a['kind'] !== 'sig'; }));
    $body = ['systems' => [], 'connections' => []];
    foreach ($batch as $a) {
        if ($a['kind'] === 'sys') {
            if ($a['op'] === 'create') $body['systems'][] = isset($a['pos'])
                ? ['solar_system_id' => (int) $a['key'], 'position_x' => (int) $a['pos'][0], 'position_y' => (int) $a['pos'][1], 'update_existing' => false]
                : ['solar_system_id' => (int) $a['key']];
            elseif ($a['op'] === 'move') $body['systems'][] = ['solar_system_id' => (int) $a['key'], 'position_x' => (int) $a['pos'][0], 'position_y' => (int) $a['pos'][1]];
        }
        else $body['connections'][] = wanderer_push_conn_body($a['obj'], $a['op'] === 'update' ? $a['fields'] : null);
    }
    if ($body['systems'] || $body['connections']) {
        $writes++;
        $r = wanderer_request('POST', $base, $path . '/systems', $token, $body);
        if ($r['error'] !== null) {
            foreach ($batch as $a) if ($a['op'] !== 'adopt' || $a['kind'] !== 'sys') $fail($a, $r);
            if ($counts['fatal']) return $counts;
            $batch = array_values(array_filter($batch, function ($a) { return $a['op'] === 'adopt' && $a['kind'] === 'sys'; }));
        }
    }
    foreach ($batch as $a) {
        $row = $a['row'] ?? null;
        if ($a['op'] === 'update') {
            wanderer_push_save($db, $linkID, $a['kind'], $a['key'], ['state' => $a['obj']['state']]);
            $bump('updated', $a['kind']);
        } elseif ($a['op'] === 'move') {
            wanderer_push_save($db, $linkID, 'sys', $a['key'], ['state' => $a['state']]);
            $bump('moved', 'sys');
        } elseif ($a['op'] === 'adopt') {
            wanderer_push_save($db, $linkID, $a['kind'], $a['key'], ['origin' => 'adopted', 'seen' => 1, 'state' => $a['obj']['state'], 'wandererID' => (string) ($a['wid'] ?? '')]);
            $bump('adopted', $a['kind']);
        } else {
            // a system the push adds keeps its origin when it was the push's before (written again)
            // (the root of the chain around one system: 'added', the push's own, locked below; a new record: a lock taken off before is gone)
            wanderer_push_save($db, $linkID, $a['kind'], $a['key'], ['origin' => $row['origin'] ?? 'created', 'seen' => 0, 'attempts' => min(250, (int) ($row['attempts'] ?? 0) + 1),
                'missing' => 0, 'state' => $a['obj']['state'] + (!empty($a['lock']) ? ['added' => true] : [])]);
            if (!$row) $bump('created', $a['kind']);
        }
    }

    // The chain around one system (wanderer/scope.php): its root locked right after the push added it (a 'create' with 'lock'
    // that the batch took) or when that failed before ('lock'): PUT /systems/<id> {locked: true}, then 'locked' in its
    // record. A system it locked that isn't the root any more ('unlock'): {locked: false}, then let go of. Before the
    // signatures, so the write cap leaves them for the next run rather than the lock.
    $locks = array_merge(array_filter($batch, function ($a) { return $a['op'] === 'create' && !empty($a['lock']); }),
        array_filter($actions, function ($a) { return in_array($a['op'], ['lock', 'unlock'], true); }));
    foreach ($locks as $a) {
        if ($writes >= WANDERER_PUSH_MAX_WRITES) { $counts['pending']++; continue; }
        $writes++;
        $on = $a['op'] !== 'unlock';
        $r = wanderer_request('PUT', $base, $path . '/systems/' . (int) $a['key'], $token, ['locked' => $on]);
        // (not one that ends the run: Wanderer answers 500 for a system it doesn't have; a record still there is tried again)
        if ($r['error'] !== null) { $counts['errors']++; wanderer_log('link ' . (int) $linkID . ': push ' . $a['op'] . ' sys ' . $a['key'] . ' failed: ' . $r['error'] . ' (HTTP ' . (int) $r['status'] . ')'); continue; }
        if (!$on) { wanderer_push_forget($db, $linkID, 'sys', $a['key']); $bump('updated', 'sys'); continue; }
        // (its record as it is now: written above this run)
        $cur = wanderer_push_mapping($db, $linkID)['sys:' . $a['key']]['state'] ?? [];
        wanderer_push_save($db, $linkID, 'sys', $a['key'], ['state' => ['locked' => true] + $cur]);
        if ($a['op'] === 'lock') $bump('updated', 'sys');
    }

    // Signatures, one request each
    foreach ($actions as $a) {
        if ($a['kind'] !== 'sig' || !in_array($a['op'], ['create', 'adopt', 'update'], true)) continue;
        if ($writes >= WANDERER_PUSH_MAX_WRITES) { $counts['pending']++; continue; }
        $writes++;
        $row = $a['row'] ?? null;
        $wid = (string) ($a['wid'] ?? '');
        if ($a['op'] === 'update' && $wid !== '') {
            $r = wanderer_request('PUT', $base, $path . '/signatures/' . rawurlencode($wid), $token, wanderer_push_sig_body($a['obj'], $a['fields'], $a['have'] ?? []));
        } else {
            $body = wanderer_push_sig_body($a['obj'], null, $a['have'] ?? []);
            if (!empty($a['nolink'])) unset($body['linked_system_id']);   // (wanderer_scope_push_actions)
            $r = wanderer_request('POST', $base, $path . '/signatures', $token, $body);
        }
        if ($r['error'] !== null) { $fail($a, $r); if ($counts['fatal']) return $counts; continue; }
        $got = (string) ($r['json']['data']['id'] ?? '');
        if ($got !== '') $wid = $got;
        if ($a['op'] === 'update') {
            wanderer_push_save($db, $linkID, 'sig', $a['key'], ['state' => $a['obj']['state'], 'wandererID' => $wid]);
            $bump('updated', 'sig');
        } elseif ($a['op'] === 'adopt') {
            wanderer_push_save($db, $linkID, 'sig', $a['key'], ['origin' => 'adopted', 'seen' => 1, 'state' => $a['obj']['state'], 'wandererID' => $wid]);
            $bump('adopted', 'sig');
        } else {
            wanderer_push_save($db, $linkID, 'sig', $a['key'], ['origin' => $row['origin'] ?? 'created', 'seen' => 0, 'attempts' => min(250, (int) ($row['attempts'] ?? 0) + 1),
                'missing' => 0, 'state' => $a['obj']['state'], 'wandererID' => $wid]);
            if (!$row) $bump('created', 'sig');
        }
    }

    // Systems' chain names (wanderer_push_names): PUT /systems/<id> {temporary_name}, then the record (only once written)
    foreach ($names as $n) {
        if ($n['write']) {
            if ($writes >= WANDERER_PUSH_MAX_WRITES) { $counts['pending']++; continue; }
            $writes++;
            $r = wanderer_request('PUT', $base, $path . '/systems/' . (int) $n['key'], $token, ['temporary_name' => $n['value']]);
            if ($r['error'] !== null) { $fail(['op' => 'name', 'kind' => 'sys', 'key' => $n['key']], $r); if ($counts['fatal']) return $counts; continue; }
            $bump('updated', 'sys');
        }
        if ($n['forget']) wanderer_push_forget($db, $linkID, 'tname', $n['key']);
        else wanderer_push_save($db, $linkID, 'tname', $n['key'], ['origin' => 'adopted', 'seen' => 1, 'state' => ['name' => $n['save'], 'set' => $n['set'], 'via' => $n['via']]]);
    }

    // Removals (a 404 is fine: already gone)
    foreach ($actions as $a) {
        if ($a['op'] !== 'delete') continue;
        if ($writes >= WANDERER_PUSH_MAX_WRITES) { $counts['pending']++; continue; }
        $wid = (string) ($a['wid'] ?? '');
        if ($a['kind'] === 'conn' && $wid === '') {
            [$src, $tgt] = explode(':', $a['key']);
            $target = '/connections?' . http_build_query(['solar_system_source' => $src, 'solar_system_target' => $tgt]);
        } elseif ($wid === '') {
            wanderer_push_forget($db, $linkID, $a['kind'], $a['key']);   // no id to remove it by (not on the map any more)
            continue;
        } else {
            $target = ['sig' => '/signatures/', 'conn' => '/connections/', 'sys' => '/systems/'][$a['kind']] . rawurlencode($wid);
        }
        $writes++;
        $r = wanderer_request('DELETE', $base, $path . $target, $token);
        // a hole's two signatures: removing one makes Wanderer remove its back-linked partner too, whose own removal then
        // answers 422 (not 404). Left in the mapping: the next snapshot shows whether it is gone (forgotten) or not (again)
        if ($r['error'] !== null && $a['kind'] === 'sig' && (int) $r['status'] === 422) continue;
        if ($r['error'] !== null && (int) $r['status'] !== 404) { $fail($a, $r); if ($counts['fatal']) return $counts; continue; }
        wanderer_push_forget($db, $linkID, $a['kind'], $a['key']);
        $bump('removed', $a['kind']);
    }
    return $counts;
}

/**
 * One push run for a link (row of fork_wanderer_maps, direction 'push'). Returns as wanderer_sync_mask: ['ok' => bool,
 * 'counts' => [...] | 'error' => text]. Shares the import's per-mask lock, so it never overlaps a run of the mask's
 * links or Mask Admin's changes to them.
 */
function wanderer_push_mask(PDO $db, array $row, $reason = 'interval') {
    $mask = (string) $row['maskID'];
    $link = (int) $row['linkID'];
    $lock = 'wanderer.' . $mask;
    $got = $db->prepare('SELECT GET_LOCK(CONCAT(LEFT(DATABASE(), 40), ".", ?), 0)');
    $got->execute([$lock]);
    if ((int) $got->fetchColumn() !== 1) return ['ok' => false, 'error' => 'already running', 'busy' => true];
    try {
        $fresh = wanderer_link_row($db, $link, $mask);
        if (!$fresh || !(int) $fresh['enabled'] || $fresh['baseUrl'] !== $row['baseUrl'] || $fresh['mapSlug'] !== $row['mapSlug'] || wanderer_direction($fresh) !== 'push') {
            return ['ok' => false, 'error' => 'the link changed', 'busy' => true];
        }
        $row = $fresh;
        if ($row['requestedAt'] !== null) $db->prepare('UPDATE fork_wanderer_maps SET requestedAt = NULL WHERE linkID = ?')->execute([$link]);
        $p = wanderer_push_run($db, $row);
        if (!$p['ok']) return wanderer_record_failure($db, $row, $p['status'], $p['error']) + ['fingerprint' => $p['fingerprint']];
        $counts = $p['counts'];
        $counts['reason'] = $reason;
        $counts['first'] = $row['firstImportAt'] === null;
        $stored = $counts;
        $stored['lastChange'] = wanderer_last_change($counts, json_decode((string) ($row['lastCounts'] ?? ''), true));
        // pending writes (over the per-run cap) are planned again at once; else the next full check after the interval
        $next = time() + ($counts['pending'] ? WANDERER_PUSH_GAP : 60 * (int) $row['intervalMin']);
        $db->prepare('UPDATE fork_wanderer_maps SET mapName = ?, lastRunAt = UTC_TIMESTAMP(), lastSuccessAt = UTC_TIMESTAMP(), lastError = ?, failures = 0,
                lastCounts = ?, nextRunAt = ?, firstImportAt = COALESCE(firstImportAt, UTC_TIMESTAMP()), mode = \'push\' WHERE linkID = ?')
            ->execute([$p['mapName'], $p['problem'], json_encode($stored), wanderer_utc($next), $link]);
        // the history: changes Wanderer refused, else a recovery (a hold is no problem: it is on purpose)
        wanderer_history_succeeded($db, $link, $p['historyText'] !== '' ? [['send', $p['historyText']]] : []);
        return ['ok' => true, 'counts' => $counts, 'fingerprint' => $p['fingerprint']];
    } catch (Throwable $e) {
        wanderer_log(wanderer_link_label($row) . ': push failed: ' . $e->getMessage());
        return wanderer_record_failure($db, $row, 0, 'Internal error while pushing (see the server log)');
    } finally {
        $db->prepare('SELECT RELEASE_LOCK(CONCAT(LEFT(DATABASE(), 40), ".", ?))')->execute([$lock]);
    }
}

/**
 * The push itself, for a link the caller holds the lock of and has just read ($row): reads the chain and the map, plans
 * and writes. Records nothing in fork_wanderer_maps. $opts['both']: a link both ways (wanderer_push_plan). Returns
 * ['ok' => true, 'counts' => [... 'systems', 'connections', 'holes', 'signatures' (sent), 'solo' (not sent: in a system with no connection)], 'fingerprint', 'mapName', 'problem'
 * (text for the status, '' when none), 'held' (bool: the answer had no systems), 'unsent' (both ways: wanderer_push_unsent),
 * 'soloRemoved' (both ways: [Wanderer signature id => true] taken off the map as solo this run)] or ['ok' => false, 'status', 'error',
 * 'fingerprint'].
 */
function wanderer_push_run(PDO $db, array $row, array $opts = []) {
    $mask = (string) $row['maskID'];
    $link = (int) $row['linkID'];
    // before reading the chain: a change made while this run reads is then seen by the next one
    $fingerprint = wanderer_push_fingerprint($db, $mask);
    $token = wanderer_unseal($row['token']);
    if ($token === null || $token === '') {
        return ['ok' => false, 'status' => 0, 'error' => 'The saved token can\'t be read (the server\'s secret key changed): enter the token again', 'fingerprint' => $fingerprint];
    }
    [$sigs, $holes] = wanderer_push_tw_rows($db, $mask);
    $desired = wanderer_push_desired($sigs, $holes, wanderer_push_hole_types(), time());
    $snap = wanderer_fetch_snapshot($row['baseUrl'], $row['mapSlug'], $token, time());   // (structures: not needed)
    if (!$snap['ok']) return ['ok' => false, 'status' => $snap['status'], 'error' => $snap['error'], 'fingerprint' => $fingerprint];
    $name = $row['mapName'];
    if ($name === '') $name = wanderer_fetch_name($row['baseUrl'], $row['mapSlug'], $token) ?? $row['mapSlug'];
    $w = wanderer_push_index($snap['systems'], $snap['signatures']);
    $mapping = wanderer_push_mapping($db, $link);
    // (a system marked only by a chain name the push set is still the push's to lay out and remove)
    $nameRows = wanderer_push_name_rows($db, $link);
    $w = wanderer_push_names_unmark($w, $nameRows);
    // (a wormhole signature whose far side Tripwire doesn't know keeps Wanderer's link)
    $desired = wanderer_push_keep_links($desired, $w);
    // the chain around one system (wanderer/scope.php): what Tripwire's holes connect to it, the root with no connection too
    $scope = wanderer_scope($row);
    $comp = $scope ? wanderer_scope_tw_component($sigs, $holes, $scope, wanderer_scope_cut($mapping, $w)) : [];
    if ($scope) {
        $full = $desired;
        $desired = wanderer_scope_push_desired($desired, $comp, $scope, $w);
        $opts['scope'] = $scope;
        $opts['outside'] = wanderer_scope_push_outside($full, $desired);
    }
    if (!empty($opts['both'])) $opts['gone'] = wanderer_both_gone($db, $link, $desired, $sigs, $w);
    if (!empty($opts['both'])) $opts['protect'] = wanderer_both_protect($db, $row, $desired, $mapping, $w);
    // (what goes out: signatures in a system with no connection don't, wanderer_push_drop_solo)
    [$withoutSolo, $soloKeys] = wanderer_push_drop_solo($desired, $mapping, $w, $opts);
    $sent = $withoutSolo['stats'];
    // (the mask's home stays on the map; the chain around one system is laid out and named from its root)
    $opts['home'] = wanderer_push_home($db, $mask);
    $root = $scope ?: $opts['home'];
    $actions = wanderer_push_plan($desired, $mapping, $w, time(), $opts);
    $held = $actions && $actions[0]['op'] === 'hold';
    if (!$held) $actions = wanderer_push_layout($actions, $desired, $mapping, $w, $root, $opts);
    if ($scope) $actions = wanderer_scope_push_actions($actions, $comp, $w);
    $sigsHeld = $actions && $actions[0]['op'] === 'holdsigs' ? (int) $actions[0]['key'] : 0;
    // the systems' chain names (a system the push adds this run is named on the next, once it is on the map)
    $names = ['actions' => [], 'pending' => 0];
    if (!$held) {
        $creating = [];
        foreach ($actions as $a) if ($a['op'] === 'create' && $a['kind'] === 'sys') $creating[(int) $a['key']] = true;
        // (connections Wanderer won't have are left out, as the import leaves them out: wanderer_push_drop_solo's)
        $skip = [];
        foreach ($withoutSolo['conns'] as $key => $_) {
            if (!empty($mapping['conn:' . $key]['dismissed']) || isset($opts['gone']['conn:' . $key]) || (isset($w['others'][$key]) && !isset($w['conns'][$key]))) $skip[$key] = true;
        }
        // (and the map's own wormhole connections that stay: the import's tree has them)
        // (the chain around one system: one outside it the push only lets go of stays too)
        $deleting = [];
        foreach ($actions as $a) if ($a['op'] === 'delete' && $a['kind'] === 'conn') $deleting[(string) $a['key']] = true;
        $extra = [];
        foreach ($w['conns'] as $key => $c) {
            if (isset($withoutSolo['conns'][$key])) continue;
            $m = $mapping['conn:' . $key] ?? null;
            if ($m && empty($m['dismissed']) && !isset($opts['protect']['conn:' . $key]) && (!$scope || isset($deleting[(string) $key]))) continue;   // the push removes it
            $extra[$key] = [(int) $c['source'], (int) $c['target']];
        }
        $names = wanderer_push_names($withoutSolo, $nameRows, $w, $root, $creating, $skip, $extra);
    }
    $counts = $held ? ['created' => 0, 'adopted' => 0, 'updated' => 0, 'removed' => 0, 'dismissed' => 0, 'moved' => 0, 'errors' => 0, 'pending' => 0, 'byKind' => [], 'fatal' => null]
        : wanderer_push_apply($db, $link, $row['baseUrl'], $row['mapSlug'], $token, $actions, $names['actions']);
    $counts['pending'] += $names['pending'];
    // the map's holes for Favourites routes (wanderer/routes.php), without the connections this run removed (the snapshot
    // was read before the writes: a hole deleted in Tripwire would else stay "open" there until the next read)
    $gone = [];
    if (!$held) foreach ($actions as $a) if ($a['op'] === 'delete' && $a['kind'] === 'conn' && (string) ($a['wid'] ?? '') !== '') $gone[(string) $a['wid']] = true;
    wanderer_routes_save($db, $row, $snap, $gone);
    // both ways: what didn't go out, so the import doesn't take Wanderer's value over it (Tripwire wins a tie)
    $unsent = !empty($opts['both']) && !$held ? wanderer_push_unsent($desired, wanderer_push_mapping($db, $link), $w) : [];
    // (and the systems whose chain name didn't go out: 'sys:<id>', the import keeps Tripwire's name of the side leading there)
    if (!empty($opts['both']) && !$held && $names['actions']) {
        $after = wanderer_push_name_rows($db, $link);
        foreach ($names['actions'] as $n) {
            if ($n['write'] && !(isset($after[$n['key']]) && ($after[$n['key']]['state']['name'] ?? null) === $n['save'])) $unsent['sys:' . $n['key']] = ['temporary_name'];
        }
    }
    // both ways: the Wanderer ids of the signatures this run took off the map because their system has no connection any
    // more (the import lets go of them, wanderer_plan $opts['soloRemoved'], rather than taking it as a Wanderer user's delete)
    $soloRemoved = [];
    if (!empty($opts['both']) && !$held) foreach ($actions as $a) {
        if ($a['op'] === 'delete' && $a['kind'] === 'sig' && isset($soloKeys['sig:' . $a['key']]) && (string) ($a['wid'] ?? '') !== '') $soloRemoved[(string) $a['wid']] = true;
    }
    if ($counts['fatal']) {
        $f = $counts['fatal'];
        unset($counts['fatal']);
        // ('counts': what this run did write; both.php still imports after a server error on a write)
        return ['ok' => false, 'status' => $f['status'], 'error' => 'Writing to Wanderer failed: ' . ($f['error'] ?? 'no answer'), 'fingerprint' => $fingerprint,
            'writeFailed' => true, 'unsent' => $unsent, 'soloRemoved' => $soloRemoved, 'counts' => $counts + ['systems' => count($w['systems']), 'connections' => count($w['conns']), 'holes' => $desired['stats']['holes'], 'signatures' => $sent['signatures'], 'solo' => $sent['solo']]];
    }
    unset($counts['fatal']);
    $counts['systems'] = count($w['systems']);
    $counts['connections'] = count($w['conns']);
    $counts['holes'] = $desired['stats']['holes'];
    $counts['signatures'] = $sent['signatures'];
    $counts['solo'] = $sent['solo'];   // signatures not sent: in a system with no connection
    $pruneHeld = 0;
    foreach ($actions as $a) if (!empty($a['pruneHeld'])) $pruneHeld = (int) $a['pruneHeld'];
    $problem = $held ? 'Wanderer returned no systems; not changing anything (if the map really is empty, disconnect and link it again)'
        : ($counts['errors'] ? $counts['errors'] . ' change(s) could not be written; see the server log'
        : ($sigsHeld ? 'Wanderer did not list ' . $sigsHeld . ' of the signatures it had; not taking them as deleted yet (only once they stay missing for '
            . WANDERER_HOLD_RUNS . ' checks and ' . (WANDERER_HOLD_SECONDS / 60) . ' minutes)'
        : ($pruneHeld ? $pruneHeld . ' system(s) fell off the chain; removing them from the map only once that stays so for '
            . WANDERER_HOLD_RUNS . ' checks and ' . (WANDERER_HOLD_SECONDS / 60) . ' minutes (many at once)' : '')));
    return ['ok' => true, 'counts' => $counts, 'fingerprint' => $fingerprint, 'mapName' => $name, 'problem' => $problem, 'held' => $held, 'unsent' => $unsent,
        'soloRemoved' => $soloRemoved,
        // the history's words for a problem (not a hold: on purpose); without the count, so repeats group
        'historyText' => !$held && $counts['errors'] > 0 ? 'Some changes could not be written; see the server log' : ''];
}
