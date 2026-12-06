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
//   - only the newest WANDERER_HISTORY_KEEP rows of a link are kept; Disconnect, or pointing the link at another map or
//     direction, deletes them.
// Discord alert (outbox kinds 'wandererDown' / 'wandererUp', text: discord/wanderer_alert.php): once a link's runs have
// failed WANDERER_ALERT_RUNS times in a row for at least WANDERER_ALERT_SECONDS (fork_wanderer_maps.failingSince), one
// message goes to the mask's Discord; alertedAt marks the outage as told (set in the same transaction as the message is
// queued, so it is queued once whatever runs). The first run that works again clears it and, when the alert went out,
// posts once that it recovered. Only failed runs count: a run that works with a problem of one half (both ways: Wanderer
// refusing the writes) shows in the history, not in Discord. Off for a link whose alertDiscord an admin unticked, and for a
// mask without Discord (not a corporation mask, no Tripwire admin, or no webhook that works: wanderer_alert_target).
// Neither the history nor the messages ever hold the token or an address: errors are wanderer/http.php's plain words, and
// anything looking like a URL (or the token, should a server echo it) is cut out before a message is queued.

require_once(__DIR__ . '/wanderer.inc.php');
require_once(__DIR__ . '/../discord/discord.inc.php');

const WANDERER_HISTORY_KEEP = 10;        // rows per link
const WANDERER_ALERT_RUNS = 3;           // failed runs in a row before the Discord alert...
const WANDERER_ALERT_SECONDS = 300;      // ...and failing for at least this long (s)
const DISCORD_PRIORITY_WANDERER = 12;    // after chain alerts (13), before kills and k-space (10)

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

/** The ids to delete so the newest $keep rows stay (newest: the latest lastAt, then the highest id) */
function wanderer_history_prune_ids(array $rows, $keep = WANDERER_HISTORY_KEEP) {
    usort($rows, function ($a, $b) { return strcmp($b['lastAt'], $a['lastAt']) ?: (int) $b['id'] <=> (int) $a['id']; });
    return array_map(function ($r) { return (int) $r['id']; }, array_slice($rows, $keep));
}

/** Whether a link is due its outage alert: failed $failures times in a row since $failingSince (unix), none sent yet */
function wanderer_alert_due($failures, $failingSince, $alerted, $now) {
    return !$alerted && $failingSince !== null && (int) $failures >= WANDERER_ALERT_RUNS && $now - (int) $failingSince >= WANDERER_ALERT_SECONDS;
}

/** An error as a Discord message may show it: no addresses (they may carry a secret) and never the token */
function wanderer_alert_clean($error, $token = null) {
    $text = (string) $error;
    if ($token !== null && strlen((string) $token) >= 8) $text = str_replace((string) $token, '[token]', $text);
    $text = preg_replace('~\b[a-z][a-z0-9+.-]*://\S+~i', '[address]', $text);
    $text = preg_replace('~\bBearer\s+\S+~i', 'Bearer [token]', $text);
    return mb_substr(trim(preg_replace('/\s+/', ' ', $text)), 0, 300);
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

/** Record a problem ($source 'run' or 'live', $dir 'import' or 'send'), grouped with the same one before it */
function wanderer_history_problem(PDO $db, $linkID, $source, $dir, $error, $now = null) {
    $at = wanderer_utc($now ?? time());
    $error = mb_substr(trim((string) $error), 0, 255);
    $id = wanderer_history_group(wanderer_history_rows($db, $linkID), $source, $dir, $error);
    if ($id !== null) {
        $db->prepare('UPDATE fork_wanderer_history SET repeats = repeats + 1, lastAt = ? WHERE id = ?')->execute([$at, $id]);
    } else {
        $db->prepare("INSERT INTO fork_wanderer_history (linkID, source, dir, kind, error, repeats, firstAt, lastAt) VALUES (?, ?, ?, 'problem', ?, 1, ?, ?)")
            ->execute([(int) $linkID, $source, $dir, $error, $at, $at]);
    }
    wanderer_history_prune($db, $linkID);
}

/** A source works again: a 'recovered' row when it had problems since its last recovery. Returns whether it added one. */
function wanderer_history_recovered(PDO $db, $linkID, $source, $now = null) {
    $since = wanderer_history_open(wanderer_history_rows($db, $linkID), $source);
    if ($since === null) return false;
    $at = wanderer_utc($now ?? time());
    $db->prepare("INSERT INTO fork_wanderer_history (linkID, source, dir, kind, error, repeats, firstAt, lastAt) VALUES (?, ?, '', 'recovered', '', 1, ?, ?)")
        ->execute([(int) $linkID, $source, $since, $at]);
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
    return ['mask' => discord_mask_name($db, $row['maskID']), 'map' => (string) ($row['mapName'] !== '' ? $row['mapName'] : $row['mapSlug']),
        'direction' => wanderer_direction_words(wanderer_direction($row))];
}

/** Queue the outage alert when it is due (once per outage: the claim of alertedAt). Returns the outbox id or null. */
function wanderer_alert_down(PDO $db, array $row, $error, $now) {
    $since = $row['failingSince'] ? strtotime($row['failingSince'] . ' UTC') : null;
    if (!wanderer_alert_due($row['failures'], $since, $row['alertedAt'] !== null, $now)) return null;
    $webhookID = wanderer_alert_target($db, $row);
    if (!$webhookID) return null;
    $data = ['kind' => 'wandererDown'] + wanderer_alert_context($db, $row) + ['failures' => (int) $row['failures'], 'since' => $since,
        'error' => wanderer_alert_clean($error, wanderer_unseal($row['token']))];
    $claim = function () use ($db, $row, $now) {
        $stmt = $db->prepare('UPDATE fork_wanderer_maps SET alertedAt = ? WHERE linkID = ? AND alertedAt IS NULL');
        $stmt->execute([wanderer_utc($now), (int) $row['linkID']]);
        return $stmt->rowCount() > 0;
    };
    $id = discord_enqueue_once($db, (string) $row['maskID'], $webhookID, 'wandererDown', $data, $claim, DISCORD_PRIORITY_WANDERER);
    if ($id !== null) wanderer_log(wanderer_link_label($row) . ": Discord alert queued ({$row['failures']} failed runs)");
    return $id;
}

/** The outage is over: clear alertedAt and, when its alert went out (and alerts still go somewhere), say so once */
function wanderer_alert_up(PDO $db, array $row, $problem, $now) {
    if ($row['alertedAt'] === null) return null;
    $claim = function () use ($db, $row) {
        $stmt = $db->prepare('UPDATE fork_wanderer_maps SET alertedAt = NULL WHERE linkID = ? AND alertedAt IS NOT NULL');
        $stmt->execute([(int) $row['linkID']]);
        return $stmt->rowCount() > 0;
    };
    $webhookID = wanderer_alert_target($db, $row);
    if (!$webhookID) { $claim(); return null; }
    $since = $row['failingSince'] ? strtotime($row['failingSince'] . ' UTC') : strtotime($row['alertedAt'] . ' UTC');
    $data = ['kind' => 'wandererUp'] + wanderer_alert_context($db, $row) + ['after' => wanderer_duration_text($now - $since),
        'problem' => $problem !== '' ? wanderer_alert_clean($problem, wanderer_unseal($row['token'])) : ''];
    $id = discord_enqueue_once($db, (string) $row['maskID'], $webhookID, 'wandererUp', $data, $claim, DISCORD_PRIORITY_WANDERER);
    if ($id === null) $claim();   // (the mask's queue is full: still over)
    else wanderer_log(wanderer_link_label($row) . ': Discord recovery message queued');
    return $id;
}

// ---- Run outcomes (called by wanderer/sync.php, push.php, both.php and the worker) ----

/**
 * A run failed (after wanderer_record_failure stored it): its history row, and the alert when it is due. Never throws
 * (a problem here must not stop the sync); returns the outbox id of an alert or null.
 */
function wanderer_history_failed(PDO $db, $linkID, $dir, $error, $now = null) {
    $now = $now ?? time();
    try {
        wanderer_history_problem($db, $linkID, 'run', $dir, $error, $now);
        $row = wanderer_link_row($db, $linkID);
        if (!$row || $db->inTransaction()) return null;
        return wanderer_alert_down($db, $row, $error, $now);
    } catch (Throwable $e) {
        wanderer_log('link ' . (int) $linkID . ': could not record the problem: ' . $e->getMessage());
        return null;
    }
}

/**
 * A run worked (after its status was stored, failures 0): $problems = [[dir, text], ...] it still had (one half's errors).
 * Records them, or the recovery; ends an alerted outage. Never throws; returns the outbox id of a message or null.
 */
function wanderer_history_succeeded(PDO $db, $linkID, array $problems = [], $now = null) {
    $now = $now ?? time();
    try {
        foreach ($problems as [$dir, $text]) wanderer_history_problem($db, $linkID, 'run', $dir, $text, $now);
        if (!$problems) wanderer_history_recovered($db, $linkID, 'run', $now);
        $row = wanderer_link_row($db, $linkID);
        if (!$row || $db->inTransaction()) return null;
        $id = wanderer_alert_up($db, $row, $problems ? $problems[0][1] : '', $now);
        if ($row['failingSince'] !== null) $db->prepare('UPDATE fork_wanderer_maps SET failingSince = NULL WHERE linkID = ? AND failures = 0')->execute([(int) $linkID]);
        return $id;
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
