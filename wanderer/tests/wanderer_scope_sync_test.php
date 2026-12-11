<?php
// Fork-owned: runs of a Wanderer link for one system (wanderer/scope.php, #221) against the dev database, with the
// requests answered by a fake Wanderer in memory (the fixture docker/dev/wanderer-fixtures/map.json, written to by
// docker/dev/wanderer-writes.inc.php). Covers: the push adding a system with no connection and locking it in the same run,
// a second run writing nothing, a Wanderer user's unlock kept, the system added and locked again after Wanderer's
// clean-up, the scope set back to the whole chain unlocking it and removing nothing, the import of one system creating no
// holes and leaving the rest of Tripwire's chain alone, and "Test connection" telling about the system. Own test mask;
// cleans up.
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
    foreach (['wormholes', 'signatures', 'systems', 'comments', 'fork_wanderer_maps'] as $t) {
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
    check('test: the system isn\'t on the map yet', $t['scope'], ['systemID' => ONE, 'onMap' => false, 'signatures' => 0]);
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
    check('whole chain: the one system\'s records let go of', array_values(array_filter(pushed($db, $mask), function ($p) { return strpos($p, (string) ONE) !== false; })), []);

    // ---- Disconnect (or a save starting the link afresh): the push's lock taken off before its records go ----
    foreach ($F['systems'] as &$s) if ($s['solar_system_id'] === ONE) $s['visible'] = false;
    unset($s);
    $db->prepare('UPDATE fork_wanderer_maps SET scopeSystemID = ? WHERE maskID = ?')->execute([ONE, $mask]);
    wanderer_push_mask($db, linkRow($db, $mask), 'interval');
    check('scope again, the system gone: added and locked', [wsys($F, ONE)['visible'], wsys($F, ONE)['locked']], [true, true]);
    $L = linkRow($db, $mask);
    check('locked systems: the scope\'s, unless kept', [wanderer_push_locked_systems($db, $L['linkID']), wanderer_push_locked_systems($db, $L['linkID'], ONE)], [[ONE], []]);
    // Wanderer refusing: reported, the record keeps 'locked' (a push run tries again)
    $refuse = true;
    $writes = [];
    check('unlock refused: reported', wanderer_push_unlock_systems($db, $L['linkID'], $L['baseUrl'], $L['mapSlug'], $F['token'], [ONE]), [ONE]);
    check('unlock refused: still locked, record kept', [wsys($F, ONE)['locked'], wanderer_push_locked_systems($db, $L['linkID'])], [true, [ONE]]);
    $refuse = 404;
    check('a 404 (from a server in between) is taken as nothing to unlock', wanderer_push_unlock_systems($db, $L['linkID'], $L['baseUrl'], $L['mapSlug'], $F['token'], [ONE]), []);
    $db->prepare('UPDATE fork_wanderer_pushed SET state = JSON_SET(state, "$.locked", true) WHERE linkID = ? AND kind = "sys"')->execute([$L['linkID']]);
    $refuse = false;
    // the scope moved on a paused link (the save unlocks it, no run needed): unlocked, the record keeps 'added' only
    $writes = [];
    check('unlock: done', wanderer_push_unlock_systems($db, $L['linkID'], $L['baseUrl'], $L['mapSlug'], $F['token'], [ONE]), []);
    check('unlock: the request, the system unlocked', [$writes, wsys($F, ONE)['locked']], [['PUT systems/' . ONE . ' {"locked":false}'], false]);
    // (one the push created before it had a scope, locked for it: 'locked' only, marked 'added' once unlocked, so the
    // next run lets go of it rather than taking it for a whole-chain system of its own)
    $cur = wanderer_push_mapping($db, $L['linkID'])['sys:' . ONE];
    wanderer_push_save($db, $L['linkID'], 'sys', (string) ONE, ['state' => ['added' => false, 'locked' => true] + $cur['state']]);
    wanderer_push_unlock_systems($db, $L['linkID'], $L['baseUrl'], $L['mapSlug'], $F['token'], [ONE]);
    check('unlock: the record keeps \'added\', not \'locked\'', array_intersect_key(wanderer_push_mapping($db, $L['linkID'])['sys:' . ONE]['state'], ['added' => 1, 'locked' => 1]), ['added' => true]);
    // the next push run on another scope lets go of it (no second unlock) and its signature
    $db->prepare('UPDATE fork_wanderer_maps SET scopeSystemID = ? WHERE maskID = ?')->execute([HOME, $mask]);
    $writes = [];
    wanderer_push_mask($db, linkRow($db, $mask), 'interval');
    check('scope moved: no second unlock, the old system and its site let go of, nothing removed', [array_values(array_filter($writes, function ($w) { return strpos($w, 'systems/' . ONE) !== false || strpos($w, 'DELETE') === 0; })),
        array_values(array_filter(pushed($db, $mask), function ($p) { return strpos($p, (string) ONE) !== false; })), wsys($F, ONE)['visible'], wsig($F, ONE, 'QRS-123') !== null], [[], [], true, true]);
    // a save moving the scope away from a system Wanderer users had (no lock of the push's): its signature records and
    // its own let go of at once, so the whole chain's no-solo rule can't remove what the link sent there
    $db->prepare('INSERT INTO fork_wanderer_pushed (linkID, kind, pushKey, wandererID, origin, seen, state, updatedAt) VALUES (?, "sys", ?, "", "adopted", 1, "{}", UTC_TIMESTAMP()), (?, "sig", ?, "w-x", "created", 1, "{}", UTC_TIMESTAMP())')
        ->execute([$L['linkID'], (string) J2, $L['linkID'], J2 . ':abc999']);
    wanderer_push_scope_left($db, $L['linkID'], J2);
    check('scope left: the old system\'s records let go of (its chain name record stays as it was)', array_values(array_filter(pushed($db, $mask), function ($p) { return strpos($p, (string) J2) !== false && strpos($p, 'tname') !== 0; })), []);
    wanderer_push_save($db, $L['linkID'], 'sys', (string) HOME, ['origin' => 'created', 'seen' => 1, 'state' => ['locked' => true, 'added' => true]]);
    wanderer_push_scope_left($db, $L['linkID'], HOME);
    check('scope left: a system with the push\'s lock keeps its record (unlocked after the save)', in_array('sys ' . HOME, pushed($db, $mask), true), true);

    // Disconnect: the records gone after the unlock (as the endpoint does): nothing left to unlock
    $db->prepare('DELETE FROM fork_wanderer_pushed WHERE linkID = ?')->execute([$L['linkID']]);
    check('no records: nothing to unlock', wanderer_push_locked_systems($db, $L['linkID']), []);

    // ---- import of one system: its signatures only, no holes; Tripwire's chain elsewhere untouched ----
    cleanup($db, $mask);
    $own = $sig('own001', J2, 'data', 'A pilot\'s own site in J2');
    // Tripwire's hole HOME - J2 from a jump: no ID on HOME's side yet (Wanderer has ABC-123 there)
    $blank = $sig(null, HOME);
    $jumpedFar = $sig('xyz789', J2);
    $jumped = $hole($blank, $jumpedFar, 'D383', 'initial');
    $db->prepare('INSERT INTO fork_wanderer_maps (maskID, baseUrl, mapSlug, direction, scopeSystemID, token, tokenHint, intervalMin, enabled, live, updatedAt) VALUES (?, ?, ?, "pull", ?, ?, ?, 2, 1, 0, UTC_TIMESTAMP())')
        ->execute([$mask, 'https://wanderer.test', 'otherworld-chain', HOME, wanderer_seal($F['token']), '1234']);
    $writes = [];
    $r = wanderer_sync_mask($db, linkRow($db, $mask), 'requested');
    check('import ok, nothing written to Wanderer', [$r['ok'], $writes], [true, []]);
    $sys = array_unique(array_map('intval', array_column(q($db, 'SELECT systemID FROM signatures WHERE maskID = ? AND id NOT IN (?, ?)', [$mask, $own, $jumpedFar]), 'systemID')));
    sort($sys);
    check('import: signatures in the one system only (and the far sides of its wormhole signatures, to "Unknown")', array_values(array_diff($sys, [HOME, 0, WANDERER_UNKNOWN_GENERIC])), []);
    check('import: no hole between two systems (but the pilots\' own)', (int) q($db, 'SELECT COUNT(*) n FROM wormholes w JOIN signatures a ON a.id = w.initialID JOIN signatures b ON b.id = w.secondaryID WHERE w.maskID = ? AND w.id <> ? AND a.systemID > 30000000 AND b.systemID > 30000000', [$mask, $jumped])[0]['n'], 0);
    check('import: the signatures of the system came in', (int) q($db, 'SELECT COUNT(*) n FROM signatures WHERE maskID = ? AND systemID = ?', [$mask, HOME])[0]['n'] >= 5, true);
    check('import: the jumped hole\'s side got its ID, no second hole for it', [q($db, 'SELECT signatureID FROM signatures WHERE id = ?', [$blank])[0]['signatureID'],
        (int) q($db, 'SELECT COUNT(*) n FROM signatures WHERE maskID = ? AND systemID = ? AND signatureID = "abc123"', [$mask, HOME])[0]['n']], ['abc123', 1]);
    check('import: its far side in J2 as it was', array_map('strval', q($db, 'SELECT s.systemID, s.signatureID FROM wormholes w JOIN signatures s ON s.id = w.secondaryID WHERE w.id = ?', [$jumped])[0]), ['systemID' => (string) J2, 'signatureID' => 'xyz789']);
    check('import: a pilot\'s own site elsewhere untouched', q($db, 'SELECT name FROM signatures WHERE id = ?', [$own])[0]['name'], 'A pilot\'s own site in J2');
    check('import: records for the one system only', array_values(array_filter(array_column(q($db, 'SELECT kind FROM fork_wanderer_objects WHERE linkID IN (SELECT linkID FROM fork_wanderer_maps WHERE maskID = ?)', [$mask]), 'kind'), function ($k) { return $k === 'hole'; })), []);

    // ---- the one system leaves the map (Wanderer's clean-up: an import link doesn't lock it): its signatures stay in
    // Tripwire, let go of after two runs ----
    $countHome = function () use ($db, $mask) { return (int) q($db, 'SELECT COUNT(*) n FROM signatures WHERE maskID = ? AND systemID = ?', [$mask, HOME])[0]['n']; };
    $had = $countHome();
    foreach ($F['systems'] as &$s) if ($s['solar_system_id'] === HOME) $s['visible'] = false;
    unset($s);
    wanderer_sync_mask($db, linkRow($db, $mask), 'interval');
    wanderer_sync_mask($db, linkRow($db, $mask), 'interval');
    check('system gone: its signatures stay in Tripwire', $countHome(), $had);
    check('system gone: its signature records let go of', array_values(array_filter(array_column(q($db, 'SELECT kind FROM fork_wanderer_objects WHERE linkID IN (SELECT linkID FROM fork_wanderer_maps WHERE maskID = ?)', [$mask]), 'kind'), function ($k) { return $k === 'sig' || $k === 'whsig'; })), []);
    foreach ($F['systems'] as &$s) if ($s['solar_system_id'] === HOME) $s['visible'] = true;
    unset($s);
    wanderer_sync_mask($db, linkRow($db, $mask), 'interval');   // (taken up again)

    // ---- the import back to the whole chain: the one system's wormhole signatures become sides of the chain's holes,
    // nothing of the system is lost ----
    $homeSigs = function () use ($db, $mask) { $ids = array_column(q($db, 'SELECT signatureID FROM signatures WHERE maskID = ? AND systemID = ? AND signatureID IS NOT NULL ORDER BY signatureID', [$mask, HOME]), 'signatureID'); return $ids; };
    $before = $homeSigs();
    $db->prepare('UPDATE fork_wanderer_maps SET scopeSystemID = 0 WHERE maskID = ?')->execute([$mask]);
    $r = wanderer_sync_mask($db, linkRow($db, $mask), 'requested');
    check('whole chain import ok', $r['ok'], true);
    check('whole chain import: no system has two notes from Wanderer (one let go of is taken over again)', (int) q($db, 'SELECT COUNT(*) n FROM (SELECT systemID FROM comments WHERE maskID = ? AND modifiedByName = ? GROUP BY systemID HAVING COUNT(*) > 1) d', [$mask, WANDERER_ACTOR])[0]['n'], 0);
    check('whole chain import: the system\'s signatures all stay', array_values(array_intersect($before, $homeSigs())), $before);
    check('whole chain import: its holes now lead to the chain\'s systems', (int) q($db, 'SELECT COUNT(*) n FROM wormholes w JOIN signatures a ON a.id = w.initialID JOIN signatures b ON b.id = w.secondaryID WHERE w.maskID = ? AND a.systemID > 30000000 AND b.systemID > 30000000', [$mask])[0]['n'] >= 2, true);
    check('whole chain import: a pilot\'s own site untouched', q($db, 'SELECT name FROM signatures WHERE id = ?', [$own])[0]['name'], 'A pilot\'s own site in J2');

    // ---- both ways, one system: the system's signatures both ways, nothing else; a second run writes nothing ----
    cleanup($db, $mask);
    $F = fixture();
    $hole($sig('abc123', HOME, 'wormhole', 'A'), $sig('xyz789', J2), 'D383', 'initial');
    $j2site = $sig('jsi222', J2, 'data', 'Site in J2');
    $sig('nws111', HOME, 'gas', 'Tripwire gas');
    $connsBefore = count($F['connections']);
    $db->prepare('INSERT INTO fork_wanderer_maps (maskID, baseUrl, mapSlug, direction, scopeSystemID, token, tokenHint, intervalMin, enabled, live, updatedAt) VALUES (?, ?, ?, "both", ?, ?, ?, 2, 1, 0, UTC_TIMESTAMP())')
        ->execute([$mask, 'https://wanderer.test', 'otherworld-chain', HOME, wanderer_seal($F['token']), '1234']);
    $writes = [];
    $r = wanderer_both_mask($db, linkRow($db, $mask), 'requested');
    check('both ways ok', $r['ok'] ?? null, true);
    check('both ways: Tripwire\'s new site in the system sent', wsig($F, HOME, 'NWS-111') !== null, true);
    check('both ways: nothing sent for another system, no connection added', [wsig($F, J2, 'JSI-222'), count($F['connections'])], [null, $connsBefore]);
    check('both ways: the system\'s Wanderer signatures came in', (int) q($db, 'SELECT COUNT(*) n FROM signatures WHERE maskID = ? AND systemID = ? AND signatureID IN ("ghi789", "jkl012")', [$mask, HOME])[0]['n'], 2);
    check('both ways: no hole between two systems created', (int) q($db, 'SELECT COUNT(*) n FROM wormholes w JOIN signatures a ON a.id = w.initialID JOIN signatures b ON b.id = w.secondaryID WHERE w.maskID = ? AND a.systemID > 30000000 AND b.systemID > 30000000', [$mask])[0]['n'], 1);
    $noteRows = q($db, 'SELECT state FROM fork_wanderer_objects WHERE kind = "note" AND wandererKey = ? AND linkID IN (SELECT linkID FROM fork_wanderer_maps WHERE maskID = ?)', [(string) HOME, $mask]);
    check('both ways: the system locked by Wanderer users (the fixture\'s), its note says so', [wanderer_push_locked_systems($db, linkRow($db, $mask)['linkID']), strpos(implode('', array_column($noteRows, 'state')), 'Locked on') !== false], [[], true]);
    check('both ways: J2 left alone', q($db, 'SELECT name FROM signatures WHERE id = ?', [$j2site])[0]['name'], 'Site in J2');
    $writes = [];
    wanderer_both_mask($db, linkRow($db, $mask), 'interval');
    check('both ways: the second run writes nothing to Wanderer', $writes, []);
    // the users unlock it: the push takes it over with its own lock, which the note doesn't tell
    foreach ($F['systems'] as &$s) if ($s['solar_system_id'] === HOME) $s['locked'] = false;
    unset($s);
    wanderer_both_mask($db, linkRow($db, $mask), 'interval');
    wanderer_both_mask($db, linkRow($db, $mask), 'interval');
    $noteRows = q($db, 'SELECT state FROM fork_wanderer_objects WHERE kind = "note" AND wandererKey = ? AND linkID IN (SELECT linkID FROM fork_wanderer_maps WHERE maskID = ?)', [(string) HOME, $mask]);
    check('both ways: the push\'s own lock, not told in the note', [wsys($F, HOME)['locked'], wanderer_push_locked_systems($db, linkRow($db, $mask)['linkID']), strpos(implode('', array_column($noteRows, 'state')), 'Locked on') === false], [true, [HOME], true]);

    // ---- an import of one system switched to both ways: the connection sides it brought in (their far side "Unknown"
    // in Tripwire) keep their link in Wanderer ----
    cleanup($db, $mask);
    $F = fixture();
    $linkedBefore = array_values(array_filter(array_map(function ($s) { return $s['solar_system_id'] === HOME && !$s['deleted'] && !empty($s['linked_system_id']) ? $s['eve_id'] . '>' . $s['linked_system_id'] : null; }, $F['signatures'])));
    $db->prepare('INSERT INTO fork_wanderer_maps (maskID, baseUrl, mapSlug, direction, scopeSystemID, token, tokenHint, intervalMin, enabled, live, updatedAt) VALUES (?, ?, ?, "pull", ?, ?, ?, 2, 1, 0, UTC_TIMESTAMP())')
        ->execute([$mask, 'https://wanderer.test', 'otherworld-chain', HOME, wanderer_seal($F['token']), '1234']);
    check('import then both: import ok', wanderer_sync_mask($db, linkRow($db, $mask), 'requested')['ok'], true);
    $db->prepare('UPDATE fork_wanderer_maps SET direction = "both" WHERE maskID = ?')->execute([$mask]);
    $writes = [];
    check('import then both: both ways ok', wanderer_both_mask($db, linkRow($db, $mask), 'requested')['ok'] ?? null, true);
    check('import then both: the system\'s links in Wanderer as they were', [count($linkedBefore) > 0, array_values(array_filter(array_map(function ($s) { return $s['solar_system_id'] === HOME && !$s['deleted'] && !empty($s['linked_system_id']) ? $s['eve_id'] . '>' . $s['linked_system_id'] : null; }, $F['signatures'])))],
        [true, $linkedBefore]);
    // ... and then back to the whole chain, both ways: Wanderer's links stay, Tripwire's holes are taken over, none added
    $holesAt = function () use ($db, $mask) { return (int) q($db, 'SELECT COUNT(*) n FROM wormholes w JOIN signatures a ON a.id = w.initialID JOIN signatures b ON b.id = w.secondaryID WHERE w.maskID = ? AND (a.systemID = ? OR b.systemID = ?)', [$mask, HOME, HOME])[0]['n']; };
    $holesBefore = $holesAt();
    $db->prepare('UPDATE fork_wanderer_maps SET scopeSystemID = 0 WHERE maskID = ?')->execute([$mask]);
    wanderer_both_mask($db, linkRow($db, $mask), 'requested');
    wanderer_both_mask($db, linkRow($db, $mask), 'interval');
    check('one system both ways, back to the whole chain: Wanderer\'s links as they were', array_values(array_filter(array_map(function ($s) { return $s['solar_system_id'] === HOME && !$s['deleted'] && !empty($s['linked_system_id']) ? $s['eve_id'] . '>' . $s['linked_system_id'] : null; }, $F['signatures']))), $linkedBefore);
    check('one system both ways, back to the whole chain: no second hole in the system', $holesAt(), $holesBefore);

    // ---- a push of one system taking over a Wanderer signature whose connection a Wanderer user removed (its link
    // stays on the signature): the POST leaves the link out (with it, Wanderer adds the connection again) ----
    cleanup($db, $mask);
    $F = fixture();
    $F['connections'] = array_values(array_filter($F['connections'], function ($c) {
        return [min($c['solar_system_source'], $c['solar_system_target']), max($c['solar_system_source'], $c['solar_system_target'])] !== [min(HOME, J2), max(HOME, J2)];
    }));
    check('stale link: Wanderer\'s signature still links J2, no connection', (int) wsig($F, HOME, 'ABC-123')['linked_system_id'], J2);
    $hole($sig('abc123', HOME, 'wormhole'), $sig('xyz789', J2), 'D383', 'initial');
    $db->prepare('INSERT INTO fork_wanderer_maps (maskID, baseUrl, mapSlug, direction, scopeSystemID, token, tokenHint, intervalMin, enabled, live, updatedAt) VALUES (?, ?, ?, "push", ?, ?, ?, 2, 1, 0, UTC_TIMESTAMP())')
        ->execute([$mask, 'https://wanderer.test', 'otherworld-chain', HOME, wanderer_seal($F['token']), '1234']);
    $posted = [];
    check('stale link: push ok', wanderer_push_mask($db, linkRow($db, $mask), 'requested')['ok'], true);
    check('stale link: the signature taken over, with no link sent; Wanderer\'s kept', [count($posted) > 0, array_filter($posted, function ($b) { return array_key_exists('linked_system_id', $b); }), (int) wsig($F, HOME, 'ABC-123')['linked_system_id']],
        [true, [], J2]);
} finally {
    cleanup($db, $mask);
    wanderer_transport(null, true);
}

echo ($failures ? "FAILED $failures of $count" : "OK: $count checks") . "\n";
exit($failures ? 1 : 0);
