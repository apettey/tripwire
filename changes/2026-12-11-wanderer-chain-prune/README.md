# Wanderer sync: prune what falls off the chain around one system

**Date:** 2026-12-11

## Description

On a link for the chain around one system (#224 / #225), cutting a connection in the chain (in Tripwire or on the
Wanderer map) left the systems past the cut behind on the map, and both ways also in Tripwire. A user's feedback (#226):
"I just deleted the connection between ACA and Amane, it should actually delete the hole too when it is in this mode",
meaning the system that was pruned off. These are now pruned: everything no longer connected to the root is removed.

## Before / After

| Before | After |
| --- | --- |
| ![before](before.jpg) | ![after](after.jpg) |

The fake Wanderer map on the dev stack (`/mock/view`). A test mask pushes the chain around 31000200 (J000200): 31000200
-> 31000300 -> 31000301 -> 31000302, with a relic site in 31000301 and a gas site in 31000302. A Wanderer user then
deletes the connection 31000300 - 31000301, and the push runs again.

- **Before:** 31000301 and 31000302 stay on the map, with their connection and sites.
- **After:** they are removed; the root's chain 31000200 - 31000300 is intact.

## Change

- **Push** (`wanderer/push_model.php`):
  - A system the push has a record of is pruned once nothing ties it to the root's chain any more.
  - It must not be the root, the mask's home, or a system Wanderer users locked.
  - Everything still connected to it on the map (gates and jump bridges count) must have fallen off too. A system
    still connected to another chain stays.
  - A pruned system is missed in one snapshot and removed in the next (`DELETE /systems/<id>`), with its connections
    and signatures, whoever added them.
  - A big share of what the push keeps waits as the whole chain's removals do (`WANDERER_HOLD_*`), but releases only
    by time, like the push's existing signature hold: Mask Admin's "Remove them now" doesn't apply to it. The link's
    status says so.
  - Nothing is pruned on an answer without wormhole connections (as the import's unsure rule).
  - Signatures Tripwire can't read count for the hold; they are hidden with the system (Wanderer keeps them, and
    shows them again if the system comes back), as the push can't name them to remove them.
  - A connection a Wanderer user deleted (a dismissed record the map had shown; not a write Wanderer refused, nor one
    drawn again, nor one at end of life in Tripwire or whose Tripwire hole was 20 h old or more when it went, which Wanderer's own clean-up
    removes, nor one a new hole between the same systems replaced) cuts the chain for the push too
    (`wanderer_scope_cut`, `wanderer/scope.php`), so a push-only link prunes on the map while Tripwire keeps its hole.
- **Import** (`wanderer/model.php`, `wanderer/scope.php`):
  - What lies outside the chain in a pruned system (`wanderer_scope_pruned`, called by `wanderer_plan`) is removed from Tripwire as one gone from
    Wanderer, whoever added it, with the usual two snapshots and holds.
  - This also covers the sites of a system left with no connection at all.
  - A part of the map off the chain (systems tied by any connection, gates too, `$model['links']`) is pruned only if
    it holds no guarded system (the mask's home, `maskHome` from `wanderer/sync.php`, or one Wanderer users locked),
    has no gate tie to the chain, and the link synced every system in it (`wanderer_scope_pruned`); otherwise it is
    only let go of.
  - Structures are let go of, never marked gone: they still exist.
- **Import and both ways: the map decides.** A connection gone from the Wanderer map, whoever removed it (Wanderer's own
  clean-up too), cuts the chain for the import, as the whole chain already removes Tripwire's hole for it. The
  push-only rules on what counts as a cut (above) exist because a push link doesn't read the map's changes back.
  Sites in a system gone from the map altogether are removed from Tripwire too (except the mask's home). That covers
  Wanderer's clean-up of a cut-off system with no connection before the import saw it pruned, and a Wanderer user's
  delete of a system.
- **Both ways:** pruned on both sides (it used to stay on both). A signature the push takes off the map as solo in
  a pruned system is removed from Tripwire too, not let go of. The push removes a system only once Tripwire has
  nothing of it left, so the import removes Tripwire's copies first.
- **Unchanged:**
  - an answer with no wormhole connection at all is unsure: everything is kept;
  - with the root off the map, the import removes nothing;
  - dismissed records are kept;
  - whole-chain links are as before.
- **Decision:** a pruned system that Wanderer users added themselves (the sync never created it) is removed too, with
  what is in it, unless they locked it, once the link has synced it (it is part of the link's chain). A system on the
  map the link never synced counts as another part of the map, so what is connected to it stays (push and import).
  Only locking guards a system: one Wanderer users only named, tagged, pinned or moved is pruned like any other (the
  spec names locked systems).
- **On or off:** this is part of the existing per-link "The chain around one system" option (default: the whole
  chain, which is unchanged). No new setting.
- Help text in Mask Admin > Wanderer > Sync (`app/js/fork/wanderer-sync.js`) and `docker/README.md` updated.
