<?php
// Fork-owned: a Wanderer link for the chain around one system (fork_wanderer_maps.scopeSystemID, the root; #221, #224).
// Pure (no database, no network; tests: wanderer/tests/wanderer_scope_test.php). 0 is the whole chain: then nothing here is
// used and the link works as it always did.
//
// A link with a root syncs the chain around it, in its direction (import, push, both ways): every system reached from the
// root through wormhole connections (any number of jumps, either way; a gate or jump bridge doesn't count, nor a Tripwire
// hole of type GATE), the connections between them, their signatures, notes and structures, as the whole chain does, and
// the chain names counted from the root. Nothing outside it.
//   import  the part of the Wanderer map connected to the root by Wanderer's wormhole connections (wanderer_scope_model).
//   push    the part of Tripwire's chain connected to the root by Tripwire's holes (wanderer_scope_tw_component,
//           wanderer_scope_push_desired), laid out around the root. The root itself is synced with no connection too
//           (no solo systems doesn't apply to it): the push adds it and locks it (Wanderer's clean-up removes unlocked
//           systems with no connection after about 15 minutes), when it adds it and one already on the map that
//           Wanderer users haven't locked; it adds it again when it is gone, and unlocks it when the link stops syncing
//           it (wanderer_push_unlock_systems).
// The chain changes: what leaves it (a connection cut, in Tripwire or in Wanderer, so the systems beyond it aren't
// connected to the root any more) is pruned (#226): removed, whoever added it, with the same holds as the whole chain's
// removals; the import as one gone from Wanderer ('pruned': wanderer_plan), the push with its systems, once nothing on
// the map connects them to anything else (wanderer_push_plan). Both ways on both sides. Never the root, the mask's home or
// a system Wanderer users locked (nor what is in it, nor what is connected to it): that is let go of; a dismissed
// record is kept; with no wormhole connection at all in Wanderer's answer, everything is kept. A save that changes the root (or
// goes from or to the whole chain) lets go of everything the link synced (wanderer_push_scope_left): never removed on
// either side (dismissed records are kept), the next run takes over again what is in the new chain.

/** Tripwire's solar systems: id => name (appData.systems, public/js/combine.js; read once) */
function wanderer_scope_systems() {
    static $names = null;
    if ($names === null) {
        $text = @file_get_contents(__DIR__ . '/../public/js/combine.js');
        $start = $text === false ? false : strpos($text, '{');
        $app = $start === false ? null : json_decode(substr($text, $start), true);
        $names = [];
        foreach (is_array($app['systems'] ?? null) ? $app['systems'] : [] as $id => $s) $names[(int) $id] = is_array($s) ? (string) ($s['name'] ?? $id) : (string) $id;
    }
    return $names;
}

/** Whether a solar system id is one of Tripwire's ($systems: id => name, replaces wanderer_scope_systems() in tests) */
function wanderer_scope_known($id, ?array $systems = null) {
    $systems = $systems ?? wanderer_scope_systems();
    return wanderer_scope(['scopeSystemID' => $id]) === (int) $id && isset($systems[(int) $id]);
}

/** A system's name for people (Mask Admin's audit), else its id */
function wanderer_scope_name($id, ?array $systems = null) {
    $systems = $systems ?? wanderer_scope_systems();
    return isset($systems[(int) $id]) ? $systems[(int) $id] : (string) (int) $id;
}

/** A link's scope: the solar system it syncs, or 0 (the whole chain) */
function wanderer_scope(?array $row) {
    $id = (int) ($row['scopeSystemID'] ?? 0);
    return $id >= 30000000 && $id < 32000000 ? $id : 0;   // (k-space, Pochven, wormholes; not Abyssal 32xxxxxx and up)
}

/**
 * The systems connected to $root through $edges ([[a, b], ...], either way, any number of jumps): [id => true], the root
 * too.
 */
function wanderer_scope_component(array $edges, $root) {
    $root = (int) $root;
    $next = [];
    foreach ($edges as [$a, $b]) { $next[(int) $a][(int) $b] = true; $next[(int) $b][(int) $a] = true; }
    $seen = [$root => true];
    $todo = [$root];
    while ($todo) {
        $id = array_pop($todo);
        foreach ($next[$id] ?? [] as $n => $_) if (!isset($seen[$n])) { $seen[$n] = true; $todo[] = $n; }
    }
    ksort($seen);
    return $seen;
}

/**
 * Tripwire's chain around $root: the systems connected to it by Tripwire's holes ($sigs, $holes: wanderer_push_tw_rows),
 * not a hole of type GATE (a gate a pilot drew), nor one with a side whose system isn't known, nor one between two
 * systems in $cut (["a:b" => true], lower id first: connections a Wanderer user deleted, wanderer_scope_cut).
 */
function wanderer_scope_tw_component(array $sigs, array $holes, $root, array $cut = []) {
    $edges = [];
    foreach ($holes as $h) {
        if (strtoupper(trim((string) ($h['type'] ?? ''))) === 'GATE') continue;
        $a = (int) ($sigs[(int) $h['initialID']]['systemID'] ?? 0);
        $b = (int) ($sigs[(int) $h['secondaryID']]['systemID'] ?? 0);
        if (isset($cut[min($a, $b) . ':' . max($a, $b)])) continue;
        if (wanderer_push_real_system($a) && wanderer_push_real_system($b) && $a !== $b) $edges[] = [$a, $b];
    }
    return wanderer_scope_component($edges, $root);
}

const WANDERER_SCOPE_CUT_AGE = 72000;   // 20 h: a hole older than this may be gone from Wanderer by its own clean-up

/**
 * The connections a Wanderer user deleted that Tripwire still has (the push's dismissed connection records of $mapping,
 * wanderer_push_mapping): a cut for the chain around one system's push (#226), so what is past it is pruned on the
 * Wanderer map, also when the link doesn't import (Tripwire keeps its hole then). Only one the map had ('seen': not a
 * write Wanderer refused, dismissed after its attempts), not one at end of life in Tripwire, nor one whose Tripwire hole
 * was WANDERER_SCOPE_CUT_AGE old or more when it went from the map ($sigs / $holes: wanderer_push_tw_rows; Wanderer's own clean-up removes such
 * connections, at end of life and after about a day, with no user's cut), not one whose Tripwire hole was made after it
 * went (a new hole between the same systems), and not one the map has again ($w:
 * wanderer_push_index; a Wanderer user drew it again): the chain goes on through it.
 */
function wanderer_scope_cut(array $mapping, array $w = [], array $sigs = [], array $holes = [], $now = null) {
    $now = $now ?? time();
    $born = [];   // "a:b" => when Tripwire's newest hole between those systems was made
    foreach ($holes as $h) {
        $sa = $sigs[(int) $h['initialID']] ?? [];
        $sb = $sigs[(int) $h['secondaryID']] ?? [];
        $a = (int) ($sa['systemID'] ?? 0);
        $b = (int) ($sb['systemID'] ?? 0);
        $t = max(!empty($sa['lifeTime']) ? (int) strtotime((string) $sa['lifeTime']) : 0, !empty($sb['lifeTime']) ? (int) strtotime((string) $sb['lifeTime']) : 0);   // (as wanderer_push_time_status reads lifeLeft)
        $k = min($a, $b) . ':' . max($a, $b);
        $born[$k] = max($born[$k] ?? 0, $t);
    }
    $out = [];
    foreach ($mapping as $m) {
        if ($m['kind'] !== 'conn' || empty($m['dismissed']) || empty($m['seen']) || isset($w['conns'][(string) $m['key']])) continue;
        // (not one Tripwire has at end of life: Wanderer removes those on its own, which is no user's cut)
        if (isset($m['state']['time_status']) && !wanderer_push_stable_band($m['state']['time_status'])) continue;
        // (its age when it went from the map, missingSince: a cut once honoured stays so as the hole ages)
        $gone = !empty($m['missingSince']) ? (int) $m['missingSince'] : $now;
        if (isset($born[(string) $m['key']]) && $born[(string) $m['key']] <= $gone - WANDERER_SCOPE_CUT_AGE) continue;
        // (nor one Tripwire's newest hole there is younger than: pilots scanned a new hole between them, no cut)
        if (isset($born[(string) $m['key']]) && $born[(string) $m['key']] > $gone) continue;
        $out[(string) $m['key']] = true;
    }
    return $out;
}

/**
 * The import's objects of the chain around $scope, from wanderer_model()'s whole-chain ones (built with $opts['scope'],
 * so the root's signatures are not left out as solo; its holes are Wanderer's wormhole connections). Adds 'outside'
 * (["kind:key" => true]: the objects of the map left out, not in the chain; wanderer_plan), 'component' (the chain's
 * system ids), 'scopeOnMap' (whether the root is on the map; $onMap: wanderer_model's systems on the map),
 * 'scopeUnsure' (the answer has no wormhole connection at all: what is outside is kept as it is) and what
 * wanderer_scope_pruned needs: 'outsideSys' (outside key => its systems; signatures in a system left with no connection
 * count too, structures never: they are let go of, not marked gone), 'pruneComp' (system off the chain => its part of
 * the map: the systems tied together by any connection, gates and jump bridges too, $model['links']) and 'pruneKeep'
 * (part => true: one with the mask's home, $maskHome, or a system Wanderer users locked, or tied to the chain by a
 * connection that isn't a wormhole: never pruned).
 */
function wanderer_scope_model(array $model, $scope, array $onMap, $maskHome = 0) {
    $scope = (int) $scope;
    $comp = isset($onMap[$scope]) ? wanderer_scope_component(array_map(function ($h) { return [(int) $h['a'], (int) $h['b']]; }, array_values($model['holes'])), $scope) : [];
    $out = $model;
    $out['outside'] = [];
    $kinds = ['holes' => 'hole', 'whsigs' => 'whsig', 'sigs' => 'sig', 'notes' => 'note', 'structures' => 'structure'];
    // (a system whose objects are never removed when it is off the chain: the mask's home, one Wanderer users locked)
    $guarded = function ($id) use ($onMap, $maskHome) { return ($maskHome && (int) $id === (int) $maskHome) || !empty($onMap[(int) $id]['locked']); };
    // the parts of the map off the chain: systems tied together by any connection (gates count)
    $adj = [];
    $toChain = [];
    foreach ($model['links'] ?? array_map(function ($h) { return [(int) $h['a'], (int) $h['b']]; }, array_values($model['holes'])) as [$a, $b]) {
        [$a, $b] = [(int) $a, (int) $b];
        if (isset($comp[$a]) && isset($comp[$b])) continue;
        if (isset($comp[$a]) || isset($comp[$b])) { $toChain[isset($comp[$a]) ? $b : $a] = true; continue; }
        $adj[$a][$b] = $adj[$b][$a] = true;
    }
    $out['pruneComp'] = [];
    $out['pruneKeep'] = [];
    foreach (array_unique(array_merge(array_map('intval', array_keys($onMap)), array_keys($adj))) as $id) {
        if (isset($comp[$id]) || isset($out['pruneComp'][$id])) continue;
        $todo = [$id];
        $out['pruneComp'][$id] = $id;
        while ($todo) {
            $x = array_pop($todo);
            if ($guarded($x) || isset($toChain[$x])) $out['pruneKeep'][$id] = true;
            foreach ($adj[$x] ?? [] as $y => $_) if (!isset($out['pruneComp'][$y])) { $out['pruneComp'][$y] = $id; $todo[] = $y; }
        }
    }
    $out['outsideSys'] = [];
    $mark = function ($mk, array $systems) use (&$out) {
        $out['outside'][$mk] = true;
        if (strpos($mk, 'structure:') === 0) return;   // (a structure that left the chain is still there: let go of)
        $out['outsideSys'][$mk] = array_map('intval', $systems);
    };
    foreach ($kinds as $list => $kind) {
        foreach ($model[$list] as $key => $o) {
            $in = $kind === 'hole' ? isset($comp[(int) $o['a']]) && isset($comp[(int) $o['b']]) : isset($comp[(int) ($o['systemID'] ?? 0)]);
            if ($in) continue;
            unset($out[$list][$key]);
            $mark($kind . ':' . $key, $kind === 'hole' ? [(int) $o['a'], (int) $o['b']] : [(int) ($o['systemID'] ?? 0)]);
        }
    }
    foreach ($model['dropped'] ?? [] as $key => $d) {
        if (isset($comp[(int) ($d['obj']['systemID'] ?? 0)])) continue;
        unset($out['dropped'][$key]);
        $mark('whsig:' . $key, [(int) ($d['obj']['systemID'] ?? 0)]);
    }
    // signatures in a system left with no connection (solo): pruned with it (on the whole chain only let go of)
    if ($comp) foreach ($model['soloSys'] ?? [] as $key => $id) {
        if (isset($comp[(int) $id])) continue;
        $mark('sig:' . $key, [(int) $id]);
        $mark('whsig:' . $key, [(int) $id]);
    }
    $out['component'] = array_keys($comp);
    $out['scopeOnMap'] = isset($onMap[$scope]);
    // (the systems on the map, and the mask's home: a system gone from the map is pruned too, wanderer_plan)
    $out['mapSystems'] = array_fill_keys(array_map('intval', array_keys($onMap)), true);
    $out['maskHome'] = (int) $maskHome;
    // an answer with no wormhole connection at all (Wanderer lists [] on its own errors): the chain can't be told, so
    // what is outside it is kept as it is (wanderer_plan), as the whole chain ignores its solo rule then
    $out['scopeUnsure'] = !$model['holes'];
    return $out;
}

/**
 * The outside keys ($model from wanderer_scope_model) of what a cut took off the chain around one system: removed by
 * wanderer_plan whatever its origin (#226). Only in a part of the map ('pruneComp') that isn't kept ('pruneKeep': the
 * mask's home, a system Wanderer users locked, a tie to the chain other than a wormhole) and whose every system the
 * link synced: one of $mapping's (wanderer_mapping) objects is there. A system the import never synced (a Wanderer
 * user's chain the cut part now joins) is another part of the map, so what is connected to it stays.
 */
function wanderer_scope_pruned(array $model, array $mapping, array $tw = []) {
    $prunable = wanderer_scope_pruned_systems($model, $mapping, $tw);
    $out = [];
    foreach ($model['outsideSys'] ?? [] as $mk => $systems) {
        $ok = (bool) $systems;
        foreach ($systems as $id) if (!isset($prunable[$id])) $ok = false;
        if ($ok) $out[$mk] = true;
    }
    return $out;
}

/**
 * The systems of the parts wanderer_scope_pruned prunes ([system id => true]). A system counts as synced when one of
 * $mapping's objects is there on the map, or its Tripwire side is ($tw: wanderer_tw_state's 'sigs'; a sig row's
 * signature is ids[0], a whsig row's ids[1], a hole row's sides ids[1] and ids[2]): so a system whose signatures the push
 * just took off the map as solo, both ways, is still known as the link's.
 */
function wanderer_scope_pruned_systems(array $model, array $mapping, array $tw = []) {
    $synced = [];
    foreach ($mapping as $mk => $row) {
        foreach ($model['outsideSys'][$mk] ?? [] as $id) $synced[$id] = true;
        $ids = $row['ids'] ?? [];
        $own = ($row['kind'] ?? '') === 'sig' ? [$ids[0] ?? 0] : (($row['kind'] ?? '') === 'whsig' ? [$ids[1] ?? 0] : (($row['kind'] ?? '') === 'hole' ? [$ids[1] ?? 0, $ids[2] ?? 0] : []));
        foreach ($own as $sid) if (isset($tw['sigs'][(int) $sid]['systemID'])) $synced[(int) $tw['sigs'][(int) $sid]['systemID']] = true;
    }
    $parts = [];
    foreach ($model['pruneComp'] ?? [] as $id => $c) {
        if (!isset($parts[$c])) $parts[$c] = !isset($model['pruneKeep'][$c]);
        if (!isset($synced[$id])) $parts[$c] = false;
    }
    $out = [];
    foreach ($model['pruneComp'] ?? [] as $id => $c) if (!empty($parts[$c])) $out[(int) $id] = true;
    return $out;
}

/**
 * What the push sends for the chain around $scope ($comp: wanderer_scope_tw_component's): the connections between its
 * systems, its systems' signatures and chain names (wanderer_push_desired's), the root itself. A signature's
 * linked_system_id leading out of the chain (a gate a pilot drew) only when the map has a wormhole connection between the
 * two systems already or Wanderer's signature is linked so ($w: wanderer_push_index): Wanderer adds the system and the
 * connection for a signature linked to one it lacks.
 */
function wanderer_scope_push_desired(array $desired, array $comp, $scope, array $w) {
    $scope = (int) $scope;
    $out = $desired;
    $out['conns'] = $out['names'] = $out['sigs'] = $out['tw'] = [];
    $out['systems'] = [$scope => true];
    foreach ($desired['conns'] as $key => $c) {
        if (!isset($comp[(int) $c['source']]) || !isset($comp[(int) $c['target']])) continue;
        $out['conns'][$key] = $c;
        if (isset($desired['names'][$key])) $out['names'][$key] = $desired['names'][$key];
        if (isset($desired['tw']['conn:' . $key])) $out['tw']['conn:' . $key] = $desired['tw']['conn:' . $key];
        $out['systems'][(int) $c['source']] = $out['systems'][(int) $c['target']] = true;
    }
    foreach ($desired['sigs'] as $key => $s) {
        $sys = (int) $s['systemID'];
        if (!isset($comp[$sys])) continue;
        $linked = $s['state']['linked_system_id'] ?? null;
        if ($linked !== null && !isset($comp[(int) $linked]) && !isset($w['conns'][min($sys, (int) $linked) . ':' . max($sys, (int) $linked)])
            && (int) ($w['sigs'][$key]['have']['linked_system_id'] ?? 0) !== (int) $linked) $s['state']['linked_system_id'] = null;
        $out['sigs'][$key] = $s;
        if (isset($desired['tw']['sig:' . $key])) $out['tw']['sig:' . $key] = $desired['tw']['sig:' . $key];
        $out['systems'][$sys] = true;
    }
    ksort($out['systems']);
    $out['stats'] = ['holes' => count($out['conns']), 'signatures' => count($out['sigs']), 'skipped' => (int) ($desired['stats']['skipped'] ?? 0)];
    return $out;
}

/** The push's "kind:key" of $full (wanderer_push_desired's) that $scoped (wanderer_scope_push_desired's) leaves out */
function wanderer_scope_push_outside(array $full, array $scoped) {
    $out = [];
    foreach (['conns' => 'conn', 'sigs' => 'sig'] as $list => $kind) {
        foreach ($full[$list] as $key => $_) if (!isset($scoped[$list][$key])) $out[$kind . ':' . $key] = true;
    }
    return $out;
}

/**
 * The chain around one system: a signature the push sends with POST (a create, or an adopt of one Wanderer has) whose
 * link leads out of the chain ($comp) along a connection the map hasn't got is marked 'nolink' (wanderer_push_apply
 * leaves linked_system_id out of the body; Wanderer keeps its own then): a POST with a link makes Wanderer add that
 * connection. An adopt sends Wanderer's own link back when Tripwire has none (wanderer_push_sig_body), so a link left on
 * a signature after its connection was removed in Wanderer would come back as a connection.
 */
function wanderer_scope_push_actions(array $actions, array $comp, array $w) {
    foreach ($actions as $i => $a) {
        if ($a['kind'] !== 'sig' || !in_array($a['op'], ['create', 'adopt'], true)) continue;
        $linked = wanderer_push_sig_body($a['obj'], null, $a['have'] ?? [])['linked_system_id'] ?? null;
        $sys = (int) $a['obj']['systemID'];
        if ($linked !== null && !isset($comp[(int) $linked]) && !isset($w['conns'][min($sys, (int) $linked) . ':' . max($sys, (int) $linked)])) $actions[$i]['nolink'] = true;
    }
    return $actions;
}
