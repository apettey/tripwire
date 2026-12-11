# Wanderer sync: the chain around one system

**Date:** 2026-12-11

## Description

The link option from #221 / #223 ("One system only") synced the picked system alone, with no holes. It is now "The chain
around one system": the picked system (the root), every system its wormholes lead to (any number of jumps away), their
connections, signatures, notes and structures. Other chains on the mask or the map are left out (#224).

## Before / After

| Before | After |
| --- | --- |
| ![before](before.jpg) | ![after](after.jpg) |

The fake Wanderer map on the dev stack (`/mock/view`) after a push from a test mask. The test mask has:

- a 3-system chain around 31000200: 31000200 -> 31000300 -> 31000301, with sites;
- a separate chain 31000400 - 31000401.

The fake map names these systems J000200 and so on.

- **Before** (#223): only 31000200 was added, locked, with no connections.
- **After:**
  - its chain is added: 31000200 -> 31000300 -> 31000301, with both connections and its 6 signatures;
  - only the root is locked;
  - the separate chain isn't sent.

An import check on the same stack (root J160941, a whole-chain push of another test mask having put 31000400 -
31000401 on the map) brought in J160941's chain: J115405, Amamake, J105443 and their holes. It did not bring in
31000400 - 31000401, or the Hek - Rens gate pair.

## Settings

The setting is the same per-link option as #223, renamed: Mask Admin > Wanderer > Sync: "The whole chain" (the default)
or "The chain around one system". Existing whole-chain links are unchanged. Existing one-system links now sync their
system's chain.

## Tip

No tip: mask admins see the renamed option when they add or change a link.

## Change

- **What the chain is.** These are the systems reachable from the root over wormhole connections, in any direction:
  - on Wanderer: connections of type 0;
  - in Tripwire: holes whose two sides are in known systems, except a `GATE` a pilot drew.

  Gates and jump bridges don't count. The rules are in `wanderer/scope.php`:
  - `wanderer_scope_component` and `wanderer_scope_tw_component`;
  - `wanderer_scope_model` for the import;
  - `wanderer_scope_push_desired`, `wanderer_scope_push_outside` and `wanderer_scope_push_actions` for the push.
- **Import.** The whole-chain model is cut down to the root's part of the Wanderer map. Its holes are created or adopted
  as on the whole chain. Its chain names are counted from the root as home. Other chains on the map aren't brought in.
- **Push.** It sends the root's part of Tripwire's chain:
  - its systems, connections and signatures;
  - its chain names, with the root as home.

  The #214 layout groups the chain around the root. The root is still added and locked when it has no connection (as
  in #223). A signature whose link leads out of the chain along no connection on the map is sent without the link.
- **Both ways.** The push runs, then the import, as before; Tripwire wins ties.
- **What leaves the chain** (a hole closes, a connection is removed) is handled as the whole chain handles a hole
  that closes:
  - what the link created is removed: on import after two snapshots, with the usual holds; on push, like a deleted
    signature;
  - what it adopted is let go of;
  - both ways, what it created is let go of too, so it stays on both sides. If one half removed it, the other half
    would take that as a delete and remove the other side's copy.

  A system that is left with no connection at all is solo, as on the whole chain: on import its signatures are let go of; on push what the push created there is removed.
  When the root leaves the Wanderer map, the import lets go of everything and removes nothing. The same applies
  when Wanderer's answer has no wormhole connection at all (as it lists on its own errors): the chain can't be told,
  so what is outside the root's chain is kept as it is until a proper answer.
- **The mask's home** (Discord settings) stays on the Wanderer map as on the whole chain, also when it has left the
  chain. Layout and chain names start from the root.
- **Changing the root**, or switching to or from the whole chain, lets go of all the link's records
  (`wanderer_push_scope_left`). Three kinds of record are kept:
  - the push's system records marked added or locked (the old root's), so it can be unlocked;
  - the chain names' records;
  - dismissed records on either side (a pilot or a Wanderer user deleted what the other side still has), so those
    deletes stay respected.

  Dismissed records of what leaves the chain are kept as they are too.
  So a switch never removes anything. A later Disconnect that removes what the link created doesn't remove those
  objects either: they stay as ordinary data and expire as usual.
- **Wording.** The option, the link title ("J115405's chain"), the "Syncs" row, the help text, and the "Test connection"
  answer, which gives the chain's systems, connections and signatures on the map.
- **Files.** Upstream files touched: none. Fork files changed:
  - `wanderer/scope.php`, `wanderer/model.php`, `wanderer/push_model.php`, `wanderer/push.php`, `wanderer/both.php`,
    `wanderer/sync.php`;
  - `public/wanderer.php`, `app/js/fork/wanderer-sync.js`;
  - docs: `docker/README.md` (the Wanderer sync section) and the column comment in `docker/sql/wanderer.sql`;
  - comments in `wanderer/apply.php`, `wanderer/push_layout.php`, `wanderer/wanderer.inc.php` and
    `app/css/fork/wanderer-sync.css`.
- **Tests:**
  - `wanderer/tests/wanderer_scope_test.php` (rewritten for the chain);
  - `wanderer/tests/wanderer_scope_sync_test.php` covers:
    - a 3-system chain pushed and a separate chain not sent;
    - a hole closing;
    - an import of the chain around a system, and part of it leaving;
    - both ways, a root change, and "Test connection";
  - `app/js-test/fork/wanderer-sync.test.js`.
- **Known limits:**
  - Favourite routes (#218) still use the whole map's holes.
  - After a save that changes the root (or switches to or from the whole chain), the link takes over what it synced
    before as another's (adopted), notes aside. So when that later leaves the chain (a hole closes), it is let go of
    rather than removed, and it expires as usual. Only what the link creates after the save is removed when it leaves.
  - A chain that is joined to another one by a new hole takes the other chain in as well, since it is one chain then.
