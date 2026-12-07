# Loops as rings in every layout, and the Graph chain layout

**Date:** 2026-12-07

## Description

A loop is two ways to the same system. The chain layouts drew the second way as a small round copy of the system, cut
off from it and without its hole name. Now every layout (Radial, New Org Chart top and side, the legacy org chart and
the new Graph layout) draws every system once, joins the hole that closes a loop to it, shades each loop as a ring with
a "Loop · N holes" chip and, when you hover a system on a loop, lights its shortest way home and compares the ways
("Home via DEA: 3 jumps · via AAABCA: 6 jumps"). Settings > Chain Map > "Draw loops as rings" (on by default) brings
the round copies back. The new renderer "Graph (loops as rings)" (Settings > Chain Map > Chain Renderer) lays the chain
out in layers by hole names and always draws rings.

## Every layout (`layouts/`)

`layouts/<layout>-<scenario>-<before|after>.png`, layout = `radial`, `orgChartTop`, `orgChartSide`, `orgChart` (legacy
Google org chart), `graph`; before = "Draw loops as rings" off, after = on. Scenarios b and f have both, a c d e an
after; `layouts/<layout>-hover.png` is hovering DEA in scenario b. The Graph layout ignores the setting (its before and
after are the same).

| Layout | b) before | b) after | f) before | f) after |
| --- | --- | --- | --- | --- |
| Radial | ![](layouts/radial-b-before.png) | ![](layouts/radial-b-after.png) | ![](layouts/radial-f-before.png) | ![](layouts/radial-f-after.png) |
| New Org Chart (top) | ![](layouts/orgChartTop-b-before.png) | ![](layouts/orgChartTop-b-after.png) | ![](layouts/orgChartTop-f-before.png) | ![](layouts/orgChartTop-f-after.png) |
| New Org Chart (side) | ![](layouts/orgChartSide-b-before.png) | ![](layouts/orgChartSide-b-after.png) | ![](layouts/orgChartSide-f-before.png) | ![](layouts/orgChartSide-f-after.png) |
| Org chart (legacy) | ![](layouts/orgChart-b-before.png) | ![](layouts/orgChart-b-after.png) | ![](layouts/orgChart-f-before.png) | ![](layouts/orgChart-f-after.png) |
| Graph | ![](layouts/graph-b-before.png) | ![](layouts/graph-b-after.png) | ![](layouts/graph-f-before.png) | ![](layouts/graph-f-after.png) |

| Layout | a | c | d | e | hover |
| --- | --- | --- | --- | --- | --- |
| Radial | ![](layouts/radial-a-after.png) | ![](layouts/radial-c-after.png) | ![](layouts/radial-d-after.png) | ![](layouts/radial-e-after.png) | ![](layouts/radial-hover.png) |
| New Org Chart (top) | ![](layouts/orgChartTop-a-after.png) | ![](layouts/orgChartTop-c-after.png) | ![](layouts/orgChartTop-d-after.png) | ![](layouts/orgChartTop-e-after.png) | ![](layouts/orgChartTop-hover.png) |
| New Org Chart (side) | ![](layouts/orgChartSide-a-after.png) | ![](layouts/orgChartSide-c-after.png) | ![](layouts/orgChartSide-d-after.png) | ![](layouts/orgChartSide-e-after.png) | ![](layouts/orgChartSide-hover.png) |
| Org chart (legacy) | ![](layouts/orgChart-a-after.png) | ![](layouts/orgChart-c-after.png) | ![](layouts/orgChart-d-after.png) | ![](layouts/orgChart-e-after.png) | ![](layouts/orgChart-hover.png) |
| Graph | ![](layouts/graph-a-after.png) | ![](layouts/graph-c-after.png) | ![](layouts/graph-d-after.png) | ![](layouts/graph-e-after.png) | ![](layouts/graph-hover.png) |

How each layout draws a loop hole: Radial bows it outwards across the rings the short way round; New Org Chart top an
S between layers (bends halfway, where the tree's own lines bend at their ends) or an arc under a layer; side the same
turned sideways; a loop hole beside a tree hole between the same two systems is pushed aside. The legacy org chart
(Google's HTML table) keeps its layout and its rows (it collapses by row index): the round copy is made invisible (its
cell stays, so the gap stays) with its connector line, and the loop hole, rings, chips and hover are drawn on a canvas
over the chart from the node divs' places, redrawn after each draw, collapse and window resize. Limits there:
- each system stays where chain.nodes() first found it, under that row's hole and showing that hole (it may be the
  unnamed side, e.g. "K162" under DEA's system, rather than the named AAABC); the loop rows' holes become its "also"
  names, so every node's name and ids belong to the connector Google draws above it;
- the hidden round copy's cell stays, so a gap stays where it was; gate routes Google draws under a round copy are
  hidden with it, but the stub of line below the empty cell may stay;
- the loop hole's size tag, preserve-mass and rolling markers sit side by side at the middle of its curve on the layer
  (not beside it as on the table's own lines); right-click its "also" name for Mass, Ping and Rolling;
- lines on the canvas (loop hole, lit way home) are straight between node centres;
- Google's own collapse is used (not the reachability rule below).

Rings change nothing on a chain without a loop: every layout then gets chain.nodes' rows exactly. A system that is
the home of another chain in the tab (a tab of several systems, the k-space overview) is never merged into: it is drawn
as chain.nodes() draws it. In every tree layout, a hole joining the chains of two home systems that isn't in the tree
keeps its own row as before (round when chain.nodes() made it a loop row; each home is its own map there), and the Map
key's round Loop entry shows while a round one is on the map; the Graph layout draws such chains as one map.

## The Graph layout (first version)

### Before / After

| Before | After |
| --- | --- |
| ![before](before.png) | ![after](after.png) |

Scenario b of the seed below: the holes DEA (3 holes from home) and AAABCA (6 holes from home, named in AAABC's
system) lead into the same system. Before: "New Org Chart (System at top)"; a system reached the second time is a round
node, joined to nothing. After: the Graph layout: one 9-hole ring through home, the system shown once as "DEA" with
"also AAABCA" under it.

Hovering DEA lights its way home and says which way is shorter ("Home via DEA: 3 jumps · via AAABCA: 6 jumps"):

![hover](hover-after.png)

| Scenario | Before (New Org Chart) | After (Graph) |
| --- | --- | --- |
| a) short loop next to home: A, AB and back home via C | ![](scenario-a-before.png) | ![](scenario-a-after.png) |
| b) AAABCA and DEA reach the same system (9 holes) | ![](before.png) | ![](after.png) |
| c) a loop deep in one branch, not through home (BCAD / BCBA) | ![](scenario-c-before.png) | ![](scenario-c-after.png) |
| d) through k-space: two holes into one high-sec and two into one low-sec system | ![](scenario-d-before.png) | ![](scenario-d-after.png) |
| e) two holes between the same two systems (next to home, and an EOL one deeper in) | ![](scenario-e-before.png) | ![](scenario-e-after.png) |
| f) 78 systems, five overlapping loops, EOL / crit / destab / frigate loop holes | ![](scenario-f-before.png) | ![](scenario-f-after.png) |

The tip (`loopRings.hover`) on a system on a ring: ![tip](tip.png)

Dev data: `docker compose -f docker-compose.dev.yml exec -T app php /opt/app/docker/dev/seed-loop-chains.php` seeds the
six chains (44-78 systems each, hierarchical hole names) into the dev mask and prints their chain tabs as JSON;
`--clear` removes them.

## Settings

Yes: Settings > Chain Map > "Draw loops as rings" (`options.loopRings.enabled`, missing = on). Off = the round copies,
as before, in Radial, both New Org Charts and the legacy org chart. The Graph layout always draws rings. The Map key's
"Loop ring" and "Shortest way home" entries show whenever rings are drawn, the round "Loop" entry only when they aren't.

## Tip

Yes, one, changed: the first version's tip pointed users with a loop to the Graph layout; rings are now on in every
layout, so that tip is gone. The new tip (`loopRings.hover`, trigger `chain.loop` when a chain with a loop is drawn
with rings) points at a system on a ring and says to hover it for the shortest way home: hovering is easy to miss.
It names the catalog feature `loopRings` (use: `hover`), added with the PR's What's New entry, as is `graphLayout`.

## Change

- `app/js/fork/loop-rings.js` (new): the setting, Map key entries, tip, and the loop drawing shared by every layout
  (tested in `app/js-test/fork/loop-rings.test.js`). `forLayout` runs chainGraph (below) before a tree layout and gives
  it one row per shown system, re-parented to the tree of hole names (a row's id is the row of the hole it hangs from,
  so size tags, preserve mass and rolling find that hole), plus the holes closing loops. `mapFor` / `fillRings` /
  `finishMap` draw them on each of the base renderer's maps: the loop holes go through the renderer's own
  `drawConnection` (a `loopCurve` on the connection object; size tags, preserve mass, rolling, life states, watchlist
  and line styles work on them as on any connection), the ring is traced along the drawn connections, the chips avoid
  nodes and tags, and an overlay canvas carries the hover. The Graph layout uses the same chips, ring fill and hover.
- `app/js/chain-map-renderer-base.js`: calls those hooks (no change with rings off); `loopCurve` per layout in
  `-radial.js` and `-orgchart-side.js`; each layout's `drawConnection` draws a `loopCurve` connection first.
- `app/js/chain-map-renderer-orgchart.js`: the legacy org chart hooks (`forOrgChart`, `paintOrgChart`).
- `app/css/fork/loop-rings.css` (new): the legacy org chart layer.
- Review round 2: a collapsed system reached over a hole named only on its own side stays shown (so it can be
  expanded); a node's `data-inSigid` is always the hole's signature in the parent system (the return signature check
  reads it so); a node hung from a hole against its row follows Settings > Chain Map's node reference and name location;
  chain modifiers (`eol-chain` etc.) follow the drawn tree; the legacy org chart keeps each row's own hole; hover
  handlers no longer pile up on the legacy chart and its resize repaint waits 150 ms; the setting can be a mask default
  (Mask Admin); the tip fires whenever a ring is drawn, a loop through home included.
- Review round 3: a system hung from another hole shows that hole's own modifier classes (eol, critical, destab, frig,
  jm-*) on its box; a hole between two homes' chains keeps its own row whatever kind of row it is; the Graph
  layout reads the signatures with their ID and type (loopRings.holeSides); the legacy chart puts the loop hole's
  markers on its layer and hides gate routes under a hidden copy; the Map key keeps the round Loop entry while a round
  copy is drawn.
- Review round 4: rings on change nothing on a chain without loops. A system drawn under its row's parent over its
  row's hole keeps its row's markup exactly (only an "also" line is added, and "-chain" classes follow the drawn tree);
  only a system hung from another hole is edited, in place: over a loop row it takes that row's hole classes, lines and
  ids; otherwise only the text inside the type and system links is replaced (region tags, high-sec labels and other
  tags after them stay). Broken-hole dimming and Restore tags go with their hole (onto the "also" element when that
  hole is drawn as one). The Graph layout falls back to the default drawing on an error, and the rolling calculator's
  tip no longer anchors on a hidden round copy.
- Review round 5: with no loop to merge, the layouts get chain.nodes' rows exactly (forLayout / forOrgChart return
  null). Chain modifiers are only upstream's own (eol, critical, destab, frig, jm-*); other features' line classes
  (life states, watchlist, routes, broken holes) stay on their hole and are never passed down. A collapsed system's
  direct neighbours stay as rows for the tree layouts to build and hide, as before. A re-hung node leaves a label another
  feature put in its type link alone, and Wanderer badges go with their hole like Restore tags. No row is merged into
  another chain's home, and no drawn nodes share an element id.
- Review round 6: a system drawn over a loop row keeps its own system classes (e.g. the favourites panel's, which only
  its first row has) and takes only the hole's classes from that row. When a system's own row lies between two homes'
  chains and the system is drawn in the other chain, that row is drawn as a round copy with its own element id. The
  Graph layout no longer reorders a component's homes, or a system with more than 12 neighbours, and stops reordering
  after 4000 tries or 50 ms per component (a tab of 60 homes took seconds per redraw).
- Review round 7: when the Graph layout fails, the chain is drawn as Org Chart (Top) by a renderer of its own (the
  fallback used to throw too and leave the map blank). In the tree layouts a system's way home stays within its own
  home's map, never over the hole to another home that is drawn there only as a round copy. A seeded test runs 300
  random chains with 1-3 homes through a copy of chain.nodes() and checks the rows the tree layouts get.
- Review round 8: with several maps (a tab of several homes, or Graph components), each map keeps the hover of its own
  loop systems and lights and clears only its own systems; before, the last map set up took the hover of all of them.

- `app/js/fork/chain-map-renderer-graph.js` (new): `chainGraph`, the pure logic (tested in
  `app/js-test/fork/chain-map-renderer-graph.test.js`), and `ChainMapRendererGraph`, the renderer.
  - **Merging loops.** The rows chain.nodes() makes are breadth first, so the first row of a system has the fewest holes
    from home. A later row of the same real system (numeric system ID; not a gate route, EVE-Scout node, route
    destination or an unknown "|random" far side) is merged into it: its hole becomes an extra connection and its
    children move over (a duplicate gate route is dropped).
  - **Hole names decide the tree.** A hole points the way it is named: the fork's hole naming puts the name of the
    hole into a system on the signature in the system before it, so a hole named only on its far side is turned round
    (chain.nodes() walks holes both ways and would otherwise show "K162"). Each system hangs from the system before it
    by those names (breadth first from home), so the system reached by two named holes is the one shown once with the
    other name: "DEA" with "also AAABCA". Each "also" name is its own element carrying that hole's ids
    (`data-sigid`, `data-inSigid`) and signature link, so right-click (Mass, Ping, Preserve mass, Rolling) and the
    Signature dialog work on the hole that closes the loop. A hole named on neither side goes by its type.
  - **Collapse.** What is still reachable from home without going past a collapsed system stays; the holes leaving a
    collapsed system are not drawn.
  - **Layout.** Layer = holes from home in that tree. Each system's children
    sit under it as a group (tidy tree with subtree contours, measured node sizes, Settings node spacing), so those
    holes never cross; the groups holding one end of a loop hole are sifted (each tried at every place among its
    siblings, a few sweeps) to the order with the fewest crossings, then the shortest loop holes. Deterministic, so the
    map doesn't move between refreshes.
  - **Rings.** Every hole off the ways home closes a loop: the ways home of its two ends up to where they meet, plus
    the hole. Each is filled with its own faint tint behind the connections, with a chip near its centre, clear of
    nodes, connection tags and other chips. Holes within one layer are drawn as an arc under it; holes between the same
    two systems are spread apart.
  - **Way home.** Hovering a system on a loop draws its fewest-jumps way home (which may go round the loop the other
    way from the tree) in blue on an overlay canvas (colour and width from the
    `.temp.graph-home-path` CSS class) and shows the ways home, shortest first.
  - **Renderer contract** as chain-map-renderer-base.js (same node markup in `.node-wrapper`, double-click / context menu
    collapse, several homes as separate maps, scroll kept between redraws, centred on home for a new chain). Each hole
    is drawn through `drawConnection(ctx, node)` with the base renderer's node shape, so size tags, preserve mass and
    rolling markers sit on its connections, loop holes included; life states, watchlist and mass / EOL / frigate line
    styles come from the line classes as in the other canvas layouts.
- `app/js/chain-map.js`: `chain.registerRenderer(name, renderer)` for renderers in fork files. A saved renderer that
  registers after the chain was built takes over at once (redrawn if the map is loaded); an unknown renderer name
  falls back to radial instead of throwing.
- `app/js/global-hooks.js`, `preserve-mass.js`, `rolling.js`, `rolling-guide.js`, `rolling-calculator.js`: the chain
  menu also opens on an "also" hole name and acts on that hole.
- Map key: the round "Loop" entry shows only when loops are not drawn as rings.
- `tripwire.php`: the option in Settings > Chain Map > Chain Renderer.
- `app/css/fork/chain-map-renderer-graph.css` (new): also line, chips, way home, Map key sample.
- Map key: "Loop ring" and "Shortest way home" entries (shown whenever rings are drawn; registered in loop-rings.js).
- `app/js/fork/hints.js`: new event `chain.loop`.
- `docker/dev/seed-loop-chains.php` (new): the dev data above.
