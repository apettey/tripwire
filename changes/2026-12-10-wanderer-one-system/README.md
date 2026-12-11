# Wanderer sync: a link for one system

**Date:** 2026-12-10

## Description

A Wanderer link can now sync just one system (usually a wormhole system) instead of the whole chain (Mask Admin > Wanderer > Sync: "One
system only"). Only that system and its signatures go between Tripwire and Wanderer, in the link's direction; the push
adds the system to the Wanderer map even when it has no connection, and nothing else on either side is touched (#221).

## Before / After

| Before | After |
| --- | --- |
| ![before](before.png) | ![after](after.png) |

Mask Admin > Wanderer, changing a link on the dev stack. Before: address, map, token, direction, interval. After: the
new "Sync" row (The whole chain / One system only, with the system autocomplete), and "Test connection" saying whether
the system is on the map and with how many signatures.

Any solar system Wanderer can map can be picked: wormhole, k-space or Pochven (usually a wormhole system; a chain's
k-space or Thera works the same). Abyssal and other systems Wanderer can't map (32000000 and up) are refused.

## Settings

No per-user toggle: it is a per-link option a mask admin picks in Mask Admin > Wanderer. The default is "The whole
chain", so every existing link works exactly as before.

## Tip

No tip: mask admins see the new field when they add or change a link.

## Change

- **The option.** `fork_wanderer_maps.scopeSystemID` (int, 0 = the whole chain; added on first use like the other
  columns), saved by `public/wanderer.php` (0 or a solar system id, else 400; a save without it keeps the link's; in the
  audit text by name; the server takes a number only and checks it is one of Tripwire's systems), shown in the link's title ("J115405 only") and a "Syncs" status row; the "Not connected" row is hidden
  for it. `wanderer/scope.php` (new, pure) holds the rules.
- **Import** (`wanderer_model` / `wanderer_plan` with `scope`): only the system's signatures, note and structures. Each
  side of a Wanderer connection in the system becomes a lone wormhole signature (keyed by its Wanderer signature id, its
  own temporary name), so a Tripwire hole with that signature ID is adopted with its far side as it is (also one between
  the same two systems whose side here has no ID yet: the ID is filled in), and nothing is created in another system. The system's signatures count even when it has no connection (no solo rule for it). When
  the system leaves the Wanderer map (Wanderer's clean-up of an unlocked system with no connection, e.g. on an import
  link, which doesn't lock it), its signatures, structures and note are let go of (missing first), never removed from
  Tripwire.
- **Push** (`wanderer_push_plan` with `scope`, `wanderer/push.php`): the system's signatures only, the system needed with
  no connection (and added again when it goes), laid out by the #214 layout clear of the map, and locked in the same run
  with `PUT /systems/<id> {locked: true}` (Wanderer removes unlocked systems with no connection after about 15 minutes;
  a lock that fails, also a 500, doesn't fail the run and is tried again on the next run; the lock goes before the
  signature writes, so the write cap delays signatures, not the lock). One already on the map, unlocked, is locked in
  the run that takes it over too (and unlocked when the link stops syncing it); one Wanderer users locked stays theirs. A Wanderer user may unlock it: the push leaves it so until it has
  to add the system again. A signature's `linked_system_id` only along a connection the map already has (Wanderer
  would add the connection otherwise; a link Wanderer's signature has already stays; where Tripwire doesn't know the far side, as for a connection's side the
  one-system import brought in, Wanderer's link along its connection is kept); no connections and no system chain names. A signature's temporary name still
  goes both ways (#217).
- **Changing the scope** lets go of ("forget") every mapping outside it on both sides: nothing the sync wrote before is
  removed from Tripwire or Wanderer; it stays as ordinary data and expires as usual. A system the push added for the
  old scope is unlocked first (`{locked: false}`, only while the push's own lock is on) and let go of with its
  signatures, also when going back to the whole chain (whose no-solo rule would otherwise remove them), so Wanderer's
  own clean-up takes it if it has no connection. A save moving the system also lets go of the push's signature records
  of the old system at once (`wanderer_push_scope_left`, under the mask's lock), also when Wanderer users had that
  system, so the whole chain's no-solo rule never removes what the link sent there. Back to the whole chain, the sync
  adopts what matches again; a wormhole signature the one-system import wrote that the whole chain leaves out (not
  known which connection it is a side of) is let go of, not removed as a duplicate (its record is marked `_scope`, a
  key `wanderer_changed` skips), as is one whose connection takes another Tripwire hole (missing first); a record the
  whole chain keeps as it is loses the marker. A system being unlocked is left where it is by the layout.
  A save that moves or clears the scope (also on a paused link), Disconnect, or a save that starts the link afresh
  takes the push's lock off right away (the systems read under the mask's lock, unlocked after it is let go of (`wanderer_push_locked_systems` /
  `wanderer_push_unlock_systems`, with the token being saved; a system Wanderer hid is unlocked as well; one it has no record of, a 500, is reported). One
  Wanderer refuses to unlock is named in the answer
  ("Couldn't unlock ... on the Wanderer map: unlock it there") and in the audit; a record still there keeps it for the
  push to try again.
- A push of one system sends a signature with POST (a new one, or one Wanderer has that the push takes over) without
  `linked_system_id` when the map has no connection along it (`wanderer_scope_push_actions`): with it, Wanderer adds
  that connection. Wanderer keeps its own link then (a link left on a signature after a Wanderer user removed its
  connection stays as it is, and the connection stays gone).
- **Whole chain too:** the push no longer sends `linked_system_id: null` over Wanderer's link for a wormhole signature
  whose far side Tripwire doesn't know (Unknown or only a class) while the map has that connection
  (`wanderer_push_keep_links`): Tripwire not knowing takes nothing away from Wanderer. Needed after a link for one
  system goes back to the whole chain both ways (its connection sides lead to "Unknown" in Tripwire); a pure
  improvement otherwise, so not behind a setting.
- A "From Wanderer" note the sync let go of (outside the scope, or its system off the map) is taken over again when
  its system is synced again, while no pilot changed it and it is for the same map (its header names the map;
  `wanderer_tw_state`'s `freeNotes`), not written a second time. Another map's note is left as it is; one a Disconnect
  kept for this map is taken over by a link to that map again, as its signatures are.
- Both ways, the system's "From Wanderer" note doesn't say it is locked while the lock is the push's own (it does for
  a lock Wanderer users set).
- **Test connection** reports whether the system is on the map and its signature count.
- **Usage:** `forkUsage.track("wandererSync", "one_system")` when a save sets a link to a (new) system; added to the
  feature catalog's `use` actions for `wandererSync`.
- Upstream files touched: none (all Wanderer files are fork-owned). Fork files: `wanderer/scope.php` (new),
  `wanderer/model.php`, `wanderer/apply.php`, `wanderer/sync.php`, `wanderer/push_model.php`, `wanderer/push.php`, `wanderer/push_layout.php`,
  `wanderer/both.php`, `wanderer/wanderer.inc.php`, `public/wanderer.php`, `app/js/fork/wanderer-sync.js`,
  `app/css/fork/wanderer-sync.css`, `docker/README.md`, `docker/sql/wanderer.sql` (the `scopeSystemID` column),
  `public/fork/feature-catalog.json` (the `one_system` use action).
- Tests: `wanderer/tests/wanderer_scope_test.php` (new: the import model and plan, the push's desired objects, plan,
  layout, lock and unlock, scope changes letting go, the known-system check), `wanderer_scope_sync_test.php` (new: push
  runs adding, locking, re-adding after clean-up, a Wanderer user's unlock kept, back to the whole chain unlocking and
  removing nothing, unlocking (refused too) for a save or Disconnect; an import run of one system and back to the whole
  chain; a run both ways; Test connection), `wanderer_push_model_test.php` (the index's `locked`),
  `app/js-test/fork/wanderer-sync.test.js` (the field, picking the system, title, status, test message).
- Checked on the dev stack (test mask, link both ways): a whole-chain link switched to J115405 let go of its holes and
  the other systems' rows, and took over the J115405 hole sides; switched to J120335 (a Tripwire relic site, no
  connection, not on the map), the push added J120335 and the site, then locked it; the map's other 6 systems and 4
  connections were untouched, and Tripwire kept every signature.
- On a map that held only the one system, now with none (a Wanderer user deleted it), the push adds that system again
  (and locks it, as any re-add, unless Wanderer users had locked it: then the answer is a broken one and their lock
  stays theirs; held after the usual add attempts with nothing seen) instead of holding as a
  whole-chain link does on an empty answer; nothing else is written or removed. A save that changes a push link's
  system takes the mask's lock, so a run going on can't lock the old one unseen; a save from a form shown before
  another admin changed the link's system is refused ("Someone changed this link meanwhile"): the form sends the
  system it was shown with (`scopeWas`), and the server checks it, and the link as read, again under the lock.
- Known limits: a note let go of is matched to its map by the map name in its header, so after the Wanderer map is
  renamed (and the link has read the new name) a second "From Wanderer" note is written next to the old one; an import-only link on a map whose only system was the one system, removed, reports "Wanderer returned
  no systems" until the system is back on the map (as a whole-chain link on an empty map); a wormhole signature in Tripwire is always one side of a hole, so when Wanderer drops a synced
  wormhole signature of the system whose hole still leads to "Unknown" or a class, the import removes that hole (as for
  any lone wormhole signature, and as deleting it in Tripwire does), while one whose hole leads to a real system is
  only let go of (its far side is in another system); a Wanderer user
  who unlocks the push's lock and later locks the system again can have that lock taken off when the link stops syncing
  it (the push can't tell the two apart); switching a link for one system to import only (Wanderer -> Tripwire)
  takes the push's lock off as the push stops (an import never locks; a lock left behind would be nobody's), so a
  system with no connection may then be cleaned up by Wanderer and the import lets go of its signatures; favourite routes (#218) still use the whole map's holes; the system's temporary
  name isn't synced as a chain name (it shows in the "From Wanderer" note).
