const assert = require('assert');
const { include } = require('../helpers/helpers');
include('app/js/fork/chain-map-renderer-graph');
include('app/js/fork/loop-rings');

// Seeded random chains through a copy of chain.nodes()'s walk (chain-map.js): breadth first from the home systems, each
// hole used once (usedLinks), a row's markup named by the signature on its parent's side (or the hole's type), "loop"
// on a row whose system already has one, the chain modifiers carried down ("<m>-chain") and the lines reversed. Then
// loopRings.forLayout's invariants.
function random(seed) {
	return function() { seed = (seed * 1103515245 + 12345) % 2147483648; return seed / 2147483648; };
}
function gen(rnd) {
	const ri = n => Math.floor(rnd() * n);
	const nSys = 3 + ri(14), nRoots = 1 + ri(3);
	const sys = [];
	for (let i = 0; i < nSys; i++) { sys.push(String(31000100 + i)); }
	const holes = [];
	for (let i = 1; i < nSys; i++) { holes.push([sys[ri(i)], sys[i]]); }
	for (let k = ri(5); k > 0; k--) { const a = sys[ri(nSys)], b = sys[ri(nSys)]; if (a !== b) { holes.push([a, b]); } }
	const sigs = {}, wh = [];
	let sigId = 100;
	holes.forEach((h, i) => {
		const A = { id: sigId++, systemID: h[0], name: '', signatureID: 'abc' + i }, B = { id: sigId++, systemID: h[1], name: '', signatureID: 'xyz' + i };
		const m = ri(4);
		if (m === 0 || m === 3) { A.name = 'N' + i; }
		if (m === 1 || m === 3) { B.name = 'F' + i; }
		sigs[A.id] = A; sigs[B.id] = B;
		wh.push({ id: 5000 + i, initialID: A.id, secondaryID: B.id, type: 'C247', life: ri(5) ? 'stable' : 'critical', mass: ri(6) ? 'stable' : 'destab' });
	});
	const perm = sys.slice().sort(() => rnd() - 0.5);
	return { sys: sys, sigs: sigs, wh: wh, roots: perm.slice(0, nRoots) };
}
function nodes(g) {
	const rows = [], lines = [], chainList = [], usedLinks = new Set(), inMap = {}, links = [];
	const mk = (id, systemID, whId, inSig, name, classes) => "<div id='node" + id + "' data-nodeid='" + systemID + "'"
		+ (whId ? " data-sigid='" + whId + "'" : '') + (inSig ? " data-inSigid='" + inSig + "'" : '') + " class='node " + classes.join(' ') + "'>"
		+ "<h4 class='nodeSystem'><a href='.?system=J" + systemID + "'>J" + systemID + "</a></h4><h4 class='nodeType'>" + name + "</h4></div>";
	g.roots.forEach((s, i) => {
		rows.push({ c: [{ v: i + 1, f: mk(i + 1, s, null, null, '&nbsp;', ['top-level']), systemID: s }, { v: null }] });
		chainList.push([s, i + 1]);
	});
	for (let i = 0; i < chainList.length; i++) {
		const system = chainList[i];
		let childID = chainList.length;
		g.wh.forEach(w => {
			if (usedLinks.has(w.id)) { return; }
			const s1 = g.sigs[w.initialID], s2 = g.sigs[w.secondaryID];
			let parent, child;
			if (s1.systemID == system[0]) { parent = s1; child = s2; }
			else if (s2.systemID == system[0]) { parent = s2; child = s1; }
			else { return; }
			const type = s1.systemID == system[0] ? w.type : 'K162';
			const node = { id: w.id, life: w.life, mass: w.mass, parent: { id: system[1], systemID: parent.systemID },
				child: { id: ++childID, systemID: child.systemID, name: parent.name, sigIndex: parent.id, type: type } };
			links.push(node);
			chainList.push([child.systemID, node.child.id]);
			usedLinks.add(w.id);
		});
	}
	links.forEach(node => {
		const cls = inMap[node.child.systemID] ? ['loop'] : [];
		const mods = [];
		if (node.life == 'critical') { mods.push('eol'); }
		if (node.mass == 'destab') { mods.push('destab'); }
		const pm = (inMap[node.parent.systemID] || { chainModifiers: [] }).chainModifiers;
		const cm = mods.concat(pm.filter(p => mods.indexOf(p) < 0));
		cm.forEach(c => mods.push(c + '-chain'));
		const row = { c: [{ v: node.child.id, f: mk(node.child.id, node.child.systemID, node.id, node.child.sigIndex, node.child.name || node.child.type, cls.concat(mods)),
			systemID: node.child.systemID }, { v: node.parent.id }] };
		row.chainModifiers = cm;
		row.pathHome = (inMap[node.parent.systemID] || { pathHome: [] }).pathHome.concat(node.child);
		rows.push(row);
		lines.push([node.child.id, node.parent.id, mods, node.id]);
		inMap[node.child.systemID] = row;
	});
	lines.reverse();
	const holeSides = holeId => {
		const w = g.wh.filter(x => x.id == holeId)[0];
		if (!w) { return []; }
		return [g.sigs[w.initialID], g.sigs[w.secondaryID]].map(s => ({ systemID: s.systemID, id: s.id, name: s.name, signatureID: s.signatureID,
			type: s.id == w.initialID ? w.type : 'K162' }));
	};
	return { map: { rows: rows }, lines: lines, holeSides: holeSides };
}
const attr = (f, name) => { const m = new RegExp(name + "='([^']*)'").exec(f); return m ? m[1] : null; };
const elementId = f => { const m = /^<div id='([^']*)'/.exec(f); return m ? m[1] : null; };
const isRound = f => /class='node loop\b|class='[^']*\bloop\b/.test(f);

describe('Loops as rings: random chains (seeded)', () => {
	it('300 random chains of 1-3 homes keep the tree layouts\' invariants', function() {
		this.timeout(10000);
		const started = Date.now();
		let merged = 0;
		for (let n = 0; n < 300; n++) {
			const rnd = random(1000 + n);
			const g = gen(rnd);
			const c = nodes(g);
			const collapsed = rnd() < 0.2 ? [g.sys[Math.floor(rnd() * g.sys.length)]] : [];
			const where = 'chain ' + n + ' (collapsed ' + collapsed + ')';
			const p = loopRings.forLayout(c.map, c.lines, collapsed, {}, c.holeSides);
			const anyLoop = c.map.rows.some(r => isRound(r.c[0].f));
			if (!anyLoop) { assert.strictEqual(p, null, where + ': nothing to merge, the rows as chain.nodes() made them'); continue; }
			const built = chainGraph.build(c.map, c.lines, c.holeSides);
			if (!built.merged) { assert.strictEqual(p, null, where + ': nothing merged'); continue; }
			assert.ok(p, where);
			merged++;
			const rows = p.map.rows;
			const ids = rows.map(r => String(r.c[0].v));
			assert.strictEqual(new Set(ids).size, ids.length, where + ': row ids ' + ids);
			const seen = new Set();
			rows.forEach(r => {
				const parent = r.c[1].v;
				assert.ok(parent === null || seen.has(String(parent)), where + ': row ' + r.c[0].v + ' after its parent ' + parent);
				seen.add(String(r.c[0].v));
			});
			const elIds = rows.map(r => elementId(r.c[0].f));
			assert.strictEqual(new Set(elIds).size, elIds.length, where + ': element ids ' + elIds);
			const drawn = {};
			rows.forEach(r => {
				if (g.roots.indexOf(r.c[0].systemID) >= 0 || isRound(r.c[0].f)) { return; }
				drawn[r.c[0].systemID] = (drawn[r.c[0].systemID] || 0) + 1;
				assert.strictEqual(drawn[r.c[0].systemID], 1, where + ': ' + r.c[0].systemID + ' drawn once (apart from round copies)');
			});
			const rowById = {}, lineById = {};
			rows.forEach(r => { rowById[String(r.c[0].v)] = r; });
			p.lines.forEach(l => { lineById[String(l[0])] = l; });
			rows.forEach(r => {
				if (r.c[1].v === null) { return; }
				const line = lineById[String(r.c[0].v)];
				assert.ok(line, where + ': a line for row ' + r.c[0].v);
				assert.strictEqual(String(line[1]), String(r.c[1].v), where + ': line parent of ' + r.c[0].v);
				assert.strictEqual(attr(r.c[0].f, 'data-sigid'), String(line[3]), where + ': data-sigid of row ' + r.c[0].v);
				const parentSystem = rowById[String(r.c[1].v)].c[0].systemID;
				const side = c.holeSides(line[3]).filter(s => s.systemID === parentSystem)[0];
				assert.ok(side, where + ': hole ' + line[3] + ' has a side in the parent system ' + parentSystem);
				assert.strictEqual(attr(r.c[0].f, 'data-inSigid'), String(side.id), where + ': data-inSigid of row ' + r.c[0].v);
			});
			p.extras.forEach(x => {
				assert.ok(rowById[String(x.child)] && rowById[String(x.parent)], where + ': extra ' + x.id + ' ends ' + x.child + ' / ' + x.parent);
			});
		}
		assert.ok(merged > 50, 'enough chains with loops: ' + merged);
		assert.ok(Date.now() - started < 2000, 'took ' + (Date.now() - started) + ' ms');
	});
});
