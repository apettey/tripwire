<?php
// Fork-owned: the Discord messages of a failing Wanderer link (see discord/discord.inc.php; queued by wanderer/history.php).
//
// 'wandererDown': a link's runs have failed (or had one half's problem) for a while (once per outage); 'wandererUp': it
// works again (once, only after a 'wandererDown'). They go to the webhook the link picked in Mask Admin > Wanderer (or
// the mask's first that works), not to one of the notification types. Fixed text: no template, no pings
// (allowed_mentions empty); the mask name, the map's name and the error are escaped. The error is already plain words
// without addresses or the token (wanderer_alert_clean).

const DISCORD_PRIORITY_WANDERER = 12;    // after chain alerts (13), before kills and k-space (10)

/** The webhook payload ($ctx: kind 'wandererDown' / 'wandererUp', mask, map, direction, runs, partial, since, error, after) */
function discord_wanderer_payload(array $ctx) {
    $where = 'the **' . discord_escape($ctx['map'] ?? '?') . '** map (' . discord_escape($ctx['direction'] ?? '') . ') of the **'
        . discord_escape($ctx['mask'] ?? '') . '** mask';
    if (($ctx['kind'] ?? '') === 'wandererUp') {
        $content = "\u{2705} Wanderer sync works again for $where, after " . discord_escape($ctx['after'] ?? '?') . ' of problems.';
    } else {
        $since = !empty($ctx['since']) ? ' since ' . discord_timestamp((int) $ctx['since'], 'R') : '';
        $runs = (int) ($ctx['runs'] ?? 0);
        $content = "\u{26A0}\u{FE0F} Wanderer sync "
            . (!empty($ctx['partial']) ? "has problems for $where: $runs runs in a row with a problem" : "is failing for $where: $runs failed runs in a row")
            . "$since.\n"
            . 'Last error: ' . discord_escape($ctx['error'] ?? '') . "\n"
            . 'A mask admin can check it in Tripwire > Mask Admin > Wanderer. One more message follows when it works again.';
    }
    return ['username' => 'Tripwire', 'content' => discord_truncate($content, DISCORD_CONTENT_MAX), 'allowed_mentions' => ['parse' => []]];
}
