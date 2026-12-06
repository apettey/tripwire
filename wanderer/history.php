<?php
// Fork-owned: a Wanderer link's problem history and its Discord alerts (#207; docs: docker/README.md#wanderer-map-sync).
//
// History (fork_wanderer_history, shown per link in Mask Admin > Wanderer): every run of a link ends in
// wanderer_history_failed() (the run failed: wanderer_record_failure) or wanderer_history_succeeded() (it ran, maybe with a
// problem of one half: changes Wanderer refused, the sending half of a link both ways). The event stream's refusals and
// reconnects come from the worker (ws_status: wanderer_history_live()).
//   - a problem is one row per error: the same error again (same source and direction, nothing recovered in between) adds
//     to its row (repeats, lastAt) instead of a new one;
//   - a run without a problem after problems adds a 'recovered' row (its firstAt: when those problems began); so does the
//     stream connecting again after a refusal;
//   - only the newest WANDERER_HISTORY_KEEP rows of a link are kept (and shown), and the open outage's first run problem
//     (its start); Disconnect, or pointing the link at another map or direction, deletes them.
// Discord alert (outbox kinds 'wandererDown' / 'wandererUp', text: discord/wanderer_alert.php): an outage is the run
// problems after the last recovery in the history (failed runs, and runs that worked with one half's error, e.g. a
// both-ways link whose token may read but not write). Once it spans WANDERER_ALERT_RUNS runs (the problems' repeats) and
// WANDERER_ALERT_SECONDS, one message goes to the mask's Discord; alertedAt marks the outage as told (set in the same
// transaction as the message is queued, so it is queued once whatever runs). The first run without a problem ends it
// (the recovery row) and, when the alert went out, posts once that it works again, with how long it was broken (from the
// history, so a Save in Mask Admin meanwhile doesn't shorten it). Off for a link whose alertDiscord an admin unticked,
// and for a mask without Discord (not a corporation mask, no Tripwire admin, or no webhook that works:
// wanderer_alert_target). Disconnecting a link (or pointing it at another map) mid-outage posts nothing more.
// Neither the history nor the messages ever hold the token or an address: errors are wanderer/http.php's plain words, and
// anything looking like a URL (or the token, should a server echo it) is cut out before a message is queued.

require_once(__DIR__ . '/wanderer.inc.php');
require_once(__DIR__ . '/../discord/discord.inc.php');

const WANDERER_HISTORY_KEEP = 10;        // rows per link
const WANDERER_ALERT_RUNS = 3;           // runs in a row with a problem before the Discord alert...
const WANDERER_ALERT_SECONDS = 300;      // ...and having problems for at least this long (s)

// ---- Pure ----

/**
 * Which row a new problem adds to: the id of the newest problem of the same source and direction when it is the same
 * error and nothing of that source recovered since, else null (a new row). $rows: the link's rows, any order.
 */
function wanderer_history_group(array $rows, $source, $dir, $error) {
    usort($rows, function ($a, $b) { return (int) $b['id'] <=> (int) $a['id']; });
    foreach ($rows as $r) {
        if ($r['source'] !== $source) continue;
        if ($r['kind'] === 'recovered') return null;
        if ($r['dir'] !== $dir) continue;
        return $r['error'] === $error ? (int) $r['id'] : null;
    }
    return null;
}

/**
 * Whether a source has problems not recovered yet, and since when: the earliest firstAt of its problems after its last
 * recovery ('Y-m-d H:i:s'), or null when there are none.
 */
function wanderer_history_open(array $rows, $source) {
    usort($rows, function ($a, $b) { return (int) $b['id'] <=> (int) $a['id']; });
    $since = null;
    foreach ($rows as $r) {
        if ($r['source'] !== $source) continue;
        if ($r['kind'] === 'recovered') break;
        if ($since === null || strcmp($r['firstAt'], $since) < 0) $since = $r['firstAt'];
    }
    return $since;
}

/**
 * The open outage of a source: [since ('Y-m-d H:i:s', or null: none), runs (the repeats of its problems; a run with two
 * problems, import and send, counts twice), partial (some of its runs worked with one half's problem)]
 */
function wanderer_history_streak(array $rows, $source) {
    usort($rows, function ($a, $b) { return (int) $b['id'] <=> (int) $a['id']; });
    $runs = 0;
    $partial = false;
    foreach ($rows as $r) {
        if ($r['source'] !== $source) continue;
        if ($r['kind'] === 'recovered') break;
        $runs += (int) $r['repeats'];
        $partial = $partial || !empty($r['partial']);
    }
    return [wanderer_history_open($rows, $source), $runs, $partial];
}

/** The ids to delete so the newest $keep rows stay (newest: the latest lastAt, then the highest id). The open outage's
    first run problem (after the last run recovery) stays too, however often live updates flap: the outage's start, for
    the alert and the recovery's duration (so at most $keep + 1 rows). */
function wanderer_history_prune_ids(array $rows, $keep = WANDERER_HISTORY_KEEP) {
    $recovered = 0;
    foreach ($rows as $r) if (($r['source'] ?? '') === 'run' && ($r['kind'] ?? '') === 'recovered') $recovered = max($recovered, (int) $r['id']);
    $first = null;
    foreach ($rows as $r) {
        if (($r['source'] ?? '') === 'run' && ($r['kind'] ?? '') === 'problem' && (int) $r['id'] > $recovered && ($first === null || (int) $r['id'] < $first)) $first = (int) $r['id'];
    }
    usort($rows, function ($a, $b) { return strcmp($b['lastAt'], $a['lastAt']) ?: (int) $b['id'] <=> (int) $a['id']; });
    $old = array_filter(array_slice($rows, $keep), function ($r) use ($first) { return (int) $r['id'] !== $first; });
    return array_values(array_map(function ($r) { return (int) $r['id']; }, $old));
}

/** Whether a link is due its outage alert: $runs runs in a row with a problem since $since (unix), none sent yet */
function wanderer_alert_due($runs, $since, $alerted, $now) {
    return !$alerted && $since !== null && (int) $runs >= WANDERER_ALERT_RUNS && $now - (int) $since >= WANDERER_ALERT_SECONDS;
}

/** An error as a Discord message may show it: no addresses, host names or IP addresses (they may carry a secret, or say
    where a private server is) and never the token. $host: the link's own host (cut too, also as one word) */
function wanderer_alert_clean($error, $token = null, $host = null) {
    $text = (string) $error;
    if ($token !== null && strlen((string) $token) >= 8) $text = str_replace((string) $token, '[token]', $text);
    $host = trim((string) $host, '[]');
    if ($host !== '') {
        // (a one-word host such as "wanderer" only where it stands for the server, not the word in "Wanderer returned 401")
        $text = preg_match('~[.:0-9-]~', $host) ? str_ireplace([$host], '[address]', $text)
            : preg_replace('~\b(server|host:?)\s+' . preg_quote($host, '~') . '\b~i', '$1 [address]', $text);
    }
    $text = preg_replace('~\b[a-z][a-z0-9+.-]*://\S+~i', '[address]', $text);
    // IP addresses: IPv4 (with a port), IPv6 (groups of hex with "::" or a hex letter, not a time such as 12:30:45)
    $text = preg_replace('~\b\d{1,3}(?:\.\d{1,3}){3}(?::\d+)?\b~', '[address]', $text);
    $text = preg_replace_callback('~(?<![\w:])(?:[0-9a-f]{0,4}:){2,7}[0-9a-f]{0,4}(?![\w:])~i', function ($m) {
        return strpos($m[0], '::') !== false || preg_match('~[a-f]~i', $m[0]) ? '[address]' : $m[0];
    }, $text);
    // host names too ("Can't find the server wanderer.example.com", "Could not resolve host: x.y"; a host:port)
    $text = preg_replace('~\b(?:[a-z0-9-]+\.)+[a-z]{2,}(?::\d+)?(?:/\S*)?~i', '[address]', $text);
    $text = preg_replace('~\b[a-z0-9-]*[a-z][a-z0-9-]*:\d{2,5}\b~i', '[address]', $text);   // (a host:port, not a time)
    $text = preg_replace('~\bBearer\s+\S+~i', 'Bearer [token]', $text);
    return mb_substr(trim(preg_replace('/\s+/', ' ', $text)), 0, 300);
}

/** The link's host (for wanderer_alert_clean) */
function wanderer_alert_host(array $row) {
    return (string) parse_url((string) ($row['baseUrl'] ?? ''), PHP_URL_HOST);
}

/** "25 min", "3 h 10 min", "2 days 4 h" */
function wanderer_duration_text($seconds) {
    $s = max(0, (int) $seconds);
    if ($s < 90) return '1 min';
    if ($s < 3600) return round($s / 60) . ' min';
    if ($s < 172800) {
        $h = intdiv($s, 3600);
        $m = (int) round(($s % 3600) / 60);
        if ($m === 60) { $h++; $m = 0; }
        return $h . ' h' . ($m ? ' ' . $m . ' min' : '');
    }
    $d = intdiv($s, 86400);
    $h = (int) round(($s % 86400) / 3600);
    return $d . ' days' . ($h ? ' ' . $h . ' h' : '');
}

/** How a link's direction reads in a message */
function wanderer_direction_words($direction) {
    return ['push' => 'Tripwire -> Wanderer', 'both' => 'both ways'][$direction] ?? 'Wanderer -> Tripwire';
}

// ---- History rows ----

function wanderer_history_rows(PDO $db, $linkID) {
    $stmt = $db->prepare('SELECT * FROM fork_wanderer_history WHERE linkID = ?');
    $stmt->execute([(int) $linkID]);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

function wanderer_history_prune(PDO $db, $linkID) {
    $ids = wanderer_history_prune_ids(wanderer_history_rows($db, $linkID));
    if ($ids) $db->exec('DELETE FROM fork_wanderer_history WHERE id IN (' . implode(',', $ids) . ')');
}

/** Whether the link still exists (a stream's last word may come after a Disconnect: no rows for a link that is gone) */
function wanderer_history_link_exists(PDO $db, $linkID) {
    $stmt = $db->prepare('SELECT 1 FROM fork_wanderer_maps WHERE linkID = ?');
    $stmt->execute([(int) $linkID]);
    return (bool) $stmt->fetchColumn();
}

/** Record a problem ($source 'run' or 'live', $dir 'import' or 'send'), grouped with the same one before it. False when
    the link is gone. */
function wanderer_history_problem(PDO $db, $linkID, $source, $dir, $error, $now = null, $partial = false) {
    if (!wanderer_history_link_exists($db, $linkID)) return false;
    $at = wanderer_utc($now ?? time());
    $error = mb_substr(trim((string) $error), 0, 255);
    $id = wanderer_history_group(wanderer_history_rows($db, $linkID), $source, $dir, $error);
    if ($id !== null) {
        $db->prepare('UPDATE fork_wanderer_history SET repeats = repeats + 1, lastAt = ?, partial = GREATEST(partial, ?) WHERE id = ?')->execute([$at, $partial ? 1 : 0, $id]);
    } else {
        // (only while the link exists: a Disconnect meanwhile leaves no row behind)
        $db->prepare("INSERT INTO fork_wanderer_history (linkID, source, dir, kind, error, repeats, partial, firstAt, lastAt)
                SELECT linkID, ?, ?, 'problem', ?, 1, ?, ?, ? FROM fork_wanderer_maps WHERE linkID = ?")
            ->execute([$source, $dir, $error, $partial ? 1 : 0, $at, $at, (int) $linkID]);
    }
    wanderer_history_prune($db, $linkID);
    return true;
}

/** A source works again: a 'recovered' row when it had problems since its last recovery. Returns whether it added one. */
function wanderer_history_recovered(PDO $db, $linkID, $source, $now = null) {
    $since = wanderer_history_open(wanderer_history_rows($db, $linkID), $source);
    if ($since === null || !wanderer_history_link_exists($db, $linkID)) return false;
    $at = wanderer_utc($now ?? time());
    $db->prepare("INSERT INTO fork_wanderer_history (linkID, source, dir, kind, error, repeats, firstAt, lastAt)
            SELECT linkID, ?, '', 'recovered', '', 1, ?, ? FROM fork_wanderer_maps WHERE linkID = ?")
        ->execute([$source, $since, $at, (int) $linkID]);
    wanderer_history_prune($db, $linkID);
    return true;
}

/** A link's rows for Mask Admin, newest first: [{source, dir, kind, error, repeats, firstAt, lastAt}] (ISO times) */
function wanderer_history_list(PDO $db, $linkID) {
    $rows = wanderer_history_rows($db, $linkID);
    usort($rows, function ($a, $b) { return strcmp($b['lastAt'], $a['lastAt']) ?: (int) $b['id'] <=> (int) $a['id']; });
    $iso = function ($v) { return str_replace(' ', 'T', (string) $v) . 'Z'; };
    return array_map(function ($r) use ($iso) {
        return ['source' => $r['source'], 'dir' => $r['dir'], 'kind' => $r['kind'], 'error' => $r['error'], 'repeats' => (int) $r['repeats'],
            'firstAt' => $iso($r['firstAt']), 'lastAt' => $iso($r['lastAt'])];
    }, array_slice($rows, 0, WANDERER_HISTORY_KEEP));
}

/** Disconnect, or the link now points at another map / direction: its history goes */
function wanderer_history_forget(PDO $db, $linkID) {
    $db->prepare('DELETE FROM fork_wanderer_history WHERE linkID = ?')->execute([(int) $linkID]);
}

/** Rows of links that are gone (a link deleted some other way than Disconnect): deleted (the worker, hourly). Returns how many. */
function wanderer_history_sweep(PDO $db) {
    return $db->exec('DELETE h FROM fork_wanderer_history h LEFT JOIN fork_wanderer_maps m ON m.linkID = h.linkID WHERE m.linkID IS NULL');
}

// ---- Discord ----

/**
 * The mask's Discord, as the link form offers it: ['ok' => bool, 'why' => '' | 'mask' (this mask can't have Discord
 * notifications: not a corporation mask, or no Tripwire admin) | 'webhook' (no webhook that works), 'webhooks' =>
 * [['id', 'name']] (the ones that work, oldest first)]
 */
function wanderer_discord_setup(PDO $db, $maskID) {
    try {
        if (!discord_mask_sending_corporation($db, (string) $maskID)) return ['ok' => false, 'why' => 'mask', 'webhooks' => []];
        $stmt = $db->prepare("SELECT id, name FROM discord_webhooks WHERE maskID = ? AND status <> 'broken' ORDER BY id");
        $stmt->execute([(string) $maskID]);
        $hooks = array_map(function ($r) { return ['id' => (int) $r['id'], 'name' => (string) $r['name']]; }, $stmt->fetchAll(PDO::FETCH_ASSOC));
    } catch (PDOException $e) {
        if ($e->getCode() !== '42S02') throw $e;
        $hooks = [];   // (no discord_* tables yet: nobody set up Discord)
    }
    return ['ok' => (bool) $hooks, 'why' => $hooks ? '' : 'webhook', 'webhooks' => $hooks];
}

/** The webhook a link's alerts go to: its own pick while it works, else the mask's first that works; 0 = no alert */
function wanderer_alert_target(PDO $db, array $row) {
    if (!(int) ($row['alertDiscord'] ?? 1)) return 0;
    $setup = wanderer_discord_setup($db, $row['maskID']);
    if (!$setup['ok']) return 0;
    $ids = array_column($setup['webhooks'], 'id');
    $pick = (int) ($row['alertWebhookID'] ?? 0);
    return in_array($pick, $ids, true) ? $pick : $ids[0];
}

/** What a message says about a link: mask, map, direction */
function wanderer_alert_context(PDO $db, array $row) {
    // (the map's name comes from the Wanderer server: cleaned as the error)
    return ['mask' => discord_mask_name($db, $row['maskID']), 'map' => wanderer_alert_clean((string) ($row['mapName'] !== '' ? $row['mapName'] : $row['mapSlug']), wanderer_unseal($row['token']), wanderer_alert_host($row)),
        'direction' => wanderer_direction_words(wanderer_direction($row))];
}

/**
 * Queue the outage alert when it is due (once per outage: the claim of alertedAt). $partial: the runs worked with one
 * half's problem (not failed). Returns the outbox id or null.
 */
function wanderer_alert_down(PDO $db, array $row, $runs, $since, $error, $partial, $now) {
    if (!wanderer_alert_due($runs, $since, $row['alertedAt'] !== null, $now)) return null;
    $webhookID = wanderer_alert_target($db, $row);
    if (!$webhookID) return null;
    $data = ['kind' => 'wandererDown'] + wanderer_alert_context($db, $row) + ['runs' => (int) $runs, 'partial' => (bool) $partial, 'since' => (int) $since,
        'error' => wanderer_alert_clean($error, wanderer_unseal($row['token']), wanderer_alert_host($row))];
    $claim = function () use ($db, $row, $now) {
        $stmt = $db->prepare('UPDATE fork_wanderer_maps SET alertedAt = ? WHERE linkID = ? AND alertedAt IS NULL');
        $stmt->execute([wanderer_utc($now), (int) $row['linkID']]);
        return $stmt->rowCount() > 0;
    };
    $id = discord_enqueue_once($db, (string) $row['maskID'], $webhookID, 'wandererDown', $data, $claim, DISCORD_PRIORITY_WANDERER);
    if ($id !== null) wanderer_log(wanderer_link_label($row) . ": Discord alert queued ($runs runs with a problem)");
    return $id;
}

/** The outage that began at $since (unix; null: unknown, then from the alert) is over: clear alertedAt and, when its alert
    went out (and alerts still go somewhere), say so once */
function wanderer_alert_up(PDO $db, array $row, $since, $now) {
    if ($row['alertedAt'] === null) return null;
    $claim = function () use ($db, $row) {
        $stmt = $db->prepare('UPDATE fork_wanderer_maps SET alertedAt = NULL WHERE linkID = ? AND alertedAt IS NOT NULL');
        $stmt->execute([(int) $row['linkID']]);
        return $stmt->rowCount() > 0;
    };
    $webhookID = wanderer_alert_target($db, $row);
    if (!$webhookID) { $claim(); return null; }
    // (no later than the alert allows: it came at least WANDERER_ALERT_SECONDS into the outage)
    $since = min($since ?? PHP_INT_MAX, strtotime($row['alertedAt'] . ' UTC') - WANDERER_ALERT_SECONDS);
    $data = ['kind' => 'wandererUp'] + wanderer_alert_context($db, $row) + ['after' => wanderer_duration_text($now - $since)];
    $id = discord_enqueue_once($db, (string) $row['maskID'], $webhookID, 'wandererUp', $data, $claim, DISCORD_PRIORITY_WANDERER);
    if ($id === null) $claim();   // (the mask's queue is full: still over)
    else wanderer_log(wanderer_link_label($row) . ': Discord recovery message queued');
    return $id;
}

/** After a run's problem was recorded: the alert, when the outage is due one */
function wanderer_alert_check(PDO $db, $linkID, $error, $now) {
    $row = wanderer_link_row($db, $linkID);
    if (!$row || $db->inTransaction()) return null;
    // ("failing" only when every run of the outage failed, else "has problems")
    [$since, $runs, $partial] = wanderer_history_streak(wanderer_history_rows($db, $linkID), 'run');
    return wanderer_alert_down($db, $row, $runs, $since === null ? null : strtotime($since . ' UTC'), $error, $partial, $now);
}

// ---- Run outcomes (called by wanderer/sync.php, push.php, both.php and the worker) ----

/**
 * A run failed (after wanderer_record_failure stored it): its history row, and the alert when it is due. Never throws
 * (a problem here must not stop the sync); returns the outbox id of an alert or null.
 */
function wanderer_history_failed(PDO $db, $linkID, $dir, $error, $now = null) {
    $now = $now ?? time();
    try {
        if (!wanderer_history_problem($db, $linkID, 'run', $dir, $error, $now)) return null;
        return wanderer_alert_check($db, $linkID, $error, $now);
    } catch (Throwable $e) {
        wanderer_log('link ' . (int) $linkID . ': could not record the problem: ' . $e->getMessage());
        return null;
    }
}

/**
 * A run worked (after its status was stored): $problems = [[dir, text], ...] it still had (one half's errors: the outage
 * goes on, and may be due its alert), none: the recovery, which ends an alerted outage. Never throws; returns the outbox
 * id of a message or null.
 */
function wanderer_history_succeeded(PDO $db, $linkID, array $problems = [], $now = null) {
    $now = $now ?? time();
    try {
        if ($problems) {
            foreach ($problems as [$dir, $text]) if (!wanderer_history_problem($db, $linkID, 'run', $dir, $text, $now, true)) return null;
            // (the sending half's error, when there is one: more telling than the import's "some changes could not be written")
            $send = array_values(array_filter($problems, function ($p) { return $p[0] === 'send'; }));
            return wanderer_alert_check($db, $linkID, ($send ?: $problems)[0][1], $now);
        }
        $since = wanderer_history_open(wanderer_history_rows($db, $linkID), 'run');
        wanderer_history_recovered($db, $linkID, 'run', $now);
        $row = wanderer_link_row($db, $linkID);
        if (!$row || $db->inTransaction()) return null;
        return wanderer_alert_up($db, $row, $since === null ? null : strtotime($since . ' UTC'), $now);
    } catch (Throwable $e) {
        wanderer_log('link ' . (int) $linkID . ': could not record the run: ' . $e->getMessage());
        return null;
    }
}

/**
 * The event stream of an import link: $refusal = its status text when the server refused it (a problem worth recording:
 * wanderer_sse_refusal's 'unavailable' answers are a map or server without live updates, not a problem), null when it
 * connected. Never throws.
 */
function wanderer_history_live(PDO $db, $linkID, $refusal, $now = null) {
    try {
        if ($refusal === null) wanderer_history_recovered($db, $linkID, 'live', $now);
        else wanderer_history_problem($db, $linkID, 'live', 'import', $refusal, $now);
    } catch (Throwable $e) {
        wanderer_log('link ' . (int) $linkID . ': could not record the live updates status: ' . $e->getMessage());
    }
}
