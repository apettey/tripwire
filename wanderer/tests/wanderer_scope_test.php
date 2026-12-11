<?php
// Fork-owned: a Wanderer link for the chain around one system (wanderer/scope.php, #221, #224): the import's model and
// plan, and the push's desired objects, plan and layout, with a root; what a cut takes off the chain is pruned (#226):
// removed whoever added it, but what is tied to the mask's home, a system Wanderer users locked, the chain or another
// part of the map. No database, no network.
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
function opsOf(array $actions, $kind, $key) {
    return array_values(array_map(function ($a) { return $a['op'] . (isset($a['then']) ? '>' . $a['then'] : ''); },
        array_filter($actions, function ($a) use ($kind, $key) { return $a['kind'] === $kind && (string) $a['key'] === (string) $key; })));
}

const ROOT = 31000100;   // the picked system
const J2 = 31000200;     // ROOT -> J2 -> J3: its chain
const J3 = 31000300;
const LONE = 31000400;   // on the map with no connection
const O1 = 31000500;     // O1 - O2: another chain, not connected to ROOT
const O2 = 31000600;
const K1 = 30000142;     // reached from ROOT by a gate only
$iso = gmdate('Y-m-d\TH:i:s', time() - 3600) . '.000000Z';
$key = function ($a, $b) { return min($a, $b) . ':' . max($a, $b); };

// ---- helpers ----
check('scope of a link', [wanderer_scope(['scopeSystemID' => ROOT]), wanderer_scope(['scopeSystemID' => 0]), wanderer_scope(null), wanderer_scope(['scopeSystemID' => 5])], [ROOT, 0, 0, 0]);
check('scope: not an Abyssal system (Wanderer can\'t map it)', [wanderer_scope(['scopeSystemID' => 32000001]), wanderer_scope(['scopeSystemID' => 31999999])], [0, 31999999]);
check('scope: a string id (as MySQL returns it)', wanderer_scope(['scopeSystemID' => (string) ROOT]), ROOT);
check('component: any number of jumps, either way', array_keys(wanderer_scope_component([[J2, ROOT], [J3, J2], [O1, O2]], ROOT)), [ROOT, J2, J3]);
check('component: the root alone', array_keys(wanderer_scope_component([[O1, O2]], LONE)), [LONE]);
check('component: a loop', array_keys(wanderer_scope_component([[ROOT, J2], [J2, J3], [J3, ROOT]], J3)), [ROOT, J2, J3]);
check('known system', [wanderer_scope_known(ROOT, [ROOT => 'X']), wanderer_scope_known(J2, [ROOT => 'X']), wanderer_scope_known(5, [5 => 'C3']), wanderer_scope_known(31002238), wanderer_scope_known(31999999)],
    [true, false, false, true, false]);
check('a system\'s name for the audit', [wanderer_scope_name(31002238), wanderer_scope_name(31999999)], ['J115405', '31999999']);

// ---- Import: the model of the chain ----
function sys($id, array $extra = []) { return ['solar_system_id' => $id, 'original_name' => 'J' . $id] + $extra; }
function conn($id, $a, $b, array $extra = []) {
    global $iso;
    return array_merge(['id' => $id, 'solar_system_source' => $a, 'solar_system_target' => $b, 'type' => 0, 'inserted_at' => $iso, 'updated_at' => $iso], $extra);
}
function wsig($id, $sys, $eve, $group, array $extra = []) {
    global $iso;
    return ['id' => $id, 'solar_system_id' => $sys, 'eve_id' => $eve, 'kind' => 'Cosmic Signature', 'group' => $group, 'name' => '', 'inserted_at' => $iso, 'updated_at' => $iso] + $extra;
}
$systems = ['data' => ['systems' => [sys(ROOT, ['description' => 'our home']), sys(J2, ['temporary_name' => 'A']), sys(J3, ['description' => 'a C3', 'temporary_name' => 'AA']), sys(LONE, ['tag' => 'X']), sys(O1, ['description' => 'theirs']), sys(O2), sys(K1)],
    'connections' => [conn('c-1', ROOT, J2, ['mass_status' => 1]), conn('c-2', J3, J2), conn('c-3', O1, O2), conn('c-g', ROOT, K1, ['type' => 1])]]];
$signatures = ['data' => [
    wsig('s-a', ROOT, 'ABC-123', 'Wormhole', ['type' => 'N062', 'linked_system_id' => J2, 'temporary_name' => 'A']),
    wsig('s-b', J2, 'XYZ-789', 'Wormhole', ['type' => 'K162', 'linked_system_id' => ROOT]),
    wsig('s-c', J2, 'JJJ-333', 'Wormhole', ['type' => 'H296', 'linked_system_id' => J3, 'temporary_name' => 'AA']),
    wsig('s-d', J3, 'DEF-456', 'Wormhole', ['type' => 'K162', 'linked_system_id' => J2]),
    wsig('s-e', ROOT, 'DAT-001', 'Data Site', ['name' => 'Unsecured Perimeter Amplifier']),
    wsig('s-g', J3, 'REL-001', 'Relic Site'),
    wsig('s-o1', O1, 'OOO-111', 'Wormhole', ['type' => 'D382', 'linked_system_id' => O2]),
    wsig('s-o2', O2, 'PPP-222', 'Wormhole', ['type' => 'K162', 'linked_system_id' => O1]),
    wsig('s-o3', O1, 'GAS-002', 'Gas Site'),
    wsig('s-h', LONE, 'GAS-001', 'Gas Site'),
    wsig('s-k', K1, 'KKK-001', 'Data Site'),
]];
$structures = ['data' => [['id' => 'st-1', 'solar_system_id' => ROOT, 'name' => 'Our Astrahus', 'structure_type_id' => '35832', 'status' => 'Powered'],
    ['id' => 'st-2', 'solar_system_id' => O1, 'name' => 'Theirs', 'structure_type_id' => '35832', 'status' => 'Powered']]];

$whole = wanderer_model($systems, $signatures, $structures, 'Map', ['home' => ROOT]);
check('whole chain: both chains, as before', [array_keys($whole['holes']), array_keys($whole['sigs']), array_keys($whole['structures'])],
    [['c-1', 'c-2', 'c-3'], ['s-e', 's-g', 's-o3'], ['st-1', 'st-2']]);
$m = wanderer_model($systems, $signatures, $structures, 'Map', ['home' => ROOT, 'scope' => ROOT]);
check('chain: the systems its wormholes reach, any number of jumps (not by a gate)', $m['component'], [ROOT, J2, J3]);
check('chain: its holes, as the whole chain has them (chain names counted from the root)', $m['holes'], array_intersect_key($whole['holes'], ['c-1' => 1, 'c-2' => 1]));
check('chain: chain names in', [$m['holes']['c-1']['state']['nameA'] ?? null, $m['holes']['c-2']['state']['nameB'] ?? null], ['A', 'AA']);
check('chain: its sites, structures and notes only', [array_keys($m['sigs']), array_keys($m['structures']), array_keys($m['notes'])], [['s-e', 's-g'], ['st-1'], [ROOT, J3]]);
check('chain: the other chain is outside, and the signatures of systems with no connection (solo)', array_keys($m['outside']), ['hole:c-3', 'sig:s-o3', 'note:' . LONE, 'note:' . O1, 'structure:st-2', 'sig:s-h', 'whsig:s-h', 'sig:s-k', 'whsig:s-k']);
// (what wanderer_plan prunes: wanderer_scope_pruned, with a mapping of everything outside: all synced by the link)
$pr = function ($m, ?array $only = null) { return wanderer_scope_pruned($m, array_fill_keys($only ?? array_keys($m['outside']), true)); };
check('chain: pruned all but the structure (let go of: it is still there) and K1\'s (tied to the chain by a gate)', array_keys($pr($m)),
    ['hole:c-3', 'sig:s-o3', 'note:' . LONE, 'note:' . O1, 'sig:s-h', 'whsig:s-h']);
check('chain: a part with a system the link never synced is not pruned (another part of the map)', array_keys($pr($m, ['sig:s-o3', 'note:' . LONE])), ['note:' . LONE, 'sig:s-h', 'whsig:s-h']);
$mg = wanderer_model($systems, $signatures, $structures, 'Map', ['home' => ROOT, 'scope' => ROOT, 'maskHome' => O2]);
$lockedO1 = $systems; foreach ($lockedO1['data']['systems'] as &$s) if ($s['solar_system_id'] === O1) $s['locked'] = true; unset($s);
$ml = wanderer_model($lockedO1, $signatures, $structures, 'Map', ['home' => ROOT, 'scope' => ROOT]);
check('pruned: not in the mask\'s home, nor in a system Wanderer users locked (a hole with a side there neither)',
    [isset($pr($mg)['hole:c-3']), isset($pr($ml)['hole:c-3']), isset($pr($ml)['sig:s-o3']), isset($pr($ml)['note:' . LONE])], [false, false, false, true]);
check('pruned: nor in a system tied to the mask\'s home by a connection (one hop away)', isset($pr($mg)['sig:s-o3']), false);
$gated = $systems; $gated['data']['connections'][] = conn('c-g2', O2, LONE, ['type' => 1]);
foreach ($gated['data']['systems'] as &$s) if ($s['solar_system_id'] === LONE) $s['locked'] = true; unset($s);
$mgl = wanderer_model($gated, $signatures, $structures, 'Map', ['home' => ROOT, 'scope' => ROOT]);
check('pruned: nor in systems tied by a gate to one Wanderer users locked', [isset($pr($mgl)['hole:c-3']), isset($pr($mgl)['sig:s-o3']), isset($mgl['outside']['sig:s-o3'])], [false, false, true]);
check('chain: on the map', $m['scopeOnMap'], true);
check('chain: a system reached by a gate only is solo, as on the whole chain', [isset($m['solo']['s-k']), isset($whole['solo']['s-k'])], [true, true]);
$lone = wanderer_model($systems, $signatures, $structures, 'Map', ['scope' => LONE]);
check('root with no connection: its signatures come in all the same (not solo)', [$lone['component'], array_keys($lone['sigs']), $lone['holes'], isset($lone['solo']['s-h'])], [[LONE], ['s-h'], [], false]);
$off = wanderer_model($systems, $signatures, $structures, 'Map', ['scope' => 31000700]);
check('root not on the map: nothing in its chain', [$off['scopeOnMap'], $off['component'], $off['holes'], $off['sigs']], [false, [], [], []]);

// ---- Import: the plan ----
function maprow($kind, $key, array $ids, $origin = 'created', array $state = [], $missing = 0) {
    return ['kind' => $kind, 'key' => $key, 'ids' => $ids, 'origin' => $origin, 'quiet' => false, 'dismissed' => false, 'missing' => $missing, 'missingSince' => null, 'expiresAt' => null, 'state' => $state];
}
$tw = ['userDeleted' => null, 'notes' => [], 'structures' => [],
    'sigs' => [
        1 => ['id' => 1, 'signatureID' => 'abc123', 'systemID' => ROOT, 'type' => 'wormhole', 'name' => 'A'],
        2 => ['id' => 2, 'signatureID' => 'xyz789', 'systemID' => J2, 'type' => 'wormhole', 'name' => null],
        21 => ['id' => 21, 'signatureID' => 'ooo111', 'systemID' => O1, 'type' => 'wormhole', 'name' => null],
        22 => ['id' => 22, 'signatureID' => 'ppp222', 'systemID' => O2, 'type' => 'wormhole', 'name' => null],
        23 => ['id' => 23, 'signatureID' => 'gas002', 'systemID' => O1, 'type' => 'gas', 'name' => null],
        31 => ['id' => 31, 'signatureID' => 'lgc111', 'systemID' => ROOT, 'type' => 'wormhole', 'name' => null],
        32 => ['id' => 32, 'signatureID' => null, 'systemID' => null, 'type' => 'wormhole', 'name' => null],
    ],
    'holes' => [10 => ['id' => 10, 'initialID' => 1, 'secondaryID' => 2, 'type' => 'N062', 'parent' => 'initial', 'life' => 'stable', 'mass' => 'destab'],
        30 => ['id' => 30, 'initialID' => 21, 'secondaryID' => 22, 'type' => 'D382', 'parent' => 'initial', 'life' => 'stable', 'mass' => 'stable'],
        33 => ['id' => 33, 'initialID' => 31, 'secondaryID' => 32, 'type' => '????', 'parent' => 'secondary', 'life' => 'stable', 'mass' => 'stable']]];
// what the link synced before the other chain left it (a hole closed): the hole O1 - O2 it created, a site it adopted
$mapping = ['hole:c-3' => maprow('hole', 'c-3', [30, 21, 22], 'created', $whole['holes']['c-3']['state']),
    'sig:s-o3' => maprow('sig', 's-o3', [23], 'adopted', $whole['sigs']['s-o3']['state'])];
$plan = wanderer_plan($m, $mapping, $tw, ['scope' => ROOT, 'now' => time()]);
check('left the chain: what the sync created goes as one gone from Wanderer (missing first)', opsOf($plan, 'hole', 'c-3'), ['miss>delete']);
check('left the chain: what it adopted goes too (pruned, #226)', opsOf($plan, 'sig', 's-o3'), ['miss>delete']);
$mapping2 = array_map(function ($r) { $r['missing'] = 1; $r['missingSince'] = time() - 600; return $r; }, $mapping);
$plan2 = wanderer_plan($m, $mapping2, $tw, ['scope' => ROOT, 'now' => time()]);
check('left the chain, next run: both removed', [opsOf($plan2, 'hole', 'c-3'), opsOf($plan2, 'sig', 's-o3')], [['delete>delete'], ['delete>delete']]);
check('both ways, left the chain: removed as well (pruned on both sides, #226)', [opsOf(wanderer_plan($m, $mapping, $tw, ['scope' => ROOT, 'both' => true, 'now' => time()]), 'hole', 'c-3'),
    opsOf(wanderer_plan($m, $mapping2, $tw, ['scope' => ROOT, 'both' => true, 'now' => time()]), 'hole', 'c-3')], [['miss>delete'], ['delete>delete']]);
// a big share of what the link keeps pruned at once: held as on the whole chain (WANDERER_HOLD_*)
$sigsMany = $signatures; $twMany = $tw; $mapMany = $mapping2;
for ($i = 4; $i <= 7; $i++) {
    $sigsMany['data'][] = wsig('s-o' . $i, O1, 'REL-00' . $i, 'Relic Site');
    $twMany['sigs'][20 + $i] = ['id' => 20 + $i, 'signatureID' => 'rel00' . $i, 'systemID' => O1, 'type' => 'relic', 'name' => null];
    $mapMany['sig:s-o' . $i] = array_merge(maprow('sig', 's-o' . $i, [20 + $i], 'adopted', [], 1), ['missingSince' => time() - 60]);
}
$mapMany = array_map(function ($r) { $r['missingSince'] = time() - 60; return $r; }, $mapMany);
$mMany = wanderer_model($systems, $sigsMany, $structures, 'Map', ['home' => ROOT, 'scope' => ROOT]);
$pMany = wanderer_plan($mMany, $mapMany, $twMany, ['scope' => ROOT, 'now' => time()]);
check('pruned, a big share: held (nothing removed yet)', [array_column(array_filter($pMany, function ($a) { return $a['op'] === 'hold'; }), 'key'), opsOf($pMany, 'sig', 's-o4')], [['share'], ['miss>delete']]);
// both ways, the push took a signature off the map as solo in the same run (its connection gone, no push cut, an import
// hold): in a pruned system it is removed from Tripwire, not let go of
$goneRow = ['sig:gone1' => array_merge(maprow('sig', 'gone1', [23], 'adopted', ['sig' => 'GAS-002'], 1), ['missingSince' => time() - 600]),
    'hole:c-3' => maprow('hole', 'c-3', [30, 21, 22], 'created', $whole['holes']['c-3']['state'])];
check('both ways, solo-removed by the push in a pruned system: removed, not let go of; in the chain\'s system: let go of',
    [opsOf(wanderer_plan($m, $goneRow, $tw, ['scope' => ROOT, 'both' => true, 'soloRemoved' => ['gone1' => true], 'now' => time()]), 'sig', 'gone1'),
     opsOf(wanderer_plan($m, ['sig:gone2' => maprow('sig', 'gone2', [2], 'adopted', [], 1)], $tw, ['scope' => ROOT, 'both' => true, 'soloRemoved' => ['gone2' => true], 'now' => time()]), 'sig', 'gone2')],
    [['delete>delete'], ['forget']]);
// a site in a system gone from the map altogether (Wanderer's clean-up of the system a cut left with no connection):
// removed, as pruned; not the mask's home
$twGone = $tw; $twGone['sigs'][51] = ['id' => 51, 'signatureID' => 'rel777', 'systemID' => 31000777, 'type' => 'relic', 'name' => null];
$offRow = ['sig:s-off' => array_merge(maprow('sig', 's-off', [51], 'adopted', ['sig' => 'REL-777'], 1), ['missingSince' => time() - 600])];
$mHome = $m; $mHome['maskHome'] = 31000777;
check('a site in a system gone from the map: removed (the map decides); in the mask\'s home: let go of',
    [opsOf(wanderer_plan($m, $offRow, $twGone, ['scope' => ROOT, 'now' => time()]), 'sig', 's-off'), opsOf(wanderer_plan($mHome, $offRow, $twGone, ['scope' => ROOT, 'now' => time()]), 'sig', 's-off'),
     opsOf(wanderer_plan($m, $offRow, $twGone, ['now' => time()]), 'sig', 's-off')], [['delete>delete'], ['forget'], ['forget']]);
// not pruned (in a system Wanderer users locked): let go of, never removed
check('left the chain into a locked system: let go of', [opsOf(wanderer_plan($ml, $mapping, $tw, ['scope' => ROOT, 'now' => time()]), 'hole', 'c-3'),
    opsOf(wanderer_plan($ml, $mapping2, $tw, ['scope' => ROOT, 'now' => time()]), 'sig', 's-o3')], [['miss'], ['forget']]);
// a site in a system left with no connection (solo): removed where the chain pruned it; let go of on the whole chain
$soloRow = ['sig:s-h' => maprow('sig', 's-h', [41], 'adopted', ['sig' => 'GAS-001'], 1)];
$twH = $tw; $twH['sigs'][41] = ['id' => 41, 'signatureID' => 'gas001', 'systemID' => LONE, 'type' => 'gas', 'name' => null];
$soloDis = ['sig:s-h' => array_merge($soloRow['sig:s-h'], ['dismissed' => true])];
check('solo system off the chain, a dismissed record: not kept forever (as on the whole chain)', opsOf(wanderer_plan($m, $soloDis, $twH, ['scope' => ROOT, 'now' => time()]), 'sig', 's-h') !== [], true);
check('solo system off the chain: its site removed (pruned); the whole chain lets go of it', [opsOf(wanderer_plan($m, $soloRow, $twH, ['scope' => ROOT, 'now' => time()]), 'sig', 's-h'),
    opsOf(wanderer_plan($whole, $soloRow, $twH, ['now' => time()]), 'sig', 's-h')], [['delete>delete'], ['forget']]);
// a dismissed record (a pilot deleted it in Tripwire, the map still has it) outside the chain, or with the root off the
// map: kept as it is, so the delete stays respected if that part comes back
$dis = ['hole:c-3' => array_merge(maprow('hole', 'c-3', [30, 21, 22], 'created', $whole['holes']['c-3']['state'], 1), ['dismissed' => true])];
check('dismissed, outside the chain: kept as it is', [opsOf(wanderer_plan($m, $dis, $tw, ['scope' => ROOT, 'now' => time()]), 'hole', 'c-3'),
    opsOf(wanderer_plan($m, $dis, $tw, ['scope' => ROOT, 'both' => true, 'now' => time()]), 'hole', 'c-3'),
    opsOf(wanderer_plan($off, $dis, $tw, ['scope' => 31000700, 'now' => time()]), 'hole', 'c-3')], [[], [], []]);
$planW = wanderer_plan($whole, $mapping, $tw, ['now' => time()]);
check('whole chain: the same mapping stays', [array_values(array_diff(opsOf($planW, 'hole', 'c-3'), ['update', 'rebase'])), array_values(array_diff(opsOf($planW, 'sig', 's-o3'), ['update', 'rebase']))], [[], []]);
check('chain: Tripwire\'s hole ROOT - J2 taken over', opsOf($plan, 'hole', 'c-1'), ['adopt']);
// an answer with no wormhole connection at all (Wanderer lists [] on its own errors): the chain can't be told, what the
// sync created or adopted outside the root is kept as it is (as the whole chain keeps its rows)
$noConns = $systems; $noConns['data']['connections'] = [];
$mn = wanderer_model($noConns, $signatures, $structures, 'Map', ['home' => ROOT, 'scope' => ROOT]);
check('no connection in the answer: unsure', [$mn['scopeUnsure'], $m['scopeUnsure']], [true, false]);
$mapS = ['sig:s-g' => maprow('sig', 's-g', [6], 'created', ['sig' => 'REL-001'])];
$twS = $tw; $twS['sigs'][6] = ['id' => 6, 'signatureID' => 'rel001', 'systemID' => J3, 'type' => 'relic', 'name' => null];
check('no connection in the answer: what the sync created outside kept as it is', opsOf(wanderer_plan($mn, $mapS, $twS, ['scope' => ROOT, 'now' => time()]), 'sig', 's-g'), []);
$mapS2 = array_map(function ($r) { $r['missing'] = 1; $r['missingSince'] = time() - 3600; return $r; }, $mapS);
check('no connection in the answer: also when missing already (not let go of, not removed)', opsOf(wanderer_plan($mn, $mapS2, $twS, ['scope' => ROOT, 'now' => time()]), 'sig', 's-g'), []);
$mapA = ['sig:s-g' => maprow('sig', 's-g', [6], 'adopted', ['sig' => 'REL-001'])];
check('no connection in the answer: what it adopted kept too', opsOf(wanderer_plan($mn, $mapA, $twS, ['scope' => ROOT, 'now' => time()]), 'sig', 's-g'), []);
// the root gone from the map: there is no chain to tell what left it: everything let go of, nothing removed
check('root off the map: missing first', opsOf(wanderer_plan($off, $mapping, $tw, ['scope' => 31000700, 'now' => time()]), 'hole', 'c-3'), ['miss']);
$planOff = wanderer_plan($off, $mapping2, $tw, ['scope' => 31000700, 'now' => time()]);
check('root off the map: then let go of, never removed', [opsOf($planOff, 'hole', 'c-3'), opsOf($planOff, 'sig', 's-o3')], [['forget'], ['forget']]);
// a lone wormhole signature a link for one system wrote (#223, '_scope'), not in the chain's model: let go of, never removed
$legacy = ['whsig:s-x' => maprow('whsig', 's-x', [33, 31, 32], 'created', ['sig' => 'LGC-111', '_scope' => ROOT])];
check('a #223 record the chain doesn\'t have: let go of (missing first), not removed', opsOf(wanderer_plan($m, $legacy, $tw, ['scope' => ROOT, 'now' => time()]), 'whsig', 's-x'), ['miss']);
check('... the same on the whole chain', opsOf(wanderer_plan($whole, $legacy, $tw, ['now' => time()]), 'whsig', 's-x'), ['miss']);
$twE = $tw; $twE['sigs'][5] = ['id' => 5, 'signatureID' => 'dat001', 'systemID' => ROOT, 'type' => 'data', 'name' => 'Unsecured Perimeter Amplifier'];
$keepRow = ['sig:s-e' => maprow('sig', 's-e', [5], 'created', ['_scope' => ROOT] + $m['sigs']['s-e']['state'])];
check('a #223 record the chain keeps as it is: rebased (its marker cleared)', opsOf(wanderer_plan($m, $keepRow, $twE, ['scope' => ROOT, 'now' => time()]), 'sig', 's-e'), ['rebase']);

// ---- Push ----
function sigRow($id, $sid, $sys, $type = 'wormhole', $name = null) {
    return ['id' => $id, 'signatureID' => $sid, 'systemID' => $sys, 'type' => $type, 'name' => $name, 'lifeLeft' => date('Y-m-d H:i:s', time() + 86400)];
}
function holeRow($id, $a, $b, $type = 'N062') { return ['id' => $id, 'initialID' => $a, 'secondaryID' => $b, 'type' => $type, 'parent' => 'initial', 'life' => 'stable', 'mass' => 'stable']; }
$twSigs = [1 => sigRow(1, 'abc123', ROOT, 'wormhole', 'A'), 2 => sigRow(2, 'xyz789', J2), 3 => sigRow(3, 'jjj333', J2, 'wormhole', 'AA'), 4 => sigRow(4, 'def456', J3),
    5 => sigRow(5, 'dat001', ROOT, 'data', 'Unsecured Perimeter Amplifier'), 6 => sigRow(6, 'rel001', J3, 'relic'),
    7 => sigRow(7, 'ooo111', O1), 8 => sigRow(8, 'ppp222', O2), 9 => sigRow(9, 'gas002', O1, 'gas'), 12 => sigRow(12, 'gat001', ROOT), 13 => sigRow(13, 'gat002', K1)];
$twHoles = [10 => holeRow(10, 1, 2), 11 => holeRow(11, 3, 4, 'H296'), 14 => holeRow(14, 7, 8, 'D382'), 15 => holeRow(15, 12, 13, 'GATE')];
$types = json_decode(file_get_contents(__DIR__ . '/../../api/wormhole-types.json'), true);
$comp = wanderer_scope_tw_component($twSigs, $twHoles, ROOT);
check('Tripwire\'s chain: the systems its holes reach (not a GATE a pilot drew)', array_keys($comp), [ROOT, J2, J3]);
check('Tripwire\'s chain: a side whose system isn\'t known doesn\'t count', array_keys(wanderer_scope_tw_component([1 => sigRow(1, 'a', ROOT), 2 => sigRow(2, 'b', null)], [9 => holeRow(9, 1, 2)], ROOT)), [ROOT]);
$desired = wanderer_push_desired($twSigs, $twHoles, $types, time());
$w = ['systems' => [], 'conns' => [], 'others' => [], 'links' => [], 'sigs' => [], 'sigsAt' => [], 'pos' => [], 'home' => null];
$sd = wanderer_scope_push_desired($desired, $comp, ROOT, $w);
check('push: the chain\'s connections and signatures', [array_keys($sd['conns']), array_keys($sd['sigs'])],
    [[$key(ROOT, J2), $key(J2, J3)], [ROOT . ':abc123', J2 . ':xyz789', J2 . ':jjj333', J3 . ':def456', ROOT . ':gat001', ROOT . ':dat001', J3 . ':rel001']]);
check('push: its systems, its chain names', [array_keys($sd['systems']), array_keys($sd['names'])], [[ROOT, J2, J3], [$key(ROOT, J2), $key(J2, J3)]]);
check('push: Tripwire rows of what is sent only', count($sd['tw']), 9);
check('push: a link out of the chain (a gate) not sent without a connection there', $sd['sigs'][ROOT . ':gat001']['state']['linked_system_id'], null);
check('push: links in the chain sent', $sd['sigs'][ROOT . ':abc123']['state']['linked_system_id'], J2);
$wk = $w; $wk['conns'][$key(ROOT, K1)] = ['id' => 'c-g', 'source' => ROOT, 'target' => K1, 'have' => []];
check('push: ... one along a connection the map has is', wanderer_scope_push_desired($desired, $comp, ROOT, $wk)['sigs'][ROOT . ':gat001']['state']['linked_system_id'], K1);
$out = wanderer_scope_push_outside($desired, $sd);
check('push: outside the chain', array_keys($out),
    ['conn:' . $key(O1, O2), 'conn:' . $key(ROOT, K1), 'sig:' . O1 . ':ooo111', 'sig:' . O2 . ':ppp222', 'sig:' . K1 . ':gat002', 'sig:' . O1 . ':gas002']);
$p = wanderer_push_plan($sd, [], $w, time(), ['scope' => ROOT]);
check('push: the chain added, its root locked', [array_values(array_filter(ops($p), function ($o) { return strpos($o, 'create') === 0; })),
    array_values(array_filter(array_map(function ($a) { return !empty($a['lock']) ? $a['key'] : null; }, $p)))],
    [['create sys ' . ROOT, 'create sys ' . J2, 'create sys ' . J3, 'create conn ' . $key(ROOT, J2), 'create conn ' . $key(J2, J3),
        'create sig ' . ROOT . ':abc123', 'create sig ' . J2 . ':xyz789', 'create sig ' . J2 . ':jjj333', 'create sig ' . J3 . ':def456', 'create sig ' . ROOT . ':gat001',
        'create sig ' . ROOT . ':dat001', 'create sig ' . J3 . ':rel001'],
        [(string) ROOT]]);
$lay = wanderer_push_layout($p, $sd, [], $w, ROOT, ['scope' => ROOT]);
$pos = [];
foreach ($lay as $a) if ($a['kind'] === 'sys' && isset($a['pos'])) $pos[(int) $a['key']] = $a['pos'];
ksort($pos);
check('push: the chain laid out, every system placed', array_keys($pos), [ROOT, J2, J3]);
// the root alone with its site (no hole): sent all the same, not solo
$alone = wanderer_scope_push_desired(wanderer_push_desired([5 => $twSigs[5]], [], $types, time()), [ROOT => true], ROOT, $w);
check('push: the root with no connection, its site sent', ops(wanderer_push_plan($alone, [], $w, time(), ['scope' => ROOT])), ['create sys ' . ROOT, 'create sig ' . ROOT . ':dat001']);
$bare = wanderer_scope_push_desired(wanderer_push_desired([], [], $types, time()), [ROOT => true], ROOT, $w);
check('push: the root with nothing at all: added', ops(wanderer_push_plan($bare, [], $w, time(), ['scope' => ROOT])), ['create sys ' . ROOT]);
check('whole chain: a bare system is not added (no solo systems)', ops(wanderer_push_plan(wanderer_push_desired([], [], $types, time()), [], $w, time())), []);
check('whole chain: nothing locked', array_column(wanderer_push_plan($desired, [], $w, time()), 'lock'), []);

// what left the chain (O1 - O2, still in Tripwire): removed from Wanderer where the push created it, let go of where
// it adopted it
function prow($kind, $key, $wid, $origin = 'created', array $state = [], $seen = true) {
    return ['kind' => $kind, 'key' => $key, 'wid' => $wid, 'origin' => $origin, 'seen' => $seen, 'attempts' => 0, 'missing' => 0, 'missingSince' => null, 'dismissed' => false, 'state' => $state];
}
$wFull = ['systems' => [ROOT => ['marked' => false, 'locked' => true], J2 => ['marked' => false, 'locked' => false], J3 => ['marked' => false, 'locked' => false],
        O1 => ['marked' => false, 'locked' => false], O2 => ['marked' => false, 'locked' => false]],
    'conns' => [$key(ROOT, J2) => ['id' => 'c-1', 'source' => ROOT, 'target' => J2, 'have' => []], $key(J2, J3) => ['id' => 'c-2', 'source' => J2, 'target' => J3, 'have' => []],
        $key(O1, O2) => ['id' => 'c-3', 'source' => O1, 'target' => O2, 'have' => []]],
    'others' => [], 'links' => [ROOT => 1, J2 => 2, J3 => 1, O1 => 1, O2 => 1],
    'sigs' => [O1 . ':ooo111' => ['id' => 'w-o1', 'have' => []], O1 . ':gas002' => ['id' => 'w-gas', 'have' => []]], 'sigsAt' => [O1 => 2],
    'pos' => [ROOT => [0, 0], J2 => [210, 0], J3 => [420, 0], O1 => [0, 300], O2 => [210, 300]], 'home' => null];
$pmap = ['conn:' . $key(O1, O2) => prow('conn', $key(O1, O2), 'c-3'), 'sig:' . O1 . ':ooo111' => prow('sig', O1 . ':ooo111', 'w-o1'),
    'sig:' . O1 . ':gas002' => prow('sig', O1 . ':gas002', 'w-gas', 'adopted'), 'sys:' . O1 => prow('sys', (string) O1, '', 'created', ['x' => 0, 'y' => 300, 'r' => ROOT]),
    'sys:' . O2 => prow('sys', (string) O2, '', 'adopted')];
$po = wanderer_push_plan($sd, $pmap, $wFull, time(), ['scope' => ROOT, 'outside' => $out]);
check('pruned: its systems missing first, what is in them waits', [opsOf($po, 'sys', O1), opsOf($po, 'sys', O2), opsOf($po, 'conn', $key(O1, O2)), opsOf($po, 'sig', O1 . ':ooo111'), opsOf($po, 'sig', O1 . ':gas002')],
    [['miss'], ['miss'], [], [], []]);
// (the records of the chain itself, so what is pruned is no big share of what the push keeps)
$chainRows = [];
foreach ([ROOT, J2, J3] as $id) $chainRows['sys:' . $id] = prow('sys', (string) $id, '');
for ($i = 0; $i < 12; $i++) $chainRows['sig:' . ROOT . ':k' . $i] = array_merge(prow('sig', ROOT . ':k' . $i, 'w-k' . $i), ['dismissed' => false]);
$pmap2 = $chainRows + $pmap; $pmap2['sys:' . O1]['missing'] = 1; $pmap2['sys:' . O2]['missing'] = 1;
$po2 = wanderer_push_plan($sd, $pmap2, $wFull, time(), ['scope' => ROOT, 'outside' => $out]);
check('pruned, next run: the systems removed (also one Wanderer users added), with their connection and signatures (also one the push adopted)',
    [opsOf($po2, 'sys', O1), opsOf($po2, 'sys', O2), opsOf($po2, 'conn', $key(O1, O2)), opsOf($po2, 'sig', O1 . ':ooo111'), opsOf($po2, 'sig', O1 . ':gas002')],
    [['delete'], ['delete'], ['delete'], ['delete'], ['delete']]);
check('pruned: removals in order, signatures and connections before their systems', array_values(array_filter(ops($po2), function ($o) { return strpos($o, 'delete') === 0 && strpos($o, ':k') === false; })),
    ['delete sig ' . O1 . ':ooo111', 'delete sig ' . O1 . ':gas002', 'delete conn ' . $key(O1, O2), 'delete sys ' . O1, 'delete sys ' . O2]);
$wUser = $wFull; $wUser['sigs'][O1 . ':usr777'] = ['id' => 'w-usr', 'have' => []];
check('pruned: a signature Wanderer users added there goes with it', opsOf(wanderer_push_plan($sd, $pmap2, $wUser, time(), ['scope' => ROOT, 'outside' => $out]), 'sig', O1 . ':usr777'), ['delete']);
$wUser2 = $wUser; $wUser2['sigs'][O1 . ':usr888'] = ['id' => 'w-usr2', 'have' => []]; $wUser2['sigsAt'][O1] = 4;
check('pruned: all the signatures there count for the big-share hold (also ones Tripwire can\'t read)', opsOf(wanderer_push_plan($sd, $pmap2, $wUser2, time(), ['scope' => ROOT, 'outside' => $out]), 'sys', O1), ['miss']);
$pb = wanderer_push_plan($sd, $pmap2, $wFull, time(), ['scope' => ROOT, 'outside' => $out, 'both' => true]);
check('both ways, pruned: waits while Tripwire still has something of it (the import removes that first)', [opsOf($pb, 'sys', O1), opsOf($pb, 'sys', O2), opsOf($pb, 'conn', $key(O1, O2))], [['miss'], ['miss'], []]);
$pb2 = wanderer_push_plan($sd, $pmap2, $wFull, time(), ['scope' => ROOT, 'outside' => [], 'both' => true]);
check('both ways, pruned: then removed, with what Tripwire no longer has', [opsOf($pb2, 'sys', O1), opsOf($pb2, 'sys', O2), opsOf($pb2, 'conn', $key(O1, O2))], [['delete'], ['delete'], ['delete']]);
// guards: the mask's home, a system Wanderer users locked, one still connected to another chain
$wLock = $wFull; $wLock['systems'][O2]['locked'] = true;
$pl = wanderer_push_plan($sd, $pmap2, $wLock, time(), ['scope' => ROOT, 'outside' => $out]);
check('not pruned: connected to a system Wanderer users locked (whole part kept, its records let go of)', [opsOf($pl, 'sys', O1), opsOf($pl, 'sys', O2), opsOf($pl, 'conn', $key(O1, O2)), opsOf($pl, 'sig', O1 . ':ooo111')],
    [['forget'], ['forget'], ['forget'], ['forget']]);
$ph = wanderer_push_plan($sd, $pmap2, $wFull, time(), ['scope' => ROOT, 'outside' => $out, 'home' => O2]);
check('not pruned: connected to the mask\'s home', [opsOf($ph, 'sys', O1), opsOf($ph, 'conn', $key(O1, O2))], [['forget'], ['forget']]);
$wOther = $wFull; $wOther['systems'][31000900] = ['marked' => false, 'locked' => false]; $wOther['conns'][$key(O2, 31000900)] = ['id' => 'c-x', 'source' => O2, 'target' => 31000900, 'have' => []];
check('not pruned: still connected to another chain (a system the push has no record of)', opsOf(wanderer_push_plan($sd, $pmap2, $wOther, time(), ['scope' => ROOT, 'outside' => $out]), 'sys', O1), ['forget']);
$wGate = $wFull; $wGate['systems'][K1] = ['marked' => false, 'locked' => false]; $wGate['others'][$key(O2, K1)] = ['id' => 'g-1'];
check('not pruned: still connected by a gate', opsOf(wanderer_push_plan($sd, $pmap2, $wGate, time(), ['scope' => ROOT, 'outside' => $out]), 'sys', O1), ['forget']);
// a big share of what the push keeps: held as the import's removals are (WANDERER_HOLD_RUNS snapshots over WANDERER_HOLD_SECONDS)
$big = $pmap; $big['sys:' . O1]['missing'] = 1; $big['sys:' . O2]['missing'] = 1; for ($i = 0; $i < 4; $i++) { $id = 31000510 + $i; $big['sys:' . $id] = array_merge(prow('sys', (string) $id, ''), ['missing' => 1, 'missingSince' => time() - 60]); }
$wBig = $wFull; for ($i = 0; $i < 4; $i++) $wBig['systems'][31000510 + $i] = ['marked' => false, 'locked' => false];
$pBig = wanderer_push_plan($sd, $big, $wBig, time(), ['scope' => ROOT, 'outside' => $out]);
check('pruned, a big share: held (missing again), told (pruneHeld: the systems held)', [opsOf($pBig, 'sys', O1), max(array_map(function ($a) { return (int) ($a['pruneHeld'] ?? 0); }, $pBig))], [['miss'], 6]);
$pBigBoth = wanderer_push_plan($sd, $big, $wBig, time(), ['scope' => ROOT, 'outside' => $out, 'both' => true]);
$o1 = array_values(array_filter($pBigBoth, function ($a) { return $a['kind'] === 'sys' && (string) $a['key'] === (string) O1; }));
check('both ways, a system waiting for the import: not told as held (the others are)', [opsOf($pBigBoth, 'sys', O1), isset($o1[0]['pruneHeld']), max(array_map(function ($a) { return (int) ($a['pruneHeld'] ?? 0); }, $pBigBoth))], [['miss'], false, 6]);
check('status: the push\'s prune hold told, after the other problems', [wanderer_push_problem(false, 0, 0, 6), wanderer_push_problem(false, 0, 0, 0), strpos(wanderer_push_problem(false, 2, 0, 6), '2 change(s)') === 0],
    ['6 system(s) fell off the chain; removing them from the map only once that stays so for ' . WANDERER_HOLD_RUNS . ' checks and ' . (WANDERER_HOLD_SECONDS / 60) . ' minutes (many at once)', '', true]);
$bigOld = array_map(function ($r) { if ($r['kind'] === 'sys') { $r['missing'] = WANDERER_HOLD_RUNS; $r['missingSince'] = time() - WANDERER_HOLD_SECONDS - 60; } return $r; }, $big);
check('pruned, a big share: removed once missing long enough', opsOf(wanderer_push_plan($sd, $bigOld, $wBig, time(), ['scope' => ROOT, 'outside' => $out]), 'sys', O1), ['delete']);
// with a partial answer (no connections listed): what is outside waits, nothing forgotten or removed
$wNo = $wFull; $wNo['conns'] = []; $wNo['others'] = [];
$pn = wanderer_push_plan($sd, $pmap2, $wNo, time(), ['scope' => ROOT, 'outside' => $out]);
$wGates = $wFull; $wGates['conns'] = []; $wGates['others'] = [$key(O1, O2) => ['id' => 'g-9']];
$pg = wanderer_push_plan($sd, $pmap2, $wGates, time(), ['scope' => ROOT, 'outside' => $out]);
check('no wormhole connection listed (gates only, unsure): nothing pruned', [opsOf($pg, 'sys', O1), opsOf($pg, 'conn', $key(O1, O2))], [[], []]);
check('no connections listed: outside rows wait, nothing pruned', [opsOf($pn, 'conn', $key(O1, O2)), opsOf($pn, 'sig', O1 . ':ooo111'), opsOf($pn, 'sys', O1)], [[], [], []]);
// a connection a Wanderer user deleted that Tripwire still has (dismissed): a cut for the push
check('cut: a dismissed connection record', wanderer_scope_cut(['conn:a' => ['kind' => 'conn', 'key' => $key(J2, J3), 'dismissed' => true, 'seen' => true], 'conn:b' => ['kind' => 'conn', 'key' => $key(ROOT, J2), 'dismissed' => false]]), [$key(J2, J3) => true]);
check('cut: not a connection Wanderer refused (dismissed after its attempts, never seen)', wanderer_scope_cut(['conn:a' => ['kind' => 'conn', 'key' => $key(J2, J3), 'dismissed' => true, 'seen' => false]]), []);
check('cut: not one at end of life in Tripwire (Wanderer removes those on its own)', wanderer_scope_cut(['conn:a' => ['kind' => 'conn', 'key' => $key(J2, J3), 'dismissed' => true, 'seen' => true, 'state' => ['time_status' => 1]],
    'conn:b' => ['kind' => 'conn', 'key' => $key(ROOT, J2), 'dismissed' => true, 'seen' => true, 'state' => ['time_status' => 0]]]), [$key(ROOT, J2) => true]);
$cutRow = ['conn:a' => ['kind' => 'conn', 'key' => $key(J2, J3), 'dismissed' => true, 'seen' => true, 'state' => ['time_status' => 0]]];
$cutSigs = [1 => ['id' => 1, 'systemID' => J2, 'lifeTime' => date('Y-m-d H:i:s', time() - 3600)], 2 => ['id' => 2, 'systemID' => J3, 'lifeTime' => date('Y-m-d H:i:s', time() - 3600)]];
$cutOld = [1 => ['id' => 1, 'systemID' => J2, 'lifeTime' => date('Y-m-d H:i:s', time() - WANDERER_SCOPE_CUT_AGE - 60)], 2 => ['id' => 2, 'systemID' => J3, 'lifeTime' => date('Y-m-d H:i:s', time() - WANDERER_SCOPE_CUT_AGE - 60)]];
$cutHoles = [5 => ['id' => 5, 'initialID' => 1, 'secondaryID' => 2]];
check('cut: a young hole\'s connection is a cut; not an old one\'s (Wanderer\'s own clean-up removes those after about a day)',
    [wanderer_scope_cut($cutRow, [], $cutSigs, $cutHoles), wanderer_scope_cut($cutRow, [], $cutOld, $cutHoles)], [[$key(J2, J3) => true], []]);
$cutAged = [1 => ['id' => 1, 'systemID' => J2, 'lifeTime' => date('Y-m-d H:i:s', time() - 30 * 3600)], 2 => ['id' => 2, 'systemID' => J3, 'lifeTime' => date('Y-m-d H:i:s', time() - 30 * 3600)]];
$cutRowThen = ['conn:a' => array_merge($cutRow['conn:a'], ['missingSince' => time() - 25 * 3600])];
check('cut: one honoured (the hole 5 h old when it went) stays so as the hole ages; one gone at 22 h old is no cut',
    [wanderer_scope_cut($cutRowThen, [], $cutAged, $cutHoles), wanderer_scope_cut(['conn:a' => array_merge($cutRow['conn:a'], ['missingSince' => time() - 8 * 3600])], [], $cutAged, $cutHoles)], [[$key(J2, J3) => true], []]);
check('cut: not a new hole between the same systems, made after the connection went', wanderer_scope_cut(['conn:a' => array_merge($cutRow['conn:a'], ['missingSince' => time() - 7200])], [], $cutSigs, $cutHoles), []);
check('cut: not once a Wanderer user drew it again', wanderer_scope_cut(['conn:a' => ['kind' => 'conn', 'key' => $key(J2, J3), 'dismissed' => true, 'seen' => true]], ['conns' => [$key(J2, J3) => ['id' => 'c-2']]]), []);
check('cut: Tripwire\'s chain stops there', array_keys(wanderer_scope_tw_component($twSigs, $twHoles, ROOT, [$key(J2, J3) => true])), [ROOT, J2]);
$pdis = ['conn:' . $key(O1, O2) => array_merge(prow('conn', $key(O1, O2), 'c-3'), ['dismissed' => true])];
check('dismissed push record outside the chain: kept as it is (a Wanderer user\'s delete stays respected)', [opsOf(wanderer_push_plan($sd, $pdis, $wFull, time(), ['scope' => ROOT, 'outside' => $out]), 'conn', $key(O1, O2)),
    opsOf(wanderer_push_plan($sd, $pdis, $wFull, time(), ['scope' => ROOT, 'outside' => $out, 'both' => true]), 'conn', $key(O1, O2))], [[], []]);
$wBare = $wFull; unset($wBare['conns'][$key(O1, O2)]); $wBare['sigs'] = []; $wBare['sigsAt'] = []; $wBare['links'][O1] = 0;
check('left the chain, bare: the system the push created missing first (then removed)',
    opsOf(wanderer_push_plan($sd, ['sys:' . O1 => prow('sys', (string) O1, '', 'created', ['x' => 0, 'y' => 300, 'r' => ROOT])], $wBare, time(), ['scope' => ROOT, 'outside' => $out]), 'sys', O1), ['miss']);
check('left the chain, bare: the mask\'s home kept on the map (as on the whole chain)',
    opsOf(wanderer_push_plan($sd, ['sys:' . O1 => prow('sys', (string) O1, '', 'created', ['x' => 0, 'y' => 300, 'r' => ROOT])], $wBare, time(), ['scope' => ROOT, 'outside' => $out, 'home' => O1]), 'sys', O1), []);
$pW = wanderer_push_plan($desired, $pmap, $wFull, time());
check('whole chain: the same rows stay', [array_values(array_diff(opsOf($pW, 'conn', $key(O1, O2)), ['update', 'rebase'])), array_values(array_diff(opsOf($pW, 'sig', O1 . ':ooo111'), ['update', 'rebase']))], [[], []]);
$pmapGone = ['sig:' . O1 . ':old999' => prow('sig', O1 . ':old999', 'w-old', 'adopted')];
$wGone = $wFull; $wGone['sigs'][O1 . ':old999'] = ['id' => 'w-old', 'have' => []];
check('outside the chain and gone from Tripwire: as on the whole chain (removed, also one it adopted)', opsOf(wanderer_push_plan($sd, $pmapGone, $wGone, time(), ['scope' => ROOT, 'outside' => $out]), 'sig', O1 . ':old999'), ['delete']);

// a POST whose link leads out of the chain along no connection: the link left out (Wanderer would add the connection)
$adopt = function ($sys, $linked, $have = []) {
    return ['op' => 'adopt', 'kind' => 'sig', 'key' => $sys . ':x', 'obj' => ['key' => $sys . ':x', 'systemID' => $sys, 'state' => ['eve_id' => 'X', 'linked_system_id' => $linked]], 'have' => $have];
};
$pa = wanderer_scope_push_actions([$adopt(ROOT, K1), $adopt(ROOT, null, ['linked_system_id' => K1]), $adopt(ROOT, J2), $adopt(ROOT, null)], $comp, $w);
check('POST: a link out of the chain (Tripwire\'s, or Wanderer\'s sent back) left out; one in the chain, or none, sent', array_map(function ($a) { return !empty($a['nolink']); }, $pa), [true, true, false, false]);
check('POST: ... out of the chain along a connection the map has: sent', empty(wanderer_scope_push_actions([$adopt(ROOT, K1)], $comp, $wk)[0]['nolink']), true);

// the root's lock: once, for a root the push added, on the map and not locked
$sdF = wanderer_scope_push_desired($desired, $comp, ROOT, $wFull);
$rmap = ['sys:' . ROOT => prow('sys', (string) ROOT, '', 'created', ['x' => 0, 'y' => 0, 'r' => ROOT, 'added' => true])];
$unlockedW = $wFull; $unlockedW['systems'][ROOT]['locked'] = false;
check('lock: the root on the map, unlocked', in_array('lock sys ' . ROOT, ops(wanderer_push_plan($sdF, $rmap, $unlockedW, time(), ['scope' => ROOT])), true), true);
check('lock: not when locked on the map already', in_array('lock sys ' . ROOT, ops(wanderer_push_plan($sdF, $rmap, $wFull, time(), ['scope' => ROOT])), true), false);
$once = $rmap; $once['sys:' . ROOT]['state']['locked'] = true;
check('lock: not again once a Wanderer user unlocked it', in_array('lock sys ' . ROOT, ops(wanderer_push_plan($sdF, $once, $unlockedW, time(), ['scope' => ROOT])), true), false);
$adoptRun = ops(wanderer_push_plan($sdF, [], $unlockedW, time(), ['scope' => ROOT]));
check('lock: a root Wanderer users had, unlocked: locked in the run that adopts it', [in_array('adopt sys ' . ROOT, $adoptRun, true), in_array('lock sys ' . ROOT, $adoptRun, true)], [true, true]);
check('lock: only the root, not the rest of the chain', array_values(array_filter($adoptRun, function ($o) { return strpos($o, 'lock') === 0; })), ['lock sys ' . ROOT]);
check('lock: not one they locked', in_array('lock sys ' . ROOT, ops(wanderer_push_plan($sdF, [], $wFull, time(), ['scope' => ROOT])), true), false);
check('lock: never for a whole-chain link', in_array('lock sys ' . ROOT, ops(wanderer_push_plan($desired, $rmap, $unlockedW, time())), true), false);

// the root moved, or back to the whole chain: the old root the push locked unlocked, then let go of (never removed)
$lmap = ['sys:' . LONE => prow('sys', (string) LONE, '', 'created', ['x' => 0, 'y' => 0, 'r' => LONE, 'added' => true, 'locked' => true])];
$lw = $wFull; $lw['systems'][LONE] = ['marked' => true, 'locked' => true]; $lw['pos'][LONE] = [600, 600];
check('root moved: the old one unlocked', opsOf(wanderer_push_plan($sdF, $lmap, $lw, time(), ['scope' => ROOT]), 'sys', LONE), ['unlock']);
check('back to the whole chain: unlocked as well', opsOf(wanderer_push_plan($desired, $lmap, $lw, time()), 'sys', LONE), ['unlock']);
$lmapD = $lmap + ['sig:' . LONE . ':gas001' => array_merge(prow('sig', LONE . ':gas001', 'w-gas1'), ['dismissed' => true])];
$dGas = wanderer_push_desired([41 => sigRow(41, 'gas001', LONE, 'gas')], [], $types, time());
check('root moved: a dismissed signature record in the old root kept (a Wanderer user\'s delete stays respected)',
    [opsOf(wanderer_push_plan($dGas, $lmapD, $lw, time()), 'sig', LONE . ':gas001'), opsOf(wanderer_push_plan($sdF, $lmapD, $lw, time(), ['scope' => ROOT, 'outside' => ['sig:' . LONE . ':gas001' => true]]), 'sig', LONE . ':gas001')], [[], []]);

// a map that held only the root, now with no system at all: the root added again (a whole-chain link holds)
$emptyW = ['systems' => [], 'conns' => [], 'others' => [], 'links' => [], 'sigs' => [], 'sigsAt' => [], 'pos' => [], 'home' => null];
$seenMap = ['sys:' . ROOT => prow('sys', (string) ROOT, '', 'created', ['added' => true, 'locked' => true]), 'sig:' . ROOT . ':dat001' => prow('sig', ROOT . ':dat001', 'w-a')];
$ep = wanderer_push_plan($alone, $seenMap, $emptyW, time(), ['scope' => ROOT]);
check('empty map: only the root added again, locked', [ops($ep), $ep[0]['lock'] ?? false], [['create sys ' . ROOT], true]);
check('empty map, whole chain: held', ops(wanderer_push_plan($desired, $seenMap, $emptyW, time())), ['hold map empty']);
$theirs = ['sys:' . ROOT => prow('sys', (string) ROOT, '', 'adopted', [])] + $seenMap;
check('empty map, a root Wanderer users had locked: added again, not locked', wanderer_push_plan($alone, $theirs, $emptyW, time(), ['scope' => ROOT])[0]['lock'] ?? false, false);
// the layout keeps the root's lock record
$wm = ['systems' => [ROOT => ['marked' => false, 'locked' => true]], 'conns' => [], 'others' => [], 'links' => [], 'sigs' => [], 'sigsAt' => [], 'pos' => [ROOT => [999, 999]], 'home' => null];
$mv = wanderer_push_layout([], $bare, ['sys:' . ROOT => prow('sys', (string) ROOT, '', 'created', ['x' => 999, 'y' => 999, 'r' => ROOT, 'locked' => true, 'added' => true])], $wm, ROOT, ['scope' => ROOT]);
check('layout: the root keeps its lock record', array_map(function ($a) { return array_intersect_key($a['state'] ?? [], ['added' => 1, 'locked' => 1]); }, $mv), array_fill(0, count($mv), ['added' => true, 'locked' => true]));

echo ($failures ? "FAILED $failures of $count\n" : "OK $count checks\n");
exit($failures ? 1 : 0);
