<?php
// Fork-owned: the pure part of the Wanderer push, Tripwire -> Wanderer (wanderer/push_model.php): Tripwire rows -> what
// the Wanderer map should have, the Wanderer snapshot index, and the plan (create, adopt, update, removals, what Wanderer
// users deleted, systems). No database, no network.
//   docker compose -f docker-compose.dev.yml exec -T app php wanderer/tests/wanderer_push_model_test.php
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

const HOME = 31000100;   // the mask's home
const J2 = 31000200;
const J3 = 31000300;
const JITA = 30000142;
$now = strtotime('2026-12-06 12:00:00');
$types = json_decode(file_get_contents(__DIR__ . '/../../api/wormhole-types.json'), true);

// ---- Helpers ----
check('eve id', wanderer_push_eve_id('abc123'), 'ABC-123');
check('eve id of a partial id', wanderer_push_eve_id('abc'), null);
check('eve id of blank', wanderer_push_eve_id('???'), null);
check('real system: w-space', wanderer_push_real_system(J2), true);
check('real system: a class index is not one', wanderer_push_real_system(5), false);
check('size: frigate hole', wanderer_push_ship_size('E004', $types), 0);
check('size: H296 (capital)', wanderer_push_ship_size('H296', $types), 4);
check('size: N062 (large)', wanderer_push_ship_size('N062', $types), 2);
check('size: dummy MED', wanderer_push_ship_size('MED', $types), 1);
check('size: unknown', wanderer_push_ship_size('????', $types), null);
check('size: K162 says nothing', wanderer_push_ship_size('K162', $types), null);
check('time: stable, the band that covers its life left (Wanderer would turn "normal" EOL after 24 h)', array_map(function ($h) use ($now) {
    return wanderer_push_time_status('stable', date('Y-m-d H:i:s', $now + (int) ($h * 3600)), $now); }, [40, 24.5, 20, 16, 5, 4.5, 1]), [6, 6, 5, 4, 4, 3, 3]);
check('time: stable, life left not known', wanderer_push_time_status('stable', null, $now), 0);
check('time: EOL with hours left', wanderer_push_time_status('critical', date('Y-m-d H:i:s', $now + 3 * 3600), $now), 2);
check('time: EOL under an hour', wanderer_push_time_status('critical', date('Y-m-d H:i:s', $now + 1800), $now), 1);
check('mass', [wanderer_push_mass_status('stable'), wanderer_push_mass_status('destab'), wanderer_push_mass_status('critical')], [0, 1, 2]);
check('dest of a class index', [wanderer_push_dest(5), wanderer_push_dest(1), wanderer_push_dest(11)], ['c3', 'ls', null]);

// ---- Tripwire rows -> desired ----
function sigRow($id, $sid, $sys, $type = 'wormhole', $name = null, $left = '2026-12-07 00:00:00') {
    return ['id' => $id, 'signatureID' => $sid, 'systemID' => $sys, 'type' => $type, 'name' => $name, 'lifeLeft' => $left];
}
$sigs = [
    1 => sigRow(1, 'abc123', HOME, 'wormhole', 'A'), 2 => sigRow(2, 'xyz789', J2),            // home -> J2, N062 scanned at home
    3 => sigRow(3, 'def456', J2), 4 => sigRow(4, 'ghi111', J3),                               // J2 -> J3, a K162 at J2 (type on the J3 side)
    5 => sigRow(5, 'jkl222', HOME), 6 => sigRow(6, '???', 5),                                // home -> a C3 not visited yet
    7 => sigRow(7, 'mno333', HOME, 'data', 'Unsecured Perimeter Amplifier'),                 // a data site
    8 => sigRow(8, '???', HOME, 'unknown'),                                                  // not scanned: no ID yet
    9 => sigRow(9, 'pqr444', HOME), 10 => sigRow(10, 'stu555', J2),                         // a second hole home -> J2
];
$holes = [
    1 => ['id' => 1, 'initialID' => 1, 'secondaryID' => 2, 'type' => 'N062', 'parent' => 'initial', 'life' => 'stable', 'mass' => 'destab'],
    2 => ['id' => 2, 'initialID' => 3, 'secondaryID' => 4, 'type' => 'H296', 'parent' => 'secondary', 'life' => 'critical', 'mass' => 'stable'],
    3 => ['id' => 3, 'initialID' => 5, 'secondaryID' => 6, 'type' => 'D845', 'parent' => 'initial', 'life' => 'stable', 'mass' => 'stable'],
    4 => ['id' => 4, 'initialID' => 9, 'secondaryID' => 10, 'type' => '????', 'parent' => null, 'life' => 'stable', 'mass' => 'critical'],
];
$sigs[3]['lifeLeft'] = $sigs[4]['lifeLeft'] = date('Y-m-d H:i:s', $now + 2 * 3600);
$d = wanderer_push_desired($sigs, $holes, $types, $now);

check('connections: one per pair of known systems', array_keys($d['conns']), [HOME . ':' . J2, J2 . ':' . J3]);
check('a hole: source is the side it was scanned, its state', $d['conns'][HOME . ':' . J2], ['key' => HOME . ':' . J2, 'source' => HOME, 'target' => J2,
    'state' => ['mass_status' => 1, 'time_status' => 4, 'ship_size_type' => 2, 'wormhole_type' => 'N062']]);
check('a hole whose type is on the secondary side: source is that side; EOL', $d['conns'][J2 . ':' . J3], ['key' => J2 . ':' . J3, 'source' => J3, 'target' => J2,
    'state' => ['mass_status' => 0, 'time_status' => 2, 'ship_size_type' => 4, 'wormhole_type' => 'H296']]);
check('systems the chain stands on', array_keys($d['systems']), [HOME, J2, J3]);
check('real type on its side, linked to the other', $d['sigs'][HOME . ':abc123']['state'], ['eve_id' => 'ABC-123', 'kind' => 'Cosmic Signature', 'group' => 'Wormhole',
    'name' => '', 'type' => 'N062', 'description' => 'A', 'linked_system_id' => J2, 'custom_info' => null, 'temporary_name' => 'A']);
check('K162 on the far side', $d['sigs'][J2 . ':xyz789']['state']['type'], 'K162');
check('the secondary side has the type when the parent says so', [$d['sigs'][J2 . ':def456']['state']['type'], $d['sigs'][J3 . ':ghi111']['state']['type']], ['K162', 'H296']);
check('a hole to a class: no connection, its destination on the signature', $d['sigs'][HOME . ':jkl222']['state'],
    ['eve_id' => 'JKL-222', 'kind' => 'Cosmic Signature', 'group' => 'Wormhole', 'name' => '', 'type' => 'D845', 'description' => null, 'linked_system_id' => null, 'custom_info' => '{"destType":"c3"}',
    'temporary_name' => null]);
check('a site keeps its name, as its group', $d['sigs'][HOME . ':mno333']['state'], ['eve_id' => 'MNO-333', 'kind' => 'Cosmic Signature', 'group' => 'Data Site',
    'name' => 'Unsecured Perimeter Amplifier', 'type' => null, 'description' => null, 'linked_system_id' => null, 'custom_info' => null]);
check('a hole with no known side has no signature type', [$d['sigs'][HOME . ':pqr444']['state']['type'], $d['sigs'][J2 . ':stu555']['state']['type']], [null, null]);
check('the second hole of a pair adds signatures, not a connection', isset($d['sigs'][HOME . ':pqr444']) && count($d['conns']) === 2, true);
check('no ID or no real system, no signature', count($d['sigs']), 8);
check('stats', $d['stats'], ['holes' => 2, 'signatures' => 8, 'skipped' => 2]);

// ---- Wanderer snapshot -> index ----
$snapSystems = ['data' => ['systems' => [
    ['solar_system_id' => HOME, 'original_name' => 'J100100', 'custom_name' => 'J100100', 'status' => 8],
    ['solar_system_id' => J2, 'original_name' => 'J100200'],
    ['solar_system_id' => JITA, 'original_name' => 'Jita', 'locked' => false],
    ['solar_system_id' => 31000900, 'visible' => false],
], 'connections' => [
    ['id' => 'c-1', 'solar_system_source' => J2, 'solar_system_target' => HOME, 'type' => 0],
    ['id' => 'c-2', 'solar_system_source' => JITA, 'solar_system_target' => 30000144, 'type' => 1],
]]];
$snapSigs = ['data' => [['id' => 's-1', 'solar_system_id' => HOME, 'eve_id' => 'ABC-123'], ['id' => 's-x', 'solar_system_id' => J2, 'eve_id' => 'ZZZ-999', 'deleted' => true]]];
$w = wanderer_push_index($snapSystems, $snapSigs);
check('index: visible systems, marked by status / lock / names', $w['systems'], [HOME => ['marked' => true, 'locked' => false, 'tname' => null, 'markedOther' => true],
    J2 => ['marked' => false, 'locked' => false, 'tname' => null, 'markedOther' => false], JITA => ['marked' => false, 'locked' => false, 'tname' => null, 'markedOther' => false]]);
check('index: wormhole connections by pair, either way round', $w['conns'], [HOME . ':' . J2 => ['id' => 'c-1', 'source' => J2, 'target' => HOME, 'have' => []]]);
check('index: links of any type count for a system', [$w['links'][JITA], $w['links'][HOME]], [1, 1]);
check('index: signatures by system and ID, not deleted ones', $w['sigs'], [HOME . ':abc123' => ['id' => 's-1', 'have' => []]]);
check('index: gates kept apart', $w['others'], [JITA . ':30000144' => true]);
$lab = wanderer_push_index(['data' => ['systems' => [['solar_system_id' => J2, 'labels' => '{"customLabel":"","labels":["la"]}'], ['solar_system_id' => J3, 'labels' => '{"customLabel":"","labels":[]}']]]], ['data' => []]);
check('index: a label marks a system, an empty label list does not', [$lab['systems'][J2]['marked'], $lab['systems'][J3]['marked']], [true, false]);

// ---- Plan ----
$empty = ['systems' => [], 'conns' => [], 'links' => [], 'sigs' => []];
$first = wanderer_push_plan($d, [], $empty);
check('first push to an empty map: systems, connections, then signatures', ops($first), array_merge(
    ['create sys ' . HOME, 'create sys ' . J2, 'create sys ' . J3, 'create conn ' . HOME . ':' . J2, 'create conn ' . J2 . ':' . J3],
    array_map(function ($k) { return 'create sig ' . $k; }, array_keys($d['sigs']))));

$plan = wanderer_push_plan($d, [], $w);
$byKey = []; foreach ($plan as $a) $byKey[$a['kind'] . ':' . $a['key']] = $a;
check('what Wanderer has already is adopted, with its id', [$byKey['conn:' . HOME . ':' . J2]['op'], $byKey['conn:' . HOME . ':' . J2]['wid'], $byKey['sig:' . HOME . ':abc123']['op'], $byKey['sig:' . HOME . ':abc123']['wid']],
    ['adopt', 'c-1', 'adopt', 's-1']);
check('systems on the map are adopted, a missing one created', [$byKey['sys:' . HOME]['op'], $byKey['sys:' . J3]['op']], ['adopt', 'create']);

// A mapping as the push leaves it, everything seen on the map
function mapped(array $d, array $w) {
    $m = [];
    foreach (['conns' => 'conn', 'sigs' => 'sig'] as $list => $kind) foreach ($d[$list] as $k => $o) {
        $m[$kind . ':' . $k] = ['kind' => $kind, 'key' => (string) $k, 'wid' => $w[$list][$k]['id'] ?? '', 'origin' => 'created', 'seen' => true, 'attempts' => 0, 'missing' => 0, 'dismissed' => false, 'state' => $o['state']];
    }
    foreach ($d['systems'] as $id => $_) $m['sys:' . $id] = ['kind' => 'sys', 'key' => (string) $id, 'wid' => '', 'origin' => 'created', 'seen' => true, 'attempts' => 0, 'missing' => 0, 'dismissed' => false, 'state' => []];
    return $m;
}
// Wanderer as it is after the first push
$full = ['systems' => [HOME => ['marked' => false], J2 => ['marked' => false], J3 => ['marked' => false]], 'conns' => [], 'links' => [HOME => 1, J2 => 2, J3 => 1], 'sigs' => []];
foreach ($d['conns'] as $k => $o) $full['conns'][$k] = ['id' => 'c-' . $k, 'source' => $o['source'], 'target' => $o['target']];
foreach ($d['sigs'] as $k => $o) $full['sigs'][$k] = ['id' => 's-' . $k];
$map = mapped($d, $full);
check('nothing changed: nothing to do', wanderer_push_plan($d, $map, $full), []);

// Tripwire changes: mass goes critical, a site gets its name
$sigs2 = $sigs; $holes2 = $holes;
$holes2[1]['mass'] = 'critical';
$sigs2[7]['name'] = 'Central Guristas Survey Site';
$d2 = wanderer_push_desired($sigs2, $holes2, $types, $now);
$plan = wanderer_push_plan($d2, $map, $full);
check('only what changed is written', array_map(function ($a) { return [$a['op'], $a['kind'], $a['key'], $a['fields'] ?? null, $a['wid'] ?? null]; }, $plan), [
    ['update', 'conn', HOME . ':' . J2, ['mass_status'], 'c-' . HOME . ':' . J2],
    ['update', 'sig', HOME . ':mno333', ['name'], 's-' . HOME . ':mno333'],
]);
check('an update writes the changed fields only', wanderer_push_conn_body($d2['conns'][HOME . ':' . J2], ['mass_status']),
    ['solar_system_source' => HOME, 'solar_system_target' => J2, 'type' => 0, 'mass_status' => 2]);
check('a create writes the known fields', wanderer_push_conn_body($d['conns'][J2 . ':' . J3]),
    ['solar_system_source' => J3, 'solar_system_target' => J2, 'type' => 0, 'mass_status' => 0, 'time_status' => 2, 'ship_size_type' => 4, 'wormhole_type' => 'H296']);
check('a signature create leaves unknown fields out', wanderer_push_sig_body($d['sigs'][HOME . ':mno333']),
    ['solar_system_id' => HOME, 'eve_id' => 'MNO-333', 'kind' => 'Cosmic Signature', 'group' => 'Data Site', 'name' => 'Unsecured Perimeter Amplifier']);
check('a signature update clears what Tripwire no longer knows', wanderer_push_sig_body($d['sigs'][HOME . ':pqr444'], ['type', 'custom_info', 'linked_system_id']), ['type' => '', 'linked_system_id' => J2, 'custom_info' => '']);

// A Wanderer user deletes a pushed connection: missing once, then left alone
$gone = $full; unset($gone['conns'][J2 . ':' . J3]);
$plan = wanderer_push_plan($d, $map, $gone);
check('gone from Wanderer once: counted', ops($plan), ['miss conn ' . J2 . ':' . J3]);
$map2 = $map; $map2['conn:' . J2 . ':' . J3]['missing'] = 1;
check('gone twice: left alone (not written again)', ops(wanderer_push_plan($d, $map2, $gone)), ['dismiss conn ' . J2 . ':' . J3]);
$map2['conn:' . J2 . ':' . J3]['dismissed'] = true;
check('dismissed: not written again while Tripwire keeps it; J3 has no connection on the map now (solo): the signature the push wrote there goes',
    ops(wanderer_push_plan($d, $map2, $gone)), ['delete sig ' . J3 . ':ghi111']);
$goneJ3 = $gone; unset($goneJ3['sigs'][J3 . ':ghi111'], $goneJ3['links'][J3]);
$map2b = $map2; unset($map2b['sig:' . J3 . ':ghi111']);
check('dismissed, the runs after: nothing (J3 is left to Wanderer users while Tripwire keeps the hole they deleted), the connection never written again',
    [ops(wanderer_push_plan($d, $map2b, $goneJ3)), ops(wanderer_push_plan($d, array_merge($map2b, ['sys:' . J3 => array_merge($map2b['sys:' . J3], ['missing' => 1])]), $goneJ3))],
    [[], []]);
check('back on the map: seen again', ops(wanderer_push_plan($d, array_merge($map, ['conn:' . J2 . ':' . J3 => array_merge($map['conn:' . J2 . ':' . J3], ['missing' => 1])]), $full)), ['seen conn ' . J2 . ':' . J3]);

// Written but never seen (Wanderer didn't take it): written again, given up after WANDERER_PUSH_ATTEMPTS
$unseen = $map; $unseen['sig:' . HOME . ':mno333']['seen'] = false; $unseen['sig:' . HOME . ':mno333']['attempts'] = 1;
$noSig = $full; unset($noSig['sigs'][HOME . ':mno333']);
check('never seen: written again', ops(wanderer_push_plan($d, $unseen, $noSig)), ['create sig ' . HOME . ':mno333']);
$unseen['sig:' . HOME . ':mno333']['attempts'] = WANDERER_PUSH_ATTEMPTS;
check('never seen after every attempt: given up', ops(wanderer_push_plan($d, $unseen, $noSig)), ['dismiss sig ' . HOME . ':mno333']);
$late = $unseen; $late['sig:' . HOME . ':mno333']['attempts'] = 1;
check('seen at last', ops(wanderer_push_plan($d, $late, $full)), ['seen sig ' . HOME . ':mno333']);

// The J2 -> J3 hole collapses in Tripwire: its connection and signatures go; J3 (added by the push) is removed once bare
// (the run after: no solo systems), unless a Wanderer user marked it or has their own connection or signature there
$sigs3 = $sigs; $holes3 = $holes;
unset($holes3[2], $sigs3[3], $sigs3[4]);
$d3 = wanderer_push_desired($sigs3, $holes3, $types, $now);
$plan = wanderer_push_plan($d3, $map, $full);
check('gone from Tripwire: signatures and connection removed from Wanderer, the system waits for them', ops($plan),
    ['delete sig ' . J2 . ':def456', 'delete sig ' . J3 . ':ghi111', 'delete conn ' . J2 . ':' . J3]);
check('removed by its Wanderer id', array_map(function ($a) { return $a['wid'] ?? null; }, $plan), ['s-' . J2 . ':def456', 's-' . J3 . ':ghi111', 'c-' . J2 . ':' . J3]);
$bare = $full; unset($bare['conns'][J2 . ':' . J3], $bare['sigs'][J2 . ':def456'], $bare['sigs'][J3 . ':ghi111']); $bare['links'] = [HOME => 1, J2 => 1];
$mapBare = $map; unset($mapBare['conn:' . J2 . ':' . J3], $mapBare['sig:' . J2 . ':def456'], $mapBare['sig:' . J3 . ':ghi111']);
$planBare = wanderer_push_plan($d3, $mapBare, $bare);
check('the run after: the bare system the push added is counted (bare once)', ops($planBare), ['miss sys ' . J3]);
$mapBare['sys:' . J3]['missing'] = 1;
$planBare = wanderer_push_plan($d3, $mapBare, $bare);
check('bare in two snapshots in a row: removed, by its solar system id', [ops($planBare), $planBare[0]['wid']], [['delete sys ' . J3], (string) J3]);
$pinned = $mapBare; $pinned['sys:' . J3]['state'] = ['x' => 420, 'y' => 0, 'r' => HOME, 'pin' => true];
check('a bare system a Wanderer user moved (pinned) stays: only forgotten', ops(wanderer_push_plan($d3, $pinned, $bare)), ['forget sys ' . J3]);
$again3 = wanderer_push_plan($d, $mapBare, $full);
check('counted bare once, then needed again (a new hole): the count starts again', array_values(array_filter(ops($again3), function ($o) { return strpos($o, ' sys ') !== false; })), ['seen sys ' . J3]);
$mapAgain = $mapBare; $mapAgain['sys:' . J3]['missing'] = 0;
check('bare again later: counted first, not removed at once', ops(wanderer_push_plan($d3, $mapAgain, $bare)), ['miss sys ' . J3]);
$odd = $bare; $odd['sigsAt'] = [J3 => 1];   // a Wanderer user's signature with an ID Tripwire can't take
check('a signature with an odd ID still counts: not bare (forgotten)', ops(wanderer_push_plan($d3, $mapBare, $odd)), ['forget sys ' . J3]);
$movedBare = $bare; $movedBare['pos'][J3] = [600, 300];
$recBare = $mapBare; $recBare['sys:' . J3]['state'] = ['x' => 420, 'y' => 0, 'r' => HOME];
check('a bare system a Wanderer user dragged since the push placed it (not pinned yet) stays: only forgotten', ops(wanderer_push_plan($d3, $recBare, $movedBare)), ['forget sys ' . J3]);
$oldBare = $mapBare; $oldBare['sys:' . J3]['state'] = [];
check('one from before the layout off the grid Wanderer uses stays too; on the grid it goes', [ops(wanderer_push_plan($d3, $oldBare, $movedBare)), ops(wanderer_push_plan($d3, $oldBare, array_merge($bare, ['pos' => [J3 => [360, 75]]])))],
    [['forget sys ' . J3], ['delete sys ' . J3]]);
check('the home of the mask is never removed as bare (left as it is)', ops(wanderer_push_plan($d3, $mapBare, $bare, null, ['home' => J3])), []);
$notBare = $bare; $notBare['links'][J3] = 1;
check('a Wanderer user connects it meanwhile: it stays (forgotten)', ops(wanderer_push_plan($d3, $mapBare, $notBare)), ['forget sys ' . J3]);
$kept = $full; $kept['systems'][J3]['marked'] = true;
check('a system a Wanderer user marked stays (forgotten)', [in_array('forget sys ' . J3, ops(wanderer_push_plan($d3, $map, $kept)), true), in_array('delete sys ' . J3, ops(wanderer_push_plan($d3, $map, $kept)), true)], [true, false]);
$linked = $full; $linked['links'][J3] = 2;
check('a system with other connections in Wanderer stays', in_array('forget sys ' . J3, ops(wanderer_push_plan($d3, $map, $linked)), true), true);
$adopted = $map; $adopted['sys:' . J3]['origin'] = 'adopted';
check('a system that was on the map before stays', in_array('forget sys ' . J3, ops(wanderer_push_plan($d3, $adopted, $full)), true), true);
$already = $full; unset($already['conns'][J2 . ':' . J3], $already['sigs'][J2 . ':def456']);
check('gone from both: just forgotten', array_slice(ops(wanderer_push_plan($d3, $map, $already)), 0, 2), ['forget conn ' . J2 . ':' . J3, 'forget sig ' . J2 . ':def456']);
$dis = $map; $dis['sig:' . J3 . ':ghi111']['dismissed'] = true;
check('a dismissed one is never removed from Wanderer', in_array('delete sig ' . J3 . ':ghi111', ops(wanderer_push_plan($d3, $dis, $full)), true), false);

// A Wanderer answer without systems while the push keeps things: a broken answer, nothing happens
check('no systems in the answer: hold', ops(wanderer_push_plan($d3, $map, $empty)), ['hold map empty']);
check('no systems and nothing pushed yet: a first push', wanderer_push_plan($d, [], $empty)[0]['op'], 'create');

// ---- Review round 1 ----
// A hole whose far side isn't filled in yet (NULL) is unknown, not null-sec
$blank = [1 => sigRow(1, 'abc123', HOME), 2 => sigRow(2, '???', null)];
$db1 = wanderer_push_desired($blank, [1 => ['id' => 1, 'initialID' => 1, 'secondaryID' => 2, 'type' => 'N062', 'parent' => 'initial', 'life' => 'stable', 'mass' => 'stable']], $types, $now);
check('a blank far side: no destination', [$db1['sigs'][HOME . ':abc123']['state']['custom_info'], $db1['sigs'][HOME . ':abc123']['state']['linked_system_id'], $db1['conns']], [null, null, []]);
$ns = [1 => sigRow(1, 'abc123', HOME), 2 => sigRow(2, '???', 0)];
check('a far side set to Null-Sec (class 0) still says so', wanderer_push_desired($ns, [1 => ['id' => 1, 'initialID' => 1, 'secondaryID' => 2, 'type' => 'N062', 'parent' => 'initial', 'life' => 'stable', 'mass' => 'stable']], $types, $now)['sigs'][HOME . ':abc123']['state']['custom_info'], '{"destType":"ns"}');

// Adopting a signature Wanderer has: Wanderer's own values where Tripwire has none (Wanderer's upsert would empty them)
$haveW = $w; $haveW['sigs'][HOME . ':jkl222'] = ['id' => 's-j', 'have' => ['type' => 'C247', 'description' => 'theirs', 'temporary_name' => 'T1', 'name' => 'Unstable Wormhole']];
$adoptJ = array_values(array_filter(wanderer_push_plan($d, [], $haveW), function ($a) { return $a['key'] === HOME . ':jkl222'; }))[0];
check('adopt keeps what Tripwire has and Wanderer\'s own values for the rest', wanderer_push_sig_body($adoptJ['obj'], null, $adoptJ['have']),
    ['solar_system_id' => HOME, 'eve_id' => 'JKL-222', 'kind' => 'Cosmic Signature', 'group' => 'Wormhole', 'name' => 'Unstable Wormhole', 'type' => 'D845', 'description' => 'theirs', 'custom_info' => '{"destType":"c3"}', 'temporary_name' => 'T1']);
check('an update sends temporary_name back (Wanderer\'s update would drop it)', wanderer_push_sig_body($d['sigs'][HOME . ':mno333'], ['name'], ['temporary_name' => 'T1']), ['name' => 'Unsecured Perimeter Amplifier', 'temporary_name' => 'T1']);

// A Wanderer user removes a system the push added: its connection and signatures go with it; the system isn't added back
$noJ3 = $full; unset($noJ3['systems'][J3], $noJ3['conns'][J2 . ':' . J3], $noJ3['sigs'][J3 . ':ghi111'], $noJ3['links'][J3]);
check('a removed system is not added back while its objects are missing', ops(wanderer_push_plan($d, $map, $noJ3)), ['miss conn ' . J2 . ':' . J3, 'miss sig ' . J3 . ':ghi111']);
$dis2 = $map; foreach (['conn:' . J2 . ':' . J3, 'sig:' . J3 . ':ghi111'] as $k) $dis2[$k]['dismissed'] = true;
check('nor once they are left alone', wanderer_push_plan($d, $dis2, $noJ3), []);
check('a system whose pushed objects were deleted (dismissed) stays on the map', in_array('delete sys ' . J3, ops(wanderer_push_plan($d, $dis2, $full)), true), false);

// Wanderer lists no signatures (its answer on its own errors) or far fewer at once: not taken as deletions
$noSigs = $full; $noSigs['sigs'] = [];
$sigOps = function ($plan) { return array_values(array_filter(ops($plan), function ($o) { return strpos($o, ' sig ') !== false || strpos($o, 'holdsigs') === 0; })); };
$allMiss = array_merge(['holdsigs map 8'], array_map(function ($k) { return 'miss sig ' . $k; }, array_keys($d['sigs'])));
check('no signatures in the answer: held (counted missing, not left alone)', $sigOps(wanderer_push_plan($d, $map, $noSigs, $now)), $allMiss);
$map3 = $map; foreach ($map3 as $k => $r) if ($r['kind'] === 'sig') { $map3[$k]['missing'] = 1; $map3[$k]['missingSince'] = $now - 60; }
check('still held the next run (where the import-style hold has not run out)', $sigOps(wanderer_push_plan($d, $map3, $noSigs, $now)), $allMiss);
foreach ($map3 as $k => $r) if ($r['kind'] === 'sig') { $map3[$k]['missing'] = WANDERER_HOLD_RUNS - 1; $map3[$k]['missingSince'] = $now - WANDERER_HOLD_SECONDS; }
check('missing for long enough: left alone after all (the hold ends)', $sigOps(wanderer_push_plan($d, $map3, $noSigs, $now)),
    array_merge(['holdsigs map 8'], array_map(function ($k) { return 'dismiss sig ' . $k; }, array_keys($d['sigs']))));
foreach ($map3 as $k => $r) if ($r['kind'] === 'sig') $map3[$k]['dismissed'] = true;
check('and then no hold any more', $sigOps(wanderer_push_plan($d, $map3, $noSigs, $now)), []);
$d3sigs = array_values(array_filter(ops(wanderer_push_plan($d3, $map, $noSigs, $now)), function ($o) { return strpos($o, 'delete sys') === 0 || strpos($o, 'forget') === 0; }));
check('while held, no system removed and dropped signatures not forgotten yet', $d3sigs, []);
$half = $full; foreach (array_slice(array_keys($half['sigs']), 0, 5) as $k) unset($half['sigs'][$k]);
check('most of them missing at once: held', ops(wanderer_push_plan($d, $map, $half, $now))[0], 'holdsigs map 5');
// Signatures Tripwire dropped (a collapsed hole's other side Wanderer already removed) are expected: no hold
$dropped = $full; unset($dropped['sigs'][J2 . ':def456'], $dropped['sigs'][J3 . ':ghi111']);
$small = $map; foreach ($small as $k => $r) if ($r['kind'] === 'sig' && !in_array($r['key'], [J2 . ':def456', J3 . ':ghi111', HOME . ':abc123'], true)) unset($small[$k]);
$plan = wanderer_push_plan($d3, $small, $dropped, $now);
check('dropped in Tripwire and gone from Wanderer: forgotten, no hold', [ops($plan)[0] !== 'holdsigs map 2', in_array('forget sig ' . J2 . ':def456', ops($plan), true)], [true, true]);
$one = $full; unset($one['sigs'][HOME . ':mno333']);
check('one missing: counted as usual', ops(wanderer_push_plan($d, $map, $one)), ['miss sig ' . HOME . ':mno333']);

// A system with signatures Wanderer users added stays when the push no longer needs it
$theirs = $full; $theirs['sigs'][J3 . ':zzz999'] = ['id' => 's-z', 'have' => []];
check('a system with others\' signatures stays', in_array('delete sys ' . J3, ops(wanderer_push_plan($d3, $map, $theirs)), true), false);

// A system Wanderer never takes is not asked for again after every attempt
$noJ3sys = $full; unset($noJ3sys['systems'][J3]);
$tried = $map; $tried['sys:' . J3]['seen'] = false; $tried['sys:' . J3]['attempts'] = WANDERER_PUSH_ATTEMPTS;
check('a system never taken: not added again', in_array('create sys ' . J3, ops(wanderer_push_plan($d, $tried, $noJ3sys)), true), false);
$tried['sys:' . J3]['attempts'] = 1;
check('before that: added again', in_array('create sys ' . J3, ops(wanderer_push_plan($d, $tried, $noJ3sys)), true), true);

// A gate Wanderer users have between the same two systems: left as it is, not made a wormhole
$gate = $empty; $gate['others'] = [HOME . ':' . J2 => true]; $gate['systems'] = [HOME => ['marked' => false], J2 => ['marked' => false]];
$gp = ops(wanderer_push_plan($d, [], $gate));
check('a gate on the pair: no connection written', [in_array('create conn ' . HOME . ':' . J2, $gp, true), in_array('adopt sys ' . HOME, $gp, true)], [false, true]);

// ---- Both ways (opts both) ----
// What Wanderer has already is linked as it is: no write (the import links it too; neither side is changed)
$bp = wanderer_push_plan($d, [], $w, null, ['both' => true]);
$bk = []; foreach ($bp as $a) $bk[$a['kind'] . ':' . $a['key']] = $a;
check('both ways: what Wanderer has is linked, not adopted', [$bk['conn:' . HOME . ':' . J2]['op'], $bk['sys:' . HOME]['op'], $bk['sys:' . J3]['op']],
    ['link', 'adopt', 'create']);
$bl = array_values(array_filter($bp, function ($a) { return $a['kind'] === 'sig' && $a['key'] === HOME . ':abc123'; }));
check('both ways: a signature linked as it is, only the chain name it lacks written', array_map(function ($a) { return [$a['op'], $a['fields'] ?? null]; }, $bl),
    [['link', null], ['update', ['temporary_name']]]);
// A change Wanderer has already (it came from Wanderer: the import wrote it to Tripwire): no write, a new baseline
$fullHave = $full; $fullHave['conns'][HOME . ':' . J2]['have'] = ['mass_status' => 2];
$fullHave['sigs'][HOME . ':mno333']['have'] = ['name' => 'Central Guristas Survey Site'];
check('a change Wanderer has already: rebased, nothing written', array_map(function ($a) { return [$a['op'], $a['kind'], $a['key']]; }, wanderer_push_plan($d2, $map, $fullHave)),
    [['rebase', 'conn', HOME . ':' . J2], ['rebase', 'sig', HOME . ':mno333']]);
$fullHave['sigs'][HOME . ':mno333']['have'] = ['name' => 'Something else'];
check('one Wanderer has otherwise: written (Tripwire wins)', array_map(function ($a) { return [$a['op'], $a['key'], $a['fields'] ?? null]; }, wanderer_push_plan($d2, $map, $fullHave)),
    [['rebase', HOME . ':' . J2, null], ['update', HOME . ':mno333', ['name']]]);
$gone = $d; unset($gone['sigs'][HOME . ':mno333']);
check('gone from Tripwire: removed from Wanderer', ops(wanderer_push_plan($gone, $map, $full, null, ['both' => true])), ['delete sig ' . HOME . ':mno333']);
check("unless protected (Tripwire's clean-up, not a pilot): left on the map", wanderer_push_plan($gone, $map, $full, null, ['both' => true, 'protect' => ['sig:' . HOME . ':mno333' => true]]), []);
check('the same value: null and empty are one', [wanderer_push_same(null, ''), wanderer_push_same(2, '2'), wanderer_push_same('a', 'b'), wanderer_push_same(0, null)], [true, true, false, false]);

// Both ways, a hole the push didn't create lives as long as Wanderer says: a stable band isn't sent over Wanderer's
$hk = HOME . ':' . J2;
$d3 = $d; $d3['conns'][$hk]['state']['time_status'] = 3;
$fullBand = $full; $fullBand['conns'][$hk]['have'] = ['time_status' => 4];
$linked = $map; $linked['conn:' . $hk]['origin'] = 'adopted';
$ops = function ($plan) { return array_map(function ($a) { return [$a['op'], $a['fields'] ?? null]; }, $plan); };
check('both ways, a linked hole: a stable band over a stable band is not sent', $ops(wanderer_push_plan($d3, $linked, $fullBand, null, ['both' => true])), [['rebase', null]]);
check('both ways, a hole the push created: it is', $ops(wanderer_push_plan($d3, $map, $fullBand, null, ['both' => true])), [['update', ['time_status']]]);
check('one way: it is', $ops(wanderer_push_plan($d3, $linked, $fullBand)), [['update', ['time_status']]]);
$d3['conns'][$hk]['state']['time_status'] = 2;
check('both ways, a linked hole turned EOL in Tripwire: sent', $ops(wanderer_push_plan($d3, $linked, $fullBand, null, ['both' => true])), [['update', ['time_status']]]);
// What Tripwire changed and didn't go out (a refused write), by Wanderer id; and the import fields it stands for
check('unsent: by Wanderer id, as the plan would write them', wanderer_push_unsent($d2, $map, $full), ['c-' . $hk => ['mass_status'], 's-' . HOME . ':mno333' => ['name']]);
check('unsent: nothing once written', wanderer_push_unsent($d2, mapped($d2, $full), $full), []);

// custom_info: only the destination class is Tripwire's; Wanderer's other keys stay
check('custom_info: the class put in, the rest kept', json_decode(wanderer_push_info('{"destType":"ls"}', '{"k162Type":"ns","time_status":1,"mass_status":2}'), true),
    ['destType' => 'ls', 'time_status' => 1, 'mass_status' => 2]);
check('custom_info: no class known, the rest kept', [wanderer_push_info(null, '{"destType":"ns","time_status":1}'), wanderer_push_info(null, null)], ['{"time_status":1}', null]);
check('custom_info: the same class is no change (key order, other keys)', [wanderer_push_info_same('{"k162Type":"ns"}', '{"time_status":1,"k162Type":"ns"}'),
    wanderer_push_info_same('{"destType":"ns"}', '{"k162Type":"ns"}'), wanderer_push_info_same(null, '{"time_status":1}')], [true, false, true]);
check('custom_info: an update merges with what Wanderer has', wanderer_push_sig_body(['systemID' => HOME, 'state' => ['custom_info' => '{"destType":"ls"}']], ['custom_info'], ['custom_info' => '{"destType":"ns","time_status":1}']),
    ['custom_info' => '{"destType":"ls","time_status":1}']);

check("custom_info: an adopt with no class known sends Wanderer's as it is", wanderer_push_sig_body(['systemID' => HOME, 'state' => ['custom_info' => null]], null, ['custom_info' => '{"k162Type":"c3","time_status":1}']),
    ['solar_system_id' => HOME, 'custom_info' => '{"k162Type":"c3","time_status":1}']);
check('custom_info: an adopt with a class merges it in', wanderer_push_sig_body(['systemID' => HOME, 'state' => ['custom_info' => '{"destType":"ls"}']], null, ['custom_info' => '{"k162Type":"c3","time_status":1}']),
    ['solar_system_id' => HOME, 'custom_info' => '{"destType":"ls","time_status":1}']);

// ---- No solo systems (wanderer_push_drop_solo) ----
const SOLO = 31000900;   // a system Tripwire has a site in, but no hole to
const THEIRS = 31000950; // a system Wanderer users connected to home themselves
$soloSigs = $sigs + [20 => sigRow(20, 'vvv100', SOLO, 'relic', 'Ruins'), 21 => sigRow(21, 'www200', THEIRS, 'gas', 'Reservoir')];
$ds = wanderer_push_desired($soloSigs, $holes, $types, $now);
$soloPlan = ops(wanderer_push_plan($ds, [], $empty));
check('solo: a signature in a system with no connection is not sent, nor its system added',
    [in_array('create sig ' . SOLO . ':vvv100', $soloPlan, true), in_array('create sys ' . SOLO, $soloPlan, true), in_array('create sig ' . HOME . ':mno333', $soloPlan, true)], [false, false, true]);
check('solo: counted apart', wanderer_push_drop_solo($ds, [], $empty)[0]['stats']['solo'], 2);
$withTheirs = $full; $withTheirs['systems'][THEIRS] = ['marked' => false];
$withTheirs['conns'][HOME . ':' . THEIRS] = ['id' => 'c-theirs', 'source' => HOME, 'target' => THEIRS, 'have' => []];
$withTheirs['links'][THEIRS] = 1;
check('solo: a system with a wormhole connection in Wanderer (a user\'s) is not solo: its signature goes',
    in_array('create sig ' . THEIRS . ':www200', ops(wanderer_push_plan($ds, mapped($d, $full), $withTheirs)), true), true);
$gateOnly = $full; $gateOnly['systems'][THEIRS] = ['marked' => false]; $gateOnly['others'] = [HOME . ':' . THEIRS => true];
check('solo: a gate does not count', in_array('create sig ' . THEIRS . ':www200', ops(wanderer_push_plan($ds, mapped($d, $full), $gateOnly)), true), false);
$gateHole = $full; unset($gateHole['conns'][J2 . ':' . J3]); $gateHole['others'][J2 . ':' . J3] = true;
check('solo: nor a hole Tripwire has where Wanderer users have a gate (left as it is)', isset(wanderer_push_drop_solo($d, [], $gateHole)[1]['sig:' . J3 . ':ghi111']), true);
// What the push sent before to a system that is solo now: removed where it created it, else only let go of
$soloMap = mapped($d, $full);
$soloW = $full; $soloW['systems'][SOLO] = ['marked' => false]; $soloW['sigs'][SOLO . ':vvv100'] = ['id' => 's-solo', 'have' => []];
$soloMap['sig:' . SOLO . ':vvv100'] = ['kind' => 'sig', 'key' => SOLO . ':vvv100', 'wid' => 's-solo', 'origin' => 'created', 'seen' => true, 'attempts' => 0, 'missing' => 0, 'dismissed' => false, 'state' => $ds['sigs'][SOLO . ':vvv100']['state']];
$soloMap['sys:' . SOLO] = ['kind' => 'sys', 'key' => (string) SOLO, 'wid' => '', 'origin' => 'created', 'seen' => true, 'attempts' => 0, 'missing' => 0, 'dismissed' => false, 'state' => []];
check('solo now: the signature the push created is removed; its system waits for that', ops(wanderer_push_plan($ds, $soloMap, $soloW)), ['delete sig ' . SOLO . ':vvv100']);
$adoptedSolo = $soloMap; $adoptedSolo['sig:' . SOLO . ':vvv100']['origin'] = 'adopted';
check("solo now: a Wanderer user's signature the push adopted is only let go of (and so is the system)", ops(wanderer_push_plan($ds, $adoptedSolo, $soloW)),
    ['forget sig ' . SOLO . ':vvv100', 'forget sys ' . SOLO]);
$soloGone = $soloW; unset($soloGone['sigs'][SOLO . ':vvv100']);
$soloMap2 = $soloMap; unset($soloMap2['sig:' . SOLO . ':vvv100']);
check('solo now, the run after: the bare system the push created is counted', ops(wanderer_push_plan($ds, $soloMap2, $soloGone)), ['miss sys ' . SOLO]);
$soloMap2['sys:' . SOLO]['missing'] = 1;
check('and removed the run after that', ops(wanderer_push_plan($ds, $soloMap2, $soloGone)), ['delete sys ' . SOLO]);
$soloMarked = $soloGone; $soloMarked['systems'][SOLO]['marked'] = true;
check('a marked (or locked) system is never removed: only forgotten', ops(wanderer_push_plan($ds, $soloMap2, $soloMarked)), ['forget sys ' . SOLO]);
$soloAdoptedSys = $soloMap2; $soloAdoptedSys['sys:' . SOLO]['origin'] = 'adopted';
check('a system that was on the map before the push is never removed', ops(wanderer_push_plan($ds, $soloAdoptedSys, $soloGone)), ['forget sys ' . SOLO]);
$noConns = $soloW; $noConns['conns'] = []; $noConns['others'] = [];
check('an answer without any connection: no signature or system removed as solo', array_values(array_filter(ops(wanderer_push_plan($ds, $soloMap, $noConns)),
    function ($o) { return strpos($o, SOLO . '') !== false; })), []);

// ---- Layout (wanderer_push_layout) ----
const L1 = 31001001; const L2 = 31001002; const L3 = 31001003; const L4 = 31001004; const L5 = 31001005;
const S1 = 31001101; const S2 = 31001102;
function lconn($a, $b) { return ['key' => min($a, $b) . ':' . max($a, $b), 'source' => $a, 'target' => $b, 'state' => []]; }
function ldesired(array $pairs) { $d = ['systems' => [], 'conns' => [], 'sigs' => [], 'stats' => ['holes' => 0, 'signatures' => 0, 'skipped' => 0], 'tw' => []];
    foreach ($pairs as [$a, $b]) { $c = lconn($a, $b); $d['conns'][$c['key']] = $c; $d['systems'][$a] = $d['systems'][$b] = true; } return $d; }
// home (on the map, locked, at 0,0) -> L1 -> L2, L1 -> L3, home -> L4 -> L5; another group S1 - S2
$ld = ldesired([[HOME, L1], [L1, L2], [L1, L3], [HOME, L4], [L4, L5], [S1, S2]]);
$lw = ['systems' => [HOME => ['marked' => true], JITA => ['marked' => false]], 'conns' => [], 'others' => [], 'links' => [], 'sigs' => [],
    'pos' => [HOME => [0, 0], JITA => [420, 75]], 'home' => null];
$lplan = wanderer_push_plan($ld, [], $lw);
$lay = wanderer_push_layout($lplan, $ld, [], $lw, HOME);
$posOf = function ($acts) { $o = []; foreach ($acts as $a) if (isset($a['pos'])) $o[(int) $a['key']] = $a['pos']; ksort($o); return $o; };
$lp = $posOf($lay);
check('layout: home\'s chain as a tree from home, left to right (a column per jump, a row per branch; a taken spot skipped down the column)', [$lp[L1], $lp[L2], $lp[L3], $lp[L4], $lp[L5]],
    [[210, 0], [420, 0], [420, 150], [210, 225], [420, 225]]);
check('layout: JITA (on the map, not the push\'s) is never covered: L3 went one row down', wanderer_layout_free([[420, 75]], 420, 150), true);
check('layout: another group to the side, right of home\'s, level with it', [$lp[S1], $lp[S2]], [[840, 0], [1050, 0]]);
$all = array_values($lp + $lw['pos']);
$overlap = 0;
foreach ($all as $i => $a) foreach ($all as $j => $b) if ($i < $j && !wanderer_layout_free([$a], $b[0], $b[1])) $overlap++;
check('layout: no two boxes overlap (new or on the map)', $overlap, 0);
check('layout: sent with the create, recorded for the group', [$lay[array_search('create sys ' . L1, ops($lay), true)]['obj']['state'], $lay[array_search('create sys ' . S2, ops($lay), true)]['obj']['state']],
    [['x' => 210, 'y' => 0, 'r' => HOME], ['x' => 1050, 'y' => 0, 'r' => S1]]);
check('layout: a first run only creates (no move or record of other systems)', array_map(function ($a) { return $a['op'] . ' ' . $a['key']; }, array_filter($lay, function ($a) { return $a['op'] === 'move' || $a['op'] === 'place'; })), []);
// The map after that run: the same plan again moves nothing
$after = $lw; $amap = [];
foreach ($lay as $a) if ($a['kind'] === 'sys' && $a['op'] === 'create') {
    $after['systems'][(int) $a['key']] = ['marked' => false]; $after['pos'][(int) $a['key']] = $a['pos'];
    $amap['sys:' . $a['key']] = ['kind' => 'sys', 'key' => $a['key'], 'wid' => '', 'origin' => 'created', 'seen' => true, 'attempts' => 0, 'missing' => 0, 'dismissed' => false, 'state' => $a['obj']['state']];
}
$amap['sys:' . HOME] = ['kind' => 'sys', 'key' => (string) HOME, 'wid' => '', 'origin' => 'adopted', 'seen' => true, 'attempts' => 0, 'missing' => 0, 'dismissed' => false, 'state' => []];
$again = wanderer_push_layout(wanderer_push_plan($ld, $amap, $after), $ld, $amap, $after, HOME);
check('layout: stable, the next run moves or records nothing', array_values(array_filter(ops($again), function ($o) { return strpos($o, ' sys ') !== false; })), []);
// A new hole off L2: placed next to it (the column right of it, first free row), nothing else moves
$ld2 = ldesired([[HOME, L1], [L1, L2], [L1, L3], [HOME, L4], [L4, L5], [S1, S2], [L2, 31001006]]);
$inc = wanderer_push_layout(wanderer_push_plan($ld2, $amap, $after), $ld2, $amap, $after, HOME);
check('layout: a new system goes next to the one it hangs from; nothing moves', [$posOf($inc), array_values(array_filter(ops($inc), function ($o) { return strpos($o, 'move') === 0; }))],
    [[31001006 => [630, 0]], []]);
// A Wanderer user drags L5 elsewhere: it is theirs from then on (pinned, never moved again)
$dragged = $after; $dragged['pos'][L5] = [900, 600];
$pin = wanderer_push_layout(wanderer_push_plan($ld, $amap, $dragged), $ld, $amap, $dragged, HOME);
check('layout: a system a Wanderer user moved is pinned, not moved back', array_map(function ($a) { return [$a['op'], $a['key'], $a['state']['pin'] ?? null]; }, array_values(array_filter($pin, function ($a) { return $a['kind'] === 'sys'; }))),
    [['place', (string) L5, true]]);
$pinned = $amap; $pinned['sys:' . L5]['state']['pin'] = true;
$ld3 = ldesired([[HOME, L1], [L1, L2], [L1, L3], [HOME, L4], [L4, L5], [L2, S1], [S1, S2]]);   // the other group joins home's chain at L2
$join = wanderer_push_layout(wanderer_push_plan($ld3, $pinned, $dragged), $ld3, $pinned, $dragged, HOME);
$jm = []; foreach ($join as $a) if ($a['op'] === 'move' || $a['op'] === 'place') $jm[(int) $a['key']] = [$a['op'], $a['pos'] ?? null];
ksort($jm);
check('layout: a group joining home\'s chain is laid out again with it (the push\'s systems only; the pinned and the locked stay)', $jm,
    [L1 => ['place', [210, 0]], L2 => ['place', [420, 0]], L3 => ['place', [420, 150]], L4 => ['place', [210, 225]], S1 => ['move', [630, 0]], S2 => ['move', [840, 0]]]);
check('layout: never a move of a marked, locked or pinned system', array_intersect(array_keys($jm), [HOME, L5, JITA]), []);
$joinPlan = wanderer_push_plan($ld3, $pinned, $dragged);
$joinPlan[] = ['op' => 'forget', 'kind' => 'sys', 'key' => (string) S2, 'row' => $pinned['sys:' . S2]];
$forgot = array_values(array_filter(wanderer_push_layout($joinPlan, $ld3, $pinned, $dragged, HOME), function ($a) { return $a['key'] === (string) S2 && in_array($a['op'], ['move', 'place'], true); }));
check('layout: a system the plan lets go of this run is neither moved nor recorded', $forgot, []);
// Home's only hole closes: home stays home, so the group that left its chain is laid out again, to the side
$left = ldesired([[L1, L2], [L1, L3]]);
$leftLay = wanderer_push_layout(wanderer_push_plan($left, $amap, $after), $left, $amap, $after, HOME);
$lm = []; foreach ($leftLay as $a) if ($a['op'] === 'move' || $a['op'] === 'place') $lm[(int) $a['key']] = [$a['op'], $a['state']['r'] ?? null];
ksort($lm);
check('layout: a group that left the chain of home (home now without a connection) is laid out again as its own', [array_keys($lm), array_unique(array_column($lm, 1))], [[L1, L2, L3], [L1]]);
// Systems the push added before the layout existed (no record): laid out once
$legacy = $amap; foreach ($legacy as $k => $r) if ($r['origin'] === 'created') $legacy[$k]['state'] = [];
$grid = $after; $grid['pos'] = [HOME => [0, 0], JITA => [420, 75], L1 => [180, 0], L2 => [360, 0], L3 => [540, 0], L4 => [720, 0], L5 => [900, 0], S1 => [1080, 0], S2 => [1260, 0]];
$re = wanderer_push_layout(wanderer_push_plan($ld, $legacy, $grid), $ld, $legacy, $grid, HOME);
check('layout: the push\'s systems from before (a grid) are laid out once as the tree', $posOf($re), [L1 => [210, 0], L2 => [420, 0], L3 => [420, 150], L4 => [210, 225], L5 => [420, 225], S1 => [840, 0], S2 => [1050, 0]]);
// Home from the map's Home mark when the mask has none; none at all: the biggest group starts at 0,0
$nohome = $lw; unset($nohome['pos'][HOME], $nohome['systems'][HOME]);
$nh = $posOf(wanderer_push_layout(wanderer_push_plan($ld, [], $nohome), $ld, [], $nohome, 0));
check('layout: no home: the biggest group first, from its lowest system, as a block where it fits (right of JITA), the others to its side',
    [$nh[HOME], $nh[L1], $nh[S1]], [[630, 75], [840, 75], [1470, 75]]);
$mk = $lw; $mk['home'] = HOME;
check('layout: the system marked Home in Wanderer is home when the mask has none', $posOf(wanderer_push_layout(wanderer_push_plan($ld, [], $mk), $ld, [], $mk, 0)), $lp);
check('layout: and when the home of the mask is neither in the chain nor on the map', $posOf(wanderer_push_layout(wanderer_push_plan($ld, [], $mk), $ld, [], $mk, 31009999)), $lp);
$afterMk = $after; $afterMk['home'] = HOME;
$leftMk = []; foreach (wanderer_push_layout(wanderer_push_plan($left, $amap, $afterMk), $left, $amap, $afterMk, 0) as $a) if ($a['op'] === 'move' || $a['op'] === 'place') $leftMk[(int) $a['key']] = $a['state']['r'] ?? null;
ksort($leftMk);
check('layout: the Home mark stays home without a connection too: the group that left is laid out again at once', $leftMk, [L1 => L1, L2 => L1, L3 => L1]);

// ---- Review round 1 (layout) ----
// Several systems marked Home: the lowest id, whatever order Wanderer answers in
$twoHomes = function ($ids) { return ['data' => ['systems' => array_map(function ($id) { return ['solar_system_id' => $id, 'status' => 8, 'position_x' => 0, 'position_y' => 0]; }, $ids)]]; };
check('home mark: the lowest id of several, in any order', [wanderer_push_index($twoHomes([J3, J2]), ['data' => []])['home'], wanderer_push_index($twoHomes([J2, J3]), ['data' => []])['home']], [J2, J2]);
// One of the push's systems from before the layout, dragged off Wanderer's grid by a Wanderer user: theirs (pinned), the rest laid out
$grid2 = $grid; $grid2['pos'][L5] = [905, 610];
$re2 = wanderer_push_layout(wanderer_push_plan($ld, $legacy, $grid2), $ld, $legacy, $grid2, HOME);
$l5 = array_values(array_filter($re2, function ($a) { return $a['kind'] === 'sys' && $a['key'] === (string) L5; }));
check('layout: a system from before the layout off the grid Wanderer uses (dragged) is pinned, never moved', [count($l5), $l5[0]['op'], $l5[0]['state']['pin'] ?? null, isset($l5[0]['pos'])], [1, 'place', true, false]);
check('layout: the others from before are still laid out once', isset($posOf($re2)[L1], $posOf($re2)[S1]), true);
// An answer without positions: nothing to lay out against; the creates go without one (Wanderer places them), nothing moves
$nopos = $lw; $nopos['pos'] = [];
check('layout: an answer without positions changes nothing', wanderer_push_layout($lplan, $ld, [], $nopos, HOME), $lplan);
// A connection the import knows is gone from the map ($opts['gone']) or one a Wanderer user deleted ('dismissed') anchors nothing
$offMap = $full; unset($offMap['conns'][J2 . ':' . J3]);
$dg = wanderer_push_drop_solo($d, [], $offMap, ['gone' => ['conn:' . J2 . ':' . J3 => true]]);
check('solo: a connection gone from the map anchors nothing', isset($dg[1]['sig:' . J3 . ':ghi111']), true);
$lone = function ($o) use ($lw) { return wanderer_push_layout([['op' => 'create', 'kind' => 'sys', 'key' => (string) L2, 'obj' => ['state' => []]]], ldesired([[HOME, L2]]), [], $lw, HOME, $o)[0]['pos']; };
check('layout: nor groups anything (no longer next to home: a group of its own, to the side)', [$lone([]), $lone(['gone' => ['conn:' . HOME . ':' . L2 => true]])], [[210, 0], [840, 0]]);

// ---- Chain names (Tripwire's signature names -> Wanderer's temporary names) ----
$long = [1 => sigRow(1, 'abc123', HOME, 'wormhole', 'Chain-West-Alpha'), 2 => sigRow(2, 'xyz789', J2)];
$hl = [1 => ['id' => 1, 'initialID' => 1, 'secondaryID' => 2, 'type' => 'N062', 'parent' => 'initial', 'life' => 'stable', 'mass' => 'stable']];
check('names: a signature\'s, clipped to Wanderer\'s 12', wanderer_push_desired($long, $hl, $types, $now)['sigs'][HOME . ':abc123']['state']['temporary_name'], 'Chain-West-A');
check('names: the return side has none', $d['sigs'][J2 . ':xyz789']['state']['temporary_name'], null);
$nsys = function (array $names) {
    $list = [];
    foreach ($names as $id => $n) $list[] = ['solar_system_id' => $id, 'status' => $id === HOME ? 8 : 0, 'temporary_name' => $n];
    return wanderer_push_index(['data' => ['systems' => $list, 'connections' => []]], ['data' => []]);
};
$acts = function ($r) { return array_map(function ($a) { return [$a['key'], $a['write'], $a['value'], $a['save'], $a['forget']]; }, $r['actions']); };
$nw = $nsys([HOME => null, J2 => null, J3 => 'Mine']);
check('names: a system gets the name of the hole it is reached through (the named one of two); one typed in Wanderer stays; blanks recorded',
    $acts(wanderer_push_names($d, [], $nw, HOME, [])), [[HOME, false, '', null, false], [J2, true, 'A', 'A', false], [J3, false, '', null, false]]);
check('names: Wanderer has it: just recorded', $acts(wanderer_push_names($d, [], $nsys([HOME => null, J2 => 'A']), HOME, [])), [[HOME, false, '', null, false], [J2, false, 'A', 'A', false]]);
$nrow = [HOME => ['state' => ['name' => null]], J2 => ['state' => ['name' => 'A']]];
check('names: recorded and the same: nothing', $acts(wanderer_push_names($d, $nrow, $nsys([HOME => null, J2 => 'A']), HOME, [])), []);
check('names: renamed in Wanderer: kept (the import brings it)', $acts(wanderer_push_names($d, $nrow, $nsys([HOME => null, J2 => 'Bob']), HOME, [])), []);
$dr = $d; $dr['names'][HOME . ':' . J2][J2] = 'AB';
check('names: renamed in Tripwire: written', $acts(wanderer_push_names($dr, $nrow, $nsys([HOME => null, J2 => 'A']), HOME, [])), [[J2, true, 'AB', 'AB', false]]);
check('names: renamed in Tripwire over a Wanderer rename: Tripwire\'s change goes', $acts(wanderer_push_names($dr, $nrow, $nsys([HOME => null, J2 => 'Bob']), HOME, [])), [[J2, true, 'AB', 'AB', false]]);
$dc = $d; unset($dc['names'][HOME . ':' . J2]);
check('names: cleared in Tripwire: the push\'s own cleared, a blank recorded', $acts(wanderer_push_names($dc, $nrow, $nsys([HOME => null, J2 => 'A']), HOME, [])), [[J2, true, '', null, false]]);
check('names: cleared in Tripwire: one typed in Wanderer kept, a blank recorded', $acts(wanderer_push_names($dc, $nrow, $nsys([HOME => null, J2 => 'Bob']), HOME, [])), [[J2, false, '', null, false]]);
$blankRow = [HOME => ['state' => ['name' => null]], J2 => ['state' => ['name' => null]]];
check('names: named in Tripwire after a blank was recorded: a change, over one typed in Wanderer', $acts(wanderer_push_names($d, $blankRow, $nsys([HOME => null, J2 => 'Bob']), HOME, [])), [[J2, true, 'A', 'A', false]]);
check('names: off the map: record forgotten', $acts(wanderer_push_names($d, $nrow, $nsys([HOME => null]), HOME, [])), [[J2, false, '', null, true]]);
$np = wanderer_push_names($d, $nrow, $nsys([HOME => null]), HOME, [J2 => true]);
check('names: a system added this run is named on the next', [$acts($np), $np['pending']], [[[J2, false, '', null, true]], 1]);
$rev = $nsys([HOME => null, J2 => null, J3 => null]);
$named = function ($r) { return array_values(array_filter($r['actions'], function ($a) { return $a['save'] !== null; })); };
check('names: no mask home: Wanderer\'s Home', $acts(['actions' => $named(wanderer_push_names($d, [], $rev, 31009999, []))]), [[J2, true, 'A', 'A', false]]);
check('names: rooted at J3, J2 is reached from J3 (a nameless side): none', $named(wanderer_push_names($d, [], $rev, J3, [])), []);
check('names: a connection Wanderer won\'t have (deleted there, gone, a gate) names nothing',
    $named(wanderer_push_names($d, [], $nsys([HOME => null, J2 => null, J3 => null]), HOME, [], [HOME . ':' . J2 => true])), []);
$noID = [1 => sigRow(1, '???', HOME, 'wormhole', 'A'), 2 => sigRow(2, null, J2), 3 => sigRow(3, '', J2, 'wormhole', '!A'), 4 => sigRow(4, 'ret111', J3, 'wormhole', '!AA')];
$dn = wanderer_push_desired($noID, [1 => $hl[1], 2 => ['id' => 2, 'initialID' => 3, 'secondaryID' => 4, 'type' => 'H296', 'parent' => 'initial', 'life' => 'stable', 'mass' => 'stable']], $types, $now);
check('names: a side with no signature ID yet still names the system it leads to', $acts(['actions' => $named(wanderer_push_names($dn, [], $nsys([HOME => null, J2 => null, J3 => null]), HOME, []))]),
    [[J2, true, 'A', 'A', false]]);
check('names: no home: return bookmarks ("!A", "!AA") neither name a system nor stand against a name', $acts(['actions' => $named(wanderer_push_names($dn, [], $nsys([HOME => null, J2 => null, J3 => null]), 0, []))]),
    [[J2, true, 'A', 'A', false]]);
// a hole that closed: a name the push wrote stays on a system no connection holds any more: cleared (not one a user typed)
$closed = $d; unset($closed['conns'][J2 . ':' . J3], $closed['names'][J2 . ':' . J3]); $closed['systems'] = [HOME => true, J2 => true];
$crow = [J3 => ['state' => ['name' => 'AA', 'set' => true, 'via' => 'c-x']]];
check('names: its hole closed: the name the push wrote on the system is cleared', $acts(['actions' => array_values(array_filter(wanderer_push_names($closed, $crow, $nsys([HOME => null, J2 => 'A', J3 => 'AA']), HOME, [])['actions'],
    function ($a) { return $a['key'] === J3; }))]), [[J3, true, '', null, false]]);
check('names: ... not one a Wanderer user typed, nor while a connection holds it', [array_filter(wanderer_push_names($closed, [J3 => ['state' => ['name' => 'AA', 'set' => false]]], $nsys([HOME => null, J2 => 'A', J3 => 'AA']), HOME, [])['actions'], function ($a) { return $a['key'] === J3; }),
    array_filter(wanderer_push_names($closed, $crow, $nsys([HOME => null, J2 => 'A', J3 => 'AA']), HOME, [], [], [J2 . ':' . J3 => [J2, J3]])['actions'], function ($a) { return $a['key'] === J3; })], [[], []]);
// removed and added back in Wanderer (its temporary name cleared, a new connection): named again
$vw = $nsys([HOME => null, J2 => null]); $vw['conns'][HOME . ':' . J2] = ['id' => 'c-new', 'source' => HOME, 'target' => J2, 'have' => []];
$vrow = [HOME => ['state' => ['name' => null]], J2 => ['state' => ['name' => 'A', 'set' => true, 'via' => 'c-old']]];
check('names: a system Wanderer re-added (another connection): named again', $acts(wanderer_push_names($d, $vrow, $vw, HOME, [])), [[J2, true, 'A', 'A', false]]);
$vo = $nsys([HOME => null, J2 => 'AA']); $vo['conns'][HOME . ':' . J2] = ['id' => 'c-new', 'source' => HOME, 'target' => J2, 'have' => []];
$vrow2 = [HOME => ['state' => ['name' => null]], J2 => ['state' => ['name' => 'AA', 'set' => true, 'via' => 'c-old']]];
check('names: reached through another hole now, the push\'s own old name on the map: replaced', $acts(wanderer_push_names($d, $vrow2, $vo, HOME, [])), [[J2, true, 'A', 'A', false]]);
$dz = $d; unset($dz['names'][HOME . ':' . J2]);
check('names: ... or cleared when the new hole has none', $acts(wanderer_push_names($dz, $vrow2, $vo, HOME, [])), [[J2, true, '', null, false]]);
$vrow[J2]['state']['via'] = 'c-new';
check('names: the same connection: a blank there is a Wanderer user\'s clear, kept', $acts(wanderer_push_names($d, $vrow, $vw, HOME, [])), []);
$two = [1 => sigRow(1, 'aaa111', HOME), 2 => sigRow(2, 'bbb222', J2), 3 => sigRow(3, 'ccc333', HOME, 'wormhole', 'AA'), 4 => sigRow(4, 'ddd444', J2)];
$dtwo = wanderer_push_desired($two, [1 => $hl[1], 2 => ['id' => 2, 'initialID' => 3, 'secondaryID' => 4, 'type' => 'E004', 'parent' => 'initial', 'life' => 'stable', 'mass' => 'stable']], $types, $now);
check('names: two holes between the same systems: the connection\'s own (the older) names the system, not the other', $dtwo['names'], []);
$um = wanderer_push_names_unmark($nsys([HOME => null, J2 => 'A', J3 => 'Mine', 31000400 => 'Z']),
    [J2 => ['state' => ['name' => 'A', 'set' => true]], J3 => ['state' => ['name' => 'A', 'set' => true]], 31000400 => ['state' => ['name' => 'Z', 'set' => false]]]);
check('names: a name the push wrote doesn\'t mark a system; one typed in Wanderer does (also when Tripwire has the same)',
    [$um['systems'][J2]['marked'], $um['systems'][J3]['marked'], $um['systems'][31000400]['marked'], $um['systems'][HOME]['marked']], [false, true, true, true]);
$sp = wanderer_push_names($d, [], $nsys([HOME => null, J2 => null, J3 => null]), HOME, []);
check('names: a written name is the push\'s own, a found one not', [array_column($sp['actions'], 'set', 'key')[J2], array_column(wanderer_push_names($d, [], $nsys([HOME => null, J2 => 'A']), HOME, [])['actions'], 'set', 'key')[J2]], [true, false]);
$gone = $d; unset($gone['conns'][HOME . ':' . J2]); $gone['systems'] = [J2 => true, J3 => true];
check('names: a system out of Tripwire\'s chain but still on the map: left as it is (its hole may come back)',
    $acts(wanderer_push_names($gone, [J2 => ['state' => ['name' => 'A', 'set' => true]]], $nsys([HOME => null, J2 => 'A', J3 => null]), HOME, [], [], [HOME . ':' . J2 => [HOME, J2]])), [[J3, false, '', null, false]]);
check('names: and its record goes once it is off the map', $acts(['actions' => array_values(array_filter(wanderer_push_names($gone, [31000400 => ['state' => ['name' => 'A', 'set' => true]]], $nsys([HOME => null]), HOME, [])['actions'],
    function ($a) { return $a['key'] === 31000400; }))]), [[31000400, false, '', null, true]]);
check('names: a link records no name where Wanderer has none (so it is still sent)', [wanderer_push_link_state(['temporary_name' => 'A'], [])['temporary_name'],
    wanderer_push_link_state(['temporary_name' => 'A'], ['temporary_name' => 'X'])['temporary_name'], array_key_exists('temporary_name', wanderer_push_link_state(['type' => 'N062'], []))], [null, 'A', false]);
$named = ['systemID' => HOME, 'state' => ['eve_id' => 'ABC-123', 'temporary_name' => 'A']];
check('names: a create sends it', wanderer_push_sig_body($named)['temporary_name'], 'A');
check('names: an adopt keeps Wanderer\'s', wanderer_push_sig_body($named, null, ['temporary_name' => 'C2 west'])['temporary_name'], 'C2 west');
check('names: an update writing it sends Tripwire\'s', wanderer_push_sig_body($named, ['temporary_name'], ['temporary_name' => 'C2 west']), ['temporary_name' => 'A']);
check('names: an update clearing it sends a blank', wanderer_push_sig_body(['systemID' => HOME, 'state' => ['temporary_name' => null]], ['temporary_name'], ['temporary_name' => 'A']), ['temporary_name' => '']);
// the plan: a signature's name written only where wanderer_name_take says
$sk = HOME . ':abc123';
$sd = $d;
$splan = function ($desired, $have) use ($full, $map, $sk) {
    $w = $full; $w['sigs'][$sk]['have'] = array_filter($have, function ($v) { return $v !== null; });
    return array_map(function ($a) { return $a['op'] . ' ' . implode(',', $a['fields'] ?? []); }, wanderer_push_plan($desired, $map, $w));
};
$rn = $sd; $rn['sigs'][$sk]['state']['temporary_name'] = 'AB';
check('plan names: renamed in Tripwire: written', $splan($rn, $d['sigs'][$sk]['state']), ['update temporary_name']);
$wr = $d['sigs'][$sk]['state']; $wr['temporary_name'] = 'Bob';
check('plan names: renamed in Wanderer only: kept', $splan($sd, $wr), []);
check('plan names: both renamed: Tripwire\'s goes', $splan($rn, $wr), ['update temporary_name']);
$cl = $sd; $cl['sigs'][$sk]['state']['temporary_name'] = null;
check('plan names: cleared in Tripwire: the push\'s own cleared', $splan($cl, $d['sigs'][$sk]['state']), ['update temporary_name']);
check('plan names: cleared in Tripwire: Wanderer\'s own kept (only recorded)', $splan($cl, $wr), ['rebase ']);

echo ($failures ? "FAILED $failures of $count" : "OK: $count checks") . "\n";
exit($failures ? 1 : 0);
