# Wanderer sync both ways

**Date:** 2026-12-06

## Description

A mask's Wanderer link can now go both ways: Mask Admin > Wanderer > Direction "Both ways". Tripwire's holes and
signatures go to the Wanderer map within seconds of a change, and what Wanderer users add or change comes into Tripwire
(live with Wanderer's event stream, or at the poll interval). Corps where some pilots scan in Tripwire and others map
in Wanderer get one chain instead of two half chains. When both sides change the same thing, Tripwire's value wins.

## Before / After

| Before | After |
| --- | --- |
| ![before](before.png) | ![after](after.png) |

Before: one direction at a time (here Tripwire -> Wanderer). After: "Both ways", with what came in ("Last changes",
"On the Wanderer map") and what went out ("Sent to Wanderer", "From Tripwire"): here a site renamed in Wanderer came in
and two holes' mass changed in Tripwire went out.
Taken on the dev stack against the fake Wanderer.

## Settings

No per-user toggle, because this is a mask-wide link a mask admin sets up (and pauses or disconnects) in Mask Admin >
Wanderer; nothing changes for anyone until an admin picks the new direction. Links saved before keep their direction.

## Tip

No new tip: the existing Mask Admin > Wanderer tip leads to the same page, where "Both ways" is the third Direction.

## Change

- `fork_wanderer_maps.direction` takes `both` (no schema change: `varchar(4)`).
- `wanderer/both.php`: one run both ways under the mask's lock: the push (`wanderer_push_run`, split out of
  `wanderer_push_mask`), then the import (`wanderer_sync_mask` with the push's result, stored as `lastCounts.push`).
  Push first, so Tripwire wins a tie.
- No echo: `wanderer_push_plan(..., ['both' => true])` links what Wanderer has (`link`, no write) and writes no field
  Wanderer already has (`rebase`, any direction); `wanderer_plan(..., ['both' => true])` links what Tripwire has without
  writing (`adopt` with `link`) and writes no field Tripwire already has (`wanderer_both_fields`, `rebase`).
- Both ways, what Wanderer lists is kept alive in Tripwire as for an import link, except what the push created:
  Tripwire's own holes expire as usual and the push then removes them (kept alive because Wanderer lists what Tripwire
  sent, they would never expire).
- The push removes what it linked from Wanderer only when a pilot deleted it in Tripwire (audit log, a signature's or
  the hole's delete as Tripwire records it; without it, before Tripwire's clean-up time): Tripwire's own clean-up of
  something Wanderer has (after an outage) leaves it on the map, also both signatures of a hole, and the import brings it
  back (`wanderer_both_protect`). A pilot's edit of another signature ID or system moves the object on the map (the old
  form is removed). What the push created is never brought back by the import (the push removes it).
- Wanderer answering a write with a server error (or 429 / 403) doesn't stop the import: Wanderer's changes still come
  in, and the push error is shown as the problem. What Tripwire changed and couldn't send stays Tripwire's: the import
  doesn't take Wanderer's older value over it (`wanderer_push_unsent`; a hole's also from its signatures, where its type
  comes from), and it goes out once Wanderer takes writes again.
- After the import (`wanderer_both_seen`): what the push wrote and the import's snapshot lists is marked seen at once,
  and what the import just brought in is linked for the push too. A Wanderer user removing either before the next run is
  a removal (it leaves Tripwire), not a write that never landed or something new of Tripwire's (written back).
- The push (also one way) sends a stable hole's life as the shortest Wanderer band that covers what Tripwire has left
  (48 / 24 / 16 / 4.5 h), not Wanderer's "normal" (24 h): Wanderer counts the band down and turns the hole EOL itself, so
  a hole with longer to live turned EOL early in Wanderer (and, both ways, came back to Tripwire as EOL). Both ways, only
  for the holes the push created: a hole Wanderer had lives as long as Wanderer says (the import keeps it alive in
  Tripwire), so a stable band is never sent over Wanderer's stable band (else each keep-alive reset Wanderer's count and
  the hole never went EOL on either side); stable <-> EOL still goes out.
- Linking a signature Tripwire has as "unknown" fills in Wanderer's type and name.
- The push (also one way) writes only the destination class into a signature's `custom_info` and keeps the rest of
  Wanderer's (`wanderer_push_info`): replacing it lost a lone wormhole signature's EOL and mass, and both ways the import
  then set the hole stable in Tripwire (adopting a signature Tripwire knows no class of sends Wanderer's as it is). The K162 side is also told when the type isn't known (from the hole's side).
- Linking a hole Tripwire has one side of still fills in what Tripwire doesn't know: the far side's system and a blank
  signature ID (a pilot scans in Tripwire, a Wanderer user jumps it).
- "Sync now" is cleared as soon as a both-ways run starts, also one that fails.
- Switching between a one-way direction and both ways on the same map keeps the staying half's mappings (what an import
  link brought in stays the sync's: W marked, kept alive). The first run after a switch from an import link runs the
  import first: before it applies, the push takes over the import's view of the map as it last recorded it
  (`wanderer_both_seed`: its signatures, holes and their sides, under the keys they have on the map), then what changed
  in Wanderer since (renamed, added, removed) comes in, then the push runs as on any both-ways link. So what a pilot gave
  another signature ID or far side while the link was import-only goes out in its new form and the old one leaves the
  map (no copy in Tripwire), a signature a pilot deleted goes from the map, and Wanderer users' changes made just before
  the switch are not undone. Until a first run has an answer with systems, nothing is sent. A hole whose connection
  Wanderer removed is not written back while the import sees it missing (`wanderer_both_gone`).
- The push (also one way) never removes a system from the Wanderer map: a hole closed or deleted in Tripwire removes its
  connection and signatures and leaves the systems, as Wanderer users do (before, a system the push had added went once
  nothing else used it).
- A hole's signature whose connection Wanderer no longer has (a Wanderer user removed it) is left on the map when the
  import drops the hole: it isn't a pilot's delete, and Wanderer would remove the other side with it (only to a system on
  the map: one leading off the map is a lone wormhole signature, removed as usual when a pilot deletes it).
- Known limit: a field a pilot changed in Tripwire while the link was import-only (a name, mass) on something Wanderer
  has is not sent on the switch to both ways; changes from then on are.
- Dev mock (`docker/dev/wanderer-writes.inc.php`): a new connection's id is never one given before (after a removal it
  could repeat one).
- W marks only on what came from Wanderer.
- `wanderer_sync.worker.php`: a both-ways link runs on Wanderer events, on a change of the mask's chain and at the
  interval (also when live: time-based changes don't move the fingerprint); with writes left over, 10 s later; the
  heartbeat counts both-ways links.
- Signature names are compared clipped (as the push sends them and the import takes them), so a name with extra spaces
  isn't written back either way.
- `public/wanderer.php` saves `both`; held removals and "Remove what the sync created" work as for an import link.
- `app/js/fork/wanderer-sync.js` / `.css`: the third Direction, the both-ways form words, status rows "Sent to Wanderer"
  / "From Tripwire", "linked" counts; usage action `connected_both` (feature catalog).
- Tests: both-ways checks in `wanderer/tests/wanderer_model_test.php` and `wanderer_push_model_test.php`, the new
  `wanderer/tests/wanderer_both_sync_test.php` (dev database: first run, no echo either way, a tie, removals both ways,
  Tripwire's clean-up vs a pilot's delete (a site, a lone wormhole signature, a hole both had), what was sent not kept
  alive, a far side learnt from Wanderer, a pilot editing a signature ID or a far side's system, a write answered 500,
  an import link switched to both ways, W marks, a refused token), mocha.
- Known limit: a hole Wanderer had first (for example one it added itself from a pilot's jump before Tripwire's first
  look) lives as long as Wanderer says, also when Tripwire knows it has longer: Wanderer's "normal" band turns it EOL
  after 24 h, and that comes into Tripwire.
- Known limit: a hole to a system not on the map (a signature only in Wanderer) keeps Wanderer's EOL and mass: a pilot
  marking it EOL in Tripwire doesn't go out.
- Known limit: a pilot's edit made during a run (seconds), to a field Wanderer also changed, can lose to Wanderer's value.
- Checked on the dev stack: switching the dev mask to "Both ways" linked the 6 objects both had without a write and
  brought in 9 from Wanderer; renaming a site in Wanderer came into Tripwire and setting a hole critical in Tripwire went
  to the map, each within seconds, and the run after wrote nothing on either side. Switching it to import and back kept
  the 9 imported objects the sync's (W marked); the push re-linked 18 without a write.
