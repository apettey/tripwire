<?php
// Fork-owned: the wormholes of each linked Wanderer map, kept for Favourites routes (#209; app/js/fork/route-sources.js).
//
// Every run of a link (import, push or both ways) reads the map's snapshot (wanderer_fetch_snapshot); right after a
// successful read the run keeps that map's wormhole connections here (wanderer_routes_save), one row per link: the
// browser never calls Wanderer and the map token never leaves the server. public/route_graph.php serves a mask's rows
// to the mask's users (wanderer_routes_graph). What a row holds per hole (wanderer_route_holes, pure):
//   a, b      the two systems
//   type      the hole type when a side was scanned ("H296"), else Wanderer's wormhole_type, else null
//   size      from ship_size_type: 'S' frigate, 'M' medium, 'VL' freighter, 'XL' capital; null when not set (2, large, is
//             Wanderer's default and so says nothing)
//   eol       time_status 1 (<1h) or 2 (<4h); life: false when time_status is 0 or 5 (Wanderer's default, and the 24h
//             its clean-up turns 0 into at once: nobody set it, wanderer/model.php)
//   mass      'stable' | 'destab' | 'critical'
//   sigA/sigB the signature IDs on each side ("ABC-123"), null when not known
//   updated   the connection's updated_at (unix), for "the freshest copy of a hole wins"
// Stale data (WANDERER_ROUTES_STALE): a map whose last successful read is older is served without holes ('stale'). A live
// link is no exception: its event stream doesn't re-read the map, the worker's reconcile does (WANDERER_LIVE_RECONCILE,
// every 15 minutes), and a stored mode 'live' can outlive a worker that stopped.

require_once(__DIR__ . '/wanderer.inc.php');

const WANDERER_ROUTES_DDL = "CREATE TABLE IF NOT EXISTS `fork_wanderer_routes` (
  `linkID` int unsigned NOT NULL,
  `mapKey` char(40) NOT NULL,
  `holes` mediumtext NOT NULL,
  `fetchedAt` datetime NOT NULL,
  PRIMARY KEY (`linkID`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci";
const WANDERER_ROUTES_STALE = 900;        // holes of a map read longer ago than this (s) are not used for routes...
const WANDERER_ROUTES_GRACE = 120;        // ...plus this, the length of a run (a map polled every 15 minutes is not stale while its run reads it)
const WANDERER_ROUTES_MAX = 3000;         // holes kept per map
const WANDERER_ROUTE_SIZES = [0 => 'S', 1 => 'M', 3 => 'VL', 4 => 'XL'];

/** Which map a row was read from (a link changed to another map must not serve the old one's holes) */
function wanderer_routes_map_key(array $row) {
    return sha1((string) $row['baseUrl'] . '|' . (string) $row['mapSlug']);
}

/** "ABC-123" from a signature ID as Tripwire stores it ("abc123"), or null */
function wanderer_routes_sig($sid) {
    return is_string($sid) && preg_match('/^([a-z]{3})([0-9]{3})$/', $sid, $m) ? strtoupper($m[1]) . '-' . $m[2] : null;
}

/** The wormhole connections of a snapshot (answers of /systems and /signatures), as kept for routes, without the
 *  connections in $gone ([Wanderer connection id => true]: the ones a push run just removed from the map). Pure. */
function wanderer_route_holes(array $systems, array $signatures, array $gone = []) {
    $model = wanderer_model($systems, $signatures, null);
    $data = wanderer_data($systems);
    $out = [];
    foreach (is_array($data['connections'] ?? null) ? $data['connections'] : [] as $c) {
        if (!is_array($c) || empty($c['id']) || (int) ($c['type'] ?? 0) !== WANDERER_CONN_WORMHOLE) continue;
        if (isset($gone[(string) $c['id']])) continue;
        $a = (int) ($c['solar_system_source'] ?? 0);
        $b = (int) ($c['solar_system_target'] ?? 0);
        if ($a < 30000000 || $b < 30000000 || $a >= 32000000 || $b >= 32000000 || $a === $b) continue;
        $h = $model['holes'][(string) $c['id']] ?? null;
        $ts = (int) ($c['time_status'] ?? 0);
        $type = $h ? $h['state']['type'] : null;
        $out[] = [
            'a' => $a, 'b' => $b,
            'type' => is_string($type) && wanderer_hole_code($type) ? $type : null,
            'size' => array_key_exists('ship_size_type', $c) && $c['ship_size_type'] !== null ? (WANDERER_ROUTE_SIZES[(int) $c['ship_size_type']] ?? null) : null,
            'eol' => $ts === 1 || $ts === 2, 'life' => $ts !== 0 && $ts !== 5,
            'mass' => wanderer_mass($c['mass_status'] ?? 0),
            'sigA' => $h ? wanderer_routes_sig($h['state']['sigA']) : null, 'sigB' => $h ? wanderer_routes_sig($h['state']['sigB']) : null,
            'updated' => wanderer_unix($c['updated_at'] ?? null) ?? wanderer_unix($c['inserted_at'] ?? null),
        ];
        if (count($out) >= WANDERER_ROUTES_MAX) break;
    }
    return $out;
}

/** After a successful read of a link's map ($snap: wanderer_fetch_snapshot's answer): keep its holes. $gone: see
 *  wanderer_route_holes (a push run saves after its writes: the holes it removed, e.g. one deleted in Tripwire, are not
 *  kept as if still open). Never throws (routes are extra: a problem here must not fail the sync). */
function wanderer_routes_save(PDO $db, array $row, array $snap, array $gone = []) {
    try {
        if (empty($snap['ok'])) return false;
        $holes = wanderer_route_holes($snap['systems'], $snap['signatures'], $gone);
        $db->exec(WANDERER_ROUTES_DDL);
        $db->prepare('INSERT INTO fork_wanderer_routes (linkID, mapKey, holes, fetchedAt) VALUES (?, ?, ?, UTC_TIMESTAMP())
                ON DUPLICATE KEY UPDATE mapKey = VALUES(mapKey), holes = VALUES(holes), fetchedAt = VALUES(fetchedAt)')
            ->execute([(int) $row['linkID'], wanderer_routes_map_key($row), json_encode($holes)]);
        return true;
    } catch (Throwable $e) {
        wanderer_log(wanderer_link_label($row) . ': could not keep the holes for routes: ' . $e->getMessage());
        return false;
    }
}

/** Rows of links that are gone (the worker's hourly sweep) */
function wanderer_routes_sweep(PDO $db) {
    try {
        return $db->exec('DELETE r FROM fork_wanderer_routes r LEFT JOIN fork_wanderer_maps m ON m.linkID = r.linkID WHERE m.linkID IS NULL');
    } catch (PDOException $e) {
        if ($e->getCode() === '42S02') return 0;   // (no table yet)
        throw $e;
    }
}

/** Whether a link's kept holes are too old for routes. $row: the link; $fetched: unix time of the read; $now: unix. The
 *  same for every mode: a live link is read again at least every WANDERER_LIVE_RECONCILE. */
function wanderer_routes_stale(array $row, $fetched, $now) {
    if (!$fetched) return true;
    return $now - (int) $fetched > WANDERER_ROUTES_STALE + WANDERER_ROUTES_GRACE;
}

/**
 * A mask's linked maps for routes, in Mask Admin's order: {maps: [{linkID, name, direction, fetchedAt (ISO), stale,
 * holes}], staleAfter}. Only enabled links; never the token, address or slug. A stale map comes without holes.
 */
function wanderer_routes_graph(PDO $db, $maskID, $now = null) {
    $now = $now ?? time();
    $maps = [];
    try {
        $stmt = $db->prepare('SELECT m.linkID, m.mapName, m.mapSlug, m.baseUrl, m.direction, m.mode, m.failures, r.mapKey, r.holes, r.fetchedAt
            FROM fork_wanderer_maps m LEFT JOIN fork_wanderer_routes r ON r.linkID = m.linkID WHERE m.maskID = ? AND m.enabled = 1 ORDER BY m.linkID');
        $stmt->execute([(string) $maskID]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
        if ($e->getCode() !== '42S02') throw $e;
        // (no routes table yet: the maps without holes)
        $stmt = $db->prepare('SELECT linkID, mapName, mapSlug, baseUrl, direction, mode, failures FROM fork_wanderer_maps WHERE maskID = ? AND enabled = 1 ORDER BY linkID');
        try { $stmt->execute([(string) $maskID]); $rows = $stmt->fetchAll(PDO::FETCH_ASSOC); } catch (PDOException $e2) { $rows = []; }
    }
    foreach ($rows as $r) {
        $own = isset($r['mapKey']) && $r['mapKey'] === wanderer_routes_map_key($r);
        $fetched = $own && $r['fetchedAt'] ? strtotime($r['fetchedAt'] . ' UTC') : null;
        $stale = wanderer_routes_stale($r, $fetched, $now);
        $holes = !$stale ? json_decode((string) $r['holes'], true) : null;
        $maps[] = [
            'linkID' => (int) $r['linkID'], 'name' => (string) ($r['mapName'] !== null && $r['mapName'] !== '' ? $r['mapName'] : 'Map ' . (int) $r['linkID']),   // (never the slug)
            'direction' => wanderer_direction($r), 'fetchedAt' => $fetched ? gmdate('Y-m-d\TH:i:s\Z', $fetched) : null,
            'stale' => $stale, 'holes' => is_array($holes) ? $holes : [],
        ];
    }
    // now: the server's clock, so the browser measures a map's age without its own clock (which may be off)
    return ['maps' => $maps, 'staleAfter' => WANDERER_ROUTES_STALE, 'now' => gmdate('Y-m-d\TH:i:s\Z', $now)];
}
