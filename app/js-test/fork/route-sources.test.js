const assert = require('assert');
const { include } = require('../helpers/helpers');
include('app/js/fork/rally');
include('app/js/fork/route-hole-filters');
include('app/js/fork/favourites-panel');
include('app/js/fork/autopilot-route');
include('app/js/fork/route-sources');
include('app/js/fork/thera-route');
include('app/js/fork/favourites-route-strip');

// Favourite routes through Tripwire, EVE-Scout and Wanderer maps (#209)
const rs = routeSources;
const tr = theraRoute;
const THERA = 31000005;
// High-sec line A - B - C - D - E - F - G - H (7 gate jumps), X: 1 jump from A, Y: 1 jump from H; J-space J1, J2, J3
const A = 30000001, B = 30000002, C = 30000003, D = 30000004, E = 30000005, F = 30000006, G = 30000007, H = 30000008,
	X = 30000011, Y = 30000012, J1 = 31000100, J2 = 31000200, J3 = 31000300;
const hs = name => ({ name: name, security: 0.9, regionID: 10000001 });
const systems = {
	[A]: hs('A'), [B]: hs('B'), [C]: hs('C'), [D]: hs('D'), [E]: hs('E'), [F]: hs('F'), [G]: hs('G'), [H]: hs('H'), [X]: hs('X'), [Y]: hs('Y'),
	[THERA]: { name: 'Thera', security: -0.99, regionID: 11000031, class: 12 },
	[J1]: { name: 'J1', security: -0.99, regionID: 11000001, class: 3 },
	[J2]: { name: 'J2', security: -0.99, regionID: 11000001, class: 3 },
	[J3]: { name: 'J3', security: -0.99, regionID: 11000001, class: 5 }
};
const gateMap = {};
const gate = (a, b) => {
	(gateMap[a - 30000000] = gateMap[a - 30000000] || {})[b - 30000000] = 1;
	(gateMap[b - 30000000] = gateMap[b - 30000000] || {})[a - 30000000] = 1;
};
[[A, B], [B, C], [C, D], [D, E], [E, F], [F, G], [G, H], [A, X], [H, Y]].forEach(p => gate(p[0], p[1]));
const name = id => (systems[id] || {}).name || String(id);

const NOW = Date.parse('2026-12-07T12:00:00Z');
const iso = msAgo => new Date(NOW - msAgo).toISOString();
const hoursFromNow = h => new Date(NOW + h * 3600000).toISOString();
function link(id, hub, other, extra) {
	return Object.assign({
		id: String(id), wh_type: 'Q063', wh_exits_outward: true, max_ship_size: 'large', expires_at: hoursFromNow(10), remaining_hours: 10,
		signature_type: 'wormhole', out_system_id: hub, out_signature: 'HUB-' + id, in_system_id: other, in_signature: 'OUT-' + id,
		updated_at: iso(3600000)
	}, extra || {});
}
// The holes route_graph.php answers for one map
function hole(a, b, extra) {
	return Object.assign({ a: a, b: b, type: null, size: 'L', eol: false, life: true, mass: 'stable', sigA: 'ABC-123', sigB: 'XYZ-789', updated: Math.floor((NOW - 600000) / 1000) }, extra || {});
}
function graph(holes, extra) {
	return { maps: [Object.assign({ linkID: 7, name: 'Otherworld Chain', direction: 'pull', fetchedAt: iso(60000), stale: false, holes: holes }, extra || {})] };
}
const filters = (o) => routeHoleFilters.settings({ routeHoleFilters: o || {} });

/** A route from `from` to `to` over the gates, chain connections, EVE-Scout links and Wanderer holes */
function route(o) {
	const fs = o.filters || filters();
	const result = tr.search({
		sources: o.sources || [A], gateMap: gateMap, systems: systems, safe: false, connections: o.connections || [],
		links: o.links || [], extra: rs.wandererEdges(o.graph || { maps: [] }, rs.settings(o.options || {}), o.sizeOf || null),
		chainJudge: o.chainJudge || null, chainUpdated: o.chainUpdated || null, now: NOW,
		judge: h => rs.judge(h, fs, !!o.oneWay)
	});
	return tr.plan(tr.pathTo(result, o.to || H), 'shortest');
}

describe('Route sources (#209)', () => {
	describe('settings', () => {
		it('every source on by default', () => assert.deepEqual(rs.settings({}), { tripwire: true, eveScout: true, wanderer: {} }));
		it('no options', () => assert.deepEqual(rs.settings(undefined), { tripwire: true, eveScout: true, wanderer: {} }));
		it('sources switched off', () => assert.deepEqual(rs.settings({ routeSources: { tripwire: false, eveScout: false, wanderer: { 7: false, 8: true, x: false } } }),
			{ tripwire: false, eveScout: false, wanderer: { 7: false } }));
		it('a map is on unless switched off', () => {
			const s = rs.settings({ routeSources: { wanderer: { 7: false } } });
			assert.deepEqual([rs.wandererOn(s, 7), rs.wandererOn(s, '7'), rs.wandererOn(s, 8)], [false, false, true]);
		});
	});

	describe('stale data', () => {
		it('15 minutes by default', () => assert.equal(rs.STALE_MS, 900000));
		it('fresh, stale, never loaded', () => assert.deepEqual([rs.stale(NOW - 60000, NOW), rs.stale(NOW - 16 * 60000, NOW), rs.stale(0, NOW)], [false, true, true]));
		it('a map the server says is stale gives no holes', () => assert.deepEqual(rs.wandererEdges(graph([hole(J1, H)], { stale: true }), rs.settings({})), []));
	});

	describe("the server's clock (review round 3)", () => {
		const g = { now: '2026-12-07T12:00:00Z', maps: [] };
		it("a browser clock 20 minutes fast: the server's time, plus the time since the answer", () =>
			assert.equal(rs.serverNow(g, NOW + 20 * 60000, NOW + 20 * 60000 + 30000), NOW + 30000));
		it("no server time: the browser's", () => assert.equal(rs.serverNow({ maps: [] }, NOW, NOW + 5), NOW + 5));
		it('a map read 5 minutes ago stays in with the browser 20 minutes fast', () => {
			const graph5 = Object.assign(graph([hole(J1, H)], { fetchedAt: iso(5 * 60000) }), { staleAfter: 900, now: new Date(NOW).toISOString() });
			const browser = NOW + 20 * 60000;
			assert.equal(rs.wandererEdges(graph5, rs.settings({}), null, rs.serverNow(graph5, browser, browser)).length, 1);
		});
	});

	describe('Wanderer holes', () => {
		const sizeOf = type => ({ H296: 'XL', D382: 'M' })[type] || null;
		it('as route edges', () => {
			const e = rs.wandererEdges(graph([hole(J1, H)]), rs.settings({}), sizeOf);
			assert.deepEqual(e.map(x => [x.kind, x.a, x.b, x.linkID, x.mapName, x.updated]), [['wanderer', J1, H, 7, 'Otherworld Chain', NOW - 600000]]);
			assert.deepEqual(e[0].hole, { type: null, size: 'L', eol: false, crit: false, mass: 'stable', sigA: 'ABC-123', sigB: 'XYZ-789', unknownSize: false, unknownLife: false, unknownMass: true });
		});
		it('a known type gives the size (over Wanderer\'s ship size)', () => assert.equal(rs.wandererEdges(graph([hole(J1, H, { type: 'H296', size: 'M' })]), rs.settings({}), sizeOf)[0].hole.size, 'XL'));
		it('size and life not known: flagged', () => {
			const h = rs.wandererEdges(graph([hole(J1, H, { size: null, life: false })]), rs.settings({}), sizeOf)[0].hole;
			assert.deepEqual([h.size, h.unknownSize, h.unknownLife], [null, true, true]);
			assert.equal(rs.flags(h), 'size unknown, life unknown');
		});
		it('EOL is known life', () => assert.equal(rs.wandererEdges(graph([hole(J1, H, { eol: true, life: true })]), rs.settings({}))[0].hole.unknownLife, false));
		it('critical mass', () => assert.equal(rs.wandererEdges(graph([hole(J1, H, { mass: 'critical' })]), rs.settings({}))[0].hole.crit, true));
		// review round 2: Wanderer's mass status starts "normal", so stable is no news; destab / critical are
		it('mass: stable unknown, destab and critical known', () => assert.deepEqual(['stable', 'destab', 'critical'].map(m =>
			rs.wandererEdges(graph([hole(J1, H, { mass: m })]), rs.settings({}))[0].hole.unknownMass), [true, false, false]));
		it("a map read longer ago than the server's limit (+2 min) is left out, also from an answer that said fresh", () => {
			const g = t => Object.assign(graph([hole(J1, H)], { fetchedAt: iso(t) }), { staleAfter: 900 });
			assert.deepEqual([rs.wandererEdges(g(16 * 60000), rs.settings({}), null, NOW).length, rs.wandererEdges(g(18 * 60000), rs.settings({}), null, NOW).length,
				rs.wandererEdges(g(18 * 60000), rs.settings({})).length], [1, 0, 1]);
		});
		it('a map switched off in Settings: none', () => assert.deepEqual(rs.wandererEdges(graph([hole(J1, H)]), rs.settings({ routeSources: { wanderer: { 7: false } } })), []));
		it('junk left out', () => assert.equal(rs.wandererEdges(graph([hole(J1, J1), hole(null, H), null, hole(J1, 40000000)]), rs.settings({})).length, 0));
		it('no graph', () => assert.deepEqual(rs.wandererEdges(null, rs.settings({})), []));
		it('labels', () => assert.deepEqual([rs.label({ kind: 'chain' }), rs.label({ kind: 'scout' }), rs.label({ kind: 'wanderer', mapName: 'Otherworld Chain' })],
			['Tripwire', 'EVE-Scout', 'Wanderer: Otherworld Chain']));
	});

	describe('same hole on two sources: one edge, freshest data wins', () => {
		const eol = { all: [{ key: 'eol' }], avoid: [{ key: 'eol' }] }, clean = { all: [], avoid: [] };
		const preserve = { all: [{ key: 'preserve' }], avoid: [{ key: 'preserve' }] };
		const crit = { all: [{ key: 'crit' }], avoid: [{ key: 'crit' }] }, small = { all: [{ key: 'small' }], avoid: [{ key: 'small' }] };
		it('on the chain and on a map, the map fresher: the chain edge stays, with the map\'s state', () => {
			const out = rs.merge([
				{ kind: 'chain', a: J1, b: H, line: 3, updated: 100, judged: preserve },
				{ kind: 'wanderer', a: H, b: J1, linkID: 7, mapName: 'M', updated: 200, hole: { eol: true }, judged: eol }
			]);
			assert.equal(out.length, 1);
			assert.deepEqual([out[0].kind, out[0].line, out[0].stateFrom, out[0].alsoOn], ['chain', 3, 'Wanderer: M', ['Wanderer: M']]);
			assert.deepEqual(out[0].judged.avoid.map(r => r.key), ['preserve', 'eol']);	// Tripwire's own flag kept
		});
		it('the chain fresher: its own state', () => {
			const out = rs.merge([
				{ kind: 'chain', a: J1, b: H, line: 3, updated: 300, judged: clean },
				{ kind: 'wanderer', a: J1, b: H, linkID: 7, updated: 200, hole: { eol: true }, judged: eol }
			]);
			assert.deepEqual([out.length, out[0].judged, out[0].stateFrom], [1, clean, undefined]);
		});
		it('two maps: the fresher map\'s copy', () => {
			const out = rs.merge([
				{ kind: 'wanderer', a: J1, b: H, linkID: 7, mapName: 'Old', updated: 100, judged: eol },
				{ kind: 'wanderer', a: J1, b: H, linkID: 8, mapName: 'New', updated: 200, judged: clean }
			]);
			assert.deepEqual(out.map(e => [e.linkID, e.alsoOn]), [[8, ['Wanderer: Old']]]);
		});
		it('equally fresh: a Wanderer map before EVE-Scout', () => {
			const out = rs.merge([
				{ kind: 'scout', a: J1, b: THERA, updated: 100, judged: clean },
				{ kind: 'wanderer', a: THERA, b: J1, linkID: 7, mapName: 'M', updated: 100, judged: clean }
			]);
			assert.deepEqual(out.map(e => e.kind), ['wanderer']);
		});
		it('different pairs are kept apart', () => assert.equal(rs.merge([{ kind: 'wanderer', a: J1, b: H }, { kind: 'wanderer', a: J1, b: J2 }]).length, 2));
		it('two chain holes between the same systems: a fresher map copy changes neither (review round 2)', () => {
			const out = rs.merge([
				{ kind: 'chain', a: J1, b: J2, line: 0, updated: 1000, judged: eol },
				{ kind: 'chain', a: J1, b: J2, line: 1, updated: 1000, judged: clean },
				{ kind: 'wanderer', a: J1, b: J2, linkID: 7, mapName: 'M', updated: 5000, hole: { size: 'L' }, judged: clean }
			]);
			assert.deepEqual(out.map(e => [e.line, e.judged.avoid.length, e.stateFrom]), [[0, 1, undefined], [1, 0, undefined]]);
		});
		it("chain critical, a fresher map copy with mass 'stable' (Wanderer's default): still critical (review round 2)", () => {
			const w = rs.wandererEdges(graph([hole(J1, H, { updated: Math.floor(NOW / 1000) })]), rs.settings({}))[0];
			const out = rs.merge([{ kind: 'chain', a: J1, b: H, line: 3, updated: 100, judged: crit }, Object.assign({}, w, { judged: clean })]);
			assert.deepEqual(out[0].judged.avoid.map(r => r.key), ['crit']);
		});
		// review round 3: each state from the freshest copy that can tell it, for chain holes too; the hole's fields follow
		it('chain (stable), a map (critical, fresher), EVE-Scout (newest, no mass): critical, from the map', () => {
			const out = rs.merge([
				{ kind: 'chain', a: J1, b: THERA, line: 3, updated: 100, judged: clean },
				{ kind: 'wanderer', a: J1, b: THERA, linkID: 7, mapName: 'M', updated: 200, hole: { size: 'L', crit: true, mass: 'critical', unknownMass: false }, judged: crit },
				{ kind: 'scout', a: J1, b: THERA, updated: 300, hole: rs.scoutHole('L', 10), judged: clean }
			]);
			assert.deepEqual([out[0].kind, out[0].judged.avoid.map(r => r.key), out[0].stateFrom], ['chain', ['crit'], 'EVE-Scout']);
		});
		it('a map with no size set and an older EVE-Scout copy that knows it: the kept hole says the size too', () => {
			const out = rs.merge([
				{ kind: 'wanderer', a: J1, b: THERA, linkID: 7, mapName: 'M', updated: 300, hole: { size: null, unknownSize: true, unknownLife: false }, judged: clean },
				{ kind: 'scout', a: J1, b: THERA, updated: 200, hole: rs.scoutHole('M', 10), judged: small }
			]);
			assert.deepEqual([out[0].kind, out[0].judged.avoid.map(r => r.key), out[0].hole.size, out[0].hole.unknownSize, rs.flags(out[0].hole)],
				['wanderer', ['small'], 'M', false, '']);
		});
		// review round 6: what Tripwire can't tell of a chain hole (its size, type not known) from any copy, also an older one
		it('chain size unknown, an older EVE-Scout copy says medium: too small', () => {
			const out = rs.merge([
				{ kind: 'chain', a: J1, b: THERA, line: 3, updated: 200000, hole: { unknownSize: true }, judged: clean },
				{ kind: 'scout', a: J1, b: THERA, updated: 100000, hole: rs.scoutHole('M', 10), judged: small }
			]);
			assert.deepEqual([out[0].kind, out[0].judged.avoid.map(r => r.key), out[0].hole.size], ['chain', ['small'], 'M']);
		});
		it('chain size known, an older copy: the chain decides', () => {
			const out = rs.merge([
				{ kind: 'chain', a: J1, b: THERA, line: 3, updated: 200000, hole: { unknownSize: false }, judged: clean },
				{ kind: 'scout', a: J1, b: THERA, updated: 100000, hole: rs.scoutHole('M', 10), judged: small }
			]);
			assert.deepEqual(out[0].judged.avoid, []);
		});
		it('holeEdges gives chain holes what Tripwire can tell (chainHole)', () => {
			const e = tr.holeEdges({ connections: [[J1, H, [], 0]], chainHole: () => ({ unknownSize: true }), now: NOW });
			assert.deepEqual(e[0].hole, { unknownSize: true });
		});
		// A fresher copy that can't tell a state (EVE-Scout: mass; a map: no size or life set) doesn't wipe it (review round 1)
		it('chain critical, EVE-Scout fresher (no mass): still critical', () => {
			const out = rs.merge([
				{ kind: 'chain', a: J1, b: THERA, line: 3, updated: 100, judged: crit },
				{ kind: 'scout', a: J1, b: THERA, updated: 200, hole: rs.scoutHole('XL', 10), judged: clean }
			]);
			assert.deepEqual(out[0].judged.avoid.map(r => r.key), ['crit']);
		});
		it('chain too small, a map fresher with no size set: still too small', () => {
			const out = rs.merge([
				{ kind: 'chain', a: J1, b: H, line: 3, updated: 100, judged: small },
				{ kind: 'wanderer', a: J1, b: H, linkID: 7, updated: 200, hole: { size: null, unknownSize: true, unknownLife: false }, judged: clean }
			]);
			assert.deepEqual(out[0].judged.avoid.map(r => r.key), ['small']);
		});
		it('chain EOL, a map fresher with no life set: still EOL; with life set (not EOL): the map wins', () => {
			const unknownLife = rs.merge([
				{ kind: 'chain', a: J1, b: H, line: 3, updated: 100, judged: eol },
				{ kind: 'wanderer', a: J1, b: H, linkID: 7, updated: 200, hole: { size: 'L', unknownLife: true }, judged: clean }
			]);
			const knownLife = rs.merge([
				{ kind: 'chain', a: J1, b: H, line: 3, updated: 100, judged: eol },
				{ kind: 'wanderer', a: J1, b: H, linkID: 7, updated: 200, hole: { size: 'L', unknownLife: false }, judged: clean }
			]);
			assert.deepEqual([unknownLife[0].judged.avoid.map(r => r.key), knownLife[0].judged.avoid], [['eol'], []]);
		});
		it('a map says critical, EVE-Scout fresher (no mass): critical kept from the map', () => {
			const out = rs.merge([
				{ kind: 'wanderer', a: J1, b: THERA, linkID: 7, mapName: 'M', updated: 100, hole: { size: 'L' }, judged: crit },
				{ kind: 'scout', a: J1, b: THERA, updated: 200, hole: rs.scoutHole('L', 10), judged: clean }
			]);
			assert.deepEqual([out[0].kind, out[0].judged.avoid.map(r => r.key)], ['scout', ['crit']]);
		});
	});

	describe("mixed / usesWanderer (when the panel names every leg's source)", () => {
		const plan = kinds => ({ edges: kinds.map(k => ({ kind: k })) });
		it('chain holes and gates only: not mixed', () => {
			assert.equal(rs.mixed(plan(['chain', 'gate', 'chain'])), false);
			assert.equal(rs.mixed(plan(['gate'])), false);
		});
		it('EVE-Scout only (with gates): not mixed', () => assert.equal(rs.mixed(plan(['gate', 'scout', 'gate'])), false));
		it('chain and EVE-Scout: mixed', () => assert.equal(rs.mixed(plan(['chain', 'scout'])), true));
		it('any Wanderer hole: mixed (its leg must name the map), and usesWanderer', () => {
			assert.equal(rs.mixed(plan(['wanderer'])), true);
			assert.equal(rs.usesWanderer(plan(['gate', 'wanderer'])), true);
			assert.equal(rs.usesWanderer(plan(['chain', 'scout'])), false);
		});
		it('no plan or no edges: false', () => {
			[null, undefined, {}, { edges: null }].forEach(p => { assert.equal(rs.mixed(p), false); assert.equal(rs.usesWanderer(p), false); });
		});
	});

	describe('routes over every source', () => {
		it('a Wanderer hole is used when it is shorter (J1 → H in one jump)', () => {
			const p = route({ sources: [J1], graph: graph([hole(J1, H)]) });
			assert.equal(p.total, 1);
			assert.equal(tr.planText(p), '1wh(W)');
			assert.equal(p.wanderer, 1);
			assert.equal(rs.viaText(p, name), 'via H (Wanderer: Otherworld Chain)');
		});
		it('mixed: chain, gates, Thera (EVE-Scout), Wanderer, gates; every leg names its source', () => {
			// J2 (start) -chain- A -1g- X -Thera- ... Thera -Wanderer- J3 -Wanderer- G -1g- H
			const p = route({ sources: [J2], connections: [[String(J2), String(A), [], 4]], links: [link(1, THERA, X)],
				graph: graph([hole(THERA, J3), hole(J3, G, { size: null })]) });
			assert.equal(tr.planText(p), '1wh → 1g → Thera → 2wh(W) → 1g');
			assert.equal(rs.viaText(p, name), 'via A (Tripwire) → X (1g) → Thera (EVE-Scout) → J3 (Wanderer: Otherworld Chain) → G (Wanderer: Otherworld Chain, size unknown) → H (1g)');
			assert.deepEqual(p.lineIndexes, [4]);
			assert.deepEqual(p.legs.map(l => l.path), [[A, X], [G, H]]);
		});
		it('only routes that use another source are returned (the chain alone is the panel\'s own plan)', () => assert.equal(route({ sources: [J1], connections: [[String(J1), String(H), [], 0]] }), null));
		it('ties: the chain\'s hole over an equally long Wanderer one', () => {
			// J1 -> J2 by the chain or by the map, then J2 -> H on the map
			const p = route({ sources: [J1], connections: [[String(J1), String(J2), [], 0]], graph: graph([hole(J1, J2, { sigA: 'AAA-111' }), hole(J2, H)]) });
			assert.equal(rs.viaText(p, name), 'via J2 (Tripwire) → H (Wanderer: Otherworld Chain)');
		});
		it('ties: better() keeps the chain\'s own route when the lengths are equal', () => {
			const p = route({ sources: [J1], graph: graph([hole(J1, H)]) });
			assert.equal(tr.better({ status: 'ok', total: 1, holeBad: 0 }, p), false);
			assert.equal(tr.better({ status: 'ok', total: 2, holeBad: 0 }, p), true);
		});
		it('route filters apply to Wanderer holes: an EOL hole is avoided when a clean way exists', () => {
			const p = route({ sources: [J1], graph: graph([hole(J1, H, { eol: true }), hole(J1, J2), hole(J2, H)]) });
			assert.deepEqual([p.total, p.holeBad], [2, 0]);
		});
		it('... and used (with a note) when there is no other way', () => {
			const p = route({ sources: [J1], graph: graph([hole(J1, H, { eol: true })]) });
			assert.deepEqual([p.total, p.holeBad], [1, 1]);
			assert.equal(p.holeNote, 'No route avoiding EOL — this one uses 1 EOL hole');
		});
		it('... critical mass too', () => assert.equal(route({ sources: [J1], graph: graph([hole(J1, H, { mass: 'critical' }), hole(J1, J2), hole(J2, H)]) }).total, 2));
		it('... too small for the ship (Wanderer size known)', () => {
			const fs = routeHoleFilters.settings({ theraRoute: { shipSize: 'L' } });
			assert.equal(route({ sources: [J1], filters: fs, graph: graph([hole(J1, H, { size: 'M' }), hole(J1, J2), hole(J2, H)]) }).total, 2);
		});
		it('... an unknown size is not avoided (but flagged)', () => {
			const fs = routeHoleFilters.settings({ theraRoute: { shipSize: 'L' } });
			const p = route({ sources: [J1], filters: fs, graph: graph([hole(J1, H, { size: null })]) });
			assert.deepEqual([p.total, p.holeBad], [1, 0]);
			assert.ok(rs.viaText(p, name).indexOf('size unknown') > 0);
		});
		it('... One-way allows EOL holes', () => assert.deepEqual([route({ sources: [J1], oneWay: true, graph: graph([hole(J1, H, { eol: true }), hole(J1, J2), hole(J2, H)]) }).total], [1]));
		it('... and the chain\'s holes on a mixed route: an EOL chain hole is marked', () => {
			const judge = () => ({ all: [{ key: 'eol', label: 'EOL hole', short: 'EOL', noun: 'EOL hole' }], avoid: [{ key: 'eol', label: 'EOL hole', short: 'EOL', noun: 'EOL hole' }] });
			const p = route({ sources: [J1], connections: [[String(J1), String(J2), [], 5]], chainJudge: judge, graph: graph([hole(J2, H)]) });
			assert.deepEqual([p.holeBad, Object.keys(p.holeMarks)], [1, ['5']]);
		});
		it('a hole on the chain and on a map is one edge, drawn as the chain\'s', () => {
			const p = route({ sources: [J1], connections: [[String(J1), String(J2), [], 0]], chainUpdated: () => NOW, graph: graph([hole(J1, J2), hole(J2, H)]) });
			assert.deepEqual(p.edges.map(e => e.kind), ['chain', 'wanderer']);
			assert.deepEqual(p.lineIndexes, [0]);
		});
		it('a map switched off is not used', () => assert.equal(route({ sources: [J1], graph: graph([hole(J1, H)]), options: { routeSources: { wanderer: { 7: false } } } }), null));
	});

	describe('Set route in game, strip and chips', () => {
		const p = route({ sources: [A], graph: graph([hole(X, J1, { sigA: 'ABC-123', sigB: 'XYZ-789' }), hole(J1, Y, { sigA: 'JJJ-111', sigB: null, size: null })]) });
		it('the route: 1g, 2 Wanderer holes, 1g', () => assert.equal(tr.planText(p), '1g → 2wh(W) → 1g'));
		it('gate legs: take the Wanderer holes yourself', () => {
			const legs = tr.gateLegs(p);
			assert.deepEqual(legs.map(l => [l.from, l.to]), [[A, X], [Y, H]]);
			assert.ok(tr.legTitle(legs[0], name).indexOf('Then take the wormholes from X yourself and send leg 2 after them.') > 0);
		});
		it('autopilotRoute.scoutLeg sends each gate leg', () => assert.deepEqual(autopilotRoute.scoutLeg(p, 1).path, [Y, H]));
		const steps = tr.stripSteps(p, NOW);
		it('strip steps carry the source, the sig on the side you jump from, the hole', () => {
			assert.deepEqual(steps.map(s => [s.kind, s.source, s.sig]), [['gate', undefined, undefined], ['wormhole', 'Wanderer: Otherworld Chain', 'ABC-123'],
				['wormhole', 'Wanderer: Otherworld Chain', 'JJJ-111'], ['gate', undefined, undefined]]);
			assert.equal(steps[2].hole, 'size unknown');
		});
		it('markers: Wanderer hops say so in the tooltip and are marked', () => {
			const m = favouritesRouteStrip.markers(steps, id => systems[id] || null, () => '', () => ({ label: '' }));
			assert.equal(m[1].title, 'Jump 2 of 4: Wormhole (Wanderer: Otherworld Chain) → J1 C3 · warp to ABC-123 in X · max L');
			assert.deepEqual(m.map(x => !!x.wanderer), [false, true, true, false]);
			assert.ok(favouritesRouteStrip.markersHtml(m).indexOf('fav-mk-src-wanderer') > 0);
		});
		it('signature chips for the Wanderer holes whose signature is known', () => {
			const chips = tr.warpSigs(p, name, NOW);
			assert.deepEqual(chips.map(c => [c.sig, c.where, c.to, c.source]), [['ABC-123', 'X', 'J1', 'Wanderer: Otherworld Chain'], ['JJJ-111', 'J1', 'Y', 'Wanderer: Otherworld Chain']]);
			assert.ok(favouritesRouteStrip.sigChipsHtml(chips).indexOf("fav-sig fav-sig-wanderer") > 0);
		});
		it('the sig on the far side when the hole is crossed from b to a', () => {
			const back = route({ sources: [Y], to: A, graph: graph([hole(X, J1, { sigA: 'ABC-123', sigB: 'XYZ-789' }), hole(J1, Y, { sigA: 'JJJ-111', sigB: 'YYY-222' })]) });
			assert.deepEqual(tr.warpSigs(back, name, NOW).map(c => c.sig), ['YYY-222', 'XYZ-789']);
		});
		it('detail names the map', () => assert.ok(tr.planDetail(p, 'H', name, NOW).indexOf('2 wormhole jumps to Y (Wanderer: Otherworld Chain)') > 0));
		it('map names are escaped in the chips', () => {
			const html = favouritesRouteStrip.sigChipsHtml([{ sig: 'ABC-123', where: 'X', to: 'Y', source: "Wanderer: <b>'x'</b>" }]);
			assert.ok(html.indexOf('<b>') < 0);
		});
	});

	// Review round 1: "freshest data wins" also for routes over the chain alone (the panel's own chain plan)
	describe('chain holes judged with a fresher copy (chainStates / applyChainStates)', () => {
		const connections = [[J1, H, [], 0], [J1, J2, [], 1], [J2, H, [], 2]];
		const lines = [[1, 0, [], 'w0'], [2, 0, [], 'w1'], [3, 2, [], 'w2']];
		const opts = { routeHoleFilters: { eol: true } };
		const fresherEol = () => rs.wandererEdges(graph([hole(J1, H, { eol: true, updated: Math.floor(NOW / 1000) })]), rs.settings({}));
		const inputsFor = ctx => ({ connections: connections, extra: fresherEol(), now: NOW,
			chainJudge: c => routeHoleFilters.entryFor(ctx, c), chainUpdated: () => NOW - 3600000,
			judge: h => rs.judge(h, routeHoleFilters.settings(opts), false) });
		it('a clean chain hole a fresher map says is EOL: judged EOL', () => {
			const ctx = routeHoleFilters.makeContext(lines, opts, {});
			const states = tr.chainStates(inputsFor(ctx));
			assert.deepEqual(Object.keys(states), ['0']);
			assert.deepEqual(states[0].avoid.map(r => r.key), ['eol']);
		});
		it('the chain-only route then avoids it (2 holes, not the EOL one)', () => {
			const before = routeHoleFilters.route(connections, J1, H, routeHoleFilters.makeContext(lines, opts, {}));
			const ctx = routeHoleFilters.makeContext(lines, opts, {});
			tr.applyChainStates(ctx, tr.chainStates(inputsFor(ctx)));
			const after = routeHoleFilters.route(connections, J1, H, ctx);
			assert.deepEqual([before.path, after.path, after.bad], [[0], [1, 2], 0]);
		});
		it('the chain fresher than the map: nothing changes', () => {
			const ctx = routeHoleFilters.makeContext(lines, opts, {});
			const inp = Object.assign(inputsFor(ctx), { chainUpdated: () => NOW + 1000 });
			assert.deepEqual(tr.chainStates(inp), {});
		});
	});

	// Review round 5: a Thera hole EVE-Scout lists but Routes through rejects isn't taken from a Wanderer map either
	describe('EVE-Scout links Routes through rejects', () => {
		it('their pairs', () => {
			const ok = link(1, THERA, J1), no = link(2, THERA, J2);
			assert.deepEqual(tr.rejectedPairs([ok, no], [ok]), { [rs.pairKey(J2, THERA)]: true });
		});
		it("a map's copy of a rejected EVE-Scout hole is left out; other map holes stay", () => {
			const extra = rs.wandererEdges(graph([hole(J2, THERA), hole(J1, H)]), rs.settings({}));
			const edges = tr.holeEdges({ extra: extra, rejected: { [rs.pairKey(J2, THERA)]: true }, now: NOW });
			assert.deepEqual(edges.map(e => rs.pairKey(e.a, e.b)), [rs.pairKey(J1, H)]);
		});
	});

	// Review round 1: Settings > Routes use, EVE-Scout
	describe('EVE-Scout on or off', () => {
		const list = [link(1, THERA, J1)];
		it('off: no EVE-Scout links', () => assert.deepEqual(tr.scoutLinks(list, NOW - 60000, NOW, false), []));
		it('on and fresh: the links', () => assert.strictEqual(tr.scoutLinks(list, NOW - 60000, NOW, true), list));
		it('on but the last good fetch over 15 minutes ago (or never): none', () =>
			assert.deepEqual([tr.scoutLinks(list, NOW - 16 * 60000, NOW, true), tr.scoutLinks(list, 0, NOW, true)], [[], []]));
		it('EVE-Scout lines drawn on the chain: left out when a hub is ticked, or when EVE-Scout is off', () => {
			const hubs = { thera: true, turnur: false }, none = { thera: false, turnur: false };
			assert.deepEqual([tr.dropsScout(hubs, true), tr.dropsScout(none, false), tr.dropsScout(none, true)], [true, true, false]);
		});
	});

	describe('Favourites panel', () => {
		const fp = favouritesPanel;
		// Chain: J1 (you) - A (k-space exit, line 0); favourite H: 7 gates from A, or one hole J1 -> H on a Wanderer map
		const rows = [
			{ c: [{ v: 1, systemID: J1, f: "<div class='node '></div>" }, { v: null }] },
			{ c: [{ v: 2, systemID: A, f: "<div class='node '></div>" }, { v: 1 }], pathHome: [{ systemID: J1 }, { systemID: A }] }
		];
		const lines = [[2, 1, [], 10]];
		const distances = (id, safe) => fp.gateDistances(gateMap, systems, id, safe, null);
		const scoutWith = g => (ctx, favID, mode) => tr.plan(tr.pathTo(tr.search({ sources: [ctx.start], gateMap: gateMap, systems: systems, safe: mode === 'safe',
			connections: ctx.connections, extra: rs.wandererEdges(g, rs.settings({})), now: NOW }), favID), mode);
		const decorate = (g, dropScout) => {
			const result = { map: { rows: JSON.parse(JSON.stringify(rows)) }, lines: JSON.parse(JSON.stringify(lines)) };
			return fp.decorate(result, [{ systemID: H, mode: 'shortest' }], J1, [{ systemID: A, nodeID: 2 }], distances, systems, null, scoutWith(g), dropScout);
		};
		it('a Wanderer hole beats the chain + gates', () => {
			const routes = decorate(graph([hole(J1, H)]));
			assert.deepEqual([routes[H].shortest.kind, fp.planText(routes[H].shortest)], ['scout', '1wh(W)']);
		});
		it("the chain route stays when the Wanderer one is as long (tie: the mask's own chain)", () => {
			const routes = decorate(graph([hole(G, H)]));	// 1wh + 6g + 1wh(W) = 8 = 1wh + 7g
			assert.equal(fp.planText(routes[H].shortest), '1wh → 7g');
		});
		it('dropScout can be given apart from the scout function', () => {
			const withES = [[2, 1, [], 10], [2, 1, [], 'ES-1']];
			const ctx = fp.context({ map: { rows: rows }, lines: withES }, J1, [], distances, systems, null, false);
			assert.equal(ctx.connections.length, 2);
		});
		it('the context has its chain holes freshened (theraRoute.freshenChain) before plans use them', () => {
			let seen = null;
			global.theraRoute.freshenChain = ctx => { seen = ctx; };
			try {
				const ctx = fp.context({ map: { rows: rows }, lines: lines }, J1, [], distances, systems, null, false);
				assert.strictEqual(seen, ctx);
			} finally { delete global.theraRoute.freshenChain; }
		});
		it('Settings > Routes use, Tripwire chain off: no chain wormholes', () => {
			global.routeSources.useChain = () => false;
			try {
				const ctx = fp.context({ map: { rows: rows }, lines: lines }, J1, [], distances, systems, null, false);
				assert.deepEqual(ctx.connections, []);
			} finally { delete global.routeSources.useChain; }
		});
	});
});
