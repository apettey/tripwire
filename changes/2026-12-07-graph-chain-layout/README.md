# Graph chain layout (loops as rings)

**Date:** 2026-12-07

## Description

A new chain map layout, Settings > Chain Map > Chain Renderer > "Graph (loops as rings)". The other layouts draw a
chain as a tree, so a loop (two ways to the same system) shows as a small round copy of the system, cut off from it and
without its hole name. The Graph layout draws every system once, joins the hole that closes a loop to it, shades each
loop as a ring with a "Loop · N holes" chip and, when you hover a system on a loop, lights its shortest way home.

## Before / After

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

The tip, on another layout when a chain has a loop: ![tip](tip.png)

Dev data: `docker compose -f docker-compose.dev.yml exec -T app php /opt/app/docker/dev/seed-loop-chains.php` seeds the
six chains (44-78 systems each, hierarchical hole names) into the dev mask and prints their chain tabs as JSON;
`--clear` removes them.

## Settings

No extra toggle: the layout is a choice of Settings > Chain Map > Chain Renderer, off until a user picks it, and the
default renderer is unchanged.

## Tip

Yes, one: the layout is easy to miss in Settings and only matters when a chain has a loop. When a chain with a loop is
drawn by another layout, a callout on the round loop node points to the setting (`graphLayout.loop`, trigger
`chain.loop`, a new hints event). It names the catalog feature `graphLayout`, which is added with the PR's
What's New entry.

## Change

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
- Map key: the round "Loop" entry is hidden when the Graph layout is in use.
- `tripwire.php`: the option in Settings > Chain Map > Chain Renderer.
- `app/css/fork/chain-map-renderer-graph.css` (new): also line, chips, way home, Map key sample.
- Map key: "Loop ring" and "Shortest way home" entries (shown when the Graph layout is in use).
- `app/js/fork/hints.js`: new event `chain.loop`.
- `docker/dev/seed-loop-chains.php` (new): the dev data above.
