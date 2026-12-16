# Watchlist: shattered C1-C6 and Sansha holes

**Date:** 2026-12-16

## Description

The Watchlist filter's **Shattered** class now also matches the shattered C1-C6 systems (before: only C13 and the
Drifter systems), and a new **Sansha** class matches the three shattered C4s Sansha's Nation holds (J010556, J005299,
J011195). An admin can tick either and get the pop-up, sound, map marks and Discord "Watchlist match" when one shows
up on the chain.

## Before / After

| Before | After |
| --- | --- |
| ![before](before.png) | ![after](after.png) |

Matched on the chain map (filters "Sansha holes" = Sansha, "Shattered" = Shattered; J010556 is a Sansha C4, J011563 a
shattered C3):

![after on the map](after-map.png)

(The Shattered tooltip in the "after" editor shot, and the old one in "before", is drawn in for the picture with the
checkbox's real `title` text; the real one is the browser's own on hover. The map shot is staged: the Watchlist panel is
moved next to the chain and the page zoomed, captured in two pieces and joined.)

## Settings

No Settings toggle: it improves an existing mask-wide filter field (the Class checkboxes); nothing shows unless an
admin ticks the class.

No feature tip: it is a visible checkbox in the filter editor, next to Shattered.

## Change

- `watchlist.classKeys` (app/js/fork/watchlist.js) and `watchlist_class_keys` (watchlist/watchlist.inc.php): a class
  1-6 system whose name matches `/^J0\d{5}$/` is `["C<n>", "Shattered"]`; the three Sansha systems are
  `["C4", "Shattered", "Sansha"]`. C13 and Drifter are unchanged. Every caller passes an appData system (the browser's
  `appData.systems`, the server's `watchlist_data()` from combine.js, both with `name`); the only other caller builds
  `{class: n}` from a hole type's "Class-n" leadsTo, which can't know it leads to a shattered system and stays `["C<n>"]`.
- New class key `Sansha` (after Shattered) in `watchlist.CLASSES` and `WATCHLIST_CLASSES` (validation accepts it). It
  is left out of the Static / Connection "leads to" menus, as no hole type leads to a named Sansha system, and
  `staticLeadsTo` / `whLeadsTo` only accept the classes a hole can lead to (`CLASSES` without `leadsTo: false`;
  PHP `WATCHLIST_LEADS_TO_CLASSES`), so a saved "leads to Sansha" is dropped.
- The editor's Class grid has 8 columns, so the 15 classes fit in two rows (the same editor opens from the Watchlist
  panel and Mask Admin > Watchlist).
- **Upgrade, Discord:** existing "Shattered" filters would have posted every shattered C1-C6 already on the chain as
  new. For filters with "Shattered" in their classes, the Discord type's baseline stamp now carries a matcher version
  (`:v2`, `DISCORD_WATCHLIST_MATCH_VERSION` in discord/watchlist.php), so the first poll after the upgrade
  re-baselines them silently; later new matches post as usual. Every other filter keeps its stamp and is not
  re-baselined, so its new matches during the rollout are still posted. Sansha filters can only be saved after the
  upgrade, and leads-to keys didn't change. Next matcher change: raise the version and widen
  `discord_watchlist_match_changed`.
- **Upgrade, browser (accepted):** members with a "Shattered" filter get one pop-up / sound for shattered C1-C6
  systems already on their chain the first time they load the new version, as those are new matches to the browser.
- Discord `{class}` stays the system's class ("C4"); the panel and `describe()` show the ticked class label ("Sansha").
- Data source: third-party, hard-coded, no runtime calls. Shattered systems: every one of the 100 (75 C1-C6 + 25 C13,
  IDs 31002505-31002604) is named J0 + 5 digits and no other wormhole system is (EVE University wiki, "List of shattered
  systems", checked against appData on 2026-12-16). Sansha systems: EVE University wiki, "Shattered wormhole systems"
  and "List of shattered systems" (edited 2025-11). Nothing in ESI or the SDE marks them, so `SANSHA_SYSTEMS` /
  `WATCHLIST_SANSHA_SYSTEMS` need a manual update if CCP changes them (a mocha test fails if the two lists drift).
- Tests: shared cases in `watchlist/tests/cases.json` (shattered C3, normal C3, the Sansha C4s, Sansha and Shattered
  match cases, validation keeps "Sansha" as a class and drops it as a leads-to); mocha checks all 75 shattered C1-C6 in
  combine.js and that the PHP class, leads-to and Sansha lists match the JS; watchlist_test.php shows a shattered C3
  already on the chain is not posted after the stamp change and a new shattered system after it is, and that a
  non-Shattered filter keeps its stamp and still posts a new match.
