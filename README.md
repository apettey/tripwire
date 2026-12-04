# Tripwire

**A web-based wormhole mapping tool for EVE Online, shared by your corporation or alliance in real time.**

This repository is an independently maintained fork of [Tripwire](https://bitbucket.org/daimian/tripwire) by Josh
Glassmaker (Daimian Mercer), Astriania and contributors (MIT licensed). It has diverged from upstream and is
maintained separately (see [Who do I talk to?](#who-do-i-talk-to)). It ships as a single Docker image,
[`petdog/tripwire`](https://hub.docker.com/r/petdog/tripwire), and adds more than 75 features on top of upstream:
kill feeds, Discord notifications, rolling and mass tools, a jump planner, region maps, intel panels, a REST API
and more.

- [What Tripwire does](#what-tripwire-does)
- [What this fork adds](#what-this-fork-adds)
- [Running Tripwire](#running-tripwire)
- [Configuration](#configuration)
- [Privacy and outside services](#privacy-and-outside-services)
- [Local development](#local-development)
- [Repository layout](#repository-layout)
- [Contributing](#contributing)
- [Releases and versions](#releases-and-versions)
- [Running without Docker](#running-without-docker)
- [Who do I talk to?](#who-do-i-talk-to)
- [Credits and licence](#credits-and-licence)

---

## What Tripwire does

In EVE Online, wormhole space ("J-space") has no fixed gates. Systems are linked by wormholes that appear, shrink
and collapse over hours, and you find them by scanning down cosmic signatures. A group living in or roaming
wormholes needs a shared, up-to-date picture of which holes lead where, how long they will last and how much mass
they can still take. That is what Tripwire is for.

- **Signatures**: paste your probe scanner window and Tripwire records every signature in the system, keeps them
  for everyone on your mask and ages them out.
- **Chain map**: wormholes you record become a live map of your "chain", starting from your home system, with each
  hole's type, life and mass state.
- **Automapper**: with EVE SSO, Tripwire follows your characters' locations and maps the holes you jump through.
- **Masks**: everything is shared per mask (personal, corporation, alliance or custom groups), so a whole group
  sees and edits the same map.
- **System info**: wormhole class, effects, statics, recent activity and notes for every system.

New to wormholes, or to the vocabulary used in this repo (K162, EOL, statics, C1-C6, rolling)? Read the
[EVE wormhole primer](docs/eve-wormhole-primer.md).

## What this fork adds

Every user-facing feature is announced in the app's **What's New** window (it opens once after each update; reopen
it from Settings > General > What's new). Most features have a Settings toggle and are on by default. The complete,
dated list is in [public/whats-new/features.json](public/whats-new/features.json); the change log of every change
(features, fixes, infrastructure) is in [changes/](changes/README.md). Highlights, grouped as they are in Settings:

**Map markers**
- Hole size tags, high-sec region names, home region marker, environment tags (metaliminal storms) and a chain
  effects summary.
- Threat badges, *Fight here* and *Fight now* markers, flares with a reason and lifetime, targets and waypoints
  shared with your mask.
- *Preserve mass* and *Rolling* flags on connections, so everyone knows which holes to leave alone or are being
  closed. A Map key explains every colour, line and marker.

**Wormhole jumps and mass**
- Automatic mass logging, including the fitted mass of your ship, and a fleet mass check ("will we all fit?").
- Rolling calculator and a rolling guide for every battleship hole, plus a *Rage rolling* mode for rolling your home
  static over and over, and hole statistics showing how your static rolls.
- Return bookmark after a jump, "which signature did you jump through?" and mapping jumps of all your tracked
  characters.

**Signatures**
- Paste preview that shows new, updated and gone signatures before saving, with gone holes marked broken.
- Automatic wormhole names (A, AB, AB6 ...), statics in the Type quick picks, life (Stable, <4h, <1h, EOL) and mass
  edited in place.
- Signature age colouring, site expiry, hiding cosmic anomalies, site values for gas, ore, relic and data sites,
  campaign and fabricator tags.
- Undo and redo (Ctrl+Z) for any signature or map edit.

**Routes and navigation**
- Saved destinations, a Favourites panel with routes drawn as jump markers, and *Set route in game*.
- Routes through Thera and Turnur (from EVE-Scout), routes that avoid EOL, critical or too-small holes.
- A Dotlan-style region map with sovereignty, faction warfare, incursions, jump range and raidable skyhooks.
- Nearest blue-loot buyers, and a Jump planner for jump freighters, Black Ops and capitals (fuel, midpoints, cyno
  jammed systems, *Get home* routes to the chain's exits).

**Kills and intel**
- System and chain kill feeds from zKillboard, with tags (gate camp, bubble, smartbomb, gank, solo ...) and a tag
  filter. Kill reporting with sounds and pop-ups.
- Threat and residents of a system, with a 7-day / 90-day activity profile and busiest hours.
- D-scan and local scans (paste one anywhere), who is in local with their affiliations and threat, a staging scan in
  null-sec.
- Watchlist filters that alert you (sound, Discord) when something you care about appears, a Structures panel with
  timers and reminders, smart notes with kill cards and link chips, and chain alerts for new holes, your home
  static and exits within jump range.

**Mask administration** (Mask Admin)
- Discord notifications per mask: kills, new holes, structure timers, watchlist matches, *Fight here*.
- An audit log of who changed which signature or wormhole, bookmark naming rules for the whole mask, mask admins,
  blocking and mask defaults.

**Whole app**
- Command palette (Ctrl+K / Cmd+K) to search systems, holes, signatures, settings and commands.
- Pop out, shrink or hide any panel; choose where pop-ups appear; desktop notifications; a mute button.
- Getting started card, "features you haven't tried" list and short feature tips (all can be turned off).
- Personal API tokens for your own scripts and bots (read only, see [REST API](docker/README.md#rest-api)).

## Running Tripwire

The supported way to run this fork is the Docker image. One container runs nginx, PHP-FPM, cron and the background
workers (zKillboard feed, Discord notifications); MySQL runs next to it.

### What you need

- A host with Docker and Docker Compose. Images are built for `linux/amd64`.
- A domain name and a TLS-terminating reverse proxy (Traefik, Caddy, nginx, a Cloudflare tunnel ...). The container
  speaks plain HTTP and EVE SSO requires HTTPS.
- An EVE developer application from [developers.eveonline.com](https://developers.eveonline.com/applications):
  - **Callback URL**: `https://<your-domain>/index.php?mode=sso`
  - **Scopes**:
    `esi-location.read_location.v1`, `esi-location.read_ship_type.v1`, `esi-location.read_online.v1`,
    `esi-ui.open_window.v1`, `esi-ui.write_waypoint.v1`, `esi-characters.read_corporation_roles.v1`,
    `esi-characters.read_titles.v1`, `esi-search.search_structures.v1`
  - Optional: `esi-assets.read_assets.v1`, only if you also set `ENABLE_ASSETS_SCOPE=true` (lets
    [fitted jump mass](docker/README.md#fitted-jump-mass) read the ship's fit).

### Start it

```bash
git clone https://github.com/apettey/tripwire.git && cd tripwire
cp .env.example .env          # fill in passwords, TRIPWIRE_DOMAIN, ADMIN_EMAIL, EVE_SSO_CLIENT / EVE_SSO_SECRET
docker compose -f docker-compose.prod.yml up -d
```

You only need [docker-compose.prod.yml](docker-compose.prod.yml) and [.env.example](.env.example) from the repo; you
can also write your own stack around `petdog/tripwire`. On first start the container waits for MySQL and imports the
database schema into an empty database (it never imports over existing data). Fork features create their own tables
on first use, so upgrades need no migrations.

The app is published on `127.0.0.1:8080` (change it with `HTTP_PORT`). Point your TLS proxy at it, and if the proxy
runs in another container or host, set `TRUSTED_PROXIES` so the real client IP is used.

> Don't use upstream's [docker-compose.yml](docker-compose.yml) in production. It is upstream's own setup (Traefik with
> an insecure dashboard, public ports, its own nginx) and doesn't get this fork's hardening.

### Upgrading

```bash
docker compose -f docker-compose.prod.yml pull
docker compose -f docker-compose.prod.yml up -d
```

`latest` follows every release; pin `TRIPWIRE_IMAGE=petdog/tripwire:X.Y.Z` (or `X.Y`) in `.env` to control when you
upgrade. Open browser tabs show a "Tripwire update available ... Reload" prompt after an upgrade. Data lives in the
`mysql-data` volume; PHP sessions and the cache are kept in their own volumes, so users stay logged in across updates.
Back up the database with your usual MySQL tooling (for example `mysqldump`).

## Configuration

Everything is configured with environment variables in `.env`; the image builds `config.php` and `db.inc.php` from
them. The ones you are most likely to set:

| Variable | Purpose |
| --- | --- |
| `MYSQL_ROOT_PASSWORD`, `MYSQL_USER`, `MYSQL_PASSWORD` | Database credentials (the app connects as `MYSQL_USER`) |
| `TRIPWIRE_DOMAIN` | Public host name; the default for the SSO callback and asset host |
| `EVE_SSO_CLIENT`, `EVE_SSO_SECRET` | Your EVE developer application |
| `ADMIN_EMAIL` | Contact in the user agent sent to ESI and other services |
| `TRUSTED_PROXIES` | CIDRs of your reverse proxy, to read the client IP from `X-Forwarded-For` |
| `DISCORD_SECRET_KEY` | Long random string that encrypts stored Discord webhook URLs (keep it stable) |
| `ZKILL_FEED_ENABLED` | `false` turns off the zKillboard feed and everything built on it |
| `KILL_REPORT_FRIENDLY_CORPORATIONS` | Corporation IDs whose kills count as friendly for every user |
| `ANALYTICS_ENABLED`, `ANALYTICS_ADMINS` | First-party usage counters, and who may see the dashboard |
| `TRIPWIRE_API`, `TRIPWIRE_API_RATE_LIMIT` | The REST API and its per-token rate limit |
| `TRIPWIRE_IMAGE`, `HTTP_PORT` | Which image tag to run and which local port to publish |

The full list, with defaults and what reads each one, is in
[docker/README.md > Environment variables](docker/README.md#environment-variables). That file also documents each
server-side feature in depth: [zKillboard integration](docker/README.md#zkillboard-integration),
[Discord notifications](docker/README.md#discord-notifications), [REST API](docker/README.md#rest-api),
[audit log](docker/README.md#audit-log), [product analytics](docker/README.md#product-analytics),
[jump planner](docker/README.md#jump-planner) and more.

Settings shared by everyone on a mask (Discord channels, bookmark names, mask admins, watchlist) are set in the app
under **Mask Admin**; per-user preferences under **Settings**.

## Privacy and outside services

- **No third-party analytics by default.** Upstream's Google Analytics and donation panel (with its tracking pixel)
  are removed from the image. You can add your own with `GA_MEASUREMENT_ID` and `DONATION_PANEL_HTML_FILE`.
- **Usage statistics are first-party.** The fork counts which features are used as daily totals per pseudonymous
  user, stored only in your database and pruned after `ANALYTICS_DAYS`. Users can opt out in Settings > General;
  `ANALYTICS_ENABLED=false` turns it off for everyone. See [Product analytics](docker/README.md#product-analytics).
- **Services the server talks to:** EVE's ESI and SSO, zKillboard (one pooled feed for the whole instance, unless
  `ZKILL_FEED_ENABLED=false`) and the Discord webhooks your mask admins add. The browser also loads EVE-Scout data
  for Thera and Turnur connections, and links out to zKillboard, Dotlan and Anoik.is.
- **Security.** The image hardens upstream's defaults (security headers, `HttpOnly` / `Secure` / `SameSite` session
  cookies, loopback-only ports, CSRF and XSS fixes, encrypted webhook URLs, read-only revocable API tokens).

## Local development

```bash
cp .env.example .env    # optional: only needed for real EVE SSO login or non-default passwords
docker compose -f docker-compose.dev.yml up --build
```

| What | Where |
| --- | --- |
| App | http://localhost:8080 (PHP edits are live, the repo is bind-mounted) |
| Adminer | http://localhost:9000 (server `mysql`) |
| MySQL | `localhost:3306` |

- **Log in without EVE SSO**: `docker compose -f docker-compose.dev.yml exec app bash /opt/app/docker/dev-seed.sh`
  creates user `dev` / `dev-password`; log in on the "Tripwire" tab of the login page. Simulate a jump from the
  browser console with `tripwire.EVE({characterID: 1, characterName: 'Test', systemID: <id>})`.
- **Real login**: create an EVE SSO app with callback `http://localhost:8080/index.php?mode=sso` and put its
  client ID and secret in `.env`.
- **Front-end assets**: the `assets` service rebuilds `public/js/app.min.js` and `public/css/app.min.css` whenever
  files under `app/` change. The bundles are build output: they are git-ignored and never committed.
- **JS tests** (mocha): `npx gulp test`, in the `assets` container or with Node locally.
- **PHP tests**: `docker compose -f docker-compose.dev.yml exec -T app bash /opt/app/docker/dev/run-php-tests.sh`
  (after `dev-seed.sh`).
- **PHP errors** go to `docker compose -f docker-compose.dev.yml logs app`, not the page.
- **Reset the database**: `docker compose -f docker-compose.dev.yml down -v`.
- **Check the image builds** before opening a PR: `docker build -f docker/Dockerfile -t tripwire:local .`

More detail (Discord mock, analytics seed data, debugging helpers such as `forkHints.debug(true)` and
`forkUsage.debug(true)`) is in [docker/README.md > Local development](docker/README.md#local-development).

## Repository layout

| Path | What is there |
| --- | --- |
| `tripwire.php`, `landing.php`, `public/` | Upstream's app shell and the PHP endpoints the browser calls (`public/` is the web root) |
| `app/js/`, `app/css/` | Front-end sources, bundled into `public/js/app.min.js` / `public/css/app.min.css` |
| `app/js/fork/`, `app/css/fork/` | The fork's front-end features, one file per feature where possible |
| `app/js-test/` | Mocha tests for the front end |
| `api/` | REST API (`/api/v1`, personal access tokens) |
| `zkill/`, `zkill_feed.worker.php` | zKillboard integration: the one worker that talks to zKillboard, and the readers |
| `discord/`, `discord_notify.worker.php` | Discord notifications per mask |
| `intel/`, `structures/`, `watchlist/`, `fight/`, `jumprange/`, `holestats/`, `audit/`, `analytics/` ... | Server side of individual fork features, each with its own `tests/` |
| `esi/`, `esi.class.php` | EVE ESI client (compatibility date, rate limits, ETags) |
| `*.cron.php` | Scheduled jobs (system activity, account updates, analytics pruning) |
| `tests/` | PHP tests for the root-level fork code |
| `docker/` | Dockerfile, env-driven config, nginx, PHP-FPM, supervisord, cron, entrypoint, SQL reference DDL, dev helpers |
| `docker-compose.dev.yml`, `docker-compose.prod.yml` | Development stack and example production stack |
| `.docker/` | Upstream's database schema (`.docker/mysql/tripwire.sql`, imported on first start) and Docker files |
| `public/whats-new/`, `public/fork/` | What's New entries and the feature catalog (feature tips, analytics) |
| `changes/` | Change log: one folder per change, with before/after screenshots |
| `docs/` | Background docs, such as the [EVE wormhole primer](docs/eve-wormhole-primer.md) |
| `.github/` | CI, release and deployment workflows |
| `tools/` | Upstream's maintenance scripts (need the EVE static data dump; not in the image) |

## Contributing

Contributions follow the working rules in [AGENTS.md](AGENTS.md); they apply to people and AI agents alike. In short:

1. **One feature per PR**, branched from the newest open PR's branch (or `main` when none is open), so open PRs
   form one chain that merges bottom-up.
2. **Log every change** in [changes/](changes/README.md): a `YYYY-MM-DD-<feature>/README.md` from the template, with
   before/after screenshots for anything visible, and a row in the index.
3. **Announce user-facing features** in [public/whats-new/features.json](public/whats-new/features.json) and add
   them to [public/fork/feature-catalog.json](public/fork/feature-catalog.json), with a one-line success signal.
4. **Answer two questions for every feature**: does it need a Settings toggle (usually yes, on by default) and does
   it need a feature tip (only when it is easy to miss)? Use `forkSettings.register` and `forkHints.register`.
5. **Prefer fork-owned files** (`app/js/fork/`, `app/css/fork/`, new directories) for new features; editing upstream
   files is fine when that is the right place, but no unrelated reformatting.
6. **Review loop**: a fresh reviewer checks the diff, the author fixes, repeat until a round has no findings.
7. **Never commit** secrets, `.env`, `config.php`, `db.inc.php` or the built bundles.

The [tripwire-feature](.claude/skills/tripwire-feature/SKILL.md) and
[tripwire-domain](.claude/skills/tripwire-domain/SKILL.md) skills walk through shipping a feature and the EVE
domain, for Claude Code and for humans.

## Releases and versions

Every merge to `main` is released automatically: CI computes the next [SemVer](https://semver.org) version, tags
the commit `vX.Y.Z`, creates a GitHub Release with notes from the merged PRs and pushes the image to Docker Hub as
`X.Y.Z`, `X.Y`, `X` and `latest`.

| Change | Version bump |
| --- | --- |
| Adds a What's New entry (a user-facing feature) | minor |
| Only docs (`docs/`, `changes/`, `*.md` ...) | no release |
| Anything else | patch |

A `semver:major`, `semver:minor`, `semver:patch` or `semver:skip` label on the PR overrides this. The version is
shown in the top-left of the app. Details: [docker/README.md > Publishing](docker/README.md#publishing).

## Running without Docker

The Docker image is the tested way to run this fork; a bare-metal install works but you have to reproduce what the
image does yourself. Upstream's instructions, updated:

**Requirements**

- PHP 8 (the image uses PHP 8.6) with `mbstring` and `pdo_mysql`.
- MySQL 8 (or compatible) with `event_scheduler=ON`, `sql_mode=NO_ENGINE_SUBSTITUTION` and
  `log_bin_trust_function_creators=1`; Tripwire relies on database events and triggers. An example `my.cnf` is in
  `.docker/mysql/my.cnf`.
- Cron (or another scheduler) and a process supervisor for the two workers.

**Setup**

1. Create the database from `.docker/mysql/tripwire.sql`. The app user needs all privileges on it (fork features
   create their own tables on first use).
2. Serve the repository with the web root at `public/`, so `config.php` and `db.inc.php` can't be fetched by URL.
3. Copy `db.inc.example.php` to `db.inc.php` and `config.example.php` to `config.php`, and fill them in. Settings the
   fork added are read from the environment in [docker/config.php](docker/config.php); copy the ones you need.
4. Build the front-end bundles (PHP dependencies are committed in `vendor/`):
   `npm ci && npx gulp --gulpfile docker/gulpfile.dev.js --cwd . js css`.
5. Create the EVE SSO application as described in [What you need](#what-you-need).
6. Schedule the jobs (see [docker/crontab](docker/crontab)):
   - `0 * * * * php /path/to/system_activity.cron.php`
   - `*/3 * * * * php /path/to/account_update.cron.php`
   - `17 * * * * php /path/to/analytics_prune.cron.php` (product analytics retention)
7. Keep `zkill_feed.worker.php` and `discord_notify.worker.php` running (see
   [docker/supervisord.conf](docker/supervisord.conf)).
8. With SELinux, make the `cache` directory writable:
   `semanage fcontext -a -t httpd_sys_rw_content_t "/var/www/tripwire/cache(/.*)?"` then
   `restorecon -R -v /var/www/tripwire`.

You don't need the EVE static data dump to run Tripwire; only upstream's `tools/` scripts use it
([Fuzzwork dumps](https://www.fuzzwork.co.uk/dump/)).

## Who do I talk to?

**This is a separately maintained fork, not the original Tripwire.** It started from upstream Tripwire
([bitbucket.org/daimian/tripwire](https://bitbucket.org/daimian/tripwire), `production` branch, commit `6682a89`) and
has since diverged too far to merge back or keep in sync: it has its own Docker image, release cycle, database
tables and more than 75 features upstream doesn't have. Since 2026-11-15 it no longer syncs with upstream and is
maintained independently here. Useful upstream changes are still ported one at a time and credited in the change log.

- **This fork** (bugs, feature requests, questions about the Docker image or any feature listed above): open an issue
  at [github.com/apettey/tripwire/issues](https://github.com/apettey/tripwire/issues), or a pull request following
  [Contributing](#contributing). Report security problems privately to the repository owner, not in a public issue.
- **Upstream Tripwire**: only for the original project and its hosted instance. Please don't send upstream's
  maintainers problems with this fork; they don't support it.
  - Astriania / Kariyo Astrien (main contributor and maintainer)
  - Josh Glassmaker, AKA Daimian Mercer (creator)
  - The *Tripwire Public* in-game channel and the [Tripwire Discord](https://discord.gg/xjFkJAx)

## Credits and licence

- **Tripwire** was created by Josh Glassmaker (Daimian Mercer) and is maintained upstream by Astriania (Kariyo
  Astrien) and contributors. This fork builds on their work.
- **Licence**: MIT, as upstream.
- **Data**: EVE Online and all related materials are trademarks of CCP hf. Kill data comes from
  [zKillboard](https://zkillboard.com), Thera and Turnur connections from [EVE-Scout](https://www.eve-scout.com).
