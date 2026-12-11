<?php
// Fork-owned: Wanderer push runs (Tripwire -> Wanderer; wanderer/push.php) against the dev database, with the requests
// answered by a fake Wanderer in memory (the fixture docker/dev/wanderer-fixtures/map.json, written to by
// docker/dev/wanderer-writes.inc.php, the dev mock's own write code). Covers: the first push adopting what the map has and
// adding the rest (a new system too), a second run writing nothing, a change in Tripwire written as that one field, an
// edit made in Wanderer kept, a signature deleted in Wanderer left deleted, a collapsed hole removed with the system the
// push added, Tripwire's own rows never touched, a refused token backing off, an answer without systems changing nothing,
// and the import leaving a push link alone. Own test mask; cleans up.
//   docker compose -f docker-compose.dev.yml exec -T app php wanderer/tests/wanderer_push_sync_test.php
if (php_sapi_name() !== 'cli') { http_response_code(404); exit(); }

chdir(__DIR__ . '/../..');
require_once('config.php');
require_once(__DIR__ . '/../push.php');
require_once(__DIR__ . '/../../docker/dev/wanderer-writes.inc.php');

$mask = '999990042.0';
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
    foreach (['fork_wanderer_objects', 'fork_wanderer_pushed', 'fork_wanderer_history'] as $t) {   // (a link's rows: by its linkID)
        try { $db->prepare("DELETE FROM $t WHERE linkID IN (SELECT linkID FROM fork_wanderer_maps WHERE maskID = ?)")->execute([$mask]); } catch (Throwable $e) { /* table not there */ }
    }
    foreach (['wormholes', 'signatures', 'comments', 'fork_wanderer_pushed', 'fork_wanderer_objects', 'fork_wanderer_maps'] as $t) {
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
function wsig(array $F, $sys, $eve) {
    foreach ($F['signatures'] as $s) if (!$s['deleted'] && $s['solar_system_id'] === $sys && $s['eve_id'] === $eve) return $s;
    return null;
}
function wconn(array $F, $a, $b) {
    foreach ($F['connections'] as $c) if (($c['solar_system_source'] === $a && $c['solar_system_target'] === $b) || ($c['solar_system_source'] === $b && $c['solar_system_target'] === $a)) return $c;
    return null;
}
function visible(array $F, $id) {
    foreach ($F['systems'] as $s) if ($s['solar_system_id'] === $id) return $s['visible'];
    return false;
}

const HOME = 31002238;   // J115405, the fixture's home (locked, status Home)
const J2 = 31000376;     // J160941
const NEWJ = 31001234;   // not on the Wanderer map yet
const SOLO = 31001300;   // a system Tripwire has only a site in

// The fake Wanderer: reads as the API answers them, writes through the dev mock's write code; every write is logged
$F = fixture();
$apiStatus = 200;
$noSystems = false;
$writes = [];
wanderer_resolver(function ($host) { return ['203.0.113.20']; });
wanderer_transport(function ($url, $headers, $pin, $method = 'GET', $body = null) use (&$F, &$apiStatus, &$noSystems, &$writes) {
    if (!in_array('Authorization: Bearer ' . $F['token'], $headers, true)) return [401, '{"error":"Unauthorized (invalid token for map)"}', null];
    if ($apiStatus !== 200) return [$apiStatus, $apiStatus === 401 ? 'Unauthorized (map subscription not active)' : '{}', null];
    $path = parse_url($url, PHP_URL_PATH);
    parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
    if (!preg_match('~^/api/maps/otherworld-chain/(.+)$~', $path, $m)) return [404, '{}', null];
    if ($method !== 'GET') {
        $writes[] = $method . ' ' . $m[1];
        [$status, $answer] = wm_write($F, $method, $m[1], $query, $body === null ? null : json_decode($body, true));
        return [$status, $answer === null ? '' : json_encode($answer), null];
    }
    $visible = array_values(array_filter($F['systems'], function ($s) { return $s['visible']; }));
    $on = array_column($visible, 'solar_system_id');
    if ($m[1] === 'systems') return [200, json_encode(['data' => $noSystems ? ['systems' => [], 'connections' => []] : ['systems' => $visible, 'connections' => $F['connections']]]), null];
    if ($m[1] === 'signatures') return [200, json_encode(['data' => array_values(array_filter($F['signatures'], function ($s) use ($on) { return !$s['deleted'] && in_array($s['solar_system_id'], $on, true); }))]), null];
    if ($m[1] === 'export') return [200, json_encode(['data' => ['map' => $F['map']]]), null];
    return [404, '{}', null];
});
$logged = [];
wanderer_log_sink(function ($m) use (&$logged) { $logged[] = $m; });

$db = connect();
wanderer_ensure_schema($db);
cleanup($db, $mask);
try {
    // The mask's chain: HOME -> J2 (D383 scanned at home; on the Wanderer map already), J2 -> NEWJ (H296 on NEWJ's side),
    // a data site at home, a hole from home to a C3 not visited yet, and a signature not scanned yet
    $ins = $db->prepare('INSERT INTO signatures (signatureID, systemID, type, name, lifeTime, lifeLeft, lifeLength, createdByID, createdByName, modifiedByID, modifiedByName, modifiedTime, maskID)
        VALUES (?, ?, ?, ?, NOW(), NOW() + INTERVAL 1 DAY, 86400, 990201, "Scout", 990201, "Scout", NOW(), ?)');
    $sig = function ($sid, $sys, $type = 'wormhole', $name = null) use ($ins, $db, $mask) { $ins->execute([$sid, $sys, $type, $name, $mask]); return (int) $db->lastInsertId(); };
    $hole = function ($a, $b, $type, $parent, $mass = 'stable') use ($db, $mask) {
        $db->prepare('INSERT INTO wormholes (initialID, secondaryID, type, parent, life, mass, maskID) VALUES (?, ?, ?, ?, "stable", ?, ?)')->execute([$a, $b, $type, $parent, $mass, $mask]);
        return (int) $db->lastInsertId();
    };
    $h1 = $hole($sig('abc123', HOME, 'wormhole', 'A'), $sig('xyz789', J2), 'D383', 'initial');
    $pqr = $sig('pqr111', J2);
    $stu = $sig('stu222', NEWJ);
    $h2 = $hole($pqr, $stu, 'H296', 'secondary');
    $site = $sig('mno777', HOME, 'data', 'Unsecured Frontier Enclave Relay');
    $hole($sig('jkl333', HOME), $sig(null, 5), 'D845', 'initial');
    $sig(null, HOME, 'unknown');
    $sig('sol999', SOLO, 'relic', 'Lonely ruins');   // a site in a system with no hole: not synced (no solo systems)
    $before = q($db, 'SELECT id, signatureID, systemID, type, name, modifiedTime FROM signatures WHERE maskID = ? ORDER BY id', [$mask]);

    $db->prepare('INSERT INTO fork_wanderer_maps (maskID, baseUrl, mapSlug, direction, token, tokenHint, intervalMin, enabled, live, updatedAt) VALUES (?, ?, ?, "push", ?, ?, 2, 1, 0, UTC_TIMESTAMP())')
        ->execute([$mask, 'https://wanderer.test', 'otherworld-chain', wanderer_seal($F['token']), '1234']);
    check('the link is a push link', wanderer_direction(linkRow($db, $mask)), 'push');
    check('no W marks for a push link', wanderer_marks($db, $mask), null);
    check('the import leaves a push link alone', wanderer_sync_mask($db, linkRow($db, $mask))['busy'] ?? false, true);

    // ---- first push ----
    // a Wanderer user's own temporary name and a type Tripwire doesn't know survive the adopt (Wanderer's upsert would empty them)
    foreach ($F['signatures'] as &$s) if ($s['eve_id'] === 'ABC-123' && (int) $s['solar_system_id'] === HOME) $s['temporary_name'] = 'Their name';
    unset($s);
    $r = wanderer_push_mask($db, linkRow($db, $mask), 'requested');
    check('first push ok', $r['ok'], true);
    $c = $r['counts'];
    check('first push counts: new system, connection, 4 signatures; 2 systems, the connection and 2 signatures adopted',
        [$c['created'], $c['adopted'], $c['updated'], $c['removed'], $c['errors'], $c['first']], [6, 5, 0, 0, 0, true]);
    check('one batch for systems and connections, one request per signature', $writes, ['POST systems', 'POST signatures', 'POST signatures', 'POST signatures', 'POST signatures', 'POST signatures', 'POST signatures']);
    $link = linkRow($db, $mask);
    check('status saved', [$link['mapName'], $link['lastError'], (int) $link['failures'], $link['firstImportAt'] !== null, $link['mode']], ['Otherworld Chain', '', 0, true, 'push']);
    $conn = wconn($F, J2, NEWJ);
    check('the new hole is on the map, from the side it was scanned', [$conn['solar_system_source'], $conn['solar_system_target'], $conn['wormhole_type'], $conn['ship_size_type'], $conn['mass_status']],
        [NEWJ, J2, 'H296', 4, 0]);
    check('the new system is on the map', visible($F, NEWJ), true);
    $at = function ($id) use (&$F) { foreach ($F['systems'] as $s) if ($s['solar_system_id'] === $id) return [$s['position_x'], $s['position_y']]; return null; };
    // J2 (200, 0) is where it hangs from; Amamake (400, 0) is in the way of the spot right of it: one row down
    check('the new system is placed next to J2, clear of what is on the map', $at(NEWJ), [410, 75]);
    check('the layout record of the new system', json_decode(q($db, 'SELECT state FROM fork_wanderer_pushed WHERE linkID IN (SELECT linkID FROM fork_wanderer_maps WHERE maskID = ?) AND kind = "sys" AND pushKey = ?', [$mask, NEWJ])[0]['state'], true),
        ['x' => 410, 'y' => 75, 'r' => HOME]);
    check('a site in a system with no connection is not sent, nor its system added', [wsig($F, SOLO, 'SOL-999'), visible($F, SOLO), $r['counts']['solo']], [null, false, 1]);
    check('the systems on the map stay where they are', [$at(HOME), $at(J2)], [[0, 0], [200, 0]]);
    check('the hole signatures: type on its side, K162 on the other, linked', [wsig($F, NEWJ, 'STU-222')['type'], wsig($F, J2, 'PQR-111')['type'], wsig($F, J2, 'PQR-111')['linked_system_id']],
        ['H296', 'K162', NEWJ]);
    check('the site', [wsig($F, HOME, 'MNO-777')['group'], wsig($F, HOME, 'MNO-777')['name']], ['Data Site', 'Unsecured Frontier Enclave Relay']);
    check('a hole to a class: its destination', wsig($F, HOME, 'JKL-333')['custom_info'], '{"destType":"c3"}');
    check('the chain label of an adopted signature', wsig($F, HOME, 'ABC-123')['description'], 'A');
    check("an adopted signature keeps the Wanderer user's temporary name", wsig($F, HOME, 'ABC-123')['temporary_name'], 'Their name');
    check("Wanderer's own signatures stay", [wsig($F, HOME, 'GHI-789') !== null, wsig($F, HOME, 'AAA-001') !== null], [true, true]);
    check('Tripwire rows untouched', q($db, 'SELECT id, signatureID, systemID, type, name, modifiedTime FROM signatures WHERE maskID = ? ORDER BY id', [$mask]), $before);
    check('nothing imported', (int) q($db, 'SELECT COUNT(*) n FROM fork_wanderer_objects WHERE linkID IN (SELECT linkID FROM fork_wanderer_maps WHERE maskID = ?)', [$mask])[0]['n'], 0);

    // ---- nothing changed: the next run writes nothing (it only notes what the map shows) ----
    $writes = [];
    $r = wanderer_push_mask($db, linkRow($db, $mask), 'interval');
    check('second run ok, writes nothing', [$r['ok'], $writes, $r['counts']['created'] + $r['counts']['updated'] + $r['counts']['removed']], [true, [], 0]);
    check('everything written was seen on the map', (int) q($db, 'SELECT COUNT(*) n FROM fork_wanderer_pushed WHERE linkID IN (SELECT linkID FROM fork_wanderer_maps WHERE maskID = ?) AND seen = 0', [$mask])[0]['n'], 0);

    // ---- a change in Tripwire: the fingerprint moves, one field is written; an edit made in Wanderer stays ----
    $fp = wanderer_push_fingerprint($db, $mask);
    $db->prepare('UPDATE wormholes SET mass = "critical" WHERE id = ?')->execute([$h2]);
    check('the fingerprint sees a wormhole change', wanderer_push_fingerprint($db, $mask) !== $fp, true);
    foreach ($F['signatures'] as &$s) if ($s['eve_id'] === 'MNO-777') $s['name'] = 'Renamed in Wanderer';
    unset($s);
    $writes = [];
    $r = wanderer_push_mask($db, linkRow($db, $mask), 'change');
    check('the change is one write', [$r['counts']['updated'], $writes], [1, ['POST systems']]);
    check('mass critical on the map', wconn($F, J2, NEWJ)['mass_status'], 2);
    check("Wanderer's edit of a field Tripwire didn't change stays", wsig($F, HOME, 'MNO-777')['name'], 'Renamed in Wanderer');
    foreach ($F['signatures'] as &$s) if ($s['eve_id'] === 'MNO-777') { $s['group'] = 'Relic Site'; $s['temporary_name'] = 'T-site'; }
    unset($s);
    $db->prepare('UPDATE signatures SET name = ? WHERE id = ?')->execute(['Central Guristas Survey Site', $site]);
    $writes = [];
    wanderer_push_mask($db, linkRow($db, $mask), 'change');
    check('until Tripwire changes it: then only that field, by the signature id', [$writes, wsig($F, HOME, 'MNO-777')['name']],
        [['PUT signatures/' . wsig($F, HOME, 'MNO-777')['id']], 'Central Guristas Survey Site']);
    check('and an edit made in Wanderer to another field of it stays', [wsig($F, HOME, 'MNO-777')['group'], wsig($F, HOME, 'MNO-777')['temporary_name']], ['Relic Site', 'T-site']);

    // ---- deleted in Wanderer: left deleted while Tripwire keeps it ----
    foreach ($F['signatures'] as &$s) if ($s['eve_id'] === 'MNO-777') $s['deleted'] = true;
    unset($s);
    $writes = [];
    wanderer_push_mask($db, linkRow($db, $mask), 'interval');
    $r = wanderer_push_mask($db, linkRow($db, $mask), 'interval');
    check('missing twice: left alone, not written again', [$r['counts']['dismissed'], $writes, wsig($F, HOME, 'MNO-777')], [1, [], null]);
    $db->prepare('UPDATE signatures SET name = ? WHERE id = ?')->execute(['Changed again', $site]);
    $writes = [];
    wanderer_push_mask($db, linkRow($db, $mask), 'change');
    check('even when Tripwire changes it', $writes, []);

    // ---- the J2 -> NEWJ hole collapses in Tripwire: removed from Wanderer, with the system the push added ----
    $db->prepare('DELETE FROM wormholes WHERE id = ?')->execute([$h2]);
    $db->prepare('DELETE FROM signatures WHERE id IN (?, ?)')->execute([$pqr, $stu]);
    $pqrID = wsig($F, J2, 'PQR-111')['id'];
    $stuID = wsig($F, NEWJ, 'STU-222')['id'];
    $writes = [];
    $r = wanderer_push_mask($db, linkRow($db, $mask), 'change');
    // (removing one side of a hole makes Wanderer remove the other side too; its own removal then answers 422: not an error)
    check('removed: both signatures and the connection (the system stays)', [$r['counts']['removed'], $r['counts']['errors'], linkRow($db, $mask)['lastError'], $writes],
        [2, 0, '', ['DELETE signatures/' . $pqrID, 'DELETE signatures/' . $stuID, 'DELETE connections/' . $conn['id']]]);
    check('gone from the map, the system left on it', [wconn($F, J2, NEWJ), visible($F, NEWJ), wsig($F, J2, 'PQR-111')], [null, true, null]);
    wanderer_push_mask($db, linkRow($db, $mask), 'interval');
    check('the other side is forgotten by the next run', (int) q($db, 'SELECT COUNT(*) n FROM fork_wanderer_pushed WHERE linkID IN (SELECT linkID FROM fork_wanderer_maps WHERE maskID = ?) AND pushKey LIKE ?', [$mask, NEWJ . ':%'])[0]['n'], 0);
    check('the system the push added, bare now, waits for a second snapshot', [visible($F, NEWJ), in_array('DELETE systems/' . NEWJ, $writes, true)], [true, false]);
    wanderer_push_mask($db, linkRow($db, $mask), 'interval');
    check('and is removed from the map the run after (no solo systems)', [visible($F, NEWJ), in_array('DELETE systems/' . NEWJ, $writes, true)], [false, true]);
    check('the adopted hole and the home system stay', [wconn($F, HOME, J2) !== null, visible($F, HOME), visible($F, J2)], [true, true, true]);

    // ---- chain names: Tripwire's go out as temporary names; a push link never writes Tripwire ----
    $sysName = function ($id) use (&$F) { foreach ($F['systems'] as $s) if ($s['solar_system_id'] === $id) return $s['temporary_name']; return false; };
    check("names: the first push kept the name a Wanderer user gave J2 ('C2 west'; a first look keeps each side's own)", $sysName(J2), 'C2 west');
    $db->prepare('UPDATE signatures SET name = "AB" WHERE maskID = ? AND signatureID = "abc123"')->execute([$mask]);
    $writes = [];
    wanderer_push_mask($db, linkRow($db, $mask), 'change');
    check('names: renamed in Tripwire: the signature and the system it leads to get it', [$writes, wsig($F, HOME, 'ABC-123')['temporary_name'], $sysName(J2)],
        [['PUT signatures/' . wsig($F, HOME, 'ABC-123')['id'], 'PUT systems/' . J2], 'AB', 'AB']);
    $writes = [];
    wanderer_push_mask($db, linkRow($db, $mask), 'interval');
    check('names: then nothing', $writes, []);
    foreach ($F['systems'] as &$s) if ($s['solar_system_id'] === J2) $s['temporary_name'] = 'Wy';
    unset($s);
    $writes = [];
    wanderer_push_mask($db, linkRow($db, $mask), 'interval');
    check("names: renamed in Wanderer: left as it is, and a push link doesn't bring it in", [$writes, $sysName(J2), q($db, 'SELECT name FROM signatures WHERE maskID = ? AND signatureID = "abc123"', [$mask])[0]['name']],
        [[], 'Wy', 'AB']);

    // ---- Wanderer refuses: the run fails and backs off; nothing is lost ----
    $apiStatus = 401;
    $r = wanderer_push_mask($db, linkRow($db, $mask), 'interval');
    $link = linkRow($db, $mask);
    check('refused: failed, backing off', [$r['ok'], (int) $link['failures'], strtotime($link['nextRunAt'] . ' UTC') > time() + 60], [false, 1, true]);
    check('refused: the reason', $link['lastError'], 'Wanderer returned 401: are you sure the map has an active subscription? Wanderer opens the API only for maps with an active subscription');
    $apiStatus = 200;
    $r = wanderer_push_mask($db, linkRow($db, $mask), 'interval');
    check('back: ok again', [$r['ok'], (int) linkRow($db, $mask)['failures']], [true, 0]);

    // ---- an answer without systems: nothing is removed or written ----
    $noSystems = true;
    $writes = [];
    $r = wanderer_push_mask($db, linkRow($db, $mask), 'interval');
    check('no systems: nothing written', [$r['ok'], $writes, (int) q($db, 'SELECT COUNT(*) n FROM fork_wanderer_pushed WHERE linkID IN (SELECT linkID FROM fork_wanderer_maps WHERE maskID = ?) AND dismissed = 0', [$mask])[0]['n'] > 0], [true, [], true]);
    check('no systems: said so', strpos(linkRow($db, $mask)['lastError'], 'Wanderer returned no systems') === 0, true);
    $noSystems = false;

    // ---- a link paused or switched to import: the push leaves it ----
    $db->prepare('UPDATE fork_wanderer_maps SET direction = "pull" WHERE maskID = ?')->execute([$mask]);
    check('switched to import: no push', wanderer_push_mask($db, linkRow($db, $mask))['busy'] ?? false, true);
    check('token never in the status', strpos(json_encode(wanderer_public_state(linkRow($db, $mask))), $F['token']), false);
} finally {
    cleanup($db, $mask);
    wanderer_transport(null, true);
}

echo ($failures ? "FAILED $failures of $count" : "OK: $count checks") . "\n";
exit($failures ? 1 : 0);
