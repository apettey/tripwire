const assert = require('assert');
const { include } = require('../helpers/helpers');
include('app/js/fork/chain-map-renderer-graph');
include('app/js/fork/loop-rings');

// chain.nodes()-like rows, as in chain-map-renderer-graph.test.js: [id, parent, systemID, name, classes?]; "~K162" = not
// named on the parent's side; far: { rowId: the name of the signature in the row's own system }
const markup = (id, systemID, name, classes, parent) => "<div id='node" + id + "' data-nodeid='" + systemID + "'"
	+ (parent ? " data-sigid='" + (1000 + id) + "' data-inSigid='" + (3000 + id) + "'" : '') + " class='node " + (classes || []).join(' ') + "'>"
	+ "<h4 class='nodeSystem'>J" + systemID + "</h4><h4 class='nodeType'>" + (name === undefined ? '&nbsp;' : String(name).replace(/^~/, '')) + "</h4></div>";
function chainOf(list, mods, far) {
	const rows = list.map(r => {
		const row = { c: [{ v: r[0], f: markup(r[0], r[2], r[3], r[4], r[1]), systemID: r[2] }, { v: r[1] }] };
		if (r[1] !== null) { row.pathHome = [{ systemID: r[2], sigIndex: 3000 + r[0], name: r[3] && r[3][0] !== '~' ? r[3] : '' }]; }
		return row;
	});
	const lines = list.filter(r => r[1] !== null).map(r => [r[0], r[1], (mods || {})[r[0]] || [], 1000 + r[0]]);
	const systemOf = {};
	list.forEach(r => { systemOf[r[0]] = r[2]; });
	const holeSides = holeId => {
		const r = list.filter(x => 1000 + x[0] === holeId)[0];
		return r ? [{ systemID: systemOf[r[1]], id: 3000 + r[0], name: r[3] && r[3][0] !== '~' ? r[3] : '' },
			{ systemID: r[2], id: 5000 + r[0], name: (far || {})[r[0]] || '' }] : [];
	};
	return { map: { rows: rows }, lines: lines, holeSides: holeSides };
}
const userCase = chainOf([
	[1, null, '31000001'],
	[2, 1, '31000010', 'A'], [3, 1, '31000020', 'D'],
	[4, 2, '31000011', 'AA'], [5, 3, '31000021', 'DE'],
	[6, 4, '31000012', 'AAA'], [7, 5, '31000099', 'DEA'],
	[8, 6, '31000013', 'AAAB'], [9, 7, '31000014', '~K162'],
	[10, 8, '31000014', 'AAABC', ['loop']]
], null, { 9: 'AAABCA' });
const prep = (c, collapsed, opts) => loopRings.forLayout(c.map, c.lines, collapsed || [], opts || {}, c.holeSides);

describe('Loop rings in the tree layouts', () => {
	it('on unless switched off; off leaves the rows to the layout as they are', () => {
		assert.ok(loopRings.enabled({}));
		assert.ok(loopRings.enabled({ loopRings: {} }));
		assert.ok(!loopRings.enabled({ loopRings: { enabled: false } }));
		assert.strictEqual(prep(userCase, [], { loopRings: { enabled: false } }), null);
		assert.ok(loopRings.shown({ loopRings: { enabled: false }, chain: { renderer: 'graph' } }), 'Graph always draws them');
		assert.ok(!loopRings.shown({ loopRings: { enabled: false }, chain: { renderer: 'radial' } }));
	});
	it('every system once, parents before children, re-parented by the hole names', () => {
		const p = prep(userCase);
		const rows = p.map.rows.map(r => [r.c[0].v, r.c[1].v, r.c[0].systemID]);
		assert.strictEqual(rows.length, 9);
		assert.strictEqual(new Set(rows.map(r => r[2])).size, 9);
		const seen = {};
		rows.forEach(r => { assert.ok(r[1] === null || seen[r[1]], 'parent first: ' + r); seen[r[0]] = true; });
		// AAABC's system hangs from AAAB by the hole AAABC (the loop row 10), not from DEA's system by K162 (row 9)
		assert.deepStrictEqual(rows.filter(r => r[2] === '31000014')[0], [10, 8, '31000014']);
		assert.deepStrictEqual(p.lines.filter(l => l[0] === 10)[0], [10, 8, [], 1010], 'the line of the hole it hangs from');
		assert.strictEqual(p.lines.length, 8);
		assert.ok(p.lines.every(l => l[1] !== null));
	});
	it('the holes closing loops are extra edges; the shared system shows the other name as its own element', () => {
		const p = prep(userCase);
		assert.strictEqual(p.extras.length, 1);
		const x = p.extras[0];
		assert.deepStrictEqual([x.id, x.child, x.parent, x.line, x.offset], [9, 7, 10, [9, 10, [], 1009], 0]);
		assert.strictEqual(x.edge.name, 'AAABCA');
		const dea = p.map.rows.filter(r => r.c[0].v === 7)[0].c[0].f;
		assert.ok(dea.indexOf("<span class='nodeAlsoHole' data-sigid='1009' data-inSigid='5009'>") > 0, dea);
		assert.ok(dea.indexOf('signature: 5009') > 0, 'the signature link');
		const aaabc = p.map.rows.filter(r => r.c[0].v === 10)[0].c[0].f;
		assert.ok(aaabc.indexOf("<h4 class='nodeType'>AAABC</h4>") > 0 && aaabc.indexOf("data-sigid='1010'") > 0, aaabc);
		assert.strictEqual(p.layoutId(p.graph.byId[9]), 10);
		assert.strictEqual(p.graph.components[0].cycles[0].holes, 9);
	});
	it('children of a loop row move to the first node of its system', () => {
		const c = chainOf([
			[1, null, '31000001'], [2, 1, '30000142', 'A'], [3, 1, '31000020', 'B'],
			[4, 3, '30000142', 'BA', ['loop']], [5, 4, '30002187', '', ['calc']]
		]);
		const p = prep(c);
		assert.deepStrictEqual(p.map.rows.map(r => [r.c[0].v, r.c[1].v]), [[1, null], [2, 1], [3, 1], [5, 2]]);
		assert.deepStrictEqual(p.extras.map(x => [x.id, x.child, x.parent]), [[4, 2, 3]]);
	});
	it('two holes between the same systems: the loop hole is drawn beside the tree hole', () => {
		const c = chainOf([[1, null, '31000001'], [2, 1, '31000010', 'A'], [3, 2, '31000011', 'AA'], [4, 2, '31000011', 'AB', ['loop']], [5, 2, '31000011', 'AC', ['loop']]], { 4: ['eol'] });
		const p = prep(c);
		assert.deepStrictEqual(p.extras.map(x => x.offset), [loopRings.PARALLEL_OFFSET, -loopRings.PARALLEL_OFFSET]);
		assert.deepStrictEqual(p.extras[0].line[2], ['eol', 'eol-chain'], 'its own modifier, and the chain one as chain.nodes() adds it');
	});
	it('collapse: only what is reachable without passing a collapsed system, without the holes leaving it', () => {
		const c = chainOf([[1, null, '31000001'], [2, 1, '31000010', 'A'], [3, 1, '31000020', 'C'],
			[4, 2, '31000011', 'AB'], [5, 2, '31000012', 'AC'], [6, 3, '31000011', 'CB', ['loop']]]);
		const a = prep(c, [31000010]);
		// B under C; A's own neighbour AC stays as a row under it (the layout builds it and hides it, as without rings)
		assert.deepStrictEqual(a.map.rows.map(r => [r.c[0].v, r.c[1].v]), [[1, null], [2, 1], [3, 1], [6, 3], [5, 2]], 'B under C');
		assert.strictEqual(a.extras.length, 0, 'the hole AB leaving A is not drawn');
		assert.deepStrictEqual(a.graph.visible.filter(n => n.stub).map(n => n.id), [5]);
		const cc = prep(c, [31000020]);
		assert.deepStrictEqual(cc.map.rows.map(r => r.c[0].v), [1, 2, 3, 4, 5]);
		assert.strictEqual(cc.extras.length, 0, "C's loop hole is not drawn");
	});
	it('collapse: a collapsed system stays shown when the hole into it is named on its own side only', () => {
		// H -> C: not named in H's system, named "HOME" in C's (so it points from C to H); C -> X named "X"; X also via D
		const c = chainOf([[1, null, '31000001'], [2, 1, '31000002', '~K162'], [3, 2, '31000003', 'X'], [4, 1, '31000004', 'D'],
			[5, 4, '31000003', 'DX', ['loop']]], null, { 2: 'HOME' });
		const p = prep(c, ['31000002']);
		assert.deepStrictEqual(p.map.rows.map(r => [r.c[0].v, r.c[1].v]), [[1, null], [2, 1], [4, 1], [5, 4]], 'C shown (to expand it again), X under D');
		assert.deepStrictEqual(p.lines.map(l => [l[0], l[1], l[3]]).filter(l => l[0] === 2), [[2, 1, 1002]], 'the hole C hangs from is drawn');
		assert.strictEqual(p.extras.length, 0, 'the hole X leaving C is not');
		assert.deepStrictEqual(prep(c).map.rows.map(r => r.c[0].v).sort(), [1, 2, 4, 5], 'expanded: all of it (X under D by its name)');
	});
	it('a loop row joining two homes\' chains stays a round copy (each home is its own map)', () => {
		const c = chainOf([[1, null, '31000001'], [2, null, '31000002'], [3, 1, '31000010', 'A'], [4, 2, '31000010', 'B', ['loop']]]);
		const p = prep(c);
		assert.deepStrictEqual(p.map.rows.map(r => [r.c[0].v, r.c[1].v, r.c[0].systemID]),
			[[1, null, '31000001'], [2, null, '31000002'], [3, 1, '31000010'], [4, 2, '31000010']]);
		assert.ok(/class='node loop/.test(p.map.rows[3].c[0].f), 'the round copy as chain.nodes() made it');
		assert.deepStrictEqual(p.lines.filter(l => l[0] === 4)[0], [4, 2, [], 1004]);
		assert.strictEqual(p.extras.length, 0, 'not drawn as a loop hole across the two maps');
		assert.strictEqual(p.map.rows[2].c[0].f.indexOf('nodeAlso'), -1, 'and not as "also B" on the other home\'s system');
	});
	it('chain modifiers follow the drawn tree, not the rows\' paths', () => {
		// DE is EOL: chain.nodes() marks everything under it eol-chain, AAABC's system (row 9) and its child X (row 11)
		// included. Drawn under AAAB (row 10) instead, X's line has no EOL hole on its way home any more.
		const c = chainOf([
			[1, null, '31000001'],
			[2, 1, '31000010', 'A'], [3, 1, '31000020', 'D'],
			[4, 2, '31000011', 'AA'], [5, 3, '31000021', 'DE'],
			[6, 4, '31000012', 'AAA'], [7, 5, '31000099', 'DEA'],
			[8, 6, '31000013', 'AAAB'], [9, 7, '31000014', '~K162'],
			[10, 8, '31000014', 'AAABC', ['loop']], [11, 9, '31000015', 'X', ['eol-chain']]
		], { 5: ['eol', 'eol-chain'], 7: ['eol-chain'], 9: ['eol-chain'], 11: ['eol-chain'] }, { 9: 'AAABCA' });
		const p = prep(c);
		const line = id => p.lines.filter(l => l[0] === id)[0][2];
		assert.deepStrictEqual(line(5), ['eol', 'eol-chain']);
		assert.deepStrictEqual(line(7), ['eol-chain'], 'DEA: still beyond DE');
		assert.deepStrictEqual(line(11), [], 'X: now beyond AAAB, not DE');
		assert.ok(!/eol-chain/.test(p.map.rows.filter(r => r.c[0].v === 11)[0].c[0].f.split('>')[0]), 'nor its node class');
		assert.deepStrictEqual(p.extras[0].line[2], ['eol-chain'], 'the loop hole from DEA\'s side: beyond DE');
	});
	it("a system hung from another hole shows that hole's own modifiers on its box, not its first row's", () => {
		const list = mods10 => chainOf([
			[1, null, '31000001'],
			[2, 1, '31000010', 'A'], [3, 1, '31000020', 'D'],
			[4, 2, '31000011', 'AA'], [5, 3, '31000021', 'DE'],
			[6, 4, '31000012', 'AAA'], [7, 5, '31000099', 'DEA'],
			[8, 6, '31000013', 'AAAB'], [9, 7, '31000014', '~K162', ['eol']],
			[10, 8, '31000014', 'AAABC', ['loop'].concat(mods10)]
		], { 9: ['eol'], 10: mods10 }, { 9: 'AAABCA' });
		const boxOf = p => p.map.rows.filter(r => r.c[0].systemID === '31000014')[0].c[0].f.match(/class='node[^']*'/)[0];
		const fresh = prep(list([]));
		assert.ok(!/\beol\b/.test(boxOf(fresh)), 'the K162 (EOL) is not the hole drawn above it: ' + boxOf(fresh));
		assert.deepStrictEqual(fresh.lines.filter(l => l[0] === 10)[0][2], []);
		const eol = prep(list(['eol', 'jm-375kt']));
		assert.ok(/ eol\b/.test(boxOf(eol)) && / jm-375kt\b/.test(boxOf(eol)) && / eol-chain\b/.test(boxOf(eol)), 'AAABC is EOL: ' + boxOf(eol));
		const plain = prep(userCase);
		assert.strictEqual(plain.map.rows.filter(r => r.c[0].v === 2)[0].c[0].f.split('>')[0], userCase.map.rows[1].c[0].f.split('>')[0], 'a node on its own row keeps its classes as they were');
	});
	it("two homes: a system's own row named towards the other home is a round copy under that home", () => {
		// H1 -> A named A; H2 -> B named only on B's side ("BH", so it points B -> H2); loop row A -> B named AB
		const c = chainOf([
			[1, null, '31000001'], [2, null, '31000002'],
			[3, 1, '31000010', 'A'], [4, 2, '31000020', '~K162'],
			[5, 3, '31000020', 'AB', ['loop']]
		], null, { 4: 'BH' });
		const p = prep(c);
		assert.deepStrictEqual(p.map.rows.map(r => [r.c[0].v, r.c[1].v, r.c[0].systemID]),
			[[1, null, '31000001'], [2, null, '31000002'], [3, 1, '31000010'], [5, 3, '31000020'], [4, 2, '31000020']], 'B under A, its copy under H2');
		assert.strictEqual(p.map.rows[4].c[0].f, c.map.rows[3].c[0].f.replace("class='node ", "class='node loop "), 'its row, round: B is drawn under A');
		const ids = p.map.rows.map(r => /^<div id='([^']*)'/.exec(r.c[0].f)[1]);
		assert.strictEqual(new Set(ids).size, ids.length, 'no two drawn nodes share an element id: ' + ids);
		assert.deepStrictEqual(p.lines.filter(l => l[0] === 4)[0], [4, 2, [], 1004], 'the hole BH is drawn, under H2');
		assert.strictEqual(p.extras.length, 0);
		assert.ok(p.map.rows.every(r => r.c[0].f.indexOf('nodeAlso') < 0), 'no "also BH" on H2');
	});
	it('two homes: a re-hung system\'s own row between the chains is a round copy with an element id of its own', () => {
		// H1 -> A; S under A over a hole named only on S's side (S -> A); X under S named only on X's side (X -> S);
		// H2 -> B -> Y and a loop row Y -> X named YX. By the names S hangs from X (H2's chain), its own row joins H1's.
		const c = chainOf([
			[1, null, '31000001'], [2, null, '31000002'],
			[3, 1, '31000010', 'A'], [6, 2, '31000020', 'B'],
			[4, 3, '31000030', '~K162'], [7, 6, '31000040', 'Y'],
			[5, 4, '31000050', '~K162'], [8, 7, '31000050', 'YX', ['loop']]
		], null, { 4: 'SA', 5: 'XS' });
		const p = prep(c);
		const rows = p.map.rows.filter(r => r.c[0].systemID === '31000030');
		assert.deepStrictEqual(rows.map(r => [r.c[0].v, r.c[1].v]), [[5, 8], [4, 3]], 'S under X, its own row a copy under A');
		assert.ok(!/class='node loop/.test(rows[0].c[0].f) && /class='node loop/.test(rows[1].c[0].f), 'the copy is the round one');
		const ids = p.map.rows.map(r => /^<div id='([^']*)'/.exec(r.c[0].f)[1]);
		assert.strictEqual(new Set(ids).size, ids.length, 'no two drawn nodes share an element id: ' + ids);
		assert.ok(ids.indexOf('node4-copy') >= 0, ids);
	});
	it('a system drawn over a loop row keeps its own system classes (favourites) and takes that hole\'s classes', () => {
		// Jita under A over a hole named only on Jita's side; loop row under B named BA: Jita hangs from B over it
		const c = chainOf([[1, null, '31000001'], [2, 1, '31000010', 'A'], [3, 1, '31000020', 'B'],
			[4, 2, '30000142', '~K162', ['favourite-route-exit', 'broken-hole-far', 'eol']], [5, 3, '30000142', 'BA', ['loop', 'wanderer-node']]],
			{ 4: ['eol'] }, { 4: 'JA' });
		const p = prep(c);
		const jita = p.map.rows.filter(r => r.c[0].systemID === '30000142')[0];
		assert.strictEqual(jita.c[0].v, 5);
		const cls = jita.c[0].f.match(/class='node([^']*)'/)[1].trim().split(/\s+/).sort();
		assert.deepStrictEqual(cls, ['favourite-route-exit', 'wanderer-node'], 'its favourite class stays; the K162\'s broken / EOL classes do not, the BA hole\'s do');
	});
	it('two homes: a system\'s way home stays within its own home\'s map (not over the hole to the other home)', () => {
		// H1 -> A -> B, A -> C, loop row B -> C (a ring in H1's map); loop row H2 -> C named only on C's side (CH): C hangs
		// from A, and is one jump from H2, but that hole is drawn as a round copy under H2 and H2's map is not C's
		const c = chainOf([
			[1, null, '31000001'], [2, null, '31000002'],
			[3, 1, '31000010', 'A'], [4, 3, '31000020', 'B'], [5, 3, '31000030', 'C'],
			[6, 4, '31000030', 'BC', ['loop']], [7, 2, '31000030', '~K162', ['loop']]
		], null, { 7: 'CH' });
		const p = prep(c);
		const cNode = p.graph.byId[5];
		assert.deepStrictEqual(cNode.waysHome, [{ via: 'C', jumps: 2 }, { via: 'BC', jumps: 3 }]);
		assert.deepStrictEqual(cNode.wayHome.map(e => e.id), [5, 3], 'lit: C, then A');
		assert.ok(p.map.rows.some(r => r.c[0].v === 7 && /class='node loop/.test(r.c[0].f)), 'CH drawn as a round copy under H2');
		// the Graph layout draws both homes in one map with that hole, so there the way over it counts
		const g = chainGraph.analyse(chainGraph.build(c.map, c.lines, c.holeSides), []);
		assert.deepStrictEqual(g.byId[5].waysHome[0], { via: 'CH', jumps: 1 });
	});
	describe('hover with two maps (two homes, or two Graph components)', () => {
		// H1 -> A -> B, A -> C, loop B -> C; H2 -> D -> E, D -> F, loop E -> F; and a loop-free H3 -> G
		const c = chainOf([
			[1, null, '31000001'], [2, null, '31000002'], [11, null, '31000003'],
			[3, 1, '31000010', 'A'], [4, 2, '31000040', 'D'], [12, 11, '31000070', 'G'],
			[5, 3, '31000020', 'B'], [6, 3, '31000030', 'C'], [7, 4, '31000050', 'E'], [8, 4, '31000060', 'F'],
			[9, 5, '31000030', 'BC', ['loop']], [10, 7, '31000060', 'EF', ['loop']]
		]);
		const el = () => {
			const set = new Set();
			return { handlers: {}, classList: { add: k => set.add(k), remove: k => set.delete(k), contains: k => set.has(k) } };
		};
		let saved;
		beforeEach(() => {
			saved = { light: loopRings.light };
			['$', 'document', 'propertyFromCssClass', 'forkUsage'].forEach(k => { saved[k] = { had: k in global, v: global[k] }; });
			global.$ = d => {
				const api = { off: () => api, on: (ev, fn) => { if (d && d.handlers) { d.handlers[ev.split('.')[0]] = fn; } return api; },
					children: () => ({ remove: () => {} }) };
				return api;
			};
			global.document = { createElement: () => ({ style: {} }) };
			global.propertyFromCssClass = () => '';
			delete global.forkUsage;
		});
		afterEach(() => {
			loopRings.light = saved.light;
			['$', 'document', 'propertyFromCssClass', 'forkUsage'].forEach(k => { if (saved[k].had) { global[k] = saved[k].v; } else { delete global[k]; } });
		});
		// One view per home's tree, as finishMap makes them: layout nodes of its own, every hole of its tree drawn
		const viewsOf = graph => {
			const layout = new Map();
			graph.visible.forEach(n => layout.set(n, { domNode: el(), position: { x: 0, y: 0 }, requestedSize: { height: 30 } }));
			const rootOf = n => { while (n.homeParent) { n = n.homeParent; } return n; };
			return graph.visible.filter(n => !n.homeParent).map(root => {
				const mine = graph.visible.filter(n => rootOf(n) === root);
				const drawn = new Map();
				mine.forEach(n => { if (n.homeEdge) { drawn.set(n.homeEdge, { node: layout.get(n), startsAt: n }); } });
				const ctx = { setTransform() {}, clearRect() {}, translate() {}, beginPath() {}, moveTo() {}, stroke() {} };
				return { root: root, renderer: { drawConnection() {} }, graph: graph, drawn: drawn, layoutOf: n => layout.get(n),
					overlay: { getContext: () => ctx, width: 1, height: 1, parentNode: { appendChild() {} } }, fp: { cx: 0, cy: 0 },
					nodes: mine.map(n => layout.get(n)) };
			});
		};
		it('each map keeps the hover of its own loop systems, whichever map is set up last', () => {
			const p = prep(c);
			const views = viewsOf(p.graph);
			const calls = [];
			loopRings.light = (view, n) => calls.push([view, n]);
			views.forEach(v => loopRings.hoverAll(v));
			const b = p.graph.byId[5], e = p.graph.byId[7];
			views[0].layoutOf(b).domNode.handlers.mouseenter();
			views[1].layoutOf(e).domNode.handlers.mouseenter();
			assert.strictEqual(calls[0][0], views[0], "B lights H1's map");
			assert.strictEqual(calls[1][0], views[1], "E lights H2's map");
			assert.ok(!views[2].layoutOf(p.graph.byId[12]).domNode.handlers.mouseenter, 'G is on no loop');
		});
		it('a loop-free last component (Graph) leaves the first one\'s hover alone', () => {
			const graph = chainGraph.analyse(chainGraph.build(c.map, c.lines, c.holeSides), []);
			const views = viewsOf(graph);
			const calls = [];
			loopRings.light = (view, n) => calls.push([view, n]);
			views.forEach(v => loopRings.hoverAll(v));
			views[0].layoutOf(graph.byId[5]).domNode.handlers.mouseenter();
			assert.strictEqual(calls[0][0], views[0]);
		});
		it('lighting a way home marks only that map\'s systems, and clearing clears them', () => {
			const p = prep(c);
			const views = viewsOf(p.graph);
			const b = p.graph.byId[5];
			loopRings.light(views[0], b);
			const lit = v => p.graph.visible.filter(n => v.layoutOf(n).domNode.classList.contains('graph-home-node')).map(n => n.systemID);
			assert.deepStrictEqual(lit(views[0]).sort(), ['31000001', '31000010', '31000020'], 'B, A and home');
			loopRings.light(views[0], null);
			assert.deepStrictEqual(lit(views[0]), [], 'cleared');
			loopRings.light(views[1], b);	// B is not on H2's map: nothing is lit, on either map
			assert.deepStrictEqual(lit(views[0]), []);
		});
	});
	it('the signatures of a hole from tripwire.client carry their signature ID and type', () => {
		const had = 'tripwire' in global, savedTripwire = global.tripwire;	// other test files set it at load
		global.tripwire = { client: {
			wormholes: { 77: { initialID: 1, secondaryID: 2, parent: 'initial', type: 'H296' } },
			signatures: { 1: { id: 1, systemID: '31000001', name: 'A', signatureID: 'abc123' }, 2: { id: 2, systemID: '31000002', name: '', signatureID: 'xyz789' } }
		} };
		try {
			assert.deepStrictEqual(loopRings.holeSides(77), [
				{ systemID: '31000001', id: 1, name: 'A', signatureID: 'abc123', type: 'H296' },
				{ systemID: '31000002', id: 2, name: '', signatureID: 'xyz789', type: 'K162' }]);
			global.tripwire.client.wormholes[77].parent = 'secondary';
			assert.deepStrictEqual(loopRings.holeSides(77).map(s => s.type), ['K162', 'H296']);
			assert.deepStrictEqual(loopRings.holeSides(78), []);
		} finally { if (had) { global.tripwire = savedTripwire; } else { delete global.tripwire; } }
		const src = require('fs').readFileSync(require('path').join(__dirname, '../../js/fork/chain-map-renderer-graph.js'), 'utf8');
		assert.ok(src.indexOf('function holeSides') < 0 && src.indexOf('loopRings.holeSides') > 0, 'the Graph layout uses the same signatures');
	});
	it('rings on change nothing on a chain without loops, holes named on the far side and tags included', () => {
		const region = "<span class='home-region-tag home-region-other' data-tooltip='x'>R09<span class='home-region-sr'>, x</span></span>";
		const c = chainOf([[1, null, '31000001'], [2, 1, '31000002', '~K162', ['eol', 'eol-chain']], [4, 1, '31000004', '~K162'],
			[3, 2, '31000003', 'B', ['eol-chain']], [5, 4, '31000005', '~K162']], { 2: ['eol', 'eol-chain'], 3: ['eol-chain'] }, { 2: 'HA', 4: 'HD', 5: 'DE' });
		c.map.rows.forEach(r => { r.c[0].f = r.c[0].f.replace(/<h4 class='nodeSystem'>(J\d+)<\/h4>/, "<h4 class='nodeSystem'><a href='.?system=$1'>$1</a>" + region + "</h4>"); });
		assert.strictEqual(prep(c), null, 'nothing to merge: the layout gets chain.nodes\' rows exactly');
		assert.strictEqual(prep(c, ['31000002']), null, 'collapsed too');
		assert.strictEqual(loopRings.forOrgChart(c.map, c.lines, {}, c.holeSides), null, 'and the legacy org chart');
		// other features' line classes (life states, broken holes) change nothing either
		const life = chainOf([[1, null, '31000001'], [2, 1, '31000002', 'A', ['eol', 'eol-chain']], [3, 2, '31000003', 'B', ['eol-chain']]],
			{ 2: ['eol', 'eol-chain', 'life-map-lt1h', 'broken-hole'], 3: ['eol-chain', 'life-map-lt4h'] });
		assert.strictEqual(prep(life), null);
	});
	it('other features\' line classes stay on their hole and are never passed down the chain', () => {
		const c = chainOf([
			[1, null, '31000001'],
			[2, 1, '31000010', 'A', ['eol', 'eol-chain']], [3, 1, '31000020', 'D'],
			[4, 2, '31000011', 'AA', ['eol-chain']], [5, 3, '31000021', 'DE'],
			[6, 4, '31000012', 'AAA', ['eol-chain']], [7, 5, '31000099', 'DEA'],
			[8, 6, '31000013', 'AAAB', ['eol-chain']], [9, 7, '31000014', '~K162'],
			[10, 8, '31000014', 'AAABC', ['loop', 'eol-chain']], [11, 9, '31000015', 'X']
		], { 2: ['eol', 'eol-chain', 'life-map-lt1h', 'broken-hole'], 4: ['eol-chain'], 6: ['eol-chain'], 8: ['eol-chain'],
			10: ['eol-chain', 'life-map-lt4h', 'watchlist-hole'], 11: ['rally-route'] }, { 9: 'AAABCA' });
		const p = prep(c);
		const line = id => p.lines.filter(l => l[0] === id)[0][2];
		const box = id => p.map.rows.filter(r => r.c[0].v === id)[0].c[0].f.match(/class='node[^']*'/)[0];
		assert.deepStrictEqual(line(2), ['eol', 'eol-chain', 'life-map-lt1h', 'broken-hole'], 'as chain.nodes() and the features made it');
		assert.deepStrictEqual(line(10), ['eol-chain', 'life-map-lt4h', 'watchlist-hole'], 'the re-hung hole: its own classes, EOL along the chain');
		assert.deepStrictEqual(line(11), ['eol-chain', 'rally-route'], 'X: now beyond A\'s EOL hole; no life-map / watchlist -chain copies');
		assert.strictEqual(box(2), "class='node eol eol-chain'", 'a node on its own row keeps its box');
		assert.ok(!/life-map|watchlist|broken/.test(box(10) + box(11)), box(10) + ' ' + box(11));
	});
	it('a re-hung node leaves another feature\'s label in its type line alone; wanderer badges go with their hole', () => {
		// N hangs from P over a hole whose row describes P (see the Graph tests); N's own row has a Wanderer badge and a
		// high-sec label (a link holding markup)
		const c = chainOf([[1, null, '31000001'], [2, 1, '31000002', '~K162'], [3, 1, '31000003', 'P'], [4, 2, '31000003', '~K162', ['loop']]],
			null, { 2: 'HN', 4: 'PN' });
		const label = "<a href='#' onclick='x'><span class='highsec-region-line' title='t'>Lonetrek</span><span class='highsec-region-sr'>, hole type K162</span></a>";
		const badge = " <span class='wanderer-badge' title='w'>W</span>";
		c.map.rows[1].c[0].f = c.map.rows[1].c[0].f.replace("class='node ", "class='node highsec-region-tall wanderer-node ")
			.replace(/<h4 class='nodeType'>[\s\S]*?<\/h4>/, "<h4 class='nodeType'>" + label + badge + "</h4>");
		const p = prep(c);
		const n = p.map.rows.filter(r => r.c[0].systemID === '31000002')[0].c[0].f;
		assert.ok(n.indexOf("<h4 class='nodeType'>" + label + "</h4>") > 0, 'the label stays (its tall box with it): ' + n);
		assert.ok(/highsec-region-tall/.test(n) && !/wanderer/.test(n), 'the badge and its class are not left beside another hole\'s name: ' + n);
		const home = p.map.rows[0].c[0].f;
		assert.ok(/<span class='nodeAlsoHole' data-sigid='1002'[^>]*>.*<span class='wanderer-badge' title='w'>W<\/span><\/span>/.test(home), 'on its own hole\'s "also": ' + home);
	});
	it('a drawn loop raises the tip trigger', () => {
		const emitted = [];
		const had = 'forkHints' in global, savedHints = global.forkHints;
		global.forkHints = { emit: (name, data) => emitted.push(name) };
		try { loopRings.drawnLoop(); } finally { if (had) { global.forkHints = savedHints; } else { delete global.forkHints; } }
		assert.deepStrictEqual(emitted, ['chain.loop']);
		const had2 = 'forkHints' in global, saved2 = global.forkHints;
		delete global.forkHints;
		try { assert.doesNotThrow(() => loopRings.drawnLoop(), 'no tips loaded'); }
		finally { if (had2) { global.forkHints = saved2; } }
	});
	it('the legacy org chart keeps every row and marks the loop rows to hide', () => {
		const p = loopRings.forOrgChart(userCase.map, userCase.lines, {}, userCase.holeSides);
		assert.strictEqual(p.map.rows.length, 10);
		assert.deepStrictEqual(p.hiddenIds, [10]);
		// Google draws each row under its row parent: AAABC's system (row 9) stays under DEA's system by its own hole (K162,
		// 1009) and gets the loop row's hole AAABC (1010) as "also"; DEA keeps its own row as it is
		const r9 = p.map.rows[8].c[0].f;
		assert.ok(r9.indexOf("data-sigid='1009' data-inSigid='3009'") > 0, 'its own hole: ' + r9);
		assert.ok(r9.indexOf("<span class='nodeAlsoHole' data-sigid='1010' data-inSigid='3010'>") > 0, r9);
		assert.ok(r9.indexOf('>AAABC</a></span>') > 0);
		assert.strictEqual(p.map.rows[6], userCase.map.rows[6], 'DEA unchanged');
		assert.strictEqual(userCase.map.rows[8].c[0].f.indexOf('nodeAlsoHole'), -1, 'the input is not changed');
		assert.strictEqual(loopRings.forOrgChart(userCase.map, userCase.lines, { loopRings: { enabled: false } }), null);
		// gate routes Google draws under a hidden loop row are hidden with it
		const c = chainOf([[1, null, '31000001'], [2, 1, '30000142', 'A'], [3, 1, '31000020', 'B'],
			[4, 3, '30000142', 'BA', ['loop']], [5, 4, '30000144', '', ['calc']], [6, 5, '30002187', '', ['calc']], [7, 2, '30000144', '', ['calc']]]);
		assert.deepStrictEqual(loopRings.forOrgChart(c.map, c.lines, {}, c.holeSides).hiddenIds, [4, 5, 6]);
	});
});
