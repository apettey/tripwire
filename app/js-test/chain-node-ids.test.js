// Fork-owned: chain.nodes() must give every node on the map its own id (the org chart's `v`).
//
// Chain lines are [child v, parent v, classes, wormhole id]; rally, favourites routes/highlights and the route
// strip's hole names look nodes up by those ids, so two nodes sharing an id point a line at the wrong system.
// Regression: an EVE-Scout link skipped because the mask already maps that hole still used up an id, and the
// next system's links restarted numbering from chainList.length, reusing an id already on the map.
//
// chain-map.js builds the renderers and reads the page at load time, so it runs in its own vm sandbox with stubs
// (and the real EVE-Scout supplier) instead of polluting the globals other tests share.
const assert = require('assert');
const fs = require('fs');
const vm = require('vm');

const THERA = 31000005, KHERAM = 30003486, RETEKA = 30003880, J100001 = 31000100, JITA = 30000142;

function loadChain(eveScoutLinks, tabSystems) {
	const renderer = function() { return { switchTo() {}, switchFrom() {}, ready() { return true; } }; };
	const sandbox = {
		console, setInterval() {}, setTimeout() {},
		ChainMapRendererOrgchart: renderer, ChainMapRendererOrgchartTop: renderer,
		ChainMapRendererOrgchartSide: renderer, ChainMapRendererRadial: renderer,
		options: { chain: { renderer: 'orgChart', active: 0, tabs: [ { evescout: true, systemID: '0', name: 'Tab' } ], sigNameLocation: 'ref' } },
		// tabSystems: a chain tab rooted at these systems ("#chainTabs .current"); otherwise the viewing system's chain
		$: Object.assign(function() { return { length: tabSystems ? 1 : 0, data: () => tabSystems, hasClass: () => false, hide() {} }; },
			{ inArray: (x, a) => a.indexOf(x) }),
		_: { escape: s => s },
		systemAnalysis: { analyse: id => ({ systemTypeClass: '', systemTypeName: '', systemTypeModifiers: [], name: 'S' + id, statics: [] }) },
		systemRendering: { renderEffect: () => '', renderPath: () => '' },
		wormholeAnalysis: { wormholeFromTypePair: () => null, likelyWormhole: () => ({}) },
		viewingSystemID: THERA,
		tripwire: {
			systems: {
				[THERA]: { name: 'Thera', class: 12 }, [KHERAM]: { name: 'Kheram' }, [RETEKA]: { name: 'Reteka' },
				[J100001]: { name: 'J100001', class: 3 }, [JITA]: { name: 'Jita' },
			},
			client: { signatures: {
				// Thera -> Kheram (the same hole EVE-Scout reports), Kheram -> J100001
				1: { id: 1, systemID: THERA, signatureID: 'aox264', name: '', modifiedTime: '' },
				2: { id: 2, systemID: KHERAM, signatureID: 'cvd320', name: '', modifiedTime: '' },
				3: { id: 3, systemID: KHERAM, signatureID: 'abc123', name: '', modifiedTime: '' },
				4: { id: 4, systemID: J100001, signatureID: 'def456', name: '', modifiedTime: '' },
			} },
		},
	};
	vm.createContext(sandbox);
	vm.runInContext(fs.readFileSync('app/js/map-data-suppliers/eve-scout.js', 'utf8'), sandbox, { filename: 'eve-scout.js' });
	vm.runInContext(fs.readFileSync('app/js/chain-map.js', 'utf8'), sandbox, { filename: 'chain-map.js' });
	vm.runInContext('eveScout.links = ' + JSON.stringify(eveScoutLinks), sandbox);
	return sandbox;
}

const map = {
	101: { id: 101, initialID: 1, secondaryID: 2, parent: 'initial', type: 'V898', life: 'stable', mass: 'stable' },
	102: { id: 102, initialID: 3, secondaryID: 4, parent: 'initial', type: 'D382', life: 'stable', mass: 'stable' },
};
const esLink = (id, inSystem, outSig, inSig) => ({ id, remaining_hours: 10, wh_exits_outward: true, wh_type: 'V898',
	out_system_id: THERA, out_signature: outSig, in_system_id: inSystem, in_signature: inSig });

describe('Chain map node ids', () => {
	// Kheram's hole is on the mask and on EVE-Scout (skipped as a duplicate); Reteka's is only on EVE-Scout
	const links = [ esLink('1', KHERAM, 'AOX-264', 'CVD-320'), esLink('2', RETEKA, 'IFN-322', 'TVK-336') ];

	function draw(tabSystems) {
		const sandbox = loadChain(links, tabSystems);
		return sandbox.chain.nodes(JSON.parse(JSON.stringify(map)));
	}

	it('every node has its own id when an EVE-Scout link duplicates a mask hole', () => {
		const ids = draw().map.rows.map(r => r.c[0].v);
		assert.deepEqual(ids.filter((v, i) => ids.indexOf(v) != i), [], 'duplicate node ids: ' + ids.join(','));
	});

	it('each line joins the two systems of its own connection', () => {
		const result = draw();
		const systemOf = {};
		result.map.rows.forEach(r => { systemOf[r.c[0].v] = r.c[0].systemID; });
		const ends = {};
		result.lines.forEach(([child, parent, , whId]) => { ends[whId] = [systemOf[parent], systemOf[child]].map(Number); });
		assert.deepEqual(ends, {
			101: [THERA, KHERAM],
			'ES-2': [THERA, RETEKA],
			102: [KHERAM, J100001],
		});
	});

	it('on a tab with several top-level systems too', () => {
		const result = draw([JITA, THERA].join(','));	// Jita: a root with no connections
		const ids = result.map.rows.map(r => r.c[0].v);
		assert.deepEqual(ids.filter((v, i) => ids.indexOf(v) != i), [], 'duplicate node ids: ' + ids.join(','));
		const systemOf = {};
		result.map.rows.forEach(r => { systemOf[r.c[0].v] = r.c[0].systemID; });
		const esLine = result.lines.find(l => l[3] == 'ES-2');
		assert.deepEqual([systemOf[esLine[1]], systemOf[esLine[0]]].map(Number), [THERA, RETEKA]);
	});
});
