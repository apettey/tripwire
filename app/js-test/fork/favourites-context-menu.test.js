const assert = require('assert');
const { include } = require('../helpers/helpers');
include('app/js/fork/favourites-context-menu');

const fcm = favouritesContextMenu;
const JITA = { name: 'Jita', security: 0.9 };
const J160650 = { name: 'J160650', class: 3 };
const CHARS = { 111: { characterName: 'Alpha' }, 222: { characterName: 'Bravo' } };
const tracking = (active) => ({ tracking: { active: active } });

describe('Favourites right-click menu', () => {
	it('is on unless options.favouritesMenu.enabled is false', () => {
		assert.strictEqual(fcm.enabled(undefined), true);
		assert.strictEqual(fcm.enabled({}), true);
		assert.strictEqual(fcm.enabled({ favouritesMenu: {} }), true);
		assert.strictEqual(fcm.enabled({ favouritesMenu: { enabled: true } }), true);
		assert.strictEqual(fcm.enabled({ favouritesMenu: { enabled: false } }), false);
		assert.strictEqual(fcm.enabled({ favouritesMenu: false }), true, 'not an object: the default');
	});

	it('right-click opens the menu only when it is on and the system is known', () => {
		assert.strictEqual(fcm.opensMenu({}, JITA), true);
		assert.strictEqual(fcm.opensMenu({}, J160650), true, 'w-space: opens, entries disabled');
		assert.strictEqual(fcm.opensMenu({}, null), false, 'unknown system: the browser menu');
		assert.strictEqual(fcm.opensMenu({}, undefined), false);
		assert.strictEqual(fcm.opensMenu({ favouritesMenu: { enabled: false } }, JITA), false, 'turned off');
	});

	it('the active character counts only with an ESI entry (the chain map\'s check)', () => {
		assert.strictEqual(fcm.activeCharacter(tracking('111'), CHARS), '111');
		assert.strictEqual(fcm.activeCharacter(tracking(222), CHARS), '222');
		assert.strictEqual(fcm.activeCharacter(tracking('333'), CHARS), null, 'not linked');
		assert.strictEqual(fcm.activeCharacter(tracking(null), CHARS), null);
		assert.strictEqual(fcm.activeCharacter(tracking('new'), CHARS), null, 'upstream placeholder');
		assert.strictEqual(fcm.activeCharacter({}, CHARS), null);
		assert.strictEqual(fcm.activeCharacter(tracking('111'), undefined), null);
		assert.strictEqual(fcm.activeCharacter(tracking('toString'), CHARS), null, 'no prototype keys');
	});

	it('destination entries: enabled for k-space with a tracked character, disabled in w-space or without one', () => {
		assert.deepStrictEqual(fcm.entryStates(JITA, tracking('111'), CHARS),
			{ setDest: true, addWay: true, setDestAll: true, addWayAll: true, copySystemName: true });
		assert.deepStrictEqual(fcm.entryStates(J160650, tracking('111'), CHARS),
			{ setDest: false, addWay: false, setDestAll: false, addWayAll: false, copySystemName: true });
		assert.deepStrictEqual(fcm.entryStates(JITA, tracking(null), CHARS),
			{ setDest: false, addWay: false, setDestAll: false, addWayAll: false, copySystemName: true });
		assert.deepStrictEqual(fcm.entryStates(null, tracking('111'), CHARS),
			{ setDest: false, addWay: false, setDestAll: false, addWayAll: false, copySystemName: false });
	});

	it('says why the entries are disabled', () => {
		assert.strictEqual(fcm.disabledReason(JITA, tracking('111'), CHARS), '');
		assert.ok(/wormhole/.test(fcm.disabledReason(J160650, tracking('111'), CHARS)));
		assert.ok(/wormhole/.test(fcm.disabledReason(J160650, tracking(null), {})), 'w-space first');
		assert.ok(/Track a character/.test(fcm.disabledReason(JITA, tracking(null), CHARS)));
		assert.ok(fcm.disabledReason(undefined, tracking('111'), CHARS));
	});

	it('sends to the active character, or every tracked one for the All Tracked entries', () => {
		assert.deepStrictEqual(fcm.targets('setDest', tracking('111'), CHARS), ['111']);
		assert.deepStrictEqual(fcm.targets('addWay', tracking('222'), CHARS), ['222']);
		assert.deepStrictEqual(fcm.targets('setDest', tracking('333'), CHARS), []);
		assert.deepStrictEqual(fcm.targets('setDestAll', tracking('111'), CHARS), ['111', '222']);
		assert.deepStrictEqual(fcm.targets('addWayAll', tracking('111'), CHARS), ['111', '222']);
		assert.deepStrictEqual(fcm.targets('addWayAll', tracking('111'), { 111: CHARS[111], 9: null }), ['111'], 'empty entries skipped');
		assert.deepStrictEqual(fcm.targets('copySystemName', tracking('111'), CHARS), []);
	});

	it('Set Destination clears waypoints, Add Waypoint keeps them', () => {
		assert.strictEqual(fcm.clearsWaypoints('setDest'), true);
		assert.strictEqual(fcm.clearsWaypoints('setDestAll'), true);
		assert.strictEqual(fcm.clearsWaypoints('addWay'), false);
		assert.strictEqual(fcm.clearsWaypoints('addWayAll'), false);
	});

	it('usage actions are the catalog\'s use words', () => {
		const catalog = JSON.parse(require('fs').readFileSync('public/fork/feature-catalog.json', 'utf8'));
		const entry = catalog.features.find(f => f.id === fcm.FEATURE);
		assert.ok(entry, 'catalog entry');
		['setDest', 'addWay', 'setDestAll', 'addWayAll', 'copySystemName'].forEach(cmd => assert.ok(entry.use.includes(fcm.usageAction(cmd)), cmd));
		assert.ok(entry.use.includes('menu_opened'));
		assert.strictEqual(fcm.usageAction('nope'), null);
		assert.strictEqual(entry.settingsKey, 'favouritesMenu');
	});

	it('result notices', () => {
		assert.deepStrictEqual(fcm.resultMessage('setDest', 'Jita', 1, []), { text: 'Destination set in game: Jita', color: 'green' });
		assert.deepStrictEqual(fcm.resultMessage('addWayAll', 'Jita', 2, []), { text: 'Waypoint added in game: Jita (2 characters)', color: 'green' });
		const partial = fcm.resultMessage('setDestAll', 'Jita', 1, ['Bravo']);
		assert.strictEqual(partial.color, 'yellow');
		assert.ok(/Could not set the destination in game for Bravo \(1 other done\)/.test(partial.text), partial.text);
		const failed = fcm.resultMessage('addWay', 'Jita', 0, ['Alpha']);
		assert.strictEqual(failed.color, 'red');
		assert.ok(/Could not add the waypoint in game for Alpha\./.test(failed.text), failed.text);
		assert.strictEqual(fcm.resultMessage('setDest', 'Jita', 0, []).color, 'red');
	});

	it('the menu has the chain map\'s labels and a copy entry', () => {
		const html = fcm.menuHtml();
		assert.ok(html.indexOf("id='favouritesMenu'") >= 0);
		['Set Destination', 'Add Waypoint', 'Set Destination (All Tracked)', 'Add Waypoint (All Tracked)'].forEach(l => assert.ok(html.indexOf('>' + l + '<') >= 0, l));
		['setDest', 'addWay', 'setDestAll', 'addWayAll', 'copySystemName'].forEach(c => assert.ok(html.indexOf("data-command='" + c + "'") >= 0, c));
		assert.strictEqual(fcm.copyLabel('Jita'), 'Copy "Jita"');
	});
});
