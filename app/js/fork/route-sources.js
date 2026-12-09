const routeSources = {
	// Where Favourites and Destinations routes may find their wormholes (fork-owned file, #209): the mask's own chain
	// (Tripwire), EVE-Scout's Thera/Turnur connections (theraRoute) and the mask's linked Wanderer maps. The Wanderer
	// maps' holes come from public/route_graph.php, which serves what the sync worker kept at its last read of each map
	// (wanderer/routes.php): the browser never calls Wanderer. theraRoute.search routes over all of them together.
	// Settings are saved per user in options.routeSources = {tripwire, eveScout, wanderer: {<linkID>: false}}; a missing
	// key means on (every source on by default). Keep `const routeSources` on the first line: the test helper strips it
	// to define a global.
	//
	// The defaults for the open decisions of #209, each in one place here so it is easy to change:
	//   STALE_MS        data older than this is not used: EVE-Scout's list since Tripwire last loaded it (theraRoute),
	//                   and this browser's copy of the Wanderer maps; the server applies the same 15 minutes to each map's
	//                   last read (WANDERER_ROUTES_STALE in wanderer/routes.php)
	//   unknown holes   a hole of unknown size or life on another source is used, and flagged on its leg (flags)
	//   same hole       a hole on two sources is one edge, with the freshest copy's state; a hole on the mask's chain stays
	//                   the chain's (labelled Tripwire, drawn on the map) and takes a fresher copy's state (merge)
	//   ties            routes of the same length: the one with fewer holes from other sources wins, and the mask's own
	//                   chain route beats an equally long one that uses another source (theraRoute.search / better)
	STALE_MS: 15 * 60 * 1000,
	REFRESH_MS: 60000,
	GRACE_MS: 120000,	// a map is read every 15 minutes, and a run takes a while (WANDERER_ROUTES_GRACE)
	SOURCE_ORDER: { chain: 0, wanderer: 1, scout: 2 },	// equally fresh copies of one hole: this order wins
	SHIP_SIZES: ["S", "M", "L", "VL", "XL"],

	escape: function(text) {
		return String(text === undefined || text === null ? "" : text)
			.replace(/&/g, "&amp;").replace(/</g, "&lt;").replace(/>/g, "&gt;").replace(/"/g, "&quot;").replace(/'/g, "&#39;");
	},

	toID: function(systemID) {
		if (systemID === null || systemID === undefined || systemID === "" || typeof systemID === "boolean") { return null; }
		if (typeof systemID === "string" && !/^\s*\d+\s*$/.test(systemID)) { return null; }
		const n = Number(systemID);
		return Number.isInteger(n) && n >= 30000000 && n < 32000000 ? n : null;
	},

	// ---- Settings (pure) ----

	/** Sources from user options, defaults filled in: {tripwire, eveScout, wanderer: {<linkID>: false} (only the ones
	switched off)}. Never mutates opts. */
	settings: function(opts) {
		const raw = opts && opts.routeSources && typeof opts.routeSources === "object" ? opts.routeSources : {};
		const off = {};
		if (raw.wanderer && typeof raw.wanderer === "object") {
			Object.keys(raw.wanderer).forEach(function(k) { if (raw.wanderer[k] === false && /^\d+$/.test(k)) { off[k] = false; } });
		}
		return { tripwire: raw.tripwire !== false, eveScout: raw.eveScout !== false, wanderer: off };
	},

	/** Whether a Wanderer map (by linkID) may be used */
	wandererOn: function(settings, linkID) {
		return !(settings && settings.wanderer && settings.wanderer[String(linkID)] === false);
	},

	// ---- Holes from the sources (pure) ----

	/** Whether data fetched at `at` (ms) is too old at `now` (ms). Never fetched: too old. */
	stale: function(at, now, staleMs) {
		return !(at > 0) || now - at > (staleMs || routeSources.STALE_MS);
	},

	/** The server's time now (ms), from the graph's `now` (route_graph.php) and how long ago it came (receivedAt, now: the
	browser's ms): a map's age is then measured on the server's clock, whatever the browser's says. No `now`: the browser's */
	serverNow: function(graph, receivedAt, now) {
		const at = routeSources.timeMs(graph && graph.now);
		return at > 0 && receivedAt > 0 ? at + (now - receivedAt) : now;
	},

	/** Unix seconds or an ISO / "Y-m-d H:i:s" (UTC) time as ms, or 0 */
	timeMs: function(value) {
		if (typeof value === "number" && isFinite(value)) { return value < 1e11 ? value * 1000 : value; }
		if (typeof value !== "string" || !value) { return 0; }
		const iso = /^\d{4}-\d\d-\d\d \d\d:\d\d:\d\d$/.test(value) ? value.replace(" ", "T") + "Z" : value;
		const t = Date.parse(iso);
		return isFinite(t) ? t : 0;
	},

	/** The holes of the linked Wanderer maps (route_graph.php's answer) as route edges, without the maps switched off or
	stale: [{kind: "wanderer", a, b, linkID, mapName, updated (ms), hole: {type, size, eol, crit, mass, sigA, sigB,
	unknownSize, unknownLife}}].
	@param sizeOf optional function(typeCode) -> the size class a known hole type has ('S'...'XL'), or null
	@param now optional ms: a map read longer ago than the server's limit (graph.staleAfter, plus GRACE_MS) is left out
		too, also when the server said it was fresh when this browser asked (the answer may be minutes old) */
	wandererEdges: function(graph, settings, sizeOf, now) {
		const rs = routeSources;
		const out = [];
		const limit = ((graph && graph.staleAfter > 0 ? graph.staleAfter : rs.STALE_MS / 1000) * 1000) + rs.GRACE_MS;
		((graph && Array.isArray(graph.maps)) ? graph.maps : []).forEach(function(map) {
			if (!map || map.stale || !rs.wandererOn(settings, map.linkID) || !Array.isArray(map.holes)) { return; }
			if (now && rs.stale(rs.timeMs(map.fetchedAt), now, limit)) { return; }
			map.holes.forEach(function(h) {
				const a = rs.toID(h && h.a), b = rs.toID(h && h.b);
				if (!a || !b || a === b) { return; }
				let size = null;
				try { size = h.type && sizeOf ? sizeOf(String(h.type)) : null; } catch (e) { size = null; }
				if (!size && rs.SHIP_SIZES.indexOf(h.size) >= 0) { size = h.size; }
				out.push({
					kind: "wanderer", a: a, b: b, linkID: Number(map.linkID), mapName: String(map.name || ""), updated: rs.timeMs(h.updated),
					hole: {
						type: h.type ? String(h.type) : null, size: size, eol: !!h.eol, crit: h.mass === "critical", mass: h.mass || "stable",
						sigA: h.sigA ? String(h.sigA) : null, sigB: h.sigB ? String(h.sigB) : null,
						unknownSize: !size, unknownLife: h.life === false && !h.eol,
						// Wanderer's mass status starts "normal": stable says nothing (as time_status 0 and ship size "large")
						unknownMass: h.mass !== "destab" && h.mass !== "critical"
					}
				});
			});
		});
		return out;
	},

	/** An EVE-Scout link's hole as the route filters judge it: {size, eol (under 4h left), crit (never: EVE-Scout doesn't
	track mass), unknownSize, unknownLife}. hours: theraRoute.hoursLeft; size: theraRoute.linkSize */
	scoutHole: function(size, hours) {
		return { size: size || null, eol: hours !== null && hours !== undefined && hours < 4, crit: false,
			unknownSize: !size, unknownLife: hours === null || hours === undefined };
	},

	/** Words for what isn't known about a hole: "size unknown, life unknown", or "" */
	flags: function(hole) {
		const out = [];
		if (hole && hole.unknownSize) { out.push("size unknown"); }
		if (hole && hole.unknownLife) { out.push("life unknown"); }
		return out.join(", ");
	},

	/** Where a route edge's hole comes from: "Tripwire", "EVE-Scout" or "Wanderer: <map>" */
	label: function(edge) {
		if (!edge) { return ""; }
		if (edge.kind === "scout") { return "EVE-Scout"; }
		if (edge.kind === "wanderer") { return "Wanderer" + (edge.mapName ? ": " + edge.mapName : ""); }
		return "Tripwire";
	},

	pairKey: function(a, b) { return a < b ? a + "-" + b : b + "-" + a; },

	/** One edge per hole when sources share it. Edges: [{kind: "chain" | "scout" | "wanderer", a, b, updated (ms), hole,
	judged: {all, avoid}}] (undirected). Per pair of systems:
	- on the mask's chain: its chain edges stay (they are drawn on the map), the others go; a fresher copy elsewhere
	  gives the chain edge its state (only when the pair has one chain hole) (judged, hole, `stateFrom`: its label), keeping what only Tripwire flags (preserve
	  mass, rolling...)
	- else the freshest copy stays (equally fresh: SOURCE_ORDER, then the first); a hole state it can't tell (unknowns)
	  comes from the freshest copy that can
	A copy's state never wipes a reason it doesn't know (cascade, unknowns).
	Every kept edge lists the others in alsoOn: [label]. Returns a new list; the edges are copied, not changed. */
	merge: function(edges) {
		const rs = routeSources;
		const groups = {}, order = [];
		(edges || []).forEach(function(e) {
			if (!e) { return; }
			const k = rs.pairKey(e.a, e.b);
			if (!groups[k]) { groups[k] = []; order.push(k); }
			groups[k].push(e);
		});
		const out = [];
		const fresher = function(x, y) {
			return (x.updated || 0) > (y.updated || 0) || ((x.updated || 0) === (y.updated || 0) && rs.SOURCE_ORDER[x.kind] < rs.SOURCE_ORDER[y.kind]);
		};
		order.forEach(function(k) {
			const list = groups[k];
			const chain = list.filter(function(e) { return e.kind === "chain"; });
			const others = list.filter(function(e) { return e.kind !== "chain"; });
			const sorted = others.slice().sort(function(x, y) { return fresher(x, y) ? -1 : fresher(y, x) ? 1 : 0; });
			if (!chain.length) {
				// the freshest copy; what it can't tell (EVE-Scout: mass; a map: no size or life set) from the freshest that can
				const best = sorted[0];
				const kept = Object.assign({}, best, { alsoOn: sorted.slice(1).map(rs.label) });
				const res = rs.cascade(best, sorted);
				if (best.judged) { kept.judged = res.judged; }
				if (res.hole) { kept.hole = res.hole; }
				out.push(kept);
				return;
			}
			const labels = others.map(rs.label).filter(function(l, i, all) { return all.indexOf(l) === i; });
			const newestChain = Math.max.apply(null, chain.map(function(e) { return e.updated || 0; }));
			const newer = sorted.filter(function(e) { return (e.updated || 0) > newestChain; });
			chain.forEach(function(e) {
				const copy = Object.assign({}, e, { alsoOn: labels });
				// (several chain holes between the two systems: which one the copy is can't be told, each keeps its own state)
				// (a state Tripwire can't tell, e.g. the size of a hole whose type isn't known: from any copy, also an older one)
				const unknownHere = rs.unknowns(e);
				const needs = Object.keys(unknownHere).some(function(k) { return unknownHere[k]; });
				if (chain.length === 1 && (newer.length || (needs && sorted.length))) {
					const res = rs.cascade(e, newer, sorted);
					copy.hole = Object.assign({}, e.hole || {}, newer.length ? newer[0].hole || {} : {}, res.hole || {});
					copy.stateFrom = rs.label(newer.length ? newer[0] : sorted[0]);
					copy.judged = res.judged;
				}
				out.push(copy);
			});
		});
		return out;
	},

	/** The hole-state reasons a copy can't tell (it doesn't know them): {eol, crit, small} -> true. EVE-Scout doesn't track
	mass; a Wanderer hole may have no size or life set (unknownSize, unknownLife). */
	unknowns: function(edge) {
		const h = (edge && edge.hole) || {};
		return { eol: !!h.unknownLife, crit: !!(edge && edge.kind === "scout") || !!h.unknownMass, small: !!h.unknownSize };
	},

	/** The fields of a hole that tell each state */
	STATE_FIELDS: { eol: ["eol", "unknownLife"], crit: ["crit", "mass", "unknownMass"], small: ["size", "unknownSize"] },

	/** One hole's state from several copies: for each state (EOL, critical, too small), the reasons and hole fields of the
	first of `copies` (freshest first) that can tell it (unknowns); a state none of them can tell stays `base`'s. Reasons
	that aren't hole state (Tripwire's preserve mass, rolling...) stay base's. A state neither base nor `copies` can tell
	comes from the first of `fallback` that can. -> {judged: {all, avoid}, hole: the fields
	taken (null: none)} */
	cascade: function(base, copies, fallback) {
		const rs = routeSources, STATE = Object.keys(rs.STATE_FIELDS);
		const take = {};
		const baseUnknown = rs.unknowns(base);
		STATE.forEach(function(k) {
			for (let i = 0; i < (copies || []).length; i++) {
				if (!rs.unknowns(copies[i])[k]) { take[k] = copies[i]; return; }
			}
			// a state base can't tell either: from `fallback` (any copy, freshest first)
			if (!baseUnknown[k]) { return; }
			for (let i = 0; i < (fallback || []).length; i++) {
				if (!rs.unknowns(fallback[i])[k]) { take[k] = fallback[i]; return; }
			}
		});
		const own = (base && base.judged) || { all: [], avoid: [] };
		const mine = function(list) { return (list || []).filter(function(r) { return STATE.indexOf(r.key) < 0 || !take[r.key]; }); };
		const theirs = function(which) {
			let out = [];
			STATE.forEach(function(k) {
				if (take[k] && take[k] !== base) { out = out.concat(((take[k].judged || {})[which] || []).filter(function(r) { return r.key === k; })); }
				else if (take[k]) { out = out.concat((own[which] || []).filter(function(r) { return r.key === k; })); }
			});
			return out;
		};
		let hole = null;
		STATE.forEach(function(k) {
			if (!take[k] || take[k] === base) { return; }
			hole = hole || Object.assign({}, (base && base.hole) || {});
			rs.STATE_FIELDS[k].forEach(function(f) { hole[f] = (take[k].hole || {})[f]; });
		});
		return { judged: { all: mine(own.all).concat(theirs("all")), avoid: mine(own.avoid).concat(theirs("avoid")) }, hole: hole };
	},

	/** What the route filters (routeHoleFilters) say about a hole from another source: {all, avoid} (avoid: without the
	EOL / critical ones while One-way is on) */
	judge: function(hole, filterSettings, oneWay) {
		if (typeof routeHoleFilters === "undefined" || !filterSettings || !routeHoleFilters.anyOn(filterSettings)) { return { all: [], avoid: [] }; }
		const h = Object.assign({ wormholeID: null, lineIndex: null, mods: [] }, hole || {});
		const avoidSettings = oneWay ? Object.assign({}, filterSettings, { eol: false, crit: false }) : filterSettings;
		return { all: routeHoleFilters.reasons(h, filterSettings), avoid: routeHoleFilters.reasons(h, avoidSettings) };
	},

	// ---- Words (pure) ----

	/** The route with where each hole comes from, e.g. "via J123456 (Tripwire) → Thera (EVE-Scout) → J654321
	(Wanderer: Otherworld Chain) → Jita (5g)". Gate stretches are one step ("Jita (5g)"); a hole whose size or life isn't
	known says so. Plain text: escape it for HTML. plan: theraRoute.plan(); name: function(systemID) -> name */
	viaText: function(plan, name) {
		if (!plan || !Array.isArray(plan.edges) || !plan.edges.length) { return ""; }
		const steps = [];
		let gates = 0, gateTo = null;
		const flush = function() {
			if (gates) { steps.push(name(gateTo) + " (" + gates + "g)"); }
			gates = 0;
		};
		plan.edges.forEach(function(e) {
			if (e.kind === "gate") { gates++; gateTo = e.to; return; }
			flush();
			const flags = e.kind === "chain" ? "" : routeSources.flags(e.hole);
			steps.push(name(e.to) + " (" + routeSources.label(e) + (flags ? ", " + flags : "") + ")");
		});
		flush();
		return "via " + steps.join(" → ");
	},

	/** Whether a plan's holes come from more than one source, or from a Wanderer map (then its legs name their sources) */
	mixed: function(plan) {
		if (!plan || !Array.isArray(plan.edges)) { return false; }
		const kinds = {};
		plan.edges.forEach(function(e) { if (e.kind !== "gate") { kinds[e.kind] = true; } });
		return !!kinds.wanderer || Object.keys(kinds).length > 1;
	},

	/** Whether a plan uses a hole from a linked Wanderer map */
	usesWanderer: function(plan) {
		return !!plan && Array.isArray(plan.edges) && plan.edges.some(function(e) { return e.kind === "wanderer"; });
	}
};

if (typeof window !== "undefined" && typeof document !== "undefined" && typeof jQuery !== "undefined") {
	(function() {
		const rs = routeSources;
		let graph = { maps: [] };
		let graphAt = 0;		// when the last answer came (ms)
		let graphMask = null;	// the mask it is for (Tripwire switches mask without reloading the page)
		let lastFetch = 0, fetching = false;

		function current() { return rs.settings(typeof options !== "undefined" ? options : null); }
		function activeMask() { return typeof options !== "undefined" && options && options.masks ? String(options.masks.active || "") : ""; }
		function redrawChain() { if (typeof chain !== "undefined" && chain && chain.data && chain.data.rawMap) { chain.redraw(); } }

		/** The size class a hole type has, only when the type is known (sizeTags) */
		function sizeOfType(type) {
			if (typeof sizeTags === "undefined" || !type) { return null; }
			const tag = sizeTags.tagFor(type, "K162", null, null);
			return tag && tag.certain ? tag.size : null;
		}

		/** Whether routes need the Wanderer maps: Favourites with a route, or saved destinations */
		function needed() {
			const fp = typeof favouritesPanel !== "undefined" ? favouritesPanel : null;
			const favRoutes = fp && fp.enabled(options)
				&& fp.routeTargets(options.favorites, fp.settings(options), fp.compact(options)).length;
			const dests = typeof routeDestinations !== "undefined" && routeDestinations.saved && routeDestinations.saved().length;
			return !!(favRoutes || dests);
		}

		/** The mask's Wanderer holes (route_graph.php), at most every REFRESH_MS and only while routes need them */
		function refresh(force) {
			if (fetching || (!force && (!needed() || Date.now() - lastFetch < rs.REFRESH_MS))) { return; }
			fetching = true;
			lastFetch = Date.now();
			const askedFor = activeMask();
			$.ajax({ url: "route_graph.php", type: "GET", dataType: "JSON" }).done(function(data) {
				if (!data || !Array.isArray(data.maps)) { return; }
				if (askedFor !== activeMask()) { lastFetch = 0; return; }	// (the mask changed meanwhile: ask again)
				graphMask = askedFor;
				const changed = !_.isEqual(data.maps, graph.maps), first = !graphAt;
				graph = data;
				graphAt = Date.now();
				if (changed) { redrawChain(); }
				if (changed || first) { renderMaps(); }	// Settings open: the list as it is now
			}).fail(function(xhr, status) {
				console.warn("Favourite routes: could not load the Wanderer maps' holes: " + status);
			}).always(function() { fetching = false; });
		}
		rs.refresh = refresh;

		/** The maps the mask links (for Settings): [{linkID, name, stale}] */
		rs.maps = function() { return graphMask !== activeMask() ? [] : (graph.maps || []).map(function(m) { return { linkID: m.linkID, name: m.name, stale: !!m.stale, direction: m.direction }; }); };

		/** Route edges from the Wanderer maps switched on, or [] when this browser's copy is too old */
		let memo = null;	// edges() per answer, settings and half minute: every route and redraw asks
		rs.edges = function() {
			const now = Date.now();
			if (graphAt && graphMask !== activeMask()) {	// another mask: not its maps; ask for the new mask's
				graph = { maps: [] }; graphAt = 0; memo = null; lastFetch = 0;
				setTimeout(function() { refresh(true); }, 0);
			}
			if (rs.stale(graphAt, now)) { return []; }
			const settings = current();
			const key = graphAt + "|" + JSON.stringify(settings) + "|" + Math.floor(now / 30000);
			if (!memo || memo.key !== key) {
				const edges = rs.wandererEdges(graph, settings, sizeOfType, rs.serverNow(graph, graphAt, now));
				memo = { key: key, edges: edges, holesKey: key + "|" + edges.length };
			}
			return memo.edges;
		};
		/** A key for what edges() returns now (the search cache's, instead of every hole's state) */
		rs.edgesKey = function() { rs.edges(); return memo ? memo.holesKey : ""; };
		rs.current = current;
		/** The mask's own chain may be used */
		rs.useChain = function() { return current().tripwire; };
		/** EVE-Scout's Thera/Turnur connections may be used */
		rs.useScout = function() { return current().eveScout; };

		// ---- Settings > Routes & Navigation ----

		function rowHtml() {
			return "<tr id='routeSources-row'><th>Routes use:</th><td>"
				+ "<div><label title='The holes mapped on this mask&#39;s chain, for Favourites routes (Destinations always route from the chain)'><input type='checkbox' id='routeSources-tripwire' /> Tripwire chain</label></div>"
				+ "<div><label title='Thera and Turnur connections from EVE-Scout (choose the hubs under Routes through)'><input type='checkbox' id='routeSources-eveScout' /> EVE-Scout (Thera, Turnur)</label></div>"
				+ "<div class='routeSources-maps'></div>"
				+ "<div class='theraRoute-hint'>Favourites routes take the shortest way through every source ticked here; Destinations routes from the chain through EVE-Scout and the Wanderer maps ticked here. Data over 15 minutes old is skipped.</div>"
				+ "</td></tr>";
		}

		function mapsHtml(settings) {
			if (!graphAt) { return "<div class='routeSources-none'>Loading the linked Wanderer maps...</div>"; }
			const maps = rs.maps();
			if (!maps.length) { return "<div class='routeSources-none'>No Wanderer maps are linked to this mask</div>"; }
			return maps.map(function(m) {
				const title = "Holes on the linked Wanderer map " + m.name + (m.stale ? " (not read for over 15 minutes: skipped until it syncs again)" : "");
				return "<div><label title='" + rs.escape(title) + "'><input type='checkbox' class='routeSources-map' data-link='" + Number(m.linkID) + "'"
					+ (rs.wandererOn(settings, m.linkID) ? " checked" : "") + " /> Wanderer: " + rs.escape(m.name) + (m.stale ? " <span class='routeSources-stale'>(out of date)</span>" : "") + "</label></div>";
			}).join("");
		}

		/** The Settings row's map boxes, again (an answer came while Settings is open), keeping what was ticked there */
		function renderMaps() {
			const $box = $("#routeSources-row .routeSources-maps");
			if (!$box.length) { return; }
			const s = current();
			$box.find(".routeSources-map").each(function() {
				const id = String($(this).attr("data-link"));
				if ($(this).prop("checked")) { delete s.wanderer[id]; } else { s.wanderer[id] = false; }
			});
			$box.html(mapsHtml(s));
		}

		$(function() {
			forkSettings.register({
				section: "routes", order: 29, id: "routeSources", type: "custom", rows: rowHtml(), key: "routeSources",
				keywords: "wanderer eve-scout thera favourites destinations sources maps",
				load: function() {
					const s = current();
					$("#routeSources-tripwire").prop("checked", s.tripwire);
					$("#routeSources-eveScout").prop("checked", s.eveScout);
					$("#routeSources-row .routeSources-maps").html(mapsHtml(s));
					refresh(true);	// the list of maps as it is now (renderMaps when it answers)
				},
				save: function(o) {
					const before = JSON.stringify(current());
					const wanderer = Object.assign({}, current().wanderer);
					$("#routeSources-row .routeSources-map").each(function() {
						const id = String($(this).attr("data-link"));
						if ($(this).prop("checked")) { delete wanderer[id]; } else { wanderer[id] = false; }
					});
					o.routeSources = { tripwire: $("#routeSources-tripwire").prop("checked"), eveScout: $("#routeSources-eveScout").prop("checked"), wanderer: wanderer };
					if (JSON.stringify(rs.settings(o)) !== before) { setTimeout(redrawChain, 0); }
				}
			});
			setTimeout(refresh, 1500);
			setInterval(refresh, 15000);
		});
	})();
}
