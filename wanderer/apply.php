<?php
// Fork-owned: Wanderer map sync, the writes (wanderer/wanderer.inc.php). Signatures and holes go through the same
// functions as a user's edits (signatures.php: addSignature, updateSignature, removeSignature, addWormhole, ...), so the
// map refreshes for everyone on the mask (a changed signature moves the mask's modifiedTime), the audit log
// (Mask Admin > Audit) and hole statistics record them, and Discord / chain alerts see them, with "Wanderer sync"
// (character id 0) as the author. System notes go to comments, structures to fork_structures.

require_once(__DIR__ . '/wanderer.inc.php');
require_once(__DIR__ . '/../signatures.php');   // the classes and write functions only: its request part needs $_POST['signatures']

/** Run signatures.php's writes as "Wanderer sync" (character 0, no account: signatures.php skips its user statistics
 *  then) on $maskID; the audit log and hole statistics they queue are written at the end (a worker never "ends"). */
function wanderer_as_sync(PDO $db, $maskID, callable $fn) {
    $saved = $_SESSION ?? null;
    $_SESSION = ['mask' => (string) $maskID, 'characterID' => 0, 'characterName' => WANDERER_ACTOR, 'userID' => 0];
    try {
        return $fn();
    } finally {
        if (function_exists('audit_flush_pending')) audit_flush_pending();
        if (function_exists('holestats_flush')) holestats_flush();
        $_SESSION = $saved;
    }
}

/** Mapping rows of a link: "kind:key" => [kind, key, ids, origin, quiet, state, dismissed] */
function wanderer_mapping(PDO $db, $linkID) {
    $stmt = $db->prepare('SELECT kind, wandererKey, ids, origin, quiet, dismissed, missing, missingSince, expiresAt, state FROM fork_wanderer_objects WHERE linkID = ?');
    $stmt->execute([(int) $linkID]);
    $out = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $state = json_decode((string) $r['state'], true);
        $out[$r['kind'] . ':' . $r['wandererKey']] = ['kind' => $r['kind'], 'key' => $r['wandererKey'],
            'ids' => array_map('intval', array_filter(explode(',', (string) $r['ids']), 'strlen')), 'origin' => $r['origin'],
            'quiet' => (bool) $r['quiet'], 'dismissed' => (bool) $r['dismissed'], 'missing' => (int) $r['missing'],
            'missingSince' => $r['missingSince'] ? strtotime($r['missingSince'] . ' UTC') : null, 'expiresAt' => $r['expiresAt'] === null ? null : (int) $r['expiresAt'], 'state' => is_array($state) ? $state : null];
    }
    return $out;
}

/** What Tripwire has for the mask (wanderer_plan's $tw). $since: unix time of the last run that planned (null: none) */
function wanderer_tw_state(PDO $db, $maskID, array $mapping, $since = null) {
    $tw = ['sigs' => [], 'holes' => [], 'notes' => [], 'structures' => []];
    $tw['userDeleted'] = wanderer_user_deletes($db, $maskID, $since);
    $stmt = $db->prepare('SELECT id, signatureID, systemID, type, name FROM signatures WHERE maskID = ?');
    $stmt->execute([(string) $maskID]);
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) $tw['sigs'][(int) $r['id']] = $r;
    $stmt = $db->prepare('SELECT id, initialID, secondaryID, type, parent, life, mass FROM wormholes WHERE maskID = ?');
    $stmt->execute([(string) $maskID]);
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) $tw['holes'][(int) $r['id']] = $r;
    $noteIDs = [];
    foreach ($mapping as $m) if ($m['kind'] === 'note' && isset($m['ids'][0])) $noteIDs[] = (int) $m['ids'][0];
    if ($noteIDs) {
        $stmt = $db->prepare('SELECT id, systemID, modifiedByID, modifiedByName FROM comments WHERE maskID = ? AND id IN (' . implode(',', $noteIDs) . ')');
        $stmt->execute([(string) $maskID]);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $tw['notes'][(int) $r['id']] = ['id' => (int) $r['id'], 'systemID' => (int) $r['systemID'],
                'own' => (int) $r['modifiedByID'] === 0 && $r['modifiedByName'] === WANDERER_ACTOR];
        }
    }
    // the sync's own notes (no pilot changed them) that no link holds: a note let go of (a link for one system, wanderer/
    // scope.php) is taken over again when its system is synced again, not written a second time (wanderer_plan)
    $tw['freeNotes'] = [];
    $held = [];
    $stmt = $db->prepare("SELECT o.ids FROM fork_wanderer_objects o JOIN fork_wanderer_maps m ON m.linkID = o.linkID WHERE m.maskID = ? AND o.kind = 'note'");
    $stmt->execute([(string) $maskID]);
    foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $ids) $held[(int) $ids] = true;
    $stmt = $db->prepare('SELECT id, systemID, comment FROM comments WHERE maskID = ? AND modifiedByID = 0 AND modifiedByName = ? ORDER BY id');
    $stmt->execute([(string) $maskID, WANDERER_ACTOR]);
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
        // (its header line names the map it was written for: wanderer_note_html)
        if (!isset($held[(int) $r['id']])) $tw['freeNotes'][(int) $r['systemID']][(int) $r['id']] = wanderer_note_head((string) $r['comment']);
    }
    try {
        $stmt = $db->prepare('SELECT id, systemID, typeID, name, goneAt FROM fork_structures WHERE maskID = ?');
        $stmt->execute([(string) $maskID]);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $tw['structures'][(int) $r['id']] = ['id' => (int) $r['id'], 'systemID' => (int) $r['systemID'], 'typeID' => $r['typeID'] === null ? null : (int) $r['typeID'],
                'name' => (string) $r['name'], 'gone' => $r['goneAt'] !== null];
        }
    } catch (PDOException $e) { /* no Structures table yet: created on first use below */ }
    return $tw;
}

/**
 * Deletes by users (not the sync, character 0) the audit log recorded since $since (unix: the last run that planned,
 * less 10 minutes, and at least a day back; null: all it keeps): ['wh' => [wormhole id => true], 'sig' => ["system:sig
 * id" => true]]. Tripwire's clean-up (MySQL events) writes no entry, so an object gone without one was cleaned up
 * (wanderer_cleaned_up). null when the audit log is off.
 */
function wanderer_user_deletes(PDO $db, $maskID, $since) {
    if (!function_exists('audit_days') || audit_days() < 1) return null;
    $out = ['wh' => [], 'sig' => []];
    try {
        $stmt = $db->prepare("SELECT entity, systemID, subject, detail FROM fork_audit_log WHERE maskID = ? AND action = 'delete'
            AND entity IN ('signature', 'wormhole') AND characterID <> 0 AND at >= ?");
        $stmt->execute([(string) $maskID, gmdate('Y-m-d H:i:s', $since ? min((int) $since - 600, time() - 86400) : 0)]);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            if ($r['entity'] === 'wormhole') {
                $d = json_decode((string) $r['detail'], true);
                if (is_array($d) && !empty($d['wh'])) $out['wh'][(int) $d['wh']] = true;
            } elseif ($r['subject'] !== '') {
                $out['sig'][(int) $r['systemID'] . ':' . strtolower($r['subject'])] = true;
            }
        }
    } catch (PDOException $e) { /* no audit table yet: nothing deleted by anyone was logged */ }
    return $out;
}

/**
 * Was a hole's critical (EOL) set by a pilot, rather than by Tripwire's wormholeCritical event (under 4 h left; writes no
 * audit entry and leaves modifiedBy 0 "Tripwire")? With the audit log (it records every life a user sets, and keeps
 * weeks, holes live two days at most): the latest life it recorded for the hole is a user's critical; none recorded = not
 * a user's. Without it: a side was last saved by a user.
 */
function wanderer_pilot_critical(PDO $db, $maskID, $w, $sideA, $sideB) {
    if (function_exists('audit_days') && audit_days() > 0) {
        try {
            // "wh" is the last key of every wormhole entry's detail (audit_wormhole_summary, audit_wormhole_updated,
            // audit_signature_updated), so the id is anchored; holes live two days at most
            $stmt = $db->prepare("SELECT characterID, action, detail FROM fork_audit_log WHERE maskID = ? AND entity = 'wormhole'
                AND action IN ('add', 'update') AND at >= UTC_TIMESTAMP() - INTERVAL 3 DAY AND detail LIKE ? ORDER BY id DESC LIMIT 50");
            $stmt->execute([(string) $maskID, '%"wh":' . (int) $w->id . '}']);
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $d = json_decode((string) $r['detail'], true);
                if (!is_array($d) || (int) ($d['wh'] ?? 0) !== (int) $w->id) continue;
                $life = $r['action'] === 'add' ? ($d['life'] ?? null) : ($d['changes']['life'][1] ?? null);
                if ($life === null) continue;
                return (int) $r['characterID'] !== 0 && $life === 'critical';
            }
            return false;
        } catch (PDOException $e) { /* no audit table yet */ }
    }
    foreach ([$sideA, $sideB] as $s) if ((int) $s->modifiedByID !== 0 && $s->modifiedByName !== WANDERER_ACTOR) return true;
    return false;
}

function wanderer_save_mapping(PDO $db, $linkID, $kind, $key, array $ids, $origin, $quiet, array $state, $dismissed = false) {
    $db->prepare('INSERT INTO fork_wanderer_objects (linkID, kind, wandererKey, ids, origin, quiet, dismissed, state, updatedAt)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, UTC_TIMESTAMP())
            ON DUPLICATE KEY UPDATE ids = VALUES(ids), origin = VALUES(origin), quiet = VALUES(quiet), dismissed = VALUES(dismissed), state = VALUES(state), missing = 0, missingSince = NULL, updatedAt = VALUES(updatedAt)')
        ->execute([(int) $linkID, $kind, (string) $key, implode(',', array_map('intval', $ids)), $origin, $quiet ? 1 : 0, $dismissed ? 1 : 0, json_encode($state)]);
}

function wanderer_forget_mapping(PDO $db, $linkID, $kind, $key) {
    $db->prepare('DELETE FROM fork_wanderer_objects WHERE linkID = ? AND kind = ? AND wandererKey = ?')->execute([(int) $linkID, $kind, (string) $key]);
}

/**
 * Several maps on one mask: what the mask's other import links (import or both ways, not paused, synced in the last
 * WANDERER_KEEP_FRESH seconds) still have from their own maps (not missing there), by Tripwire row: ['hole' => [wormhole
 * id => true], 'sig' => [signature id => true], 'structure' => [id => true]]. A hole's sides count as signatures. Not
 * what such a link has only because its own push sent it there (both ways: a relay of this link's object). One read,
 * for a whole run (the other links don't write while this one runs: the mask's lock).
 */
function wanderer_kept_index(PDO $db, $maskID, $linkID) {
    $stmt = $db->prepare("SELECT o.kind, o.ids FROM fork_wanderer_objects o JOIN fork_wanderer_maps m ON m.linkID = o.linkID
        LEFT JOIN fork_wanderer_pushed p ON m.direction = 'both' AND p.linkID = o.linkID AND p.origin = 'created' AND p.wandererID = o.wandererKey
        WHERE m.maskID = ? AND m.linkID <> ? AND m.enabled = 1 AND m.direction <> 'push' AND m.lastSuccessAt >= UTC_TIMESTAMP() - INTERVAL " . (int) WANDERER_KEEP_FRESH . " SECOND
        AND o.dismissed = 0 AND o.missing = 0 AND o.kind IN ('hole', 'whsig', 'sig', 'structure') AND p.linkID IS NULL");
    $stmt->execute([(string) $maskID, (int) $linkID]);
    $index = ['hole' => [], 'sig' => [], 'structure' => []];
    foreach ($stmt->fetchAll(PDO::FETCH_NUM) as [$kind, $ids]) {
        $ids = array_map('intval', array_filter(explode(',', (string) $ids), 'strlen'));
        if (!$ids || $ids[0] <= 0) continue;
        if ($kind === 'structure') { $index['structure'][$ids[0]] = true; continue; }
        if ($kind === 'sig') { $index['sig'][$ids[0]] = true; continue; }
        $index['hole'][$ids[0]] = true;
        foreach (array_slice($ids, 1) as $i) if ($i > 0) $index['sig'][$i] = true;
    }
    return $index;
}

/**
 * Does another import link of the mask still have the Tripwire object of mapping $row from its own map
 * (wanderer_kept_index)? Then a link whose map lost it lets go of it (forgets its mapping) instead of removing it from
 * Tripwire: the chain is the union of the maps. Matched across kinds: a signature one map has as a plain signature and
 * another as a hole's side keeps the hole (removing the signature would take the hole with it), and the reverse.
 * $index: wanderer_kept_index() of this run (read now when not given).
 */
function wanderer_kept_by_other(PDO $db, $maskID, $linkID, array $row, ?array $index = null) {
    $ids = array_map('intval', $row['ids'] ?? []);
    if (!$ids || $ids[0] <= 0) return false;
    if ($index === null) $index = wanderer_kept_index($db, $maskID, $linkID);
    if ($row['kind'] === 'structure') return isset($index['structure'][$ids[0]]);
    if ($row['kind'] === 'sig') return isset($index['sig'][$ids[0]]);
    if ($row['kind'] !== 'hole' && $row['kind'] !== 'whsig') return false;   // (notes: one per map)
    if (isset($index['hole'][$ids[0]])) return true;
    foreach (array_slice($ids, 1) as $i) if ($i > 0 && isset($index['sig'][$i])) return true;
    return false;
}

// ---- Signature / hole writes (through signatures.php) ----

function wanderer_sig_fetch(PDO $db, $id) {
    [$ok, $sig] = fetchSignature((int) $id, $db);
    return $ok ? $sig : null;
}

function wanderer_hole_fetch(PDO $db, $id) {
    [$ok, $w] = fetchWormhole((int) $id, $db);
    return $ok ? $w : null;
}

/** Adds a hole: signature in A, signature in B (or a generic index), wormhole. Returns [wormholeID, sigA id, sigB id] or null. */
function wanderer_add_hole(PDO $db, $a, $b, $sigA, $sigB, array $st, $lifeTime, $statusFrom = null) {
    $lifeTime = $lifeTime ?: date('Y-m-d H:i:s');
    $common = ['type' => 'wormhole', 'lifeTime' => $lifeTime, 'lifeLength' => $st['lifeLength'],
        'lifeLeft' => wanderer_hole_left($st['timeStatus'] ?? 0, $statusFrom ?? strtotime($lifeTime))];
    [$ok1, $s1, $e1] = addSignature($common + ['signatureID' => $sigA, 'systemID' => $a, 'name' => $st['nameA'] ?? null], $db);
    if (!$ok1) throw new RuntimeException('could not add a signature: ' . json_encode($e1));
    [$ok2, $s2, $e2] = addSignature($common + ['signatureID' => $sigB, 'systemID' => $b, 'name' => $st['nameB'] ?? null], $db);
    if (!$ok2) { removeSignature($s1, $db); throw new RuntimeException('could not add a signature: ' . json_encode($e2)); }
    [$ok3, $w, $e3] = addWormhole(['initialID' => $s1->id, 'secondaryID' => $s2->id, 'type' => $st['type'], 'parent' => $st['parent'],
        'life' => $st['life'], 'mass' => $st['mass']], $db);
    if (!$ok3) { removeSignature($s1, $db); removeSignature($s2, $db); throw new RuntimeException('could not add a wormhole: ' . json_encode($e3)); }
    return [(int) $w->id, (int) $s1->id, (int) $s2->id];
}

/** Writes a hole's state onto Tripwire's rows. $sideA / $sideB: the signature rows in Wanderer's A / B system; $fields: the
 *  state fields to write (all of them for a new link, the changed ones later); $fillOnly: adoption (only blanks, and only
 *  a worse life / mass). $b: B's system (a far side not known yet is set to it). Always saves both signatures, so every
 *  browser on the mask picks the change (and the mark) up. The life left follows Wanderer: $statusFrom is when the
 *  time_status was set (unix). $mayExtend: Wanderer's status went up (a reset by hand there): only then may the life left
 *  grow; a step-down (24h -> 16h ...) or an adoption never gives a hole more life than Tripwire has (a pilot's EOL stays).
 *  Adoption keeps Tripwire's lifeLength; a hole whose side never expires (lifeLength 0) keeps its lifeLength and lifeLeft. */
function wanderer_write_hole(PDO $db, $w, $sideA, $sideB, array $st, array $fields, $fillOnly, $b = null, $statusFrom = null, $mayExtend = true) {
    $aIsInitial = (int) $w->initialID === (int) $sideA->id;
    // before any write: setting lifeLength makes the signature recompute lifeLeft from lifeTime
    $current = $sideA->lifeLeft ? strtotime($sideA->lifeLeft) : false;
    $neverExpires = (int) $sideA->lifeLength === 0 || (int) $sideB->lifeLength === 0;
    $f = array_flip($fields);
    $sev = ['stable' => 0, 'destab' => 1, 'critical' => 2];
    if (isset($f['sigA']) && $st['sigA'] !== null && (!$fillOnly || wanderer_blank_sig($sideA->signatureID))) $sideA->signatureID = $st['sigA'];
    if (isset($f['sigB']) && $st['sigB'] !== null && (!$fillOnly || wanderer_blank_sig($sideB->signatureID))) $sideB->signatureID = $st['sigB'];
    if ($b !== null && (int) $sideB->systemID < 30000000) $sideB->systemID = (int) $b;
    // A type Wanderer doesn't know (any more) leaves Tripwire's as it is, also a size-only one over a real type (Wanderer
    // lost the signatures that carried it, e.g. an answer without signatures)
    if ((isset($f['type']) || isset($f['parent'])) && $st['type'] !== null && !(wanderer_blank_type($st['type']) && !wanderer_blank_type($w->type))
        && (!$fillOnly || wanderer_blank_type($w->type))) {
        $w->type = $st['type'];
        if ($st['parent'] !== null) $w->parent = ($st['parent'] === 'initial') === $aIsInitial ? 'initial' : 'secondary';
    }
    if (isset($f['lifeLength']) && !$fillOnly && !$neverExpires) { $sideA->lifeLength = $st['lifeLength']; $sideB->lifeLength = $st['lifeLength']; }
    if ((isset($f['life']) || isset($f['eol'])) && (!$fillOnly || ($st['life'] === 'critical' && $w->life !== 'critical'))) $w->life = $st['life'];
    if ((isset($f['timeStatus']) || isset($f['life']) || isset($f['eol'])) && !$neverExpires) {
        $left = wanderer_hole_left($st['timeStatus'] ?? 0, $statusFrom ?? time());
        $shorterOnly = $fillOnly || !$mayExtend;
        if ($shorterOnly && $current !== false && $current < strtotime($left)) $left = date('Y-m-d H:i:s', $current);
        $sideA->lifeLeft = $left;
        $sideB->lifeLeft = $left;
    }
    if (isset($f['mass']) && (!$fillOnly || $sev[$st['mass']] > ($sev[$w->mass] ?? 0))) $w->mass = $st['mass'];
    // chain names: the plan decided (wanderer_name_fields); an adoption only fills a blank
    foreach (['nameA' => $sideA, 'nameB' => $sideB] as $n => $side) {
        if (!isset($f[$n]) || !array_key_exists($n, $st)) continue;
        if (!$fillOnly) $side->name = $st[$n];
        elseif ($st[$n] !== null && wanderer_name($side->name, WANDERER_TW_NAME_MAX) === null) $side->name = $st[$n];
    }
    $sideA->type = 'wormhole';
    $sideB->type = 'wormhole';
    // lifeLeft/lifeTime of both signatures of a hole must match (as signatures.php keeps them)
    $sideB->lifeTime = $sideA->lifeTime;
    updateSignature($sideA, $db);
    updateSignature($sideB, $db);
    updateWormhole($w, $db);
}

/** Removes a hole (wormhole and both signatures), as a user's delete does */
function wanderer_remove_hole(PDO $db, $wormholeID) {
    $w = wanderer_hole_fetch($db, $wormholeID);
    if (!$w) return false;
    $s1 = wanderer_sig_fetch($db, $w->initialID);
    $s2 = wanderer_sig_fetch($db, $w->secondaryID);
    removeWormhole(['id' => $w->id], $db);
    if ($s1) removeSignature($s1, $db);
    if ($s2) removeSignature($s2, $db);
    return true;
}

/** Turns a plain signature into one side of a hole (the other side in $otherSystem): as the signature dialog's
 *  "used to be just a regular signature" update. Returns [wormholeID, this sig id, other sig id]. */
function wanderer_sig_to_hole(PDO $db, $sig, $otherSystem, $otherSig, array $st, $thisIsA, $statusFrom = null) {
    $sig->type = 'wormhole';
    // (its chain name: filled in when it has none)
    $mine = $st[$thisIsA ? 'nameA' : 'nameB'] ?? null;
    if ($mine !== null && wanderer_name($sig->name, WANDERER_TW_NAME_MAX) === null) $sig->name = $mine;
    if ((int) $sig->lifeLength !== 0) {   // one that never expires (lifeLength 0) stays so, the new side too
        $sig->lifeLength = $st['lifeLength'];
        $sig->lifeLeft = wanderer_hole_left($st['timeStatus'] ?? 0, $statusFrom ?? time());
    }
    updateSignature($sig, $db);
    [$ok, $s2, $e] = addSignature(['signatureID' => $otherSig, 'systemID' => $otherSystem, 'type' => 'wormhole', 'lifeTime' => $sig->lifeTime,
        'lifeLength' => $sig->lifeLength, 'lifeLeft' => $sig->lifeLeft, 'name' => $st[$thisIsA ? 'nameB' : 'nameA'] ?? null], $db);
    if (!$ok) throw new RuntimeException('could not add a signature: ' . json_encode($e));
    $parent = $st['parent'] === null ? null : (($st['parent'] === 'initial') === $thisIsA ? 'initial' : 'secondary');
    [$ok, $w, $e] = addWormhole(['initialID' => $sig->id, 'secondaryID' => $s2->id, 'type' => $st['type'], 'parent' => $parent,
        'life' => $st['life'], 'mass' => $st['mass']], $db);
    if (!$ok) throw new RuntimeException('could not add a wormhole: ' . json_encode($e));
    return [(int) $w->id, (int) $sig->id, (int) $s2->id];
}

// ---- Apply ----

/**
 * Carries out wanderer_plan()'s actions for a mask. $quiet: the first import (holes it creates are recorded as already
 * seen by the Discord new-hole / k-space notices, and marked so the in-app chain alerts skip them). Returns the counts
 * ['created' => n, 'adopted' => n, 'updated' => n, 'removed' => n, 'kept' => n, 'errors' => n, 'byKind' => [...]].
 */
function wanderer_apply(PDO $db, $maskID, $linkID, array $actions, $quiet = false, $mapName = '') {
    $counts = ['created' => 0, 'adopted' => 0, 'updated' => 0, 'removed' => 0, 'dismissed' => 0, 'errors' => 0, 'missing' => 0, 'held' => null, 'byKind' => []];
    foreach ($actions as $a) if ($a['op'] === 'hold') $counts['held'] = ['why' => $a['key'], 'count' => (int) $a['count'],
        'releaseAt' => $a['releaseAt'] ? gmdate('Y-m-d\TH:i:s\Z', $a['releaseAt']) : null];
    $bump = function ($op, $kind) use (&$counts) {
        $counts[$op]++;
        $counts['byKind'][$kind][$op] = ($counts['byKind'][$kind][$op] ?? 0) + 1;
    };
    $index = null;   // (wanderer_kept_index, read at the first delete)
    $kept = function (array $row) use ($db, $maskID, $linkID, &$index) {
        if ($index === null) $index = wanderer_kept_index($db, $maskID, $linkID);
        return wanderer_kept_by_other($db, $maskID, $linkID, $row, $index);
    };
    wanderer_as_sync($db, $maskID, function () use ($db, $maskID, $linkID, $actions, $quiet, &$counts, $bump, $kept) {
        foreach ($actions as $a) {
            try {
                $r = wanderer_apply_one($db, $maskID, $linkID, $a, $quiet, $kept);
                if ($r === 'removed' || $r === 'created' || $r === 'adopted' || $r === 'updated' || $r === 'dismissed') $bump($r, $a['kind']);
                elseif ($r === 'missing') $counts['missing']++;
            } catch (Throwable $e) {
                $counts['errors']++;
                wanderer_log('mask ' . $maskID . ' link ' . (int) $linkID . ': ' . $a['op'] . ' ' . $a['kind'] . ' ' . $a['key'] . ' failed: ' . $e->getMessage());
            }
        }
    });
    return $counts;
}

/** One action; returns what happened (created / adopted / updated / removed / dismissed / forgotten / skipped) */
function wanderer_apply_one(PDO $db, $maskID, $linkID, array $a, $quiet, ?callable $kept = null) {
    $kind = $a['kind'];
    $key = $a['key'];
    $obj = $a['obj'] ?? null;
    $st = $obj['state'] ?? null;
    switch ($a['op']) {
        case 'hold':
            return 'skipped';
        case 'rebase':
            // (both ways) changed in Wanderer to what Tripwire has already: nothing to write, the new state is the sync's
            $row = $a['row'];
            wanderer_save_mapping($db, $linkID, $kind, $key, $row['ids'], $row['origin'], $row['quiet'], $st);
            return 'seen';
        case 'seen':
            $db->prepare('UPDATE fork_wanderer_objects SET missing = 0, missingSince = NULL WHERE linkID = ? AND kind = ? AND wandererKey = ?')->execute([(int) $linkID, $kind, (string) $key]);
            return 'seen';
        case 'miss':
            // first snapshot without it: removed only if the next one lacks it too
            $db->prepare('UPDATE fork_wanderer_objects SET missingSince = IF(missing = 0, UTC_TIMESTAMP(), missingSince), missing = LEAST(missing + 1, 250) WHERE linkID = ? AND kind = ? AND wandererKey = ?')->execute([(int) $linkID, $kind, (string) $key]);
            return 'missing';
        case 'forget':
            wanderer_forget_mapping($db, $linkID, $kind, $key);
            return 'forgotten';
        case 'dismiss':
            // removed in Tripwire by someone: the sync leaves it gone while Wanderer keeps it (no fight over it)
            $row = $a['row'];
            wanderer_save_mapping($db, $linkID, $kind, $key, $row['ids'], $row['origin'], $row['quiet'], $obj['state'], true);
            return 'dismissed';
        case 'delete':
            $row = $a['row'];
            // another linked map still has it: it stays in Tripwire, that link's (this one lets go)
            if ($kept ? $kept($row) : wanderer_kept_by_other($db, $maskID, $linkID, $row)) {
                wanderer_forget_mapping($db, $linkID, $kind, $key);
                return 'forgotten';
            }
            wanderer_delete_object($db, $maskID, $row);
            wanderer_forget_mapping($db, $linkID, $kind, $key);
            return 'removed';
        case 'create':
            // ($a['quiet']: back after Tripwire's clean-up removed it during a Wanderer outage: no new-hole alerts, and the
            // mapping keeps its origin)
            $q = $quiet || !empty($a['quiet']);
            $ids = wanderer_create_object($db, $maskID, $kind, $obj);
            if ($ids === null) return 'skipped';
            wanderer_save_mapping($db, $linkID, $kind, $key, $ids, $a['origin'] ?? 'created', $q, $st);
            if ($q) wanderer_quiet_new($db, $maskID, $kind, $ids, $obj);
            return 'created';
        case 'adopt':
            $ids = wanderer_adopt_object($db, $maskID, $kind, $obj, $a['target'], empty($a['link']));
            if ($ids === null) {   // not adoptable after all (see wanderer_adopt_object): a new one
                $q = $quiet || !empty($a['quiet']);
                $ids = wanderer_create_object($db, $maskID, $kind, $obj);
                if ($ids === null) return 'skipped';
                wanderer_save_mapping($db, $linkID, $kind, $key, $ids, $a['origin'] ?? 'created', $q, $st);
                if ($q) wanderer_quiet_new($db, $maskID, $kind, $ids, $obj);
                return 'created';
            }
            // ($a['origin'], of a mapping coming back after Tripwire's clean-up, is for a create only: what it adopts now is
            // a pilot's, never "created" by the sync, so Disconnect > remove never deletes it)
            $origin = ($a['target']['origin'] ?? '') === 'created' ? 'created' : 'adopted';
            wanderer_save_mapping($db, $linkID, $kind, $key, $ids, $origin, $quiet && $origin === 'created', $st);
            return 'adopted';
        case 'update':
            $row = $a['row'];
            $ids = wanderer_update_object($db, $maskID, $row, $obj, $a['fields'], $a['absorb'] ?? []);
            wanderer_save_mapping($db, $linkID, $kind, $key, $ids ?: $row['ids'], $row['origin'], $row['quiet'], $st);
            return 'updated';
    }
    return 'skipped';
}

/** New Tripwire object for a Wanderer one; returns the ids to remember */
function wanderer_create_object(PDO $db, $maskID, $kind, array $obj) {
    $st = $obj['state'];
    if ($kind === 'hole') return wanderer_add_hole($db, $obj['a'], $obj['b'], $st['sigA'], $st['sigB'], $st, $obj['lifeTime'], $obj['statusFrom'] ?? null);
    if ($kind === 'whsig') return wanderer_add_hole($db, $obj['systemID'], $st['dest'], $st['sig'], null, $st + ['sigA' => $st['sig'], 'sigB' => null, 'nameA' => $st['name'] ?? null], $obj['lifeTime'], $obj['statusFrom'] ?? null);
    if ($kind === 'sig') {
        $lifeTime = $obj['lifeTime'] ?: date('Y-m-d H:i:s');
        $left = date('Y-m-d H:i:s', max(strtotime($lifeTime) + $st['lifeLength'], time() + 3600));
        [$ok, $s, $e] = addSignature(['signatureID' => $st['sig'], 'systemID' => $obj['systemID'], 'type' => $st['type'], 'name' => $st['name'],
            'lifeTime' => $lifeTime, 'lifeLength' => $st['lifeLength'], 'lifeLeft' => $left], $db);
        if (!$ok) throw new RuntimeException('could not add a signature: ' . json_encode($e));
        return [(int) $s->id];
    }
    if ($kind === 'note') {
        $db->prepare('INSERT INTO comments (systemID, comment, created, createdByID, createdByName, modifiedByID, modifiedByName, maskID)
            VALUES (?, ?, NOW(), 0, ?, 0, ?, ?)')->execute([$obj['systemID'], $st['html'], WANDERER_ACTOR, WANDERER_ACTOR, (string) $maskID]);
        return [(int) $db->lastInsertId()];
    }
    if ($kind === 'structure') return wanderer_structure_write($db, $maskID, null, $obj, false);
    return null;
}

/**
 * Links an existing Tripwire object, filling in what it lacks ($write false, both ways: as it is, except a hole's far side
 * Tripwire doesn't know yet (its system, a blank signature ID; Tripwire with only one side of a hole gets the other)).
 * Returns ids, or null when it can't be taken over.
 */
function wanderer_adopt_object(PDO $db, $maskID, $kind, array $obj, array $target, $write = true) {
    $st = $obj['state'];
    $all = array_keys($st);
    if ($kind === 'hole') {
        if (!empty($target['hole'])) {
            $w = wanderer_hole_fetch($db, $target['hole']);
            if (!$w) return null;
            $s1 = wanderer_sig_fetch($db, $w->initialID);
            $s2 = wanderer_sig_fetch($db, $w->secondaryID);
            if (!$s1 || !$s2) return null;
            if (isset($target['sig'])) {
                // found by a signature ID: that side is target['side']; the other side must be a far side not known yet
                $known = (int) $target['sig'] === (int) $s1->id ? $s1 : $s2;
                $other = $known === $s1 ? $s2 : $s1;
                $otherSystem = $target['side'] === 'a' ? $obj['b'] : $obj['a'];
                if ((int) $other->systemID >= 30000000 && (int) $other->systemID !== (int) $otherSystem) return null;   // leads elsewhere in Tripwire
                $sideA = $target['side'] === 'a' ? $known : $other;
                $sideB = $sideA === $known ? $other : $known;
                $farUnknown = (int) $other->systemID < 30000000;
                if ($farUnknown) $other->systemID = (int) $otherSystem;
            } else {
                $sideA = (int) $s1->systemID === (int) $obj['a'] ? $s1 : $s2;
                $sideB = $sideA === $s1 ? $s2 : $s1;
            }
            if ($write) wanderer_write_hole($db, $w, $sideA, $sideB, $st, $all, true, null, $obj['statusFrom'] ?? null);
            // linked as it is, except what Tripwire doesn't know yet: the far side's system and a blank signature ID
            // and a chain name a side lacks
            elseif (!empty($farUnknown) || (wanderer_blank_sig($sideA->signatureID) && $st['sigA'] !== null) || (wanderer_blank_sig($sideB->signatureID) && $st['sigB'] !== null)
                || (($st['nameA'] ?? null) !== null && wanderer_name($sideA->name, WANDERER_TW_NAME_MAX) === null)
                || (($st['nameB'] ?? null) !== null && wanderer_name($sideB->name, WANDERER_TW_NAME_MAX) === null)) {
                wanderer_write_hole($db, $w, $sideA, $sideB, $st, ['sigA', 'sigB', 'nameA', 'nameB'], true, null, $obj['statusFrom'] ?? null);
            }
            return [(int) $w->id, (int) $sideA->id, (int) $sideB->id];
        }
        $sig = wanderer_sig_fetch($db, $target['sig']);
        if (!$sig) return null;
        $isA = $target['side'] === 'a';
        [$wid, $thisID, $otherID] = wanderer_sig_to_hole($db, $sig, $isA ? $obj['b'] : $obj['a'], $isA ? $st['sigB'] : $st['sigA'], $st, $isA, $obj['statusFrom'] ?? null);
        return $isA ? [$wid, $thisID, $otherID] : [$wid, $otherID, $thisID];
    }
    if ($kind === 'whsig') {
        if (!empty($target['hole'])) {
            $w = wanderer_hole_fetch($db, $target['hole']);
            if (!$w) return null;
            $s1 = wanderer_sig_fetch($db, $w->initialID);
            $s2 = wanderer_sig_fetch($db, $w->secondaryID);
            if (!$s1 || !$s2) return null;
            $sideA = (int) $s1->id === (int) $target['sig'] ? $s1 : $s2;
            $sideB = $sideA === $s1 ? $s2 : $s1;
            $named = $st + ['sigA' => $st['sig'], 'sigB' => null, 'nameA' => $st['name'] ?? null];
            // (a side with no ID yet gets it: a link for one system's adoption of the hole there, wanderer/scope.php)
            $fill = wanderer_blank_sig($sideA->signatureID) && ($st['sig'] ?? null) !== null ? ['sigA'] : [];
            if ($write) wanderer_write_hole($db, $w, $sideA, $sideB, $named, array_merge(['type', 'parent', 'life', 'mass', 'timeStatus', 'nameA'], $fill), true, null, $obj['statusFrom'] ?? null);
            // (linked as it is: only a chain name its side lacks, and its ID)
            elseif ($fill || (($st['name'] ?? null) !== null && wanderer_name($sideA->name, WANDERER_TW_NAME_MAX) === null)) wanderer_write_hole($db, $w, $sideA, $sideB, $named, array_merge(['nameA'], $fill), true);
            return [(int) $w->id, (int) $sideA->id, (int) $sideB->id];
        }
        $sig = wanderer_sig_fetch($db, $target['sig']);
        if (!$sig) return null;
        return wanderer_sig_to_hole($db, $sig, $st['dest'], null, $st + ['nameA' => $st['name'] ?? null], true, $obj['statusFrom'] ?? null);
    }
    if ($kind === 'sig') {
        $sig = wanderer_sig_fetch($db, $target['sig']);
        if (!$sig) return null;
        // linked as it is, except a type Tripwire doesn't know yet (unknown), filled in below with its name
        if (!$write && !($sig->type === 'unknown' && $st['type'] !== 'unknown')) return [(int) $sig->id];
        if ($sig->type === 'unknown' && $st['type'] !== 'unknown') $sig->type = $st['type'];
        if (($sig->name === null || $sig->name === '') && $st['name'] !== null && $sig->type === $st['type']) $sig->name = $st['name'];
        updateSignature($sig, $db);
        return [(int) $sig->id];
    }
    if ($kind === 'structure') return wanderer_structure_write($db, $maskID, (int) $target['structure'], $obj, true);
    if ($kind === 'note') {
        // (the sync's own note, let go of before: its text as Wanderer has it now, while still no pilot changed it)
        $db->prepare('UPDATE comments SET comment = ?, modified = NOW() WHERE id = ? AND maskID = ? AND modifiedByID = 0 AND modifiedByName = ?')
            ->execute([$st['html'], (int) $target['note'], (string) $maskID, WANDERER_ACTOR]);
        return [(int) $target['note']];
    }
    return null;
}

/** A Wanderer object changed: writes the fields that changed in Wanderer since the last sync */
function wanderer_update_object(PDO $db, $maskID, array $row, array $obj, array $fields, array $absorb = []) {
    $st = $obj['state'];
    $ids = $row['ids'];
    if ($row['kind'] === 'hole' || $row['kind'] === 'whsig') {
        $w = wanderer_hole_fetch($db, $ids[0]);
        $sideA = wanderer_sig_fetch($db, $ids[1] ?? 0);
        $sideB = wanderer_sig_fetch($db, $ids[2] ?? 0);
        if (!$w || !$sideA || !$sideB) return null;
        foreach ($absorb as $side => $plainID) {
            $old = $side === 'a' ? $sideA : $sideB;
            $new = wanderer_take_side($db, $w, $old, $plainID);
            if ($new === null) continue;
            if ($side === 'a') { $sideA = $new; $ids[1] = (int) $new->id; } else { $sideB = $new; $ids[2] = (int) $new->id; }
        }
        if ($row['kind'] === 'whsig') {
            $map = ['sig' => 'sigA', 'name' => 'nameA'];
            $fields = array_map(function ($f) use ($map) { return $map[$f] ?? $f; }, $fields);
            // the far side follows Wanderer's class (or Thera) unless a user set it to something else meanwhile
            if (in_array('dest', $fields, true) && isset($row['state']['dest']) && (int) $sideB->systemID === (int) $row['state']['dest']) $sideB->systemID = (int) $st['dest'];
            $st = $st + ['sigA' => $st['sig'], 'sigB' => null, 'nameA' => $st['name'] ?? null];
        }
        // a time_status Wanderer changed counts from now (when the sync saw it: Wanderer's start_time isn't in its API); a
        // mapping from before the sync knew time_status takes it from the connection's last change
        $from = isset($row['state']['timeStatus']) ? time() : ($obj['statusFrom'] ?? time());
        $up = isset($row['state']['timeStatus'], $st['timeStatus']) && wanderer_status_hours($st['timeStatus']) > wanderer_status_hours($row['state']['timeStatus']);
        // critical in Tripwire while Wanderer didn't say so: a pilot's EOL stays (Wanderer never gives it more life);
        // Tripwire's own (wormholeCritical, under 4 h left) gives way to a reset in Wanderer, back to Wanderer's life
        if ($w->life === 'critical' && ($row['state']['life'] ?? null) !== 'critical' && ($st['life'] ?? null) !== 'critical') {
            if (wanderer_pilot_critical($db, $maskID, $w, $sideA, $sideB)) $up = false;
            elseif ($up) $fields[] = 'life';
        }
        wanderer_write_hole($db, $w, $sideA, $sideB, $st, $fields, false, null, $from, $up);
        return $ids;
    }
    if ($row['kind'] === 'sig') {
        $sig = wanderer_sig_fetch($db, $ids[0]);
        if (!$sig) return null;
        $f = array_flip($fields);
        if (isset($f['sig'])) $sig->signatureID = $st['sig'];
        if (isset($f['type']) && $sig->type !== 'wormhole') $sig->type = $st['type'];
        if (isset($f['name'])) $sig->name = $st['name'];
        updateSignature($sig, $db);
        return $ids;
    }
    if ($row['kind'] === 'note') {
        $db->prepare('UPDATE comments SET comment = ?, modified = NOW() WHERE id = ? AND maskID = ? AND modifiedByID = 0 AND modifiedByName = ?')
            ->execute([$st['html'], (int) $ids[0], (string) $maskID, WANDERER_ACTOR]);
        return $ids;
    }
    if ($row['kind'] === 'structure') return wanderer_structure_write($db, $maskID, (int) $ids[0], $obj, false, $fields);
    return $ids;
}

/** A user's plain signature (same ID, same system) becomes the hole's side $old: the wormhole points at it, it takes the
 *  side's life times (both sides of a hole share them), and the old side row goes. Returns the new side, or null. */
function wanderer_take_side(PDO $db, $w, $old, $plainID) {
    $plain = wanderer_sig_fetch($db, $plainID);
    if (!$plain || (int) $plain->systemID !== (int) $old->systemID || (string) $plain->maskID !== (string) $old->maskID) return null;
    $col = (int) $w->initialID === (int) $old->id ? 'initialID' : 'secondaryID';
    $db->prepare("UPDATE wormholes SET $col = ? WHERE id = ? AND maskID = ?")->execute([(int) $plain->id, (int) $w->id, (string) $w->maskID]);
    $w->$col = (int) $plain->id;
    $plain->type = 'wormhole';
    $plain->lifeTime = $old->lifeTime;
    $plain->lifeLength = $old->lifeLength;
    $plain->lifeLeft = $old->lifeLeft;
    // (and the side's chain name, when the plain signature has none: model.php "Chain names")
    if (wanderer_name($plain->name ?? '', WANDERER_TW_NAME_MAX) === null && wanderer_name($old->name ?? '', WANDERER_TW_NAME_MAX) !== null) $plain->name = $old->name;
    removeSignature($old, $db);
    return $plain;
}

/**
 * Wanderer is the source of truth for the life of what the sync keeps: a synced or adopted hole or signature Wanderer
 * still lists is never left to Tripwire's own clean-up (signatureClean / wormholeClean). Both sides of a hole alike:
 *  - a hole critical in Tripwire (EOL, a pilot's or Wanderer's): kept clear of the clean-up deadline, in its life-states
 *    band (wanderer_critical_floor);
 *  - a hole stable in Wanderer and in Tripwire: under WANDERER_KEEP_ALIVE_STABLE -> WANDERER_KEEP_PUSH_STABLE from now, so
 *    Tripwire's wormholeCritical doesn't mark it EOL;
 *  - signatures and the rest: under WANDERER_KEEP_ALIVE -> WANDERER_KEEP_PUSH from now.
 * $present: mapping keys ("kind:key") in this snapshot. Returns how many signature rows it moved. Tripwire-native rows
 * are never touched.
 */
function wanderer_keep_alive(PDO $db, $maskID, array $mapping, array $present) {
    $groups = ['short' => [], 'stable' => [], 'critical' => []];
    $holes = [];
    foreach ($mapping as $mk => $row) {
        if (!isset($present[$mk]) || $row['dismissed'] || !in_array($row['kind'], ['hole', 'whsig', 'sig'], true)) continue;
        if ($row['kind'] === 'sig') { if ((int) ($row['ids'][0] ?? 0) > 0) $groups['short'][] = (int) $row['ids'][0]; continue; }
        if ((int) ($row['ids'][0] ?? 0) > 0) $holes[(int) $row['ids'][0]] = [array_slice($row['ids'], 1), ($row['state']['life'] ?? null) !== 'critical'];
    }
    if ($holes) {
        $stmt = $db->prepare('SELECT id, life FROM wormholes WHERE maskID = ? AND id IN (' . implode(',', array_keys($holes)) . ')');
        $stmt->execute([(string) $maskID]);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $w) {
            [$sides, $wandererStable] = $holes[(int) $w['id']];
            $group = $w['life'] === 'critical' ? 'critical' : ($wandererStable ? 'stable' : 'short');
            foreach ($sides as $id) if ((int) $id > 0) $groups[$group][] = (int) $id;
        }
    }
    $now = time();
    $moved = 0;
    foreach ($groups as $group => $ids) {
        if (!$ids) continue;
        $in = implode(',', array_unique($ids));
        if ($group === 'critical') {
            // wanderer_critical_floor, per row: deadline = now - 10% of its lifeLength (as wormholeClean computes it)
            $stmt = $db->prepare('UPDATE signatures SET lifeLeft = GREATEST(LEAST(CAST(? AS DATETIME) - INTERVAL 0.1 * lifeLength SECOND + INTERVAL ' . WANDERER_KEEP_PUSH . ' SECOND,
                    CAST(? AS DATETIME) - INTERVAL 1 SECOND), CAST(? AS DATETIME) - INTERVAL 0.1 * lifeLength SECOND + INTERVAL ' . WANDERER_KEEP_CRITICAL_MIN . ' SECOND), modifiedTime = NOW()
                WHERE maskID = ? AND lifeLength <> 0 AND lifeLeft < CAST(? AS DATETIME) - INTERVAL 0.1 * lifeLength SECOND + INTERVAL ' . WANDERER_KEEP_ALIVE . ' SECOND AND id IN (' . $in . ')');
            $t = date('Y-m-d H:i:s', $now);
            $stmt->execute([$t, $t, $t, (string) $maskID, $t]);
        } else {
            [$keep, $push] = wanderer_keep_pair($group === 'stable');
            $stmt = $db->prepare('UPDATE signatures SET lifeLeft = ?, modifiedTime = NOW() WHERE maskID = ? AND lifeLength <> 0 AND lifeLeft < ? AND id IN (' . $in . ')');
            $stmt->execute([date('Y-m-d H:i:s', $now + $push), (string) $maskID, date('Y-m-d H:i:s', $now + $keep)]);
        }
        $moved += $stmt->rowCount();
    }
    return $moved;
}

/**
 * Remembers, per synced hole / signature in this snapshot, when Tripwire's own clean-up would remove it (lifeLeft, plus
 * 10% of its life for a hole): gone from Tripwire after that is "expired there", before that "deleted by a user"
 * (wanderer_plan). Writes only what changed.
 */
function wanderer_record_expiry(PDO $db, $maskID, $linkID, array $mapping, array $present) {
    $bySig = [];
    foreach ($mapping as $mk => $row) {
        if (!isset($present[$mk]) || $row['dismissed'] || !in_array($row['kind'], ['hole', 'whsig', 'sig'], true)) continue;
        $id = (int) ($row['kind'] === 'sig' ? ($row['ids'][0] ?? 0) : ($row['ids'][1] ?? 0));
        if ($id > 0) $bySig[$id] = $row;
    }
    if (!$bySig) return;
    $stmt = $db->prepare('SELECT id, type, lifeLeft, lifeLength FROM signatures WHERE maskID = ? AND id IN (' . implode(',', array_keys($bySig)) . ')');
    $stmt->execute([(string) $maskID]);
    $set = $db->prepare('UPDATE fork_wanderer_objects SET expiresAt = ? WHERE linkID = ? AND kind = ? AND wandererKey = ?');
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $s) {
        $row = $bySig[(int) $s['id']];
        $exp = (int) $s['lifeLength'] === 0 || !$s['lifeLeft'] ? null
            : strtotime($s['lifeLeft']) + ($s['type'] === 'wormhole' ? (int) round(0.1 * (int) $s['lifeLength']) : 0);
        if ($exp !== $row['expiresAt']) $set->execute([$exp, (int) $linkID, $row['kind'], (string) $row['key']]);
    }
}

/** Gone from Wanderer */
function wanderer_delete_object(PDO $db, $maskID, array $row) {
    $ids = $row['ids'];
    if ($row['kind'] === 'hole' || $row['kind'] === 'whsig') return wanderer_remove_hole($db, $ids[0]);
    if ($row['kind'] === 'sig') {
        $sig = wanderer_sig_fetch($db, $ids[0]);
        if ($sig) removeSignature($sig, $db);
        return true;
    }
    if ($row['kind'] === 'note') {
        $db->prepare('DELETE FROM comments WHERE id = ? AND maskID = ? AND modifiedByID = 0 AND modifiedByName = ?')->execute([(int) $ids[0], (string) $maskID, WANDERER_ACTOR]);
        return true;
    }
    if ($row['kind'] === 'structure') {
        $db->prepare("UPDATE fork_structures SET state = 'removed', goneAt = UTC_TIMESTAMP(), goneBy = ?, updatedAt = UTC_TIMESTAMP(), updatedBy = ?
            WHERE id = ? AND maskID = ? AND goneAt IS NULL")->execute([WANDERER_ACTOR, WANDERER_ACTOR, (int) $ids[0], (string) $maskID]);
        return true;
    }
    return false;
}

/** Writes a structure row (new when $id is null). $fillOnly: adoption (only what the row lacks). $fields: changed fields. */
function wanderer_structure_write(PDO $db, $maskID, $id, array $obj, $fillOnly, ?array $fields = null) {
    require_once(__DIR__ . '/../structures/structures.inc.php');
    structures_schema($db);
    $st = $obj['state'];
    $info = $st['typeID'] !== null || $st['typeName'] !== '' ? structures_type_info($st['typeID'], $st['typeName']) : null;
    $kind = $info ? $info[2] : 'upwell';
    $typeName = $info ? $info[1] : ($st['typeName'] !== '' ? $st['typeName'] : 'Structure');
    $note = $st['note'] !== '' ? 'From Wanderer: ' . $st['note'] : 'From Wanderer';
    $owner = $st['ownerID'] !== null ? ['ownerID' => $st['ownerID'], 'ownerType' => 'corporation', 'ownerName' => $st['ownerName'] ?: null,
        'ownerTicker' => $st['ownerTicker'] ?: null, 'ownerText' => null]
        : ['ownerID' => null, 'ownerType' => null, 'ownerName' => null, 'ownerTicker' => null, 'ownerText' => $st['ownerName'] !== '' ? $st['ownerName'] : null];
    $timerAt = $st['timerAt'] !== null ? gmdate('Y-m-d H:i:s', $st['timerAt']) : null;
    if ($id === null) {
        $db->prepare('INSERT INTO fork_structures (maskID, systemID, typeID, typeName, kind, name, ownerID, ownerType, ownerName, ownerTicker, ownerText,
                state, timerKind, timerAt, timerSetBy, timerSetAt, note, firstSeenAt, firstSeenBy, lastSeenAt, lastSeenBy, updatedAt, updatedBy)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, UTC_TIMESTAMP(), ?, UTC_TIMESTAMP(), ?, UTC_TIMESTAMP(), ?)')
            ->execute([(string) $maskID, $obj['systemID'], $info ? $info[0] : $st['typeID'], mb_substr($typeName, 0, 100), $kind, $st['name'],
                $owner['ownerID'], $owner['ownerType'], $owner['ownerName'], $owner['ownerTicker'], $owner['ownerText'],
                $st['state'], $st['timerKind'], $timerAt, $timerAt ? WANDERER_ACTOR : null, $timerAt ? gmdate('Y-m-d H:i:s') : null,
                $note, WANDERER_ACTOR, WANDERER_ACTOR, WANDERER_ACTOR]);
        return [(int) $db->lastInsertId()];
    }
    $stmt = $db->prepare('SELECT * FROM fork_structures WHERE id = ? AND maskID = ?');
    $stmt->execute([$id, (string) $maskID]);
    $cur = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$cur) return null;
    $set = [];
    $f = $fields === null ? array_flip(array_keys($st)) : array_flip($fields);
    $blankOwner = $cur['ownerID'] === null && ($cur['ownerText'] === null || $cur['ownerText'] === '');
    if ((isset($f['ownerID']) || isset($f['ownerName']) || isset($f['ownerTicker'])) && (!$fillOnly || $blankOwner)) $set += $owner;
    if (isset($f['state']) && (!$fillOnly || $cur['state'] === 'unknown')) $set['state'] = $st['state'];
    if ((isset($f['timerAt']) || isset($f['timerKind'])) && (!$fillOnly || $cur['timerAt'] === null)) {
        $set['timerKind'] = $st['timerKind'];
        $set['timerAt'] = $timerAt;
        $set['timerSetBy'] = $timerAt ? WANDERER_ACTOR : null;
        $set['timerSetAt'] = $timerAt ? gmdate('Y-m-d H:i:s') : null;
    }
    if (isset($f['name']) && (!$fillOnly || $cur['name'] === '')) $set['name'] = $st['name'];
    if (isset($f['note']) && (!$fillOnly || $cur['note'] === '')) $set['note'] = $note;
    $set['updatedAt'] = gmdate('Y-m-d H:i:s');
    $set['updatedBy'] = WANDERER_ACTOR;
    $cols = implode(', ', array_map(function ($c) { return "`$c` = ?"; }, array_keys($set)));
    $db->prepare("UPDATE fork_structures SET $cols WHERE id = ? AND maskID = ?")->execute(array_merge(array_values($set), [$id, (string) $maskID]));
    return [$id];
}

/** First import: the holes it maps are "already seen" for Discord's new-hole and k-space notices (no flood of old holes) */
function wanderer_quiet_discord(PDO $db, $maskID, $wormholeID, array $systems) {
    try {
        $ins = $db->prepare('INSERT IGNORE INTO discord_sent (maskID, kind, ref, createdAt) VALUES (?, ?, ?, UTC_TIMESTAMP())');
        $ins->execute([(string) $maskID, 'chole', 'wh:' . (int) $wormholeID]);
        foreach ($systems as $s) $ins->execute([(string) $maskID, 'kspace', 'wh:' . (int) $wormholeID . ':' . (int) $s]);
    } catch (Throwable $e) { /* no Discord tables: nothing to quieten */ }
}

/** A hole the first import created (a connection, or a wormhole signature's hole to a class): no Discord notice */
function wanderer_quiet_new(PDO $db, $maskID, $kind, array $ids, array $obj) {
    if ($kind === 'hole') wanderer_quiet_discord($db, $maskID, $ids[0], [$obj['a'], $obj['b']]);
    elseif ($kind === 'whsig') wanderer_quiet_discord($db, $maskID, $ids[0], [$obj['systemID']]);
}

/** Disconnect with "remove what the sync created": deletes the objects the link created (adopted ones stay, and so does
 *  what another linked map still has: wanderer_kept_by_other); the caller then forgets the mapping */
function wanderer_remove_created(PDO $db, $maskID, $linkID) {
    $mapping = wanderer_mapping($db, $linkID);
    $removed = 0;
    wanderer_as_sync($db, $maskID, function () use ($db, $maskID, $linkID, $mapping, &$removed) {
        $index = wanderer_kept_index($db, $maskID, $linkID);
        foreach ($mapping as $row) {
            if ($row['origin'] !== 'created' || $row['dismissed'] || wanderer_kept_by_other($db, $maskID, $linkID, $row, $index)) continue;
            try { if (wanderer_delete_object($db, $maskID, $row)) $removed++; }
            catch (Throwable $e) { wanderer_log('mask ' . $maskID . ': remove ' . $row['kind'] . ' failed: ' . $e->getMessage()); }
        }
    });
    return $removed;
}
