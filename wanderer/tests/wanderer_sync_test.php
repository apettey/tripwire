<?php
// Fork-owned: Wanderer map sync runs against the dev database (wanderer/sync.php, apply.php), with the requests answered
// from the fake map (docker/dev/wanderer-fixtures/map.json) instead of the network. Covers: the quiet first import,
// adopting a bare automapper hole and a hand-scanned signature instead of duplicating them, a Tripwire-native signature
// surviving every run, Wanderer changes (EOL, new signature, deleted connection), a synced signature deleted in Tripwire
// staying deleted, failures with backoff, and Disconnect > remove what the sync created. Own test mask; cleans up.
//   docker compose -f docker-compose.dev.yml exec -T app php wanderer/tests/wanderer_sync_test.php
if (php_sapi_name() !== 'cli') { http_response_code(404); exit(); }

chdir(__DIR__ . '/../..');
require_once('config.php');
require_once(__DIR__ . '/../sync.php');

$mask = '999990041.0';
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
    foreach (['wormholes', 'signatures', 'comments', 'fork_wanderer_objects', 'fork_wanderer_maps', 'fork_structures', 'discord_sent', 'fork_audit_log'] as $t) {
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
function sig(PDO $db, $mask, $signatureID) { return q($db, 'SELECT * FROM signatures WHERE maskID = ? AND signatureID = ?', [$mask, $signatureID])[0] ?? null; }
function holeOf(PDO $db, $sigRowID) { return q($db, 'SELECT * FROM wormholes WHERE initialID = ? OR secondaryID = ?', [$sigRowID, $sigRowID])[0] ?? null; }
function linkRow(PDO $db, $mask) { return q($db, 'SELECT * FROM fork_wanderer_maps WHERE maskID = ?', [$mask])[0]; }
// A pilot's change through Tripwire's own functions, so the audit log records it as theirs (Tripwire's MySQL events don't)
function asPilot($mask, callable $fn) {
    $saved = $_SESSION ?? null;
    $_SESSION = ['mask' => $mask, 'characterID' => 990201, 'characterName' => 'Scout', 'userID' => 0];
    try { return $fn(); } finally { $_SESSION = $saved; }
}
function pilotDeletes(PDO $db, $mask, $sigRowID) {
    asPilot($mask, function () use ($db, $sigRowID) { [$ok, $s] = fetchSignature((int) $sigRowID, $db); if ($ok) removeSignature($s, $db); });
}
function pilotSetsLife(PDO $db, $mask, $wormholeID, $life) {
    asPilot($mask, function () use ($db, $wormholeID, $life) { [$ok, $w] = fetchWormhole((int) $wormholeID, $db); if ($ok) { $w->life = $life; updateWormhole($w, $db); } });
}

// The fake map, served through the transport hook
$F = fixture();
$apiStatus = 200;
$broken = '';   // '' | 'badsigs' ({} for signatures) | 'nosystems' | 'nosigs' ([] for signatures)
wanderer_resolver(function ($host) { return ['203.0.113.20']; });
wanderer_transport(function ($url, $headers, $pin) use (&$F, &$apiStatus, &$broken) {
    if (!in_array('Authorization: Bearer ' . $F['token'], $headers, true)) return [401, '{"error":"Unauthorized (invalid token for map)"}', null];
    if ($apiStatus !== 200) return [$apiStatus, $apiStatus === 401 ? 'Unauthorized (map subscription not active)' : '{}', null];
    $visible = array_values(array_filter($F['systems'], function ($s) { return $s['visible']; }));
    $on = array_column($visible, 'solar_system_id');
    $path = parse_url($url, PHP_URL_PATH);
    if ($broken === 'nosystems' && substr($path, -8) === '/systems') return [200, '{"data":{"systems":[],"connections":[]}}', null];
    if ($broken === 'badsigs' && substr($path, -11) === '/signatures') return [200, '{}', null];
    if ($broken === 'nosigs' && substr($path, -11) === '/signatures') return [200, '{"data":[]}', null];
    if (substr($path, -8) === '/systems') return [200, json_encode(['data' => ['systems' => $visible, 'connections' => $F['connections']]]), null];
    if (substr($path, -11) === '/signatures') return [200, json_encode(['data' => array_values(array_filter($F['signatures'], function ($s) use ($on) { return !$s['deleted'] && in_array($s['solar_system_id'], $on, true); }))]), null];
    if (substr($path, -11) === '/structures') return [200, json_encode(['data' => $F['structures']]), null];
    if (substr($path, -7) === '/export') return [200, json_encode(['data' => ['map' => $F['map']]]), null];
    return [404, '{}', null];
});
$silent = [];
wanderer_log_sink(function ($m) use (&$silent) { $silent[] = $m; });

$db = connect();
wanderer_ensure_schema($db);
cleanup($db, $mask);
try {
    // Tripwire before the link: a native combat site, a bare automapper hole J115405 -> J105443, GHI-789 scanned by hand
    $ins = $db->prepare('INSERT INTO signatures (signatureID, systemID, type, name, lifeTime, lifeLeft, lifeLength, createdByID, createdByName, modifiedByID, modifiedByName, modifiedTime, maskID)
        VALUES (?, ?, ?, ?, NOW(), NOW() + INTERVAL 1 DAY, 86400, 990201, "Scout", 990201, "Scout", NOW(), ?)');
    $ins->execute(['qqq111', 31002238, 'combat', 'Sansha Hideaway', $mask]);
    $native = (int) $db->lastInsertId();
    $ins->execute([null, 31002238, 'wormhole', null, $mask]);
    $bareA = (int) $db->lastInsertId();
    $ins->execute([null, 31000007, 'wormhole', null, $mask]);
    $bareB = (int) $db->lastInsertId();
    $db->prepare('INSERT INTO wormholes (initialID, secondaryID, type, parent, life, mass, maskID) VALUES (?, ?, NULL, "initial", "stable", "stable", ?)')->execute([$bareA, $bareB, $mask]);
    $bareHole = (int) $db->lastInsertId();
    $ins->execute(['ghi789', 31002238, 'unknown', null, $mask]);
    $handSite = (int) $db->lastInsertId();

    $db->prepare('INSERT INTO fork_wanderer_maps (maskID, baseUrl, mapSlug, token, tokenHint, intervalMin, enabled, live, updatedAt) VALUES (?, ?, ?, ?, ?, 2, 1, 0, UTC_TIMESTAMP())')
        ->execute([$mask, 'https://wanderer.test', 'otherworld-chain', wanderer_seal($F['token']), '1234']);

    // ---- first import ----
    $r = wanderer_sync_mask($db, linkRow($db, $mask), 'requested');
    check('first run ok', $r['ok'], true);
    $c = $r['counts'];
    check('first run counts', [$c['created'], $c['adopted'], $c['removed'], $c['errors'], $c['first']], [7, 2, 0, 0, true]);
    $link = linkRow($db, $mask);
    check('status saved', [$link['mapName'], $link['lastError'], (int) $link['failures'], $link['firstImportAt'] !== null, (int) $link['homeSystemID'], (int) $link['unconnected']],
        ['Otherworld Chain', '', 0, true, 31002238, 2]);
    check('token never in the status', strpos(json_encode(wanderer_public_state($link)), $F['token']), false);

    $abc = sig($db, $mask, 'abc123');
    $xyz = sig($db, $mask, 'xyz789');
    $h1 = holeOf($db, (int) $abc['id']);
    check('hole 1 created between both sigs', [$abc['systemID'], $xyz['systemID'], (int) $h1['initialID'] === (int) $abc['id'], (int) $h1['secondaryID'] === (int) $xyz['id'], $h1['type'], $h1['parent']],
        [31002238, 31000376, true, true, 'D383', 'initial']);
    check('author is the sync', [(int) $abc['createdByID'], $abc['createdByName'], $abc['type']], [0, 'Wanderer sync', 'wormhole']);
    $low = sig($db, $mask, 'low111');
    $h2 = holeOf($db, (int) $low['id']);
    $far = q($db, 'SELECT * FROM signatures WHERE id = ?', [(int) $h2['secondaryID']])[0];
    check('hole 2: far side unscanned in Amamake', [$far['systemID'], $far['signatureID'], $h2['type'], $h2['mass']], [30002537, null, 'A239', 'destab']);
    // the bare automapper hole is filled in, not duplicated
    $bare = q($db, 'SELECT * FROM wormholes WHERE id = ?', [$bareHole])[0] ?? null;
    check('bare hole adopted', [$bare !== null, $bare['type'] ?? null, $bare['life'] ?? null, (int) (sig($db, $mask, 'def456')['id'] ?? 0)], [true, 'N062', 'critical', $bareA]);
    check('no duplicate J115405-J105443 hole', count(q($db, 'SELECT w.id FROM wormholes w JOIN signatures a ON a.id = w.initialID JOIN signatures b ON b.id = w.secondaryID
        WHERE w.maskID = ? AND ((a.systemID = 31002238 AND b.systemID = 31000007) OR (a.systemID = 31000007 AND b.systemID = 31002238))', [$mask])), 1);
    $hs = q($db, 'SELECT * FROM signatures WHERE id = ?', [$handSite])[0];
    check('hand-scanned site adopted and filled in', [$hs['type'], $hs['name'], $hs['createdByName']], ['data', 'Unsecured Perimeter Information Center', 'Scout']);
    check('native sig untouched', q($db, 'SELECT signatureID, type, name, modifiedByName FROM signatures WHERE id = ?', [$native])[0],
        ['signatureID' => 'qqq111', 'type' => 'combat', 'name' => 'Sansha Hideaway', 'modifiedByName' => 'Scout']);
    $mno = sig($db, $mask, 'mno345');
    $mnoHole = holeOf($db, (int) $mno['id']);
    $mnoFar = q($db, 'SELECT systemID FROM signatures WHERE id = ?', [(int) $mnoHole['secondaryID']])[0];
    check('unlinked K162 from null-sec', [$mnoHole['type'], $mnoHole['parent'], $mnoHole['life'], (int) $mnoFar['systemID']], ['????', 'secondary', 'critical', 0]);
    check('anomaly not imported', sig($db, $mask, 'aaa001'), null);
    check('deleted sig not imported', sig($db, $mask, 'old999'), null);
    $notes = q($db, 'SELECT systemID, comment, createdByName FROM comments WHERE maskID = ? ORDER BY systemID', [$mask]);
    check('two system notes', array_map(function ($n) { return [(int) $n['systemID'], $n['createdByName']]; }, $notes), [[31000376, 'Wanderer sync'], [31002238, 'Wanderer sync']]);
    check('note escaped', strpos($notes[0]['comment'], '&lt;b&gt;careful') !== false, true);
    $st = q($db, 'SELECT name, typeID, ownerID, state, note, updatedBy FROM fork_structures WHERE maskID = ?', [$mask]);
    check('structure', [count($st), $st[0]['name'] ?? null, (int) ($st[0]['typeID'] ?? 0), $st[0]['state'] ?? null, strpos($st[0]['note'] ?? '', 'From Wanderer') === 0], [1, 'Otherworld HQ', 35832, 'online', true]);
    $quiet = q($db, 'SELECT COUNT(*) n FROM discord_sent WHERE maskID = ? AND kind = "chole"', [$mask])[0]['n'] ?? 0;
    check('first import quiet for Discord (2 holes, 1 wormhole sig)', (int) $quiet, 3);
    $marks = wanderer_marks($db, $mask);
    $s = (array) $marks['s'];
    check('marks', [$marks['map'], $s[(int) $abc['id']] ?? null, $s[$handSite] ?? null, $s[$bareA] ?? null, isset($s[$native])], ['Otherworld Chain', 3, 2, 2, false]);

    // ---- second run, nothing changed: nothing written ----
    $before = q($db, 'SELECT MAX(modifiedTime) t, COUNT(*) n FROM signatures WHERE maskID = ?', [$mask])[0];
    $r = wanderer_sync_mask($db, linkRow($db, $mask), 'interval');
    check('unchanged run', [$r['counts']['created'], $r['counts']['updated'], $r['counts']['removed'], $r['counts']['adopted'], $r['counts']['first']], [0, 0, 0, 0, false]);
    check('nothing rewritten', q($db, 'SELECT MAX(modifiedTime) t, COUNT(*) n FROM signatures WHERE maskID = ?', [$mask])[0], $before);

    // ---- chain names: Wanderer's temporary names come in as the names of the holes' sides ----
    $abcName = function () use ($db, $mask) { return sig($db, $mask, 'abc123')['name']; };
    $setTemp = function ($id, $name) use (&$F) { foreach ($F['systems'] as &$sy) if ($sy['solar_system_id'] === $id) $sy['temporary_name'] = $name; unset($sy); };
    check("names: J160941's temporary name on the side of the hole that leads to it; the return side none", [$abcName(), sig($db, $mask, 'xyz789')['name']], ['C2 west', null]);
    $setTemp(31000376, 'Alpha');
    wanderer_sync_mask($db, linkRow($db, $mask), 'event');
    check('names: renamed in Wanderer: comes in', $abcName(), 'Alpha');
    $db->prepare('UPDATE signatures SET name = "Mine" WHERE maskID = ? AND signatureID = "abc123"')->execute([$mask]);
    $setTemp(31000376, null);
    wanderer_sync_mask($db, linkRow($db, $mask), 'event');
    check('names: cleared in Wanderer: a name typed in Tripwire stays', $abcName(), 'Mine');
    $setTemp(31000376, 'C2 west');
    wanderer_sync_mask($db, linkRow($db, $mask), 'event');
    check('names: named again in Wanderer: a change, so it comes in', $abcName(), 'C2 west');
    $r = wanderer_sync_mask($db, linkRow($db, $mask), 'interval');
    check('names: then quiet', [$r['counts']['created'], $r['counts']['updated'], $r['counts']['removed']], [0, 0, 0]);

    // ---- Wanderer changes: hole 1 EOL, a new relic site, hole 2 deleted ----
    $F['connections'][0]['time_status'] = 1;
    array_splice($F['connections'], 1, 1);
    foreach ($F['signatures'] as &$sg) if ($sg['eve_id'] === 'LOW-111') $sg['deleted'] = true;
    unset($sg);
    $F['signatures'][] = ['id' => 'new-relic', 'solar_system_id' => 31002238, 'eve_id' => 'REL-555', 'name' => 'Ruined Sansha Temple', 'type' => null, 'linked_system_id' => null,
        'kind' => 'Cosmic Signature', 'group' => 'Relic Site', 'custom_info' => null, 'deleted' => false, 'inserted_at' => gmdate('Y-m-d\TH:i:s\Z')];
    $r = wanderer_sync_mask($db, linkRow($db, $mask), 'event');
    check('changes run (hole 2 missed once, kept)', [$r['counts']['created'], $r['counts']['updated'], $r['counts']['removed'], $r['counts']['missing'], sig($db, $mask, 'low111') !== null], [1, 1, 0, 1, true]);
    $r = wanderer_sync_mask($db, linkRow($db, $mask), 'interval');
    check('next run: hole 2 removed', [$r['counts']['removed'], $r['counts']['missing']], [1, 0]);
    check('hole 1 now EOL', holeOf($db, (int) $abc['id'])['life'], 'critical');
    check('EOL life left about 1 h', abs(strtotime(sig($db, $mask, 'abc123')['lifeLeft']) - (time() + 3600)) < 120, true);
    check('relic added', [sig($db, $mask, 'rel555')['type'] ?? null, sig($db, $mask, 'rel555')['name'] ?? null], ['relic', 'Ruined Sansha Temple']);
    check('hole 2 gone', [sig($db, $mask, 'low111'), q($db, 'SELECT id FROM wormholes WHERE id = ?', [(int) $h2['id']])], [null, []]);
    check('new hole not quiet', ((array) wanderer_marks($db, $mask)['s'])[(int) sig($db, $mask, 'rel555')['id']] ?? null, 1);
    check('native sig still there', sig($db, $mask, 'qqq111')['name'], 'Sansha Hideaway');

    // ---- Wanderer is the source of truth for the life of synced holes and sites ----
    $leftOf = function ($signatureID) use ($db, $mask) { return strtotime(sig($db, $mask, $signatureID)['lifeLeft']) - time(); };
    check('hole 3 (4h in Wanderer) within its band, clear of the clean-up', $leftOf('def456') <= 4 * 3600 + 60 && $leftOf('def456') >= WANDERER_KEEP_ALIVE - 8640 - 60, true);
    // Tripwire's clean-up as it would run 20 minutes from now (wormholeClean / signatureClean, NOW() shifted)
    $clean = function () use ($db, $mask) {
        $db->prepare("DELETE FROM signatures WHERE maskID = ? AND lifeLeft < NOW() + INTERVAL 20 MINUTE - INTERVAL 0.1 * lifeLength SECOND AND lifeLength <> 0 AND type = 'wormhole'")->execute([$mask]);
        $db->prepare("DELETE FROM signatures WHERE maskID = ? AND lifeLeft < NOW() + INTERVAL 20 MINUTE AND lifeLength <> '0' AND type <> 'wormhole'")->execute([$mask]);
        $db->prepare('DELETE FROM wormholes WHERE maskID = ? AND (NOT EXISTS (SELECT 1 FROM signatures s WHERE s.id = wormholes.secondaryID) OR NOT EXISTS (SELECT 1 FROM signatures s WHERE s.id = wormholes.initialID))')->execute([$mask]);
    };
    // the synced hole 1 and a synced site ran out in Tripwire's eyes; a Tripwire-native hole too
    $h1now = holeOf($db, (int) sig($db, $mask, 'abc123')['id']);
    $past = function ($id) use ($db) { $db->prepare('UPDATE signatures SET lifeLeft = NOW() - INTERVAL 0.1 * lifeLength SECOND + INTERVAL 5 MINUTE WHERE id = ?')->execute([$id]); };
    $past((int) $h1now['initialID']); $past((int) $h1now['secondaryID']);
    $db->prepare('UPDATE signatures SET lifeLeft = NOW() + INTERVAL 5 MINUTE WHERE id = ?')->execute([(int) sig($db, $mask, 'rel555')['id']]);
    $ins->execute(['nat111', 31002238, 'wormhole', null, $mask]);
    $natA = (int) $db->lastInsertId();
    $ins->execute([null, 31000007, 'wormhole', null, $mask]);
    $natB = (int) $db->lastInsertId();
    $db->prepare('INSERT INTO wormholes (initialID, secondaryID, type, parent, life, mass, maskID) VALUES (?, ?, "????", "initial", "stable", "stable", ?)')->execute([$natA, $natB, $mask]);
    $past($natA); $past($natB);
    $r = wanderer_sync_mask($db, linkRow($db, $mask), 'interval');
    check('kept alive: both sides of hole 1 and the site', [$r['counts']['keptAlive'], $r['counts']['created'], $r['counts']['updated']], [3, 0, 0]);
    $clean();
    check('Tripwire clean-up ran, the hole is still in Wanderer: still on the map', [sig($db, $mask, 'abc123') !== null, holeOf($db, (int) sig($db, $mask, 'abc123')['id']) !== null, sig($db, $mask, 'rel555') !== null], [true, true, true]);
    check('a Tripwire-native hole expires as always', [sig($db, $mask, 'nat111'), q($db, 'SELECT id FROM signatures WHERE id = ?', [$natB])], [null, []]);
    // hole 1 is EOL: kept clear of the clean-up (10% of 24 h after lifeLeft), but still past 0 (EOL), not pushed to <4h
    check('kept alive: EOL hole clear of the clean-up, still EOL, both sides alike', [abs($leftOf('abc123') - (WANDERER_KEEP_PUSH - 8640)) < 120, $leftOf('abc123') <= 0,
        sig($db, $mask, 'abc123')['lifeLeft'] === sig($db, $mask, 'xyz789')['lifeLeft']], [true, true, true]);

    // ---- a synced site deleted in Tripwire stays deleted ----
    pilotDeletes($db, $mask, (int) sig($db, $mask, 'jkl012')['id']);
    $r = wanderer_sync_mask($db, linkRow($db, $mask), 'interval');
    check('dismissed, not recreated', [sig($db, $mask, 'jkl012'), $r['counts']['dismissed'], $r['counts']['created']], [null, 1, 0]);
    $r = wanderer_sync_mask($db, linkRow($db, $mask), 'interval');
    check('still not recreated', [sig($db, $mask, 'jkl012'), $r['counts']['created']], [null, 0]);

    // ---- a user's edit of a synced value: kept until Wanderer changes that value ----
    $db->prepare('UPDATE signatures SET name = "My own name" WHERE id = ?')->execute([(int) sig($db, $mask, 'rel555')['id']]);
    wanderer_sync_mask($db, linkRow($db, $mask), 'interval');
    check('user edit kept', sig($db, $mask, 'rel555')['name'], 'My own name');

    // ---- broken answers never remove anything ----
    $countAll = function () use ($db, $mask) { return (int) q($db, 'SELECT COUNT(*) n FROM signatures WHERE maskID = ?', [$mask])[0]['n']; };
    $all = $countAll();
    $broken = 'badsigs';
    $r = wanderer_sync_mask($db, linkRow($db, $mask), 'interval');
    check('signatures not a list: failed run', [$r['ok'], linkRow($db, $mask)['lastError'], $countAll()], [false, 'Signatures: the answer has no signature list', $all]);
    $broken = 'nosystems';
    for ($i = 0; $i < 2; $i++) $r = wanderer_sync_mask($db, linkRow($db, $mask), 'interval');
    check('no systems twice: nothing removed', [$r['ok'], $r['counts']['removed'], $r['counts']['missing'], $countAll(), strpos(linkRow($db, $mask)['lastError'], 'Wanderer returned no systems') === 0], [true, 0, 0, $all, true]);
    $broken = 'nosigs';
    for ($i = 0; $i < 2; $i++) $r = wanderer_sync_mask($db, linkRow($db, $mask), 'interval');
    $stored = json_decode(linkRow($db, $mask)['lastCounts'], true);
    check('no signatures twice: held (and counted), nothing removed', [$r['counts']['removed'], $r['counts']['missing'] > 0, $countAll(), $stored['held']['why'] ?? null, ($stored['held']['count'] ?? 0) > 0, linkRow($db, $mask)['lastError']],
        [0, true, $all, 'sigs', true, '']);
    check('held text says when', strpos(wanderer_held_text($stored['held']), 'removed on their own after 3 syncs and 15 minutes (from ') !== false, true);
    $r = wanderer_sync_mask($db, linkRow($db, $mask), 'requested');
    check('Sync now never approves a hold', [$r['counts']['removed'], $countAll(), isset($r['counts']['held'])], [0, $all, true]);
    $db->prepare('UPDATE fork_wanderer_maps SET removeHeld = ?, requestedAt = UTC_TIMESTAMP() WHERE maskID = ?')->execute([(int) $r['counts']['held']['count'] - 1, $mask]);
    $r = wanderer_sync_mask($db, linkRow($db, $mask), 'requested');
    check('approval for fewer than are held: still held, approval used up', [$r['counts']['removed'], $countAll(), linkRow($db, $mask)['removeHeld'], linkRow($db, $mask)['requestedAt']], [0, $all, null, null]);
    check('hole types kept without signatures', holeOf($db, (int) $abc['id'])['type'], 'D383');
    $broken = '';
    $r = wanderer_sync_mask($db, linkRow($db, $mask), 'interval');
    check('good answer again: all there, no problem', [$r['counts']['removed'], $countAll(), linkRow($db, $mask)['lastError'], holeOf($db, (int) $abc['id'])['type']], [0, $all, '', 'D383']);

    // ---- a wormhole signature's class changes in Wanderer: the far side follows (to Thera and back), unless a user changed it ----
    $setK162 = function ($type) use (&$F) { foreach ($F['signatures'] as &$sg) if ($sg['eve_id'] === 'MNO-345') $sg['custom_info'] = json_encode(['k162Type' => $type, 'time_status' => 1]); };
    $farOf = function () use ($db, $mask) { $h = holeOf($db, (int) sig($db, $mask, 'mno345')['id']); return (int) q($db, 'SELECT systemID FROM signatures WHERE id = ?', [(int) $h['secondaryID']])[0]['systemID']; };
    $setK162('thera');
    wanderer_sync_mask($db, linkRow($db, $mask), 'interval');
    check('far side: Thera', $farOf(), 31000005);
    $setK162('c3');
    wanderer_sync_mask($db, linkRow($db, $mask), 'interval');
    check('far side: from Thera to a C3', $farOf(), 5);
    $h = holeOf($db, (int) sig($db, $mask, 'mno345')['id']);
    $db->prepare('UPDATE signatures SET systemID = 30000142 WHERE id = ?')->execute([(int) $h['secondaryID']]);   // a scout went through: Jita
    $setK162('ls');
    wanderer_sync_mask($db, linkRow($db, $mask), 'interval');
    check("far side a user set stays", $farOf(), 30000142);

    // ---- "Sync now" survives a busy mask; a run never writes for a link that changed ----
    $db->prepare('UPDATE fork_wanderer_maps SET requestedAt = UTC_TIMESTAMP() WHERE maskID = ?')->execute([$mask]);
    $other = connect();
    $other->query("SELECT GET_LOCK(CONCAT(LEFT(DATABASE(), 40), '.wanderer.$mask'), 0)");
    $r = wanderer_sync_mask($db, linkRow($db, $mask), 'requested');
    check('busy: Sync now kept', [$r['ok'], !empty($r['busy']), linkRow($db, $mask)['requestedAt'] !== null], [false, true, true]);
    $other->query("SELECT RELEASE_LOCK(CONCAT(LEFT(DATABASE(), 40), '.wanderer.$mask'))");
    $r = wanderer_sync_mask($db, linkRow($db, $mask), 'requested');
    check('runs: Sync now done', [$r['ok'], linkRow($db, $mask)['requestedAt']], [true, null]);
    $stale = linkRow($db, $mask);
    $db->prepare('UPDATE fork_wanderer_maps SET mapSlug = "another-map" WHERE maskID = ?')->execute([$mask]);
    $before = q($db, 'SELECT COUNT(*) n, MAX(updatedAt) t FROM fork_wanderer_objects WHERE linkID IN (SELECT linkID FROM fork_wanderer_maps WHERE maskID = ?)', [$mask])[0];
    $r = wanderer_sync_mask($db, $stale, 'interval');
    check('link changed meanwhile: no run', [$r['ok'], !empty($r['busy']), q($db, 'SELECT COUNT(*) n, MAX(updatedAt) t FROM fork_wanderer_objects WHERE linkID IN (SELECT linkID FROM fork_wanderer_maps WHERE maskID = ?)', [$mask])[0]], [false, true, $before]);
    $db->prepare('UPDATE fork_wanderer_maps SET mapSlug = "otherworld-chain" WHERE maskID = ?')->execute([$mask]);

    // ---- a scout's plain signature becomes the far side of a synced hole (no second row with that ID) ----
    $ins->execute(['zzz999', 31000007, 'unknown', null, $mask]);
    $scouted = (int) $db->lastInsertId();
    $db->prepare('UPDATE signatures SET name = "!B" WHERE id = ?')->execute([$bareB]);   // a pilot's name on that side
    foreach ($F['signatures'] as &$sg) if ($sg['eve_id'] === 'DEF-456') $sg['linked_system_id'] = 31000007;
    unset($sg);
    $F['signatures'][] = ['id' => 'far-def', 'solar_system_id' => 31000007, 'eve_id' => 'ZZZ-999', 'name' => null, 'type' => 'K162', 'linked_system_id' => 31002238,
        'kind' => 'Cosmic Signature', 'group' => 'Wormhole', 'custom_info' => null, 'deleted' => false, 'inserted_at' => gmdate('Y-m-d\TH:i:s\Z')];
    $r = wanderer_sync_mask($db, linkRow($db, $mask), 'interval');
    $bareNow = q($db, 'SELECT * FROM wormholes WHERE id = ?', [$bareHole])[0];
    check('plain sig absorbed as the far side', [$r['counts']['errors'], count(q($db, 'SELECT id FROM signatures WHERE maskID = ? AND signatureID = "zzz999"', [$mask])),
        in_array($scouted, [(int) $bareNow['initialID'], (int) $bareNow['secondaryID']], true), q($db, 'SELECT id FROM signatures WHERE id = ?', [$bareB]), sig($db, $mask, 'zzz999')['type']],
        [0, 1, true, [], 'wormhole']);
    check("plain sig absorbed: the side's name goes with it", sig($db, $mask, 'zzz999')['name'], '!B');

    // ---- keep-alive doesn't rewrite on every run (each write reloads every browser's signature list) ----
    $snapRows = function () use ($db, $mask) { return q($db, 'SELECT id, lifeLeft, modifiedTime FROM signatures WHERE maskID = ? ORDER BY id', [$mask]); };
    wanderer_sync_mask($db, linkRow($db, $mask), 'interval');
    $before = $snapRows();
    sleep(1);
    $r = wanderer_sync_mask($db, linkRow($db, $mask), 'interval');
    check('second run: nothing rewritten', [$r['counts']['keptAlive'], $r['counts']['updated'], $snapRows() === $before], [0, 0, true]);

    // ---- life left: a reset in Wanderer extends it; a step-down or an adoption never outlives Tripwire's ----
    $hole1 = function () use ($db, $mask) { return holeOf($db, (int) sig($db, $mask, 'abc123')['id']); };
    $setConn = function ($id, $ts) use (&$F) { foreach ($F['connections'] as &$cn) if ($cn['id'] === $id) $cn['time_status'] = $ts; };
    $setConn('c0000000-0000-4000-8000-000000000001', 5);   // EOL (Wanderer's) -> reset to 24h in Wanderer
    wanderer_sync_mask($db, linkRow($db, $mask), 'interval');
    check('reset to 24h in Wanderer: extended', [$hole1()['life'], abs($leftOf('abc123') - 24 * 3600) < 120], ['stable', true]);
    pilotSetsLife($db, $mask, (int) $hole1()['id'], 'critical');   // a pilot marks it EOL
    $db->prepare('UPDATE signatures SET lifeLeft = NOW() + INTERVAL 1 HOUR WHERE id IN (?, ?)')->execute([(int) $hole1()['initialID'], (int) $hole1()['secondaryID']]);
    $setConn('c0000000-0000-4000-8000-000000000001', 4);   // Wanderer's own step-down 24h -> 16h
    $r = wanderer_sync_mask($db, linkRow($db, $mask), 'interval');
    check("pilot's EOL survives Wanderer's step-down", [$r['counts']['updated'], $hole1()['life'], $leftOf('abc123') <= 3600 + 60], [1, 'critical', true]);
    $setConn('c0000000-0000-4000-8000-000000000001', 6);   // even a status increase: Tripwire critical, Wanderer never said so
    wanderer_sync_mask($db, linkRow($db, $mask), 'interval');
    check("pilot's EOL survives a status increase too", [$hole1()['life'], $leftOf('abc123') <= 3600 + 60], ['critical', true]);
    // adopting a hole a pilot already marked EOL (Wanderer says 24h): keeps its hour
    $ins->execute([null, 31000376, 'wormhole', null, $mask]);
    $eolA = (int) $db->lastInsertId();
    $ins->execute([null, 30002537, 'wormhole', null, $mask]);
    $eolB = (int) $db->lastInsertId();
    $db->prepare('UPDATE signatures SET lifeLeft = NOW() + INTERVAL 50 MINUTE WHERE id IN (?, ?)')->execute([$eolA, $eolB]);
    $db->prepare('INSERT INTO wormholes (initialID, secondaryID, type, parent, life, mass, maskID) VALUES (?, ?, NULL, "initial", "critical", "stable", ?)')->execute([$eolA, $eolB, $mask]);
    $eolHole = (int) $db->lastInsertId();
    $F['connections'][] = ['id' => 'c-adopt-eol', 'map_id' => $F['map']['id'], 'solar_system_source' => 31000376, 'solar_system_target' => 30002537, 'mass_status' => 0, 'time_status' => 5,
        'ship_size_type' => 2, 'type' => 0, 'wormhole_type' => null, 'locked' => false, 'inserted_at' => gmdate('Y-m-d\TH:i:s\Z'), 'updated_at' => gmdate('Y-m-d\TH:i:s\Z')];
    $r = wanderer_sync_mask($db, linkRow($db, $mask), 'interval');
    $eolLeft = strtotime(q($db, 'SELECT lifeLeft FROM signatures WHERE id = ?', [$eolA])[0]['lifeLeft']) - time();
    check('adopted EOL hole keeps its life', [$r['counts']['adopted'], q($db, 'SELECT life FROM wormholes WHERE id = ?', [$eolHole])[0]['life'], $eolLeft <= 50 * 60 + 60], [1, 'critical', true]);

    // ---- gone from Tripwire: expired there (Wanderer outage) comes back quietly; a user's delete stays ----
    $mk = q($db, 'SELECT wandererKey, expiresAt FROM fork_wanderer_objects WHERE linkID IN (SELECT linkID FROM fork_wanderer_maps WHERE maskID = ?) AND kind = "hole" AND wandererKey = "c0000000-0000-4000-8000-000000000001"', [$mask])[0];
    check('expiry remembered', $mk['expiresAt'] !== null && (int) $mk['expiresAt'] > time(), true);
    $old = $hole1();   // removed by Tripwire's clean-up (no audit entry) well before the expiry the sync recorded
    $db->prepare('DELETE FROM signatures WHERE id IN (?, ?)')->execute([(int) $old['initialID'], (int) $old['secondaryID']]);   // Tripwire's clean-up
    $db->prepare('DELETE FROM wormholes WHERE id = ?')->execute([(int) $old['id']]);
    $r = wanderer_sync_mask($db, linkRow($db, $mask), 'interval');
    $new = $hole1();
    $quietNew = (int) q($db, 'SELECT COUNT(*) n FROM discord_sent WHERE maskID = ? AND kind = "chole" AND ref = ?', [$mask, 'wh:' . (int) ($new['id'] ?? 0)])[0]['n'];
    check('expired in Tripwire, still in Wanderer: back, quietly', [$r['counts']['created'], $r['counts']['dismissed'], $new !== null, $quietNew, ((array) wanderer_marks($db, $mask)['s'])[(int) sig($db, $mask, 'abc123')['id']] ?? null], [1, 0, true, 1, 3]);
    $site = sig($db, $mask, 'rel555');
    pilotDeletes($db, $mask, (int) $site['id']);
    // no successful run until past the expiry the sync recorded: still the user's delete
    $db->prepare('UPDATE fork_wanderer_objects SET expiresAt = UNIX_TIMESTAMP() - 60 WHERE linkID IN (SELECT linkID FROM fork_wanderer_maps WHERE maskID = ?) AND kind = "sig" AND wandererKey = "new-relic"')->execute([$mask]);
    $r = wanderer_sync_mask($db, linkRow($db, $mask), 'interval');
    check("a user's delete stays (dismissed), even past the recorded expiry", [$r['counts']['dismissed'], $r['counts']['created'], sig($db, $mask, 'rel555')], [1, 0, null]);

    // ---- cleaned up during an outage while pilots mapped the hole again: adopted, not duplicated ----
    $old = $hole1();
    $db->prepare('DELETE FROM signatures WHERE id IN (?, ?)')->execute([(int) $old['initialID'], (int) $old['secondaryID']]);
    $db->prepare('DELETE FROM wormholes WHERE id = ?')->execute([(int) $old['id']]);
    $ins->execute([null, 31002238, 'wormhole', null, $mask]);
    $remA = (int) $db->lastInsertId();
    $ins->execute([null, 31000376, 'wormhole', null, $mask]);
    $remB = (int) $db->lastInsertId();
    $db->prepare('INSERT INTO wormholes (initialID, secondaryID, type, parent, life, mass, maskID) VALUES (?, ?, NULL, "initial", "stable", "stable", ?)')->execute([$remA, $remB, $mask]);
    $remHole = (int) $db->lastInsertId();
    $r = wanderer_sync_mask($db, linkRow($db, $mask), 'interval');
    $mapRow = q($db, 'SELECT ids, origin FROM fork_wanderer_objects WHERE linkID IN (SELECT linkID FROM fork_wanderer_maps WHERE maskID = ?) AND kind = "hole" AND wandererKey = "c0000000-0000-4000-8000-000000000001"', [$mask])[0];
    $mapIds = $mapRow['ids'];
    check("the pilot's hole is adopted, not 'created' (Disconnect > remove keeps it)", $mapRow['origin'], 'adopted');
    check('cleaned up, mapped again: adopted, not duplicated', [$r['counts']['adopted'], $r['counts']['created'], (int) explode(',', $mapIds)[0], (int) sig($db, $mask, 'abc123')['id'],
        count(q($db, 'SELECT w.id FROM wormholes w JOIN signatures a ON a.id = w.initialID JOIN signatures b ON b.id = w.secondaryID WHERE w.maskID = ? AND a.systemID = 31002238 AND b.systemID = 31000376', [$mask]))],
        [1, 0, $remHole, $remA, 1]);

    // ---- Tripwire's own EOL (wormholeCritical: under 4 h, modifiedBy 0 "Tripwire") gives way to a reset in Wanderer ----
    $setConn('c0000000-0000-4000-8000-000000000001', 4);   // 16 h
    wanderer_sync_mask($db, linkRow($db, $mask), 'interval');
    $db->prepare('UPDATE signatures SET lifeLeft = NOW() + INTERVAL 3 HOUR, modifiedByID = 0, modifiedByName = "Tripwire" WHERE id IN (?, ?)')->execute([$remA, $remB]);
    $db->prepare('UPDATE wormholes SET life = "critical" WHERE id = ?')->execute([$remHole]);
    $setConn('c0000000-0000-4000-8000-000000000001', 5);   // reset to 24 h in Wanderer
    $r = wanderer_sync_mask($db, linkRow($db, $mask), 'interval');
    check("Tripwire's own EOL: a reset in Wanderer makes it stable, 24 h", [$r['counts']['updated'], $hole1()['life'], abs($leftOf('abc123') - 24 * 3600) < 120], [1, 'stable', true]);
    // a hole stable in both is kept out of wormholeCritical's reach (under 4 h 20 min -> 5 h 30 min), once
    $db->prepare('UPDATE signatures SET lifeLeft = NOW() + INTERVAL 250 MINUTE WHERE id IN (?, ?)')->execute([$remA, $remB]);
    $r = wanderer_sync_mask($db, linkRow($db, $mask), 'interval');
    check('stable hole kept over 4 h', [$r['counts']['keptAlive'], abs($leftOf('abc123') - WANDERER_KEEP_PUSH_STABLE) < 120, $hole1()['life']], [2, true, 'stable']);
    $r = wanderer_sync_mask($db, linkRow($db, $mask), 'interval');
    check('stable hole: next run moves nothing', $r['counts']['keptAlive'], 0);

    // ---- a critical hole keeps its life-states band (<1h, EOL): kept clear of the clean-up, never pushed up to <4h ----
    $setLeft = function ($sql) use ($db, $remA, $remB) { $db->prepare("UPDATE signatures SET lifeLeft = $sql WHERE id IN (?, ?)")->execute([$remA, $remB]); };
    pilotSetsLife($db, $mask, $remHole, 'critical');
    $setLeft('NOW() + INTERVAL 30 MINUTE');   // the pilot's "<1h"
    $r = wanderer_sync_mask($db, linkRow($db, $mask), 'interval');
    check('pilot\'s "<1h" stays <1h', [$r['counts']['keptAlive'], $hole1()['life'], abs($leftOf('abc123') - 1800) < 120], [0, 'critical', true]);
    $setLeft('NOW() - INTERVAL 1 SECOND');   // the pilot's "Expired" (EOL)
    $r = wanderer_sync_mask($db, linkRow($db, $mask), 'interval');
    check('pilot\'s "Expired" stays EOL', [$r['counts']['keptAlive'], $leftOf('abc123') <= 0, $leftOf('abc123') > -120], [0, true, true]);
    $setLeft('NOW() - INTERVAL 2 HOUR');   // two hours on: 24 min from wormholeClean (lifeLeft + 2.4 h)
    $r = wanderer_sync_mask($db, linkRow($db, $mask), 'interval');
    check('EOL near the clean-up: kept clear of it, still EOL', [$r['counts']['keptAlive'], abs($leftOf('abc123') - (WANDERER_KEEP_PUSH - 8640)) < 120, $leftOf('abc123') <= 0], [2, true, true]);
    $r = wanderer_sync_mask($db, linkRow($db, $mask), 'interval');
    check('EOL kept: next run moves nothing', $r['counts']['keptAlive'], 0);
    pilotSetsLife($db, $mask, $remHole, 'stable');
    $setLeft('NOW() + INTERVAL 10 HOUR');

    // ---- a hole that never expires in Tripwire (lifeLength 0) stays so: adopted or updated ----
    $ins->execute([null, 31000007, 'wormhole', null, $mask]);
    $foreverA = (int) $db->lastInsertId();
    $ins->execute([null, 30002537, 'wormhole', null, $mask]);
    $foreverB = (int) $db->lastInsertId();
    $db->prepare('UPDATE signatures SET lifeLength = 0, lifeLeft = "2030-01-01 00:00:00" WHERE id IN (?, ?)')->execute([$foreverA, $foreverB]);
    $db->prepare('INSERT INTO wormholes (initialID, secondaryID, type, parent, life, mass, maskID) VALUES (?, ?, NULL, "initial", "stable", "stable", ?)')->execute([$foreverA, $foreverB, $mask]);
    $F['connections'][] = ['id' => 'c-forever', 'map_id' => $F['map']['id'], 'solar_system_source' => 31000007, 'solar_system_target' => 30002537, 'mass_status' => 0, 'time_status' => 4,
        'ship_size_type' => 2, 'type' => 0, 'wormhole_type' => null, 'locked' => false, 'inserted_at' => gmdate('Y-m-d\TH:i:s\Z'), 'updated_at' => gmdate('Y-m-d\TH:i:s\Z')];
    $forever = function () use ($db, $foreverA, $foreverB) { return q($db, 'SELECT lifeLength, lifeLeft FROM signatures WHERE id IN (?, ?) ORDER BY id', [$foreverA, $foreverB]); };
    $r = wanderer_sync_mask($db, linkRow($db, $mask), 'interval');
    $never = [['lifeLength' => 0, 'lifeLeft' => '2030-01-01 00:00:00'], ['lifeLength' => 0, 'lifeLeft' => '2030-01-01 00:00:00']];
    check('never-expiring hole adopted: lifeLength and lifeLeft kept', [$r['counts']['adopted'], array_map(function ($s) { return ['lifeLength' => (int) $s['lifeLength'], 'lifeLeft' => $s['lifeLeft']]; }, $forever())], [1, $never]);
    $setConn('c-forever', 1);   // EOL in Wanderer
    $r = wanderer_sync_mask($db, linkRow($db, $mask), 'interval');
    check('never-expiring hole updated: life follows, lifeLength and lifeLeft kept', [$r['counts']['updated'], array_map(function ($s) { return ['lifeLength' => (int) $s['lifeLength'], 'lifeLeft' => $s['lifeLeft']]; }, $forever())], [1, $never]);

    // ---- EOL in Wanderer, first seen 50 minutes after it was set: 10 minutes left (<1h), not pushed to <4h ----
    $F['connections'][] = ['id' => 'c-eol-late', 'map_id' => $F['map']['id'], 'solar_system_source' => 31000376, 'solar_system_target' => 31000007, 'mass_status' => 0, 'time_status' => 1,
        'ship_size_type' => 2, 'type' => 0, 'wormhole_type' => null, 'locked' => false, 'inserted_at' => gmdate('Y-m-d\TH:i:s\Z', time() - 7200), 'updated_at' => gmdate('Y-m-d\TH:i:s\Z', time() - 3000)];
    $r = wanderer_sync_mask($db, linkRow($db, $mask), 'interval');
    $late = q($db, 'SELECT w.life, a.lifeLeft FROM wormholes w JOIN signatures a ON a.id = w.initialID JOIN signatures b ON b.id = w.secondaryID
        WHERE w.maskID = ? AND a.systemID = 31000376 AND b.systemID = 31000007', [$mask])[0] ?? null;
    check('Wanderer EOL seen late: <1h with 10 min', [$r['counts']['created'], $late['life'] ?? null, abs(strtotime($late['lifeLeft'] ?? '') - time() - 600) < 120], [1, 'critical', true]);

    // ---- a pilot's delete before a run that only held ("no systems") is still the pilot's ----
    $F['signatures'][] = ['id' => 'new-relic-2', 'solar_system_id' => 31002238, 'eve_id' => 'REL-777', 'name' => 'Ruined Sansha Monument', 'type' => null, 'linked_system_id' => null,
        'kind' => 'Cosmic Signature', 'group' => 'Relic Site', 'custom_info' => null, 'deleted' => false, 'inserted_at' => gmdate('Y-m-d\TH:i:s\Z')];
    wanderer_sync_mask($db, linkRow($db, $mask), 'interval');
    pilotDeletes($db, $mask, (int) sig($db, $mask, 'rel777')['id']);
    $db->prepare("UPDATE fork_audit_log SET at = UTC_TIMESTAMP() - INTERVAL 2 HOUR WHERE maskID = ? AND action = 'delete' AND subject = 'REL777'")->execute([$mask]);
    $db->prepare('UPDATE fork_wanderer_maps SET plannedAt = UTC_TIMESTAMP() - INTERVAL 3 HOUR WHERE maskID = ?')->execute([$mask]);
    $broken = 'nosystems';
    $r = wanderer_sync_mask($db, linkRow($db, $mask), 'interval');
    $broken = '';
    $link = linkRow($db, $mask);
    check('a run that only held: success, but it did not plan', [$r['ok'], strtotime($link['plannedAt'] . ' UTC') < time() - 3 * 3600 + 60, strtotime($link['lastSuccessAt'] . ' UTC') > time() - 60], [true, true, true]);
    $r = wanderer_sync_mask($db, linkRow($db, $mask), 'interval');
    check("the pilot's delete from before the hold stays (dismissed)", [$r['counts']['dismissed'], $r['counts']['created'], sig($db, $mask, 'rel777')], [1, 0, null]);
    check('a run that planned records it', strtotime(linkRow($db, $mask)['plannedAt'] . ' UTC') > time() - 60, true);

    // ---- a pilot's EOL is found by its own wormhole id (not a longer one sharing its digits), within 3 days ----
    $audit = $db->prepare('INSERT INTO fork_audit_log (maskID, at, characterID, characterName, entity, action, systemID, toSystemID, subject, detail) VALUES (?, UTC_TIMESTAMP() - INTERVAL ? HOUR, ?, ?, "wormhole", "update", 0, 0, "", ?)');
    $audit->execute([$mask, 1, 990201, 'Scout', json_encode(['from' => 'ABC', 'to' => '', 'changes' => ['life' => ['stable', 'critical']], 'wh' => 7770001])]);
    for ($i = 0; $i < 60; $i++) $audit->execute([$mask, 0, 0, 'Wanderer sync', json_encode(['from' => 'ABC', 'to' => '', 'changes' => ['life' => ['critical', 'stable']], 'wh' => 77700010 + $i])]);
    $audit->execute([$mask, 96, 990201, 'Scout', json_encode(['from' => 'ABC', 'to' => '', 'changes' => ['life' => ['stable', 'critical']], 'wh' => 7770002])]);
    $tripwireSide = (object) ['modifiedByID' => 0, 'modifiedByName' => 'Tripwire'];
    check("pilot's EOL found past 60 newer entries of longer ids", wanderer_pilot_critical($db, $mask, (object) ['id' => 7770001], $tripwireSide, $tripwireSide), true);
    check('an entry older than 3 days is not read', wanderer_pilot_critical($db, $mask, (object) ['id' => 7770002], $tripwireSide, $tripwireSide), false);

    // ---- the stored counts are this run's; the last changes stay those of the last run that changed something ----
    $r = wanderer_sync_mask($db, linkRow($db, $mask), 'interval');
    $stored = json_decode(linkRow($db, $mask)['lastCounts'], true);
    check('a run that changed nothing stores its own counts, keeps the last changes', [$stored['updated'], $stored['created'], $stored['dismissed'], $stored['lastChange']['dismissed'] ?? null, isset($stored['lastChange']['at']), isset($stored['changedAt'])],
        [0, 0, 0, 1, true, false]);

    // ---- an approval survives a failed run ----
    $db->prepare('UPDATE fork_wanderer_maps SET removeHeld = 5 WHERE maskID = ?')->execute([$mask]);
    $apiStatus = 500;
    wanderer_sync_mask($db, linkRow($db, $mask), 'interval');
    check('failed run keeps the approval', (int) linkRow($db, $mask)['removeHeld'], 5);
    $apiStatus = 200;
    wanderer_sync_mask($db, linkRow($db, $mask), 'interval');
    check('successful run uses it up', linkRow($db, $mask)['removeHeld'], null);
    $db->prepare('UPDATE fork_wanderer_maps SET failures = 0 WHERE maskID = ?')->execute([$mask]);

    // ---- failures: plain words, backoff, other data untouched ----
    $apiStatus = 401;
    $r = wanderer_sync_mask($db, linkRow($db, $mask), 'interval');
    $link = linkRow($db, $mask);
    check('failure recorded', [$r['ok'], $link['lastError'], (int) $link['failures']], [false, 'Wanderer returned 401: are you sure the map has an active subscription? Wanderer opens the API only for maps with an active subscription', 1]);
    check('nothing removed on failure', sig($db, $mask, 'abc123') !== null, true);
    check('backoff at least the interval', strtotime($link['nextRunAt'] . ' UTC') - time() >= 110, true);
    check('backoff grows', [wanderer_backoff(1, 2), wanderer_backoff(4, 2), wanderer_backoff(20, 2)], [120, 480, 1800]);
    $apiStatus = 200;
    $r = wanderer_sync_mask($db, linkRow($db, $mask), 'requested');
    check('recovers', [$r['ok'], linkRow($db, $mask)['lastError'], (int) linkRow($db, $mask)['failures']], [true, '', 0]);

    // ---- Disconnect > remove what the sync created: adopted and native data stay ----
    $removed = wanderer_remove_created($db, $mask, (int) linkRow($db, $mask)["linkID"]);
    check('removed created objects', $removed > 0, true);
    check('created gone', [sig($db, $mask, 'mno345'), sig($db, $mask, 'rel555')], [null, null]);
    // (hole 1 is now the pilot's hole adopted after Tripwire's clean-up: it stays)
    check('adopted stay', [q($db, 'SELECT id FROM wormholes WHERE id = ?', [$bareHole]) !== [], q($db, 'SELECT id FROM signatures WHERE id = ?', [$handSite]) !== [],
        q($db, 'SELECT id FROM wormholes WHERE id = ?', [$remHole]) !== []], [true, true, true]);
    check('native stays', sig($db, $mask, 'qqq111') !== null, true);
    check('notes removed', (int) q($db, 'SELECT COUNT(*) n FROM comments WHERE maskID = ?', [$mask])[0]['n'], 0);

    // ---- an admin's approval removes held objects in the same run ----
    $broken = 'nosigs';
    $r = wanderer_sync_mask($db, linkRow($db, $mask), 'interval');
    $heldCount = (int) ($r['counts']['held']['count'] ?? 0);
    check('held again (the adopted site)', [$heldCount > 0, q($db, 'SELECT id FROM signatures WHERE id = ?', [$handSite]) !== []], [true, true]);
    $db->prepare('UPDATE fork_wanderer_maps SET removeHeld = ?, requestedAt = UTC_TIMESTAMP() WHERE maskID = ?')->execute([$heldCount, $mask]);
    $r = wanderer_sync_mask($db, linkRow($db, $mask), 'requested');
    check('approved: removed now', [$r['counts']['removed'], q($db, 'SELECT id FROM signatures WHERE id = ?', [$handSite]), $r['counts']['held'], linkRow($db, $mask)['removeHeld']], [$heldCount, [], null, null]);
    $broken = '';

    // ---- unlinked signatures (Wanderer pilots seldom link a signature to its connection): no duplicate holes, and the
    // duplicates an earlier run made go on the next run ----
    $mask2 = '999990048.0';
    cleanup($db, $mask2);
    $F0 = $F;
    $now = gmdate('Y-m-d\TH:i:s') . '.000000Z';
    $F['systems'] = array_map(function ($id) { return ['solar_system_id' => $id, 'original_name' => 'S' . $id, 'status' => 0, 'visible' => true]; }, [31002238, 31000376, 31000007]);
    $F['connections'] = [];
    foreach (['c0000000-0000-4000-8000-0000000000a1' => [31002238, 31000376], 'c0000000-0000-4000-8000-0000000000a2' => [31002238, 31000007]] as $cid => [$a, $b]) {
        $F['connections'][] = ['id' => $cid, 'solar_system_source' => $a, 'solar_system_target' => $b, 'type' => 0, 'time_status' => 0, 'mass_status' => 0,
            'ship_size_type' => 2, 'inserted_at' => $now, 'updated_at' => $now];
    }
    $F['signatures'] = [];
    foreach (['51000000-0000-4000-8000-0000000000a1' => [31002238, 'ABC-123'], '51000000-0000-4000-8000-0000000000a2' => [31002238, 'JJJ-000'],
        '51000000-0000-4000-8000-0000000000a3' => [31000376, 'DEF-456']] as $sid => [$sys, $eve]) {
        $F['signatures'][] = ['id' => $sid, 'solar_system_id' => $sys, 'eve_id' => $eve, 'kind' => 'Cosmic Signature', 'group' => 'Wormhole', 'type' => null,
            'name' => null, 'linked_system_id' => null, 'deleted' => false, 'inserted_at' => $now, 'updated_at' => $now];
    }
    $F['structures'] = [];
    // Tripwire: the pilots' hole Home - X (ABC-123 at Home, DEF-456 at X), and the duplicate an earlier run created for
    // ABC-123 (a hole from Home to "unknown", mapped as the sync's)
    $ins->execute(['abc123', 31002238, 'wormhole', null, $mask2]);
    $pA = (int) $db->lastInsertId();
    $ins->execute(['def456', 31000376, 'wormhole', null, $mask2]);
    $pB = (int) $db->lastInsertId();
    $db->prepare('INSERT INTO wormholes (initialID, secondaryID, type, parent, life, mass, maskID) VALUES (?, ?, NULL, NULL, "stable", "stable", ?)')->execute([$pA, $pB, $mask2]);
    $pilotHole = (int) $db->lastInsertId();
    $ins->execute(['abc123', 31002238, 'wormhole', null, $mask2]);
    $dA = (int) $db->lastInsertId();
    $ins->execute([null, WANDERER_UNKNOWN_GENERIC, 'wormhole', null, $mask2]);
    $dB = (int) $db->lastInsertId();
    $db->prepare('INSERT INTO wormholes (initialID, secondaryID, type, parent, life, mass, maskID) VALUES (?, ?, NULL, NULL, "stable", "stable", ?)')->execute([$dA, $dB, $mask2]);
    $dupHole = (int) $db->lastInsertId();
    $db->prepare('INSERT INTO fork_wanderer_maps (maskID, baseUrl, mapSlug, token, tokenHint, intervalMin, enabled, live, firstImportAt, updatedAt) VALUES (?, ?, ?, ?, ?, 2, 1, 0, UTC_TIMESTAMP(), UTC_TIMESTAMP())')
        ->execute([$mask2, 'https://wanderer.test', 'otherworld-chain', wanderer_seal($F['token']), '1234']);
    wanderer_save_mapping($db, (int) linkRow($db, $mask2)['linkID'], 'whsig', '51000000-0000-4000-8000-0000000000a1', [$dupHole, $dA, $dB], 'created', false,
        ['sig' => 'abc123', 'type' => null, 'parent' => null, 'dest' => WANDERER_UNKNOWN_GENERIC, 'life' => 'stable', 'eol' => null, 'lifeLength' => WANDERER_HOLE_LIFE, 'mass' => 'stable', 'timeStatus' => 5]);
    $holesIn = function () use ($db, $mask2) {
        return array_map(function ($r) { return [(int) $r['a'], $r['sa'], (int) $r['b'], $r['sb']]; }, q($db, 'SELECT a.systemID a, a.signatureID sa, b.systemID b, b.signatureID sb FROM wormholes w
            JOIN signatures a ON a.id = w.initialID JOIN signatures b ON b.id = w.secondaryID WHERE w.maskID = ? ORDER BY w.id', [$mask2]));
    };
    $r = wanderer_sync_mask($db, linkRow($db, $mask2), 'requested');
    check('unlinked: run ok, the duplicate removed', [$r['ok'], $r['counts']['removed'], $r['counts']['adopted'], $r['counts']['created'], $r['counts']['held']], [true, 1, 1, 1, null]);
    check('unlinked: one hole per connection, no hole to "unknown"', $holesIn(), [[31002238, 'abc123', 31000376, 'def456'], [31002238, null, 31000007, null]]);
    check('unlinked: ABC-123 once at Home, JJJ-000 left for pilots', [count(q($db, 'SELECT id FROM signatures WHERE maskID = ? AND signatureID = ?', [$mask2, 'abc123'])), sig($db, $mask2, 'jjj000')], [1, null]);
    check('unlinked: the pilots\' hole kept', q($db, 'SELECT id FROM wormholes WHERE id = ?', [$pilotHole]) !== [], true);
    $r = wanderer_sync_mask($db, linkRow($db, $mask2), 'requested');
    check('unlinked: the run after changes nothing', [$r['counts']['created'], $r['counts']['adopted'], $r['counts']['updated'], $r['counts']['removed']], [0, 0, 0, 0]);
    check('unlinked: still no duplicate', $holesIn(), [[31002238, 'abc123', 31000376, 'def456'], [31002238, null, 31000007, null]]);
    cleanup($db, $mask2);
    $F = $F0;

    // ---- adding the newer columns twice (two processes at once) is harmless ----
    $db->exec('ALTER TABLE fork_wanderer_maps DROP COLUMN removeHeld');
    $db2 = connect();
    $db2->exec('ALTER TABLE fork_wanderer_maps ADD COLUMN `removeHeld` int DEFAULT NULL AFTER `failures`');   // the "other process"
    $ok = true;
    try { wanderer_add_columns($db, true); } catch (Throwable $e) { $ok = $e->getMessage(); }
    check('duplicate column ignored', $ok, true);
} catch (Throwable $e) {
    $failures++;
    fwrite(STDERR, 'ERROR ' . get_class($e) . ': ' . $e->getMessage() . ' at ' . $e->getFile() . ':' . $e->getLine() . "\n");
} finally {
    cleanup($db, $mask);
    cleanup($db, '999990048.0');
    wanderer_transport(null, true);
}

echo ($failures ? "$failures of $count checks failed\n" : "All $count checks passed\n");
if ($failures && $silent) fwrite(STDERR, "log:\n  " . implode("\n  ", array_slice($silent, -10)) . "\n");
exit($failures ? 1 : 0);
