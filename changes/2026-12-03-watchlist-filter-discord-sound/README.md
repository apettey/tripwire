# Watchlist filters: Ping Discord and Play sound ticks

**Date:** 2026-12-03

## Description

Each watchlist filter now has two ticks in its editor, **Ping Discord** and **Play sound** (both on by default), so a
mask's admins can keep a filter out of the Discord "Watchlist match" posts or stop it playing the sound in Tripwire,
for everyone on the mask. The panel and Mask Admin rows show "no Discord" / "no sound" when a tick is off.

## Before / After

| Before | After |
| --- | --- |
| ![before](before.jpg) | ![after](after.jpg) |

## Settings

No Settings toggle: the two ticks are the setting, mask-wide, in the filter editor (Mask Admin > Watchlist or the
Watchlist panel). Each member's own Settings > Kills & Intel > Watchlist sound setting still applies on top.

No feature tip: the ticks are visible in the filter editor and the row badges show their state.

## Change

- Filters (`fork_watchlist.filters`, JSON) gain `discord` and `sound` booleans; a missing key means on, so existing
  filters behave as before. Normalised the same way in PHP (`watchlist_normalise_filter`, `watchlist_validate_filter`,
  `watchlist_public_filters`) and JS (`normaliseFilter`, `fromForm`, `toForm`); shared cases in
  `watchlist/tests/cases.json`.
- Discord: `discord_watchlist_usable` leaves out filters with `discord` false, like paused ones (their baseline and
  seen records are dropped). Turning the tick back on is a save, which moves `updatedAt` (and there is no baseline row
  left), so the next poll re-baselines silently: nothing already on the chain is posted.
- Sound: a batch of new matches plays the Watchlist sound only if at least one of their filters has `sound` on
  (`watchlist.playsSound`) and the member's own sound setting is on. A filter's desktop notification is sent with
  `silent: true` when its `sound` is off or the member's own Watchlist sound is off (`watchlist.desktopSilent`) (`forkDesktopNotify.watchlistNote(..., silent)`; other notifications are
  unchanged). Pop-ups and map marks are unchanged.
- Filters with a jump limit (from you / from home) are never posted to Discord, so the editor disables the Ping
  Discord tick (with a tooltip) while a jump field is filled, keeping its stored value, and their rows never show
  "no Discord".
