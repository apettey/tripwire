# Wanderer link: problem history and Discord alerts

**Date:** 2026-12-06

## Description

Each Wanderer link in Mask Admin > Wanderer now lists its recent problems: when, where from (import, sending to
Wanderer, live updates) and the error in plain words, with repeats grouped ("x12, first 3 h ago, last 2 min ago") and
when it worked again. A link that keeps failing posts once to the mask's Discord, and once when it recovers, so admins
hear about a broken token or a lapsed subscription without opening Mask Admin.

## Before / After

| Before | After |
| --- | --- |
| ![before](before.png) | ![after](after.png) |

Before: only the latest problem, and only on this page. After: the link's recent problems and recoveries under its
status, and "Discord alerts" saying where they go and that the outage was posted.

![The link form's Discord tick](after-form.png)

Change... has the tick "Post when this map stops syncing, and when it works again" (on by default). Without Discord on
the mask, the row says why there are no alerts instead. Taken on the dev stack against the fake Wanderer and the fake
Discord.

## Settings

No per-user toggle: the history is only on the mask admins' Wanderer page, and the alerts are a mask-wide setting per
link in Mask Admin > Wanderer > Change... (on by default when the mask has a Discord webhook; off and explained when it
has none), as AGENTS.md asks for settings shared by everyone on a mask.

## Tip

No new tip: the existing Mask Admin > Wanderer tip leads to the same page, where the history shows under each link.

## Change

- Table `fork_wanderer_history` (created on first use; DDL in `wanderer/wanderer.inc.php`, reference copy in
  `docker/sql/wanderer.sql`): one row per problem (source run / live, direction import / send, the error, repeats,
  first and last time) or recovery; the newest 10 per link. `wanderer/history.php` records them: a failed run
  (`wanderer_record_failure`, which `sync.php`, `push.php` and `both.php` call), a run that works with one half's problem
  (changes Wanderer refused; both ways: the sending half failing), a run that works after problems (a recovery, from
  when they began) and the event stream's refusals and reconnects (`wanderer_sync.worker.php`, where it sets the stream
  status; a map or server without live updates is not a problem). Disconnect, or pointing a link at another map or
  direction, deletes its rows.
- `fork_wanderer_maps` gets `alertDiscord` (on by default), `alertWebhookID` (0: the mask's first working webhook) and
  `alertedAt` (the outage was posted), added to existing tables on first use like the earlier columns
  (`WANDERER_COLUMNS`).
- Discord: an outage is the run problems in the history since the last recovery (failed runs, and runs that worked with
  one half's problem, e.g. a both-ways token that may read but not write). After 3 such runs over at least 5 minutes,
  one `wandererDown` message through the Discord outbox and sender (mask, map, direction, the runs, "failing" or "has
  problems", last error; no pings; addresses, host names, IP addresses and the token are cut from the error and the map's name); `alertedAt` is set in the same
  transaction, so an outage is posted once. The first run without a problem posts one `wandererUp` ("works again, after
  25 min of problems", timed from the outage's first problem), only after a `wandererDown`. Text in
  `discord/wanderer_alert.php`. Only for masks that can have Discord notifications and have a webhook that works.
- Mask Admin > Wanderer (`public/wanderer.php`, `app/js/fork/wanderer-sync.js` / `.css`): the history under each
  link's status, a "Discord alerts" row, and the tick (with a webhook choice when the mask has several) in the link form.
  Mask admins only, as the rest of the page; the tick and the webhooks only for the corporation's Tripwire admins (as
  Mask Admin > Discord): a granted mask admin sees whether alerts are on, and a link they add (or point at another map or direction) has
  them off.
- Usage: `wandererSync.alerts_on` (an existing link's alerts turned on) and the event `alerts_off` (a new link saved
  unticked, or an existing link's alerts turned off); a new link left on the default sends neither.
- Tests: `wanderer/tests/wanderer_alerts_test.php` (pure helpers; history from real runs, grouping, recovery, pruning,
  live updates, both ways and push; the threshold, one alert per outage, runs with one half's problem counting, the
  recovery message, unticked, no webhook, a private mask, a link that is gone; no token or address in a message; the new
  columns); mocha for the page.
- Checked on the dev stack (fake Wanderer and fake Discord): the both-ways dev link with the fake map answering 401 had
  5 failed runs grouped as one "x5" row (and the live updates' "token rejected" as its own), one "failing" message in the
  fake Discord after 5 minutes and none for the later failed runs; with the map answering again, Sync now added "Working
  again, after 7 min of problems" and posted one "works again" message. Unticking and ticking the alert in Change... sent
  `alerts_off` / `alerts_on`. The Discord sender renders the new kinds only after it restarts (a new image does).
- Known limit: the alert check runs when a run ends with a problem (failed, or one half's error), so with long
  backoffs (up to 30 minutes) the alert can come up to one backoff after the 5 minutes.
- Known limit: an outage posted before an admin disconnects the link or points it at another map gets no recovery
  message.
- Known limit: the alert counts problem rows' repeats, so a run with a problem in both halves (import and send) counts
  twice; the 5 minutes still apply.
- Known limit: the history keeps the last 10 rows plus the open outage's first problem (its start), so an outage with
  many different errors counts the runs of the rows still there (the alert can come a run or two later).
- Known limit: no automated test of the Mask Admin save (no endpoint tests exist for `public/wanderer.php`); checked on
  the dev stack instead, including a link whose picked webhook was deleted still saving.
