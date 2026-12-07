<?php
// Fork-owned: the holes of each linked Wanderer map kept for Favourites routes (#209, wanderer/routes.php) and
// public/route_graph.php, against the dev database with fake Wanderer maps in memory (the fixture
// docker/dev/wanderer-fixtures/map.json) and the dev stack's nginx/PHP. Covers: what is kept per hole (pure); an import
// run and a push run keep their map's holes, a failed read keeps the last ones; stale data (polling and live); a link
// moved to another map, a disabled link, another mask's links; the sweep; the endpoint (session mask only, no token,
// address or slug, GET only, no session refused). Own test masks; cleans up.
//   docker compose -f docker-compose.dev.yml exec -T app php wanderer/tests/wanderer_routes_test.php
if (php_sapi_name() !== 'cli') { http_response_code(404); exit(); }

chdir(__DIR__ . '/../..');
require_once('config.php');
require_once(__DIR__ . '/../both.php');
require_once(__DIR__ . '/../routes.php');
require_once(__DIR__ . '/../../docker/dev/wanderer-writes.inc.php');

$mask = '999990209.0';
$otherMask = '999990210.0';
$httpBase = getenv('MASKADMIN_BASE') ?: 'http://127.0.0.1';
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
function q(PDO $db, $sql, array $args = []) { $s = $db->prepare($sql); $s->execute($args); return $s->fetchAll(PDO::FETCH_ASSOC); }
function cleanup(PDO $db, array $masks) {
    foreach ($masks as $mask) {
        foreach (['fork_wanderer_objects', 'fork_wanderer_pushed', 'fork_wanderer_history', 'fork_wanderer_routes'] as $t) {
            try { $db->prepare("DELETE FROM $t WHERE linkID IN (SELECT linkID FROM fork_wanderer_maps WHERE maskID = ?)")->execute([$mask]); } catch (Throwable $e) { /* table not there */ }
        }
        foreach (['wormholes', 'signatures', 'comments', 'fork_wanderer_maps', 'fork_structures', 'discord_sent', 'fork_audit_log'] as $t) {
            try { $db->prepare("DELETE FROM $t WHERE maskID = ?")->execute([$mask]); } catch (Throwable $e) { /* table not there */ }
        }
    }
    $db->exec("DELETE FROM accounts WHERE username LIKE 'routes-test-%'");
    foreach (glob('/var/lib/php/session/sess_routestest*') ?: [] as $f) @unlink($f);
}
function fixture() {
    $text = preg_replace_callback('/\{\{now(?:-(\d+)([smhd]))?\}\}/', function ($m) {
        $mult = ['s' => 1, 'm' => 60, 'h' => 3600, 'd' => 86400][$m[2] ?? 's'];
        return gmdate('Y-m-d\TH:i:s', time() - (int) ($m[1] ?? 0) * $mult) . '.000000Z';
    }, file_get_contents(__DIR__ . '/../../docker/dev/wanderer-fixtures/map.json'));
    return json_decode($text, true);
}
function link_of(PDO $db, $mask, $slug) { return q($db, 'SELECT * FROM fork_wanderer_maps WHERE maskID = ? AND mapSlug = ?', [$mask, $slug])[0]; }
function pairs(array $holes) { return array_map(function ($h) { return $h['a'] . '-' . $h['b']; }, $holes); }

const HOME = 31002238;   // J115405, the fixture's home
const J2 = 31000376;     // J160941
const LOW = 30002537;    // Amamake, behind J2
const J7 = 31000007;     // J105443 (an EOL medium hole from HOME)

// ---- 1. what is kept per hole (pure) ----
$F = fixture();
$sysJson = ['data' => ['systems' => $F['systems'], 'connections' => $F['connections']]];
$sigJson = ['data' => $F['signatures']];
$holes = wanderer_route_holes($sysJson, $sigJson);
check('pure: the wormhole connections only (no gate)', pairs($holes), [HOME . '-' . J2, J2 . '-' . LOW, HOME . '-' . J7]);
$byPair = [];
foreach ($holes as $h) $byPair[$h['a'] . '-' . $h['b']] = $h;
$h7 = $byPair[HOME . '-' . J7];
check('pure: EOL (time_status 2), medium (ship_size_type 1), life known', [$h7['eol'], $h7['size'], $h7['life'], $h7['mass']], [true, 'M', true, 'stable']);
$h2 = $byPair[HOME . '-' . J2];
check('pure: time_status 0 = life not known; ship_size_type 2 (the default) = size not known', [$h2['eol'], $h2['life'], $h2['size']], [false, false, null]);
check('pure: mass from mass_status', $byPair[J2 . '-' . LOW]['mass'], 'destab');
// review round 5: 5 (24h) is what Wanderer's clean-up turns its default 0 into at once: nobody set it either; 6 (48h) was
$ts5 = $sysJson; foreach ($ts5['data']['connections'] as &$c) $c['time_status'] = 5; unset($c);
$ts6 = $sysJson; foreach ($ts6['data']['connections'] as &$c) $c['time_status'] = 6; unset($c);
check('pure: time_status 5 (24h, the default after clean-up) = life not known; 6 (48h) known', [wanderer_route_holes($ts5, $sigJson)[0]['life'], wanderer_route_holes($ts6, $sigJson)[0]['life']], [false, true]);
check('pure: updated is the connection\'s updated_at', is_int($h2['updated']) && abs($h2['updated'] - time()) < 7 * 86400, true);
$sigs = array_filter([$h2['sigA'], $h2['sigB']]);
check('pure: signature IDs as "ABC-123"', $sigs !== [] && count(array_filter($sigs, function ($s) { return preg_match('/^[A-Z]{3}-\d{3}$/', $s); })) === count($sigs), true);
$odd = $sysJson;
$odd['data']['connections'][] = ['id' => 'x1', 'solar_system_source' => HOME, 'solar_system_target' => HOME, 'type' => 0];
$odd['data']['connections'][] = ['id' => 'x2', 'solar_system_source' => HOME, 'solar_system_target' => 40000001, 'type' => 0];
$odd['data']['connections'][] = ['id' => '', 'solar_system_source' => HOME, 'solar_system_target' => LOW, 'type' => 0];
$odd['data']['connections'][] = 'junk';
check('pure: a loop, an odd system id, no id, junk: left out', count(wanderer_route_holes($odd, $sigJson)), 3);
check('pure: an answer without connections: none', wanderer_route_holes(['data' => ['systems' => []]], ['data' => []]), []);
check('pure: ship_size_type 4 = capital, 0 = frigate, 3 = freighter', [WANDERER_ROUTE_SIZES[4], WANDERER_ROUTE_SIZES[0], WANDERER_ROUTE_SIZES[3]], ['XL', 'S', 'VL']);

// ---- staleness (pure) ----
$now = 2000000000;
check('stale: polling, read 10 min ago: fresh', wanderer_routes_stale(['mode' => 'polling', 'failures' => 0], $now - 600, $now), false);
check('stale: polling, read 16 min ago (within the run\'s grace): fresh', wanderer_routes_stale(['mode' => 'polling', 'failures' => 0], $now - 960, $now), false);
check('stale: polling, read 18 min ago: stale', wanderer_routes_stale(['mode' => 'polling', 'failures' => 0], $now - 1080, $now), true);
check('stale: live and working, read 16 min ago: fresh', wanderer_routes_stale(['mode' => 'live', 'failures' => 0], $now - 960, $now), false);
check('stale: live and working, read 18 min ago: stale (mode live can outlive a stopped worker; reconcile re-reads every 15 min)', wanderer_routes_stale(['mode' => 'live', 'failures' => 0], $now - 1080, $now), true);
check('stale: live but the last run failed, read 18 min ago: stale', wanderer_routes_stale(['mode' => 'live', 'failures' => 2], $now - 1080, $now), true);
check('stale: never read: stale', wanderer_routes_stale(['mode' => 'polling', 'failures' => 0], null, $now), true);

// ---- 2. runs keep their map's holes ----
$maps = ['route-a' => fixture(), 'route-c' => fixture()];
$maps['route-a']['map']['name'] = 'Alpha Chain';
$maps['route-c']['map']['name'] = 'Charlie Chain';
$down = false;
wanderer_resolver(function ($host) { return ['203.0.113.20']; });
wanderer_transport(function ($url, $headers, $pin, $method = 'GET', $body = null) use (&$maps, &$down) {
    $path = parse_url($url, PHP_URL_PATH);
    parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
    if ($down) return [500, '{"error":"down"}', null];
    if (!preg_match('~^/api/maps/(route-[ac])/(.+)$~', $path, $m) || !isset($maps[$m[1]])) return [404, '{}', null];
    $F = &$maps[$m[1]];
    if (!in_array('Authorization: Bearer ' . $F['token'], $headers, true)) return [401, '{"error":"Unauthorized"}', null];
    if ($method !== 'GET') {
        [$status, $answer] = wm_write($F, $method, $m[2], $query, $body === null ? null : json_decode($body, true));
        return [$status, $answer === null ? '' : json_encode($answer), null];
    }
    $visible = array_values(array_filter($F['systems'], function ($s) { return $s['visible'] ?? true; }));
    $on = array_column($visible, 'solar_system_id');
    if ($m[2] === 'systems') return [200, json_encode(['data' => ['systems' => $visible, 'connections' => $F['connections']]]), null];
    if ($m[2] === 'signatures') return [200, json_encode(['data' => array_values(array_filter($F['signatures'], function ($s) use ($on) { return empty($s['deleted']) && in_array($s['solar_system_id'], $on, true); }))]), null];
    if ($m[2] === 'structures') return [200, json_encode(['data' => []]), null];
    if ($m[2] === 'export') return [200, json_encode(['data' => ['map' => $F['map']]]), null];
    return [404, '{}', null];
});
$logged = [];
wanderer_log_sink(function ($m) use (&$logged) { $logged[] = $m; });

$db = connect();
wanderer_ensure_schema($db);
cleanup($db, [$mask, $otherMask]);
try {
    $add = $db->prepare('INSERT INTO fork_wanderer_maps (maskID, baseUrl, mapSlug, direction, token, tokenHint, intervalMin, enabled, live, updatedAt) VALUES (?, ?, ?, ?, ?, ?, 2, 1, 0, UTC_TIMESTAMP())');
    foreach ([['route-a', 'pull'], ['route-c', 'push']] as [$slug, $dir]) $add->execute([$mask, 'https://wanderer.test', $slug, $dir, wanderer_seal($maps[$slug]['token']), '1234']);
    $add->execute([$otherMask, 'https://wanderer.test', 'route-a', 'pull', wanderer_seal($maps['route-a']['token']), '1234']);
    $A = link_of($db, $mask, 'route-a');
    $C = link_of($db, $mask, 'route-c');
    $O = link_of($db, $otherMask, 'route-a');

    $g = wanderer_routes_graph($db, $mask);
    check('graph: links not read yet are listed, stale, without holes', array_map(function ($m) { return [$m['name'], $m['stale'], $m['holes'], $m['fetchedAt']]; }, $g['maps']),
        [['Map ' . (int) $A['linkID'], true, [], null], ['Map ' . (int) $C['linkID'], true, [], null]]);   // (no name read yet: never the slug)
    check('graph: staleAfter is 15 minutes', $g['staleAfter'], 900);
    check('graph: the server clock (review round 3)', abs(strtotime($g['now']) - time()) <= 5, true);
    check('graph: the server clock for a given now', wanderer_routes_graph($db, $mask, 2000000000)['now'], gmdate('Y-m-d\TH:i:s\Z', 2000000000));

    $ra = wanderer_sync_mask($db, $A, 'requested');
    check('import run worked', $ra['ok'], true);
    $rc = wanderer_push_mask($db, $C, 'requested');
    check('push run worked', $rc['ok'], true);
    $g = wanderer_routes_graph($db, $mask);
    check('graph: both maps (import and push) with their holes, by name, in link order', array_map(function ($m) { return [$m['linkID'], $m['name'], $m['direction'], $m['stale'], count($m['holes'])]; }, $g['maps']),
        [[(int) $A['linkID'], 'Alpha Chain', 'pull', false, 3], [(int) $C['linkID'], 'Charlie Chain', 'push', false, 3]]);
    check('graph: holes as kept', pairs($g['maps'][0]['holes']), [HOME . '-' . J2, J2 . '-' . LOW, HOME . '-' . J7]);

    // review round 4: a push run reads the map before it writes; a hole it removes (it created it, and it is gone from
    // Tripwire: collapsed, deleted by a pilot) is not kept for routes as if still open until the next read
    $j7 = null;
    foreach ($maps['route-c']['connections'] as $c) if ($c['solar_system_source'] === HOME && $c['solar_system_target'] === J7) $j7 = (string) $c['id'];
    // (gone from Tripwire: a pilot deleted the hole on this test mask)
    $db->prepare('DELETE w FROM wormholes w JOIN signatures s ON s.id IN (w.initialID, w.secondaryID) WHERE w.maskID = ? AND s.maskID = ? AND s.systemID = ?')->execute([$mask, $mask, J7]);
    wanderer_push_save($db, $C['linkID'], 'conn', min(HOME, J7) . ':' . max(HOME, J7), ['wandererID' => $j7, 'origin' => 'created', 'seen' => 1]);
    $rd = wanderer_push_mask($db, link_of($db, $mask, 'route-c'), 'requested');
    $gd = wanderer_routes_graph($db, $mask);
    $removed = true;
    foreach ($maps['route-c']['connections'] as $c) if ((string) $c['id'] === $j7) $removed = false;
    check('push removed a hole gone from Tripwire: not kept for routes', [$rd['ok'], $removed, pairs($gd['maps'][1]['holes'])], [true, true, [HOME . '-' . J2, J2 . '-' . LOW]]);
    check('pure: the connections a push removed are left out', pairs(wanderer_route_holes($sysJson, $sigJson, [(string) $F['connections'][0]['id'] => true])) !== pairs($holes), true);
    $json = json_encode($g);
    check('graph: never the token, address or slug', [strpos($json, $maps['route-a']['token']), strpos($json, 'wanderer.test'), strpos($json, 'route-a')], [false, false, false]);
    check('graph: another mask\'s links are not in it', in_array((int) $O['linkID'], array_column($g['maps'], 'linkID'), true), false);
    // review round 2: a link whose map name was never read is named by its link, never by its slug
    $db->prepare("UPDATE fork_wanderer_maps SET mapName = '' WHERE linkID = ?")->execute([$A['linkID']]);
    $g = wanderer_routes_graph($db, $mask);
    check('graph: no map name: "Map <linkID>", not the slug', [$g['maps'][0]['name'], strpos(json_encode($g), 'route-a')], ['Map ' . (int) $A['linkID'], false]);
    $db->prepare("UPDATE fork_wanderer_maps SET mapName = 'Alpha Chain' WHERE linkID = ?")->execute([$A['linkID']]);

    // a Wanderer user marks a hole EOL: the next run keeps the new state
    foreach ($maps['route-a']['connections'] as &$c) if ($c['solar_system_source'] === HOME && $c['solar_system_target'] === J2) { $c['time_status'] = 1; $c['updated_at'] = gmdate('Y-m-d\TH:i:s') . '.000000Z'; }
    unset($c);
    wanderer_sync_mask($db, link_of($db, $mask, 'route-a'), 'requested');
    $first = wanderer_routes_graph($db, $mask)['maps'][0]['holes'][0];
    check('a change in Wanderer: kept at the next run', [$first['a'], $first['b'], $first['eol'], $first['life']], [HOME, J2, true, true]);

    // a failed read keeps the last holes (they go stale with time, not at once)
    $down = true;
    $rf = wanderer_sync_mask($db, link_of($db, $mask, 'route-a'), 'requested');
    $down = false;
    $g = wanderer_routes_graph($db, $mask);
    check('a failed read: the run failed, the holes kept, not stale yet', [$rf['ok'], count($g['maps'][0]['holes']), $g['maps'][0]['stale']], [false, 3, false]);

    // stale: the last read 20 minutes ago (polling; the failed run above: failures 1)
    $db->prepare('UPDATE fork_wanderer_routes SET fetchedAt = UTC_TIMESTAMP() - INTERVAL 20 MINUTE WHERE linkID = ?')->execute([$A['linkID']]);
    $g = wanderer_routes_graph($db, $mask);
    check('stale (read 20 min ago): listed, no holes', [$g['maps'][0]['stale'], $g['maps'][0]['holes'], $g['maps'][1]['stale']], [true, [], false]);
    $db->prepare("UPDATE fork_wanderer_maps SET mode = 'live', failures = 0 WHERE linkID = ?")->execute([$A['linkID']]);
    check('mode live, failures 0 (read 20 min ago): still stale (a stopped worker leaves mode live)', wanderer_routes_graph($db, $mask)['maps'][0]['stale'], true);
    $db->prepare("UPDATE fork_wanderer_maps SET mode = 'polling' WHERE linkID = ?")->execute([$A['linkID']]);

    // the link moved to another map: the old map's holes are not served
    $db->prepare('UPDATE fork_wanderer_routes SET fetchedAt = UTC_TIMESTAMP() WHERE linkID = ?')->execute([$A['linkID']]);
    $db->prepare("UPDATE fork_wanderer_maps SET mapSlug = 'route-x' WHERE linkID = ?")->execute([$A['linkID']]);
    $g = wanderer_routes_graph($db, $mask);
    check('a link moved to another map: the old holes are not served', [$g['maps'][0]['stale'], $g['maps'][0]['holes']], [true, []]);
    $db->prepare("UPDATE fork_wanderer_maps SET mapSlug = 'route-a' WHERE linkID = ?")->execute([$A['linkID']]);
    check('... back on its map: served again', count(wanderer_routes_graph($db, $mask)['maps'][0]['holes']), 3);

    // a disabled link is not used
    $db->prepare('UPDATE fork_wanderer_maps SET enabled = 0 WHERE linkID = ?')->execute([$C['linkID']]);
    check('a disabled link: left out', array_column(wanderer_routes_graph($db, $mask)['maps'], 'linkID'), [(int) $A['linkID']]);
    $db->prepare('UPDATE fork_wanderer_maps SET enabled = 1 WHERE linkID = ?')->execute([$C['linkID']]);

    // the sweep removes the rows of links that are gone
    $db->prepare("INSERT INTO fork_wanderer_routes (linkID, mapKey, holes, fetchedAt) VALUES (4294967000, 'x', '[]', UTC_TIMESTAMP())")->execute();
    wanderer_routes_sweep($db);
    check('sweep: a gone link\'s row removed, the others kept', [(int) q($db, 'SELECT COUNT(*) n FROM fork_wanderer_routes WHERE linkID = 4294967000')[0]['n'],
        (int) q($db, 'SELECT COUNT(*) n FROM fork_wanderer_routes WHERE linkID IN (?, ?)', [$A['linkID'], $C['linkID']])[0]['n']], [0, 2]);

    // ---- 3. public/route_graph.php ----
    $db->exec("INSERT INTO accounts (username, password) VALUES ('routes-test-session', 'x')");
    $uid = (int) $db->lastInsertId();
    $sess = function ($name, $data) {
        $sid = 'routestest' . $name;
        $payload = '';
        foreach ($data as $k => $v) $payload .= $k . '|' . serialize($v);
        $path = '/var/lib/php/session/sess_' . $sid;
        file_put_contents($path, $payload);
        @chown($path, 'www-data');
        return $sid;
    };
    $http = function ($method, $path, $sid) use ($httpBase) {
        $ch = curl_init($httpBase . '/' . ltrim($path, '/'));
        curl_setopt_array($ch, [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => $sid ? ['Cookie: PHPSESSID=' . $sid] : [], CURLOPT_TIMEOUT => 20]);
        $text = curl_exec($ch);
        return [curl_getinfo($ch, CURLINFO_RESPONSE_CODE), json_decode((string) $text, true), (string) $text];
    };
    // a custom mask the character has no access to falls back to the corporation mask (mask-guard): use the masks table
    $db->prepare('INSERT IGNORE INTO masks (maskID, name, ownerID, ownerType) VALUES (?, ?, ?, 1373)')->execute([$mask, 'Routes test', 992090]);
    $db->prepare('INSERT IGNORE INTO masks (maskID, name, ownerID, ownerType) VALUES (?, ?, ?, 1373)')->execute([$otherMask, 'Routes other', 992091]);
    $db->prepare('INSERT INTO `groups` (maskID, joined, eveID, eveType) VALUES (?, 1, ?, 2)')->execute([$mask, 99209010]);
    $db->prepare('INSERT INTO `groups` (maskID, joined, eveID, eveType) VALUES (?, 1, ?, 2)')->execute([$otherMask, 99209011]);
    $member = $sess('member', ['userID' => $uid, 'mask' => $mask, 'characterID' => 992092, 'characterName' => 'Routes Member', 'corporationID' => 99209010, 'allianceID' => null, 'admin' => 0, 'super' => 0]);
    $outsider = $sess('outsider', ['userID' => $uid, 'mask' => $mask, 'characterID' => 992093, 'characterName' => 'Routes Outsider', 'corporationID' => 99209099, 'allianceID' => null, 'admin' => 0, 'super' => 0]);
    [$st, $out, $text] = $http('GET', 'route_graph.php', $member);
    check('http: the session mask\'s maps', [$st, array_column($out['maps'] ?? [], 'linkID')], [200, [(int) $A['linkID'], (int) $C['linkID']]]);
    check('http: no token, address or slug in the answer', [strpos($text, $maps['route-a']['token']), strpos($text, 'wanderer.test'), strpos($text, 'route-a')], [false, false, false]);
    [$st, $out] = $http('GET', 'route_graph.php?mask=' . urlencode($otherMask), $member);
    check('http: ?mask= names nothing (still the session mask)', array_column($out['maps'] ?? [], 'linkID'), [(int) $A['linkID'], (int) $C['linkID']]);
    [$st, $out] = $http('GET', 'route_graph.php', $outsider);
    check('http: a character without access to the mask gets their own mask\'s (none), not this one\'s', [$st, $out['maps'] ?? null], [200, []]);
    [$st] = $http('GET', 'route_graph.php', null);
    check('http: no session: 403', $st, 403);
    [$st] = $http('POST', 'route_graph.php', $member);
    check('http: POST: 405', $st, 405);
} catch (Throwable $e) {
    $failures++;
    fwrite(STDERR, 'ERROR ' . get_class($e) . ': ' . $e->getMessage() . ' at ' . $e->getFile() . ':' . $e->getLine() . "\n");
} finally {
    try { $db->prepare('DELETE FROM `groups` WHERE maskID IN (?, ?)')->execute([$mask, $otherMask]); $db->prepare('DELETE FROM masks WHERE maskID IN (?, ?)')->execute([$mask, $otherMask]); } catch (Throwable $e) { /* */ }
    cleanup($db, [$mask, $otherMask]);
}

if ($failures) {
    fwrite(STDERR, "log:\n  " . implode("\n  ", $logged) . "\n$failures of $count checks failed\n");
    exit(1);
}
echo "OK: $count checks\n";
