<?php
// Dev only: a fake Wanderer (https://wanderer.ltd) map API for the local stack (service `wanderer-mock` in
// docker-compose.dev.yml). Never part of the image. The map is docker/dev/wanderer-fixtures/map.json; changes made
// with the /mock/... links below are kept in a state file and announced on the event stream like Wanderer does.
//
// In Mask Admin > Wanderer: address http://wanderer-mock:8080, map otherworld-chain, token dev-wanderer-map-token-1234.
// A second map (several maps per mask): map second-chain, token dev-wanderer-map-token-5678 ("Second Chain": the same
// chain without the hole to J000007, plus a relic site and a gas site of its own); its /mock/... controls take ?map=second-chain.
//
//   GET /api/maps/<slug>/systems | connections | signatures | structures | export      (Bearer token)
//   GET /api/maps/<slug>/events/stream?events=..&last_event_id=..                       (SSE; ends after 120 s)
//   POST /api/maps/<slug>/systems | signatures, PUT signatures/<id> | systems/<id>, DELETE signatures/<id> | connections[/<id>] |
//        systems/<id>     the writes a Tripwire -> Wanderer link makes (docker/dev/wanderer-writes.inc.php)
//   GET /mock/state                              the map as it is now (JSON)
//   GET /mock/view                               the map drawn where its systems are (position_x / position_y), as
//                                                Wanderer's map shows them: 130 x 34 boxes, wormholes solid, gates dashed
//   GET /mock/reset                              back to the fixture
//   GET /mock/eol?conn=<connection id>           mark a connection end of life (time_status 1)
//   GET /mock/mass?conn=<id>&status=0|1|2        set a connection's mass status
//   GET /mock/add-signature?system=<id>&eve_id=ABC-123&group=Relic%20Site&name=..   add a signature
//   GET /mock/delete-signature?eve_id=ABC-123    delete a signature
//   GET /mock/name?system=<id>&name=AA           a system's temporary name, as Wanderer's system dialog sets it ('' clears)
//   GET /mock/sig-name?eve_id=ABC-123&name=AA    a signature's temporary name ('' clears)
//   GET /mock/delete-connection?conn=<id>        delete a connection (and the signatures linked to it)
//   GET /mock/sse?mode=on|off|402|503            event stream on, dropped (404), or refused like wanderer.ltd / a server without SSE
//   GET /mock/api?mode=on|401|500                the REST API answering, or refusing (subscription 401) / failing
//
// Short ids: conn=1 means c0000000-0000-4000-8000-000000000001.
//
//   PHP_CLI_SERVER_WORKERS=8 php -S 0.0.0.0:8080 docker/dev/wanderer-mock.php

$dir = sys_get_temp_dir() . '/wanderer-mock';
@mkdir($dir, 0777, true);
$fixture = __DIR__ . '/wanderer-fixtures/map.json';
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
parse_str((string) parse_url($_SERVER['REQUEST_URI'], PHP_URL_QUERY), $q);
// which map this request is for: the second one by its slug in the API path, or ?map= on a control
$second = preg_match('~^/api/maps/second-chain/~', $path) || ($q['map'] ?? '') === 'second-chain';

function wm_iso($unix) { return gmdate('Y-m-d\TH:i:s', (int) $unix) . '.000000Z'; }

function wm_load_fixture($file) {
    $text = preg_replace_callback('/\{\{now(?:-(\d+)([smhd]))?\}\}/', function ($m) {
        $n = isset($m[1]) ? (int) $m[1] : 0;
        $mult = ['s' => 1, 'm' => 60, 'h' => 3600, 'd' => 86400][$m[2] ?? 's'];
        return wm_iso(time() - $n * $mult);
    }, file_get_contents($file));
    $map = json_decode($text, true);
    if (!empty($GLOBALS['second'])) {
        $map['slug'] = $map['map']['slug'] = 'second-chain';
        $map['map']['id'] = '6a1f1d0e-7f3c-4a7e-9a52-0d7c1b2f3a20';
        $map['map']['name'] = 'Second Chain';
        $map['token'] = 'dev-wanderer-map-token-5678';
        $map['connections'] = array_values(array_filter($map['connections'], function ($c) { return $c['id'] !== 'c0000000-0000-4000-8000-000000000003'; }));
        $map['signatures'] = array_values(array_filter($map['signatures'], function ($s) { return $s['eve_id'] !== 'DEF-456'; }));
        foreach ([['SEC-001', 'Relic Site', 'Forgotten Perimeter Coronation Platform'], ['SEC-002', 'Gas Site', 'Vital Core Reservoir']] as $i => [$eve, $group, $name]) {
            $map['signatures'][] = ['id' => sprintf('52000000-0000-4000-8000-%012d', $i + 1), 'solar_system_id' => 31002238, 'eve_id' => $eve, 'character_eve_id' => '2112625428',
                'name' => $name, 'description' => null, 'temporary_name' => null, 'type' => null, 'linked_system_id' => null, 'kind' => 'Cosmic Signature', 'group' => $group,
                'custom_info' => null, 'deleted' => false, 'inserted_at' => wm_iso(time() - 1800), 'updated_at' => wm_iso(time() - 1800), 'update_forced_at' => null];
        }
    }
    $map['events'] = [];
    $map['seq'] = 0;
    $map['sse'] = 'on';
    $map['api'] = 'on';
    return $map;
}

/** Read-modify-write the state under a lock; $fn(&$state) returns the answer */
function wm_state($dir, $fixture, ?callable $fn = null) {
    $fp = fopen($dir . (!empty($GLOBALS['second']) ? '/state-second.json' : '/state.json'), 'c+');
    flock($fp, $fn ? LOCK_EX : LOCK_SH);
    $state = json_decode(stream_get_contents($fp), true);
    if (!is_array($state) || !isset($state['systems'])) { $state = wm_load_fixture($fixture); $changed = true; }
    $answer = null;
    if ($fn) { $answer = $fn($state); $changed = true; }
    if (!empty($changed) && ($fn || flock($fp, LOCK_EX))) {
        ftruncate($fp, 0);
        rewind($fp);
        fwrite($fp, json_encode($state));
    }
    flock($fp, LOCK_UN);
    fclose($fp);
    return $fn ? $answer : $state;
}

function wm_event(array &$state, $type, array $payload) {
    $state['seq']++;
    $state['events'][] = ['id' => sprintf('01JWMOCK%018d', $state['seq']), 'type' => $type, 'map_id' => $state['map']['id'],
        'timestamp' => gmdate('Y-m-d\TH:i:s\Z'), 'payload' => $payload];
    $state['events'] = array_slice($state['events'], -200);
}

function wm_json($data, $status = 200) {
    http_response_code($status);
    header('Content-Type: application/json');
    echo json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    exit();
}

function wm_conn_id($id) { return ctype_digit((string) $id) ? sprintf('c0000000-0000-4000-8000-%012d', (int) $id) : (string) $id; }

// ---- controls ----
if (strpos($path, '/mock/') === 0) {
    $what = substr($path, 6);
    if ($what === 'state') wm_json(wm_state($dir, $fixture));
    if ($what === 'view') {
        // what the map looks like: each visible system's box at its position (Wanderer's node: 130 x 34, top left at the
        // position), a line between the boxes of each connection; marked systems (locked, status, tag) outlined
        $st = wm_state($dir, $fixture);
        $vis = array_values(array_filter($st['systems'], function ($x) { return $x['visible']; }));
        $at = [];
        foreach ($vis as $x) $at[(int) $x['solar_system_id']] = [(int) $x['position_x'], (int) $x['position_y']];
        $xs = array_column($at, 0) ?: [0];
        $ys = array_column($at, 1) ?: [0];
        $x0 = min($xs) - 40; $y0 = min($ys) - 40;
        $wd = max($xs) + 130 + 40 - $x0; $ht = max($ys) + 34 + 40 - $y0;
        $h = function ($t) { return htmlspecialchars((string) $t, ENT_QUOTES); };
        $svg = '';
        foreach ($st['connections'] as $c) {
            $a = $at[(int) $c['solar_system_source']] ?? null; $b = $at[(int) $c['solar_system_target']] ?? null;
            if (!$a || !$b) continue;
            $svg .= sprintf('<line x1="%d" y1="%d" x2="%d" y2="%d" stroke="%s" stroke-width="2"%s/>', $a[0] + 65, $a[1] + 17, $b[0] + 65, $b[1] + 17,
                (int) $c['type'] === 0 ? '#5b8def' : '#999', (int) $c['type'] === 0 ? '' : ' stroke-dasharray="6 4"');
        }
        foreach ($vis as $x) {
            [$px, $py] = $at[(int) $x['solar_system_id']];
            $marked = !empty($x['locked']) || (int) $x['status'] !== 0 || !empty($x['tag']) || !empty($x['temporary_name']);
            $svg .= sprintf('<rect x="%d" y="%d" width="130" height="34" rx="3" fill="#1e2228" stroke="%s" stroke-width="%d"/><text x="%d" y="%d" fill="#e6e6e6" font-size="13" font-family="sans-serif">%s</text><text x="%d" y="%d" fill="#8a8f98" font-size="10" font-family="sans-serif">%s</text>',
                $px, $py, $marked ? '#e0a33a' : '#4a4f57', $marked ? 2 : 1, $px + 6, $py + 15, $h($x['temporary_name'] ?: $x['name']), $px + 6, $py + 28, $h($x['solar_system_id'] . ($x['tag'] ? ' [' . $x['tag'] . ']' : '')));
        }
        header('Content-Type: text/html; charset=utf-8');
        echo '<!DOCTYPE html><title>' . $h($st['map']['name']) . '</title><body style="margin:0;background:#111418;color:#ccc;font-family:sans-serif">'
            . '<div style="padding:6px 10px">' . $h($st['map']['name']) . ': ' . count($vis) . ' systems, ' . count($st['connections']) . ' connections (fake Wanderer, positions as stored)</div>'
            . sprintf('<svg xmlns="http://www.w3.org/2000/svg" style="max-width:100%%;height:auto" width="%d" height="%d" viewBox="%d %d %d %d">', $wd, $ht, $x0, $y0, $wd, $ht) . $svg . '</svg></body>';
        exit();
    }
    if ($what === 'reset') { wm_state($dir, $fixture, function (&$s) use ($fixture) { $seq = $s['seq'] ?? 0; $s = wm_load_fixture($fixture); $s['seq'] = $seq; }); wm_json(['ok' => true]); }   // event ids keep growing, as Wanderer's ULIDs
    $answer = wm_state($dir, $fixture, function (&$s) use ($what, $q) {
        $now = wm_iso(time());
        if ($what === 'eol' || $what === 'mass') {
            foreach ($s['connections'] as &$c) if ($c['id'] === wm_conn_id($q['conn'] ?? '')) {
                if ($what === 'eol') $c['time_status'] = 1; else $c['mass_status'] = (int) ($q['status'] ?? 1);
                $c['updated_at'] = $now;
                wm_event($s, 'connection_updated', ['connection_id' => $c['id'], 'solar_system_source' => $c['solar_system_source'], 'solar_system_target' => $c['solar_system_target']]);
                return ['ok' => true, 'connection' => $c];
            }
            return ['ok' => false, 'error' => 'no such connection'];
        }
        if ($what === 'delete-connection') {
            foreach ($s['connections'] as $i => $c) if ($c['id'] === wm_conn_id($q['conn'] ?? '')) {
                array_splice($s['connections'], $i, 1);
                $a = $c['solar_system_source']; $b = $c['solar_system_target'];
                foreach ($s['signatures'] as &$sig) {
                    if (($sig['solar_system_id'] === $a && $sig['linked_system_id'] === $b) || ($sig['solar_system_id'] === $b && $sig['linked_system_id'] === $a)) {
                        $sig['deleted'] = true; $sig['updated_at'] = $now;
                        wm_event($s, 'signature_removed', ['solar_system_id' => $sig['solar_system_id'], 'eve_id' => $sig['eve_id']]);
                    }
                }
                wm_event($s, 'connection_removed', ['connection_id' => $c['id'], 'solar_system_source' => $a, 'solar_system_target' => $b]);
                return ['ok' => true];
            }
            return ['ok' => false, 'error' => 'no such connection'];
        }
        if ($what === 'add-signature') {
            $eve = strtoupper((string) ($q['eve_id'] ?? 'NEW-' . rand(100, 999)));
            $sig = ['id' => sprintf('51000000-0000-4000-8000-%012d', 100 + count($s['signatures'])), 'solar_system_id' => (int) ($q['system'] ?? 31002238), 'eve_id' => $eve,
                'character_eve_id' => '2112625428', 'name' => (string) ($q['name'] ?? ''), 'description' => null, 'temporary_name' => null, 'type' => $q['type'] ?? null,
                'linked_system_id' => isset($q['linked']) ? (int) $q['linked'] : null, 'kind' => 'Cosmic Signature', 'group' => (string) ($q['group'] ?? 'Relic Site'),
                'custom_info' => null, 'deleted' => false, 'inserted_at' => $now, 'updated_at' => $now, 'update_forced_at' => null];
            $s['signatures'][] = $sig;
            wm_event($s, 'signature_added', ['solar_system_id' => $sig['solar_system_id'], 'eve_id' => $eve]);
            return ['ok' => true, 'signature' => $sig];
        }
        if ($what === 'delete-signature') {
            foreach ($s['signatures'] as &$sig) if ($sig['eve_id'] === strtoupper((string) ($q['eve_id'] ?? '')) && !$sig['deleted']) {
                $sig['deleted'] = true; $sig['updated_at'] = $now;
                wm_event($s, 'signature_removed', ['solar_system_id' => $sig['solar_system_id'], 'eve_id' => $sig['eve_id']]);
                return ['ok' => true];
            }
            return ['ok' => false, 'error' => 'no such signature'];
        }
        if ($what === 'name') {
            foreach ($s['systems'] as &$x) if ((int) $x['solar_system_id'] === (int) ($q['system'] ?? 0) && $x['visible']) {
                $x['temporary_name'] = trim((string) ($q['name'] ?? '')) === '' ? null : (string) $q['name'];
                $x['updated_at'] = $now;
                wm_event($s, 'system_metadata_changed', ['solar_system_id' => (int) $x['solar_system_id']]);
                return ['ok' => true, 'system' => $x];
            }
            return ['ok' => false, 'error' => 'no such system on the map'];
        }
        if ($what === 'sig-name') {
            foreach ($s['signatures'] as &$sig) if ($sig['eve_id'] === strtoupper((string) ($q['eve_id'] ?? '')) && !$sig['deleted']) {
                $sig['temporary_name'] = trim((string) ($q['name'] ?? '')) === '' ? null : (string) $q['name'];
                $sig['updated_at'] = $now;
                wm_event($s, 'signatures_updated', ['solar_system_id' => $sig['solar_system_id']]);
                return ['ok' => true, 'signature' => $sig];
            }
            return ['ok' => false, 'error' => 'no such signature'];
        }
        if ($what === 'sse') { $s['sse'] = (string) ($q['mode'] ?? 'on'); return ['ok' => true, 'sse' => $s['sse']]; }
        if ($what === 'api') { $s['api'] = (string) ($q['mode'] ?? 'on'); return ['ok' => true, 'api' => $s['api']]; }
        return ['ok' => false, 'error' => 'unknown control'];
    });
    wm_json($answer, $answer['ok'] ? 200 : 404);
}

// ---- the API ----
$method = $_SERVER['REQUEST_METHOD'];
$write = $method !== 'GET';
$route = $write ? '~^/api/maps/([A-Za-z0-9_-]+)/((?:systems|connections|signatures)(?:/[A-Za-z0-9-]+)?)$~' : '~^/api/maps/([A-Za-z0-9_-]+)/(systems|connections|signatures|structures|export|events/stream)$~';
if (!preg_match($route, $path, $m)) wm_json(['error' => 'Not found'], 404);
$state = wm_state($dir, $fixture);
$auth = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
if (!preg_match('/^Bearer (.+)$/', $auth, $t)) wm_json(['error' => "Missing or invalid 'Bearer' token"], 401);
if ($m[1] !== $state['slug'] && $m[1] !== $state['map']['id']) wm_json(['error' => 'Map not found for identifier: ' . $m[1]], 404);
if (!hash_equals($state['token'], $t[1])) wm_json(['error' => 'Unauthorized (invalid token for map)'], 401);
if ($state['api'] === '401') { http_response_code(401); header('Content-Type: text/plain'); echo 'Unauthorized (map subscription not active)'; exit(); }
if ($state['api'] === '500') wm_json(['error' => 'Internal server error'], 500);

if ($write) {
    require_once(__DIR__ . '/wanderer-writes.inc.php');
    $body = json_decode((string) file_get_contents('php://input'), true);
    [$status, $answer] = wm_state($dir, $fixture, function (&$s) use ($method, $m, $q, $body) {
        return wm_write($s, $method, $m[2], $q, is_array($body) ? $body : null, function ($type, $payload) use (&$s) { wm_event($s, $type, $payload); });
    });
    if ($answer === null) { http_response_code($status); exit(); }
    wm_json($answer, $status);
}

$visible = array_values(array_filter($state['systems'], function ($s) { return $s['visible']; }));
$onMap = array_column($visible, 'solar_system_id');
switch ($m[2]) {
    case 'systems':
        wm_json(['data' => ['systems' => $visible, 'connections' => $state['connections']]]);
    case 'connections':
        wm_json(['data' => $state['connections']]);
    case 'signatures':
        wm_json(['data' => array_values(array_filter($state['signatures'], function ($s) use ($onMap) { return !$s['deleted'] && in_array($s['solar_system_id'], $onMap, true); }))]);
    case 'structures':
        wm_json(['data' => $state['structures']]);
    case 'export':
        wm_json(['data' => ['version' => '1.0', 'exported_at' => gmdate('Y-m-d\TH:i:s\Z'), 'map' => $state['map'], 'systems' => $visible, 'connections' => $state['connections']]]);
}

// events/stream
if ($state['sse'] === 'off') wm_json(['error' => 'Not found'], 404);
if ($state['sse'] === '402') wm_json(['error' => 'Active subscription required for SSE', 'code' => 'SUBSCRIPTION_REQUIRED', 'status' => 402], 402);
if ($state['sse'] === '503') { http_response_code(503); header('Content-Type: text/plain'); echo 'Server-Sent Events are disabled on this server'; exit(); }
$wanted = isset($q['events']) && $q['events'] !== '' ? explode(',', $q['events']) : null;
$last = isset($q['last_event_id']) ? (string) $q['last_event_id'] : '';
header('Content-Type: text/event-stream');
header('Cache-Control: no-cache');
header('X-Accel-Buffering: no');
while (ob_get_level()) ob_end_flush();
set_time_limit(0);
$send = function ($type, $id, $data) { echo "event: $type\nid: $id\ndata: " . json_encode($data) . "\n\n"; flush(); };
$send('connected', sprintf('01JWMOCK%018d', 0), ['map_id' => $state['map']['id'], 'server_time' => gmdate('Y-m-d\TH:i:s\Z')]);
// resume: what came after last_event_id; a fresh stream starts at the newest event
$cursor = $last !== '' ? $last : (end($state['events'])['id'] ?? '');
$started = time();
$keepalive = time();
while (time() - $started < 120 && !connection_aborted()) {
    $state = wm_state($dir, $fixture);
    if ($state['sse'] !== 'on') break;
    foreach ($state['events'] as $ev) {
        if (strcmp($ev['id'], $cursor) <= 0) continue;
        $cursor = $ev['id'];
        if ($wanted && !in_array($ev['type'], $wanted, true)) continue;
        $send($ev['type'], $ev['id'], $ev);
    }
    if (time() - $keepalive >= 15) { echo ": keepalive\n\n"; flush(); $keepalive = time(); }
    sleep(1);
}
