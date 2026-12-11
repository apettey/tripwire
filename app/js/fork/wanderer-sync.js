const wandererSync = {
	// Mask Admin > Wanderer (fork feature): link the mask to Wanderer maps (wanderer.ltd or self-hosted, up to 5); the server's
	// wanderer_sync.worker.php then keeps the two in step, one way, whether or not anyone has Tripwire open: Wanderer ->
	// Tripwire (direction "pull", import), Tripwire -> Wanderer ("push", export) or both ways ("both": push, then import). Mask admins only (public/wanderer.php). The Map API token is write-only: once saved it
	// shows as "saved, ends ...abcd". The page polls the status every 5 s while it is open. Each link shows its recent
	// problems and recoveries, and may post to the mask's Discord when it stops syncing and when it works again (#207).
	// Pure helpers first (tested: app/js-test/fork/wanderer-sync.test.js), browser code at the bottom. Keep
	// `const wandererSync` on the first line (test helper).

	URL: "wanderer.php",
	WINDOW: "wanderer",
	POLL_MS: 5000,
	data: null,		// last GET answer: {links, maxLinks, csrf, intervals, defaults, serverEnabled, now}
	busy: false,
	drawnIds: null,	// idsOf() of the answer the page was last drawn from
	pollTimer: null,

	escape: function(s) {
		return String(s === undefined || s === null ? "" : s).replace(/[&<>"']/g, function(c) {
			return { "&": "&amp;", "<": "&lt;", ">": "&gt;", "\"": "&quot;", "'": "&#39;" }[c];
		});
	},

	/** "just now", "3 min ago", "2 h ago", "in 2 min"; "" for no time */
	ago: function(iso, now) {
		const t = iso ? Date.parse(iso) : NaN;
		if (!isFinite(t)) { return ""; }
		const s = Math.round(((now === undefined ? Date.now() : now) - t) / 1000);
		const a = Math.abs(s);
		let text;
		if (a < 45) { return s >= 0 ? "just now" : "in a few seconds"; }
		if (a < 3600) { text = Math.round(a / 60) + " min"; }
		else if (a < 172800) { text = Math.round(a / 3600) + " h"; }
		else { text = Math.round(a / 86400) + " days"; }
		return s >= 0 ? text + " ago" : "in " + text;
	},

	/** Whether a link sends Tripwire's chain to Wanderer (push) rather than importing it */
	isPush: function(link) {
		return !!link && link.direction === "push";
	},

	/** Whether a link goes both ways (Tripwire's changes go out, Wanderer's come in; Tripwire wins a tie) */
	isBoth: function(link) {
		return !!link && link.direction === "both";
	},

	/** The direction a form value or link stands for: "pull", "push" or "both" */
	direction: function(v) {
		return v === "push" || v === "both" ? v : "pull";
	},

	/** The system a link syncs the chain around (#221, #224; wanderer/scope.php), or 0: the whole chain */
	scopeOf: function(link) {
		const id = Number(link && link.scopeSystemID) || 0;
		return id >= 30000000 && id < 32000000 ? id : 0;
	},

	/** A system's name (appData.systems, else the chain's tripwire.systems), else its id */
	scopeName: function(id) {
		const systems = typeof appData !== "undefined" && appData.systems ? appData.systems : (typeof tripwire !== "undefined" && tripwire.systems ? tripwire.systems : {});
		return systems[id] && systems[id].name ? String(systems[id].name) : String(id);
	},

	/** The Sync field of the form: {id} (0: the whole chain) or {error}. mode: "chain" or "one"; text: the typed system;
	systems: appData.systems; findByName: name -> id (routeDestinations.findByName) */
	pickScope: function(mode, text, systems, findByName) {
		if (mode !== "one") { return { id: 0, error: "" }; }
		const t = String(text === undefined || text === null ? "" : text).trim();
		if (!t) { return { id: 0, error: "Type the system to sync (or pick The whole chain)" }; }
		let id = /^\d+$/.test(t) ? Number(t) : (findByName ? findByName(t) : null);
		if (!id) {
			const want = t.toUpperCase();
			for (const k in (systems || {})) { if (String(systems[k].name).toUpperCase() === want) { id = Number(k); break; } }
		}
		if (!id || !(systems || {})[id] || id < 30000000) { return { id: 0, error: "Unknown system \"" + t + "\"" }; }
		// (Abyssal and other systems Wanderer can't map)
		if (id >= 32000000) { return { id: 0, error: "Wanderer can't map " + t + ": pick a k-space, wormhole or Pochven system" }; }
		return { id: Number(id), error: "" };
	},

	/** After a save or Disconnect: the systems the push locked that Wanderer wouldn't unlock (#221), or "" */
	unlockText: function(data) {
		const names = data && Array.isArray(data.unlockFailed) ? data.unlockFailed : [];
		return names.length ? " Couldn't unlock " + names.join(", ") + " on the Wanderer map: unlock it there, or Wanderer keeps it." : "";
	},

	/** What a link syncs, in plain words: the whole chain, or the chain around one system and what that means for its direction */
	scopeText: function(link) {
		const w = wandererSync;
		const id = w.scopeOf(link);
		if (!id) { return "The whole chain"; }
		const name = w.scopeName(id);
		if (w.isPush(link)) { return "The chain around " + name + ": the systems its holes lead to, any number of jumps away, their connections and signatures (" + name + " is added to the Wanderer map and locked there, also with no connection)"; }
		if (w.isBoth(link)) { return "The chain around " + name + ", both ways: the systems its holes lead to, any number of jumps away, their connections and signatures (the push adds " + name + " to the Wanderer map and locks it, also with no connection)"; }
		return "The chain around " + name + " on the Wanderer map: the systems its holes lead to, any number of jumps away, their holes, signatures, notes and structures";
	},

	/** How the map is kept in step, in plain words */
	modeText: function(link, serverEnabled) {
		if (!link) { return "Not linked"; }
		if (serverEnabled === false) { return "Off on this server (WANDERER_SYNC_ENABLED)"; }
		if (!link.enabled) { return "Paused"; }
		if (wandererSync.isPush(link)) {
			return link.firstImportAt ? "Tripwire -> Wanderer: changes go out within seconds, full check every " + link.intervalMin + " min" : "Waiting for the first push";
		}
		if (wandererSync.isBoth(link)) {
			if (!link.firstImportAt) { return "Waiting for the first sync"; }
			return "Both ways: changes go out within seconds and come in " + (link.mode === "live" ? "live (SSE)" : "every " + link.intervalMin + " min")
				+ (link.mode === "live" ? ", full check every " + link.intervalMin + " min" : "");
		}
		if (!link.firstImportAt) { return "Waiting for the first import"; }
		if (link.mode === "live") { return "Live (SSE), full check every 15 min"; }
		return "Polling every " + link.intervalMin + " min";
	},

	/** "created 7, adopted 2, updated 1, removed 0" from a run's counts (only the non-zero ones after the first two);
	push: the counts of a push (what was deleted on the other side is Wanderer's); linked: a link both ways, where what
	both sides had is linked as it is (not adopted: nothing is written) */
	countsText: function(c, push, linked) {
		if (!c) { return ""; }
		const parts = [];
		[["created", "created"], ["adopted", linked ? "linked" : "adopted"], ["updated", "updated"], ["removed", "removed"], ["dismissed", push ? "left alone (deleted in Wanderer)" : "left alone (deleted in Tripwire)"],
			["errors", "failed"], ["pending", "waiting for the next run"]].forEach(function(p) {
			const n = Number(c[p[0]]) || 0;
			if (n || p[0] === "created" || p[0] === "updated") { parts.push(n + " " + p[1]); }
		});
		return parts.join(", ");
	},

	/** Whether a run's counts changed anything */
	changed: function(c) {
		return !!c && ["created", "adopted", "updated", "removed", "dismissed", "errors"].some(function(k) { return Number(c[k]) > 0; });
	},

	/** The last run that changed something: counts.lastChange ({created, ..., byKind, first, at}); stored before that
	existed, the counts themselves with changedAt */
	lastChange: function(c) {
		if (!c) { return null; }
		if ("lastChange" in c) { return c.lastChange || null; }
		return c.changedAt ? Object.assign({}, c, { at: c.changedAt }) : null;
	},

	/** Per kind: "holes 3, signatures 3, notes 2, structures 1" (what the last run touched) */
	kindsText: function(c, linked) {
		if (!c || !c.byKind) { return ""; }
		const names = { hole: "holes", whsig: "wormhole signatures", sig: "signatures", note: "system notes", structure: "structures", conn: "connections", sys: "systems" };
		return Object.keys(names).filter(function(k) { return c.byKind[k]; }).map(function(k) {
			const b = c.byKind[k];
			const bits = [];
			["created", "adopted", "updated", "removed", "dismissed"].forEach(function(a) {
				if (b[a]) { bits.push(b[a] + " " + (linked && a === "adopted" ? "linked" : a === "dismissed" ? "left alone" : a)); }
			});
			return bits.length ? names[k] + ": " + bits.join(", ") : "";
		}).filter(Boolean).join("; ");
	},

	/** "1 hole", "3 holes" */
	many: function(n, word) { n = n || 0; return n + " " + word + (n === 1 ? "" : "s"); },

	/** Removals the last run held back that an admin may approve ({count, releaseAt}), or null ("no systems" is never approvable) */
	heldOf: function(link) {
		const h = link && link.enabled && !wandererSync.isPush(link) && link.counts && link.counts.held;
		return h && h.why !== "empty" && h.count > 0 ? { count: h.count, releaseAt: h.releaseAt || null } : null;
	},

	/** The confirm question of "Remove them now" */
	heldQuestion: function(count) {
		return "Remove " + count + " object" + (count === 1 ? "" : "s") + " that " + (count === 1 ? "is" : "are") + " no longer on the Wanderer map?";
	},

	/** The status rows: [[label, html], ...] */
	statusRows: function(data, now, systemName) {
		const w = wandererSync;
		const link = data && data.link;
		if (!link) { return []; }
		const rows = [];
		const map = link.mapName ? w.escape(link.mapName) + " <span class='ws-dim'>(" + w.escape(link.mapSlug) + ")</span>" : w.escape(link.mapSlug);
		rows.push(["Map", map + " <span class='ws-dim'>on " + w.escape(String(link.baseUrl).replace(/^https?:\/\//, "")) + "</span>"]);
		let mode = w.escape(w.modeText(link, data.serverEnabled));
		if (link.enabled && link.live && link.mode !== "live" && link.sseStatus) { mode += " <span class='ws-dim'>(" + w.escape(link.sseStatus) + ")</span>"; }
		rows.push(["Mode", mode]);
		if (w.scopeOf(link)) { rows.push(["Syncs", w.escape(w.scopeText(link))]); }
		if (link.requestedAt) { rows.push(["Sync now", "asked " + w.escape(w.ago(link.requestedAt, now)) + ", starts within seconds"]); }
		// what the last successful run did (counts are stored per run; a run's own counts only when stored with lastChange)
		const push = w.isPush(link);
		const both = w.isBoth(link);
		const sent = both && link.counts && link.counts.push ? link.counts.push : null;
		let ran = link.counts && "lastChange" in link.counts ? (w.changed(link.counts) ? w.countsText(link.counts, push, both) : "") : "";
		if (sent && w.changed(sent)) { ran = (ran ? "in " + ran + "; " : "") + "out " + w.countsText(sent, true, true); }
		if (link.counts && "lastChange" in link.counts && !ran) { ran = "nothing changed"; }
		rows.push(["Last sync", link.lastRunAt ? w.escape(w.ago(link.lastRunAt, now)) + (ran && link.lastSuccessAt === link.lastRunAt ? ": " + w.escape(ran) : "")
			+ (link.lastSuccessAt && link.lastSuccessAt !== link.lastRunAt ? " <span class='ws-dim'>(last success " + w.escape(w.ago(link.lastSuccessAt, now)) + ")</span>" : "") : "not yet"]);
		if (link.counts) {
			const c = link.counts;
			const lc = w.lastChange(c);
			rows.push(["Last changes", lc ? w.escape(w.countsText(lc, push, both)) + (lc.at ? " <span class='ws-dim'>" + w.escape(w.ago(lc.at, now)) + "</span>" : "")
				+ (lc.first ? " <span class='ws-dim'>(" + (push ? "first push" : "first import, no alerts") + ")</span>" : "")
				+ (w.kindsText(lc, both) ? "<br><span class='ws-dim'>" + w.escape(w.kindsText(lc, both)) + "</span>" : "") : "none yet"]);
			if (push) {
				rows.push(["From Tripwire", w.escape(w.many(c.holes, "hole") + " between known systems, " + w.many(c.signatures, "signature"))]);
				rows.push(["On the Wanderer map", w.escape(w.many(c.systems, "system") + ", " + w.many(c.connections, "wormhole connection"))]);
			} else {
				const seen = [c.systems + " systems", c.connections + " wormhole connections"];
				if (c.gates) { seen.push(c.gates + " gate / bridge links (not imported)"); }
				if (c.anomalies) { seen.push(c.anomalies + " anomalies (not imported)"); }
				if (!c.structuresRead) { seen.push("structures not readable"); }
				rows.push(["On the Wanderer map", w.escape(seen.join(", "))]);
				if (sent) {
					const sl = w.lastChange(sent);
					rows.push(["Sent to Wanderer", sl ? w.escape(w.countsText(sl, true, true)) + (sl.at ? " <span class='ws-dim'>" + w.escape(w.ago(sl.at, now)) + "</span>" : "")
						+ (w.kindsText(sl, true) ? "<br><span class='ws-dim'>" + w.escape(w.kindsText(sl, true)) + "</span>" : "") : "nothing yet"]);
					rows.push(["From Tripwire", w.escape(w.many(sent.holes, "hole") + " between known systems, " + w.many(sent.signatures, "signature"))]);
				}
			}
		}
		if (link.unconnected && !w.scopeOf(link)) { rows.push(["Not connected", w.escape(link.unconnected + " system" + (link.unconnected === 1 ? "" : "s") + " on the Wanderer map have no wormhole to the chain: Tripwire can't draw them")]); }
		if (link.homeSystemID) {
			const name = systemName ? systemName(link.homeSystemID) : "";
			rows.push(["Home in Wanderer", w.escape(name || String(link.homeSystemID)) + " <span class='ws-dim'>(not imported: in Tripwire, home is the system of your chain tab)</span>"]);
		}
		const held = w.heldOf(link);
		if (held) {
			rows.push(["Held back", w.escape(held.count + " object" + (held.count === 1 ? " is" : "s are") + " no longer on the Wanderer map, more than usually goes at once (or Wanderer had a hiccup), so they are kept for now and removed on their own once they stay missing for 3 syncs and 15 minutes")
				+ (held.releaseAt ? " <span class='ws-dim'>(" + w.escape(w.ago(held.releaseAt, now)) + " at the earliest)</span>" : "")
				+ ". <button type='button' class='ws-remove-held' data-count='" + held.count + "'>Remove them now...</button>"]);
		}
		if (link.lastError) { rows.push(["Problem", "<span class='ws-bad'>" + w.escape(link.lastError) + "</span>" + (link.lastErrorAt ? " <span class='ws-dim'>(" + w.escape(w.ago(link.lastErrorAt, now)) + ")</span>" : "")]); }
		if (link.enabled && link.nextRunAt && (link.mode !== "live" || both)) { rows.push([push || (both && link.mode === "live") ? "Next full check" : "Next run", w.escape(w.ago(link.nextRunAt, now))]); }
		rows.push(["Discord alerts", w.alertHtml(link, data.discord, now)]);
		return rows;
	},

	/** The link's Discord alerts, in plain words (html): on and where to, or why they are off */
	alertHtml: function(link, discord, now) {
		const w = wandererSync;
		if (!discord || !discord.ok) {
			return "off <span class='ws-dim'>(" + (discord && discord.why === "mask" ? "this mask can't post to Discord: only corporation masks with a Tripwire admin can"
				: "no Discord webhook is set up for this mask: add one in Mask Admin &gt; Discord") + ")</span>";
		}
		if (!link.alertDiscord) { return "off <span class='ws-dim'>(" + (discord.canChange === false ? "a corporation Tripwire admin can turn them on" : "Change... to turn them on") + ")</span>"; }
		const hooks = discord.webhooks || [];
		const hook = hooks.filter(function(h) { return h.id === link.alertWebhookID; })[0] || hooks[0];
		let out = "on" + (hook ? ", to " + w.escape(hook.name) : "");
		if (link.alertedAt) { out += " <span class='ws-bad'>(posted the problem to Discord " + w.escape(w.ago(link.alertedAt, now)) + "; a message follows when it works again)</span>"; }
		else { out += " <span class='ws-dim'>(once after " + w.escape(discord.runs || 3) + " runs in a row with a problem over " + w.escape(discord.minutes || 5) + " min or more, and once when it works again)</span>"; }
		return out;
	},

	/** Where a history row's problem came from: "Import", "Sending to Wanderer", "Live updates" */
	sourceText: function(h) {
		if (h.source === "live") { return "Live updates"; }
		return h.dir === "send" ? "Sending to Wanderer" : "Import";
	},

	/** "x12, first 3 h ago, last 2 min ago" for a repeated problem, "2 min ago" for one */
	whenText: function(h, now) {
		const w = wandererSync;
		if (!(h.repeats > 1)) { return w.ago(h.lastAt, now); }
		return "x" + h.repeats + ", first " + w.ago(h.firstAt, now) + ", last " + w.ago(h.lastAt, now);
	},

	/** The link's recent problems and recoveries, newest first (html; "" when there are none) */
	historyHtml: function(link, now) {
		const w = wandererSync;
		const list = (link && link.history) || [];
		if (!list.length) { return ""; }
		const rows = list.map(function(h) {
			if (h.kind === "recovered") {
				// (how long the problems lasted: from the first one it ends to the recovery)
				const took = w.ago(h.firstAt, Date.parse(h.lastAt));
				const after = / ago$/.test(took) ? ", after " + took.replace(/ ago$/, "") + " of problems" : "";
				return "<tr class='ws-recovered'><td>" + w.escape(w.ago(h.lastAt, now)) + "</td><td>" + w.escape(h.source === "live" ? "Live updates" : "Sync")
					+ "</td><td>" + w.escape((h.source === "live" ? "Connected again" : "Working again") + after) + "</td></tr>";
			}
			return "<tr><td>" + w.escape(w.whenText(h, now)) + "</td><td>" + w.escape(w.sourceText(h)) + "</td><td class='ws-bad'>" + w.escape(h.error) + "</td></tr>";
		});
		return "<div class='ws-history'><p class='ws-history-title'>Recent problems and recoveries <span class='ws-dim'>(newest first, the last " + list.length + ")</span></p>"
			+ "<table class='ws-history-table'>" + rows.join("") + "</table></div>";
	},

	/** The usage action of a save for the Discord alerts: "alerts_off" for a new link saved unticked, "alerts_on" /
	"alerts_off" for a link whose tick changed; null otherwise (a new link left on the default, so the counts are choices;
	no tick in the form: the mask has no Discord) */
	alertAction: function(link, f) {
		if (!f || typeof f.alertDiscord !== "boolean") { return null; }
		if (!link) { return f.alertDiscord ? null : "alerts_off"; }
		if (!!link.alertDiscord === f.alertDiscord) { return null; }
		return f.alertDiscord ? "alerts_on" : "alerts_off";
	},

	/** The Discord row of the link form: the tick (and the channel, with several webhooks), or why there is none */
	alertFormHtml: function(data, link, k) {
		const w = wandererSync;
		const discord = data && data.discord;
		if (!discord || !discord.ok) {
			return "<tr><th>Discord</th><td><span class='ws-dim'>" + (discord && discord.why === "mask" ? "No alerts: only corporation masks (with a Tripwire admin) can post to Discord."
				: "No alerts: set up a Discord webhook in Mask Admin &gt; Discord, then tick them here.") + "</span></td></tr>";
		}
		if (discord.canChange === false) {
			return "<tr><th>Discord</th><td><span class='ws-dim'>Alerts " + (link && link.alertDiscord ? "on" : "off")
				+ ". Only your corporation's Tripwire admins can change Discord alerts (as in Mask Admin &gt; Discord)."
				+ (link && link.alertDiscord ? " Pointing it at another map or direction turns them off until one of them turns them on again." : "") + "</span></td></tr>";
		}
		const hooks = discord.webhooks || [];
		const pick = link && hooks.some(function(h) { return h.id === link.alertWebhookID; }) ? link.alertWebhookID : (hooks[0] ? hooks[0].id : 0);
		return "<tr><th>Discord</th><td><label><input type='checkbox' class='ws-alert'" + (!link || link.alertDiscord ? " checked" : "") + "> Post when this map stops syncing, and when it works again</label>"
			+ (hooks.length > 1 ? " <label for='ws-alert-hook-" + k + "' class='ws-dim'>to</label> <select id='ws-alert-hook-" + k + "' class='ws-alert-hook' data-shown='" + w.escape(pick) + "'>"
				+ hooks.map(function(h) { return "<option value='" + w.escape(h.id) + "'" + (h.id === pick ? " selected" : "") + ">" + w.escape(h.name) + "</option>"; }).join("") + "</select>" : "")
			+ "<br><span class='ws-dim'>Once after " + w.escape(discord.runs || 3) + " runs in a row with a problem over " + w.escape(discord.minutes || 5) + " min or more, never again for the same outage; no pings.</span></td></tr>";
	},

	/** Checks before sending (the server checks again); returns a message or "" */
	validate: function(f, hasToken) {
		const url = String(f.baseUrl || "").trim();
		if (!/^https?:\/\/[^\s/?#]+/i.test(url)) { return "Enter the Wanderer address, e.g. https://wanderer.ltd"; }
		if (!String(f.mapSlug || "").trim()) { return "Enter the map's slug (the last part of its address in Wanderer)"; }
		if (!String(f.token || "").trim() && !hasToken) { return "Paste the map's API token (Wanderer: map settings > Public API)"; }
		if (f.scopeError) { return f.scopeError; }
		return "";
	},

	formHtml: function(data, key) {
		const w = wandererSync;
		const link = data && data.link;
		const k = w.escape(key === undefined ? (link ? link.linkID : "new") : key);
		const d = (data && data.defaults) || { baseUrl: "https://wanderer.ltd", intervalMin: 2 };
		const interval = link ? link.intervalMin : d.intervalMin;
		const intervals = (data && data.intervals) || [1, 2, 5, 10, 15];
		const tokenHint = link && link.hasToken ? "saved, ends ..." + link.tokenHint : "";
		const push = w.isPush(link);
		const both = w.isBoth(link);
		const one = w.scopeOf(link);
		// (data-scope-was: the system the form is drawn with, sent with a save: the server refuses it when the link's
		// system changed since, #221; not the link as the poll has it now)
		return "<table class='ws-form" + (push ? " ws-push" : "") + (both ? " ws-both" : "") + (one ? " ws-one" : "") + "' data-scope-was='" + one + "'>"
			+ "<tr><th><label for='ws-url-" + k + "'>Wanderer address</label></th><td><input type='text' id='ws-url-" + k + "' class='ws-url' maxlength='255' value='" + w.escape(link ? link.baseUrl : d.baseUrl) + "'>"
			+ " <span class='ws-dim'>wanderer.ltd or your own Wanderer</span></td></tr>"
			+ "<tr><th><label for='ws-slug-" + k + "'>Map</label></th><td><input type='text' id='ws-slug-" + k + "' class='ws-slug' maxlength='200' value='" + w.escape(link ? link.mapSlug : "") + "' placeholder='my-map'>"
			+ " <span class='ws-dim'>the map's slug or id (pasting its address works too)</span></td></tr>"
			+ "<tr><th><label for='ws-token-" + k + "'>Map API token</label></th><td><input type='password' id='ws-token-" + k + "' class='ws-token' maxlength='200' autocomplete='off' placeholder='" + w.escape(tokenHint || "paste the token") + "'>"
			+ " <span class='ws-dim'>Wanderer: map settings &gt; Public API. " + (tokenHint ? "Leave empty to keep the saved one." : "Stored encrypted, never shown again.") + "</span></td></tr>"
			+ "<tr><th><label for='ws-direction-" + k + "'>Direction</label></th><td><select id='ws-direction-" + k + "' class='ws-direction'>"
			+ "<option value='pull'" + (push || both ? "" : " selected") + ">Wanderer -&gt; Tripwire (import the Wanderer map)</option>"
			+ "<option value='push'" + (push ? " selected" : "") + ">Tripwire -&gt; Wanderer (send this mask's chain to Wanderer)</option>"
			+ "<option value='both'" + (both ? " selected" : "") + ">Both ways (Tripwire wins when both change the same thing)</option>"
			+ "</select>" + (link ? " <span class='ws-dim'>import &lt;-&gt; push starts the link afresh; to or from both ways keeps what the sync knows</span>" : "") + "</td></tr>"
			+ "<tr><th><label for='ws-scope-" + k + "'>Sync</label></th><td><select id='ws-scope-" + k + "' class='ws-scope'>"
			+ "<option value='chain'" + (one ? "" : " selected") + ">The whole chain</option>"
			+ "<option value='one'" + (one ? " selected" : "") + ">The chain around one system</option></select>"
			+ "<span class='ws-one-only'> <input type='text' class='ws-scope-system' aria-label='The system whose chain to sync' placeholder='e.g. J115405' maxlength='40' value='" + w.escape(one ? w.scopeName(one) : "") + "'></span>"
			+ "<span class='ws-dim ws-one-only'><br>This system and every system its wormholes lead to, any number of jumps away (not gates), with their connections, signatures and chain names, in the direction above. Other chains are left out. <span class='ws-push-only'>The system is sent to Wanderer even with no connection (locked there, so Wanderer keeps it). </span><span class='ws-both-only'>The system is sent to Wanderer even with no connection (locked there, so Wanderer keeps it). </span><span class='ws-pull-only ws-not-both'>Imported while it is on the Wanderer map (Wanderer removes a system with no connection unless it is locked there; an import doesn't lock it). </span>What the link synced before stays where it is; what later drops off the chain (a connection cut, here or on the map) is removed <span class='ws-push-only'>from the Wanderer map</span><span class='ws-pull-only ws-not-both'>from Tripwire</span><span class='ws-both-only'>from the Wanderer map and from Tripwire</span>, except the mask's home, systems Wanderer users locked and what is still connected to them<span class='ws-push-only'> or to another part of the map</span><span class='ws-both-only'> or to another part of the map</span>.</span></td></tr>"
			+ "<tr><th><label for='ws-interval-" + k + "'>Sync every</label></th><td><select id='ws-interval-" + k + "' class='ws-interval'>"
			+ intervals.map(function(m) { return "<option value='" + m + "'" + (m === interval ? " selected" : "") + ">" + m + " min</option>"; }).join("")
			+ "</select> <span class='ws-dim ws-pull-only'><span class='ws-not-both'>when live updates aren't available</span><span class='ws-both-only'>a full check; Tripwire's changes go out within seconds</span></span><span class='ws-dim ws-push-only'>a full check; changes go out within seconds</span></td></tr>"
			+ "<tr class='ws-pull-only'><th></th><td><label><input type='checkbox' class='ws-live'" + (!link || link.live ? " checked" : "") + "> Use live updates when available</label>"
			+ " <span class='ws-dim'>(Wanderer's event stream: changes arrive in seconds)</span></td></tr>"
			+ w.alertFormHtml(data, link, k)
			+ "<tr><th></th><td><label><input type='checkbox' class='ws-enabled'" + (!link || link.enabled ? " checked" : "") + "> Keep "
			+ "<span class='ws-pull-only ws-not-both'>this mask's map in step with Wanderer</span><span class='ws-both-only'>this mask's map and Wanderer in step</span><span class='ws-push-only'>the Wanderer map in step with this mask</span></label></td></tr>"
			+ "</table>"
			+ "<p class='ws-buttons'><button type='button' class='ws-test'>Test connection</button> <button type='button' class='ws-save'>" + w.saveLabel(link, w.direction(link && link.direction)) + "</button>"
			+ (link ? " <button type='button' class='ws-cancel'>Cancel</button>" : "") + "</p>";
	},

	/** The Save button: "Save" for a link, else what saving starts */
	saveLabel: function(link, direction) {
		if (link) { return "Save"; }
		return direction === "push" ? "Save and push" : (direction === "both" ? "Save and sync" : "Save and import");
	},

	/** What Save says after a first save */
	savedText: function(direction) {
		if (direction === "push") { return "Saved. The first push starts within seconds."; }
		if (direction === "both") { return "Saved. The first sync starts within seconds: Tripwire's chain goes out, then the Wanderer map comes in (no alerts)."; }
		return "Saved. The first import starts within seconds; it raises no alerts.";
	},

	/** A link as statusRows and formHtml take it: the page's answer with this one link */
	view: function(data, link) {
		return Object.assign({}, data || {}, { link: link || null });
	},

	/** The links of a GET answer (also one from before several maps: {link}) */
	linksOf: function(data) {
		if (!data) { return []; }
		if (Array.isArray(data.links)) { return data.links; }
		return data.link ? [data.link] : [];
	},

	/** The W mark number of a link that imports, with several such links (W1, W2... as wanderer_marks numbers them:
	the importing links in this page's order), else 0 */
	markNo: function(data, link) {
		const w = wandererSync;
		if (!link || w.isPush(link)) { return 0; }
		const imports = w.linksOf(data).filter(function(l) { return !w.isPush(l); });
		const i = imports.findIndex(function(l) { return String(l.linkID) === String(link.linkID); });
		return imports.length > 1 && i >= 0 ? i + 1 : 0;
	},

	/** A link's heading: its W mark number (several importing maps), its map's name, and which way it goes */
	linkTitle: function(link, data) {
		const w = wandererSync;
		const way = w.isPush(link) ? "Tripwire -> Wanderer" : (w.isBoth(link) ? "both ways" : "Wanderer -> Tripwire");
		const n = data ? w.markNo(data, link) : 0;
		const one = w.scopeOf(link) ? ", " + w.scopeName(w.scopeOf(link)) + "'s chain" : "";
		return (n ? "W" + n + ": " : "") + (link.mapName || link.mapSlug) + " (" + way + one + (link.enabled ? "" : ", paused") + ")";
	},

	statusHtml: function(data, link, now, systemName) {
		const w = wandererSync;
		const rows = w.statusRows(w.view(data, link), now, systemName);
		return rows.length ? "<table class='ws-status-table'>" + rows.map(function(r) { return "<tr><th>" + w.escape(r[0]) + "</th><td>" + r[1] + "</td></tr>"; }).join("") + "</table>"
			+ w.historyHtml(link, now) : "";
	},

	/** One linked map: heading, status, its buttons, and its form (hidden until Change) */
	linkHtml: function(data, link, now, systemName) {
		const w = wandererSync;
		return "<div class='ws-link' data-link='" + w.escape(link.linkID) + "'>"
			+ "<h4>" + w.escape(w.linkTitle(link, data)) + "</h4>"
			+ "<div class='ws-status'>" + w.statusHtml(data, link, now, systemName) + "</div>"
			+ "<p class='ws-actions'><button type='button' class='ws-now'>Sync now</button> <button type='button' class='ws-edit'>Change...</button> <button type='button' class='ws-disconnect'>Disconnect...</button></p>"
			+ "<div class='ws-form-box hidden'>" + w.formHtml(w.view(data, link)) + "</div>"
			+ "<p class='ws-result' aria-live='polite'></p></div>";
	},

	/** The form for another map ("Add a map"; open at once when nothing is linked yet) */
	newLinkHtml: function(data) {
		const w = wandererSync;
		const links = w.linksOf(data);
		const max = (data && data.maxLinks) || 5;
		if (links.length >= max) { return "<p class='ws-dim ws-add-note'>" + max + " maps are linked, the most a mask may have: disconnect one to link another.</p>"; }
		return "<div class='ws-link ws-new' data-link='new'>"
			+ (links.length ? "<p class='ws-actions'><button type='button' class='ws-add'>Add a map...</button></p>" : "")
			+ "<div class='ws-form-box" + (links.length ? " hidden" : "") + "'>" + (links.length ? "<h4>Another Wanderer map</h4>" : "") + w.formHtml(w.view(data, null), "new") + "</div>"
			+ "<p class='ws-result' aria-live='polite'></p></div>";
	},

	pageHtml: function(data, now, systemName) {
		const w = wandererSync;
		const links = w.linksOf(data);
		return "<h3>Wanderer map sync</h3>"
			+ "<p class='ws-dim'>Keeps this mask's chain and <a href='https://wanderer.ltd' target='_blank' rel='noopener noreferrer'>Wanderer</a> maps in step. "
			+ "<b>Wanderer -&gt; Tripwire:</b> holes, signatures, structures and system notes come from Wanderer and are marked W; everything Tripwire has on its own stays and nothing is sent to Wanderer. "
			+ "<b>Tripwire -&gt; Wanderer:</b> holes and signatures go to the Wanderer map seconds after they change here, with the systems they need; what Wanderer has on its own stays and nothing is imported. "
			+ "One way, edits on the receiving side stay until the source changes the same thing. "
			+ "<b>Both ways:</b> holes and signatures go both ways, and so do removals; system notes and structures only come from Wanderer. When both sides change the same thing, Tripwire's wins.</p>"
			+ "<p class='ws-dim'><b>Several maps:</b> link up to " + w.escape((data && data.maxLinks) || 5) + " (on wanderer.ltd or your own Wanderer). What one map brings in goes out to the maps Tripwire sends to, "
			+ "and a hole stays while any linked map still has it.</p>"
			+ (data && data.serverEnabled === false ? "<p class='ws-bad'>The Wanderer sync is turned off on this server.</p>" : "")
			+ (links.length ? "" : "<p class='ws-dim'>No map linked yet.</p>")
			+ links.map(function(l) { return w.linkHtml(data, l, now, systemName); }).join("")
			+ w.newLinkHtml(data);
	},

	disconnectHtml: function(link) {
		if (wandererSync.isPush(link)) {
			return "<div class='ws-confirm'><p>Stop sending this mask's chain to <b>" + wandererSync.escape(link.mapName || link.mapSlug) + "</b>? What was sent stays on the Wanderer map.</p>"
				+ "<p><button type='button' class='ws-disconnect-yes'>Disconnect</button> <button type='button' class='ws-disconnect-no'>Cancel</button></p></div>";
		}
		const name = "ws-keep-" + wandererSync.escape(link.linkID);
		return "<div class='ws-confirm'><p>Stop syncing <b>" + wandererSync.escape(link.mapName || link.mapSlug) + "</b>?"
			+ (wandererSync.isBoth(link) ? " What was sent stays on the Wanderer map." : "") + "</p>"
			+ "<p><label><input type='radio' name='" + name + "' value='keep' checked> Keep the imported data (it becomes ordinary Tripwire data)</label><br>"
			+ "<label><input type='radio' name='" + name + "' value='remove'> Remove what the sync created (things that were in Tripwire before stay; so does what another linked map still has)</label></p>"
			+ "<p><button type='button' class='ws-disconnect-yes'>Disconnect</button> <button type='button' class='ws-disconnect-no'>Cancel</button></p></div>";
	},

	// ---- browser ----

	$window: function() { return $("#dialog-admin .window [data-window='" + wandererSync.WINDOW + "']"); },

	/** A link's box ("new": the form for another map) */
	$box: function(key) { return wandererSync.$window().find(".ws-link[data-link='" + key + "']"); },

	/** The link of a box ({linkID, ...} from the last answer), or null for the new one */
	linkOfBox: function($box) {
		const key = $box.attr("data-link");
		return wandererSync.linksOf(wandererSync.data).filter(function(l) { return String(l.linkID) === key; })[0] || null;
	},

	sysName: function(id) {
		return typeof tripwire !== "undefined" && tripwire.systems && tripwire.systems[id] ? tripwire.systems[id].name : "";
	},

	result: function($box, text, bad) {
		$box.find(".ws-result").toggleClass("ws-bad", !!bad).text(text || "");
	},

	/** Whether a form here is in use: a Change... form or a Disconnect question open, or another map's form filled in */
	editing: function() {
		const $win = wandererSync.$window();
		if ($win.find(".ws-confirm:visible").length || $win.find(".ws-link:not(.ws-new) .ws-form-box:visible").length) { return true; }
		return $win.find(".ws-new .ws-form-box:visible").find(".ws-slug, .ws-token").filter(function() { return String($(this).val() || "").trim() !== ""; }).length > 0;
	},

	/** The ids of the linked maps, to tell whether a fresh answer needs the page drawn again */
	idsOf: function(data) {
		return wandererSync.linksOf(data).map(function(l) { return l.linkID; }).join(",");
	},

	renderStatus: function() {
		const w = wandererSync;
		w.linksOf(w.data).forEach(function(l) {
			const $box = w.$box(l.linkID);
			$box.find(".ws-status").html(w.statusHtml(w.data, l, Date.now(), w.sysName));
			$box.find("h4").first().text(w.linkTitle(l, w.data));
		});
	},

	render: function() {
		const w = wandererSync;
		w.$window().html(w.pageHtml(w.data, Date.now(), w.sysName));
		w.drawnIds = w.idsOf(w.data);
	},

	load: function(full) {
		const w = wandererSync;
		return $.ajax({ url: w.URL, type: "GET", data: { mode: "get" }, dataType: "JSON", cache: false }).done(function(data) {
			w.data = data;
			// (another admin added or disconnected a map since the page was drawn: the whole page, once nobody is filling
			// in a form here)
			if (full || (w.drawnIds !== w.idsOf(data) && !w.editing())) { w.render(); } else { w.renderStatus(); }
		}).fail(function(xhr) {
			w.stopPoll();
			w.$window().html("<h3>Wanderer map sync</h3><p class='ws-bad'>" + w.escape((xhr && xhr.responseJSON && xhr.responseJSON.error) || "Couldn't load (HTTP " + (xhr ? xhr.status : "?") + ")") + "</p>");
		});
	},

	post: function(body) {
		const w = wandererSync;
		return $.ajax({ url: w.URL, type: "POST", data: JSON.stringify(body), contentType: "application/json", dataType: "JSON",
			headers: { "X-CSRF-Token": w.data ? w.data.csrf : "", "X-Requested-With": "XMLHttpRequest" } });
	},

	form: function($box) {
		const link = wandererSync.linkOfBox($box);
		const f = { baseUrl: $box.find(".ws-url").val(), mapSlug: $box.find(".ws-slug").val(), token: $box.find(".ws-token").val(), direction: wandererSync.direction($box.find(".ws-direction").val()),
			intervalMin: parseInt($box.find(".ws-interval").val(), 10), live: $box.find(".ws-live").is(":checked"), enabled: $box.find(".ws-enabled").is(":checked") };
		// (the system the form was shown with: the server refuses the save when another admin changed it since, #221)
		if (link) { f.linkID = link.linkID; f.scopeWas = parseInt($box.find(".ws-form").attr("data-scope-was"), 10) || 0; }
		// the chain around one system or the whole chain (#221, #224)
		const scope = wandererSync.pickScope($box.find(".ws-scope").val(), $box.find(".ws-scope-system").val(),
			(typeof appData !== "undefined" && appData.systems) || {}, typeof routeDestinations !== "undefined" ? routeDestinations.findByName : null);
		f.scopeSystemID = scope.id;
		if (scope.error) { f.scopeError = scope.error; }
		// Discord alerts: only when the form offers them (the mask has Discord); else the link keeps what it has
		if ($box.find(".ws-alert").length) {
			f.alertDiscord = $box.find(".ws-alert").is(":checked");
			// (the webhook only when picked: a link whose webhook is broken, and so not in the list, keeps it on another save)
			const $hook = $box.find(".ws-alert-hook");
			if ($hook.length && (!link || $hook.val() !== $hook.attr("data-shown"))) { f.alertWebhookID = parseInt($hook.val(), 10) || 0; }
		}
		return f;
	},

	/** What Test connection shows for wanderer.php's {test} answer: {ok, text}. Wanderer refusing comes back as
	test.ok false with the reason (HTTP 200), not as a failed request. */
	testMessage: function(t) {
		if (!t || t.ok !== true) { return { ok: false, text: (t && t.error) || "No answer from Wanderer" }; }
		const one = t.scope ? " " + wandererSync.scopeName(t.scope.systemID) + (t.scope.onMap ? " is on the map; its chain there: " + wandererSync.many(t.scope.systems, "system") + ", " + wandererSync.many(t.scope.connections, "connection") + ", " + wandererSync.many(t.scope.signatures, "signature") + "." : " isn't on the map (a push adds it and its chain, an import waits for it).") : "";
		return { ok: true, text: "Connected to " + t.mapName + ": " + t.systems + " systems, " + t.connections + " wormhole connections, " + t.structures + " structures"
			+ (t.structuresReadable ? "" : " (structures not readable)") + "." + one + " Nothing was changed." };
	},

	run: function($box, body, working, done) {
		const w = wandererSync;
		if (w.busy) { return; }
		w.busy = true;
		w.result($box, working);
		w.$window().find("button").prop("disabled", true);
		w.post(body).done(done).fail(function(xhr) {
			w.result($box, (xhr && xhr.responseJSON && xhr.responseJSON.error) || "Request failed (HTTP " + (xhr ? xhr.status : "?") + ")", true);
		}).always(function() {
			w.busy = false;
			w.$window().find("button").prop("disabled", false);
		});
	},

	bind: function() {
		const w = wandererSync;
		const sel = "#dialog-admin .window [data-window='" + w.WINDOW + "']";
		const $doc = $(document);
		const boxOf = function(el) { return $(el).closest(".ws-link"); };
		$doc.on("click", sel + " .ws-test", function() {
			const $box = boxOf(this);
			const link = w.linkOfBox($box);
			const f = w.form($box);
			const msg = w.validate(f, !!(link && link.hasToken));
			if (msg) { w.result($box, msg, true); return; }
			w.run($box, Object.assign({ mode: "test" }, f), "Asking Wanderer...", function(r) {
				const m = w.testMessage(r && r.test);
				w.result($box, m.text, !m.ok);
			});
		});
		$doc.on("click", sel + " .ws-save", function() {
			const $box = boxOf(this);
			const link = w.linkOfBox($box);
			const f = w.form($box);
			const msg = w.validate(f, !!(link && link.hasToken));
			if (msg) { w.result($box, msg, true); return; }
			const first = !link;
			const another = first && w.linksOf(w.data).length > 0;
			w.run($box, Object.assign({ mode: "save" }, f), "Saving...", function(data) {
				w.data = data;
				w.render();
				w.result(w.$box(data.linkID), (first ? w.savedText(f.direction) : "Saved.") + w.unlockText(data));
				if (first && typeof forkUsage !== "undefined") {
					if (f.direction === "push") { forkUsage.track("wandererSync", "connected_push"); }
					else if (f.direction === "both") { forkUsage.track("wandererSync", "connected_both"); }
					else { forkUsage.track("wandererSync", "connected"); }
					if (another) { forkUsage.track("wandererSync", "added_map"); }
				}
				if (typeof forkUsage !== "undefined" && f.scopeSystemID && f.scopeSystemID !== w.scopeOf(link)) { forkUsage.track("wandererSync", "one_system"); }
				const alertAction = w.alertAction(link, f);
				if (alertAction && typeof forkUsage !== "undefined") {
					if (alertAction === "alerts_on") { forkUsage.track("wandererSync", "alerts_on"); } else { forkUsage.track("wandererSync", "alerts_off"); }
				}
			});
		});
		$doc.on("change", sel + " .ws-direction", function() {
			const $box = boxOf(this);
			const direction = w.direction($(this).val());
			$box.find(".ws-form").toggleClass("ws-push", direction === "push").toggleClass("ws-both", direction === "both");
			$box.find(".ws-save").text(w.saveLabel(w.linkOfBox($box), direction));
		});
		$doc.on("change", sel + " .ws-scope", function() {
			const $form = boxOf(this).find(".ws-form");
			$form.toggleClass("ws-one", $(this).val() === "one");
			if ($(this).val() === "one") { $form.find(".ws-scope-system").trigger("focus"); }
		});
		// Tripwire's system autocomplete, on first use (as Mask Admin > Discord's home system)
		$doc.on("focus", sel + " .ws-scope-system", function() {
			const $input = $(this);
			if (!$.fn.inlinecomplete || typeof appData === "undefined" || !appData.systems || $input.data("wsComplete")) { return; }
			$input.data("wsComplete", true).inlinecomplete({ source: appData.systems, renderer: "system", maxSize: 10, delay: 0 });
		});
		$doc.on("click", sel + " .ws-edit", function() {
			const $box = boxOf(this);
			$box.find(".ws-form-box").toggleClass("hidden");
		});
		$doc.on("click", sel + " .ws-add", function() {
			const $box = boxOf(this);
			$box.find(".ws-form-box").removeClass("hidden");
			$(this).closest(".ws-actions").addClass("hidden");
		});
		$doc.on("click", sel + " .ws-cancel", function() {
			const $box = boxOf(this);
			const link = w.linkOfBox($box);
			if (link) { $box.find(".ws-form-box").replaceWith("<div class='ws-form-box hidden'>" + w.formHtml(w.view(w.data, link)) + "</div>"); }
			w.result($box, "");
		});
		$doc.on("click", sel + " .ws-now", function() {
			const $box = boxOf(this);
			const link = w.linkOfBox($box);
			if (!link) { return; }
			w.run($box, { mode: "sync-now", linkID: link.linkID }, "Asking for a sync...", function(data) {
				w.data = data;
				w.renderStatus();
				w.result($box, "A sync starts within seconds.");
				if (typeof forkUsage !== "undefined") { forkUsage.track("wandererSync", "synced_now"); }
			});
		});
		$doc.on("click", sel + " .ws-remove-held", function() {
			const $box = boxOf(this);
			const link = w.linkOfBox($box);
			const count = parseInt($(this).attr("data-count"), 10);
			if (!link || !(count > 0) || !window.confirm(w.heldQuestion(count))) { return; }
			w.run($box, { mode: "remove-held", linkID: link.linkID, count: count }, "Asking for the removal...", function(data) {
				w.data = data;
				w.renderStatus();
				w.result($box, "They are removed within seconds.");
			});
		});
		$doc.on("click", sel + " .ws-disconnect", function() {
			const $box = boxOf(this);
			const link = w.linkOfBox($box);
			if (!link) { return; }
			$box.find(".ws-actions").after(w.disconnectHtml(link));
			$(this).prop("disabled", true);
		});
		$doc.on("click", sel + " .ws-disconnect-no", function() {
			const $box = boxOf(this);
			$box.find(".ws-confirm").remove();
			$box.find(".ws-disconnect").prop("disabled", false);
		});
		$doc.on("click", sel + " .ws-disconnect-yes", function() {
			const $box = boxOf(this);
			const link = w.linkOfBox($box);
			if (!link) { return; }
			const remove = $box.find("input[name='ws-keep-" + link.linkID + "']:checked").val() === "remove";
			const wasPush = w.isPush(link);
			const wasBoth = w.isBoth(link);
			const name = link.mapName || link.mapSlug;
			w.run($box, { mode: "disconnect", linkID: link.linkID, remove: remove }, remove ? "Removing what the sync created..." : "Disconnecting...", function(data) {
				w.data = data;
				w.render();
				w.$window().find(".ws-disconnected").remove();
				w.$window().find("h3").first().after("<p class='ws-result ws-disconnected' aria-live='polite'></p>");
				w.$window().find(".ws-disconnected").text(name + ": " + (remove ? "disconnected; removed " + data.removed + " synced item(s)."
					: (wasPush ? "disconnected. What was sent stays on the Wanderer map." : "disconnected. The imported data stays as ordinary Tripwire data"
						+ (wasBoth ? "; what was sent stays on the Wanderer map." : "."))) + w.unlockText(data));
				if (typeof forkUsage !== "undefined") { forkUsage.track("wandererSync", "disconnected"); }
			});
		});
	},

	startPoll: function() {
		const w = wandererSync;
		w.stopPoll();
		w.pollTimer = setInterval(function() {
			if (!w.$window().is(":visible") || !$("#dialog-admin").is(":visible")) { w.stopPoll(); return; }
			if (!w.busy) { w.load(false); }
		}, w.POLL_MS);
	},

	stopPoll: function() {
		clearInterval(wandererSync.pollTimer);
		wandererSync.pollTimer = null;
	},

	open: function() {
		const w = wandererSync;
		w.$window().html("<h3>Wanderer map sync</h3><p class='ws-dim'>Loading...</p>");
		w.load(true);
		w.startPoll();
	},

	init: function() {
		const w = wandererSync;
		const $dialog = $("#dialog-admin");
		if (!$dialog.length || !$("a#admin").length || $("a#admin").css("display") === "none") { return; }
		if (!$dialog.find(".menu li[data-window='" + w.WINDOW + "']").length) {
			$dialog.find(".menu ul").append("<li data-window='" + w.WINDOW + "'><a href='#'>Wanderer</a></li>");
			$dialog.find(".window").append("<div data-window='" + w.WINDOW + "' class='hidden'></div>");
		}
		w.bind();
		$(document).on("click", "#dialog-admin .menu li", function() {
			if ($(this).attr("data-window") !== w.WINDOW) { w.stopPoll(); return; }
			const $d = $("#dialog-admin");
			if (!$d.hasClass("ui-dialog-content")) { return; }
			$d.closest(".ui-dialog").addClass("ma-admin-active");
			setTimeout(function() { $d.dialog("option", "height", Math.min(720, Math.max(380, $(window).height() - 40))); }, 0);
			w.open();
		});
		$(document).on("dialogclose", "#dialog-admin", function() { w.stopPoll(); });
		if (typeof forkHints !== "undefined" && typeof forkHints.register === "function") {
			forkHints.register({
				id: "wandererSync.maskAdmin", feature: "wandererSync", section: "maskAdmin", audience: "maskAdmin",
				trigger: "maskAdmin.open", kind: "callout", placement: "left", dialog: "#dialog-admin",
				anchor: function() { return $("#dialog-admin .menu li[data-window='" + w.WINDOW + "']:visible")[0] || null; },
				title: "Wanderer map sync",
				body: "Your corp maps in Wanderer? Link the map on the Wanderer page and Tripwire keeps this mask's chain in step with it, "
					+ "marking what came from Wanderer with a W.\n\nTurn tips off in Settings > General.",
				action: { label: "Show me", run: function() { $("#dialog-admin .menu li[data-window='" + w.WINDOW + "']").trigger("click"); } },
				priority: 22, maxShows: 2, cooldownHours: 72, ttlSeconds: 120
			});
		}
	}
};

if (typeof window !== "undefined" && typeof jQuery !== "undefined" && jQuery.fn && jQuery.fn.dialog) {
	$(function() { wandererSync.init(); });
}
