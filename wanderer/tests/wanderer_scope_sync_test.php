<?php
// Fork-owned: runs of a Wanderer link for the chain around one system (wanderer/scope.php, #221, #224) against the dev
// database, with the requests answered by a fake Wanderer in memory (the fixture docker/dev/wanderer-fixtures/map.json,
// written to by docker/dev/wanderer-writes.inc.php). Covers: a root with no connection added and locked, kept so, added
// again after Wanderer's clean-up; back to the whole chain unlocking it, removing nothing; a save that changes the root
// letting go of the link's records; a push sending the root's chain (3 systems) and not another chain on the mask, with
// chain names; a hole closing in Tripwire (the part past it kept: tied to the mask's home); a Wanderer user's cut pruning
// the part past it off the map (push); an import of the chain around a
// system (any number of jumps), not another chain on the map, and a part leaving it tied to a locked system (kept); both
// ways, pruned on both sides after a cut in Tripwire and one in Wanderer; "Test connection".
// Own test mask; cleans up.
//   docker compose -f docker-compose.dev.yml exec -T app php wanderer/tests/wanderer_scope_sync_test.php
if (php_sapi_name() !== 'cli') { http_response_code(404); exit(); }

chdir(__DIR__ . '/../..');
require_once('config.php');
require_once(__DIR__ . '/../both.php');
require_once(__DIR__ . '/../../docker/dev/wanderer-writes.inc.php');

$mask = '999990221.0';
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
function connect() {
    $db = new PDO('mysql:host=' . getenv('DB_HOST') . ';dbname=' . getenv('DB_NAME') . ';charset=utf8mb4', getenv('DB_USER'), getenv('DB_PASSWORD'));
    $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    return $db;
}
function cleanup(PDO $db, $mask) {
    foreach (['fork_wanderer_objects', 'fork_wanderer_pushed', 'fork_wanderer_history'] as $t) {
        try { $db->prepare("DELETE FROM $t WHERE linkID IN (SELECT linkID FROM fork_wanderer_maps WHERE maskID = ?)")->execute([$mask]); } catch (Throwable $e) { /* table not there */ }
    }
    foreach (['wormholes', 'signatures', 'systems', 'comments', 'fork_wanderer_maps', 'discord_settings'] as $t) {
        try { $db->prepare("DELETE FROM $t WHERE maskID = ?")->execute([$mask]); } catch (Throwable $e) { /* table not there */ }
    }
}
function fixture() {
    $text = preg_replace_callback('/\{\{now(?:-(\d+)([smhd]))?\}\}/', function ($m) {
        $mult = ['s' => 1, 'm' => 60, 'h' => 3600, 'd' => 86400][$m[2] ?? 's'];
        return gmdate('Y-m-d\TH:i:s', time() - (int) ($m[1] ?? 0) * $mult) . '.000000Z';
    }, file_get_contents(__DIR__ . '/../../docker/dev/wanderer-fixtures/map.json'));
    return json_decode($text, true);
}
function q(PDO $db, $sql, array $args = []) { $s = $db->prepare($sql); $s->execute($args); return $s->fetchAll(PDO::FETCH_ASSOC); }
function linkRow(PDO $db, $mask) { return q($db, 'SELECT * FROM fork_wanderer_maps WHERE maskID = ?', [$mask])[0]; }
function wsys(array $F, $id) { foreach ($F['systems'] as $s) if ($s['solar_system_id'] === $id) return $s; return null; }
function wsig(array $F, $sys, $eve) {
    foreach ($F['signatures'] as $s) if (!$s['deleted'] && $s['solar_system_id'] === $sys && $s['eve_id'] === $eve) return $s;
    return null;
}
function pushed(PDO $db, $mask) {
    return array_map(function ($r) { return $r['kind'] . ' ' . $r['pushKey']; }, q($db, 'SELECT kind, pushKey FROM fork_wanderer_pushed WHERE linkID IN (SELECT linkID FROM fork_wanderer_maps WHERE maskID = ?) ORDER BY kind, pushKey', [$mask]));
}

const HOME = 31002238;   // J115405: on the map, connections to J160941 and J105443, 6 signatures
const J2 = 31000376;     // J160941
const ONE = 31000200;    // J120335: not on the Wanderer map, no connection
const J105443 = 31000007; // on the map, its connection to HOME only
const AMAMAKE = 30002537; // J2's other side
const T2 = 31000300;     // Tripwire's chain ONE -> T2 -> T3
const T3 = 31000301;
const S1 = 31000400;     // another chain on the same mask: S1 - S2
const S2 = 31000401;

$F = fixture();
$writes = [];
$posted = [];   // the signatures' POST bodies
$refuse = false;
wanderer_resolver(function ($host) { return ['203.0.113.20']; });
wanderer_transport(function ($url, $headers, $pin, $method = 'GET', $body = null) use (&$F, &$writes, &$refuse, &$posted) {
    if ($refuse && $method === 'PUT') return $refuse === 404 ? [404, '{"error":"Not found"}', null] : ($refuse === 500 ? [500, '{"error":"Internal server error"}', null] : [503, '{"error":"unavailable"}', null]);
    if (!in_array('Authorization: Bearer ' . $F['token'], $headers, true)) return [401, '{"error":"Unauthorized (invalid token for map)"}', null];
    $path = parse_url($url, PHP_URL_PATH);
    parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
    if (!preg_match('~^/api/maps/otherworld-chain/(.+)$~', $path, $m)) return [404, '{}', null];
    if ($method !== 'GET') {
        $writes[] = $method . ' ' . $m[1] . ($method === 'PUT' && strpos($m[1], 'systems/') === 0 ? ' ' . $body : '');
        if ($method === 'POST' && $m[1] === 'signatures') $posted[] = json_decode($body, true);
        [$status, $answer] = wm_write($F, $method, $m[1], $query, $body === null ? null : json_decode($body, true));
        return [$status, $answer === null ? '' : json_encode($answer), null];
    }
    $visible = array_values(array_filter($F['systems'], function ($s) { return $s['visible']; }));
    $on = array_column($visible, 'solar_system_id');
    if ($m[1] === 'systems') return [200, json_encode(['data' => ['systems' => $visible, 'connections' => $F['connections']]]), null];
    if ($m[1] === 'signatures') return [200, json_encode(['data' => array_values(array_filter($F['signatures'], function ($s) use ($on) { return !$s['deleted'] && in_array($s['solar_system_id'], $on, true); }))]), null];
    if ($m[1] === 'structures') return [200, json_encode(['data' => $F['structures'] ?? []]), null];
    if ($m[1] === 'export') return [200, json_encode(['data' => ['map' => $F['map']]]), null];
    return [404, '{}', null];
});
wanderer_log_sink(function ($m) { });

$db = connect();
wanderer_ensure_schema($db);
cleanup($db, $mask);
try {
    $ins = $db->prepare('INSERT INTO signatures (signatureID, systemID, type, name, lifeTime, lifeLeft, lifeLength, createdByID, createdByName, modifiedByID, modifiedByName, modifiedTime, maskID)
        VALUES (?, ?, ?, ?, NOW(), NOW() + INTERVAL 1 DAY, 86400, 990201, "Scout", 990201, "Scout", NOW(), ?)');
    $sig = function ($sid, $sys, $type = 'wormhole', $name = null) use ($ins, $db, $mask) { $ins->execute([$sid, $sys, $type, $name, $mask]); return (int) $db->lastInsertId(); };
    $hole = function ($a, $b, $type, $parent) use ($db, $mask) {
        $db->prepare('INSERT INTO wormholes (initialID, secondaryID, type, parent, life, mass, maskID) VALUES (?, ?, ?, ?, "stable", "stable", ?)')->execute([$a, $b, $type, $parent, $mask]);
        return (int) $db->lastInsertId();
    };
    // Tripwire: a relic site alone in ONE, and the chain HOME -> J2 (on the map: the push must not send it)
    $sig('qrs123', ONE, 'relic', 'Forgotten Test Site');
    $hole($sig('abc123', HOME, 'wormhole', 'A'), $sig('xyz789', J2), 'D383', 'initial');
    $connsBefore = count($F['connections']);
    $systemsBefore = count(array_filter($F['systems'], function ($s) { return $s['visible']; }));

    $db->prepare('INSERT INTO fork_wanderer_maps (maskID, baseUrl, mapSlug, direction, scopeSystemID, token, tokenHint, intervalMin, enabled, live, updatedAt) VALUES (?, ?, ?, "push", ?, ?, ?, 2, 1, 0, UTC_TIMESTAMP())')
        ->execute([$mask, 'https://wanderer.test', 'otherworld-chain', ONE, wanderer_seal($F['token']), '1234']);
    check('the link\'s scope', [wanderer_scope(linkRow($db, $mask)), wanderer_public_state(linkRow($db, $mask))['scopeSystemID']], [ONE, ONE]);

    // ---- Test connection ----
    $t = wanderer_test('https://wanderer.test', 'otherworld-chain', $F['token'], ONE);
    check('test: the root isn\'t on the map yet', $t['scope'], ['systemID' => ONE, 'onMap' => false, 'systems' => 0, 'connections' => 0, 'signatures' => 0]);
    check('test: a system on the map, its signatures', wanderer_test('https://wanderer.test', 'otherworld-chain', $F['token'], HOME)['scope']['onMap'], true);
    check('test: no scope, no scope answer', wanderer_test('https://wanderer.test', 'otherworld-chain', $F['token'])['scope'], null);

    // ---- first push: the system with no connection, its site, locked at once; nothing else ----
    $r = wanderer_push_mask($db, linkRow($db, $mask), 'requested');
    check('first push ok', [$r['ok'], $r['counts']['errors']], [true, 0]);
    check('first push: the system, the lock, then its site', $writes, ['POST systems', 'PUT systems/' . ONE . ' {"locked":true}', 'POST signatures']);
    check('the system is on the map, locked', [wsys($F, ONE)['visible'], wsys($F, ONE)['locked']], [true, true]);
    check('its site', wsig($F, ONE, 'QRS-123')['name'], 'Forgotten Test Site');
    check('nothing else sent: no connection added (one signature write above: the site)', count($F['connections']), $connsBefore);
    check('the map\'s other systems as they were', count(array_filter($F['systems'], function ($s) { return $s['visible']; })), $systemsBefore + 1);
    check('records: the system (added, locked) and its site', [pushed($db, $mask), array_intersect_key(json_decode(q($db, 'SELECT state FROM fork_wanderer_pushed WHERE kind = "sys" AND linkID IN (SELECT linkID FROM fork_wanderer_maps WHERE maskID = ?)', [$mask])[0]['state'], true), ['added' => 1, 'locked' => 1])],
        [['sig ' . ONE . ':qrs123', 'sys ' . ONE], ['locked' => true, 'added' => true]]);

    // ---- nothing changed: nothing written ----
    $writes = [];
    wanderer_push_mask($db, linkRow($db, $mask), 'interval');
    check('second run writes nothing', $writes, []);

    // ---- a Wanderer user unlocks it: left so ----
    foreach ($F['systems'] as &$s) if ($s['solar_system_id'] === ONE) $s['locked'] = false;
    unset($s);
    $writes = [];
    wanderer_push_mask($db, linkRow($db, $mask), 'interval');
    check('unlocked by a Wanderer user: not locked again', [$writes, wsys($F, ONE)['locked']], [[], false]);

    // ---- Wanderer's clean-up removes it (unlocked, no connection): added again and locked ----
    foreach ($F['systems'] as &$s) if ($s['solar_system_id'] === ONE) $s['visible'] = false;
    unset($s);
    $writes = [];
    wanderer_push_mask($db, linkRow($db, $mask), 'interval');
    check('gone from the map: added again and locked in the same run', [in_array('POST systems', $writes, true), in_array('PUT systems/' . ONE . ' {"locked":true}', $writes, true), wsys($F, ONE)['visible'], wsys($F, ONE)['locked']],
        [true, true, true, true]);

    // ---- the lock refused (Wanderer answers 500): the run goes on, the next run locks it ----
    foreach ($F['systems'] as &$s) if ($s['solar_system_id'] === ONE) { $s['visible'] = false; $s['locked'] = false; }
    unset($s);
    $refuse = 500;
    $r = wanderer_push_mask($db, linkRow($db, $mask), 'interval');
    check('lock refused: the run is not failed, the system added unlocked', [$r['ok'], $r['counts']['errors'], wsys($F, ONE)['visible'], wsys($F, ONE)['locked']], [true, 1, true, false]);
    $refuse = false;
    $writes = [];
    wanderer_push_mask($db, linkRow($db, $mask), 'interval');
    check('lock refused: the next run locks it', [in_array('PUT systems/' . ONE . ' {"locked":true}', $writes, true), wsys($F, ONE)['locked']], [true, true]);

    // ---- a map holding only the one system, which goes (a Wanderer user deletes it): added again and locked ----
    $hidden = [];
    foreach ($F['systems'] as &$s) if ($s['visible']) { $hidden[] = $s['solar_system_id']; $s['visible'] = false; }
    unset($s);
    $writes = [];
    $r = wanderer_push_mask($db, linkRow($db, $mask), 'interval');
    check('empty map: the system added again and locked, nothing else', [$r['ok'], $writes, wsys($F, ONE)['visible'], wsys($F, ONE)['locked']],
        [true, ['POST systems', 'PUT systems/' . ONE . ' {"locked":true}'], true, true]);
    foreach ($F['systems'] as &$s) if (in_array($s['solar_system_id'], $hidden, true)) $s['visible'] = true;
    unset($s);
    wanderer_push_mask($db, linkRow($db, $mask), 'interval');   // (its site again)

    // ---- back to the whole chain: unlocked and let go of, nothing removed ----
    $db->prepare('UPDATE fork_wanderer_maps SET scopeSystemID = 0 WHERE maskID = ?')->execute([$mask]);
    $writes = [];
    wanderer_push_mask($db, linkRow($db, $mask), 'interval');
    check('whole chain: the lock taken off, nothing removed', [in_array('PUT systems/' . ONE . ' {"locked":false}', $writes, true), array_values(array_filter($writes, function ($w) { return strpos($w, 'DELETE') === 0; }))], [true, []]);
    check('whole chain: the system and its site stay on the map, unlocked', [wsys($F, ONE)['visible'], wsys($F, ONE)['locked'], wsig($F, ONE, 'QRS-123') !== null], [true, false, true]);
    // (the site's record was dismissed when the map went empty above: kept, so that delete stays respected)
    check('whole chain: the root\'s records let go of (not its chain name\'s, nor a dismissed one)', array_values(array_filter(pushed($db, $mask), function ($p) { return strpos($p, (string) ONE) !== false && strpos($p, 'tname') !== 0; })), ['sig ' . ONE . ':qrs123']);

    // ---- Disconnect (or a save starting the link afresh): the push's lock taken off before its records go ----
    foreach ($F['systems'] as &$s) if ($s['solar_system_id'] === ONE) $s['visible'] = false;
    unset($s);
    $db->prepare('UPDATE fork_wanderer_maps SET scopeSystemID = ? WHERE maskID = ?')->execute([ONE, $mask]);
    wanderer_push_mask($db, linkRow($db, $mask), 'interval');
    check('root again, gone from the map: added and locked', [wsys($F, ONE)['visible'], wsys($F, ONE)['locked']], [true, true]);
    $L = linkRow($db, $mask);
    check('locked systems: the root\'s, unless kept', [wanderer_push_locked_systems($db, $L['linkID']), wanderer_push_locked_systems($db, $L['linkID'], ONE)], [[ONE], []]);
    $refuse = true;
    check('unlock refused: reported', wanderer_push_unlock_systems($db, $L['linkID'], $L['baseUrl'], $L['mapSlug'], $F['token'], [ONE]), [ONE]);
    check('unlock refused: still locked, record kept', [wsys($F, ONE)['locked'], wanderer_push_locked_systems($db, $L['linkID'])], [true, [ONE]]);
    $refuse = 404;
    check('a 404 (from a server in between) is taken as nothing to unlock', wanderer_push_unlock_systems($db, $L['linkID'], $L['baseUrl'], $L['mapSlug'], $F['token'], [ONE]), []);
    $db->prepare('UPDATE fork_wanderer_pushed SET state = JSON_SET(state, "$.locked", true) WHERE linkID = ? AND kind = "sys"')->execute([$L['linkID']]);
    $refuse = false;
    $writes = [];
    check('unlock: done', wanderer_push_unlock_systems($db, $L['linkID'], $L['baseUrl'], $L['mapSlug'], $F['token'], [ONE]), []);
    check('unlock: the request, the system unlocked, the record keeps \'added\' only', [$writes, wsys($F, ONE)['locked'], array_intersect_key(wanderer_push_mapping($db, $L['linkID'])['sys:' . ONE]['state'], ['added' => 1, 'locked' => 1])],
        [['PUT systems/' . ONE . ' {"locked":false}'], false, ['added' => true]]);

    // ---- a save that changes the root: everything the link synced let go of, the old root's record kept for its unlock ----
    wanderer_push_save($db, $L['linkID'], 'conn', HOME . ':' . J2, ['origin' => 'created', 'seen' => 1, 'wandererID' => 'c-x', 'state' => []]);
    $db->prepare('INSERT INTO fork_wanderer_objects (linkID, kind, wandererKey, ids, origin, state, updatedAt) VALUES (?, "sig", "s-x", "1", "created", "{}", UTC_TIMESTAMP())')->execute([$L['linkID']]);
    $db->prepare('INSERT INTO fork_wanderer_objects (linkID, kind, wandererKey, ids, origin, state, dismissed, updatedAt) VALUES (?, "hole", "c-dis", "1", "created", "{}", 1, UTC_TIMESTAMP())')->execute([$L['linkID']]);
    wanderer_push_save($db, $L['linkID'], 'sig', ONE . ':dis111', ['origin' => 'created', 'seen' => 1, 'wandererID' => 'w-dis', 'dismissed' => 1, 'state' => []]);
    wanderer_push_scope_left($db, $L['linkID']);
    check('root changed: every record let go of but the old root\'s, the chain names\' and the dismissed ones (deletes stay respected)', [array_values(array_filter(pushed($db, $mask), function ($p) { return strpos($p, 'tname') !== 0; })), (int) q($db, 'SELECT COUNT(*) n FROM fork_wanderer_objects WHERE linkID = ?', [$L['linkID']])[0]['n']],
        [['sig ' . ONE . ':dis111', 'sig ' . ONE . ':qrs123', 'sys ' . ONE], 1]);
    $db->prepare('DELETE FROM fork_wanderer_pushed WHERE linkID = ?')->execute([$L['linkID']]);
    check('no records: nothing to unlock', wanderer_push_locked_systems($db, $L['linkID']), []);

    // ---- push: the chain around ONE (ONE -> T2 -> T3), not the other chain S1 - S2 ----
    cleanup($db, $mask);
    $F = fixture();
    $hole($sig('one111', ONE, 'wormhole', 'A'), $sig('two111', T2), 'N062', 'initial');
    $t23 = $hole($sig('two222', T2, 'wormhole', 'AA'), $sig('thr111', T3), 'H296', 'initial');
    $sig('rel333', T3, 'relic', 'Relic in T3');
    $hole($sig('sss111', S1), $sig('sss222', S2), 'D382', 'initial');
    $sig('gas555', S1, 'gas', 'Gas in S1');
    $connsBefore = count($F['connections']);
    $db->prepare('INSERT INTO fork_wanderer_maps (maskID, baseUrl, mapSlug, direction, scopeSystemID, token, tokenHint, intervalMin, enabled, live, updatedAt) VALUES (?, ?, ?, "push", ?, ?, ?, 2, 1, 0, UTC_TIMESTAMP())')
        ->execute([$mask, 'https://wanderer.test', 'otherworld-chain', ONE, wanderer_seal($F['token']), '1234']);
    $r = wanderer_push_mask($db, linkRow($db, $mask), 'requested');
    check('chain push ok', [$r['ok'], $r['counts']['errors']], [true, 0]);
    $hasConn = function ($a, $b) use (&$F) { foreach ($F['connections'] as $c) if ([min($c['solar_system_source'], $c['solar_system_target']), max($c['solar_system_source'], $c['solar_system_target'])] === [min($a, $b), max($a, $b)]) return true; return false; };
    $vis = function ($id) use (&$F) { $s = wsys($F, $id); return $s !== null && !empty($s['visible']); };
    check('chain push: the chain\'s systems and connections on the map', [$vis(ONE), $vis(T2), $vis(T3), $hasConn(ONE, T2), $hasConn(T2, T3)], [true, true, true, true, true]);
    check('chain push: the other chain not sent', [$vis(S1), $vis(S2), $hasConn(S1, S2), wsig($F, S1, 'GAS-555')], [false, false, false, null]);
    check('chain push: the chain\'s signatures sent', [wsig($F, T3, 'REL-333')['name'] ?? null, wsig($F, T2, 'TWO-222') !== null, wsig($F, ONE, 'ONE-111') !== null], ['Relic in T3', true, true]);
    check('chain push: only the root locked', [wsys($F, ONE)['locked'], wsys($F, T2)['locked'], wsys($F, T3)['locked']], [true, false, false]);
    check('chain push: the map\'s own connections as they were (two added)', count($F['connections']), $connsBefore + 2);
    wanderer_push_mask($db, linkRow($db, $mask), 'interval');   // (the chain names of systems added last run)
    check('chain push: chain names from the root', [wsys($F, T2)['temporary_name'] ?? null, wsys($F, T3)['temporary_name'] ?? null], ['A', 'AA']);
    $writes = [];
    wanderer_push_mask($db, linkRow($db, $mask), 'interval');
    check('chain push: a run with nothing changed writes nothing', $writes, []);
    $t = wanderer_test('https://wanderer.test', 'otherworld-chain', $F['token'], ONE);
    check('test: the chain around the root on the map', $t['scope'], ['systemID' => ONE, 'onMap' => true, 'systems' => 3, 'connections' => 2, 'signatures' => 5]);

    // ---- the hole ONE - T2 closes in Tripwire: T2 - T3 leaves the chain. Connected to the mask's home: not pruned, let
    // go of (a cut with nothing guarded: the push scenarios below, #226) ----
    $one2 = q($db, 'SELECT id, initialID, secondaryID FROM wormholes WHERE maskID = ? AND id <> ? ORDER BY id LIMIT 1', [$mask, $t23])[0];
    $db->prepare('DELETE FROM wormholes WHERE id = ?')->execute([$one2['id']]);
    $db->prepare('DELETE FROM signatures WHERE id IN (?, ?)')->execute([$one2['initialID'], $one2['secondaryID']]);
    // (the mask's home is T3: it stays on the map, as on the whole chain)
    $db->prepare('INSERT INTO discord_settings (maskID, settings, updatedAt) VALUES (?, ?, UTC_TIMESTAMP())')->execute([$mask, json_encode(['homeSystemID' => T3])]);
    for ($i = 0; $i < 4; $i++) wanderer_push_mask($db, linkRow($db, $mask), 'interval');
    check('hole closed: the cut connection removed; the part past it, connected to the mask\'s home, kept', [$hasConn(ONE, T2), $hasConn(T2, T3), wsig($F, T3, 'REL-333') !== null, wsig($F, T2, 'TWO-222') !== null], [false, true, true, true]);
    check('hole closed: its systems and the root stay', [$vis(T2), $vis(T3), $vis(ONE), wsys($F, ONE)['locked']], [true, true, true, true]);
    check('hole closed: the chain names of the part kept not cleared on the map', [wsys($F, T2)['temporary_name'] ?? null, wsys($F, T3)['temporary_name'] ?? null], ['A', 'AA']);
    check('hole closed: the push\'s records of that part let go of, but the mask\'s home and the chain names', array_values(array_filter(pushed($db, $mask), function ($p) { return strpos($p, (string) T2) !== false || strpos($p, (string) T3) !== false; })),
        ['sys ' . T3, 'tname ' . T2, 'tname ' . T3]);
    check('hole closed: Tripwire keeps its own hole T2 - T3 (a push doesn\'t write Tripwire)', (int) q($db, 'SELECT COUNT(*) n FROM wormholes WHERE id = ?', [$t23])[0]['n'], 1);

    // ---- push: the hole T2 - T3 closes in Tripwire: T3 pruned off the map with its site; the root's chain stays ----
    cleanup($db, $mask);
    $F = fixture();
    $hole($sig('one111', ONE, 'wormhole', 'A'), $sig('two111', T2), 'N062', 'initial');
    $p23 = $hole($p23a = $sig('two222', T2, 'wormhole', 'AA'), $p23b = $sig('thr111', T3), 'H296', 'initial');
    $sig('rel333', T3, 'relic', 'Relic in T3');
    $db->prepare('INSERT INTO fork_wanderer_maps (maskID, baseUrl, mapSlug, direction, scopeSystemID, token, tokenHint, intervalMin, enabled, live, updatedAt) VALUES (?, ?, ?, "push", ?, ?, ?, 2, 1, 0, UTC_TIMESTAMP())')
        ->execute([$mask, 'https://wanderer.test', 'otherworld-chain', ONE, wanderer_seal($F['token']), '1234']);
    for ($i = 0; $i < 2; $i++) wanderer_push_mask($db, linkRow($db, $mask), 'interval');
    check('push, chain sent (for a cut in Tripwire)', [$vis(T3), wsig($F, T3, 'REL-333') !== null], [true, true]);
    $db->prepare('DELETE FROM wormholes WHERE id = ?')->execute([$p23]);
    $db->prepare('DELETE FROM signatures WHERE id IN (?, ?)')->execute([$p23a, $p23b]);
    for ($i = 0; $i < 3; $i++) wanderer_push_mask($db, linkRow($db, $mask), 'interval');
    check('push, cut in Tripwire: T3 pruned off the map with its site; T2 and the root stay', [$vis(T3), wsig($F, T3, 'REL-333'), $hasConn(T2, T3), $vis(T2), $vis(ONE), $hasConn(ONE, T2)], [false, null, false, true, true, true]);

    // ---- push: a Wanderer user deletes the connection T2 - T3: T3 pruned off the map (Tripwire keeps its hole) ----
    cleanup($db, $mask);
    $F = fixture();
    $hole($sig('one111', ONE, 'wormhole', 'A'), $sig('two111', T2), 'N062', 'initial');
    $hole($sig('two222', T2, 'wormhole', 'AA'), $sig('thr111', T3), 'H296', 'initial');
    $sig('rel333', T3, 'relic', 'Relic in T3');
    $db->prepare('INSERT INTO fork_wanderer_maps (maskID, baseUrl, mapSlug, direction, scopeSystemID, token, tokenHint, intervalMin, enabled, live, updatedAt) VALUES (?, ?, ?, "push", ?, ?, ?, 2, 1, 0, UTC_TIMESTAMP())')
        ->execute([$mask, 'https://wanderer.test', 'otherworld-chain', ONE, wanderer_seal($F['token']), '1234']);
    for ($i = 0; $i < 2; $i++) wanderer_push_mask($db, linkRow($db, $mask), 'interval');
    check('push, chain sent', [$vis(T3), $hasConn(T2, T3), wsig($F, T3, 'REL-333') !== null], [true, true, true]);
    $F['connections'] = array_values(array_filter($F['connections'], function ($c) { return [min($c['solar_system_source'], $c['solar_system_target']), max($c['solar_system_source'], $c['solar_system_target'])] !== [T2, T3]; }));
    for ($i = 0; $i < 4; $i++) wanderer_push_mask($db, linkRow($db, $mask), 'interval');
    check('push, cut in Wanderer: T3 pruned off the map with its site, not sent again; T2 and the root stay', [$vis(T3), wsig($F, T3, 'REL-333'), $hasConn(T2, T3), $vis(T2), $vis(ONE)], [false, null, false, true, true]);
    check('push, cut in Wanderer: Tripwire as it was', [(int) q($db, 'SELECT COUNT(*) n FROM wormholes WHERE maskID = ?', [$mask])[0]['n'], (int) q($db, 'SELECT COUNT(*) n FROM signatures WHERE maskID = ? AND signatureID = "rel333"', [$mask])[0]['n']], [2, 1]);

    // ---- import: the part of the Wanderer map around J2 (J160941), not another chain there ----
    cleanup($db, $mask);
    $F = fixture();
    $F['systems'][] = ['id' => 'o-1', 'solar_system_id' => S1, 'original_name' => 'J100001', 'name' => 'J100001', 'visible' => true, 'locked' => false, 'status' => 0, 'tag' => null, 'temporary_name' => null, 'labels' => null, 'description' => 'other chain', 'position_x' => 900, 'position_y' => 900];
    $F['systems'][] = ['id' => 'o-2', 'solar_system_id' => S2, 'original_name' => 'J100002', 'name' => 'J100002', 'visible' => true, 'locked' => false, 'status' => 0, 'tag' => null, 'temporary_name' => null, 'labels' => null, 'description' => null, 'position_x' => 1100, 'position_y' => 900];
    $F['connections'][] = ['id' => 'c-o', 'solar_system_source' => S1, 'solar_system_target' => S2, 'type' => 0, 'mass_status' => 0, 'time_status' => 0, 'ship_size_type' => 2, 'wormhole_type' => null, 'locked' => false, 'inserted_at' => $F['connections'][0]['inserted_at'], 'updated_at' => $F['connections'][0]['updated_at']];
    $tmpl = $F['signatures'][0];
    $F['signatures'][] = array_merge($tmpl, ['id' => 'sig-o1', 'solar_system_id' => S1, 'eve_id' => 'OOO-111', 'group' => 'Wormhole', 'name' => '', 'type' => 'D382', 'linked_system_id' => S2, 'temporary_name' => null, 'description' => null, 'custom_info' => null, 'deleted' => false]);
    $F['signatures'][] = array_merge($tmpl, ['id' => 'sig-o2', 'solar_system_id' => S1, 'eve_id' => 'GAS-777', 'group' => 'Gas Site', 'name' => 'Other gas', 'type' => null, 'linked_system_id' => null, 'temporary_name' => null, 'description' => null, 'custom_info' => null, 'deleted' => false]);
    $F['signatures'][] = array_merge($tmpl, ['id' => 'sig-105', 'solar_system_id' => J105443, 'eve_id' => 'SIT-105', 'group' => 'Data Site', 'name' => 'Site in J105443', 'type' => null, 'linked_system_id' => null, 'temporary_name' => null, 'description' => null, 'custom_info' => null, 'deleted' => false]);
    $own = $sig('own001', S1, 'data', 'A pilot\'s own site in S1');
    $db->prepare('INSERT INTO fork_wanderer_maps (maskID, baseUrl, mapSlug, direction, scopeSystemID, token, tokenHint, intervalMin, enabled, live, updatedAt) VALUES (?, ?, ?, "pull", ?, ?, ?, 2, 1, 0, UTC_TIMESTAMP())')
        ->execute([$mask, 'https://wanderer.test', 'otherworld-chain', J2, wanderer_seal($F['token']), '1234']);
    $t = wanderer_test('https://wanderer.test', 'otherworld-chain', $F['token'], J2);
    check('test: J2\'s chain on the map (not the other chain, not a gate)', [$t['scope']['onMap'], $t['scope']['systems'], $t['scope']['connections']], [true, 4, 3]);
    $writes = [];
    $r = wanderer_sync_mask($db, linkRow($db, $mask), 'requested');
    check('chain import ok, nothing written to Wanderer', [$r['ok'], $writes], [true, []]);
    $pairs = function () use ($db, $mask) {
        $out = array_map(function ($r) { $a = (int) $r['a']; $b = (int) $r['b']; return min($a, $b) . ':' . max($a, $b); },
            q($db, 'SELECT a.systemID a, b.systemID b FROM wormholes w JOIN signatures a ON a.id = w.initialID JOIN signatures b ON b.id = w.secondaryID WHERE w.maskID = ? AND a.systemID > 0 AND b.systemID > 0', [$mask]));
        sort($out);
        return $out;
    };
    $want = [min(HOME, J2) . ':' . max(HOME, J2), min(J2, AMAMAKE) . ':' . max(J2, AMAMAKE), min(HOME, J105443) . ':' . max(HOME, J105443)];
    sort($want);
    check('chain import: the holes of J2\'s chain between known systems, any number of jumps away', $pairs(), $want);
    check('chain import: nothing of the other chain (but the pilot\'s own site)', array_map('intval', array_column(q($db, 'SELECT id FROM signatures WHERE maskID = ? AND systemID IN (?, ?)', [$mask, S1, S2]), 'id')), [$own]);
    check('chain import: the chain\'s sites came in', [(int) q($db, 'SELECT COUNT(*) n FROM signatures WHERE maskID = ? AND systemID = ?', [$mask, HOME])[0]['n'] >= 5,
        (int) q($db, 'SELECT COUNT(*) n FROM signatures WHERE maskID = ? AND systemID = ? AND signatureID = "sit105"', [$mask, J105443])[0]['n']], [true, 1]);
    // a Wanderer user removes the connection HOME - J2: HOME and J105443 leave J2's chain. HOME is locked by Wanderer
    // users (the fixture's): what is in it and in J105443 (tied to it) is only let go of, not removed
    $homeSites = function () use ($db, $mask) { return (int) q($db, 'SELECT COUNT(*) n FROM signatures WHERE maskID = ? AND signatureID IN ("sit105", "ghi789", "jkl012")', [$mask])[0]['n']; };
    check('before: the sites of HOME and J105443 in Tripwire', $homeSites() >= 1, true);
    $F['connections'] = array_values(array_filter($F['connections'], function ($c) { return [min($c['solar_system_source'], $c['solar_system_target']), max($c['solar_system_source'], $c['solar_system_target'])] !== [min(HOME, J2), max(HOME, J2)]; }));
    $had = $homeSites();
    wanderer_sync_mask($db, linkRow($db, $mask), 'interval');
    check('left the chain: one run, still there (missing first)', [$homeSites(), in_array(min(HOME, J105443) . ':' . max(HOME, J105443), $pairs(), true)], [$had, true]);
    wanderer_sync_mask($db, linkRow($db, $mask), 'interval');
    $siteIn = function ($sid) use ($db, $mask) { return (int) q($db, 'SELECT COUNT(*) n FROM signatures WHERE maskID = ? AND signatureID = ?', [$mask, $sid])[0]['n']; };
    check('left the chain: HOME\'s sites, J105443\'s (tied to HOME, locked by Wanderer users) and the hole between kept',
        [$siteIn('sit105'), $siteIn('ghi789') + $siteIn('jkl012'), in_array(min(HOME, J105443) . ':' . max(HOME, J105443), $pairs(), true)], [1, $had - 1, true]);
    check('left the chain: J2\'s own part kept', in_array(min(J2, AMAMAKE) . ':' . max(J2, AMAMAKE), $pairs(), true), true);
    check('left the chain: the pilot\'s own site in the other chain untouched', q($db, 'SELECT name FROM signatures WHERE id = ?', [$own])[0]['name'], 'A pilot\'s own site in S1');

    // ---- import only: a Wanderer user cuts J2 - Amamake; Amamake (nothing guarded) is pruned out of Tripwire (#226) ----
    cleanup($db, $mask);
    $F = fixture();
    $F['signatures'][] = array_merge($F['signatures'][0], ['id' => 'sig-am', 'solar_system_id' => AMAMAKE, 'eve_id' => 'AMA-001', 'group' => 'Data Site', 'name' => 'Site in Amamake', 'type' => null, 'linked_system_id' => null, 'temporary_name' => null, 'description' => null, 'custom_info' => null, 'deleted' => false]);
    $db->prepare('INSERT INTO fork_wanderer_maps (maskID, baseUrl, mapSlug, direction, scopeSystemID, token, tokenHint, intervalMin, enabled, live, updatedAt) VALUES (?, ?, ?, "pull", ?, ?, ?, 2, 1, 0, UTC_TIMESTAMP())')
        ->execute([$mask, 'https://wanderer.test', 'otherworld-chain', J2, wanderer_seal($F['token']), '1234']);
    wanderer_sync_mask($db, linkRow($db, $mask), 'interval');
    $siteIn = function ($sid) use ($db, $mask) { return (int) q($db, 'SELECT COUNT(*) n FROM signatures WHERE maskID = ? AND signatureID = ?', [$mask, $sid])[0]['n']; };
    check('import only: Amamake\'s site came in', $siteIn('ama001'), 1);
    $F['connections'] = array_values(array_filter($F['connections'], function ($c) { return [min($c['solar_system_source'], $c['solar_system_target']), max($c['solar_system_source'], $c['solar_system_target'])] !== [min(J2, AMAMAKE), max(J2, AMAMAKE)]; }));
    wanderer_sync_mask($db, linkRow($db, $mask), 'interval');
    check('import only, cut: one run, still there (missing first)', $siteIn('ama001'), 1);
    wanderer_sync_mask($db, linkRow($db, $mask), 'interval');
    check('import only, cut: Amamake\'s site and the hole to it removed from Tripwire; J2\'s chain kept',
        [$siteIn('ama001'), in_array(min(J2, AMAMAKE) . ':' . max(J2, AMAMAKE), $pairs(), true), in_array(min(HOME, J2) . ':' . max(HOME, J2), $pairs(), true)], [0, false, true]);

    // ---- import only, the cut part gone from the map before the import saw it (Wanderer's clean-up of a system with no
    // connection): its site still removed from Tripwire ----
    cleanup($db, $mask);
    $F = fixture();
    $F['signatures'][] = array_merge($F['signatures'][0], ['id' => 'sig-am', 'solar_system_id' => AMAMAKE, 'eve_id' => 'AMA-001', 'group' => 'Data Site', 'name' => 'Site in Amamake', 'type' => null, 'linked_system_id' => null, 'temporary_name' => null, 'description' => null, 'custom_info' => null, 'deleted' => false]);
    $db->prepare('INSERT INTO fork_wanderer_maps (maskID, baseUrl, mapSlug, direction, scopeSystemID, token, tokenHint, intervalMin, enabled, live, updatedAt) VALUES (?, ?, ?, "pull", ?, ?, ?, 2, 1, 0, UTC_TIMESTAMP())')
        ->execute([$mask, 'https://wanderer.test', 'otherworld-chain', J2, wanderer_seal($F['token']), '1234']);
    wanderer_sync_mask($db, linkRow($db, $mask), 'interval');
    check('import only (clean-up): Amamake\'s site came in', $siteIn('ama001'), 1);
    $F['connections'] = array_values(array_filter($F['connections'], function ($c) { return [min($c['solar_system_source'], $c['solar_system_target']), max($c['solar_system_source'], $c['solar_system_target'])] !== [min(J2, AMAMAKE), max(J2, AMAMAKE)]; }));
    foreach ($F['systems'] as &$fs) if ((int) $fs['solar_system_id'] === AMAMAKE) $fs['visible'] = false; unset($fs);
    $F['signatures'] = array_values(array_filter($F['signatures'], function ($s) { return (int) $s['solar_system_id'] !== AMAMAKE; }));
    for ($i = 0; $i < 2; $i++) wanderer_sync_mask($db, linkRow($db, $mask), 'interval');
    check('import only (clean-up): Amamake gone from the map, its site removed from Tripwire; J2\'s chain kept',
        [$siteIn('ama001'), in_array(min(HOME, J2) . ':' . max(HOME, J2), $pairs(), true)], [0, true]);

    // ---- both ways: the chain around HOME both ways; another Tripwire chain stays out; a second run writes nothing ----
    cleanup($db, $mask);
    $F = fixture();
    $hole($sig('abc123', HOME, 'wormhole', 'A'), $sig('xyz789', J2), 'D383', 'initial');
    $sig('jsi222', J2, 'data', 'Site in J2');
    $hole($sig('sss111', S1), $sig('sss222', S2), 'D382', 'initial');
    $db->prepare('INSERT INTO fork_wanderer_maps (maskID, baseUrl, mapSlug, direction, scopeSystemID, token, tokenHint, intervalMin, enabled, live, updatedAt) VALUES (?, ?, ?, "both", ?, ?, ?, 2, 1, 0, UTC_TIMESTAMP())')
        ->execute([$mask, 'https://wanderer.test', 'otherworld-chain', HOME, wanderer_seal($F['token']), '1234']);
    $r = wanderer_both_mask($db, linkRow($db, $mask), 'requested');
    check('both ways ok', $r['ok'] ?? null, true);
    check('both ways: Tripwire\'s site in the chain sent, the other chain not', [wsig($F, J2, 'JSI-222') !== null, $vis(S1), $hasConn(S1, S2)], [true, false, false]);
    check('both ways: Wanderer\'s holes of the chain came in', in_array(min(J2, AMAMAKE) . ':' . max(J2, AMAMAKE), $pairs(), true), true);
    wanderer_both_mask($db, linkRow($db, $mask), 'interval');
    $writes = [];
    wanderer_both_mask($db, linkRow($db, $mask), 'interval');
    check('both ways: a run with nothing changed writes nothing to Wanderer', $writes, []);

    // ---- both ways, a hole closes in Tripwire: what left the chain is pruned on both sides (#226) ----
    $age = function () use ($db, $mask) {
        foreach (['fork_wanderer_objects', 'fork_wanderer_pushed'] as $t) $db->prepare("UPDATE $t SET missingSince = missingSince - INTERVAL 20 MINUTE WHERE missingSince IS NOT NULL AND linkID IN (SELECT linkID FROM fork_wanderer_maps WHERE maskID = ?)")->execute([$mask]);
    };
    $twHole = function ($a, $b) use ($db, $mask) {
        return (int) q($db, 'SELECT COUNT(*) n FROM wormholes w JOIN signatures x ON x.id = w.initialID JOIN signatures y ON y.id = w.secondaryID WHERE w.maskID = ? AND ((x.systemID = ? AND y.systemID = ?) OR (x.systemID = ? AND y.systemID = ?))', [$mask, $a, $b, $b, $a])[0]['n'];
    };
    cleanup($db, $mask);
    $F = fixture();
    $h1 = $hole($s1 = $sig('one111', ONE, 'wormhole', 'A'), $s2 = $sig('two111', T2), 'N062', 'initial');
    $hole($sig('two222', T2, 'wormhole', 'AA'), $sig('thr111', T3), 'H296', 'initial');
    $sig('rel333', T3, 'relic', 'Relic in T3');
    $db->prepare('INSERT INTO fork_wanderer_maps (maskID, baseUrl, mapSlug, direction, scopeSystemID, token, tokenHint, intervalMin, enabled, live, updatedAt) VALUES (?, ?, ?, "both", ?, ?, ?, 2, 1, 0, UTC_TIMESTAMP())')
        ->execute([$mask, 'https://wanderer.test', 'otherworld-chain', ONE, wanderer_seal($F['token']), '1234']);
    for ($i = 0; $i < 2; $i++) wanderer_both_mask($db, linkRow($db, $mask), 'interval');
    check('both ways, chain sent', [$hasConn(ONE, T2), $hasConn(T2, T3), wsig($F, T3, 'REL-333') !== null], [true, true, true]);
    check('both ways, chain names on the map', [wsys($F, T2)['temporary_name'] ?? null, wsys($F, T3)['temporary_name'] ?? null], ['A', 'AA']);
    $db->prepare('DELETE FROM wormholes WHERE id = ?')->execute([$h1]);
    $db->prepare('DELETE FROM signatures WHERE id IN (?, ?)')->execute([$s1, $s2]);
    for ($i = 0; $i < 5; $i++) { wanderer_both_mask($db, linkRow($db, $mask), 'interval'); $age(); }
    check('both ways, closed in Tripwire: the hole out of the root removed from Wanderer', $hasConn(ONE, T2), false);
    check('both ways, closed in Tripwire: the part that left removed on both sides', [$hasConn(T2, T3), wsig($F, T3, 'REL-333') !== null, $twHole(T2, T3),
        (int) q($db, 'SELECT COUNT(*) n FROM signatures WHERE maskID = ? AND signatureID = "rel333"', [$mask])[0]['n'], $vis(T2), $vis(T3), $vis(ONE)], [false, false, 0, 0, false, false, true]);

    // ---- both ways, a small part cut in Tripwire (one system and its site: below the holds, the user's case in #226):
    // pruned on both sides, its site not left behind in Tripwire ----
    cleanup($db, $mask);
    $F = fixture();
    $hole($sig('one111', ONE, 'wormhole', 'A'), $sig('two111', T2), 'N062', 'initial');
    $h23 = $hole($s23a = $sig('two222', T2, 'wormhole', 'AA'), $s23b = $sig('thr111', T3), 'H296', 'initial');
    $sig('rel333', T3, 'relic', 'Relic in T3');
    $db->prepare('INSERT INTO fork_wanderer_maps (maskID, baseUrl, mapSlug, direction, scopeSystemID, token, tokenHint, intervalMin, enabled, live, updatedAt) VALUES (?, ?, ?, "both", ?, ?, ?, 2, 1, 0, UTC_TIMESTAMP())')
        ->execute([$mask, 'https://wanderer.test', 'otherworld-chain', ONE, wanderer_seal($F['token']), '1234']);
    for ($i = 0; $i < 2; $i++) wanderer_both_mask($db, linkRow($db, $mask), 'interval');
    check('both ways, small cut: chain sent', [$vis(T3), wsig($F, T3, 'REL-333') !== null], [true, true]);
    $db->prepare('DELETE FROM wormholes WHERE id = ?')->execute([$h23]);
    $db->prepare('DELETE FROM signatures WHERE id IN (?, ?)')->execute([$s23a, $s23b]);
    for ($i = 0; $i < 4; $i++) wanderer_both_mask($db, linkRow($db, $mask), 'interval');
    check('both ways, small cut in Tripwire: T3 off the map with its site, the site gone from Tripwire; the root\'s chain intact',
        [$vis(T3), wsig($F, T3, 'REL-333'), (int) q($db, 'SELECT COUNT(*) n FROM signatures WHERE maskID = ? AND signatureID = "rel333"', [$mask])[0]['n'], $hasConn(ONE, T2), $twHole(ONE, T2), $vis(T2)],
        [false, null, 0, true, 1, true]);

    // ---- both ways, a Wanderer user removes a connection: the part that left is pruned on both sides (#226) ----
    cleanup($db, $mask);
    $F = fixture();
    $db->prepare('INSERT INTO fork_wanderer_maps (maskID, baseUrl, mapSlug, direction, scopeSystemID, token, tokenHint, intervalMin, enabled, live, updatedAt) VALUES (?, ?, ?, "both", ?, ?, ?, 2, 1, 0, UTC_TIMESTAMP())')
        ->execute([$mask, 'https://wanderer.test', 'otherworld-chain', HOME, wanderer_seal($F['token']), '1234']);
    for ($i = 0; $i < 2; $i++) wanderer_both_mask($db, linkRow($db, $mask), 'interval');
    check('both ways, Wanderer\'s chain came in', [$twHole(HOME, J2), $twHole(J2, AMAMAKE)], [1, 1]);
    $F['connections'] = array_values(array_filter($F['connections'], function ($c) { return [min($c['solar_system_source'], $c['solar_system_target']), max($c['solar_system_source'], $c['solar_system_target'])] !== [min(HOME, J2), max(HOME, J2)]; }));
    for ($i = 0; $i < 5; $i++) { wanderer_both_mask($db, linkRow($db, $mask), 'interval'); $age(); }
    check('both ways, removed in Wanderer: the hole out of the root removed from Tripwire', $twHole(HOME, J2), 0);
    check('both ways, removed in Wanderer: the part that left removed on both sides', [$hasConn(J2, AMAMAKE), $twHole(J2, AMAMAKE), $vis(J2), $vis(AMAMAKE), $vis(HOME)], [false, 0, false, false, true]);
} finally {
    cleanup($db, $mask);
    wanderer_transport(null, true);
}

echo ($failures ? "FAILED $failures of $count" : "OK: $count checks") . "\n";
exit($failures ? 1 : 0);
