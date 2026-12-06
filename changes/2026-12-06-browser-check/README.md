# Check my browser: warnings when the browser blocks or pauses tracking

**Date:** 2026-12-06

## Description

A tracked pilot's location reached the server but his wormhole jumps were never auto-mapped, and Tripwire said nothing.
Ad blockers and antivirus web protection (ESET, Avast, Kaspersky, uBlock...) block or change requests and scripts, and
browsers put background tabs to sleep. Tripwire now warns once per problem when that happens, and Settings > General /
Ctrl+K "Check my browser" runs a checklist with a report to send to an admin.

## Before / After

| Before | After |
| --- | --- |
| ![before](before.png) | ![after](after.png) |

The dialog with problems found (Google Charts and refresh.php blocked, ESI location failing, Auto-Mapper off, a pause),
and the pop-ups (the "Part of Tripwire didn't load" one with the legacy org-chart layout in use):

![dialog](dialog.png)

![notices](notices.jpg)

![Auto-Mapper off](notice-automapper-off.png)

## Settings

Toggle: Settings > General > Browser check > "Warn when the browser blocks or pauses what tracking needs" (on by
default, `options.browserCheck.enabled`). The Check my browser button always works. Not a mask default (each user's own
browser).

Tip: none. The check has a visible button and command, and the warnings are themselves the hint.

## Change

- New `app/js/fork/browser-check.js` / `app/css/fork/browser-check.css` (tests: `app/js-test/fork/browser-check.test.js`).
- Warnings (one pop-up per kind per session, each with Details opening the check): requests to Tripwire's own `.php`
  endpoints or ESI's character location/ship/online that fail before reaching a server (status 0) or come back changed
  (parse error), 3 in a row within 2 minutes while the browser is online and another endpoint answers after the
  failures began (so a network drop or server restart isn't blamed on a blocker); ESI not while ESI's own status poll
  answers with an HTTP error (ESI down; a status 0 there doesn't suppress it, as a blocked esi.evetech.net host fails
  the status poll the same way), worded "ESI is down, or blocked" in yellow;
  the app's own scripts missing, or Google Charts missing when the map layout in use needs it (Charts alone only costs
  the activity graph: a checklist warning, no pop-up); the page paused (timer gap over 30 s while visible, over 2 min
  after being hidden, `freeze`/`resume`, `document.wasDiscarded`) while a character is tracked, worded neutrally
  ("the computer or browser was asleep") unless the tab was hidden or frozen, and no pop-up for gaps over an hour; a
  mappable wormhole jump while the Auto-Mapper is off ("Turn it on" button). When upstream's own "Error syncing with server" (refresh.php) or "ESI
  Connection Failed" pop-up is up, the reason is added to it instead of a second pop-up. Usage statistics being blocked is only ever shown as info.
- Check my browser rows: scripts, Tripwire server (last sync, failures), usage statistics (info), ESI (`/status/`
  reachable, active character's last location answer, token stopped by esi-backoff), Auto-Mapper (button, tracked
  character, last jump and what the Auto-Mapper did with it), tab sleeping, ad blocker / injected scripts. Copy report
  gives plain text without tokens or URLs with queries.
- `automapper.js`: every return records its outcome in `automapState.last` (`off`, `gate`, `docked`, `new-hole`...),
  one-line changes at each return.
- Fix: a blocked `www.gstatic.com` (Google Charts) threw in `activity-graph.js` at load and stopped the rest of the app
  bundle, including every fork file the Auto-Mapper needs (`automapperRejump`), while ESI location polling and the
  server's tracking row still worked: exactly the "location updates but jumps aren't mapped" symptom. The activity graph
  (no endless 500 ms retry either) and the legacy org-chart map (switching to and from it) now skip Google Charts when
  it is missing, and `tripwire.php` guards `google.charts.load(...)`.
- `tripwire.php`: a small inline listener records scripts/styles that fail to load (`window.twLoadErrors`), and a plain
  banner appears if the app bundle didn't start at all (10 s after load). `passiveHit()` only calls `ga` when it is a
  function (the fork's analytics.inc.php always defines it; this keeps it safe without that file).
- No new hosts: the check asks ESI `/status/` (already used) and `fork_events.php?mode=get` (read only).
- Analytics: catalog entry `browserCheck` (use: command, opened, copied, automapper_on; events: notice, notice_details).
