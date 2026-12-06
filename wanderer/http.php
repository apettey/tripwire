<?php
// Fork-owned: requests to a Wanderer server (wanderer/wanderer.inc.php).
//
// The base URL is typed by a mask admin and fetched by this server, so it is checked like any server-side fetch of a
// user-supplied address (SSRF): https only (http only with WANDERER_ALLOW_HTTP=true), no credentials in the URL, the
// host resolved here and refused when any address is private, loopback, link-local, multicast or reserved (unless
// WANDERER_ALLOW_PRIVATE=true, for a self-hosted Wanderer on the same network or the dev stack's fake one), and the
// request pinned to the address that was checked (CURLOPT_RESOLVE, so DNS can't change between check and request).
// No redirects, 10 s per request (5 s to connect), answers capped at WANDERER_MAX_BYTES. The token goes only in the Authorization header,
// never in a URL or a log line.

const WANDERER_TIMEOUT = 10;
const WANDERER_MAX_BYTES = 8388608;   // 8 MiB: a big map's signatures

/** Whether an IP address may be fetched (public unicast) */
function wanderer_ip_public($ip) {
    return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false
        && !preg_match('/^(0\.|100\.(6[4-9]|[7-9][0-9]|1[01][0-9]|12[0-7])\.|169\.254\.|192\.0\.0\.|198\.1[89]\.|22[4-9]\.|2[3-5][0-9]\.)/', $ip)
        && !preg_match('/^(::|::1|fe[89ab][0-9a-f]:|f[cd][0-9a-f]{2}:|ff[0-9a-f]{2}:|::ffff:)/i', $ip);
}

/** Resolver (tests swap it): host -> [ip, ...] */
function wanderer_resolver(?callable $set = null) {
    static $fn = null;
    if ($set !== null) $fn = $set;
    if ($fn) return $fn;
    return function ($host) {
        if (filter_var($host, FILTER_VALIDATE_IP)) return [$host];
        $ips = [];
        foreach ((array) @dns_get_record($host, DNS_A | DNS_AAAA) as $r) {
            if (isset($r['ip'])) $ips[] = $r['ip'];
            if (isset($r['ipv6'])) $ips[] = $r['ipv6'];
        }
        if (!$ips) { $v4 = @gethostbynamel($host); if ($v4) $ips = $v4; }
        return array_values(array_unique($ips));
    };
}

/**
 * Check a base URL. Returns ['ok' => true, 'base' => normalised "https://host[:port][/path]", 'host', 'port', 'ip']
 * or ['ok' => false, 'error' => plain words].
 */
function wanderer_check_url($url, $allowPrivate = null, $allowHttp = null) {
    $allowPrivate = $allowPrivate ?? wanderer_config_bool('WANDERER_ALLOW_PRIVATE', false);
    $allowHttp = $allowHttp ?? wanderer_config_bool('WANDERER_ALLOW_HTTP', false);
    $url = trim((string) $url);
    if ($url === '' || strlen($url) > 255) return ['ok' => false, 'error' => 'Enter the Wanderer address, e.g. https://wanderer.ltd'];
    $p = parse_url($url);
    if (!$p || empty($p['scheme']) || empty($p['host'])) return ['ok' => false, 'error' => 'That is not a web address'];
    $scheme = strtolower($p['scheme']);
    if ($scheme !== 'https' && !($scheme === 'http' && $allowHttp)) return ['ok' => false, 'error' => 'The address must start with https://'];
    if (isset($p['user']) || isset($p['pass'])) return ['ok' => false, 'error' => 'No user name or password in the address, please'];
    if (isset($p['query']) || isset($p['fragment'])) return ['ok' => false, 'error' => 'Just the server address, without ?... or #...'];
    $host = strtolower(trim($p['host'], '[]'));
    if (!preg_match('/^[a-z0-9.:-]{1,253}$/', $host)) return ['ok' => false, 'error' => 'That host name is not valid'];
    $port = isset($p['port']) ? (int) $p['port'] : ($scheme === 'https' ? 443 : 80);
    $path = rtrim($p['path'] ?? '', '/');
    if ($path !== '' && !preg_match('~^(/[A-Za-z0-9._-]+){1,4}$~', $path)) return ['ok' => false, 'error' => 'That path is not valid'];
    $ips = (wanderer_resolver())($host);
    if (!$ips) return ['ok' => false, 'error' => "Can't find the server " . $host];
    foreach ($ips as $ip) {
        if (!$allowPrivate && !wanderer_ip_public($ip)) return ['ok' => false, 'error' => 'That address is on a private or local network, which this Tripwire does not allow'];
    }
    $base = $scheme . '://' . (strpos($host, ':') !== false ? '[' . $host . ']' : $host) . (isset($p['port']) ? ':' . $port : '') . $path;
    return ['ok' => true, 'base' => $base, 'host' => $host, 'port' => $port, 'ip' => $ips[0]];
}

/** Transport (tests swap it): fn($url, $headers, $pin, $method, $body) -> [status, body, error] ($body: JSON text or null) */
function wanderer_transport(?callable $set = null, $clear = false) {
    static $fn = null;
    if ($clear) $fn = null;
    if ($set !== null) $fn = $set;
    return $fn;
}

/** GET a JSON path of the map. Returns ['status' => int (0 = no answer), 'json' => array|null, 'error' => plain words or null] */
function wanderer_get($baseUrl, $path, $token) {
    return wanderer_request('GET', $baseUrl, $path, $token);
}

/**
 * A request to a path of the map (the push writes with POST / PUT / DELETE; $body is sent as JSON). Returns as
 * wanderer_get. A write answered 2xx without JSON (204) is fine: 'json' => [].
 */
function wanderer_request($method, $baseUrl, $path, $token, ?array $body = null) {
    $check = wanderer_check_url($baseUrl);
    if (!$check['ok']) return ['status' => 0, 'json' => null, 'error' => $check['error']];
    $url = $check['base'] . $path;
    $headers = ['Authorization: Bearer ' . $token, 'Accept: application/json', 'User-Agent: ' . wanderer_user_agent()];
    $text = null;
    if ($body !== null) {
        $text = json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $headers[] = 'Content-Type: application/json';
    }
    $pin = $check['host'] . ':' . $check['port'] . ':' . (strpos($check['ip'], ':') !== false ? '[' . $check['ip'] . ']' : $check['ip']);
    $between = wanderer_between_requests();
    if ($between) $between();   // the worker keeps its event streams read while a run waits on Wanderer
    $transport = wanderer_transport();
    if ($transport) [$status, $answer, $err] = $transport($url, $headers, $pin, $method, $text);
    else [$status, $answer, $err] = wanderer_curl_get($url, $headers, $pin, $method, $text);
    if ($status === 0) return ['status' => 0, 'json' => null, 'error' => $err ?: 'No answer from the server'];
    $json = json_decode((string) $answer, true);
    if ($status >= 200 && $status < 300) {
        if (!is_array($json)) {
            if ($method !== 'GET') return ['status' => $status, 'json' => [], 'error' => null];
            return ['status' => $status, 'json' => null, 'error' => 'The server did not answer with map data (is this a Wanderer address?)'];
        }
        return ['status' => $status, 'json' => $json, 'error' => null];
    }
    return ['status' => $status, 'json' => is_array($json) ? $json : null, 'error' => wanderer_error_text($status, $answer)];
}

/** Called before each request (the worker sets it); null by default */
function wanderer_between_requests(?callable $set = null) {
    static $fn = null;
    if ($set !== null) $fn = $set;
    return $fn;
}

function wanderer_user_agent() {
    $ua = wanderer_config('USER_AGENT');
    return 'Tripwire Wanderer sync' . (defined('VERSION') ? ' ' . VERSION : '') . ($ua !== '' ? ' (' . preg_replace('/[^\x20-\x7e]/', '', $ua) . ')' : '');
}

function wanderer_curl_get($url, array $headers, $pin, $method = 'GET', $send = null) {
    $ch = curl_init($url);
    $body = '';
    $tooBig = false;
    if ($method !== 'GET') curl_setopt($ch, CURLOPT_CUSTOMREQUEST, $method);
    if ($send !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, $send);
    curl_setopt_array($ch, [
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT => WANDERER_TIMEOUT,
        CURLOPT_RESOLVE => [$pin],
        CURLOPT_PROTOCOLS => CURLPROTO_HTTPS | CURLPROTO_HTTP,
        CURLOPT_ENCODING => '',
        CURLOPT_WRITEFUNCTION => function ($ch, $chunk) use (&$body, &$tooBig) {
            if (strlen($body) + strlen($chunk) > WANDERER_MAX_BYTES) { $tooBig = true; return 0; }
            $body .= $chunk;
            return strlen($chunk);
        },
    ]);
    curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $errno = curl_errno($ch);
    $error = curl_error($ch);
    if ($tooBig) return [0, '', 'The answer was too big (over ' . (WANDERER_MAX_BYTES >> 20) . ' MB)'];
    if ($errno) {
        if ($errno === CURLE_OPERATION_TIMEDOUT) return [0, '', 'The server took too long to answer'];
        if ($errno === CURLE_COULDNT_CONNECT) return [0, '', "Can't connect to the server"];
        if ($errno === CURLE_SSL_CACERT || $errno === CURLE_PEER_FAILED_VERIFICATION || $errno === CURLE_SSL_CONNECT_ERROR) return [0, '', 'The server\'s HTTPS certificate was not accepted'];
        return [0, '', 'Connection failed (' . preg_replace('/[^\x20-\x7e]/', '', $error) . ')'];
    }
    return [$status, $body, null];
}

/** An HTTP error in plain words (Wanderer's answers: lib/wanderer_app_web/controllers/plugs/check_map_api_key.ex etc.) */
function wanderer_error_text($status, $body) {
    $text = strtolower(substr((string) $body, 0, 300));
    if ($status === 401 && strpos($text, 'subscription') !== false) return 'Wanderer returned 401: are you sure the map has an active subscription? Wanderer opens the API only for maps with an active subscription';
    if ($status === 401) return 'Token rejected: check the Map API token (401)';
    if ($status === 403) return strpos($text, 'disabled') !== false ? 'The Wanderer server has its API turned off (403)' : 'Access refused (403)';
    if ($status === 404) return 'Map not found: check the map slug (404)';
    if ($status === 429) return 'Wanderer asked us to slow down (429); trying again later';
    if ($status >= 500) return 'Wanderer had a server error (' . $status . '); trying again later';
    if ($status >= 300 && $status < 400) return 'The server redirected elsewhere (' . $status . '); enter the final address';
    return 'Unexpected answer (' . $status . ')';
}
