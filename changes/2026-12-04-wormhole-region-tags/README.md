# Wormhole region tags

**Date:** 2026-12-04

## Description

Every wormhole system on the chain map now shows its region code (R04, R10...) after its name, not only home and
the systems in home's region. Other regions get a neutral grey tag so home's coloured group still stands out;
hovering any tag highlights every tag of that region and its tooltip names the region.

## Before / After

| Before | After |
| --- | --- |
| ![before](before.png) | ![after](after.png) |

Hovering a tag lights up its region (both R10 tags) and names it: ![hover](hover.png)

Settings row: ![settings](settings.png)

## Settings

Toggle: Settings > Map Markers > Wormhole regions (on by default), right after Home region; stored in
`options.wormholeRegion.enabled`, Reset deletes the key. Mask admins can make it a mask default (added to the
mask-defaults allow-list). With Home region off, every wormhole system gets the neutral tag; with Wormhole regions
off, the map looks exactly as before.

Tip: none. The tag is visible on the map whenever it applies, and the Map key has an entry for it.

## Change

- `app/js/fork/home-region.js`: the same `chain.nodes` pass now also tags every other J-space system (class and
  region) with a neutral tag (`home-region-other`, tooltip "<region> · wormhole region · N systems on the chain");
  K-space, unknown systems and destination nodes are skipped, a node never gets two tags. Every tag carries
  `data-region`; hover lights the tags of that region (`home-region-lit`) instead of every tag on the map.
- `app/css/fork/home-region.css`: grey neutral tag; the hover rule now uses the per-region class.
- Map key entry, feature catalog entry (`wormholeRegion`, usage counted from its tags being on screen; the
  `homeRegion` exposure selector now leaves the neutral tags out), mask-defaults allow-list (JS and PHP), tests.
