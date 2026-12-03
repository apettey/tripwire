# Favourites: routes start at the selected system

**Date:** 2026-12-03

## Description

The Favourites panel worked out every route from the tracked character's last known system, so clicking another
system on the chain map didn't change the jumps shown. Routes now start at the system selected on the chain map
(the one being viewed), and only fall back to the tracked character when no system is selected.

## Before / After

| Before | After |
| --- | --- |
| ![before](before.png) | ![after](after.png) |

## Settings

No toggle: this is a fix to where the panel's routes start, not a new behaviour someone would switch off.

## Tip

No tip: the panel is visible and its header names the system the routes start from.

## Change

- `favouritesPanel.origin` prefers the viewed system over the tracked character, in compact and classic rows.
- The header says "from <system>" (selected system) or "from <system> (you)" (tracked fallback); row tooltips say
  where the route starts.
- Set destination in game still sends the character's own gate route: when the selected system is the favourite
  itself or off the chain, it routes from the character's location instead of being disabled.
