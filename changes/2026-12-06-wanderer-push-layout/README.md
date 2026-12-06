# Wanderer push: no solo systems, the chain laid out

**Date:** 2026-12-06

## Description

The Tripwire -> Wanderer push (and the push half of "Both ways") no longer drops every system it adds into Wanderer's
default grid. Only systems on a wormhole connection are synced, so Tripwire's signatures in systems off the chain no
longer add lone systems, and what the push added earlier that is lone now is removed. The systems it adds are laid out
like Tripwire's chain map: home's chain as a tree from home, left to right, other groups to the side, clear of what is
already on the map; a system keeps its place once placed (issue #212).

## Before / After

| Before | After |
| --- | --- |
| ![before](before.png) | ![after](after.png) |

The dev stack's fake Wanderer map (`docker/dev/wanderer-mock.php`), drawn by its new `/mock/view` page from the stored
`position_x` / `position_y` of every system (the mock has no Wanderer UI; this is the same data Wanderer's map draws).
Test mask: home J115405 (locked, on the map at 0,0) with a 9-hole chain, two other groups of 2 and 3 systems, and data
sites in 6 systems without a hole. Before: the push sent no positions, so (as Wanderer does) each system went to the
next free spot of a spiral around 0,0, with the 6 lone systems in among the chain. After: the same map, the next runs of
the new code: the 6 lone sites and their systems removed, the push's 13 systems moved once into home's tree (C2 west,
Amamake, Hek / Rens and J105443 belong to Wanderer users and stayed put), the other groups to the right; the runs after
that write nothing.

## Settings

No per-user toggle: this is how the push writes to the Wanderer map (mask-wide, set up in Mask Admin > Wanderer), and
Wanderer users keep control: a system they mark or lock is never moved or removed by the push, and one they drag is
pinned where they put it (never moved or removed by the push again).

## Tip

No tip: nothing to find; the map just looks right.

## Change

- **What Wanderer's API takes** (read from the Wanderer source, `lib/wanderer_app/map/operations/systems.ex`,
  `map_position_calculator.ex`, `helpers/api_utils.ex`): `POST /api/maps/<map>/systems` takes `position_x` /
  `position_y` per system (integers, px, the top left of the box; both numbers, else Wanderer picks the next free spot of
  a spiral around 0,0, 180 x 75 px steps); a system on the map already is moved to the position given unless
  `update_existing` is false. `GET /systems` answers every system's `position_x` / `position_y`. Boxes are 130 x 34 px;
  the UI snaps dragged boxes to 15 px. `DELETE /systems/<solar system id>` removes a system (Wanderer skips locked ones).
- **No solo systems** (`wanderer_push_drop_solo`, `wanderer/push_model.php`): a signature goes out only where its system
  is an end of a hole Tripwire has between two known systems, or of a wormhole connection on the Wanderer map that stays
  (a gate doesn't count). One the push sent before to a system that is solo now is removed where the push created it,
  only let go of where it adopted / linked it. A connection a Wanderer user deleted (dismissed) or one the import knows
  is gone anchors nothing, nor a hole where Wanderer users have a gate or jump bridge (the push leaves those alone). A system the push created that nothing needs any more is removed (`delete` sys) once bare in
  two snapshots in a row (`miss` first; needed again in between, `seen` starts the count over): no connection of any
  type or signature (also one with an ID Tripwire can't read) left on it in Wanderer (it waits while the push is still
  removing them), not marked, locked, pinned or dragged (not where the push put it); otherwise only forgotten. Never on an answer without any
  connection while the push has seen some. Both ways, `wanderer_both_seen` links with the same filter. The status counts
  `solo` (signatures not sent) and `moved`.
- **Import** (`wanderer/model.php`): signatures and wormhole signatures in a Wanderer system with no wormhole connection
  are left out (`solo`); one brought in before is let go of after two snapshots (it stays in Tripwire), and so is one
  (a site, or a hole to an unknown system) gone from the map while its Tripwire signature is in a system with no wormhole
  connection there (both ways: the push
  took it off as solo; it isn't taken as a Wanderer user's delete). Both ways, what the push took off the map as solo in
  the same run (`soloRemoved`, from `wanderer_push_run` through both.php and sync.php) is let go of at once, also when the
  map's last hole just closed; on an answer without any wormhole connection nothing else changes (a Wanderer user's
  delete is passed on, with the usual holds). Kept: that system's "From Wanderer" note and its structures (what Wanderer users marked on purpose, adds
  nothing to the chain) and `stats.unconnected` (Mask Admin's "Not connected" count). An answer without any wormhole
  connection is taken as before (Wanderer lists `[]` on its errors).
- **Layout** (`wanderer/push_layout.php`, pure): groups of the mask's connections (Tripwire's, plus the map's wormhole
  connections that stay). Home's group (Mask Admin > Discord's home system, else the system marked Home in Wanderer, the
  lowest id of several, when the Discord home is neither in the chain nor on the map; home stays home while it has no
  connection, as long as it is on the map, and the push never removes the mask's home as bare) is a tree from home, left to right: a column (210 px) per jump, a row (75 px) per branch, children in system id order, a
  taken spot pushing that row and the rows under it down; other groups to the side of it (without a home, the biggest
  group where it fits). A new system in a group with more than one system on the map goes next to the system it hangs
  from. Nothing lands within 20 px of a box on the map. New systems are sent with their position and
  `update_existing: false`.
- **When systems move**: only systems the push created, unmarked, and only when their group changes meaningfully:
  systems added before this change (no layout record: laid out once), a group that joined or left home's chain, two
  groups merged, another home. Each placed system keeps `{x, y, r}` (r: the group it was placed for) in
  `fork_wanderer_pushed.state` (no schema change); a system not where the push put it was moved by a Wanderer user and is
  pinned (`pin`), never moved or removed again. One added before this change (no record) counts as placed by Wanderer only
  on Wanderer's own grid (180 x 75 px from 0,0); anywhere else a Wanderer user dragged it: pinned. A move is the new
  position in the same `POST /systems` batch. An answer without positions (an older Wanderer) lays out nothing.
- Dev mock: new systems go where `position_x` / `position_y` say, or where Wanderer's own spiral would put them; moves
  and `update_existing` as Wanderer; `GET /mock/view` draws the map from the stored positions.
- Tests: `wanderer/tests/wanderer_push_model_test.php` (solo signatures not sent; a Wanderer user's connection or a gate;
  removing what the push created in a now-solo system, letting go of what it adopted; removing the bare system, never a
  marked or adopted one, nothing on an answer without connections; the tree for home's chain; other groups to the side;
  no overlap with positions on the map; stable across runs; a new system next to its parent; a dragged system pinned; a
  group joining home's chain laid out again without moving pinned / locked systems; the old grid laid out once; home
  from Wanderer's Home mark, the lowest of several; a pre-layout system off the grid pinned; an answer without positions;
  a dismissed or gone connection anchors nothing; a pinned bare system kept; two snapshots before removing a bare one),
  `wanderer_model_test.php` (solo signatures left out, notes kept, let go of after two snapshots, also when gone from the
  map in a system with no connection, an answer without connections), `wanderer_push_sync_test.php` (position of a new
  system and its record, a solo site not sent, the bare system of a collapsed hole removed two runs after),
  `wanderer_both_sync_test.php` (a hole closes both ways: its far system's site leaves the map, stays in Tripwire).
- Checked on the dev stack: the before map above, then runs of the new code: run 1 moved 13 systems and removed the 6
  lone sites, the next two counted then removed the 6 bare systems, the runs after wrote nothing.
- A system the plan lets go of or removes in a run (forget, miss, delete) is never moved or recorded by the layout.
- Known limits: the import counts snapshots for "solo" and "gone" with the same counter, so a signature counted once
  while its system had no connection, then deleted in Wanderer in the very snapshot its system is connected again, is
  deleted in Tripwire after that one snapshot (not two); a system a Wanderer user removes between the push's read and
  its write is put back by that write (a create or a move: Wanderer re-adds a hidden system at the position sent), as
  before for creates; a group with more than one system on the map gets new systems
  next to their parent, not a re-drawn tree
  (so a branch can end up slightly off the tree's rows); systems the push added and forgot before this change (a closed
  hole's systems) aren't known to it and stay; a system dragged by a Wanderer user stays where they put it even when its
  group is laid out again (and so does one from before the layout that a user dragged onto a spot of Wanderer's grid:
  laid out once like the rest); a system whose only connection a Wanderer user deleted while Tripwire keeps the hole is
  left to them (its pushed signatures go, the system stays); the push doesn't read Wanderer's structures, so a structure
  a Wanderer user added to a push-created system that is otherwise bare (no signature, connection, mark, lock or drag)
  doesn't keep that system on the map (Wanderer only hides a removed system; it comes back when it is needed again); the layout knows Wanderer's box size, not how wide a long custom name makes it.
