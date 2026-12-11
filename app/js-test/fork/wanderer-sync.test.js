const assert = require('assert');
const { include } = require('../helpers/helpers');
include('app/js/fork/wanderer-sync');

const NOW = Date.parse('2026-12-04T22:40:00Z');
function link(extra) {
	return Object.assign({
		linkID: 7, baseUrl: 'https://wanderer.ltd', mapSlug: 'otherworld-chain', tokenHint: 'abcd', hasToken: true, intervalMin: 2, enabled: true, live: true,
		mapName: 'Otherworld Chain', mode: 'polling', sseStatus: '', lastEventAt: null, lastRunAt: '2026-12-04T22:37:00Z', lastSuccessAt: '2026-12-04T22:37:00Z',
		lastError: '', lastErrorAt: null, failures: 0, counts: { created: 7, adopted: 2, updated: 0, removed: 0, dismissed: 0, errors: 0, systems: 6, connections: 3, gates: 1, anomalies: 1,
			structuresRead: true, first: true, changedAt: '2026-12-04T22:37:00Z', byKind: { hole: { created: 2, adopted: 1 }, sig: { created: 1, adopted: 1 } } },
		nextRunAt: '2026-12-04T22:40:20Z', requestedAt: null, firstImportAt: '2026-12-04T22:37:00Z', homeSystemID: 31002238, unconnected: 2
	}, extra || {});
}
const rowsOf = (data, names) => wandererSync.statusRows(data, NOW, names || (() => 'J115405'));
const row = (rows, label) => (rows.find(r => r[0] === label) || [null, null])[1];

describe('wanderer-sync (Mask Admin > Wanderer)', () => {
	it('shows Wanderer refusing a test as the reason, not a failed request', () => {
		const bad = wandererSync.testMessage({ ok: false, error: 'Wanderer returned 401: are you sure the map has an active subscription? Wanderer opens the API only for maps with an active subscription' });
		assert.deepStrictEqual(bad, { ok: false, text: 'Wanderer returned 401: are you sure the map has an active subscription? Wanderer opens the API only for maps with an active subscription' });
		assert.deepStrictEqual(wandererSync.testMessage(undefined), { ok: false, text: 'No answer from Wanderer' });
		const good = wandererSync.testMessage({ ok: true, mapName: 'Otherworld Chain', systems: 6, connections: 3, structures: 1, structuresReadable: false });
		assert.strictEqual(good.ok, true);
		assert.strictEqual(good.text, 'Connected to Otherworld Chain: 6 systems, 3 wormhole connections, 1 structures (structures not readable). Nothing was changed.');
	});

	it('says how long ago', () => {
		assert.strictEqual(wandererSync.ago('2026-12-04T22:39:50Z', NOW), 'just now');
		assert.strictEqual(wandererSync.ago('2026-12-04T22:37:00Z', NOW), '3 min ago');
		assert.strictEqual(wandererSync.ago('2026-12-04T20:40:00Z', NOW), '2 h ago');
		assert.strictEqual(wandererSync.ago('2026-12-04T22:42:00Z', NOW), 'in 2 min');
		assert.strictEqual(wandererSync.ago(null, NOW), '');
	});

	it('names the mode', () => {
		assert.strictEqual(wandererSync.modeText(null), 'Not linked');
		assert.strictEqual(wandererSync.modeText(link(), true), 'Polling every 2 min');
		assert.strictEqual(wandererSync.modeText(link({ mode: 'live' }), true), 'Live (SSE), full check every 15 min');
		assert.strictEqual(wandererSync.modeText(link({ enabled: false }), true), 'Paused');
		assert.strictEqual(wandererSync.modeText(link({ firstImportAt: null }), true), 'Waiting for the first import');
		assert.strictEqual(wandererSync.modeText(link(), false), 'Off on this server (WANDERER_SYNC_ENABLED)');
	});

	it('shows the status: counts, what was not imported, home, problems; never the token', () => {
		const rows = rowsOf({ link: link(), serverEnabled: true });
		assert.ok(row(rows, 'Map').indexOf('Otherworld Chain') === 0);
		assert.strictEqual(row(rows, 'Last sync'), '3 min ago');
		assert.ok(row(rows, 'Last changes').startsWith("7 created, 2 adopted, 0 updated <span class='ws-dim'>3 min ago</span>"));
		assert.ok(row(rows, 'Last changes').indexOf('first import, no alerts') > 0);
		assert.ok(row(rows, 'Last changes').indexOf('holes: 2 created, 1 adopted; signatures: 1 created, 1 adopted') > 0);
		assert.strictEqual(row(rows, 'On the Wanderer map'), '6 systems, 3 wormhole connections, 1 gate / bridge links (not imported), 1 anomalies (not imported)');
		assert.ok(row(rows, 'Not connected').startsWith('2 systems on the Wanderer map'));
		assert.ok(row(rows, 'Home in Wanderer').startsWith('J115405'));
		assert.strictEqual(row(rows, 'Problem'), null);
		assert.strictEqual(row(rows, 'Next run'), 'in a few seconds');
		assert.ok(JSON.stringify(rows).indexOf('abcd') < 0);
		const bad = rowsOf({ link: link({ lastError: 'Token rejected <b>', lastErrorAt: '2026-12-04T22:38:00Z', mode: 'polling', sseStatus: 'Live updates need a subscribed Wanderer map' }), serverEnabled: true });
		assert.ok(row(bad, 'Problem').indexOf('Token rejected &lt;b&gt;') > 0);
		assert.ok(row(bad, 'Mode').indexOf('Live updates need a subscribed Wanderer map') > 0);
		assert.deepStrictEqual(rowsOf({ link: null }), []);
	});

	it("says what the last run did, and keeps the last changes from an earlier run", () => {
		const lastChange = { created: 0, adopted: 0, updated: 1, removed: 0, dismissed: 0, errors: 0, byKind: { hole: { updated: 1 } }, first: false, at: '2026-12-04T22:30:00Z' };
		const quiet = { created: 0, adopted: 0, updated: 0, removed: 0, dismissed: 0, errors: 0, systems: 6, connections: 3, gates: 0, anomalies: 0, structuresRead: true,
			first: false, byKind: {}, keptAlive: 0, lastChange: lastChange };
		let rows = rowsOf({ link: link({ counts: quiet }), serverEnabled: true });
		assert.strictEqual(row(rows, 'Last sync'), '3 min ago: nothing changed');
		assert.ok(row(rows, 'Last changes').startsWith("0 created, 1 updated <span class='ws-dim'>10 min ago</span>"), row(rows, 'Last changes'));
		assert.ok(row(rows, 'Last changes').indexOf('holes: 1 updated') > 0);
		const busy = Object.assign({}, quiet, { updated: 2, byKind: { hole: { updated: 2 } }, lastChange: Object.assign({}, lastChange, { updated: 2, at: '2026-12-04T22:37:00Z' }) });
		rows = rowsOf({ link: link({ counts: busy }), serverEnabled: true });
		assert.strictEqual(row(rows, 'Last sync'), '3 min ago: 0 created, 2 updated');
		assert.ok(row(rows, 'Last changes').startsWith("0 created, 2 updated <span class='ws-dim'>3 min ago</span>"));
		rows = rowsOf({ link: link({ counts: Object.assign({}, quiet, { lastChange: null }) }), serverEnabled: true });
		assert.strictEqual(row(rows, 'Last changes'), 'none yet');
		// a failed run after it: the run's counts are the last success's, so not said next to the failed run
		rows = rowsOf({ link: link({ counts: quiet, lastRunAt: '2026-12-04T22:39:00Z' }), serverEnabled: true });
		assert.strictEqual(row(rows, 'Last sync'), "1 min ago <span class='ws-dim'>(last success 3 min ago)</span>");
	});

	it('names what was left alone per kind, and no kind with nothing to say', () => {
		const ws = wandererSync;
		assert.strictEqual(ws.kindsText({ byKind: { sig: { dismissed: 1 }, hole: { updated: 2 } } }), 'holes: 2 updated; signatures: 1 left alone');
		assert.strictEqual(ws.kindsText({ byKind: { sig: { errors: 1 } } }), '');
	});

	it('offers to remove held objects only while removals are held, with their number', () => {
		const counts = Object.assign({}, link().counts, { held: { why: 'sigs', count: 12, releaseAt: '2026-12-04T22:52:00Z' } });
		const held = row(rowsOf({ link: link({ counts: counts }), serverEnabled: true }), 'Held back');
		assert.ok(held.startsWith('12 objects are no longer on the Wanderer map'));
		assert.ok(held.indexOf('in 12 min at the earliest') > 0);
		assert.ok(held.indexOf("class='ws-remove-held' data-count='12'") > 0);
		assert.strictEqual(row(rowsOf({ link: link(), serverEnabled: true }), 'Held back'), null, 'nothing held');
		const empty = Object.assign({}, link().counts, { held: { why: 'empty', count: 9, releaseAt: null } });
		assert.strictEqual(row(rowsOf({ link: link({ counts: empty }), serverEnabled: true }), 'Held back'), null, '"no systems" is never approvable');
		assert.strictEqual(row(rowsOf({ link: link({ counts: counts, enabled: false }), serverEnabled: true }), 'Held back'), null, 'paused');
		assert.strictEqual(wandererSync.heldQuestion(12), 'Remove 12 objects that are no longer on the Wanderer map?');
		assert.strictEqual(wandererSync.heldQuestion(1), 'Remove 1 object that is no longer on the Wanderer map?');
	});

	it('escapes what Wanderer sends', () => {
		const rows = rowsOf({ link: link({ mapName: '<img src=x onerror=alert(1)>' }), serverEnabled: true });
		assert.ok(row(rows, 'Map').indexOf('<img') < 0);
	});

	it('checks the form before sending', () => {
		assert.strictEqual(wandererSync.validate({ baseUrl: 'https://wanderer.ltd', mapSlug: 'x', token: 't' }, false), '');
		assert.strictEqual(wandererSync.validate({ baseUrl: 'https://wanderer.ltd', mapSlug: 'x', token: '' }, true), '', 'saved token kept');
		assert.ok(wandererSync.validate({ baseUrl: 'https://wanderer.ltd', mapSlug: 'x', token: '' }, false).startsWith('Paste'));
		assert.ok(wandererSync.validate({ baseUrl: 'wanderer.ltd', mapSlug: 'x', token: 't' }, false).startsWith('Enter the Wanderer address'));
		assert.ok(wandererSync.validate({ baseUrl: 'https://wanderer.ltd', mapSlug: ' ', token: 't' }, false).startsWith("Enter the map's slug"));
	});

	it('never puts the token in the form, only its hint', () => {
		const html = wandererSync.formHtml({ link: link(), intervals: [2, 5], defaults: { baseUrl: 'https://wanderer.ltd', intervalMin: 2 } });
		assert.ok(html.indexOf("placeholder='saved, ends ...abcd'") > 0);
		assert.ok(/type='password' id='ws-token-7'/.test(html), 'ids per link');
		assert.ok(html.indexOf("<option value='2' selected>") > 0);
		assert.ok(html.indexOf('Save') > 0 && html.indexOf('Cancel') > 0);
		const fresh = wandererSync.formHtml({ link: null, intervals: [1, 2], defaults: { baseUrl: 'https://wanderer.ltd', intervalMin: 2 } });
		assert.ok(fresh.indexOf('Save and import') > 0 && fresh.indexOf('Cancel') < 0 && fresh.indexOf("id='ws-url-new'") > 0);
		assert.ok(fresh.indexOf("value='https://wanderer.ltd'") > 0);
	});

	describe('several maps', () => {
		const base = { csrf: 'x', intervals: [1, 2, 5], defaults: { baseUrl: 'https://wanderer.ltd', intervalMin: 2 }, serverEnabled: true, maxLinks: 3 };
		it('takes answers with links (and the one link of an older answer)', () => {
			assert.deepStrictEqual(wandererSync.linksOf({ links: [link()] }).map(l => l.linkID), [7]);
			assert.deepStrictEqual(wandererSync.linksOf({ link: link() }).map(l => l.linkID), [7]);
			assert.deepStrictEqual(wandererSync.linksOf({ link: null }), []);
			assert.deepStrictEqual(wandererSync.linksOf(null), []);
		});
		it('shows one box per map, with its own buttons and form, then "Add a map"', () => {
			const html = wandererSync.pageHtml(Object.assign({}, base, { links: [link(), link({ linkID: 8, mapName: 'Bravo', mapSlug: 'bravo', direction: 'push', mode: 'push' })] }), NOW, () => 'J115405');
			assert.ok(html.indexOf("data-link='7'") > 0 && html.indexOf("data-link='8'") > 0 && html.indexOf("data-link='new'") > 0);
			assert.ok(html.indexOf('Otherworld Chain (Wanderer -&gt; Tripwire)') > 0 && html.indexOf('Bravo (Tripwire -&gt; Wanderer)') > 0);
			assert.strictEqual(html.split("class='ws-now'").length, 3, 'Sync now per map');
			assert.ok(html.indexOf("id='ws-token-8'") > 0 && html.indexOf("id='ws-token-new'") > 0);
			assert.ok(html.indexOf('Add a map...') > 0);
			assert.ok(html.indexOf('ends ...abcd') > 0 && html.indexOf('secret') < 0, 'never the token');
		});
		it('opens the form at once when nothing is linked, and says when the most are linked', () => {
			const none = wandererSync.pageHtml(Object.assign({}, base, { links: [] }), NOW);
			assert.ok(none.indexOf('No map linked yet') > 0 && none.indexOf('Add a map...') < 0 && none.indexOf("<div class='ws-form-box'>") > 0);
			const full = wandererSync.pageHtml(Object.assign({}, base, { links: [link(), link({ linkID: 8 }), link({ linkID: 9 })] }), NOW);
			assert.ok(full.indexOf("data-link='new'") < 0 && full.indexOf('3 maps are linked, the most') > 0);
		});
		it('names a paused link so', () => {
			assert.strictEqual(wandererSync.linkTitle(link({ enabled: false, direction: 'both' })), 'Otherworld Chain (both ways, paused)');
			assert.strictEqual(wandererSync.linkTitle(link({ mapName: '' })), 'otherworld-chain (Wanderer -> Tripwire)');
		});
		it('numbers the importing maps as their W marks do (only with several), not a push link', () => {
			const links = [link(), link({ linkID: 8, mapName: 'Bravo', direction: 'push' }), link({ linkID: 9, mapName: 'Charlie', direction: 'both' })];
			const data = Object.assign({}, base, { links: links });
			assert.deepStrictEqual(links.map(l => wandererSync.linkTitle(l, data)),
				['W1: Otherworld Chain (Wanderer -> Tripwire)', 'Bravo (Tripwire -> Wanderer)', 'W2: Charlie (both ways)']);
			const one = Object.assign({}, base, { links: [link(), links[1]] });
			assert.strictEqual(wandererSync.linkTitle(link(), one), 'Otherworld Chain (Wanderer -> Tripwire)');
		});
		it('asks keep or remove per link (radio names do not clash)', () => {
			assert.ok(wandererSync.disconnectHtml(link({ linkID: 8 })).indexOf("name='ws-keep-8'") > 0);
		});
	});

	it('asks keep or remove on disconnect, keep by default', () => {
		const html = wandererSync.disconnectHtml(link());
		assert.ok(/value='keep' checked/.test(html));
		assert.ok(html.indexOf("value='remove'") > 0);
	});

	describe('Tripwire -> Wanderer (push)', () => {
		const pushLink = (extra) => link(Object.assign({ direction: 'push', mode: 'push', live: false, homeSystemID: 0, unconnected: 0,
			counts: { created: 6, adopted: 5, updated: 0, removed: 0, dismissed: 1, errors: 0, pending: 0, systems: 4, connections: 2, holes: 2, signatures: 6, first: true,
				lastChange: { created: 6, adopted: 5, dismissed: 1, byKind: { conn: { created: 1, adopted: 1 }, sig: { created: 4 }, sys: { created: 1 } }, first: true, at: '2026-12-04T22:37:00Z' } } }, extra || {}));

		it('says it sends, not imports', () => {
			assert.strictEqual(wandererSync.isPush(pushLink()), true);
			assert.strictEqual(wandererSync.isPush(link()), false, 'links from before directions import');
			assert.strictEqual(wandererSync.modeText(pushLink(), true), 'Tripwire -> Wanderer: changes go out within seconds, full check every 2 min');
			assert.strictEqual(wandererSync.modeText(pushLink({ firstImportAt: null }), true), 'Waiting for the first push');
			assert.strictEqual(wandererSync.modeText(pushLink({ enabled: false }), true), 'Paused');
		});

		it('shows what was sent and what the Wanderer map has; nothing about imports', () => {
			const rows = rowsOf({ link: pushLink(), serverEnabled: true });
			assert.ok(row(rows, 'Last changes').startsWith("6 created, 5 adopted, 0 updated, 1 left alone (deleted in Wanderer) <span class='ws-dim'>3 min ago</span> <span class='ws-dim'>(first push)</span>"), row(rows, 'Last changes'));
			assert.ok(row(rows, 'Last changes').indexOf('connections: 1 created, 1 adopted; systems: 1 created') > 0, row(rows, 'Last changes'));
			assert.strictEqual(row(rows, 'From Tripwire'), '2 holes between known systems, 6 signatures');
			assert.strictEqual(row(rows, 'On the Wanderer map'), '4 systems, 2 wormhole connections');
			const one = rowsOf({ link: pushLink({ counts: { systems: 1, connections: 1, holes: 1, signatures: 1 } }), serverEnabled: true });
			assert.strictEqual(row(one, 'From Tripwire'), '1 hole between known systems, 1 signature');
			assert.strictEqual(row(one, 'On the Wanderer map'), '1 system, 1 wormhole connection');
			assert.strictEqual(row(rows, 'Next full check'), 'in a few seconds');
			assert.strictEqual(row(rows, 'Not connected'), null);
			assert.strictEqual(row(rows, 'Held back'), null);
			assert.strictEqual(wandererSync.countsText({ created: 0, updated: 1, pending: 30 }, true), '0 created, 1 updated, 30 waiting for the next run');
		});

		it('offers the direction in the form, with the push words when pushing', () => {
			const html = wandererSync.formHtml({ link: pushLink(), intervals: [1, 2, 5] });
			assert.ok(html.indexOf("<table class='ws-form ws-push' ") === 0);
			assert.ok(html.indexOf("<option value='push' selected>") > 0);
			const fresh = wandererSync.formHtml({ link: null });
			assert.ok(fresh.indexOf("<option value='pull' selected>") > 0, 'import by default');
			assert.strictEqual(wandererSync.saveLabel(null, 'push'), 'Save and push');
			assert.strictEqual(wandererSync.saveLabel(null, 'pull'), 'Save and import');
			assert.strictEqual(wandererSync.saveLabel(pushLink(), 'push'), 'Save');
		});

		it('disconnecting a push link leaves the Wanderer map as it is', () => {
			const html = wandererSync.disconnectHtml(pushLink());
			assert.ok(html.indexOf('What was sent stays on the Wanderer map') > 0);
			assert.ok(html.indexOf("value='remove'") < 0);
		});
	});

	describe('Both ways', () => {
		const sent = { created: 2, adopted: 4, updated: 1, removed: 0, dismissed: 0, errors: 0, pending: 0, systems: 6, connections: 3, holes: 3, signatures: 5,
			lastChange: { created: 2, adopted: 4, updated: 1, byKind: { conn: { created: 1, adopted: 1 }, sig: { created: 1, updated: 1 } }, at: '2026-12-04T22:36:00Z' } };
		const bothLink = (extra) => link(Object.assign({ direction: 'both', homeSystemID: 0, unconnected: 0,
			counts: { created: 0, adopted: 0, updated: 0, removed: 0, dismissed: 0, errors: 0, systems: 6, connections: 3, gates: 0, anomalies: 0, structuresRead: true,
				lastChange: null, push: sent } }, extra || {}));

		it('is neither an import nor a push link, and says both', () => {
			assert.strictEqual(wandererSync.isBoth(bothLink()), true);
			assert.strictEqual(wandererSync.isPush(bothLink()), false);
			assert.strictEqual(wandererSync.isBoth(link()), false);
			assert.strictEqual(wandererSync.direction('both'), 'both');
			assert.strictEqual(wandererSync.direction('push'), 'push');
			assert.strictEqual(wandererSync.direction('anything'), 'pull');
			assert.strictEqual(wandererSync.modeText(bothLink(), true), 'Both ways: changes go out within seconds and come in every 2 min');
			assert.strictEqual(wandererSync.modeText(bothLink({ mode: 'live' }), true), 'Both ways: changes go out within seconds and come in live (SSE), full check every 2 min', 'the full check runs at the interval');
			assert.strictEqual(wandererSync.modeText(bothLink({ firstImportAt: null }), true), 'Waiting for the first sync');
			assert.strictEqual(wandererSync.modeText(bothLink({ enabled: false }), true), 'Paused');
		});

		it('shows what came in and what went out', () => {
			const rows = rowsOf({ link: bothLink(), serverEnabled: true });
			assert.strictEqual(row(rows, 'Last sync'), '3 min ago: out 2 created, 4 linked, 1 updated', 'what both had is linked, not adopted');
			assert.ok(row(rows, 'Sent to Wanderer').startsWith("2 created, 4 linked, 1 updated <span class='ws-dim'>4 min ago</span>"), row(rows, 'Sent to Wanderer'));
			assert.ok(row(rows, 'Sent to Wanderer').indexOf('signatures: 1 created, 1 updated; connections: 1 created, 1 linked') > 0);
			assert.strictEqual(row(rows, 'From Tripwire'), '3 holes between known systems, 5 signatures');
			assert.strictEqual(row(rows, 'On the Wanderer map'), '6 systems, 3 wormhole connections', 'the import rows stay');
			assert.strictEqual(row(rows, 'Next run'), 'in a few seconds');
			assert.strictEqual(row(rowsOf({ link: bothLink({ mode: 'live' }), serverEnabled: true }), 'Next full check'), 'in a few seconds', 'shown also when live');
			const both = rowsOf({ link: bothLink({ counts: Object.assign({}, bothLink().counts, { created: 1, lastChange: { created: 1 } }) }), serverEnabled: true });
			assert.strictEqual(row(both, 'Last sync'), '3 min ago: in 1 created, 0 updated; out 2 created, 4 linked, 1 updated');
			const quiet = rowsOf({ link: bothLink({ counts: Object.assign({}, bothLink().counts, { push: { holes: 0, signatures: 0, lastChange: null } }) }), serverEnabled: true });
			assert.strictEqual(row(quiet, 'Last sync'), '3 min ago: nothing changed');
			assert.strictEqual(row(quiet, 'Sent to Wanderer'), 'nothing yet');
			assert.strictEqual(row(rowsOf({ link: link(), serverEnabled: true }), 'Sent to Wanderer'), null, 'import links send nothing');
		});

		it('offers both ways in the form, with the import rows and both-ways words', () => {
			const html = wandererSync.formHtml({ link: bothLink(), intervals: [1, 2, 5] });
			assert.ok(html.indexOf("<table class='ws-form ws-both' ") === 0);
			assert.ok(html.indexOf("<option value='both' selected>") > 0);
			assert.ok(html.indexOf("<option value='pull' selected>") < 0);
			assert.ok(html.indexOf("this mask's map and Wanderer in step") > 0);
			assert.ok(html.indexOf("<span class='ws-dim'>import &lt;-&gt; push starts the link afresh; to or from both ways keeps what the sync knows</span>") > 0, 'the direction hint');
			assert.strictEqual(wandererSync.saveLabel(null, 'both'), 'Save and sync');
			assert.ok(wandererSync.savedText('both').indexOf('(no alerts)') > 0);
		});

		it('held removals of the import can be approved; disconnecting may remove what came in', () => {
			const held = bothLink({ counts: Object.assign({}, bothLink().counts, { held: { why: 'many', count: 4 } }) });
			assert.deepStrictEqual(wandererSync.heldOf(held), { count: 4, releaseAt: null });
			const html = wandererSync.disconnectHtml(bothLink());
			assert.ok(html.indexOf("value='remove'") > 0);
			assert.ok(html.indexOf('What was sent stays on the Wanderer map') > 0);
		});
	});
	describe('error history and Discord alerts (#207)', () => {
		const discord = { ok: true, why: '', webhooks: [{ id: 4, name: '#ops' }, { id: 9, name: '#wanderer' }], runs: 3, minutes: 5 };
		const history = [
			{ source: 'run', dir: '', kind: 'recovered', error: '', repeats: 1, firstAt: '2026-12-04T20:40:00Z', lastAt: '2026-12-04T22:38:00Z' },
			{ source: 'run', dir: 'send', kind: 'problem', error: 'Sending to Wanderer: Access refused (403)', repeats: 12, firstAt: '2026-12-04T19:40:00Z', lastAt: '2026-12-04T22:38:00Z' },
			{ source: 'run', dir: 'import', kind: 'problem', error: 'Token rejected: check the Map API token (401)', repeats: 1, firstAt: '2026-12-04T20:40:00Z', lastAt: '2026-12-04T20:40:00Z' },
			{ source: 'live', dir: 'import', kind: 'problem', error: 'Live updates: token rejected <b>', repeats: 2, firstAt: '2026-12-04T20:41:00Z', lastAt: '2026-12-04T20:51:00Z' }
		];

		it('groups repeats: x12, first 3 h ago, last 2 min ago', () => {
			assert.strictEqual(wandererSync.whenText(history[1], NOW), 'x12, first 3 h ago, last 2 min ago');
			assert.strictEqual(wandererSync.whenText(history[2], NOW), '2 h ago');
		});

		it('says where a problem came from', () => {
			assert.deepStrictEqual(history.slice(1).map(wandererSync.sourceText), ['Sending to Wanderer', 'Import', 'Live updates']);
		});

		it('lists problems and recoveries, escaped, newest first', () => {
			const html = wandererSync.historyHtml(link({ history: history }), NOW);
			assert.ok(html.indexOf('Recent problems and recoveries') > 0);
			assert.ok(html.indexOf('Working again, after 2 h of problems') > 0, html);
			assert.ok(html.indexOf("<tr class='ws-recovered'>") < html.indexOf('Access refused'));
			assert.ok(html.indexOf('Live updates: token rejected &lt;b&gt;') > 0);
			assert.strictEqual(html.indexOf('<b>'), -1);
			assert.strictEqual(wandererSync.historyHtml(link({ history: [] }), NOW), '');
			assert.strictEqual(wandererSync.historyHtml(link(), NOW), '');
		});

		it('shows the history under the status', () => {
			const html = wandererSync.statusHtml({ discord: discord }, link({ history: history }), NOW, () => '');
			assert.ok(html.indexOf('ws-status-table') < html.indexOf('ws-history'));
		});

		it('says whether alerts are on, where to, and when one went out', () => {
			const on = row(rowsOf({ link: link({ alertDiscord: true, alertWebhookID: 9 }), discord: discord }), 'Discord alerts');
			assert.ok(on.indexOf('on, to #wanderer') === 0, on);
			assert.ok(on.indexOf('once after 3 runs in a row with a problem over 5 min') > 0);
			const fallback = row(rowsOf({ link: link({ alertDiscord: true, alertWebhookID: 77 }), discord: discord }), 'Discord alerts');
			assert.ok(fallback.indexOf('on, to #ops') === 0, 'a webhook that is gone: the first that works');
			const told = row(rowsOf({ link: link({ alertDiscord: true, alertWebhookID: 0, alertedAt: '2026-12-04T22:30:00Z' }), discord: discord }), 'Discord alerts');
			assert.ok(told.indexOf('posted the problem to Discord 10 min ago') > 0, told);
			assert.ok(row(rowsOf({ link: link({ alertDiscord: false }), discord: discord }), 'Discord alerts').indexOf('off') === 0);
		});

		it('explains why there are no alerts without Discord', () => {
			const none = row(rowsOf({ link: link({ alertDiscord: true }), discord: { ok: false, why: 'webhook', webhooks: [] } }), 'Discord alerts');
			assert.ok(none.indexOf('off') === 0 && none.indexOf('Mask Admin &gt; Discord') > 0, none);
			const priv = row(rowsOf({ link: link({ alertDiscord: true }), discord: { ok: false, why: 'mask', webhooks: [] } }), 'Discord alerts');
			assert.ok(priv.indexOf('only corporation masks') > 0, priv);
		});

		it('offers the tick in the form only when the mask has Discord, on by default', () => {
			const fresh = wandererSync.formHtml({ link: null, discord: discord }, 'new');
			assert.ok(/class='ws-alert' checked/.test(fresh));
			assert.ok(fresh.indexOf("<option value='4' selected>#ops</option>") > 0, 'several webhooks: a choice, the first picked');
			const one = wandererSync.formHtml({ link: null, discord: Object.assign({}, discord, { webhooks: [{ id: 4, name: '#ops' }] }) }, 'new');
			assert.strictEqual(one.indexOf('ws-alert-hook'), -1, 'one webhook: no choice');
			const unticked = wandererSync.formHtml({ link: link({ alertDiscord: false, alertWebhookID: 9 }), discord: discord });
			assert.ok(/class='ws-alert'>/.test(unticked));
			assert.ok(unticked.indexOf("<option value='9' selected>#wanderer</option>") > 0);
			const none = wandererSync.formHtml({ link: null, discord: { ok: false, why: 'webhook', webhooks: [] } }, 'new');
			assert.strictEqual(none.indexOf('ws-alert'), -1);
			assert.ok(none.indexOf('set up a Discord webhook in Mask Admin &gt; Discord') > 0);
			const old = wandererSync.formHtml({ link: null }, 'new');
			assert.strictEqual(old.indexOf('ws-alert'), -1, 'an answer without discord: no tick');
		});

		it('only the corporation admins get the tick (a granted admin sees whether alerts are on)', () => {
			const granted = Object.assign({}, discord, { webhooks: [], canChange: false });
			const html = wandererSync.formHtml({ link: link({ alertDiscord: true }), discord: granted });
			assert.strictEqual(html.indexOf('ws-alert'), -1);
			assert.ok(html.indexOf('Alerts on. Only your corporation') > 0, html);
			assert.ok(row(rowsOf({ link: link({ alertDiscord: true }), discord: granted }), 'Discord alerts').indexOf('on') === 0);
		});

		it('tracks turning alerts on or off', () => {
			assert.strictEqual(wandererSync.alertAction(null, { alertDiscord: true }), null, 'a new link on the default: no choice');
			assert.strictEqual(wandererSync.alertAction(null, { alertDiscord: false }), 'alerts_off');
			assert.strictEqual(wandererSync.alertAction(link({ alertDiscord: true }), { alertDiscord: true }), null);
			assert.strictEqual(wandererSync.alertAction(link({ alertDiscord: true }), { alertDiscord: false }), 'alerts_off');
			assert.strictEqual(wandererSync.alertAction(link({ alertDiscord: false }), { alertDiscord: true }), 'alerts_on');
			assert.strictEqual(wandererSync.alertAction(link(), {}), null, 'no tick in the form');
		});
	});

	describe('one system (#221)', () => {
		const SYSTEMS = { 31002238: { name: 'J115405' }, 31000005: { name: 'J105246' }, 30000142: { name: 'Jita' }, 5: { name: 'C3' } };
		const find = (name) => { for (const k in SYSTEMS) { if (SYSTEMS[k].name.toUpperCase() === String(name).toUpperCase()) { return Number(k); } } return null; };
		let had;
		beforeEach(() => { had = Object.getOwnPropertyDescriptor(global, 'appData'); global.appData = { systems: SYSTEMS }; });
		afterEach(() => { if (had) { Object.defineProperty(global, 'appData', had); } else { delete global.appData; } });

		it('reads a link\'s scope: a solar system or the whole chain', () => {
			assert.strictEqual(wandererSync.scopeOf(link({ scopeSystemID: 31002238 })), 31002238);
			assert.strictEqual(wandererSync.scopeOf(link({ scopeSystemID: 0 })), 0);
			assert.strictEqual(wandererSync.scopeOf(link()), 0, 'a link from before #221');
			assert.strictEqual(wandererSync.scopeOf(link({ scopeSystemID: 5 })), 0, 'a class index is not a system');
			assert.strictEqual(wandererSync.scopeOf(null), 0);
		});

		it('picks the system typed in the form', () => {
			assert.deepStrictEqual(wandererSync.pickScope('chain', 'J115405', SYSTEMS, find), { id: 0, error: '' });
			assert.deepStrictEqual(wandererSync.pickScope('one', ' j115405 ', SYSTEMS, find), { id: 31002238, error: '' });
			assert.deepStrictEqual(wandererSync.pickScope('one', 'Jita', SYSTEMS, null), { id: 30000142, error: '' }, 'by name without the route lookup');
			assert.deepStrictEqual(wandererSync.pickScope('one', '31000005', SYSTEMS, find), { id: 31000005, error: '' });
			assert.ok(wandererSync.pickScope('one', '', SYSTEMS, find).error.startsWith('Type the system'));
			assert.deepStrictEqual(wandererSync.pickScope('one', 'Nowhere', SYSTEMS, find), { id: 0, error: 'Unknown system "Nowhere"' });
			assert.ok(wandererSync.pickScope('one', 'C3', SYSTEMS, find).error.startsWith('Unknown system'), 'a class is not a system');
			assert.ok(wandererSync.pickScope('one', '31009999', SYSTEMS, find).error.startsWith('Unknown system'));
			assert.ok(wandererSync.pickScope('one', 'AD001', Object.assign({ 32000001: { name: 'AD001' } }, SYSTEMS), find).error.startsWith("Wanderer can't map AD001"), 'an Abyssal system');
			assert.ok(wandererSync.pickScope('one', 'V-001', Object.assign({ 34000001: { name: 'V-001' } }, SYSTEMS), find).error.startsWith("Wanderer can't map V-001"), 'a Void system');
		});

		it('refuses to save a one-system link with no system', () => {
			assert.ok(wandererSync.validate({ baseUrl: 'https://wanderer.ltd', mapSlug: 'x', token: 't', scopeError: 'Unknown system "x"' }, false).startsWith('Unknown system'));
		});

		it('shows the scope in the form, the title and the status', () => {
			const one = wandererSync.formHtml({ link: link({ scopeSystemID: 31002238 }), intervals: [2], defaults: { baseUrl: 'https://wanderer.ltd', intervalMin: 2 } });
			assert.ok(one.includes("data-scope-was='31002238'"), 'the form keeps the system it is drawn with, for the save');
			assert.ok(one.includes("class='ws-form ws-one'"));
			assert.ok(one.includes("<option value='one' selected>"));
			assert.ok(one.includes("value='J115405'"));
			const whole = wandererSync.formHtml({ link: link(), intervals: [2], defaults: { baseUrl: 'https://wanderer.ltd', intervalMin: 2 } });
			assert.ok(!whole.includes('ws-one\''));
			assert.ok(whole.includes("<option value='chain' selected>"));
			assert.strictEqual(wandererSync.linkTitle(link({ scopeSystemID: 31002238, enabled: false, direction: 'both' })), 'Otherworld Chain (both ways, J115405\'s chain, paused)');
			assert.strictEqual(wandererSync.linkTitle(link({ scopeSystemID: 31002238 })), 'Otherworld Chain (Wanderer -> Tripwire, J115405\'s chain)');
			assert.strictEqual(row(rowsOf({ link: link({ scopeSystemID: 31002238 }) }), 'Syncs'), 'The chain around J115405 on the Wanderer map: the systems its holes lead to, any number of jumps away, their holes, signatures, notes and structures');
			assert.strictEqual(row(rowsOf({ link: link() }), 'Syncs'), null, 'nothing for a whole-chain link');
			assert.ok(row(rowsOf({ link: link() }), 'Not connected'), 'a whole-chain link says what it can\'t draw');
			assert.strictEqual(row(rowsOf({ link: link({ scopeSystemID: 31002238 }) }), 'Not connected'), null, 'a link for one system\'s chain leaves the rest out by design');
			assert.ok(wandererSync.scopeText(link({ scopeSystemID: 31002238, direction: 'push' })).includes('locked'));
			assert.ok(wandererSync.scopeText(link({ scopeSystemID: 31002238, direction: 'both' })).startsWith('The chain around J115405, both ways'));
			assert.ok(one.includes('>The chain around one system</option>'), 'the option\'s text');
			assert.ok(one.includes("is removed <span class='ws-push-only'>from the Wanderer map</span><span class='ws-pull-only ws-not-both'>from Tripwire</span><span class='ws-both-only'>from the Wanderer map and from Tripwire</span>, except the mask's home, systems Wanderer users locked and what is still connected to them<span class='ws-push-only'> or to another part of the map</span><span class='ws-both-only'> or to another part of the map</span>."), 'what drops off the chain is removed (#226)');
			assert.strictEqual(wandererSync.scopeText(link()), 'The whole chain');
		});

		it('says when the push\'s lock could not be taken off', () => {
			assert.strictEqual(wandererSync.unlockText({ unlockFailed: ['J120335'] }), " Couldn't unlock J120335 on the Wanderer map: unlock it there, or Wanderer keeps it.");
			assert.strictEqual(wandererSync.unlockText({ unlockFailed: [] }), '');
			assert.strictEqual(wandererSync.unlockText({}), '');
		});

		it('says in the test whether the system is on the map, and its chain there', () => {
			const base = { ok: true, mapName: 'M', systems: 6, connections: 3, structures: 1, structuresReadable: true };
			assert.strictEqual(wandererSync.testMessage(Object.assign({ scope: { systemID: 31002238, onMap: true, systems: 3, connections: 2, signatures: 1 } }, base)).text,
				'Connected to M: 6 systems, 3 wormhole connections, 1 structures. J115405 is on the map; its chain there: 3 systems, 2 connections, 1 signature. Nothing was changed.');
			assert.strictEqual(wandererSync.testMessage(Object.assign({ scope: { systemID: 31002238, onMap: false, systems: 0, connections: 0, signatures: 0 } }, base)).text,
				"Connected to M: 6 systems, 3 wormhole connections, 1 structures. J115405 isn't on the map (a push adds it and its chain, an import waits for it). Nothing was changed.");
			assert.strictEqual(wandererSync.testMessage(Object.assign({ scope: null }, base)).text, 'Connected to M: 6 systems, 3 wormhole connections, 1 structures. Nothing was changed.');
		});
	});
});
