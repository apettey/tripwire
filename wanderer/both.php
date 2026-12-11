<?php
// Fork-owned: Wanderer sync both ways (direction 'both', see wanderer/wanderer.inc.php): one run is the push (Tripwire ->
// Wanderer, push.php) and then the import (Wanderer -> Tripwire, sync.php), under the mask's lock, so a change on either
// side reaches the other in the same run. Mappings and status are the link's (a mask may link several maps).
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
 * sees them missing (a hole whose connection Wanderer removed, around a switch from an import link): a Wanderer user
 * removed them, and the import removes them from Tripwire in its own time. A pilot's change in Tripwire (another
 * signature ID, a side scanned) is another form: written as usual. $desired: wanderer_push_desired(); $sigs: its
 * Tripwire signature rows; $w: wanderer_push_index(). Returns ["kind:key" => true].
 */
function wanderer_both_gone(PDO $db, $linkID, array $desired, array $sigs, array $w) {
    $code = function ($id) use ($sigs) { return isset($sigs[$id]) ? wanderer_sig_id($sigs[$id]['signatureID']) : null; };
    $listed = [];
    foreach (['conns', 'sigs'] as $list) foreach ($w[$list] as $there) $listed[(string) ($there['id'] ?? '')] = true;
    $sigForm = $holeForm = [];   // Tripwire id => true, when in the import's form and to be held back
    foreach (wanderer_mapping($db, $linkID) as $m) {
        if ($m['dismissed'] || !$m['ids'] || $m['missing'] <= 0 || isset($listed[(string) $m['key']])) continue;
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
 * Both ways, the first run of a link whose import half was kept (switched from an import link), before the import
 * applies: the push takes over the import's view of the map, as the import last recorded it (not as Wanderer has it now:
 * what changed in Wanderer since comes in through this run's import, which runs first). A row, seen, under the key the
 * recorded form has on the map: a signature (its system from Tripwire), a hole's connection (listed in $snap) and its two
 * sides. A key Tripwire's chain has too is linked as the push's 'link' would; a key it no longer has (a pilot gave the
 * signature another ID or moved a far side while the link was import-only) is the old form, which the push removes as
 * the new one goes out; a key Wanderer no longer lists (removed there) is missed and left alone, as on any both-ways
 * link. $mapping: the import's (wanderer_mapping) before this run.
 */
function wanderer_both_seed(PDO $db, array $row, array $snap, array $mapping) {
    $link = (int) $row['linkID'];
    $w = wanderer_push_index($snap['systems'], $snap['signatures']);
    if (!$w['systems']) return false;
    [$sigs, $holes] = wanderer_push_tw_rows($db, (string) $row['maskID']);
    $desired = wanderer_push_desired($sigs, $holes, wanderer_push_hole_types(), time());
    $conns = [];
    foreach ($w['conns'] as $key => $c) $conns[(string) $c['id']] = [$key, (int) $c['source'], (int) $c['target']];
    $save = function ($kind, $key, $wid) use ($db, $link, $desired, $w) {
        $list = $kind === 'conn' ? 'conns' : 'sigs';
        $state = $desired[$list][$key]['state'] ?? [];
        // which system a hole's signature leads to as Wanderer has it: a far side a pilot moved goes out (Wanderer removes
        // a signature's back-linked partner with it: the near side, still linked to the old far side, would go too)
        if ($kind === 'sig' && $state && isset($w['sigs'][$key])) {
            $state['linked_system_id'] = $w['sigs'][$key]['have']['linked_system_id'] ?? null;
            // (and a chain name it lacks goes out: wanderer_push_link_state)
            $state = wanderer_push_link_state($state, $w['sigs'][$key]['have']);
        }
        wanderer_push_save($db, $link, $kind, $key, ['origin' => 'adopted', 'seen' => 1, 'wandererID' => (string) $wid, 'state' => $state]);
    };
    $sigSys = [];   // Wanderer signature id => its system (for one Tripwire no longer has)
    foreach ($w['sigs'] as $key => $there) $sigSys[(string) ($there['id'] ?? '')] = (int) explode(':', $key)[0];
    // (also what a pilot deleted while the link was import-only, dismissed by the import: the push removes it, as for any
    // delete of a pilot's: wanderer_both_protect tells it from Tripwire's clean-up)
    foreach ($mapping as $m) {
        if (!$m['ids']) continue;
        $st = $m['state'] ?? [];
        if ($m['kind'] === 'sig' || $m['kind'] === 'whsig') {
            $sig = $sigs[(int) ($m['ids'][$m['kind'] === 'sig' ? 0 : 1] ?? 0)] ?? null;
            $sys = $sig ? (int) $sig['systemID'] : ($sigSys[(string) $m['key']] ?? 0);
            $code = wanderer_sig_id($st['sig'] ?? '');
            if ($code !== null && wanderer_push_real_system($sys)) $save('sig', $sys . ':' . $code, $m['key']);
        } elseif ($m['kind'] === 'hole' && isset($conns[(string) $m['key']])) {
            [$key, $a, $b] = $conns[(string) $m['key']];
            $save('conn', $key, $m['key']);
            foreach ([[$a, 'sigA'], [$b, 'sigB']] as [$sys, $f]) {
                $code = wanderer_sig_id($st[$f] ?? '');
                if ($code !== null) $save('sig', $sys . ':' . $code, '');
            }
        }
    }
    return true;
}

/**
 * Both ways, after the import, with its snapshot (read after the push wrote). What the push wrote and the snapshot lists
 * is on the map: marked seen with its Wanderer id. What the import just brought into Tripwire (or linked) and the push has
 * no row for: linked for the push too, as the push's 'link' would. Else a Wanderer user deleting either before the next
 * push looked like a write that never landed or a new object of Tripwire's, and the push wrote it back (and the import
 * kept it).
 */
function wanderer_both_seen(PDO $db, array $row, array $snap) {
    $link = (int) $row['linkID'];
    $w = wanderer_push_index($snap['systems'], $snap['signatures']);
    if (!$w['systems']) return;
    $mapping = wanderer_push_mapping($db, $link);
    [$sigs, $holes] = wanderer_push_tw_rows($db, (string) $row['maskID']);
    $desired = wanderer_push_desired($sigs, $holes, wanderer_push_hole_types(), time());
    // (not a signature in a system with no connection: the push doesn't keep those, wanderer_push_drop_solo; a link for
    // the chain around one system: only that chain's, wanderer/scope.php)
    $scope = wanderer_scope($row);
    $desired = wanderer_push_keep_links($desired, $w);
    if ($scope) $desired = wanderer_scope_push_desired($desired, wanderer_scope_tw_component($sigs, $holes, $scope, wanderer_scope_cut($mapping, $w, $sigs, $holes)), $scope, $w);
    $desired = wanderer_push_drop_solo($desired, $mapping, $w, $scope ? ['scope' => $scope] : [])[0];
    foreach (['conns' => 'conn', 'sigs' => 'sig'] as $list => $kind) {
        foreach ($desired[$list] as $key => $obj) {
            if (isset($mapping[$kind . ':' . $key]) || !isset($w[$list][$key])) continue;
            wanderer_push_save($db, $link, $kind, $key, ['origin' => 'adopted', 'seen' => 1, 'state' => wanderer_push_link_state($obj['state'], $w[$list][$key]['have'] ?? []),
                'wandererID' => (string) ($w[$list][$key]['id'] ?? '')]);
        }
    }
    foreach ($mapping as $r) {
        if ($r['seen'] || $r['dismissed']) continue;
        if ($r['kind'] === 'sys') {
            if (isset($w['systems'][(int) $r['key']])) wanderer_push_save($db, $link, 'sys', $r['key'], ['seen' => 1, 'missing' => 0, 'missingSince' => null, 'attempts' => 0]);
            continue;
        }
        $there = $w[$r['kind'] === 'conn' ? 'conns' : 'sigs'][$r['key']] ?? null;
        if (!$there) continue;
        wanderer_push_save($db, $link, $r['kind'], $r['key'], ['seen' => 1, 'missing' => 0, 'missingSince' => null, 'attempts' => 0,
            'wandererID' => (string) ($there['id'] ?? '') !== '' ? (string) $there['id'] : $r['wid']]);
    }
}

/** Wanderer ids of what the push created (Tripwire's own: its life is Tripwire's, not kept alive by Wanderer listing it) */
function wanderer_both_sent(PDO $db, $linkID) {
    $stmt = $db->prepare("SELECT wandererID FROM fork_wanderer_pushed WHERE linkID = ? AND origin = 'created' AND wandererID <> ''");
    $stmt->execute([(int) $linkID]);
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
        if ($m['kind'] === 'sys' || $m['dismissed']) continue;
        $list = $m['kind'] === 'conn' ? 'conns' : 'sigs';
        if (isset($desired[$list][$m['key']])) continue;
        $there = $w[$list][$m['key']] ?? null;
        if (!$there) continue;
        // a hole's signature whose connection Wanderer no longer has (a Wanderer user removed it, or the answer lacks it;
        // also one the push sent): the import drops the hole, which isn't a pilot's delete: left on the map (removing it
        // would make Wanderer remove its back-linked partner, the other side, too). A pilot's delete of the hole goes out
        // in the run the connection is still listed
        $linked = (int) ($there['have']['linked_system_id'] ?? 0);
        // (only to a system on the map, as the import skips it: one to a system off the map is a lone wormhole signature)
        if ($m['kind'] === 'sig' && $linked > 0 && isset($w['systems'][$linked])) {
            $sys = (int) explode(':', $m['key'])[0];
            $pair = min($sys, $linked) . ':' . max($sys, $linked);
            if (!isset($w['conns'][$pair]) && !isset($w['others'][$pair])) { $out[$mk] = true; continue; }
        }
        if ($m['origin'] === 'created') continue;
        if ($imported === null) {
            $imported = wanderer_mapping($db, (int) $row['linkID']);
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
 * One run both ways for a link (row of fork_wanderer_maps). Returns as wanderer_sync_mask, plus 'fingerprint' (the
 * mask's chain as the push read it, for the worker) and 'push' (the push half's counts).
 */
function wanderer_both_mask(PDO $db, array $row, $reason = 'interval') {
    $mask = (string) $row['maskID'];
    $link = (int) $row['linkID'];
    $lock = 'wanderer.' . $mask;
    $got = $db->prepare('SELECT GET_LOCK(CONCAT(LEFT(DATABASE(), 40), ".", ?), 0)');
    $got->execute([$lock]);
    if ((int) $got->fetchColumn() !== 1) return ['ok' => false, 'error' => 'already running', 'busy' => true];
    try {
        $fresh = wanderer_link_row($db, $link, $mask);
        if (!$fresh || !(int) $fresh['enabled'] || $fresh['baseUrl'] !== $row['baseUrl'] || $fresh['mapSlug'] !== $row['mapSlug'] || wanderer_direction($fresh) !== 'both') {
            return ['ok' => false, 'error' => 'the link changed', 'busy' => true];
        }
        // "Sync now" is done once a run really starts (also when it fails or throws: it then waits for its backoff)
        if ($fresh['requestedAt'] !== null) {
            $db->prepare('UPDATE fork_wanderer_maps SET requestedAt = NULL WHERE linkID = ?')->execute([$link]);
            $fresh['requestedAt'] = null;
        }
        // switched from an import link: the import runs first (taking over its view of the map for the push, then bringing
        // in what changed in Wanderer since), so the push starts from what both have now (wanderer_both_seed)
        // (holes and signatures only: an import link that brought in notes or structures alone has nothing to take over)
        $imported = array_filter(wanderer_mapping($db, $link), function ($m) { return in_array($m['kind'], ['hole', 'whsig', 'sig'], true); });
        if (!wanderer_push_mapping($db, $link) && $imported) {
            $none = ['created' => 0, 'adopted' => 0, 'updated' => 0, 'removed' => 0, 'dismissed' => 0, 'errors' => 0, 'pending' => 0, 'byKind' => []];
            $r = wanderer_sync_mask($db, $fresh, $reason, ['first' => true, 'counts' => $none, 'problem' => '', 'unsent' => []]);
            // not done (the answer had no systems, or the import failed): no push yet, the next run starts over the same way
            if (!$r['ok'] || empty($r['seeded'])) {
                $db->prepare('DELETE FROM fork_wanderer_pushed WHERE linkID = ?')->execute([$link]);
                return $r;
            }
            $fresh = wanderer_link_row($db, $link, $mask);
        }
        $half = 'send';   // (what the catch below calls a failure: the import's own catch records its failures)
        $p = wanderer_push_run($db, $fresh, ['both' => true]);
        // Wanderer answered a write with an error (it may do so for one object every time): the import still runs,
        // so Wanderer's changes still come in and what came from it is kept alive; the push error is the status problem
        // (also 429, Wanderer slowing the writes down, and 403, a token that may read but not write)
        if (!$p['ok'] && !empty($p['writeFailed']) && ((int) $p['status'] >= 500 || in_array((int) $p['status'], [403, 429], true))) {
            $p = ['ok' => true, 'counts' => $p['counts'], 'fingerprint' => $p['fingerprint'], 'problem' => $p['error'], 'held' => false, 'unsent' => $p['unsent'] ?? [], 'soloRemoved' => $p['soloRemoved'] ?? [], 'historyText' => $p['error']];
        }
        if (!$p['ok']) {
            return wanderer_record_failure($db, $fresh, $p['status'], 'Sending to Wanderer: ' . $p['error'], 'send') + ['fingerprint' => $p['fingerprint']];
        }
        // the import (the lock is the same one, taken again: MySQL named locks count per connection)
        $half = 'import';
        $r = wanderer_sync_mask($db, $fresh, $reason, $p);
        // more to send than one run writes: the next run soon, as for a push link (not at the interval)
        if ($r['ok'] && !empty($p['counts']['pending'])) {
            $db->prepare('UPDATE fork_wanderer_maps SET nextRunAt = ? WHERE linkID = ?')->execute([wanderer_utc(time() + WANDERER_PUSH_GAP), $link]);
        }
        return $r + ['fingerprint' => $p['fingerprint'], 'push' => $p['counts']];
    } catch (Throwable $e) {
        wanderer_log(wanderer_link_label($row) . ': run both ways failed: ' . $e->getMessage());
        return wanderer_record_failure($db, $row, 0, 'Internal error while syncing (see the server log)', $half ?? 'import');
    } finally {
        $db->prepare('SELECT RELEASE_LOCK(CONCAT(LEFT(DATABASE(), 40), ".", ?))')->execute([$lock]);
    }
}
