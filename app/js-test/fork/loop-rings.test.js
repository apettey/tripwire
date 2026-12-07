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
		assert.deepStrictEqual(p.extras[0].line[2], ['eol']);
	});
	it('collapse: only what is reachable without passing a collapsed system, without the holes leaving it', () => {
		const c = chainOf([[1, null, '31000001'], [2, 1, '31000010', 'A'], [3, 1, '31000020', 'C'],
			[4, 2, '31000011', 'AB'], [5, 2, '31000012', 'AC'], [6, 3, '31000011', 'CB', ['loop']]]);
		const a = prep(c, [31000010]);
		assert.deepStrictEqual(a.map.rows.map(r => [r.c[0].v, r.c[1].v]), [[1, null], [2, 1], [3, 1], [6, 3]], 'B under C');
		assert.strictEqual(a.extras.length, 0);
		const cc = prep(c, [31000020]);
		assert.deepStrictEqual(cc.map.rows.map(r => r.c[0].v), [1, 2, 3, 4, 5]);
		assert.strictEqual(cc.extras.length, 0, "C's loop hole is not drawn");
	});
	it('the legacy org chart keeps every row and marks the loop rows to hide', () => {
		const p = loopRings.forOrgChart(userCase.map, userCase.lines, {}, userCase.holeSides);
		assert.strictEqual(p.map.rows.length, 10);
		assert.deepStrictEqual(p.hiddenIds, [10]);
		assert.ok(p.map.rows[6].c[0].f.indexOf('nodeAlsoHole') > 0);
		assert.strictEqual(userCase.map.rows[6].c[0].f.indexOf('nodeAlsoHole'), -1, 'the input is not changed');
		assert.strictEqual(loopRings.forOrgChart(userCase.map, userCase.lines, { loopRings: { enabled: false } }), null);
	});
});
