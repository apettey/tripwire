<?php
// Fork-owned: one sync run of a mask (wanderer/wanderer.inc.php): read the snapshot, plan, apply, record the status.

require_once(__DIR__ . '/wanderer.inc.php');
require_once(__DIR__ . '/apply.php');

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

/** "Test connection": the map's name and counts, or the error. Never writes. */
function wanderer_test($base, $slug, $token) {
    $snap = wanderer_fetch_snapshot($base, $slug, $token);
    if (!$snap['ok']) return ['ok' => false, 'error' => $snap['error']];
    $model = wanderer_model($snap['systems'], $snap['signatures'], $snap['structures']);
    $name = wanderer_fetch_name($base, $slug, $token);
    return ['ok' => true, 'mapName' => $name ?? $slug, 'systems' => $model['stats']['systems'], 'connections' => $model['stats']['connections'],
        'signatures' => count($model['whsigs']) + count($model['sigs']) + 2 * count($model['holes']), 'structures' => count($model['structures']),
        'structuresReadable' => $snap['structures'] !== null];
}

/** Backoff after $failures failed runs in a row (seconds) */
function wanderer_backoff($failures, $intervalMin) {
    return min(WANDERER_MAX_BACKOFF, max(60 * (int) $intervalMin, 60 * (2 ** min(5, max(0, (int) $failures - 1)))));
}

/**
 * One run for a mask (row of fork_wanderer_maps). Returns ['ok' => bool, 'counts' => [...] | 'error' => text].
 * Two runs for one mask never overlap (a MySQL named lock), also with several workers on one database.
 */
function wanderer_sync_mask(PDO $db, array $row, $reason = 'interval') {
    $mask = (string) $row['maskID'];
    $lock = 'wanderer.' . $mask;
    $got = $db->prepare('SELECT GET_LOCK(CONCAT(LEFT(DATABASE(), 40), ".", ?), 0)');
    $got->execute([$lock]);
    if ((int) $got->fetchColumn() !== 1) return ['ok' => false, 'error' => 'already running', 'busy' => true];
    try {
        // The link as it is now (Mask Admin may have disconnected or changed it while this run waited): a run never
        // writes mappings for a link that is gone or now points at another map
        $fresh = wanderer_map_row($db, $mask);
        if (!$fresh || !(int) $fresh['enabled'] || $fresh['baseUrl'] !== $row['baseUrl'] || $fresh['mapSlug'] !== $row['mapSlug']) {
            return ['ok' => false, 'error' => 'the link changed', 'busy' => true];
        }
        $row = $fresh;
        // "Sync now" is done once a run really starts (one that found the mask busy leaves it); an approved removal only
        // once a run got as far as applying it (a failed run keeps the admin's approval)
        $approve = (int) ($row['removeHeld'] ?? 0);
        if ($row['requestedAt'] !== null) $db->prepare('UPDATE fork_wanderer_maps SET requestedAt = NULL WHERE maskID = ?')->execute([$mask]);
        $token = wanderer_unseal($row['token']);
        if ($token === null || $token === '') {
            return wanderer_record_failure($db, $row, 0, 'The saved token can\'t be read (the server\'s secret key changed): enter the token again');
        }
        $snap = wanderer_fetch_snapshot($row['baseUrl'], $row['mapSlug'], $token, time() + WANDERER_RUN_BUDGET);
        if (!$snap['ok']) return wanderer_record_failure($db, $row, $snap['status'], $snap['error']);
        $name = $row['mapName'];
        if ($name === '') $name = wanderer_fetch_name($row['baseUrl'], $row['mapSlug'], $token) ?? $row['mapSlug'];
        $model = wanderer_model($snap['systems'], $snap['signatures'], $snap['structures'], $name);
        $mapping = wanderer_mapping($db, $mask);
        if ($snap['structures'] === null) {
            // not read this time: leave the structures as they are (an empty list would remove them)
            foreach ($mapping as $k => $m) if ($m['kind'] === 'structure') { $model['structures'][$m['key']] = ['key' => $m['key'], 'systemID' => 0, 'state' => $m['state'] ?? []]; }
        }
        $tw = wanderer_tw_state($db, $mask, $mapping, $row['lastSuccessAt'] ? strtotime($row['lastSuccessAt'] . ' UTC') : null);
        // Save and Sync now never approve held removals: only Mask Admin's "Remove them now" (removeHeld) does
        $actions = wanderer_plan($model, $mapping, $tw, ['approve' => $approve]);
        $quiet = $row['firstImportAt'] === null;
        $counts = wanderer_apply($db, $mask, $actions, $quiet, $name);
        // what Wanderer still lists doesn't expire in Tripwire meanwhile (not on a snapshot without systems: nothing listed)
        $present = [];
        foreach (['holes' => 'hole', 'whsigs' => 'whsig', 'sigs' => 'sig'] as $list => $kind) foreach ($model[$list] as $key => $o) $present[$kind . ':' . $key] = true;
        $counts['keptAlive'] = wanderer_keep_alive($db, $mask, wanderer_mapping($db, $mask), $present);
        wanderer_record_expiry($db, $mask, wanderer_mapping($db, $mask), $present);
        $counts['systems'] = $model['stats']['systems'];
        $counts['connections'] = $model['stats']['connections'];
        $counts['gates'] = $model['stats']['gates'];
        $counts['anomalies'] = $model['stats']['anomalies'];
        $counts['structuresRead'] = $snap['structures'] !== null;
        $counts['reason'] = $reason;
        $counts['first'] = $quiet;
        // The status shows the last run that changed something (with the snapshot's numbers from this run)
        $stored = $counts;
        $prev = json_decode((string) ($row['lastCounts'] ?? ''), true);
        if (!($counts['created'] + $counts['adopted'] + $counts['updated'] + $counts['removed'] + $counts['dismissed'] + $counts['errors']) && is_array($prev) && isset($prev['changedAt'])) {
            foreach (['created', 'adopted', 'updated', 'removed', 'dismissed', 'errors', 'byKind', 'first', 'changedAt'] as $k) if (array_key_exists($k, $prev)) $stored[$k] = $prev[$k];
        } else {
            $stored['changedAt'] = gmdate('Y-m-d\TH:i:s\Z');
        }
        $next = time() + 60 * (int) $row['intervalMin'];
        $db->prepare('UPDATE fork_wanderer_maps SET mapName = ?, lastRunAt = UTC_TIMESTAMP(), lastSuccessAt = UTC_TIMESTAMP(), lastError = ?, failures = 0,
                lastCounts = ?, nextRunAt = ?, firstImportAt = COALESCE(firstImportAt, UTC_TIMESTAMP()), homeSystemID = ?, unconnected = ?,
                removeHeld = IF(removeHeld <=> ?, NULL, removeHeld) WHERE maskID = ?')
            ->execute([$name, $counts['errors'] ? $counts['errors'] . ' change(s) could not be written; see the server log' : (($counts['held']['why'] ?? '') === 'empty' ? wanderer_held_text($counts['held']) : ''), json_encode($stored), wanderer_utc($next),
                (int) $model['stats']['homeSystemID'], (int) $model['stats']['unconnected'], $approve ?: null, $mask]);
        return ['ok' => true, 'counts' => $counts];
    } catch (Throwable $e) {
        wanderer_log('mask ' . $mask . ': run failed: ' . $e->getMessage());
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

function wanderer_record_failure(PDO $db, array $row, $status, $error) {
    $failures = (int) $row['failures'] + 1;
    $next = time() + wanderer_backoff($failures, $row['intervalMin']);
    $db->prepare('UPDATE fork_wanderer_maps SET lastRunAt = UTC_TIMESTAMP(), lastError = ?, lastErrorAt = UTC_TIMESTAMP(), failures = ?, nextRunAt = ? WHERE maskID = ?')
        ->execute([mb_substr((string) $error, 0, 255), $failures, wanderer_utc($next), (string) $row['maskID']]);
    wanderer_log('mask ' . $row['maskID'] . ': ' . $error . ($status ? " (HTTP $status)" : ''));
    return ['ok' => false, 'error' => $error, 'status' => $status];
}
