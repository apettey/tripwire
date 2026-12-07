# Favourites: routes through Tripwire, Thera and Wanderer maps

**Date:** 2026-12-07

## Description

A favourite or saved destination now gets the most direct route over every source the mask has: the mask's own chain,
EVE-Scout's Thera and Turnur connections, and the wormholes of the mask's linked Wanderer maps (also push-only maps and
parts of a map the import doesn't draw). Each leg names where its hole comes from ("via J160941 (Wanderer: Otherworld
Chain) → Amamake"), and the hole filters (Settings > Routes & Navigation) apply to every source.

## Before / After

| Before | After |
| --- | --- |
| ![before](before.png) | ![after](after.png) |

From J115405 with a pushed Wanderer map ("Otherworld Chain") that has J115405 → J160941 → Amamake. Before: Amamake 13
jumps via Thera. After: 2 jumps over the Wanderer map's holes (blue-ringed markers, the holes' signatures ABC-123 and
LOW-111 as chips); Jita stays on the chain's own hole. Taken on the dev stack against the fake Wanderer.

## Settings

Toggle: Settings > Routes & Navigation > "Routes use:" with Tripwire chain, EVE-Scout (Thera, Turnur) and a box per
linked Wanderer map, all on by default (key `routeSources`, in the mask defaults allow-list). Unticking a source keeps
its holes out of Favourites routes; Destinations always routes from the chain, through the EVE-Scout and Wanderer
sources ticked here.

## Tip

No tip: the route shows in the Favourites panel and route strip, where the route already was; the leg names the map.

## Change

- Server (`wanderer/routes.php`): every run of a Wanderer link (import, push or both ways) keeps the map's wormhole
  connections right after its successful snapshot read (`wanderer_routes_save` in `wanderer/sync.php` and
  `wanderer/push.php`; a push run saves after its writes, without the connections it just removed), one row per link in the new table `fork_wanderer_routes` (created on first use; the worker's
  hourly sweep removes rows of deleted links). Per hole: systems, type, size, EOL, mass, the signature IDs and
  `updated_at`; Wanderer's defaults (life 0 or the 24h its clean-up makes of it, size "large", mass "normal") count as
  not known. The browser never calls Wanderer; the token never leaves the server.
- New endpoint `public/route_graph.php` (GET): the session mask's enabled links with their holes. Only the session's
  mask (checked by the mask guard), no request value names one; never the map's token, address or slug (a map whose
  name wasn't read yet is "Map <link>"). Push-only maps are included, as #209 asks: everyone on the mask can route
  through (and see the holes of) every map the mask links. A link moved to
  another map serves nothing until it is read again. After a mask switch (no page reload) the browser drops the other mask's
  maps and asks again.
- Stale data is not used: a map last read over 15 minutes ago (plus 2 minutes, the length of a run) comes without
  holes, live links too (the worker re-reads a live map every 15 minutes); the browser measures a map's age on the
  server's clock (`now` in the answer), so a wrong browser clock doesn't drop or keep maps; EVE-Scout data is not used when this
  browser's last good fetch is over 15 minutes old.
- Routing (`app/js/fork/thera-route.js`, new `app/js/fork/route-sources.js`): one search over gates, the chain's holes,
  EVE-Scout's and the Wanderer maps'. The same hole on two sources is one edge, the freshest copy's state wins (also
  for routes over the chain alone), except what that copy can't tell (EVE-Scout: mass; a map: no size or life set),
  which comes from the copy that can (what Tripwire can't tell of a chain hole, such as the size of a hole whose type
  isn't known, from any copy that can); a hole on the mask's chain stays labelled Tripwire. A hole of unknown size or life is used but its leg says so. Equal length
  prefers the chain's own route; a route that avoids filtered holes beats one that needs them.
- Destinations: a route through EVE-Scout or a Wanderer map that needs a filtered hole no longer beats a clean chain
  exit, and it judges chain holes with a fresher copy's state too
  (`theraRoute.freshenChain`).
- A Thera / Turnur hole EVE-Scout lists but Settings > Routes through rejects (ship size, hours left, hub off) isn't
  taken from a Wanderer map instead.
- The Favourites panel line and the route strip name each leg's source: Wanderer legs get a blue ring, "Wormhole
  (Wanderer: <map>)" in the tooltip, and the warp-to signature chip. "Set route in game" sets the gate waypoints as
  before; hole jumps are legs the pilot takes.
- Files: `wanderer/routes.php`, `wanderer/sync.php`, `wanderer/push.php`, `wanderer_sync.worker.php`,
  `public/route_graph.php`, `app/js/fork/route-sources.js`, `app/js/fork/thera-route.js`,
  `app/js/fork/favourites-panel.js`, `app/js/fork/favourites-route-strip.js`, `app/js/fork/mask-defaults.js`,
  `maskadmin/maskadmin.inc.php`, `app/css/fork/thera-route.css`, `public/fork/feature-catalog.json`.
- Tests: `wanderer/tests/wanderer_routes_test.php`, `app/js-test/fork/route-sources.test.js`.

Known limits: Wanderer gate and jump-bridge connections are not used; two different holes between the same two systems
count as one; the "Tripwire chain" box applies to Favourites routes (the Destinations window always uses the chain).
