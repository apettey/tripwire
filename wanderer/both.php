<?php
// Fork-owned: Wanderer sync both ways (direction 'both', see wanderer/wanderer.inc.php): one run is the push (Tripwire ->
// Wanderer, push.php) and then the import (Wanderer -> Tripwire, sync.php), under the mask's lock, so a change on either
// side reaches the other in the same run.
//
// Tripwire wins a tie: the push runs first, so a field changed on both sides between two runs is written to Wanderer
// before the import reads the map again (and then finds Wanderer as Tripwire has it). Neither half writes what the other
// side already has, so the push's writes don't come back as Wanderer changes and the import's don't go out again
// (wanderer_push_plan 'rebase', wanderer_plan $opts['both']). What one side has when the link starts is linked without
// writing, both ways; from then on only changes travel. Deletions travel too: one in Tripwire is removed from Wanderer
// by the push (what it linked), one in Wanderer from Tripwire by the import (with its usual missing-twice and hold rules).

require_once(__DIR__ . '/push.php');

/**
 * One run both ways for a mask (row of fork_wanderer_maps). Returns as wanderer_sync_mask, plus 'fingerprint' (the
 * mask's chain as the push read it, for the worker) and 'push' (the push half's counts).
 */
function wanderer_both_mask(PDO $db, array $row, $reason = 'interval') {
    $mask = (string) $row['maskID'];
    $lock = 'wanderer.' . $mask;
    $got = $db->prepare('SELECT GET_LOCK(CONCAT(LEFT(DATABASE(), 40), ".", ?), 0)');
    $got->execute([$lock]);
    if ((int) $got->fetchColumn() !== 1) return ['ok' => false, 'error' => 'already running', 'busy' => true];
    try {
        $fresh = wanderer_map_row($db, $mask);
        if (!$fresh || !(int) $fresh['enabled'] || $fresh['baseUrl'] !== $row['baseUrl'] || $fresh['mapSlug'] !== $row['mapSlug'] || wanderer_direction($fresh) !== 'both') {
            return ['ok' => false, 'error' => 'the link changed', 'busy' => true];
        }
        $p = wanderer_push_run($db, $fresh, ['both' => true]);
        if (!$p['ok']) {
            if ($fresh['requestedAt'] !== null) $db->prepare('UPDATE fork_wanderer_maps SET requestedAt = NULL WHERE maskID = ?')->execute([$mask]);
            return wanderer_record_failure($db, $fresh, $p['status'], 'Sending to Wanderer: ' . $p['error']) + ['fingerprint' => $p['fingerprint']];
        }
        // the import (the lock is the same one, taken again: MySQL named locks count per connection)
        $r = wanderer_sync_mask($db, $fresh, $reason, $p);
        return $r + ['fingerprint' => $p['fingerprint'], 'push' => $p['counts']];
    } catch (Throwable $e) {
        wanderer_log('mask ' . $mask . ': run both ways failed: ' . $e->getMessage());
        return wanderer_record_failure($db, $row, 0, 'Internal error while syncing (see the server log)');
    } finally {
        $db->prepare('SELECT RELEASE_LOCK(CONCAT(LEFT(DATABASE(), 40), ".", ?))')->execute([$lock]);
    }
}
