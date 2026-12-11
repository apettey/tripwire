<?php
// Fork-owned: a Wanderer link for one system (wanderer/scope.php, #221): the import's model and plan, and the push's
// desired objects, plan and layout, with a scope; and that what the link synced outside the scope is let go of, never
// removed. No database, no network.
//   docker compose -f docker-compose.dev.yml exec -T app php wanderer/tests/wanderer_scope_test.php
if (php_sapi_name() !== 'cli') { http_response_code(404); exit(); }

require_once(__DIR__ . '/../wanderer.inc.php');
require_once(__DIR__ . '/../push_model.php');
require_once(__DIR__ . '/../push_layout.php');

$failures = 0;
$count = 0;
function check($name, $actual, $expected) {
    global $failures, $count;
    $count++;
    if ($actual !== $expected) {
        $failures++;
        fwrite(STDERR, "FAIL $name\n  expected: " . var_export($expected, true) . "\n  actual:   " . var_export($actual, true) . "\n");
    }
}
function ops(array $actions) { return array_map(function ($a) { return $a['op'] . ' ' . $a['kind'] . ' ' . $a['key']; }, $actions); }

const HOLE = 31000100;   // the one system
const J2 = 31000200;
const J3 = 31000300;
const LONE = 31000400;   // a system on the map with no connection
$iso = gmdate('Y-m-d\TH:i:s', time() - 3600) . '.000000Z';

// ---- helpers ----
check('scope of a link', [wanderer_scope(['scopeSystemID' => HOLE]), wanderer_scope(['scopeSystemID' => 0]), wanderer_scope(null), wanderer_scope(['scopeSystemID' => 5])], [HOLE, 0, 0, 0]);
check('scope: not an Abyssal system (Wanderer can\'t map it)', [wanderer_scope(['scopeSystemID' => 32000001]), wanderer_scope(['scopeSystemID' => 31999999])], [0, 31999999]);
check('scope: a string id (as MySQL returns it)', wanderer_scope(['scopeSystemID' => (string) HOLE]), HOLE);
check('push key in scope', [wanderer_scope_push_key_in('sys', (string) HOLE, HOLE), wanderer_scope_push_key_in('sys', (string) J2, HOLE),
    wanderer_scope_push_key_in('sig', HOLE . ':abc123', HOLE), wanderer_scope_push_key_in('sig', J2 . ':abc123', HOLE), wanderer_scope_push_key_in('conn', HOLE . ':' . J2, HOLE)],
    [true, false, true, false, false]);

// ---- Import: the model of one system ----
function sys($id, array $extra = []) { return ['solar_system_id' => $id, 'original_name' => 'J' . $id] + $extra; }
function wsig($id, $sys, $eve, $group, array $extra = []) {
    global $iso;
    return ['id' => $id, 'solar_system_id' => $sys, 'eve_id' => $eve, 'kind' => 'Cosmic Signature', 'group' => $group, 'name' => '', 'inserted_at' => $iso, 'updated_at' => $iso] + $extra;
}
$systems = ['data' => ['systems' => [sys(HOLE, ['temporary_name' => 'HQ', 'description' => 'our home']), sys(J2, ['temporary_name' => 'A']), sys(J3), sys(LONE, ['tag' => 'X'])],
    'connections' => [
        ['id' => 'c-1', 'solar_system_source' => HOLE, 'solar_system_target' => J2, 'type' => 0, 'time_status' => 0, 'mass_status' => 1, 'inserted_at' => $iso, 'updated_at' => $iso],
        ['id' => 'c-2', 'solar_system_source' => J3, 'solar_system_target' => HOLE, 'type' => 0, 'time_status' => 1, 'inserted_at' => $iso, 'updated_at' => $iso],
        ['id' => 'c-3', 'solar_system_source' => J2, 'solar_system_target' => J3, 'type' => 0, 'inserted_at' => $iso, 'updated_at' => $iso],
    ]]];
$signatures = ['data' => [
    wsig('s-a', HOLE, 'ABC-123', 'Wormhole', ['type' => 'N062', 'linked_system_id' => J2, 'temporary_name' => 'A']),   // HOLE -> J2, N062 here
    wsig('s-b', J2, 'XYZ-789', 'Wormhole', ['type' => 'K162', 'linked_system_id' => HOLE]),
    wsig('s-c', HOLE, 'KKK-162', 'Wormhole', ['type' => 'K162', 'linked_system_id' => J3]),                                // J3 -> HOLE, K162 here
    wsig('s-d', J3, 'DEF-456', 'Wormhole', ['type' => 'H296', 'linked_system_id' => HOLE]),
    wsig('s-e', HOLE, 'DAT-001', 'Data Site', ['name' => 'Unsecured Perimeter Amplifier']),
    wsig('s-f', HOLE, 'LON-001', 'Wormhole', ['custom_info' => '{"destType":"c3"}']),                                   // a lone wormhole signature
    wsig('s-g', J2, 'REL-001', 'Relic Site'),
    wsig('s-h', LONE, 'GAS-001', 'Gas Site'),
]];
$structures = ['data' => [['id' => 'st-1', 'solar_system_id' => HOLE, 'name' => 'Our Astrahus', 'structure_type_id' => '35832', 'status' => 'Powered'],
    ['id' => 'st-2', 'solar_system_id' => J2, 'name' => 'Theirs', 'structure_type_id' => '35832', 'status' => 'Powered']]];

$whole = wanderer_model($systems, $signatures, $structures, 'Map', ['home' => HOLE]);
check('whole chain: holes and everything else, as before', [array_keys($whole['holes']), array_keys($whole['sigs']), array_keys($whole['notes'])],
    [['c-1', 'c-2', 'c-3'], ['s-e', 's-g'], [HOLE, LONE]]);   // (J2's only note line, its temporary name, is carried by the hole)
check('whole chain: a signature in a system with no connection is solo', array_keys($whole['solo']), ['s-h']);

$m = wanderer_model($systems, $signatures, $structures, 'Map', ['home' => HOLE, 'scope' => HOLE]);
check('one system: no holes', $m['holes'], []);
check('one system: its sites only', array_keys($m['sigs']), ['s-e']);
check('one system: its wormhole signatures, each a lone one under its Wanderer id (hole sides too)', array_keys($m['whsigs']), ['s-a', 's-c', 's-f']);
check('one system: the side that has the type: that type, this side', array_intersect_key($m['whsigs']['s-a']['state'], array_flip(['sig', 'type', 'parent', 'dest', 'mass', 'life', 'name'])),
    ['sig' => 'abc123', 'type' => 'N062', 'parent' => 'initial', 'dest' => WANDERER_UNKNOWN_GENERIC, 'life' => 'stable', 'mass' => 'destab', 'name' => 'A']);
check('one system: a K162 side: the far side has the type', array_intersect_key($m['whsigs']['s-c']['state'], array_flip(['sig', 'type', 'parent', 'life', 'eol'])),
    ['sig' => 'kkk162', 'type' => 'H296', 'parent' => 'secondary', 'life' => 'critical', 'eol' => '1h']);
check('one system: a hole side has the same state keys as a lone wormhole signature', array_keys($m['whsigs']['s-a']['state']), array_keys($m['whsigs']['s-f']['state']));
check('one system: a lone wormhole signature as before (marked as the one system\'s)', $m['whsigs']['s-f'], array_replace_recursive($whole['whsigs']['s-f'], ['state' => ['_scope' => HOLE]]));
check('one system: its note only, with its temporary name (no hole carries it in)', [array_keys($m['notes']), strpos($m['notes'][(string) HOLE]['state']['html'], 'Temporary name: HQ') !== false],
    [[HOLE], true]);
$lockedSys = $systems; foreach ($lockedSys['data']['systems'] as &$ls) if ($ls['solar_system_id'] === HOLE) $ls['locked'] = true; unset($ls);
check('one system both ways: the push\'s lock isn\'t told back in the note', strpos(wanderer_model($lockedSys, $signatures, $structures, 'Map', ['scope' => HOLE, 'pushLocks' => true])['notes'][(string) HOLE]['state']['html'] ?? '', 'Locked on') === false, true);
check('one system import only: a lock (Wanderer users\') is told', strpos(wanderer_model($lockedSys, $signatures, $structures, 'Map', ['scope' => HOLE])['notes'][(string) HOLE]['state']['html'] ?? '', 'Locked on') !== false, true);
check('one system: its structures only', array_keys($m['structures']), ['st-1']);
check('one system: nothing solo, dropped or connected (the plan\'s solo rules don\'t apply)', [$m['solo'], $m['dropped'], $m['connected']], [[], [], []]);
check('one system: the map\'s counts stay the map\'s', $m['stats']['connections'], 3);

// the one system has no connection on the map while others do: its signatures still come in (not solo)
$m2 = wanderer_model($systems, $signatures, $structures, 'Map', ['scope' => LONE]);
check('one system with no connection: its signatures come in', [array_keys($m2['sigs']), array_keys($m2['notes'])], [['s-h'], [LONE]]);
// a K162 seen from the far side
$m3 = wanderer_model($systems, $signatures, null, 'Map', ['scope' => J2]);
check('one system J2: the K162 of HOLE\'s N062', [$m3['whsigs']['s-b']['state']['type'], $m3['whsigs']['s-b']['state']['parent']], ['N062', 'secondary']);
check('one system J2: a connection side with no signature (to J3) brings nothing', array_keys($m3['whsigs']), ['s-b']);
// a signature linked to a system on the map with no connection there (Wanderer lost it): a lone one all the same
$sigs4 = $signatures;
$sigs4['data'][] = wsig('s-i', HOLE, 'LNK-001', 'Wormhole', ['linked_system_id' => LONE]);
check('one system: a signature linked to a system with no connection comes in', isset(wanderer_model($systems, $sigs4, null, 'Map', ['scope' => HOLE])['whsigs']['s-i']), true);
check('whole chain: it is left out as before', isset(wanderer_model($systems, $sigs4, null, 'Map')['whsigs']['s-i']), false);
// a side paired from an unlinked signature (wanderer_model's pairing) and an ambiguous one
$sysP = ['data' => ['systems' => [sys(HOLE), sys(J2), sys(J3)], 'connections' => [
    ['id' => 'c-1', 'solar_system_source' => HOLE, 'solar_system_target' => J2, 'type' => 0, 'inserted_at' => $iso],
    ['id' => 'c-2', 'solar_system_source' => J3, 'solar_system_target' => J2, 'type' => 0, 'inserted_at' => $iso]]]];
$sigP = ['data' => [wsig('p-1', HOLE, 'PPP-001', 'Wormhole', ['temporary_name' => 'B']), wsig('p-2', J2, 'QQQ-001', 'Wormhole'), wsig('p-3', J2, 'QQQ-002', 'Wormhole')]];
$mp = wanderer_model($sysP, $sigP, null, 'Map', ['scope' => HOLE]);
check('one system: a paired side comes in once, as a lone wormhole signature', [array_keys($mp['whsigs']), $mp['whsigs']['p-1']['state']['sig'], $mp['whsigs']['p-1']['state']['name']], [['p-1'], 'ppp001', 'B']);
$mp2 = wanderer_model($sysP, $sigP, null, 'Map', ['scope' => J2]);
check('one system: ambiguous ones (not known which side) come in as lone wormhole signatures', array_keys($mp2['whsigs']), ['p-2', 'p-3']);

// ---- Import: the plan of one system ----
$tw = ['userDeleted' => null, 'notes' => [], 'structures' => [7 => ['id' => 7, 'systemID' => J2, 'typeID' => 35832, 'name' => 'Theirs', 'gone' => false]],
    'sigs' => [
        1 => ['id' => 1, 'signatureID' => 'abc123', 'systemID' => HOLE, 'type' => 'wormhole', 'name' => 'A'],
        2 => ['id' => 2, 'signatureID' => 'xyz789', 'systemID' => J2, 'type' => 'wormhole', 'name' => null],
        3 => ['id' => 3, 'signatureID' => 'rel001', 'systemID' => J2, 'type' => 'relic', 'name' => null],
        4 => ['id' => 4, 'signatureID' => 'old001', 'systemID' => HOLE, 'type' => 'data', 'name' => null],
        5 => ['id' => 5, 'signatureID' => 'dat001', 'systemID' => HOLE, 'type' => 'data', 'name' => null],
    ],
    'holes' => [10 => ['id' => 10, 'initialID' => 1, 'secondaryID' => 2, 'type' => 'N062', 'parent' => 'initial', 'life' => 'stable', 'mass' => 'destab']]];
function maprow($kind, $key, array $ids, $origin = 'created', array $state = [], $missing = 0) {
    return ['kind' => $kind, 'key' => $key, 'ids' => $ids, 'origin' => $origin, 'quiet' => false, 'dismissed' => false, 'missing' => $missing, 'missingSince' => null, 'expiresAt' => null, 'state' => $state];
}
// what a whole-chain import left (the hole HOLE-J2, a relic in J2, a structure in J2, J2's note, a site in HOLE Wanderer
// no longer has, the HOLE site Wanderer still has)
$mapping = [
    'hole:c-1' => maprow('hole', 'c-1', [10, 1, 2]),
    'sig:s-g' => maprow('sig', 's-g', [3]),
    'structure:st-2' => maprow('structure', 'st-2', [7]),
    'note:' . J2 => maprow('note', (string) J2, [99]),
    'sig:s-old' => maprow('sig', 's-old', [4], 'created', ['sig' => 'old001', 'type' => 'data', 'name' => null, 'lifeLength' => WANDERER_SITE_LIFE]),
    'sig:s-e' => maprow('sig', 's-e', [5], 'created', $m['sigs']['s-e']['state']),
];
$plan = wanderer_plan($m, $mapping, $tw, ['scope' => HOLE, 'now' => time()]);
$byKey = [];
foreach ($plan as $a) $byKey[$a['kind'] . ':' . $a['key']][] = $a['op'];
check('scope set: the old hole, J2\'s site, structure and note are let go of, never removed', [$byKey['hole:c-1'] ?? null, $byKey['sig:s-g'] ?? null, $byKey['structure:st-2'] ?? null, $byKey['note:' . J2] ?? null],
    [['forget'], ['forget'], ['forget'], ['forget']]);
check('scope set: no removal of anything outside the system', array_values(array_filter(ops($plan), function ($o) { return strpos($o, 'delete') === 0; })), []);
check('scope set: a site of the system gone from Wanderer goes as usual (missing first)', $byKey['sig:s-old'] ?? null, ['miss']);
check('scope set: the hole side is taken over as a lone wormhole signature, Tripwire\'s hole and far side as they are', array_values(array_map(function ($a) { return [$a['op'], $a['target']]; },
    array_filter($plan, function ($a) { return $a['kind'] === 'whsig' && $a['key'] === 's-a'; }))), [['adopt', ['sig' => 1, 'hole' => 10, 'origin' => 'created']]]);
$planWhole = wanderer_plan($whole, $mapping, $tw, ['now' => time()]);
check('whole chain: the same mapping is planned as before (nothing forgotten for a scope)', in_array('forget hole c-1', ops($planWhole), true), false);
// second run: the site missing again is removed; the far-away rows are gone already
$mapping2 = ['sig:s-old' => maprow('sig', 's-old', [4], 'created', ['sig' => 'old001'], 1)];
check('scope: in-scope removal is a delete', in_array('delete sig s-old', ops(wanderer_plan($m, $mapping2, $tw, ['scope' => HOLE, 'now' => time()])), true), true);
// the one system gone from the map (Wanderer's clean-up of an unlocked system with no connection): its signatures are
// let go of, never removed from Tripwire
$sysGone = $systems; $sysGone['data']['systems'] = array_values(array_filter($systems['data']['systems'], function ($s) { return $s['solar_system_id'] !== HOLE; }));
$mGone = wanderer_model($sysGone, $signatures, $structures, 'Map', ['scope' => HOLE]);
check('system gone: the model says so', [$mGone['scopeOnMap'], $m['scopeOnMap']], [false, true]);
$sMap = ['sig:s-e' => maprow('sig', 's-e', [5], 'adopted', $m['sigs']['s-e']['state']), 'whsig:s-a' => maprow('whsig', 's-a', [10, 1, 2], 'adopted', $m['whsigs']['s-a']['state'])];
$sigOps = function (array $plan) { return array_values(array_filter(ops($plan), function ($o) { return strpos($o, ' sig ') !== false || strpos($o, ' whsig ') !== false; })); };
check('system gone: its signatures missing first', $sigOps(wanderer_plan($mGone, $sMap, $tw, ['scope' => HOLE, 'now' => time()])), ['miss sig s-e', 'miss whsig s-a']);
$sMap2 = array_map(function ($r) { $r['missing'] = 1; return $r; }, $sMap);
check('system gone: then let go of, not removed', $sigOps(wanderer_plan($mGone, $sMap2, $tw, ['scope' => HOLE, 'now' => time()])), ['forget sig s-e', 'forget whsig s-a']);
// its structures and note as well (Wanderer lists none for a hidden system): never marked removed
$twSt = $tw; $twSt['structures'][1] = ['id' => 1, 'systemID' => HOLE, 'typeID' => 35832, 'name' => 'Our Astrahus', 'gone' => false];
$oMap = ['structure:st-1' => maprow('structure', 'st-1', [1], 'adopted', $m['structures']['st-1']['state'], 1), 'note:' . HOLE => maprow('note', (string) HOLE, [1], 'created', $m['notes'][(string) HOLE]['state'], 1)];
$mGoneAll = wanderer_model($sysGone, $signatures, ['data' => []], 'Map', ['scope' => HOLE]);   // (Wanderer lists no structure of a hidden system)
check('system gone: its structures and note let go of, not removed', array_values(array_filter(ops(wanderer_plan($mGoneAll, $oMap, $twSt, ['scope' => HOLE, 'now' => time()])), function ($o) { return strpos($o, 'structure') !== false || strpos($o, 'note') !== false; })),
    ['forget structure st-1', 'forget note ' . HOLE]);

// Tripwire's hole HOLE - J2 with no ID yet on HOLE's side (just jumped): taken, the ID filled in, no second hole
$twBlank = $tw; $twBlank['sigs'][1]['signatureID'] = null;
$pb = wanderer_plan($m, [], $twBlank, ['scope' => HOLE, 'now' => time()]);
check('a side with no ID yet: Tripwire\'s hole taken', array_values(array_map(function ($a) { return [$a['op'], $a['target'] ?? null]; }, array_filter($pb, function ($a) { return $a['key'] === 's-a'; }))),
    [['adopt', ['sig' => 1, 'hole' => 10]]]);
$twOther = $twBlank; $twOther['sigs'][1]['signatureID'] = 'zzz999';
check('a side with another ID: not taken (a hole of its own)', array_values(array_map(function ($a) { return $a['op']; }, array_filter(wanderer_plan($m, [], $twOther, ['scope' => HOLE, 'now' => time()]), function ($a) { return $a['key'] === 's-a'; }))), ['create']);

// a Wanderer user deletes the signature of Tripwire's hole HOLE - J2 (the connection stays): let go of, never removed
// (that would take J2's side with it)
$sa = ['whsig:s-a' => maprow('whsig', 's-a', [10, 1, 2], 'adopted', $m['whsigs']['s-a']['state'])];
$mNoSa = wanderer_model($systems, ['data' => array_values(array_filter($signatures['data'], function ($s) { return $s['id'] !== 's-a'; }))], $structures, 'Map', ['scope' => HOLE]);
check('signature deleted in Wanderer, its hole leads to a real system: missing, then let go of', [ops(array_filter(wanderer_plan($mNoSa, $sa, $tw, ['scope' => HOLE, 'now' => time()]), function ($a) { return $a['key'] === 's-a'; })),
    ops(array_filter(wanderer_plan($mNoSa, array_map(function ($r) { $r['missing'] = 1; return $r; }, $sa), $tw, ['scope' => HOLE, 'now' => time()]), function ($a) { return $a['key'] === 's-a'; }))],
    [['miss whsig s-a'], ['forget whsig s-a']]);
// a lone wormhole signature known to lead to a class, now a connection's side ("Unknown" there): the class stays
$cls = ['whsig:s-a' => maprow('whsig', 's-a', [10, 1, 2], 'created', ['dest' => 3] + $m['whsigs']['s-a']['state'])];
check('a connection\'s side doesn\'t turn a known class into "Unknown"', array_values(array_filter(ops(wanderer_plan($m, $cls, $tw, ['scope' => HOLE, 'now' => time()])), function ($o) { return strpos($o, 's-a') !== false; })), []);

// back to the whole chain: lone wormhole signatures of the one system that the whole chain leaves out (not known which
// connection they are a side of) are let go of, never removed as the whole chain's duplicates
$aSys = ['data' => ['systems' => [['solar_system_id' => HOLE, 'position_x' => 0, 'position_y' => 0], ['solar_system_id' => J2, 'position_x' => 0, 'position_y' => 0], ['solar_system_id' => J3, 'position_x' => 0, 'position_y' => 0]],
    'connections' => [['id' => 'ac1', 'solar_system_source' => HOLE, 'solar_system_target' => J2, 'type' => 0, 'time_status' => 0, 'mass_status' => 0],
        ['id' => 'ac2', 'solar_system_source' => HOLE, 'solar_system_target' => J3, 'type' => 0, 'time_status' => 0, 'mass_status' => 0]]]];
$aSigs = ['data' => [wsig('aw1', HOLE, 'ABC-123', 'Wormhole'), wsig('aw2', HOLE, 'DEF-456', 'Wormhole')]];
$aScoped = wanderer_model($aSys, $aSigs, null, 'M', ['scope' => HOLE]);
$aWhole = wanderer_model($aSys, $aSigs, null, 'M');
check('ambiguous: lone in the one system, left out by the whole chain', [array_keys($aScoped['whsigs']), array_keys($aWhole['dropped'])], [['aw1', 'aw2'], ['aw1', 'aw2']]);
$U = WANDERER_UNKNOWN_GENERIC;
$aTw = ['userDeleted' => null, 'notes' => [], 'structures' => [],
    'sigs' => [1 => ['id' => 1, 'signatureID' => 'abc123', 'systemID' => HOLE, 'type' => 'wormhole', 'name' => null], 2 => ['id' => 2, 'signatureID' => null, 'systemID' => $U, 'type' => 'wormhole', 'name' => null],
        3 => ['id' => 3, 'signatureID' => 'def456', 'systemID' => HOLE, 'type' => 'wormhole', 'name' => null], 4 => ['id' => 4, 'signatureID' => null, 'systemID' => $U, 'type' => 'wormhole', 'name' => null]],
    'holes' => [10 => ['id' => 10, 'initialID' => 1, 'secondaryID' => 2, 'type' => null, 'parent' => null, 'life' => 'stable', 'mass' => 'stable'],
        11 => ['id' => 11, 'initialID' => 3, 'secondaryID' => 4, 'type' => null, 'parent' => null, 'life' => 'stable', 'mass' => 'stable']]];
$aMap = ['whsig:aw1' => maprow('whsig', 'aw1', [10, 1, 2], 'created', $aScoped['whsigs']['aw1']['state']), 'whsig:aw2' => maprow('whsig', 'aw2', [11, 3, 4], 'created', $aScoped['whsigs']['aw2']['state'])];
check('back to the whole chain: the one system\'s lone wormhole signatures let go of, not removed', array_values(array_filter(ops(wanderer_plan($aWhole, $aMap, $aTw, ['now' => time()])), function ($o) { return strpos($o, 'whsig') !== false; })),
    ['forget whsig aw1', 'forget whsig aw2']);
$aWholeMap = array_map(function ($r) { unset($r['state']['_scope']); return $r; }, $aMap);
check('whole chain as before: its own duplicates removed', array_values(array_filter(ops(wanderer_plan($aWhole, $aWholeMap, $aTw, ['now' => time()])), function ($o) { return strpos($o, 'whsig') !== false; })),
    ['delete whsig aw1', 'delete whsig aw2']);
// back to the whole chain, a connection's side the one system wrote as a hole of its own (Tripwire's hole there had
// another ID), now that the connection takes Tripwire's hole: let go of (missing first), never removed
$bSys = ['data' => ['systems' => [['solar_system_id' => HOLE, 'position_x' => 0, 'position_y' => 0], ['solar_system_id' => J2, 'position_x' => 0, 'position_y' => 0]],
    'connections' => [['id' => 'bc1', 'solar_system_source' => HOLE, 'solar_system_target' => J2, 'type' => 0, 'time_status' => 0, 'mass_status' => 0]]]];
$bSigs = ['data' => [wsig('bw1', HOLE, 'ABC-123', 'Wormhole', ['type' => 'N062', 'linked_system_id' => J2])]];
$bScoped = wanderer_model($bSys, $bSigs, null, 'M', ['scope' => HOLE]);
$bTw = ['userDeleted' => null, 'notes' => [], 'structures' => [],
    'sigs' => [1 => ['id' => 1, 'signatureID' => 'def456', 'systemID' => HOLE, 'type' => 'wormhole', 'name' => null], 2 => ['id' => 2, 'signatureID' => null, 'systemID' => J2, 'type' => 'wormhole', 'name' => null],
        3 => ['id' => 3, 'signatureID' => 'abc123', 'systemID' => HOLE, 'type' => 'wormhole', 'name' => null], 4 => ['id' => 4, 'signatureID' => null, 'systemID' => $U, 'type' => 'wormhole', 'name' => null]],
    'holes' => [10 => ['id' => 10, 'initialID' => 1, 'secondaryID' => 2, 'type' => null, 'parent' => null, 'life' => 'stable', 'mass' => 'stable'],
        11 => ['id' => 11, 'initialID' => 3, 'secondaryID' => 4, 'type' => null, 'parent' => null, 'life' => 'stable', 'mass' => 'stable']]];
$bWhole = wanderer_model($bSys, $bSigs, null, 'M');
$bOps = function ($missing) use ($bWhole, $bScoped, $bTw) {
    return array_values(array_filter(ops(wanderer_plan($bWhole, ['whsig:bw1' => maprow('whsig', 'bw1', [11, 3, 4], 'created', $bScoped['whsigs']['bw1']['state'], $missing)], $bTw, ['now' => time()])), function ($o) { return strpos($o, 'whsig') !== false; }));
};
check('back to the whole chain, the connection took another hole: the one system\'s hole missing, then let go of', [$bOps(0), $bOps(1)], [['miss whsig bw1'], ['forget whsig bw1']]);
// a lone wormhole signature the whole chain keeps as it is: its record's marker cleared (a rebase), so the whole chain's
// rules apply to it from then on
$lone = ['whsig:s-f' => maprow('whsig', 's-f', [20, 21, 22], 'created', $m['whsigs']['s-f']['state'])];
$twLone = $tw; $twLone['sigs'][21] = ['id' => 21, 'signatureID' => 'lon001', 'systemID' => HOLE, 'type' => 'wormhole', 'name' => null]; $twLone['sigs'][22] = ['id' => 22, 'signatureID' => null, 'systemID' => 5, 'type' => 'wormhole', 'name' => null];
$twLone['holes'][20] = ['id' => 20, 'initialID' => 21, 'secondaryID' => 22, 'type' => null, 'parent' => null, 'life' => 'stable', 'mass' => 'stable'];
check('whole chain keeps a lone one as it is: the marker cleared', array_values(array_filter(ops(wanderer_plan($whole, $lone, $twLone, ['now' => time()])), function ($o) { return strpos($o, 's-f') !== false; })), ['rebase whsig s-f']);
check('the one system: no rebase for its own marker', array_values(array_filter(ops(wanderer_plan($m, $lone, $twLone, ['scope' => HOLE, 'now' => time()])), function ($o) { return strpos($o, 's-f') !== false; })), []);
check('the marker is no field: a record without it is no change', wanderer_changed($aWholeMap['whsig:aw1']['state'], $aScoped['whsigs']['aw1']['state']), []);

// a note the sync wrote and let go of (scope moved, system left the map) is taken over again, not written a second time
$head = wanderer_note_head($whole['notes'][(string) HOLE]['state']['html']);
$twFree = $tw; $twFree['freeNotes'] = [HOLE => [97 => wanderer_note_head(wanderer_note_html(['name' => 'x'], 'Another map')), 99 => $head, 98 => $head]];
$notePlan = array_values(array_filter(wanderer_plan($whole, [], $twFree, ['now' => time()]), function ($a) { return $a['kind'] === 'note'; }));
check('a note let go of before: taken over (the sync\'s own, for this map; not another map\'s), another system\'s written', array_map(function ($a) { return [$a['op'], $a['key'], $a['target'] ?? null]; }, $notePlan),
    [['adopt', (string) HOLE, ['note' => 99, 'origin' => 'created']], ['create', (string) LONE, null]]);

// row in / out of scope
check('import row in scope', [wanderer_scope_row_in(maprow('sig', 'x', [5]), $tw, HOLE), wanderer_scope_row_in(maprow('sig', 'x', [3]), $tw, HOLE),
    wanderer_scope_row_in(maprow('whsig', 'x', [10, 1, 2]), $tw, HOLE), wanderer_scope_row_in(maprow('whsig', 'x', [10, 2, 1]), $tw, HOLE),
    wanderer_scope_row_in(maprow('hole', 'x', [10, 1, 2]), $tw, HOLE), wanderer_scope_row_in(maprow('note', (string) HOLE, [1]), $tw, HOLE),
    wanderer_scope_row_in(maprow('structure', 'x', [7]), $tw, J2), wanderer_scope_row_in(maprow('sig', 'x', [404]), $tw, HOLE)],
    [true, false, true, false, false, true, true, false]);

// ---- Push: one system ----
function sigRow($id, $sid, $sys, $type = 'wormhole', $name = null) {
    return ['id' => $id, 'signatureID' => $sid, 'systemID' => $sys, 'type' => $type, 'name' => $name, 'lifeLeft' => date('Y-m-d H:i:s', time() + 86400)];
}
$twSigs = [1 => sigRow(1, 'abc123', HOLE, 'wormhole', 'A'), 2 => sigRow(2, 'xyz789', J2), 3 => sigRow(3, 'def456', HOLE), 4 => sigRow(4, 'ghi111', J3),
    5 => sigRow(5, 'dat001', HOLE, 'data', 'Unsecured Perimeter Amplifier'), 6 => sigRow(6, 'rel001', J2, 'relic')];
$twHoles = [10 => ['id' => 10, 'initialID' => 1, 'secondaryID' => 2, 'type' => 'N062', 'parent' => 'initial', 'life' => 'stable', 'mass' => 'stable'],
    11 => ['id' => 11, 'initialID' => 3, 'secondaryID' => 4, 'type' => 'H296', 'parent' => 'initial', 'life' => 'stable', 'mass' => 'stable']];
$types = json_decode(file_get_contents(__DIR__ . '/../../api/wormhole-types.json'), true);
$desired = wanderer_push_desired($twSigs, $twHoles, $types, time());
$w = ['systems' => [J2 => ['marked' => false, 'locked' => false]], 'conns' => [], 'others' => [], 'links' => [], 'sigs' => [], 'sigsAt' => [], 'pos' => [J2 => [0, 0]], 'home' => null];
$sd = wanderer_scope_push_desired($desired, HOLE, $w);
check('push one system: its signatures only', array_keys($sd['sigs']), [HOLE . ':abc123', HOLE . ':def456', HOLE . ':dat001']);
check('push one system: no connections, no names, just the system', [$sd['conns'], $sd['names'], $sd['systems']], [[], [], [HOLE => true]]);
check('push one system: no link to another system without a connection there (Wanderer would add the connection)', [$sd['sigs'][HOLE . ':abc123']['state']['linked_system_id'], $sd['sigs'][HOLE . ':def456']['state']['linked_system_id']], [null, null]);
$wc = $w; $wc['conns'] = [min(HOLE, J2) . ':' . max(HOLE, J2) => ['id' => 'c-1', 'source' => HOLE, 'target' => J2, 'have' => []]];
// a wormhole signature whose far side Tripwire doesn't know (as the one system's import brings a connection's side in):
// Wanderer's link along its connection is kept
$wk = $wc; $wk['sigs'][HOLE . ':abc123'] = ['id' => 'x', 'have' => ['linked_system_id' => J2]];
$dk = $desired; $dk['sigs'][HOLE . ':abc123']['state']['linked_system_id'] = null;
check('push one system: Wanderer\'s link kept where Tripwire doesn\'t know the far side', wanderer_scope_push_desired($dk, HOLE, $wk)['sigs'][HOLE . ':abc123']['state']['linked_system_id'], J2);
$wn = $wk; $wn['conns'] = [];
check('push one system: ... not without its connection', wanderer_scope_push_desired($dk, HOLE, $wn)['sigs'][HOLE . ':abc123']['state']['linked_system_id'], null);
$wl = $wn; $wl['sigs'][HOLE . ':abc123'] = ['id' => 'x', 'have' => ['linked_system_id' => J2]];
$dl = $desired; $dl['sigs'][HOLE . ':abc123']['state']['linked_system_id'] = J2;
check('push one system: a link Wanderer has already, its connection gone: kept (not unlinked)', wanderer_scope_push_desired($dl, HOLE, $wl)['sigs'][HOLE . ':abc123']['state']['linked_system_id'], J2);
check('whole chain: Wanderer\'s link kept where Tripwire doesn\'t know the far side', wanderer_push_keep_links($dk, $wk)['sigs'][HOLE . ':abc123']['state']['linked_system_id'], J2);
$dz = $dk; $dz['sigs'][HOLE . ':abc123']['state']['linked_system_id'] = J3;
check('whole chain: a far side Tripwire knows wins', wanderer_push_keep_links($dz, $wk)['sigs'][HOLE . ':abc123']['state']['linked_system_id'], J3);
// a POST (create / adopt) whose link leads along no connection: marked so the link is left out (Wanderer adds the connection)
$adopt = function ($state, $have) { return ['op' => 'adopt', 'kind' => 'sig', 'key' => HOLE . ':abc123', 'obj' => ['key' => HOLE . ':abc123', 'systemID' => HOLE, 'state' => $state], 'have' => $have]; };
$st = $desired['sigs'][HOLE . ':abc123']['state'];
$pa = wanderer_scope_push_actions([$adopt(['linked_system_id' => J2] + $st, ['linked_system_id' => J2]), $adopt(['linked_system_id' => null] + $st, ['linked_system_id' => J3]),
    array_merge($adopt(['linked_system_id' => J2] + $st, ['linked_system_id' => J2]), ['op' => 'update']), $adopt(['linked_system_id' => null] + $st, [])], HOLE, $wn);
check('push one system: a POST with a link along no connection leaves it out (Tripwire\'s, or Wanderer\'s sent back); an update, or no link, as it is',
    array_map(function ($a) { return !empty($a['nolink']); }, $pa), [true, true, false, false]);
check('push one system: ... a link along a connection the map has is sent', empty(wanderer_scope_push_actions([$adopt(['linked_system_id' => J2] + $st, [])], HOLE, $wc)[0]['nolink']), true);
check('push one system: a link along a connection the map has stays', wanderer_scope_push_desired($desired, HOLE, $wc)['sigs'][HOLE . ':abc123']['state']['linked_system_id'], J2);
check('push one system: the hole side keeps its type and chain name', [$sd['sigs'][HOLE . ':abc123']['state']['type'], $sd['sigs'][HOLE . ':abc123']['state']['temporary_name']], ['N062', 'A']);
check('push one system: stats', $sd['stats'], ['holes' => 0, 'signatures' => 3, 'skipped' => 0, 'solo' => 0]);
check('push one system: Tripwire rows of the sent signatures only', array_keys($sd['tw']), ['sig:' . HOLE . ':abc123', 'sig:' . HOLE . ':def456', 'sig:' . HOLE . ':dat001']);

// a system with no signatures and no connection: still added
$bare = wanderer_scope_push_desired(wanderer_push_desired([], [], $types, time()), HOLE, $w);
$p = wanderer_push_plan($bare, [], $w, time(), ['scope' => HOLE, 'keepSolo' => true]);
check('push one system: added with no connection or signature', ops($p), ['create sys ' . HOLE]);
check('push one system: locked right after it is added', $p[0]['lock'] ?? false, true);
check('whole chain: a system the push adds is not locked', array_column(wanderer_push_plan(wanderer_push_desired($twSigs, $twHoles, $types, time()), [], $w, time()), 'lock'), []);
check('whole chain: a bare system is not added (no solo systems)', ops(wanderer_push_plan(wanderer_push_desired([], [], $types, time()), [], $w, time())), []);
$lay = wanderer_push_layout($p, $bare, [], $w, 0, ['scope' => HOLE]);
check('push one system: placed clear of what is on the map', [isset($lay[0]['pos']), wanderer_layout_free([[0, 0]], $lay[0]['pos'][0], $lay[0]['pos'][1])], [true, true]);

// its signatures with the system; whole-chain rows of the link are let go of, not removed
function prow($kind, $key, $wid, $origin = 'created', array $state = [], $seen = true) {
    return ['kind' => $kind, 'key' => $key, 'wid' => $wid, 'origin' => $origin, 'seen' => $seen, 'attempts' => 0, 'missing' => 0, 'missingSince' => null, 'dismissed' => false, 'state' => $state];
}
$wFull = ['systems' => [HOLE => ['marked' => false, 'locked' => false], J2 => ['marked' => false, 'locked' => false], J3 => ['marked' => false, 'locked' => false]],
    'conns' => [min(HOLE, J2) . ':' . max(HOLE, J2) => ['id' => 'c-1', 'source' => HOLE, 'target' => J2, 'have' => []]], 'others' => [], 'links' => [HOLE => 1, J2 => 1],
    'sigs' => [J2 . ':rel001' => ['id' => 'w-rel', 'have' => []], HOLE . ':gone01' => ['id' => 'w-gone', 'have' => []]], 'sigsAt' => [J2 => 1, HOLE => 1],
    'pos' => [HOLE => [0, 0], J2 => [210, 0], J3 => [420, 0]], 'home' => null];
$pmap = [
    'sys:' . HOLE => prow('sys', (string) HOLE, '', 'created', ['x' => 0, 'y' => 0, 'r' => HOLE]),
    'sys:' . J2 => prow('sys', (string) J2, '', 'created', ['x' => 210, 'y' => 0, 'r' => HOLE]),
    'sys:' . J3 => prow('sys', (string) J3, '', 'created', ['x' => 420, 'y' => 0, 'r' => HOLE]),
    'conn:' . min(HOLE, J2) . ':' . max(HOLE, J2) => prow('conn', min(HOLE, J2) . ':' . max(HOLE, J2), 'c-1'),
    'sig:' . J2 . ':rel001' => prow('sig', J2 . ':rel001', 'w-rel'),
    'sig:' . HOLE . ':gone01' => prow('sig', HOLE . ':gone01', 'w-gone'),   // gone from Tripwire, in the system
];
$sd2 = wanderer_scope_push_desired($desired, HOLE, $wFull);
$p2 = wanderer_push_plan($sd2, $pmap, $wFull, time(), ['scope' => HOLE, 'keepSolo' => true]);
$o2 = ops($p2);
check('scope set: other systems, the connection and J2\'s signature are let go of', array_values(array_intersect($o2, ['forget sys ' . J2, 'forget sys ' . J3, 'forget conn ' . min(HOLE, J2) . ':' . max(HOLE, J2), 'forget sig ' . J2 . ':rel001'])),
    ['forget conn ' . min(HOLE, J2) . ':' . max(HOLE, J2), 'forget sig ' . J2 . ':rel001', 'forget sys ' . J2, 'forget sys ' . J3]);
check('scope set: removed from Wanderer: only the system\'s own signature Tripwire no longer has', array_values(array_filter($o2, function ($o) { return strpos($o, 'delete') === 0; })), ['delete sig ' . HOLE . ':gone01']);
check('scope set: the system\'s signatures go out', array_values(array_filter($o2, function ($o) { return strpos($o, 'create sig') === 0; })),
    ['create sig ' . HOLE . ':abc123', 'create sig ' . HOLE . ':def456', 'create sig ' . HOLE . ':dat001']);
check('whole chain: the same rows are removed or kept as before', in_array('forget sys ' . J2, ops(wanderer_push_plan($desired, $pmap, $wFull, time())), true), false);

// the lock: once, for a system the push added, on the map and not locked
check('lock: the push\'s system on the map, unlocked', in_array('lock sys ' . HOLE, $o2, true), true);
$locked = $wFull; $locked['systems'][HOLE]['locked'] = true;
check('lock: not when locked on the map already', in_array('lock sys ' . HOLE, ops(wanderer_push_plan($sd2, $pmap, $locked, time(), ['scope' => HOLE, 'keepSolo' => true])), true), false);
$once = $pmap; $once['sys:' . HOLE]['state']['locked'] = true;
check('lock: not again once a Wanderer user unlocked it', in_array('lock sys ' . HOLE, ops(wanderer_push_plan($sd2, $once, $wFull, time(), ['scope' => HOLE, 'keepSolo' => true])), true), false);
$adopted = $pmap; $adopted['sys:' . HOLE]['origin'] = 'adopted';
check('lock: a system Wanderer users had, unlocked (the push keeps it on the map)', in_array('lock sys ' . HOLE, ops(wanderer_push_plan($sd2, $adopted, $wFull, time(), ['scope' => HOLE, 'keepSolo' => true])), true), true);
$adoptRun = ops(wanderer_push_plan($sd2, [], $wFull, time(), ['scope' => HOLE, 'keepSolo' => true]));
check('lock: a system Wanderer users had, unlocked: locked in the run that adopts it', [in_array('adopt sys ' . HOLE, $adoptRun, true), in_array('lock sys ' . HOLE, $adoptRun, true)], [true, true]);
check('lock: not one they locked (never the push\'s lock)', in_array('lock sys ' . HOLE, ops(wanderer_push_plan($sd2, $adopted, $locked, time(), ['scope' => HOLE, 'keepSolo' => true])), true), false);
$readded = $adopted; $readded['sys:' . HOLE]['state']['added'] = true;
check('lock: a system Wanderer users had that the push added again (its lock failed then)', in_array('lock sys ' . HOLE, ops(wanderer_push_plan($sd2, $readded, $wFull, time(), ['scope' => HOLE, 'keepSolo' => true])), true), true);
$gone2 = $wFull; unset($gone2['systems'][HOLE], $gone2['pos'][HOLE]);
$again = wanderer_push_plan($sd2, $adopted, $gone2, time(), ['scope' => HOLE, 'keepSolo' => true]);
check('lock: a system Wanderer users had, gone and added again by the push: locked with it', array_values(array_map(function ($a) { return [$a['op'], $a['lock'] ?? false]; }, array_filter($again, function ($a) { return $a['kind'] === 'sys' && $a['key'] === (string) HOLE; }))), [['create', true]]);
check('lock: never for a whole-chain link', in_array('lock sys ' . HOLE, ops(wanderer_push_plan($desired, $pmap, $wFull, time())), true), false);
// the layout: a system added again starts a new record (a Wanderer user's unlock is forgotten, the push locks it again);
// one it moves keeps its record
$lp = wanderer_push_layout([['op' => 'create', 'kind' => 'sys', 'key' => (string) HOLE, 'obj' => ['key' => (string) HOLE, 'state' => []], 'row' => null, 'lock' => true]], $bare,
    ['sys:' . HOLE => prow('sys', (string) HOLE, '', 'created', ['locked' => true, 'added' => true], false)], $w, 0, ['scope' => HOLE]);
check('layout: a system added again: a new record', [isset($lp[0]['obj']['state']['locked']), $lp[0]['lock']], [false, true]);
$wm = ['systems' => [HOLE => ['marked' => false, 'locked' => true]], 'conns' => [], 'others' => [], 'links' => [], 'sigs' => [], 'sigsAt' => [], 'pos' => [HOLE => [999, 999]], 'home' => null];
$mv = wanderer_push_layout([], $bare, ['sys:' . HOLE => prow('sys', (string) HOLE, '', 'created', ['x' => 999, 'y' => 999, 'r' => HOLE, 'locked' => true, 'added' => true])], $wm, 0, ['scope' => HOLE]);
check('layout: a system it keeps or moves keeps its lock record', array_map(function ($a) { return array_intersect_key($a['state'] ?? [], ['added' => 1, 'locked' => 1]); }, $mv), array_fill(0, count($mv), ['added' => true, 'locked' => true]));

// the scope leaves a system the push added and locked (another system, or the whole chain): its lock taken off, the
// system and its signatures let go of, nothing removed
$lmap = ['sys:' . LONE => prow('sys', (string) LONE, '', 'created', ['x' => 0, 'y' => 0, 'r' => LONE, 'added' => true, 'locked' => true]),
    'sig:' . LONE . ':gas001' => prow('sig', LONE . ':gas001', 'w-gas')];
$lw = ['systems' => [LONE => ['marked' => true, 'locked' => true], J2 => ['marked' => false, 'locked' => false]], 'conns' => [], 'others' => [], 'links' => [],
    'sigs' => [LONE . ':gas001' => ['id' => 'w-gas', 'have' => []]], 'sigsAt' => [LONE => 1], 'pos' => [LONE => [0, 0], J2 => [210, 0]], 'home' => null];
$toJ2 = wanderer_push_plan(wanderer_scope_push_desired(wanderer_push_desired([], [], $types, time()), J2, $lw), $lmap, $lw, time(), ['scope' => J2, 'keepSolo' => true]);
check('scope moved: the old system unlocked, its signature let go of', array_values(array_filter(ops($toJ2), function ($o) { return strpos($o, (string) LONE) !== false; })),
    ['unlock sys ' . LONE, 'forget sig ' . LONE . ':gas001']);
$whole2 = wanderer_push_plan(wanderer_push_desired([], [], $types, time()), $lmap, $lw, time());
check('back to the whole chain: unlocked and let go of, not removed as solo', ops($whole2), ['unlock sys ' . LONE, 'forget sig ' . LONE . ':gas001']);
$unl = $lw; $unl['systems'][LONE]['locked'] = false;
check('a Wanderer user unlocked it already: only let go of', ops(wanderer_push_plan(wanderer_push_desired([], [], $types, time()), $lmap, $unl, time())), ['forget sys ' . LONE, 'forget sig ' . LONE . ':gas001']);
$bareW = $unl; $bareW['systems'][LONE]['marked'] = false; $bareW['sigs'] = []; $bareW['sigsAt'] = [];
check('whole chain without such a record: as before (a bare system the push added goes, missing first)', ops(wanderer_push_plan(wanderer_push_desired([], [], $types, time()), ['sys:' . LONE => prow('sys', (string) LONE, '', 'created')], $bareW, time())), ['miss sys ' . LONE]);

// the layout leaves a system being unlocked (let go of) where it is, also one the push added that has a connection now
$uw = ['systems' => [LONE => ['marked' => false, 'locked' => true], J2 => ['marked' => false, 'locked' => false]], 'conns' => [min(LONE, J2) . ':' . max(LONE, J2) => ['id' => 'c-9', 'source' => LONE, 'target' => J2, 'have' => []]],
    'others' => [], 'links' => [LONE => 1, J2 => 1], 'sigs' => [], 'sigsAt' => [], 'pos' => [LONE => [10, 0], J2 => [0, 0]], 'home' => null];   // (LONE on top of J2: the layout would move one of its own)
// (recorded under its own label, as a system added alone for a scope: the layout would lay the group out again)
$umap = ['sys:' . LONE => prow('sys', (string) LONE, '', 'created', ['x' => 10, 'y' => 0, 'r' => LONE, 'added' => true, 'locked' => true])];
// (with a system added in the same group this run, J2 -> J3: the layout places the group)
$j3d = wanderer_push_desired([41 => sigRow(41, 'jtw111', J2), 42 => sigRow(42, 'jth222', J3)], [50 => ['id' => 50, 'initialID' => 41, 'secondaryID' => 42, 'type' => 'N062', 'parent' => 'initial', 'life' => 'stable', 'mass' => 'stable']], $types, time());
$ulay = wanderer_push_layout([['op' => 'unlock', 'kind' => 'sys', 'key' => (string) LONE, 'row' => $umap['sys:' . LONE]], ['op' => 'create', 'kind' => 'sys', 'key' => (string) J3, 'obj' => ['key' => (string) J3, 'state' => []], 'row' => null]], $j3d, $umap, $uw, J2);
check('layout: the group placed (J3 added)', isset($ulay[1]['pos']), true);
check('layout: nothing written for a system being unlocked', array_values(array_filter(ops($ulay), function ($o) { return strpos($o, (string) LONE) !== false && strpos($o, 'unlock') !== 0; })), []);

// known systems (the server's check of the form)
check('known system', [wanderer_scope_known(HOLE, [HOLE => 'X']), wanderer_scope_known(J2, [HOLE => 'X']), wanderer_scope_known(5, [5 => 'C3']), wanderer_scope_known(31002238), wanderer_scope_known(31999999)], [true, false, false, true, false]);
check('a system\'s name for the audit', [wanderer_scope_name(31002238), wanderer_scope_name(31999999)], ['J115405', '31999999']);

// back to the whole chain while Tripwire's chain needs the old system (a hole LONE - J2): unlocked this run, adopted the
// next (not adopted and let go of in the same run, which would lose the record of the lock if the unlock failed)
$chainSigs = [21 => sigRow(21, 'lon111', LONE), 22 => sigRow(22, 'jjj222', J2)];
$chainHoles = [30 => ['id' => 30, 'initialID' => 21, 'secondaryID' => 22, 'type' => 'N062', 'parent' => 'initial', 'life' => 'stable', 'mass' => 'stable']];
$chainD = wanderer_push_desired($chainSigs, $chainHoles, $types, time());
$chainP = ops(wanderer_push_plan($chainD, $lmap, $lw, time()));
check('whole chain needing the unlocked system: unlocked, not adopted this run', [in_array('unlock sys ' . LONE, $chainP, true), in_array('adopt sys ' . LONE, $chainP, true)], [true, false]);
$chainP2 = ops(wanderer_push_plan($chainD, [], $unl, time()));
check('the next run (unlocked, record gone): adopted', in_array('adopt sys ' . LONE, $chainP2, true), true);

// a map that held only the one system, now with no system at all: the one system added again, nothing else (a
// whole-chain link holds: maybe a broken answer)
$emptyW = ['systems' => [], 'conns' => [], 'others' => [], 'links' => [], 'sigs' => [], 'sigsAt' => [], 'pos' => [], 'home' => null];
$seenMap = ['sys:' . HOLE => prow('sys', (string) HOLE, '', 'created', ['added' => true, 'locked' => true]), 'sig:' . HOLE . ':abc123' => prow('sig', HOLE . ':abc123', 'w-a')];
$ep = wanderer_push_plan($sd2, $seenMap, $emptyW, time(), ['scope' => HOLE, 'keepSolo' => true]);
check('empty map, one system: only the system added again, locked', [ops($ep), $ep[0]['lock'] ?? false], [['create sys ' . HOLE], true]);
check('empty map, whole chain: held', ops(wanderer_push_plan($desired, $seenMap, $emptyW, time())), ['hold map empty']);
$theirs = ['sys:' . HOLE => prow('sys', (string) HOLE, '', 'adopted', [])] + $seenMap;
check('empty map, a system Wanderer users had locked (no lock of the push\'s in its record): added again, not locked', wanderer_push_plan($sd2, $theirs, $emptyW, time(), ['scope' => HOLE, 'keepSolo' => true])[0]['lock'] ?? false, false);
$theirsLocked = $theirs; $theirsLocked['sys:' . HOLE]['state'] = ['locked' => true];
check('empty map, one the push locked when it took it over: added again and locked', wanderer_push_plan($sd2, $theirsLocked, $emptyW, time(), ['scope' => HOLE, 'keepSolo' => true])[0]['lock'] ?? false, true);
$tried = $seenMap; $tried['sys:' . HOLE]['seen'] = false; $tried['sys:' . HOLE]['attempts'] = WANDERER_PUSH_ATTEMPTS;
check('empty map, added every time and never seen: held', ops(wanderer_push_plan($sd2, $tried, $emptyW, time(), ['scope' => HOLE, 'keepSolo' => true])), ['hold map empty']);

// gone from the map (Wanderer's clean-up, or a Wanderer user) while its signatures were seen there: added again
$gone = $wFull; unset($gone['systems'][HOLE], $gone['pos'][HOLE]); $gone['sigs'] = [];
$pmap3 = ['sys:' . HOLE => prow('sys', (string) HOLE, ''), 'sig:' . HOLE . ':abc123' => prow('sig', HOLE . ':abc123', 'w-a', 'created', $sd2['sigs'][HOLE . ':abc123']['state'])];
check('gone from the map: the one system is added again', in_array('create sys ' . HOLE, ops(wanderer_push_plan($sd2, $pmap3, $gone, time(), ['scope' => HOLE, 'keepSolo' => true])), true), true);

echo ($failures ? "FAILED $failures of $count\n" : "OK $count checks\n");
exit($failures ? 1 : 0);
