<?php
// Fork-owned: a Wanderer link's problem history and Discord alerts (#207, wanderer/history.php) against the dev database,
// with a fake Wanderer map in memory (docker/dev/wanderer-fixtures/map.json) that can be made to fail. Covers: the pure
// helpers (grouping, open problems, pruning, the threshold, cleaning errors, durations); history rows from real runs
// (repeats grouped, another error a new row, the recovery with when the problems began, pruned to 10, the event stream's
// refusals and reconnects, the sending half of a link both ways); the alert: not before 3 failed runs over 5 minutes, one
// message per outage, one when it works again (none when no alert went out), never the token or an address; a link with
// alerts unticked, a mask without a webhook and a mask that can't have Discord post nothing; the message text; the new
// columns added to a table without them (and again: a no-op). Own test masks (999990207.2, 999990208.2, 999990209.1) and
// characters; cleans up. Links are created with nextRunAt a day ahead so the dev stack's worker leaves them alone.
//   docker compose -f docker-compose.dev.yml exec -T app php wanderer/tests/wanderer_alerts_test.php
if (php_sapi_name() !== 'cli') { http_response_code(404); exit(); }

chdir(__DIR__ . '/../..');
require_once('config.php');
require_once(__DIR__ . '/../both.php');

const WA_MASK = '999990207.2';      // a corporation mask with Discord (a Tripwire admin and a webhook)
const WA_NOHOOK = '999990208.2';    // a corporation mask without a webhook
const WA_PRIVATE = '999990209.1';   // a private mask: can't have Discord at all
const WA_USER = 990207;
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
function cleanup(PDO $db) {
    foreach ([WA_MASK, WA_NOHOOK, WA_PRIVATE] as $mask) {
        foreach (['fork_wanderer_objects', 'fork_wanderer_pushed', 'fork_wanderer_history'] as $t) {
            $db->prepare("DELETE FROM $t WHERE linkID IN (SELECT linkID FROM fork_wanderer_maps WHERE maskID = ?)")->execute([$mask]);
        }
        foreach (['wormholes', 'signatures', 'comments', 'fork_wanderer_maps', 'fork_structures', 'discord_webhooks', 'discord_outbox', 'discord_sent', 'fork_audit_log'] as $t) {
            try { $db->prepare("DELETE FROM $t WHERE maskID = ?")->execute([$mask]); } catch (Throwable $e) { /* table not there */ }
        }
    }
    $db->exec('DELETE FROM characters WHERE userID IN (' . WA_USER . ', ' . (WA_USER + 1) . ')');
    $db->exec('DELETE FROM accounts WHERE id IN (' . WA_USER . ', ' . (WA_USER + 1) . ')');
}
function fixture() {
    $text = preg_replace_callback('/\{\{now(?:-(\d+)([smhd]))?\}\}/', function ($m) {
        $mult = ['s' => 1, 'm' => 60, 'h' => 3600, 'd' => 86400][$m[2] ?? 's'];
        return gmdate('Y-m-d\TH:i:s', time() - (int) ($m[1] ?? 0) * $mult) . '.000000Z';
    }, file_get_contents(__DIR__ . '/../../docker/dev/wanderer-fixtures/map.json'));
    return json_decode($text, true);
}
/** A link of $mask to the fake map (not run by the dev worker: next run a day ahead, no live updates) */
function add_link(PDO $db, $mask, $slug, $direction = 'pull', $alert = 1) {
    global $F;
    $db->prepare("INSERT INTO fork_wanderer_maps (maskID, baseUrl, mapSlug, direction, token, tokenHint, intervalMin, enabled, live, alertDiscord, updatedAt, nextRunAt)
        VALUES (?, 'https://wanderer.test', ?, ?, ?, '1234', 2, 1, 0, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP() + INTERVAL 1 DAY)")
        ->execute([$mask, $slug, $direction, wanderer_seal($F['token']), $alert]);
    return (int) $db->lastInsertId();
}
function link_row(PDO $db, $linkID) { return wanderer_link_row($db, $linkID); }
/** One import run of a link (as the worker's), then the link's next run pushed a day ahead again */
function run(PDO $db, $linkID) {
    $r = wanderer_sync_mask($db, link_row($db, $linkID), 'test');
    $db->prepare('UPDATE fork_wanderer_maps SET nextRunAt = UTC_TIMESTAMP() + INTERVAL 1 DAY WHERE linkID = ?')->execute([$linkID]);
    return $r;
}
function history(PDO $db, $linkID) { return wanderer_history_list($db, $linkID); }
function outbox(PDO $db, $mask) { return q($db, 'SELECT kind, webhookID, data FROM discord_outbox WHERE maskID = ? ORDER BY id', [$mask]); }
/** The link's open outage (its run problems since the last recovery) began $seconds ago */
function age(PDO $db, $linkID, $seconds) {
    $last = (int) q($db, "SELECT COALESCE(MAX(id), 0) id FROM fork_wanderer_history WHERE linkID = ? AND source = 'run' AND kind = 'recovered'", [$linkID])[0]['id'];
    $db->prepare("UPDATE fork_wanderer_history SET firstAt = UTC_TIMESTAMP() - INTERVAL ? SECOND WHERE linkID = ? AND source = 'run' AND kind = 'problem' AND id > ?")
        ->execute([(int) $seconds, $linkID, $last]);
}

// ---- Pure ----
$rows = [
    ['id' => 1, 'source' => 'run', 'dir' => 'import', 'kind' => 'problem', 'error' => 'A', 'firstAt' => '2026-12-06 10:00:00', 'lastAt' => '2026-12-06 10:05:00'],
    ['id' => 2, 'source' => 'run', 'dir' => 'send', 'kind' => 'problem', 'error' => 'S', 'firstAt' => '2026-12-06 10:01:00', 'lastAt' => '2026-12-06 10:06:00'],
    ['id' => 3, 'source' => 'live', 'dir' => 'import', 'kind' => 'problem', 'error' => 'L', 'firstAt' => '2026-12-06 10:02:00', 'lastAt' => '2026-12-06 10:02:00'],
];
check('group: the same import error adds to its row (past the send row in between)', wanderer_history_group($rows, 'run', 'import', 'A'), 1);
check('group: another import error is a new row', wanderer_history_group($rows, 'run', 'import', 'B'), null);
check('group: the same send error adds to its row', wanderer_history_group($rows, 'run', 'send', 'S'), 2);
check('group: live problems are their own', wanderer_history_group($rows, 'live', 'import', 'L'), 3);
check('group: not the live error for a run', wanderer_history_group($rows, 'run', 'import', 'L'), null);
$recovered = array_merge($rows, [['id' => 4, 'source' => 'run', 'dir' => '', 'kind' => 'recovered', 'error' => '', 'firstAt' => '2026-12-06 10:00:00', 'lastAt' => '2026-12-06 10:07:00']]);
check('group: after a recovery the same error is a new row', wanderer_history_group($recovered, 'run', 'import', 'A'), null);
check('group: a recovery of runs does not end the live problem', wanderer_history_group($recovered, 'live', 'import', 'L'), 3);
check('open: since the earliest problem of the source', wanderer_history_open($rows, 'run'), '2026-12-06 10:00:00');
check('open: none after a recovery', wanderer_history_open($recovered, 'run'), null);
check('open: none at all', wanderer_history_open([], 'run'), null);
$rows[0]['repeats'] = 4; $rows[1]['repeats'] = 2; $rows[2]['repeats'] = 7;
check('streak: since the first open run problem, the runs its repeats', wanderer_history_streak($rows, 'run'), ['2026-12-06 10:00:00', 6, false]);
$recovered[0]['repeats'] = 4; $recovered[1]['repeats'] = 2; $recovered[2]['repeats'] = 7; $recovered[3]['repeats'] = 1;
$recovered[] = ['id' => 5, 'source' => 'run', 'dir' => 'import', 'kind' => 'problem', 'error' => 'A', 'repeats' => 2, 'firstAt' => '2026-12-06 10:08:00', 'lastAt' => '2026-12-06 10:09:00'];
check('streak: only the problems after the last recovery', wanderer_history_streak($recovered, 'run'), ['2026-12-06 10:08:00', 2, false]);
check('streak: none', wanderer_history_streak([], 'run'), [null, 0, false]);
$many = [];
for ($i = 1; $i <= 12; $i++) $many[] = ['id' => $i, 'lastAt' => sprintf('2026-12-06 10:%02d:00', $i)];
$many[0]['lastAt'] = '2026-12-06 11:00:00';   // the first row repeated last: it stays
check('prune: the oldest by last time go', wanderer_history_prune_ids($many), [3, 2]);
check('prune: nothing under the cap', wanderer_history_prune_ids(array_slice($many, 0, 10)), []);
// an open run outage (one problem row) under 12 newer live rows: its row stays, a closed one goes
$flap = [['id' => 1, 'source' => 'run', 'kind' => 'problem', 'lastAt' => '2026-12-06 09:00:00'],
    ['id' => 2, 'source' => 'run', 'kind' => 'recovered', 'lastAt' => '2026-12-06 09:01:00'],
    ['id' => 3, 'source' => 'run', 'kind' => 'problem', 'lastAt' => '2026-12-06 09:02:00']];
for ($i = 4; $i <= 15; $i++) $flap[] = ['id' => $i, 'source' => 'live', 'kind' => $i % 2 ? 'recovered' : 'problem', 'lastAt' => sprintf('2026-12-06 10:%02d:00', $i)];
check('prune: the open outage: its run problems stay', wanderer_history_prune_ids($flap), [5, 4, 2, 1]);
$now = 1800000000;
check('due: 3 runs over 5 min', wanderer_alert_due(3, $now - 300, false, $now), true);
check('due: not after 2 runs', wanderer_alert_due(2, $now - 3600, false, $now), false);
check('due: not within 5 min', wanderer_alert_due(5, $now - 299, false, $now), false);
check('due: not twice', wanderer_alert_due(9, $now - 3600, true, $now), false);
check('due: not without a start', wanderer_alert_due(9, null, false, $now), false);
check('clean: addresses and the token go', wanderer_alert_clean("Connection failed (https://x.test/api/maps/m?token=dev-wanderer-map-token-1234)\nBearer abcdef dev-wanderer-map-token-1234", 'dev-wanderer-map-token-1234'),
    'Connection failed ([address] Bearer [token] [token]');
check('clean: host names go too', [wanderer_alert_clean("Can't find the server wanderer.example.com"), wanderer_alert_clean('Connection failed (Could not resolve host: map.corp.test)'),
    wanderer_alert_clean('Connection refused by wanderer-mock:8080')], ["Can't find the server [address]", 'Connection failed (Could not resolve host: [address])', 'Connection refused by [address]']);
check('clean: IP addresses and the link\'s own host go', [
        wanderer_alert_clean('Connection failed (Failed to connect to 203.0.113.5 port 8443: refused)'),
        wanderer_alert_clean('x 10.0.0.5:4000 and 2001:db8::1 at 12:30:45'),
        wanderer_alert_clean("Can't find the server wanderer; Wanderer returned 401", null, 'wanderer'),
        wanderer_alert_clean('Failed to connect to my-host port 4000', null, 'my-host')],
    ['Connection failed (Failed to connect to [address] port 8443: refused)', 'x [address] and [address] at 12:30:45',
        "Can't find the server [address]; Wanderer returned 401", 'Failed to connect to [address] port 4000']);
check('clean: plain words stay', wanderer_alert_clean('Token rejected: check the Map API token (401)'), 'Token rejected: check the Map API token (401)');
check('duration', [wanderer_duration_text(30), wanderer_duration_text(25 * 60), wanderer_duration_text(3 * 3600 + 600), wanderer_duration_text(3 * 86400 + 7200)], ['1 min', '25 min', '3 h 10 min', '3 days 2 h']);
check('direction words', [wanderer_direction_words('pull'), wanderer_direction_words('push'), wanderer_direction_words('both')], ['Wanderer -> Tripwire', 'Tripwire -> Wanderer', 'both ways']);
$down = discord_wanderer_payload(['kind' => 'wandererDown', 'mask' => 'Corp', 'map' => 'Otherworld *Chain*', 'direction' => 'both ways', 'runs' => 4, 'since' => 1800000000, 'error' => 'Token rejected (401)']);
check('message: failing names the map, the runs and the error; no pings', [strpos($down['content'], 'Otherworld \*Chain\*') !== false, strpos($down['content'], '4 failed runs in a row since <t:1800000000:R>') !== false,
    strpos($down['content'], 'Token rejected \(401\)') !== false, $down['allowed_mentions']], [true, true, true, ['parse' => []]]);
$partial = discord_wanderer_payload(['kind' => 'wandererDown', 'mask' => 'Corp', 'map' => 'M', 'direction' => 'both ways', 'runs' => 3, 'partial' => true, 'since' => 1800000000, 'error' => 'Sending to Wanderer: x']);
check('message: a partial outage has problems, not failing', [strpos($partial['content'], 'has problems for') !== false, strpos($partial['content'], '3 runs in a row with a problem') !== false, strpos($partial['content'], 'failing')], [true, true, false]);
$up = discord_wanderer_payload(['kind' => 'wandererUp', 'mask' => 'Corp', 'map' => 'Otherworld Chain', 'direction' => 'both ways', 'after' => '25 min']);
check('message: works again, after how long', [strpos($up['content'], 'works again') !== false, strpos($up['content'], 'after 25 min of problems') !== false, strpos($up['content'], 'Still') === false], [true, true, true]);
check('payload is dispatched by kind', discord_payload(['kind' => 'wandererUp', 'map' => 'M', 'mask' => 'Corp', 'direction' => 'x', 'after' => '1 min']) === discord_wanderer_payload(['kind' => 'wandererUp', 'map' => 'M', 'mask' => 'Corp', 'direction' => 'x', 'after' => '1 min']), true);

// ---- Against the database ----
$F = fixture();
$mode = 'ok';   // the fake map: 'ok', '401', '500', 'write500' (reads work, writes answer 500)
wanderer_resolver(function ($host) { return ['203.0.113.20']; });
wanderer_transport(function ($url, $headers, $pin, $method = 'GET', $body = null) use (&$F, &$mode) {
    $path = parse_url($url, PHP_URL_PATH);
    if ($mode === '401') return [401, '{"error":"Unauthorized (invalid token for map)"}', null];
    if ($mode === '500') return [500, 'oops', null];
    if (!preg_match('~^/api/maps/[a-z-]+/(.+)$~', $path, $m)) return [404, '{}', null];
    if ($method !== 'GET') return $mode === 'write500' ? [500, 'oops', null] : [200, '{"data":{}}', null];
    $visible = array_values(array_filter($F['systems'], function ($s) { return $s['visible']; }));
    if ($m[1] === 'systems') return [200, json_encode(['data' => ['systems' => $visible, 'connections' => $F['connections']]]), null];
    if ($m[1] === 'signatures') return [200, json_encode(['data' => array_values(array_filter($F['signatures'], function ($s) { return !$s['deleted']; }))]), null];
    if ($m[1] === 'structures') return [200, '{"data":[]}', null];
    if ($m[1] === 'export') return [200, json_encode(['data' => ['map' => $F['map']]]), null];
    return [404, '{}', null];
});
$logged = [];
wanderer_log_sink(function ($m) use (&$logged) { $logged[] = $m; });

$db = connect();
wanderer_ensure_schema($db);
discord_ensure_schema($db);
cleanup($db);
try {
    // the columns of #207 on a table without them: added, and again a no-op (also when "missing" twice: the race)
    wanderer_add_columns($db);
    wanderer_add_columns($db, true);
    check('alert columns there', count(q($db, "SHOW COLUMNS FROM fork_wanderer_maps WHERE Field IN ('alertDiscord', 'alertWebhookID', 'alertedAt')")), 3);

    $db->exec('INSERT INTO accounts (id, username, password) VALUES (' . WA_USER . ", 'wanderer-alerts-test', 'x')");
    $db->exec('INSERT INTO characters (userID, characterID, characterName, corporationID, corporationName, admin) VALUES (' . WA_USER . ', ' . WA_USER . ", 'Alerts Admin', 999990207, 'Alerts Corp', 1)");
    $db->exec('INSERT INTO accounts (id, username, password) VALUES (' . (WA_USER + 1) . ", 'wanderer-alerts-test-2', 'x')");
    $db->exec('INSERT INTO characters (userID, characterID, characterName, corporationID, corporationName, admin) VALUES (' . (WA_USER + 1) . ', ' . (WA_USER + 1) . ", 'Alerts Admin 2', 999990208, 'No Hook Corp', 1)");
    $db->prepare("INSERT INTO discord_webhooks (maskID, name, url, urlHint, status, createdAt, updatedAt) VALUES (?, '#wanderer', ?, '', 'ok', UTC_TIMESTAMP(), UTC_TIMESTAMP())")
        ->execute([WA_MASK, discord_seal('https://discord.com/api/webhooks/1200000000000207001/' . str_repeat('wandererAlert_', 4))]);
    $hook = (int) $db->lastInsertId();
    check('Discord set up: the corporation mask with a webhook', wanderer_discord_setup($db, WA_MASK), ['ok' => true, 'why' => '', 'webhooks' => [['id' => $hook, 'name' => '#wanderer']]]);
    check('Discord set up: no webhook', wanderer_discord_setup($db, WA_NOHOOK), ['ok' => false, 'why' => 'webhook', 'webhooks' => []]);
    check('Discord set up: a private mask', wanderer_discord_setup($db, WA_PRIVATE), ['ok' => false, 'why' => 'mask', 'webhooks' => []]);

    // ---- history from runs: repeats grouped, another error a new row, a recovery ----
    $link = add_link($db, WA_MASK, 'alpha-chain');
    check('first import works', run($db, $link)['ok'], true);
    check('no history while all is well', history($db, $link), []);
    $mode = '401';
    run($db, $link);
    run($db, $link);
    $h = history($db, $link);
    check('two failed runs with one error: one row, x2', [count($h), $h[0]['kind'], $h[0]['source'], $h[0]['dir'], $h[0]['repeats']], [1, 'problem', 'run', 'import', 2]);
    check('the error in plain words', strpos($h[0]['error'], '(401)') !== false, true);
    check('no alert after 2 runs', outbox($db, WA_MASK), []);
    // a Save in Mask Admin meanwhile (a new token, same map) starts the failed runs over; the outage (and its "failing") goes on
    $db->prepare('UPDATE fork_wanderer_maps SET failures = 0 WHERE linkID = ?')->execute([$link]);
    run($db, $link);
    check('no alert after 3 runs within 5 minutes', outbox($db, WA_MASK), []);
    age($db, $link, 400);
    $mode = '500';
    run($db, $link);
    $h = history($db, $link);
    check('another error: a new row, newest first', [count($h), strpos($h[0]['error'], '(500)') !== false, $h[1]['repeats']], [2, true, 3]);
    $out = outbox($db, WA_MASK);
    check('the alert: one message to the webhook', [count($out), $out[0]['kind'] ?? null, (int) ($out[0]['webhookID'] ?? 0)], [1, 'wandererDown', $hook]);
    $data = json_decode($out[0]['data'] ?? '{}', true);
    check('the alert names the map, the runs and the last error', [$data['map'], $data['direction'], $data['runs'], $data['partial'], strpos($data['error'], '(500)') !== false, $data['mask']],
        ['Otherworld Chain', 'Wanderer -> Tripwire', 4, false, true, 'Corp']);
    check('the alert holds no token or address', [strpos($out[0]['data'], $F['token']), strpos($out[0]['data'], 'wanderer.test'), strpos($out[0]['data'], '://')], [false, false, false]);
    check('alertedAt set', link_row($db, $link)['alertedAt'] !== null, true);
    run($db, $link);
    run($db, $link);
    check('one alert per outage', count(outbox($db, WA_MASK)), 1);
    check('repeats grouped while it keeps failing', history($db, $link)[0]['repeats'], 3);
    $mode = 'ok';
    check('works again', run($db, $link)['ok'], true);
    $h = history($db, $link);
    check('a recovery row, from when the problems began', [$h[0]['kind'], $h[0]['source'], $h[0]['firstAt'] === $h[2]['firstAt'], count($h)], ['recovered', 'run', true, 3]);
    $out = outbox($db, WA_MASK);
    check('the recovery message: once', [count($out), $out[1]['kind'] ?? null], [2, 'wandererUp']);
    $data = json_decode($out[1]['data'] ?? '{}', true);
    check('the recovery says after how long (from the first failure)', $data['after'], '7 min');
    $row = link_row($db, $link);
    check('outage over: alertedAt cleared', [$row['alertedAt'], (int) $row['failures']], [null, 0]);
    run($db, $link);
    check('no second recovery', [count(outbox($db, WA_MASK)), count(history($db, $link))], [2, 3]);

    // a short outage (no alert): a recovery row in the history, no Discord message
    $mode = '401';
    run($db, $link);
    $mode = 'ok';
    run($db, $link);
    $h = history($db, $link);
    check('a short outage: problem and recovery in the history, nothing in Discord', [$h[0]['kind'], $h[1]['kind'], $h[1]['repeats'], count(outbox($db, WA_MASK))], ['recovered', 'problem', 1, 2]);
    check('a new outage after a recovery starts a new row', count($h), 5);

    // ---- pruning: the newest 10 per link ----
    for ($i = 1; $i <= 12; $i++) wanderer_history_problem($db, $link, 'run', 'import', "error $i", time() + $i);
    $h = history($db, $link);
    $kept = array_column(q($db, 'SELECT error FROM fork_wanderer_history WHERE linkID = ?', [$link]), 'error');
    check('pruned to 10 shown, 11 kept (the open outage: its first problem)', [count($h), count($kept), $h[0]['error'], $h[9]['error'], in_array('error 1', $kept, true)],
        [10, 11, 'error 12', 'error 3', true]);

    // ---- the event stream: a refusal is a problem of its own, reconnecting a recovery ----
    wanderer_history_forget($db, $link);
    check('forget: the history goes (Disconnect)', history($db, $link), []);
    wanderer_history_live($db, $link, 'Live updates: token rejected');
    wanderer_history_live($db, $link, 'Live updates: token rejected');
    wanderer_history_live($db, $link, null);
    $h = history($db, $link);
    check('live: refusals grouped, then connected again', [count($h), $h[1]['source'], $h[1]['repeats'], $h[0]['kind'], $h[0]['source']], [2, 'live', 2, 'recovered', 'live']);
    wanderer_history_live($db, $link, null);
    check('live: connecting without a refusal adds nothing', count(history($db, $link)), 2);

    // ---- unticked: history, but no alert ----
    $off = add_link($db, WA_MASK, 'bravo-chain', 'pull', 0);
    $before = count(outbox($db, WA_MASK));
    $mode = '401';
    for ($i = 0; $i < 4; $i++) { run($db, $off); age($db, $off, 600); }
    check('alerts unticked: the history has it', history($db, $off)[0]['repeats'], 4);
    check('alerts unticked: nothing to Discord', [count(outbox($db, WA_MASK)) - $before, link_row($db, $off)['alertedAt']], [0, null]);
    // ticked again mid-outage: the next failed run alerts (the outage is still on)
    $db->prepare('UPDATE fork_wanderer_maps SET alertDiscord = 1 WHERE linkID = ?')->execute([$off]);
    run($db, $off);
    check('ticked again: the outage is told', count(outbox($db, WA_MASK)) - $before, 1);
    // unticked before it works again: no recovery message, the outage ends quietly
    $db->prepare('UPDATE fork_wanderer_maps SET alertDiscord = 0 WHERE linkID = ?')->execute([$off]);
    $mode = 'ok';
    run($db, $off);
    check('unticked before the recovery: no message, alertedAt cleared', [count(outbox($db, WA_MASK)) - $before, link_row($db, $off)['alertedAt']], [1, null]);

    // ---- no Discord: a mask without a webhook, a private mask ----
    foreach ([WA_NOHOOK, WA_PRIVATE] as $mask) {
        $l = add_link($db, $mask, 'charlie-chain');
        $mode = '401';
        for ($i = 0; $i < 4; $i++) { run($db, $l); age($db, $l, 600); }
        check("no Discord ($mask): history, no message", [history($db, $l)[0]['repeats'], count(outbox($db, $mask)), link_row($db, $l)['alertedAt']], [4, 0, null]);
    }

    // ---- both ways: the sending half's problems are 'send' ----
    $both = add_link($db, WA_MASK, 'delta-chain', 'both');
    $mode = '401';
    wanderer_both_mask($db, link_row($db, $both), 'test');
    $h = history($db, $both);
    check('both ways: a failed push half is a send problem', [$h[0]['dir'], strpos($h[0]['error'], 'Sending to Wanderer: ') === 0], ['send', true]);
    // a push link's failure
    $push = add_link($db, WA_MASK, 'echo-chain', 'push');
    wanderer_push_mask($db, link_row($db, $push), 'test');
    check('push: a failed run is a send problem', history($db, $push)[0]['dir'], 'send');
    // a push link whose writes Wanderer refuses (the run works, the changes don't): a send problem, no recovery
    $mode = 'write500';
    $r = wanderer_push_mask($db, link_row($db, $push), 'test');
    $h = history($db, $push);
    check('push: writes refused', [$r['ok'], $h[0]['kind'], $h[0]['dir']], [false, 'problem', 'send']);

    // ---- runs that work with one half's problem (both ways: the token may read but not write) count for the alert ----
    $half = add_link($db, WA_MASK, 'foxtrot-chain', 'both');
    $before = count(outbox($db, WA_MASK));
    for ($i = 0; $i < 3; $i++) wanderer_history_succeeded($db, $half, [['send', 'Sending to Wanderer: Wanderer answered 403']]);
    check('half problems: under 5 minutes, no alert', count(outbox($db, WA_MASK)) - $before, 0);
    age($db, $half, 600);
    wanderer_history_succeeded($db, $half, [['import', 'Some changes could not be written; see the server log'], ['send', 'Sending to Wanderer: Wanderer answered 403']]);
    $out = outbox($db, WA_MASK);
    $data = json_decode(end($out)['data'] ?? '{}', true);
    check('half problems: one alert, "had problems", the sending error', [count($out) - $before, end($out)['kind'], $data['runs'], $data['partial'], $data['error']],
        [1, 'wandererDown', 5, true, 'Sending to Wanderer: Wanderer answered 403']);
    // a failed run then: the same outage (no second alert); then a clean run: the recovery, from the first half problem
    wanderer_history_failed($db, $half, 'import', 'Wanderer answered 500');
    check('half problems then a failed run: the same outage', count(outbox($db, WA_MASK)) - $before, 1);
    // an outage of half problems and one failed run says "has problems", not "N failed runs"
    $mixed = add_link($db, WA_MASK, 'hotel-chain', 'both');
    wanderer_history_succeeded($db, $mixed, [['send', 'Sending to Wanderer: Wanderer answered 403']]);
    wanderer_history_succeeded($db, $mixed, [['send', 'Sending to Wanderer: Wanderer answered 403']]);
    age($db, $mixed, 600);
    wanderer_history_failed($db, $mixed, 'import', 'Wanderer answered 500');
    $out = outbox($db, WA_MASK);
    $data = json_decode(end($out)['data'] ?? '{}', true);
    check('mixed outage: "has problems"', [end($out)['kind'], $data['runs'], $data['partial']], ['wandererDown', 3, true]);
    $before++;
    wanderer_history_succeeded($db, $half, []);
    $out = outbox($db, WA_MASK);
    $data = json_decode(end($out)['data'] ?? '{}', true);
    check('then a clean run: works again, after the whole outage', [count($out) - $before, end($out)['kind'], $data['after']], [2, 'wandererUp', '10 min']);

    // ---- a link that is gone (a stream's last word after a Disconnect): no rows, no message ----
    $gone = add_link($db, WA_MASK, 'golf-chain');
    $db->prepare('DELETE FROM fork_wanderer_maps WHERE linkID = ?')->execute([$gone]);
    wanderer_history_live($db, $gone, 'Live updates: token rejected');
    wanderer_history_failed($db, $gone, 'import', 'x');
    wanderer_history_succeeded($db, $gone, [['send', 'x']]);
    check('a link that is gone: no history rows', (int) q($db, 'SELECT COUNT(*) n FROM fork_wanderer_history WHERE linkID = ?', [$gone])[0]['n'], 0);
    // rows left by a link deleted some other way: the sweep takes them (and only them)
    $db->prepare("INSERT INTO fork_wanderer_history (linkID, source, dir, kind, error, repeats, firstAt, lastAt) VALUES (?, 'run', 'import', 'problem', 'x', 1, UTC_TIMESTAMP(), UTC_TIMESTAMP())")->execute([$gone]);
    $kept = (int) q($db, 'SELECT COUNT(*) n FROM fork_wanderer_history WHERE linkID = ?', [$half])[0]['n'];
    wanderer_history_sweep($db);
    check('sweep: the rows of the gone link go, the others stay', [(int) q($db, 'SELECT COUNT(*) n FROM fork_wanderer_history WHERE linkID = ?', [$gone])[0]['n'],
        (int) q($db, 'SELECT COUNT(*) n FROM fork_wanderer_history WHERE linkID = ?', [$half])[0]['n']], [0, $kept]);
} finally {
    cleanup($db);
}

if (array_filter($logged, function ($m) { return strpos($m, 'could not record') !== false; })) {
    $failures++;
    fwrite(STDERR, "FAIL the history logged an error:\n  " . implode("\n  ", $logged) . "\n");
}
echo ($failures ? "FAILED" : "OK") . " ($count checks, $failures failed)\n";
exit($failures ? 1 : 0);
