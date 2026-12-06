<?php
// Fork-owned: several Wanderer maps on one mask (#206) against the dev database, with three fake Wanderer maps in memory
// (the fixture docker/dev/wanderer-fixtures/map.json, written to by docker/dev/wanderer-writes.inc.php). Covers: each
// link keeps its own mappings and status; a second import link adopts what the first brought in (no copy); the chain
// is the union of the maps (a hole stays while any import link still has it from its own map, and goes once none does);
// a push link relays what an import link brought in, removals too; "remove what the sync created" leaves what another
// map still has; a both-ways link's copy it only has because its own push sent it doesn't keep an object; the W marks
// say which map each mark is from; the table upgrade (from tables keyed by mask, also one cut short; temporary tables); matches across kinds; a heal delete keeps what another map has. Own test mask; cleans up.
//   docker compose -f docker-compose.dev.yml exec -T app php wanderer/tests/wanderer_multi_sync_test.php
if (php_sapi_name() !== 'cli') { http_response_code(404); exit(); }

chdir(__DIR__ . '/../..');
require_once('config.php');
require_once(__DIR__ . '/../both.php');
require_once(__DIR__ . '/../../docker/dev/wanderer-writes.inc.php');

$mask = '999990044.0';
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
    foreach (['wormholes', 'signatures', 'comments', 'fork_wanderer_maps', 'fork_structures', 'discord_sent', 'fork_audit_log'] as $t) {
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
function link_of(PDO $db, $mask, $slug) { return q($db, 'SELECT * FROM fork_wanderer_maps WHERE maskID = ? AND mapSlug = ?', [$mask, $slug])[0]; }
function wconn(array $F, $a, $b) {
    foreach ($F['connections'] as $c) if (($c['solar_system_source'] === $a && $c['solar_system_target'] === $b) || ($c['solar_system_source'] === $b && $c['solar_system_target'] === $a)) return $c;
    return null;
}
/** A Wanderer user removes the connection between $a and $b, and its two signatures */
function removeHole(array &$F, $a, $b) {
    $F['connections'] = array_values(array_filter($F['connections'], function ($c) use ($a, $b) {
        return !(($c['solar_system_source'] === $a && $c['solar_system_target'] === $b) || ($c['solar_system_source'] === $b && $c['solar_system_target'] === $a));
    }));
    foreach ($F['signatures'] as &$s) {
        if (($s['solar_system_id'] === $a && ($s['linked_system_id'] ?? null) === $b) || ($s['solar_system_id'] === $b && ($s['linked_system_id'] ?? null) === $a)) $s['deleted'] = true;
    }
    unset($s);
}
function holesBetween(PDO $db, $mask, $a, $b) {
    return (int) q($db, 'SELECT COUNT(*) n FROM wormholes w JOIN signatures s1 ON s1.id = w.initialID JOIN signatures s2 ON s2.id = w.secondaryID
        WHERE w.maskID = ? AND ((s1.systemID = ? AND s2.systemID = ?) OR (s1.systemID = ? AND s2.systemID = ?))', [$mask, $a, $b, $b, $a])[0]['n'];
}
function mapped(PDO $db, $linkID, $kind) { return (int) q($db, 'SELECT COUNT(*) n FROM fork_wanderer_objects WHERE linkID = ? AND kind = ? AND dismissed = 0', [(int) $linkID, $kind])[0]['n']; }

const HOME = 31002238;   // J115405, the fixture's home
const J2 = 31000376;     // J160941
const LOW = 30002537;    // the k-space exit behind J2

// Three fake maps on one Wanderer: map-a and map-b (the same chain, as two corps would map it), map-c (only HOME: what
// a push link sends to)
$base = fixture();
$maps = ['map-a' => $base, 'map-b' => $base, 'map-c' => $base];
$maps['map-a']['map']['name'] = 'Alpha Chain';
$maps['map-b']['map']['name'] = 'Bravo Chain';
$maps['map-c']['map']['name'] = 'Charlie Chain';
$maps['map-c']['connections'] = [];
$maps['map-c']['signatures'] = [];
foreach ($maps['map-c']['systems'] as &$sys) $sys['visible'] = $sys['solar_system_id'] === HOME;
unset($sys);
$writes = [];
wanderer_resolver(function ($host) { return ['203.0.113.20']; });
wanderer_transport(function ($url, $headers, $pin, $method = 'GET', $body = null) use (&$maps, &$writes) {
    $path = parse_url($url, PHP_URL_PATH);
    parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
    if (!preg_match('~^/api/maps/(map-[abc])/(.+)$~', $path, $m) || !isset($maps[$m[1]])) return [404, '{}', null];
    $F = &$maps[$m[1]];
    if (!in_array('Authorization: Bearer ' . $F['token'], $headers, true)) return [401, '{"error":"Unauthorized (invalid token for map)"}', null];
    if ($method !== 'GET') {
        $writes[] = $m[1] . ' ' . $method . ' ' . $m[2];
        [$status, $answer] = wm_write($F, $method, $m[2], $query, $body === null ? null : json_decode($body, true));
        return [$status, $answer === null ? '' : json_encode($answer), null];
    }
    $visible = array_values(array_filter($F['systems'], function ($s) { return $s['visible']; }));
    $on = array_column($visible, 'solar_system_id');
    if ($m[2] === 'systems') return [200, json_encode(['data' => ['systems' => $visible, 'connections' => $F['connections']]]), null];
    if ($m[2] === 'signatures') return [200, json_encode(['data' => array_values(array_filter($F['signatures'], function ($s) use ($on) { return !$s['deleted'] && in_array($s['solar_system_id'], $on, true); }))]), null];
    if ($m[2] === 'export') return [200, json_encode(['data' => ['map' => $F['map']]]), null];
    return [404, '{}', null];
});
$logged = [];
wanderer_log_sink(function ($m) use (&$logged) { $logged[] = $m; });

$db = connect();
wanderer_ensure_schema($db);
cleanup($db, $mask);
try {
    check('the table upgrade is done (and a no-op again)', [wanderer_migrate_links($db), (bool) $db->query("SHOW COLUMNS FROM fork_wanderer_objects LIKE 'maskID'")->fetch()], [null, false]);

    // ---- the upgrade of tables from before (keyed by mask), on temporary tables of a connection of its own (they hide
    // the real ones for that connection only), also from an upgrade cut short ----
    $old = connect();
    $oldTables = function () use ($old) {
        foreach (['fork_wanderer_maps', 'fork_wanderer_objects', 'fork_wanderer_pushed'] as $t) $old->exec("DROP TEMPORARY TABLE IF EXISTS `$t`");
        $old->exec("CREATE TEMPORARY TABLE `fork_wanderer_maps` (`maskID` decimal(12,1) NOT NULL, `baseUrl` varchar(255) NOT NULL, `mapSlug` varchar(100) NOT NULL,
            `direction` varchar(4) NOT NULL DEFAULT 'pull', `updatedAt` datetime NOT NULL, PRIMARY KEY (`maskID`)) ENGINE=InnoDB");
        $old->exec("CREATE TEMPORARY TABLE `fork_wanderer_objects` (`maskID` decimal(12,1) NOT NULL, `kind` varchar(10) NOT NULL, `wandererKey` varchar(64) NOT NULL,
            `ids` varchar(64) NOT NULL DEFAULT '', PRIMARY KEY (`maskID`, `kind`, `wandererKey`)) ENGINE=InnoDB");
        $old->exec("CREATE TEMPORARY TABLE `fork_wanderer_pushed` (`maskID` decimal(12,1) NOT NULL, `kind` varchar(8) NOT NULL, `pushKey` varchar(40) NOT NULL,
            `wandererID` varchar(64) NOT NULL DEFAULT '', PRIMARY KEY (`maskID`, `kind`, `pushKey`)) ENGINE=InnoDB");
        $old->exec("INSERT INTO fork_wanderer_maps VALUES (111.0, 'https://a.test', 'map-one', 'pull', UTC_TIMESTAMP()), (222.0, 'https://b.test', 'map-two', 'both', UTC_TIMESTAMP())");
        // the same Wanderer keys on both masks (one Wanderer map can't be on two masks' links, but keys may repeat), and an orphan
        $old->exec("INSERT INTO fork_wanderer_objects VALUES (111.0, 'hole', 'k1', '1,2,3'), (222.0, 'hole', 'k1', '4,5,6'), (222.0, 'sig', 'k2', '7'), (333.0, 'sig', 'k9', '9')");
        $old->exec("INSERT INTO fork_wanderer_pushed VALUES (222.0, 'conn', '1:2', 'w1'), (333.0, 'sig', '1:abc', 'w9')");
    };
    $shape = function () use ($old) {
        $links = array_column(q($old, 'SELECT linkID, maskID FROM fork_wanderer_maps ORDER BY maskID'), 'linkID', 'maskID');
        $objects = array_map(function ($r) use ($links) { return [array_search($r['linkID'], $links), $r['kind'], $r['wandererKey'], $r['ids']]; },
            q($old, 'SELECT linkID, kind, wandererKey, ids FROM fork_wanderer_objects ORDER BY linkID, kind, wandererKey'));
        $pushed = array_map(function ($r) use ($links) { return [array_search($r['linkID'], $links), $r['pushKey']]; }, q($old, 'SELECT linkID, pushKey FROM fork_wanderer_pushed'));
        $pk = function ($t) use ($old) { return array_column(q($old, "SHOW KEYS FROM `$t` WHERE Key_name = 'PRIMARY'"), 'Column_name'); };
        return [count($links), $objects, $pushed, $pk('fork_wanderer_maps'), $pk('fork_wanderer_objects'), $pk('fork_wanderer_pushed'),
            (bool) $old->query("SHOW COLUMNS FROM fork_wanderer_objects LIKE 'maskID'")->fetch()];
    };
    $want = [2, [['111.0', 'hole', 'k1', '1,2,3'], ['222.0', 'hole', 'k1', '4,5,6'], ['222.0', 'sig', 'k2', '7']], [['222.0', '1:2']],
        ['linkID'], ['linkID', 'kind', 'wandererKey'], ['linkID', 'kind', 'pushKey'], false];
    $oldTables();
    wanderer_migrate_links($old);
    check('upgrade: a linkID per mask, mappings carried over by it, the orphan dropped', $shape(), $want);
    wanderer_migrate_links($old);
    check('upgrade: again, nothing changes', $shape(), $want);
    // cut short: the links have their linkID, the objects a linkID column not filled yet, the pushed rows not started
    $oldTables();
    $old->exec('ALTER TABLE `fork_wanderer_maps` DROP PRIMARY KEY, ADD COLUMN `linkID` int unsigned NOT NULL AUTO_INCREMENT PRIMARY KEY FIRST, ADD KEY `maskID` (`maskID`)');
    $old->exec('ALTER TABLE `fork_wanderer_objects` ADD COLUMN `linkID` int unsigned NOT NULL DEFAULT 0 FIRST');
    wanderer_migrate_links($old);
    check('upgrade: one cut short finishes', $shape(), $want);
    $oldTables = $shape = null;
    $old = null;   // (the temporary tables go with the connection)

    $add = $db->prepare('INSERT INTO fork_wanderer_maps (maskID, baseUrl, mapSlug, direction, token, tokenHint, intervalMin, enabled, live, updatedAt) VALUES (?, ?, ?, ?, ?, ?, 2, 1, 0, UTC_TIMESTAMP())');
    foreach ([['map-a', 'pull'], ['map-b', 'pull'], ['map-c', 'push']] as [$slug, $dir]) $add->execute([$mask, 'https://wanderer.test', $slug, $dir, wanderer_seal($base['token']), '1234']);
    $A = link_of($db, $mask, 'map-a');
    $B = link_of($db, $mask, 'map-b');
    $C = link_of($db, $mask, 'map-c');
    check('three links on one mask, oldest first', array_column(wanderer_mask_links($db, $mask), 'mapSlug'), ['map-a', 'map-b', 'map-c']);
    check('a link is only found for its own mask', [wanderer_link_row($db, $A['linkID'], $mask) !== null, wanderer_link_row($db, $A['linkID'], '999990099.0')], [true, null]);

    // ---- two import links: the second adopts what the first brought in ----
    $ra = wanderer_sync_mask($db, $A, 'requested');
    check('map A imported', [$ra['ok'], $ra['counts']['created'] > 0, $ra['counts']['errors']], [true, true, 0]);
    $rows = function () use ($db, $mask) {
        return [(int) q($db, 'SELECT COUNT(*) n FROM signatures WHERE maskID = ?', [$mask])[0]['n'], (int) q($db, 'SELECT COUNT(*) n FROM wormholes WHERE maskID = ?', [$mask])[0]['n'],
            (int) q($db, 'SELECT COUNT(*) n FROM comments WHERE maskID = ?', [$mask])[0]['n']];
    };
    $before = $rows();
    $rb = wanderer_sync_mask($db, link_of($db, $mask, 'map-b'), 'requested');
    check('map B: holes and signatures adopted', [$rb['ok'], $rb['counts']['byKind']['hole']['created'] ?? 0, $rb['counts']['byKind']['sig']['created'] ?? 0, $rb['counts']['adopted'] > 0, $rb['counts']['errors']], [true, 0, 0, true, 0]);
    check("... nothing in Tripwire twice (system notes: one per map, each says its map's name)", $rows(), [$before[0], $before[1], 2 * $before[2]]);
    check("... map B's notes say so", (int) q($db, "SELECT COUNT(*) n FROM comments WHERE maskID = ? AND comment LIKE '%Bravo Chain%'", [$mask])[0]['n'], $before[2]);
    check('one hole HOME - J2, not two', holesBetween($db, $mask, HOME, J2), 1);
    check('each link keeps its own mapping', [mapped($db, $A['linkID'], 'hole') > 0, mapped($db, $A['linkID'], 'hole') === mapped($db, $B['linkID'], 'hole')], [true, true]);
    check('each link keeps its own status', array_column(q($db, 'SELECT mapName FROM fork_wanderer_maps WHERE maskID = ? ORDER BY linkID', [$mask]), 'mapName'), ['Alpha Chain', 'Bravo Chain', '']);

    // W marks: each mark says which map it is from (the first link's when both have it)
    $marks = wanderer_marks($db, $mask);
    check('marks list both import maps in Mask Admin order (not the push one)', array_column($marks['maps'], 'map'), ['Alpha Chain', 'Bravo Chain']);
    $s = (array) $marks['s'];
    $l = (array) $marks['l'];
    check('every mark has its map', [count($s) > 0, count($l) === count($s), array_values(array_unique(array_values($l)))], [true, true, [0]]);

    // ---- relay: the push link sends what the import links brought in ----
    $rc = wanderer_push_mask($db, $C, 'requested');
    check('map C: the chain went out', [$rc['ok'], $rc['counts']['created'] > 0, $rc['counts']['errors']], [true, true, 0]);
    check('the imported hole is on map C', [wconn($maps['map-c'], HOME, J2) !== null, wconn($maps['map-c'], J2, LOW) !== null], [true, true]);

    // ---- union: a hole one map loses stays while the other still has it ----
    removeHole($maps['map-a'], J2, LOW);
    wanderer_sync_mask($db, link_of($db, $mask, 'map-a'));
    $ra = wanderer_sync_mask($db, link_of($db, $mask, 'map-a'));
    check('gone from map A, still on map B: stays in Tripwire', [$ra['ok'], holesBetween($db, $mask, J2, LOW)], [true, 1]);
    check('map A lets go of it', (int) q($db, "SELECT COUNT(*) n FROM fork_wanderer_objects WHERE linkID = ? AND wandererKey = 'c0000000-0000-4000-8000-000000000002'", [$A['linkID']])[0]['n'], 0);
    check('map B still has it', (int) q($db, "SELECT COUNT(*) n FROM fork_wanderer_objects WHERE linkID = ? AND wandererKey = 'c0000000-0000-4000-8000-000000000002'", [$B['linkID']])[0]['n'], 1);
    $marks = wanderer_marks($db, $mask);
    $hole = q($db, 'SELECT w.initialID, w.secondaryID FROM wormholes w JOIN signatures s ON s.id = w.initialID WHERE w.maskID = ? AND s.systemID IN (?, ?) AND (SELECT systemID FROM signatures WHERE id = w.secondaryID) IN (?, ?)', [$mask, J2, LOW, J2, LOW])[0];
    $mi = (array) $marks['l'];
    check("its W now says map B's name", [array_column($marks['maps'], 'map'), $marks['maps'][$mi[(int) $hole['initialID']] ?? $mi[(int) $hole['secondaryID']]]['map'] ?? null],
        [['Alpha Chain', 'Bravo Chain'], 'Bravo Chain']);

    removeHole($maps['map-b'], J2, LOW);
    wanderer_sync_mask($db, link_of($db, $mask, 'map-b'));
    $rb = wanderer_sync_mask($db, link_of($db, $mask, 'map-b'));
    check('gone from both maps: removed from Tripwire', [$rb['ok'], $rb['counts']['removed'] > 0, holesBetween($db, $mask, J2, LOW)], [true, true, 0]);
    $writes = [];
    $rc = wanderer_push_mask($db, link_of($db, $mask, 'map-c'), 'requested');
    check('the push link relays the removal to map C', [$rc['ok'], $rc['counts']['removed'] > 0, wconn($maps['map-c'], J2, LOW)], [true, true, null]);
    check('... and only to map C', array_values(array_filter($writes, function ($w) { return strpos($w, 'map-c ') !== 0; })), []);

    // ---- Disconnect > remove what the sync created: not what another map still has ----
    $removed = wanderer_remove_created($db, $mask, (int) $A['linkID']);
    check('remove what map A created: the hole map B has stays', [holesBetween($db, $mask, HOME, J2), $removed >= 0], [1, true]);

    // ---- a both-ways link's copy it only has because its own push sent it doesn't keep an object ----
    $hole1 = q($db, "SELECT ids FROM fork_wanderer_objects WHERE linkID = ? AND kind = 'hole' AND wandererKey = 'c0000000-0000-4000-8000-000000000001'", [$B['linkID']])[0]['ids'];
    $row = ['kind' => 'hole', 'ids' => array_map('intval', explode(',', $hole1))];
    check('map B (import) keeps the hole for map A', wanderer_kept_by_other($db, $mask, $A['linkID'], $row), true);
    $db->prepare("UPDATE fork_wanderer_maps SET direction = 'both' WHERE linkID = ?")->execute([$B['linkID']]);
    wanderer_push_save($db, (int) $B['linkID'], 'conn', HOME . ':' . J2, ['origin' => 'created', 'wandererID' => 'c0000000-0000-4000-8000-000000000001']);
    check("... not when map B has it only because its own push sent it there", wanderer_kept_by_other($db, $mask, $A['linkID'], $row), false);
    wanderer_push_save($db, (int) $B['linkID'], 'conn', HOME . ':' . J2, ['origin' => 'adopted']);
    check('... again when the push found it on map B', wanderer_kept_by_other($db, $mask, $A['linkID'], $row), true);
    $db->prepare('UPDATE fork_wanderer_maps SET enabled = 0 WHERE linkID = ?')->execute([$B['linkID']]);
    check('... not while map B is paused', wanderer_kept_by_other($db, $mask, $A['linkID'], $row), false);
    check('... nor for another mask', wanderer_kept_by_other($db, '999990099.0', $A['linkID'], $row), false);

    // ---- matched across kinds: a signature one map has as a plain signature and another as a hole's side ----
    $db->prepare('UPDATE fork_wanderer_maps SET enabled = 1 WHERE linkID = ?')->execute([$B['linkID']]);
    $ids = $row['ids'];   // map B's hole HOME - J2: [wormhole, side, side]
    check("a plain signature map A loses stays while it is a side of map B's hole", wanderer_kept_by_other($db, $mask, $A['linkID'], ['kind' => 'sig', 'ids' => [$ids[1]]]), true);
    wanderer_save_mapping($db, (int) $B['linkID'], 'sig', 'plain-on-b', [$ids[2]], 'adopted', false, []);
    check("a hole map A loses stays while map B has one of its sides as a plain signature", wanderer_kept_by_other($db, $mask, $A['linkID'], ['kind' => 'whsig', 'ids' => [987654321, $ids[2], 0]]), true);
    check('... not another hole or signature', [wanderer_kept_by_other($db, $mask, $A['linkID'], ['kind' => 'sig', 'ids' => [987654321]]), wanderer_kept_by_other($db, $mask, $A['linkID'], ['kind' => 'hole', 'ids' => [987654321, 987654322, 0]])], [false, false]);
    $db->prepare('UPDATE fork_wanderer_objects SET missing = 1 WHERE linkID = ?')->execute([$B['linkID']]);
    check('... not what map B misses itself', wanderer_kept_by_other($db, $mask, $A['linkID'], ['kind' => 'sig', 'ids' => [$ids[1]]]), false);
    $db->prepare('UPDATE fork_wanderer_objects SET missing = 0 WHERE linkID = ?')->execute([$B['linkID']]);
    $db->prepare('UPDATE fork_wanderer_maps SET lastSuccessAt = UTC_TIMESTAMP() - INTERVAL 2 HOUR WHERE linkID = ?')->execute([$B['linkID']]);
    check('... nor while map B has not synced for over an hour (map gone, token revoked)', wanderer_kept_by_other($db, $mask, $A['linkID'], ['kind' => 'sig', 'ids' => [$ids[1]]]), false);
    $db->prepare('UPDATE fork_wanderer_maps SET lastSuccessAt = UTC_TIMESTAMP() WHERE linkID = ?')->execute([$B['linkID']]);

    // ---- a heal (a duplicate map A created) doesn't remove what map B keeps ----
    $healRow = ['kind' => 'hole', 'key' => 'heal-me', 'ids' => $ids, 'origin' => 'created', 'quiet' => false, 'dismissed' => false, 'state' => []];
    wanderer_save_mapping($db, (int) $A['linkID'], 'hole', 'heal-me', $ids, 'created', false, []);
    $c = wanderer_apply($db, $mask, (int) $A['linkID'], [['op' => 'delete', 'then' => 'delete', 'kind' => 'hole', 'key' => 'heal-me', 'row' => $healRow, 'heal' => true]]);
    check('heal: map B keeps it, map A lets go', [$c['removed'], holesBetween($db, $mask, HOME, J2), (int) q($db, "SELECT COUNT(*) n FROM fork_wanderer_objects WHERE linkID = ? AND wandererKey = 'heal-me'", [$A['linkID']])[0]['n']], [0, 1, 0]);
} catch (Throwable $e) {
    $failures++;
    fwrite(STDERR, 'ERROR ' . get_class($e) . ': ' . $e->getMessage() . ' at ' . $e->getFile() . ':' . $e->getLine() . "\n");
} finally {
    cleanup($db, $mask);
}

if ($failures) {
    fwrite(STDERR, "log:\n  " . implode("\n  ", $logged) . "\n$failures of $count checks failed\n");
    exit(1);
}
echo "OK: $count checks\n";
