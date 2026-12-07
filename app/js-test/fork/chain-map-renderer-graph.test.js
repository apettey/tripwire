const assert = require('assert');
const { include } = require('../helpers/helpers');
include('app/js/fork/chain-map-renderer-graph');

// chain.nodes()-like rows: makeSystemNode markup (ids, class list, nodeType line with the hole name), the parent id and
// pathHome (its last entry is the hole into the row's system as seen from the parent: name = the signature there).
// Rows must be given in breadth-first order, as chain.nodes() makes them; the loop class is what chain.nodes() adds.
// A name "~K162" is a hole not named on the parent's side: the node shows its type. Hole ids are 1000 + row id, the
// signature on the parent's side 3000 + row id, the one in the row's system 5000 + row id.
const markup = (id, systemID, name, classes, parent) => "<div id='node" + id + "' data-nodeid='" + systemID + "'"
	+ (parent ? " data-sigid='" + (1000 + id) + "' data-inSigid='" + (3000 + id) + "'" : '') + " class='node " + (classes || []).join(' ') + "'>"
	+ "<div class='nodeIcons'></div><h4 class='nodeClass'><span class='wh class-3'>C3</span></h4><h4 class='nodeSystem'>J" + systemID + "</h4>"
	+ "<h4 class='nodeType'>" + (name === undefined ? '&nbsp;' : "<a href='#' onclick='sig(" + (3000 + id) + ")'>" + String(name).replace(/^~/, '') + "</a>") + "</h4><div class='statics'></div></div>";
const row = (id, parent, systemID, name, classes) => {
	const r = { c: [{ v: id, f: markup(id, systemID, name, classes, parent), systemID: systemID }, { v: parent }] };
	if (parent !== null) { r.pathHome = [{ systemID: systemID, sigIndex: 3000 + id, name: name && name[0] !== '~' ? name : '' }]; }
	return r;
};
/** Rows from [id, parent, systemID, name, classes?], their lines (modifiers per id) and the names of the far sides
(far: { rowId: name }) as holeSides for build */
function chainOf(list, mods, far) {
	const rows = list.map(r => row(r[0], r[1], r[2], r[3], r[4]));
	const lines = list.filter(r => r[1] !== null).map(r => [r[0], r[1], (mods || {})[r[0]] || [], 1000 + r[0]]);
	const systemOf = {};
	list.forEach(r => { systemOf[r[0]] = r[2]; });
	const holeSides = holeId => {
		const r = list.filter(x => 1000 + x[0] === holeId)[0];
		if (!r) { return []; }
		return [{ systemID: systemOf[r[1]], id: 3000 + r[0], name: r[3] && r[3][0] !== '~' ? r[3] : '' },
			{ systemID: r[2], id: 5000 + r[0], name: (far || {})[r[0]] || '' }];
	};
	return { map: { rows: rows }, lines: lines, holeSides: holeSides };
}
const size = () => ({ width: 60, height: 40 });
const layout = (c, collapsed) => chainGraph.arrange(chainGraph.analyse(chainGraph.build(c.map, c.lines, c.holeSides), collapsed || []), size, { x: 1, y: 1 });
const cycleStart = g => g.components[0].cycles[0].nodes[0].id;
const byName = (g, name) => g.nodes.filter(n => n.name === name)[0];

// The user's case. Home 31000001; A AA AAA AAAB AAABC down one branch, D DE DEA down the other. The hole AAABCA, named in
// AAABC's system, leads into the system DEA leads into (31000099): DEA 3 holes from home, AAABCA 6, a ring of 9.
// chain.nodes() is breadth first over the holes either way: from DEA's system it finds AAABCA from its unnamed side, so
// AAABC's system (31000014) first comes in at 4 holes showing "K162", and the A branch's hole AAABC is the loop row.
const userCase = chainOf([
	[1, null, '31000001'],
	[2, 1, '31000010', 'A'], [3, 1, '31000020', 'D'],
	[4, 2, '31000011', 'AA'], [5, 3, '31000021', 'DE'],
	[6, 4, '31000012', 'AAA'], [7, 5, '31000099', 'DEA'],
	[8, 6, '31000013', 'AAAB'], [9, 7, '31000014', '~K162'],
	[10, 8, '31000014', 'AAABC', ['loop']]
], null, { 9: 'AAABCA' });

describe('Graph chain layout', () => {
	describe('reading the rows', () => {
		it('classes and hole name from the markup', () => {
			const m = markup(5, 31000005, 'A&amp;B', ['loop', 'eol']);
			assert.deepStrictEqual(chainGraph.classesOf(m), ['loop', 'eol']);
			assert.strictEqual(chainGraph.nameOf(m), 'A&B');
			assert.strictEqual(chainGraph.nameOf(markup(1, 31000001)), '');
		});
		it('the two sides of a hole: the name in the parent system, the one in the row\'s own system, the type', () => {
			const r = row(4, 2, '31000014', 'AAABC');
			assert.deepStrictEqual(chainGraph.sidesOf(r, r.c[0].f, '31000013'),
				{ near: { id: 3004, name: 'AAABC', signatureID: null, type: null }, far: { id: null, name: '', signatureID: null, type: null }, type: 'AAABC' });
			const k = row(9, 7, '31000014', '~K162');
			const sides = [{ systemID: '31000099', id: 3009, name: '' }, { systemID: '31000014', id: 5009, name: 'AAABCA' }];
			assert.deepStrictEqual(chainGraph.sidesOf(k, k.c[0].f, '31000099', sides),
				{ near: { id: 3009, name: '', signatureID: null, type: null }, far: { id: 5009, name: 'AAABCA', signatureID: null, type: null }, type: 'K162' });
			assert.strictEqual(chainGraph.sidesOf(k, k.c[0].f, '31000099', [{ systemID: 31000099, id: 3009, name: 'X' }]).near.name, 'X', 'ids as numbers');
		});
		it('a hole points the way it is named', () => {
			const e = (near, far) => chainGraph.orient({ from: 1, to: 2, hole: { near: { id: 11, name: near }, far: { id: 12, name: far }, type: 'K162' } });
			assert.deepStrictEqual([e('A', '').from, e('A', '').name, e('A', 'B').name], [1, 'A', 'A'], 'the parent side first');
			const back = e('', 'AAABCA');
			assert.deepStrictEqual([back.from, back.to, back.name, back.sig.id, back.reversed], [2, 1, 'AAABCA', 12, true]);
			const none = e('', '');
			assert.deepStrictEqual([none.from, none.name, none.named], [1, 'K162', false], 'unnamed: as found, by its type');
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
		it('the system reached by two named holes is the one with the "also" name (DEA also AAABCA)', () => {
			const g = layout(userCase);
			const dea = g.byId[7], aaabc = g.byId[9];
			assert.strictEqual(dea.name, 'DEA');
			assert.deepStrictEqual(dea.alsoNames, ['AAABCA']);
			assert.strictEqual(aaabc.name, 'AAABC', 'hangs from AAAB by its name, not "K162" from DEA\'s side');
			assert.deepStrictEqual(aaabc.alsoNames, []);
			assert.strictEqual(aaabc.homeParent.id, 8);
			assert.strictEqual(byName(g, 'AAABCA'), undefined, 'no system goes by the far side\'s name');
		});
		it('a node shows the hole it hangs from, and each "also" hole as its own element with its ids and link', () => {
			const g = layout(userCase);
			const aaabc = chainGraph.nodeMarkup(g.byId[9]);
			assert.ok(aaabc.indexOf("<h4 class='nodeType'><a href='#' onclick='sig(3010)'>AAABC</a></h4>") > 0, aaabc);
			assert.ok(aaabc.indexOf("data-nodeid='31000014' data-sigid='1010' data-inSigid='3010'") > 0, 'the loop row\'s hole ids: ' + aaabc);
			assert.ok(aaabc.indexOf('nodeAlso') < 0);
			const dea = chainGraph.nodeMarkup(g.byId[7]);
			assert.strictEqual(dea.indexOf(g.byId[7].markup.substring(0, 60)), 0, 'its own row, unchanged up to the also line');
			assert.ok(dea.indexOf("<h4 class='nodeAlso'>also <span class='nodeAlsoHole' data-sigid='1009' data-inSigid='5009'>"
				+ "<a href='#' onclick='sigDialog.openSignatureDialog({data: { signature: 5009, mode: \"update\" }}); return false;'>AAABCA</a></span></h4>") > 0, dea);
			assert.ok(dea.indexOf("class='node graph-also ") > 0, 'the node grows to fit the line');
			assert.strictEqual(chainGraph.nodeMarkup(g.byId[2]), g.byId[2].markup, 'others untouched');
			const t = chainOf([[1, null, '31000001'], [2, 1, '31000010', 'A'], [3, 1, '31000020', 'B'], [4, 3, '31000010', '<b>', ['loop']]]);
			assert.ok(chainGraph.nodeMarkup(layout(t).byId[2]).indexOf('&lt;b&gt;</a></span>') > 0, 'names are escaped');
		});
		it('a hole named on the far side only goes by that name, from that side', () => {
			const plain = chainOf([[1, null, '31000001'], [2, 1, '31000010', 'A'], [3, 2, '31000011', '~K162']], null, { 3: 'AB' });
			const g = layout(plain);
			assert.strictEqual(g.byId[3].name, 'AB', 'named in 31000011 (towards A\'s system), but its only hole: shown by that name');
			assert.strictEqual(g.byId[3].homeParent.id, 2, 'still shown: hangs from the system it has a hole to');
			assert.deepStrictEqual(g.byId[2].alsoNames, [], 'its tree hole');
			assert.strictEqual(chainGraph.nodeMarkup(g.byId[3], { sigNameLocation: 'ref' }), g.byId[3].markup, 'drawn over its own row: its markup as chain.nodes() made it');
		});
		it('the node\'s data-inSigid is the hole\'s signature in the parent system, whichever way the hole is named', () => {
			// H -> C named only in C ("HOME"): C hangs from H against the name, over its own row (ids as the row has them)
			const c = chainOf([[1, null, '31000001'], [2, 1, '31000002', '~K162']], null, { 2: 'HOME' });
			const g = layout(c);
			const m = chainGraph.nodeMarkup(g.byId[2], {});
			assert.ok(m.indexOf("data-sigid='1002' data-inSigid='3002'") > 0, 'the signature in H\'s system: ' + m);
			assert.strictEqual(chainGraph.sigIn(g.byId[2].homeEdge, 1).id, 3002);
			assert.strictEqual(chainGraph.sigIn(g.byId[2].homeEdge, 2).id, 5002);
		});
		it('a node re-hung over a hole whose row describes its parent is edited in place, following Settings > Chain Map', () => {
			// H -> N named only in N ("HN"); H -> P named P; a loop row puts P's system under N over a hole named only in P
			// ("PN"). From H the names lead H -> P -> N: N hangs from P over that hole, whose row describes P's system.
			const c = chainOf([[1, null, '31000001'], [2, 1, '31000002', '~K162'], [3, 1, '31000003', 'P'], [4, 2, '31000003', '~K162', ['loop']]],
				null, { 2: 'HN', 4: 'PN' });
			const sides = c.holeSides;
			c.holeSides = id => sides(id).map((s, i) => Object.assign({}, s, { signatureID: i ? 'XYZ-789' : 'ABC-123', type: i ? 'C247' : 'K162' }));
			const region = "<span class='home-region-tag home-region-other' data-tooltip='x'>R09<span class='home-region-sr'>, x</span></span>";
			const broken = " <span class='broken-hole-tag' title='t'>&#10007; <a href='#' class='broken-hole-restore' data-wormhole='1002'>Restore</a></span>";
			c.map.rows[1].c[0].f = c.map.rows[1].c[0].f
				.replace("class='node ", "class='node broken-hole-far ")
				.replace("<h4 class='nodeSystem'>J31000002</h4>", "<h4 class='nodeSystem'><a href='.?system=J100820'>J100820</a>" + region + "</h4>")
				.replace(/<h4 class='nodeType'>[\s\S]*?<\/h4>/, "<h4 class='nodeType'><a href='#' onclick='sigDialog.openSignatureDialog({data: { signature: 3002, mode: \"update\" }}); return false;'>K162</a>" + broken + "</h4>");
			const g = layout(c);
			const n = g.byId[2];
			assert.deepStrictEqual([n.homeParent.id, n.homeEdge.id], [3, 4]);
			const m = o => chainGraph.nodeMarkup(n, o);
			const type = o => chainGraph.lineOf(m(o), 'nodeType').replace(/<[^>]*>/g, '');
			const system = o => chainGraph.lineOf(m(o), 'nodeSystem');
			assert.strictEqual(type({}), 'C247', 'by type (the signature in P\'s system)');
			assert.strictEqual(system({}), "<a href='.?system=J100820'>PN</a>" + region, 'the name inside the system link; the region tag stays');
			assert.strictEqual(type({ 'node-reference': 'id' }), 'XYZ');
			assert.strictEqual(type({ 'node-reference': 'id', sigNameLocation: 'ref' }), 'PN');
			assert.strictEqual(type({ sigNameLocation: 'ref_prefix' }), 'PN - C247');
			assert.strictEqual(system({ sigNameLocation: 'name_prefix' }), "<a href='.?system=J100820'>PN - J100820</a>" + region);
			assert.strictEqual(system({ sigNameLocation: 'ref' }), "<a href='.?system=J100820'>J100820</a>" + region);
			assert.ok(m({}).indexOf("data-sigid='1004' data-inSigid='5004'") > 0, 'the hole it hangs from, its signature in P\'s system');
			assert.ok(m({}).indexOf('signature: 5004') > 0 && m({}).indexOf('signature: 3002') < 0, 'the type link opens that signature');
			assert.ok(m({}).indexOf('broken-hole') < 0, 'the broken tag and dimming of its own row\'s hole do not stay on it: ' + m({}));
			const home = chainGraph.nodeMarkup(g.byId[1], {});
			assert.ok(/<span class='nodeAlsoHole' data-sigid='1002'[^>]*>.*Restore<\/a><\/span><\/span><\/h4>/.test(home), 'the broken hole\'s Restore tag goes with it, on its "also": ' + home);
		});
		it('a system drawn over a loop row takes that row\'s hole classes and tags; its own row\'s go to its "also"', () => {
			const broken = " <span class='broken-hole-tag' title='t'>&#10007; <a href='#' class='broken-hole-restore' data-wormhole='1009'>Restore</a></span>";
			const rows = userCase.map.rows.map(r => Object.assign({}, r, { c: [Object.assign({}, r.c[0]), r.c[1]] }));
			rows[8].c[0].f = rows[8].c[0].f.replace("class='node ", "class='node broken-hole-far ").replace(/(<h4 class='nodeType'>[\s\S]*?)(<\/h4>)/, '$1' + broken + '$2');
			const g = layout({ map: { rows: rows }, lines: userCase.lines, holeSides: userCase.holeSides });
			const aaabc = chainGraph.nodeMarkup(g.byId[9], {}), dea = chainGraph.nodeMarkup(g.byId[7], {});
			assert.ok(aaabc.indexOf('broken-hole') < 0 && !/class='node[^']*\bloop\b/.test(aaabc), 'drawn under AAABC, a working hole: not dimmed, not round: ' + aaabc);
			assert.ok(/data-sigid='1009'[^>]*>.*Restore<\/a><\/span><\/span>/.test(dea), 'the K162\'s Restore tag on DEA\'s "also AAABCA": ' + dea);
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
		it('a hole into the home of another chain on the map is not merged: drawn as chain.nodes() draws it', () => {
			// a tab of two systems sharing a hole; the k-space overview Jita -> J123 -> Amarr with Amarr a home too
			const c = chainOf([
				[1, null, '31000001'], [2, null, '31000002'],
				[3, 1, '31000010', 'A'], [4, 2, '31000020', 'A'],
				[5, 3, '31000002', 'AA']
			]);
			const built = chainGraph.build(c.map, c.lines, c.holeSides);
			assert.deepStrictEqual([built.merged, built.extras.length, built.nodes.length], [0, 0, 5]);
			const g = layout(c);
			assert.strictEqual(g.components.length, 2);
			assert.strictEqual(g.byId[5].markup, c.map.rows[4].c[0].f);
			// a later row of that system on the same chain merges into the node drawn for it, not into the other home
			const d = chainOf([
				[1, null, '31000001'], [2, null, '31000002'],
				[3, 1, '31000010', 'A'], [4, 1, '31000030', 'B'],
				[5, 3, '31000002', 'AA'], [6, 4, '31000002', 'BA', ['loop']]
			]);
			const gd = layout(d);
			assert.deepStrictEqual(gd.extras.map(e => [e.id, e.from, e.to]), [[6, 4, 5]]);
			assert.strictEqual(gd.components[0].cycles.length, 1);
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
			assert.deepStrictEqual(s.waysHome, [{ via: 'DEA', jumps: 3 }, { via: 'AAABCA', jumps: 6 }]);
			assert.strictEqual(chainGraph.waysHomeText(s.waysHome), 'Home via DEA: 3 jumps · via AAABCA: 6 jumps');
			// AAABC's system: 4 jumps through AAABCA and DEA's system, 5 up the A branch; it lights the 4
			assert.deepStrictEqual(g.byId[9].waysHome, [{ via: 'AAABCA', jumps: 4 }, { via: 'AAABC', jumps: 5 }]);
			assert.deepStrictEqual(g.byId[9].wayHome.map(e => e.name), ['AAABCA', 'DEA', 'DE', 'D']);
			assert.strictEqual(g.byId[9].dist, 4);
			assert.deepStrictEqual(g.byId[8].waysHome, [{ via: 'AAAB', jumps: 4 }, { via: 'AAABC', jumps: 5 }]);
			// home has no way home; nodes off the loop have one way, so no tooltip
			assert.deepStrictEqual(g.byId[1].waysHome, []);
			assert.strictEqual(chainGraph.waysHomeText([{ via: 'A', jumps: 1 }]), '');
		});
		it('layers are the holes from home in the tree of hole names', () => {
			const g = layout(userCase);
			assert.deepStrictEqual([1, 2, 3, 4, 5, 6, 7, 8, 9].map(id => g.byId[id].depth), [0, 1, 1, 2, 2, 3, 3, 4, 5]);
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
		it('lays out a tab of many homes quickly (60 homes, 300+ systems in one map)', () => {
			// k-space overview style: each home has a short chain; neighbouring chains share a system (loop rows), so all of
			// it is one map with a loop between each pair of neighbours
			const list = [];
			for (let h = 1; h <= 60; h++) { list.push([h, null, String(31000000 + h)]); }
			let id = 100;
			const tip = {};
			for (let h = 1; h <= 60; h++) {
				let parent = h;
				for (let d = 0; d < 5; d++) { id++; list.push([id, parent, String(31100000 + h * 10 + d), 'H' + h + 'D' + d]); parent = id; }
				tip[h] = parent;
			}
			for (let h = 1; h < 60; h++) { id++; list.push([id, tip[h], String(31100000 + (h + 1) * 10 + 3), 'X' + h, ['loop']]); }
			// rows in breadth-first order by depth, as chain.nodes() gives them
			const depth = {};
			list.forEach(r => { depth[r[0]] = r[1] === null ? 0 : depth[r[1]] + 1; });
			const c = chainOf(list.slice().sort((a, b) => depth[a[0]] - depth[b[0]] || a[0] - b[0]));
			const started = Date.now();
			const g = layout(c);
			const took = Date.now() - started;
			assert.strictEqual(g.components.length, 1);
			assert.ok(g.visible.length > 300);
			assert.ok(took < 200, 'took ' + took + ' ms');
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
		it('collapse hides what is only reachable through the collapsed system, and the holes leaving it', () => {
			// home → A → B, home → C, and C's hole CB also into B
			const c = chainOf([[1, null, '31000001'], [2, 1, '31000010', 'A'], [3, 1, '31000020', 'C'],
				[4, 2, '31000011', 'AB'], [5, 2, '31000012', 'AC'], [6, 3, '31000011', 'CB', ['loop']]]);
			const a = layout(c, [31000010]);
			assert.ok(!a.byId[4].hidden, 'B stays: C\'s hole reaches it');
			assert.ok(a.byId[5].hidden, 'AC only through A');
			assert.strictEqual(a.byId[4].homeParent.id, 3);
			assert.deepStrictEqual(a.visibleEdges.map(e => e.id).sort(), [2, 3, 6], 'A\'s hole into B is not drawn');
			assert.strictEqual(a.components[0].cycles.length, 0);
			const cc = layout(c, [31000020]);
			assert.deepStrictEqual(cc.visibleEdges.map(e => e.id).sort(), [2, 3, 4, 5], 'C\'s loop hole is not drawn');
			assert.deepStrictEqual(cc.byId[4].alsoNames, []);
			assert.strictEqual(cc.components[0].cycles.length, 0);
			const home = layout(c, [31000001]);
			assert.deepStrictEqual(home.visible.map(n => n.id), [1]);
			// the user's case with A collapsed: the A branch is still reached through DEA's system and AAABCA
			const u = layout(userCase, [31000010]);
			assert.strictEqual(u.visible.length, 9);
			assert.strictEqual(u.byId[9].homeParent.id, 7);
			assert.strictEqual(u.components[0].cycles.length, 0);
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
			assert.deepStrictEqual(pts[0], g.byId[cycleStart(g)].pos);
		});
	});
	describe('the renderer', () => {
		// No DOM under mocha: just enough of document / $ / options, and a stand-in for the Org Chart (Top) renderer
		const saved = {};
		const names = ['document', '$', 'options', 'ChainMapRendererOrgchartTop'];
		let fallbackDraws, fallbackThrows, build;
		beforeEach(() => {
			names.forEach(n => { saved[n] = { had: n in global, v: global[n] }; });
			const container = { children: [], appendChild: () => {} };
			global.document = { getElementById: id => id === 'map-container' ? container : null };
			global.$ = () => ({ children: () => ({ remove: () => {} }) });
			global.options = { chain: { nodeSpacing: { x: 1, y: 1 } } };
			fallbackDraws = [];
			fallbackThrows = false;
			global.ChainMapRendererOrgchartTop = function() {
				this.draw = function(map, lines, collapsed) {
					fallbackDraws.push({ map: map, container: this.container, collapsed: collapsed });
					if (fallbackThrows) { throw new Error('fallback broke too'); }
				};
			};
			build = chainGraph.build;
			chainGraph.build = () => { throw new Error('graph broke'); };
		});
		afterEach(() => {
			chainGraph.build = build;
			names.forEach(n => { if (saved[n].had) { global[n] = saved[n].v; } else { delete global[n]; } });
		});
		const quiet = fn => { const warn = console.warn; console.warn = () => {}; try { fn(); } finally { console.warn = warn; } };
		it('draws the chain as Org Chart (Top) when the graph fails, and is ready again after', () => {
			const r = new ChainMapRendererGraph({ updateCollapsed: () => {} });
			const map = { rows: [] }, lines = [];
			quiet(() => r.draw(map, lines, ['31000001']));
			assert.strictEqual(fallbackDraws.length, 1);
			assert.strictEqual(fallbackDraws[0].map, map);
			assert.deepStrictEqual(fallbackDraws[0].collapsed, ['31000001']);
			assert.strictEqual(fallbackDraws[0].container, global.document.getElementById('map-container'), 'in the same container');
			assert.strictEqual(r.drawing, false);
			quiet(() => r.draw(map, lines, []));
			assert.strictEqual(fallbackDraws.length, 2, 'one fallback renderer, drawn again');
		});
		it('never throws out of draw, even when the fallback fails too', () => {
			const r = new ChainMapRendererGraph({ updateCollapsed: () => {} });
			fallbackThrows = true;
			quiet(() => assert.doesNotThrow(() => r.draw({ rows: [] }, [], [])));
			assert.strictEqual(r.drawing, false);
			assert.strictEqual(fallbackDraws.length, 1);
		});
	});
});
