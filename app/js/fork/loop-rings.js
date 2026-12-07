const loopRings = {
	// Fork-owned: loops as rings in every chain layout. Settings > Chain Map > "Draw loops as rings"
	// (options.loopRings.enabled, missing = on); the Graph layout (chain-map-renderer-graph.js) always draws them.
	// A loop is two ways to the same system. Instead of a round copy of the system, every system is drawn once: the
	// shared graph logic (chainGraph: merge loop rows, point holes the way they are named, the tree, loops, ways home) runs
	// before the layout, the layout places that tree as before, and the holes that close loops are drawn after it as extra
	// connections. Each loop is shaded as a ring with a "Loop · N holes" chip, and hovering a system on a loop lights its
	// shortest way home. Hooks: chain-map-renderer-base.js (Radial, New Org Chart top and side) calls forLayout, mapFor,
	// fillRings, finishMap; the legacy Google org chart (chain-map-renderer-orgchart.js) calls forOrgChart and
	// paintOrgChart. The pure part (forLayout, offsets) is tested under mocha (app/js-test/fork/loop-rings.test.js).

	OPTION: "loopRings",
	PARALLEL_OFFSET: 26,	// px between a loop hole and the tree hole joining the same two systems

	/** Rings on unless switched off (options.loopRings.enabled === false) */
	enabled: function(opts) {
		return !(opts && opts.loopRings && opts.loopRings.enabled === false);
	},

	/** Whether the current layout draws loops as rings (Graph always) */
	shown: function(opts) {
		return !!(opts && opts.chain && opts.chain.renderer === "graph") || loopRings.enabled(opts);
	},

	/** A hole's two signatures (tripwire.client): which system each is in, its id, name, signature ID and type (the
	hole's type on the side chain.nodes() gives it, K162 on the other) (chainGraph.sidesOf) */
	holeSides: function(holeId) {
		const client = typeof tripwire !== "undefined" && tripwire.client;
		const wormhole = client && client.wormholes && client.wormholes[holeId];
		if (!wormhole || !client.signatures) { return []; }
		const typed = wormhole.parent == "secondary" ? wormhole.secondaryID : wormhole.initialID;
		return [client.signatures[wormhole.initialID], client.signatures[wormhole.secondaryID]].filter(function(sig) { return !!sig; })
			.map(function(sig) {
				return { systemID: sig.systemID, id: sig.id, name: sig.name || "", signatureID: sig.signatureID || null,
					type: sig.id == typed ? wormhole.type : "K162" };
			});
	},

	/** Offsets of the holes that close loops: 0 when no other hole joins the same two systems, else away from the tree
	hole (which a tree layout draws in its own way) in alternating steps. edge -> px */
	offsets: function(graph, spacing) {
		spacing = spacing === undefined ? loopRings.PARALLEL_OFFSET : spacing;
		const groups = {}, out = new Map();
		const isTree = function(e) { return graph.byId[e.to].homeEdge === e || graph.byId[e.from].homeEdge === e; };
		(graph.visibleEdges || []).forEach(function(e) {
			const key = [String(e.from), String(e.to)].sort().join("~");
			(groups[key] = groups[key] || []).push(e);
		});
		Object.keys(groups).forEach(function(key) {
			const list = groups[key].slice().sort(function(a, b) { return (isTree(b) ? 1 : 0) - (isTree(a) ? 1 : 0); });
			list.forEach(function(e, i) { out.set(e, i === 0 ? 0 : (i % 2 ? 1 : -1) * Math.ceil(i / 2) * spacing); });
		});
		return out;
	},

	/** The input for a tree layout (chain-map-renderer-base.js) with loops as rings, or null when rings are off.
	@param map, lines chain.nodes() output; collapsed the collapsed system IDs; opts the user options
	@param holeSides optional (default: from tripwire.client), see chainGraph.build
	null too when nothing is merged (no loop): the layout then gets chain.nodes' rows exactly.
	A collapsed system's direct neighbours stay as rows (the layout builds and hides them, as without rings).
	@return { graph (chainGraph.analyse), map: { rows }, lines, extras: [{ edge, id, child, parent, line, offset }],
	layoutId(node) }: rows hold each shown system once, parents before children, re-parented to the tree of hole names;
	a row's id is the row id of the hole it hangs from (so size tags, preserve mass and rolling find that hole), its markup
	is chainGraph.nodeMarkup (name and ids of that hole, "also" elements for the others). extras are the holes that close
	loops, from the child end (the system the hole leads into) to the parent end. A hole joining the chains of two
	home systems that isn't in the tree is drawn as its row, a round copy (a loop row as chain.nodes() made it, or a
	system's own row while the system is drawn in the other chain, with an element id of its own; each home is its own
	map here, and a hole can't be drawn across maps). Lines
	carry the chain modifiers along the drawn tree (edge.mods). */
	forLayout: function(map, lines, collapsed, opts, holeSides) {
		if (!loopRings.enabled(opts) || !map || !Array.isArray(map.rows)) { return null; }
		const built = chainGraph.build(map, lines, holeSides || loopRings.holeSides);
		if (!built.merged) { return null; }	// no loop: the layout draws chain.nodes' rows as they are
		const graph = chainGraph.analyse(built, collapsed || [], { stubs: true, ownRoot: true });
		const layoutId = function(n) { return n.homeEdge ? n.homeEdge.id : n.id; };
		const modsOf = function(e) { return e.mods || (e.line && e.line[2]) || []; };
		const rootOf = function(n) { while (n.homeParent) { n = n.homeParent; } return n; };
		const isTree = function(e) { return graph.byId[e.to].homeEdge === e || graph.byId[e.from].homeEdge === e; };
		// Holes between two homes' chains that are not in the tree (a loop row, or a system's own row when it hangs from
		// the other home's chain by another hole): drawn as their row, a round copy, as with rings off (not an "also")
		const across = graph.visibleEdges.filter(function(e) {
			return !isTree(e) && rootOf(graph.byId[e.from]) !== rootOf(graph.byId[e.to]);
		});
		across.forEach(function(e) {
			const n = graph.byId[e.to];
			n.alsoEdges = n.alsoEdges.filter(function(a) { return a !== e; });
			n.alsoNames = n.alsoEdges.map(function(a) { return a.name; }).filter(function(name, i, all) { return name && all.indexOf(name) === i; });
		});
		const rows = [], out = [];
		graph.visible.slice().sort(function(a, b) { return a.depth - b.depth || a.index - b.index; }).forEach(function(n) {
			const id = layoutId(n);
			rows.push({ c: [{ v: id, f: chainGraph.nodeMarkup(n), systemID: n.systemID }, { v: n.homeParent ? layoutId(n.homeParent) : null }] });
			if (n.homeEdge) { out.push([id, layoutId(n.homeParent), modsOf(n.homeEdge), n.homeEdge.holeId]); }
		});
		const elementIds = {};
		rows.forEach(function(r) { const m = /^<div id=(['"])([^'"]*)\1/.exec(r.c[0].f); if (m) { elementIds[m[2]] = true; } });
		across.forEach(function(e) {
			const rowParent = graph.byId[e.reversed ? e.to : e.from], rowSystem = graph.byId[e.reversed ? e.from : e.to];
			// A loop row as chain.nodes() made it (round). A system's own row whose system is drawn elsewhere (re-hung in
			// the other home's chain): the same rule, a round copy, with an element id of its own
			let markup = e.markup;
			if (e.kind === "tree" && chainGraph.classesOf(markup).indexOf("loop") < 0) {
				markup = String(markup).replace(/class=(['"])node\b/, "class=$1node loop");
			}
			const m = /^<div id=(['"])([^'"]*)\1/.exec(markup);
			if (m && elementIds[m[2]]) { markup = markup.replace(/^<div id=(['"])[^'"]*\1/, "<div id=$1" + m[2] + "-copy$1"); }
			if (m) { elementIds[m[2]] = true; }
			rows.push({ c: [{ v: e.id, f: markup, systemID: rowSystem.systemID }, { v: layoutId(rowParent) }] });
			out.push([e.id, layoutId(rowParent), modsOf(e), e.holeId]);
		});
		const offsets = loopRings.offsets(graph);
		const extras = graph.visibleEdges.filter(function(e) { return !isTree(e) && across.indexOf(e) < 0; })
			.map(function(e) {
				const child = graph.byId[e.to], parent = graph.byId[e.from];
				return { edge: e, id: e.id, child: layoutId(child), parent: layoutId(parent),
					line: [e.id, layoutId(parent), modsOf(e), e.holeId], offset: offsets.get(e) || 0 };
			});
		return { graph: graph, map: { rows: rows }, lines: out, extras: extras, layoutId: layoutId };
	},

	/** The legacy Google org chart keeps chain.nodes' rows and draws each under its row parent (it collapses by row
	index): so each system's first row keeps its own hole (name, ids, line) and gets "also" elements for the loop rows'
	holes into that system; the loop rows stay (hidden after the draw, see paintOrgChart). null when rings are off.
	@return { graph, map (rows with new markup), hiddenIds: the loop rows' ids and their children's (gate routes) } */
	forOrgChart: function(map, lines, opts, holeSides) {
		if (!loopRings.enabled(opts) || !map || !Array.isArray(map.rows)) { return null; }
		const built = chainGraph.build(map, lines, holeSides || loopRings.holeSides);
		if (!built.merged) { return null; }	// no loop: Google draws chain.nodes' rows as they are
		const graph = chainGraph.analyse(built, [], { ownRoot: true });
		const rows = map.rows.map(function(row) {
			const n = row && row.c && row.c[0] ? graph.byId[row.c[0].v] : null;
			if (!n) { return row; }
			const also = graph.extras.filter(function(e) { return String(e.to) === String(n.id); });
			if (!also.length) { return row; }
			const copy = Object.assign({}, row);
			copy.c = [Object.assign({}, row.c[0], { f: chainGraph.withAlso(n.markup, chainGraph.alsoLine(n, also)) })].concat(row.c.slice(1));
			return copy;
		});
		// Hidden: the loop rows and what Google draws under them (gate routes to favourites / the viewed system)
		const hidden = {};
		graph.extras.forEach(function(e) { hidden[String(e.id)] = true; });
		map.rows.forEach(function(row) {	// parents come before their children
			const parent = row && row.c && row.c[1] ? row.c[1].v : null;
			if (parent !== null && parent !== undefined && hidden[String(parent)]) { hidden[String(row.c[0].v)] = true; }
		});
		const hiddenIds = map.rows.filter(function(row) { return row && row.c && row.c[0] && hidden[String(row.c[0].v)]; })
			.map(function(row) { return row.c[0].v; });
		return { graph: graph, map: Object.assign({}, map, { rows: rows }), hiddenIds: hiddenIds };
	},

	// ---- Browser drawing, shared by the tree layouts, the legacy org chart and the Graph layout ----

	/** Points along a drawn connection, from node.position to its parent: runs the renderer's drawConnection against a
	recording context */
	trace: function(renderer, node, steps) {
		steps = steps || 12;
		let cur = { x: node.position.x, y: node.position.y };
		const pts = [cur];
		const to = function(p) { cur = p; pts.push(p); };
		const noop = function() {};
		const ctx = {
			moveTo: function(x, y) { to({ x: x, y: y }); },
			lineTo: function(x, y) { to({ x: x, y: y }); },
			bezierCurveTo: function(a, b, c, d, x, y) {
				const p0 = cur;
				for (let s = 1; s <= steps; s++) { to(chainGraph.cubicPoint(p0, { x: a, y: b }, { x: c, y: d }, { x: x, y: y }, s / steps)); }
			},
			quadraticCurveTo: function(a, b, x, y) {
				const p0 = cur;
				for (let s = 1; s <= steps; s++) {
					const t = s / steps, u = 1 - t;
					to({ x: u * u * p0.x + 2 * u * t * a + t * t * x, y: u * u * p0.y + 2 * u * t * b + t * t * y });
				}
			},
			beginPath: noop, closePath: noop, stroke: noop, fill: noop, save: noop, restore: noop, setLineDash: noop
		};
		renderer.drawConnection.call(renderer, ctx, node);
		return pts;
	},

	/** A loop's ring as points: each of its holes' drawn connections, in ring order.
	drawn: Map edge -> { node: the drawn connection, startsAt: the graph node at its node.position end } */
	ringPoints: function(renderer, cycle, drawn) {
		const pts = [];
		cycle.edges.forEach(function(e, i) {
			const d = drawn.get(e);
			let p = loopRings.trace(renderer, d.node);
			if (d.startsAt !== cycle.nodes[i]) { p = p.slice().reverse(); }
			Array.prototype.push.apply(pts, p.slice(0, -1));
		});
		return pts;
	},

	hue: function(cycle) { return chainGraph.HUES[cycle.index % chainGraph.HUES.length]; },

	/** A faint tint per loop, behind the connections (ctx at the map's origin; cycle.points set) */
	fillRings: function(ctx, cycles) {
		(cycles || []).forEach(function(cycle) {
			if (!cycle.points || cycle.points.length < 3) { return; }
			const hue = loopRings.hue(cycle);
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
	},

	/** "Loop · N holes" chips (DOM) near each ring's middle, clear of boxes (nodes, connection tags, chips placed before).
	@param inner the map's inner container; before: the element to put them before (behind the nodes) @return chip boxes */
	addChips: function(inner, cycles, boxes, before) {
		const chipBoxes = [];
		(cycles || []).forEach(function(cycle) {
			if (!cycle.points || !cycle.points.length) { return; }
			const hue = loopRings.hue(cycle);
			const chip = document.createElement("div");
			chip.className = "graph-loop-chip";
			chip.textContent = "Loop · " + cycle.holes + " holes";
			chip.style.borderColor = "hsla(" + hue + ", 80%, 60%, 0.85)";
			chip.title = "A loop of " + cycle.holes + " holes: " + cycle.edges.map(function(e) { return e.name || "?"; }).join(" → ");
			inner.insertBefore(chip, before || null);
			const w = chip.offsetWidth || 90, h = chip.offsetHeight || 16;
			const at = chainGraph.chipSpot(chainGraph.centroid(cycle.points), w, h, boxes.concat(chipBoxes));
			chip.style.left = at.x + "px";
			chip.style.top = at.y + "px";
			chipBoxes.push({ x0: at.x - w / 2, y0: at.y - h / 2, x1: at.x + w / 2, y1: at.y + h / 2 });
		});
		return chipBoxes;
	},

	/** Box around the middle of a drawn connection, where its size / preserve mass / rolling tags go */
	tagBox: function(points) {
		const m = points[Math.floor(points.length / 2)];
		return { x0: m.x - 14, y0: m.y - 9, x1: m.x + 14, y1: m.y + 9 };
	},

	/** Light the fewest-jumps way home of a system on a loop on the overlay canvas, with its ways home above it; null
	clears it. view: { renderer, drawn (Map edge -> { node }), layoutOf(graph node) -> drawn node (position, domNode,
	requestedSize), overlay, fp: { cx, cy }, nodes: all drawn nodes of the map (only these are lit or cleared: each map of
	a tab, each Graph component, is a view of its own) } */
	light: function(view, gnode) {
		const overlay = view.overlay, ctx = overlay.getContext("2d"), mine = loopRings.nodesOf(view);
		ctx.setTransform(1, 0, 0, 1, 0, 0);
		ctx.clearRect(0, 0, overlay.width, overlay.height);
		view.nodes.forEach(function(n) { if (n.domNode) { n.domNode.classList.remove("graph-home-node"); } });
		$(overlay.parentNode).children(".graph-ways").remove();
		if (!gnode) { return; }
		if (typeof forkUsage !== "undefined" && !loopRings.trackedHover) {
			loopRings.trackedHover = true;
			forkUsage.track("loopRings", "hover");
		}
		const at = view.layoutOf(gnode);
		if (!at || !mine.has(at)) { return; }
		const text = chainGraph.waysHomeText(gnode.waysHome);
		if (text) {
			const label = document.createElement("div");
			label.className = "graph-ways";
			label.textContent = text;
			label.style.left = at.position.x + "px";
			label.style.top = (at.position.y - ((at.requestedSize && at.requestedSize.height) || 30) / 2 - 6) + "px";
			overlay.parentNode.appendChild(label);
		}
		ctx.translate(view.fp.cx, view.fp.cy);
		const styles = [chainGraph.HOME_PATH_CLASS];
		ctx.lineWidth = parseInt(propertyFromCssClass(styles, "border-width")) || 4;
		ctx.strokeStyle = propertyFromCssClass(styles, "border-top-color") || "#4cc3ff";
		ctx.shadowColor = ctx.strokeStyle;
		ctx.shadowBlur = 8;
		ctx.lineCap = "round";
		at.domNode.classList.add("graph-home-node");
		(gnode.wayHome || []).forEach(function(edge) {
			const d = view.drawn.get(edge);
			if (!d) { return; }	// not drawn on this map
			[edge.from, edge.to].forEach(function(id) {
				const n = view.graph.byId[id], l = n && view.layoutOf(n);
				if (l && l.domNode && mine.has(l)) { l.domNode.classList.add("graph-home-node"); }
			});
			ctx.beginPath();
			ctx.moveTo(d.node.position.x, d.node.position.y);
			(view.draw || view.renderer.drawConnection).call(view.renderer, ctx, d.node);
			ctx.stroke();
		});
	},

	/** An overlay canvas over a map's canvas (same size and place), for the lit way home */
	overlayFor: function(canvas) {
		const overlay = document.createElement("canvas");
		overlay.className = "map-drawing graph-overlay";
		overlay.width = canvas.width; overlay.height = canvas.height;
		["width", "height", "left", "top"].forEach(function(k) { overlay.style[k] = canvas.style[k]; });
		canvas.parentNode.insertBefore(overlay, canvas.nextSibling);
		return overlay;
	},

	/** The drawn nodes of a view, as a Set */
	nodesOf: function(view) {
		if (!view.nodeSet) { view.nodeSet = new Set(view.nodes || []); }
		return view.nodeSet;
	},

	/** Hover: light the way home of each system on a loop drawn on this view (map / Graph component); the other maps'
	systems keep their own view's hover */
	hoverAll: function(view) {
		const mine = loopRings.nodesOf(view);
		view.graph.visible.forEach(function(n) {
			if (!n.cycles || !n.cycles.length) { return; }
			const l = view.layoutOf(n);
			if (!l || !l.domNode || !mine.has(l)) { return; }
			l.domNode.classList.add("graph-on-loop");
			$(l.domNode).off(".loopRings").on("mouseenter.loopRings", function() { loopRings.light(view, n); })
				.on("mouseleave.loopRings", function() { loopRings.light(view, null); });
		});
	},

	// ---- Tree layouts (chain-map-renderer-base.js) ----

	/** The loop holes and rings of one of the base renderer's maps (after the nodes are placed, before the connections are
	drawn): the extra connection objects (shaped like the renderer's nodes, so size tags, preserve mass and rolling find
	them; node.loopCurve tells the renderer's drawConnection to draw the loop curve), the loops wholly on this map and
	their ring points. null when there is nothing to draw. */
	mapFor: function(renderer, map, nodesById, loops) {
		try {
			const graph = loops.graph;
			const layoutOf = function(n) { return nodesById[loops.layoutId(n)]; };
			const onMap = function(l) { return !!(l && l.map === map && l.position && l.domNode && l.domNode.style.display !== "none"); };
			const connections = [], drawn = new Map();
			loops.extras.forEach(function(x) {
				const child = nodesById[x.child], parent = nodesById[x.parent];
				if (!onMap(child) || !onMap(parent)) { return; }	// two homes' maps meeting: not drawn across maps
				const node = { id: x.id, loopEdge: true, position: child.position, parent: parent, connection: x.line,
					styles: ["connection"].concat(x.line[2] || []), domNode: child.domNode, requestedSize: child.requestedSize,
					systemID: child.systemID, circle: child.circle, radPosition: child.radPosition, map: map };
				node.loopCurve = renderer.loopCurve(child, parent, x.offset);
				connections.push(node);
				drawn.set(x.edge, { node: node, startsAt: graph.byId[x.edge.to] });
			});
			graph.visible.forEach(function(n) {
				const l = n.homeEdge && layoutOf(n);
				if (onMap(l)) { drawn.set(n.homeEdge, { node: l, startsAt: n }); }
			});
			const cycles = [];
			graph.components.forEach(function(c) {
				c.cycles.forEach(function(cy) { if (cy.edges.every(function(e) { return drawn.has(e); })) { cycles.push(cy); } });
			});
			cycles.forEach(function(cy) { cy.points = loopRings.ringPoints(renderer, cy, drawn); });
			if (!connections.length && !cycles.length) { return null; }
			return { graph: graph, connections: connections, drawn: drawn, cycles: cycles, layoutOf: layoutOf };
		} catch (e) {
			if (typeof console !== "undefined") { console.warn("loop rings: could not draw the loops", e); }
			return null;
		}
	},

	/** After a base renderer map is drawn: chips, the overlay canvas and the hover */
	finishMap: function(renderer, map, loopMap, fp) {
		try {
			const inner = map.innerContainer, canvas = inner.getElementsByTagName("canvas")[0];
			const nodes = [];
			loopMap.drawn.forEach(function(d) { if (nodes.indexOf(d.node) < 0 && !d.node.loopEdge) { nodes.push(d.node); } });
			loopMap.graph.visible.forEach(function(n) { const l = loopMap.layoutOf(n); if (l && l.map === map && nodes.indexOf(l) < 0) { nodes.push(l); } });
			const boxes = nodes.filter(function(l) { return l.position && l.requestedSize; }).map(function(l) {
				const w = l.requestedSize.width, h = l.requestedSize.height;
				return { x0: l.position.x - w / 2, y0: l.position.y - h / 2, x1: l.position.x + w / 2, y1: l.position.y + h / 2 };
			});
			loopMap.drawn.forEach(function(d) { boxes.push(loopRings.tagBox(loopRings.trace(renderer, d.node))); });
			loopRings.addChips(inner, loopMap.cycles, boxes, canvas.nextSibling);
			if (!loopMap.cycles.length) { return; }
			loopRings.drawnLoop();
			const view = { renderer: renderer, graph: loopMap.graph, drawn: loopMap.drawn, layoutOf: loopMap.layoutOf,
				overlay: loopRings.overlayFor(canvas), fp: fp, nodes: nodes };
			loopRings.hoverAll(view);
		} catch (e) {
			if (typeof console !== "undefined") { console.warn("loop rings: could not finish the map", e); }
		}
	},

	/** A loop hole's curve for the org chart layouts: within one layer an arc beside it, between layers an S whose bends
	sit halfway (the tree's own connections bend at the ends), pushed sideways by offset. axis "y": layers stacked
	top to bottom (New Org Chart top), "x": left to right (side). { c1, c2 } */
	orgCurve: function(p0, p3, offset, axis) {
		if (axis === "x") {
			const swap = function(p) { return { x: p.y, y: p.x }; };
			const c = chainGraph.curve(swap(p0), swap(p3), offset);
			return { c1: swap(c.c1), c2: swap(c.c2) };
		}
		return chainGraph.curve(p0, p3, offset);
	},

	/** Draw a loop hole (node.loopCurve) from node.position to its parent: the renderers' drawConnection call this first */
	drawLoopConnection: function(ctx, node) {
		const c = node.loopCurve;
		ctx.bezierCurveTo(c.c1.x, c.c1.y, c.c2.x, c.c2.y, node.parent.position.x, node.parent.position.y);
	},

	/** A map with a loop ring was drawn: the tip's trigger (chain.loop) */
	drawnLoop: function() {
		try { if (typeof forkHints !== "undefined") { forkHints.emit("chain.loop", {}); } } catch (e) { /* tips are optional */ }
	},

	// ---- Legacy Google org chart (chain-map-renderer-orgchart.js), best effort ----

	/** The loop holes' markers on the legacy org chart's layer: size tag, preserve mass, rolling, side by side at the
	middle of each loop hole (their own placeOnOrgChart puts them in table cells, and the loop rows' cells are hidden).
	Run after paintOrgChart and whenever those features place their markers again. */
	placeOrgChartMarkers: function(prepared) {
		if (prepared === undefined) {
			const r = typeof chain !== "undefined" && chain && chain.renderer;
			prepared = r && r.loopRingsOrgChart;
		}
		$("#chainMap .loop-rings-marker").remove();
		const host = document.querySelector("#chainMap .loop-rings-orgchart");
		if (!prepared || !prepared.markerSpots || !host) { return; }
		try {
			const tags = typeof sizeTags !== "undefined" ? sizeTags.tagsByNodeId(prepared.map) : {};
			const pm = typeof preserveMass !== "undefined" && preserveMass.enabled(preserveMass.options()) ? preserveMass.flags : {};
			const rolling = typeof holeRolling !== "undefined" && holeRolling.enabled(holeRolling.options()) ? holeRolling.flags : {};
			prepared.markerSpots.forEach(function(spot) {
				const html = [];
				const at = function(i) { return { left: spot.x + i * 20, top: spot.y }; };
				if (tags[spot.rowId]) {
					const p = at(html.length);
					html.push(sizeTags.tagHtml(tags[spot.rowId], "size-tag-connector loop-rings-marker", "left: " + Math.round(p.left) + "px; top: " + Math.round(p.top) + "px"));
				}
				if (pm[String(spot.holeId)]) { html.push(preserveMass.markerHtml(pm[String(spot.holeId)], "pm-centred loop-rings-marker", at(html.length))); }
				if (rolling[String(spot.holeId)]) { html.push(holeRolling.markerHtml(rolling[String(spot.holeId)], "hr-centred loop-rings-marker", at(html.length))); }
				if (html.length) { host.insertAdjacentHTML("beforeend", html.join("")); }
			});
		} catch (e) {
			if (typeof console !== "undefined") { console.warn("loop rings: could not place the loop holes' markers", e); }
		}
	},

	/** Whether the chain map shows a round copy (a hole between two homes' chains with rings on, or rings off) */
	roundCopyShown: function() {
		if (typeof document === "undefined") { return false; }
		return Array.prototype.some.call(document.querySelectorAll("#chainMap div.node.loop"), function(el) {
			return !!el.offsetParent && getComputedStyle(el).visibility !== "hidden";
		});
	},

	/** After the Google org chart has drawn (and after a collapse or resize): hide the loop copies and their connector
	line, and draw the loop holes, rings, chips and the hover on a canvas over the chart, from the node divs' places.
	Systems hidden by Google's own collapse are skipped. */
	paintOrgChart: function(prepared) {
		const chart = document.getElementById("chainMap");
		$("#chainMap .loop-rings-orgchart").remove();
		if (!prepared || !chart) { return; }
		try {
			const table = chart.querySelector("table.google-visualization-orgchart-table");
			if (!table) { return; }
			// Hide the round copies (no gap: Google keeps their cell, so they are only made invisible) and their line
			prepared.hiddenIds.forEach(function(id) {
				const $node = $("#chainMap #node" + id);
				if (!$node.length) { return; }
				$node.css("visibility", "hidden");
				const $td = $node.parent();
				const index = Math.ceil(($td[0].cellIndex + 1) / 2 - 1);
				const cell = $td.parent().prev().children("td.google-visualization-orgchart-lineleft, td.google-visualization-orgchart-lineright")[index];
				if (cell) { $(cell).addClass("loop-rings-hidden-line"); }
			});
			const graph = prepared.graph;
			if (getComputedStyle(chart).position === "static") { chart.style.position = "relative"; }
			const box = chart.getBoundingClientRect();
			const scale = chart.offsetWidth ? box.width / chart.offsetWidth : 1;	// the chain zoom scales the chart
			const host = document.createElement("div");
			host.className = "loop-rings-orgchart";
			host.style.width = chart.scrollWidth + "px";
			host.style.height = chart.scrollHeight + "px";
			chart.appendChild(host);
			const canvas = document.createElement("canvas");
			canvas.className = "loop-rings-canvas";
			canvas.width = chart.scrollWidth; canvas.height = chart.scrollHeight;
			canvas.style.width = canvas.width + "px"; canvas.style.height = canvas.height + "px";
			host.appendChild(canvas);
			const places = {};
			const placeOf = function(n) {
				if (places[n.id] !== undefined) { return places[n.id]; }
				const el = document.querySelector("#chainMap #node" + n.id);
				if (!el || !el.offsetParent || el.style.visibility === "hidden") { return (places[n.id] = null); }
				const r = el.getBoundingClientRect();
				return (places[n.id] = { position: { x: (r.left - box.left + r.width / 2) / scale - chart.clientLeft + chart.scrollLeft, y: (r.top - box.top + r.height / 2) / scale - chart.clientTop + chart.scrollTop },
					requestedSize: { width: r.width / scale, height: r.height / scale }, domNode: el.parentNode, systemID: n.systemID });
			};
			// Connections the canvas knows: the loop rows' holes (Google draws the rest), as straight-ish curves
			const renderer = { drawConnection: function(ctx, node) {
				if (node.loopCurve) { return loopRings.drawLoopConnection(ctx, node); }
				ctx.lineTo(node.parent.position.x, node.parent.position.y);
			} };
			const drawn = new Map(), loopConns = [];
			graph.edges.forEach(function(e) {
				const a = placeOf(graph.byId[e.to]), b = placeOf(graph.byId[e.from]);
				if (!a || !b) { return; }
				const node = { position: a.position, parent: b, styles: ["connection"].concat((e.line && e.line[2]) || []) };
				if (e.kind === "extra") {
					node.edge = e;
					node.loopCurve = loopRings.orgCurve(a.position, b.position, 0, "y");
					loopConns.push(node);
				}
				drawn.set(e, { node: node, startsAt: graph.byId[e.to] });
			});
			const ctx = canvas.getContext("2d");
			const cycles = [];
			(graph.components || []).forEach(function(c) {
				c.cycles.forEach(function(cy) { if (cy.edges.every(function(e) { return drawn.has(e); })) { cycles.push(cy); } });
			});
			cycles.forEach(function(cy) { cy.points = loopRings.ringPoints(renderer, cy, drawn); });
			loopRings.fillRings(ctx, cycles);
			const weight = (options.chain && options.chain.lineWeight) || 1;
			loopConns.forEach(function(c) {
				ctx.save();
				ctx.beginPath();
				ctx.moveTo(c.position.x, c.position.y);
				renderer.drawConnection(ctx, c);
				ctx.lineWidth = weight * parseInt(propertyFromCssClass(c.styles, "border-width")) || 2;
				ctx.strokeStyle = propertyFromCssClass(c.styles, "border-top-color");
				ctx.setLineDash({ dashed: [5, 3], dotted: [1.5, 4], double: [1.5, 9] }[propertyFromCssClass(c.styles, "border-top-style")] || []);
				ctx.stroke();
				ctx.restore();
			});
			// The loop holes' size tag, preserve-mass and rolling markers go at their middle (placeOrgChartMarkers)
			prepared.markerSpots = loopConns.map(function(c) {
				const pts = loopRings.trace(renderer, c), mid = pts[Math.floor(pts.length / 2)];
				return { rowId: c.edge.id, holeId: c.edge.holeId, x: mid.x, y: mid.y };
			});
			loopRings.placeOrgChartMarkers(prepared);
			const nodes = graph.visible.map(placeOf).filter(function(p) { return !!p; });
			const boxes = nodes.map(function(l) {
				return { x0: l.position.x - l.requestedSize.width / 2, y0: l.position.y - l.requestedSize.height / 2,
					x1: l.position.x + l.requestedSize.width / 2, y1: l.position.y + l.requestedSize.height / 2 };
			});
			loopRings.addChips(host, cycles, boxes, null);
			if (!cycles.length) { return; }
			loopRings.drawnLoop();
			const overlay = document.createElement("canvas");
			overlay.className = "loop-rings-canvas";
			overlay.width = canvas.width; overlay.height = canvas.height;
			overlay.style.width = canvas.style.width; overlay.style.height = canvas.style.height;
			host.appendChild(overlay);
			loopRings.hoverAll({ renderer: renderer, graph: graph, drawn: drawn, layoutOf: placeOf, overlay: overlay,
				fp: { cx: 0, cy: 0 }, nodes: nodes });
		} catch (e) {
			if (typeof console !== "undefined") { console.warn("loop rings: could not draw on the org chart", e); }
		}
	}
};

if (typeof $ === "function" && typeof document !== "undefined") {
	$(function() {
		if (typeof forkSettings !== "undefined") {
			forkSettings.register({
				section: "chain", order: 100, id: "loopRings-enabled", type: "checkbox", key: "loopRings",
				label: "Loops:", text: "Draw loops as rings",
				hint: "Each system once: a hole back to a system already on the chain is drawn to it and the loop is shaded. Off: a round copy of the system. The Graph layout always draws rings.",
				keywords: "loop ring round copy also",
				get: function(o) { return loopRings.enabled(o); },
				set: function(o, on) { o.loopRings = { enabled: on }; }
			});
		}
		// Map key: the rings and the way home whenever they are drawn
		if (typeof forkLegend !== "undefined") {
			const where = "Settings > Chain Map > Draw loops as rings";
			forkLegend.register({
				id: "graphLoopRing", group: "connections", order: 200, title: "Loop ring",
				text: "A shaded ring is a loop: two ways to the same system. The chip says how many holes go round it; the system's other hole names show as \"also ...\".",
				where: where, enabled: loopRings.shown,
				sample: function() {
					return "<span class='graph-legend-ring'><span class='graph-loop-chip graph-legend-chip'>Loop · 5 holes</span></span>";
				}
			});
			forkLegend.register({
				id: "graphWayHome", group: "connections", order: 210, title: "Shortest way home",
				text: "Hover a system on a loop to light its way home through the fewest holes; the label compares both ways.",
				where: where, enabled: loopRings.shown,
				sample: function() { return forkLegend.line(chainGraph.HOME_PATH_CLASS); }
			});
		}
		// Tip: hovering a system on a ring is easy to miss
		if (typeof forkHints !== "undefined") {
			forkHints.register({
				id: "loopRings.hover", feature: "loopRings", section: "chain",
				trigger: "chain.loop", kind: "callout", placement: "bottom",
				eligible: function(ctx) { return loopRings.shown(ctx.options); },
				// the first system on a ring that is on screen (the first in the DOM may be scrolled out of view); in the tree
				// layouts the marked element is a zero-size positioned wrapper, so anchor on the node box inside it
				anchor: function() {
					const all = $("#chainMap .graph-on-loop:visible").get().map(function(el) {
						return el.offsetWidth ? el : (el.querySelector(".node") || el);
					});
					const seen = typeof forkHintsUI !== "undefined" ? all.filter(function(el) { return forkHintsUI.visible(el); }) : all;
					return seen[0] || null;
				},
				title: "Loops as rings",
				body: "Your chain has a loop, shaded as a ring. Hover a system on it to light its shortest way home and compare the "
					+ "two ways round. Settings > Chain Map > Draw loops as rings switches the rings off.\n\nTurn tips off in Settings > General.",
				priority: 45, maxShows: 2, cooldownHours: 72
			});
		}
		// The loop holes' markers follow whenever size tags / preserve mass / rolling place theirs on the legacy chart
		if (typeof sizeTags !== "undefined" && typeof sizeTags.placeOnOrgChart === "function" && !sizeTags.placeOnOrgChart.loopRingsWrapped) {
			const place = sizeTags.placeOnOrgChart;
			sizeTags.placeOnOrgChart = function() {
				const result = place.apply(this, arguments);
				// after preserve mass and rolling (they wrap this too, and clear every marker of theirs first)
				setTimeout(function() { loopRings.placeOrgChartMarkers(); }, 0);
				return result;
			};
			sizeTags.placeOnOrgChart.loopRingsWrapped = true;
		}
		// The legacy org chart's overlay follows the chart when the window is resized (once it has settled)
		let resizeTimer = null;
		$(window).on("resize.loopRings", function() {
			clearTimeout(resizeTimer);
			resizeTimer = setTimeout(function() {
				const r = typeof chain !== "undefined" && chain && chain.renderer;
				if (r && r.loopRingsOrgChart) { loopRings.paintOrgChart(r.loopRingsOrgChart); }
			}, 150);
		});
	});
}
