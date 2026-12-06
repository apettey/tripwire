# Wanderer sync: Tripwire -> Wanderer

**Date:** 2026-12-06

## Description

A mask's Wanderer link can now run the other way: Mask Admin > Wanderer > Direction "Tripwire -> Wanderer" sends the
mask's holes and signatures to the Wanderer map within seconds of a change, with the systems they need. Corps that scan
in Tripwire but fly with Wanderer (or share a map with another group) no longer copy the chain across by hand.

## Before / After

| Before | After |
| --- | --- |
| ![before](before.png) | ![after](after.png) |

Before: one direction only (import from Wanderer). After: a Direction choice; a push link shows what it sent, what
Tripwire has and what the Wanderer map has. Taken on the dev stack against the fake Wanderer.

## Settings

No per-user toggle, because this is a mask-wide link a mask admin sets up (and pauses or disconnects) in Mask Admin >
Wanderer; nothing changes for anyone until an admin picks the new direction. The default stays "Wanderer -> Tripwire",
and links saved before this change keep importing.

## Tip

No new tip: the existing Mask Admin > Wanderer tip leads to the same page, where the Direction choice sits under the
token.

## Change

- `fork_wanderer_maps.direction` (`pull` | `push`, default `pull`) and a new table `fork_wanderer_pushed` (what the push
  wrote or adopted: kind + key -> Wanderer id, last state, missing / dismissed). Both are added on first use.
- `wanderer/push_model.php` (pure): Tripwire's signatures and holes -> the systems, connections and signatures Wanderer
  should have; a plan against what the last push stored and what the map has now (create, adopt, update changed fields
  only, remove what the push wrote once Tripwire drops it, leave alone what a Wanderer user deleted).
- `wanderer/push.php`: one push run (shares the import's per-mask lock), a fingerprint of the mask's chain the worker
  reads every 2 s (a change is pushed 3 s later, at most every 10 s), at most 120 writes a run.
- `wanderer/http.php`: `wanderer_request()` for POST / PUT / DELETE with a JSON body (same SSRF guard and pinning).
- `wanderer_sync.worker.php`: push links run on change, on "Sync now" and at the interval; import links as before.
- `public/wanderer.php`: saves the direction (changing it starts the link afresh), refuses "Remove what the sync
  created" for a push link (it leaves what it wrote on the Wanderer map).
- `app/js/fork/wanderer-sync.js` / `.css`: the Direction select, the push form and status rows; usage action
  `connected_push`.
- Dev: the fake Wanderer takes writes (`docker/dev/wanderer-writes.inc.php`); tests
  `wanderer/tests/wanderer_push_model_test.php`, `wanderer/tests/wanderer_push_sync_test.php`, mocha.
- Checked on the dev stack: linking the fake map pushed 1 hole, 3 signatures and the systems (one signature and one
  system adopted); renaming a signature and setting the hole EOL in Tripwire reached the map within about 10 s.

Follow-up for the Wanderer fork, not part of this change: Wanderer's `PUT` / `DELETE /api/maps/<map>/signatures/<id>`
look the signature up by id without checking it belongs to that map.
