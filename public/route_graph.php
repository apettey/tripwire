<?php
//***********************************************************
//	File: 		route_graph.php
//	Author: 	Tripwire fork
//
//	Purpose:	The wormholes of the session mask's linked Wanderer maps, for Favourites routes (#209,
//				wanderer/routes.php, app/js/fork/route-sources.js). Read-only, for everyone on the mask: the mask is
//				always the session's mask (checked on every request by mask-guard.inc.php), no request value names one.
//				Served from what the sync worker kept at its last read of each map: this never calls Wanderer, and
//				never sends a map's token, address or slug.
//
//				GET -> {maps: [{linkID, name, direction, fetchedAt, stale, holes: [{a, b, type, size, eol, life, mass,
//				       sigA, sigB, updated}]}], staleAfter, now (the server's clock)}
//***********************************************************

if (!session_id()) session_start();

if (!isset($_SESSION['userID']) || !isset($_SESSION['mask']) || !isset($_SESSION['characterID'])) {	// (characterID: mask-guard checks the mask)
	http_response_code(403);
	exit();
}

require_once('../config.php');
require_once('../db.inc.php');
require_once('../wanderer/routes.php');

header('Content-Type: application/json');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

function route_graph_fail($code, $message) {
	http_response_code($code);
	echo json_encode(array('error' => $message));
	exit();
}

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
	header('Allow: GET');
	route_graph_fail(405, 'Method not allowed');
}
if (!isset($mysql) || !($mysql instanceof PDO)) route_graph_fail(500, 'Database error');
$mysql->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

$mask = (string) $_SESSION['mask'];
session_write_close();
if (function_exists('tripwire_mask_canonical') && tripwire_mask_canonical($mask) === null) route_graph_fail(403, 'No mask');

try {
	echo json_encode(wanderer_routes_graph($mysql, $mask));
} catch (Throwable $e) {
	error_log('route_graph: ' . $e->getMessage());
	route_graph_fail(500, 'Could not read the route graph');
}
