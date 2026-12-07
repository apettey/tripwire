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

	/** The name of the hole into a row's system: the name of its signature on the near side (whichever line the user shows
	it on, Settings > Chain Map), else the name of the far side's signature (holes are often named on one side only:
	otherNames are the names of both signatures of the hole), else its type as the node shows it (e.g. K162) */
	holeName: function(row, markup, otherNames) {
		const path = row && Array.isArray(row.pathHome) ? row.pathHome : null;
		const child = path && path.length ? path[path.length - 1] : null;
		if (child && !child.path && child.systemID == row.c[0].systemID) {
			const name = String(child.name || "").trim();
			if (name) { return name; }
		}
		const other = (otherNames || []).map(function(n) { return String(n || "").trim(); }).filter(function(n) { return !!n; })[0];
		return other || chainGraph.nameOf(markup);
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
	lines ([childId, parentId, modifiers, holeId]). Rows are in breadth-first order from the root(s), so the first row of a
	system is the one with the fewest holes from home: later rows of that system are merged into it.
	@return { nodes: [node], byId, edges: [edge], extras: [edge] }
	node: { id, parent, systemID, markup, classes, name, alsoNames, line, children (tree), index }
	edge: { id, from, to, kind: "tree" | "extra", line, name } (from = the parent side, to = the child side)
	@param holeNames optional function(holeId) -> the names of the hole's two signatures */
	build: function(map, lines, holeNames) {
		const rows = (map && map.rows) || [];
		const lineByChild = {};
		(lines || []).forEach(function(l) { if (l && lineByChild[l[0]] === undefined) { lineByChild[l[0]] = l; } });
		const nodes = [], byId = {}, firstBySystem = {}, alias = {}, edges = [], extras = [];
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
			const name = chainGraph.holeName(row, markup, holeNames && line[3] !== null && line[3] !== undefined ? holeNames(line[3]) : null);
			if (parent !== null && canMerge && firstBySystem[String(systemID)]) {
				// A loop: this system is on the map already. Its hole becomes an extra connection to that node.
				const target = firstBySystem[String(systemID)];
				alias[id] = target.id;
				if (String(parent) !== String(target.id)) {
					const extra = { id: id, from: parent, to: target.id, kind: "extra", line: line, name: name };
					extras.push(extra);
					edges.push(extra);
					if (name && target.alsoNames.indexOf(name) < 0) { target.alsoNames.push(name); }
				}
				return;
			}
			if (viaLoop && classes.indexOf("calc") >= 0) {
				// A gate route hanging off a merged loop row: drop it when the node already has one to the same system
				const twin = byId[parent].children.filter(function(c) { return c.systemID == systemID && c.classes.indexOf("calc") >= 0; })[0];
				if (twin) { alias[id] = twin.id; return; }
			}
			const node = { id: id, parent: parent, systemID: systemID, markup: markup, classes: classes, name: name,
				alsoNames: [], line: line, children: [], index: nodes.length };
			nodes.push(node);
			byId[id] = node;
			if (parent !== null) {
				byId[parent].children.push(node);
				edges.push({ id: id, from: parent, to: id, kind: "tree", line: line, name: name });
			}
			if (canMerge && !firstBySystem[String(systemID)]) { firstBySystem[String(systemID)] = node; }
		});
		return { nodes: nodes, byId: byId, edges: edges, extras: extras };
	},

	/** Lay the graph out in layers: hide the systems under collapsed ones, find the connected parts (each drawn as its own
	map), the layer of every system (fewest holes from a root), the tree of shortest ways home and the loops.
	@param collapsed system IDs whose systems below them are hidden
	@return graph with: visible nodes (hidden ones get .hidden), components: [{ roots, nodes, edges, cycles, layers }],
	node.depth, node.homeEdge / node.homeParent (the next hole / system on the shortest way home), node.kids (that tree's
	children), node.cycles, node.waysHome */
	analyse: function(graph, collapsed) {
		const collapsedIds = (collapsed || []).map(function(s) { return String(s); });
		const byId = graph.byId;
		// Hidden: everything under a collapsed system in the original tree
		const hide = function(node) {
			node.children.forEach(function(c) { c.hidden = true; hide(c); });
		};
		graph.nodes.forEach(function(n) { n.hidden = false; });
		graph.nodes.forEach(function(n) {
			if (!n.hidden && collapsedIds.indexOf(String(n.systemID)) >= 0) { n.collapsed = true; hide(n); }
		});
		const visible = graph.nodes.filter(function(n) { return !n.hidden; });
		const edges = graph.edges.filter(function(e) { return !byId[e.from].hidden && !byId[e.to].hidden; });
		const adjacency = {};
		visible.forEach(function(n) { adjacency[n.id] = []; n.depth = undefined; n.homeEdge = null; n.homeParent = null; n.kids = []; n.cycles = []; n.waysHome = []; });
		edges.forEach(function(e) {
			adjacency[e.from].push({ edge: e, other: e.to });
			adjacency[e.to].push({ edge: e, other: e.from });
		});
		// Connected parts, in order of their first root
		const components = [];
		const componentOf = {};
		visible.forEach(function(start) {
			if (start.parent !== null || componentOf[start.id] !== undefined) { return; }
			const comp = { roots: [], nodes: [], edges: [], cycles: [], layers: [] };
			const index = components.length;
			components.push(comp);
			const stack = [start.id];
			componentOf[start.id] = index;
			while (stack.length) {
				const id = stack.pop();
				adjacency[id].forEach(function(a) {
					if (componentOf[a.other] === undefined) { componentOf[a.other] = index; stack.push(a.other); }
				});
			}
		});
		visible.forEach(function(n) {
			const comp = components[componentOf[n.id]];
			if (!comp) { return; }	// unreachable (cannot happen: every row hangs off a root)
			comp.nodes.push(n);
			if (n.parent === null) { comp.roots.push(n); }
		});
		edges.forEach(function(e) { const comp = components[componentOf[e.from]]; if (comp) { comp.edges.push(e); } });

		components.forEach(function(comp) {
			// Breadth-first from the roots over every hole: the layer of a system is its fewest holes from home
			let queue = comp.roots.slice();
			comp.roots.forEach(function(r) { r.depth = 0; });
			while (queue.length) {
				const next = [];
				queue.forEach(function(n) {
					adjacency[n.id].forEach(function(a) {
						const o = byId[a.other];
						if (o.depth === undefined) { o.depth = n.depth + 1; next.push(o); }
					});
				});
				queue = next;
			}
			// The way home: the node's own hole when it leads one layer up (always, for chain.nodes' breadth-first rows),
			// else the first hole that does
			comp.nodes.forEach(function(n) {
				if (n.parent === null) { return; }
				const own = edges.filter(function(e) { return e.kind === "tree" && e.to === n.id; })[0];
				if (own && byId[own.from].depth === n.depth - 1) { n.homeEdge = own; }
				else {
					const up = adjacency[n.id].filter(function(a) { return byId[a.other].depth === n.depth - 1; })[0];
					n.homeEdge = up ? up.edge : null;
				}
				if (n.homeEdge) { n.homeParent = byId[n.homeEdge.from === n.id ? n.homeEdge.to : n.homeEdge.from]; }
			});
			comp.nodes.forEach(function(n) { if (n.homeParent) { n.homeParent.kids.push(n); } });	// in row order
			comp.nodes.forEach(function(n) {
				while (comp.layers.length <= n.depth) { comp.layers.push([]); }
				comp.layers[n.depth].push(n);
			});
			// Every hole that is not on a way home closes a loop: the ways home of its two ends up to where they meet
			comp.edges.forEach(function(e) {
				const a = byId[e.to], b = byId[e.from];
				if (a.homeEdge === e || b.homeEdge === e) { return; }
				const cycle = chainGraph.cycleFor(e, a, b);
				if (cycle) {
					cycle.index = comp.cycles.length;
					comp.cycles.push(cycle);
					cycle.nodes.forEach(function(n) { n.cycles.push(cycle); });
				}
			});
			comp.nodes.forEach(function(n) { n.waysHome = chainGraph.waysHome(n); });
		});
		graph.visible = visible;
		graph.visibleEdges = edges;
		graph.components = components;
		return graph;
	},

	/** The loop a hole closes: from end a up the ways home to where they meet (lca), down to end b, and the hole back to a.
	null when the two ends have no system in common on their ways home (two home systems' chains meeting). */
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

	/** The ways home from a node: the shortest one (its way home) and, for a node on a loop, the other way round each loop.
	[{ via: hole name, jumps }] shortest first */
	waysHome: function(node) {
		if (node.depth === undefined || node.parent === null && !node.homeEdge) { return []; }
		const ways = [];
		const add = function(via, jumps) {
			via = via || "?";
			if (!ways.some(function(w) { return w.via === via && w.jumps === jumps; })) { ways.push({ via: via, jumps: jumps }); }
		};
		if (node.homeEdge) { add(node.homeEdge.name, node.depth); }
		node.cycles.forEach(function(c) {
			const i = c.nodes.indexOf(node), n = c.holes, k = c.lcaIndex;
			if (i < 0 || i === k) { return; }
			// ring[i] -> ring[i+1] is ring edge i; edge n-1 joins the last node back to the first
			if (i < k) { add(c.edges[(i - 1 + n) % n].name, i + n - k + c.lca.depth); }
			else { add(c.edges[i].name, n - i + k + c.lca.depth); }
		});
		ways.sort(function(x, y) { return x.jumps - y.jumps; });
		return ways;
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
		const cost = function() {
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
			const movable = function(k) {
				const ids = subtree(k, []);
				return extras.some(function(e) { return (ids.indexOf(e.from) >= 0) !== (ids.indexOf(e.to) >= 0); });
			};
			const groups = [];
			const collect = function(n) { if (n.kids.length > 1) { groups.push(n); } n.kids.forEach(collect); };
			collect(virtual);
			for (let sweep = 0; sweep < (sweeps === undefined ? chainGraph.SWEEPS : sweeps); sweep++) {
				let improved = false;
				groups.forEach(function(g) {
					g.kids.slice().forEach(function(k) {
						if (!movable(k)) { return; }
						const from = g.kids.indexOf(k);
						let bestAt = from;
						for (let at = 0; at < g.kids.length; at++) {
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
				if (!improved) { break; }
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

	/** A system's markup with the other names of the holes into it ("also AAABCA") under its own */
	withAlso: function(markup, alsoNames) {
		if (!alsoNames || !alsoNames.length) { return markup; }
		const line = "<h4 class='nodeAlso'>also " + alsoNames.map(chainGraph.escape).join(", ") + "</h4>";
		const at = markup.search(/<h4 class=['"]nodeType['"]>/);
		const end = at >= 0 ? markup.indexOf("</h4>", at) : -1;
		if (end < 0) { return markup; }
		// graph-also: the node grows to fit the extra line (nodes are a fixed height otherwise)
		return (markup.substring(0, end + 5) + line + markup.substring(end + 5)).replace(/class=(['"])node\b/, "class=$1node graph-also");
	},

	/** Whether chain.nodes() output has a loop (a system on the map twice): the rows the other layouts draw as round nodes */
	hasLoop: function(map) {
		return ((map && map.rows) || []).some(function(row) {
			return row && row.c && row.c[0] && chainGraph.classesOf(row.c[0].f).indexOf("loop") >= 0;
		});
	}
};

// ---- Browser-only code below (not run under mocha) ----

var ChainMapRendererGraph = function(owner) {
	if (typeof ChainMapRendererBase === "function") { ChainMapRendererBase.apply(this, arguments); }
	const _this = this;
	const baseSwitchTo = this.switchTo;

	this.switchTo = function() {
		baseSwitchTo.apply(this, arguments);
		this.container.classList.add("graph-map");
	};

	this.draw = function(map, lines, collapsed) {
		this.drawing = true;
		this.mapData = { map: map, lines: lines, collapsed: (collapsed || []).slice() };
		try { render(); }
		finally { this.drawing = false; }
	};

	this.collapse = function(systemID, collapse) {
		if (!this.mapData) { return; }
		if (collapse) { if (this.mapData.collapsed.indexOf(systemID) < 0) { this.mapData.collapsed.push(systemID); } }
		else { this.mapData.collapsed = this.mapData.collapsed.filter(function(x) { return x != systemID; }); }
		owner.updateCollapsed(this.mapData.collapsed);
		render();
	};

	/** Draw a connection from node.position to node.parent.position (the context is at node.position). node is one of the
	connection objects made in render(): the same shape the base renderer's nodes have for the connection tag features. */
	this.drawConnection = function(ctx, node) {
		const c = chainGraph.curve(node.position, node.parent.position, node.graphEdge ? node.graphEdge.offset : 0);
		ctx.bezierCurveTo(c.c1.x, c.c1.y, c.c2.x, c.c2.y, node.parent.position.x, node.parent.position.y);
	};

	/** The names of a hole's two signatures (tripwire.client), for holes named on one side only */
	function sigNames(holeId) {
		const client = typeof tripwire !== "undefined" && tripwire.client;
		const wormhole = client && client.wormholes && client.wormholes[holeId];
		if (!wormhole || !client.signatures) { return []; }
		return [client.signatures[wormhole.initialID], client.signatures[wormhole.secondaryID]].map(function(sig) {
			return sig && sig.name ? sig.name : "";
		});
	}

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
		const markupOf = function(n) { return chainGraph.withAlso(n.markup, n.alsoNames); };
		const graph = chainGraph.analyse(chainGraph.build(data.map, data.lines, sigNames), data.collapsed);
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
				if (n.cycles.length) {
					$(n.domNode).on("mouseenter", function() { lightWayHome(comp, n, overlay); })
						.on("mouseleave", function() { lightWayHome(comp, null, overlay); });
				}
				nodeBoxes.push({ x0: n.pos.x - n.size.width / 2, y0: n.pos.y - n.size.height / 2, x1: n.pos.x + n.size.width / 2, y1: n.pos.y + n.size.height / 2 });
			});

			// Loop chips (DOM, so they are crisp and themeable), behind the nodes
			const chipBoxes = [], tagBoxes = chainGraph.tagBoxes(graph, comp.edges);
			comp.cycles.forEach(function(cycle) {
				const hue = chainGraph.HUES[cycle.index % chainGraph.HUES.length];
				cycle.points = chainGraph.ringPoints(cycle);
				const chip = document.createElement("div");
				chip.className = "graph-loop-chip";
				chip.textContent = "Loop · " + cycle.holes + " holes";
				chip.style.borderColor = "hsla(" + hue + ", 80%, 60%, 0.85)";
				chip.title = "A loop of " + cycle.holes + " holes: " + cycle.edges.map(function(e) { return e.name || "?"; }).join(" → ");
				inner.insertBefore(chip, overlay.nextSibling);
				const w = chip.offsetWidth || 90, h = chip.offsetHeight || 16;
				const at = chainGraph.chipSpot(chainGraph.centroid(cycle.points), w, h, nodeBoxes.concat(tagBoxes, chipBoxes));
				chip.style.left = at.x + "px";
				chip.style.top = at.y + "px";
				chipBoxes.push({ x0: at.x - w / 2, y0: at.y - h / 2, x1: at.x + w / 2, y1: at.y + h / 2 });
			});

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
			comp.cycles.forEach(function(cycle) {
				const hue = chainGraph.HUES[cycle.index % chainGraph.HUES.length];
				ctx.save();
				ctx.beginPath();
				cycle.points.forEach(function(p, i) { if (i) { ctx.lineTo(p.x, p.y); } else { ctx.moveTo(p.x, p.y); } });
				ctx.closePath();
				ctx.fillStyle = "hsla(" + hue + ", 80%, 60%, 0.11)";
				ctx.fill();
				ctx.strokeStyle = "hsla(" + hue + ", 80%, 60%, 0.25)";
				ctx.lineWidth = 1;
				ctx.setLineDash([2, 4]);
				ctx.stroke();
				ctx.restore();
			});

			// Connections: one object per hole, shaped like the base renderer's nodes (position = one end, parent = the
			// other, connection = the chain line, domNode / requestedSize of the end) so size tags, preserve mass and
			// rolling markers find them through drawConnection, loop holes included
			comp.connections = comp.edges.map(function(e) {
				const child = graph.byId[e.to], parent = graph.byId[e.from];
				return { id: e.id, graphEdge: e, connection: e.line, styles: ["connection"].concat(e.line[2] || []),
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
		if (graph.components.some(function(c) { return c.cycles.length; }) && typeof forkUsage !== "undefined" && !_this.trackedUse) {
			_this.trackedUse = true;
			forkUsage.track("graphLayout", "drawn");
		}
	}

	/** Light the way home of a node on a loop on the overlay canvas (null clears it) */
	function lightWayHome(comp, node, overlay) {
		const ctx = overlay.getContext("2d");
		ctx.setTransform(1, 0, 0, 1, 0, 0);
		ctx.clearRect(0, 0, overlay.width, overlay.height);
		$(comp.nodes.map(function(n) { return n.domNode; })).removeClass("graph-home-node");
		$(overlay.parentNode).children(".graph-ways").remove();
		if (!node || !comp.fp) { return; }
		// Which way home is shorter, above the node (the ways round each of its loops)
		const text = chainGraph.waysHomeText(node.waysHome);
		if (text) {
			const label = document.createElement("div");
			label.className = "graph-ways";
			label.textContent = text;
			label.style.left = node.pos.x + "px";
			label.style.top = (node.pos.y - node.size.height / 2 - 6) + "px";
			overlay.parentNode.appendChild(label);
		}
		ctx.translate(comp.fp.cx, comp.fp.cy);
		const styles = [chainGraph.HOME_PATH_CLASS];
		ctx.lineWidth = parseInt(propertyFromCssClass(styles, "border-width")) || 4;
		ctx.strokeStyle = propertyFromCssClass(styles, "border-top-color") || "#4cc3ff";
		ctx.shadowColor = ctx.strokeStyle;
		ctx.shadowBlur = 8;
		ctx.lineCap = "round";
		let n = node;
		while (n) {
			n.domNode.classList.add("graph-home-node");
			if (!n.homeEdge || !n.homeParent) { break; }
			const conn = comp.connections.filter(function(c) { return c.graphEdge === n.homeEdge; })[0];
			if (conn) {
				ctx.beginPath();
				ctx.moveTo(conn.position.x, conn.position.y);
				_this.drawConnection(ctx, conn);
				ctx.stroke();
			}
			n = n.homeParent;
		}
	}
};

if (typeof ChainMapRendererBase === "function") { ChainMapRendererGraph.prototype = new ChainMapRendererBase(); }

if (typeof chain !== "undefined" && chain && typeof chain.registerRenderer === "function") {
	chain.registerRenderer(chainGraph.RENDERER, new ChainMapRendererGraph(chain));
}

if (typeof $ === "function" && typeof document !== "undefined") {
	$(function() {
		// The renderer itself is chosen in Settings > Chain Map > Chain Renderer (the option is in tripwire.php)
		// Map key
		if (typeof forkLegend !== "undefined") {
			const isOn = function(o) { return !!(o && o.chain && o.chain.renderer === chainGraph.RENDERER); };
			const where = "Settings > Chain Map > Chain Renderer > " + chainGraph.LABEL;
			forkLegend.register({
				id: "graphLoopRing", group: "connections", order: 200, title: "Loop ring",
				text: "Graph layout: a shaded ring is a loop, two ways between the same systems. The chip says how many holes go round it; a system's second hole name shows as \"also ...\".",
				where: where, enabled: isOn,
				sample: function() {
					return "<span class='graph-legend-ring'><span class='graph-loop-chip graph-legend-chip'>Loop · 5 holes</span></span>";
				}
			});
			forkLegend.register({
				id: "graphWayHome", group: "connections", order: 210, title: "Shortest way home",
				text: "Graph layout: hover a system on a loop to light its way home through the fewest holes; its tooltip compares both ways.",
				where: where, enabled: isOn,
				sample: function() { return forkLegend.line(chainGraph.HOME_PATH_CLASS); }
			});
		}
		// Tip: a chain with a loop drawn by a layout that shows the loop as a round copy of the system
		if (typeof forkHints !== "undefined") {
			forkHints.register({
				id: "graphLayout.loop", feature: "graphLayout", section: "chain",
				trigger: "chain.loop", kind: "callout", placement: "bottom",
				eligible: function(ctx) { return !(ctx.options && ctx.options.chain && ctx.options.chain.renderer === chainGraph.RENDERER); },
				anchor: function() { return $("#chainMap div.node.loop:visible")[0] || null; },
				title: "Loops as rings",
				body: "This round node is a system that is already on your chain: there is a loop. "
					+ "Settings > Chain Map > Chain Renderer > Graph (loops as rings) draws each system once, shades each loop "
					+ "and lights the shortest way home.\n\nTurn tips off in Settings > General.",
				priority: 45, maxShows: 2, cooldownHours: 72
			});
		}
		if (typeof chain !== "undefined" && chain && typeof chain.draw === "function" && !chain.draw.graphLoopWrapped) {
			const draw = chain.draw;
			chain.draw = function(data) {
				const result = draw.apply(this, arguments);
				try {
					if (data && data.map && options.chain.renderer !== chainGraph.RENDERER && chainGraph.hasLoop(chain.data.map)) {
						typeof forkHints !== "undefined" && forkHints.emit("chain.loop", {});
					}
				} catch (e) { /* tips are optional */ }
				return result;
			};
			chain.draw.graphLoopWrapped = true;
		}
	});
}
