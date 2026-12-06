# Wanderer sync: no duplicate holes from unlinked signatures

**Date:** 2026-12-06

## Description

Hotfix. A mask's Wanderer import made a second hole for every hole around Home: on the chain map, a dashed "?" hole
next to each real one, with the same signature ID. Wanderer pilots seldom say which signature leads where (the
signature's "linked system"), so a connection came in with no signature IDs and its signature came in again as a hole of
its own to "unknown". The import no longer does that, and removes the duplicates it made before on its next run.

## Settings

No toggle: a bug fix.

## Tip

None: nothing new to find.

## Change

- `wanderer_model` pairs unlinked wormhole signatures with connections. In a system with exactly one connection side
  without a signature and exactly one wormhole signature linked to nothing, that signature is the side: the hole gets its
  ID (and type, as a linked one gives it), the same as when a pilot links it in Wanderer later. More of either in a
  system: which is which isn't known, so those signatures are left out and the connections come in with that side blank
  for pilots to fill in Tripwire. A system with no blank side keeps its unlinked signatures as lone holes, as before. New
  list `dropped` (signature id => `paired` / `ambiguous`). Only the snapshot decides, so re-planning is stable.
- An ID only inferred this way fills a blank side in Tripwire but never replaces a signature ID a pilot entered.
- `wanderer_plan`: a new signature or lone wormhole signature with no adoption target whose ID Tripwire already has in
  that system (for example the side of a hole a connection adopted) is not created (skipped on every run while so).
- Healing: a signature or lone wormhole signature the sync *created* whose Tripwire signature duplicates another one in
  the same system held by another mapping (or adopted this run) is deleted with its mapping (`'heal' => true`); one
  way, so is what the sync created for a signature now left out (`paired`, or `ambiguous` while its far side is still as
  the sync left it). What the sync adopted (pilots' objects) is only forgotten, never deleted; a hole's side never.
  These deletes go at once and are not counted for the removal holds (`WANDERER_HOLD_*`): nothing went missing.
  Production cleans itself up on the first run after the deploy.
- Both ways, a left-out signature the sync already maps stays as it was unless it is a true duplicate (its ID stays in
  Tripwire): deleting it in Tripwire would make the push remove Wanderer's signature.
- The push (`push_model.php`) needed no change: it keys signatures by system and signature ID, so it never writes a
  second signature with the same ID; both ways it links Wanderer's unlinked signature and fills its linked system from
  Tripwire's hole.
- Known limits: in a system with more than one blank connection side or unlinked wormhole signature, those signatures
  (also a real unexplored hole among them) are not imported until a pilot links them in Wanderer or fills the side in
  Tripwire. The 1:1 pairing is a guess (the K162 / type is not used to tell sides apart): where the only unlinked
  signature is another hole than the connection's, its ID lands on the connection's blank side.
- Tests: `wanderer/tests/wanderer_model_test.php` (paired 1:1, ambiguous, no blank side, stable re-plan, prevent, heal,
  adopted never deleted, a new lone signature still created, no hold), `wanderer_sync_test.php` and
  `wanderer_both_sync_test.php` (the production case on the dev database, one way and both ways).
