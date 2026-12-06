const wandererSync = {
	// Mask Admin > Wanderer (fork feature): link the mask to a Wanderer map (wanderer.ltd or self-hosted); the server's
	// wanderer_sync.worker.php then keeps the two in step, one way, whether or not anyone has Tripwire open: Wanderer ->
	// Tripwire (direction "pull", import), Tripwire -> Wanderer ("push", export) or both ways ("both": push, then import). Mask admins only (public/wanderer.php). The Map API token is write-only: once saved it
	// shows as "saved, ends ...abcd". The page polls the status every 5 s while it is open.
	// Pure helpers first (tested: app/js-test/fork/wanderer-sync.test.js), browser code at the bottom. Keep
	// `const wandererSync` on the first line (test helper).

	URL: "wanderer.php",
	WINDOW: "wanderer",
	POLL_MS: 5000,
	data: null,		// last GET answer: {link, csrf, intervals, defaults, serverEnabled, now}
	busy: false,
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
			["created", "adopted", "updated", "removed"].forEach(function(a) { if (b[a]) { bits.push(b[a] + " " + (linked && a === "adopted" ? "linked" : a)); } });
			return names[k] + ": " + bits.join(", ");
		}).join("; ");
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
		if (link.unconnected) { rows.push(["Not connected", w.escape(link.unconnected + " system" + (link.unconnected === 1 ? "" : "s") + " on the Wanderer map have no wormhole to the chain: Tripwire can't draw them")]); }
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
		return rows;
	},

	/** Checks before sending (the server checks again); returns a message or "" */
	validate: function(f, hasToken) {
		const url = String(f.baseUrl || "").trim();
		if (!/^https?:\/\/[^\s/?#]+/i.test(url)) { return "Enter the Wanderer address, e.g. https://wanderer.ltd"; }
		if (!String(f.mapSlug || "").trim()) { return "Enter the map's slug (the last part of its address in Wanderer)"; }
		if (!String(f.token || "").trim() && !hasToken) { return "Paste the map's API token (Wanderer: map settings > Public API)"; }
		return "";
	},

	formHtml: function(data) {
		const w = wandererSync;
		const link = data && data.link;
		const d = (data && data.defaults) || { baseUrl: "https://wanderer.ltd", intervalMin: 2 };
		const interval = link ? link.intervalMin : d.intervalMin;
		const intervals = (data && data.intervals) || [1, 2, 5, 10, 15];
		const tokenHint = link && link.hasToken ? "saved, ends ..." + link.tokenHint : "";
		const push = w.isPush(link);
		const both = w.isBoth(link);
		return "<table class='ws-form" + (push ? " ws-push" : "") + (both ? " ws-both" : "") + "'>"
			+ "<tr><th><label for='ws-url'>Wanderer address</label></th><td><input type='text' id='ws-url' class='ws-url' maxlength='255' value='" + w.escape(link ? link.baseUrl : d.baseUrl) + "'>"
			+ " <span class='ws-dim'>wanderer.ltd or your own Wanderer</span></td></tr>"
			+ "<tr><th><label for='ws-slug'>Map</label></th><td><input type='text' id='ws-slug' class='ws-slug' maxlength='200' value='" + w.escape(link ? link.mapSlug : "") + "' placeholder='my-map'>"
			+ " <span class='ws-dim'>the map's slug or id (pasting its address works too)</span></td></tr>"
			+ "<tr><th><label for='ws-token'>Map API token</label></th><td><input type='password' id='ws-token' class='ws-token' maxlength='200' autocomplete='off' placeholder='" + w.escape(tokenHint || "paste the token") + "'>"
			+ " <span class='ws-dim'>Wanderer: map settings &gt; Public API. " + (tokenHint ? "Leave empty to keep the saved one." : "Stored encrypted, never shown again.") + "</span></td></tr>"
			+ "<tr><th><label for='ws-direction'>Direction</label></th><td><select id='ws-direction' class='ws-direction'>"
			+ "<option value='pull'" + (push || both ? "" : " selected") + ">Wanderer -&gt; Tripwire (import the Wanderer map)</option>"
			+ "<option value='push'" + (push ? " selected" : "") + ">Tripwire -&gt; Wanderer (send this mask's chain to Wanderer)</option>"
			+ "<option value='both'" + (both ? " selected" : "") + ">Both ways (Tripwire wins when both change the same thing)</option>"
			+ "</select> <span class='ws-dim'>switching import between one way and the other it starts the link afreshlt;-between one way and the other it starts the link afreshgt; push starts the link afresh</span></td></tr>"
			+ "<tr><th><label for='ws-interval'>Sync every</label></th><td><select id='ws-interval' class='ws-interval'>"
			+ intervals.map(function(m) { return "<option value='" + m + "'" + (m === interval ? " selected" : "") + ">" + m + " min</option>"; }).join("")
			+ "</select> <span class='ws-dim ws-pull-only'>when live updates aren't available<span class='ws-both-only'>; Tripwire's changes go out within seconds</span></span><span class='ws-dim ws-push-only'>a full check; changes go out within seconds</span></td></tr>"
			+ "<tr class='ws-pull-only'><th></th><td><label><input type='checkbox' class='ws-live'" + (!link || link.live ? " checked" : "") + "> Use live updates when available</label>"
			+ " <span class='ws-dim'>(Wanderer's event stream: changes arrive in seconds)</span></td></tr>"
			+ "<tr><th></th><td><label><input type='checkbox' class='ws-enabled'" + (!link || link.enabled ? " checked" : "") + "> Keep "
			+ "<span class='ws-pull-only ws-not-both'>this mask's map in step with Wanderer</span><span class='ws-both-only'>this mask's map and Wanderer in step</span><span class='ws-push-only'>the Wanderer map in step with this mask</span></label></td></tr>"
			+ "</table>"
			+ "<p class='ws-buttons'><button type='button' class='ws-test'>Test connection</button> <button type='button' class='ws-save'>" + w.saveLabel(link, w.direction(link && link.direction)) + "</button>"
			+ (link ? " <button type='button' class='ws-now'>Sync now</button> <button type='button' class='ws-disconnect'>Disconnect...</button>" : "") + "</p>"
			+ "<p class='ws-result' aria-live='polite'></p>";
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

	pageHtml: function(data, now, systemName) {
		const w = wandererSync;
		const rows = w.statusRows(data, now, systemName);
		return "<h3>Wanderer map sync</h3>"
			+ "<p class='ws-dim'>Keeps this mask's chain and a <a href='https://wanderer.ltd' target='_blank' rel='noopener noreferrer'>Wanderer</a> map in step. "
			+ "<b>Wanderer -&gt; Tripwire:</b> holes, signatures, structures and system notes come from Wanderer and are marked W; everything Tripwire has on its own stays and nothing is sent to Wanderer. "
			+ "<b>Tripwire -&gt; Wanderer:</b> holes and signatures go to the Wanderer map seconds after they change here, with the systems they need; what Wanderer has on its own stays and nothing is imported. "
			+ "One way, edits on the receiving side stay until the source changes the same thing. "
			+ "<b>Both ways:</b> holes and signatures go both ways, and so do removals; system notes and structures only come from Wanderer. When both sides change the same thing, Tripwire's wins.</p>"
			+ (data && data.serverEnabled === false ? "<p class='ws-bad'>The Wanderer sync is turned off on this server.</p>" : "")
			+ "<div class='ws-status'>" + (rows.length ? "<table class='ws-status-table'>" + rows.map(function(r) { return "<tr><th>" + w.escape(r[0]) + "</th><td>" + r[1] + "</td></tr>"; }).join("") + "</table>" : "<p class='ws-dim'>No map linked yet.</p>") + "</div>"
			+ "<div class='ws-form-box'>" + w.formHtml(data) + "</div>";
	},

	disconnectHtml: function(link) {
		if (wandererSync.isPush(link)) {
			return "<div class='ws-confirm'><p>Stop sending this mask's chain to <b>" + wandererSync.escape(link.mapName || link.mapSlug) + "</b>? What was sent stays on the Wanderer map.</p>"
				+ "<p><button type='button' class='ws-disconnect-yes'>Disconnect</button> <button type='button' class='ws-disconnect-no'>Cancel</button></p></div>";
		}
		return "<div class='ws-confirm'><p>Stop syncing <b>" + wandererSync.escape(link.mapName || link.mapSlug) + "</b>?"
			+ (wandererSync.isBoth(link) ? " What was sent stays on the Wanderer map." : "") + "</p>"
			+ "<p><label><input type='radio' name='ws-keep' value='keep' checked> Keep the imported data (it becomes ordinary Tripwire data)</label><br>"
			+ "<label><input type='radio' name='ws-keep' value='remove'> Remove what the sync created (things that were in Tripwire before stay)</label></p>"
			+ "<p><button type='button' class='ws-disconnect-yes'>Disconnect</button> <button type='button' class='ws-disconnect-no'>Cancel</button></p></div>";
	},

	// ---- browser ----

	$window: function() { return $("#dialog-admin .window [data-window='" + wandererSync.WINDOW + "']"); },

	sysName: function(id) {
		return typeof tripwire !== "undefined" && tripwire.systems && tripwire.systems[id] ? tripwire.systems[id].name : "";
	},

	result: function(text, bad) {
		wandererSync.$window().find(".ws-result").toggleClass("ws-bad", !!bad).text(text || "");
	},

	renderStatus: function() {
		const w = wandererSync;
		const rows = w.statusRows(w.data, Date.now(), w.sysName);
		w.$window().find(".ws-status").html(rows.length ? "<table class='ws-status-table'>" + rows.map(function(r) { return "<tr><th>" + w.escape(r[0]) + "</th><td>" + r[1] + "</td></tr>"; }).join("") + "</table>" : "<p class='ws-dim'>No map linked yet.</p>");
	},

	render: function() {
		const w = wandererSync;
		w.$window().html(w.pageHtml(w.data, Date.now(), w.sysName));
	},

	load: function(full) {
		const w = wandererSync;
		return $.ajax({ url: w.URL, type: "GET", data: { mode: "get" }, dataType: "JSON", cache: false }).done(function(data) {
			const linkedBefore = !!(w.data && w.data.link);
			w.data = data;
			if (full || linkedBefore !== !!data.link) { w.render(); } else { w.renderStatus(); }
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

	form: function() {
		const $w = wandererSync.$window();
		return { baseUrl: $w.find(".ws-url").val(), mapSlug: $w.find(".ws-slug").val(), token: $w.find(".ws-token").val(), direction: wandererSync.direction($w.find(".ws-direction").val()),
			intervalMin: parseInt($w.find(".ws-interval").val(), 10), live: $w.find(".ws-live").is(":checked"), enabled: $w.find(".ws-enabled").is(":checked") };
	},

	/** What Test connection shows for wanderer.php's {test} answer: {ok, text}. Wanderer refusing comes back as
	test.ok false with the reason (HTTP 200), not as a failed request. */
	testMessage: function(t) {
		if (!t || t.ok !== true) { return { ok: false, text: (t && t.error) || "No answer from Wanderer" }; }
		return { ok: true, text: "Connected to " + t.mapName + ": " + t.systems + " systems, " + t.connections + " wormhole connections, " + t.structures + " structures"
			+ (t.structuresReadable ? "" : " (structures not readable)") + ". Nothing was changed." };
	},

	run: function(body, working, done) {
		const w = wandererSync;
		if (w.busy) { return; }
		w.busy = true;
		w.result(working);
		w.$window().find("button").prop("disabled", true);
		w.post(body).done(done).fail(function(xhr) {
			w.result((xhr && xhr.responseJSON && xhr.responseJSON.error) || "Request failed (HTTP " + (xhr ? xhr.status : "?") + ")", true);
		}).always(function() {
			w.busy = false;
			w.$window().find("button").prop("disabled", false);
		});
	},

	bind: function() {
		const w = wandererSync;
		const sel = "#dialog-admin .window [data-window='" + w.WINDOW + "']";
		const $doc = $(document);
		$doc.on("click", sel + " .ws-test", function() {
			const f = w.form();
			const msg = w.validate(f, !!(w.data && w.data.link && w.data.link.hasToken));
			if (msg) { w.result(msg, true); return; }
			w.run(Object.assign({ mode: "test" }, f), "Asking Wanderer...", function(r) {
				const m = w.testMessage(r && r.test);
				w.result(m.text, !m.ok);
			});
		});
		$doc.on("click", sel + " .ws-save", function() {
			const f = w.form();
			const msg = w.validate(f, !!(w.data && w.data.link && w.data.link.hasToken));
			if (msg) { w.result(msg, true); return; }
			const first = !(w.data && w.data.link);
			w.run(Object.assign({ mode: "save" }, f), "Saving...", function(data) {
				w.data = data;
				w.render();
				w.result(first ? w.savedText(f.direction) : "Saved.");
				if (first && typeof forkUsage !== "undefined") {
					if (f.direction === "push") { forkUsage.track("wandererSync", "connected_push"); }
					else if (f.direction === "both") { forkUsage.track("wandererSync", "connected_both"); }
					else { forkUsage.track("wandererSync", "connected"); }
				}
			});
		});
		$doc.on("change", sel + " .ws-direction", function() {
			const direction = w.direction($(this).val());
			w.$window().find(".ws-form").toggleClass("ws-push", direction === "push").toggleClass("ws-both", direction === "both");
			w.$window().find(".ws-save").text(w.saveLabel(w.data && w.data.link, direction));
		});
		$doc.on("click", sel + " .ws-now", function() {
			w.run({ mode: "sync-now" }, "Asking for a sync...", function(data) {
				w.data = data;
				w.renderStatus();
				w.result("A sync starts within seconds.");
				if (typeof forkUsage !== "undefined") { forkUsage.track("wandererSync", "synced_now"); }
			});
		});
		$doc.on("click", sel + " .ws-remove-held", function() {
			const count = parseInt($(this).attr("data-count"), 10);
			if (!(count > 0) || !window.confirm(w.heldQuestion(count))) { return; }
			w.run({ mode: "remove-held", count: count }, "Asking for the removal...", function(data) {
				w.data = data;
				w.renderStatus();
				w.result("They are removed within seconds.");
			});
		});
		$doc.on("click", sel + " .ws-disconnect", function() {
			if (!w.data || !w.data.link) { return; }
			w.$window().find(".ws-buttons").after(w.disconnectHtml(w.data.link));
			$(this).prop("disabled", true);
		});
		$doc.on("click", sel + " .ws-disconnect-no", function() { w.$window().find(".ws-confirm").remove(); w.$window().find(".ws-disconnect").prop("disabled", false); });
		$doc.on("click", sel + " .ws-disconnect-yes", function() {
			const remove = w.$window().find("input[name='ws-keep']:checked").val() === "remove";
			const wasPush = w.isPush(w.data && w.data.link);
			const wasBoth = w.isBoth(w.data && w.data.link);
			w.run({ mode: "disconnect", remove: remove }, remove ? "Removing what the sync created..." : "Disconnecting...", function(data) {
				w.data = data;
				w.render();
				w.result(remove ? "Disconnected; removed " + data.removed + " synced item(s)."
					: (wasPush ? "Disconnected. What was sent stays on the Wanderer map." : "Disconnected. The imported data stays as ordinary Tripwire data"
						+ (wasBoth ? "; what was sent stays on the Wanderer map." : ".")));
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
