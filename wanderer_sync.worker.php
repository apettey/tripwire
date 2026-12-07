<?php
// Fork-owned: Wanderer map sync worker (see docker/README.md#wanderer-map-sync and wanderer/wanderer.inc.php).
//
// Long-running CLI process (supervisord [program:wanderer-sync]); the only process that reads Wanderer maps (the web
// request only ever does "Test connection"). For every enabled link (a mask may link several maps; runs of one mask take
// turns, the mask's lock) it
//   - keeps one event stream (SSE) open when the map offers one and "Use live updates" is on: any map event schedules a
//     snapshot sync 5 s later (more events in that time: still one; at most one every 30 s), and a full snapshot runs at
//     least every 15 minutes;
//   - otherwise (no stream, or while it is down) syncs every N minutes (the link's interval);
//   - runs at once on "Sync now" (Mask Admin sets requestedAt; picked up within 2 s).
// Every run's outcome goes to the link's history, and a link failing for a while to the mask's Discord (once per outage,
// and once when it recovers: wanderer/history.php); so do the event stream's refusals and reconnects (history only).
// A run reads /systems (with connections), /signatures and /structures and reconciles them (wanderer/sync.php). A
// failing map backs off (up to 30 minutes) without holding up the others; streams are non-blocking (curl_multi).
// With several containers on one database a MySQL named lock ('wanderer-sync') makes one of them the active worker.
//
// Links in the other direction (push, Tripwire -> Wanderer; wanderer/push.php) have no stream: every 2 s the worker
// reads a fingerprint of the mask's signatures and wormholes, and a change is pushed WANDERER_PUSH_DEBOUNCE s later (at
// most one change-driven run every WANDERER_PUSH_GAP s); a full run also comes every N minutes (the mask's interval),
// which carries life left running out into EOL and notices what Wanderer users deleted.
//
// Links both ways (wanderer/both.php) are import links with a stream or polling as above, whose fingerprint is read too:
// a change in Tripwire asks for a run WANDERER_PUSH_DEBOUNCE s later (at most one every WANDERER_PUSH_GAP s, not while
// the link backs off). Every run of such a link is a push and then an import.
//
//   php wanderer_sync.worker.php

if (php_sapi_name() !== 'cli') {
    http_response_code(404);
    exit();
}

register_shutdown_function(function () {
    $error = error_get_last();
    if ($error && in_array($error['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR], true)) sleep(30);
});

chdir(__DIR__);
require('config.php');
if (is_file(__DIR__ . '/settings.php')) require_once(__DIR__ . '/settings.php');   // VERSION for the User-Agent
require_once(__DIR__ . '/wanderer/sync.php');
require_once(__DIR__ . '/wanderer/both.php');
require_once(__DIR__ . '/wanderer/sse.php');

const WS_CONFIG_EVERY    = 2;     // re-read the links (and "Sync now") this often (s)
const WS_HEARTBEAT_EVERY = 300;
const WS_BACKOFF_MAX     = 120;
const WS_RUNS_BUDGET     = 20;    // runs in one pass stop after this long (s); the rest run in the next pass, streams read in between
const WS_STREAM_STEADY   = 60;    // a stream up this long counts as working again (its reconnect backoff starts over)

function ws_log($message) {
    fwrite(STDOUT, '[wanderer-sync] ' . gmdate('Y-m-d H:i:s') . ' ' . $message . "\n");
}

function ws_connect() {
    $mysql = null;
    include(__DIR__ . '/db.inc.php');
    if (!($mysql instanceof PDO)) throw new RuntimeException('could not connect to the database');
    $mysql->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $mysql->query('SELECT 1');
    wanderer_ensure_schema($mysql);
    return $mysql;
}

function ws_leader(PDO $db) {
    $stmt = $db->prepare("SELECT IS_USED_LOCK(CONCAT(LEFT(DATABASE(), 40), '.wanderer-sync')) = CONNECTION_ID()");
    $stmt->execute();
    if ((int) $stmt->fetchColumn() === 1) return true;
    return (int) $db->query("SELECT GET_LOCK(CONCAT(LEFT(DATABASE(), 40), '.wanderer-sync'), 0)")->fetchColumn() === 1;
}

/** A link's stream status. $event: an event came in (lastEventAt); $eventID: its id, kept as the resume point only when it looks like one */
function ws_status(PDO $db, $link, $mode, $sseStatus, $event = false, $eventID = null) {
    $validID = $eventID !== null && preg_match('/^[0-9A-Za-z]{10,40}$/', $eventID);
    $sql = 'UPDATE fork_wanderer_maps SET mode = ?, sseStatus = ?' . ($event ? ', lastEventAt = UTC_TIMESTAMP()' : '') . ($validID ? ', lastEventID = ?' : '') . ' WHERE linkID = ?';
    $args = [$mode, mb_substr((string) $sseStatus, 0, 120)];
    if ($validID) $args[] = $eventID;
    $args[] = (int) $link;
    $db->prepare($sql)->execute($args);
}

/** "mask 123.4 link 5" ($row: the link, when the pass still has it) */
function ws_label(?array $row, $link) {
    return $row ? wanderer_link_label($row) : 'link ' . (int) $link;
}

function ws_run() {
    ws_log('starting (WANDERER_SYNC_ENABLED=' . (wanderer_enabled() ? 'true' : 'false') . ', private addresses ' . (wanderer_config_bool('WANDERER_ALLOW_PRIVATE', false) ? 'allowed' : 'refused')
        . ', token encryption ' . (wanderer_secret_key() ? 'on' : 'OFF: set WANDERER_SECRET_KEY or DISCORD_SECRET_KEY') . ')');
    $db = null;
    $streams = new WandererStreams();
    $rows = [];
    $pushRows = [];
    $lastConfig = 0;
    $lastSweep = 0;
    $lastHeartbeat = time();
    $leader = null;
    $backoff = 0;
    // (all keyed by linkID; the streams too)
    $debounce = [];     // link => unix time of the snapshot an event asked for
    $sseRetry = [];     // link => unix time to try the stream again
    $sseFails = [];     // link => dropped streams in a row
    $openedAt = [];     // link => unix time the stream's first byte came
    $dropRunAt = [];    // link => unix time a dropped stream last asked for a snapshot
    $live = [];         // link => stream connected
    $opened = [];       // link => updatedAt of the config the stream was opened with
    $pushedFp = [];     // push links: link => its mask's chain fingerprint the last push run read
    $pushDue = [];      // push links: link => unix time a change asked for a run
    $bothRows = [];     // links both ways (also in $rows): link => true
    $totals = ['runs' => 0, 'failed' => 0, 'events' => 0];
    wanderer_between_requests(function () use ($streams) { $streams->pump(); });

    while (true) {
        try {
            if ($db === null) {
                $db = ws_connect();
                ws_log('connected to the database');
            }
            if (!wanderer_enabled()) {
                foreach ($streams->masks() as $m) $streams->close($m);
                sleep(30);
                continue;
            }
            $now = time();
            if ($now - $lastConfig >= WS_CONFIG_EVERY) {
                $lastConfig = $now;
                $isLeader = ws_leader($db);
                if ($isLeader !== $leader) ws_log($isLeader ? 'active' : 'standby (another process holds the lock)');
                $leader = $isLeader;
                if (!$leader) { foreach ($streams->masks() as $m) $streams->close($m); $live = []; sleep(WS_CONFIG_EVERY); continue; }
                // the history of links that are gone (hourly; a problem here must not stop the sync)
                if ($now - $lastSweep >= 3600) {
                    $lastSweep = $now;
                    try { wanderer_history_sweep($db); } catch (Throwable $e) { ws_log('could not sweep the link history: ' . $e->getMessage()); }
                    try { wanderer_routes_sweep($db); } catch (Throwable $e) { ws_log('could not sweep the kept route holes: ' . $e->getMessage()); }
                }
                $rows = [];
                $pushRows = [];
                $bothRows = [];
                foreach ($db->query('SELECT * FROM fork_wanderer_maps WHERE enabled = 1 ORDER BY linkID')->fetchAll(PDO::FETCH_ASSOC) as $r) {
                    $dir = wanderer_direction($r);
                    if ($dir === 'push') $pushRows[(int) $r['linkID']] = $r;
                    else $rows[(int) $r['linkID']] = $r;
                    if ($dir === 'both') $bothRows[(int) $r['linkID']] = true;
                }
                // a mask's chain fingerprint, read once per pass (several links of a mask share it)
                $fps = [];
                $fpOf = function ($mask) use ($db, &$fps) {
                    if (!isset($fps[$mask])) $fps[$mask] = wanderer_push_fingerprint($db, $mask);
                    return $fps[$mask];
                };
                foreach (array_keys($pushedFp + $pushDue) as $m) if (!isset($pushRows[$m]) && !isset($bothRows[$m])) unset($pushedFp[$m], $pushDue[$m]);
                // Both ways: a change in Tripwire asks for a run as a Wanderer event does (not while the link backs off)
                foreach ($bothRows as $m => $_) {
                    $fp = $fpOf((string) $rows[$m]['maskID']);
                    if (array_key_exists($m, $pushedFp) && $fp === $pushedFp[$m]) continue;
                    $next = $rows[$m]['nextRunAt'] === null ? 0 : strtotime($rows[$m]['nextRunAt'] . ' UTC');
                    if ((int) $rows[$m]['failures'] > 0 && $next > $now) continue;
                    if (!isset($debounce[$m])) $debounce[$m] = $now + WANDERER_PUSH_DEBOUNCE;
                }

                // Streams: open for live links, close for links gone / changed / turned off / now pushing
                foreach ($streams->masks() as $m) {
                    if (!isset($rows[$m]) || !(int) $rows[$m]['live'] || ($opened[$m] ?? '') !== $rows[$m]['updatedAt']) {
                        $streams->close($m);
                        unset($live[$m]);
                        if (isset($rows[$m])) ws_status($db, $m, 'polling', '');
                    }
                }
                foreach ($rows as $m => $r) {
                    if (!(int) $r['live'] || $streams->has($m) || ($sseRetry[$m] ?? 0) > $now || $r['firstImportAt'] === null) continue;
                    $token = wanderer_unseal($r['token']);
                    $check = wanderer_check_url($r['baseUrl']);
                    if ($token === null || !$check['ok']) { $sseRetry[$m] = $now + 600; continue; }
                    $pin = $check['host'] . ':' . $check['port'] . ':' . (strpos($check['ip'], ':') !== false ? '[' . $check['ip'] . ']' : $check['ip']);
                    $streams->open($m, wanderer_sse_url($check['base'], $r['mapSlug'], $r['lastEventID']), $token, $pin);
                    $opened[$m] = $r['updatedAt'];
                }

                // Runs that are due: asked for ("Sync now"), an event's snapshot (at most every WANDERER_EVENT_GAP s), the
                // interval (or 15 min with a live stream). A pass stops after WS_RUNS_BUDGET s so the streams are read.
                $passStart = time();
                foreach ($rows as $m => $r) {
                    if (time() - $passStart >= WS_RUNS_BUDGET) break;
                    $lastRun = $r['lastRunAt'] === null ? 0 : strtotime($r['lastRunAt'] . ' UTC');
                    $reason = null;
                    if ($r['requestedAt'] !== null) $reason = 'requested';
                    elseif (isset($debounce[$m]) && $debounce[$m] <= $now && $lastRun + (isset($bothRows[$m]) ? WANDERER_PUSH_GAP : WANDERER_EVENT_GAP) <= $now) $reason = 'event';
                    // (both ways: a full check at the interval also with a live stream: the push's time-based changes, e.g. a
                    // hole's time left, don't move the fingerprint)
                    elseif (!empty($live[$m]) && !isset($bothRows[$m])) { if ($r['lastRunAt'] === null || strtotime($r['lastRunAt'] . ' UTC') + WANDERER_LIVE_RECONCILE <= $now) $reason = 'reconcile'; }
                    elseif ($r['nextRunAt'] === null || strtotime($r['nextRunAt'] . ' UTC') <= $now) $reason = 'interval';
                    if ($reason === null) continue;
                    $pending = $debounce[$m] ?? null;
                    unset($debounce[$m]);
                    // (clears "Sync now" once it really runs)
                    $result = isset($bothRows[$m]) ? wanderer_both_mask($db, $r, $reason) : wanderer_sync_mask($db, $r, $reason);
                    $streams->pump();
                    if (!empty($result['busy'])) { if ($pending !== null) $debounce[$m] = $pending; continue; }
                    // both ways: the chain as the push read it (a change made during the run is seen at the next pass)
                    if (isset($result['fingerprint'])) $pushedFp[$m] = $result['fingerprint'];
                    $totals['runs']++;
                    if (!$result['ok']) $totals['failed']++;
                    else {
                        $c = $result['counts'];
                        if ($c['created'] || $c['updated'] || $c['removed'] || $c['adopted'] || $c['missing'] || $c['held'] || $reason !== 'interval') {
                            ws_log(ws_label($rows[$m] ?? $pushRows[$m] ?? null, $m) . " ($reason): created {$c['created']}, adopted {$c['adopted']}, updated {$c['updated']}, removed {$c['removed']}" . ($c['missing'] && !$c['held'] ? ", {$c['missing']} missing (removed if still gone next time)" : '')
                                . ($c['held'] ? ', removals held: ' . wanderer_held_text($c['held']) : '') . ($c['errors'] ? ", {$c['errors']} errors" : ''));
                        }
                        if (isset($result['push'])) {
                            $pc = $result['push'];
                            if ($pc['created'] || $pc['adopted'] || $pc['updated'] || $pc['removed'] || $pc['dismissed'] || $pc['errors']) {
                                ws_log(ws_label($rows[$m] ?? $pushRows[$m] ?? null, $m) . " push ($reason): created {$pc['created']}, linked {$pc['adopted']}, updated {$pc['updated']}, removed {$pc['removed']}"
                                    . ($pc['dismissed'] ? ", {$pc['dismissed']} left alone (deleted in Wanderer)" : '') . ($pc['errors'] ? ", {$pc['errors']} errors" : ''));
                            }
                        }
                        if (!empty($live[$m]) && !isset($bothRows[$m])) $db->prepare('UPDATE fork_wanderer_maps SET nextRunAt = ? WHERE linkID = ?')->execute([wanderer_utc(time() + WANDERER_LIVE_RECONCILE), $m]);
                    }
                }

                // Push links: a change of the mask's chain (its fingerprint) asks for a run; "Sync now" and the interval too.
                // A link that keeps failing waits for its backoff (nextRunAt) whatever changes meanwhile.
                foreach ($pushRows as $m => $r) {
                    $fp = $fpOf((string) $r['maskID']);
                    if (!array_key_exists($m, $pushedFp) || $fp !== $pushedFp[$m]) { if (!isset($pushDue[$m])) $pushDue[$m] = $now + WANDERER_PUSH_DEBOUNCE; }
                    if (time() - $passStart >= WS_RUNS_BUDGET) continue;
                    $lastRun = $r['lastRunAt'] === null ? 0 : strtotime($r['lastRunAt'] . ' UTC');
                    $next = $r['nextRunAt'] === null ? 0 : strtotime($r['nextRunAt'] . ' UTC');
                    $backingOff = (int) $r['failures'] > 0 && $next > $now;
                    $reason = null;
                    if ($r['requestedAt'] !== null) $reason = 'requested';
                    elseif (isset($pushDue[$m]) && $pushDue[$m] <= $now && $lastRun + WANDERER_PUSH_GAP <= $now && !$backingOff) $reason = 'change';
                    elseif ($next <= $now) $reason = 'interval';
                    if ($reason === null) continue;
                    $result = wanderer_push_mask($db, $r, $reason);
                    $streams->pump();
                    if (!empty($result['busy'])) continue;
                    unset($pushDue[$m]);
                    // a run saw the chain as it was when it started; a change made during the run is seen at the next pass
                    $pushedFp[$m] = $result['fingerprint'] ?? $fp;
                    $totals['runs']++;
                    if (!$result['ok']) { $totals['failed']++; continue; }
                    $c = $result['counts'];
                    if ($c['created'] || $c['adopted'] || $c['updated'] || $c['removed'] || $c['dismissed'] || $c['errors'] || $reason === 'requested') {
                        ws_log(ws_label($rows[$m] ?? $pushRows[$m] ?? null, $m) . " push ($reason): created {$c['created']}, adopted {$c['adopted']}, updated {$c['updated']}, removed {$c['removed']}"
                            . ($c['dismissed'] ? ", {$c['dismissed']} left alone (deleted in Wanderer)" : '') . ($c['pending'] ? ", {$c['pending']} for the next run" : '')
                            . ($c['errors'] ? ", {$c['errors']} errors" : ''));
                    }
                }
            }

            foreach ($streams->poll(1.0) as $h) {
                $m = $h['mask'];
                if ($h['type'] === 'open') {
                    $live[$m] = true;
                    $openedAt[$m] = time();   // the backoff starts over only once it stays up (WS_STREAM_STEADY)
                    ws_status($db, $m, 'live', 'Connected');
                    wanderer_history_live($db, $m, null);   // (a recovery row when it was refused before)
                    ws_log(ws_label($rows[$m] ?? $pushRows[$m] ?? null, $m) . ": live updates connected");
                } elseif ($h['type'] === 'event') {
                    $ev = $h['event'];
                    if ($ev['event'] === 'connected') continue;
                    $totals['events']++;
                    if (!isset($debounce[$m])) $debounce[$m] = time() + WANDERER_DEBOUNCE;
                    ws_status($db, $m, 'live', 'Connected', true, $ev['id']);   // an odd id keeps the old resume point
                } elseif ($h['type'] === 'closed') {
                    unset($live[$m]);
                    if ($h['status'] && $h['status'] !== 200) {
                        $ref = wanderer_sse_refusal($h['status'], $h['body']);
                        $sseRetry[$m] = time() + $ref['retry'];
                        ws_status($db, $m, 'polling', $ref['status']);
                        // a refusal is a problem in the link's history; a map or server without live updates is not
                        if (empty($ref['unavailable'])) wanderer_history_live($db, $m, $ref['status']);
                        ws_log(ws_label($rows[$m] ?? $pushRows[$m] ?? null, $m) . ": " . $ref['status'] . ' (HTTP ' . $h['status'] . ')');
                    } else {
                        if (!empty($h['opened']) && time() - ($openedAt[$m] ?? time()) >= WS_STREAM_STEADY) $sseFails[$m] = 0;
                        unset($openedAt[$m]);
                        $sseFails[$m] = ($sseFails[$m] ?? 0) + 1;
                        $wait = min(300, 5 * (2 ** min(6, $sseFails[$m] - 1)));
                        $sseRetry[$m] = time() + $wait;
                        ws_status($db, $m, 'polling', 'Live updates dropped; reconnecting');
                        ws_log(ws_label($rows[$m] ?? $pushRows[$m] ?? null, $m) . ": stream closed (" . ($h['error'] ?: 'by the server') . "), reconnecting in {$wait}s");
                        // anything missed while it was down: the resume (last_event_id) replays it, and a snapshot catches the
                        // rest (at most once per the mask's interval, so a server that keeps dropping us doesn't cause a run each time)
                        $every = 60 * max(1, (int) ($rows[$m]['intervalMin'] ?? 2));
                        if (time() - ($dropRunAt[$m] ?? 0) >= $every) { $dropRunAt[$m] = time(); $debounce[$m] = time() + WANDERER_DEBOUNCE; }
                    }
                }
            }

            if (time() - $lastHeartbeat >= WS_HEARTBEAT_EVERY) {
                $lastHeartbeat = time();
                gc_collect_cycles();
                ws_log("heartbeat: {$totals['runs']} runs ({$totals['failed']} failed), {$totals['events']} events since start; " . (count($rows) - count($bothRows)) . ' import links, ' . count($pushRows) . ' push links, ' . count($bothRows) . ' both ways, '
                    . count($live) . ' live; memory ' . round(memory_get_usage() / 1048576, 1) . ' MB');
            }
            $backoff = 0;
        } catch (Throwable $error) {
            $backoff = $backoff ? min($backoff * 2, WS_BACKOFF_MAX) : 5;
            ws_log('error: ' . $error->getMessage() . "; retrying in {$backoff}s");
            if ($error instanceof PDOException) { $db = null; $leader = null; }
            sleep($backoff);
        }
    }
}

wanderer_log_sink('ws_log');
ws_run();
