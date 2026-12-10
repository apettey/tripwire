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
require_once(__DIR__ . '/../push.php');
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
    foreach (['wormholes', 'signatures', 'systems', 'fork_wanderer_maps'] as $t) {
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
wanderer_resolver(function ($host) { return ['203.0.113.20']; });
wanderer_transport(function ($url, $headers, $pin, $method = 'GET', $body = null) use (&$F, &$writes) {
    if (!in_array('Authorization: Bearer ' . $F['token'], $headers, true)) return [401, '{"error":"Unauthorized (invalid token for map)"}', null];
    $path = parse_url($url, PHP_URL_PATH);
    parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
    if (!preg_match('~^/api/maps/otherworld-chain/(.+)$~', $path, $m)) return [404, '{}', null];
    if ($method !== 'GET') {
        $writes[] = $method . ' ' . $m[1] . ($method === 'PUT' && strpos($m[1], 'systems/') === 0 ? ' ' . $body : '');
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
    check('first push: the system, its site, then the lock', $writes, ['POST systems', 'POST signatures', 'PUT systems/' . ONE . ' {"locked":true}']);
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
    check('gone from the map: added again and locked in the same run', [in_array('POST systems', $writes, true), end($writes), wsys($F, ONE)['visible'], wsys($F, ONE)['locked']],
        [true, 'PUT systems/' . ONE . ' {"locked":true}', true, true]);

    // ---- back to the whole chain: unlocked and let go of, nothing removed ----
    $db->prepare('UPDATE fork_wanderer_maps SET scopeSystemID = 0 WHERE maskID = ?')->execute([$mask]);
    $writes = [];
    wanderer_push_mask($db, linkRow($db, $mask), 'interval');
    check('whole chain: the lock taken off, nothing removed', [in_array('PUT systems/' . ONE . ' {"locked":false}', $writes, true), array_values(array_filter($writes, function ($w) { return strpos($w, 'DELETE') === 0; }))], [true, []]);
    check('whole chain: the system and its site stay on the map, unlocked', [wsys($F, ONE)['visible'], wsys($F, ONE)['locked'], wsig($F, ONE, 'QRS-123') !== null], [true, false, true]);
    check('whole chain: the one system\'s records let go of', array_values(array_filter(pushed($db, $mask), function ($p) { return strpos($p, (string) ONE) !== false; })), []);

    // ---- import of one system: its signatures only, no holes; Tripwire's chain elsewhere untouched ----
    cleanup($db, $mask);
    $own = $sig('own001', J2, 'data', 'A pilot\'s own site in J2');
    $db->prepare('INSERT INTO fork_wanderer_maps (maskID, baseUrl, mapSlug, direction, scopeSystemID, token, tokenHint, intervalMin, enabled, live, updatedAt) VALUES (?, ?, ?, "pull", ?, ?, ?, 2, 1, 0, UTC_TIMESTAMP())')
        ->execute([$mask, 'https://wanderer.test', 'otherworld-chain', HOME, wanderer_seal($F['token']), '1234']);
    $writes = [];
    $r = wanderer_sync_mask($db, linkRow($db, $mask), 'requested');
    check('import ok, nothing written to Wanderer', [$r['ok'], $writes], [true, []]);
    $sys = array_unique(array_map('intval', array_column(q($db, 'SELECT systemID FROM signatures WHERE maskID = ? AND id <> ?', [$mask, $own]), 'systemID')));
    sort($sys);
    check('import: signatures in the one system only (and the far sides of its wormhole signatures, to "Unknown")', array_values(array_diff($sys, [HOME, 0, WANDERER_UNKNOWN_GENERIC])), []);
    check('import: no hole between two systems', (int) q($db, 'SELECT COUNT(*) n FROM wormholes w JOIN signatures a ON a.id = w.initialID JOIN signatures b ON b.id = w.secondaryID WHERE w.maskID = ? AND a.systemID > 30000000 AND b.systemID > 30000000', [$mask])[0]['n'], 0);
    check('import: the signatures of the system came in', (int) q($db, 'SELECT COUNT(*) n FROM signatures WHERE maskID = ? AND systemID = ?', [$mask, HOME])[0]['n'] >= 5, true);
    check('import: a pilot\'s own site elsewhere untouched', q($db, 'SELECT name FROM signatures WHERE id = ?', [$own])[0]['name'], 'A pilot\'s own site in J2');
    check('import: records for the one system only', array_values(array_filter(array_column(q($db, 'SELECT kind FROM fork_wanderer_objects WHERE linkID IN (SELECT linkID FROM fork_wanderer_maps WHERE maskID = ?)', [$mask]), 'kind'), function ($k) { return $k === 'hole'; })), []);
} finally {
    cleanup($db, $mask);
    wanderer_transport(null, true);
}

echo ($failures ? "FAILED $failures of $count" : "OK: $count checks") . "\n";
exit($failures ? 1 : 0);
