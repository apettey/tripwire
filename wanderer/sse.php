<?php
// Fork-owned: Wanderer's event stream (Server-Sent Events) for the sync worker (wanderer/wanderer.inc.php).
//
// Wanderer (lib/wanderer_app_web/controllers/api/events_controller.ex): GET /api/maps/<map>/events/stream with the Map
// API token as Bearer; ?events=a,b filters the event types, ?last_event_id=<ULID> replays what came after that event.
// Frames are "event: <type>\nid: <ULID>\ndata: <json>\n\n", ": keepalive" comments every 30 s, a "connected" event
// first. Refusals are JSON {error, code, status}: 503 SSE_GLOBALLY_DISABLED, 403 SSE_DISABLED_FOR_MAP / SSE_NOT_AVAILABLE, 402
// SUBSCRIPTION_REQUIRED (wanderer.ltd: subscribed maps only), 401 / 404 bad token / map, 429 connection limits.
// The worker never applies an event itself: any map event schedules a debounced snapshot sync (the snapshot is the one
// source of truth), so events we don't know yet do no harm.

// Event types that change what the sync imports (characters, kills, ACLs and rally points are left out)
const WANDERER_SSE_EVENTS = ['add_system', 'deleted_system', 'system_renamed', 'system_metadata_changed', 'signatures_updated',
    'signature_added', 'signature_removed', 'connection_added', 'connection_removed', 'connection_updated'];
const WANDERER_SSE_STALL = 95;          // no byte for this long (keepalives come every 30 s): the stream is dead
const WANDERER_SSE_UNAVAILABLE = 3600;  // the map has no stream (402 / 403 / 503): ask again after this long

/**
 * Parse SSE text. $buffer: everything received and not parsed yet (in/out: what is left of an unfinished frame).
 * Returns the complete events: [['event' => type ('message' if none), 'id' => id or null, 'data' => text]]. Comments
 * (": keepalive") give no event. Handles \n, \r\n and \r line ends (a \r at the end waits for the next
 * chunk: it may be the first half of a \r\n split between two chunks).
 */
function wanderer_sse_parse(&$buffer) {
    $events = [];
    $tail = '';
    if (substr($buffer, -1) === "\r") { $tail = "\r"; $buffer = substr($buffer, 0, -1); }
    $buffer = str_replace(["\r\n", "\r"], "\n", $buffer);
    while (($pos = strpos($buffer, "\n\n")) !== false) {
        $frame = substr($buffer, 0, $pos);
        $buffer = (string) substr($buffer, $pos + 2);
        $ev = ['event' => 'message', 'id' => null, 'data' => []];
        $any = false;
        foreach (explode("\n", $frame) as $line) {
            if ($line === '' || $line[0] === ':') continue;
            $colon = strpos($line, ':');
            $field = $colon === false ? $line : substr($line, 0, $colon);
            $value = $colon === false ? '' : substr($line, $colon + 1);
            if ($value !== '' && $value[0] === ' ') $value = substr($value, 1);
            if ($field === 'event') { $ev['event'] = $value; $any = true; }
            elseif ($field === 'id') { $ev['id'] = $value; $any = true; }
            elseif ($field === 'data') { $ev['data'][] = $value; $any = true; }
        }
        if (!$any) continue;
        $ev['data'] = implode("\n", $ev['data']);
        $events[] = $ev;
    }
    if (strlen($buffer) > 1048576) $buffer = '';   // a frame over 1 MiB: drop it (Wanderer's are small)
    $buffer .= $tail;
    return $events;
}

/** What a refusal of the stream means: ['retry' => seconds, 'status' => plain words, 'unavailable' => bool (the map has no stream)] */
function wanderer_sse_refusal($status, $body) {
    $code = '';
    $json = json_decode((string) $body, true);
    if (is_array($json) && isset($json['code'])) $code = (string) $json['code'];
    if ($status === 402 || $code === 'SUBSCRIPTION_REQUIRED') return ['retry' => WANDERER_SSE_UNAVAILABLE, 'unavailable' => true, 'status' => 'Live updates need a subscribed Wanderer map'];
    if ($code === 'SSE_NOT_AVAILABLE') return ['retry' => WANDERER_SSE_UNAVAILABLE, 'unavailable' => true, 'status' => 'Wanderer has no live updates for this map'];
    if ($code === 'SSE_DISABLED_FOR_MAP') return ['retry' => WANDERER_SSE_UNAVAILABLE, 'unavailable' => true, 'status' => 'Live updates are turned off for this map in Wanderer'];
    if ($status === 503 || $code === 'SSE_GLOBALLY_DISABLED') return ['retry' => WANDERER_SSE_UNAVAILABLE, 'unavailable' => true, 'status' => 'This Wanderer server has live updates turned off'];
    if ($status === 404 && $code === '') return ['retry' => WANDERER_SSE_UNAVAILABLE, 'unavailable' => true, 'status' => 'This Wanderer server has no live updates'];
    if ($status === 401) return ['retry' => 600, 'unavailable' => false, 'status' => 'Live updates: token rejected'];
    if ($status === 404) return ['retry' => 600, 'unavailable' => false, 'status' => 'Live updates: map not found'];
    if ($status === 429) return ['retry' => 300, 'unavailable' => false, 'status' => 'Live updates: too many connections to this map, trying again later'];
    return ['retry' => 60, 'unavailable' => false, 'status' => 'Live updates: unexpected answer (' . (int) $status . ')'];
}

/** Stream URL for a map, resuming after $lastEventID when there is one */
function wanderer_sse_url($base, $slug, $lastEventID) {
    $q = ['events' => implode(',', WANDERER_SSE_EVENTS)];
    if ($lastEventID !== null && $lastEventID !== '' && preg_match('/^[0-9A-Za-z]{10,40}$/', $lastEventID)) $q['last_event_id'] = $lastEventID;
    return rtrim($base, '/') . '/api/maps/' . rawurlencode($slug) . '/events/stream?' . http_build_query($q);
}

/**
 * Several event streams at once without blocking (curl_multi). Each stream: maskID => [handle, buffer, status, body
 * (refusal text), lastByteAt, startedAt]. poll() runs curl for up to $wait seconds and returns what happened:
 * [['mask', 'type' => 'open' | 'event' | 'closed', 'event' => parsed event, 'status' => HTTP status, 'body' => text, 'error' => text]].
 */
class WandererStreams {
    private $multi;
    private $streams = [];
    private $lastPollAt = null;

    public function __construct() { $this->multi = curl_multi_init(); }

    public function has($mask) { return isset($this->streams[(string) $mask]); }
    public function masks() { return array_keys($this->streams); }

    public function open($mask, $url, $token, $pin) {
        $mask = (string) $mask;
        $this->close($mask);
        $ch = curl_init($url);
        $s = ['handle' => $ch, 'buffer' => '', 'status' => 0, 'body' => '', 'lastByteAt' => time(), 'startedAt' => time(), 'opened' => false, 'queue' => []];
        $this->streams[$mask] = &$s;
        curl_setopt_array($ch, [
            CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $token, 'Accept: text/event-stream', 'Cache-Control: no-cache', 'User-Agent: ' . wanderer_user_agent()],
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => WANDERER_TIMEOUT,
            CURLOPT_RESOLVE => [$pin],
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS | CURLPROTO_HTTP,
            CURLOPT_HEADERFUNCTION => function ($ch, $line) use (&$s) {
                if (preg_match('~^HTTP/\S+\s+(\d{3})~', $line, $m)) $s['status'] = (int) $m[1];
                return strlen($line);
            },
            CURLOPT_WRITEFUNCTION => function ($ch, $chunk) use (&$s) {
                $s['lastByteAt'] = time();
                if ($s['status'] !== 200) {
                    if (strlen($s['body']) < 4096) $s['body'] .= substr($chunk, 0, 4096);
                    return strlen($chunk);
                }
                if (!$s['opened']) { $s['opened'] = true; $s['queue'][] = ['type' => 'open']; }
                $s['buffer'] .= $chunk;
                foreach (wanderer_sse_parse($s['buffer']) as $ev) $s['queue'][] = ['type' => 'event', 'event' => $ev];
                return strlen($chunk);
            },
        ]);
        curl_multi_add_handle($this->multi, $ch);
        unset($s);
    }

    public function close($mask) {
        $mask = (string) $mask;
        if (!isset($this->streams[$mask])) return;
        $ch = $this->streams[$mask]['handle'];
        curl_multi_remove_handle($this->multi, $ch);
        $this->streams[$mask]['handle'] = null;   // break the handle -> callback -> state -> handle cycle (memory stays flat)
        unset($this->streams[$mask]);
    }

    /** Reads what has arrived without waiting (between a run's requests); the happenings wait for the next poll() */
    public function pump() {
        if (!$this->streams) return;
        do { $code = curl_multi_exec($this->multi, $running); } while ($code === CURLM_CALL_MULTI_PERFORM);
        $this->lastPollAt = time();
    }

    /** Run for up to $wait seconds; returns the happenings */
    public function poll($wait = 1.0) {
        $out = [];
        if (!$this->streams) { usleep((int) ($wait * 1000000)); $this->lastPollAt = time(); return $out; }
        // Time nobody read the streams (a long run) doesn't count as silence from the server
        $gap = $this->lastPollAt === null ? 0 : time() - $this->lastPollAt;
        if ($gap > 5) foreach ($this->streams as &$g) $g['lastByteAt'] += $gap;
        unset($g);
        do { $code = curl_multi_exec($this->multi, $running); } while ($code === CURLM_CALL_MULTI_PERFORM);
        curl_multi_select($this->multi, $wait);
        do { $code = curl_multi_exec($this->multi, $running); } while ($code === CURLM_CALL_MULTI_PERFORM);
        $done = [];
        while ($info = curl_multi_info_read($this->multi)) {
            foreach ($this->streams as $mask => $s) if ($s['handle'] === $info['handle']) $done[$mask] = curl_error($info['handle']) ?: ($info['result'] ? 'error ' . $info['result'] : '');
        }
        foreach ($this->streams as $mask => &$s) {
            foreach ($s['queue'] as $q) $out[] = ['mask' => (string) $mask] + $q;
            $s['queue'] = [];
            if (!isset($done[$mask]) && time() - $s['lastByteAt'] > WANDERER_SSE_STALL) $done[$mask] = 'no data for ' . WANDERER_SSE_STALL . ' s';
        }
        unset($s);
        $this->lastPollAt = time();
        foreach ($done as $mask => $error) {
            $s = $this->streams[$mask];
            $out[] = ['mask' => (string) $mask, 'type' => 'closed', 'status' => $s['status'], 'body' => $s['body'], 'error' => $error, 'opened' => $s['opened']];
            $this->close($mask);
        }
        return $out;
    }
}
