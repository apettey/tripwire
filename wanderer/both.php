<?php
// Fork-owned: Wanderer sync both ways (direction 'both', see wanderer/wanderer.inc.php): one run is the push (Tripwire ->
// Wanderer, push.php) and then the import (Wanderer -> Tripwire, sync.php), under the mask's lock, so a change on either
// side reaches the other in the same run.
//
// Tripwire wins a tie: the push runs first, so a field changed on both sides between two runs is written to Wanderer
// before the import reads the map again (and then finds Wanderer as Tripwire has it). Neither half writes what the other
// side already has, so the push's writes don't come back as Wanderer changes and the import's don't go out again
// (wanderer_push_plan 'rebase', wanderer_plan $opts['both']). What one side has when the link starts is linked without
// writing, both ways; from then on only changes travel. Deletions travel too: one in Tripwire is removed from Wanderer
// by the push (what it linked), one in Wanderer from Tripwire by the import (with its usual missing-twice and hold rules).

require_once(__DIR__ . '/push.php');

/**
 * Both ways, what the push must not write as new: objects the import brought in or linked, still in the form it got them
 * from Wanderer (the same signature IDs), that Wanderer no longer lists (wanderer_push_plan checks that) while the import
 * already sees them missing, or on the push's first look at a link whose import half was kept (switched from an import
 * link): a Wanderer user removed them, and the import removes them from Tripwire in its own time. A pilot's change in
 * Tripwire (another signature ID, a side scanned) is another form: written as usual; so is an object Wanderer still lists
 * under another key (a far side a pilot moved: wanderer_both_seed takes the old key over). $desired:
 * wanderer_push_desired(); $sigs: its Tripwire signature rows; $w: wanderer_push_index(); $first: the push had no rows
 * yet. Returns ["kind:key" => true].
 */
function wanderer_both_gone(PDO $db, $mask, array $desired, array $sigs, array $w, $first) {
    $code = function ($id) use ($sigs) { return isset($sigs[$id]) ? wanderer_sig_id($sigs[$id]['signatureID']) : null; };
    $listed = [];
    foreach (['conns', 'sigs'] as $list) foreach ($w[$list] as $there) $listed[(string) ($there['id'] ?? '')] = true;
    $sigForm = $holeForm = [];   // Tripwire id => true, when in the import's form and to be held back
    foreach (wanderer_mapping($db, $mask) as $m) {
        if ($m['dismissed'] || !$m['ids'] || !($first || $m['missing'] > 0) || isset($listed[(string) $m['key']])) continue;
        $st = $m['state'] ?? [];
        if ($m['kind'] === 'sig' || $m['kind'] === 'whsig') {
            $id = (int) ($m['ids'][$m['kind'] === 'sig' ? 0 : 1] ?? 0);
            if ($id > 0 && ($st['sig'] ?? null) !== null && $code($id) === strtolower((string) $st['sig'])) $sigForm[$id] = true;
        } elseif ($m['kind'] === 'hole') {
            $same = true;
            foreach ([1 => 'sigA', 2 => 'sigB'] as $i => $f) {
                $id = (int) ($m['ids'][$i] ?? 0);
                $mine = $id > 0 ? $code($id) : null;
                $theirs = ($st[$f] ?? null) === null ? null : strtolower((string) $st[$f]);
                if ($mine !== $theirs) $same = false;
                elseif ($id > 0 && $mine !== null) $sigForm[$id] = true;
            }
            if ($same) $holeForm[(int) $m['ids'][0]] = true;
        }
    }
    $out = [];
    foreach ($desired['tw'] as $mk => [$kind, $id]) if (isset(($kind === 'hole' ? $holeForm : $sigForm)[$id])) $out[$mk] = true;
    return $out;
}

/**
 * Both ways, the push's first look at a link whose import half was kept (switched from an import link): the push takes
 * over what the import knows of the map, under the keys Wanderer has them by (the import's objects and a hole's two
 * signatures, as $snap lists them). A key Tripwire's chain has too is linked as the push's 'link' would; one it no longer
 * has (a pilot gave the signature another ID, moved a far side, while the link was import-only) is the old form, which
 * the push then removes as its new form goes out (else both stayed: Wanderer kept the old, the import took the new for
 * another object). What Wanderer no longer lists isn't taken over (wanderer_both_gone). $w: wanderer_push_index($snap).
 */
function wanderer_both_seed(PDO $db, $mask, array $snap, array $w, array $desired) {
    $ids = [];   // Wanderer ids the import has
    $model = null;
    foreach (wanderer_mapping($db, $mask) as $m) {
        if ($m['dismissed'] || !in_array($m['kind'], ['hole', 'sig', 'whsig'], true)) continue;
        $ids[(string) $m['key']] = true;
        if ($m['kind'] !== 'hole') continue;
        $model = $model ?? wanderer_model($snap['systems'], $snap['signatures'], null);
        foreach ($model['holes'][(string) $m['key']]['sigKeys'] ?? [] as $sk) if ($sk !== null) $ids[(string) $sk] = true;
    }
    if (!$ids) return;
    foreach (['conns' => 'conn', 'sigs' => 'sig'] as $list => $kind) {
        foreach ($w[$list] as $key => $there) {
            if (!isset($ids[(string) ($there['id'] ?? '')])) continue;
            wanderer_push_save($db, $mask, $kind, $key, ['origin' => 'adopted', 'seen' => 1, 'wandererID' => (string) $there['id'],
                'state' => $desired[$list][$key]['state'] ?? []]);
        }
    }
}

/**
 * Both ways, after the import, with its snapshot (read after the push wrote). What the push wrote and the snapshot lists
 * is on the map: marked seen with its Wanderer id. What the import just brought into Tripwire (or linked) and the push has
 * no row for: linked for the push too, as the push's 'link' would. Else a Wanderer user deleting either before the next
 * push looked like a write that never landed or a new object of Tripwire's, and the push wrote it back (and the import
 * kept it).
 */
function wanderer_both_seen(PDO $db, $mask, array $snap) {
    $w = wanderer_push_index($snap['systems'], $snap['signatures']);
    if (!$w['systems']) return;
    $mapping = wanderer_push_mapping($db, $mask);
    [$sigs, $holes] = wanderer_push_tw_rows($db, $mask);
    $desired = wanderer_push_desired($sigs, $holes, wanderer_push_hole_types(), time());
    foreach (['conns' => 'conn', 'sigs' => 'sig'] as $list => $kind) {
        foreach ($desired[$list] as $key => $obj) {
            if (isset($mapping[$kind . ':' . $key]) || !isset($w[$list][$key])) continue;
            wanderer_push_save($db, $mask, $kind, $key, ['origin' => 'adopted', 'seen' => 1, 'state' => $obj['state'], 'wandererID' => (string) ($w[$list][$key]['id'] ?? '')]);
        }
    }
    foreach ($mapping as $r) {
        if ($r['seen'] || $r['dismissed']) continue;
        if ($r['kind'] === 'sys') {
            if (isset($w['systems'][(int) $r['key']])) wanderer_push_save($db, $mask, 'sys', $r['key'], ['seen' => 1, 'missing' => 0, 'missingSince' => null, 'attempts' => 0]);
            continue;
        }
        $there = $w[$r['kind'] === 'conn' ? 'conns' : 'sigs'][$r['key']] ?? null;
        if (!$there) continue;
        wanderer_push_save($db, $mask, $r['kind'], $r['key'], ['seen' => 1, 'missing' => 0, 'missingSince' => null, 'attempts' => 0,
            'wandererID' => (string) ($there['id'] ?? '') !== '' ? (string) $there['id'] : $r['wid']]);
    }
}

/** Wanderer ids of what the push created (Tripwire's own: its life is Tripwire's, not kept alive by Wanderer listing it) */
function wanderer_both_sent(PDO $db, $maskID) {
    $stmt = $db->prepare("SELECT wandererID FROM fork_wanderer_pushed WHERE maskID = ? AND origin = 'created' AND wandererID <> ''");
    $stmt->execute([(string) $maskID]);
    return array_fill_keys($stmt->fetchAll(PDO::FETCH_COLUMN), true);
}

/**
 * What the push must not remove from Wanderer (push mapping keys => true): objects the push linked (not created), gone
 * from Tripwire through Tripwire's own clean-up rather than a pilot's delete. Such an object was on the map before
 * Tripwire had it (or came from it); Tripwire only lost it because its life ran out while the import couldn't keep it
 * alive (Wanderer down, the worker stopped). The import brings it back. A pilot's delete (the audit log; without it,
 * before the time Tripwire's clean-up would have removed it) is removed from Wanderer as usual.
 */
function wanderer_both_protect(PDO $db, array $row, array $desired, array $mapping, array $w) {
    $mask = (string) $row['maskID'];
    $imported = null;
    $deleted = null;
    $holeOf = null;   // "system:sig" of a side of a hole the import knows => that import mapping
    $out = [];
    foreach ($mapping as $mk => $m) {
        if ($m['kind'] === 'sys' || $m['origin'] === 'created' || $m['dismissed']) continue;
        $list = $m['kind'] === 'conn' ? 'conns' : 'sigs';
        if (isset($desired[$list][$m['key']])) continue;
        $there = $w[$list][$m['key']] ?? null;
        if (!$there) continue;
        if ($imported === null) {
            $imported = wanderer_mapping($db, $mask);
            $deleted = wanderer_user_deletes($db, $mask, !empty($row['plannedAt']) ? strtotime($row['plannedAt'] . ' UTC') : null);
        }
        $wid = (string) ($there['id'] ?: $m['wid']);
        $im = $m['kind'] === 'conn' ? ($imported['hole:' . $wid] ?? null) : ($imported['sig:' . $wid] ?? $imported['whsig:' . $wid] ?? null);
        if (!$im && $m['kind'] === 'sig') {
            // a side of a hole: the import maps it with its connection (the systems from Wanderer's connection)
            if ($holeOf === null) {
                $holeOf = [];
                $pairOf = [];
                foreach ($w['conns'] as $pair => $c) $pairOf[(string) $c['id']] = explode(':', $pair);
                foreach ($imported as $ir) {
                    if ($ir['kind'] !== 'hole' || !isset($pairOf[$ir['key']])) continue;
                    foreach (['sigA', 'sigB'] as $s) {
                        $code = strtolower((string) ($ir['state'][$s] ?? ''));
                        if ($code !== '') foreach ($pairOf[$ir['key']] as $sys) $holeOf[$sys . ':' . $code] = $ir;
                    }
                }
            }
            $im = $holeOf[strtolower($m['key'])] ?? null;
        }
        if (!$im) continue;   // only the push knows it: removed as usual
        // Tripwire still has the object the import mapped: a pilot edited it (another signature ID or system, which is
        // another push key): its old form leaves the map as usual
        $tid = (int) ($im['ids'][0] ?? 0);
        $still = $db->prepare($im['kind'] === 'sig' ? 'SELECT 1 FROM signatures WHERE id = ? AND maskID = ?' : 'SELECT 1 FROM wormholes WHERE id = ? AND maskID = ?');
        $still->execute([$tid, $mask]);
        if ($still->fetchColumn()) continue;
        if ($deleted !== null) {
            // (Tripwire records deleting a wormhole signature as the wormhole's delete)
            $byPilot = $im['kind'] === 'sig' ? isset($deleted['sig'][strtolower($m['key'])])
                : isset($deleted['wh'][(int) ($im['ids'][0] ?? 0)]);
        } else {
            $byPilot = $im['expiresAt'] === null || $im['expiresAt'] > time();
        }
        if (!$byPilot) $out[$mk] = true;
    }
    return $out;
}

/**
 * One run both ways for a mask (row of fork_wanderer_maps). Returns as wanderer_sync_mask, plus 'fingerprint' (the
 * mask's chain as the push read it, for the worker) and 'push' (the push half's counts).
 */
function wanderer_both_mask(PDO $db, array $row, $reason = 'interval') {
    $mask = (string) $row['maskID'];
    $lock = 'wanderer.' . $mask;
    $got = $db->prepare('SELECT GET_LOCK(CONCAT(LEFT(DATABASE(), 40), ".", ?), 0)');
    $got->execute([$lock]);
    if ((int) $got->fetchColumn() !== 1) return ['ok' => false, 'error' => 'already running', 'busy' => true];
    try {
        $fresh = wanderer_map_row($db, $mask);
        if (!$fresh || !(int) $fresh['enabled'] || $fresh['baseUrl'] !== $row['baseUrl'] || $fresh['mapSlug'] !== $row['mapSlug'] || wanderer_direction($fresh) !== 'both') {
            return ['ok' => false, 'error' => 'the link changed', 'busy' => true];
        }
        // "Sync now" is done once a run really starts (also when it fails or throws: it then waits for its backoff)
        if ($fresh['requestedAt'] !== null) {
            $db->prepare('UPDATE fork_wanderer_maps SET requestedAt = NULL WHERE maskID = ?')->execute([$mask]);
            $fresh['requestedAt'] = null;
        }
        $p = wanderer_push_run($db, $fresh, ['both' => true]);
        // Wanderer answered a write with an error (it may do so for one object every time): the import still runs,
        // so Wanderer's changes still come in and what came from it is kept alive; the push error is the status problem
        // (also 429, Wanderer slowing the writes down, and 403, a token that may read but not write)
        if (!$p['ok'] && !empty($p['writeFailed']) && ((int) $p['status'] >= 500 || in_array((int) $p['status'], [403, 429], true))) {
            $p = ['ok' => true, 'counts' => $p['counts'], 'fingerprint' => $p['fingerprint'], 'problem' => $p['error'], 'held' => false, 'unsent' => $p['unsent'] ?? []];
        }
        if (!$p['ok']) {
            return wanderer_record_failure($db, $fresh, $p['status'], 'Sending to Wanderer: ' . $p['error']) + ['fingerprint' => $p['fingerprint']];
        }
        // the import (the lock is the same one, taken again: MySQL named locks count per connection)
        $r = wanderer_sync_mask($db, $fresh, $reason, $p);
        // more to send than one run writes: the next run soon, as for a push link (not at the interval)
        if ($r['ok'] && !empty($p['counts']['pending'])) {
            $db->prepare('UPDATE fork_wanderer_maps SET nextRunAt = ? WHERE maskID = ?')->execute([wanderer_utc(time() + WANDERER_PUSH_GAP), $mask]);
        }
        return $r + ['fingerprint' => $p['fingerprint'], 'push' => $p['counts']];
    } catch (Throwable $e) {
        wanderer_log('mask ' . $mask . ': run both ways failed: ' . $e->getMessage());
        return wanderer_record_failure($db, $row, 0, 'Internal error while syncing (see the server log)');
    } finally {
        $db->prepare('SELECT RELEASE_LOCK(CONCAT(LEFT(DATABASE(), 40), ".", ?))')->execute([$lock]);
    }
}
