<?php
//***********************************************************
//	File: 		wanderer.php
//	Author: 	Tripwire fork
//
//	Purpose:	Mask Admin > Wanderer (see docker/README.md#wanderer-map-sync): link the session's mask to Wanderer
//				maps (up to WANDERER_MAX_LINKS, each a link with its own linkID), which wanderer_sync.worker.php then
//				keeps in step: Wanderer -> Tripwire (direction 'pull', import), Tripwire -> Wanderer (direction 'push',
//				export) or both ways ('both': push, then import). Mask admins only (maskadmin_is_admin); the mask is
//				always the session's mask, and a linkID only ever names one of its links. The Map API token is
//				write-only: it is stored encrypted and never sent back (only "ends ...abcd").
//
//				GET  ?mode=get                 -> {links: [... each with its history (wanderer/history.php)], maxLinks,
//				                                  csrf, intervals, defaults, serverEnabled, discord (the mask's Discord for
//				                                  the alerts: {ok, why, webhooks: [{id, name}] (corporation Tripwire
//				                                  admins only), canChange, runs, minutes})}
//				POST JSON {mode, ...}          -> save {linkID? (none: a new link), baseUrl, mapSlug, token?, direction,
//				                                  intervalMin, enabled, live, alertDiscord?, alertWebhookID? (0: the
//				                                  mask's first webhook that works; both only from the corporation's
//				                                  Tripwire admins, as Mask Admin > Discord), scopeSystemID? (0 or none:
//				                                  the whole chain; a solar system id: that system only, wanderer/scope.php;
//				                                  none on a change keeps it)}, test {linkID?, baseUrl, mapSlug, token?, scopeSystemID?}
//				                                  (read-only; save and disconnect call Wanderer only to unlock the system a
//				                                  link for one system locked, after the mask's lock), sync-now {linkID},
//				                                  remove-held {linkID, count} (approve held removals), disconnect
//				                                  {linkID, remove: bool; not for a push link: a push link's data on the
//				                                  Wanderer map stays}
//				POSTs need the X-CSRF-Token header (token from mode=get, per session), X-Requested-With:
//				XMLHttpRequest, Content-Type: application/json and, if the browser sends Origin, this host.
//***********************************************************

if (!session_id()) session_start();

if (!isset($_SESSION['userID']) || !isset($_SESSION['mask']) || !isset($_SESSION['characterID'])) {
	http_response_code(403);
	exit();
}

require_once('../config.php');
if (is_file(__DIR__ . '/../settings.php')) require_once('../settings.php');
require_once('../db.inc.php');
require_once('../lib.inc.php');
require_once('../maskadmin/maskadmin.inc.php');
require_once('../wanderer/sync.php');
require_once('../wanderer/push.php');   // (wanderer_push_locked_systems, wanderer_push_unlock_systems)

header('Content-Type: application/json');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

function wanderer_fail($code, $message) {
	http_response_code($code);
	echo json_encode(array('error' => $message));
	exit();
}

if (!isset($mysql) || !($mysql instanceof PDO)) wanderer_fail(500, 'Database error');
$mysql->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

$mask = (string) $_SESSION['mask'];
$characterID = (int) $_SESSION['characterID'];
$characterName = isset($_SESSION['characterName']) ? (string) $_SESSION['characterName'] : '';
$allianceID = isset($_SESSION['allianceID']) ? $_SESSION['allianceID'] : null;
if (empty($_SESSION['wandererCsrf'])) $_SESSION['wandererCsrf'] = bin2hex(random_bytes(32));
$csrf = $_SESSION['wandererCsrf'];
session_write_close();

$actor = array('id' => $characterID, 'name' => $characterName);
$method = $_SERVER['REQUEST_METHOD'];

/** The mask's sync lock (the one wanderer_sync_mask holds while it runs): true when this request got it */
function wanderer_lock(PDO $db, $mask, $wait) {
	$lock = $db->prepare('SELECT GET_LOCK(CONCAT(LEFT(DATABASE(), 40), ".", ?), ?)');
	$lock->execute(array('wanderer.' . $mask, (int) $wait));
	return (int) $lock->fetchColumn() === 1;
}

function wanderer_unlock(PDO $db, $mask) {
	$db->prepare('SELECT RELEASE_LOCK(CONCAT(LEFT(DATABASE(), 40), ".", ?))')->execute(array('wanderer.' . $mask));
}

/**
 * The mask's Discord for the alerts as this admin may see it: only the corporation's Tripwire admins (who may change Mask
 * Admin > Discord) see the webhooks and may change a link's alerts (canChange); a granted admin sees whether they are on.
 */
function wanderer_discord_answer(PDO $db, $mask) {
	$setup = wanderer_discord_setup($db, $mask);
	$canChange = maskadmin_corp_admin($mask);
	if (!$canChange) $setup['webhooks'] = array();
	return $setup + array('canChange' => $canChange, 'runs' => WANDERER_ALERT_RUNS, 'minutes' => WANDERER_ALERT_SECONDS / 60);
}

function wanderer_answer(PDO $db, $mask, $csrf, $extra = array()) {
	$corpAdmin = maskadmin_corp_admin($mask);
	echo json_encode($extra + array(
		'links' => array_map(function ($row) use ($db, $corpAdmin) {
			$state = wanderer_public_state($row) + array('history' => wanderer_history_list($db, $row['linkID']));
			if (!$corpAdmin) $state['alertWebhookID'] = 0;   // (which webhook: for the corporation's Tripwire admins only)
			return $state;
		}, wanderer_mask_links($db, $mask)),
		'discord' => wanderer_discord_answer($db, $mask),
		'maxLinks' => WANDERER_MAX_LINKS,
		'csrf' => $csrf,
		'intervals' => wanderer_intervals(),
		'defaults' => array('baseUrl' => WANDERER_DEFAULT_URL, 'intervalMin' => max(2, wanderer_min_interval())),
		'serverEnabled' => wanderer_enabled(),
		'now' => gmdate('Y-m-d\TH:i:s\Z'),
	));
}

try {
	wanderer_ensure_schema($mysql);
	if (!maskadmin_run($mysql, function () use ($mysql, $mask, $characterID, $allianceID) { return maskadmin_is_admin($mysql, $mask, $characterID, $allianceID); })) {
		wanderer_fail(403, 'Only mask admins can link a Wanderer map');
	}

	if ($method === 'GET') {
		$mode = isset($_GET['mode']) ? $_GET['mode'] : 'get';
		if ($mode !== 'get') wanderer_fail(400, 'Unknown mode');
		wanderer_answer($mysql, $mask, $csrf);
		exit();
	}
	if ($method !== 'POST') {
		header('Allow: GET, POST');
		wanderer_fail(405, 'Method not allowed');
	}

	// CSRF: per-session token in a custom header, plus same-origin check when the browser says where the request comes from
	$token = isset($_SERVER['HTTP_X_CSRF_TOKEN']) ? (string) $_SERVER['HTTP_X_CSRF_TOKEN'] : '';
	if ($token === '' || !hash_equals($csrf, $token)) wanderer_fail(403, 'Invalid CSRF token: reload the page');
	if (strtolower(isset($_SERVER['HTTP_X_REQUESTED_WITH']) ? $_SERVER['HTTP_X_REQUESTED_WITH'] : '') !== 'xmlhttprequest') wanderer_fail(400, 'Missing X-Requested-With header');
	if (stripos(isset($_SERVER['CONTENT_TYPE']) ? $_SERVER['CONTENT_TYPE'] : '', 'application/json') !== 0) wanderer_fail(415, 'JSON only');
	if (!empty($_SERVER['HTTP_ORIGIN'])) {
		$originHost = strtolower((string) parse_url($_SERVER['HTTP_ORIGIN'], PHP_URL_HOST) . (parse_url($_SERVER['HTTP_ORIGIN'], PHP_URL_PORT) ? ':' . parse_url($_SERVER['HTTP_ORIGIN'], PHP_URL_PORT) : ''));
		if ($originHost !== strtolower(isset($_SERVER['HTTP_HOST']) ? $_SERVER['HTTP_HOST'] : '')) wanderer_fail(403, 'Cross-origin request refused');
	}
	$input = json_decode((string) file_get_contents('php://input', false, null, 0, 16384), true);
	if (!is_array($input)) wanderer_fail(400, 'Invalid JSON');
	$mode = isset($input['mode']) && is_string($input['mode']) ? $input['mode'] : '';
	// the link a request is about (none: a new one, for save and test); only ever one of the session's mask
	$linkID = isset($input['linkID']) ? (int) $input['linkID'] : 0;
	$row = $linkID > 0 ? wanderer_link_row($mysql, $linkID, $mask) : null;
	if ($linkID > 0 && !$row) wanderer_fail(404, 'That Wanderer link is gone: reload the page');
	if ($linkID <= 0 && $mode !== 'save' && $mode !== 'test') wanderer_fail(400, 'Which link?');

	if ($mode === 'save' || $mode === 'test') {
		$check = wanderer_check_url(isset($input['baseUrl']) && is_string($input['baseUrl']) ? $input['baseUrl'] : '');
		if (!$check['ok']) wanderer_fail(400, $check['error']);
		$slug = wanderer_clean_slug(isset($input['mapSlug']) && is_string($input['mapSlug']) ? $input['mapSlug'] : '');
		if ($slug === null) wanderer_fail(400, 'Enter the map\'s slug (the last part of its address in Wanderer) or its id');
		$newToken = isset($input['token']) && is_string($input['token']) ? trim($input['token']) : '';
		if ($newToken !== '' && !preg_match('/^[\x21-\x7e]{8,200}$/', $newToken)) wanderer_fail(400, 'That doesn\'t look like a Map API token');
		$sameMap = $row && $row['baseUrl'] === $check['base'] && $row['mapSlug'] === $slug;
		// one link per map: another of the mask's links has it already (checked again under the lock when saving)
		$linkedAlready = function () use ($mysql, $mask, $row, $check, $slug) {
			foreach (wanderer_mask_links($mysql, $mask) as $other) {
				if ((!$row || (int) $other['linkID'] !== (int) $row['linkID']) && $other['baseUrl'] === $check['base'] && $other['mapSlug'] === $slug) {
					return 'This map is linked already (' . ($other['mapName'] !== '' ? $other['mapName'] : $slug) . '): change that link instead';
				}
			}
			return null;
		};
		if (($dup = $linkedAlready()) !== null) wanderer_fail(409, $dup);
		$direction = isset($input['direction']) && is_string($input['direction']) ? $input['direction'] : wanderer_direction($row);
		if (!in_array($direction, WANDERER_DIRECTIONS, true)) wanderer_fail(400, 'Pick a direction');
		// what the link syncs: the whole chain (0) or one solar system (wanderer/scope.php)
		$scope = wanderer_scope($row);
		if (array_key_exists('scopeSystemID', $input)) {
			$given = $input['scopeSystemID'];
			if (!is_int($given) && !(is_string($given) && ctype_digit($given))) wanderer_fail(400, 'Pick the system to sync, or the whole chain');
			$scope = (int) $given;
		}
		// (the form shows the link as it was: another admin changed its system since, and this save would undo that)
		if ($mode === 'save' && $row && array_key_exists('scopeWas', $input) && (!is_int($input['scopeWas']) || $input['scopeWas'] !== wanderer_scope($row))) wanderer_fail(409, 'Someone changed this link meanwhile: reload the page');
		if ($scope !== 0 && !wanderer_scope_known($scope)) wanderer_fail(400, 'Pick a k-space, wormhole or Pochven system to sync, or the whole chain');
		if ($newToken === '') {
			// keep the saved token, but only for the map it was saved for (a token is never sent to another server)
			if (!$row || !$sameMap) wanderer_fail(400, 'Paste the map\'s API token (Wanderer: map settings > Public API)');
			$newToken = wanderer_unseal($row['token']);
			if ($newToken === null || $newToken === '') wanderer_fail(400, 'The saved token can\'t be read any more: paste it again');
		}

		if ($mode === 'test') {
			// Wanderer refusing (no subscription, bad token, map not found...) is a normal answer, not a Tripwire error:
			// 200 with test.ok false and the reason. A 5xx here looked like Tripwire itself was down (a 502 in the
			// browser console and to the proxy in front of Tripwire).
			$result = wanderer_test($check['base'], $slug, $newToken, $scope);
			echo json_encode(array('test' => $result));
			exit();
		}

		$interval = isset($input['intervalMin']) ? (int) $input['intervalMin'] : 2;
		if (!in_array($interval, wanderer_intervals(), true)) wanderer_fail(400, 'Pick one of the sync intervals');
		$enabled = !empty($input['enabled']) ? 1 : 0;
		$live = !isset($input['live']) || !empty($input['live']) ? 1 : 0;
		// Discord alerts: as sent (the form has the tick only when the mask has Discord), else as they were (new: on). Only
		// the corporation's Tripwire admins may change them (they post into the corporation's channels, as Mask Admin >
		// Discord): another admin's save keeps them, and a link they add (or point at another map or direction) has them off
		// until a corporation admin ticks them.
		$corpAdmin = maskadmin_corp_admin($mask);
		if (!$corpAdmin) unset($input['alertDiscord'], $input['alertWebhookID']);
		$alert = array_key_exists('alertDiscord', $input) ? (!empty($input['alertDiscord']) ? 1 : 0) : ($row ? (int) $row['alertDiscord'] : ($corpAdmin ? 1 : 0));
		$alertHook = array_key_exists('alertWebhookID', $input) ? (int) $input['alertWebhookID'] : ($row ? (int) $row['alertWebhookID'] : 0);
		if ($alertHook < 0) $alertHook = 0;
		// (checked only when sent: a link whose webhook went away, or a mask that lost Discord, still saves; the alert then
		// goes to the mask's first working webhook, or nowhere)
		if (array_key_exists('alertWebhookID', $input) && $alertHook > 0 && !in_array($alertHook, array_column(wanderer_discord_setup($mysql, $mask)['webhooks'], 'id'), true)) wanderer_fail(400, 'Pick one of this mask\'s Discord webhooks');
		$sealed = wanderer_seal($newToken);
		$hint = wanderer_token_hint($newToken);
		// A new link, another map or the other direction: no run may be writing mappings meanwhile (it would leave rows of
		// the old link behind, later taken for the sync's own). What the old link imported or pushed stays (ordinary data
		// now, in Tripwire or on the Wanderer map) but is no longer the sync's.
		// (on an error the lock goes with the request's database connection)
		// Between a one-way direction and both ways on the same map, what the half that stays knows is kept (what an import
		// link brought in stays the sync's, marked W and kept alive; what a push link sent stays Tripwire's own)
		$fresh = !$sameMap || wanderer_direction($row) !== $direction;
		$keep = $sameMap && $fresh && ($direction === 'both' || wanderer_direction($row) === 'both');
		// (another map or direction from an admin who may not change the alerts: off, as for a link they add)
		if (!$corpAdmin && $fresh) $alert = 0;
		// (a save of the same map by such an admin leaves the alerts as they are now, also if a corporation admin changed
		// them since this request read the link)
		$keepAlert = !$corpAdmin && !$fresh ? 1 : 0;
		$keepImport = $keep && $direction !== 'push' && wanderer_direction($row) !== 'push';
		$keepPush = $keep && $direction !== 'pull' && wanderer_direction($row) !== 'pull';
		// (the mask's lock, for a new link or another map / direction: no run of its links is writing meanwhile, and the cap
		// and "one link per map" hold with two admins saving at once. Never wanderer_fail() while it is held: exit() skips
		// finally, and the lock would stay with the persistent database connection)
		// (a link for one system, wanderer/scope.php: the systems the push locked that the link no longer syncs, unlocked once
		// the save is done: all of them when its push records go, else all but the scope it keeps; on the map they were on)
		$unlock = $row && wanderer_direction($row) !== 'pull' ? wanderer_push_locked_systems($mysql, $linkID, $fresh && !$keepPush ? 0 : $scope) : array();
		// (also a change of a push link's one system: a run going on may lock the old one meanwhile, see $unlock)
		$locked = !$row || $fresh || ($scope !== wanderer_scope($row) && wanderer_direction($row) !== 'pull');
		if ($locked && !wanderer_lock($mysql, $mask, 10)) wanderer_fail(409, 'A sync is running: try again in a few seconds');
		$refused = null;
		try {
			// (read again under the lock: a run that was going on may have locked a system meanwhile)
			if ($row && $locked && wanderer_direction($row) !== 'pull') $unlock = wanderer_push_locked_systems($mysql, $linkID, $fresh && !$keepPush ? 0 : $scope);
			// the link as it is now (another admin may have changed or disconnected it since it was read)
			$current = $row ? wanderer_link_row($mysql, $linkID, $mask) : null;
			if ($row && !$current) $refused = array(404, 'That Wanderer link is gone: reload the page');
			elseif ($row && ($current['baseUrl'] !== $row['baseUrl'] || $current['mapSlug'] !== $row['mapSlug'] || wanderer_direction($current) !== wanderer_direction($row) || wanderer_scope($current) !== wanderer_scope($row))) $refused = array(409, 'Someone changed this link meanwhile: reload the page');
			elseif ($locked && ($dup = $linkedAlready()) !== null) $refused = array(409, $dup);
			elseif (!$row && count(wanderer_mask_links($mysql, $mask)) >= WANDERER_MAX_LINKS) $refused = array(409, 'This mask has ' . WANDERER_MAX_LINKS . ' Wanderer maps linked, the most it may: disconnect one first');
			elseif (!$row) {
				$mysql->prepare('INSERT INTO fork_wanderer_maps (maskID, baseUrl, mapSlug, direction, scopeSystemID, token, tokenHint, intervalMin, enabled, live, alertDiscord, alertWebhookID, createdBy, updatedBy, updatedAt, nextRunAt, requestedAt)
						VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, UTC_TIMESTAMP(), NULL, IF(? = 1, UTC_TIMESTAMP(), NULL))')
					->execute(array($mask, $check['base'], $slug, $direction, $scope, $sealed, $hint, $interval, $enabled, $live, $alert, $alertHook, mb_substr($characterName, 0, 100), mb_substr($characterName, 0, 100), $enabled));
				$linkID = (int) $mysql->lastInsertId();
			} else {
				if ($fresh) {
					if (!$keepImport) $mysql->prepare('DELETE FROM fork_wanderer_objects WHERE linkID = ?')->execute(array($linkID));
					if (!$keepPush) $mysql->prepare('DELETE FROM fork_wanderer_pushed WHERE linkID = ?')->execute(array($linkID));
					wanderer_history_forget($mysql, $linkID);   // (about another map or direction)
				}
				// (failed runs in a row start over; an outage already told in Discord stays told until a run works, or the
				// link is pointed at another map or direction)
				$mysql->prepare('UPDATE fork_wanderer_maps SET baseUrl = ?, mapSlug = ?, direction = ?, scopeSystemID = ?, token = ?, tokenHint = ?, intervalMin = ?, enabled = ?, live = ?, alertDiscord = IF(? = 1, alertDiscord, ?), alertWebhookID = IF(? = 1, alertWebhookID, ?), updatedBy = ?, updatedAt = UTC_TIMESTAMP(),
						failures = 0, lastError = \'\', nextRunAt = NULL, requestedAt = IF(? = 1, UTC_TIMESTAMP(), NULL)' . ($fresh ? ', mapName = \'\', firstImportAt = NULL, lastEventID = \'\', lastCounts = NULL, mode = \'polling\', sseStatus = \'\', removeHeld = NULL, plannedAt = NULL, homeSystemID = 0, unconnected = 0, alertedAt = NULL' : '') . ' WHERE linkID = ? AND baseUrl = ? AND mapSlug = ? AND direction = ? AND scopeSystemID = ?')
					->execute(array($check['base'], $slug, $direction, $scope, $sealed, $hint, $interval, $enabled, $live, $keepAlert, $alert, $keepAlert, $alertHook, mb_substr($characterName, 0, 100), $enabled, $linkID,
						$row['baseUrl'], $row['mapSlug'], wanderer_direction($row), wanderer_scope($row)));   // (only the link as it was read: see below)
				// (a push link's one system changed, its push records kept: what it sent to the old one let go of, under the
				// lock taken for that, wanderer/scope.php)
				if (wanderer_scope($row) && wanderer_scope($row) !== $scope && wanderer_direction($row) !== 'pull' && (!$fresh || $keepPush)) wanderer_push_scope_left($mysql, $linkID, wanderer_scope($row));
			}
		} finally {
			if ($locked) wanderer_unlock($mysql, $mask);
		}
		if ($refused) wanderer_fail($refused[0], $refused[1]);
		// (without the lock: disconnected, or pointed at another map / direction / system by another admin, between the read
		// above and the update, which then wrote nothing)
		if ($row && !$locked) {
			$saved = wanderer_link_row($mysql, $linkID, $mask);
			if (!$saved) wanderer_fail(404, 'That Wanderer link is gone: reload the page');
			if ($saved['baseUrl'] !== $check['base'] || $saved['mapSlug'] !== $slug || wanderer_direction($saved) !== $direction || wanderer_scope($saved) !== $scope) wanderer_fail(409, 'Someone changed this link meanwhile: reload the page');
		}
		// (the old map, with the token being saved when it is the same map)
		$stuck = $unlock ? wanderer_push_unlock_systems($mysql, $linkID, $row['baseUrl'], $row['mapSlug'], $sameMap ? $newToken : wanderer_unseal($row['token']), $unlock) : array();
		maskadmin_audit($mysql, $mask, $actor, 'wanderer', 0, '', ($row ? ($sameMap ? 'changed the link to ' : 'linked another map: ') : 'linked ') . preg_replace('~^https://~', '', $check['base']) . '/' . $slug
			. ($direction === 'push' ? ' (Tripwire -> Wanderer)' : ($direction === 'both' ? ' (both ways)' : ' (Wanderer -> Tripwire)')) . ($enabled ? '' : ', paused')
			. ($scope ? ', only system ' . wanderer_scope_name($scope) : ($row && wanderer_scope($row) ? ', the whole chain again' : ''))
			. ($row && (int) $row['alertDiscord'] !== $alert ? ($alert ? ', Discord alerts on' : ', Discord alerts off') : (!$row && !$alert ? ', Discord alerts off' : ''))
			. ($stuck ? ', could not unlock ' . implode(', ', array_map('wanderer_scope_name', $stuck)) . ' on the Wanderer map' : ''));
		wanderer_answer($mysql, $mask, $csrf, array('saved' => true, 'linkID' => $linkID, 'unlockFailed' => array_map('wanderer_scope_name', $stuck)));
		exit();
	}

	if ($mode === 'sync-now') {
		if (!(int) $row['enabled']) wanderer_fail(409, 'The sync is paused: turn it on first');
		if (!wanderer_enabled()) wanderer_fail(409, 'The Wanderer sync is turned off on this server');
		wanderer_request_run($mysql, $linkID);
		wanderer_answer($mysql, $mask, $csrf, array('requested' => true));
		exit();
	}

	if ($mode === 'remove-held') {
		// Mask Admin's "Remove them now" on held removals (wanderer_plan): approves removing up to the number the admin saw;
		// the next run (within seconds) removes them, unless more went missing meanwhile (then it asks again)
		if (!(int) $row['enabled'] || !wanderer_enabled()) wanderer_fail(409, 'The sync is paused or off: turn it on first');
		$counts = json_decode((string) $row['lastCounts'], true);
		$held = is_array($counts) && isset($counts['held']) && is_array($counts['held']) ? $counts['held'] : null;
		if (wanderer_direction($row) === 'push' || !$held || $held['why'] === 'empty' || (int) $held['count'] < 1) wanderer_fail(409, 'Nothing is held for removal any more');
		$count = isset($input['count']) ? (int) $input['count'] : 0;
		if ($count !== (int) $held['count']) wanderer_fail(409, 'The number of held objects changed: check it again');
		$mysql->prepare('UPDATE fork_wanderer_maps SET removeHeld = ?, requestedAt = UTC_TIMESTAMP() WHERE linkID = ?')->execute(array($count, $linkID));
		maskadmin_audit($mysql, $mask, $actor, 'wanderer', 0, '', 'approved removing ' . $count . ' object(s) no longer on the Wanderer map ' . $row['mapSlug']);
		wanderer_answer($mysql, $mask, $csrf, array('requested' => true));
		exit();
	}

	if ($mode === 'disconnect') {
		$remove = !empty($input['remove']);
		if ($remove && wanderer_direction($row) === 'push') wanderer_fail(400, 'A Tripwire -> Wanderer link leaves what it wrote on the Wanderer map: remove it there');
		// the mask's lock first: a run in progress finishes before anything is removed, and none starts meanwhile (a run
		// re-reads the link under the lock, so it won't write for a link that is gone)
		if (!wanderer_lock($mysql, $mask, 15)) wanderer_fail(409, 'A sync is running: try again in a few seconds');
		$removed = 0;
		try {
			// (a link for one system: what the push locked, read under the lock and unlocked below, wanderer/scope.php)
			$unlock = wanderer_push_locked_systems($mysql, $linkID);
			$mysql->prepare('UPDATE fork_wanderer_maps SET enabled = 0 WHERE linkID = ?')->execute(array($linkID));
			if ($remove) $removed = wanderer_remove_created($mysql, $mask, $linkID);
			$mysql->prepare('DELETE FROM fork_wanderer_objects WHERE linkID = ?')->execute(array($linkID));
			$mysql->prepare('DELETE FROM fork_wanderer_pushed WHERE linkID = ?')->execute(array($linkID));
			wanderer_history_forget($mysql, $linkID);
			$mysql->prepare('DELETE FROM fork_wanderer_maps WHERE linkID = ?')->execute(array($linkID));
			// the browsers drop the "W" marks with the next signature update: make there be one
			$mysql->prepare('UPDATE signatures SET modifiedTime = NOW() WHERE maskID = ? ORDER BY modifiedTime DESC LIMIT 1')->execute(array($mask));
		} finally {
			wanderer_unlock($mysql, $mask);
		}
		$stuck = $unlock ? wanderer_push_unlock_systems($mysql, $linkID, $row['baseUrl'], $row['mapSlug'], wanderer_unseal($row['token']), $unlock) : array();
		maskadmin_audit($mysql, $mask, $actor, 'wanderer', 0, '', 'unlinked ' . $row['mapSlug'] . ($remove ? ', removed ' . $removed . ' synced object(s)' : ', kept the imported data')
			. ($stuck ? ', could not unlock ' . implode(', ', array_map('wanderer_scope_name', $stuck)) . ' on the Wanderer map' : ''));
		wanderer_answer($mysql, $mask, $csrf, array('disconnected' => true, 'removed' => $removed, 'unlockFailed' => array_map('wanderer_scope_name', $stuck)));
		exit();
	}

	wanderer_fail(400, 'Unknown mode');
} catch (PDOException $e) {
	error_log('wanderer.php: ' . $e->getMessage());
	wanderer_fail(500, 'Database error');
}
