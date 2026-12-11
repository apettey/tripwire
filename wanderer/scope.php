<?php
// Fork-owned: a Wanderer link for one system (fork_wanderer_maps.scopeSystemID; #221). Pure (no database, no network;
// tests: wanderer/tests/wanderer_scope_test.php). 0 is the whole chain: then nothing here is used and the link works as
// it always did.
//
// A link with a scope syncs that one solar system, in its direction (import, push, both ways):
//   import  only that system's signatures, its "From Wanderer" note and its structures (wanderer_scope_model). A wormhole
//           signature comes in as a lone wormhole signature (kind whsig, keyed by its Wanderer signature id), also one on
//           a Wanderer connection: Tripwire's hole with that signature ID keeps its far side, a new one leads to
//           "Unknown". No other system, no connection, no hole between two systems.
//   push    only that system's signatures (wanderer_scope_push_desired), and the system itself even with no connection
//           (no solo systems, push_model.php, doesn't apply to it); the push locks the system (Wanderer's clean-up
//           removes unlocked systems with no connection after about 15 minutes): when it adds it, in the same run, and
//           one already on the map that Wanderer users haven't locked; it adds it again when it is gone, and unlocks it
//           when the link stops syncing it (wanderer_push_unlock_systems).
//           No other system, no connection, no system chain names (a system's chain name is that of the hole leading to
//           it, which isn't synced); a signature's temporary name goes as usual.
// A mapping of the link that is outside the scope (the link synced the whole chain before, or another system) is let go
// of ('forget'): never removed on either side, it stays as ordinary data (wanderer_scope_row_in, wanderer_scope_push_key_in);
// a system the push locked for the scope is unlocked first (its record 'locked' / 'added'), so Wanderer's clean-up takes
// it as usual.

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
 * The import's objects of one system, from wanderer_model()'s (built with $opts['scope'], so the system's signatures are
 * not left out as solo). $sigNames: [Wanderer signature id => its temporary name] (a hole side's own name: the model
 * may have read the side's name from the system it leads to). Holes become lone wormhole signatures of their side in the
 * system; 'dropped' ones (wanderer_model's pairing) that a hole doesn't carry do too. Nothing is 'solo' or 'dropped', and
 * 'connected' is empty (so the plan's solo rules don't apply).
 */
function wanderer_scope_model(array $model, $scope, array $sigNames = []) {
    $scope = (int) $scope;
    $in = function ($o) use ($scope) { return (int) ($o['systemID'] ?? 0) === $scope; };
    $out = $model;
    $out['holes'] = [];
    $out['whsigs'] = array_filter($model['whsigs'], $in);
    $out['sigs'] = array_filter($model['sigs'], $in);
    $out['notes'] = array_filter($model['notes'], $in);
    $out['structures'] = array_filter($model['structures'], $in);
    $out['dropped'] = $out['solo'] = $out['connected'] = [];
    foreach ($model['holes'] as $h) {
        foreach ([[0, 'a', 'A', 'initial'], [1, 'b', 'B', 'secondary']] as [$i, $end, $side, $mine]) {
            $key = $h['sigKeys'][$i] ?? null;
            if ((int) $h[$end] !== $scope || $key === null) continue;
            $st = $h['state'];
            // (which side the type is on, from this side: 'initial' this one, 'secondary' the far one, so a K162 here)
            $parent = $st['parent'] === null ? null : ($st['parent'] === $mine ? 'initial' : 'secondary');
            // ('far': the system the hole leads to, for adopting Tripwire's hole there whose side here has no ID yet)
            $out['whsigs'][(string) $key] = ['key' => (string) $key, 'systemID' => $scope, 'far' => (int) $h[$end === 'a' ? 'b' : 'a'], 'lifeTime' => $h['lifeTime'] ?? null, 'statusFrom' => $h['statusFrom'] ?? null,
                'state' => ['sig' => $st['sig' . $side], 'type' => $st['type'], 'parent' => $parent, 'dest' => WANDERER_UNKNOWN_GENERIC,
                    'life' => $st['life'], 'eol' => $st['eol'], 'lifeLength' => $st['lifeLength'], 'mass' => $st['mass'], 'timeStatus' => $st['timeStatus'],
                    'name' => $sigNames[(string) $key] ?? null]];
        }
    }
    foreach ($model['dropped'] as $key => $d) {
        if (!$in($d['obj']) || isset($out['whsigs'][(string) $key])) continue;
        $out['whsigs'][(string) $key] = $d['obj'];
    }
    // every wormhole signature of a link for one system is marked so in its record ('_scope', no field: wanderer_changed
    // skips it): back on the whole chain, one the whole chain leaves out (a connection's side, not known which side) is
    // let go of, not removed as the whole chain's duplicate (wanderer_plan)
    foreach ($out['whsigs'] as &$o) $o['state']['_scope'] = (int) $scope;
    unset($o);
    ksort($out['whsigs']);
    return $out;
}

/**
 * Whether an import mapping row (wanderer_mapping) is inside the scope: a signature or lone wormhole signature whose
 * Tripwire signature (the side in Wanderer's system) is in the system, the system's note, a structure in it. A hole
 * between two systems never is. $tw: wanderer_plan's.
 */
function wanderer_scope_row_in(array $row, array $tw, $scope) {
    $scope = (int) $scope;
    $ids = $row['ids'] ?? [];
    switch ($row['kind']) {
        case 'note': return (int) $row['key'] === $scope;
        case 'structure': return (int) ($tw['structures'][(int) ($ids[0] ?? 0)]['systemID'] ?? 0) === $scope;
        case 'sig': $id = (int) ($ids[0] ?? 0); break;
        case 'whsig': $id = (int) ($ids[1] ?? 0); break;
        default: return false;
    }
    return isset($tw['sigs'][$id]) && (int) $tw['sigs'][$id]['systemID'] === $scope;
}

/**
 * What the push sends for one system: its signatures only (wanderer_push_desired's), the system itself, no connection and
 * no chain names. A signature's linked_system_id only when the map has a wormhole connection between the two systems
 * already ($w: wanderer_push_index): Wanderer adds the system and the connection for a signature linked to one it
 * lacks, and the push adds neither.
 */
function wanderer_scope_push_desired(array $desired, $scope, array $w) {
    $scope = (int) $scope;
    $out = $desired;
    $out['conns'] = $out['names'] = $out['sigs'] = $out['tw'] = [];
    $out['systems'] = [$scope => true];
    foreach ($desired['sigs'] as $key => $s) {
        if ((int) $s['systemID'] !== $scope) continue;
        $linked = $s['state']['linked_system_id'] ?? null;
        // (Wanderer's signature linked so already: kept, not unlinked; a POST of it leaves the link out:
        // wanderer_scope_push_actions)
        if ($linked !== null && !isset($w['conns'][min($scope, (int) $linked) . ':' . max($scope, (int) $linked)])
            && (int) ($w['sigs'][$key]['have']['linked_system_id'] ?? 0) !== (int) $linked) $s['state']['linked_system_id'] = null;
        $out['sigs'][$key] = $s;
        if (isset($desired['tw']['sig:' . $key])) $out['tw']['sig:' . $key] = $desired['tw']['sig:' . $key];
    }
    $out['stats'] = ['holes' => 0, 'signatures' => count($out['sigs']), 'skipped' => (int) ($desired['stats']['skipped'] ?? 0), 'solo' => 0];
    return wanderer_push_keep_links($out, $w);
}

/**
 * A link for one system: a signature the push sends with POST (a create, or an adopt of one Wanderer has) whose link
 * leads along a connection the map hasn't got is marked 'nolink' (wanderer_push_apply leaves linked_system_id out of the
 * body; Wanderer keeps its own then): a POST with a link makes Wanderer add that connection. An adopt sends Wanderer's
 * own link back when Tripwire has none (wanderer_push_sig_body), so a link left on a signature after its connection was
 * removed in Wanderer would come back as a connection.
 */
function wanderer_scope_push_actions(array $actions, $scope, array $w) {
    foreach ($actions as $i => $a) {
        if ($a['kind'] !== 'sig' || !in_array($a['op'], ['create', 'adopt'], true)) continue;
        $linked = wanderer_push_sig_body($a['obj'], null, $a['have'] ?? [])['linked_system_id'] ?? null;
        if ($linked !== null && !isset($w['conns'][min((int) $scope, (int) $linked) . ':' . max((int) $scope, (int) $linked)])) $actions[$i]['nolink'] = true;
    }
    return $actions;
}

/** Whether a push mapping row (kind sys / conn / sig, its key) is inside the scope: the system, its signatures */
function wanderer_scope_push_key_in($kind, $key, $scope) {
    if ($kind === 'sys') return (int) $key === (int) $scope;
    if ($kind === 'sig') return (int) explode(':', (string) $key)[0] === (int) $scope;
    return false;
}
