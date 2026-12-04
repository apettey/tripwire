# Favourites: jump markers name the hole

**Date:** 2026-12-04

## Description

Hovering a wormhole jump marker on a Favourites row named the system only by its J-code ("→ J160650"), not by the
hole name the chain map shows for it (e.g. "ABC"), so it was hard to match the route to the map. The tooltip now leads
with the chain map's name and keeps the J-code after it.

## Before / After

| Before | After |
| --- | --- |
| ![before](before.png) | ![after](after.png) |

(The hovered marker's tooltip is drawn into the screenshot.)

## Settings

No toggle: it fixes the tooltip text of an existing marker.

## Tip

No tip: the markers are visible on every Favourites row.

## Change

- `favouritesRouteStrip.lineNodeName(rows, line, toID)`: the name of the chain node a wormhole jump arrives at (its
  row's last `pathHome` signature name, as the map labels it); none for the top of the chain, unnamed holes and
  calculated route nodes.
- Wormhole marker tooltips: "Wormhole N062 → A (J160650) C3" instead of "Wormhole N062 → J160650 C3". Holes without a
  name, gates and EVE-Scout hops are unchanged. Also shows in the "…+N more jumps" list.
- With Settings > Chain Map set to keep signature names off the map ("Don't put it on the map"), the tooltip
  keeps the J-code only, like the map.
