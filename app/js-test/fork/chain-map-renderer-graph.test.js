const assert = require('assert');
const { include } = require('../helpers/helpers');
include('app/js/fork/chain-map-renderer-graph');

// chain.nodes()-like rows: makeSystemNode markup (class list, nodeType line with the hole name) and the parent id.
// Rows must be given in breadth-first order, as chain.nodes() makes them; the loop class is what chain.nodes() adds.
const markup = (id, systemID, name, classes) => "<div id='node" + id + "' data-nodeid='" + systemID + "' class='node " + (classes || []).join(' ') + "'>"
	+ "<div class='nodeIcons'></div><h4 class='nodeClass'><span class='wh class-3'>C3</span></h4><h4 class='nodeSystem'>J" + systemID + "</h4>"
	+ "<h4 class='nodeType'>" + (name === undefined ? '&nbsp;' : "<a href='#'>" + name + "</a>") + "</h4><div class='statics'></div></div>";
const row = (id, parent, systemID, name, classes) => ({ c: [{ v: id, f: markup(id, systemID, name, classes), systemID: systemID }, { v: parent }] });
/** Rows from [id, parent, systemID, name, classes?] and their lines (modifiers per id) */
function chainOf(list, mods) {
	const rows = list.map(r => row(r[0], r[1], r[2], r[3], r[4]));
	const lines = list.filter(r => r[1] !== null).map(r => [r[0], r[1], (mods || {})[r[0]] || [], 1000 + r[0]]);
	return { map: { rows: rows }, lines: lines };
}
const size = () => ({ width: 60, height: 40 });
const layout = (c, collapsed) => chainGraph.layout(c.map, c.lines, collapsed || [], size, { x: 1, y: 1 });
const byName = (g, name) => g.nodes.filter(n => n.name === name)[0];

// Home 31000001; A AA AAA AAAB AAABC lead down one branch, D DE the other; DEA and AAABCA both reach 31000099.
// chain.nodes() is breadth first: DEA reaches 31000099 at 3 holes; from there the hole AAABCA (far side "!AAABCA") reaches
// AAABC's system at 4 holes, so the A branch's hole AAABC is the loop row.
const userCase = chainOf([
	[1, null, '31000001'],
	[2, 1, '31000010', 'A'], [3, 1, '31000020', 'D'],
	[4, 2, '31000011', 'AA'], [5, 3, '31000021', 'DE'],
	[6, 4, '31000012', 'AAA'], [7, 5, '31000099', 'DEA'],
	[8, 6, '31000013', 'AAAB'], [9, 7, '31000014', '!AAABCA'],
	[10, 8, '31000014', 'AAABC', ['loop']]
]);

describe('Graph chain layout', () => {
	describe('reading the rows', () => {
		it('classes and hole name from the markup', () => {
			const m = markup(5, 31000005, 'A&amp;B', ['loop', 'eol']);
			assert.deepStrictEqual(chainGraph.classesOf(m), ['loop', 'eol']);
			assert.strictEqual(chainGraph.nameOf(m), 'A&B');
			assert.strictEqual(chainGraph.nameOf(markup(1, 31000001)), '');
		});
		it('the hole name is the signature name wherever the node shows it, else what the type line shows', () => {
			const r = row(4, 2, '31000014', 'A982');
			r.pathHome = [{ systemID: '31000010', name: 'A' }, { systemID: '31000014', name: 'AAABC', type: 'A982' }];
			assert.strictEqual(chainGraph.holeName(r, r.c[0].f), 'AAABC');
			r.pathHome[1].name = '';
			assert.strictEqual(chainGraph.holeName(r, r.c[0].f), 'A982');
			assert.strictEqual(chainGraph.holeName(row(5, 2, '31000015', 'K162'), markup(5, '31000015', 'K162')), 'K162');
			assert.strictEqual(chainGraph.holeName(r, r.c[0].f, ['', 'AAABCA']), 'AAABCA', 'named on the far side only');
			r.pathHome[1].name = 'AAABC';
			assert.strictEqual(chainGraph.holeName(r, r.c[0].f, ['', 'AAABCA']), 'AAABC', 'the near side first');
		});
		it('only real systems are mergeable', () => {
			assert.ok(chainGraph.mergeable(3, '31000005', [], ''));
			assert.ok(chainGraph.mergeable(3, 31000005, [], ''));
			assert.ok(!chainGraph.mergeable(3, '2|4711', [], ''), 'unknown far side');
			assert.ok(!chainGraph.mergeable(3, 30000142, ['calc'], ''), 'gate route');
			assert.ok(!chainGraph.mergeable(3, 30000142, ['third-party', 'third-party-eve-scout'], ''), 'EVE-Scout');
			assert.ok(!chainGraph.mergeable('dest-1', 30000142, [], ''), 'route destination');
		});
	});

	describe('merging loop rows', () => {
		it('every system once: the loop row becomes an extra hole into the first node', () => {
			const g = layout(userCase);
			assert.strictEqual(g.nodes.length, 9);
			const systems = g.nodes.map(n => n.systemID);
			assert.strictEqual(new Set(systems).size, systems.length);
			assert.strictEqual(g.extras.length, 1);
			const e = g.extras[0];
			assert.strictEqual(e.id, 10);
			assert.strictEqual(e.from, 8);
			assert.strictEqual(e.to, 9);
			assert.deepStrictEqual(e.line, [10, 8, [], 1010]);
		});
		it('a hole named on the far side only goes by that name', () => {
			const g = chainGraph.analyse(chainGraph.build(userCase.map, userCase.lines, id => id === 1009 ? ['AAABCA', ''] : []), []);
			assert.strictEqual(g.byId[9].name, 'AAABCA', 'rows without pathHome: the type line is only a fallback');
			const plain = chainOf([[1, null, '31000001'], [2, 1, '31000010', 'A'], [3, 2, '31000011']]);
			const h = chainGraph.build(plain.map, plain.lines, id => id === 1003 ? ['', 'AB'] : []);
			assert.strictEqual(h.byId[3].name, 'AB');
		});
		it('the node keeps its own name and lists the other names', () => {
			const g = layout(userCase);
			const n = g.byId[9];
			assert.strictEqual(n.name, '!AAABCA');
			assert.deepStrictEqual(n.alsoNames, ['AAABC']);
			const html = chainGraph.withAlso(n.markup, n.alsoNames);
			assert.ok(html.indexOf("</h4><h4 class='nodeAlso'>also AAABC</h4>") > 0, html);
			assert.ok(html.indexOf("class='node graph-also ") > 0, 'the node grows to fit the line');
			assert.ok(html.indexOf("class='nodeIcons'") > 0, 'other classes untouched');
			assert.strictEqual(chainGraph.withAlso(n.markup, []), n.markup);
			assert.ok(chainGraph.withAlso(n.markup, ['<b>']).indexOf('also &lt;b&gt;') > 0, 'names are escaped');
		});
		it('children of a loop row move to the first node; a duplicate gate route is dropped', () => {
			const c = chainOf([
				[1, null, '31000001'], [2, 1, '30000142', 'A'], [3, 1, '31000020', 'B'],
				[4, 2, '30000144', '', ['calc']],
				[5, 3, '30000142', 'BA', ['loop']],
				[6, 5, '30000144', '', ['calc']], [7, 5, '30002187', '', ['calc']]
			]);
			const g = layout(c);
			assert.deepStrictEqual(g.nodes.map(n => n.id), [1, 2, 3, 4, 7]);
			assert.strictEqual(g.byId[7].parent, 2);
			assert.deepStrictEqual(g.byId[2].children.map(n => n.id), [4, 7]);
		});
		it('unknown "|random" systems and calculated nodes are never merged', () => {
			const c = chainOf([
				[1, null, '31000001'], [2, 1, '3|1234', 'A'], [3, 1, '3|1234', 'B'],
				[4, 2, '30000142', '', ['calc']], [5, 3, '30000142', '', ['calc']]
			]);
			const g = layout(c);
			assert.strictEqual(g.nodes.length, 5);
			assert.strictEqual(g.extras.length, 0);
			assert.strictEqual(g.components[0].cycles.length, 0);
		});
		it('a hole back into a home system joins two homes\' chains without a loop', () => {
			const c = chainOf([
				[1, null, '31000001'], [2, null, '31000002'],
				[3, 1, '31000010', 'A'], [4, 2, '31000020', 'A'],
				[5, 3, '31000002', 'AA']
			]);
			const g = layout(c);
			assert.strictEqual(g.components.length, 1);
			assert.strictEqual(g.extras.length, 1);
			assert.strictEqual(g.components[0].cycles.length, 0);
			assert.strictEqual(g.byId[2].depth, 0);
		});
		it('separate homes are separate maps', () => {
			const c = chainOf([[1, null, '31000001'], [2, null, '31000002'], [3, 1, '31000010', 'A'], [4, 2, '31000020', 'A']]);
			assert.strictEqual(layout(c).components.length, 2);
		});
	});

	describe('loops', () => {
		it("the user's loop: 9 holes, both ways home", () => {
			const g = layout(userCase);
			const comp = g.components[0];
			assert.strictEqual(comp.cycles.length, 1);
			const cycle = comp.cycles[0];
			assert.strictEqual(cycle.holes, 9);
			assert.strictEqual(cycle.lca.id, 1);
			assert.strictEqual(cycle.nodes.length, 9);
			// the system DEA leads to: 3 jumps through DEA, 6 the other way
			const s = g.byId[7];
			assert.deepStrictEqual(s.waysHome, [{ via: 'DEA', jumps: 3 }, { via: '!AAABCA', jumps: 6 }]);
			assert.strictEqual(chainGraph.waysHomeText(s.waysHome), 'Home via DEA: 3 jumps · via !AAABCA: 6 jumps');
			// AAAB's system: 4 jumps up the A branch, or 1 + 4 through the loop hole
			assert.deepStrictEqual(g.byId[8].waysHome, [{ via: 'AAAB', jumps: 4 }, { via: 'AAABC', jumps: 5 }]);
			// home has no way home; nodes off the loop have one way, so no tooltip
			assert.deepStrictEqual(g.byId[1].waysHome, []);
			assert.strictEqual(chainGraph.waysHomeText([{ via: 'A', jumps: 1 }]), '');
		});
		it('layers are the fewest holes from home', () => {
			const g = layout(userCase);
			assert.deepStrictEqual([1, 2, 3, 4, 5, 6, 7, 8, 9].map(id => g.byId[id].depth), [0, 1, 1, 2, 2, 3, 3, 4, 4]);
			const ys = g.components[0].layerY;
			[1, 2, 3, 4, 5, 6, 7, 8, 9].forEach(id => assert.strictEqual(g.byId[id].pos.y, ys[g.byId[id].depth]));
		});
		it('a short loop next to home (A, AB back home via C)', () => {
			const c = chainOf([
				[1, null, '31000001'], [2, 1, '31000010', 'A'], [3, 1, '31000020', 'C'],
				[4, 2, '31000030', 'AB'], [5, 3, '31000030', 'CA', ['loop']]
			]);
			const g = layout(c);
			const cycle = g.components[0].cycles[0];
			assert.strictEqual(cycle.holes, 4);
			assert.strictEqual(cycle.lca.id, 1);
			assert.deepStrictEqual(g.byId[4].alsoNames, ['CA']);
			assert.deepStrictEqual(g.byId[4].waysHome, [{ via: 'AB', jumps: 2 }, { via: 'CA', jumps: 2 }]);
		});
		it('a loop deep in a branch that does not go through home', () => {
			const c = chainOf([
				[1, null, '31000001'], [2, 1, '31000010', 'B'], [3, 2, '31000011', 'BC'],
				[4, 3, '31000012', 'BCA'], [5, 3, '31000013', 'BCB'],
				[6, 4, '31000014', 'BCAD'], [7, 5, '31000015', 'BCBA'],
				[8, 6, '31000016', 'BCADA'], [9, 7, '31000016', 'BCBAA', ['loop']]
			]);
			const g = layout(c);
			const cycle = g.components[0].cycles[0];
			assert.strictEqual(cycle.lca.id, 3);
			assert.strictEqual(cycle.holes, 6);
			assert.deepStrictEqual(g.byId[8].waysHome, [{ via: 'BCADA', jumps: 5 }, { via: 'BCBAA', jumps: 5 }]);
			assert.deepStrictEqual(g.byId[3].waysHome, [{ via: 'BC', jumps: 2 }], 'the top of the loop has one way home');
		});
		it('a loop through k-space: two holes into the same high-sec system', () => {
			const c = chainOf([
				[1, null, '31000001'], [2, 1, '31000010', 'A'], [3, 1, '31000020', 'B'],
				[4, 2, '30002187', 'AA'], [5, 3, '30002187', 'BA', ['loop']],
				[6, 4, '30002188', '', ['calc']], [7, 5, '30002188', '', ['calc']]
			]);
			const g = layout(c);
			assert.strictEqual(g.nodes.length, 5);
			assert.strictEqual(g.components[0].cycles[0].holes, 4);
			assert.deepStrictEqual(g.byId[4].alsoNames, ['BA']);
		});
		it('two holes between the same two systems: a loop of 2, drawn apart', () => {
			const c = chainOf([
				[1, null, '31000001'], [2, 1, '31000010', 'A'], [3, 2, '31000011', 'AA'], [4, 2, '31000011', 'AB', ['loop']]
			], { 4: ['eol'] });
			const g = layout(c);
			const comp = g.components[0];
			assert.strictEqual(comp.cycles.length, 1);
			assert.strictEqual(comp.cycles[0].holes, 2);
			const between = comp.edges.filter(e => e.to === 3);
			assert.strictEqual(between.length, 2);
			assert.ok(between[0].offset !== between[1].offset, 'parallel holes get different offsets');
			assert.strictEqual(between[0].offset, -between[1].offset);
			assert.deepStrictEqual(between.filter(e => e.kind === 'extra')[0].line[2], ['eol'], 'the loop hole keeps its line modifiers');
			assert.deepStrictEqual(g.byId[3].waysHome, [{ via: 'AA', jumps: 2 }, { via: 'AB', jumps: 2 }]);
		});
		it('several loops sharing systems', () => {
			const c = chainOf([
				[1, null, '31000001'],
				[2, 1, '31000010', 'A'], [3, 1, '31000020', 'B'], [4, 1, '31000030', 'C'],
				[5, 2, '31000011', 'AA'], [6, 3, '31000021', 'BA'], [7, 4, '31000031', 'CA'],
				[8, 6, '31000011', 'BAA', ['loop']], [9, 7, '31000021', 'CAA', ['loop']], [10, 7, '31000011', 'CAB', ['loop']]
			]);
			const g = layout(c);
			const comp = g.components[0];
			assert.strictEqual(g.nodes.length, 7);
			assert.strictEqual(comp.cycles.length, 3);
			assert.deepStrictEqual(comp.cycles.map(x => x.holes), [5, 5, 5]);
			assert.deepStrictEqual(g.byId[5].alsoNames, ['BAA', 'CAB']);
			assert.strictEqual(g.byId[5].cycles.length, 2);
			assert.strictEqual(g.byId[6].cycles.length, 2);
			assert.strictEqual(comp.crossings, chainGraph.crossings(comp));
		});
	});

	describe('layout', () => {
		it('orders a branch so the loop does not cross the tree', () => {
			// B's subtree is pulled towards D's by the loop hole; A and C have no loop
			const c = chainOf([
				[1, null, '31000001'],
				[2, 1, '31000010', 'A'], [3, 1, '31000020', 'B'], [4, 1, '31000030', 'C'], [5, 1, '31000040', 'D'],
				[6, 3, '31000021', 'BA'], [7, 5, '31000041', 'DA'], [8, 2, '31000011', 'AA'], [9, 4, '31000031', 'CA'],
				[10, 6, '31000041', 'BAA', ['loop']]
			]);
			const g = layout(c);
			const comp = g.components[0];
			assert.strictEqual(comp.crossings, 0);
			const x = id => g.byId[id].x;
			assert.ok(Math.abs(comp.order[1].indexOf(g.byId[3]) - comp.order[1].indexOf(g.byId[5])) === 1, 'B next to D');
			// nodes in a layer don't overlap
			comp.order.forEach(layer => layer.forEach((n, i) => { if (i) { assert.ok(n.x - layer[i - 1].x >= 60 + chainGraph.H_GAP - 1e-9); } }));
			assert.ok(x(1) >= Math.min(x(2), x(5)) && x(1) <= Math.max(x(2), x(5)), 'home above its children');
		});
		it('is deterministic: the same rows give the same positions', () => {
			const big = [[1, null, '31000001']];
			let id = 2;
			for (let b = 0; b < 6; b++) {
				const top = id; big.push([id++, 1, String(31000100 + b * 10), String.fromCharCode(65 + b)]);
				for (let k = 0; k < 3; k++) { big.push([id++, top, String(31000101 + b * 10 + k), String.fromCharCode(65 + b) + k]); }
			}
			big.push([id++, 3, '31000121', 'Xloop', ['loop']]);
			big.push([id++, 12, '31000101', 'Yloop', ['loop']]);
			const a = layout(chainOf(big)), b = layout(chainOf(big));
			assert.deepStrictEqual(a.nodes.map(n => [n.id, n.pos.x, n.pos.y]), b.nodes.map(n => [n.id, n.pos.x, n.pos.y]));
			assert.strictEqual(a.components[0].cycles.length, 2);
		});
		it('collapsed systems hide what is under them, and the loops through it', () => {
			const g = layout(userCase, [31000010]);
			assert.ok(g.byId[4].hidden && g.byId[6].hidden && g.byId[8].hidden);
			assert.ok(!g.byId[2].hidden);
			assert.strictEqual(g.components[0].cycles.length, 0);
			assert.strictEqual(g.components[0].nodes.length, 6);
		});
		it('curves: an S between layers, an arc under a layer, parallel holes apart', () => {
			const s = chainGraph.curve({ x: 0, y: 100 }, { x: 50, y: 0 }, 0);
			assert.deepStrictEqual(s, { c1: { x: 0, y: 50 }, c2: { x: 50, y: 50 } });
			const arc = chainGraph.curve({ x: 0, y: 0 }, { x: 100, y: 0 }, 0);
			assert.ok(arc.c1.y > 0 && arc.c2.y > 0, 'below the layer');
			const off = chainGraph.curve({ x: 0, y: 100 }, { x: 0, y: 0 }, 11);
			assert.strictEqual(off.c1.x, 11);
			const back = chainGraph.curve({ x: 0, y: 0 }, { x: 0, y: 100 }, 11);
			assert.strictEqual(back.c1.x, 11, 'the same side whichever end comes first');
		});
		it('chip goes to the centroid, or next to it when that is taken', () => {
			const square = [{ x: 0, y: 0 }, { x: 100, y: 0 }, { x: 100, y: 100 }, { x: 0, y: 100 }];
			assert.deepStrictEqual(chainGraph.centroid(square), { x: 50, y: 50 });
			assert.deepStrictEqual(chainGraph.chipSpot({ x: 50, y: 50 }, 40, 14, []), { x: 50, y: 50 });
			const at = chainGraph.chipSpot({ x: 50, y: 50 }, 40, 14, [{ x0: 20, y0: 40, x1: 80, y1: 60 }]);
			assert.ok(at.y !== 50);
		});
		it('ring points follow the loop', () => {
			const g = layout(userCase);
			const pts = chainGraph.ringPoints(g.components[0].cycles[0], 4);
			assert.strictEqual(pts.length, 9 * 4);
			assert.deepStrictEqual(pts[0], g.byId[9].pos);
		});
		it('knows when a chain has a loop', () => {
			assert.ok(chainGraph.hasLoop(userCase.map));
			assert.ok(!chainGraph.hasLoop(chainOf([[1, null, '31000001'], [2, 1, '31000010', 'A']]).map));
			assert.ok(!chainGraph.hasLoop(null));
		});
	});
});
