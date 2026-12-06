const assert = require('assert');
const { include } = require('../helpers/helpers');
include('app/js/fork/wanderer-marks');

const HOME = 31002238, C2 = 31000376, AMAMAKE = 30002537, THERA = 31000005;
function node(v, systemID, type) { return { v: v, systemID: systemID, f: "<div id='node" + v + "' data-nodeid='" + systemID + "' class='node '><h4 class='nodeType'>" + type + "</h4></div>" }; }
/** Home -> C2 (hole 11, from Wanderer), C2 -> Amamake (hole 12, Tripwire's own), Home -> Thera (EVE-Scout, no hole id) */
function chainResult() {
	return {
		map: { rows: [
			{ c: [node(1, HOME, ''), { v: null }] },
			{ c: [node(2, C2, 'D383'), { v: 1 }] },
			{ c: [node(3, AMAMAKE, 'A239'), { v: 2 }] },
			{ c: [node(4, THERA, 'L005'), { v: 1 }] }
		] },
		lines: [[2, 1, ['eol'], 11], [3, 2, [], 12], [4, 1, [], 'evescout-1']]
	};
}
const STATE = { map: 'Otherworld <Chain>', synced: '2026-12-04T22:31:05Z', s: { 101: 1, 102: 1, 201: 2, 301: 3 } };

describe('wanderer-marks', () => {
	afterEach(() => { wandererMarks.state = null; });

	it('is on unless turned off', () => {
		assert.strictEqual(wandererMarks.enabled(null), true);
		assert.strictEqual(wandererMarks.enabled({}), true);
		assert.strictEqual(wandererMarks.enabled({ wanderer: { marks: { enabled: true } } }), true);
		assert.strictEqual(wandererMarks.enabled({ wanderer: { marks: { enabled: false } } }), false);
	});

	it('takes the marks only from answers with signatures, and drops them when the link is gone', () => {
		assert.strictEqual(wandererMarks.receive({ sync: 'x' }), false);
		assert.strictEqual(wandererMarks.state, null);
		assert.strictEqual(wandererMarks.receive({ signatures: {}, wanderer: STATE }), true);
		assert.strictEqual(wandererMarks.state.map, 'Otherworld <Chain>');
		assert.strictEqual(wandererMarks.receive({ signatures: {}, wanderer: STATE }), false, 'unchanged');
		assert.strictEqual(wandererMarks.receive({ chainUpdate: true }), false, 'no signatures: keep');
		assert.ok(wandererMarks.state);
		assert.strictEqual(wandererMarks.receive({ signatures: {} }), true, 'disconnected');
		assert.strictEqual(wandererMarks.state, null);
	});

	it('marks signatures and holes (adopted wins for the tooltip)', () => {
		assert.strictEqual(wandererMarks.ofSig(101, STATE), 1);
		assert.strictEqual(wandererMarks.ofSig('201', STATE), 2);
		assert.strictEqual(wandererMarks.ofSig(999, STATE), 0);
		assert.strictEqual(wandererMarks.ofSig(101, null), 0);
		assert.strictEqual(wandererMarks.ofHole({ initialID: 101, secondaryID: 102 }, STATE), 1);
		assert.strictEqual(wandererMarks.ofHole({ initialID: 999, secondaryID: 201 }, STATE), 2);
		assert.strictEqual(wandererMarks.ofHole({ initialID: 998, secondaryID: 999 }, STATE), 0);
	});

	it('knows the holes of the quiet first import (no chain alerts for them)', () => {
		assert.strictEqual(wandererMarks.quietHole({ sigA: { id: '301' }, sigB: { id: '302' } }, STATE), true);
		assert.strictEqual(wandererMarks.quietHole({ sigA: { id: '101' }, sigB: { id: '102' } }, STATE), false);
		assert.strictEqual(wandererMarks.quietHole({ sigA: { id: '301' } }, null), false);
	});

	it('says where it is from and when, in EVE time', () => {
		const now = Date.parse('2026-12-04T23:00:00Z');
		assert.strictEqual(wandererMarks.time('2026-12-04T22:31:05Z', now), '22:31');
		assert.strictEqual(wandererMarks.time('2026-12-03T08:05:00Z', now), '3 Dec 08:05');
		assert.strictEqual(wandererMarks.time(null, now), '');
		assert.ok(wandererMarks.title(1, STATE, now).startsWith('From Wanderer: Otherworld <Chain>, synced 22:31 EVE.'));
		assert.ok(/in Tripwire already/.test(wandererMarks.title(2, STATE, now)));
		assert.ok(wandererMarks.title(1, { map: '', synced: null, s: {} }, now).startsWith('From Wanderer: the linked map.'));
		const badge = wandererMarks.badge(1, STATE, now);
		assert.ok(badge.indexOf('Otherworld &lt;Chain&gt;') > 0 && badge.indexOf('<Chain>') < 0, 'map name escaped');
		assert.ok(/>W<\/span>$/.test(badge));
	});

	it('says which map a mark is from when several are linked', () => {
		const two = { map: 'Alpha', synced: '2026-12-04T22:31:05Z', s: { 101: 1, 102: 1, 201: 2 }, l: { 101: 0, 102: 0, 201: 1 },
			maps: [{ map: 'Alpha', synced: '2026-12-04T22:31:05Z' }, { map: 'Bravo <B>', synced: '2026-12-04T22:35:00Z' }] };
		const now = Date.parse('2026-12-04T23:00:00Z');
		assert.deepStrictEqual(wandererMarks.mapOf([201], two), { map: 'Bravo <B>', synced: '2026-12-04T22:35:00Z', n: 2, of: 2 });
		assert.deepStrictEqual(wandererMarks.mapOf([999, 101], two), { map: 'Alpha', synced: '2026-12-04T22:31:05Z', n: 1, of: 2 }, 'the first id that has one');
		assert.strictEqual(wandererMarks.label(two, [201]), 'W2');
		assert.strictEqual(wandererMarks.label(two, [101]), 'W1');
		assert.ok(wandererMarks.title(2, two, now, [201]).startsWith('From Wanderer: Bravo <B> (map 2 of 2), synced 22:35 EVE.'));
		const badge = wandererMarks.badge(1, two, now, '', [201]);
		assert.ok(/>W2<\/span>$/.test(badge) && badge.indexOf('Bravo &lt;B&gt;') > 0);
		// one map (and answers from before several maps): plain W, the map's name
		assert.strictEqual(wandererMarks.label(STATE, [101]), 'W');
		assert.deepStrictEqual(wandererMarks.mapOf([101], STATE), { map: 'Otherworld <Chain>', synced: '2026-12-04T22:31:05Z', n: 1, of: 1 });
		assert.strictEqual(wandererMarks.receive({ signatures: {}, wanderer: two }), true);
		assert.deepStrictEqual(wandererMarks.state.l, two.l);
		assert.strictEqual(wandererMarks.state.maps.length, 2);
	});

	it('gives the badge the hole it is for', () => {
		const r = chainResult();
		const seen = [];
		wandererMarks.flag(r, id => (id === 11 ? 1 : 0), (mark, wh) => { seen.push([mark, wh]); return 'W'; });
		assert.deepStrictEqual(seen, [[1, 11]]);
	});

	it('flags the far node and line of a hole from Wanderer only (not Tripwire holes or EVE-Scout links)', () => {
		const r = chainResult();
		const n = wandererMarks.flag(r, id => (id === 11 ? 1 : 0), () => "<span class='wanderer-badge'>W</span>");
		assert.strictEqual(n, 1);
		assert.deepStrictEqual(r.lines[0][2], ['eol', 'wanderer-hole']);
		assert.deepStrictEqual(r.lines[1][2], []);
		assert.deepStrictEqual(r.lines[2][2], []);
		assert.ok(r.map.rows[1].c[0].f.indexOf("class='node wanderer-node ") > 0);
		assert.ok(r.map.rows[1].c[0].f.indexOf("D383 <span class='wanderer-badge'>W</span></h4>") > 0);
		assert.ok(r.map.rows[2].c[0].f.indexOf('wanderer') < 0);
		assert.ok(r.map.rows[3].c[0].f.indexOf('wanderer') < 0);
		// drawn again from the same result: no second badge
		wandererMarks.flag(r, id => (id === 11 ? 1 : 0), () => "<span class='wanderer-badge'>W</span>");
		assert.strictEqual(r.map.rows[1].c[0].f.split('wanderer-badge').length, 2);
		assert.deepStrictEqual(r.lines[0][2], ['eol', 'wanderer-hole']);
	});

	it('leaves a map without Wanderer holes alone', () => {
		const r = chainResult();
		const before = JSON.stringify(r);
		assert.strictEqual(wandererMarks.flag(r, () => 0, () => 'W'), 0);
		assert.strictEqual(JSON.stringify(r), before);
		assert.strictEqual(wandererMarks.flag(null, () => 1, () => 'W'), 0);
	});
});
