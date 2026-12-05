# Wanderer map sync

**Date:** 2026-12-04

## Description

A mask admin can link the mask to a [Wanderer](https://wanderer.ltd) map (wanderer.ltd or self-hosted) in Mask Admin >
Wanderer, and Tripwire keeps the mask's chain in step with it on the server, one way (Wanderer -> Tripwire): holes,
signatures, structures and system notes. Corps that map in Wanderer get their chain in Tripwire without pasting twice;
everything that came from Wanderer is marked W, as EVE-Scout's Thera holes are marked.

## Before / After

| Before | After |
| --- | --- |
| ![Mask Admin before](before.png) | ![Mask Admin > Wanderer: status panel and link form](after.jpg) |
| ![Chain before: a native combat site and a bare automapper hole](before-chain.jpg) | ![Chain after: holes, signatures and the system note from Wanderer, marked W](after-chain.jpg) |

Close-ups: the signature list (the Tripwire-native QQQ-111 has no W; DEF-456 is the automapper hole the sync adopted
and filled in) ![signature list](after-signatures.png), the chain map ![chain map](after-map.png) and the Edit
Signature dialog ![edit dialog](after-dialog.png). Expiry from Wanderer: ABC-123's hole was set EOL in Wanderer and shows
under 1 h ![signature list with Wanderer life](after-expiry.png).

## Settings

- Mask-wide: Mask Admin > Wanderer, "Keep this mask's map in step with Wanderer" (on when a map is linked) and
  "Use live updates when available" (on). It is a mask setting, so it lives in Mask Admin, not Settings.
- Per user: Settings > Map Markers > Wanderer source marks (`options.wanderer.marks.enabled`, on by default; mask
  admins can set it in the mask defaults) hides the W marks. The synced data itself stays.

## Tip

One tip for mask admins (`wandererSync.maskAdmin`): when Mask Admin opens, a callout on the Wanderer menu item. The
feature lives only in Mask Admin, so it is easy to miss.

## Change

- **Server.** `wanderer_sync.worker.php` (supervisord `wanderer-sync`) is the only thing that reads Wanderer. Per mask:
  an event stream (SSE) when the map has one: any event schedules a snapshot 5 s later, plus a full snapshot every
  15 min, resume after the last event id, reconnect with backoff; otherwise polling every 1 / 2 / 5 / 10 / 15 min.
  "Sync now" runs within 2 s. A run reads `/systems` (with connections), `/signatures`, `/structures` and reconciles
  them with what the last run stored (`fork_wanderer_objects`: Wanderer id -> Tripwire rows, state per object), so
  only what Wanderer changed is written, field by field. Writes go through `signatures.php` as "Wanderer sync"
  (character 0): map refresh, audit log, hole statistics and Discord / chain alerts work as for any edit.
- **Adopt, don't duplicate.** A hole between the same two systems (an automapper hole is filled in), a signature with
  the same ID in the same system and a structure with the same type and name are taken over, not copied. Only what
  the sync created or adopted is ever removed; Tripwire's own signatures are never touched. A synced signature someone
  deletes in Tripwire stays deleted while Wanderer keeps it; a user's edit stays until Wanderer changes that field.
- **First import is quiet:** its holes are recorded as already seen for Discord's new-hole / k-space notices, and chain
  alerts skip them.
- **Marks.** Chain map: a W on the far node's hole line and a teal edge on the node; signature list: a W at the end of
  the Leads To cell; Edit Signature dialog: a line saying it is from Wanderer. Tooltip "From Wanderer: <map>, synced
  <time> EVE". refresh.php sends the marks with the signatures only (`wanderer` key, one indexed read). Structures carry
  "From Wanderer:" in their note and "Wanderer sync" as author; the system note is headed "From Wanderer (<map>)".
- **Mask Admin > Wanderer** (`public/wanderer.php`, `app/js/fork/wanderer-sync.js`): address (default
  https://wanderer.ltd), map slug / id (a pasted map URL works), Map API token (write-only: "saved, ends ...abcd"),
  interval, live updates, on/off; Test connection (the only request a browser triggers that reaches Wanderer;
  read-only), Save, Sync now, Disconnect (keep the imported data, the default, or remove what the sync created).
  Status: mode ("Live (SSE)" / "Polling every 2 min" and why), last sync, last changes per kind, what is on the
  Wanderer map but not imported, unconnected systems, Wanderer's home (a suggestion), last error in plain words, next
  run. Mask admins only, CSRF header, same-origin, mask from the session; saves and disconnects go to the mask audit log.
- **Security.** New third-party host: the server calls the linked Wanderer server (wanderer.ltd by default) with the
  map's API token; no browser does, and nothing is sent to it but the token and the map id. The token is encrypted at
  rest (`WANDERER_SECRET_KEY`, else `DISCORD_SECRET_KEY`), never logged or returned, and only sent to the server it was
  saved for. SSRF guard: https only, every resolved address must be public (unless `WANDERER_ALLOW_PRIVATE=true`), the
  request is pinned to the checked address, no redirects, 10 s connect timeout, 8 MiB cap. All Wanderer text is escaped.
- **Config:** `WANDERER_SYNC_ENABLED` (true), `WANDERER_MIN_INTERVAL` (1), `WANDERER_SECRET_KEY`,
  `WANDERER_ALLOW_PRIVATE` (false), `WANDERER_ALLOW_HTTP` (false; dev only) in `docker/config.php`, `.env.example` and
  `docker/README.md#wanderer-map-sync`. Tables are created on first use (reference `docker/sql/wanderer.sql`). Nothing
  is needed in eve-infrastructure: all variables are optional and default sensibly, so no `deploy:manual` label.
- **Small upstream-file changes:** `signatures.php` skips its per-user statistics row when there is no account (the
  sync's writes; the table's foreign key would refuse userID 0), `public/refresh.php` one line for the marks,
  `audit/audit.inc.php` + `audit-log-tab.js` know the mask action `wanderer`, the mask-defaults allow-lists know
  `wanderer`.
- **Dev:** a fake Wanderer (`docker/dev/wanderer-mock.php`, `docker/dev/wanderer-fixtures/map.json`, compose service
  `wanderer-mock`) with an event stream and links to EOL a hole, add a signature, delete a connection or refuse SSE
  like wanderer.ltd does without a subscription. Never in the image.

### Mapping (Wanderer -> Tripwire)

| Wanderer | Tripwire |
| --- | --- |
| connection, `type` 0 (wormhole) | hole with a signature on each side; type / parent from the two signatures as the signature dialog sets them (real type where scanned, a lone K162 = `????` with the other side as parent), else `wormhole_type`, else the size-only type SML / MED / XLG from `ship_size_type` 0 / 1 / 4 |
| `time_status` 0 / 1 / 2 / 3 / 4 / 5 / 6 | life left (see Behaviour notes): 24 h / EOL, 1 h / EOL, 4 h / 4.5 h / 16 h / 24 h / 48 h |
| `mass_status` 0 / 1 / 2 | stable / destab / critical |
| connection `type` 1 / 2 (gate, jump bridge) | not imported (counted in the status) |
| wormhole signature not on a connection | hole to its class (`custom_info` destType / k162Type: hs, ls, ns, c1-c6, c13, pochven), to Thera itself (thera), or Unknown; one linked to a system on the map without a connection to it is skipped (an inconsistent answer) |
| other signature ("Cosmic Signature"; group in English / Russian / French / German) | combat / data / relic / ore / gas / unknown signature with its name, 7 days |
| anomaly ("Cosmic Anomaly"), deleted signature | not imported (anomalies counted) |
| structure | Structures panel row (type, name, owner, state, anchoring / unanchoring / reinforced timer, note "From Wanderer: ...") |
| system custom name, temporary name, tag, status, labels, locked, description | one "From Wanderer" system note per system |
| system status 8 (home) | shown in Mask Admin as a suggestion only |
| system on the map without a wormhole to the chain | counted in the status ("Tripwire can't draw them") |
| positions, characters, kills, ACLs, rally points, hidden systems | not imported |

### Research notes (Wanderer source, commit 9e36a42a880f, 2026-11-19)

- API: `/api/maps/:map_identifier/...` (slug or UUID) with the map's `public_api_key` as Bearer (plugs
  `CheckMapApiKey`, `CheckMapSubscription`, `CheckApiDisabled`). On subscription-enabled servers (wanderer.ltd) a map
  without an active plan gets plain-text 401 "Unauthorized (map subscription not active)" on the REST API too, not
  only on SSE: linking a free map on wanderer.ltd fails with that message (shown in plain words).
- `GET /systems` returns `{data: {systems, connections}}` (visible systems only); `/signatures` `{data: [...]}` with
  `solar_system_id`, `eve_id` "ABC-123", `group`, `type` (hole code), `linked_system_id`, `custom_info` (JSON string);
  `/structures` `{data: [...]}`; `/export` has the map's name.
- SSE: `GET /api/maps/:map/events/stream?events=..&last_event_id=<ULID>`; frames `event / id / data`, a `connected`
  event first, `: keepalive` every 30 s. Refusals: 503 SSE_GLOBALLY_DISABLED, 403 SSE_DISABLED_FOR_MAP, 402
  SUBSCRIPTION_REQUIRED, 401, 404, 429 connection limits. The worker treats any map event as "something changed" and
  takes a snapshot, so unknown event types do no harm.
- Webhooks exist (`WANDERER_WEBHOOKS_ENABLED`) but need a public endpoint on our side and per-map setup in Wanderer;
  left for later.

### Behaviour notes

- Expiry follows Wanderer (synced and adopted holes and signatures; Tripwire-native ones keep Tripwire's own expiry).
  Wanderer's `time_status` is the life *left*, counted from when it was set: its clean-up computes "status minutes -
  minutes since start_time" and steps the status down (24 h -> 16 h -> 4.5 h -> 4 h -> EOL), and every change of
  `time_status` resets start_time (`map_server_connections_impl.ex`, `get_new_time_status`); 0 is its default and
  becomes 24 h at once. start_time isn't in the API and `updated_at` moves with any edit of the connection, so the
  life left is: on first sight, the status's hours from `updated_at` (or `inserted_at`); after a change of
  `time_status` the sync sees, the status's hours from then (EOL: 1 h, so the countdown shows under 1 h). The age is
  the connection's `inserted_at`. Only a status that goes up (reset by hand in Wanderer) can give a hole more life;
  Wanderer's own step-downs and adopting a hole only ever shorten it, so a pilot's shorter real expiry (EOL marked in
  Tripwire) stays, and a hole a pilot marked critical in Tripwire while Wanderer never said so is never extended.
  Tripwire's own EOL (the `wormholeCritical` event, under 4 h left, writes no audit entry) is not a pilot's: a reset
  in Wanderer makes such a hole stable again with the new life. Who set it comes from the audit log (the latest life
  it recorded for the hole), or, with the log off, from who last saved its signatures. Adoption keeps Tripwire's
  `lifeLength`, and a hole whose signatures never expire (`lifeLength` 0) keeps its `lifeLength` and `lifeLeft`.
- Tripwire's clean-up (`wormholeClean` / `signatureClean`) never removes what Wanderer still lists: a successful run
  that finds `lifeLeft` of a synced or adopted signature still on the Wanderer map under 30 min ahead pushes it to 2 h
  ahead. A hole stable in Wanderer and in Tripwire goes from under 4 h 20 min to 5 h 30 min, so `wormholeCritical`
  never marks it EOL. A critical (EOL) hole keeps its life-states band (<4h, <1h, EOL past 0): it is kept clear of the
  clean-up deadline (`lifeLeft` + 10% of its life), not of now: under 30 min past the deadline it goes to 2 h past it,
  but no later than now, so an EOL hole stays EOL (the countdown shows the time since) and a pilot's "<1h" stays <1h;
  Wanderer's EOL / 4h statuses never get more than their own band (EOL first seen 50 min after it was set: 10 min). The hysteresis matters: each write makes every open browser reload the mask's signatures, so a row
  is rewritten about every 70-90 minutes, not on every run (tested: a second run changes nothing). While Wanderer
  can't be read, Tripwire's own expiry applies.
- Gone from Tripwire but still in Wanderer: removed by Tripwire's clean-up (an outage over 2 h) -> back, quietly (no
  new-hole alerts, marked as a quiet import), through the same search as a new object, so a hole pilots mapped again
  meanwhile (an automapper hole between the same systems, a pasted signature) is adopted, not duplicated; removed by a
  user -> dismissed, it stays gone. The audit log tells them apart: a user's delete has an entry, the clean-up (MySQL
  events) none; deletes since the last run that planned (`plannedAt`; a "no systems" hold doesn't plan), and at least
  a day back, count. With the audit log off (`AUDIT_LOG_DAYS=0`) the sync
  uses the time Tripwire's clean-up would remove the object (`fork_wanderer_objects.expiresAt`: `lifeLeft` as the
  sync last left it, plus 10% of the life for holes): gone after it = cleaned up. Something that never expires is
  never re-created. When Wanderer removes or expires a connection, it goes through the two-step removal; many at
  once (downtime) are held and go after 3 snapshots over 15 min (tested; with live updates the 15-minute full check
  provides them).
- Mask Admin: "Last sync" says what that run did ("nothing changed" or its counts); "Last changes" is the last run that
  changed something, with its time (`lastCounts` holds the run's own counts and `lastChange`).
- An object the sync re-creates after Tripwire's clean-up keeps its mapping's origin, but a pilot's object it adopts
  instead is "adopted", so Disconnect > "remove what the sync created" never deletes it.
- Removal safety (Wanderer answers an empty list with 200 on its own database errors): every answer must have
  Wanderer's shape, or the run fails; something gone from Wanderer is removed only when two successful snapshots in a
  row lack it; a snapshot with no systems removes and creates nothing, ever. Removals of at least 5 objects and more
  than 30% of what the sync keeps (or every synced signature while the answer has none) are held: Mask Admin shows
  "Held back: N objects ... removed on their own once they stay missing for 3 syncs and 15 minutes" with a
  "Remove them now..." button (confirm "Remove N objects that are no longer on the Wanderer map?"), which removes
  them in the next run (within seconds). Held objects keep being counted, so a real collapse or signatures wiped
  after downtime go on their own after 3 snapshots spanning 15 minutes. Save and Sync now never approve a hold. An
  approval is used up only by a successful run; a failed one keeps it for the next.
- The worker: 10 s per request, a run skips structures after 25 s, at most 20 s of runs before the event streams are
  read again (they are also read between requests); event snapshots at most every 30 s per map, a dropped stream asks
  for one at most once per interval, and its reconnect backoff only starts over once it stayed up a minute.
- Save (new link / another map) and Disconnect wait for a running sync (the mask's lock), or answer "a sync is
  running, try again in a few seconds"; a run re-reads the link under the lock and does nothing if it changed.

### Not verified

No real Wanderer map was linked (no token); everything ran against the fake Wanderer, which serves the shapes read from
Wanderer's source. The localized signature group names are from Wanderer's client parser and are not tested against
a real paste.

### Follow-ups

- Webhooks as a third way in (instant, no open stream per mask).
- Watchlist Discord matches are not quietened on the first import (new-hole and k-space notices are).
- Sync writes are not in the users' Undo history (it is per browser).
- Optional: import Wanderer's home as the mask's home; jump bridges as Tripwire's bridge data.
