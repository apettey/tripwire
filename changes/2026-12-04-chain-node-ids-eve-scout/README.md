# Chain map: EVE-Scout links no longer reuse node ids

**Date:** 2026-12-04

## Description

On a tab with EVE-Scout connections, an EVE-Scout link that duplicates a hole already on the mask (for example a
Thera hole you mapped yourself) still used up a node id. The next system's connections then reused an id already on
the map, so two systems shared one node and lines, rally connections, favourites routes and route-strip hole names
could point at the wrong system. Now only the EVE-Scout links that are drawn get an id.

## Before / After

| Before | After |
| --- | --- |
| ![before](before.png) | ![after](after.png) |

A Thera tab with EVE-Scout on (live EVE-Scout data, trimmed to three links so the map fits). The mask has Thera ->
Haras (also on EVE-Scout) and Haras -> Jita (sig named "Out"). Before, Jita got the same node id as GGMF-J and
vanished from the map; after, it hangs under Haras.

## Settings

No toggle, because this is a bug fix.

## Tip

No tip, because this is a bug fix.

## Change

`app/js/chain-map.js` `findLinks`: EVE-Scout (third-party supplier) nodes get their child id when they are added to the
chain, like the mask's own holes, instead of keeping the id the supplier handed out for every link it returned.
Regression test: `app/js-test/chain-node-ids.test.js` (loads `chain-map.js` and the real EVE-Scout supplier in a vm
sandbox).
