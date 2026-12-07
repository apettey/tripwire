<?php
// Local dev only: seeds six large chains (40-80 systems each) with loops, for the Graph chain layout
// (app/js/fork/chain-map-renderer-graph.js) and its screenshots.
//
//   docker compose -f docker-compose.dev.yml exec -T app php /opt/app/docker/dev/seed-loop-chains.php [mask]
//   docker compose -f docker-compose.dev.yml exec -T app php /opt/app/docker/dev/seed-loop-chains.php --clear [mask]
//
// mask: default the corporation mask of the dev character (docker/dev-seed.sh). Holes are named by path from home
// (A, AA, AAB ...), as the hole naming feature does; the far side of each hole is left unnamed. Prints one chain tab per
// scenario as JSON (paste into the browser console: options.chain.tabs = <json>; options.save(); chain.redraw()).
// Scenarios: a) a short loop next to home, b) AAABCA and DEA reach the same system, c) a loop deep in one branch that
// doesn't involve home, d) two holes into the same k-space systems, e) two holes between the same two systems,
// f) several overlapping loops with EOL / crit / destab / frigate holes. Deterministic (fixed random seed); re-running
// replaces the seeded signatures (createdByName 'seed-loop-chains'). Never run against production data.
if (php_sapi_name() !== 'cli') { http_response_code(404); exit(); }
require_once(__DIR__ . '/../../holestats/holestats.inc.php');

$db = new PDO('mysql:host=' . getenv('DB_HOST') . ';port=' . (getenv('DB_PORT') ?: '3306') . ';dbname=' . getenv('DB_NAME') . ';charset=utf8mb4', getenv('DB_USER'), getenv('DB_PASSWORD'));
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

$clear = in_array('--clear', $argv, true);
$args = array_values(array_filter(array_slice($argv, 1), function ($a) { return $a !== '--clear'; }));
$mask = $args[0] ?? null;
if (!$mask) {
    $corp = $db->query("SELECT corporationID FROM characters c JOIN accounts a ON a.id = c.userID WHERE a.username = 'dev' LIMIT 1")->fetchColumn();
    if (!$corp) { fwrite(STDERR, "No dev character: run docker/dev-seed.sh first, or pass a mask\n"); exit(1); }
    $mask = $corp . '.2';
}
if (!holestats_mask_ok($mask)) { fwrite(STDERR, "Not a mask id: $mask\n"); exit(1); }

$db->prepare("DELETE FROM signatures WHERE maskID = ? AND createdByName = 'seed-loop-chains'")->execute([$mask]);	// holes cascade
if ($clear) { echo "Cleared the seeded loop chains of mask $mask\n"; exit(0); }

$data = holestats_game_data();
mt_srand(20261207);

// System pools by space, each system used once across all scenarios (a shared system would join two chains)
$pools = [];
foreach ($data['systems'] as $id => $s) {
    if ($id >= 31000000 && $id < 31002605 && in_array((int) $s['class'], [1, 2, 3, 4, 5, 6], true)) $pools['C' . $s['class']][] = $id;
}
$used = [];
$take = function ($space) use (&$pools, &$used) {
    $list = $pools[$space];
    for ($i = 0; $i < 1000; $i++) {
        $id = $list[mt_rand(0, count($list) - 1)];
        if (!isset($used[$id])) { $used[$id] = true; return $id; }
    }
    throw new RuntimeException("pool $space exhausted");
};
foreach ($data['systems'] as $id => $s) {	// k-space exits: high-sec, low-sec, null-sec (no Pochven)
    if ($id < 30000000 || $id >= 30005000 || $s['class'] || $s['factionID'] === 500026) continue;
    $pools[$s['security'] >= 0.45 ? 'HS' : ($s['security'] > 0.0 ? 'LS' : 'NS')][] = $id;
}
$kspaceMix = ['HS', 'HS', 'LS', 'NS'];
$takeK = function ($space = null) use ($take, $kspaceMix) { return $take($space ?: $kspaceMix[mt_rand(0, count($kspaceMix) - 1)]); };
$jspaceMix = ['C1', 'C2', 'C3', 'C3', 'C4', 'C5', 'C5', 'C6', 'C2', 'C3'];

// A wormhole type that leads to the far system's space (from the near system's space when there is one)
$typeFor = function ($from, $to) use ($data) {
    $fromSpace = holestats_space($from, $data);
    $toSpace = holestats_space($to, $data);
    $fallback = null;
    foreach ($data['wormholes'] as $type => $w) {
        if ($type === 'K162' || $w['leadsTo'] !== $toSpace) continue;
        if (in_array($fromSpace, $w['from'], true)) return $type;
        if (!$fallback) $fallback = $type;
    }
    return $fallback ?: '????';
};

$insSig = $db->prepare("INSERT INTO signatures (signatureID, systemID, type, name, lifeTime, lifeLeft, lifeLength, createdByID, createdByName, modifiedByID, modifiedByName, modifiedTime, maskID)
    VALUES (?, ?, 'wormhole', ?, UTC_TIMESTAMP(), DATE_ADD(UTC_TIMESTAMP(), INTERVAL 1 DAY), 86400, 1, 'seed-loop-chains', 1, 'seed-loop-chains', UTC_TIMESTAMP(), ?)");
$insHole = $db->prepare("INSERT INTO wormholes (initialID, secondaryID, type, parent, life, mass, maskID) VALUES (?, ?, ?, 'initial', ?, ?, ?)");
$sigID = function () {
    $l = 'abcdefghijklmnopqrstuvwxyz';
    return $l[mt_rand(0, 25)] . $l[mt_rand(0, 25)] . $l[mt_rand(0, 25)] . sprintf('%03d', mt_rand(0, 999));
};
$holes = 0;
$hole = function ($from, $to, $name, $opts = []) use ($insSig, $insHole, $sigID, $typeFor, $mask, $db, &$holes) {
    $insSig->execute([$sigID(), $from, $name, $mask]);
    $near = $db->lastInsertId();
    $insSig->execute([$sigID(), $to, '', $mask]);
    $far = $db->lastInsertId();
    $insHole->execute([$near, $far, $opts['type'] ?? $typeFor($from, $to), $opts['life'] ?? 'stable', $opts['mass'] ?? 'stable', $mask]);
    $holes++;
};

/** A chain from home: the named paths in $required first (every prefix a hole), then holes added at random to $target
 * systems, at most $maxDepth deep, skipping the names in $reserved (the loop holes added after); about one in eight new
 * systems is a k-space exit (not explored further).
 * @return [name => systemID] ('' = home) */
$chain = function ($home, array $required, $target, $maxDepth, array $holeOpts = [], array $reserved = []) use ($take, $takeK, $jspaceMix, $hole) {
    $sys = ['' => $home];
    $kspaceNames = [];
    $add = function ($name) use (&$sys, &$kspaceNames, $take, $takeK, $jspaceMix, $hole, $holeOpts) {
        $parent = substr($name, 0, -1);
        $k = mt_rand(0, 7) === 0 && strlen($name) > 1;
        $sys[$name] = $k ? $takeK() : $take($jspaceMix[mt_rand(0, count($jspaceMix) - 1)]);
        if ($k) $kspaceNames[$name] = true;
        $hole($sys[$parent], $sys[$name], $name, $holeOpts[$name] ?? []);
    };
    foreach ($required as $path) {
        for ($i = 1; $i <= strlen($path); $i++) { $p = substr($path, 0, $i); if (!isset($sys[$p])) $add($p); }
    }
    $letters = 'ABCDEFGH';
    $guard = 0;
    while (count($sys) < $target && $guard++ < 5000) {
        $names = array_keys($sys);
        $parent = (string) $names[mt_rand(0, count($names) - 1)];
        if (strlen($parent) >= $maxDepth || isset($kspaceNames[$parent])) continue;
        // fewer holes deeper in, at most 4 from the home system, 3 elsewhere
        $children = count(array_filter($names, function ($n) use ($parent) { return strlen((string) $n) === strlen($parent) + 1 && strpos((string) $n, $parent) === 0; }));
        if ($children >= ($parent === '' ? 4 : 3)) continue;
        for ($i = 0; $i < strlen($letters); $i++) {
            $name = $parent . $letters[$i];
            if (!isset($sys[$name]) && !in_array($name, $reserved, true)) { $add($name); break; }
        }
    }
    return $sys;
};

$tabs = [];
$scenario = function ($key, $title, $home) use (&$tabs) { $tabs[] = ['name' => $key . ') ' . $title, 'systemID' => (string) $home, 'evescout' => false, 'collapsed' => []]; };

// a) A short loop next to home: A, AB, and back home via C (AB's hole ABZ reaches the system C leads to)
$home = $take('C5');
$s = $chain($home, ['AB', 'C'], 48, 5, [], ['ABZ']);
$hole($s['AB'], $s['C'], 'ABZ');
$scenario('a', 'loop by home', $home);

// b) The user's case: AAABCA (6 holes deep) and DEA (3 holes deep) reach the same system; a 9-hole loop
$home = $take('C3');
$s = $chain($home, ['AAABC', 'DEA'], 62, 6, [], ['AAABCA']);
$hole($s['AAABC'], $s['DEA'], 'AAABCA');
$scenario('b', 'AAABCA = DEA', $home);

// c) A loop deep in one branch, not through home: BCAD's hole and BCBA's hole reach the same system
$home = $take('C4');
$s = $chain($home, ['BCADA', 'BCBAA'], 56, 6, [], ['BCADB']);
$hole($s['BCAD'], $s['BCBAA'], 'BCADB');
$scenario('c', 'deep loop', $home);

// d) Through k-space: two holes into the same high-sec system, two into the same low-sec system
$home = $take('C2');
$s = $chain($home, ['AA', 'BA', 'CA', 'DAA'], 50, 5, [], ['AAB', 'DAAB', 'BAB', 'CAB']);
$hs = $takeK('HS');
$ls = $takeK('LS');
$hole($s['AA'], $hs, 'AAB');
$hole($s['DAA'], $hs, 'DAAB');
$hole($s['BA'], $ls, 'BAB');
$hole($s['CA'], $ls, 'CAB');
$scenario('d', 'k-space loop', $home);

// e) Two holes between the same two systems (a loop of 2), next to home and deeper in
$home = $take('C1');
$s = $chain($home, ['A', 'BAA', 'CAB'], 44, 5, [], ['D', 'BAB']);
$hole($home, $s['A'], 'D');
$hole($s['BA'], $s['BAA'], 'BAB', ['life' => 'critical']);
$scenario('e', 'two holes, same pair', $home);

// f) A big chain with several loops sharing systems, EOL / crit / destab / frigate holes on loop holes
$home = $take('C5');
$s = $chain($home, ['AABA', 'ABA', 'BAB', 'BBA', 'CAA', 'CBA', 'DAA'], 78, 6,
    ['AB' => ['mass' => 'destab'], 'BB' => ['life' => 'critical']], ['ABAA', 'BBAA', 'CBAA', 'CAAA', 'AABAA']);
$hole($s['ABA'], $s['BAB'], 'ABAA', ['life' => 'critical']);
$hole($s['BBA'], $s['BAB'], 'BBAA', ['mass' => 'critical']);
$hole($s['CBA'], $s['BBA'], 'CBAA', ['mass' => 'destab']);
$hole($s['CAA'], $s['DAA'], 'CAAA', ['type' => 'Q003']);
$hole($s['AABA'], $s['ABA'], 'AABAA', ['life' => 'critical', 'mass' => 'destab']);
$scenario('f', 'many loops', $home);

fwrite(STDERR, "Seeded $holes holes in mask $mask\n");
echo json_encode($tabs, JSON_UNESCAPED_UNICODE), "\n";
