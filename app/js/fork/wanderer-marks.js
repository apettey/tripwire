const wandererMarks = {
	// "From Wanderer" marks (fork feature, part of the Wanderer map sync: wanderer/, Mask Admin > Wanderer). Signatures and
	// holes the sync keeps in step with the mask's Wanderer map are ordinary Tripwire signatures; this marks them, as the
	// EVE-Scout nodes are marked, so everyone sees what comes from an outside map:
	//   - chain map: a small "W" on the far node of a hole from Wanderer (its hole line, next to the type), the node
	//     edged in Wanderer's teal; tooltip "From Wanderer: <map>, synced <time>";
	//   - signature list: a "W" chip at the end of the Leads To / name cell, same tooltip; the Edit Signature dialog says it too.
	// refresh.php sends {map, synced, s: {signatureRowID: 1 created | 2 adopted | 3 created by the quiet first import},
	// l: {signatureRowID: index in maps}, maps: [{map, synced}]} with the signatures (wanderer/refresh.inc.php); a hole is
	// from Wanderer when either of its signatures is. With several linked maps each mark says its map: the badge reads
	// W1, W2... (the importing maps in Mask Admin > Wanderer's order; their headings there say W1, W2...) and the tooltip names it. Chain alerts skip holes of the quiet
	// first import (no pop-up flood when a map is linked).
	// Setting: options.wanderer.marks.enabled (missing = on), Settings > Map Markers > Wanderer source marks.
	// Pure logic first (tested: app/js-test/fork/wanderer-marks.test.js), browser code at the bottom. Keep
	// `const wandererMarks` on the first line (test helper).

	CREATED: 1,
	ADOPTED: 2,
	QUIET: 3,
	NODE_CLASS: "wanderer-node",
	LINE_CLASS: "wanderer-hole",

	/** The marks from the last refresh that carried signatures: {map, synced, s} or null (no Wanderer link) */
	state: null,

	escape: function(s) {
		return String(s === undefined || s === null ? "" : s).replace(/[&<>"']/g, function(c) {
			return { "&": "&amp;", "<": "&lt;", ">": "&gt;", "\"": "&quot;", "'": "&#39;" }[c];
		});
	},

	/** Whether the marks are on in these user options (options.wanderer.marks.enabled; on unless explicitly false) */
	enabled: function(opts) {
		return !(opts && opts.wanderer && opts.wanderer.marks && opts.wanderer.marks.enabled === false);
	},

	/** Take a refresh answer. Only answers with signatures say anything (the marks come with them). Returns whether they changed. */
	receive: function(data) {
		if (!data || typeof data !== "object" || data.signatures === undefined) { return false; }
		const w = data.wanderer && typeof data.wanderer === "object" ? data.wanderer : null;
		const next = w ? { map: String(w.map || ""), synced: w.synced || null, s: w.s && typeof w.s === "object" ? w.s : {},
			l: w.l && typeof w.l === "object" ? w.l : {}, maps: Array.isArray(w.maps) ? w.maps : [] } : null;
		const changed = JSON.stringify(next) !== JSON.stringify(wandererMarks.state);
		wandererMarks.state = next;
		return changed;
	},

	/** A signature row's mark (1 / 2 / 3) or 0 */
	ofSig: function(sigID, state) {
		const st = state === undefined ? wandererMarks.state : state;
		if (!st || !st.s || sigID === undefined || sigID === null) { return 0; }
		return Number(st.s[String(sigID)]) || 0;
	},

	/** A wormhole's mark ({initialID, secondaryID}): its signatures' (adopted wins, so the tooltip says so) */
	ofHole: function(w, state) {
		if (!w) { return 0; }
		const a = wandererMarks.ofSig(w.initialID, state), b = wandererMarks.ofSig(w.secondaryID, state);
		if (a === wandererMarks.ADOPTED || b === wandererMarks.ADOPTED) { return wandererMarks.ADOPTED; }
		return a || b;
	},

	/** Which linked map a mark is from: {map, synced, n (1-based place), of (how many maps)} for the first of the
	signature row ids that has one; the only (or first) map when none says */
	mapOf: function(ids, state) {
		const st = state === undefined ? wandererMarks.state : state;
		if (!st) { return null; }
		const maps = Array.isArray(st.maps) && st.maps.length ? st.maps : [{ map: st.map, synced: st.synced }];
		let i = 0;
		(Array.isArray(ids) ? ids : [ids]).some(function(id) {
			const v = id === undefined || id === null || !st.l ? undefined : st.l[String(id)];
			if (v === undefined || !maps[Number(v)]) { return false; }
			i = Number(v);
			return true;
		});
		return { map: maps[i].map, synced: maps[i].synced, n: i + 1, of: maps.length };
	},

	/** A wormhole's signature row ids ({initialID, secondaryID}) */
	holeIds: function(w) {
		return w ? [w.initialID, w.secondaryID] : [];
	},

	/** Whether a chain alert hole ({sigA, sigB}) came with the quiet first import */
	quietHole: function(hole, state) {
		if (!hole) { return false; }
		return [hole.sigA, hole.sigB].some(function(s) { return s && wandererMarks.ofSig(s.id, state) === wandererMarks.QUIET; });
	},

	/** "22:31" today, "3 Dec 22:31" otherwise, in EVE time (UTC); "" for no time */
	time: function(iso, now) {
		const t = iso ? Date.parse(iso) : NaN;
		if (!isFinite(t)) { return ""; }
		const d = new Date(t), n = new Date(now === undefined ? Date.now() : now);
		const hm = ("0" + d.getUTCHours()).slice(-2) + ":" + ("0" + d.getUTCMinutes()).slice(-2);
		if (d.getUTCFullYear() === n.getUTCFullYear() && d.getUTCMonth() === n.getUTCMonth() && d.getUTCDate() === n.getUTCDate()) { return hm; }
		const months = ["Jan", "Feb", "Mar", "Apr", "May", "Jun", "Jul", "Aug", "Sep", "Oct", "Nov", "Dec"];
		return d.getUTCDate() + " " + months[d.getUTCMonth()] + " " + hm;
	},

	/** The tooltip (plain text): "From Wanderer: Otherworld Chain, synced 22:31 EVE" (+ adopted note); ids: the
	signature row ids the mark is for (which map it is from) */
	title: function(mark, state, now, ids) {
		const st = state === undefined ? wandererMarks.state : state;
		const from = wandererMarks.mapOf(ids, st);
		const map = from && from.map ? from.map + (from.of > 1 ? " (map " + from.n + " of " + from.of + ")" : "") : "the linked map";
		const when = from ? wandererMarks.time(from.synced, now) : "";
		return "From Wanderer: " + map + (when ? ", synced " + when + " EVE" : "")
			+ (mark === wandererMarks.ADOPTED ? ". It was in Tripwire already; the sync keeps it in step." : ". Kept in step by the Wanderer sync (Mask Admin > Wanderer).");
	},

	/** The badge's text: "W", or "W2" with several importing maps (its number) */
	label: function(state, ids) {
		const from = wandererMarks.mapOf(ids, state === undefined ? wandererMarks.state : state);
		return from && from.of > 1 ? "W" + from.n : "W";
	},

	/** The "W" badge markup (ids: the signature row ids it is for) */
	badge: function(mark, state, now, cls, ids) {
		return "<span class='wanderer-badge" + (cls ? " " + cls : "") + "' title='" + wandererMarks.escape(wandererMarks.title(mark, state, now, ids)) + "'>"
			+ wandererMarks.escape(wandererMarks.label(state, ids)) + "</span>";
	},

	/**
	 * Mark chain.nodes() output in place: a hole from Wanderer gets LINE_CLASS in its line's modifiers, its far node
	 * NODE_CLASS and the badge on its hole line. holeMark(wormholeID) -> 0 | 1 | 2 | 3; badgeHtml(mark, wormholeID).
	 * Returns how many holes were marked.
	 */
	flag: function(result, holeMark, badgeHtml) {
		if (!result || !result.map || !Array.isArray(result.map.rows) || !Array.isArray(result.lines)) { return 0; }
		const far = {};
		const hole = {};
		let n = 0;
		result.lines.forEach(function(line) {
			if (!line || line[3] === undefined || line[3] === null || line[3] === "?") { return; }
			const mark = holeMark(line[3]);
			if (!mark) { return; }
			far[line[0]] = mark;
			hole[line[0]] = line[3];
			n++;
			if (Array.isArray(line[2]) && line[2].indexOf(wandererMarks.LINE_CLASS) < 0) { line[2].push(wandererMarks.LINE_CLASS); }
		});
		if (!n) { return 0; }
		result.map.rows.forEach(function(row) {
			const node = row && row.c && row.c[0];
			if (!node || far[node.v] === undefined || typeof node.f !== "string") { return; }
			if (node.f.indexOf(wandererMarks.NODE_CLASS) < 0) { node.f = node.f.replace("class='node ", "class='node " + wandererMarks.NODE_CLASS + " "); }
			const start = node.f.indexOf("<h4 class='nodeType'>");
			const end = start >= 0 ? node.f.indexOf("</h4>", start) : -1;
			if (end >= 0 && node.f.indexOf("wanderer-badge", start) < 0) { node.f = node.f.substring(0, end) + " " + badgeHtml(far[node.v], hole[node.v]) + node.f.substring(end); }
		});
		return n;
	}
};

// ---- DOM ----
if (typeof window !== "undefined" && typeof jQuery !== "undefined" && typeof chain !== "undefined" && chain && typeof chain.nodes === "function") {
	(function() {
		const wm = wandererMarks;
		const opts = function() { return typeof options !== "undefined" ? options : null; };
		const on = function() { return wm.enabled(opts()) && !!wm.state; };

		function holeMark(wormholeID) {
			const w = tripwire.client && tripwire.client.wormholes ? tripwire.client.wormholes[wormholeID] : null;
			return wm.ofHole(w);
		}

		function redrawChain() {
			if (chain.data && chain.data.rawMap && !chain.drawing) { chain.redraw(); }
		}

		// ---- Signature list: "W" at the end of the Leads To cell ----
		let decorating = false;
		function decorateRows() {
			if (typeof document === "undefined" || typeof tripwire === "undefined" || !tripwire.client) { return; }
			decorating = true;
			try {
				const show = on();
				const holes = {};
				Object.keys((tripwire.client && tripwire.client.wormholes) || {}).forEach(function(k) {
					const w = tripwire.client.wormholes[k];
					if (w) { holes[w.initialID] = w; holes[w.secondaryID] = w; }
				});
				Array.prototype.forEach.call(document.querySelectorAll("#sigTable tbody tr[data-id]"), function(tr) {
					const id = tr.getAttribute("data-id");
					const mark = show ? (wm.ofSig(id) || (holes[id] ? wm.ofHole(holes[id]) : 0)) : 0;
					const ids = holes[id] ? [id].concat(wm.holeIds(holes[id])) : [id];
					const cell = tr.children[3];	// Leads To (the widest column: the ID column has no room)
					const chip = cell ? cell.querySelector(".wanderer-badge") : null;
					if (!mark) { if (chip) { chip.remove(); } tr.classList.remove("wanderer-row"); return; }
					tr.classList.add("wanderer-row");
					if (!cell) { return; }
					const title = wm.title(mark, undefined, undefined, ids);
					const label = wm.label(undefined, ids);
					if (chip) { if (chip.getAttribute("title") !== title) { chip.setAttribute("title", title); } if (chip.textContent !== label) { chip.textContent = label; } return; }
					cell.insertAdjacentHTML("beforeend", " " + wm.badge(mark, undefined, undefined, "wanderer-chip", ids));
				});
			} finally { decorating = false; }
		}
		let rowsTimer = null;
		function decorateSoon() {
			clearTimeout(rowsTimer);
			rowsTimer = setTimeout(decorateRows, 0);
		}

		// ---- Edit Signature dialog: a line under the title ----
		function decorateDialog() {
			const $d = $("#dialog-signature");
			$d.find(".wanderer-dialog-note").remove();
			const id = typeof sigDialogVM !== "undefined" && sigDialogVM.mode === "update" ? sigDialogVM.sigId : null;
			if (!on() || id === null || id === undefined) { return; }
			const holes = (tripwire.client && tripwire.client.wormholes) || {};
			let mark = wm.ofSig(id);
			let ids = [id];
			Object.keys(holes).forEach(function(k) { const w = holes[k]; if (w && (String(w.initialID) === String(id) || String(w.secondaryID) === String(id))) { ids = [id].concat(wm.holeIds(w)); if (!mark) { mark = wm.ofHole(w); } } });
			if (!mark) { return; }
			$d.prepend("<p class='wanderer-dialog-note'>" + wm.badge(mark, undefined, undefined, undefined, ids) + " " + wm.escape(wm.title(mark, undefined, undefined, ids)) + " Your edits stay until Wanderer changes the same thing.</p>");
		}

		// The marks first, before the refresh's own handler draws the map and raises chain alerts with them: a done
		// handler added here runs before the one sync.js chains onto the request
		$.ajaxPrefilter(function(o, original, jqXHR) {
			if (String(o.url || "").indexOf("refresh.php") < 0 || !jqXHR || typeof jqXHR.done !== "function") { return; }
			jqXHR.done(function(data) {
				try {
					if (wm.receive(data)) { setTimeout(function() { redrawChain(); decorateSoon(); }, 0); }
				} catch (e) { console.warn("wanderer-marks: receive", e); }
			});
		});
		// ... and after it, for a request that started before this file loaded (the first refresh of the page)
		$(document).ajaxSuccess(function(e, xhr, settings, data) {
			if (!settings || String(settings.url || "").indexOf("refresh.php") < 0) { return; }
			try { if (wm.receive(data)) { redrawChain(); decorateSoon(); } } catch (err) { console.warn("wanderer-marks: receive", err); }
		});

		// Chain alerts: the holes of the quiet first import are not news
		if (typeof chainAlerts !== "undefined" && typeof chainAlerts.mine === "function" && !chainAlerts.mine.wandererWrapped) {
			const mine = chainAlerts.mine;
			chainAlerts.mine = function(hole) { return wm.quietHole(hole) || mine.apply(this, arguments); };
			chainAlerts.mine.wandererWrapped = true;
		}

		$(function() {
			const nodes = chain.nodes;
			const wrapped = function() {
				const result = nodes.apply(this, arguments);
				try {
					if (result && on()) {
						wm.flag(result, holeMark, function(mark, wormholeID) {
							const w = tripwire.client && tripwire.client.wormholes ? tripwire.client.wormholes[wormholeID] : null;
							return wm.badge(mark, undefined, undefined, undefined, wm.holeIds(w));
						});
					}
				}
				catch (e) { console.warn("wanderer-marks: chain", e); }
				decorateSoon();	// the list too (Settings > Save redraws the map, not the list)
				return result;
			};
			Object.keys(nodes).forEach(function(k) { wrapped[k] = nodes[k]; });
			chain.nodes = wrapped;

			const tbody = document.querySelector("#sigTable tbody");
			if (tbody && typeof MutationObserver !== "undefined") {
				new MutationObserver(function() { if (!decorating) { decorateSoon(); } }).observe(tbody, { childList: true, subtree: true, characterData: true });
			}
			$(document).on("dialogopen", "#dialog-signature", function() { setTimeout(decorateDialog, 0); });

			if (typeof forkSettings !== "undefined") {
				forkSettings.register({
					section: "markers", order: 80, id: "wandererMarks-enabled", type: "checkbox", key: "wanderer",
					label: "Wanderer source marks:", text: "Mark holes and signatures that come from the mask's Wanderer map",
					get: function(o) { return wm.enabled(o); },
					set: function(o, v) { o.wanderer = Object.assign({}, o.wanderer, { marks: { enabled: v } }); }
				});
			}
			if (typeof forkLegend !== "undefined" && typeof forkLegend.register === "function") {
				forkLegend.register({
					id: "wandererMarks", group: "systemMarks", order: 90, title: "From Wanderer",
					text: "A hole or signature the Wanderer sync keeps in step with your mask's Wanderer map (an outside map, like EVE-Scout's Thera holes). Hover the W for the map and the last sync; with several linked maps it reads W1, W2... (the same number is on the map's heading in Mask Admin > Wanderer).",
					settingId: "wandererMarks-enabled",
					sample: function() {
						return forkLegend.node({ cls: wm.NODE_CLASS, type: "D383 " + wm.badge(wm.CREATED, { map: "your Wanderer map", synced: null }) })
							+ " <span class='map-key-cap'>" + wm.badge(wm.CREATED, { map: "your Wanderer map", synced: null }, undefined, "wanderer-chip") + " in the signature list</span>";
					}
				});
			}
		});
	})();
}
