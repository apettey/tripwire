# Wanderer sync: chain names both ways

**Date:** 2026-12-07

## Description

The chain names pilots give holes in Tripwire (A, AA, AB6 ...) now show on the linked Wanderer map, and the names
Wanderer users give systems and signatures (their temporary names) come into Tripwire. Each direction follows the
link's direction: import (Wanderer -> Tripwire), push (Tripwire -> Wanderer) or both ways (both, Tripwire wins a tie).
Only a name the other side doesn't have yet is written, so a name typed on either side is never overwritten by a blank
and nothing goes back and forth.

## Before / After

| Before | After |
| --- | --- |
| ![before](before.png) | ![after](after.png) |

The dev stack: Tripwire's chain map (left) and the fake Wanderer's `/mock/view` (right, the systems as stored: the bold
line is the system's temporary name when it has one, which is what Wanderer's map shows). Test mask linked both ways:
home J115405 -> A -> C2 (J160941, "C2 west" in Wanderer) -> AA, AB; AA -> AAA, and Wanderer's own hole to J105443
(named "B" in Wanderer). Before: Wanderer shows the systems the push added by their J-codes only, and Tripwire's
J105443 has no name. After: one run of the new code: Wanderer shows AA, AB and AAA; Tripwire shows "B" on J105443;
J160941 keeps "C2 west" in Wanderer and "A" in Tripwire (a first link keeps each side's own name).

## Settings

No per-user toggle: this is how the mask-wide sync (set up in Mask Admin > Wanderer) carries the map's data, in the
link's direction. Pilots keep control on both sides: a name typed on one side is never cleared by the other, and a link
in one direction never writes to the side it reads from.

## Tip

No tip: nothing new to find; the names simply match on both maps.

## Change

- **Where the names live.** Tripwire: `signatures.name` (varchar 100) of the side of a hole in the system nearer the
  chain's root, typed or suggested by `app/js/fork/hole-naming.js`, stored as typed; the chain map shows it on the far
  system's node; the return side normally has none. Wanderer (read from its source): a signature's `temporary_name`
  (Map API: no limit) and a system's `temporary_name` (shown on the map in place of the system's name; the system
  dialog takes 12 characters); linking a signature in Wanderer's UI copies its temporary name to the system it leads
  to, the API's signature upsert doesn't. `PUT /api/maps/<map>/systems/<solar system id>` takes `temporary_name` (an
  empty one clears it); `PUT /signatures/<id>` empties a `temporary_name` it isn't sent. Before this change the push
  sent the name only as the signature's description and sent Wanderer's temporary name back as it was; the import
  showed a system's temporary name only in its "From Wanderer" note.
- **Rules** (`wanderer_name_take`, `wanderer/model.php` "Chain names", both directions): names compared as Wanderer
  holds them (12 characters, spaces collapsed), so a long name never goes back and forth. At a first look (a new link,
  or a mapping from before this change) a blank is filled and a name a side has is kept. After that a name goes over
  only when the other side changed it since the sync last looked; a blank clears a name only where that side still has
  the name the sync carried (never one typed there); a name cleared on one side isn't filled again while the other
  side keeps the same one; a return bookmark ("!AA" / "<AA", hole-naming.js) is never replaced or cleared, nor sent
  as a system's name.
- **Which system a name belongs to** (`wanderer_name_parents`): from home (Mask Admin > Discord's home when it is on
  the map, else the system marked Home in Wanderer; `wanderer_push_home` moved to `wanderer.inc.php`), a system's name
  is on the side of the one connection it is reached through; in a loop (two ways in at the same distance) there is
  none; a system home doesn't reach takes its only connection's.
- **Import** (`wanderer_model`, `wanderer/apply.php`): a hole's state has `nameA` / `nameB`: the temporary name of the
  system the side leads to when this hole is that system's connection from home (blank when it has none, so a name
  cleared there is a change), else the side's signature's temporary name; a lone wormhole signature's state has
  `name`. A system's temporary name carried as a chain name (or the same as a hole side's leading to it) is no longer shown
  in its "From Wanderer" note too (the
  push writes Tripwire's names there: no note echoing them). Where a side's name was read from is kept too (`srcA` / `srcB`: 'sys' / 'sig'); read from the other place
  later (a loop formed, home moved) the name is a first look there, so the chain's shape changing never clears or
  replaces a name. Created and adopted holes fill blank names; a change is
  written where `wanderer_name_take` says (`wanderer_name_fields`), else only recorded (`rebase`, so a later change of
  it is one). Both ways, a name the push couldn't send yet stays Tripwire's (`unsent`: a signature's `temporary_name`
  holds back only its own side; a system's name the push couldn't write, `sys:<id>`, the side leading there).
- **Push** (`wanderer/push_model.php`, `wanderer/push.php`): a hole side's name goes out as its signature's
  `temporary_name` (clipped to 12): a create sends it, an adopt / link fills only a blank one (a link both ways writes
  just that field, `wanderer_push_link_state`), an update writes it where `wanderer_name_take` says ('' clears the
  push's own) and otherwise sends Wanderer's back. System names (`wanderer_push_names`): the name of the hole each
  system is reached through from home, over the connections Wanderer has or gets (not one a Wanderer user deleted, one
  gone from the map, a gate's pair: as the import sees the map), also from a side with no signature ID yet (of two holes between the same systems, only the connection's own, the older) (a system
  without one: the name all the named sides leading to it agree on, return bookmarks "!AA" / "<AA" left out),
  written with `PUT /systems/<id> {temporary_name}` and recorded in `fork_wanderer_pushed` as kind `tname` (key the
  system id, `{name}`, a blank too, so a name Tripwire gives later is a change; forgotten when the system leaves the
  map; left out of the push's mapping). A system the push adds is named on the next run (10 s later;
  Wanderer's batch create takes no name). A temporary name the push set doesn't mark the system as a Wanderer user's
  (`wanderer_push_names_unmark`), so the layout and the bare-system removal still treat it as the push's.
- **Multi-map / history / layout:** names are per link like the rest of the mapping (records keyed by linkID); what
  another map keeps (`wanderer_kept_by_other`) is unchanged; a name write is a normal "updated" write for the problem
  history; the layout is unchanged apart from the unmark above.
- Dev mock: `PUT /systems/<id>` (`docker/dev/wanderer-writes.inc.php`, as Wanderer's `MapSystemAPIController.update`);
  a system put back on the map loses its temporary name, tag and labels (as Wanderer's `cleanup_temporary_name!`);
  controls `/mock/name?system=<id>&name=` and `/mock/sig-name?eve_id=&name=` for a Wanderer user's temporary names.
- Tests: `wanderer/tests/wanderer_model_test.php` (the rules, the parent connection, `nameA` / `nameB` from a system's
  or a signature's temporary name, the mask's home, the plan writing / recording names, first look, unsent),
  `wanderer_push_model_test.php` (clipping, system names from home, renames and clears both ways, pending systems,
  unmark, link state, signature bodies, the plan), `wanderer_both_sync_test.php` (first link keeps each side's, names
  out and in, renames both ways with no echo, Tripwire wins a tie, clears, a name typed in Wanderer never cleared),
  `wanderer_push_sync_test.php` (a rename goes to the signature and the system; a push link never writes Tripwire),
  `wanderer_sync_test.php` (an import link's names in, renames, a name typed in Tripwire kept).
- Checked on the dev stack (the images above): names went out to Wanderer's systems and signatures, Wanderer's "B"
  came in, renames travelled both ways (Wanderer "Alpha" -> Tripwire, Tripwire "AC" -> Wanderer), clearing a name in
  Tripwire cleared the one the sync had put in Wanderer, and the runs after wrote nothing.
- A system out of Tripwire's chain but still on the map (a hole Tripwire's clean-up dropped while Wanderer keeps it,
  `wanderer_both_protect`), or reached only through a connection only Wanderer has, is left as it is; a temporary name
  counts as the push's own (`set`) only when the push wrote it; a name the push wrote on a system no connection holds
  any more (its hole closed) is cleared, so it never comes back on another hole there; a record keeps the Wanderer id of
  the connection the system is reached through (`via`): a different one (removed and added back, which clears its
  temporary name) is a first look, so the name is written again, unless the name on the map is still the push's own:
  then the new hole's name (or none) replaces it.
- Known limits: a name over 12 characters is clipped in Wanderer (Tripwire keeps it whole; compared clipped, so it
  never goes back); a system's name needs a home or a single connection to tell which hole it belongs to (in a loop,
  or the middle of a group with no home, only the signatures' temporary names are used); a first link keeps differing
  names on both sides until one changes; a system the push adds is named one run later; when the two sides' homes
  differ, a name can show on an extra side of a loop; the chain label still also goes out as the signature's
  description (as before).
