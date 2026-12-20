# Favourites: right-click menu

**Date:** 2026-12-20

## Description

User feedback: right-clicking a system in the Favourites panel now opens a menu like the chain map's, with Set Destination,
Add Waypoint, the same two for all tracked characters, and Copy "<system>". Setting a destination no longer needs a trip
to the chain map or the command palette.

## Before / After

| Before | After |
| --- | --- |
| ![before](before.png) | ![after](after.png) |

## Settings

Toggle: Settings > Routes & Navigation > "Right-click a favourite to set your destination in game" (on by default,
`options.favouritesMenu.enabled`, missing = on). It replaces the browser's own right-click menu on favourites (e.g. "Open
link in new tab"), so someone could prefer it off; off, the browser's menu shows again. Also on the Mask Admin defaults
allow-list (`maskadmin/maskadmin.inc.php`, `app/js/fork/mask-defaults.js`) like the other Settings keys.

Tip: yes, it is reached only by right-click. One beacon (`favouritesMenu.rightClick`) on a k-space favourite on the
`idle` trigger (4th time while the panel shows one and the menu is on); "Show me" opens the menu on that row.

## Change

- New `app/js/fork/favourites-context-menu.js` (+ `app/css/fork/favourites-context-menu.css`): the jquery-ui-contextmenu
  plugin bound on the document with a delegate on `#favouritesWidget li.fav-row`, so it survives row rebuilds and the panel
  being switched off and on; its own `#favouritesMenu` element (no template change).
- Destination entries call `tripwire.esi.setDestination` and are disabled, as on the chain map, for wormhole systems and
  when the active tracked character has no ESI entry (the reason shows as a tooltip). One notice reports the result
  (green, or which characters failed).
- Feature catalog entry `favouritesMenu` (uses: menu_opened, set_destination, add_waypoint, copied); mocha tests in
  `app/js-test/fork/favourites-context-menu.test.js`.
- No upstream file or template changed; the only edits to existing files are the new key on the Mask Admin defaults
  allow-lists and the catalog entry.
