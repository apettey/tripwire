const assert = require('assert');
const { include } = require('../helpers/helpers');
include('app/js/fork/multi-track');
include('app/js/fork/browser-check');

const ORIGIN = 'https://tripwire.example.com';
const NOW = 1000000000;

describe('Check my browser', () => {
	it('enabled: missing = on, only enabled === false turns the warnings off', () => {
		assert.strictEqual(browserCheck.enabled(undefined), true);
		assert.strictEqual(browserCheck.enabled({}), true);
		assert.strictEqual(browserCheck.enabled({ browserCheck: {} }), true);
		assert.strictEqual(browserCheck.enabled({ browserCheck: { enabled: true } }), true);
		assert.strictEqual(browserCheck.enabled({ browserCheck: { enabled: false } }), false);
	});

	it('endpointOf: own files, statistics, ESI character routes, others; never the query', () => {
		assert.deepStrictEqual(browserCheck.endpointOf('refresh.php?mode=init', ORIGIN), { key: 'refresh.php', kind: 'own' });
		assert.deepStrictEqual(browserCheck.endpointOf('/fork_events.php', ORIGIN), { key: 'fork_events.php', kind: 'stats' });
		assert.deepStrictEqual(browserCheck.endpointOf(ORIGIN + '/mass.php', ORIGIN), { key: 'mass.php', kind: 'own' });
		assert.deepStrictEqual(browserCheck.endpointOf('https://esi.evetech.net/characters/9001/location/?token=SECRET', ORIGIN),
			{ key: 'esi:location', kind: 'esi', id: '9001' });
		assert.deepStrictEqual(browserCheck.endpointOf('https://esi.evetech.net/latest/characters/9001/online/', ORIGIN),
			{ key: 'esi:online', kind: 'esi', id: '9001' });
		assert.deepStrictEqual(browserCheck.endpointOf('https://esi.evetech.net/status/?user_agent=x', ORIGIN), { key: 'esi:other', kind: 'esiOther' });
		assert.deepStrictEqual(browserCheck.endpointOf('https://zkillboard.com/api/x/', ORIGIN), { key: 'other:zkillboard.com', kind: 'other' });
		assert.strictEqual(browserCheck.endpointOf('data:text/plain,x', ORIGIN), null);
		assert.ok(!JSON.stringify(browserCheck.endpointOf('https://esi.evetech.net/characters/1/ship/?token=SECRET', ORIGIN)).includes('SECRET'));
	});

	it('classify: blocked is status 0 (not aborted or timed out), changed is a 2xx that failed to parse', () => {
		assert.strictEqual(browserCheck.classify(true, 200, 'success'), 'ok');
		assert.strictEqual(browserCheck.classify(false, 0, 'error', ''), 'blocked');
		assert.strictEqual(browserCheck.classify(false, 0, 'abort', 'abort'), 'ignore');
		assert.strictEqual(browserCheck.classify(false, 0, 'timeout', 'timeout'), 'ignore');
		assert.strictEqual(browserCheck.classify(false, 200, 'parsererror', { name: 'SyntaxError' }), 'changed');
		assert.strictEqual(browserCheck.classify(false, 200, 'OK', 'parsererror'), 'changed');
		assert.strictEqual(browserCheck.classify(false, 500, 'error', 'Internal Server Error'), 'error');
		assert.strictEqual(browserCheck.classify(false, 403, 'error', 'Forbidden'), 'error');
	});

	it('record keeps the window and the cap', () => {
		let log = {};
		for (let i = 0; i < 60; i++) { log = browserCheck.record(log, 'a', 'ok', NOW + i); }
		assert.strictEqual(log.a.length, browserCheck.LOG_CAP);
		log = browserCheck.record(log, 'a', 'blocked', NOW + browserCheck.WINDOW_MS + 100);
		assert.deepStrictEqual(log.a, [{ at: NOW + browserCheck.WINDOW_MS + 100, r: 'blocked' }]);
	});

	describe('suspect', () => {
		const fail = (log, key, n, r, start) => { for (let i = 0; i < n; i++) { browserCheck.record(log, key, r || 'blocked', (start || NOW) + i * 1000); } return log; };

		it('3 failures of one endpoint while another answers look targeted', () => {
			const log = fail({}, 'refresh.php', 3);
			browserCheck.record(log, 'esi:location', 'ok', NOW + 2500);
			assert.deepStrictEqual(browserCheck.suspect(log, 'refresh.php', NOW + 3000, true), { kind: 'blocked', count: 3 });
		});
		it('fewer than 3, or nothing else answering (offline), or the browser offline: no', () => {
			const two = fail({}, 'refresh.php', 2);
			browserCheck.record(two, 'esi:location', 'ok', NOW);
			assert.strictEqual(browserCheck.suspect(two, 'refresh.php', NOW + 3000, true), null);
			const alone = fail({}, 'refresh.php', 5);
			assert.strictEqual(browserCheck.suspect(alone, 'refresh.php', NOW + 5000, true), null, 'everything failing = offline');
			const off = fail({}, 'refresh.php', 5);
			browserCheck.record(off, 'esi:location', 'ok', NOW);
			assert.strictEqual(browserCheck.suspect(off, 'refresh.php', NOW + 5000, false), null);
		});
		it('a success since the failures clears it; old failures fall out of the window', () => {
			const log = fail({}, 'refresh.php', 3);
			browserCheck.record(log, 'refresh.php', 'ok', NOW + 4000);
			browserCheck.record(log, 'esi:location', 'ok', NOW + 4000);
			assert.strictEqual(browserCheck.suspect(log, 'refresh.php', NOW + 5000, true), null);
			const old = fail({}, 'refresh.php', 3);
			browserCheck.record(old, 'esi:location', 'ok', NOW + browserCheck.WINDOW_MS + 5000);
			assert.strictEqual(browserCheck.suspect(old, 'refresh.php', NOW + browserCheck.WINDOW_MS + 5000, true), null);
		});
		it('a success elsewhere only before the failures began (network drop, server restart): no', () => {
			const log = {};
			browserCheck.record(log, 'esi:location', 'ok', NOW - 1000);
			browserCheck.record(log, 'mass.php', 'ok', NOW);
			fail(log, 'refresh.php', 4, 'blocked', NOW);
			assert.strictEqual(browserCheck.suspect(log, 'refresh.php', NOW + 4000, true), null);
			browserCheck.record(log, 'mass.php', 'ok', NOW + 3500);
			assert.deepStrictEqual(browserCheck.suspect(log, 'refresh.php', NOW + 4000, true), { kind: 'blocked', count: 4 });
		});
		it('changed answers count on their own', () => {
			const log = fail({}, 'refresh.php', 3, 'changed');
			browserCheck.record(log, 'mass.php', 'ok', NOW + 500);
			assert.deepStrictEqual(browserCheck.suspect(log, 'refresh.php', NOW + 3000, true), { kind: 'changed', count: 3 });
		});
	});

	it('esiDown: only a real HTTP error from ESI status routes (not status 0, which a blocked host gives too)', () => {
		assert.strictEqual(browserCheck.esiDown({}, NOW), false);
		const log = {};
		browserCheck.record(log, 'esi:other', browserCheck.classify(true, 200, 'success'), NOW - 5000);
		assert.strictEqual(browserCheck.esiDown(log, NOW), false);
		browserCheck.record(log, 'esi:other', browserCheck.classify(false, 0, 'error', ''), NOW - 2000);
		assert.strictEqual(browserCheck.esiDown(log, NOW), false, 'status 0 on /status/: the host may be blocked');
		browserCheck.record(log, 'esi:other', browserCheck.classify(false, 503, 'error', 'Service Unavailable'), NOW - 1000);
		assert.strictEqual(browserCheck.esiDown(log, NOW), true, '503: ESI is down');
		assert.strictEqual(browserCheck.esiDown(log, NOW + browserCheck.WINDOW_MS + 1), false, 'out of the window');
	});

	describe('passive ESI notice (page wiring)', () => {
		let shown, savedExplain, savedWindow;
		beforeEach(() => {
			shown = [];
			browserCheck.state.log = {}; browserCheck.state.shown = {}; browserCheck.state.totals = {};
			savedWindow = global.window;
			global.window = { location: { origin: ORIGIN } };
			savedExplain = browserCheck.explain;
			browserCheck.explain = (kind) => { shown.push(kind); };
		});
		afterEach(() => {
			browserCheck.explain = savedExplain;
			if (savedWindow === undefined) { delete global.window; } else { global.window = savedWindow; }
		});
		const loc = 'https://esi.evetech.net/characters/9001/location/?token=x';
		const run = (statusCode) => {
			const at = Date.now();
			browserCheck.record(browserCheck.state.log, 'esi:other', browserCheck.classify(false, statusCode, 'error', ''), at - 30000);
			browserCheck.record(browserCheck.state.log, 'mass.php', 'ok', at - 30000);
			browserCheck.answer({ url: loc }, { status: 0, statusText: 'error' }, false, '');
			browserCheck.record(browserCheck.state.log, 'mass.php', 'ok', Date.now() + 1);
			browserCheck.answer({ url: loc }, { status: 0, statusText: 'error' }, false, '');
			browserCheck.answer({ url: loc }, { status: 0, statusText: 'error' }, false, '');
			browserCheck.answer({ url: loc }, { status: 0, statusText: 'error' }, false, '');
		};
		it('status 0 on /status/ too (whole host blocked): the notice is still raised', () => {
			run(0);
			assert.deepStrictEqual(shown.slice(0, 1), ['esi']);
		});
		it('503 on /status/ (ESI down): suppressed', () => {
			run(503);
			assert.deepStrictEqual(shown, []);
		});
	});

	it('pauseNotice: none over an hour (computer asleep overnight); browser advice only when the tab was hidden or frozen', () => {
		assert.strictEqual(browserCheck.pauseNotice(2 * 3600000, true), null);
		assert.deepStrictEqual(browserCheck.pauseNotice(180000, false), { ms: 180000, browser: false });
		const neutral = browserCheck.noticeText('paused', browserCheck.pauseNotice(180000, false));
		assert.strictEqual(neutral.title, 'Tripwire was paused for 3m');
		assert.ok(/computer or browser was asleep/.test(neutral.text) && !/Always keep/.test(neutral.text));
		const tab = browserCheck.noticeText('paused', browserCheck.pauseNotice(180000, true));
		assert.strictEqual(tab.title, 'The browser paused Tripwire for 3m');
		assert.ok(/Always keep these sites active/.test(tab.text));
	});

	it('gap: 30 s while visible, 2 minutes once the tab was hidden (throttled timers)', () => {
		assert.strictEqual(browserCheck.gap(null, NOW, false), 0);
		assert.strictEqual(browserCheck.gap(NOW, NOW + 6000, false), 0);
		assert.strictEqual(browserCheck.gap(NOW, NOW + 45000, false), 45000);
		assert.strictEqual(browserCheck.gap(NOW, NOW + 61000, true), 0);
		assert.strictEqual(browserCheck.gap(NOW, NOW + 300000, true), 300000);
	});

	it('duration and ago', () => {
		assert.strictEqual(browserCheck.duration(45000), '45s');
		assert.strictEqual(browserCheck.duration(180000), '3m');
		assert.strictEqual(browserCheck.duration(3900000), '1h 5m');
		assert.strictEqual(browserCheck.duration(7200000), '2h');
		assert.strictEqual(browserCheck.ago(null, NOW), 'never');
		assert.strictEqual(browserCheck.ago(NOW - 12000, NOW), '12s ago');
	});

	it('missingGlobals: a getter that throws (not loaded, or uninitialised) or gives nothing', () => {
		const got = browserCheck.missingGlobals({ a: () => 1, b: () => undefined, c: () => { throw new ReferenceError('x'); }, d: () => null });
		assert.deepStrictEqual(got, ['b', 'c', 'd']);
	});

	it('foreignScripts: own origin, CDN and Google are fine; other hosts and extensions are listed once', () => {
		const got = browserCheck.foreignScripts([
			'//cdn.example.com/js/app.min.js?v=1', 'js/lodash.js', ORIGIN + '/js/x.js', 'https://www.gstatic.com/charts/loader.js',
			'https://www.gstatic.com/charts/51/loader.js', 'https://www.googletagmanager.com/gtag/js?id=G-1',
			'https://gc.kis.v2.scr.kaspersky-labs.com/FD126C42/main.js', 'https://gc.kis.v2.scr.kaspersky-labs.com/FD126C42/other.js',
			'chrome-extension://abcdef/inject.js'
		], ORIGIN, 'cdn.example.com');
		assert.deepStrictEqual(got, ['chrome-extension://abcdef', 'gc.kis.v2.scr.kaspersky-labs.com']);
	});

	it('loadErrorLabels: host and path, no query', () => {
		assert.deepStrictEqual(browserCheck.loadErrorLabels([
			{ tag: 'SCRIPT', url: 'https://www.gstatic.com/charts/loader.js?x=1' }, { tag: 'LINK', url: ORIGIN + '/css/a.css' },
			{ tag: 'SCRIPT', url: 'https://www.gstatic.com/charts/loader.js' }
		], ORIGIN), ['script www.gstatic.com/charts/loader.js', 'style tripwire.example.com/css/a.css']);
	});

	it('mappable: uses the automapper mirror (gates, Jita, pods are not)', () => {
		const systems = { 31000001: { regionID: 11000001 }, 31000002: { regionID: 11000001 }, 30000001: { regionID: 10000001 }, 30000002: { regionID: 10000001 }, 30000142: { regionID: 10000002 } };
		const ctx = { systems: systems, shortest: { 1: { 2: 1 } } };
		assert.strictEqual(browserCheck.mappable(31000001, 31000002, { shipTypeID: 587 }, ctx), true);
		assert.strictEqual(browserCheck.mappable(30000001, 30000002, {}, ctx), false, 'gate');
		assert.strictEqual(browserCheck.mappable(31000001, 30000142, {}, ctx), false, 'Jita');
		assert.strictEqual(browserCheck.mappable(31000001, 31000002, { shipTypeID: 670 }, ctx), false, 'pod');
	});

	it('noticeText: plain words, names the likely culprit and the fix', () => {
		const s = browserCheck.noticeText('server', { key: 'refresh.php', kind: 'blocked' });
		assert.ok(/blocked/.test(s.title) && /ESET/.test(s.text) && /exclusions/.test(s.text));
		const a = browserCheck.noticeText('automapper', { name: 'Coop Keeper', fromName: 'J100001', toName: 'Tanoo' });
		assert.strictEqual(a.text.indexOf('Coop Keeper jumped J100001 → Tanoo'), 0);
		assert.ok(/ESI is down/.test(browserCheck.noticeText('esi').text));
		assert.ok(/legacy org chart/.test(browserCheck.noticeText('scripts', { google: true, renderer: true }).text));
	});

	describe('checks', () => {
		const good = () => ({
			now: NOW, version: '1.2.3', missing: [], loadErrors: [], google: true, renderer: 'radial', online: true,
			server: { lastOkAt: NOW - 3000, blocked: 0, changed: 0, suspect: null }, stats: 'ok', statsOn: true,
			esiStatus: 'ok', esiPlayers: 20000, active: { id: '9001', name: 'Coop Keeper' },
			location: { lastOkAt: NOW - 4000, blocked: 0, backoff: null },
			automap: { on: true, last: { at: NOW - 60000, from: 1, to: 2, result: 'new-hole' }, fromName: 'J1', toName: 'J2' },
			paused: { count: 0, longestMs: 0, discarded: false }, adblock: false, foreign: []
		});
		const byId = rows => { const o = {}; rows.forEach(r => { o[r.id] = r; }); return o; };

		it('all good: every row passes or is info, in order', () => {
			const rows = browserCheck.checks(good());
			assert.deepStrictEqual(rows.map(r => r.id), ['scripts', 'server', 'stats', 'esi', 'automapper', 'paused', 'blockers']);
			rows.forEach(r => assert.ok(r.status === 'pass' || r.status === 'info', r.id + ' ' + r.status));
			assert.strictEqual(browserCheck.overall(rows), 'pass');
			assert.ok(/mapped as a new hole/.test(byId(rows).automapper.text));
		});
		it('Google Charts blocked: warn with the radial map, fail with the Org chart map', () => {
			const e = good(); e.google = false; e.loadErrors = ['script www.gstatic.com/charts/loader.js'];
			assert.strictEqual(byId(browserCheck.checks(e)).scripts.status, 'warn');
			e.renderer = 'orgChart';
			const r = byId(browserCheck.checks(e)).scripts;
			assert.strictEqual(r.status, 'fail');
			assert.ok(/loader\.js/.test(r.text) && /Chain Map/.test(r.fix));
		});
		it('missing scripts fail', () => {
			const e = good(); e.missing = ['automapperRejump'];
			assert.strictEqual(byId(browserCheck.checks(e)).scripts.status, 'fail');
		});
		it('server: suspect fails, stale fails, failures warn', () => {
			const e = good(); e.server.suspect = { key: 'refresh.php', kind: 'blocked' };
			assert.strictEqual(byId(browserCheck.checks(e)).server.status, 'fail');
			const s = good(); s.server.lastOkAt = NOW - 120000;
			assert.strictEqual(byId(browserCheck.checks(s)).server.status, 'fail');
			const w = good(); w.server.blocked = 2;
			assert.strictEqual(byId(browserCheck.checks(w)).server.status, 'warn');
		});
		it('statistics are only ever info', () => {
			['blocked', 'changed', 'error', null].forEach(v => { const e = good(); e.stats = v; assert.strictEqual(byId(browserCheck.checks(e)).stats.status, 'info'); });
		});
		it('ESI: unreachable warns (blocked or down), token stopped fails, stale location warns, no character tracked', () => {
			const e = good(); e.esiStatus = 'blocked';
			const er = byId(browserCheck.checks(e)).esi;
			assert.strictEqual(er.status, 'warn');
			assert.ok(/blocked, or ESI is down/.test(er.text));
			const t = good(); t.location.backoff = { stopped: true };
			assert.ok(/token/.test(byId(browserCheck.checks(t)).esi.text));
			const l = good(); l.location.lastOkAt = NOW - 300000;
			assert.strictEqual(byId(browserCheck.checks(l)).esi.status, 'warn');
			const b = good(); b.location = { lastOkAt: null, blocked: 5 };
			assert.strictEqual(byId(browserCheck.checks(b)).esi.status, 'fail', '/status/ answers but the character routes fail: blocked');
			b.esiStatus = 'error';
			assert.strictEqual(byId(browserCheck.checks(b)).esi.status, 'warn');
			const n = good(); n.active = null; n.location = null;
			assert.strictEqual(byId(browserCheck.checks(n)).esi.status, 'pass');
			assert.strictEqual(byId(browserCheck.checks(n)).automapper.status, 'warn');
		});
		it('Auto-Mapper off fails and says what happened to the last jump', () => {
			const e = good(); e.automap.on = false; e.automap.last.result = 'off';
			const r = byId(browserCheck.checks(e)).automapper;
			assert.strictEqual(r.status, 'fail');
			assert.ok(/button is off/.test(r.text) && /J1 → J2/.test(r.text));
		});
		it('paused, discarded and injected scripts warn; an ad blocker alone is info', () => {
			const e = good(); e.paused = { count: 2, longestMs: 300000, discarded: true };
			const p = byId(browserCheck.checks(e)).paused;
			assert.strictEqual(p.status, 'warn');
			assert.ok(/closed and reloaded/.test(p.text) && /5m/.test(p.text) && /computer or browser was asleep/.test(p.text));
			assert.ok(/background tab/.test(p.fix));
			const f = good(); f.foreign = ['gc.kis.v2.scr.kaspersky-labs.com'];
			assert.strictEqual(byId(browserCheck.checks(f)).blockers.status, 'warn');
			const a = good(); a.adblock = true;
			assert.strictEqual(byId(browserCheck.checks(a)).blockers.status, 'info');
		});
	});

	it('report: plain text with the fixes, no secrets beyond the rows', () => {
		const rows = [{ id: 'x', title: 'Scripts', status: 'fail', text: 'Missing: chain.', fix: 'Reload.' }, { id: 'y', title: 'Stats', status: 'info', text: 'Reachable.', fix: 'n/a' }];
		const text = browserCheck.report(rows, { time: 't', version: '1', browser: 'Chrome 140' });
		assert.ok(text.includes('[FAIL] Scripts: Missing: chain.\n    Fix: Reload.'));
		assert.ok(text.includes('[INFO] Stats: Reachable.') && !text.includes('n/a'));
		assert.ok(text.includes('Browser: Chrome 140'));
	});

	it('browserName: name and major version only', () => {
		assert.strictEqual(browserCheck.browserName('Mozilla/5.0 (Windows NT 10.0) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/140.0.1.2 Safari/537.36 Edg/140.0.1'), 'Edge 140');
		assert.strictEqual(browserCheck.browserName('Mozilla/5.0 (Windows NT 10.0) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/140.0.1.2 Safari/537.36'), 'Chrome 140');
		assert.strictEqual(browserCheck.browserName('Mozilla/5.0 (X11; rv:130.0) Gecko/20100101 Firefox/130.0'), 'Firefox 130');
		assert.strictEqual(browserCheck.browserName(''), 'unknown');
	});

	it('the automapper records every outcome code browser-check can name', () => {
		const fs = require('fs');
		const src = fs.readFileSync(require('path').join(__dirname, '..', '..', '..', 'app/js/tripwire/automapper.js'), 'utf8');
		const codes = [...src.matchAll(/automapState\.note\(("[^"]+"|[^,]+),/g)].map(m => m[1]);
		const named = [...src.matchAll(/"([a-z-]+)"/g)].map(m => m[1]).filter(c => browserCheck.RESULTS[c]);
		assert.ok(codes.length >= 13, 'note calls: ' + codes.length);
		named.forEach(c => assert.ok(browserCheck.resultText(c) !== c, c));
		['off', 'not-tracking', 'pending-dialog', 'unknown-system', 'same-system', 'special-region', 'jita-amarr', 'docked', 'pod', 'gate',
			'connection-exists', 'both-in-chain', 'linked', 'picker', 'new-hole'].forEach(c => assert.ok(src.includes('"' + c + '"'), c));
	});
});

describe('activity graph without Google Charts', () => {
	it('getData gives up at once instead of retrying every 500 ms', () => {
		const savedTimeout = global.setTimeout, savedGoogle = global.google;
		let scheduled = 0;
		delete global.google;
		global.setTimeout = function() { scheduled++; return 0; };
		try {
			include('app/js/activity-graph');
			assert.strictEqual(activity.getData(24, true), false);
			assert.strictEqual(activity.redraw(), undefined, 'redraw without a graph does nothing');
			assert.strictEqual(scheduled, 0, 'no retry scheduled');
		} finally {
			global.setTimeout = savedTimeout;
			if (savedGoogle !== undefined) { global.google = savedGoogle; }
		}
	});
});
