const theraRoute = {
	// Routes through Thera and Turnur for the Favourites panel and the Destinations window (fork-owned file).
	// EVE-Scout's public Thera/Turnur connections (the data upstream's map supplier already fetches through
	// cached_third_party.php) become optional wormhole edges next to the k-space gates and the chain's wormholes.
	// Filters are saved per user in options.theraRoute = {thera, turnur, shipSize, minHours}; a missing key means
	// the default (both hubs on, any ship size, skip EOL holes).
	// Keep `const theraRoute` on the first line: the test helper strips it to define a global.
	HUBS: { 31000005: "Thera", 30002086: "Turnur" },
	THERA: 31000005,
	TURNUR: 30002086,
	// EVE-Scout's max_ship_size values mapped to the fork's size classes (sizeTags.classes)
	SIZES: { small: "S", medium: "M", large: "L", xlarge: "VL", capital: "XL" },
	SIZE_ORDER: ["S", "M", "L", "VL", "XL"],
	SHIP_LABELS: { S: "Frigate / destroyer", M: "Cruiser / battlecruiser", L: "Battleship", VL: "Freighter", XL: "Capital" },
	LIFE_CHOICES: [0, 1, 2, 4],
	EOL_HOURS: 4,
	DEFAULTS: { thera: true, turnur: true, shipSize: "S", minHours: 4 },
	REFRESH_MS: 300000,     // the server caches EVE-Scout's list for 5 minutes (cached_third_party.php)

	escape: function(text) {
		return String(text === undefined || text === null ? "" : text)
			.replace(/&/g, "&amp;").replace(/</g, "&lt;").replace(/>/g, "&gt;")
			.replace(/"/g, "&quot;").replace(/'/g, "&#39;");
	},

	/** Real New Eden / J-space system ID as a number, or null */
	toID: function(systemID) {
		if (systemID === null || systemID === undefined || systemID === "" || typeof systemID === "boolean") { return null; }
		if (typeof systemID === "string" && !/^\s*\d+\s*$/.test(systemID)) { return null; }
		const n = Number(systemID);
		return Number.isInteger(n) && n >= 30000000 && n < 32000000 ? n : null;
	},

	// ---- Settings (pure) ----

	/** Filters from user options, defaults filled in. Never mutates opts. */
	settings: function(opts) {
		const raw = opts && opts.theraRoute && typeof opts.theraRoute === "object" ? opts.theraRoute : {};
		const d = theraRoute.DEFAULTS;
		const hours = Number(raw.minHours);
		return {
			thera: raw.thera !== false,
			turnur: raw.turnur !== false,
			shipSize: theraRoute.SIZE_ORDER.indexOf(raw.shipSize) >= 0 ? raw.shipSize : d.shipSize,
			minHours: raw.minHours !== undefined && raw.minHours !== null && theraRoute.LIFE_CHOICES.indexOf(hours) >= 0 ? hours : d.minHours
		};
	},

	/** Whether any hub is switched on */
	anyHub: function(settings) {
		return !!settings && (settings.thera || settings.turnur);
	},

	// ---- EVE-Scout links (pure) ----

	/** The hub (Thera or Turnur) a link belongs to: EVE-Scout's out_system is the hub, in_system the other end */
	hubOf: function(link) {
		const out = link ? theraRoute.toID(link.out_system_id) : null;
		return out && theraRoute.HUBS[out] ? out : null;
	},

	/** Size class ('S'...'XL') of a link's max_ship_size, or null if unknown */
	linkSize: function(link) {
		return link && link.max_ship_size ? theraRoute.SIZES[String(link.max_ship_size).toLowerCase()] || null : null;
	},

	/** Whether a ship of the given size class fits through the link. Unknown hole sizes only pass the smallest ships. */
	fits: function(link, shipSize) {
		const size = theraRoute.linkSize(link);
		const ship = theraRoute.SIZE_ORDER.indexOf(shipSize);
		if (ship <= 0) { return true; }
		return !!size && theraRoute.SIZE_ORDER.indexOf(size) >= ship;
	},

	/** Hours of life left: from expires_at (exact) or else remaining_hours (whole hours, as cached). Null if unknown. */
	hoursLeft: function(link, now) {
		if (!link) { return null; }
		const expires = Date.parse(link.expires_at);
		if (isFinite(expires) && isFinite(now)) { return (expires - now) / 3600000; }
		const hours = Number(link.remaining_hours);
		return link.remaining_hours !== null && link.remaining_hours !== undefined && link.remaining_hours !== "" && isFinite(hours) ? hours : null;
	},

	/** Why a link can't be used with these filters, or null if it can */
	rejectReason: function(link, settings, now) {
		const hub = theraRoute.hubOf(link);
		if (!hub) { return "not a Thera/Turnur connection"; }
		const other = theraRoute.toID(link.in_system_id);
		if (!other || other === hub) { return "far side unknown"; }
		if (hub === theraRoute.THERA && !settings.thera) { return "Thera off"; }
		if (hub === theraRoute.TURNUR && !settings.turnur) { return "Turnur off"; }
		if (!theraRoute.fits(link, settings.shipSize)) { return "too small"; }
		const hours = theraRoute.hoursLeft(link, now);
		if (hours !== null && hours <= 0) { return "expired"; }
		if (settings.minHours > 0 && (hours === null || hours < settings.minHours)) { return "too little life left"; }
		return null;
	},

	/** Links that may be used with these filters */
	usableLinks: function(links, settings, now) {
		return (Array.isArray(links) ? links : []).filter(function(link) {
			return link && typeof link === "object" && !theraRoute.rejectReason(link, settings, now);
		});
	},

	// ---- Route search (pure) ----

	/** K-space: a known system without a wormhole class, outside the wormhole regions (Pochven counts) */
	isKSpace: function(system) {
		return !!system && !system.class && (Number(system.regionID) || 0) < 11000000;
	},

	/** Same rule as the Favourites panel (favouritesPanel.passable): never Zarzakh or an avoided system; in safe
	mode only high-sec (security >= 0.45, not Pochven).
	@param safe true or "highsec": only high-sec; "avoid-null": no null-sec (security <= 0.0, as guidance); "avoid-high":
		no high-sec (security >= 0.45, as guidance); anything else ("shortest", false): any security */
	passable: function(system, safe, ignore) {
		if (!system) { return false; }
		const name = String(system.name || "");
		if (name === "Zarzakh" || (ignore && ignore[name.toLowerCase()])) { return false; }
		const security = Number(system.security);
		if (safe === "avoid-null") { return !(security <= 0.0); }
		if (safe === "avoid-high") { return !(security >= 0.45); }
		return !(safe === true || safe === "highsec") || (theraRoute.isKSpace(system) && system.factionID != 500026 && security >= 0.45);
	},

	/** The gate rule for Destinations routes from the user's K-space route selection (options.chain.routeSecurity).
	Upstream's guidance weighs these as penalties; here the Thera/Turnur route's gate legs must keep to them, so it
	never goes against the preference: "highsec" (Prefer HS) only high-sec, "avoid-null" no null-sec, "avoid-high" no
	high-sec; "shortest" or anything else: false (any security) */
	destinationRule: function(routeSecurity) {
		return ["highsec", "avoid-null", "avoid-high"].indexOf(routeSecurity) >= 0 ? routeSecurity : false;
	},

	/** Line ids of EVE-Scout connections drawn on the chain map (upstream's supplier uses 'ES-<id>') */
	isScoutLineID: function(id) {
		return typeof id === "string" && id.indexOf("ES-") === 0;
	},

	/** The wormholes of every source as route edges, one per hole (routeSources.merge). o: as search (connections, links,
	extra, chainJudge, chainUpdated, judge, now), rejected: {pairKey: true} EVE-Scout links Routes through rejects
	(rejectedPairs) */
	holeEdges: function(o) {
		const none = { all: [], avoid: [] };
		const now = o.now || Date.now();
		const holes = [];
		(o.connections || []).forEach(function(c) {
			const a = theraRoute.toID(c && c[0]), b = theraRoute.toID(c && c[1]);
			if (!a || !b || a === b) { return; }
			const chainEdge = { kind: "chain", a: a, b: b, line: c[3], judged: (o.chainJudge && o.chainJudge(c)) || none, updated: (o.chainUpdated && o.chainUpdated(c)) || 0 };
			if (o.chainHole) { chainEdge.hole = o.chainHole(c); }	// ({unknownSize}: what Tripwire can't tell of it)
			holes.push(chainEdge);
		});
		(o.links || []).forEach(function(link) {
			const hub = theraRoute.hubOf(link), other = theraRoute.toID(link.in_system_id);
			if (!hub || !other || hub === other) { return; }
			const hole = typeof routeSources !== "undefined" ? routeSources.scoutHole(theraRoute.linkSize(link), theraRoute.hoursLeft(link, now)) : {};
			holes.push({ kind: "scout", a: other, b: hub, link: link, hub: hub, hole: hole, judged: (o.judge && o.judge(hole)) || none,
				updated: typeof routeSources !== "undefined" ? routeSources.timeMs(link.updated_at || link.created_at) : 0 });
		});
		(o.extra || []).forEach(function(e) {
			const a = theraRoute.toID(e && e.a), b = theraRoute.toID(e && e.b);
			if (!a || !b || a === b) { return; }
			// a Thera / Turnur hole EVE-Scout lists but Routes through rejects (ship size, hours left, hub off) isn't
			// taken from another source either
			if (o.rejected && typeof routeSources !== "undefined" && o.rejected[routeSources.pairKey(a, b)]) { return; }
			holes.push(Object.assign({}, e, { a: a, b: b, judged: (o.judge && o.judge(e.hole)) || none }));
		});
		return typeof routeSources !== "undefined" ? routeSources.merge(holes) : holes;
	},

	/** What a fresher copy on another source says about the chain's holes: {<lineIndex>: {all, avoid}} for each chain hole
	whose state came from elsewhere (routeSources.merge). The Favourites panel's chain-only plan judges its holes with
	these (freshenChain), so "the freshest data wins" also holds for routes over the chain alone. o: as holeEdges */
	chainStates: function(o) {
		const out = {};
		theraRoute.holeEdges(o).forEach(function(h) { if (h.kind === "chain" && h.stateFrom && h.judged) { out[h.line] = h.judged; } });
		return out;
	},

	/** The EVE-Scout links routes may use: none while EVE-Scout is off (Settings > Routes use) or the last good fetch
	(okAt, ms) is over routeSources.STALE_MS old */
	scoutLinks: function(list, okAt, now, scoutOn) {
		if (!scoutOn || !Array.isArray(list)) { return []; }
		if (typeof routeSources !== "undefined" && routeSources.stale(okAt, now)) { return []; }
		return list;
	},

	/** Whether the panels leave out EVE-Scout links drawn on the chain: while theraRoute routes them itself (a hub ticked
	under Routes through: hubSettings, theraRoute.settings) or while EVE-Scout is off under Routes use (scoutOn false) */
	dropsScout: function(hubSettings, scoutOn) {
		return !!theraRoute.anyHub(hubSettings) || !scoutOn;
	},

	/** The system pairs (routeSources.pairKey) of the EVE-Scout links that are not usable: {key: true} */
	rejectedPairs: function(all, usable) {
		const ok = {};
		(usable || []).forEach(function(l) { ok[l.id] = true; });
		const out = {};
		(all || []).forEach(function(l) {
			const hub = theraRoute.hubOf(l), other = theraRoute.toID(l && l.in_system_id);
			if (!ok[l.id] && hub && other && typeof routeSources !== "undefined") { out[routeSources.pairKey(other, hub)] = true; }
		});
		return out;
	},

	/** Put chainStates into a routeHoleFilters context: its per-line reasons (entryFor's memo) become these */
	applyChainStates: function(holeFilters, states) {
		if (!holeFilters || !states) { return; }
		const memo = holeFilters._table || (holeFilters._table = {});
		Object.keys(states).forEach(function(line) { memo[line] = states[line]; });
	},

	/** Shortest routes from the sources to everywhere, over k-space gates and the wormholes of every source: the chain's,
	EVE-Scout's Thera/Turnur connections and the linked Wanderer maps' (#209). A hole on two sources is one edge
	(routeSources.merge). Every jump counts 1; a hole the route filters avoid (routeHoleFilters) counts as worse than any
	number of clean jumps (never a dead end: with no clean route, the one with the fewest such holes). Ties go to fewer
	holes from other sources than the chain, then to fewer wormhole jumps. Gate rule (as the Favourites panel): a system
	you gate into or out of is passable (safe: high-sec), unless it is a source or the destination; wormhole jumps are
	always allowed. Each state remembers whether a hole from another source was used, so pathTo can ask for the best
	route that does use one.
	@param o {sources: [systemID], gateMap (appData.map.shortest), systems, safe (see passable), ignore, connections: [[a, b, modifiers,
		lineIndex]] chain wormholes (rally.systemConnections), links: usable EVE-Scout links, extra: [routeSources.wandererEdges
		edge] holes of the Wanderer maps, chainJudge: function(connection) -> {all, avoid} (routeHoleFilters reasons; none
		when absent), chainUpdated: function(connection) -> ms, judge: function(hole) -> {all, avoid} for other sources' holes,
		now: ms}
	@return {labels, sources} for pathTo */
	search: function(o) {
		const systems = o.systems || {}, map = o.gateMap || {};
		const sources = {};
		(o.sources || []).forEach(function(s) { const id = theraRoute.toID(s); if (id) { sources[id] = true; } });
		const merged = theraRoute.holeEdges(o);
		const adjacency = {};
		merged.forEach(function(h) {
			const base = { kind: h.kind, ref: h, bad: h.judged && h.judged.avoid && h.judged.avoid.length ? 1 : 0, foreign: h.kind === "chain" ? 0 : 1 };
			if (h.kind === "chain") { base.line = h.line; }
			if (h.kind === "scout") { base.link = h.link; base.hub = h.hub; }
			if (h.kind === "wanderer") { base.linkID = h.linkID; base.mapName = h.mapName; }
			if (h.hole) { base.hole = h.hole; }
			(adjacency[h.a] = adjacency[h.a] || []).push(Object.assign({ from: h.a, to: h.b }, base));
			(adjacency[h.b] = adjacency[h.b] || []).push(Object.assign({ from: h.b, to: h.a }, base));
		});

		const labels = {};
		const heap = [];
		const less = function(a, b) {
			return a.bad < b.bad || (a.bad === b.bad && (a.total < b.total || (a.total === b.total && (a.foreign < b.foreign
				|| (a.foreign === b.foreign && a.holes < b.holes)))));
		};
		const push = function(item) {
			heap.push(item);
			for (let i = heap.length - 1; i > 0;) {
				const p = (i - 1) >> 1;
				if (!less(heap[i], heap[p])) { break; }
				const t = heap[i]; heap[i] = heap[p]; heap[p] = t; i = p;
			}
		};
		const pop = function() {
			const top = heap[0], last = heap.pop();
			if (heap.length) {
				heap[0] = last;
				for (let i = 0; ;) {
					const l = 2 * i + 1, r = l + 1;
					let m = i;
					if (l < heap.length && less(heap[l], heap[m])) { m = l; }
					if (r < heap.length && less(heap[r], heap[m])) { m = r; }
					if (m === i) { break; }
					const t = heap[i]; heap[i] = heap[m]; heap[m] = t; i = m;
				}
			}
			return top;
		};
		// State key: system | terminal (arrived by gate at a system you may not pass through) | another source's hole used
		const relax = function(id, terminal, scout, cost, prev, edge) {
			const key = id + "|" + (terminal ? 1 : 0) + "|" + (scout ? 1 : 0);
			const old = labels[key];
			const label = { key: key, id: id, terminal: terminal, scout: scout, bad: cost.bad, total: cost.total, foreign: cost.foreign, holes: cost.holes, prev: prev, edge: edge };
			if (old && !less(label, old)) { return; }
			labels[key] = label;
			push(label);
		};
		Object.keys(sources).forEach(function(id) { relax(Number(id), false, false, { bad: 0, total: 0, foreign: 0, holes: 0 }, null, null); });

		while (heap.length) {
			const current = pop();
			if (labels[current.key] !== current || current.terminal) { continue; }
			const id = current.id;
			if (sources[id] || theraRoute.passable(systems[id], o.safe, o.ignore)) {
				const next = theraRoute.isKSpace(systems[id]) ? map[id - 30000000] || {} : {};
				for (const k in next) {
					const to = 30000000 + Number(k);
					const terminal = !sources[to] && !theraRoute.passable(systems[to], o.safe, o.ignore);
					relax(to, terminal, current.scout, { bad: current.bad, total: current.total + 1, foreign: current.foreign, holes: current.holes }, current.key, { kind: "gate", from: id, to: to });
				}
			}
			(adjacency[id] || []).forEach(function(edge) {
				// Straight back through the hole you just came out of is never useful (pathTo would offer it as "a route
				// that uses Thera" when no real one exists)
				if (current.edge && current.edge.ref && current.edge.ref === edge.ref) { return; }
				relax(edge.to, false, current.scout || edge.kind !== "chain",
					{ bad: current.bad + edge.bad, total: current.total + 1, foreign: current.foreign + edge.foreign, holes: current.holes + 1 }, current.key, edge);
			});
		}
		return { labels: labels, sources: sources };
	},

	/** The best route found by search to a system that uses at least one hole from another source than the chain
	(EVE-Scout, a Wanderer map), as a list of edges ({kind: "gate" | "chain" | "scout" | "wanderer", from, to, line
	(chain), link and hub (scout), linkID and mapName (wanderer), hole, ref (the hole: judged, alsoOn, stateFrom)}), or null */
	pathTo: function(result, systemID) {
		const id = theraRoute.toID(systemID);
		if (!result || !id) { return null; }
		const a = result.labels[id + "|0|1"], b = result.labels[id + "|1|1"];
		const worse = function(x, y) {	// (search's order)
			return x.bad > y.bad || (x.bad === y.bad && (x.total > y.total || (x.total === y.total && (x.foreign > y.foreign || (x.foreign === y.foreign && x.holes > y.holes)))));
		};
		let best = a && b ? (worse(a, b) ? b : a) : a || b;
		if (!best) { return null; }
		const edges = [];
		for (let l = best; l && l.edge; l = result.labels[l.prev]) { edges.unshift(l.edge); }
		return edges;
	},

	/** A route (pathTo's edges) as a plan the panels can show.
	@return {status: "ok", kind: "scout", mode, total, holes, gates, edges, legs: [{from, to, path}] (the gate stretches,
		in order), lineIndexes (chain wormholes used), scoutLineIDs ('ES-<id>' of the EVE-Scout links used), tokens,
		holeMarks ({lineIndex: [reason]} of the chain's holes the filters flag), holeBad (holes used that a filter avoids),
		holeNote (routeHoleFilters.noteText), wanderer (Wanderer holes used)} */
	plan: function(edges, mode) {
		if (!edges || !edges.length) { return null; }
		const legs = [], lineIndexes = [], scoutLineIDs = [], used = [], holeMarks = {};
		let gates = 0, holes = 0, leg = null, bad = 0, wanderer = 0;
		edges.forEach(function(e) {
			if (e.kind === "gate") {
				gates++;
				if (!leg) { leg = { from: e.from, to: e.to, path: [e.from] }; legs.push(leg); }
				leg.path.push(e.to);
				leg.to = e.to;
				return;
			}
			leg = null;
			holes++;
			if (e.kind === "chain" && e.line !== undefined && e.line !== null) { lineIndexes.push(e.line); }
			if (e.kind === "scout" && e.link) { scoutLineIDs.push("ES-" + e.link.id); }
			if (e.kind === "wanderer") { wanderer++; }
			const judged = e.ref && e.ref.judged;
			if (judged && judged.avoid && judged.avoid.length) { bad++; used.push.apply(used, judged.avoid); }
			if (e.kind === "chain" && judged && judged.all && judged.all.length) { holeMarks[e.line] = judged.all; }
		});
		const note = bad && typeof routeHoleFilters !== "undefined" ? routeHoleFilters.noteText(used) : "";
		return {
			status: "ok", kind: "scout", mode: mode, total: edges.length, gates: gates, holes: holes, edges: edges, legs: legs,
			lineIndexes: lineIndexes, scoutLineIDs: scoutLineIDs, tokens: theraRoute.tokens(edges),
			holeMarks: holeMarks, holeBad: bad, holeNote: note, wanderer: wanderer
		};
	},

	/** The route in steps: {type: "g" | "wh", n, from, to} for runs of gate / chain wormhole jumps, and
	{type: "hub", hub, in (edge into the hub), out (edge out of it)} for each visit to Thera or Turnur */
	tokens: function(edges) {
		const tokens = [];
		(edges || []).forEach(function(e) {
			const last = tokens[tokens.length - 1];
			if (e.kind === "wanderer") {	// holes from a Wanderer map: "wh" steps of their own, one per map
				if (last && last.type === "wh" && last.linkID === e.linkID) { last.n++; last.to = e.to; return; }
				tokens.push({ type: "wh", n: 1, from: e.from, to: e.to, linkID: e.linkID, mapName: e.mapName });
				return;
			}
			if (e.kind === "scout") {
				if (e.from === e.hub) {
					if (last && last.type === "hub" && last.hub === e.hub && !last.out) { last.out = e; return; }
					tokens.push({ type: "hub", hub: e.hub, in: null, out: e });
				} else {
					tokens.push({ type: "hub", hub: e.hub, in: e, out: null });
				}
				return;
			}
			const type = e.kind === "gate" ? "g" : "wh";
			if (last && last.type === type && last.linkID === undefined) { last.n++; last.to = e.to; return; }
			tokens.push({ type: type, n: 1, from: e.from, to: e.to });
		});
		return tokens;
	},

	/** Short breakdown, e.g. "2wh → 3g → Thera → 5g"; a Wanderer map's holes are "1wh(W)" */
	planText: function(plan) {
		if (!plan || !plan.tokens) { return ""; }
		return plan.tokens.map(function(t) {
			return t.type === "hub" ? theraRoute.HUBS[t.hub] : t.n + t.type + (t.linkID !== undefined ? "(W)" : "");
		}).join(" → ");
	},

	/** "7h left", "under 1h left", with ", EOL" under 4 hours */
	lifeText: function(link, now) {
		const h = theraRoute.hoursLeft(link, now);
		if (h === null) { return "life unknown"; }
		const text = h < 1 ? "under 1h left" : Math.floor(h) + "h left";
		return h < theraRoute.EOL_HOURS ? text + ", EOL" : text;
	},

	/** Hole facts for a tooltip: "N944, max capital, 7h left" */
	holeText: function(link, now) {
		const parts = [];
		if (link.wh_type) { parts.push(String(link.wh_type)); }
		parts.push(link.max_ship_size ? "max " + link.max_ship_size : "size unknown");
		parts.push(theraRoute.lifeText(link, now));
		return parts.join(", ");
	},

	/** Signature ID in the hub (out_signature) or in the far system (in_signature) */
	sigIn: function(link, systemID) {
		return String((theraRoute.toID(systemID) === theraRoute.hubOf(link) ? link.out_signature : link.in_signature) || "?");
	},

	/** The route in words, for a tooltip. name: function(systemID) -> system name; now: ms */
	planDetail: function(plan, destName, name, now) {
		if (!plan || !plan.tokens) { return ""; }
		const plural = function(n, word) { return n + " " + word + (n === 1 ? "" : "s"); };
		const steps = [];
		plan.tokens.forEach(function(t) {
			if (t.type === "g") { steps.push(plural(t.n, "gate jump") + " to " + name(t.to)); return; }
			if (t.type === "wh") { steps.push(plural(t.n, "wormhole jump") + " to " + name(t.to) + (t.linkID !== undefined ? " (Wanderer" + (t.mapName ? ": " + t.mapName : "") + ")" : "")); return; }
			const hub = theraRoute.HUBS[t.hub];
			if (t.in) {
				steps.push("in " + name(t.in.from) + " warp to " + theraRoute.sigIn(t.in.link, t.in.from) + " into " + hub
					+ " (" + theraRoute.holeText(t.in.link, now) + ")");
			}
			if (t.out) {
				steps.push("in " + hub + " warp to " + theraRoute.sigIn(t.out.link, t.hub) + " to " + name(t.out.to)
					+ " (" + theraRoute.holeText(t.out.link, now) + ")");
			}
		});
		// (where each hole comes from, once a route mixes sources or uses a Wanderer map: routeSources.viaText)
		const via = typeof routeSources !== "undefined" && routeSources.mixed(plan) ? routeSources.viaText(plan, name) : "";
		return theraRoute.planText(plan) + " (" + steps.join(", ") + ")" + (via ? " · " + via : "") + (plan.holeNote ? " · " + plan.holeNote : "");
	},

	/** The hub visits as one line with the signatures to warp to, e.g. "Rens SCG-400 → Thera KAN-600 → Perimeter".
	Plain text; escape it for HTML. */
	lineText: function(plan, name) {
		if (!plan || !plan.tokens) { return ""; }
		return plan.tokens.filter(function(t) { return t.type === "hub"; }).map(function(t) {
			const hub = theraRoute.HUBS[t.hub];
			const parts = [];
			if (t.in) { parts.push(name(t.in.from) + " " + theraRoute.sigIn(t.in.link, t.in.from)); }
			parts.push(t.out ? hub + " " + theraRoute.sigIn(t.out.link, t.hub) : hub);
			if (t.out) { parts.push(name(t.out.to)); }
			return parts.join(" → ");
		}).join(" · ");
	},

	/** Every jump of a plan for the route strip (favouritesRouteStrip.markers), in order:
	[{from, to, kind: "gate" | "wormhole" (the chain's, with lineIndex) | "scout", hubName, sig (to warp to, in sigSystemID),
	sigSystemID, hole ("Q063, max large, 10h left")}] */
	stripSteps: function(plan, now) {
		if (!plan || plan.kind !== "scout" || !Array.isArray(plan.edges)) { return null; }
		return plan.edges.map(function(e) {
			const step = { from: String(e.from), to: String(e.to), kind: e.kind === "gate" ? "gate" : e.kind === "scout" ? "scout" : "wormhole" };
			if (e.kind === "chain") { step.lineIndex = e.line; }
			if (e.kind !== "gate" && typeof routeSources !== "undefined") { step.source = routeSources.label(e); }
			if (e.kind === "wanderer") {
				const h = e.hole || {};
				step.sig = theraRoute.wandererSig(e);
				step.sigSystemID = String(e.from);
				step.hole = theraRoute.wandererHoleText(h);
				const judged = e.ref && e.ref.judged;
				if (judged && judged.all && judged.all.length && typeof routeHoleFilters !== "undefined") { step.warn = routeHoleFilters.marksText(judged.all); }
			}
			if (e.kind === "scout") {
				step.hubName = theraRoute.HUBS[e.hub];
				step.sig = theraRoute.sigIn(e.link, e.from);
				step.sigSystemID = String(e.from);
				step.hole = theraRoute.holeText(e.link, now);
			}
			return step;
		});
	},

	/** The signatures to warp to on a plan, in order: [{sig, where (system you warp in), to, hubName, into (true: into
	the hub), hole}], and for a Wanderer map's hole whose signature is known {sig, where, to, source ("Wanderer: ..."),
	hole}. name: function(systemID) -> system name */
	warpSigs: function(plan, name, now) {
		if (!plan || plan.kind !== "scout" || !Array.isArray(plan.edges)) { return []; }
		const out = [];
		plan.edges.forEach(function(e) {
			if (e.kind === "scout") {
				out.push({
					sig: theraRoute.sigIn(e.link, e.from), where: name(e.from), to: name(e.to), hubName: theraRoute.HUBS[e.hub],
					into: e.to === e.hub, hole: theraRoute.holeText(e.link, now)
				});
			} else if (e.kind === "wanderer") {
				const sig = theraRoute.wandererSig(e);
				if (sig) { out.push({ sig: sig, where: name(e.from), to: name(e.to), source: "Wanderer" + (e.mapName ? ": " + e.mapName : ""), hole: theraRoute.wandererHoleText(e.hole) }); }
			}
		});
		return out;
	},

	/** The signature to warp to for a Wanderer map's hole, on the side you jump from ("ABC-123"), or null */
	wandererSig: function(e) {
		const h = (e && e.hole) || {};
		const fromA = !e.ref || String(e.from) === String(e.ref.a);
		const sig = fromA ? h.sigA : h.sigB;
		return sig ? String(sig) : null;
	},

	/** A Wanderer map's hole for a tooltip: "H296, max L, EOL, critical mass" or "size unknown, life unknown" */
	wandererHoleText: function(hole) {
		const h = hole || {};
		const parts = [];
		if (h.type) { parts.push(String(h.type)); }
		parts.push(h.size ? "max " + h.size : "size unknown");
		if (h.eol) { parts.push("EOL"); } else if (h.unknownLife) { parts.push("life unknown"); }
		if (h.crit) { parts.push("critical mass"); } else if (h.mass === "destab") { parts.push("mass reduced"); }
		return parts.join(", ");
	},

	/** Whether a route through another source's holes beats another plan (the chain's own): the other has no route; or
	only this one avoids the holes the route filters flag; or, both alike, this one has fewer jumps (a tie keeps the
	chain's route) */
	better: function(other, scout) {
		if (!scout || scout.status !== "ok") { return false; }
		if (!other || other.status !== "ok") { return !other || other.status !== "here"; }
		const otherBad = (other.holeBad || 0) > 0, scoutBad = (scout.holeBad || 0) > 0;
		if (otherBad !== scoutBad) { return otherBad; }
		return scout.total < other.total;
	},

	/** The gate legs of a plan for "Set route in game" (the autopilot can't route through wormholes, so each gate
	stretch is set on its own), with what comes right before and after each: a hub visit or the chain's wormholes.
	@return [{index, count, from, to, path, after, before}], after/before: {hub: systemID} or {chain: true} or null */
	gateLegs: function(plan) {
		if (!plan || !plan.legs) { return []; }
		const tokens = plan.tokens || [];
		const gateTokens = [];
		tokens.forEach(function(t, i) { if (t.type === "g") { gateTokens.push(i); } });
		const around = function(t) { return !t ? null : t.type === "hub" ? { hub: t.hub } : t.type === "wh" ? { chain: true } : null; };
		return plan.legs.map(function(leg, index) {
			const pos = gateTokens[index];
			return {
				index: index, count: plan.legs.length, from: leg.from, to: leg.to, path: leg.path.slice(),
				after: pos === undefined ? null : around(tokens[pos - 1]), before: pos === undefined ? null : around(tokens[pos + 1])
			};
		});
	},

	/** Tooltip for the "Set destination in game" button of one gate leg */
	legTitle: function(leg, name) {
		const jumps = leg.path.length - 1;
		const parts = ["Set destination in game" + (leg.count > 1 ? ", leg " + (leg.index + 1) + " of " + leg.count : "") + ": " + name(leg.to)
			+ " as your in-game destination (" + jumps + " jump" + (jumps === 1 ? "" : "s") + " by gates from " + name(leg.from) + ")."];
		if (leg.after && leg.after.hub) {
			parts.push("Send it once you are " + (leg.after.hub === leg.from ? "in " : "out of " + theraRoute.HUBS[leg.after.hub] + " in ")
				+ name(leg.from) + ": the autopilot can't route through wormholes.");
		} else if (leg.after && leg.after.chain) {
			parts.push("Take the wormholes to " + name(leg.from) + " yourself.");
		}
		if (leg.before && leg.before.hub) {
			parts.push("Then take the " + (leg.before.hub === leg.to ? "wormhole" : theraRoute.HUBS[leg.before.hub] + " hole") + " in "
				+ name(leg.to) + " yourself" + (leg.index + 1 < leg.count ? " and send leg " + (leg.index + 2) + " after it." : "."));
		} else if (leg.before && leg.before.chain) {
			parts.push("Then take the wormholes from " + name(leg.to) + " yourself" + (leg.index + 1 < leg.count ? " and send leg " + (leg.index + 2) + " after them." : "."));
		}
		return parts.join(" ");
	}
};

if (typeof window !== "undefined" && typeof document !== "undefined" && typeof jQuery !== "undefined") {
	(function() {
		const tr = theraRoute;
		let ownLinks = [];          // EVE-Scout's list as routes use it (also when the chain tab shows EVE-Scout: its age is known)
		let lastFetch = 0, fetching = false;
		let ownOkAt = 0;            // when it last loaded (ms): an older list is not used (routeSources.STALE_MS)
		const cache = [];           // last searches: [{key, result}]

		function current() { return tr.settings(typeof options !== "undefined" ? options : null); }
		function gateMap() { return (tripwire.map && tripwire.map.shortest) || appData.map.shortest; }
		function systemName(id) { return ((tripwire.systems && tripwire.systems[id]) || appData.systems[id] || {}).name || String(id); }
		function redrawChain() { if (typeof chain !== "undefined" && chain && chain.data && chain.data.rawMap) { chain.redraw(); } }
		function avoidList() {
			const r = options.chain && options.chain.routeIgnore;
			if (!r || !r.enabled || !Array.isArray(r.systems)) { return null; }
			const list = {};
			r.systems.forEach(function(n) { if (n) { list[String(n).trim().toLowerCase()] = true; } });
			return list;
		}

		/** EVE-Scout's list as last loaded here (the server caches it for 5 minutes), or [] when that is too old or
		Settings > Routes use has EVE-Scout off */
		function links() {
			return tr.scoutLinks(ownLinks, ownOkAt, Date.now(), typeof routeSources === "undefined" || routeSources.useScout());
		}
		tr.links = links;

		/** Whether any route would use the data: Favourites with a route (every favourite on compact rows, else those
		with Route on), or saved destinations */
		function needed() {
			if (!tr.anyHub(current()) || (typeof routeSources !== "undefined" && !routeSources.useScout())) { return false; }
			// Compact Favourites rows route every favourite, so any favourite needs it then
			const favRoutes = typeof favouritesPanel !== "undefined" && favouritesPanel.enabled(options)
				&& favouritesPanel.routeTargets(options.favorites, favouritesPanel.settings(options), favouritesPanel.compact(options)).length;
			const dests = typeof routeDestinations !== "undefined" && routeDestinations.saved().length;
			return !!(favRoutes || dests);
		}

		/** Fetch the same cached list upstream's supplier reads (cached_third_party.php, cached 5 minutes on the
		server), only while routes need it (also when the chain tab fetches it too: here its age is known) */
		function refresh() {
			if (fetching || !needed() || Date.now() - lastFetch < tr.REFRESH_MS) { return; }
			fetching = true;
			$.ajax({ url: "cached_third_party.php?key=eve-scout-signatures", type: "GET", dataType: "JSON" }).done(function(data) {
				lastFetch = Date.now();
				if (Array.isArray(data)) { ownOkAt = Date.now(); }
				if (Array.isArray(data) && !_.isEqual(data, ownLinks)) { ownLinks = data; redrawChain(); }
			}).fail(function(xhr, status) {
				lastFetch = Date.now() - tr.REFRESH_MS + 60000;	// try again in a minute
				console.warn("Thera routes: could not load EVE-Scout connections: " + status);
			}).always(function() { fetching = false; });
		}
		tr.refresh = refresh;

		/** Whether routes may use EVE-Scout: a hub ticked under Routes through, and EVE-Scout on under Routes use */
		function scoutOn() { return tr.anyHub(current()) && (typeof routeSources === "undefined" || routeSources.useScout()); }

		/** The Tripwire time a chain connection's hole last changed (its signatures' modifiedTime), ms; 0 when unknown */
		function chainUpdated(lines) {
			return function(c) {
				const line = (lines || [])[c[3]];
				const wh = line && tripwire.client && tripwire.client.wormholes ? tripwire.client.wormholes[line[3]] : null;
				const sigs = (tripwire.client && tripwire.client.signatures) || {};
				if (!wh || typeof routeSources === "undefined") { return 0; }
				return Math.max(routeSources.timeMs((sigs[wh.initialID] || {}).modifiedTime), routeSources.timeMs((sigs[wh.secondaryID] || {}).modifiedTime));
			};
		}

		/** search() with a small cache: the chain map is redrawn often, the inputs rarely change.
		@param holeFilters routeHoleFilters context of the chain's lines (null: the filters are off, or no chain holes)
		@param lines the chain lines (for when a chain hole last changed) */
		/** The other sources' holes and how to judge every hole, for search / chainStates (no usable: null) */
		function inputs(holeFilters, lines) {
			const useScout = scoutOn();
			if (useScout && !lastFetch) { setTimeout(refresh, 0); }	// first route asked for: load the list now
			const now = Date.now();
			const all = useScout ? links() : [];
			const usable = useScout ? tr.usableLinks(all, current(), now) : [];
			const rejected = tr.rejectedPairs(all, usable);
			const extra = typeof routeSources !== "undefined" && routeSources.edges ? routeSources.edges() : [];
			if (!usable.length && !extra.length) { return null; }
			const filterSettings = typeof routeHoleFilters !== "undefined" ? routeHoleFilters.settings(options) : null;
			const oneWay = typeof routeHoleFilters !== "undefined" && routeHoleFilters.oneWay();
			return { now: now, usable: usable, extra: extra, rejected: rejected, filterSettings: filterSettings, oneWay: oneWay,
				chainJudge: holeFilters ? function(c) { return routeHoleFilters.entryFor(holeFilters, c); } : null,
				chainHole: holeFilters && typeof holeFilters.holeOf === "function" ? function(c) { return { unknownSize: !holeFilters.holeOf(c).size }; } : null,
				updated: chainUpdated(lines),
				judge: typeof routeSources !== "undefined" ? function(hole) { return routeSources.judge(hole, filterSettings, oneWay); } : null };
		}

		/** A cache key for a search (or chainStates) over these inputs */
		function inputsKey(inp, sources, safe, avoid, connections) {
			const chainJudge = inp.chainJudge, updated = inp.updated, now = inp.now;
			return JSON.stringify([sources.slice().sort(), safe || false, avoid ? Object.keys(avoid).sort() : 0,
				(connections || []).map(function(c) {
					const j = chainJudge ? chainJudge(c) : null;
					return c[0] + "-" + c[1] + "-" + c[3] + (j ? ":" + j.all.map(function(r) { return r.key; }).join(",") + "/" + j.avoid.length : "") + "@" + updated(c);
				}),
				inp.usable.map(function(l) { return l.id + ":" + l.in_system_id + ":" + l.out_system_id + ":" + l.updated_at + ":" + Math.floor((tr.hoursLeft(l, now) || 0)); }),
				Object.keys(inp.rejected || {}).sort(),
				typeof routeSources !== "undefined" && routeSources.edgesKey ? routeSources.edgesKey()
					: inp.extra.map(function(e) { return e.linkID + ":" + e.a + "-" + e.b + ":" + e.updated + ":" + JSON.stringify(e.hole); }),
				inp.filterSettings, inp.oneWay]);
		}

		function cachedSearch(sources, safe, connections, holeFilters, lines) {
			const inp = inputs(holeFilters, lines);
			if (!inp) { return null; }
			const now = inp.now, usable = inp.usable, extra = inp.extra, chainJudge = inp.chainJudge, updated = inp.updated;
			const avoid = avoidList();
			const key = inputsKey(inp, sources, safe, avoid, connections);
			const hit = cache.filter(function(c) { return c.key === key; })[0];
			if (hit) { return hit.result; }
			const result = tr.search({ sources: sources, gateMap: gateMap(), systems: appData.systems, safe: safe || false, ignore: avoid,
				connections: connections, links: usable, extra: extra, rejected: inp.rejected, chainJudge: chainJudge, chainHole: inp.chainHole, chainUpdated: updated, now: now, judge: inp.judge });
			cache.unshift({ key: key, result: result });
			cache.length = Math.min(cache.length, 6);
			return result;
		}

		/** Favourites panel: the chain's holes judged with a fresher copy's state from another source (chainStates), before
		the panel plans its chain-only routes with ctx.holeFilters (favouritesPanel.context calls this) */
		const freshCache = [];
		tr.freshenChain = function(ctx) {
			if (!ctx || !ctx.holeFilters || !(ctx.connections || []).length) { return; }
			const inp = inputs(ctx.holeFilters, ctx.lines);
			if (!inp) { return; }
			const key = inputsKey(inp, [], "chainStates", null, ctx.connections);
			let hit = freshCache.filter(function(c) { return c.key === key; })[0];
			if (!hit) {
				hit = { key: key, states: tr.chainStates({ connections: ctx.connections, links: inp.usable, extra: inp.extra, rejected: inp.rejected, chainJudge: inp.chainJudge, chainHole: inp.chainHole,
					chainUpdated: inp.updated, now: inp.now, judge: inp.judge }) };
				freshCache.unshift(hit);
				freshCache.length = Math.min(freshCache.length, 4);
			}
			tr.applyChainStates(ctx.holeFilters, hit.states);
		};

		// Favourites panel: a route through Thera/Turnur from the panel's origin (the selected system, else the tracked character), for one favourite and mode
		tr.favouriteScout = function(ctx, favID, mode) {
			if (!ctx || !ctx.start) { return null; }
			const result = cachedSearch([ctx.start], mode === "safe", ctx.connections, ctx.holeFilters, ctx.lines);
			return tr.plan(tr.pathTo(result, favID), mode);
		};

		// Destinations window: from any system on the chain (its wormholes aren't counted there), with the user's
		// K-space route selection as a rule for the gate legs (see destinationRule)
		if (typeof routeDestinations !== "undefined") {
			routeDestinations.scoutRoute = function(destinationID) {
				const sources = routeDestinations.lastChainSystems || [];
				if (!sources.length) { return null; }
				const rule = tr.destinationRule(options.chain && options.chain.routeSecurity);
				return tr.plan(tr.pathTo(cachedSearch(sources, rule, []), destinationID), rule || "shortest");
			};
			// EVE-Scout links drawn on the chain are left out of the exits while theraRoute routes them itself (or EVE-Scout is off)
			routeDestinations.scoutEnabled = function() { return tr.dropsScoutLines(); };
		}
		/** Whether routes through other sources than the chain are on: EVE-Scout (a hub ticked in Settings) or a linked
		Wanderer map with holes */
		tr.enabled = function() {
			return scoutOn() || (typeof routeSources !== "undefined" && routeSources.edges && routeSources.edges().length > 0);
		};
		/** Whether the EVE-Scout links drawn on the chain are left out of the chain's wormholes: theraRoute routes them
		(with its filters), or Settings > Routes use has EVE-Scout off */
		tr.dropsScoutLines = function() {
			return tr.dropsScout(current(), typeof routeSources === "undefined" || routeSources.useScout());
		};

		tr.name = systemName;

		// ---- Settings > Routes & Navigation ----

		function settingsRowHtml() {
			const ships = tr.SIZE_ORDER.map(function(s) {
				return "<option value='" + s + "'>" + tr.escape(tr.SHIP_LABELS[s]) + " (" + s + ")</option>";
			}).join("");
			const lives = tr.LIFE_CHOICES.map(function(h) {
				return "<option value='" + h + "'>" + (h === 0 ? "Use all" : h === tr.EOL_HOURS ? "Skip EOL (under 4h)" : "Skip under " + h + "h") + "</option>";
			}).join("");
			return "<tr id='theraRoute-row'><th>Routes through:</th><td>"
				+ "<div><label><input type='checkbox' id='theraRoute-thera' /> Thera</label> "
				+ "<label><input type='checkbox' id='theraRoute-turnur' /> Turnur</label></div>"
				+ "<div><label>Ship: <select id='theraRoute-ship'>" + ships + "</select></label></div>"
				+ "<div><label>Holes: <select id='theraRoute-life'>" + lives + "</select></label></div>"
				+ "<div class='theraRoute-hint'>EVE-Scout's connections, for Favourites and Destinations routes</div>"
				+ "</td></tr>";
		}

		function setupSettings() {
			// Under K-space route selection; takes effect on Save, Reset deletes the key (the defaults)
			forkSettings.register({
				section: "routes", order: 30, id: "theraRoute", type: "custom", rows: settingsRowHtml(), key: "theraRoute",
				keywords: "eve-scout turnur",
				load: function() {
					const s = current();
					$("#theraRoute-thera").prop("checked", s.thera);
					$("#theraRoute-turnur").prop("checked", s.turnur);
					$("#theraRoute-ship").val(s.shipSize);
					$("#theraRoute-life").val(String(s.minHours));
				},
				save: function(o) {
					const before = JSON.stringify(current());
					o.theraRoute = {
						thera: $("#theraRoute-thera").prop("checked"),
						turnur: $("#theraRoute-turnur").prop("checked"),
						shipSize: $("#theraRoute-ship").val(),
						minHours: Number($("#theraRoute-life").val())
					};
					if (JSON.stringify(current()) !== before) { setTimeout(function() { refresh(); redrawChain(); }, 0); }
				}
			});
		}

		$(function() {
			setupSettings();
			setTimeout(refresh, 1000);
			setInterval(refresh, 60000);
		});
	})();
}
