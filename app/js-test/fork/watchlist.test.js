const assert = require('assert');
const { include } = require('../helpers/helpers');
include('public/js/combine');
include('app/js/fork/size-tags');
include('app/js/fork/watchlist');
const cases = JSON.parse(require('fs').readFileSync('watchlist/tests/cases.json', 'utf8'));

const wl = watchlist;
const sid = name => Number(Object.keys(appData.systems).find(k => appData.systems[k].name === name));
const HOME = sid('J115405');		// C5, static H296
const WR_C5 = sid('J122515');		// C5 Wolf-Rayet, static H296
const C2 = sid('J150627');			// C2, statics E545 (null) + N062 (C5)
const PULSAR_C3 = sid('J133207');	// C3 Pulsar, static D845 (high-sec)
const AMAMAKE = sid('Amamake');		// low-sec, Heimatar
const JITA = sid('Jita'), PERIMETER = sid('Perimeter');
const THERA = sid('Thera'), SENTINEL = sid('Sentinel MZ'), C13 = sid('J000102');
const POCHVEN = Number(Object.keys(appData.systems).find(k => appData.systems[k].factionID == 500026));

// Rows and lines shaped like chain.nodes() output: node v, its system, the parent node, the step's type
function root(v, systemID) { return { c: [{ v: v, systemID: systemID, f: "<div id='node" + v + "' data-nodeid='" + systemID + "' class='node top-level'><div class='nodeIcons'><div style='float: left;'><i class='effect'></i></div></div></div>" }, { v: null }] }; }
function child(v, parent, systemID, type, depth) {
	const pathHome = [];
	for (let i = 1; i < (depth || 1); i++) { pathHome.push({ systemID: 0 }); }
	pathHome.push({ systemID: systemID, type: type || 'K162' });
	return { c: [{ v: v, systemID: systemID, f: "<div id='node" + v + "' data-nodeid='" + systemID + "' class='node '><div class='nodeIcons'><div style='float: left;'><i class='effect'></i></div></div></div>" }, { v: parent }], pathHome: pathHome };
}
function line(v, parent, wormholeID) { return [v, parent, [], wormholeID]; }

/** HOME -(H296 #1)-> WR_C5 -(D845 #2)-> PULSAR_C3 ; HOME -(N062 #3)-> C2 ; HOME -(???? #4)-> AMAMAKE */
function sampleChain() {
	return {
		map: { rows: [
			root(1, HOME),
			child(2, 1, WR_C5, 'H296', 1),
			child(3, 1, C2, 'K162', 1),
			child(4, 1, AMAMAKE, '????', 1),
			child(5, 2, PULSAR_C3, 'K162', 2)
		] },
		lines: [line(2, 1, 1), line(3, 1, 3), line(4, 1, 4), line(5, 2, 2)]
	};
}
const types = { 1: 'H296', 2: 'D845', 3: 'N062', 4: '????' };
const sizes = { 1: 'XL', 2: 'L', 3: 'L', 4: null };
function model(result, tracked) {
	const r = result || sampleChain();
	const byChild = {};
	r.lines.forEach(l => { byChild[l[0]] = l[3]; });
	return wl.chainModel(r, {
		typeFor: id => types[id],
		sizeFor: row => sizes[byChild[row.c[0].v]],
		trackedSystemID: tracked
	});
}
const filter = (id, conditions, extra) => Object.assign({ id: id, name: 'Filter ' + id, enabled: true, conditions: wl.normaliseConditions(conditions) }, extra || {});
const matchedSystems = (filters, m) => wl.match(filters, m || model(), appData).map(x => x.systemID);

describe('Watchlist', () => {
	describe('settings (per user)', () => {
		it('Missing key: everything on, default sound', () => assert.deepEqual(wl.settings({}),
			{ enabled: true, popups: true, markers: true, soundEnabled: true, sound: 'tone-chime', volume: 70 }));
		it('No options at all', () => assert.equal(wl.settings(undefined).enabled, true));
		it('enabled(): missing means on, explicit false is off', () => {
			assert.ok(wl.enabled({}));
			assert.ok(wl.enabled({ watchlist: {} }));
			assert.ok(!wl.enabled({ watchlist: { enabled: false } }));
		});
		it('Each switch on its own', () => assert.deepEqual(wl.settings({ watchlist: { enabled: true, popups: false, markers: false, soundEnabled: false } }),
			{ enabled: true, popups: false, markers: false, soundEnabled: false, sound: 'tone-chime', volume: 70 }));
		it('Unknown sound falls back, volume clamped', () => {
			const s = wl.settings({ watchlist: { sound: 'javascript:alert(1)', volume: 400 } });
			assert.equal(s.sound, 'tone-chime');
			assert.equal(s.volume, 100);
		});
		it('A tone is kept', () => assert.equal(wl.settings({ watchlist: { sound: 'tone-klaxon' } }).sound, 'tone-klaxon'));
		it('An earlier "no sound" choice means the sound is off', () => assert.equal(wl.settings({ watchlist: { sound: 'none' } }).soundEnabled, false));
		it('Filters in the user options are ignored (they are the mask\'s now)', () => assert.equal(wl.settings({ watchlist: { filters: [{ id: 'a' }] } }).filters, undefined));
	});

	describe('shared cases (watchlist/tests/cases.json, also run by watchlist/tests/watchlist_test.php)', () => {
		const data = cases.data;
		cases.normaliseFilter.forEach((c, i) => it('normaliseFilter ' + i, () => assert.deepStrictEqual(wl.normaliseFilter(c.in), c.out)));
		cases.normaliseFilters.forEach((c, i) => it('normaliseFilters ' + i, () => assert.deepStrictEqual(wl.normaliseFilters(c.in).map(f => f.id), c.out)));
		cases.classKeys.forEach((c, i) => it('classKeys ' + i, () =>
			assert.deepStrictEqual(wl.classKeys(c.systemID !== undefined ? data.systems[c.systemID] : c.system), c.keys)));
		cases.leadsTo.forEach(c => it('leadsTo ' + c.leadsTo, () => assert.deepStrictEqual(wl.leadsToKeys(c.leadsTo, wl.index(data).byName), c.keys)));
		cases.sizeOf.forEach(c => it('size of ' + c.jump, () => {
			const cls = sizeTags.sizeOf(c.jump);
			assert.strictEqual(cls, c.size);
		}));
		cases.entries.forEach((c, i) => it('entries ' + i, () => {
			const entries = wl.entriesFromLinks(c.chain.systems, c.chain.links);
			assert.deepStrictEqual(entries.map(e => ({ systemID: e.systemID, connections: e.connections.map(x => x.wormholeID) })), c.out);
			const types = {};
			entries.forEach(e => e.connections.forEach(x => { types[x.wormholeID] = x.type; }));
			assert.deepStrictEqual(types, c.types);
		}));
		cases.match.forEach(c => it('match: ' + c.name, () => {
			const matches = wl.match(wl.normaliseFilters(c.filters), { entries: wl.entriesFromLinks(c.chain.systems, c.chain.links) }, data);
			assert.deepStrictEqual(matches.map(m => ({ key: m.key, filterID: m.filterID, systemID: m.systemID, wormholeIDs: m.wormholeIDs })), c.expected);
		}));
	});

	describe('classes', () => {
		it('C1-C6', () => assert.deepEqual(wl.classKeys(appData.systems[HOME]), ['C5']));
		it('C13 is shattered', () => assert.deepEqual(wl.classKeys(appData.systems[C13]), ['C13', 'Shattered']));
		it('Thera', () => assert.deepEqual(wl.classKeys(appData.systems[THERA]), ['Thera']));
		it('Drifter systems are shattered', () => assert.deepEqual(wl.classKeys(appData.systems[SENTINEL]), ['Drifter', 'Shattered']));
		it('Shattered C1-C6: exactly the 75 J0xxxxx systems of class 1-6 (ID 31002505-31002579), the Sansha ones too', () => {
			const shattered = Object.keys(appData.systems).filter(id => wl.classKeys(appData.systems[id]).indexOf('Shattered') >= 0
				&& appData.systems[id].class >= 1 && appData.systems[id].class <= 6).map(Number);
			assert.strictEqual(shattered.length, 75);
			assert.ok(shattered.every(id => id >= 31002505 && id <= 31002579));
			const sansha = Object.keys(appData.systems).filter(id => wl.classKeys(appData.systems[id]).indexOf('Sansha') >= 0)
				.map(id => appData.systems[id].name).sort();
			assert.deepEqual(sansha, ['J005299', 'J010556', 'J011195']);
		});
		it('Sansha systems: the same list in watchlist.inc.php', () => {
			const php = require('fs').readFileSync('watchlist/watchlist.inc.php', 'utf8');
			const m = /const WATCHLIST_SANSHA_SYSTEMS = \[([^\]]*)\]/.exec(php);
			assert.deepEqual(m[1].split(',').map(s => s.trim().replace(/'/g, '')), wl.SANSHA_SYSTEMS);
			assert.ok(php.indexOf("const WATCHLIST_SHATTERED_NAME = '/" + wl.SHATTERED_NAME.source + "/';") >= 0);
			const list = name => new RegExp('const ' + name + ' = \\[([^\\]]*)\\]').exec(php)[1].split(',').map(s => s.trim().replace(/'/g, ''));
			assert.deepEqual(list('WATCHLIST_CLASSES'), wl.CLASSES.map(x => x.key));
			assert.deepEqual(list('WATCHLIST_LEADS_TO_CLASSES'), wl.CLASSES.filter(x => x.leadsTo !== false).map(x => x.key));
		});
		it('Pochven', () => assert.deepEqual(wl.classKeys(appData.systems[POCHVEN]), ['Pochven']));
		it('High-sec, low-sec (as the app shows them)', () => {
			assert.deepEqual(wl.classKeys(appData.systems[JITA]), ['HS']);
			assert.deepEqual(wl.classKeys(appData.systems[AMAMAKE]), ['LS']);
		});
		it('Null-sec', () => assert.deepEqual(wl.classKeys({ security: -0.4, regionID: 10000001 }), ['NS']));
		it('Unknown system: nothing', () => assert.deepEqual(wl.classKeys(undefined), []));
		it('leadsTo texts', () => {
			const ix = wl.index(appData);
			assert.deepEqual(wl.leadsToKeys('Class-5', ix.byName), ['C5']);
			assert.deepEqual(wl.leadsToKeys('High-Sec', ix.byName), ['HS']);
			assert.deepEqual(wl.leadsToKeys('Triglavian', ix.byName), ['Pochven']);
			assert.deepEqual(wl.leadsToKeys('Turnur', ix.byName), ['LS']);
			['J055520', 'J110145', 'J164710', 'J200727', 'J174618'].forEach(j => assert.deepEqual(wl.leadsToKeys(j, ix.byName), ['Drifter', 'Shattered']));
			assert.deepEqual(wl.leadsToKeys(appData.wormholes.S877.leadsTo, ix.byName), ['Drifter', 'Shattered']);
			assert.deepEqual(wl.leadsToKeys('J122515', ix.byName), ['C5']);
			assert.deepEqual(wl.leadsToKeys('Nowhere', ix.byName), []);
		});
	});

	describe('chain model', () => {
		const m = model(null, WR_C5);
		const entry = id => m.entries.find(e => e.systemID === id);
		it('One entry per real system, in chain order', () => assert.deepEqual(m.entries.map(e => e.systemID), [HOME, WR_C5, C2, AMAMAKE, PULSAR_C3]));
		it('Connections of a system, to its parent and its children: real type, K162 never', () => {
			assert.deepEqual(entry(WR_C5).connections, [{ wormholeID: 1, type: 'H296', size: 'XL' }, { wormholeID: 2, type: 'D845', size: 'L' }]);
			assert.deepEqual(entry(AMAMAKE).connections, [{ wormholeID: 4, type: null, size: null }]);
			assert.deepEqual(entry(HOME).connections.map(c => c.wormholeID), [1, 3, 4]);
		});
		it('Jumps from home', () => assert.deepEqual(m.entries.map(e => e.jumpsHome), [0, 1, 1, 1, 2]));
		it('Jumps from the tracked system, both directions', () => assert.deepEqual(m.entries.map(e => e.jumpsMe), [1, 0, 2, 2, 1]));
		it('Not tracked or off the chain: unknown', () => {
			assert.deepEqual(model(null, null).entries.map(e => e.jumpsMe), [null, null, null, null, null]);
			assert.deepEqual(model(null, JITA).entries.map(e => e.jumpsMe), [null, null, null, null, null]);
		});
		it('Skips calculated gate-route nodes, destination nodes and unknown systems', () => {
			const r = sampleChain();
			r.map.rows.push(Object.assign(child(6, 4, JITA, 'K162', 2), { pathHome: [{ systemID: AMAMAKE }, { systemID: JITA, path: [1, 2] }] }));
			r.map.rows.push(Object.assign(child('dest-1', 4, PERIMETER), { destination: true }));
			r.map.rows.push(child(7, 1, '3|1234', 'K162'));
			assert.deepEqual(model(r).entries.map(e => e.systemID), [HOME, WR_C5, C2, AMAMAKE, PULSAR_C3]);
		});
		it('A system on the chain twice (loop): one entry, both nodes and connections', () => {
			const r = sampleChain();
			r.map.rows.push(child(8, 3, WR_C5, 'K162', 2));
			r.lines.push(line(8, 3, 9));
			const e = model(r).entries.find(x => x.systemID === WR_C5);
			assert.deepEqual(e.nodeIDs, [2, 8]);
			assert.deepEqual(e.connections.map(c => c.wormholeID), [1, 2, 9]);
			assert.equal(e.jumpsHome, 1);
		});
		it('Empty or missing result', () => {
			assert.deepEqual(wl.chainModel(undefined, {}).entries, []);
			assert.deepEqual(wl.chainModel({ map: { rows: [] }, lines: [] }, {}).entries, []);
		});
	});

	describe('matching', () => {
		it('A J-code', () => assert.deepEqual(matchedSystems([filter('a', { systemID: PULSAR_C3 })]), [PULSAR_C3]));
		it('A k-space system by name (through the editor)', () => {
			const f = wl.fromForm({ name: 'Amamake', system: 'amamake' }, appData, [], 1).filter;
			assert.deepEqual(matchedSystems([f]), [AMAMAKE]);
		});
		it('Any of several systems, comma-separated (through the editor)', () => {
			const f = wl.fromForm({ name: 'Several', system: 'J133207, amamake ,, J100001,Jita' }, appData, [], 1).filter;
			assert.deepEqual(f.conditions.systemIDs, [PULSAR_C3, AMAMAKE, sid('J100001'), JITA]);
			assert.deepEqual(matchedSystems([f]), [AMAMAKE, PULSAR_C3]);
		});
		it('A filter saved with one systemID still matches', () => {
			assert.deepEqual(matchedSystems(wl.normaliseFilters([{ id: 'old', name: 'Old', conditions: { systemID: PULSAR_C3 } }])), [PULSAR_C3]);
		});
		it('A J-code not on the chain: no match', () => assert.deepEqual(matchedSystems([filter('a', { systemID: sid('J100001') })]), []));
		it('Class', () => assert.deepEqual(matchedSystems([filter('a', { classes: ['C5'] })]), [HOME, WR_C5]));
		it('Any of several classes', () => assert.deepEqual(matchedSystems([filter('a', { classes: ['C2', 'LS'] })]), [C2, AMAMAKE]));
		it('Class and effect together', () => {
			assert.deepEqual(matchedSystems([filter('a', { classes: ['C5'], effects: ['Wolf-Rayet Star'] })]), [WR_C5]);
			assert.deepEqual(matchedSystems([filter('a', { classes: ['C3'], effects: ['Wolf-Rayet Star'] })]), []);
			assert.deepEqual(matchedSystems([filter('a', { effects: ['Pulsar', 'Wolf-Rayet Star'] })]), [WR_C5, PULSAR_C3]);
		});
		it('Region', () => assert.deepEqual(matchedSystems([filter('a', { regionID: appData.systems[AMAMAKE].regionID })]), [AMAMAKE]));
		it('Constellation', () => assert.deepEqual(matchedSystems([filter('a', { constellationID: appData.systems[HOME].constellationID })]),
			[HOME, WR_C5, C2, PULSAR_C3].filter(id => appData.systems[id].constellationID === appData.systems[HOME].constellationID)));
		it('Static leading to a class ("has a C5 static")', () => assert.deepEqual(matchedSystems([filter('a', { staticLeadsTo: 'C5' })]), [HOME, WR_C5, C2]));
		it('Static leading to a class combined with the class', () => assert.deepEqual(matchedSystems([filter('a', { classes: ['C2'], staticLeadsTo: 'C5' })]), [C2]));
		it('Static to high-sec', () => assert.deepEqual(matchedSystems([filter('a', { staticLeadsTo: 'HS' })]), [PULSAR_C3]));
		it('A specific static type', () => assert.deepEqual(matchedSystems([filter('a', { staticType: 'N062' })]), [C2]));
		it('Connection type: both systems it joins', () => {
			assert.deepEqual(matchedSystems([filter('a', { whType: 'H296' })]), [HOME, WR_C5]);
			assert.deepEqual(matchedSystems([filter('a', { whType: 'N062' })]), [HOME, C2]);
			assert.deepEqual(matchedSystems([filter('a', { whType: 'D845' })]), [WR_C5, PULSAR_C3]);
		});
		it('Connection type: an unknown hole never matches', () => assert.deepEqual(matchedSystems([filter('a', { whType: 'K162' })]), []));
		it('Hole type leading to a class (H296 and N062 lead to C5)', () => assert.deepEqual(matchedSystems([filter('a', { whLeadsTo: 'C5' })]), [HOME, WR_C5, C2]));
		it('Hole type leading to high-sec (D845)', () => assert.deepEqual(matchedSystems([filter('a', { whLeadsTo: 'HS' })]), [WR_C5, PULSAR_C3]));
		it('Same matches whichever end the chain map starts from', () => {
			// The same H296 between HOME and WR_C5, the chain rooted at WR_C5 this time
			const reversed = { map: { rows: [root(1, WR_C5), child(2, 1, HOME, 'K162', 1)] }, lines: [line(2, 1, 1)] };
			const forward = { map: { rows: [root(1, HOME), child(2, 1, WR_C5, 'H296', 1)] }, lines: [line(2, 1, 1)] };
			[{ whLeadsTo: 'C5' }, { whType: 'H296' }, { whType: 'H296', classes: ['C5'], effects: ['Wolf-Rayet Star'] }].forEach(c => {
				assert.deepEqual(matchedSystems([filter('a', c)], model(reversed)).sort(), matchedSystems([filter('a', c)], model(forward)).sort());
			});
		});
		it('Connection type and system class together', () => assert.deepEqual(matchedSystems([filter('a', { whType: 'D845', classes: ['C3'] })]), [PULSAR_C3]));
		it('Connection conditions must fit the same hole', () => assert.deepEqual(matchedSystems([filter('a', { whType: 'D845', minSize: 'XL' })]), []));
		it('Minimum size', () => {
			assert.deepEqual(matchedSystems([filter('a', { minSize: 'L' })]), [HOME, WR_C5, C2, PULSAR_C3]);
			assert.deepEqual(matchedSystems([filter('a', { minSize: 'XL' })]), [HOME, WR_C5]);
		});
		it('Jumps from you', () => assert.deepEqual(matchedSystems([filter('a', { classes: ['C5', 'C3', 'C2'], maxJumpsMe: 1 })], model(null, WR_C5)), [HOME, WR_C5, PULSAR_C3]));
		it('Jumps from you, location unknown: no match', () => assert.deepEqual(matchedSystems([filter('a', { classes: ['C5'], maxJumpsMe: 5 })], model(null, null)), []));
		it('Jumps from home', () => assert.deepEqual(matchedSystems([filter('a', { classes: ['C5', 'C3'], maxJumpsHome: 1 })]), [HOME, WR_C5]));
		it('Disabled filter never matches', () => assert.deepEqual(matchedSystems([filter('a', { classes: ['C5'] }, { enabled: false })]), []));
		it('A filter without conditions never matches', () => assert.deepEqual(matchedSystems([filter('a', {})]), []));
		it('Several filters: each match names its filter', () => {
			const m = wl.match([filter('a', { systemID: AMAMAKE }), filter('b', { classes: ['LS'] })], model(), appData);
			assert.deepEqual(m.map(x => x.key), ['a|' + AMAMAKE, 'b|' + AMAMAKE]);
			assert.deepEqual(m[0].nodeIDs, [4]);
			assert.deepEqual(wl.namesByNode(m), { 4: ['Filter a', 'Filter b'] });
		});
		it('Grouped per filter', () => assert.deepEqual(
			wl.groupByFilter(wl.match([filter('a', { classes: ['C5'] })], model(), appData)),
			[{ filterID: 'a', filterName: 'Filter a', systemIDs: [HOME, WR_C5] }]));
	});

	describe('new matches (repeat suppression)', () => {
		const m1 = wl.match([filter('a', { classes: ['C5'] })], model(), appData);
		const all = model().entries.map(e => e.systemID);
		const T = 1000000, MIN = 60 * 1000;
		it('First time: everything is new', () => {
			const d = wl.diff(null, m1, all, T);
			assert.deepEqual(d.fresh.map(x => x.systemID), [HOME, WR_C5]);
			assert.deepEqual(d.seen, { ['a|' + HOME]: T, ['a|' + WR_C5]: T });
		});
		it('Same matches on the next sync: nothing new', () => {
			const d1 = wl.diff(null, m1, all, T);
			assert.deepEqual(wl.diff(d1.seen, m1, all, T + MIN).fresh, []);
		});
		it('Only the newly added system is announced', () => {
			const d1 = wl.diff(null, m1, all, T);
			const extra = { key: 'a|31000999', filterID: 'a', filterName: 'Filter a', systemID: 31000999, nodeIDs: [9] };
			assert.deepEqual(wl.diff(d1.seen, m1.concat([extra]), all.concat([31000999]), T + MIN).fresh, [extra]);
		});
		it('Still on the map but no longer matching, then matching again: announced again', () => {
			const d1 = wl.diff(null, m1, all, T);
			const gone = wl.diff(d1.seen, m1.slice(0, 1), all, T + MIN);	// WR_C5 still on the chain, no longer matching
			assert.deepEqual(gone.fresh, []);
			assert.deepEqual(Object.keys(gone.seen), ['a|' + HOME]);
			assert.deepEqual(wl.diff(gone.seen, m1, all, T + 2 * MIN).fresh.map(x => x.systemID), [WR_C5]);
		});
		it('Viewing an unconnected system and back (no chain tab): nothing announced again', () => {
			// J115405's chain: matches announced; view Jita (the chain is just Jita); back to J115405
			const d1 = wl.diff(null, m1, all, T);
			assert.equal(d1.fresh.length, 2);
			const jita = model({ map: { rows: [root(1, JITA)] }, lines: [] });
			const atJita = wl.diff(d1.seen, wl.match([filter('a', { classes: ['C5'] })], jita, appData), jita.entries.map(e => e.systemID), T + MIN);
			assert.deepEqual(atJita.fresh, []);
			assert.deepEqual(Object.keys(atJita.seen).sort(), Object.keys(d1.seen).sort());
			assert.deepEqual(wl.diff(atJita.seen, m1, all, T + 2 * MIN).fresh, []);
		});
		it('An empty chain (still loading) keeps them too', () => {
			const d1 = wl.diff(null, m1, all, T);
			assert.deepEqual(wl.diff(wl.diff(d1.seen, [], [], T + MIN).seen, m1, all, T + 2 * MIN).fresh, []);
		});
		it('Gone from the map for longer than FORGET_MS: announced again', () => {
			const d1 = wl.diff(null, m1, all, T);
			const away = wl.diff(d1.seen, [], [JITA], T + wl.FORGET_MS + 1);
			assert.deepEqual(away.seen, {});
			assert.equal(wl.diff(away.seen, m1, all, T + wl.FORGET_MS + 2).fresh.length, 2);
		});
		it('Remembered since it last matched, not since first seen', () => {
			const d1 = wl.diff(null, m1, all, T);
			const later = wl.diff(d1.seen, m1, all, T + wl.FORGET_MS - MIN);
			const away = wl.diff(later.seen, [], [JITA], T + wl.FORGET_MS + MIN);
			assert.equal(Object.keys(away.seen).length, 2);
		});
		it('Legacy true values count as now', () => {
			assert.deepEqual(wl.diff({ ['a|' + WR_C5]: true }, [], [JITA], T).seen, { ['a|' + WR_C5]: T });
		});
		it('The same system for another filter is new for that filter', () => {
			const d1 = wl.diff(null, m1, all, T);
			const m2 = m1.concat(wl.match([filter('b', { systemID: WR_C5 })], model(), appData));
			assert.deepEqual(wl.diff(d1.seen, m2, all, T + MIN).fresh.map(x => x.key), ['b|' + WR_C5]);
		});
		it('Duplicate keys count once', () => assert.equal(wl.diff(null, m1.concat(m1), all, T).fresh.length, 2));
		it('Context key per mask and chain tab', () => {
			assert.equal(wl.contextKey('123.2', ''), '123.2#viewing');
			assert.equal(wl.contextKey('123.2', 31002238), '123.2#31002238');
			assert.notEqual(wl.contextKey('123.2', 1), wl.contextKey('456.2', 1));
		});
	});

	describe('chain map marker', () => {
		it('Badge and class on matching nodes, names escaped', () => {
			const r = sampleChain();
			wl.decorate(r, { 2: ["<b>Hunt</b>", "It's here"] });
			const f = r.map.rows[1].c[0].f;
			assert.ok(f.indexOf("class='node watchlist-match ") >= 0);
			assert.ok(f.indexOf("title='Watchlist: &lt;b&gt;Hunt&lt;/b&gt;, It&#39;s here'") >= 0);
			assert.ok(f.indexOf('<b>') < 0);
			assert.ok(f.indexOf("<div class='nodeIcons'><div style='float: left;'><i class='effect'></i><span class='watchlist-badge'") >= 0);
			assert.equal(r.map.rows[0].c[0].f.indexOf('watchlist'), -1);
		});
		it('Decorating twice adds one badge', () => {
			const r = sampleChain();
			wl.decorate(r, { 2: ['a'] });
			wl.decorate(r, { 2: ['a'] });
			assert.equal(r.map.rows[1].c[0].f.split('watchlist-badge').length, 2);
		});
	});

	describe('editor', () => {
		it('Builds a filter from the form', () => {
			const r = wl.fromForm({ name: ' C5 WR ', classes: ['C5'], effects: ['Wolf-Rayet Star'], whType: 'h296', minSize: 'L', maxJumpsMe: '3', maxJumpsHome: '' }, appData, [], 1000);
			assert.deepEqual(r.filter, { id: 'f' + (1000).toString(36), name: 'C5 WR', enabled: true, discord: true, sound: true,
				conditions: { classes: ['C5'], effects: ['Wolf-Rayet Star'], whType: 'H296', minSize: 'L', maxJumpsMe: 3 } });
		});
		it('Region and constellation by name', () => {
			const r = wl.fromForm({ name: 'x', region: 'the forge', constellation: 'Jita' }, appData, [], 1);
			assert.equal(r.filter.conditions.regionID, appData.systems[JITA].regionID);
			assert.equal(r.filter.conditions.constellationID, appData.systems[JITA].constellationID);
			assert.equal(r.filter.conditions.constellationRef, JITA);
		});
		it('Keeps the ID when editing, new ID otherwise', () => {
			const existing = [{ id: 'abc' }];
			assert.equal(wl.fromForm({ id: 'abc', name: 'x', classes: ['C1'] }, appData, existing, 1).filter.id, 'abc');
			assert.notEqual(wl.fromForm({ id: 'zzz', name: 'x', classes: ['C1'] }, appData, existing, 1).filter.id, 'zzz');
		});
		it('New IDs never clash', () => assert.equal(wl.newID([{ id: 'f1' }], 1), 'f2'));
		it('Errors: no name, unknown system, K162, bad jumps', () => {
			const r = wl.fromForm({ name: '', system: 'Nowhere', whType: 'K162', staticType: 'X999', maxJumpsMe: '-1' }, appData, [], 1);
			assert.deepEqual(r.errors.map(e => e.field), ['name', 'system', 'staticType', 'whType', 'maxJumpsMe']);
		});
		it('Errors: every unknown system is named, at most MAX_SYSTEMS', () => {
			assert.deepEqual(wl.fromForm({ name: 'x', system: 'Jita, Nowhere, Neverland' }, appData, [], 1).errors,
				[{ field: 'system', message: 'Unknown systems "Nowhere", "Neverland"' }]);
			const many = Array.from({ length: wl.MAX_SYSTEMS + 1 }, () => 'Jita').join(',');
			assert.deepEqual(wl.fromForm({ name: 'x', system: many }, appData, [], 1).errors,
				[{ field: 'system', message: 'Up to ' + wl.MAX_SYSTEMS + ' systems per filter' }]);
		});
		it('The same system twice is kept once', () => {
			assert.deepEqual(wl.fromForm({ name: 'x', system: 'Jita, jita' }, appData, [], 1).filter.conditions.systemIDs, [JITA]);
		});
		it('Several systems in the form, comma-separated', () => {
			const f = wl.fromForm({ name: 'x', system: 'J122515, Jita' }, appData, [], 1).filter;
			assert.equal(wl.toForm(f, appData).system, 'J122515, Jita');
		});
		it('Error: no conditions', () => assert.deepEqual(wl.fromForm({ name: 'x' }, appData, [], 1).errors, [{ field: '', message: 'Add at least one condition' }]));
		it('Form round trip', () => {
			const f = wl.fromForm({ name: 'x', system: 'J122515', region: 'Derelik', constellation: 'Jita', classes: ['C5'], effects: ['Pulsar'],
				staticLeadsTo: 'C5', staticType: 'H296', whType: 'D845', whLeadsTo: 'HS', minSize: 'M', maxJumpsMe: '0', maxJumpsHome: '4' }, appData, [], 1).filter;
			const form = wl.toForm(f, appData);
			assert.deepEqual(wl.fromForm(form, appData, [f], 2).filter, f);
		});
		it('Empty form for a new filter', () => assert.deepEqual(wl.toForm(null, appData).classes, []));
		it('Ping Discord and Play sound are ticked for a new filter and for one saved without them', () => {
			const blank = wl.toForm(null, appData);
			assert.deepStrictEqual([blank.discord, blank.sound], [true, true]);
			const old = wl.toForm(wl.normaliseFilter({ id: 'a', name: 'Old', conditions: { classes: ['C5'] } }), appData);
			assert.deepStrictEqual([old.discord, old.sound], [true, true]);
		});
		it('Ping Discord and Play sound unticked are saved as false, and read back', () => {
			const f = wl.fromForm({ name: 'x', classes: ['C5'], discord: false, sound: false }, appData, [], 1).filter;
			assert.deepStrictEqual([f.discord, f.sound], [false, false]);
			const form = wl.toForm(f, appData);
			assert.deepStrictEqual([form.discord, form.sound], [false, false]);
			assert.deepStrictEqual(wl.fromForm(form, appData, [f], 2).filter, f);
			assert.deepStrictEqual(wl.normaliseFilter(f), f);
		});
		it('Only one tick off', () => {
			const f = wl.fromForm({ name: 'x', classes: ['C5'], discord: true, sound: false }, appData, [], 1).filter;
			assert.deepStrictEqual([f.discord, f.sound], [true, false]);
		});
	});

	describe('Ping Discord and jump limits', () => {
		it('Applies to filters without a jump limit', () => assert.strictEqual(wl.discordApplies({ classes: ['C5'] }), true));
		it('Not to filters with jumps from you or from home (never posted)', () => {
			assert.strictEqual(wl.discordApplies({ classes: ['C5'], maxJumpsMe: 0 }), false);
			assert.strictEqual(wl.discordApplies({ maxJumpsHome: 3 }), false);
		});
		it('The editor disables the tick as soon as a jump field is filled', () => {
			assert.strictEqual(wl.formUsesLocation({ maxJumpsMe: '', maxJumpsHome: '  ' }), false);
			assert.strictEqual(wl.formUsesLocation({ maxJumpsMe: '0' }), true);
			assert.strictEqual(wl.formUsesLocation({ maxJumpsHome: '4' }), true);
			assert.strictEqual(wl.formUsesLocation(null), false);
		});
		it('The stored tick is kept for a filter with a jump limit', () => {
			const f = wl.fromForm({ name: 'x', classes: ['C2'], maxJumpsMe: '3', discord: false }, appData, [], 1).filter;
			assert.strictEqual(f.discord, false);
		});
	});

	describe('Play sound (per filter)', () => {
		const filters = [{ id: 'loud', sound: true }, { id: 'quiet', sound: false }, { id: 'old' }];
		it('A new match of a filter with sound on plays', () => assert.strictEqual(wl.playsSound([{ filterID: 'loud' }], filters), true));
		it('Filters saved before the tick play', () => assert.strictEqual(wl.playsSound([{ filterID: 'old' }], filters), true));
		it('Only matches of quiet filters: no sound', () => assert.strictEqual(wl.playsSound([{ filterID: 'quiet' }, { filterID: 'quiet' }], filters), false));
		it('A batch mixing quiet and loud filters plays', () => assert.strictEqual(wl.playsSound([{ filterID: 'quiet' }, { filterID: 'loud' }], filters), true));
		it('Nothing new: no sound', () => assert.strictEqual(wl.playsSound([], filters), false));
		it('Desktop notification: silent when the member’s sound or the filter’s Play sound is off', () => {
			assert.strictEqual(wl.desktopSilent({ soundEnabled: true }, 'loud', filters), false);
			assert.strictEqual(wl.desktopSilent({ soundEnabled: true }, 'old', filters), false);
			assert.strictEqual(wl.desktopSilent({ soundEnabled: true }, 'quiet', filters), true);
			assert.strictEqual(wl.desktopSilent({ soundEnabled: false }, 'loud', filters), true);
			assert.strictEqual(wl.desktopSilent(wl.settings({ watchlist: { sound: 'none' } }), 'loud', filters), true);
			assert.strictEqual(wl.desktopSilent(wl.settings({}), 'loud', filters), false);
		});
		it('Unknown filter (removed meanwhile) counts as on', () => assert.strictEqual(wl.playsSound([{ filterID: 'gone' }], filters), true));
	});

	describe('describe', () => {
		it('Conditions in words', () => assert.deepEqual(
			wl.describe(wl.normaliseConditions({ systemID: WR_C5, classes: ['C5', 'C6'], effects: ['Wolf-Rayet Star'], staticLeadsTo: 'C5',
				whType: 'H296', minSize: 'L', maxJumpsMe: 1, maxJumpsHome: 3 }), appData),
			['J122515', 'C5 or C6', 'Wolf-Rayet', 'static to C5', 'hole H296', 'hole size L or larger', '≤ 1 jump from you', '≤ 3 jumps from home']));
		it('Region and constellation', () => assert.deepEqual(
			wl.describe({ regionID: appData.systems[JITA].regionID, constellationID: appData.systems[JITA].constellationID, constellationRef: JITA }, appData),
			['in The Forge', 'in the constellation of Jita']));
		it('Several systems', () => assert.deepEqual(wl.describe({ systemIDs: [WR_C5, JITA] }, appData), ['J122515 or Jita']));
		it('Nothing', () => assert.deepEqual(wl.describe(undefined, appData), []));
	});

	describe('the hole that makes the match', () => {
		const m = model();
		it('Each system knows the line it is reached through', () => assert.deepEqual(m.entries.map(e => e.inbound), [[], [1], [3], [4], [2]]));
		it('Hole conditions: the holes that make the match', () => {
			const matches = wl.match([filter('a', { whType: 'H296' })], m, appData);
			assert.deepEqual(matches.map(x => [x.systemID, x.viaHole, x.wormholeIDs]), [[HOME, true, [1]], [WR_C5, true, [1]]]);
			assert.deepEqual(wl.namesByHole(matches), { 1: ['Filter a'] });
		});
		it('System conditions: the hole the chain map reaches the system through', () => {
			const matches = wl.match([filter('a', { systemID: PULSAR_C3 }), filter('b', { classes: ['C5'] })], m, appData);
			assert.deepEqual(wl.namesByHole(matches), { 2: ['Filter a'], 1: ['Filter b'] });	// the home system has no line in
		});
		it('Lines: marked with the class, the child node gets the names for its size tag', () => {
			const r = sampleChain();
			r.map.rows[1].c[0].sizeTag = { size: 'XL', certain: true, jump: 2e9 };
			wl.decorateHoles(r, { 1: ['<b>Hunt</b>'], 4: ['Low-sec'] });
			assert.deepEqual(r.lines.map(l => l[2].indexOf(wl.HOLE_CLASS) >= 0), [true, false, true, false]);
			assert.deepEqual(r.map.rows[1].c[0].sizeTag, { size: 'XL', certain: true, jump: 2e9, watchlist: ['<b>Hunt</b>'] });
			assert.deepEqual(r.map.rows[3].c[0].sizeTag, { size: null, watchlist: ['Low-sec'] });
			// Again without the marks (e.g. a filter paused): back to how it was
			wl.decorateHoles(r, {});
			assert.deepEqual(r.lines.map(l => l[2].indexOf(wl.HOLE_CLASS) >= 0), [false, false, false, false]);
			assert.deepEqual(r.map.rows[1].c[0].sizeTag, { size: 'XL', certain: true, jump: 2e9 });
			assert.equal(r.map.rows[3].c[0].sizeTag, undefined);
		});
		it('The size tag shows the eye, names escaped; an eye alone without a size', () => {
			const withSize = sizeTags.tagHtml({ size: 'L', certain: true, jump: 375e6, watchlist: ["<b>Hunt</b>", "It's"] }, 'size-tag-connector', 'left: 1px; top: 2px');
			assert.ok(withSize.indexOf('size-tag-watchlist') >= 0 && withSize.indexOf('<i data-icon="eye"></i>L') >= 0, withSize);
			assert.ok(withSize.indexOf('title="Watchlist: &lt;b&gt;Hunt&lt;/b&gt;, It&#39;s · Max ship 375 kt') >= 0, withSize);
			assert.ok(withSize.indexOf('<b>') < 0);
			const only = sizeTags.tagHtml({ size: null, watchlist: ['x'] }, 'size-tag-connector', 'left: 1px; top: 2px');
			assert.equal(only, '<span class="size-tag size-tag-watchlist size-tag-watchlist-only size-tag-connector" style="left: 1px; top: 2px" title="Watchlist: x"><i data-icon="eye"></i></span>');
			assert.equal(sizeTags.tagHtml({ size: 'S', certain: true, jump: 5e6 }).indexOf('eye'), -1);
		});
	});

	describe('mask switch', () => {
		const loaded = (mask, filters) => ({ loaded: true, mask: { id: mask }, filters: filters });
		const f = [filter('a', { classes: ['C5'] })];
		it('Same mask in either form', () => {
			assert.deepEqual([wl.sameMask('98000001.2', 98000001.2), wl.sameMask('98000001.2', '98000001.2'), wl.sameMask('98000001.2', '98000002.2'),
				wl.sameMask('', ''), wl.sameMask(null, undefined)], [true, true, false, false, false]);
		});
		it('The loaded filters only for their own mask', () => {
			assert.strictEqual(wl.filtersFor(loaded('98000001.2', f), '98000001.2'), f);
			assert.deepEqual(wl.filtersFor(loaded('98000001.2', []), '98000001.2'), []);
			assert.strictEqual(wl.filtersFor(loaded('98000001.2', f), '98000002.2'), null, 'the previous mask\'s filters are not matched on the new mask');
			assert.strictEqual(wl.filtersFor({ loaded: false, mask: null, filters: [] }, '98000001.2'), null);
		});
		it('Asks for the new mask\'s filters at once, then retries while the server still answers for the old one', () => {
			const old = loaded('98000001.2', f);
			assert.strictEqual(wl.needsReload(old, '98000001.2', null, 0), false, 'nothing to do on the same mask');
			assert.strictEqual(wl.needsReload(old, '98000002.2', null, 0), true, 'switched: ask now');
			assert.strictEqual(wl.needsReload(old, '98000002.2', { mask: '98000001.2', at: 0, pending: true }, 1), true, 'a request for another mask does not count');
			assert.strictEqual(wl.needsReload(old, '98000002.2', { mask: '98000002.2', at: 0, pending: true }, 99999), false, 'under way');
			assert.strictEqual(wl.needsReload(old, '98000002.2', { mask: '98000002.2', at: 0, pending: false }, wl.MASK_RETRY_MS - 1), false, 'just asked');
			assert.strictEqual(wl.needsReload(old, '98000002.2', { mask: '98000002.2', at: 0, pending: false }, wl.MASK_RETRY_MS), true, 'ask again');
			assert.strictEqual(wl.needsReload(loaded('98000002.2', []), '98000002.2', { mask: '98000002.2', at: 0, pending: false }, 99999), false, 'loaded');
		});
		it('No match on the new mask with the previous mask\'s filters', () => {
			const filters = wl.filtersFor(loaded('98000001.2', f), '98000002.2');
			assert.deepEqual(filters ? wl.match(filters, model(), appData) : [], []);
			assert.ok(wl.match(wl.filtersFor(loaded('98000002.2', f), '98000002.2'), model(), appData).length > 0);
		});
	});

	describe('escape', () => {
		it('HTML special characters', () => assert.equal(wl.escape(`<a href="x">'&'</a>`), '&lt;a href=&quot;x&quot;&gt;&#39;&amp;&#39;&lt;/a&gt;'));
		it('null and undefined', () => assert.equal(wl.escape(null) + wl.escape(undefined), ''));
	});
});

describe('Watchlist small view: hits', () => {
	const m = (filterID, systemID, name) => ({ key: filterID + '|' + systemID, filterID: filterID, filterName: name || filterID, systemID: systemID });
	it('first seen: kept while it matches, new ones now, gone ones dropped; never mutates', () => {
		const before = { 'a|1': 1000, 'b|2': 2000 };
		const out = watchlist.hitSince(before, [m('a', 1), m('c', 3), m('c', 3)], {}, 5000);
		assert.deepEqual(out, { 'a|1': 1000, 'c|3': 5000 });
		assert.deepEqual(before, { 'a|1': 1000, 'b|2': 2000 });
		assert.deepEqual(watchlist.hitSince(null, [m('a', 1)], null, 7), { 'a|1': 7 });
		assert.deepEqual(watchlist.hitSince({ 'a|1': 'x' }, [m('a', 1)], null, 7), { 'a|1': 7 });
		assert.deepEqual(watchlist.hitSince({ 'a|1': 1 }, [], undefined, 7), {});
	});
	it('a hit whose system left the chain map keeps its time while diff() remembers it (FORGET_MS), as the pop-ups do', () => {
		const F = watchlist.FORGET_MS;
		const since = { 'a|1': 1000, 'b|2': 2000 };
		// You view an unconnected system: the chain shrinks to it, nothing matches
		const away = watchlist.diff({ 'a|1': 1000, 'b|2': 2000 }, [], [99], 3000);
		const kept = watchlist.hitSince(since, [], away.seen, 3000);
		assert.deepEqual(kept, { 'a|1': 1000, 'b|2': 2000 });
		// ... and come back: the hits keep their first-seen times
		assert.deepEqual(watchlist.hitSince(kept, [m('a', 1), m('b', 2)], {}, 4000), { 'a|1': 1000, 'b|2': 2000 });
		// Still on the map but no longer matching: forgotten (diff forgets it too)
		const still = watchlist.diff({ 'a|1': 1000 }, [], [1], 3000);
		assert.deepEqual(watchlist.hitSince({ 'a|1': 1000 }, [], still.seen, 3000), {});
		// Off the map for longer than FORGET_MS: forgotten
		const later = watchlist.diff({ 'a|1': 1000 }, [], [99], 1000 + F);
		assert.deepEqual(watchlist.hitSince({ 'a|1': 1000 }, [], later.seen, 1000 + F), {});
	});
	it('rows: the current hits once each, newest first, ties in the filters\' order', () => {
		const matches = [m('a', 1, 'Pulsar C5'), m('b', 2, 'High-sec'), m('a', 3, 'Pulsar C5'), m('a', 1, 'Pulsar C5')];
		const rows = watchlist.hitRows(matches, { 'a|1': 100, 'b|2': 300, 'a|3': 100 });
		assert.deepEqual(rows.map(r => r.key), ['b|2', 'a|1', 'a|3']);
		assert.deepEqual(rows[0], { key: 'b|2', filterName: 'High-sec', systemID: 2, since: 300 });
		assert.deepEqual(watchlist.hitRows([], {}), []);
		assert.deepEqual(watchlist.hitRows(matches).map(r => r.since), [0, 0, 0]);	// no times: the filters' order
	});
	it('"since": now, minutes, hours, days', () => {
		assert.equal(watchlist.ago(30000), 'now');
		assert.equal(watchlist.ago(5 * 60000), '5m');
		assert.equal(watchlist.ago(2 * 3600000), '2h');
		assert.equal(watchlist.ago(2 * 86400000), '2d');
	});
});
