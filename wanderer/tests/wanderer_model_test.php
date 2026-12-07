<?php
// Fork-owned: the pure part of the Wanderer map sync (wanderer/model.php, http.php URL checks, sse.php parsing, token
// sealing). No database, no network. The snapshot is the dev stack's fake Wanderer map (docker/dev/wanderer-fixtures/
// map.json), in the shapes Wanderer's API returns.
//   docker compose -f docker-compose.dev.yml exec -T app php wanderer/tests/wanderer_model_test.php
if (php_sapi_name() !== 'cli') { http_response_code(404); exit(); }

require_once(__DIR__ . '/../wanderer.inc.php');
require_once(__DIR__ . '/../sse.php');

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

/** The fixture with its {{now-..}} times filled in, as the fake Wanderer serves it */
function fixture() {
    $text = preg_replace_callback('/\{\{now(?:-(\d+)([smhd]))?\}\}/', function ($m) {
        $mult = ['s' => 1, 'm' => 60, 'h' => 3600, 'd' => 86400][$m[2] ?? 's'];
        return gmdate('Y-m-d\TH:i:s', time() - (int) ($m[1] ?? 0) * $mult) . '.000000Z';
    }, file_get_contents(__DIR__ . '/../../docker/dev/wanderer-fixtures/map.json'));
    return json_decode($text, true);
}
function snapshot(array $f) {
    $visible = array_values(array_filter($f['systems'], function ($s) { return $s['visible']; }));
    $on = array_column($visible, 'solar_system_id');
    return [['data' => ['systems' => $visible, 'connections' => $f['connections']]],
        ['data' => array_values(array_filter($f['signatures'], function ($s) use ($on) { return !$s['deleted'] && in_array($s['solar_system_id'], $on, true); }))],
        ['data' => $f['structures']]];
}

// ---- small helpers ----
check('sig id', wanderer_sig_id('ABC-123'), 'abc123');
check('sig id lower', wanderer_sig_id('abc123'), 'abc123');
check('sig id partial', wanderer_sig_id('ABC'), null);
check('hole code', wanderer_hole_code(' h296 '), 'H296');
check('hole code none', wanderer_hole_code('Unknown'), null);
check('group en', wanderer_group('Data Site'), 'data');
check('group ru', wanderer_group('Газовый район'), 'gas');
check('group de', wanderer_group('Wurmloch'), 'wormhole');
check('group other', wanderer_group('Cosmic Signature'), 'unknown');
check('is signature', wanderer_is_signature(['kind' => 'Cosmic Signature']), true);
check('anomaly', wanderer_is_signature(['kind' => 'Cosmic Anomaly']), false);
check('labels json', wanderer_labels('{"customLabel":"Ess","labels":["la","lb"]}'), ['Ess', 'LA', 'LB']);
check('labels csv', wanderer_labels('la, lb'), ['LA', 'LB']);
check('life normal', wanderer_life(0), ['stable', null, 86400]);
check('life eol', wanderer_life(1), ['critical', '1h', 86400]);
check('life 4h', wanderer_life(2), ['critical', '4h', 86400]);
check('life 16h hole', wanderer_life(4), ['stable', null, 57600]);
check('life 48h', wanderer_life(6), ['stable', null, 172800]);
// Life timer: time_status is the life LEFT from when it was set (Wanderer's get_new_time_status)
$T = 1764800000;
$left = function ($ts, $from) use ($T) { return strtotime(wanderer_hole_left($ts, $from, $T)) - $T; };
check('life left: EOL 1h from now', $left(1, $T), 3600);
check('life left: 4h', $left(2, $T), 4 * 3600);
check('life left: 4.5h (fresh frigate hole)', $left(3, $T), 16200);
check('life left: 16h', $left(4, $T), 16 * 3600);
check('life left: 24h', $left(5, $T), 24 * 3600);
check('life left: 48h', $left(6, $T), 48 * 3600);
check('life left: 0 (Wanderer default) is 24h', $left(0, $T), 24 * 3600);
check('life left: counts from when it was set', $left(5, $T - 6 * 3600), 18 * 3600);
// EOL / 4h keep to their life-states band (<1h, <4h; EOL once past 0) and are only kept clear of wormholeClean
// (lifeLeft + 10% of lifeLength = 2.4 h for these)
check('life left: EOL seen 50 min after it was set: 10 min (<1h)', $left(1, $T - 3000), 600);
check('life left: EOL set 2 h ago: past (EOL), not pushed up a band', $left(1, $T - 7200), -3600);
check('life left: EOL near the clean-up: pushed clear of it, still EOL', $left(1, $T - 3 * 3600), WANDERER_KEEP_PUSH - 8640);
check('life left: just over the keep-alive stays', $left(1, $T - 1800), 1800);
check('life left: 4h status never above its band', $left(2, $T), 14400);
check('critical floor: slack too short to stay EOL -> just clear of the clean-up', strtotime(date('Y-m-d H:i:s', wanderer_critical_floor($T - 3600, 16200, $T))) - $T, WANDERER_KEEP_CRITICAL_MIN - 1620);
check('life left: a stable status is kept out of the automatic EOL (under 4 h 20 min -> 5 h 30 min)', $left(5, $T - 21 * 3600), WANDERER_KEEP_PUSH_STABLE);
check('life left: a fresh 4.5 h status stays 4.5 h', $left(3, $T), 16200);
check('life left: a set time in the future counts from now', $left(2, $T + 9999), 4 * 3600);
check('mass', [wanderer_mass(0), wanderer_mass(1), wanderer_mass(2)], ['stable', 'destab', 'critical']);
check('type on A', wanderer_hole_type('H296', 'K162', null, 2), ['H296', 'initial']);
check('type on B', wanderer_hole_type('K162', 'N062', null, 2), ['N062', 'secondary']);
check('K162 on A only', wanderer_hole_type('K162', null, null, 2), ['????', 'secondary']);
check('K162 on B only', wanderer_hole_type(null, 'K162', null, 2), ['????', 'initial']);
check('K162 frigate size', wanderer_hole_type('K162', null, null, 0), ['SML', 'secondary']);
check('nothing, medium', wanderer_hole_type(null, null, null, 1), ['MED', null]);
check('nothing, large', wanderer_hole_type(null, null, null, 2), [null, null]);
check('connection type', wanderer_hole_type(null, null, 'B274', 2), ['B274', null]);
check('slug', wanderer_clean_slug('otherworld-chain'), 'otherworld-chain');
check('slug from URL', wanderer_clean_slug('https://wanderer.ltd/otherworld-chain'), 'otherworld-chain');
check('slug bad', wanderer_clean_slug('../etc'), null);
check('token hint', wanderer_token_hint('abcdefgh1234'), '1234');

// ---- the snapshot ----
$f = fixture();
[$sys, $sigs, $structs] = snapshot($f);
$m = wanderer_model($sys, $sigs, $structs, 'Otherworld Chain');
check('systems (Jita is hidden)', $m['stats']['systems'], 6);
check('wormhole connections', $m['stats']['connections'], 3);
check('gates skipped', $m['stats']['gates'], 1);
check('unconnected (Hek, Rens)', $m['stats']['unconnected'], 2);
check('anomalies skipped', $m['stats']['anomalies'], 1);
check('home', $m['stats']['homeSystemID'], 31002238);
$h1 = $m['holes']['c0000000-0000-4000-8000-000000000001'];
check('hole 1 ends', [$h1['a'], $h1['b']], [31002238, 31000376]);
check('hole 1 sigs', [$h1['state']['sigA'], $h1['state']['sigB']], ['abc123', 'xyz789']);
check('hole 1 type', [$h1['state']['type'], $h1['state']['parent']], ['D383', 'initial']);
$h2 = $m['holes']['c0000000-0000-4000-8000-000000000002'];
check('hole 2 one side scanned', [$h2['state']['sigA'], $h2['state']['sigB'], $h2['state']['type'], $h2['state']['mass']], ['low111', null, 'A239', 'destab']);
$h3 = $m['holes']['c0000000-0000-4000-8000-000000000003'];
check('hole 3 eol 4h', [$h3['state']['life'], $h3['state']['eol']], ['critical', '4h']);
check('hole 3 type', $h3['state']['type'], 'N062');
check('time status in the state', [$m['holes']['c0000000-0000-4000-8000-000000000001']['state']['timeStatus'] ?? null, $m['holes']['c0000000-0000-4000-8000-000000000003']['state']['timeStatus'] ?? null], [5, 2]);
check('status set at most at the last change', $m['holes']['c0000000-0000-4000-8000-000000000001']['statusFrom'] !== null, true);
check('whsig (K162 not on a connection)', array_keys($m['whsigs']), ['51000000-0000-4000-8000-000000000007']);
$w = $m['whsigs']['51000000-0000-4000-8000-000000000007']['state'];
check('whsig fields', [$w['sig'], $w['type'], $w['parent'], $w['dest'], $w['life'], $w['eol']], ['mno345', '????', 'secondary', 0, 'critical', '1h']);
check('sites', array_map(function ($s) { return [$s['state']['sig'], $s['state']['type']]; }, array_values($m['sigs'])), [['ghi789', 'data'], ['jkl012', 'gas']]);
check('deleted sig skipped', isset($m['sigs']['51000000-0000-4000-8000-000000000009']), false);
check('notes', array_keys($m['notes']), [31002238, 31000376]);
$note = $m['notes']['31000376']['state']['html'];
check('note escaped', strpos($note, '&lt;b&gt;careful&lt;/b&gt;') !== false && strpos($note, '<b>careful') === false, true);
check('note heading', strpos($note, '<strong>From Wanderer</strong> (Otherworld Chain)') === 0 || strpos($note, '<p><strong>From Wanderer</strong> (Otherworld Chain)') === 0, true);
check('note home', strpos($m['notes']['31002238']['state']['html'], 'Status: Home') !== false, true);
$st = $m['structures']['57000000-0000-4000-8000-000000000001']['state'];
check('structure', [$st['typeID'], $st['name'], $st['ownerID'], $st['state'], $st['timerKind']], [35832, 'Otherworld HQ', 1164409536, 'online', null]);
check('structures unread', wanderer_model($sys, $sigs, null)['structures'], []);
$xss = $f;
$xss['systems'][0]['custom_name'] = '<script>alert(1)</script>';
$xm = wanderer_model(snapshot($xss)[0], $sigs, null, '<img src=x>');
check('custom name escaped', strpos($xm['notes']['31002238']['state']['html'], '<script>') === false && strpos($xm['notes']['31002238']['state']['html'], '<img') === false, true);

// ---- the plan ----
$empty = ['sigs' => [], 'holes' => [], 'notes' => [], 'structures' => []];
$plan = wanderer_plan($m, [], $empty);
$ops = array_count_values(array_map(function ($a) { return $a['op'] . ':' . $a['kind']; }, $plan));
check('first plan creates everything', $ops, ['create:hole' => 3, 'create:whsig' => 1, 'create:sig' => 2, 'create:note' => 2, 'create:structure' => 1]);

// Tripwire already has: a bare automapper hole J115405 -> J105443, a native combat site, and GHI-789 scanned by hand
$tw = ['sigs' => [
        2 => ['id' => 2, 'signatureID' => null, 'systemID' => 31002238, 'type' => 'wormhole'],
        3 => ['id' => 3, 'signatureID' => null, 'systemID' => 31000007, 'type' => 'wormhole'],
        4 => ['id' => 4, 'signatureID' => 'qqq111', 'systemID' => 31002238, 'type' => 'combat'],
        5 => ['id' => 5, 'signatureID' => 'ghi789', 'systemID' => 31002238, 'type' => 'unknown']],
    'holes' => [1 => ['id' => 1, 'initialID' => 2, 'secondaryID' => 3, 'type' => null, 'parent' => 'initial', 'life' => 'stable', 'mass' => 'stable']],
    'notes' => [], 'structures' => []];
$plan = wanderer_plan($m, [], $tw);
$by = [];
foreach ($plan as $a) $by[$a['op'] . ':' . $a['key']] = $a;
check('bare hole adopted', $by['adopt:c0000000-0000-4000-8000-000000000003']['target'] ?? null, ['hole' => 1]);
check('hand-scanned site adopted', $by['adopt:51000000-0000-4000-8000-000000000005']['target'] ?? null, ['sig' => 5, 'hole' => null]);
check('native sig untouched', array_filter($plan, function ($a) { return isset($a['target']['sig']) && $a['target']['sig'] === 4; }), []);
check('no delete without mapping', array_filter($plan, function ($a) { return $a['op'] === 'delete'; }), []);

// Second run, nothing changed in Wanderer: nothing to do
$mapping = [];
$ids = ['hole' => [10, 11, 12], 'whsig' => [13, 14, 15], 'sig' => [16], 'note' => [17], 'structure' => [18]];
$tw2 = ['sigs' => [], 'holes' => [], 'notes' => [], 'structures' => []];
$n = 100;
foreach (['holes' => 'hole', 'whsigs' => 'whsig', 'sigs' => 'sig', 'notes' => 'note', 'structures' => 'structure'] as $list => $kind) {
    foreach ($m[$list] as $key => $obj) {
        $n += 3;
        if ($kind === 'hole' || $kind === 'whsig') {
            $tw2['holes'][$n] = ['id' => $n, 'initialID' => $n + 1, 'secondaryID' => $n + 2, 'type' => null, 'parent' => null, 'life' => 'stable', 'mass' => 'stable'];
            $tw2['sigs'][$n + 1] = ['id' => $n + 1, 'signatureID' => null, 'systemID' => 31002238, 'type' => 'wormhole'];
            $tw2['sigs'][$n + 2] = ['id' => $n + 2, 'signatureID' => null, 'systemID' => 31000376, 'type' => 'wormhole'];
            $mids = [$n, $n + 1, $n + 2];
        } elseif ($kind === 'sig') { $tw2['sigs'][$n] = ['id' => $n, 'signatureID' => $obj['state']['sig'], 'systemID' => $obj['systemID'], 'type' => 'data']; $mids = [$n]; }
        elseif ($kind === 'note') { $tw2['notes'][$n] = ['id' => $n, 'systemID' => $obj['systemID'], 'own' => true]; $mids = [$n]; }
        else { $tw2['structures'][$n] = ['id' => $n, 'systemID' => $obj['systemID'], 'typeID' => 35832, 'name' => 'x', 'gone' => false]; $mids = [$n]; }
        $mapping[$kind . ':' . $key] = ['kind' => $kind, 'key' => (string) $key, 'ids' => $mids, 'origin' => 'created', 'quiet' => false, 'dismissed' => false, 'state' => $obj['state']];
    }
}
check('unchanged: no actions', wanderer_plan($m, $mapping, $tw2), []);

// Wanderer: hole 1 EOL, a new relic site, hole 2 deleted (with its signature)
$f2 = $f;
$f2['connections'][0]['time_status'] = 1;
array_splice($f2['connections'], 1, 1);
$f2['signatures'][2]['deleted'] = true;
$f2['signatures'][] = ['id' => 'new-relic', 'solar_system_id' => 31002238, 'eve_id' => 'REL-555', 'name' => 'Ruined Sansha Temple', 'type' => null, 'linked_system_id' => null,
    'kind' => 'Cosmic Signature', 'group' => 'Relic Site', 'custom_info' => null, 'deleted' => false, 'inserted_at' => gmdate('Y-m-d\TH:i:s\Z')];
[$s2, $g2, $t2] = snapshot($f2);
$m2 = wanderer_model($s2, $g2, $t2, 'Otherworld Chain');
$plan = wanderer_plan($m2, $mapping, $tw2);
$got = array_map(function ($a) { return $a['op'] . ':' . $a['kind'] . ':' . $a['key'] . (isset($a['fields']) ? ':' . implode(',', $a['fields']) : ''); }, $plan);
check('changes (gone once: only missed)', $got, ['miss:hole:c0000000-0000-4000-8000-000000000002', 'update:hole:c0000000-0000-4000-8000-000000000001:life,eol,timeStatus', 'create:sig:new-relic']);
// Both ways (opts both): what Tripwire has already (the push sent it, or a pilot set the same) isn't written, only rebased
$h1key = 'c0000000-0000-4000-8000-000000000001';
$h1id = $mapping['hole:' . $h1key]['ids'][0];
$opsOf = function ($plan) { return array_map(function ($a) { return $a['op'] . ':' . $a['kind'] . ':' . $a['key'] . (isset($a['fields']) ? ':' . implode(',', $a['fields']) : ''); }, $plan); };
check('both ways: a change Tripwire lacks comes in', $opsOf(wanderer_plan($m2, $mapping, $tw2, ['both' => true])), $got);
$tw3 = $tw2; $tw3['holes'][$h1id]['life'] = $m2['holes'][$h1key]['state']['life'];
check('both ways: one Tripwire has already is rebased', $opsOf(wanderer_plan($m2, $mapping, $tw3, ['both' => true])),
    ['rebase:hole:' . $h1key, 'miss:hole:c0000000-0000-4000-8000-000000000002', 'create:sig:new-relic']);
check('one way: still written', $opsOf(wanderer_plan($m2, $mapping, $tw3)), $got);
$f3 = $f; $f3['signatures'][4]['name'] = 'Renamed in Wanderer';
[$s3, $g3, $t3] = snapshot($f3);
$m3 = wanderer_model($s3, $g3, $t3, 'Otherworld Chain');
$skey = $f['signatures'][4]['id'];
$tw4 = $tw2; $tw4['sigs'][$mapping['sig:' . $skey]['ids'][0]]['name'] = 'Renamed in Wanderer';
check('both ways: a signature name Tripwire has already: rebased', $opsOf(wanderer_plan($m3, $mapping, $tw4, ['both' => true])), ['rebase:sig:' . $skey]);
check('both ways: one Tripwire has otherwise comes in', $opsOf(wanderer_plan($m3, $mapping, $tw2, ['both' => true])), ['update:sig:' . $skey . ':name']);
// Adopting what Tripwire has: linked as it is (holes and signatures; structures fill in as usual)
$bothAdopt = array_values(array_filter(wanderer_plan($m, [], $tw, ['both' => true]), function ($a) { return $a['op'] === 'adopt'; }));
check('both ways: adopts link without writing', array_map(function ($a) { return [$a['kind'], !empty($a['link'])]; }, $bothAdopt),
    array_map(function ($a) { return [$a['kind'], $a['kind'] !== 'structure']; }, $bothAdopt));
check('both ways: there is something to adopt', count($bothAdopt) >= 2, true);
// Tripwire's clean-up removed a signature: brought back, unless the push created it (Tripwire's own: the push removes it)
$gone = $tw2; unset($gone['sigs'][$mapping['sig:' . $skey]['ids'][0]]);
$expired = $mapping; $expired['sig:' . $skey]['expiresAt'] = time() - 60;
check('cleaned up: brought back', $opsOf(wanderer_plan($m, $expired, $gone, ['both' => true])), ['create:sig:' . $skey]);
check('unless the push created it: left to the push', $opsOf(wanderer_plan($m, $expired, $gone, ['both' => true, 'sent' => [$skey => true]])), ['dismiss:sig:' . $skey]);
check('one way: adopts fill in', array_values(array_filter(wanderer_plan($m, [], $tw), function ($a) { return !empty($a['link']); })), []);

$mappingMissed = $mapping;
$mappingMissed['hole:c0000000-0000-4000-8000-000000000002']['missing'] = 1;
$got = array_map(function ($a) { return $a['op'] . ':' . $a['key']; }, wanderer_plan($m2, $mappingMissed, $tw2));
check('gone twice in a row: deleted', in_array('delete:c0000000-0000-4000-8000-000000000002', $got, true), true);
$got = array_map(function ($a) { return $a['op'] . ':' . $a['key']; }, wanderer_plan($m, $mappingMissed, $tw2));
check('back again: seen, nothing removed', $got, ['seen:c0000000-0000-4000-8000-000000000002']);

// Broken answers never remove anything: no systems at all (Wanderer answers [] on its own database errors)
$none = wanderer_model(['data' => ['systems' => [], 'connections' => []]], ['data' => []], ['data' => []], 'Otherworld Chain');
$plan = wanderer_plan($none, $mappingMissed, $tw2);
check('no systems: hold, nothing removed or missed', array_map(function ($a) { return $a['op'] . ':' . $a['key']; }, $plan), ['hold:empty']);
check('no systems: even when approved', array_map(function ($a) { return $a['op']; }, wanderer_plan($none, $mappingMissed, $tw2, ['approve' => 999])), ['hold']);

/** Runs the plan $runs times, $gap seconds apart from $t0, carrying the missing counters as apply.php does; returns each run's ops */
function simulate(array $model, array $mapping, array $tw, array $times, array $opts = []) {
    $out = [];
    foreach ($times as $t) {
        $plan = wanderer_plan($model, $mapping, $tw, $opts + ['now' => $t]);
        foreach ($plan as $a) {
            $mk = $a['kind'] . ':' . $a['key'];
            if ($a['op'] === 'miss') { if (!$mapping[$mk]['missing']) $mapping[$mk]['missingSince'] = $t; $mapping[$mk]['missing']++; }
            elseif ($a['op'] === 'delete' || $a['op'] === 'forget') unset($mapping[$mk]);
            elseif ($a['op'] === 'update') $mapping[$mk]['state'] = $a['obj']['state'];
        }
        $ops = array_count_values(array_map(function ($a) { return $a['op'] . ($a['op'] === 'hold' ? ':' . $a['key'] . ':' . $a['count'] : ''); }, $plan));
        unset($ops['update']);
        ksort($ops);
        $out[] = $ops;
    }
    return $out;
}
foreach ($mapping as &$row) { $row['missing'] = 0; $row['missingSince'] = null; }
unset($row);
$t0 = 1764800000;

// All signatures wiped after downtime (systems and holes fine, signature list empty): held at first, still counted,
// removed once missing from 3 snapshots spanning 15 minutes
$nosigs = wanderer_model($sys, ['data' => []], $structs, 'Otherworld Chain');
check('signatures wiped: held, then removed after 3 snapshots and 15 min', simulate($nosigs, $mapping, $tw2, [$t0, $t0 + 300, $t0 + 600, $t0 + 960]),
    [['hold:sigs:3' => 1, 'miss' => 3], ['hold:sigs:3' => 1, 'miss' => 3], ['hold:sigs:3' => 1, 'miss' => 3], ['delete' => 3]]);
check('signatures wiped: 3 snapshots are not enough before 15 min', simulate($nosigs, $mapping, $tw2, [$t0, $t0 + 60, $t0 + 120, $t0 + 180])[3], ['hold:sigs:3' => 1, 'miss' => 3]);
check('signatures wiped: 15 min with fewer snapshots is not enough either', simulate($nosigs, $mapping, $tw2, [$t0, $t0 + 960])[1], ['hold:sigs:3' => 1, 'miss' => 3]);
$held = array_values(array_filter(wanderer_plan($nosigs, $mapping, $tw2, ['now' => $t0]), function ($a) { return $a['op'] === 'hold'; }))[0];
check('hold says when they go on their own', $held['releaseAt'], $t0 + WANDERER_HOLD_SECONDS);
check('approved by an admin: removed in the same run', simulate($nosigs, $mapping, $tw2, [$t0], ['approve' => 3])[0], ['delete' => 3]);
check('approval for fewer than are missing: still held', simulate($nosigs, $mapping, $tw2, [$t0], ['approve' => 2])[0], ['hold:sigs:3' => 1, 'miss' => 3]);
// A big share gone at once (here 6 extra synced sites Wanderer no longer has): the same rule
$big = $mapping;
$twBig = $tw2;
for ($i = 0; $i < 6; $i++) {
    $twBig['sigs'][700 + $i] = ['id' => 700 + $i, 'signatureID' => 'big' . (100 + $i), 'systemID' => 31002238, 'type' => 'data'];
    $big['sig:gone-' . $i] = ['kind' => 'sig', 'key' => 'gone-' . $i, 'ids' => [700 + $i], 'origin' => 'created', 'quiet' => false, 'dismissed' => false, 'missing' => 0,
        'missingSince' => null, 'state' => ['sig' => 'big' . (100 + $i), 'type' => 'data', 'name' => null, 'lifeLength' => WANDERER_SITE_LIFE]];
}
check('big share: held 3 snapshots, then removed', simulate($m, $big, $twBig, [$t0, $t0 + 120, $t0 + 900, $t0 + 1020]),
    [['hold:share:6' => 1, 'miss' => 6], ['hold:share:6' => 1, 'miss' => 6], ['delete' => 6], []]);
check('big share approved: removed now', simulate($m, $big, $twBig, [$t0], ['approve' => 6])[0], ['delete' => 6]);
// Several maps: what another linked map still has is only let go of (after the same two snapshots), and not held
$kept = ['kept' => function ($row) { return strpos($row['key'], 'gone-') === 0; }];
check('kept by another map: let go of after two snapshots, never held', simulate($m, $big, $twBig, [$t0, $t0 + 120], $kept), [['miss' => 6], ['forget' => 6]]);
// Downtime: many holes expire in Wanderer at once (6 extra synced holes gone, live map: snapshots 15 min apart)
$dt = $mapping;
$twDt = $tw2;
for ($i = 0; $i < 6; $i++) {
    $hid = 800 + 3 * $i;
    $twDt['holes'][$hid] = ['id' => $hid, 'initialID' => $hid + 1, 'secondaryID' => $hid + 2, 'type' => 'H296', 'parent' => 'initial', 'life' => 'stable', 'mass' => 'stable'];
    $twDt['sigs'][$hid + 1] = ['id' => $hid + 1, 'signatureID' => null, 'systemID' => 31002238, 'type' => 'wormhole'];
    $twDt['sigs'][$hid + 2] = ['id' => $hid + 2, 'signatureID' => null, 'systemID' => 31000376, 'type' => 'wormhole'];
    $dt['hole:expired-' . $i] = ['kind' => 'hole', 'key' => 'expired-' . $i, 'ids' => [$hid, $hid + 1, $hid + 2], 'origin' => 'created', 'quiet' => false, 'dismissed' => false,
        'missing' => 0, 'missingSince' => null, 'state' => []];
}
check('downtime: expired holes held, then gone after 3 snapshots over 15 min (never held forever)', simulate($m, $dt, $twDt, [$t0, $t0 + 900, $t0 + 1800, $t0 + 2700]),
    [['hold:share:6' => 1, 'miss' => 6], ['hold:share:6' => 1, 'miss' => 6], ['delete' => 6], []]);
check('a small removal is not held (two-step only)', simulate($m, array_slice($big, 0, count($big) - 4, true), $twBig, [$t0, $t0 + 120]), [['miss' => 2], ['delete' => 2]]);

// A synced hole side gets a signature ID a scout already scanned there as a plain signature: that one is taken over
$f7 = $f;
$f7['signatures'][] = ['id' => 'far-side', 'solar_system_id' => 30002537, 'eve_id' => 'ZZZ-999', 'name' => null, 'type' => 'K162', 'linked_system_id' => 31000376,
    'kind' => 'Cosmic Signature', 'group' => 'Wormhole', 'custom_info' => null, 'deleted' => false, 'inserted_at' => gmdate('Y-m-d\TH:i:s\Z')];
[$s7, $g7, $t7] = snapshot($f7);
$tw7 = $tw2;
$tw7['sigs'][900] = ['id' => 900, 'signatureID' => 'zzz999', 'systemID' => 30002537, 'type' => 'unknown'];
$upd = array_values(array_filter(wanderer_plan(wanderer_model($s7, $g7, $t7, 'Otherworld Chain'), $mapping, $tw7), function ($a) { return $a['op'] === 'update'; }));
check('far side: plain sig absorbed', [count($upd), $upd[0]['key'] ?? null, $upd[0]['absorb'] ?? null], [1, 'c0000000-0000-4000-8000-000000000002', ['b' => 900]]);

// Thera is a real system
$f8 = $f;
$f8['signatures'][6]['custom_info'] = '{"k162Type":"thera"}';
[$s8, $g8, $t8] = snapshot($f8);
check('whsig to Thera', wanderer_model($s8, $g8, $t8)['whsigs']['51000000-0000-4000-8000-000000000007']['state']['dest'], 31000005);

// Someone deleted a synced signature in Tripwire: dismissed once, then left alone (not created again)
$tw3 = $tw2;
$siteKey = array_keys($m['sigs'])[0];
unset($tw3['sigs'][$mapping['sig:' . $siteKey]['ids'][0]]);
$plan = wanderer_plan($m, $mapping, $tw3);
check('deleted in Tripwire: dismiss', array_map(function ($a) { return $a['op'] . ':' . $a['key']; }, $plan), ['dismiss:' . $siteKey]);
$mapping3 = $mapping;
$mapping3['sig:' . $siteKey]['dismissed'] = true;
check('dismissed: left alone', wanderer_plan($m, $mapping3, $tw3), []);
$f4 = $f;
foreach ($f4['signatures'] as &$sg) if ($sg['id'] === $siteKey) $sg['deleted'] = true;
unset($sg);
[$s4, $g4, $t4] = snapshot($f4);
check('dismissed and gone from Wanderer: missed once', array_map(function ($a) { return $a['op']; }, wanderer_plan(wanderer_model($s4, $g4, $t4, 'Otherworld Chain'), $mapping3, $tw3)), ['miss']);
$mapping3['sig:' . $siteKey]['missing'] = 1;
check('dismissed and gone twice: forgotten', array_map(function ($a) { return $a['op']; }, wanderer_plan(wanderer_model($s4, $g4, $t4, 'Otherworld Chain'), $mapping3, $tw3)), ['forget']);

// A user edited the synced note: the sync leaves it (dismiss), never deletes it
$tw5 = $tw2;
$noteID = $mapping['note:31002238']['ids'][0];
$tw5['notes'][$noteID]['own'] = false;
check('edited note dismissed', array_map(function ($a) { return $a['op'] . ':' . $a['key']; }, wanderer_plan($m, $mapping, $tw5)), ['dismiss:31002238']);

// Gone from Tripwire, still in Wanderer: removed by Tripwire's clean-up (back, quietly) or by a user (dismissed)?
$opsOf = function ($plan) { return array_map(function ($a) { return $a['op'] . ':' . $a['key'] . (!empty($a['quiet']) ? ':quiet' : ''); }, $plan); };
$soon = $mapping;
$soon['sig:' . $siteKey]['expiresAt'] = time() + 3600;
$gone = $mapping;
$gone['sig:' . $siteKey]['expiresAt'] = time() - 60;
$siteObj = $m['sigs'][$siteKey];
$byUser = ['wh' => [], 'sig' => [$siteObj['systemID'] . ':' . strtolower($siteObj['state']['sig']) => true]];
$noneByUser = ['wh' => [], 'sig' => []];
check('audit log off, before its expiry: a user deleted it', $opsOf(wanderer_plan($m, $soon, $tw3 + ['userDeleted' => null])), ['dismiss:' . $siteKey]);
check('audit log off, past its expiry: back, quietly', $opsOf(wanderer_plan($m, $gone, $tw3 + ['userDeleted' => null])), ['create:' . $siteKey . ':quiet']);
check('audit log, no user delete: cleaned up, back before its expiry too', $opsOf(wanderer_plan($m, $soon, $tw3 + ['userDeleted' => $noneByUser])), ['create:' . $siteKey . ':quiet']);
check('audit log, a user deleted it: dismissed even past its expiry', $opsOf(wanderer_plan($m, $gone, $tw3 + ['userDeleted' => $byUser])), ['dismiss:' . $siteKey]);
check('no expiry recorded (never expires): dismissed', $opsOf(wanderer_plan($m, $mapping, $tw3 + ['userDeleted' => $noneByUser])), ['dismiss:' . $siteKey]);
// cleaned up while pilots mapped the hole again (a bare automapper hole between the same systems): adopted, not duplicated
$hk = 'c0000000-0000-4000-8000-000000000001';
$hObj = $m['holes'][$hk];
$tw10 = $tw2;
unset($tw10['holes'][$mapping['hole:' . $hk]['ids'][0]], $tw10['sigs'][$mapping['hole:' . $hk]['ids'][1]], $tw10['sigs'][$mapping['hole:' . $hk]['ids'][2]]);
$tw10['holes'][900] = ['id' => 900, 'initialID' => 901, 'secondaryID' => 902, 'type' => null, 'parent' => null, 'life' => 'stable', 'mass' => 'stable'];
$tw10['sigs'][901] = ['id' => 901, 'signatureID' => null, 'systemID' => $hObj['a'], 'type' => 'wormhole'];
$tw10['sigs'][902] = ['id' => 902, 'signatureID' => null, 'systemID' => $hObj['b'], 'type' => 'wormhole'];
$mapping10 = $mapping;
$mapping10['hole:' . $hk]['expiresAt'] = time() - 60;
$mapping10['hole:' . $hk]['origin'] = 'adopted';
$back = array_values(array_filter(wanderer_plan($m, $mapping10, $tw10 + ['userDeleted' => null]), function ($a) use ($hk) { return $a['key'] === $hk; }));
check('cleaned up, mapped again meanwhile: adopted, quietly, origin kept', array_map(function ($a) { return [$a['op'], $a['target'] ?? null, $a['quiet'] ?? false, $a['origin'] ?? null]; }, $back),
    [['adopt', ['hole' => 900], true, 'adopted']]);
unset($tw10['holes'][900], $tw10['sigs'][901], $tw10['sigs'][902]);
$back = array_values(array_filter(wanderer_plan($m, $mapping10, $tw10 + ['userDeleted' => null]), function ($a) use ($hk) { return $a['key'] === $hk; }));
check('cleaned up, nothing to adopt: created, quietly, origin kept', array_map(function ($a) { return [$a['op'], $a['quiet'] ?? false, $a['origin'] ?? null]; }, $back), [['create', true, 'adopted']]);

// A site that turns into a hole's signature: adopted by the hole, the old site mapping forgotten (no delete)
$f6 = $f;
$f6['signatures'][4]['group'] = 'Wormhole';
$f6['signatures'][4]['type'] = 'C247';
$f6['signatures'][4]['linked_system_id'] = 31000376;
$f6['connections'][] = ['id' => 'c-new', 'solar_system_source' => 31002238, 'solar_system_target' => 31000376, 'mass_status' => 0, 'time_status' => 0, 'ship_size_type' => 2, 'type' => 0, 'wormhole_type' => null, 'inserted_at' => null];
[$s6, $g6, $t6] = snapshot($f6);
$plan = wanderer_plan(wanderer_model($s6, $g6, $t6, 'Otherworld Chain'), $mapping, $tw2);
$got = array_map(function ($a) { return $a['op'] . ':' . $a['kind'] . ':' . $a['key']; }, $plan);
check('site became hole: adopt then forget', [in_array('adopt:hole:c-new', $got, true), in_array('forget:sig:' . $siteKey, $got, true), count(array_filter($got, function ($g) { return strpos($g, 'delete') === 0; }))], [true, true, 0]);
$adopt = array_values(array_filter($plan, function ($a) { return $a['op'] === 'adopt'; }))[0];
check('adopt keeps origin created', $adopt['target']['origin'] ?? null, 'created');

// ---- unlinked signatures (Wanderer pilots seldom link a signature to its connection): no duplicate holes ----
// Home (31002238) with holes to X (31000376) and Y (31000007); Z (31000100) on the map with no connection
$H = 31002238; $X = 31000376; $Y = 31000007; $Z = 31000100;
$usnap = function (array $conns, array $sigs) use ($H, $X, $Y, $Z) {
    $systems = [];
    foreach ([$H, $X, $Y, $Z] as $i => $id) $systems[] = ['solar_system_id' => $id, 'original_name' => 'S' . $i, 'status' => 0, 'visible' => true];
    $c = [];
    foreach ($conns as $id => [$a, $b]) $c[] = ['id' => $id, 'solar_system_source' => $a, 'solar_system_target' => $b, 'type' => 0, 'time_status' => 0,
        'mass_status' => 0, 'ship_size_type' => 2, 'inserted_at' => '2026-12-06T10:00:00.000000Z', 'updated_at' => '2026-12-06T10:00:00.000000Z'];
    $s = [];
    foreach ($sigs as $id => $sig) $s[] = $sig + ['id' => $id, 'kind' => 'Cosmic Signature', 'group' => 'Wormhole', 'type' => null, 'linked_system_id' => null,
        'inserted_at' => '2026-12-06T10:00:00.000000Z', 'updated_at' => '2026-12-06T10:00:00.000000Z'];
    return wanderer_model(['data' => ['systems' => $systems, 'connections' => $c]], ['data' => $s], null, 'Test');
};
$why = function ($model) { return array_map(function ($d) { return $d['why']; }, $model['dropped']); };
$uops = function ($plan) { return array_map(function ($a) { return $a['op'] . ':' . $a['kind'] . ':' . $a['key']; }, $plan); };
$noTw = ['sigs' => [], 'holes' => [], 'notes' => [], 'structures' => []];
// What the apply would leave: every create in Tripwire and in the mapping (origin created)
$simulate = function (array $model, array $plan) {
    $tw = ['sigs' => [], 'holes' => [], 'notes' => [], 'structures' => []];
    $mapping = [];
    $n = 1000;
    foreach ($plan as $a) {
        if ($a['op'] !== 'create') continue;
        $o = $a['obj'];
        $st = $o['state'];
        if ($a['kind'] === 'hole' || $a['kind'] === 'whsig') {
            [$sa, $sysA, $sb, $sysB] = $a['kind'] === 'hole' ? [$st['sigA'], $o['a'], $st['sigB'], $o['b']] : [$st['sig'], $o['systemID'], null, $st['dest']];
            $tw['holes'][$n] = ['id' => $n, 'initialID' => $n + 1, 'secondaryID' => $n + 2, 'type' => $st['type'], 'parent' => $st['parent'], 'life' => $st['life'], 'mass' => $st['mass']];
            $tw['sigs'][$n + 1] = ['id' => $n + 1, 'signatureID' => $sa, 'systemID' => $sysA, 'type' => 'wormhole'];
            $tw['sigs'][$n + 2] = ['id' => $n + 2, 'signatureID' => $sb, 'systemID' => $sysB, 'type' => 'wormhole'];
            $ids = [$n, $n + 1, $n + 2];
        } elseif ($a['kind'] === 'sig') {
            $tw['sigs'][$n] = ['id' => $n, 'signatureID' => $st['sig'], 'systemID' => $o['systemID'], 'type' => $st['type']];
            $ids = [$n];
        } else continue;
        $mapping[$a['kind'] . ':' . $a['key']] = ['kind' => $a['kind'], 'key' => (string) $a['key'], 'ids' => $ids, 'origin' => 'created', 'quiet' => false, 'dismissed' => false, 'state' => $st];
        $n += 10;
    }
    return [$tw, $mapping];
};

// Paired 1:1: X has one blank side (the hole from Home) and one unlinked wormhole signature: it is that side
$um = $usnap(['cHX' => [$H, $X]], ['sX1' => ['solar_system_id' => $X, 'eve_id' => 'AAA-111', 'type' => 'K162']]);
check('paired: the hole gets the signature ID', [$um['holes']['cHX']['state']['sigA'], $um['holes']['cHX']['state']['sigB'], $um['holes']['cHX']['sigKeys']], [null, 'aaa111', [null, 'sX1']]);
check('paired: its type as a linked one gives it', [$um['holes']['cHX']['state']['type'], $um['holes']['cHX']['state']['parent']], ['????', 'initial']);
check('paired: no lone hole to "unknown"', [array_keys($um['whsigs']), $why($um), $um['dropped']['sX1']['obj']['state']['sig']], [[], ['sX1' => 'paired'], 'aaa111']);
$linked = $usnap(['cHX' => [$H, $X]], ['sX1' => ['solar_system_id' => $X, 'eve_id' => 'AAA-111', 'type' => 'K162', 'linked_system_id' => $H]]);
check('paired: the same as when a pilot links it in Wanderer', [$linked['holes']['cHX']['state'], $linked['holes']['cHX']['sigKeys']], [$um['holes']['cHX']['state'], $um['holes']['cHX']['sigKeys']]);

// Ambiguous: Home has two blank sides and two unlinked signatures; X one blank side and two signatures
$um2 = $usnap(['cHX' => [$H, $X], 'cHY' => [$H, $Y]], ['sH1' => ['solar_system_id' => $H, 'eve_id' => 'BBB-222'], 'sH2' => ['solar_system_id' => $H, 'eve_id' => 'CCC-333'],
    'sX1' => ['solar_system_id' => $X, 'eve_id' => 'DDD-444'], 'sX2' => ['solar_system_id' => $X, 'eve_id' => 'EEE-555'],
    'sZ1' => ['solar_system_id' => $Z, 'eve_id' => 'FFF-666'], 'site' => ['solar_system_id' => $H, 'eve_id' => 'GGG-777', 'group' => 'Data Site', 'name' => 'Ruins']]);
check('ambiguous: left out, the sides stay blank', [array_keys($um2['whsigs']), $why($um2), $um2['holes']['cHX']['state']['sigA'], $um2['holes']['cHX']['state']['sigB']],
    [[], ['sH1' => 'ambiguous', 'sH2' => 'ambiguous', 'sX1' => 'ambiguous', 'sX2' => 'ambiguous'], null, null]);
check('ambiguous: sites untouched', array_keys($um2['sigs']), ['site']);
check('a lone signature in a system with no connection (Z): left out (no solo systems)', [$um2['solo'], $um2['stats']['solo']], [['sZ1' => true], 1]);
check('ambiguous: first plan creates the holes and the site', $uops(wanderer_plan($um2, [], $noTw)),
    ['create:hole:cHX', 'create:hole:cHY', 'create:sig:site']);
// No solo systems: a system with no wormhole connection on the map (Z here; a gate doesn't count) isn't synced: its
// signatures don't come in, its notes still do; what the sync brought in from it before is let go of (two snapshots),
// never removed from Tripwire
$soloSnap = $usnap(['cHX' => [$H, $X]], ['site' => ['solar_system_id' => $X, 'eve_id' => 'GGG-777', 'group' => 'Data Site', 'name' => 'Ruins'],
    'zSite' => ['solar_system_id' => $Z, 'eve_id' => 'ZZA-100', 'group' => 'Relic Site', 'name' => 'Old ruins'], 'zHole' => ['solar_system_id' => $Z, 'eve_id' => 'ZZB-200']]);
check('solo: signatures in a system with no connection left out', [array_keys($soloSnap['sigs']), array_keys($soloSnap['whsigs']), $soloSnap['solo'], $soloSnap['stats']['solo']],
    [['site'], [], ['zSite' => true, 'zHole' => true], 2]);
$zMarked = wanderer_model(['data' => ['systems' => [['solar_system_id' => $H, 'original_name' => 'S0', 'visible' => true], ['solar_system_id' => $X, 'original_name' => 'S1', 'visible' => true],
    ['solar_system_id' => $Z, 'original_name' => 'S3', 'visible' => true, 'tag' => 'STG', 'description' => 'Staging']],
    'connections' => [['id' => 'cHX', 'solar_system_source' => $H, 'solar_system_target' => $X, 'type' => 0]]]], ['data' => []], null);
check('solo: a marked solo system\'s note still comes in (plainly useful, adds nothing to the chain)', array_keys($zMarked['notes']), [$Z]);
$noConnSnap = $usnap([], ['zSite' => ['solar_system_id' => $Z, 'eve_id' => 'ZZA-100', 'group' => 'Relic Site', 'name' => 'Old ruins']]);
check('solo: an answer without any wormhole connection is taken as before (Wanderer lists [] on its errors)', [array_keys($noConnSnap['sigs']), $noConnSnap['solo']], [['zSite'], []]);
// brought in before (the map had a hole to Z then): let go of, Tripwire keeps it
$zRow = ['sig:zSite' => ['kind' => 'sig', 'key' => 'zSite', 'ids' => [70], 'origin' => 'created', 'quiet' => false, 'dismissed' => false, 'missing' => 0,
    'state' => ['sig' => 'zza100', 'type' => 'relic', 'name' => 'Old ruins', 'lifeLength' => WANDERER_SITE_LIFE]]];
$zTw = ['sigs' => [70 => ['id' => 70, 'signatureID' => 'zza100', 'systemID' => $Z, 'type' => 'relic']], 'holes' => [], 'notes' => [], 'structures' => []];
$soloOps = function ($plan) { return array_values(array_filter(array_map(function ($a) { return $a['op'] . ':' . $a['kind'] . ':' . $a['key']; }, $plan), function ($o) { return strpos($o, 'zSite') !== false; })); };
check('solo now: missing once', $soloOps(wanderer_plan($soloSnap, $zRow, $zTw)), ['miss:sig:zSite']);
$zRow['sig:zSite']['missing'] = 1;
check('solo now, twice: let go of (not deleted from Tripwire)', $soloOps(wanderer_plan($soloSnap, $zRow, $zTw)), ['forget:sig:zSite']);
// gone from the map while its Tripwire signature is in a system with no connection there (the push removed it as solo,
// both ways): let go of the same way, never deleted from Tripwire
$zGone = $usnap(['cHX' => [$H, $X]], ['site' => ['solar_system_id' => $X, 'eve_id' => 'GGG-777', 'group' => 'Data Site', 'name' => 'Ruins']]);
$zRow['sig:zSite']['missing'] = 0;
check('gone, its system with no connection: missing once', $soloOps(wanderer_plan($zGone, $zRow, $zTw)), ['miss:sig:zSite']);
$zRow['sig:zSite']['missing'] = 1;
check('gone, its system with no connection, twice: let go of (not deleted from Tripwire)', $soloOps(wanderer_plan($zGone, $zRow, $zTw)), ['forget:sig:zSite']);
$zNone = $usnap([], ['site' => ['solar_system_id' => $X, 'eve_id' => 'GGG-777', 'group' => 'Data Site', 'name' => 'Ruins']]);
check('both ways, taken off the map by the push this run (solo; here the last hole closed): let go of at once, never deleted',
    $soloOps(wanderer_plan($zNone, array_merge($zRow, ['sig:zSite' => array_merge($zRow['sig:zSite'], ['missing' => 0])]), $zTw, ['both' => true, 'soloRemoved' => ['zSite' => true]])), ['forget:sig:zSite']);
check('an answer with no wormhole connection is otherwise taken as before: the delete of a Wanderer user is passed on, both ways too',
    [$soloOps(wanderer_plan($zNone, $zRow, $zTw)), $soloOps(wanderer_plan($zNone, $zRow, $zTw, ['both' => true]))], [['delete:sig:zSite'], ['delete:sig:zSite']]);
$xTw = $zTw; $xTw['sigs'][70]['systemID'] = $X;
check('gone from a connected system: deleted from Tripwire as before', $soloOps(wanderer_plan($zGone, $zRow, $xTw)), ['delete:sig:zSite']);
// the same for a lone wormhole signature (a hole to "unknown" in Tripwire): its Tripwire side is ids[1]
$zhRow = ['whsig:zSiteHole' => ['kind' => 'whsig', 'key' => 'zSiteHole', 'ids' => [80, 81, 82], 'origin' => 'adopted', 'quiet' => false, 'dismissed' => false, 'missing' => 0,
    'state' => ['sig' => 'zzb200', 'type' => null, 'parent' => null, 'dest' => WANDERER_UNKNOWN_GENERIC, 'life' => 'stable', 'eol' => null, 'lifeLength' => WANDERER_HOLE_LIFE, 'mass' => 'stable', 'timeStatus' => 0]]];
$zhTw = ['sigs' => [81 => ['id' => 81, 'signatureID' => 'zzb200', 'systemID' => $Z, 'type' => 'wormhole'], 82 => ['id' => 82, 'signatureID' => null, 'systemID' => WANDERER_UNKNOWN_GENERIC, 'type' => 'wormhole']],
    'holes' => [80 => ['id' => 80, 'initialID' => 81, 'secondaryID' => 82]], 'notes' => [], 'structures' => []];
check('a lone wormhole signature gone, its system with no connection: missing once', $soloOps(wanderer_plan($zGone, $zhRow, $zhTw)), ['miss:whsig:zSiteHole']);
$zhRow['whsig:zSiteHole']['missing'] = 1;
check('then let go of (the hole stays in Tripwire)', $soloOps(wanderer_plan($zGone, $zhRow, $zhTw)), ['forget:whsig:zSiteHole']);
// a side linked in Wanderer leaves no blank side there: X's other unlinked signature is a lone hole as before
$um3 = $usnap(['cHX' => [$H, $X]], ['sX1' => ['solar_system_id' => $X, 'eve_id' => 'AAA-111', 'linked_system_id' => $H], 'sX2' => ['solar_system_id' => $X, 'eve_id' => 'HHH-888'],
    'sH1' => ['solar_system_id' => $H, 'eve_id' => 'III-999', 'linked_system_id' => $X]]);
check('no blank side: a new unlinked signature still creates', $uops(wanderer_plan($um3, [], $noTw)), ['create:hole:cHX', 'create:whsig:sX2']);

// Stable: the run after does nothing, and a pilot linking the signature in Wanderer later changes nothing
foreach (['paired' => $um, 'ambiguous' => $um2, 'no blank side' => $um3] as $name => $model) {
    $p1 = wanderer_plan($model, [], $noTw);
    [$stw, $smap] = $simulate($model, $p1);
    check("stable re-plan ($name): no actions", wanderer_plan($model, $smap, $stw), []);
}
[$stw, $smap] = $simulate($um, wanderer_plan($um, [], $noTw));
check('stable: linked in Wanderer later: no actions', wanderer_plan($linked, $smap, $stw), []);

// An inferred side fills a blank side in Tripwire but never replaces a pilot's ID (the pairing is a guess)
$bare = $usnap(['cHX' => [$H, $X]], []);
$infRow = ['hole:cHX' => ['kind' => 'hole', 'key' => 'cHX', 'ids' => [1, 2, 3], 'origin' => 'adopted', 'quiet' => false, 'dismissed' => false, 'state' => $bare['holes']['cHX']['state']]];
$infTw = ['sigs' => [2 => ['id' => 2, 'signatureID' => null, 'systemID' => $H, 'type' => 'wormhole'], 3 => ['id' => 3, 'signatureID' => 'def456', 'systemID' => $X, 'type' => 'wormhole']],
    'holes' => [1 => ['id' => 1, 'initialID' => 2, 'secondaryID' => 3, 'type' => null, 'parent' => null, 'life' => 'stable', 'mass' => 'stable']], 'notes' => [], 'structures' => []];
$upd = function ($plan) { return array_map(function ($a) { return $a['op'] . ':' . implode(',', $a['fields'] ?? []); }, $plan); };
check('inferred side: a pilot ID in Tripwire stays', $upd(wanderer_plan($um, $infRow, $infTw)), ['update:type,parent']);
$infTw['sigs'][3]['signatureID'] = '???';
check('inferred side: a blank one is filled', $upd(wanderer_plan($um, $infRow, $infTw)), ['update:sigB,type,parent']);

// Tripwire has the hole Home - X already, both sides scanned by pilots (abc123 at Home, def456 at X)
$twHX = ['sigs' => [2 => ['id' => 2, 'signatureID' => 'abc123', 'systemID' => $H, 'type' => 'wormhole'], 3 => ['id' => 3, 'signatureID' => 'def456', 'systemID' => $X, 'type' => 'wormhole']],
    'holes' => [1 => ['id' => 1, 'initialID' => 2, 'secondaryID' => 3, 'type' => null, 'parent' => null, 'life' => 'stable', 'mass' => 'stable']], 'notes' => [], 'structures' => []];
// (the production case: no linked signature, Home's unlinked signature with Tripwire's ID; Home has another hole too)
$prod = $usnap(['cHX' => [$H, $X], 'cHY' => [$H, $Y]], ['sH1' => ['solar_system_id' => $H, 'eve_id' => 'ABC-123'], 'sH2' => ['solar_system_id' => $H, 'eve_id' => 'JJJ-000']]);
$pp = wanderer_plan($prod, [], $twHX);
check('prevent: the connection adopts Tripwire\'s hole, no duplicate whsig', $uops($pp), ['adopt:hole:cHX', 'create:hole:cHY']);
$prod1 = $usnap(['cHX' => [$H, $X]], ['sH1' => ['solar_system_id' => $H, 'eve_id' => 'ABC-123']]);
check('prevent: paired 1:1 adopts by its ID', array_map(function ($a) { return [$a['op'], $a['key'], $a['target'] ?? null]; }, wanderer_plan($prod1, [], $twHX)), [['adopt', 'cHX', ['hole' => 1]]]);
// (the model keeps the signature: the connection's Home side is linked to another signature): the plan skips it
$keep = $usnap(['cHX' => [$H, $X]], ['sH0' => ['solar_system_id' => $H, 'eve_id' => 'ZZZ-999', 'linked_system_id' => $X], 'sH1' => ['solar_system_id' => $H, 'eve_id' => 'ABC-123']]);
check('prevent: a whsig with the ID of a hole side a connection adopted: no create', $uops(wanderer_plan($keep, [], $twHX)), ['adopt:hole:cHX']);
check('prevent: also when re-planned with the hole mapped', $uops(wanderer_plan($keep, ['hole:cHX' => ['kind' => 'hole', 'key' => 'cHX', 'ids' => [1, 2, 3], 'origin' => 'adopted', 'quiet' => false, 'dismissed' => false, 'state' => $keep['holes']['cHX']['state']]], $twHX)), []);
check('prevent: the same ID in another system still creates', $uops(wanderer_plan($usnap([], ['sZ1' => ['solar_system_id' => $Z, 'eve_id' => 'ABC-123']]), [], $twHX)), ['create:whsig:sZ1']);

// Heal: production has the duplicate already (the sync created sH1 as a hole Home -> unknown with abc123)
$dupTw = $twHX;
$dupTw['holes'][50] = ['id' => 50, 'initialID' => 51, 'secondaryID' => 52, 'type' => null, 'parent' => null, 'life' => 'stable', 'mass' => 'stable'];
$dupTw['sigs'][51] = ['id' => 51, 'signatureID' => 'abc123', 'systemID' => $H, 'type' => 'wormhole'];
$dupTw['sigs'][52] = ['id' => 52, 'signatureID' => null, 'systemID' => WANDERER_UNKNOWN_GENERIC, 'type' => 'wormhole'];
$dupRow = function ($model, $origin) { return ['kind' => 'whsig', 'key' => 'sH1', 'ids' => [50, 51, 52], 'origin' => $origin, 'quiet' => false, 'dismissed' => false,
    'state' => $model['whsigs']['sH1']['state'] ?? ['sig' => 'abc123', 'type' => null, 'parent' => null, 'dest' => WANDERER_UNKNOWN_GENERIC, 'life' => 'stable', 'eol' => null,
        'lifeLength' => WANDERER_HOLE_LIFE, 'mass' => 'stable', 'timeStatus' => 5]]; };
$hp = wanderer_plan($keep, ['whsig:sH1' => $dupRow($keep, 'created')], $dupTw);
check('heal: a created whsig duplicating a claimed hole side is deleted (last)', $uops($hp), ['adopt:hole:cHX', 'delete:whsig:sH1']);
check('heal: marked, with its mapping row', [end($hp)['heal'] ?? null, end($hp)['row']['ids']], [true, [50, 51, 52]]);
check('heal: an adopted duplicate is never deleted', array_filter(wanderer_plan($keep, ['whsig:sH1' => $dupRow($keep, 'adopted')], $dupTw), function ($a) { return $a['op'] === 'delete'; }), []);
// next run: the whsig is unmapped and skipped (Tripwire's hole, without the duplicate)
check('heal: the run after skips it', $uops(wanderer_plan($keep, ['hole:cHX' => ['kind' => 'hole', 'key' => 'cHX', 'ids' => [1, 2, 3], 'origin' => 'adopted', 'quiet' => false, 'dismissed' => false, 'state' => $keep['holes']['cHX']['state']]], $twHX)), []);
// two created duplicates of each other (nothing else has the ID): the first key stays
$twoTw = ['sigs' => [], 'holes' => [], 'notes' => [], 'structures' => []];
$twoMap = [];
foreach (['sA' => 60, 'sB' => 70] as $k => $base) {
    $twoTw['holes'][$base] = ['id' => $base, 'initialID' => $base + 1, 'secondaryID' => $base + 2, 'type' => null, 'parent' => null, 'life' => 'stable', 'mass' => 'stable'];
    $twoTw['sigs'][$base + 1] = ['id' => $base + 1, 'signatureID' => 'kkk111', 'systemID' => $Z, 'type' => 'wormhole'];
    $twoTw['sigs'][$base + 2] = ['id' => $base + 2, 'signatureID' => null, 'systemID' => WANDERER_UNKNOWN_GENERIC, 'type' => 'wormhole'];
}
$twoModel = $usnap([], ['sA' => ['solar_system_id' => $Z, 'eve_id' => 'KKK-111'], 'sB' => ['solar_system_id' => $Z, 'eve_id' => 'KKK-111']]);
foreach (['sA' => 60, 'sB' => 70] as $k => $base) $twoMap['whsig:' . $k] = ['kind' => 'whsig', 'key' => $k, 'ids' => [$base, $base + 1, $base + 2], 'origin' => 'created', 'quiet' => false, 'dismissed' => false, 'state' => $twoModel['whsigs'][$k]['state']];
check('heal: two created duplicates of each other: one stays', $uops(wanderer_plan($twoModel, $twoMap, $twoTw)), ['delete:whsig:sB']);
// left out by the model now (paired / ambiguous): what the sync created for it goes at once, not counted for the holds
$dropTw = $twHX;
$dropMap = [];
foreach (['sH1' => 'abc123', 'sH2' => 'jjj000'] as $k => $code) {
    $b = $k === 'sH1' ? 50 : 80;
    $dropTw['holes'][$b] = ['id' => $b, 'initialID' => $b + 1, 'secondaryID' => $b + 2, 'type' => null, 'parent' => null, 'life' => 'stable', 'mass' => 'stable'];
    $dropTw['sigs'][$b + 1] = ['id' => $b + 1, 'signatureID' => $code, 'systemID' => $H, 'type' => 'wormhole'];
    $dropTw['sigs'][$b + 2] = ['id' => $b + 2, 'signatureID' => null, 'systemID' => WANDERER_UNKNOWN_GENERIC, 'type' => 'wormhole'];
    $dropMap['whsig:' . $k] = ['kind' => 'whsig', 'key' => $k, 'ids' => [$b, $b + 1, $b + 2], 'origin' => 'created', 'quiet' => false, 'dismissed' => false,
        'state' => ['sig' => $code, 'type' => null, 'parent' => null, 'dest' => WANDERER_UNKNOWN_GENERIC, 'life' => 'stable', 'eol' => null, 'lifeLength' => WANDERER_HOLE_LIFE, 'mass' => 'stable', 'timeStatus' => 5, 'name' => null]];
}
check('heal: dropped (ambiguous) created whsigs deleted at once', $uops(wanderer_plan($prod, $dropMap, $dropTw)), ['adopt:hole:cHX', 'create:hole:cHY', 'delete:whsig:sH1', 'delete:whsig:sH2']);
check('heal: dropped (paired) created whsig deleted', $uops(wanderer_plan($prod1, ['whsig:sH1' => $dropMap['whsig:sH1']], $dropTw)), ['adopt:hole:cHX', 'delete:whsig:sH1']);
$adoptedDrop = $dropMap;
$adoptedDrop['whsig:sH2']['origin'] = 'adopted';
$movedTw = $dropTw;
$movedTw['sigs'][52]['systemID'] = $Z;   // a pilot set sH1's far side to a real system
check('heal: dropped but adopted, or its far side set by a pilot: only forgotten', $uops(wanderer_plan($prod, $adoptedDrop, $movedTw)), ['forget:whsig:sH1', 'forget:whsig:sH2', 'adopt:hole:cHX', 'create:hole:cHY']);
check('heal: dropped and its mapping gone: stable after', $uops(wanderer_plan($prod, ['hole:cHX' => ['kind' => 'hole', 'key' => 'cHX', 'ids' => [1, 2, 3], 'origin' => 'adopted', 'quiet' => false, 'dismissed' => false, 'state' => $prod['holes']['cHX']['state']]], $twHX)), ['create:hole:cHY']);
// both ways: a left-out signature the sync has a mapping for stays (removing it in Tripwire would make the push remove
// Wanderer's signature), unless the ID stays in Tripwire on another signature (a true duplicate)
check('both ways: dropped, unique ID: kept', $uops(wanderer_plan($prod, ['whsig:sH2' => $dropMap['whsig:sH2']], $dropTw, ['both' => true])), ['adopt:hole:cHX', 'create:hole:cHY']);
check('both ways: dropped, a true duplicate: removed', $uops(wanderer_plan($prod, $dropMap, $dropTw, ['both' => true])), ['adopt:hole:cHX', 'create:hole:cHY', 'delete:whsig:sH1']);
$goneTw = $dropTw;
unset($goneTw['holes'][80], $goneTw['sigs'][81], $goneTw['sigs'][82]);
check('dropped, cleaned up from Tripwire: not brought back', $uops(wanderer_plan($prod, ['whsig:sH2' => $dropMap['whsig:sH2'] + ['expiresAt' => 1]], $goneTw + ['userDeleted' => null], ['both' => true])), ['forget:whsig:sH2', 'adopt:hole:cHX', 'create:hole:cHY']);
// one way, no Tripwire hole for the pair: the connection takes over the old lone hole with the inferred ID (no delete)
$soloTw = $noTw;
$soloTw['holes'][50] = $dropTw['holes'][50]; $soloTw['sigs'][51] = $dropTw['sigs'][51]; $soloTw['sigs'][52] = $dropTw['sigs'][52];
check('paired, no hole for the pair: the old lone hole is taken over', array_map(function ($a) { return [$a['op'], $a['key'], $a['target'] ?? null]; }, wanderer_plan($prod1, ['whsig:sH1' => $dropMap['whsig:sH1']], $soloTw)),
    [['forget', 'sH1', null], ['adopt', 'cHX', ['sig' => 51, 'side' => 'a', 'hole' => 50, 'origin' => 'created']]]);
// many heal deletes at once are not held as a broken answer
$manyConns = ['cHX' => [$H, $X], 'cHY' => [$H, $Y]];
$manySigs = [];
$manyTw = $noTw;
$manyMap = [];
for ($i = 0; $i < 8; $i++) {
    $k = 'm' . $i;
    $code = 'mmm' . str_pad((string) $i, 3, '0', STR_PAD_LEFT);
    $manySigs[$k] = ['solar_system_id' => $H, 'eve_id' => strtoupper(substr($code, 0, 3)) . '-' . substr($code, 3)];
    $b = 200 + 10 * $i;
    $manyTw['holes'][$b] = ['id' => $b, 'initialID' => $b + 1, 'secondaryID' => $b + 2, 'type' => null, 'parent' => null, 'life' => 'stable', 'mass' => 'stable'];
    $manyTw['sigs'][$b + 1] = ['id' => $b + 1, 'signatureID' => $code, 'systemID' => $H, 'type' => 'wormhole'];
    $manyTw['sigs'][$b + 2] = ['id' => $b + 2, 'signatureID' => null, 'systemID' => WANDERER_UNKNOWN_GENERIC, 'type' => 'wormhole'];
    $manyMap['whsig:' . $k] = ['kind' => 'whsig', 'key' => $k, 'ids' => [$b, $b + 1, $b + 2], 'origin' => 'created', 'quiet' => false, 'dismissed' => false,
        'state' => ['sig' => $code, 'type' => null, 'parent' => null, 'dest' => WANDERER_UNKNOWN_GENERIC, 'life' => 'stable', 'eol' => null, 'lifeLength' => WANDERER_HOLE_LIFE, 'mass' => 'stable', 'timeStatus' => 5, 'name' => null]];
}
$mp = array_count_values(array_map(function ($a) { return $a['op']; }, wanderer_plan($usnap($manyConns, $manySigs), $manyMap, $manyTw)));
check('heal: 8 deletes at once, no hold', $mp, ['create' => 2, 'delete' => 8]);

// ---- URL checks (SSRF) ----
wanderer_resolver(function ($host) {
    return ['wanderer.ltd' => ['203.0.113.10'], 'evil.example' => ['10.0.0.5'], 'rebind.example' => ['198.51.100.7', '127.0.0.1'], 'v6.example' => ['2001:db8::1']][$host] ?? [];
});
check('https ok', wanderer_check_url('https://wanderer.ltd/', false, false)['base'] ?? null, 'https://wanderer.ltd');
check('pinned ip', wanderer_check_url('https://wanderer.ltd', false, false)['ip'] ?? null, '203.0.113.10');
check('http refused', wanderer_check_url('http://wanderer.ltd', false, false)['ok'], false);
check('http allowed in dev', wanderer_check_url('http://wanderer.ltd', false, true)['ok'], true);
check('private refused', wanderer_check_url('https://evil.example', false, false)['ok'], false);
check('private allowed', wanderer_check_url('https://evil.example', true, false)['ok'], true);
check('any private address refuses', wanderer_check_url('https://rebind.example', false, false)['ok'], false);
check('loopback literal', wanderer_check_url('https://127.0.0.1', false, false)['ok'], false);
check('metadata address', wanderer_check_url('https://169.254.169.254', false, false)['ok'], false);
check('credentials refused', wanderer_check_url('https://u:p@wanderer.ltd', false, false)['ok'], false);
check('query refused', wanderer_check_url('https://wanderer.ltd/?x=1', false, false)['ok'], false);
check('unknown host', wanderer_check_url('https://nowhere.example', false, false)['ok'], false);
check('ftp refused', wanderer_check_url('ftp://wanderer.ltd', true, true)['ok'], false);
check('ip public', [wanderer_ip_public('8.8.8.8'), wanderer_ip_public('192.168.1.1'), wanderer_ip_public('::1'), wanderer_ip_public('fd00::1'), wanderer_ip_public('100.64.0.1'), wanderer_ip_public('::ffff:127.0.0.1')], [true, false, false, false, false, false]);

putenv('WANDERER_ALLOW_PRIVATE=false');   // the dev stack allows private addresses (its fake Wanderer)
putenv('WANDERER_ALLOW_HTTP=false');

// ---- requests (transport swapped): the token only in the header, errors in plain words ----
$seen = [];
wanderer_transport(function ($url, $headers, $pin) use (&$seen) {
    $seen[] = [$url, $headers, $pin];
    if (strpos($url, '/sub/') !== false) return [401, 'Unauthorized (map subscription not active)', null];
    if (strpos($url, '/nope/') !== false) return [404, '{"error":"Map not found for identifier: nope"}', null];
    return [200, '{"data":{"systems":[],"connections":[]}}', null];
});
$r = wanderer_get('https://wanderer.ltd', '/api/maps/ok/systems', 'secret-token-abcd');
check('get ok', $r['json'], ['data' => ['systems' => [], 'connections' => []]]);
check('token in header only', [strpos($seen[0][0], 'secret') === false, in_array('Authorization: Bearer secret-token-abcd', $seen[0][1], true)], [true, true]);
check('pinned', $seen[0][2], 'wanderer.ltd:443:203.0.113.10');
check('subscription', wanderer_get('https://wanderer.ltd', '/api/maps/sub/systems', 't')['error'], 'Wanderer returned 401: are you sure the map has an active subscription? Wanderer opens the API only for maps with an active subscription');
check('not found', wanderer_get('https://wanderer.ltd', '/api/maps/nope/systems', 't')['error'], 'Map not found: check the map slug (404)');
check('refused host never fetched', [wanderer_get('https://evil.example', '/x', 't')['status'], count($seen)], [0, 3]);
wanderer_transport(null, true);

// ---- chain names (Wanderer's temporary names <-> Tripwire's signature names) ----
check('name: spaces collapsed, clipped', wanderer_name('  A   B ', 12), 'A B');
check('name: blank is null', wanderer_name('  ', 12), null);
check('name: a cut at a space is trimmed', wanderer_name('Chain Alpha Long', 12), 'Chain Alpha');
check('name same: a long name and what Wanderer reads back', wanderer_name_same('Chain Alpha Long', wanderer_name(wanderer_name('Chain Alpha Long', 12), 100)), true);
check('name same: compared as Wanderer holds them (12 characters)', wanderer_name_same('Chain-West-Alpha', 'Chain-West-A'), true);
check('name same: blanks alike', wanderer_name_same(null, ''), true);
check('take: fills a blank', wanderer_name_take(null, 'A', null, false), true);
check('take: fills a blank when the other side changed', wanderer_name_take(null, 'AB', 'A', true), true);
check('take: a name cleared here stays cleared', wanderer_name_take(null, 'A', 'A', true), false);
check('take: the same name is nothing', wanderer_name_take('A ', 'A', null, false), false);
check('take: first look keeps the name this side has', wanderer_name_take('B', 'A', null, false), false);
check('take: the other side renamed it', wanderer_name_take('A', 'AB', 'A', true), true);
check('take: renamed here, other side unchanged: kept', wanderer_name_take('X', 'A', 'A', true), false);
check('take: a blank clears the name the sync carried', wanderer_name_take('A', null, 'A', true), true);
check('take: a blank never clears a name typed here', wanderer_name_take('X', null, 'A', true), false);
check('take: a blank, never looked: nothing', wanderer_name_take('A', null, null, false), false);
check('take: a return bookmark is never replaced by a chain name, nor cleared', [wanderer_name_take('!A', 'Staging', null, true), wanderer_name_take('<A', null, '<A', true), wanderer_name_take('!A', '!B', '!A', true)], [false, false, true]);
check('take: a long name compared clipped (no ping-pong)', wanderer_name_take('Chain-West-Alpha', 'Chain-West-A', 'Chain-West-A', true), false);
$edges = [[1, 2, 'a'], [2, 3, 'b'], [2, 4, 'c'], [3, 5, 'd'], [4, 5, 'e'], [7, 8, 'f'], [9, 10, 'g'], [10, 11, 'h']];
check('parents: from home; a loop has none; no home: an only connection', wanderer_name_parents($edges, 1), [2 => 'a', 3 => 'b', 4 => 'c', 7 => 'f', 8 => 'f', 9 => 'g', 11 => 'h']);
check('parents: no home', wanderer_name_parents($edges, 0), [1 => 'a', 7 => 'f', 8 => 'f', 9 => 'g', 11 => 'h']);
check('parents: home not in the chain', wanderer_name_parents($edges, 99), wanderer_name_parents($edges, 0));
$modelOf = function (array $fx, array $opts = []) { [$a, $b, $c] = snapshot($fx); return wanderer_model($a, $b, $c, 'Otherworld Chain', $opts); };
$nk = 'c0000000-0000-4000-8000-000000000001';   // J115405 (home) -> J100376 ('C2 west' in Wanderer)
$names = function ($m, $k) { return [$m['holes'][$k]['state']['nameA'], $m['holes'][$k]['state']['nameB']]; };
check('names: the far system\'s temporary name on the near side', $names($m, $nk), ['C2 west', null]);
check('names: and not in its note as well', strpos($m['notes']['31000376']['state']['html'], 'C2 west'), false);
$nh = $f; $nh['systems'][0]['status'] = 0; $nh['systems'][1]['temporary_name'] = 'A';   // no home: J160941 in the middle
$nh['signatures'][0]['temporary_name'] = 'A';                                            // ABC-123 leads there, named the same
$nhm = $modelOf($nh);
check('names: a middle system with no home: a name a side leading to it has is not in its note either', strpos($nhm['notes']['31000376']['state']['html'], 'Temporary name'), false);
$nh['systems'][1]['temporary_name'] = 'Typed';
check('names: ... one of its own (a Wanderer user\'s) still is', strpos($modelOf($nh)['notes']['31000376']['state']['html'], 'Temporary name: Typed') !== false, true);
$fn = $f;
$fn['signatures'][3]['temporary_name'] = 'B';            // DEF-456, J115405 -> 31000007
$fn['signatures'][6]['temporary_name'] = str_repeat('N', 120);   // MNO-345, a lone K162
check('names: the system\'s even when blank (clearing it there is a change), not its signature\'s', $names($modelOf($fn), 'c0000000-0000-4000-8000-000000000003'), [null, null]);
$fn['signatures'][1]['temporary_name'] = 'K';            // XYZ-789, the return side of J115405 -> J160941
check('names: a side not on the way from home: its signature\'s', $names($modelOf($fn), $nk), ['C2 west', 'K']);
check('names: a lone wormhole signature\'s, clipped to Tripwire\'s 100', $modelOf($fn)['whsigs']['51000000-0000-4000-8000-000000000007']['state']['name'], str_repeat('N', 100));
$fn['systems'][3]['temporary_name'] = 'Bee';
check('names: the system\'s wins over its signature\'s', $names($modelOf($fn), 'c0000000-0000-4000-8000-000000000003'), ['Bee', null]);
$fn['systems'][0]['temporary_name'] = 'Z';
check('names: the mask\'s home is the root when on the map', $names($modelOf($fn, ['home' => 31000376]), $nk), [null, 'Z']);
$two = $fn; $two['systems'][1]['status'] = 8;   // J160941 marked Home too: the lower id, so the root (listed second)
check('names: of several Home marks, the lowest id (as the push)', $names($modelOf($two), $nk), [null, 'Z']);
check('names: a home not on the map: Wanderer\'s Home', $names($modelOf($fn, ['home' => 31000142]), $nk), ['C2 west', 'K']);
// the plan: written only where wanderer_name_take says, else Wanderer's name recorded (rebase)
$nmap = ['hole:' . $nk => ['kind' => 'hole', 'key' => $nk, 'ids' => [900, 901, 902], 'origin' => 'created', 'quiet' => false, 'dismissed' => false, 'state' => $m['holes'][$nk]['state']]];
$ntw = function ($name) {
    return ['sigs' => [901 => ['id' => 901, 'signatureID' => 'abc123', 'systemID' => 31002238, 'type' => 'wormhole', 'name' => $name],
        902 => ['id' => 902, 'signatureID' => 'xyz789', 'systemID' => 31000376, 'type' => 'wormhole', 'name' => null]],
        'holes' => [900 => ['id' => 900, 'initialID' => 901, 'secondaryID' => 902, 'type' => 'D383', 'parent' => 'initial', 'life' => 'stable', 'mass' => 'stable']],
        'notes' => [], 'structures' => []];
};
$nplan = function ($model, $mapping, $tw, $opts = []) use ($nk) {
    return array_values(array_map(function ($a) { return $a['op'] . (isset($a['fields']) ? ':' . implode(',', $a['fields']) : ''); },
        array_filter(wanderer_plan($model, $mapping, $tw, $opts), function ($a) use ($nk) { return $a['key'] === $nk; })));
};
check('plan names: unchanged: nothing', $nplan($m, $nmap, $ntw(null)), []);
$fr = $f; $fr['systems'][1]['temporary_name'] = 'C2 east';
$mr = $modelOf($fr);
check('plan names: renamed in Wanderer, blank in Tripwire: written', $nplan($mr, $nmap, $ntw(null)), ['update:nameA']);
check('plan names: renamed in Wanderer, Tripwire had the old: written', $nplan($mr, $nmap, $ntw('C2 west')), ['update:nameA']);
check('plan names: renamed in Wanderer over one typed in Tripwire: the change comes', $nplan($mr, $nmap, $ntw('A')), ['update:nameA']);
check('plan names: both ways too', $nplan($mr, $nmap, $ntw('A'), ['both' => true]), ['update:nameA']);
check('plan names: Tripwire has it already (both ways): rebased', $nplan($mr, $nmap, $ntw('C2 east'), ['both' => true]), ['rebase']);
$fc = $f; $fc['systems'][1]['temporary_name'] = null;
$mc = $modelOf($fc);
check('plan names: cleared in Wanderer: the sync\'s own cleared', $nplan($mc, $nmap, $ntw('C2 west')), ['update:nameA']);
check('plan names: cleared in Wanderer: one typed in Tripwire kept (recorded)', $nplan($mc, $nmap, $ntw('A')), ['rebase']);
$old = $nmap; unset($old['hole:' . $nk]['state']['nameA'], $old['hole:' . $nk]['state']['nameB']);
check('plan names: first look (a mapping from before names): Tripwire\'s kept', $nplan($mr, $old, $ntw('A')), ['rebase']);
check('plan names: first look: a blank filled', $nplan($mr, $old, $ntw(null)), ['update:nameA']);
check('plan names: unsent on the other side\'s signature: this side\'s name still comes', $nplan($mr, $nmap, $ntw(null), ['both' => true, 'unsent' => ['51000000-0000-4000-8000-000000000002' => ['temporary_name']]]), ['update:nameA']);
check('plan names: the system\'s name unsent (push refused it): kept', $nplan($mr, $nmap, $ntw('A'), ['both' => true, 'unsent' => ['sys:31000376' => ['temporary_name']]]), ['rebase']);
check('plan names: unsent from Tripwire (push refused): kept', $nplan($mr, $nmap, $ntw('A'), ['both' => true, 'unsent' => ['51000000-0000-4000-8000-000000000001' => ['temporary_name']]]), ['rebase']);
// a name read from somewhere else than last time (a loop formed: Amamake is reached two ways) is a first look, not a clear
$lk = 'c0000000-0000-4000-8000-000000000002';   // J160941 -> Amamake, LOW-111 on the J160941 side
$fl = $f; $fl['systems'][2]['temporary_name'] = 'BA';
$ml = $modelOf($fl);
check('names: from the system it leads to, and where from', [$ml['holes'][$lk]['state']['nameA'], $ml['holes'][$lk]['state']['srcA'], $ml['holes'][$lk]['state']['srcB']], ['BA', 'sys', null]);
$lmap = ['hole:' . $lk => ['kind' => 'hole', 'key' => $lk, 'ids' => [910, 911, 912], 'origin' => 'created', 'quiet' => false, 'dismissed' => false, 'state' => $ml['holes'][$lk]['state']]];
$ltw = ['sigs' => [911 => ['id' => 911, 'signatureID' => 'low111', 'systemID' => 31000376, 'type' => 'wormhole', 'name' => 'BA'],
    912 => ['id' => 912, 'signatureID' => null, 'systemID' => 30002537, 'type' => 'wormhole', 'name' => null]],
    'holes' => [910 => ['id' => 910, 'initialID' => 911, 'secondaryID' => 912, 'type' => 'A239', 'parent' => 'initial', 'life' => 'stable', 'mass' => 'destab']], 'notes' => [], 'structures' => []];
$fl['connections'][] = ['id' => 'c0000000-0000-4000-8000-0000000000bb', 'solar_system_source' => 31000007, 'solar_system_target' => 30002537, 'type' => 0, 'time_status' => 0, 'mass_status' => 0,
    'ship_size_type' => 2, 'wormhole_type' => null, 'inserted_at' => gmdate('Y-m-d\TH:i:s') . '.000000Z', 'updated_at' => gmdate('Y-m-d\TH:i:s') . '.000000Z'];
$mloop = $modelOf($fl);
check('names: a loop formed: read from the signature now', [$mloop['holes'][$lk]['state']['nameA'], $mloop['holes'][$lk]['state']['srcA']], [null, 'sig']);
$lops = function ($opts) use ($mloop, $lmap, $ltw, $lk) { return array_values(array_map(function ($a) { return $a['op'] . (isset($a['fields']) ? ':' . implode(',', $a['fields']) : ''); },
    array_filter(wanderer_plan($mloop, $lmap, $ltw, $opts), function ($a) use ($lk) { return $a['key'] === $lk; }))); };
check('names: a loop formed: the name Tripwire has stays (only recorded)', [$lops([]), $lops(['both' => true])], [['rebase'], ['rebase']]);

// ---- token at rest ----
$key = sodium_crypto_generichash('wanderer:test', '', SODIUM_CRYPTO_SECRETBOX_KEYBYTES);
$sealed = wanderer_seal('dev-token-1234', $key);
check('sealed', [strpos($sealed, 'v1:') === 0, strpos($sealed, 'dev-token') === false], [true, true]);
check('unsealed', wanderer_unseal($sealed, $key), 'dev-token-1234');
check('wrong key', wanderer_unseal($sealed, sodium_crypto_generichash('other', '', SODIUM_CRYPTO_SECRETBOX_KEYBYTES)), null);
check('plain', wanderer_unseal(wanderer_seal('x-token', null), null), 'x-token');

// ---- event stream ----
$buf = ": keepalive\n\nevent: connected\nid: 01J0\ndata: {\"map_id\":\"m\"}\n\nevent: signature_added\r\nid: 01JWA\r\ndata: {\"a\":1}\r\n\r\nevent: conn";
$ev = wanderer_sse_parse($buf);
check('sse events', array_map(function ($e) { return [$e['event'], $e['id'], $e['data']]; }, $ev), [['connected', '01J0', '{"map_id":"m"}'], ['signature_added', '01JWA', '{"a":1}']]);
check('sse rest kept', $buf, 'event: conn');
$buf .= "ection_removed\ndata: x\ndata: y\n\n";
check('sse multi-line data', wanderer_sse_parse($buf)[0]['data'] ?? null, "x\ny");
$buf = "event: a\r\ndata: 1\r";   // \r\n split between two chunks: no early end of the frame
check('sse split CRLF: nothing yet', wanderer_sse_parse($buf), []);
$buf .= "\nid: 01JWSPLIT00\r\n\r\n";
check('sse split CRLF: one whole event', array_map(function ($e) { return [$e['event'], $e['id'], $e['data']]; }, wanderer_sse_parse($buf)), [['a', '01JWSPLIT00', '1']]);
check('sse not available', wanderer_sse_refusal(403, '{"error":"Server-Sent Events not available","code":"SSE_NOT_AVAILABLE"}')['retry'], WANDERER_SSE_UNAVAILABLE);
check('sse 402', wanderer_sse_refusal(402, '{"code":"SUBSCRIPTION_REQUIRED"}')['unavailable'], true);
check('sse disabled for map', wanderer_sse_refusal(403, '{"error":"x","code":"SSE_DISABLED_FOR_MAP","status":403}')['status'], 'Live updates are turned off for this map in Wanderer');
check('sse old server', wanderer_sse_refusal(404, 'Not Found')['unavailable'], true);
check('sse 429 retries', wanderer_sse_refusal(429, '{"code":"MAP_CONNECTION_LIMIT"}')['retry'], 300);
check('sse url', wanderer_sse_url('https://wanderer.ltd', 'my-map', '01JWABCDEF0123456789ABCDEF'),
    'https://wanderer.ltd/api/maps/my-map/events/stream?events=' . rawurlencode(implode(',', WANDERER_SSE_EVENTS)) . '&last_event_id=01JWABCDEF0123456789ABCDEF');
check('sse url bad id dropped', strpos(wanderer_sse_url('https://wanderer.ltd', 'm', 'x&y=1'), 'last_event_id') === false, true);

echo ($failures ? "$failures of $count checks failed\n" : "All $count checks passed\n");
exit($failures ? 1 : 0);
