<?php
// Fork-owned: Wanderer sync both ways (wanderer/both.php: push, then import) against the dev database, with the requests
// answered by a fake Wanderer in memory (the fixture docker/dev/wanderer-fixtures/map.json, written to by
// docker/dev/wanderer-writes.inc.php, the dev mock's own write code). Covers: the first run sending what Tripwire has
// and bringing in what Wanderer has, linking what both have without writing either side; no echo (a run after a change
// on one side writes nothing back to it); Tripwire winning when both change the same thing; removals both ways; W marks
// only on what the import created; the push and the import each leaving a both-ways link alone. Own test mask; cleans up.
//   docker compose -f docker-compose.dev.yml exec -T app php wanderer/tests/wanderer_both_sync_test.php
if (php_sapi_name() !== 'cli') { http_response_code(404); exit(); }

chdir(__DIR__ . '/../..');
require_once('config.php');
require_once(__DIR__ . '/../both.php');
require_once(__DIR__ . '/../../docker/dev/wanderer-writes.inc.php');

$mask = '999990043.0';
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
    foreach (['wormholes', 'signatures', 'comments', 'fork_wanderer_pushed', 'fork_wanderer_objects', 'fork_wanderer_maps', 'fork_audit_log'] as $t) {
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

const HOME = 31002238;   // J115405, the fixture's home
const J2 = 31000376;     // J160941
const NEWJ = 31001234;   // not on the Wanderer map yet

// The fake Wanderer: reads as the API answers them, writes through the dev mock's write code; every write is logged
$F = fixture();
$apiStatus = 200;
$writes = [];
$failWrites = false;   // a status (500, 429, 403): Wanderer answers every write with it
$failOnly = null;      // ... only the writes to this path ('signatures')
wanderer_resolver(function ($host) { return ['203.0.113.20']; });
wanderer_transport(function ($url, $headers, $pin, $method = 'GET', $body = null) use (&$F, &$apiStatus, &$noSystems, &$writes, &$failWrites, &$failOnly) {
    if (!in_array('Authorization: Bearer ' . $F['token'], $headers, true)) return [401, '{"error":"Unauthorized (invalid token for map)"}', null];
    if ($apiStatus !== 200) return [$apiStatus, $apiStatus === 401 ? 'Unauthorized (map subscription not active)' : '{}', null];
    $path = parse_url($url, PHP_URL_PATH);
    parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
    if (!preg_match('~^/api/maps/otherworld-chain/(.+)$~', $path, $m)) return [404, '{}', null];
    if ($method !== 'GET' && $failWrites && ($failOnly === null || strpos($m[1], $failOnly) === 0)) return [$failWrites, '{"error":"refused"}', null];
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

function sigRows(PDO $db, $mask) { return q($db, 'SELECT id, signatureID, systemID, type, name, modifiedTime FROM signatures WHERE maskID = ? ORDER BY id', [$mask]); }
function twSig(PDO $db, $mask, $sid) { return q($db, 'SELECT * FROM signatures WHERE maskID = ? AND signatureID = ?', [$mask, $sid])[0] ?? null; }
function setW(array &$F, $eve, array $values) {
    foreach ($F['signatures'] as &$s) if ($s['eve_id'] === $eve) { foreach ($values as $k => $v) $s[$k] = $v; }
    unset($s);
}
function setConn(array &$F, $a, $b, array $values) {
    foreach ($F['connections'] as &$c) if (($c['solar_system_source'] === $a && $c['solar_system_target'] === $b) || ($c['solar_system_source'] === $b && $c['solar_system_target'] === $a)) { foreach ($values as $k => $v) $c[$k] = $v; }
    unset($c);
}
/** A pilot's delete, as Tripwire records it (the audit log; the sync tells it from Tripwire's own clean-up) */
function pilotDeletes(PDO $db, $mask, $sid, $sys) {
    try {
        $db->prepare("INSERT INTO fork_audit_log (maskID, at, characterID, characterName, entity, action, systemID, subject, detail) VALUES (?, UTC_TIMESTAMP(), 990201, 'Scout', 'signature', 'delete', ?, ?, '{}')")
            ->execute([$mask, $sys, $sid]);
    } catch (Throwable $e) { /* no audit log: told apart by the time Tripwire's clean-up would remove it */ }
    $db->prepare('DELETE FROM signatures WHERE maskID = ? AND signatureID = ? AND systemID = ?')->execute([$mask, $sid, $sys]);
}
/** A pilot's delete of a hole, as Tripwire records it (one wormhole delete, its signatures with it) */
function pilotDeletesHole(PDO $db, $mask, $holeID) {
    $h = q($db, 'SELECT initialID, secondaryID FROM wormholes WHERE id = ?', [$holeID])[0];
    try {
        $db->prepare("INSERT INTO fork_audit_log (maskID, at, characterID, characterName, entity, action, systemID, subject, detail) VALUES (?, UTC_TIMESTAMP(), 990201, 'Scout', 'wormhole', 'delete', ?, '', ?)")
            ->execute([$mask, HOME, json_encode(['wh' => (int) $holeID])]);
    } catch (Throwable $e) { /* no audit log */ }
    $db->prepare('DELETE FROM wormholes WHERE id = ?')->execute([$holeID]);
    $db->prepare('DELETE FROM signatures WHERE id IN (?, ?)')->execute([$h['initialID'], $h['secondaryID']]);
}
function both(PDO $db, $mask, $reason = 'interval') {
    // the worker's run, with "now" a bit later each time (the import keeps what went missing for a while)
    return wanderer_both_mask($db, linkRow($db, $mask), $reason);
}

$db = connect();
wanderer_ensure_schema($db);
cleanup($db, $mask);
try {
    // The mask's chain: HOME -> J2 (D383, on the Wanderer map already), J2 -> NEWJ (H296, not on it) and a data site
    $ins = $db->prepare('INSERT INTO signatures (signatureID, systemID, type, name, lifeTime, lifeLeft, lifeLength, createdByID, createdByName, modifiedByID, modifiedByName, modifiedTime, maskID)
        VALUES (?, ?, ?, ?, NOW(), NOW() + INTERVAL 1 DAY, 86400, 990201, "Scout", 990201, "Scout", NOW() - INTERVAL 1 MINUTE, ?)');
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
    $own = sigRows($db, $mask);
    $plain = function ($rows) { return array_map(function ($r) { unset($r['modifiedTime']); return $r; }, $rows); };
    $sentLife = q($db, 'SELECT id, lifeLeft FROM signatures WHERE id IN (?, ?, ?)', [$pqr, $stu, $site]);

    $db->prepare('INSERT INTO fork_wanderer_maps (maskID, baseUrl, mapSlug, direction, token, tokenHint, intervalMin, enabled, live, updatedAt) VALUES (?, ?, ?, "both", ?, ?, 2, 1, 0, UTC_TIMESTAMP())')
        ->execute([$mask, 'https://wanderer.test', 'otherworld-chain', wanderer_seal($F['token']), '1234']);
    check('the link goes both ways', wanderer_direction(linkRow($db, $mask)), 'both');
    check('the import alone leaves it', wanderer_sync_mask($db, linkRow($db, $mask))['busy'] ?? false, true);
    check('the push alone leaves it', wanderer_push_mask($db, linkRow($db, $mask))['busy'] ?? false, true);

    // ---- first run: Tripwire's chain goes out, then Wanderer's map comes in ----
    $abcBefore = wsig($F, HOME, 'ABC-123');
    $r = both($db, $mask, 'requested');
    check('first run ok', [$r['ok'], $r['counts']['errors'], $r['push']['errors']], [true, 0, 0]);
    check('sent: the new system, connection and its 2 signatures, the site; linked: 2 systems, the connection, its 2 signatures (one gets its chain name)',
        [$r['push']['created'], $r['push']['adopted'], $r['push']['updated']], [5, 5, 1]);
    check('writes: one batch for systems and connections, the chain name the linked signature lacked, one per new signature', $writes,
        ['POST systems', 'PUT signatures/' . $abcBefore['id'], 'POST signatures', 'POST signatures', 'POST signatures']);
    check('what both had is linked, not written: the Wanderer signature as it was, but for the chain name it lacked',
        array_diff_key(wsig($F, HOME, 'ABC-123'), ['updated_at' => 1]), array_diff_key(array_merge($abcBefore, ['temporary_name' => 'A']), ['updated_at' => 1]));
    check('the new hole is on the map', [wconn($F, J2, NEWJ)['wormhole_type'] ?? null, visible($F, NEWJ)], ['H296', true]);
    check("Wanderer's own holes and signatures came in", [twSig($db, $mask, 'ghi789')['name'] ?? null, twSig($db, $mask, 'def456') !== null, twSig($db, $mask, 'low111') !== null],
        ['Unsecured Perimeter Information Center', true, true]);
    check("Tripwire's own rows untouched", $plain(array_values(array_filter(sigRows($db, $mask), function ($s) use ($own) { return in_array((int) $s['id'], array_map('intval', array_column($own, 'id')), true); }))), $plain($own));
    $db->prepare('UPDATE signatures SET lifeLeft = NOW() + INTERVAL 10 MINUTE WHERE id IN (?, ?, ?)')->execute([$pqr, $stu, $site]);
    $sentLife = q($db, 'SELECT id, lifeLeft FROM signatures WHERE id IN (?, ?, ?)', [$pqr, $stu, $site]);
    both($db, $mask);
    check('what Tripwire sent is not kept alive by Wanderer listing it (it expires in Tripwire, then leaves the map)', q($db, 'SELECT id, lifeLeft FROM signatures WHERE id IN (?, ?, ?)', [$pqr, $stu, $site]), $sentLife);
    $sent = (int) q($db, 'SELECT COUNT(*) n FROM fork_wanderer_objects WHERE linkID IN (SELECT linkID FROM fork_wanderer_maps WHERE maskID = ?) AND origin = "created"', [$mask])[0]['n'];
    check('imported: only what Tripwire lacked', $sent > 0 && $sent === $r['counts']['created'], true);
    $marks = wanderer_marks($db, $mask);
    $marked = array_map('intval', array_keys((array) ($marks['s'] ?? [])));
    check('W marks: what came in, never what was linked or sent', [in_array((int) twSig($db, $mask, 'ghi789')['id'], $marked, true), in_array((int) twSig($db, $mask, 'abc123')['id'], $marked, true),
        in_array($site, $marked, true)], [true, false, false]);

    // ---- nothing changed: no writes on either side, also not on the run after ----
    for ($i = 0; $i < 2; $i++) {
        $writes = [];
        $tw = sigRows($db, $mask);
        $r = both($db, $mask);
        check("run $i after: nothing written to Wanderer", $writes, []);
        check("run $i after: nothing written to Tripwire", [$r['counts']['created'], $r['counts']['updated'], $r['counts']['removed'], sigRows($db, $mask) === $tw], [0, 0, 0, true]);
    }

    // ---- a change in Wanderer comes in and doesn't go back ----
    setW($F, 'GHI-789', ['name' => 'Renamed in Wanderer']);
    setConn($F, HOME, J2, ['mass_status' => 1]);
    $writes = [];
    $r = both($db, $mask, 'event');
    check('Wanderer edits come in', [twSig($db, $mask, 'ghi789')['name'], q($db, 'SELECT mass FROM wormholes WHERE id = ?', [$h1])[0]['mass']], ['Renamed in Wanderer', 'destab']);
    check('and nothing goes out that run', $writes, []);
    $writes = [];
    $tw = sigRows($db, $mask);
    $r = both($db, $mask);
    check('nor on the next: no echo', [$writes, $r['counts']['updated'], $r['push']['updated']], [[], 0, 0]);

    // ---- a change in Tripwire goes out and doesn't come back ----
    $db->prepare('UPDATE wormholes SET mass = "critical" WHERE id = ?')->execute([$h2]);
    $writes = [];
    $r = both($db, $mask, 'change');
    check('Tripwire edits go out', [$writes, wconn($F, J2, NEWJ)['mass_status']], [['POST systems'], 2]);
    check('and nothing comes back', [$r['counts']['updated'], $r['counts']['created']], [0, 0]);
    $writes = [];
    $r = both($db, $mask);
    check('nor on the next run', [$writes, $r['counts']['updated'], $r['push']['updated']], [[], 0, 0]);

    // ---- both change the same thing: Tripwire wins, on both sides ----
    $db->prepare('UPDATE wormholes SET mass = "critical" WHERE id = ?')->execute([$h1]);
    setConn($F, HOME, J2, ['mass_status' => 0]);
    $r = both($db, $mask, 'change');
    check('a tie: Tripwire wins', [wconn($F, HOME, J2)['mass_status'], q($db, 'SELECT mass FROM wormholes WHERE id = ?', [$h1])[0]['mass']], [2, 'critical']);
    $db->prepare('UPDATE signatures SET name = ? WHERE id = ?')->execute(['Named in Tripwire', twSig($db, $mask, 'ghi789')['id']]);
    setW($F, 'GHI-789', ['name' => 'Named in Wanderer']);
    both($db, $mask, 'change');
    check('also for what came from Wanderer', [wsig($F, HOME, 'GHI-789')['name'], twSig($db, $mask, 'ghi789')['name']], ['Named in Tripwire', 'Named in Tripwire']);
    $writes = [];
    $r = both($db, $mask);
    check('and then quiet', [$writes, $r['counts']['updated'], $r['push']['updated']], [[], 0, 0]);

    // ---- Tripwire's clean-up removes something from Wanderer (Wanderer was down, nothing kept it alive): not removed from
    // the map, and back in Tripwire ----
    $db->prepare('UPDATE fork_wanderer_objects SET expiresAt = ? WHERE linkID IN (SELECT linkID FROM fork_wanderer_maps WHERE maskID = ?) AND kind = "whsig"')->execute([time() - 60, $mask]);
    $db->prepare('DELETE FROM wormholes WHERE maskID = ? AND initialID = ?')->execute([$mask, twSig($db, $mask, 'mno345')['id']]);
    $db->prepare('DELETE FROM signatures WHERE maskID = ? AND signatureID = ?')->execute([$mask, 'mno345']);
    $writes = [];
    both($db, $mask);
    check("cleaned up in Tripwire: left on the map, back in Tripwire", [$writes, wsig($F, HOME, 'MNO-345') !== null, twSig($db, $mask, 'mno345') !== null], [[], true, true]);
    $writes = [];
    both($db, $mask);
    check('and then quiet', $writes, []);
    // the same for a hole both had (its two signatures are mapped by the import with the connection)
    $db->prepare('UPDATE fork_wanderer_objects SET expiresAt = ? WHERE linkID IN (SELECT linkID FROM fork_wanderer_maps WHERE maskID = ?) AND kind = "hole" AND wandererKey = ?')->execute([time() - 60, $mask, 'c0000000-0000-4000-8000-000000000001']);
    $db->prepare('DELETE FROM wormholes WHERE id = ?')->execute([$h1]);
    $db->prepare('DELETE FROM signatures WHERE maskID = ? AND signatureID IN ("abc123", "xyz789")')->execute([$mask]);
    $writes = [];
    both($db, $mask);
    check('a hole both had, cleaned up in Tripwire: its signatures and connection stay on the map', [$writes, wsig($F, HOME, 'ABC-123') !== null, wsig($F, J2, 'XYZ-789') !== null, wconn($F, HOME, J2) !== null],
        [[], true, true, true]);
    check('and it is back in Tripwire with its signature IDs', [twSig($db, $mask, 'abc123') !== null, twSig($db, $mask, 'xyz789') !== null], [true, true]);
    $h1 = (int) q($db, 'SELECT w.id FROM wormholes w JOIN signatures s ON s.id IN (w.initialID, w.secondaryID) WHERE w.maskID = ? AND s.signatureID = "abc123"', [$mask])[0]['id'];

    // ---- a hole scanned in Tripwire whose far side isn't known yet: Tripwire learns it from Wanderer ----
    $ins->execute(['qrs555', HOME, 'wormhole', null, $mask]); $qa = (int) $db->lastInsertId();
    $ins->execute([null, null, 'wormhole', null, $mask]); $qb = (int) $db->lastInsertId();
    $db->prepare('INSERT INTO wormholes (initialID, secondaryID, type, parent, life, mass, maskID) VALUES (?, ?, "D383", "initial", "stable", "stable", ?)')->execute([$qa, $qb, $mask]);
    both($db, $mask, 'change');
    both($db, $mask);
    check('sent', wsig($F, HOME, 'QRS-555') !== null, true);
    setW($F, 'QRS-555', ['linked_system_id' => 30002510]);
    $F['connections'][] = ['id' => 'c0000000-0000-4000-8000-0000000000aa', 'solar_system_source' => HOME, 'solar_system_target' => 30002510, 'type' => 0, 'time_status' => 0, 'mass_status' => 0,
        'ship_size_type' => 2, 'wormhole_type' => 'D383', 'inserted_at' => gmdate('Y-m-d\TH:i:s') . '.000000Z', 'updated_at' => gmdate('Y-m-d\TH:i:s') . '.000000Z'];
    both($db, $mask, 'event');
    both($db, $mask);
    check('a Wanderer user jumped it: the far side comes in', (int) q($db, 'SELECT systemID FROM signatures WHERE id = ?', [$qb])[0]['systemID'], 30002510);
    $writes = [];
    both($db, $mask);
    check('and then quiet', array_values(array_filter($writes, function ($x) { return strpos($x, 'DELETE') === 0; })), []);

    // ---- a hole Tripwire sent with over a day to live: Wanderer is told 48 h, not its "normal" (24 h, then EOL early,
    // which would come back to Tripwire); Wanderer counting it down meanwhile changes nothing in Tripwire ----
    $hh = q($db, 'SELECT initialID, secondaryID FROM wormholes WHERE id = ?', [$h2])[0];
    $db->prepare('UPDATE signatures SET lifeLength = 172800, lifeLeft = NOW() + INTERVAL 28 HOUR WHERE id IN (?, ?)')->execute([$hh['initialID'], $hh['secondaryID']]);
    both($db, $mask, 'change');
    check('a hole with 28 h left: sent as 48 h', wconn($F, J2, NEWJ)['time_status'], 6);
    setConn($F, J2, NEWJ, ['time_status' => 5]);
    $r = both($db, $mask, 'event');
    check("Wanderer's own count-down changes nothing in Tripwire", [q($db, 'SELECT life FROM wormholes WHERE id = ?', [$h2])[0]['life'], $r['counts']['updated']], ['stable', 0]);

    // ---- a hole both had lives as long as Wanderer says: keep-alive raising Tripwire's life left never resets Wanderer's
    // count (else neither side ever let it go EOL), and Wanderer's EOL comes in ----
    $hh = q($db, 'SELECT initialID, secondaryID FROM wormholes WHERE id = ?', [$h1])[0];
    $band = wconn($F, HOME, J2)['time_status'] ?? 0;
    $bandWrites = [];
    foreach ([16000, 15000, null, null] as $left) {
        if ($left !== null) $db->prepare('UPDATE signatures SET lifeLength = 57600, lifeLeft = NOW() + INTERVAL ? SECOND WHERE id IN (?, ?)')->execute([$left, $hh['initialID'], $hh['secondaryID']]);
        $writes = [];
        both($db, $mask, 'change');
        $bandWrites = array_merge($bandWrites, $writes);
    }
    check("a hole both had: Tripwire's life left crossing bands writes nothing, Wanderer's band stays", [$bandWrites, wconn($F, HOME, J2)['time_status'] ?? 0], [[], $band]);
    check('(kept alive meanwhile)', strtotime(q($db, 'SELECT lifeLeft FROM signatures WHERE id = ?', [$hh['initialID']])[0]['lifeLeft']) > time() + 16000, true);
    setConn($F, HOME, J2, ['time_status' => 2]);
    both($db, $mask, 'event');
    $writes = [];
    both($db, $mask);
    check("Wanderer's EOL comes in, and nothing is sent back", [q($db, 'SELECT life FROM wormholes WHERE id = ?', [$h1])[0]['life'], wconn($F, HOME, J2)['time_status'], $writes], ['critical', 2, []]);

    // ---- a lone wormhole signature (EOL in Wanderer, which keeps that in its custom_info): a pilot corrects the far
    // side's class in Tripwire; the class goes out, Wanderer's EOL stays on both sides ----
    $mno = twSig($db, $mask, 'mno345');
    $mnoHole = q($db, 'SELECT id, life, IF(initialID = ?, secondaryID, initialID) far FROM wormholes WHERE maskID = ? AND ? IN (initialID, secondaryID)', [$mno['id'], $mask, $mno['id']])[0];
    $db->prepare('UPDATE signatures SET systemID = 1 WHERE id = ?')->execute([$mnoHole['far']]);   // low-sec
    $writes = [];
    both($db, $mask, 'change');
    $info = json_decode(wsig($F, HOME, 'MNO-345')['custom_info'], true);
    check("a lone wormhole signature's far class corrected in Tripwire: sent, Wanderer's EOL kept",
        [$writes, $info['k162Type'] ?? null, $info['time_status'] ?? null, q($db, 'SELECT life FROM wormholes WHERE id = ?', [$mnoHole['id']])[0]['life']],
        [['PUT signatures/' . wsig($F, HOME, 'MNO-345')['id']], 'ls', 1, $mnoHole['life']]);
    $writes = [];
    both($db, $mask);
    check('and then quiet', $writes, []);

    // ---- a pilot edits a linked signature's ID: the old one leaves the map, no copy in Tripwire ----
    $db->prepare('UPDATE signatures SET signatureID = "def450" WHERE maskID = ? AND signatureID = "def456"')->execute([$mask]);
    for ($i = 0; $i < 3; $i++) both($db, $mask, 'change');
    check('a signature ID edited in Tripwire: renamed on the map, one row in Tripwire', [wsig($F, HOME, 'DEF-456'), wsig($F, HOME, 'DEF-450') !== null,
        (int) q($db, 'SELECT COUNT(*) n FROM signatures WHERE maskID = ? AND signatureID IN ("def450", "def456")', [$mask])[0]['n']], [null, true, 1]);
    // ---- a pilot moves a hole's far side to another system: the old connection leaves the map, no copy in Tripwire ----
    $holes = (int) q($db, 'SELECT COUNT(*) n FROM wormholes WHERE maskID = ?', [$mask])[0]['n'];
    $low = twSig($db, $mask, 'low111');
    $far = q($db, 'SELECT IF(initialID = ?, secondaryID, initialID) far FROM wormholes WHERE maskID = ? AND ? IN (initialID, secondaryID)', [$low['id'], $mask, $low['id']])[0]['far'];
    $db->prepare('UPDATE signatures SET systemID = 31000007 WHERE id = ?')->execute([$far]);
    for ($i = 0; $i < 3; $i++) both($db, $mask, 'change');
    check('a far side moved in Tripwire: the connection moves on the map, no new hole in Tripwire', [wconn($F, J2, 30002537), wconn($F, J2, 31000007) !== null,
        (int) q($db, 'SELECT COUNT(*) n FROM wormholes WHERE maskID = ?', [$mask])[0]['n']], [null, true, $holes]);

    // ---- Wanderer answers writes with a server error: Wanderer's changes still come in ----
    $failWrites = 500;
    $db->prepare('UPDATE wormholes SET mass = "destab" WHERE id = ?')->execute([$h1]);   // a pilot's edit that can't go out
    setConn($F, HOME, J2, ['mass_status' => 0]);                                         // and Wanderer's own, older value
    $sig('nnn111', HOME, 'data', 'Local Angel Shipyard');
    setW($F, 'LOW-111', ['name' => 'Unstable Wormhole']);
    setConn($F, J2, 31000007, ['mass_status' => 2]);   // (the hole a pilot moved above)
    $r = both($db, $mask, 'change');
    check('a write refused with 500: the import still runs', [$r['ok'], strpos(linkRow($db, $mask)['lastError'], 'Sending to Wanderer: Writing to Wanderer failed') === 0], [true, true]);
    $lowHole = q($db, 'SELECT w.mass FROM wormholes w WHERE w.maskID = ? AND ? IN (w.initialID, w.secondaryID)', [$mask, twSig($db, $mask, 'low111')['id']])[0];
    check("and Wanderer's changes came in", $lowHole['mass'], 'critical');
    check("but not over the pilot's edit that couldn't go out (Tripwire wins)", q($db, 'SELECT mass FROM wormholes WHERE id = ?', [$h1])[0]['mass'], 'destab');
    foreach ([429, 403] as $status) {
        $failWrites = $status;
        setW($F, 'LOW-111', ['name' => 'Seen with ' . $status]);
        $r = both($db, $mask, 'change');
        check("a write refused with $status: the import still runs, Tripwire's edit stays",
            [$r['ok'], strpos(linkRow($db, $mask)['lastError'], 'Sending to Wanderer:') === 0, q($db, 'SELECT mass FROM wormholes WHERE id = ?', [$h1])[0]['mass']], [true, true, 'destab']);
    }
    // (#207) the refused writes are send problems in the link's history, and the runs count for the Discord alert
    $rows = wanderer_history_rows($db, (int) linkRow($db, $mask)['linkID']);
    $hist = wanderer_history_list($db, (int) linkRow($db, $mask)['linkID']);
    check('refused writes: send problems in the history, an outage of 3 runs', [$hist[0]['kind'], $hist[0]['dir'], strpos($hist[0]['error'], 'Sending to Wanderer: ') === 0, wanderer_history_streak($rows, 'run')[1]],
        ['problem', 'send', true, 3]);
    // a hole's type changed in Tripwire, its signature's write refused (the connection's went out), the type changed in
    // Wanderer too: Tripwire's stays (a hole's type comes from its signatures)
    $failWrites = 500; $failOnly = 'signatures';
    $db->prepare('UPDATE wormholes SET type = "C247" WHERE id = ?')->execute([$h1]);
    setW($F, 'ABC-123', ['type' => 'B274']);
    both($db, $mask, 'change');
    check("a hole's signature write refused: Tripwire's type stays", q($db, 'SELECT type FROM wormholes WHERE id = ?', [$h1])[0]['type'], 'C247');
    $failOnly = null;
    $failWrites = false;
    both($db, $mask, 'change');
    check("and it goes out once Wanderer takes it", [q($db, 'SELECT type FROM wormholes WHERE id = ?', [$h1])[0]['type'], wsig($F, HOME, 'ABC-123')['type'] ?? null], ['C247', 'C247']);
    check('and the writes go out once Wanderer takes them', [wsig($F, HOME, 'NNN-111') !== null, wconn($F, HOME, J2)['mass_status'], q($db, 'SELECT mass FROM wormholes WHERE id = ?', [$h1])[0]['mass']], [true, 1, 'destab']);

    // ---- removals both ways ----
    // removed in Wanderer: gone from Tripwire, not sent back
    setW($F, 'JKL-012', ['deleted' => true]);
    $writes = [];
    for ($i = 0; $i < 2; $i++) both($db, $mask);
    check('removed in Wanderer: removed in Tripwire, not sent back', [twSig($db, $mask, 'jkl012'), $writes, wsig($F, HOME, 'JKL-012')], [null, [], null]);
    // just sent by Tripwire, removed in Wanderer before the next run: not written again
    $sig('qqq333', HOME, 'data', 'Sent then removed');
    both($db, $mask, 'change');
    check('(sent)', wsig($F, HOME, 'QQQ-333') !== null, true);
    setW($F, 'QQQ-333', ['deleted' => true]);
    $writes = [];
    for ($i = 0; $i < 3; $i++) both($db, $mask);
    check('sent, then removed in Wanderer at once: removed in Tripwire, not sent again', [twSig($db, $mask, 'qqq333'), $writes, wsig($F, HOME, 'QQQ-333')], [null, [], null]);
    // added in Wanderer with a name Tripwire clips (extra spaces): comes in clipped, not written back to Wanderer
    $zzz = $F['signatures'][4];
    $zzz = array_merge($zzz, ['id' => '51000000-0000-4000-8000-000000000099', 'eve_id' => 'ZZZ-999', 'name' => 'Added  in   Wanderer', 'deleted' => false]);
    $F['signatures'][] = $zzz;
    both($db, $mask, 'event');
    $writes = [];
    both($db, $mask, 'change');
    check('added in Wanderer with extra spaces: in Tripwire clipped, Wanderer left as it is', [twSig($db, $mask, 'zzz999')['name'] ?? null, $writes, wsig($F, HOME, 'ZZZ-999')['name']],
        ['Added in Wanderer', [], 'Added  in   Wanderer']);
    setW($F, 'ZZZ-999', ['name' => 'Renamed  in   Wanderer']);   // (linked both ways now)
    both($db, $mask, 'event');
    $writes = [];
    both($db, $mask, 'change');
    check('renamed in Wanderer with extra spaces: in Tripwire clipped, not written back', [twSig($db, $mask, 'zzz999')['name'] ?? null, $writes, wsig($F, HOME, 'ZZZ-999')['name']],
        ['Renamed in Wanderer', [], 'Renamed  in   Wanderer']);
    // added in Wanderer, then removed there before the next run: removed in Tripwire, not sent back (the push, which
    // runs first, never saw it on the map)
    $F['signatures'][] = array_merge($zzz, ['id' => '51000000-0000-4000-8000-000000000098', 'eve_id' => 'YYY-998', 'name' => 'Gone again']);
    both($db, $mask, 'event');
    check('(came in)', twSig($db, $mask, 'yyy998') !== null, true);
    setW($F, 'YYY-998', ['deleted' => true]);
    $writes = [];
    for ($i = 0; $i < 3; $i++) both($db, $mask);
    check('came in, then removed in Wanderer at once: removed in Tripwire, not sent back', [twSig($db, $mask, 'yyy998'), $writes, wsig($F, HOME, 'YYY-998')], [null, [], null]);
    // removed in Tripwire: gone from Wanderer, not brought back (also what came from Wanderer: a site, a hole Tripwire sent)
    pilotDeletes($db, $mask, 'ghi789', HOME);
    $db->prepare('DELETE FROM wormholes WHERE id = ?')->execute([$h2]);
    $db->prepare('DELETE FROM signatures WHERE id IN (?, ?)')->execute([$pqr, $stu]);
    $r = both($db, $mask, 'change');
    check('removed in Tripwire: removed from Wanderer (the system left on the map)', [wsig($F, HOME, 'GHI-789'), wconn($F, J2, NEWJ), visible($F, NEWJ)], [null, null, true]);
    for ($i = 0; $i < 2; $i++) $r = both($db, $mask);
    check('and not brought back', [twSig($db, $mask, 'ghi789'), twSig($db, $mask, 'pqr111'), $r['counts']['created']], [null, null, 0]);
    // a hole from Wanderer a pilot deleted in Tripwire (recorded as the wormhole's delete): removed from the map
    pilotDeletesHole($db, $mask, (int) q($db, 'SELECT w.id FROM wormholes w JOIN signatures s ON s.id = w.initialID OR s.id = w.secondaryID WHERE w.maskID = ? AND s.signatureID = "mno345"', [$mask])[0]['id']);
    both($db, $mask, 'change');
    check('a pilot deleted a hole from Wanderer: removed from the map', wsig($F, HOME, 'MNO-345'), null);
    check('no problem shown', linkRow($db, $mask)['lastError'], '');

    // ---- the status keeps both halves ----
    $counts = json_decode(linkRow($db, $mask)['lastCounts'], true);
    check('the status has the push counts', [isset($counts['push']['holes']), array_key_exists('lastChange', $counts['push'])], [true, true]);

    // ---- Wanderer refuses: the run fails before anything is written to Tripwire ----
    $apiStatus = 401;
    $r = both($db, $mask);
    $link = linkRow($db, $mask);
    check('refused: failed, backing off', [$r['ok'], (int) $link['failures'], strpos($link['lastError'], 'Sending to Wanderer: ') === 0], [false, 1, true]);
    $apiStatus = 200;
    check('back: ok again', [both($db, $mask)['ok'], (int) linkRow($db, $mask)['failures']], [true, 0]);

    $db->prepare('UPDATE fork_wanderer_maps SET direction = "pull" WHERE maskID = ?')->execute([$mask]);
    check('switched to import: no both-ways run', wanderer_both_mask($db, linkRow($db, $mask))['busy'] ?? false, true);

    // ---- an import link switched to both ways keeps what it imported (Mask Admin keeps the import's mappings) ----
    $db->prepare('DELETE FROM fork_wanderer_objects WHERE linkID IN (SELECT linkID FROM fork_wanderer_maps WHERE maskID = ?)')->execute([$mask]);
    $db->prepare('DELETE FROM fork_wanderer_pushed WHERE linkID IN (SELECT linkID FROM fork_wanderer_maps WHERE maskID = ?)')->execute([$mask]);
    $db->prepare('UPDATE fork_wanderer_maps SET firstImportAt = NULL, lastCounts = NULL, plannedAt = NULL WHERE maskID = ?')->execute([$mask]);
    check('import ok', wanderer_sync_mask($db, linkRow($db, $mask))['ok'], true);
    $imported = q($db, 'SELECT kind, wandererKey, origin FROM fork_wanderer_objects WHERE linkID IN (SELECT linkID FROM fork_wanderer_maps WHERE maskID = ?) ORDER BY kind, wandererKey', [$mask]);
    $db->prepare('UPDATE fork_wanderer_maps SET direction = "both", firstImportAt = NULL, lastCounts = NULL, plannedAt = NULL WHERE maskID = ?')->execute([$mask]);
    $writes = [];
    check('then both ways: ok', both($db, $mask)['ok'], true);
    check("what was imported stays the sync's (W marked)", q($db, 'SELECT kind, wandererKey, origin FROM fork_wanderer_objects WHERE linkID IN (SELECT linkID FROM fork_wanderer_maps WHERE maskID = ?) ORDER BY kind, wandererKey', [$mask]), $imported);
    $def = twSig($db, $mask, 'low111');
    $db->prepare('UPDATE signatures SET lifeLeft = NOW() + INTERVAL 10 MINUTE WHERE id = ?')->execute([$def['id']]);
    both($db, $mask);
    check('and kept alive while Wanderer lists it', strtotime(twSig($db, $mask, 'low111')['lifeLeft']) > time() + 3600, true);
    check('nothing of it sent back', array_values(array_filter($writes, function ($x) { return strpos($x, 'DELETE') === 0 || strpos($x, 'PUT') === 0; })), []);

    // ---- switched to import and back while the import holds a Wanderer user's removal (missing once): not written back ----
    $db->prepare('UPDATE fork_wanderer_maps SET direction = "pull" WHERE maskID = ?')->execute([$mask]);
    $db->prepare('DELETE FROM fork_wanderer_pushed WHERE linkID IN (SELECT linkID FROM fork_wanderer_maps WHERE maskID = ?)')->execute([$mask]);   // (as Mask Admin's switch does)
    setW($F, 'ZZZ-999', ['deleted' => true]);
    wanderer_sync_mask($db, linkRow($db, $mask));
    check('(the import holds it: missing once)', [twSig($db, $mask, 'zzz999') !== null, (int) q($db, 'SELECT missing FROM fork_wanderer_objects WHERE linkID IN (SELECT linkID FROM fork_wanderer_maps WHERE maskID = ?) AND kind = "sig" AND wandererKey = ?', [$mask, $zzz['id']])[0]['missing']], [true, 1]);
    $db->prepare('UPDATE fork_wanderer_maps SET direction = "both" WHERE maskID = ?')->execute([$mask]);
    $writes = [];
    for ($i = 0; $i < 3; $i++) both($db, $mask);
    check('switched to both ways: the removal stands (not written back, gone from Tripwire)', [$writes, wsig($F, HOME, 'ZZZ-999'), twSig($db, $mask, 'zzz999')], [[], null, null]);

    // ---- on an import link a pilot scans a hole's far side Wanderer has no signature for, then it goes both ways: sent ----
    $db->prepare('UPDATE fork_wanderer_maps SET direction = "pull" WHERE maskID = ?')->execute([$mask]);
    $db->prepare('DELETE FROM fork_wanderer_pushed WHERE linkID IN (SELECT linkID FROM fork_wanderer_maps WHERE maskID = ?)')->execute([$mask]);
    $lowID = (int) twSig($db, $mask, 'low111')['id'];
    $far = (int) q($db, 'SELECT IF(initialID = ?, secondaryID, initialID) far FROM wormholes WHERE maskID = ? AND ? IN (initialID, secondaryID)', [$lowID, $mask, $lowID])[0]['far'];
    $farSys = (int) q($db, 'SELECT systemID FROM signatures WHERE id = ?', [$far])[0]['systemID'];
    check('(the far side has no signature on the map)', wsig($F, $farSys, 'QQQ-111'), null);
    wanderer_sync_mask($db, linkRow($db, $mask));
    $db->prepare('UPDATE signatures SET signatureID = "qqq111" WHERE id = ?')->execute([$far]);
    $db->prepare('UPDATE fork_wanderer_maps SET direction = "both" WHERE maskID = ?')->execute([$mask]);
    for ($i = 0; $i < 2; $i++) both($db, $mask, 'change');
    check("scanned in Tripwire on an import link, then both ways: sent", wsig($F, $farSys, 'QQQ-111') !== null, true);

    // ---- on an import link a pilot edits a site's signature ID and moves a hole's far side, then it goes both ways: the
    // new forms go out, the old ones leave the map, no copies in Tripwire ----
    $db->prepare('UPDATE fork_wanderer_maps SET direction = "pull" WHERE maskID = ?')->execute([$mask]);
    $db->prepare('DELETE FROM fork_wanderer_pushed WHERE linkID IN (SELECT linkID FROM fork_wanderer_maps WHERE maskID = ?)')->execute([$mask]);
    $F['signatures'][] = array_merge($zzz, ['id' => '51000000-0000-4000-8000-000000000097', 'eve_id' => 'SIT-100', 'name' => 'A site']);
    wanderer_sync_mask($db, linkRow($db, $mask));
    wanderer_sync_mask($db, linkRow($db, $mask));
    check('(both have the site and the hole)', [twSig($db, $mask, 'sit100') !== null, wsig($F, HOME, 'SIT-100') !== null, wconn($F, HOME, J2) !== null, twSig($db, $mask, 'xyz789') !== null],
        [true, true, true, true]);
    $countOf = function () use ($db, $mask) { return [(int) q($db, 'SELECT COUNT(*) n FROM signatures WHERE maskID = ?', [$mask])[0]['n'], (int) q($db, 'SELECT COUNT(*) n FROM wormholes WHERE maskID = ?', [$mask])[0]['n']]; };
    $before = $countOf();
    $db->prepare('UPDATE signatures SET signatureID = "sit101" WHERE maskID = ? AND signatureID = "sit100"')->execute([$mask]);
    $db->prepare('UPDATE signatures SET systemID = ? WHERE maskID = ? AND signatureID = "xyz789"')->execute([NEWJ, $mask]);
    $db->prepare('UPDATE fork_wanderer_maps SET direction = "both" WHERE maskID = ?')->execute([$mask]);
    for ($i = 0; $i < 3; $i++) both($db, $mask, 'change');
    check('edited on an import link, then both ways: the new forms on the map, the old ones gone',
        [wsig($F, HOME, 'SIT-101') !== null, wsig($F, HOME, 'SIT-100'), wconn($F, HOME, NEWJ) !== null, wconn($F, HOME, J2), wsig($F, NEWJ, 'XYZ-789') !== null, wsig($F, J2, 'XYZ-789')],
        [true, null, true, null, true, null]);
    check('and no copies in Tripwire', $countOf(), $before);
    check("the hole's near side stays on the map", wsig($F, HOME, 'ABC-123') !== null, true);

    // ---- on an import link Wanderer users rename a site, add a hole's far side and remove a hole's side, and it goes
    // both ways before the import has seen it: all three come in, none is undone on the map ----
    $db->prepare('UPDATE fork_wanderer_maps SET direction = "pull" WHERE maskID = ?')->execute([$mask]);
    $db->prepare('DELETE FROM fork_wanderer_pushed WHERE linkID IN (SELECT linkID FROM fork_wanderer_maps WHERE maskID = ?)')->execute([$mask]);
    $F['signatures'][] = array_merge($zzz, ['id' => '51000000-0000-4000-8000-000000000096', 'eve_id' => 'REN-100', 'name' => 'To be renamed']);
    wanderer_sync_mask($db, linkRow($db, $mask));
    $low = twSig($db, $mask, 'low111');
    $lowFar = (int) q($db, 'SELECT IF(initialID = ?, secondaryID, initialID) far FROM wormholes WHERE maskID = ? AND ? IN (initialID, secondaryID)', [$low['id'], $mask, $low['id']])[0]['far'];
    $lowFarSys = (int) q($db, 'SELECT systemID FROM signatures WHERE id = ?', [$lowFar])[0]['systemID'];
    check('(the site is in Tripwire, the hole has a side with no ID there)', [twSig($db, $mask, 'ren100') !== null, wsig($F, $lowFarSys, 'QQQ-111') !== null], [true, true]);
    setW($F, 'REN-100', ['eve_id' => 'REN-101']);                       // renamed in Wanderer
    setW($F, 'QQQ-111', ['deleted' => true]);                           // a hole's side removed in Wanderer (the connection stays)
    $db->prepare('UPDATE fork_wanderer_maps SET direction = "both" WHERE maskID = ?')->execute([$mask]);
    $writes = [];
    for ($i = 0; $i < 3; $i++) both($db, $mask, 'event');
    check('Wanderer changes made just before the switch: nothing written back',
        [$writes, wsig($F, HOME, 'REN-101') !== null, wsig($F, HOME, 'REN-100'), wsig($F, $lowFarSys, 'QQQ-111')], [[], true, null, null]);
    check('and the rename came in', [twSig($db, $mask, 'ren101') !== null, twSig($db, $mask, 'ren100')], [true, null]);

    // ---- on an import link a pilot edits one signature's ID and deletes another; the first answer after the switch has
    // no systems: the switch waits for a real answer, then the edit and the delete go out ----
    $db->prepare('UPDATE fork_wanderer_maps SET direction = "pull" WHERE maskID = ?')->execute([$mask]);
    $db->prepare('DELETE FROM fork_wanderer_pushed WHERE linkID IN (SELECT linkID FROM fork_wanderer_maps WHERE maskID = ?)')->execute([$mask]);
    wanderer_sync_mask($db, linkRow($db, $mask));
    $db->prepare('UPDATE signatures SET signatureID = "sit102" WHERE maskID = ? AND signatureID = "sit101"')->execute([$mask]);
    pilotDeletes($db, $mask, 'ren101', HOME);
    wanderer_sync_mask($db, linkRow($db, $mask));
    $db->prepare('UPDATE fork_wanderer_maps SET direction = "both" WHERE maskID = ?')->execute([$mask]);
    $noSystems = true;
    $writes = [];
    both($db, $mask, 'event');
    check('the first answer after the switch has no systems: nothing written, the switch not done yet',
        [$writes, (int) q($db, 'SELECT COUNT(*) n FROM fork_wanderer_pushed WHERE linkID IN (SELECT linkID FROM fork_wanderer_maps WHERE maskID = ?)', [$mask])[0]['n']], [[], 0]);
    $noSystems = false;
    for ($i = 0; $i < 3; $i++) both($db, $mask, 'event');
    check("then a pilot's edit and delete made while import-only go out, no copies",
        [wsig($F, HOME, 'SIT-102') !== null, wsig($F, HOME, 'SIT-101'), wsig($F, HOME, 'REN-101'), (int) q($db, 'SELECT COUNT(*) n FROM signatures WHERE maskID = ? AND signatureID IN ("sit101", "sit102")', [$mask])[0]['n'], twSig($db, $mask, 'ren101')],
        [true, null, null, 1, null]);

    // ---- both ways: a Wanderer user removes a hole's connection but leaves its signature: the import drops the hole,
    // the push leaves the signature on the map (no pilot deleted anything) ----
    $lowNow = wsig($F, J2, 'LOW-111');
    check('(the signature leads to a system with no other link)', $lowNow !== null && (int) $lowNow['linked_system_id'] > 0, true);
    $F['connections'] = array_values(array_filter($F['connections'], function ($c) use ($lowNow) {
        $p = [(int) $c['solar_system_source'], (int) $c['solar_system_target']];
        return !(in_array(J2, $p, true) && in_array((int) $lowNow['linked_system_id'], $p, true));
    }));
    $writes = [];
    for ($i = 0; $i < 4; $i++) both($db, $mask);
    check("a connection removed in Wanderer: its signature isn't removed from the map",
        [wsig($F, J2, 'LOW-111') !== null, array_values(array_filter($writes, function ($x) { return strpos($x, 'DELETE signatures') === 0; }))], [true, []]);

    // ---- a wormhole signature in Wanderer leading to a system not on the map comes in as a lone one; a pilot deletes it
    // in Tripwire: removed from the map (not taken for a hole whose connection Wanderer removed) ----
    $F['signatures'][] = array_merge($F['signatures'][0], ['id' => '51000000-0000-4000-8000-000000000095', 'eve_id' => 'OFF-111', 'linked_system_id' => 30000142,
        'type' => null, 'custom_info' => null, 'deleted' => false]);
    for ($i = 0; $i < 2; $i++) both($db, $mask, 'event');
    $off = twSig($db, $mask, 'off111');
    check('(it came in)', $off !== null, true);
    $offHole = (int) q($db, 'SELECT id FROM wormholes WHERE maskID = ? AND ? IN (initialID, secondaryID)', [$mask, $off['id']])[0]['id'];
    pilotDeletesHole($db, $mask, $offHole);
    for ($i = 0; $i < 3; $i++) both($db, $mask, 'change');
    check("a pilot's delete of a lone wormhole signature leading off the map: removed from Wanderer", [wsig($F, HOME, 'OFF-111'), twSig($db, $mask, 'off111')], [null, null]);

    // ---- unlinked signatures (Wanderer pilots seldom link a signature to its connection), both ways: no duplicate hole
    // in Tripwire, nothing written back to Wanderer for them, and the duplicate an earlier import made goes ----
    $mask3 = '999990049.0';
    cleanup($db, $mask3);
    $F0 = $F;
    $now = gmdate('Y-m-d\TH:i:s') . '.000000Z';
    $F['systems'] = array_map(function ($id) use ($F0) { foreach ($F0['systems'] as $s) if ($s['solar_system_id'] === $id) return ['visible' => true] + $s; },
        [HOME, J2, 31000007]);
    $F['connections'] = [];
    foreach (['c0000000-0000-4000-8000-0000000000b1' => [HOME, J2], 'c0000000-0000-4000-8000-0000000000b2' => [HOME, 31000007]] as $cid => [$a, $b]) {
        $F['connections'][] = ['id' => $cid, 'solar_system_source' => $a, 'solar_system_target' => $b, 'type' => 0, 'time_status' => 0, 'mass_status' => 0,
            'ship_size_type' => 2, 'wormhole_type' => null, 'inserted_at' => $now, 'updated_at' => $now];
    }
    $F['signatures'] = [];
    foreach (['51000000-0000-4000-8000-0000000000b1' => [HOME, 'ABC-123'], '51000000-0000-4000-8000-0000000000b2' => [HOME, 'JJJ-000'],
        '51000000-0000-4000-8000-0000000000b3' => [J2, 'DEF-456']] as $sid => [$sys, $eve]) {
        $F['signatures'][] = ['id' => $sid, 'solar_system_id' => $sys, 'eve_id' => $eve, 'kind' => 'Cosmic Signature', 'group' => 'Wormhole', 'type' => null,
            'name' => null, 'description' => null, 'custom_info' => null, 'linked_system_id' => null, 'deleted' => false, 'inserted_at' => $now, 'updated_at' => $now];
    }
    $ins3 = function ($sid, $sys) use ($db, $mask3) {
        $db->prepare('INSERT INTO signatures (signatureID, systemID, type, name, lifeTime, lifeLeft, lifeLength, createdByID, createdByName, modifiedByID, modifiedByName, modifiedTime, maskID)
            VALUES (?, ?, "wormhole", NULL, NOW(), NOW() + INTERVAL 1 DAY, 86400, 990201, "Scout", 990201, "Scout", NOW() - INTERVAL 1 MINUTE, ?)')->execute([$sid, $sys, $mask3]);
        return (int) $db->lastInsertId();
    };
    $hole3 = function ($a, $b) use ($db, $mask3) {
        $db->prepare('INSERT INTO wormholes (initialID, secondaryID, type, parent, life, mass, maskID) VALUES (?, ?, NULL, NULL, "stable", "stable", ?)')->execute([$a, $b, $mask3]);
        return (int) $db->lastInsertId();
    };
    // the pilots' hole HOME - J2, and the duplicate an earlier import created for ABC-123 (a hole from HOME to "unknown")
    $pilot3 = $hole3($ins3('abc123', HOME), $ins3('def456', J2));
    $dA = $ins3('abc123', HOME);
    $dB = $ins3(null, WANDERER_UNKNOWN_GENERIC);
    $dup3 = $hole3($dA, $dB);
    $db->prepare('INSERT INTO fork_wanderer_maps (maskID, baseUrl, mapSlug, direction, token, tokenHint, intervalMin, enabled, live, firstImportAt, updatedAt) VALUES (?, ?, ?, "both", ?, ?, 2, 1, 0, UTC_TIMESTAMP(), UTC_TIMESTAMP())')
        ->execute([$mask3, 'https://wanderer.test', 'otherworld-chain', wanderer_seal($F['token']), '1234']);
    wanderer_save_mapping($db, (int) linkRow($db, $mask3)['linkID'], 'whsig', '51000000-0000-4000-8000-0000000000b1', [$dup3, $dA, $dB], 'created', false,
        ['sig' => 'abc123', 'type' => null, 'parent' => null, 'dest' => WANDERER_UNKNOWN_GENERIC, 'life' => 'stable', 'eol' => null, 'lifeLength' => WANDERER_HOLE_LIFE, 'mass' => 'stable', 'timeStatus' => 5]);
    $holes3 = function () use ($db, $mask3) {
        return array_map(function ($r) { return [(int) $r['a'], $r['sa'], (int) $r['b'], $r['sb']]; }, q($db, 'SELECT a.systemID a, a.signatureID sa, b.systemID b, b.signatureID sb FROM wormholes w
            JOIN signatures a ON a.id = w.initialID JOIN signatures b ON b.id = w.secondaryID WHERE w.maskID = ? ORDER BY w.id', [$mask3]));
    };
    $wsigs = function () use (&$F) { return array_values(array_map(function ($s) { return $s['eve_id']; }, array_filter($F['signatures'], function ($s) { return !$s['deleted']; }))); };
    $writes = [];
    for ($i = 0; $i < 3; $i++) { $r = wanderer_both_mask($db, linkRow($db, $mask3), 'interval'); check("unlinked both ways: run $i ok", [$r['ok'], $r['counts']['errors'], $r['push']['errors'] ?? 0], [true, 0, 0]); }
    // (the push links ABC-123 to J2 in Wanderer, as the pilots' hole has it; HOME then has one blank side and one unlinked
    // signature left: JJJ-000 is taken as that side)
    check('unlinked both ways: one hole per connection in Tripwire, the duplicate gone', $holes3(), [[HOME, 'abc123', J2, 'def456'], [HOME, 'jjj000', 31000007, null]]);
    check('unlinked both ways: ABC-123 once in Tripwire', count(q($db, 'SELECT id FROM signatures WHERE maskID = ? AND signatureID = "abc123"', [$mask3])), 1);
    check('unlinked both ways: Wanderer keeps its signatures, no copies', $wsigs(), ['ABC-123', 'JJJ-000', 'DEF-456']);
    check('unlinked both ways: no new signature written to Wanderer, ABC-123 linked as Tripwire has it',
        [array_values(array_filter($writes, function ($x) { return strpos($x, 'POST signatures') === 0; })), (int) wsig($F, HOME, 'ABC-123')['linked_system_id']], [[], J2]);
    $writes = [];
    $r = wanderer_both_mask($db, linkRow($db, $mask3), 'interval');
    check('unlinked both ways: the run after changes nothing', [$writes, $r['counts']['created'], $r['counts']['updated'], $r['counts']['removed'], $r['push']['created'], $r['push']['updated']], [[], 0, 0, 0, 0, 0]);
    cleanup($db, $mask3);
    $F = $F0;

    // ---- No solo systems both ways: a hole closes, the site in the far system stays in Tripwire ----
    // (the push takes the site off the map with the hole, a system with no connection isn't synced; the import must not
    // then take Wanderer's "gone" as a delete of Tripwire's site)
    $mask4 = '999990050.0';
    cleanup($db, $mask4);
    $F = fixture();
    // (the map's own wormhole connections gone: the closing hole is its last one, the answer then lists none)
    $F['connections'] = array_values(array_filter($F['connections'], function ($c) { return (int) ($c['type'] ?? 0) !== 0; }));
    $ins4 = function ($sid, $sys, $type = 'wormhole', $name = null) use ($db, $mask4) {
        $db->prepare('INSERT INTO signatures (signatureID, systemID, type, name, lifeTime, lifeLeft, lifeLength, createdByID, createdByName, modifiedByID, modifiedByName, modifiedTime, maskID)
            VALUES (?, ?, ?, ?, NOW(), NOW() + INTERVAL 1 DAY, 86400, 990201, "Scout", 990201, "Scout", NOW() - INTERVAL 1 MINUTE, ?)')->execute([$sid, $sys, $type, $name, $mask4]);
        return (int) $db->lastInsertId();
    };
    $db->prepare('INSERT INTO wormholes (initialID, secondaryID, type, parent, life, mass, maskID) VALUES (?, ?, "H296", "initial", "stable", "stable", ?)')
        ->execute([$ins4('pqr111', J2), $ins4('stu222', NEWJ), $mask4]);
    $hole4 = (int) $db->lastInsertId();
    $ins4('far100', NEWJ, 'data', 'Far Data Site');
    $db->prepare('INSERT INTO fork_wanderer_maps (maskID, baseUrl, mapSlug, direction, token, tokenHint, intervalMin, enabled, live, updatedAt) VALUES (?, ?, ?, "both", ?, ?, 2, 1, 0, UTC_TIMESTAMP())')
        ->execute([$mask4, 'https://wanderer.test', 'otherworld-chain', wanderer_seal($F['token']), '1234']);
    for ($i = 0; $i < 2; $i++) wanderer_both_mask($db, linkRow($db, $mask4), 'interval');
    check('solo both ways: the hole and the site in its far system on the map', [wconn($F, J2, NEWJ) !== null, wsig($F, NEWJ, 'FAR-100') !== null], [true, true]);
    $db->prepare('DELETE FROM wormholes WHERE id = ?')->execute([$hole4]);
    $db->prepare('DELETE FROM signatures WHERE maskID = ? AND signatureID IN ("pqr111", "stu222")')->execute([$mask4]);
    $runs4 = [];
    for ($i = 0; $i < 4; $i++) { $r = wanderer_both_mask($db, linkRow($db, $mask4), 'interval'); $runs4[] = [$r['ok'], $r['counts']['errors'], $r['push']['errors'] ?? 0]; }
    check('solo both ways: the runs ok', $runs4, array_fill(0, 4, [true, 0, 0]));
    check('solo both ways: the hole closes in Tripwire, the site and the bare system go from the map', [wconn($F, J2, NEWJ), wsig($F, NEWJ, 'FAR-100'), visible($F, NEWJ)], [null, null, false]);
    check('solo both ways: the site stays in Tripwire (not taken as a delete by the import)', twSig($db, $mask4, 'far100')['name'] ?? null, 'Far Data Site');
    $writes = [];
    $r = wanderer_both_mask($db, linkRow($db, $mask4), 'interval');
    check('solo both ways: the run after writes nothing either side', [$writes, $r['counts']['created'], $r['counts']['removed'], $r['push']['created']], [[], 0, 0, 0]);
    cleanup($db, $mask4);
    $F = $F0;

    // ---- chain names both ways: Tripwire's signature names <-> Wanderer's temporary names (system and signature) ----
    $mask5 = '999990052.0';
    cleanup($db, $mask5);
    $F = fixture();   // (J160941 is 'C2 west' in Wanderer; and J105443, reached through DEF-456, gets 'B')
    foreach ($F['systems'] as &$s5) if ($s5['solar_system_id'] === 31000007) $s5['temporary_name'] = 'B';
    unset($s5);
    $ins5 = function ($sid, $sys, $name = null) use ($db, $mask5) {
        $db->prepare('INSERT INTO signatures (signatureID, systemID, type, name, lifeTime, lifeLeft, lifeLength, createdByID, createdByName, modifiedByID, modifiedByName, modifiedTime, maskID)
            VALUES (?, ?, "wormhole", ?, NOW(), NOW() + INTERVAL 1 DAY, 86400, 990201, "Scout", 990201, "Scout", NOW() - INTERVAL 1 MINUTE, ?)')->execute([$sid, $sys, $name, $mask5]);
        return (int) $db->lastInsertId();
    };
    $hole5 = function ($a, $b, $type) use ($db, $mask5) {
        $db->prepare('INSERT INTO wormholes (initialID, secondaryID, type, parent, life, mass, maskID) VALUES (?, ?, ?, "initial", "stable", "stable", ?)')->execute([$a, $b, $type, $mask5]);
    };
    $abc5 = $ins5('abc123', HOME, 'A');
    $hole5($abc5, $ins5('xyz789', J2), 'D383');
    $pqr5 = $ins5('pqr111', J2, 'AA');
    $hole5($pqr5, $ins5('stu222', NEWJ), 'H296');
    $db->prepare('INSERT INTO fork_wanderer_maps (maskID, baseUrl, mapSlug, direction, token, tokenHint, intervalMin, enabled, live, updatedAt) VALUES (?, ?, ?, "both", ?, ?, 2, 1, 0, UTC_TIMESTAMP())')
        ->execute([$mask5, 'https://wanderer.test', 'otherworld-chain', wanderer_seal($F['token']), '1234']);
    $sysName = function ($id) use (&$F) { foreach ($F['systems'] as $s) if ($s['solar_system_id'] === $id && $s['visible']) return $s['temporary_name']; return false; };
    $setSysName = function ($id, $name) use (&$F) { foreach ($F['systems'] as &$s) if ($s['solar_system_id'] === $id) $s['temporary_name'] = $name; unset($s); };
    $twName = function ($id) use ($db) { $r = q($db, 'SELECT name FROM signatures WHERE id = ?', [$id]); return $r ? $r[0]['name'] : false; };
    $wName = function ($sys, $eve) use (&$F) { $s = wsig($F, $sys, $eve); return $s ? (wanderer_name($s['temporary_name'] ?? '', 100)) : false; };
    $run5 = function ($reason = 'interval') use ($db, $mask5) { return wanderer_both_mask($db, linkRow($db, $mask5), $reason); };
    $writes = [];
    $r = $run5('requested');
    check('names: first run ok', [$r['ok'], $r['counts']['errors'], $r['push']['errors']], [true, 0, 0]);
    check("names: first link: each side keeps its own (Wanderer's 'C2 west', Tripwire's 'A'); the linked signature gets Tripwire's",
        [$sysName(J2), $twName($abc5), wsig($F, HOME, 'ABC-123')['temporary_name']], ['C2 west', 'A', 'A']);
    check('names: new signatures go out with theirs', wsig($F, J2, 'PQR-111')['temporary_name'], 'AA');
    check('names: a system added this run is named on the next', [$sysName(NEWJ), $r['push']['pending'] ?? null], [null, 1]);
    $writes = [];
    $r = $run5();
    check("names: then named (and DEF-456 gets the name 'B' Tripwire now has from its system)", [$sysName(NEWJ), $writes, $wName(HOME, 'DEF-456')],
        ['AA', ['PUT signatures/' . wsig($F, HOME, 'DEF-456')['id'], 'PUT systems/' . NEWJ], 'B']);
    check("names: a Wanderer system's name came in, on the side of the hole that leads to it", $twName((int) twSig($db, $mask5, 'def456')['id']), 'B');
    $writes = [];
    $r = $run5();
    check('names: then quiet', [$writes, $r['counts']['updated'], $r['push']['updated']], [[], 0, 0]);

    $setSysName(J2, 'Alpha');
    $writes = [];
    $r = $run5('event');
    check('names: renamed in Wanderer: comes in over the name Tripwire had, nothing goes back that run', [$twName($abc5), $writes, $sysName(J2)], ['Alpha', [], 'Alpha']);
    $writes = [];
    $run5();
    check("names: then only the signature's name follows (no echo to the system)", [$writes, wsig($F, HOME, 'ABC-123')['temporary_name'], $sysName(J2)],
        [['PUT signatures/' . wsig($F, HOME, 'ABC-123')['id']], 'Alpha', 'Alpha']);
    $writes = [];
    $r = $run5();
    check('names: then quiet again', [$writes, $r['counts']['updated'], $r['push']['updated']], [[], 0, 0]);

    $db->prepare('UPDATE signatures SET name = "AB" WHERE id = ?')->execute([$abc5]);
    $writes = [];
    $r = $run5('change');
    check('names: renamed in Tripwire: goes out to the system and its signature', [$sysName(J2), wsig($F, HOME, 'ABC-123')['temporary_name'], $twName($abc5)], ['AB', 'AB', 'AB']);
    check('names: and nothing comes back (not even the system note: a chain name is not shown there too)', $r['counts']['byKind'], []);
    check('names: no system note for a system only named by the push', q($db, 'SELECT COUNT(*) n FROM comments WHERE maskID = ? AND systemID = ?', [$mask5, NEWJ])[0]['n'], 0);
    $writes = [];
    $run5();
    check('names: nor on the next run', $writes, []);

    $db->prepare('UPDATE signatures SET name = "AC" WHERE id = ?')->execute([$abc5]);
    $setSysName(J2, 'Wx');
    $run5('change');
    $writes = [];
    $r = $run5();
    check('names: both renamed: Tripwire wins, on both sides; then quiet', [$sysName(J2), $twName($abc5), $writes], ['AC', 'AC', []]);
    // the same tie while Wanderer refuses the system's name: Tripwire's still wins (the import keeps it while unsent)
    $db->prepare('UPDATE signatures SET name = "AD" WHERE id = ?')->execute([$abc5]);
    $setSysName(J2, 'Wz');
    $failWrites = 422; $failOnly = 'systems/';
    $run5('change');
    check("names: a tie while the system's name is refused: Tripwire keeps its name", [$twName($abc5), $sysName(J2)], ['AD', 'Wz']);
    $failWrites = false; $failOnly = null;
    $run5();
    $writes = [];
    $run5();
    check('names: and it goes out once Wanderer takes it; then quiet', [$twName($abc5), $sysName(J2), $writes], ['AD', 'AD', []]);
    $db->prepare('UPDATE signatures SET name = "AC" WHERE id = ?')->execute([$abc5]);
    $run5('change');
    $run5();
    check('names: (back to AC)', [$twName($abc5), $sysName(J2)], ['AC', 'AC']);
    // a long name: clipped in Wanderer (cut at a space: trimmed), kept whole in Tripwire, nothing back and forth
    $db->prepare('UPDATE signatures SET name = "Chain Alpha Long" WHERE id = ?')->execute([$abc5]);
    $run5('change');
    $writes = [];
    $r = $run5();
    check('names: a long name: Wanderer has it clipped, Tripwire keeps it whole; then quiet', [$twName($abc5), $sysName(J2), $writes, $r['counts']['updated']],
        ['Chain Alpha Long', 'Chain Alpha', [], 0]);
    $db->prepare('UPDATE signatures SET name = "AC" WHERE id = ?')->execute([$abc5]);
    $run5('change');
    $run5();
    // Tripwire's clean-up drops the hole while Wanderer still has it: the name stays in Wanderer and comes back with it
    $db->prepare('UPDATE fork_wanderer_objects SET expiresAt = ? WHERE linkID IN (SELECT linkID FROM fork_wanderer_maps WHERE maskID = ?) AND kind = "hole" AND wandererKey = ?')
        ->execute([time() - 60, $mask5, 'c0000000-0000-4000-8000-000000000001']);
    $hc = q($db, 'SELECT id FROM wormholes WHERE initialID = ? OR secondaryID = ?', [$abc5, $abc5])[0]['id'];
    $db->prepare('DELETE FROM wormholes WHERE id = ?')->execute([$hc]);
    $db->prepare('DELETE FROM signatures WHERE maskID = ? AND signatureID IN ("abc123", "xyz789")')->execute([$mask5]);
    $run5();
    $abc5 = (int) twSig($db, $mask5, 'abc123')['id'];
    check("names: a hole Tripwire's clean-up dropped while Wanderer keeps it: its name stays and comes back", [$sysName(J2), $twName($abc5), $wName(HOME, 'ABC-123')], ['AC', 'AC', 'AC']);
    $writes = [];
    $run5();
    check('names: then quiet', $writes, []);

    $setSysName(NEWJ, 'Typed in W');
    $db->prepare('UPDATE signatures SET name = NULL WHERE id = ?')->execute([$pqr5]);
    $run5('change');
    $run5();
    check('names: cleared in Tripwire while typed in Wanderer: never clears the typed one; it comes to Tripwire, which has none', [$sysName(NEWJ), $twName($pqr5)], ['Typed in W', 'Typed in W']);
    $db->prepare('UPDATE signatures SET name = NULL WHERE id = ?')->execute([$abc5]);
    $run5('change');
    check("names: cleared in Tripwire: the name the sync carried is cleared in Wanderer", [$sysName(J2), $wName(HOME, 'ABC-123')], [null, null]);
    $writes = [];
    $r = $run5();
    $r2 = $run5();
    check('names: and stays cleared, quiet', [$twName($abc5), $sysName(J2), $writes, $r['counts']['updated'] + $r2['counts']['updated'], $r['push']['updated'] + $r2['push']['updated']], [null, null, [], 0, 0]);
    $setSysName(NEWJ, null);
    $writes = [];
    $run5('event');
    $run5();
    check('names: cleared in Wanderer (the system, what its map shows): the name the sync carried is cleared in Tripwire, then on the signature',
        [$sysName(NEWJ), $twName($pqr5), $wName(J2, 'PQR-111'), $writes], [null, null, null, ['PUT signatures/' . wsig($F, J2, 'PQR-111')['id']]]);
    $writes = [];
    $run5();
    check('names: then quiet', $writes, []);
    cleanup($db, $mask5);
    $F = $F0;
} finally {
    cleanup($db, $mask);
    cleanup($db, '999990049.0');
    cleanup($db, '999990050.0');
    cleanup($db, '999990052.0');
    wanderer_transport(null, true);
}

echo ($failures ? "FAILED $failures of $count" : "OK: $count checks") . "\n";
exit($failures ? 1 : 0);
