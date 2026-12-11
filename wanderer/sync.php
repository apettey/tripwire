<?php
// Fork-owned: one sync run of a mask (wanderer/wanderer.inc.php): read the snapshot, plan, apply, record the status.

require_once(__DIR__ . '/wanderer.inc.php');
require_once(__DIR__ . '/apply.php');
require_once(__DIR__ . '/history.php');
require_once(__DIR__ . '/routes.php');

/** The map's name from Wanderer's export (map.name), or null (older Wanderer, or refused) */
function wanderer_fetch_name($base, $slug, $token) {
    $r = wanderer_get($base, '/api/maps/' . rawurlencode($slug) . '/export?include_signatures=false', $token);
    $name = $r['json']['data']['map']['name'] ?? null;
    return is_string($name) && $name !== '' ? wanderer_clip($name, 100) : null;
}

/**
 * Read a map's snapshot. Returns ['ok' => true, 'systems' => json, 'signatures' => json, 'structures' => json|null] or
 * ['ok' => false, 'status' => http status, 'error' => plain words]. Structures are optional (null when they can't be read).
 * Every answer must have the shape Wanderer gives ({data: {systems: [...], connections: [...]}}, {data: [...]}): anything
 * else is a failed run, never "the map is empty" (that would remove what the sync keeps). $deadline (unix): structures
 * are skipped once it has passed (a slow server doesn't hold the worker up).
 */
function wanderer_fetch_snapshot($base, $slug, $token, $deadline = null) {
    $path = '/api/maps/' . rawurlencode($slug);
    $sys = wanderer_get($base, $path . '/systems', $token);
    if ($sys['error'] !== null) return ['ok' => false, 'status' => $sys['status'], 'error' => $sys['error']];
    $data = $sys['json']['data'] ?? null;
    if (!is_array($data) || !isset($data['systems']) || !is_array($data['systems']) || !wanderer_is_list($data['systems'])
        || (isset($data['connections']) && (!is_array($data['connections']) || !wanderer_is_list($data['connections'])))) {
        return ['ok' => false, 'status' => $sys['status'], 'error' => 'The answer has no systems (is this a Wanderer map?)'];
    }
    $sigs = wanderer_get($base, $path . '/signatures', $token);
    if ($sigs['error'] !== null) return ['ok' => false, 'status' => $sigs['status'], 'error' => 'Signatures: ' . $sigs['error']];
    if (!isset($sigs['json']['data']) || !is_array($sigs['json']['data']) || !wanderer_is_list($sigs['json']['data'])) {
        return ['ok' => false, 'status' => $sigs['status'], 'error' => 'Signatures: the answer has no signature list'];
    }
    $structs = ['error' => 'skipped'];
    if ($deadline === null || time() < $deadline) $structs = wanderer_get($base, $path . '/structures', $token);
    $structsOk = $structs['error'] === null && isset($structs['json']['data']) && is_array($structs['json']['data']) && wanderer_is_list($structs['json']['data']);
    return ['ok' => true, 'systems' => $sys['json'], 'signatures' => $sigs['json'], 'structures' => $structsOk ? $structs['json'] : null];
}

/** A JSON array (not an object) */
function wanderer_is_list(array $a) {
    return $a === [] || array_keys($a) === range(0, count($a) - 1);
}

/** "Test connection": the map's name and counts, or the error. Never writes. $scope: the root of a link for the chain
 *  around one system (wanderer/scope.php): also whether it is on the map and what the chain around it has there ('scope':
 *  its systems, connections, signatures). */
function wanderer_test($base, $slug, $token, $scope = 0) {
    $snap = wanderer_fetch_snapshot($base, $slug, $token);
    if (!$snap['ok']) return ['ok' => false, 'error' => $snap['error']];
    $model = wanderer_model($snap['systems'], $snap['signatures'], $snap['structures']);
    $name = wanderer_fetch_name($base, $slug, $token);
    $one = null;
    if ($scope) {
        $sm = wanderer_model($snap['systems'], $snap['signatures'], null, '', ['scope' => $scope]);
        $one = ['systemID' => (int) $scope, 'onMap' => !empty($sm['scopeOnMap']), 'systems' => count($sm['component']), 'connections' => count($sm['holes']),
            'signatures' => count($sm['whsigs']) + count($sm['sigs']) + 2 * count($sm['holes'])];
    }
    return ['ok' => true, 'scope' => $one, 'mapName' => $name ?? $slug, 'systems' => $model['stats']['systems'], 'connections' => $model['stats']['connections'],
        'signatures' => count($model['whsigs']) + count($model['sigs']) + 2 * count($model['holes']), 'structures' => count($model['structures']),
        'structuresReadable' => $snap['structures'] !== null];
}

/** Backoff after $failures failed runs in a row (seconds) */
function wanderer_backoff($failures, $intervalMin) {
    return min(WANDERER_MAX_BACKOFF, max(60 * (int) $intervalMin, 60 * (2 ** min(5, max(0, (int) $failures - 1)))));
}

/**
 * One import run for a link (row of fork_wanderer_maps). Returns ['ok' => bool, 'counts' => [...] | 'error' => text].
 * Two runs for one mask (of any of its links) never overlap (a MySQL named lock), also with several workers on one
 * database.
 * $push: a link both ways (wanderer/both.php), whose push half just ran: its result (wanderer_push_run) is stored with
 * this run's counts (lastCounts.push) and its problem shown when the import has none.
 */
function wanderer_sync_mask(PDO $db, array $row, $reason = 'interval', ?array $push = null) {
    $mask = (string) $row['maskID'];
    $link = (int) $row['linkID'];
    $lock = 'wanderer.' . $mask;
    $got = $db->prepare('SELECT GET_LOCK(CONCAT(LEFT(DATABASE(), 40), ".", ?), 0)');
    $got->execute([$lock]);
    if ((int) $got->fetchColumn() !== 1) return ['ok' => false, 'error' => 'already running', 'busy' => true];
    try {
        // The link as it is now (Mask Admin may have disconnected or changed it while this run waited): a run never
        // writes mappings for a link that is gone or now points at another map
        $fresh = wanderer_link_row($db, $link, $mask);
        if (!$fresh || !(int) $fresh['enabled'] || $fresh['baseUrl'] !== $row['baseUrl'] || $fresh['mapSlug'] !== $row['mapSlug']
            || wanderer_direction($fresh) !== ($push === null ? 'pull' : 'both')) {
            return ['ok' => false, 'error' => 'the link changed', 'busy' => true];
        }
        $row = $fresh;
        // "Sync now" is done once a run really starts (one that found the mask busy leaves it); an approved removal only
        // once a run got as far as applying it (a failed run keeps the admin's approval)
        $approve = (int) ($row['removeHeld'] ?? 0);
        if ($row['requestedAt'] !== null) $db->prepare('UPDATE fork_wanderer_maps SET requestedAt = NULL WHERE linkID = ?')->execute([$link]);
        $token = wanderer_unseal($row['token']);
        if ($token === null || $token === '') {
            return wanderer_record_failure($db, $row, 0, 'The saved token can\'t be read (the server\'s secret key changed): enter the token again');
        }
        $snap = wanderer_fetch_snapshot($row['baseUrl'], $row['mapSlug'], $token, time() + WANDERER_RUN_BUDGET);
        if (!$snap['ok']) return wanderer_record_failure($db, $row, $snap['status'], $snap['error']);
        wanderer_routes_save($db, $row, $snap);   // (its holes for Favourites routes, wanderer/routes.php)
        $name = $row['mapName'];
        if ($name === '') $name = wanderer_fetch_name($row['baseUrl'], $row['mapSlug'], $token) ?? $row['mapSlug'];
        // (the chain around one system, wanderer/scope.php: its chain names counted from that system)
        $model = wanderer_model($snap['systems'], $snap['signatures'], $snap['structures'], $name, ['home' => wanderer_scope($row) ?: wanderer_push_home($db, $mask), 'maskHome' => wanderer_push_home($db, $mask), 'scope' => wanderer_scope($row),
            // (both ways: the push's own lock on the root, which the note doesn't tell; one Wanderer users set, it does)
            'pushLocks' => $push !== null && wanderer_scope($row) && function_exists('wanderer_push_locked_systems') && in_array(wanderer_scope($row), wanderer_push_locked_systems($db, $link), true)]);
        $mapping = wanderer_mapping($db, $link);
        $seeded = !empty($push['first']) && wanderer_both_seed($db, $row, $snap, $mapping);
        if ($snap['structures'] === null) {
            // not read this time: leave the structures as they are (an empty list would remove them)
            foreach ($mapping as $k => $m) if ($m['kind'] === 'structure') { $model['structures'][$m['key']] = ['key' => $m['key'], 'systemID' => 0, 'state' => $m['state'] ?? []]; }
        }
        $tw = wanderer_tw_state($db, $mask, $mapping, !empty($row['plannedAt']) ? strtotime($row['plannedAt'] . ' UTC') : null);
        // Save and Sync now never approve held removals: only Mask Admin's "Remove them now" (removeHeld) does
        $sent = $push !== null ? wanderer_both_sent($db, $link) : [];
        $keptIndex = null;   // (wanderer_kept_index: read once, at the first object that left this map)
        $kept = function ($m) use ($db, $mask, $link, &$keptIndex) {
            if ($keptIndex === null) $keptIndex = wanderer_kept_index($db, $mask, $link);
            return wanderer_kept_by_other($db, $mask, $link, $m, $keptIndex);
        };
        $actions = wanderer_plan($model, $mapping, $tw, ['approve' => $approve, 'both' => $push !== null, 'sent' => $sent, 'unsent' => $push['unsent'] ?? [], 'soloRemoved' => $push['soloRemoved'] ?? [], 'kept' => $kept, 'scope' => wanderer_scope($row)]);
        $quiet = $row['firstImportAt'] === null;
        $counts = wanderer_apply($db, $mask, $link, $actions, $quiet, $name);
        if ($push !== null) wanderer_both_seen($db, $row, $snap);
        // what Wanderer still lists doesn't expire in Tripwire meanwhile (not on a snapshot without systems: nothing listed).
        // Both ways, not what the push created: Tripwire's own holes and signatures expire in Tripwire as usual, and the
        // push then removes them from Wanderer (kept alive because Wanderer lists what Tripwire sent, they would never
        // expire on either side). What Wanderer had (also what both had) is kept alive as for an import link.
        $present = [];
        foreach (['holes' => 'hole', 'whsigs' => 'whsig', 'sigs' => 'sig'] as $list => $kind) foreach ($model[$list] as $key => $o) $present[$kind . ':' . $key] = true;
        foreach ($model['dropped'] as $key => $d) $present['whsig:' . $key] = true;   // (both ways, kept: see wanderer_plan)
        $alive = wanderer_mapping($db, $link);
        if ($push !== null) {
            $sent = wanderer_both_sent($db, $link);   // (again: the import may have linked what the push just created)
            $alive = array_filter($alive, function ($m) use ($sent) { return !isset($sent[$m['key']]); });
        }
        $counts['keptAlive'] = wanderer_keep_alive($db, $mask, $alive, $present);
        wanderer_record_expiry($db, $mask, $link, wanderer_mapping($db, $link), $present);
        $counts['systems'] = $model['stats']['systems'];
        $counts['connections'] = $model['stats']['connections'];
        $counts['gates'] = $model['stats']['gates'];
        $counts['anomalies'] = $model['stats']['anomalies'];
        $counts['structuresRead'] = $snap['structures'] !== null;
        $counts['reason'] = $reason;
        $counts['first'] = $quiet;
        // Stored: this run's counts, and 'lastChange': those of the last run that changed something (this one, or kept)
        $previous = json_decode((string) ($row['lastCounts'] ?? ''), true);
        if ($push !== null) {
            $pc = $push['counts'];
            $pc['lastChange'] = wanderer_last_change($pc, is_array($previous['push'] ?? null) ? $previous['push'] : null);
            $counts['push'] = $pc;
        }
        $stored = $counts;
        $stored['lastChange'] = wanderer_last_change($counts, $previous);
        // a snapshot without systems plans nothing (only the hold): the audit log is read from the last run that planned
        $planned = ($counts['held']['why'] ?? '') !== 'empty';
        $next = time() + 60 * (int) $row['intervalMin'];
        $db->prepare('UPDATE fork_wanderer_maps SET mapName = ?, lastRunAt = UTC_TIMESTAMP(), lastSuccessAt = UTC_TIMESTAMP(), lastError = ?, failures = 0,
                lastCounts = ?, nextRunAt = ?, firstImportAt = COALESCE(firstImportAt, UTC_TIMESTAMP()), homeSystemID = ?, unconnected = ?,
                removeHeld = IF(removeHeld <=> ?, NULL, removeHeld), plannedAt = IF(?, UTC_TIMESTAMP(), plannedAt) WHERE linkID = ?')
            ->execute([$name, $counts['errors'] ? $counts['errors'] . ' change(s) could not be written; see the server log' : (($counts['held']['why'] ?? '') === 'empty' ? wanderer_held_text($counts['held'])
                : ($push !== null && $push['problem'] !== '' ? 'Sending to Wanderer: ' . $push['problem'] : '')), json_encode($stored), wanderer_utc($next),
                (int) $model['stats']['homeSystemID'], (int) $model['stats']['unconnected'], $approve ?: null, $planned ? 1 : 0, $link]);
        // the history: what still went wrong (changes not written; both ways: the sending half's errors), else a recovery
        $problems = [];
        // (without the count, so repeats group: the status has it)
        if ($counts['errors']) $problems[] = ['import', 'Some changes could not be written; see the server log'];
        if ($push !== null && ($push['historyText'] ?? '') !== '') $problems[] = ['send', 'Sending to Wanderer: ' . $push['historyText']];
        wanderer_history_succeeded($db, $link, $problems);
        return ['ok' => true, 'counts' => $counts, 'seeded' => $seeded];
    } catch (Throwable $e) {
        wanderer_log(wanderer_link_label($row) . ': run failed: ' . $e->getMessage());
        return wanderer_record_failure($db, $row, 0, 'Internal error while syncing (see the server log)');
    } finally {
        $db->prepare('SELECT RELEASE_LOCK(CONCAT(LEFT(DATABASE(), 40), ".", ?))')->execute([$lock]);
    }
}

/** The status line when a run removed nothing on purpose (wanderer_plan's hold), '' otherwise */
function wanderer_held_text($held) {
    if (!$held) return '';
    if ($held['why'] === 'empty') return 'Wanderer returned no systems; not removing anything (if the map really is empty, disconnect it)';
    return (int) $held['count'] . ' objects are no longer on the Wanderer map; kept for now, removed on their own after '
        . WANDERER_HOLD_RUNS . ' syncs and ' . (WANDERER_HOLD_SECONDS / 60) . ' minutes' . (!empty($held['releaseAt']) ? ' (from ' . substr($held['releaseAt'], 11, 5) . ' EVE)' : '');
}

/**
 * A failed run: the status, the backoff, and the history row and Discord alert (wanderer/history.php). $dir: 'import'
 * or 'send' (default: 'send' for a push link, else 'import').
 */
function wanderer_record_failure(PDO $db, array $row, $status, $error, $dir = null) {
    $failures = (int) $row['failures'] + 1;
    $next = time() + wanderer_backoff($failures, $row['intervalMin']);
    $db->prepare('UPDATE fork_wanderer_maps SET lastRunAt = UTC_TIMESTAMP(), lastError = ?, lastErrorAt = UTC_TIMESTAMP(), failures = ?, nextRunAt = ? WHERE linkID = ?')
        ->execute([mb_substr((string) $error, 0, 255), $failures, wanderer_utc($next), (int) $row['linkID']]);
    wanderer_log(wanderer_link_label($row) . ': ' . $error . ($status ? " (HTTP $status)" : ''));
    wanderer_history_failed($db, (int) $row['linkID'], $dir ?? (wanderer_direction($row) === 'push' ? 'send' : 'import'), $error);
    return ['ok' => false, 'error' => $error, 'status' => $status];
}
