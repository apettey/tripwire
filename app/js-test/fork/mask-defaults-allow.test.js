const assert = require('assert');
const fs = require('fs');
const path = require('path');
const { include } = require('../helpers/helpers');
include('app/js/fork/mask-defaults');

describe('maskDefaults allow-list', () => {
	const root = path.join(__dirname, '..', '..', '..');

	it('is the same list as the server and as the keys the Settings rows store', () => {
		const php = fs.readFileSync(path.join(root, 'maskadmin/maskadmin.inc.php'), 'utf8');
		const body = php.match(/const MASKADMIN_DEFAULTS_ALLOW = \[([^\]]*)\]/)[1];
		const server = [...body.matchAll(/'([A-Za-z0-9_]+)'/g)].map(m => m[1]).sort();
		const keys = new Set();
		const dir = path.join(root, 'app/js/fork');
		fs.readdirSync(dir).filter(f => f.endsWith('.js') && f !== 'settings-sections.js').forEach(f => {
			fs.readFileSync(path.join(dir, f), 'utf8').split('forkSettings.register(').slice(1).forEach(chunk => {
				const m = chunk.slice(0, 900).match(/\bkey:\s*"([A-Za-z0-9_]+)"/);
				if (m) { keys.add(m[1]); }
			});
		});
		assert.deepStrictEqual(maskDefaults.ALLOWED.slice(0, server.length).sort(), server);
		assert.strictEqual(new Set(maskDefaults.ALLOWED.slice(0, server.length)).size, server.length);
		// anything past the server's keys is a made-up key another test pushed (mask-defaults.test.js), never a real one
		maskDefaults.ALLOWED.slice(server.length).forEach(k => assert.ok(['a', 'b', 'x', 'ok', 'alpha', 'zeta'].includes(k), 'extra key ' + k));
		keys.delete('favoritesPanel');   // left out on purpose: it carries the admin's own favourite systems
		keys.delete('usageStats');       // left out on purpose: sending usage statistics is each user's own privacy choice
		keys.delete('hints');            // left out on purpose: feature tips are each user's own (and hold their tip history)
		keys.delete('multiTrack');       // left out on purpose: which of my own characters switch is each user's own choice
		keys.delete('notifications');    // left out on purpose: which corner suits you depends on your own screen and layout
		keys.delete('browserCheck');     // left out on purpose: warnings about your own browser (ad blocker, antivirus) are each user's own
		assert.deepStrictEqual([...keys].sort(), server);
	});

	it('rejects keys that are not Settings keys, including prototype names', () => {
		['other', 'masks', 'chain', '__proto__', 'constructor', 'prototype', 'hasOwnProperty', ''].forEach(k => {
			assert.strictEqual(maskDefaults.allowedKey(k), false, k);
		});
		const polluted = JSON.parse('{"__proto__": {"x": 1}, "constructor": {"y": 1}, "sizeTags": {"enabled": true}}');
		const opts = {};
		maskDefaults.overlay(opts, polluted, {});
		assert.deepStrictEqual(Object.keys(opts), ['sizeTags']);
		assert.strictEqual({}.x, undefined);
	});
});
