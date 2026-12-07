const chainGraph = {
	// Fork-owned: the "Graph (loops as rings)" chain map renderer (options.chain.renderer = "graph").
	// Every system is drawn once: the rows chain.nodes() marks as a loop (a system already on the chain) are merged into the
	// first node of their system, so the hole that closes the loop becomes an extra connection to it. Systems sit in layers
	// by holes from home (home at the top), each loop is shaded as a ring with a "Loop · N holes" chip, and hovering a
	// system on a loop lights its shortest way home. The renderer contract is the one in chain-map.js; the drawing follows
	// chain-map-renderer-base.js (same node markup in .node-wrapper, connection colours from the .temp CSS classes, the
	// drawConnection(ctx, node) hook the connection tags of size-tags.js and friends trace).
	// The pure graph logic (merge, layers, ordering, cycles, ways home, coordinates) is below and tested under mocha
	// (app/js-test/fork/chain-map-renderer-graph.test.js). Keep `const chainGraph` on the first line: the test helper only
	// turns the first `const` into a global.

	RENDERER: "graph",
	LABEL: "Graph (loops as rings)",
	H_GAP: 18,				// px between neighbouring nodes in a layer (times options.chain.nodeSpacing.x)
	V_GAP: 44,				// px between layers (times options.chain.nodeSpacing.y)
	ARC_ROOM: 26,			// extra px under a layer that has a connection within the layer (drawn as an arc below it)
	PARALLEL_OFFSET: 28,	// px between parallel holes joining the same two systems
	SWEEPS: 4,				// ordering passes
	ORDER_MAX_KIDS: 12,		// systems with more kids than this are not sifted (nor the homes of a component)
	ORDER_MAX_COSTS: 4000,	// at most this many layouts tried per component while ordering ...
	ORDER_MAX_MS: 50,		// ... and for at most this long
	HUES: [200, 35, 130, 285, 0, 170, 55, 320],	// loop tints, in order of the loops
	HOME_PATH_CLASS: "graph-home-path",			// CSS class giving the colour and width of the lit way home (canvas reads it)

	// ---- Pure logic (no DOM; tested under mocha) ----

	decode: function(s) {
		return String(s).replace(/&nbsp;/g, " ").replace(/&lt;/g, "<").replace(/&gt;/g, ">").replace(/&quot;/g, "\"")
			.replace(/&#0?39;|&#x27;/g, "'").replace(/&amp;/g, "&");
	},

	escape: function(s) {
		return String(s === undefined || s === null ? "" : s).replace(/[&<>"']/g, function(c) {
			return { "&": "&amp;", "<": "&lt;", ">": "&gt;", "\"": "&quot;", "'": "&#39;" }[c];
		});
	},

	/** The classes of a chain node's markup (the outer div.node) */
	classesOf: function(markup) {
		const m = /class=['"]node\b([^'"]*)['"]/.exec(String(markup || ""));
		return m ? m[1].split(/\s+/).filter(function(c) { return !!c; }) : [];
	},

	/** The hole name a node shows (its nodeType line) as plain text, "" for none */
	nameOf: function(markup) {
		const m = /<h4 class=['"]nodeType['"]>([\s\S]*?)<\/h4>/.exec(String(markup || ""));
		if (!m) { return ""; }
		return chainGraph.decode(m[1].replace(/<[^>]*>/g, "")).replace(/\s+/g, " ").trim();
	},

	/** A hole's two signatures as a row shows it. near: the one in the parent's system (the fork's hole naming puts the
	name of the hole into a system on the signature in the system before it, so near.name is what the node shows); far:
	the one in the row's own system. sides (optional, from tripwire.client): [{ systemID, id, name }] of both signatures,
	for the far side (with signatureID and type when known, for Settings > Chain Map's node reference).
	@return { near: { id, name, signatureID, type }, far: { id, name, signatureID, type }, type: what the row's type line
	shows (e.g. K162) } */
	sidesOf: function(row, markup, parentSystemID, sides) {
		const path = row && Array.isArray(row.pathHome) ? row.pathHome : null;
		const child = path && path.length ? path[path.length - 1] : null;
		const own = row && row.c && row.c[0] ? row.c[0].systemID : null;
		const fromRow = !!(child && !child.path && child.systemID == own);
		const attr = /data-inSigid=['"]([^'"]*)['"]/i.exec(String(markup || ""));
		const type = chainGraph.nameOf(markup);
		const near = { id: fromRow && child.sigIndex !== undefined ? child.sigIndex : (attr ? attr[1] : null), name: fromRow ? String(child.name || "").trim() : "",
			signatureID: fromRow && child.signatureID ? child.signatureID : null, type: fromRow && child.type ? child.type : null };
		const far = { id: null, name: "", signatureID: null, type: null };
		const base = function(s) { return String(s === undefined || s === null ? "" : s).split("|")[0]; };
		(sides || []).forEach(function(s) {
			if (!s) { return; }
			const name = String(s.name || "").trim(), id = s.id === undefined ? null : s.id;
			const side = base(s.systemID) === base(own) ? far : base(s.systemID) === base(parentSystemID) ? near : null;
			if (!side) { return; }
			side.name = name;
			if (id !== null || side === far) { side.id = id; }
			if (s.signatureID) { side.signatureID = s.signatureID; }
			if (s.type) { side.type = s.type; }
		});
		return { near: near, far: far, type: type };
	},

	/** Point a hole the way it was named: from the system whose signature carries the name into the other one (a hole
	named on the far side only is turned round). A hole named on neither side keeps the way chain.nodes() found it and
	goes by its type. Sets edge.from/to, name, sig (the signature giving the name), named, reversed. */
	orient: function(e) {
		const h = e.hole || { near: { id: null, name: "" }, far: { id: null, name: "" }, type: "" };
		e.reversed = false;
		e.named = true;
		if (h.near.name) { e.name = h.near.name; e.sig = h.near; }
		else if (h.far.name) { const f = e.from; e.from = e.to; e.to = f; e.reversed = true; e.name = h.far.name; e.sig = h.far; }
		else { e.name = h.type; e.sig = h.near; e.named = false; }
		return e;
	},

	/** Whether a row stands for a real system that may be merged with another row of the same system: a known (numeric)
	system, not a calculated gate route, an EVE-Scout (third-party) node or another feature's synthetic node */
	mergeable: function(id, systemID, classes, markup) {
		if (!/^\d+$/.test(String(systemID))) { return false; }	// unknown far sides are "<index>|<random>"
		if (String(id).indexOf("dest-") === 0) { return false; }
		const skip = ["calc", "third-party", "destination-node"];
		if (classes.some(function(c) { return skip.indexOf(c) >= 0; })) { return false; }
		return String(markup || "").indexOf("destination-node") < 0;
	},

	/** Build the graph from chain.nodes() output: map.rows (c[0] = {v, f, systemID}, c[1] = {v: parent id}) and
	lines ([childId, parentId, modifiers, holeId]). Rows are in breadth-first order from the root(s); the first row of a
	system becomes its node, later rows of that system (chain.nodes' loop rows) are merged into it and their hole becomes
	an extra edge. Every edge is then pointed the way its hole is named (orient).
	A row of a system that is another chain's home (root) is not merged (chain.nodes() draws it as a normal node).
	@return { nodes: [node], byId, edges: [edge], extras: [edge], merged: how many rows were merged into another }
	node: { id, parent (row tree), systemID, markup, classes, line, children (row tree), index }
	edge: { id (the row), from, to, kind: "tree" | "extra" (row tree or merged loop row), line, holeId, markup (the
	row's), hole (sidesOf), name, sig, named, reversed }
	@param holeSides optional function(holeId) -> [{ systemID, id, name }] of the hole's two signatures */
	build: function(map, lines, holeSides) {
		const rows = (map && map.rows) || [];
		const lineByChild = {};
		(lines || []).forEach(function(l) { if (l && lineByChild[l[0]] === undefined) { lineByChild[l[0]] = l; } });
		const nodes = [], byId = {}, firstBySystem = {}, alias = {}, edges = [], extras = [];
		let merged = 0;
		rows.forEach(function(row) {
			if (!row || !row.c || !row.c[0]) { return; }
			const cell = row.c[0], id = cell.v;
			if (id === undefined || id === null || byId[id] || alias[id] !== undefined) { return; }
			let parent = row.c[1] ? row.c[1].v : null;
			if (parent === undefined) { parent = null; }
			const viaLoop = parent !== null && alias[parent] !== undefined;
			if (viaLoop) { parent = alias[parent]; }
			if (parent !== null && !byId[parent]) { return; }	// parent not drawn (dropped row): drop its children too
			const markup = typeof cell.f === "string" ? cell.f : "";
			const classes = chainGraph.classesOf(markup);
			const systemID = cell.systemID;
			const canMerge = chainGraph.mergeable(id, systemID, classes, markup);
			const line = lineByChild[id] || [id, parent, [], null];
			const holeId = line[3] === undefined ? null : line[3];
			const hole = parent === null ? null :
				chainGraph.sidesOf(row, markup, byId[parent].systemID, holeSides && holeId !== null ? holeSides(holeId) : null);
			// A system that is the home of another chain on the map (a tab of several systems, the k-space overview) is
			// not merged into: chain.nodes() never marks those rows as loops, so they are drawn as they are
			const first = firstBySystem[String(systemID)];
			const intoOtherRoot = !!(first && first.parent === null && parent !== null && String(first.root) !== String(byId[parent].root));
			if (parent !== null && canMerge && first && !intoOtherRoot) {
				// A loop: this system is on the map already. Its hole becomes an extra edge to that node.
				const target = first;
				alias[id] = target.id;
				merged++;
				if (String(parent) !== String(target.id)) {
					const extra = chainGraph.orient({ id: id, from: parent, to: target.id, kind: "extra", line: line, holeId: holeId, markup: markup, hole: hole });
					extras.push(extra);
					edges.push(extra);
				}
				return;
			}
			if (viaLoop && classes.indexOf("calc") >= 0) {
				// A gate route hanging off a merged loop row: drop it when the node already has one to the same system
				const twin = byId[parent].children.filter(function(c) { return c.systemID == systemID && c.classes.indexOf("calc") >= 0; })[0];
				if (twin) { alias[id] = twin.id; merged++; return; }
			}
			const node = { id: id, parent: parent, root: parent === null ? id : byId[parent].root, systemID: systemID, markup: markup, classes: classes, name: "",
				alsoNames: [], alsoEdges: [], line: line, children: [], index: nodes.length };
			nodes.push(node);
			byId[id] = node;
			if (parent !== null) {
				byId[parent].children.push(node);
				edges.push(chainGraph.orient({ id: id, from: parent, to: id, kind: "tree", line: line, holeId: holeId, markup: markup, hole: hole }));
			}
			if (canMerge && (!first || intoOtherRoot)) { firstBySystem[String(systemID)] = node; }
		});
		return { nodes: nodes, byId: byId, edges: edges, extras: extras, merged: merged };
	},

	/** Which systems are shown, the tree they hang in, the connected parts (each drawn as its own map), the loops and the
	ways home.
	Shown: what is reachable from the home system(s) over the holes, without going on past a collapsed system (a collapsed
	system itself is always shown, whichever way the hole into it is named); a hole leaving a collapsed system is not
	drawn, except the one it hangs from.
	Tree: each system hangs from the system before it by the hole names (breadth first from home, following each hole
	the way it is named), so a system reached by two named holes ("DEA" and "AAABCA") is the one with the "also" name.
	A system reached only against a hole's name hangs from the first shown system it has a hole to.
	Layer (node.depth) = holes from home in that tree. Every shown hole that is not in the tree closes a loop.
	Ways home: through each of the system's holes, the fewest jumps home not passing the system itself.
	@param collapsed system IDs whose systems beyond them are hidden
	@param opts { stubs: keep a collapsed system's direct neighbours (node.stub), with only the hole to it, as the tree
	layouts build them and hide them (display: none), ownRoot: ways home only within the system's own home's tree and
	the holes between its systems (the tree layouts draw each home as its own map, without the holes joining two) }
	@return graph with: visible, visibleEdges, components: [{ roots, nodes, edges, cycles, layers }]; per node hidden,
	collapsed, depth, homeEdge / homeParent (tree), kids, name (the hole it hangs from), alsoEdges / alsoNames (the other
	holes into it), cycles, dist (fewest jumps home), waysHome [{ via, jumps }] (shortest first), wayHome [edge] */
	analyse: function(graph, collapsed, opts) {
		const keepStubs = !!(opts && opts.stubs), ownRoot = !!(opts && opts.ownRoot);
		const collapsedIds = (collapsed || []).map(function(s) { return String(s); });
		const byId = graph.byId;
		const incident = {};
		graph.nodes.forEach(function(n) {
			n.hidden = true; n.collapsed = collapsedIds.indexOf(String(n.systemID)) >= 0;
			n.depth = undefined; n.homeEdge = null; n.homeParent = null; n.kids = []; n.cycles = []; n.waysHome = []; n.wayHome = [];
			n.alsoEdges = []; n.alsoNames = []; n.dist = undefined; n.name = ""; n.stub = false;
			incident[n.id] = [];
		});
		graph.edges.forEach(function(e) { incident[e.from].push(e); incident[e.to].push(e); });
		const other = function(e, n) { return byId[String(e.from) === String(n.id) ? e.to : e.from]; };
		// From a shown system over a hole (either way): a collapsed system is entered like any other, only not gone past
		const step = function(u, e) {
			return u.collapsed ? null : other(e, u);
		};
		const reached = [];
		const reach = function(v, u, e) {
			v.hidden = false; v.depth = u ? u.depth + 1 : 0; v.homeEdge = e || null; v.homeParent = u || null;
			if (u) { u.kids.push(v); }
			reached.push(v);
		};
		graph.nodes.forEach(function(n) { if (n.parent === null) { reach(n, null, null); } });
		let head = 0;
		const forward = function() {
			while (head < reached.length) {
				const u = reached[head++];
				incident[u.id].forEach(function(e) {
					if (String(e.from) !== String(u.id)) { return; }
					const v = step(u, e);
					if (v && v.hidden) { reach(v, u, e); }
				});
			}
		};
		forward();
		for (;;) {	// systems reached only against a hole's name
			let found = null;
			for (let i = 0; i < reached.length && !found; i++) {
				const u = reached[i];
				for (let j = 0; j < incident[u.id].length; j++) {
					const e = incident[u.id][j], v = step(u, e);
					if (v && v.hidden) { found = [v, u, e]; break; }
				}
			}
			if (!found) { break; }
			reach(found[0], found[1], found[2]);
			forward();
		}
		if (keepStubs) {	// a collapsed system's direct neighbours, which the tree layouts build and hide themselves
			reached.slice().forEach(function(u) {
				if (!u.collapsed) { return; }
				incident[u.id].forEach(function(e) {
					const v = other(e, u);
					if (v.hidden) { reach(v, u, e); v.stub = true; }
				});
			});
		}
		const visible = graph.nodes.filter(function(n) { return !n.hidden; });
		visible.forEach(function(n) { n.kids.sort(function(a, b) { return a.index - b.index; }); });
		// Chain modifiers (EOL, critical ... on every hole beyond one, as chain.nodes() marks them "<m>-chain"), along the
		// tree drawn here rather than the rows' own paths. reached has every system after the one it hangs from.
		reached.forEach(function(n) {
			n.chainMods = [];
			if (!n.homeEdge) { return; }
			const own = chainGraph.ownMods(n.homeEdge);
			n.chainMods = own.concat(n.homeParent.chainMods.filter(function(m) { return own.indexOf(m) < 0; }));
		});
		// A hole leaving a collapsed system is not drawn, unless it is the one the system hangs from
		const edges = graph.edges.filter(function(e) {
			const a = byId[e.from], b = byId[e.to];
			if (a.hidden || b.hidden) { return false; }
			if ((a.stub || b.stub) && a.homeEdge !== e && b.homeEdge !== e) { return false; }	// only a stub's own hole
			return !a.collapsed || a.homeEdge === e || b.homeEdge === e;
		});
		edges.forEach(function(e) {
			const own = chainGraph.ownMods(e);
			const tail = byId[e.to].homeEdge === e ? byId[e.to] : byId[e.from].homeEdge === e ? byId[e.from] : null;
			// a hole closing a loop: beyond the end nearer home (the one it is reached from going out)
			const near = byId[e.from].depth <= byId[e.to].depth ? byId[e.from] : byId[e.to];
			const chainMods = tail ? tail.chainMods : own.concat(near.chainMods.filter(function(m) { return own.indexOf(m) < 0; }));
			e.mods = own.concat(chainMods.map(function(m) { return m + "-chain"; })).concat(chainGraph.otherMods(e));
		});

		// Connected parts, in order of their first home
		const up = {};
		const find = function(id) { id = String(id); while (up[id] !== id) { up[id] = up[up[id]]; id = up[id]; } return id; };
		visible.forEach(function(n) { up[String(n.id)] = String(n.id); });
		edges.forEach(function(e) { const a = find(e.from), b = find(e.to); if (a !== b) { up[b] = a; } });
		const components = [], compOf = {};
		visible.forEach(function(n) {
			if (n.parent !== null) { return; }
			const k = find(n.id);
			if (compOf[k] === undefined) { compOf[k] = components.length; components.push({ roots: [], nodes: [], edges: [], cycles: [], layers: [] }); }
		});
		visible.forEach(function(n) {
			const comp = components[compOf[find(n.id)]];
			comp.nodes.push(n);
			if (n.parent === null) { comp.roots.push(n); }
		});
		edges.forEach(function(e) { components[compOf[find(e.from)]].edges.push(e); });

		components.forEach(function(comp) {
			comp.nodes.forEach(function(n) {
				while (comp.layers.length <= n.depth) { comp.layers.push([]); }
				comp.layers[n.depth].push(n);
				n.name = n.homeEdge ? n.homeEdge.name || "" : "";
			});
			// Neighbours, each system's tree hole first (ties go the way the tree goes)
			const adj = {};
			comp.nodes.forEach(function(n) { adj[n.id] = n.homeEdge ? [{ edge: n.homeEdge, other: n.homeParent }] : []; });
			const rootOf = function(n) { while (n.homeParent) { n = n.homeParent; } return n; };
			comp.edges.forEach(function(e) {
				const a = byId[e.from], b = byId[e.to];
				if (ownRoot && rootOf(a) !== rootOf(b)) { return; }	// a hole between two homes' maps
				if (a.homeEdge !== e) { adj[a.id].push({ edge: e, other: b }); }
				if (b.homeEdge !== e) { adj[b.id].push({ edge: e, other: a }); }
			});
			// Every hole not in the tree: an "also" name on the system it leads into, and the loop it closes
			comp.edges.forEach(function(e) {
				const a = byId[e.to], b = byId[e.from];
				if (a.homeEdge === e || b.homeEdge === e) { return; }
				a.alsoEdges.push(e);
				if (e.name && a.alsoNames.indexOf(e.name) < 0) { a.alsoNames.push(e.name); }
				const cycle = chainGraph.cycleFor(e, a, b);
				if (cycle) {
					cycle.index = comp.cycles.length;
					comp.cycles.push(cycle);
					cycle.nodes.forEach(function(n) { n.cycles.push(cycle); });
				}
			});
			// Fewest jumps home (optionally not through one system)
			const distances = function(skip) {
				const d = {};
				let queue = comp.roots.filter(function(r) { return r !== skip; });
				queue.forEach(function(r) { d[r.id] = 0; });
				while (queue.length) {
					const next = [];
					queue.forEach(function(u) {
						adj[u.id].forEach(function(a) {
							if (a.other === skip || d[a.other.id] !== undefined) { return; }
							d[a.other.id] = d[u.id] + 1;
							next.push(a.other);
						});
					});
					queue = next;
				}
				return d;
			};
			const dist = distances(null);
			comp.nodes.forEach(function(n) { n.dist = dist[n.id]; });
			comp.nodes.forEach(function(n) {
				if (n.parent === null) { return; }
				const without = distances(n);
				const ways = [];
				adj[n.id].forEach(function(a) {
					const d = without[a.other.id];
					if (d === undefined) { return; }
					const via = a.edge.name || "?", jumps = d + 1;
					if (!ways.some(function(w) { return w.via === via && w.jumps === jumps; })) { ways.push({ via: via, jumps: jumps, edge: a.edge, next: a.other, i: ways.length }); }
				});
				ways.sort(function(x, y) { return x.jumps - y.jumps || x.i - y.i; });
				if (ways.length) {
					const path = [ways[0].edge];
					let m = ways[0].next;
					for (let guard = 0; m.dist > 0 && guard < 10000; guard++) {
						const step = adj[m.id].filter(function(a) { return a.other.dist === m.dist - 1; })[0];
						if (!step) { break; }
						path.push(step.edge);
						m = step.other;
					}
					n.wayHome = path;
				}
				n.waysHome = ways.map(function(w) { return { via: w.via, jumps: w.jumps }; });
			});
		});
		graph.visible = visible;
		graph.visibleEdges = edges;
		graph.components = components;
		return graph;
	},

	/** The loop a hole closes: from end a up the tree to where the two ends meet (lca), down to end b, and the hole back
	to a. null when the two ends have no system in common up the tree (two home systems' chains meeting). */
	cycleFor: function(edge, a, b) {
		const up = function(n) { const path = [n]; while (n.homeParent) { n = n.homeParent; path.push(n); } return path; };
		const pa = up(a), pb = up(b);
		const inB = {};
		pb.forEach(function(n, i) { inB[n.id] = i; });
		let ia = -1;
		for (let i = 0; i < pa.length; i++) { if (inB[pa[i].id] !== undefined) { ia = i; break; } }
		if (ia < 0) { return null; }
		const lca = pa[ia], ib = inB[lca.id];
		const ring = pa.slice(0, ia + 1).concat(pb.slice(0, ib).reverse());	// a ... lca ... b
		const ringEdges = [];
		for (let i = 0; i < ia; i++) { ringEdges.push(pa[i].homeEdge); }
		for (let i = ib - 1; i >= 0; i--) { ringEdges.push(pb[i].homeEdge); }
		ringEdges.push(edge);	// b back to a
		return { edge: edge, nodes: ring, edges: ringEdges, lca: lca, lcaIndex: ia, holes: ringEdges.length };
	},

	/** "Home via DEA: 3 jumps · via AAABCA: 6 jumps", or "" when there is only one way */
	waysHomeText: function(ways) {
		if (!ways || ways.length < 2) { return ""; }
		return ways.map(function(w, i) { return (i === 0 ? "Home via " : "via ") + w.via + ": " + w.jumps + (w.jumps === 1 ? " jump" : " jumps"); }).join(" · ");
	},

	/** Order the systems within the layers and give them x positions. Each system's children (on the ways home) sit under
	it as a group, so those holes never cross; only the order within a group changes. Sifting, a few sweeps top-down: each
	child that has a loop hole leaving its group is tried at every place in its group and stays where the drawing has the
	fewest crossings, then the shortest loop holes. Deterministic: a move must be strictly better, so ties keep row order.
	@param comp a component from analyse() @param widthOf function(node) -> px @param gap px between neighbours
	Sets node.x (root at 0) and comp.order (layers of nodes, left to right); returns the crossings of the order kept */
	order: function(comp, widthOf, gap, sweeps) {
		const virtual = { id: "__root", kids: comp.roots.slice(), depth: -1 };
		const home = {};
		comp.nodes.forEach(function(n) { if (n.homeEdge) { home[n.id] = n.homeEdge; } });
		const extras = comp.edges.filter(function(e) { return home[e.to] !== e && home[e.from] !== e; });
		const byId = {};
		comp.nodes.forEach(function(n) { byId[n.id] = n; });
		// A budget: past it the order found so far is kept (big tabs of many homes, e.g. the k-space overview)
		const started = Date.now();
		let calls = 0;
		const spent = function() { return calls >= chainGraph.ORDER_MAX_COSTS || Date.now() - started > chainGraph.ORDER_MAX_MS; };
		const cost = function() {
			calls++;
			chainGraph.place(virtual, widthOf, gap);
			const length = extras.reduce(function(s, e) { return s + Math.abs(byId[e.from].x - byId[e.to].x); }, 0);
			const crossings = chainGraph.crossings(comp);
			return { crossings: crossings, value: crossings * 1e6 + length };
		};
		let best = cost();
		if (extras.length) {
			// The groups worth sifting: children whose subtree holds one end of a loop hole whose other end is outside it
			const ends = {};
			extras.forEach(function(e) { ends[e.from] = true; ends[e.to] = true; });
			const subtree = function(n, into) { into.push(n.id); n.kids.forEach(function(k) { subtree(k, into); }); return into; };
			// Which kids hold one end of a loop hole whose other end is outside their subtree (worked out once: moving
			// kids around does not change what is under them)
			const movableKids = new Set();
			// The homes themselves (the virtual root's kids) are not sifted, nor a system with many kids
			const groups = [];
			const collect = function(n) {
				if (n !== virtual && n.kids.length > 1 && n.kids.length <= chainGraph.ORDER_MAX_KIDS) { groups.push(n); }
				n.kids.forEach(collect);
			};
			collect(virtual);
			groups.forEach(function(g) {
				g.kids.forEach(function(k) {
					const ids = new Set(subtree(k, []).map(String));
					if (extras.some(function(e) { return ids.has(String(e.from)) !== ids.has(String(e.to)); })) { movableKids.add(k); }
				});
			});
			const movable = function(k) { return movableKids.has(k); };
			for (let sweep = 0; sweep < (sweeps === undefined ? chainGraph.SWEEPS : sweeps); sweep++) {
				let improved = false;
				groups.forEach(function(g) {
					g.kids.slice().forEach(function(k) {
						if (!movable(k) || spent()) { return; }
						const from = g.kids.indexOf(k);
						let bestAt = from;
						for (let at = 0; at < g.kids.length && !spent(); at++) {
							if (at === from) { continue; }
							const rest = g.kids.filter(function(x) { return x !== k; });
							const saved = g.kids;
							g.kids = rest.slice(0, at).concat([k], rest.slice(at));
							const c = cost();
							if (c.value < best.value - 1e-6) { best = c; bestAt = at; }
							g.kids = saved;
						}
						if (bestAt !== from) {
							const rest = g.kids.filter(function(x) { return x !== k; });
							g.kids = rest.slice(0, bestAt).concat([k], rest.slice(bestAt));
							improved = true;
						}
					});
				});
				if (!improved || spent()) { break; }
			}
		}
		comp.roots = virtual.kids.slice();
		best = cost();
		comp.order = comp.layers.map(function(layer) { return layer.slice().sort(function(a, b) { return a.x - b.x || a.index - b.index; }); });
		return best.crossings;
	},

	/** Tidy tree placement with subtree contours: children centred under their parent, neighbouring subtrees as close as
	their widest layers allow. Sets node.x for every node under root (root at 0, its depth -1 if virtual). */
	place: function(root, widthOf, gap) {
		const layout = function(n) {
			const w = n.id === "__root" ? 0 : widthOf(n);
			if (!n.kids.length) { n.rel = 0; return { l: [-w / 2], r: [w / 2] }; }
			const contours = n.kids.map(layout);
			const offsets = [0];
			let left = contours[0].l.slice(), right = contours[0].r.slice();
			for (let i = 1; i < contours.length; i++) {
				const c = contours[i];
				let shift = -Infinity;
				for (let d = 0; d < Math.min(right.length, c.l.length); d++) { shift = Math.max(shift, right[d] - c.l[d] + gap); }
				offsets.push(shift);
				for (let d = 0; d < c.l.length; d++) {
					if (d < left.length) { left[d] = Math.min(left[d], c.l[d] + shift); right[d] = Math.max(right[d], c.r[d] + shift); }
					else { left.push(c.l[d] + shift); right.push(c.r[d] + shift); }
				}
			}
			const mid = (offsets[0] + offsets[offsets.length - 1]) / 2;
			n.kids.forEach(function(k, i) { k.rel = offsets[i] - mid; });
			return { l: [-w / 2].concat(left.map(function(x) { return x - mid; })), r: [w / 2].concat(right.map(function(x) { return x - mid; })) };
		};
		layout(root);
		const absolute = function(n, x) { n.x = x; n.kids.forEach(function(k) { absolute(k, x + k.rel); }); };
		absolute(root, 0);
	},

	/** Crossings of the drawn order: pairs of holes between the same two layers that cross, plus, for a hole within one
	layer (drawn as an arc under it), every system it passes under */
	crossings: function(comp) {
		const byId = {};
		comp.nodes.forEach(function(n) { byId[n.id] = n; });
		const between = {};
		let count = 0;
		comp.edges.forEach(function(e) {
			const a = byId[e.from], b = byId[e.to];
			if (!a || !b) { return; }
			if (a.depth === b.depth) {
				const lo = Math.min(a.x, b.x), hi = Math.max(a.x, b.x);
				count += comp.layers[a.depth].filter(function(n) { return n.x > lo && n.x < hi; }).length;
				return;
			}
			const top = a.depth < b.depth ? a : b, bottom = top === a ? b : a;
			(between[top.depth] = between[top.depth] || []).push([top.x, bottom.x]);
		});
		Object.keys(between).forEach(function(d) {
			const list = between[d];
			for (let i = 0; i < list.length; i++) {
				for (let j = i + 1; j < list.length; j++) {
					if ((list[i][0] - list[j][0]) * (list[i][1] - list[j][1]) < 0) { count++; }
				}
			}
		});
		return count;
	},

	/** y of each layer: centres, so neighbouring layers' tallest nodes are vGap apart (plus room for arcs under a layer) */
	layerYs: function(comp, heightOf, vGap, arcRoom) {
		const heights = comp.layers.map(function(layer) { return Math.max.apply(null, [0].concat(layer.map(heightOf))); });
		const arcs = comp.layers.map(function() { return false; });
		const byId = {};
		comp.nodes.forEach(function(n) { byId[n.id] = n; });
		comp.edges.forEach(function(e) { if (byId[e.from].depth === byId[e.to].depth) { arcs[byId[e.from].depth] = true; } });
		const ys = [0];
		for (let d = 1; d < heights.length; d++) {
			ys.push(ys[d - 1] + heights[d - 1] / 2 + heights[d] / 2 + vGap + (arcs[d - 1] ? arcRoom : 0));
		}
		return ys;
	},

	/** Spread holes joining the same two systems: edge.offset (px), 0 for a single hole */
	parallelOffsets: function(edges, spacing) {
		const groups = {};
		edges.forEach(function(e) {
			const key = [String(e.from), String(e.to)].sort().join("~");
			(groups[key] = groups[key] || []).push(e);
		});
		Object.keys(groups).forEach(function(key) {
			const list = groups[key];
			list.forEach(function(e, i) { e.offset = list.length > 1 ? (i - (list.length - 1) / 2) * spacing : 0; });
		});
	},

	/** The bezier of a connection from p0 to p3 (the child end to the parent end): a vertical S between layers, an arc
	under the layer within one; offset spreads parallel holes. { c1, c2 } */
	curve: function(p0, p3, offset) {
		offset = offset || 0;
		if (Math.abs(p0.y - p3.y) < 1) {
			const dx = p3.x - p0.x, bow = 30 + Math.min(40, Math.abs(dx) * 0.12) + Math.abs(offset);
			return { c1: { x: p0.x + dx * 0.1, y: p0.y + bow }, c2: { x: p3.x - dx * 0.1, y: p3.y + bow } };
		}
		// parallel holes: control points pushed sideways from the line between the ends, the same way whichever end is first
		const top = p0.y < p3.y ? p0 : p3, bottom = top === p0 ? p3 : p0;
		const dx = bottom.x - top.x, dy = bottom.y - top.y, len = Math.sqrt(dx * dx + dy * dy) || 1;
		const n = { x: dy / len * offset, y: -dx / len * offset };
		const midY = (p0.y + p3.y) / 2;
		return { c1: { x: p0.x + n.x, y: midY + n.y }, c2: { x: p3.x + n.x, y: midY + n.y } };
	},

	cubicPoint: function(p0, c1, c2, p3, t) {
		const u = 1 - t, a = u * u * u, b = 3 * u * u * t, c = 3 * u * t * t, d = t * t * t;
		return { x: a * p0.x + b * c1.x + c * c2.x + d * p3.x, y: a * p0.y + b * c1.y + c * c2.y + d * p3.y };
	},

	/** Points along a loop's ring (its holes' curves, in ring order) */
	ringPoints: function(cycle, steps) {
		steps = steps || 10;
		const points = [];
		const n = cycle.nodes.length;
		cycle.edges.forEach(function(e, i) {
			const from = cycle.nodes[i], to = cycle.nodes[(i + 1) % n];
			const child = e.to === from.id ? from : to, parent = child === from ? to : from;
			const c = chainGraph.curve(child.pos, parent.pos, e.offset);
			for (let s = 0; s < steps; s++) {
				const t = child === from ? s / steps : 1 - s / steps;
				points.push(chainGraph.cubicPoint(child.pos, c.c1, c.c2, parent.pos, t));
			}
		});
		return points;
	},

	/** Area centroid of a polygon (mean of the points when it has no area) */
	centroid: function(points) {
		let a = 0, cx = 0, cy = 0;
		for (let i = 0; i < points.length; i++) {
			const p = points[i], q = points[(i + 1) % points.length], f = p.x * q.y - q.x * p.y;
			a += f; cx += (p.x + q.x) * f; cy += (p.y + q.y) * f;
		}
		if (Math.abs(a) < 1e-6) {
			const n = points.length || 1;
			return { x: points.reduce(function(s, p) { return s + p.x; }, 0) / n, y: points.reduce(function(s, p) { return s + p.y; }, 0) / n };
		}
		return { x: cx / (3 * a), y: cy / (3 * a) };
	},

	overlaps: function(a, b) { return a.x0 < b.x1 && b.x0 < a.x1 && a.y0 < b.y1 && b.y0 < a.y1; },

	/** Where to put a loop's chip (w x h): its ring's centroid, or the nearest spot around it clear of the boxes (nodes,
	connection tags and the chips placed before) */
	chipSpot: function(center, w, h, boxes) {
		const steps = [];
		for (let dx = -4; dx <= 4; dx++) {
			for (let dy = -4; dy <= 4; dy++) { steps.push({ x: dx * w * 0.5, y: dy * (h + 4), d: Math.pow(dx * w * 0.5, 2) + Math.pow(dy * (h + 4), 2) }); }
		}
		steps.sort(function(a, b) { return a.d - b.d || a.y - b.y || a.x - b.x; });
		for (let i = 0; i < steps.length; i++) {
			const x = center.x + steps[i].x, y = center.y + steps[i].y;
			const r = { x0: x - w / 2, y0: y - h / 2, x1: x + w / 2, y1: y + h / 2 };
			if (!boxes.some(function(b) { return chainGraph.overlaps(r, b); })) { return { x: x, y: y }; }
		}
		return { x: center.x, y: center.y };
	},

	/** Boxes around the middle of each connection, where the connection tags (size, preserve mass, rolling) go */
	tagBoxes: function(graph, edges) {
		return (edges || []).map(function(e) {
			const a = graph.byId[e.to].pos, b = graph.byId[e.from].pos, c = chainGraph.curve(a, b, e.offset);
			const m = chainGraph.cubicPoint(a, c.c1, c.c2, b, 0.5);
			return { x0: m.x - 14, y0: m.y - 9, x1: m.x + 14, y1: m.y + 9 };
		});
	},

	/** Everything the renderer needs, without the DOM: graph, components with node positions (node.pos, centre),
	parallel offsets and per component bounds. sizeOf(node) -> { width, height } */
	layout: function(map, lines, collapsed, sizeOf, spacing) {
		return chainGraph.arrange(chainGraph.analyse(chainGraph.build(map, lines), collapsed), sizeOf, spacing);
	},

	/** The second half of layout(), for a graph from analyse(): sizeOf is called once per visible node */
	arrange: function(graph, sizeOf, spacing) {
		spacing = spacing || { x: 1, y: 1 };
		const sizes = {};
		graph.visible.forEach(function(n) { sizes[n.id] = sizeOf(n) || { width: 60, height: 40 }; });
		const widthOf = function(n) { return sizes[n.id].width; }, heightOf = function(n) { return sizes[n.id].height; };
		chainGraph.parallelOffsets(graph.visibleEdges, chainGraph.PARALLEL_OFFSET);
		graph.components.forEach(function(comp) {
			comp.crossings = chainGraph.order(comp, widthOf, chainGraph.H_GAP * spacing.x);
			const ys = chainGraph.layerYs(comp, heightOf, chainGraph.V_GAP * spacing.y, chainGraph.ARC_ROOM);
			comp.layerY = ys;
			const bounds = { x0: Infinity, y0: Infinity, x1: -Infinity, y1: -Infinity };
			comp.nodes.forEach(function(n) {
				n.size = sizes[n.id];
				n.pos = { x: n.x, y: ys[n.depth] };
				bounds.x0 = Math.min(bounds.x0, n.x - n.size.width / 2); bounds.x1 = Math.max(bounds.x1, n.x + n.size.width / 2);
				bounds.y0 = Math.min(bounds.y0, n.pos.y - n.size.height / 2); bounds.y1 = Math.max(bounds.y1, n.pos.y + n.size.height / 2);
			});
			// arcs under a layer reach below it
			comp.edges.forEach(function(e) {
				const a = graph.byId[e.from], b = graph.byId[e.to];
				if (a.depth !== b.depth) { return; }
				const c = chainGraph.curve(b.pos, a.pos, e.offset);
				bounds.y1 = Math.max(bounds.y1, chainGraph.cubicPoint(b.pos, c.c1, c.c2, a.pos, 0.5).y + 10);
			});
			comp.bounds = bounds;
		});
		return graph;
	},

	/** The inner HTML of a node's <h4 class='cls'> line, null when it has none */
	lineOf: function(markup, cls) {
		const m = new RegExp("<h4 class=['\"]" + cls + "['\"]>([\\s\\S]*?)</h4>").exec(String(markup || ""));
		return m ? m[1] : null;
	},

	/** markup with the inner HTML of its <h4 class='cls'> line replaced (unchanged when either is missing) */
	withLine: function(markup, cls, inner) {
		if (inner === null || inner === undefined) { return markup; }
		const re = new RegExp("(<h4 class=['\"]" + cls + "['\"]>)[\\s\\S]*?(</h4>)");
		return re.test(markup) ? markup.replace(re, function(all, open, close) { return open + inner + close; }) : markup;
	},

	/** ` name='value'`, or "" when there is no value */
	attr: function(name, value) {
		return value === undefined || value === null || value === "" ? "" : " " + name + "='" + chainGraph.escape(value) + "'";
	},

	/** markup whose node div carries this hole (data-sigid = the wormhole, data-inSigid = its signature on this side) */
	withIds: function(markup, holeId, sigId) {
		const end = markup.indexOf(">");
		if (end < 0) { return markup; }
		let tag = markup.substring(0, end).replace(/\s+data-sigid=(['"])[^'"]*\1/i, "").replace(/\s+data-inSigid=(['"])[^'"]*\1/i, "");
		const ids = chainGraph.attr("data-sigid", holeId) + chainGraph.attr("data-inSigid", sigId);
		tag = /data-nodeid=(['"])[^'"]*\1/.test(tag) ? tag.replace(/(data-nodeid=(['"])[^'"]*\2)/, function(m) { return m + ids; }) : tag + ids;
		return tag + markup.substring(end);
	},

	/** A hole's own connection modifiers as chain.nodes() makes them (isOwnMod; not the "-chain" ones it inherited along
	its row's path, nor other features' line classes) */
	ownMods: function(e) {
		return ((e.line && e.line[2]) || []).filter(function(m) { return chainGraph.isOwnMod(m); });
	},

	/** A hole's line classes that other features add (life states, watchlist, routes ...): kept as they are, never
	passed down the chain */
	otherMods: function(e) {
		return ((e.line && e.line[2]) || []).filter(function(m) { return !chainGraph.isOwnMod(m) && !/-chain$/.test(m); });
	},

	/** The signature of a hole that sits in the system of node nodeId (one of its ends): the near side is in the system of
	the row's parent (edge.from, or edge.to once the hole is turned round), the far side in the other */
	sigIn: function(e, nodeId) {
		const h = e.hole;
		if (!h) { return e.sig || null; }
		const rowParent = e.reversed ? e.to : e.from;
		return String(nodeId) === String(rowParent) ? h.near : h.far;
	},

	/** What a node shows for the hole it hangs from, as chain.nodes() does it (chain-map.js) with Settings > Chain Map's
	node reference (type or id) and name location: { type: the type line's inner HTML (with the signature link), system:
	the text for the system line (null: leave it) }. sig: the signature in the parent's system (sigIn); name: the hole's
	name (default: that signature's; a hole named on the other side only goes by that name) */
	holeLabel: function(sig, chainOpts, systemName, name) {
		const o = chainOpts || {};
		sig = sig || {};
		name = String((name === undefined || name === null ? sig.name : name) || "").trim();
		const sigText = o["node-reference"] === "id" ? (sig.signatureID ? String(sig.signatureID).substring(0, 3) : "???") : (sig.type || "(?)");
		const where = o.sigNameLocation || "name";
		const text = name && where === "ref" ? name : name && where === "ref_prefix" ? name + " - " + sigText : sigText;
		const system = where === "name" ? (name || systemName || null) :
			where === "name_prefix" ? (name ? name + (systemName ? " - " + systemName : "") : systemName || null) : (systemName || null);
		return { type: chainGraph.sigLink(sig.id, text), text: chainGraph.escape(text), system: system === null ? null : chainGraph.escape(system) };
	},

	/** The inner HTML of a line with its hole / system text replaced, and nothing else: the text inside its first link
	(what follows the link, e.g. a region or Restore tag, stays), or the plain text before its first tag */
	replaceText: function(inner, text) {
		if (inner.indexOf("<a ") === 0) {
			const open = inner.indexOf(">"), close = inner.indexOf("</a>");
			if (open < 0 || close < open || inner.substring(open + 1, close).indexOf("<") >= 0) { return inner; }	// e.g. the high-sec label
			return inner.substring(0, open + 1) + text + inner.substring(close);
		}
		const tag = inner.indexOf("<");
		return text + (tag < 0 ? "" : inner.substring(tag));
	},

	/** markup with the system line's text replaced (inside its link to the system, keeping what follows it) */
	withSystemText: function(markup, text) {
		if (text === null || text === undefined) { return markup; }
		const inner = chainGraph.lineOf(markup, "nodeSystem");
		return inner === null ? markup : chainGraph.withLine(markup, "nodeSystem", chainGraph.replaceText(inner, text));
	},

	/** markup with the type line's hole text replaced (inside its signature link, keeping the tags after it). A line
	another feature rewrote (no link or plain text first, e.g. the high-sec region label) is left as it is. */
	withTypeText: function(markup, text) {
		const inner = chainGraph.lineOf(markup, "nodeType");
		if (inner === null || /^<span/.test(inner)) { return markup; }
		return chainGraph.withLine(markup, "nodeType", chainGraph.replaceText(inner, text));
	},

	/** The class list of a node's markup (class='node ...'), or null */
	classAttr: function(markup) {
		const m = /class=(['"])(node\b[^'"]*)\1/.exec(String(markup || ""));
		return m ? m[2] : null;
	},

	/** markup with its node div's class list replaced */
	withClassAttr: function(markup, list) {
		return list === null ? markup : String(markup).replace(/(class=(['"]))(node\b[^'"]*)\2/, function(all, open, q) { return open + list + q; });
	},

	/** Classes that describe a node's hole rather than its system (broken-holes, wanderer-marks) */
	isHoleClass: function(c) {
		return /^(broken-hole-|wanderer-node$)/.test(c);
	},

	/** The broken-holes tag (with its Restore link) in a row's type line, "" when it has none */
	brokenTagOf: function(markup) {
		const m = /\s?<span class='broken-hole-tag'[\s\S]*?<\/a><\/span>/.exec(String(markup || ""));
		return m ? m[0] : "";
	},

	/** The tags in a row's type line that belong to its hole (broken-holes' Restore tag, wanderer-marks' badge) */
	holeTagsOf: function(markup) {
		const w = /\s?<span class='wanderer-badge[^']*'[^>]*>[^<]*<\/span>/.exec(String(markup || ""));
		return [chainGraph.brokenTagOf(markup), w ? w[0] : ""].filter(function(t) { return !!t; });
	},

	/** A system drawn over a hole whose own row describes it (a loop row, or its row followed against its name): that
	row's hole classes, type and system lines, ids and element id on the system's markup (its own system classes stay); the
	round "loop" class stays off */
	fromRowOf: function(markup, rowMarkup) {
		// The system's own classes stay (e.g. favourites-panel's, which only the first row of a system gets); the hole's
		// classes and the type line's room (high-sec label) come from the row; withModClasses sets the modifiers after
		const holeOwned = function(c) { return chainGraph.isHoleClass(c) || c === "highsec-region-tall"; };
		const isMod = function(c) { return chainGraph.isOwnMod(c) || /-chain$/.test(c); };
		const own = chainGraph.classAttr(markup), rowClasses = chainGraph.classAttr(rowMarkup);
		if (own !== null && rowClasses !== null) {
			const kept = own.split(/\s+/).filter(function(c) { return c && c !== "loop" && !holeOwned(c) && !isMod(c); });
			const theirs = rowClasses.split(/\s+/).filter(function(c) { return c && c !== "loop" && c !== "node" && (holeOwned(c) || isMod(c)); });
			markup = chainGraph.withClassAttr(markup, kept.concat(theirs).join(" ") + " ");
		}
		markup = chainGraph.withLine(markup, "nodeType", chainGraph.lineOf(rowMarkup, "nodeType"));
		markup = chainGraph.withLine(markup, "nodeSystem", chainGraph.lineOf(rowMarkup, "nodeSystem"));
		const sigid = /data-sigid=['"]([^'"]*)['"]/i.exec(rowMarkup), insig = /data-inSigid=['"]([^'"]*)['"]/i.exec(rowMarkup);
		const rowId = /^<div id=(['"])([^'"]*)\1/.exec(rowMarkup);	// the row's element id: a copy of the other row may be drawn too
		if (rowId) { markup = markup.replace(/^<div id=(['"])[^'"]*\1/, "<div id=$1" + rowId[2] + "$1"); }
		return chainGraph.withIds(markup, sigid ? sigid[1] : null, insig ? insig[1] : null);
	},

	/** The system name a node's markup links to (chain-map.js makeSystemNode: <a href='.?system=NAME'>), "" if none */
	systemNameOf: function(markup) {
		const m = /<h4 class=['"]nodeSystem['"]>\s*<a href=['"]\.\?system=([^'"]*)['"]/.exec(String(markup || ""));
		return m ? chainGraph.decode(m[1]) : "";
	},

	/** Whether a class is one of a hole's own connection modifiers as chain.nodes() puts them on the node box too
	(chain-map.js: eol, critical, destab, the jump mass jm-<n>kt and frig) */
	isOwnMod: function(c) {
		return /^(eol|critical|destab|frig|jm-[\w.]+)$/.test(c);
	},

	/** markup whose node div carries these modifier classes: own (the hole it hangs from) and chainMods ("-chain") in place
	of the ones its row had. Unchanged when they are the same. */
	withModClasses: function(markup, own, chainMods) {
		own = own || []; chainMods = chainMods || [];
		const want = own.concat(chainMods.map(function(m) { return m + "-chain"; }));
		const isMod = function(c) { return /-chain$/.test(c) || chainGraph.isOwnMod(c); };
		return String(markup).replace(/(class=(['"]))(node\b[^'"]*)\2/, function(all, open, q, list) {
			const classes = list.split(/\s+/).filter(function(c) { return !!c; });
			const had = classes.filter(isMod);
			if (had.slice().sort().join(" ") === want.slice().sort().join(" ")) { return all; }
			return open + classes.filter(function(c) { return !isMod(c); }).concat(want).join(" ") + q;
		});
	},

	/** The "also NAME, NAME" line: each hole as its own element carrying its ids (data-sigid, data-inSigid = its
	signature on the far end from n) and its signature link. "" for none */
	alsoLine: function(n, edges) {
		if (!edges || !edges.length) { return ""; }
		return "<h4 class='nodeAlso'>also " + edges.map(function(a) {
			const otherEnd = String(a.to) === String(n.id) ? a.from : a.to;
			const sig = chainGraph.sigIn(a, otherEnd) || {};
			return "<span class='nodeAlsoHole'" + chainGraph.attr("data-sigid", a.holeId) + chainGraph.attr("data-inSigid", sig.id) + ">"
				+ chainGraph.sigLink(sig.id, a.name) + chainGraph.holeTagsOf(a.markup).join("") + "</span>";
		}).join(", ") + "</h4>";
	},

	/** markup with an "also" line after its type line (the node grows to fit it: graph-also) */
	withAlso: function(markup, line) {
		if (!line) { return markup; }
		const at = markup.search(/<h4 class=['"]nodeType['"]>/);
		const end = at >= 0 ? markup.indexOf("</h4>", at) : -1;
		if (end < 0) { return markup; }
		return (markup.substring(0, end + 5) + line + markup.substring(end + 5)).replace(/class=(['"])node\b/, "class=$1node graph-also");
	},

	/** A hole name that opens its signature (as the node's type line does), or the plain name */
	sigLink: function(sigId, name) {
		const text = chainGraph.escape(name || "?");
		return /^\d+$/.test(String(sigId)) ? "<a href='#' onclick='sigDialog.openSignatureDialog({data: { signature: " + sigId + ", mode: \"update\" }}); return false;'>" + text + "</a>" : text;
	},

	/** The markup a system is drawn with (after analyse). A system drawn under its row's parent over its row's hole (every
	system on a chain without loops) keeps its row's markup as it is, only its "-chain" classes follow the drawn tree and
	an "also" line is added for the other holes into it. A system hung from another hole is edited in place:
	- over a row that describes it (a loop row into its system, as chain.nodes() made it): that row's hole classes,
	  type and system lines and ids;
	- over a hole whose row describes the parent's system: the hole's name / type put into its type and system lines
	  (Settings > Chain Map's node reference and name location; tags after them stay), the hole's ids (data-inSigid is
	  always its signature in the parent's system, the return signature check reads it so), its broken-holes tag instead
	  of the row's own.
	The "also NAME" elements carry each other hole's ids (data-sigid, data-inSigid), signature link and broken-holes tag,
	so the chain menu (Mass, Ping, Preserve mass, Rolling) and the Signature dialog work on the hole that closes a loop.
	@param chainOpts options.chain (default: the user's, if loaded) */
	nodeMarkup: function(n, chainOpts) {
		if (chainOpts === undefined) { chainOpts = typeof options !== "undefined" && options && options.chain ? options.chain : {}; }
		let markup = n.markup;
		const e = n.homeEdge;
		if (e && String(e.id) !== String(n.id)) {
			const rowSystem = e.reversed ? e.from : e.to;
			if (String(rowSystem) === String(n.id)) {
				markup = chainGraph.fromRowOf(markup, e.markup);
			} else {
				const sig = chainGraph.sigIn(e, n.homeParent.id) || {};
				const label = chainGraph.holeLabel(sig, chainOpts, chainGraph.systemNameOf(markup), e.named ? e.name : "");
				chainGraph.holeTagsOf(markup).forEach(function(t) { markup = markup.replace(t, ""); });
				markup = chainGraph.withTypeText(markup, label.text);
				if (/^\d+$/.test(String(sig.id))) {	// the type line's link opens this hole's signature
					const typeLine = chainGraph.lineOf(markup, "nodeType");
					if (typeLine !== null) { markup = chainGraph.withLine(markup, "nodeType", typeLine.replace(/signature: \d+/, "signature: " + sig.id)); }
				}
				markup = chainGraph.withSystemText(markup, label.system);
				const tags = chainGraph.holeTagsOf(e.markup).join("");
				if (tags) { markup = chainGraph.withLine(markup, "nodeType", chainGraph.lineOf(markup, "nodeType") + tags); }
				const classes = chainGraph.classAttr(markup);
				if (classes !== null) {
					const theirs = (chainGraph.classAttr(e.markup) || "").split(/\s+/).filter(chainGraph.isHoleClass);
					markup = chainGraph.withClassAttr(markup, classes.split(/\s+/).filter(function(c) { return !chainGraph.isHoleClass(c); }).concat(theirs).join(" ") + " ");
				}
				markup = chainGraph.withIds(markup, e.holeId, sig.id);
			}
			markup = chainGraph.withModClasses(markup, chainGraph.ownMods(e), n.chainMods);
		} else if (e && n.chainMods) {
			markup = chainGraph.withModClasses(markup, chainGraph.ownMods(e), n.chainMods);
		}
		return chainGraph.withAlso(markup, chainGraph.alsoLine(n, n.alsoEdges));
	}
};

// ---- Browser-only code below (not run under mocha) ----

var ChainMapRendererGraph = function(owner) {
	if (typeof ChainMapRendererBase === "function") { ChainMapRendererBase.apply(this, arguments); }
	const _this = this;
	const baseSwitchTo = this.switchTo;
	let fallback = null;

	/** Draw the graph; on an error, the Org Chart (Top) drawing instead, by a renderer of its own in the same container
	(this one has no setPosition / gridlines for the base drawing), so the chain is never left blank. Never throws. */
	function safeRender() {
		const container = document.getElementById("map-container");
		try { render(); }
		catch (e) {
			if (typeof console !== "undefined") { console.warn("graph layout: drawing the chain as Org Chart (Top)", e); }
			if (container) { $(container).children(".graph-staging").remove(); }
			const data = _this.mapData;
			try {
				if (data && typeof ChainMapRendererOrgchartTop === "function") {
					if (!fallback) { fallback = new ChainMapRendererOrgchartTop(owner); }
					fallback.container = container;
					fallback.draw(data.map, data.lines, data.collapsed);
				}
			} catch (e2) {
				if (typeof console !== "undefined") { console.warn("graph layout: the default drawing failed too", e2); }
			}
		} finally {
			if (container) { $(container).children(".graph-staging").remove(); }
		}
	}

	this.switchTo = function() {
		baseSwitchTo.apply(this, arguments);
		this.container.classList.add("graph-map");
	};

	this.draw = function(map, lines, collapsed) {
		this.drawing = true;
		this.mapData = { map: map, lines: lines, collapsed: (collapsed || []).slice() };
		try { safeRender(); }
		finally { this.drawing = false; }
	};

	this.collapse = function(systemID, collapse) {
		if (!this.mapData) { return; }
		if (collapse) { if (this.mapData.collapsed.indexOf(systemID) < 0) { this.mapData.collapsed.push(systemID); } }
		else { this.mapData.collapsed = this.mapData.collapsed.filter(function(x) { return x != systemID; }); }
		owner.updateCollapsed(this.mapData.collapsed);
		safeRender();
	};

	/** Draw a connection from node.position to node.parent.position (the context is at node.position). node is one of the
	connection objects made in render(): the same shape the base renderer's nodes have for the connection tag features. */
	this.drawConnection = function(ctx, node) {
		if (node.loopCurve) { return loopRings.drawLoopConnection(ctx, node); }	// the base drawing (fallback below)
		const c = chainGraph.curve(node.position, node.parent.position, node.graphEdge ? node.graphEdge.offset : 0);
		ctx.bezierCurveTo(c.c1.x, c.c1.y, c.c2.x, c.c2.y, node.parent.position.x, node.parent.position.y);
	};

	function strokeStyle(ctx, styles, weight) {
		ctx.lineWidth = weight * parseInt(propertyFromCssClass(styles, "border-width")) || 2;
		ctx.strokeStyle = propertyFromCssClass(styles, "border-top-color");
		ctx.setLineDash({ dashed: [5, 3], dotted: [1.5, 4], double: [1.5, 9] }[propertyFromCssClass(styles, "border-top-style")] || []);
	}

	function render() {
		const data = _this.mapData;
		const container = document.getElementById("map-container");
		if (!container || !data) { return; }
		const spacing = (options.chain && options.chain.nodeSpacing) || { x: 1, y: 1 };
		const markupOf = chainGraph.nodeMarkup;
		const graph = chainGraph.analyse(chainGraph.build(data.map, data.lines, loopRings.holeSides), data.collapsed);
		// Make the nodes first and measure them where they will be shown (the map's own CSS, unscaled by the chain zoom)
		const staging = document.createElement("div");
		staging.className = "graph-staging";
		container.appendChild(staging);
		graph.visible.forEach(function(n) {
			n.domNode = document.createRange().createContextualFragment("<div class='node-wrapper'>" + markupOf(n) + "</div>").firstChild;
			staging.appendChild(n.domNode);
		});
		chainGraph.arrange(graph, function(n) {
			const el = n.domNode.firstElementChild;
			return el ? { width: el.offsetWidth, height: el.offsetHeight } : null;
		}, spacing);
		_this.graph = graph;

		const chainParent = document.getElementById("chainParent");
		const previousScroll = chainParent ? { x: chainParent.scrollLeft, y: chainParent.scrollTop } : null;
		const MARGIN = 40;
		const weight = options.chain.lineWeight || 1.0;
		graph.components.forEach(function(comp, mi) {
			let mapDiv = document.getElementById("map" + mi);
			if (!mapDiv) {
				mapDiv = document.createElement("div");
				mapDiv.id = "map" + mi;
				mapDiv.className = "map-chain-wrapper";
			}
			mapDiv.innerHTML = "<div class='map-outer-container'><div class='map-inner-container'><canvas class='map-drawing' id='map-canvas-" + mi + "'></canvas>"
				+ "<canvas class='map-drawing graph-overlay'></canvas></div></div>";
			container.appendChild(mapDiv);
			const inner = mapDiv.firstChild.firstChild;
			const canvas = inner.firstChild, overlay = canvas.nextSibling;

			// Nodes (same markup as the other renderers, in a .node-wrapper centred on its position)
			const nodeBoxes = [];
			comp.nodes.forEach(function(n) {
				n.position = n.pos;
				n.requestedSize = n.size;
				n.domNode.style.left = n.pos.x + "px";
				n.domNode.style.top = n.pos.y + "px";
				if (n.cycles.length) { n.domNode.classList.add("graph-on-loop"); }
				inner.appendChild(n.domNode);
				const systemID = 1 * n.systemID;
				$(n.domNode).dblclick(function() { _this.collapse(systemID, data.collapsed.indexOf(systemID) < 0); });
				nodeBoxes.push({ x0: n.pos.x - n.size.width / 2, y0: n.pos.y - n.size.height / 2, x1: n.pos.x + n.size.width / 2, y1: n.pos.y + n.size.height / 2 });
			});

			// Loop chips (DOM, so they are crisp and themeable), behind the nodes (loop-rings.js, shared with the other layouts)
			comp.cycles.forEach(function(cycle) { cycle.points = chainGraph.ringPoints(cycle); });
			const chipBoxes = loopRings.addChips(inner, comp.cycles, nodeBoxes.concat(chainGraph.tagBoxes(graph, comp.edges)), overlay.nextSibling);

			// Size the map like the base renderer: the outer container sits at the origin, the canvas covers the bounds
			const b = comp.bounds;
			chipBoxes.forEach(function(r) { b.x0 = Math.min(b.x0, r.x0); b.x1 = Math.max(b.x1, r.x1); b.y0 = Math.min(b.y0, r.y0); b.y1 = Math.max(b.y1, r.y1); });
			const fp = { w: 2 * MARGIN + b.x1 - b.x0, h: 2 * MARGIN + b.y1 - b.y0, cx: MARGIN - b.x0, cy: MARGIN - b.y0 };
			if (graph.components.length == 1) {	// one map: centre it in the space there is, as the org chart does
				const parentWidth = -38 + container.offsetWidth;
				if (fp.w < parentWidth) { fp.cx += 0.5 * (parentWidth - fp.w); fp.w = parentWidth; }
			}
			mapDiv.style.width = fp.w + "px";
			mapDiv.style.height = fp.h + "px";
			const outer = mapDiv.firstChild;
			outer.style.left = fp.cx + "px";
			outer.style.top = fp.cy + "px";
			[canvas, overlay].forEach(function(c) {
				c.width = fp.w; c.height = fp.h;
				c.style.width = fp.w + "px"; c.style.height = fp.h + "px";
				c.style.left = -fp.cx + "px"; c.style.top = -fp.cy + "px";
			});
			comp.fp = fp;
			const ctx = canvas.getContext("2d");
			ctx.translate(fp.cx, fp.cy);

			if (options.chain.gridlines) {
				ctx.save();
				ctx.strokeStyle = ctx.fillStyle = propertyFromCssClass("grid-default", "color");
				ctx.font = "10px Sans-serif";
				ctx.lineWidth = 0.5;
				comp.layerY.forEach(function(y, d) {
					if (d == 0) { return; }
					ctx.beginPath(); ctx.moveTo(b.x0 - MARGIN + 4, y); ctx.lineTo(b.x1 + MARGIN - 4, y); ctx.stroke();
					ctx.fillText(d, b.x0 - MARGIN + 4, y - 3);
				});
				ctx.restore();
			}

			// Loop rings: a faint tint per loop, behind the connections
			loopRings.fillRings(ctx, comp.cycles);

			// Connections: one object per hole, shaped like the base renderer's nodes (position = one end, parent = the
			// other, connection = the chain line, domNode / requestedSize of the end) so size tags, preserve mass and
			// rolling markers find them through drawConnection, loop holes included
			comp.connections = comp.edges.map(function(e) {
				const child = graph.byId[e.to], parent = graph.byId[e.from];
				const mods = e.mods || (e.line && e.line[2]) || [];	// chain modifiers along the drawn tree
				return { id: e.id, graphEdge: e, connection: [e.line[0], e.line[1], mods, e.line[3]], styles: ["connection"].concat(mods),
					position: child.pos, parent: parent, domNode: child.domNode, requestedSize: child.size, systemID: child.systemID };
			});
			const drawAll = function(stroke) {
				comp.connections.forEach(function(c) {
					ctx.beginPath();
					ctx.moveTo(c.position.x, c.position.y);
					_this.drawConnection(ctx, c);
					stroke(c);
				});
			};
			ctx.save();
			if (options.chain.aura) {
				drawAll(function(c) {
					ctx.save();
					ctx.lineWidth = weight;
					ctx.shadowBlur = 11 * weight;
					ctx.shadowColor = propertyFromCssClass(c.styles, "color");
					ctx.strokeStyle = "black";
					for (let ai = 0; ai < 8; ai++) { ctx.stroke(); }
					ctx.restore();
				});
			}
			drawAll(function(c) { strokeStyle(ctx, c.styles, weight); ctx.stroke(); });
			ctx.restore();
			// Hover a system on a loop: its way home (loop-rings.js, shared with the other layouts)
			const drawn = new Map();
			comp.connections.forEach(function(c) { drawn.set(c.graphEdge, { node: c, startsAt: graph.byId[c.graphEdge.to] }); });
			loopRings.hoverAll({ renderer: _this, graph: graph, drawn: drawn, layoutOf: function(n) { return n; }, overlay: overlay,
				fp: fp, nodes: comp.nodes });
		});

		staging.parentNode.removeChild(staging);
		// Remove maps not in use any more
		for (let mi = graph.components.length; ; mi++) {
			const div = document.getElementById("map" + mi);
			if (div) { div.parentNode.removeChild(div); } else { break; }
		}
		// Keep the scroll position between redraws; on another chain (tab, homes) bring its first home into view
		const key = options.chain.active + ":" + graph.components.map(function(c) { return c.roots.map(function(r) { return r.systemID; }).join(","); }).join("|");
		if (previousScroll && key === _this.scrollKey) { chainParent.scrollLeft = previousScroll.x; chainParent.scrollTop = previousScroll.y; }
		else if (chainParent && graph.components.length) {
			const comp = graph.components[0], root = comp.roots[0], mapDiv = document.getElementById("map0");
			if (root && mapDiv && comp.fp) {
				chainParent.scrollLeft = Math.max(0, mapDiv.offsetLeft + comp.fp.cx + root.pos.x - chainParent.clientWidth / 2);
				chainParent.scrollTop = 0;
			}
		}
		_this.scrollKey = key;
		if (graph.components.some(function(c) { return c.cycles.length; })) {
			loopRings.drawnLoop();
			if (typeof forkUsage !== "undefined" && !_this.trackedUse) {
				_this.trackedUse = true;
				forkUsage.track("graphLayout", "drawn");
			}
		}
	}
};

if (typeof ChainMapRendererBase === "function") { ChainMapRendererGraph.prototype = new ChainMapRendererBase(); }

if (typeof chain !== "undefined" && chain && typeof chain.registerRenderer === "function") {
	chain.registerRenderer(chainGraph.RENDERER, new ChainMapRendererGraph(chain));
}

// The renderer is chosen in Settings > Chain Map > Chain Renderer (the option is in tripwire.php). Its Map key entries,
// tip and setting are loop-rings.js's: the rings, chips and way home are drawn the same way in every layout.
