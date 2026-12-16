<?php
// Fork-owned: tests for the server-side watchlist (no database, no network).
//   docker compose -f docker-compose.dev.yml exec -T app php watchlist/tests/watchlist_test.php
// The matcher runs the shared cases in watchlist/tests/cases.json, which the browser's matcher must pass too
// (app/js-test/fork/watchlist.test.js).
if (php_sapi_name() !== 'cli') { http_response_code(404); exit(); }

require_once(__DIR__ . '/../../discord/discord.inc.php');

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
/** JSON form, so {} and [] and key order compare like the browser's */
function json($value) { return json_encode($value); }
discord_log_sink(function ($m) {});

$cases = json_decode(file_get_contents(__DIR__ . '/cases.json'), true);
$data = watchlist_index($cases['data']);

// --- the shared cases ---
foreach ($cases['normaliseFilter'] as $i => $c) {
    $out = watchlist_normalise_filter($c['in']);
    check("normaliseFilter $i", json($out), json($c['out']));
}
foreach ($cases['normaliseFilters'] as $i => $c) {
    check("normaliseFilters $i", array_map(function ($f) { return $f['id']; }, watchlist_normalise_filters($c['in'])), $c['out']);
}
foreach ($cases['classKeys'] as $i => $c) {
    $system = array_key_exists('systemID', $c) ? $data['systems'][$c['systemID']] : $c['system'];
    check("classKeys $i", watchlist_class_keys($system), $c['keys']);
}
foreach ($cases['leadsTo'] as $c) check('leadsTo ' . $c['leadsTo'], watchlist_leads_to_keys($c['leadsTo'], $data), $c['keys']);
foreach ($cases['sizeOf'] as $c) check('sizeOf ' . $c['jump'], watchlist_size_of($c['jump']), $c['size']);
foreach ($cases['entries'] as $i => $c) {
    $entries = watchlist_entries_from_links($c['chain']['systems'], $c['chain']['links']);
    check("entries $i", array_map(function ($e) { return ['systemID' => $e['systemID'], 'connections' => array_map(function ($x) { return $x['wormholeID']; }, $e['connections'])]; }, $entries), $c['out']);
    $types = [];
    foreach ($entries as $e) foreach ($e['connections'] as $x) $types[$x['wormholeID']] = $x['type'];
    $expectedTypes = $c['types'];
    ksort($types);
    ksort($expectedTypes);
    check("entries $i types", $types, $expectedTypes);
}
foreach ($cases['match'] as $c) {
    $filters = watchlist_normalise_filters($c['filters']);
    $matches = watchlist_match($filters, watchlist_entries_from_links($c['chain']['systems'], $c['chain']['links']), $data);
    check('match: ' . $c['name'], array_map(function ($m) { return ['key' => $m['key'], 'filterID' => $m['filterID'], 'systemID' => $m['systemID'], 'wormholeIDs' => $m['wormholeIDs']]; }, $matches), $c['expected']);
}

// --- validation of an admin's filter (public/watchlist.php) ---
[$f, $errors] = watchlist_validate_filter(['name' => ' C5 WR ', 'conditions' => ['classes' => ['C5'], 'effects' => ['Wolf-Rayet Star'], 'whType' => 'h296']], [], $data, 'Admin', 1000);
check('validate: ok', [$errors, $f['name'], $f['conditions'], $f['updatedAt'], $f['updatedBy'], $f['enabled'], (bool) preg_match('/^f[0-9a-f]{10}$/', $f['id'])],
    [[], 'C5 WR', ['classes' => ['C5'], 'effects' => ['Wolf-Rayet Star'], 'whType' => 'H296'], 1000, 'Admin', true, true]);
[$f, $errors] = watchlist_validate_filter(['id' => 'abc', 'name' => 'x', 'enabled' => false, 'conditions' => ['classes' => ['C1']], 'updatedAt' => 5], [['id' => 'abc']], $data, 'A', 2000);
check('validate: keeps the ID of an existing filter, never the request\'s time', [$f['id'], $f['enabled'], $f['updatedAt']], ['abc', false, 2000]);
[$f] = watchlist_validate_filter(['id' => 'zzz', 'name' => 'x', 'conditions' => ['classes' => ['C1']]], [['id' => 'abc']], $data, 'A');
check('validate: an unknown ID gets a new one', $f['id'] !== 'zzz', true);
[$f, $errors] = watchlist_validate_filter(['name' => '', 'conditions' => ['systemID' => 31009999, 'regionID' => 10000999, 'whType' => 'K162', 'staticType' => 'X999']], [], $data, 'A');
check('validate: errors', [$f, $errors], [null, ['Give the filter a name', 'Unknown system', 'Unknown region', 'Unknown wormhole type X999', 'Unknown wormhole type K162']]);
[$f, $errors] = watchlist_validate_filter(['name' => 'x', 'conditions' => ['bogus' => 1]], [], $data, 'A');
check('validate: no conditions', $errors, ['Add at least one condition']);
[$f, $errors] = watchlist_validate_filter(['name' => str_repeat('n', 61), 'conditions' => ['classes' => ['C1']]], [], $data, 'A');
check('validate: long name', $errors, ['Name is too long (max 60 characters)']);
[$f, $errors] = watchlist_validate_filter(['name' => 'x', 'conditions' => ['constellationID' => 21000280, 'constellationRef' => 30000142]], [], $data, 'A');
check('validate: a constellation reference outside the constellation is dropped', [$errors, $f['conditions']], [[], ['constellationID' => 21000280]]);
check('public filters: no who/when', json(watchlist_public_filters([['id' => 'a', 'name' => 'n', 'enabled' => true, 'conditions' => [], 'updatedAt' => 1, 'updatedBy' => 'x']])),
    '[{"id":"a","name":"n","enabled":true,"discord":true,"sound":true,"conditions":{}}]');
check('public filters: the Ping Discord / Play sound ticks', json(watchlist_public_filters([['id' => 'a', 'name' => 'n', 'enabled' => true, 'discord' => false, 'sound' => false, 'conditions' => []]])),
    '[{"id":"a","name":"n","enabled":true,"discord":false,"sound":false,"conditions":{}}]');
// Ping Discord / Play sound: on unless the editor sends false
[$f] = watchlist_validate_filter(['name' => 'x', 'conditions' => ['classes' => ['C1']]], [], $data, 'A', 3000);
check('validate: Ping Discord and Play sound default to on', [$f['discord'], $f['sound']], [true, true]);
[$f] = watchlist_validate_filter(['name' => 'x', 'discord' => false, 'sound' => false, 'conditions' => ['classes' => ['C1']]], [], $data, 'A', 3000);
check('validate: both ticks off', [$f['discord'], $f['sound']], [false, false]);
[$f] = watchlist_validate_filter(['name' => 'x', 'discord' => 'false', 'sound' => null, 'conditions' => ['classes' => ['C1']]], [], $data, 'A', 3000);
check('validate: only a real false turns a tick off', [$f['discord'], $f['sound']], [true, true]);
check('validate: the stored shape round-trips through the normaliser', json(watchlist_normalise_filter($f)), json($f));
check('uses location', [watchlist_uses_location(['maxJumpsMe' => 0]), watchlist_uses_location(['maxJumpsHome' => 3]), watchlist_uses_location(['classes' => ['C1']])], [true, true, false]);

// --- links from the database rows ---
$link = watchlist_link_from_row(['wormholeID' => '12', 'type' => 'h296', 'parent' => 'secondary', 'aSys' => '31002238', 'aSig' => 'kkk162',
    'bSys' => '31001882', 'bSig' => 'abc123'], $data);
check('link from row', $link, ['wormholeID' => 12, 'a' => 31002238, 'b' => 31001882, 'type' => 'H296', 'size' => 'XL', 'aSig' => 'kkk162', 'bSig' => 'abc123',
    'typedSide' => 'b']);
$unknown = watchlist_link_from_row(['wormholeID' => 13, 'type' => '????', 'parent' => 'initial', 'aSys' => '31002238', 'aSig' => '', 'bSys' => '5', 'bSig' => ''], $data);
check('link from row: unknown type and generic far side', [$unknown['type'], $unknown['size'], $unknown['b'], $unknown['typedSide']], [null, null, null, 'a']);

// --- the Discord type: which matches are new (remembered per filter, system and hole), and the message ---
$HOME = 31002238; $WR = 31001882; $C2 = 31000702;
$links = [
    ['wormholeID' => 1, 'a' => $HOME, 'b' => $WR, 'type' => 'H296', 'size' => 'XL', 'aSig' => 'abc123', 'bSig' => '', 'typedSide' => 'a'],
    ['wormholeID' => 3, 'a' => $C2, 'b' => $HOME, 'type' => 'N062', 'size' => 'L', 'aSig' => 'nnn062', 'bSig' => 'kkk162', 'typedSide' => 'a'],
    ['wormholeID' => 4, 'a' => $WR, 'b' => $C2, 'type' => null, 'size' => null, 'aSig' => 'www111', 'bSig' => '', 'typedSide' => 'a'],
];
$filters = [
    ['id' => 'fa', 'name' => 'C5 WR', 'enabled' => true, 'conditions' => ['classes' => ['C5'], 'effects' => ['Wolf-Rayet Star']], 'updatedAt' => 100],
    ['id' => 'fb', 'name' => 'Big C5 holes', 'enabled' => true, 'conditions' => ['whLeadsTo' => 'C5', 'minSize' => 'XL'], 'updatedAt' => 100],
    ['id' => 'fc', 'name' => 'Near me', 'enabled' => true, 'conditions' => ['classes' => ['C2'], 'maxJumpsMe' => 3], 'updatedAt' => 100],
    ['id' => 'fd', 'name' => 'Off', 'enabled' => false, 'conditions' => ['classes' => ['C2']], 'updatedAt' => 100],
    ['id' => 'fe', 'name' => 'C2', 'enabled' => true, 'conditions' => ['classes' => ['C2']], 'updatedAt' => 100],
];
check('discord matches: holes of each match (ascending), jump filters and disabled filters skipped',
    array_map(function ($m) { return [$m[0]['id'], $m[1], $m[2]]; }, discord_watchlist_matches($filters, $links, $data)),
    [['fa', $WR, [1, 4]], ['fb', $HOME, [1]], ['fb', $WR, [1]], ['fe', $C2, [3, 4]]]);
check('discord matches: no filters, no links', [discord_watchlist_matches([], $links, $data), discord_watchlist_matches($filters, [], $data)], [[], []]);

// SQLite stands in for MySQL: the worker's records (fork_watchlist_baseline / fork_watchlist_seen) and the outbox
$wl = new Pdo\Sqlite('sqlite::memory:');
$wl->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$wl->createFunction('UTC_TIMESTAMP', function () { return gmdate('Y-m-d H:i:s'); }, 0);
$wl->exec('CREATE TABLE fork_watchlist_baseline (maskID TEXT, filterID TEXT, stamp TEXT, createdAt TEXT, PRIMARY KEY (maskID, filterID))');
$wl->exec('CREATE TABLE fork_watchlist_seen (maskID TEXT, filterID TEXT, systemID INTEGER, wormholeID INTEGER, createdAt TEXT, PRIMARY KEY (maskID, filterID, systemID, wormholeID))');
$wl->exec("CREATE TABLE discord_outbox (id INTEGER PRIMARY KEY AUTOINCREMENT, maskID TEXT, webhookID INTEGER, kind TEXT, priority INTEGER, data TEXT,
    status TEXT, attempts INTEGER DEFAULT 0, nextAttemptAt TEXT, createdAt TEXT, sentAt TEXT, lastError TEXT DEFAULT '')");
$wlMask = '98000001.2';
$wlFilters = [$filters[0], $filters[4]];   // C5 WR (J122515), C2 (J150627)
// One poll as the worker does it (sync, then queue and record each announced match); the systems announced
$wlData = $cases['data'];   // plus more C2s
$wlData['systems'][31000703] = ['name' => 'J100703', 'security' => -1, 'regionID' => 11000007, 'class' => 2];
$wlData['systems'][31000704] = ['name' => 'J100704', 'security' => -1, 'regionID' => 11000007, 'class' => 2];
foreach ([31000705, 31000706, 31000707, 31000708] as $id) $wlData['systems'][$id] = ['name' => 'J' . ($id - 30900000), 'security' => -1, 'regionID' => 11000007, 'class' => 2];   // the home chain checks
$wlData = watchlist_index($wlData);
// The chain: what the live holes of $links connect to $home (the worker walks them with discord_chain_systems; same walk)
$chainOf = function (array $links, $home) {
    $pairs = [];
    foreach ($links as $l) if ($l['a'] && $l['b'] && ($l['live'] ?? true)) $pairs[] = [$l['a'], $l['b']];
    return discord_chain_walk($pairs, $home);
};
$poll = function (array $filters, array $links, $enabledAt = 1000, $home = 31002238, $mask = null) use ($wl, $wlMask, $wlData, $chainOf) {
    $wlMask = $mask ?? $wlMask;
    $out = [];
    foreach (discord_watchlist_sync($wl, $wlMask, $filters, $links, $wlData, $enabledAt, $home, $chainOf($links, $home)) as [$filter, $systemID, $link, $ids]) {
        $claim = function () use ($wl, $wlMask, $filter, $systemID, $ids) { return discord_watchlist_claim($wl, $wlMask, $filter['id'], $systemID, $ids); };
        if (discord_enqueue_once($wl, $wlMask, 1, 'watchlist', ['filter' => $filter['name'], 'hole' => $link['wormholeID']], $claim) === null) continue;
        $out[] = $filter['id'] . ':' . $systemID . ':' . $link['wormholeID'];
    }
    return $out;
};
$queuedCount = function () use ($wl) { return (int) $wl->query('SELECT COUNT(*) FROM discord_outbox')->fetchColumn(); };
$C2b = 31000703;   // another C2 for "a new hole"
$moreC2 = ['wormholeID' => 7, 'a' => $HOME, 'b' => $C2b, 'type' => null, 'size' => null, 'aSig' => 'ccc222', 'bSig' => '', 'typedSide' => 'a'];

check('discord new: turning the type on records what is on the chain, announces nothing', $poll($wlFilters, $links), []);
check('discord new: and nothing on the next polls either', [$poll($wlFilters, $links), $poll($wlFilters, $links), $queuedCount()], [[], [], 0]);
// "Edited": an edit rewrites the signatures' modifiedTime and may swap or rename them; the link (wormhole) stays
$edited = $links;
$edited[0]['aSig'] = 'zzz999';
$edited[0]['size'] = 'XL';
check('discord new: an edited old hole is not announced', $poll($wlFilters, $edited), []);
// The dedupe rows of the outbox (discord_sent) expire after DISCORD_DEDUPE_KEEP days; these records don't
$wl->exec("UPDATE fork_watchlist_seen SET createdAt = '2020-01-01 00:00:00'");
check('discord new: a link older than the dedupe retention is not announced again', $poll($wlFilters, $links), []);
check('discord new: a new hole after the baseline is announced once', [$poll($wlFilters, array_merge($links, [$moreC2])), $poll($wlFilters, array_merge($links, [$moreC2])), $queuedCount()],
    [['fe:' . $C2b . ':7'], [], 1]);
$second = ['wormholeID' => 8, 'a' => $HOME, 'b' => $WR, 'type' => null, 'size' => null, 'aSig' => 'ddd333', 'bSig' => '', 'typedSide' => 'a'];
check('discord new: a second way into a system already matched is not news', $poll($wlFilters, array_merge($links, [$moreC2, $second])), []);
// The hole into the second C2 collapses: forgotten; the system reached again through a new wormhole is new
check('discord new: a collapsed link is forgotten', [$poll($wlFilters, $links),
    (int) $wl->query("SELECT COUNT(*) FROM fork_watchlist_seen WHERE wormholeID IN (7, 8)")->fetchColumn()], [[], 0]);
$again = ['wormholeID' => 9] + $moreC2;
check('discord new: ... and a new hole there later is announced', $poll($wlFilters, array_merge($links, [$again])), ['fe:' . $C2b . ':9']);
check('discord new: one of two holes into a matched system collapsing, or another one appearing, is not news',
    [$poll($wlFilters, array_merge([$links[0], $links[2]], [$again])), $poll($wlFilters, array_merge($links, [$again]))], [[], []]);
$newC2 = ['wormholeID' => 10] + $moreC2;
$saved = $wlFilters;
$saved[1]['updatedAt'] = 200;   // the C2 filter saved again
check('discord new: saving a filter records the chain again without announcing', $poll($saved, array_merge($links, [$again, $newC2])), []);
check('discord new: ... then new holes are announced again', $poll($saved, array_merge($links, [$again, $newC2, ['wormholeID' => 11, 'b' => 31000704] + $moreC2])),
    ['fe:31000704:11']);
$paused = $saved;
$paused[1]['enabled'] = false;
check('discord new: a paused filter is forgotten', [$poll($paused, $links),
    (int) $wl->query("SELECT COUNT(*) FROM fork_watchlist_seen WHERE filterID = 'fe'")->fetchColumn(),
    (int) $wl->query("SELECT COUNT(*) FROM fork_watchlist_baseline WHERE filterID = 'fe'")->fetchColumn()], [[], 0, 0]);
$reenabled = $saved;   // turned on again (public/watchlist.php also moves updatedAt; even without it there is no baseline)
check('discord new: turned on again, what is on the chain is not announced', $poll($reenabled, array_merge($links, [$moreC2])), []);
check('discord new: turning the type off and on again re-baselines', [$poll($reenabled, array_merge($links, [$moreC2, $newC2]), 5000),
    $poll($reenabled, array_merge($links, [$moreC2, $newC2]), 5000)], [[], []]);
check('discord new: no filters forgets everything', [$poll([], []), (int) $wl->query('SELECT COUNT(*) FROM fork_watchlist_seen')->fetchColumn(),
    (int) $wl->query('SELECT COUNT(*) FROM fork_watchlist_baseline')->fetchColumn()], [[], 0, 0]);
// Ping Discord off: left out like a paused filter (records dropped); turned on again: re-baselined, nothing posted
$pdMask = '98000005.2';
$pd = function ($discord, $updatedAt) use ($filters) { $f = $filters[4]; $f['discord'] = $discord; $f['updatedAt'] = $updatedAt; return $f; };
$pdPoll = function (array $filters, array $links) use ($poll, $pdMask) { return $poll($filters, $links, 1000, 31002238, $pdMask); };
$pdCount = function ($table) use ($wl, $pdMask) { return (int) $wl->query("SELECT COUNT(*) FROM $table WHERE maskID = '$pdMask'")->fetchColumn(); };
$pdBase = array_merge($links, [$moreC2]);
check('ping discord: on (the default) baselines like any filter', [$pdPoll([$pd(true, 100)], $pdBase), $pdCount('fork_watchlist_baseline')], [[], 1]);
check('ping discord: a filter without the key is on', discord_watchlist_usable([['id' => 'x', 'enabled' => true, 'conditions' => ['classes' => ['C2']]]]) !== [], true);
check('ping discord: off, a new hole is not posted and the records are dropped',
    [$pdPoll([$pd(false, 200)], array_merge($pdBase, [$newC2])), $pdCount('fork_watchlist_seen'), $pdCount('fork_watchlist_baseline')], [[], 0, 0]);
check('ping discord: ... nor on later polls', $pdPoll([$pd(false, 200)], array_merge($pdBase, [$newC2, ['wormholeID' => 12, 'b' => 31000704] + $moreC2])), []);
check('ping discord: turned on again (saved), what is on the chain now is not posted',
    [$pdPoll([$pd(true, 300)], array_merge($pdBase, [$newC2, ['wormholeID' => 12, 'b' => 31000704] + $moreC2])), $pdCount('fork_watchlist_baseline')], [[], 1]);
check('ping discord: ... a new hole after that is posted', $pdPoll([$pd(true, 300)], array_merge($pdBase, [$newC2, ['wormholeID' => 12, 'b' => 31000704] + $moreC2,
    ['wormholeID' => 13, 'b' => 31000705] + $moreC2])), ['fe:31000705:13']);
// Off and on again between two polls: the save moved updatedAt, so the stamp differs and the chain is re-baselined
check('ping discord: off and on between two polls re-baselines (updatedAt moved)', $pdPoll([$pd(true, 400)], array_merge($pdBase, [$newC2,
    ['wormholeID' => 12, 'b' => 31000704] + $moreC2, ['wormholeID' => 13, 'b' => 31000705] + $moreC2, ['wormholeID' => 14, 'b' => 31000706] + $moreC2])), []);
// Even without a new updatedAt (it never happens through public/watchlist.php), turning it off dropped the baseline row
$pdPoll([$pd(false, 400)], $pdBase);
check('ping discord: on again with the same updatedAt still re-baselines (no baseline row)', $pdPoll([$pd(true, 400)], array_merge($pdBase,
    [['wormholeID' => 15, 'b' => 31000707] + $moreC2])), []);
check('ping discord: Play sound has no effect on Discord', $pdPoll([['sound' => false] + $pd(true, 400)], array_merge($pdBase,
    [['wormholeID' => 15, 'b' => 31000707] + $moreC2, ['wormholeID' => 16, 'b' => 31000708] + $moreC2])), ['fe:31000708:16']);

check('discord new: claim records the holes once', [discord_watchlist_claim($wl, $wlMask, 'fx', $WR, [1, 4]), discord_watchlist_claim($wl, $wlMask, 'fx', $WR, [1, 4])], [true, false]);

// --- the Discord type only counts the chain connected to the mask's home system (as chain kills do) ---
check('discord matches: only systems in the chain', array_map(function ($m) { return [$m[0]['id'], $m[1]]; },
    discord_watchlist_matches($filters, $links, $data, [$HOME => true, $WR => true])), [['fa', $WR], ['fb', $HOME], ['fb', $WR]]);
check('discord matches: an empty chain (no home) matches nothing', discord_watchlist_matches($filters, $links, $data, []), []);
check('discord stamp: the home system is part of it', [discord_watchlist_stamp(['updatedAt' => 100], 1000, $HOME), discord_watchlist_stamp(['updatedAt' => 100], 1000)],
    ['1000:100:' . $HOME, '1000:100:0']);
// Home H (J115405) - C2a; an old fragment C2b - C2c that nothing connects to home (the hole to it collapsed and was deleted)
$hcMask = '98000002.2';
$C2a = 31000702; $C2c = 31000704; $C2d = 31000708;
$hc = function ($id, $a, $b) { return ['wormholeID' => $id, 'a' => $a, 'b' => $b, 'type' => null, 'size' => null, 'aSig' => 'h' . $id, 'bSig' => '', 'typedSide' => 'a']; };
$hcFilters = [$filters[4]];   // C2
$hcBase = [$hc(21, $HOME, $C2a), $hc(22, $C2b, $C2c)];
$hcPoll = function (array $links, $home = 31002238, $enabledAt = 1000) use ($poll, $hcFilters, $hcMask) { return $poll($hcFilters, $links, $enabledAt, $home, $hcMask); };
$hcSeen = function () use ($wl, $hcMask) { return array_map('intval', $wl->query("SELECT systemID FROM fork_watchlist_seen WHERE maskID = '$hcMask' ORDER BY systemID")->fetchAll(PDO::FETCH_COLUMN)); };
check('home chain: the baseline records only the chain\'s matches, not the fragment\'s', [$hcPoll($hcBase), $hcSeen()], [[], [$C2a]]);
check('home chain: a new hole in the detached fragment is not announced (nor recorded)', [$hcPoll(array_merge($hcBase, [$hc(23, $C2c, $C2d)])), $hcSeen()], [[], [$C2a]]);
$hcJoined = array_merge($hcBase, [$hc(23, $C2c, $C2d), $hc(24, $C2a, $C2b)]);
check('home chain: the fragment connected to home later, still matching: its systems are announced then',
    $hcPoll($hcJoined), ['fe:' . $C2b . ':22', 'fe:' . $C2c . ':22', 'fe:' . $C2d . ':23']);
check('home chain: ... once', $hcPoll($hcJoined), []);
check('home chain: cut off again and reconnected by a new hole while its holes stay: not news again',
    [$hcPoll(array_merge($hcBase, [$hc(23, $C2c, $C2d)])), $hcPoll(array_merge($hcBase, [$hc(23, $C2c, $C2d), $hc(25, $HOME, $C2b)]))], [[], []]);
check('home chain: no home set: nothing announced, even a new hole from the old home', [$hcPoll(array_merge($hcBase, [$hc(26, $HOME, 31000705)]), 0),
    $wl->query("SELECT stamp FROM fork_watchlist_baseline WHERE maskID = '$hcMask'")->fetchColumn()], [[], '1000:100:0']);
check('home chain: no home set: nothing new recorded (what was posted is kept)', $hcSeen(), [$C2a, $C2b, $C2c]);
check('home chain: setting a home records its chain without announcing', [$hcPoll(array_merge($hcBase, [$hc(26, $HOME, 31000705)])), $hcSeen()], [[], [$C2a, $C2b, $C2c, 31000705]]);
check('home chain: moving home (another chain) re-baselines without announcing, the old chain no longer counts',
    [$hcPoll(array_merge($hcBase, [$hc(26, $HOME, 31000705)]), $C2b), $hcSeen(), $hcPoll(array_merge($hcBase, [$hc(26, $HOME, 31000705), $hc(27, $HOME, 31000706)]), $C2b)],
    [[], [$C2a, $C2b, $C2c, 31000705], []]);
check('home chain: ... a new hole on the new chain is announced', $hcPoll(array_merge($hcBase, [$hc(28, $C2c, 31000706)]), $C2b), ['fe:31000706:28']);
// Records made before the home was part of the stamp ("enabledAt:updatedAt") re-baseline once, silently
$wl->exec("UPDATE fork_watchlist_baseline SET stamp = '1000:100' WHERE maskID = '$hcMask'");
check('home chain: stamps from before the upgrade re-baseline silently', [$hcPoll(array_merge($hcBase, [$hc(28, $C2c, 31000706), $hc(29, $C2b, 31000707)]), $C2b),
    $wl->query("SELECT stamp FROM fork_watchlist_baseline WHERE maskID = '$hcMask'")->fetchColumn()], [[], '1000:100:' . $C2b]);
// The matcher version: "Shattered" now matches shattered C1-C6. A filter baselined before (stamp without the version) has
// no seen record for the shattered C3 already on the chain; after the upgrade it is recorded silently, not posted
$svMask = '98000006.2';
$svFilter = ['id' => 'fs', 'name' => 'Shattered', 'enabled' => true, 'discord' => true, 'sound' => true, 'conditions' => ['classes' => ['Shattered']], 'updatedAt' => 100];
$svOld = $hc(41, $HOME, 31002527);   // J011563, a shattered C3 (not "Shattered" before)
$wl->prepare('INSERT INTO fork_watchlist_baseline (maskID, filterID, stamp, createdAt) VALUES (?, ?, ?, ?)')->execute([$svMask, 'fs', '1000:100:31002238', '2026-12-01 00:00:00']);
check('match version: a shattered C1-C6 already on the chain is not posted after the upgrade', [$poll([$svFilter], [$svOld], 1000, $HOME, $svMask),
    $wl->query("SELECT stamp FROM fork_watchlist_baseline WHERE maskID = '$svMask'")->fetchColumn()], [[], '1000:100:31002238:v2']);
check('match version: ... a new shattered system after that is posted', $poll([$svFilter], [$svOld, $hc(42, 31002527, 31002544)], 1000, $HOME, $svMask),
    ['fs:31002544:42']);
check('match version: only filters with "Shattered" in their classes get it', [discord_watchlist_stamp($svFilter, 1000, $HOME),
    discord_watchlist_stamp(['conditions' => ['classes' => ['C5']], 'updatedAt' => 100], 1000, $HOME), discord_watchlist_stamp(['updatedAt' => 100], 1000, $HOME),
    discord_watchlist_stamp(['conditions' => ['staticLeadsTo' => 'Shattered'], 'updatedAt' => 100], 1000, $HOME)],
    ['1000:100:' . $HOME . ':v2', '1000:100:' . $HOME, '1000:100:' . $HOME, '1000:100:' . $HOME]);
// Any other filter baselined before the upgrade keeps its stamp: not re-baselined, so a new match in the rollout is posted
$svC2 = ['id' => 'fc', 'name' => 'C2', 'enabled' => true, 'discord' => true, 'sound' => true, 'conditions' => ['classes' => ['C2']], 'updatedAt' => 100];
$svC2Mask = '98000007.2';
$poll([$svC2], [$hc(43, $HOME, 31000702)], 1000, $HOME, $svC2Mask);   // baselined before the upgrade (the same stamp then)
check('match version: another filter keeps its stamp', $wl->query("SELECT stamp FROM fork_watchlist_baseline WHERE maskID = '$svC2Mask'")->fetchColumn(), '1000:100:' . $HOME);
check('match version: ... and still posts a new match after the upgrade', $poll([$svC2], [$hc(43, $HOME, 31000702), $hc(44, $HOME, 31000703)], 1000, $HOME, $svC2Mask),
    ['fc:31000703:44']);
// Re-baselining keeps what was posted: posted, cut off, filter saved (or home moved), reconnected: not news
$rbMask = '98000003.2';
$rbPoll = function (array $links, $updatedAt = 100, $home = 31002238) use ($poll, $filters, $rbMask) {
    $f = $filters[4];
    $f['updatedAt'] = $updatedAt;
    return $poll([$f], $links, 1000, $home, $rbMask);
};
$rbBase = [$hc(31, $HOME, $C2a)];
$rbPoll($rbBase);
check('re-baseline: posted first', $rbPoll(array_merge($rbBase, [$hc(32, $C2a, $C2b), $hc(33, $C2b, $C2c)])), ['fe:' . $C2b . ':32', 'fe:' . $C2c . ':33']);
check('re-baseline: cut off (the joining hole deleted), the filter saved: nothing', [$rbPoll(array_merge($rbBase, [$hc(33, $C2b, $C2c)])),
    $rbPoll(array_merge($rbBase, [$hc(33, $C2b, $C2c)]), 300)], [[], []]);
check('re-baseline: posted, cut off, filter saved, reconnected by a new hole: not posted again',
    $rbPoll(array_merge($rbBase, [$hc(33, $C2b, $C2c), $hc(34, $C2a, $C2b)]), 300), []);
check('re-baseline: the records were kept', $wl->query("SELECT COUNT(*) FROM fork_watchlist_seen WHERE maskID = '$rbMask' AND wormholeID = 33")->fetchColumn() > 0, true);
check('re-baseline: home moved away and back: still not news', [$rbPoll(array_merge($rbBase, [$hc(33, $C2b, $C2c), $hc(34, $C2a, $C2b)]), 300, $C2a),
    $rbPoll(array_merge($rbBase, [$hc(33, $C2b, $C2c), $hc(34, $C2a, $C2b)]), 300)], [[], []]);
check('re-baseline: a new system after it is still news', $rbPoll(array_merge($rbBase, [$hc(33, $C2b, $C2c), $hc(34, $C2a, $C2b), $hc(35, $C2c, 31000705)]), 300),
    ['fe:31000705:35']);

// The hole a message names, and which holes make a match: only holes of the chain (live, far side in the chain or unknown)
$dead = function ($link) { return ['live' => false] + $link; };
$nmLinks = [
    $dead(['wormholeID' => 41, 'a' => $HOME, 'b' => $WR, 'type' => null, 'size' => null, 'aSig' => 'old111', 'bSig' => '', 'typedSide' => 'a']),
    ['wormholeID' => 42, 'a' => $HOME, 'b' => $WR, 'type' => null, 'size' => null, 'aSig' => 'new222', 'bSig' => '', 'typedSide' => 'a', 'live' => true],
    ['wormholeID' => 43, 'a' => $HOME, 'b' => null, 'type' => 'H296', 'size' => 'XL', 'aSig' => 'hhh296', 'bSig' => '', 'typedSide' => 'a', 'live' => true],
    $dead(['wormholeID' => 44, 'a' => $C2a, 'b' => null, 'type' => 'H296', 'size' => 'XL', 'aSig' => 'ddd296', 'bSig' => '', 'typedSide' => 'a']),
    ['wormholeID' => 45, 'a' => $HOME, 'b' => $C2a, 'type' => null, 'size' => null, 'aSig' => 'ccc222', 'bSig' => '', 'typedSide' => 'a'],
    ['wormholeID' => 46, 'a' => $C2a, 'b' => $C2b, 'type' => 'H296', 'size' => 'XL', 'aSig' => 'fff296', 'bSig' => '', 'typedSide' => 'a'],
];
$nmChain = [$HOME => true, $WR => true, $C2a => true];   // C2b: an old fragment's system (46 is not a hole of the chain)
check('chain hole: live with both ends in the chain, or one end in it and the other unknown; not dead, not to a fragment',
    array_map(function ($l) use ($nmChain) { return discord_watchlist_chain_hole($l, $nmChain); }, $nmLinks), [false, true, true, false, true, false]);
check('discord matches: the named hole is the oldest hole of the chain; holes outside it alone make no match',
    array_map(function ($m) { return [$m[0]['id'], $m[1], $m[2], $m[3]]; }, discord_watchlist_matches([$filters[0], $filters[1]], $nmLinks, $data, $nmChain)),
    [['fa', $WR, [41, 42], 42], ['fb', $HOME, [43], 43]]);
check('discord matches: without a chain, the oldest hole is named and every hole counts',
    array_map(function ($m) { return [$m[0]['id'], $m[1], $m[3]]; }, discord_watchlist_matches([$filters[0], $filters[1]], $nmLinks, $data)),
    [['fa', $WR, 41], ['fb', $HOME, 43], ['fb', $C2a, 44]]);
$nmMask = '98000004.2';
$poll([$filters[4]], [$hc(51, $HOME, $C2a)], 1000, $HOME, $nmMask);
check('discord new: the message names the live hole, not an older expired one', $poll([$filters[4]],
    [$hc(51, $HOME, $C2a), $dead($hc(52, $C2a, $C2b)), $hc(53, $C2a, $C2b)], 1000, $HOME, $nmMask), ['fe:' . $C2b . ':53']);

// --- static data from public/js/combine.js (what the browser matches with) ---
$app = watchlist_data_from_combine(__DIR__ . '/../../public/js/combine.js');
check('combine.js: systems, wormhole types, regions', [count($app['systems']) > 8000, isset($app['wormholes']['H296']), $app['regions'][10000002] ?? null],
    [true, true, 'The Forge']);
check('combine.js: a system', $app['systems'][31001882], ['name' => 'J122515', 'security' => -0.99, 'regionID' => 11000024, 'constellationID' => 21000232,
    'class' => 5, 'effect' => 'Wolf-Rayet Star', 'statics' => ['H296']]);
check('combine.js: a wormhole type', $app['wormholes']['H296'], ['leadsTo' => 'Class-5', 'jump' => 2000000000.0]);
check('combine.js: missing file', watchlist_data_from_combine(__DIR__ . '/missing.js'), []);
$full = watchlist_index($app);
check('combine.js: matches like the shared data', [watchlist_class_keys($full['systems'][30000142]), watchlist_leads_to_keys('Class-5', $full), $full['byName']['JITA']['regionID']],
    [['HS'], ['C5'], 10000002]);

discord_graph(null);   // the real gate graph for names and regions
$type = ['enabled' => true, 'webhookID' => 1, 'template' => discord_default_templates()['watchlist'], 'ping' => '<@&111111111111111111>', 'enabledAt' => 1];
$ctx = discord_watchlist_context(['name' => 'C5 WR'], $WR, $links[0], $type, 'Corp', $data);
check('discord context: the sig in the system it is off, typed on that side', [$ctx['system'], $ctx['class'], $ctx['effect'], $ctx['security'], $ctx['sig'], $ctx['hole'], $ctx['from']],
    ['J122515', 'C5', 'Wolf-Rayet', null, 'ABC-123', 'H296', 'J115405']);
$back = discord_watchlist_context(['name' => 'x'], $HOME, $links[0], $type, 'Corp', $data);
check('discord context: seen from the other side it is the K162', [$back['sig'], $back['hole'], $back['from']], ['???', 'K162', 'J122515']);
$payload = discord_payload($ctx);
check('discord payload: text', $payload['content'], "<@&111111111111111111> Watchlist **C5 WR**: **J122515** (C5, Wolf\\-Rayet, E\\-R00024), through ABC\\-123 H296 in J115405\n<" . discord_app_url() . "?system=J122515>");
check('discord payload: only the configured ping', $payload['allowed_mentions'], ['parse' => [], 'roles' => ['111111111111111111']]);
check('discord payload: embed', [$payload['embeds'][0]['title'], $payload['embeds'][0]['color'], $payload['embeds'][0]['fields'][0]['value']],
    ['Watchlist: C5 WR', 0x4fc3f7, 'ABC\\-123 H296 in J115405']);
$evil = discord_payload(discord_watchlist_context(['name' => '@everyone <@&999999999999999999> **x**'], $WR, $links[0], array_merge($type, ['ping' => '']), 'Corp', $data));
check('discord payload: a filter name never pings or formats', [strpos($evil['content'], '@everyone') === false, strpos($evil['content'], '<@&999') === false,
    strpos($evil['content'], '**x**') === false, $evil['allowed_mentions'], strpos($evil['embeds'][0]['title'], '@everyone') === false],
    [true, true, true, ['parse' => []], true]);
$type['ping'] = '';
$noEffect = discord_payload(discord_watchlist_context(['name' => 'C2'], $C2, $links[1], $type, 'Corp', $data));
check('discord payload: no effect, no empty separator', strpos($noEffect['content'], '**J150627** (C2, ' . discord_escape(discord_region_name(discord_system($C2)[2])) . ')') !== false, true);

// --- settings: the type is a normal Discord type ---
$defaults = discord_settings_defaults(98000001);
check('settings: default off', [$defaults['types']['watchlist']['enabled'], $defaults['types']['watchlist']['template']], [false, discord_default_templates()['watchlist']]);
[$s, $errors] = discord_settings_normalise(['types' => ['watchlist' => ['enabled' => true, 'webhookID' => 7, 'ping' => '@here', 'template' => 'x {filter}']]], $defaults, [7]);
check('settings: on with a webhook', [$errors, $s['types']['watchlist']['enabled'], $s['types']['watchlist']['ping'], $s['types']['watchlist']['template'], isset($s['types']['watchlist']['minIsk'])],
    [[], true, '@here', 'x {filter}', false]);
[$s, $errors] = discord_settings_normalise(['types' => ['watchlist' => ['enabled' => true]]], $defaults, [7]);
check('settings: needs a webhook', [$errors, $s['types']['watchlist']['enabled']], [['watchlist: pick a webhook to enable it'], false]);
check('placeholders', array_keys(discord_placeholders()['watchlist']), ['pings', 'mask', 'system', 'security', 'class', 'region', 'map', 'dotlan', 'filter', 'effect', 'details', 'sig', 'hole', 'from']);

echo "$count checks, $failures failed\n";
exit($failures ? 1 : 0);
