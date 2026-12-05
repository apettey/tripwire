# Wanderer sync: Test connection answers with the reason, not a 502

**Date:** 2026-12-05

## Description

Mask Admin > Wanderer > Test connection answered HTTP 502 whenever Wanderer refused the request (no subscription, bad
token, map not found). That looked like Tripwire itself was down: "502 Bad Gateway" in the browser console and, in
production, to the proxy in front of Tripwire. It now answers 200 with the reason, and a 401 for a map without a
subscription says so plainly.

## Before / After

| Before | After |
| --- | --- |
| ![before](before.png) | ![after](after.png) |

Before: the same reason in the tab, but the request failed with 502. After: a normal answer, and the 401 message asks
whether the map has an active subscription (also in the status table's Problem row, which the worker fills).

## Settings

No toggle, because this is a bug fix to an error message.

## Tip

No tip: nothing new to find.

## Change

- `public/wanderer.php` mode `test`: always 200 with `{test: {ok, ...}}`; a refusal is `{test: {ok: false, error}}`.
- `app/js/fork/wanderer-sync.js`: `testMessage()` turns that into the success or error line (mocha test added).
- `wanderer/http.php`: 401 "map subscription not active" now reads "Wanderer returned 401: are you sure the map has
  an active subscription? Wanderer opens the API only for maps with an active subscription".
- Checked through nginx/php-fpm against wanderer.ltd with a map without a subscription: 200 and that message.
