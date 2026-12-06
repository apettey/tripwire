# Wanderer sync: several maps per mask

**Date:** 2026-12-06

## Description

A mask can now link up to 5 Wanderer maps in Mask Admin > Wanderer ("Add a map..."), each in its own direction. Corps
that share a chain with allies on another Wanderer map (or keep a scouting map apart from the main one) get one chain
in Tripwire: what one map brings in goes out to the maps Tripwire sends to, and a hole stays while any linked map still
has it. Each W mark says which map it came from (W1, W2, tooltip with the map's name).

## Before / After

| Before | After |
| --- | --- |
| ![before](before.png) | ![after](after.png) |

Before: one map per mask. After: each linked map has its own status and buttons, numbered as its W marks
(W1: Otherworld Chain both ways, W2: Second Chain import), with "Add a map..." below.

![W1 / W2 marks in the signature list](after-marks.png)

The signature list with what each map brought in: W2 from Second Chain, W1 from Otherworld Chain (hover: "From
Wanderer: Second Chain (map 2 of 2), synced 17:35 EVE..."). Taken on the dev stack against the fake Wanderer.

## Settings

No new per-user toggle: the links are mask-wide and set up by a mask admin in Mask Admin > Wanderer; nothing changes
until an admin adds a second map. The W marks keep their toggle (Settings > Map Markers > Wanderer source marks).

## Tip

No new tip: the existing Mask Admin > Wanderer tip leads to the same page, where "Add a map..." sits under the first map.

## Change

- `fork_wanderer_maps` has a `linkID` (AUTO_INCREMENT primary key, `maskID` an index); a mask has up to
  `WANDERER_MAX_LINKS` = 5 links, the same map (address + slug) once. `fork_wanderer_objects` and `fork_wanderer_pushed`
  are keyed by `(linkID, kind, key)`. Tables made before are migrated on first use (`wanderer_migrate_links` in
  `wanderer/wanderer.inc.php`, under a schema lock): each mask's link gets its linkID and keeps its mappings; reference
  DDL in `docker/sql/wanderer.sql`.
- `wanderer/sync.php`, `push.php`, `both.php`, `apply.php`: mappings, status, Sync now and backoff per link; runs of one
  mask still take turns through the MySQL lock `wanderer.<mask>`, so two links never write the chain at once.
- `wanderer_sync.worker.php`: each link runs on its own schedule (its own stream, interval, push fingerprint and
  backoff); log lines name the link.
- Relay: what an import link brings in is ordinary chain for the mask's other links: a push (or both-ways) link sends it
  to its map, and another import link finding it in Tripwire adopts it instead of adding a copy.
- Union (`wanderer_kept_by_other`): an object one map loses (or a link's Disconnect > "Remove what the sync created",
  or a heal of #210) stays in Tripwire while another enabled import / both-ways link of the mask still has it from its
  own map (not missing there, and synced in the last hour: `WANDERER_KEEP_FRESH`, so a map whose token was revoked no
  longer holds the chain); the losing link only lets go of it, after the usual two snapshots, and such removals don't
  count for the removal holds. Matched by Tripwire rows across kinds (a signature one map has plain and another as a
  hole's side). Not counted: what that other link has only because its own push sent it there (a relay), so a relayed
  object leaves when its source map drops it, and the push then removes it from the other map. Latest change wins
  between maps.
- System notes: one per map (each names its map).
- W marks (`wanderer_marks`, `app/js/fork/wanderer-marks.js`): refresh.php sends `l` (which map each mark is from) and
  `maps`; with several importing maps the badge reads W1, W2... in Mask Admin's order (stable whatever has marks) and the
  tooltip names the map ("map 2 of 2"); one map keeps the plain W.
- Mask Admin > Wanderer (`public/wanderer.php`, `app/js/fork/wanderer-sync.js` / `.css`): one box per link with its
  status, Sync now / Change... / Disconnect..., headed "W1: <map> (<direction>)" when several maps import; "Add a map..."
  opens the form for another (the form opens at once when nothing is linked); at 5 it says so. All requests carry the
  linkID; a link is only found for its own mask. A save takes the mask's lock only for a new link or another map /
  direction, re-reads the link (gone or changed meanwhile: says so), and checks the cap and "one link per map" under
  it. The 5 s status poll no longer redraws the page over an open form when another admin adds or removes a map.
- Status: the per-kind line names what was left alone ("signatures: 1 left alone"), no empty "signatures:".
- Usage action `added_map` (feature catalog, `wandererSync.use`) when a second or later map is saved.
- Dev mock: a second map `second-chain` (token `dev-wanderer-map-token-5678`, "Second Chain": the same chain without
  the hole to J000007, plus a relic and a gas site of its own) with its own state; its `/mock/...` controls take
  `?map=second-chain`.
- Tests: `wanderer/tests/wanderer_multi_sync_test.php` (dev database: the upgrade from tables keyed by mask
  (also one cut short, on temporary tables), two imports adopting, relay to a push link, union and removal, matches
  across kinds, stale or missing maps not keeping, a heal keeping what another map has, marks per map, Disconnect
  keeping what another map has); the other Wanderer tests run per link (also #210's, merged); a model check that kept
  removals are never held; mocha for the page and the marks.
- Known limit: "the same map once" compares the address and the slug or id as entered, so one map entered once by
  its slug and once by its id is not caught.
- Known limit: an object one link's sync removed while the other link that has it was paused, hadn't synced for an
  hour or briefly missed it is not brought back when that link runs again: it takes the removal for a pilot's (left
  alone while its map keeps it; holes and signatures come back quietly when the audit log shows no pilot's delete).
- Not covered by tests: the endpoint's 5-map cap, "linked already" and save locking (on the dev stack: "linked already"
  answered, adding, changing and disconnecting a map worked).
- Known limit: a hole two maps have keeps the first map's W number (a both-ways link marks only what came from Wanderer).
- Checked on the dev stack: adding Second Chain next to Otherworld Chain (both ways) imported 2 sites and 2 notes and
  adopted the 6 objects Otherworld had already brought in; the both-ways link sent the 2 sites to Otherworld within
  seconds. Deleting a site in Second Chain removed it from Tripwire and then from Otherworld. A site on both maps deleted
  in Otherworld stayed in Tripwire (Second Chain still has it). Disconnect of Second Chain with "Remove what the sync
  created" removed its relayed site and its 2 notes, and kept a site it created that Otherworld also has.
