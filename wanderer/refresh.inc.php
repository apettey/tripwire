<?php
// Fork-owned: the "from Wanderer" marks for the browser (public/refresh.php, app/js/fork/wanderer-marks.js).
//
// Sent only together with the signatures (when they changed), so the steady-state refresh costs nothing. Shape:
// output.wanderer = {map: "<map name>", synced: "<ISO time of the last successful sync>", s: {<signature row id>: 1 | 2 | 3}}
// (1 created by the sync, 2 an existing Tripwire signature the sync adopted, 3 created by the quiet first import), or
// absent when the mask has no Wanderer link. A wormhole is from Wanderer when either of its signatures is.

require_once(__DIR__ . '/wanderer.inc.php');

function wanderer_refresh_marks(PDO $db, $maskID, array &$output) {
    $marks = wanderer_marks($db, $maskID);
    if ($marks !== null) $output['wanderer'] = $marks;
}
