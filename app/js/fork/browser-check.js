const browserCheck = {
	// Fork-owned: "Check my browser" and warnings when something in the browser stops what tracking and the Auto-Mapper
	// need. Ad blockers and antivirus web protection (ESET, Avast, Kaspersky...) block or change requests and scripts, and
	// browsers freeze or discard background tabs; Tripwire used to fail silently in all of these.
	// Part A (passive, no extra requests; Settings > General, options.browserCheck.enabled, missing = on): one pop-up per
	// problem kind per session for requests to Tripwire's server or ESI that look blocked or changed, scripts that failed to
	// load, the browser pausing the tab, and a wormhole jump while the Auto-Mapper is off.
	// Part B (on demand: Settings > General button, Ctrl+K "Check my browser"): a checklist dialog with a plain-text report.
	// Scripts and styles that fail before this bundle runs are caught by a small inline listener in tripwire.php
	// (window.twLoadErrors); the outcome of every automapper call comes from automapState.last (automapper.js).
	// Keep `const browserCheck` on the first line: the test helper strips it to define a global.

	WINDOW_MS: 120000,		// failures of one endpoint are counted over this long
	THRESHOLD: 3,			// ...and this many in a row (no success between) look targeted
	TICK_MS: 5000,
	GAP_VISIBLE_MS: 30000,	// a timer gap this long while the tab is visible: the browser paused the page
	GAP_HIDDEN_MS: 120000,	// hidden tabs run timers once a minute (Chrome's throttling): only a longer gap counts
	LONG_GAP_MS: 3600000,	// a longer pause is most likely the computer asleep overnight: counted, no pop-up
	CHECK_AFTER_LOAD_MS: 8000,	// scripts are checked this long after the page loaded (Google Charts loads late)
	NOTICE_MS: 30000,
	LOG_CAP: 40,
	CULPRIT: "an ad blocker or antivirus web protection (ESET, Avast, Kaspersky, uBlock...)",
	YOUR: "your ad blocker or antivirus web protection",
	FIX: "Add this Tripwire site to its exclusions (allow list), then reload Tripwire.",
	STATS_PATH: "fork_events.php",
	// Script hosts that belong on the page besides Tripwire's own and its CDN: Google Charts and the optional GA4 tag
	SCRIPT_HOSTS: ["gstatic.com", "google.com", "googleapis.com", "googletagmanager.com", "google-analytics.com"],
	// What the Auto-Mapper and tracking need (getters: `const` globals aren't on window, and one whose script stopped
	// before it is still uninitialised, which throws); missing = part of the app didn't load
	CRITICAL: {
		"tripwire.EVE": function() { return tripwire.EVE; },
		"tripwire.autoMapper": function() { return tripwire.autoMapper; },
		"tripwire.esi.location": function() { return tripwire.esi.location; },
		"tripwire.refresh": function() { return tripwire.refresh; },
		"chain": function() { return chain; },
		"systemAnalysis": function() { return systemAnalysis; },
		"automapperRejump": function() { return automapperRejump; },
		"automapperUndo": function() { return automapperUndo; },
		"forkSettings": function() { return forkSettings; }
	},
	RESULTS: {
		"off": "the Auto-Mapper button was off",
		"not-tracking": "no character was being tracked",
		"pending-dialog": "a \"Which Signature?\" question was still open",
		"unknown-system": "a system wasn't known",
		"same-system": "it was the same system",
		"special-region": "it was abyssal or other special space",
		"jita-amarr": "Jita and Amarr are never mapped (likely a pod)",
		"docked": "the character was docked",
		"pod": "the character was in a pod",
		"gate": "it was a stargate jump",
		"connection-exists": "the connection was already on the map",
		"both-in-chain": "both systems were already in the chain",
		"linked": "linked to a signature already on the map",
		"picker": "asked which signature it was",
		"new-hole": "mapped as a new hole",
		"error": "the Auto-Mapper failed with an error"
	},
	STATUS_ORDER: { fail: 0, warn: 1, info: 2, pass: 3 },

	// ---- Pure logic (tested under mocha) ----

	/** Warnings on (missing = on) */
	enabled: function(opts) {
		const o = opts && opts.browserCheck;
		return !(o && typeof o === "object" && o.enabled === false);
	},

	escape: function(s) {
		return String(s === undefined || s === null ? "" : s).replace(/[&<>"']/g, function(c) {
			return { "&": "&amp;", "<": "&lt;", ">": "&gt;", "\"": "&quot;", "'": "&#39;" }[c];
		});
	},

	/** {protocol, host, path} of a URL (relative ones against origin), or null. Never keeps the query (tokens). */
	parseUrl: function(url, origin) {
		const s = String(url === undefined || url === null ? "" : url);
		const m = /^([a-z][a-z0-9+.-]*:)?\/\/([^\/?#]*)([^?#]*)/i.exec(s);
		if (m) { return { protocol: (m[1] || "").toLowerCase(), host: m[2].toLowerCase(), path: m[3] || "/" }; }
		if (/^[a-z][a-z0-9+.-]*:/i.test(s)) { return null; }	// data:, blob:, javascript:
		const o = /^([a-z][a-z0-9+.-]*:)\/\/([^\/?#]*)/i.exec(String(origin || ""));
		if (!o) { return null; }
		const path = s.split(/[?#]/)[0];
		return { protocol: o[1].toLowerCase(), host: o[2].toLowerCase(), path: path.charAt(0) === "/" ? path : "/" + path };
	},

	/**
	 * Which endpoint a request is for: {key, kind, id}. kind: own (Tripwire's server; key = file name, e.g. refresh.php),
	 * stats (usage statistics, never a warning), esi (a character's location / ship / online; key esi:<route>, id the
	 * character), esiOther (other ESI routes), other (any other host). null for what can't be read.
	 */
	endpointOf: function(url, origin) {
		const u = browserCheck.parseUrl(url, origin);
		const o = browserCheck.parseUrl(origin || "", origin);
		if (!u) { return null; }
		if (u.host === "esi.evetech.net") {
			const m = /^\/(?:v\d+\/|latest\/)?characters\/(\d+)\/(location|ship|online)\/?$/i.exec(u.path);
			return m ? { key: "esi:" + m[2].toLowerCase(), kind: "esi", id: m[1] } : { key: "esi:other", kind: "esiOther" };
		}
		if (o && u.host === o.host) {
			const file = u.path.split("/").pop() || "/";
			return { key: file, kind: file === browserCheck.STATS_PATH ? "stats" : "own" };
		}
		return { key: "other:" + u.host, kind: "other" };
	},

	/**
	 * What an answer says: ok | blocked (never reached a server: status 0, not aborted or timed out) | changed (a 2xx whose
	 * body wasn't what was asked for, e.g. an HTML page instead of JSON) | error (the server's own error) | ignore.
	 */
	classify: function(ok, status, statusText, thrown) {
		if (ok) { return "ok"; }
		const s = String(statusText || ""), t = String(thrown && thrown.name ? thrown.name : thrown || "");
		if (s === "abort" || t === "abort" || s === "canceled" || s === "timeout" || t === "timeout") { return "ignore"; }
		const st = Number(status) || 0;
		if (!st) { return "blocked"; }
		if ((st >= 200 && st < 300) || st === 304 || s === "parsererror" || t === "parsererror" || t === "SyntaxError") {
			return st >= 400 ? "error" : "changed";
		}
		return "error";
	},

	/** Adds a result to log ({key: [{at, r}]}); keeps WINDOW_MS and LOG_CAP per key. Returns the log. */
	record: function(log, key, result, now) {
		const out = log || {};
		const since = now - browserCheck.WINDOW_MS;
		const list = (out[key] || []).filter(function(e) { return e.at >= since; });
		list.push({ at: now, r: result });
		out[key] = list.slice(-browserCheck.LOG_CAP);
		return out;
	},

	/**
	 * Does this endpoint look blocked or changed on purpose (not offline)? THRESHOLD failures of one kind since its last
	 * success, the newest of them its latest answer, within WINDOW_MS, the browser online and some other endpoint answering
	 * after this run of failures began (a success from before it says nothing: a network drop or a server restart fails
	 * everything from then on). Returns {kind: "blocked"|"changed", count} or null.
	 */
	suspect: function(log, key, now, online) {
		if (online === false || !log) { return null; }
		const since = now - browserCheck.WINDOW_MS;
		const own = (log[key] || []).filter(function(e) { return e.at >= since; });
		if (!own.length) { return null; }
		const last = own[own.length - 1].r;
		if (last !== "blocked" && last !== "changed") { return null; }
		let n = 0, runStart = own[own.length - 1].at;
		for (let i = own.length - 1; i >= 0; i--) {
			if (own[i].r === "ok") { break; }
			runStart = own[i].at;
			if (own[i].r === last) { n++; }
		}
		if (n < browserCheck.THRESHOLD) { return null; }
		const othersOk = Object.keys(log).some(function(k) {
			return k !== key && (log[k] || []).some(function(e) { return e.r === "ok" && e.at > runStart && e.at >= since; });
		});
		return othersOk ? { kind: last, count: n } : null;
	},

	/** Is ESI itself failing? The newest answer of its other routes (the TQ status poll, /status/) in the window was a real
	 *  HTTP error (classify: "error", a non-zero status). A status 0 there doesn't count: blocking the whole
	 *  esi.evetech.net host (the usual ad blocker / antivirus case) fails /status/ the same way. */
	esiDown: function(log, now) {
		const since = now - browserCheck.WINDOW_MS;
		const list = ((log && log["esi:other"]) || []).filter(function(e) { return e.at >= since; });
		return list.length > 0 && list[list.length - 1].r === "error";
	},

	/** A timer gap long enough to mean the browser paused the page: its length in ms, else 0 */
	gap: function(prevTick, now, hidden) {
		if (typeof prevTick !== "number" || !(now > prevTick)) { return 0; }
		const ms = now - prevTick;
		return ms > (hidden ? browserCheck.GAP_HIDDEN_MS : browserCheck.GAP_VISIBLE_MS) ? ms : 0;
	},

	/** Pop-up for a pause of ms, or null: none for very long ones. browser: the tab was hidden before it, or froze. */
	pauseNotice: function(ms, browser) {
		return ms > browserCheck.LONG_GAP_MS ? null : { ms: ms, browser: !!browser };
	},

	/** "45s", "3m", "1h 5m" */
	duration: function(ms) {
		const s = Math.max(0, Math.round((Number(ms) || 0) / 1000));
		if (s < 60) { return s + "s"; }
		const m = Math.round(s / 60);
		if (m < 60) { return m + "m"; }
		return Math.floor(m / 60) + "h" + (m % 60 ? " " + (m % 60) + "m" : "");
	},

	/** "12s ago" / "never" */
	ago: function(at, now) {
		return typeof at === "number" && at > 0 ? browserCheck.duration(now - at) + " ago" : "never";
	},

	/** Character name without upstream's tracking visibility suffix ("Name|P" -> "Name") */
	baseName: function(name) {
		return name === undefined || name === null ? "" : String(name).split("|")[0].trim();
	},

	/** Would the Auto-Mapper have mapped this jump if it had been on? (multi-track.js's mirror of automapper.js) */
	mappable: function(from, to, char, ctx) {
		if (typeof multiTrack !== "undefined" && multiTrack.isMappableJump) { return multiTrack.isMappableJump(from, to, char, ctx); }
		const systems = ctx && ctx.systems;
		return !!(from && to && from != to && systems && systems[from] && systems[to]);
	},

	/** Names whose getter ({name: fn}) throws or gives nothing */
	missingGlobals: function(getters) {
		const g = getters || browserCheck.CRITICAL;
		return Object.keys(g).filter(function(name) {
			try { const v = g[name](); return v === undefined || v === null; } catch (e) { return true; }
		});
	},

	/** Hosts (or extension schemes) of page scripts that aren't Tripwire's, its CDN's or Google's: often injected */
	foreignScripts: function(srcs, origin, cdn) {
		const own = browserCheck.parseUrl(origin || "", origin);
		const cdnHost = String(cdn || "").toLowerCase().replace(/^[a-z]+:\/\//, "").split("/")[0];
		const seen = {};
		(srcs || []).forEach(function(src) {
			const u = browserCheck.parseUrl(src, origin);
			let label = null;
			if (!u) {
				const scheme = /^([a-z][a-z0-9+.-]*):/i.exec(String(src || ""));
				if (scheme && /extension$/i.test(scheme[1])) { label = scheme[1].toLowerCase() + "://"; }
			} else if (/extension:$/.test(u.protocol)) {
				label = u.protocol + "//" + u.host;
			} else if (!(own && u.host === own.host) && u.host !== cdnHost &&
				!browserCheck.SCRIPT_HOSTS.some(function(h) { return u.host === h || u.host.slice(-h.length - 1) === "." + h; })) {
				label = u.host;
			}
			if (label) { seen[label] = true; }
		});
		return Object.keys(seen).sort();
	},

	/** Failed loads as short labels ("script www.gstatic.com/charts/loader.js"), no query strings */
	loadErrorLabels: function(errors, origin) {
		const seen = {};
		(errors || []).forEach(function(e) {
			const u = browserCheck.parseUrl(e && e.url, origin);
			const what = String(e && e.tag || "").toUpperCase() === "LINK" ? "style" : "script";
			seen[what + " " + (u ? u.host + u.path : "(unknown)")] = true;
		});
		return Object.keys(seen);
	},

	/** Does the chain map renderer in use need Google Charts? */
	rendererNeedsGoogle: function(renderer) {
		return renderer === "orgChart";
	},

	/** The pop-up's wording for a problem: {title, text} (plain text) */
	noticeText: function(kind, info) {
		const i = info || {};
		const culprit = browserCheck.CULPRIT;
		switch (kind) {
			case "server":
				return { title: "Tripwire's server requests are " + (i.kind === "changed" ? "being changed" : "being blocked"),
					text: "Requests to " + (i.key || "Tripwire's server") + " keep " + (i.kind === "changed" ? "coming back changed" : "failing") +
						" while others work: " + culprit + " is probably stopping them, so the map and tracking may not update. " + browserCheck.FIX };
			case "esi":
				return { title: "ESI requests keep failing",
					text: "Your characters' location requests to ESI (esi.evetech.net) fail before reaching it while Tripwire's server answers, so jumps " +
						"aren't seen. Either ESI is down, or " + culprit + " is blocking esi.evetech.net: if it lasts, allow esi.evetech.net and this site in " +
						browserCheck.YOUR + "." };
			case "scripts":
				return { title: "Part of Tripwire didn't load",
					text: (i.google ? "Google Charts (www.gstatic.com) was blocked" : "Some of Tripwire's scripts didn't load") +
						": " + culprit + " is probably blocking it." + (i.renderer ? " The chain map can't draw with the \"Old legacy org chart\" layout." : "") +
						" " + browserCheck.FIX };
			case "paused":
				if (!i.browser) {
					return { title: "Tripwire was paused for " + browserCheck.duration(i.ms),
						text: "The computer or browser was asleep, so jumps in that time weren't mapped." };
				}
				return { title: "The browser paused Tripwire for " + browserCheck.duration(i.ms),
					text: "Jumps in that time weren't mapped. Browsers put background tabs to sleep to save memory; exempt this site: " +
						"Chrome Settings > Performance > \"Always keep these sites active\", Edge Settings > System and performance > " +
						"\"Never put these sites to sleep\"." };
			case "discarded":
				return { title: "The browser closed and reloaded Tripwire's tab",
					text: "Jumps while it was closed weren't mapped. Exempt this site from tab sleeping: Chrome Settings > Performance > " +
						"\"Always keep these sites active\", Edge Settings > System and performance > \"Never put these sites to sleep\"." };
			case "automapper":
				return { title: "The Auto-Mapper is off",
					text: (i.name || "Your character") + " jumped " + (i.fromName || "?") + " → " + (i.toName || "?") +
						", but the Auto-Mapper is off, so the hole wasn't added to the map." };
		}
		return { title: "", text: "" };
	},

	/** The Auto-Mapper's last outcome in words */
	resultText: function(code) {
		return browserCheck.RESULTS[code] || String(code || "");
	},

	/**
	 * The checklist from a snapshot of the page (env), no DOM. Each row {id, title, status: pass|warn|fail|info, text, fix}.
	 * env: {now, version, missing: [], loadErrors: [labels], google, renderer, online,
	 *  server: {lastOkAt, blocked, changed, suspect}, stats: "ok"|"blocked"|"changed"|"error"|null, statsOn,
	 *  esiStatus: "ok"|"blocked"|"error"|null (null = not asked), esiPlayers, active: {id, name} | null,
	 *  location: {lastOkAt, blocked, backoff: {stopped, kind, until}} | null,
	 *  automap: {on, tracking, lastMoveAt, last: {at, from, to, result}, fromName, toName},
	 *  paused: {count, longestMs, discarded}, adblock: true|false|null, foreign: [hosts]}
	 */
	checks: function(env) {
		const e = env || {};
		const now = e.now || 0;
		const rows = [];
		const add = function(id, title, status, text, fix) { rows.push({ id: id, title: title, status: status, text: text, fix: fix || "" }); };

		// 1. Scripts
		const missing = e.missing || [], errs = e.loadErrors || [];
		const needsGoogle = browserCheck.rendererNeedsGoogle(e.renderer);
		if (missing.length) {
			add("scripts", "Scripts", "fail", "Missing: " + missing.join(", ") + (errs.length ? ". Failed to load: " + errs.join(", ") : "") + ".",
				browserCheck.FIX + " Then run this check again.");
		} else if (!e.google) {
			add("scripts", "Scripts", needsGoogle ? "fail" : "warn",
				"Google Charts (www.gstatic.com) didn't load" + (errs.length ? " (" + errs.join(", ") + ")" : "") + ". " +
				(needsGoogle ? "The chain map's \"Old legacy org chart\" layout needs it, so the map can't draw." : "Only the activity graph needs it; the map works."),
				"Allow www.gstatic.com in " + browserCheck.YOUR + (needsGoogle ? ", or pick another map layout in Settings > Chain Map." : "."));
		} else if (errs.length) {
			add("scripts", "Scripts", "warn", "Loaded, but these failed: " + errs.join(", ") + ".", browserCheck.FIX);
		} else {
			add("scripts", "Scripts", "pass", "Tripwire " + (e.version || "") + " and Google Charts loaded.");
		}

		// 2. Tripwire's server
		const sv = e.server || {};
		if (sv.suspect) {
			add("server", "Tripwire server", "fail", "Requests to " + sv.suspect.key + " keep " + (sv.suspect.kind === "changed" ? "coming back changed" : "failing") +
				" while others work (last answer " + browserCheck.ago(sv.lastOkAt, now) + ").",
				"Probably " + browserCheck.CULPRIT + ". " + browserCheck.FIX);
		} else if (!sv.lastOkAt || now - sv.lastOkAt > 60000) {
			add("server", "Tripwire server", "fail", "No answer from Tripwire's server (last " + browserCheck.ago(sv.lastOkAt, now) + ")" +
				(e.online === false ? "; the browser says it is offline." : "."),
				e.online === false ? "Check your internet connection." : "Reload Tripwire. If it stays like this, " + browserCheck.CULPRIT + " may be blocking it.");
		} else if (sv.blocked || sv.changed) {
			add("server", "Tripwire server", "warn", "Answering (last sync " + browserCheck.ago(sv.lastOkAt, now) + "), but " +
				(sv.blocked || 0) + " request(s) failed and " + (sv.changed || 0) + " came back changed this session.",
				"If the map often stops updating, " + browserCheck.CULPRIT + " may be interfering. " + browserCheck.FIX);
		} else {
			add("server", "Tripwire server", "pass", "Last sync " + browserCheck.ago(sv.lastOkAt, now) + ", no failures this session.");
		}

		// 3. Usage statistics (info only)
		if (e.statsOn === false) {
			add("stats", "Usage statistics", "info", "Turned off in Settings > General.");
		} else if (e.stats === "ok") {
			add("stats", "Usage statistics", "info", "Reachable.");
		} else if (e.stats) {
			add("stats", "Usage statistics", "info", "Blocked or failing (ad blockers often block these). Harmless: nothing else depends on it.");
		} else {
			add("stats", "Usage statistics", "info", "Not checked.");
		}

		// 4. ESI
		if (e.esiStatus === "blocked") {
			add("esi", "ESI (esi.evetech.net)", "warn", "Can't reach ESI from this browser: it is blocked, or ESI is down.",
				"If EVE's servers are up, allow esi.evetech.net and this site in " + browserCheck.YOUR + " (ESET, Avast, Kaspersky, uBlock...).");
		} else if (e.esiStatus === "error") {
			add("esi", "ESI (esi.evetech.net)", "warn", "ESI answered with an error: EVE's servers may be down or in downtime.", "Try again later.");
		} else if (!e.active) {
			add("esi", "ESI (esi.evetech.net)", e.esiStatus === "ok" ? "pass" : "info",
				(e.esiStatus === "ok" ? "Reachable" + (typeof e.esiPlayers === "number" ? " (" + e.esiPlayers + " players online)" : "") + ". " : "") +
				"No character is being tracked.", "Click a character in the Tracking panel to track it.");
		} else {
			const loc = e.location || {};
			const bo = loc.backoff || {};
			const who = (e.esiStatus === "ok" ? "ESI reachable. " : "") + (e.active.name || "The tracked character");
			if (bo.stopped) {
				add("esi", "ESI (esi.evetech.net)", "fail", who + "'s location: ESI rejected the login (token).",
					"Log the character in again (Tracking panel, + / EVE SSO).");
			} else if (loc.blocked >= browserCheck.THRESHOLD && (!loc.lastOkAt || now - loc.lastOkAt > 60000)) {
				add("esi", "ESI (esi.evetech.net)", e.esiStatus === "ok" ? "fail" : "warn", who + "'s location requests keep failing before reaching ESI (last answer " + browserCheck.ago(loc.lastOkAt, now) + ")" +
					(e.esiStatus === "ok" ? ": blocked." : ": blocked, or ESI is down."),
					"Allow esi.evetech.net and this site in " + browserCheck.YOUR + " (ESET, Avast, Kaspersky, uBlock...).");
			} else if (!loc.lastOkAt || now - loc.lastOkAt > 60000) {
				add("esi", "ESI (esi.evetech.net)", "warn", who + "'s location: last answer " + browserCheck.ago(loc.lastOkAt, now) +
					(bo.until && bo.until > now ? "; paused after errors for " + browserCheck.duration(bo.until - now) : "") + ".",
					"Wait a minute and check again; if it stays, log the character in again.");
			} else {
				add("esi", "ESI (esi.evetech.net)", "pass", who + "'s location: last answer " + browserCheck.ago(loc.lastOkAt, now) + ".");
			}
		}

		// 5. Auto-Mapper
		const am = e.automap || {};
		const last = am.last;
		const lastText = last ? "Last jump " + (am.fromName || "?") + " → " + (am.toName || "?") + " (" + browserCheck.ago(last.at, now) + "): " +
			browserCheck.resultText(last.result) + "." : "No jump seen since Tripwire loaded.";
		if (!e.active) {
			add("automapper", "Auto-Mapper", "warn", "No character is being tracked, so no jumps are seen.", "Click a character in the Tracking panel to track it.");
		} else if (!am.on) {
			add("automapper", "Auto-Mapper", "fail", "The Auto-Mapper button is off. " + lastText, "Turn it on: the Auto-Mapper button in the Signatures panel's header.");
		} else if (last && last.result === "error") {
			add("automapper", "Auto-Mapper", "fail", lastText, browserCheck.FIX);
		} else {
			add("automapper", "Auto-Mapper", "pass", "On, tracking " + (e.active.name || "a character") + ". " + lastText);
		}

		// 6. Paused / discarded
		const p = e.paused || {};
		if (p.discarded || p.count) {
			add("paused", "Tab sleeping", "warn", (p.discarded ? "The browser closed and reloaded this tab to save memory. " : "") +
				(p.count ? "Tripwire was paused " + p.count + " time(s), longest " + browserCheck.duration(p.longestMs) + " (the computer or browser was asleep). " : "") +
				"Jumps in that time weren't mapped.",
				"If Tripwire was in a background tab, exempt it from tab sleeping: Chrome Settings > Performance > \"Always keep these sites active\"; Edge Settings > System and performance > \"Never put these sites to sleep\".");
		} else {
			add("paused", "Tab sleeping", "pass", "Not paused this session.");
		}

		// 7. Ad blocker / injected scripts
		const foreign = e.foreign || [];
		if (foreign.length) {
			add("blockers", "Ad blocker / antivirus", "warn", "Scripts from other sources are on the page: " + foreign.join(", ") + ". Antivirus web protection and extensions add these.",
				"If anything above fails, " + browserCheck.FIX);
		} else {
			add("blockers", "Ad blocker / antivirus", "info", e.adblock === true ? "An ad blocker is active. Tripwire works with it unless a check above fails." :
				e.adblock === false ? "No ad blocker seen." : "Not checked.");
		}
		return rows;
	},

	/** Worst status of the rows: fail, warn or pass (info rows never count) */
	overall: function(rows) {
		return (rows || []).reduce(function(w, r) {
			return r.status !== "info" && browserCheck.STATUS_ORDER[r.status] < browserCheck.STATUS_ORDER[w] ? r.status : w;
		}, "pass");
	},

	/** Plain-text report for an admin. Holds no tokens, URLs with queries or other secrets: only the rows' own text. */
	report: function(rows, meta) {
		const m = meta || {};
		const lines = ["Tripwire browser check", "Time: " + (m.time || ""), "Tripwire: " + (m.version || "?"), "Browser: " + (m.browser || "?"), ""];
		(rows || []).forEach(function(r) {
			lines.push("[" + r.status.toUpperCase() + "] " + r.title + ": " + r.text);
			if (r.fix && r.status !== "pass" && r.status !== "info") { lines.push("    Fix: " + r.fix); }
		});
		return lines.join("\n");
	},

	/** Short browser name and version from a user agent (no other details) */
	browserName: function(ua) {
		const s = String(ua || "");
		const tests = [[/Edg\/(\d+)/, "Edge"], [/OPR\/(\d+)/, "Opera"], [/Vivaldi\/(\d+)/, "Vivaldi"], [/Firefox\/(\d+)/, "Firefox"],
			[/Chrome\/(\d+)/, "Chrome"], [/Version\/(\d+).*Safari/, "Safari"]];
		for (let i = 0; i < tests.length; i++) {
			const m = tests[i][0].exec(s);
			if (m) { return tests[i][1] + " " + m[1]; }
		}
		return "unknown";
	},

	// ---- Page wiring ----

	state: {
		log: {}, totals: {}, lastOk: {}, locationOk: {}, locationBlocked: {},
		shown: {}, paused: { count: 0, longestMs: 0 }, discarded: false, lastTick: null, hiddenSeen: false, frozenAt: null, ready: false
	},

	opts: function() { return typeof options !== "undefined" ? options : null; },

	track: function(action) {
		if (typeof forkUsage === "undefined") { return; }
		if (action === "opened") { forkUsage.track("browserCheck", "opened"); }
		else if (action === "notice") { forkUsage.track("browserCheck", "notice"); }
		else if (action === "notice_details") { forkUsage.track("browserCheck", "notice_details"); }
		else if (action === "copied") { forkUsage.track("browserCheck", "copied"); }
		else if (action === "automapper_on") { forkUsage.track("browserCheck", "automapper_on"); }
	},

	/** One pop-up per problem kind per session, when the warnings are on */
	notice: function(kind, info) {
		const st = browserCheck.state;
		if (st.shown[kind] || !browserCheck.enabled(browserCheck.opts()) || typeof jBox === "undefined") { return false; }
		st.shown[kind] = true;
		const t = browserCheck.noticeText(kind, info);
		const e = browserCheck.escape;
		const html = "<div class='bc-notice' data-kind='" + e(kind) + "'><b>" + e(t.title) + "</b><div>" + e(t.text) + "</div>" +
			"<div class='bc-notice-actions'>" + (kind === "automapper" ? "<button type='button' class='bc-turn-on'>Turn it on</button> " : "") +
			"<a href='#' class='bc-details'>Details</a></div></div>";
		new jBox("Notice", {
			content: html, color: kind === "server" || kind === "scripts" ? "red" : "yellow",
			autoClose: browserCheck.NOTICE_MS, closeOnClick: false, offset: { y: 35 }, animation: "flip", addClass: "bc-notice-box"
		});
		browserCheck.track("notice");
		return true;
	},

	systemName: function(id) {
		const s = typeof tripwire !== "undefined" && tripwire.systems && tripwire.systems[id];
		return s && s.name ? s.name : (id ? String(id) : "?");
	},

	/** A request finished (jQuery global ajax events); never throws into jQuery's other handlers */
	onAnswer: function(settings, xhr, ok, thrown) {
		try { browserCheck.answer(settings, xhr, ok, thrown); } catch (err) { console.warn("browser-check:", err); }
	},

	answer: function(settings, xhr, ok, thrown) {
		const ep = browserCheck.endpointOf(settings && settings.url, window.location.origin);
		if (!ep) { return; }
		const r = browserCheck.classify(ok, xhr && xhr.status, xhr && xhr.statusText, thrown);
		if (r === "ignore") { return; }
		const st = browserCheck.state, now = Date.now();
		browserCheck.record(st.log, ep.key, r, now);
		if (r === "ok") { st.lastOk[ep.key] = now; }
		if (r === "blocked" || r === "changed") {
			st.totals[ep.key] = st.totals[ep.key] || { blocked: 0, changed: 0 };
			st.totals[ep.key][r]++;
		}
		if (ep.key === "esi:location" && ep.id) {
			if (r === "ok") { st.locationOk[ep.id] = now; st.locationBlocked[ep.id] = 0; }
			else if (r === "blocked") { st.locationBlocked[ep.id] = (st.locationBlocked[ep.id] || 0) + 1; }
		}
		if (r !== "blocked" && r !== "changed") { return; }
		if (ep.kind !== "own" && ep.kind !== "esi") { return; }
		const sus = browserCheck.suspect(st.log, ep.key, now, navigator.onLine);
		if (!sus) { return; }
		if (ep.kind === "own") {
			// refresh.php: upstream already shows "Error syncing with server"; ESI: "ESI Connection Failed"
			browserCheck.explain("server", ep.key === "refresh.php" ? "connectionError" : null, { key: ep.key, kind: sus.kind });
			return;
		}
		if (browserCheck.esiDown(st.log, now)) { return; }	// ESI itself answers with errors: down, not a block
		browserCheck.explain("esi", "esiConnectionError");
	},

	/** Add the reason to upstream's own pop-up (jBox id upstreamId) when it is up, so there aren't two; else our own */
	explain: function(kind, upstreamId, info) {
		const st = browserCheck.state;
		if (st.shown[kind] || !browserCheck.enabled(browserCheck.opts())) { return; }
		const $up = upstreamId ? $("#" + upstreamId + " .jBox-content") : $();
		if ($up.length) {
			st.shown[kind] = true;
			const t = browserCheck.noticeText(kind, info);
			$up.append($("<div class='bc-why'></div>").text(t.text).append(" ", $("<a href='#' class='bc-details'>Details</a>")));
			browserCheck.track("notice");
			return;
		}
		browserCheck.notice(kind, info);
	},

	/** Scripts, Google Charts and critical globals, after the page loaded */
	checkScripts: function() {
		const missing = browserCheck.missingGlobals();
		const google = !!(window.google && window.google.charts);
		const renderer = browserCheck.opts() && browserCheck.opts().chain ? browserCheck.opts().chain.renderer : null;
		const needs = !google && browserCheck.rendererNeedsGoogle(renderer);
		// Google Charts alone only costs the activity graph: that is the checklist's warning, not a pop-up
		if (missing.length || needs) {
			browserCheck.notice("scripts", { google: !google, renderer: needs });
		}
	},

	tracking: function() {
		const o = browserCheck.opts();
		const id = o && o.tracking ? o.tracking.active : null;
		const chars = typeof tripwire !== "undefined" && tripwire.esi && tripwire.esi.characters;
		return id && chars && chars[id] ? { id: String(id), name: browserCheck.baseName(chars[id].characterName) } : null;
	},

	tick: function() {
		const st = browserCheck.state, now = Date.now();
		const hidden = st.hiddenSeen || document.visibilityState === "hidden";
		const ms = browserCheck.gap(st.lastTick, now, hidden);
		st.lastTick = now;
		st.hiddenSeen = document.visibilityState === "hidden";
		if (ms) { browserCheck.paused(ms, hidden); }
	},

	/** browser: the tab was hidden before the gap, or the browser froze it (freeze/resume) */
	paused: function(ms, browser) {
		const st = browserCheck.state;
		if (!browserCheck.tracking()) { return; }
		st.paused.count++;
		st.paused.longestMs = Math.max(st.paused.longestMs, ms);
		const info = browserCheck.pauseNotice(ms, browser);
		if (info) { browserCheck.notice("paused", info); }
	},

	/** A jump while the Auto-Mapper is off (automapper.js's outcome, see automapState.note) */
	onAutomap: function(last) {
		if (!last || last.result !== "off") { return; }
		const client = typeof tripwire !== "undefined" ? tripwire.client || {} : {};
		const ctx = { systems: tripwire.systems, shortest: tripwire.map && tripwire.map.shortest };
		if (!browserCheck.mappable(last.from, last.to, client.EVE, ctx)) { return; }
		browserCheck.notice("automapper", {
			name: browserCheck.baseName(client.EVE && client.EVE.characterName),
			fromName: browserCheck.systemName(last.from), toName: browserCheck.systemName(last.to)
		});
	},

	adblock: null,
	testAdblock: function(done) {
		const $bait = $("<div class='adsbox ad-banner pub_300x250 textads banner-ads' aria-hidden='true'>&nbsp;</div>")
			.css({ position: "absolute", left: "-9999px", top: "-9999px", width: "1px", height: "1px" }).appendTo("body");
		setTimeout(function() {
			const el = $bait[0];
			const hidden = !el.isConnected || el.offsetHeight === 0 || el.offsetParent === null || getComputedStyle(el).display === "none";
			$bait.remove();
			browserCheck.adblock = hidden;
			done();
		}, 150);
	},

	/** Snapshot of the page for checks() */
	env: function(probes) {
		const st = browserCheck.state, now = Date.now();
		const o = browserCheck.opts() || {};
		const own = Object.keys(st.log).filter(function(k) {
			const ep = browserCheck.endpointOf(k, window.location.origin);
			return ep && ep.kind === "own";
		});
		let suspect = null;
		own.concat(Object.keys(st.totals)).some(function(k) {
			const ep = browserCheck.endpointOf(k, window.location.origin);
			if (!ep || ep.kind !== "own") { return false; }
			const s = browserCheck.suspect(st.log, k, now, navigator.onLine);
			if (s) { suspect = { key: k, kind: s.kind }; }
			return !!s;
		});
		let blocked = 0, changed = 0;
		Object.keys(st.totals).forEach(function(k) {
			const ep = browserCheck.endpointOf(k, window.location.origin);
			if (ep && ep.kind === "own") { blocked += st.totals[k].blocked; changed += st.totals[k].changed; }
		});
		const active = browserCheck.tracking();
		const backoff = active && typeof esiBackoff !== "undefined" && esiBackoff.state ? esiBackoff.state[active.id + ":location"] || null : null;
		const last = typeof automapState !== "undefined" ? automapState.last : null;
		const $btn = $("#toggle-automapper");
		const srcs = $("script[src]").map(function() { return this.getAttribute("src"); }).get();
		return {
			now: now,
			version: typeof tripwire !== "undefined" ? tripwire.version : "",
			missing: browserCheck.missingGlobals(),
			loadErrors: browserCheck.loadErrorLabels(window.twLoadErrors, window.location.origin),
			google: !!(window.google && window.google.charts),
			renderer: o.chain ? o.chain.renderer : null,
			online: navigator.onLine,
			server: { lastOkAt: st.lastOk["refresh.php"] || null, blocked: blocked, changed: changed, suspect: suspect },
			stats: probes.stats, statsOn: typeof forkUsage !== "undefined" && forkUsage.statsOn ? forkUsage.statsOn(o) : null,
			esiStatus: probes.esi, esiPlayers: probes.players,
			active: active,
			location: active ? { lastOkAt: st.locationOk[active.id] || null, blocked: st.locationBlocked[active.id] || 0,
				backoff: backoff ? { stopped: !!backoff.stopped, kind: backoff.kind, until: backoff.until } : null } : null,
			automap: { on: $btn.hasClass("active"), last: last,
				fromName: last ? browserCheck.systemName(last.from) : "", toName: last ? browserCheck.systemName(last.to) : "" },
			paused: { count: st.paused.count, longestMs: st.paused.longestMs, discarded: st.discarded },
			adblock: browserCheck.adblock,
			foreign: browserCheck.foreignScripts(srcs, window.location.origin, $("meta[name=server]").attr("content"))
		};
	},

	/** Ask the harmless things the checklist needs: ESI /status/ and the statistics endpoint (both read only) */
	probe: function(done) {
		const probes = { esi: null, stats: null, players: null };
		let left = 3;
		const finish = function() { if (--left === 0) { done(probes); } };
		const esiReq = typeof tripwire !== "undefined" && tripwire.esi && typeof tripwire.esi.eveStatus === "function" ? tripwire.esi.eveStatus() :
			$.ajax({ url: "https://esi.evetech.net/status/", dataType: "json", timeout: 10000 });
		esiReq.done(function(data) { probes.esi = "ok"; if (data && typeof data.players === "number") { probes.players = data.players; } })
			.fail(function(xhr) { probes.esi = xhr && xhr.status ? "error" : "blocked"; }).always(finish);
		$.ajax({ url: browserCheck.STATS_PATH, data: { mode: "get" }, dataType: "json", cache: false, timeout: 10000 })
			.done(function() { probes.stats = "ok"; })
			.fail(function(xhr, text, thrown) { probes.stats = browserCheck.classify(false, xhr && xhr.status, text, thrown); })
			.always(finish);
		browserCheck.testAdblock(finish);
	},

	render: function(rows) {
		const e = browserCheck.escape;
		const labels = { pass: "OK", warn: "Check", fail: "Problem", info: "Info" };
		const html = rows.map(function(r) {
			return "<tr class='bc-row bc-" + e(r.status) + "' data-check='" + e(r.id) + "'><td class='bc-status'>" + e(labels[r.status] || r.status) + "</td>" +
				"<td><b>" + e(r.title) + "</b><div class='bc-text'>" + e(r.text) + "</div>" +
				(r.fix && r.status !== "pass" ? "<div class='bc-fix'>" + e(r.fix) + "</div>" : "") + "</td></tr>";
		}).join("");
		$("#dialog-browserCheck .bc-table tbody").html(html);
		const worst = browserCheck.overall(rows);
		$("#dialog-browserCheck .bc-summary").text(worst === "fail" ? "Something is stopping Tripwire: see the problems below." :
			worst === "warn" ? "Mostly fine; check the rows marked Check." : "Everything Tripwire needs works in this browser.")
			.attr("class", "bc-summary bc-" + worst);
	},

	run: function() {
		const $d = $("#dialog-browserCheck");
		$d.find(".bc-summary").text("Checking...").attr("class", "bc-summary");
		$d.find(".bc-table tbody").empty();
		browserCheck.probe(function(probes) {
			browserCheck.rows = browserCheck.checks(browserCheck.env(probes));
			browserCheck.render(browserCheck.rows);
		});
	},

	copyReport: function() {
		const text = browserCheck.report(browserCheck.rows || [], {
			time: new Date().toISOString().replace("T", " ").slice(0, 19) + " UTC",
			version: typeof tripwire !== "undefined" ? tripwire.version : "", browser: browserCheck.browserName(navigator.userAgent)
		});
		const ok = function() { if (typeof Notify !== "undefined") { Notify.trigger("Report copied: paste it to your mask admin", "green", 4000); } };
		browserCheck.track("copied");
		if (navigator.clipboard && navigator.clipboard.writeText) {
			navigator.clipboard.writeText(text).then(ok, function() { browserCheck.showReport(text); });
		} else {
			browserCheck.showReport(text);
		}
	},

	showReport: function(text) {
		$("#dialog-browserCheck .bc-report").val(text).show().trigger("select");
		if (typeof Notify !== "undefined") { Notify.trigger("The browser didn't allow copying: copy the report from the box", "yellow", 5000); }
	},

	open: function() {
		let $d = $("#dialog-browserCheck");
		if (!$d.length) {
			$d = $("<div id='dialog-browserCheck' title='Check my browser'><p class='bc-summary'></p>" +
				"<table class='bc-table'><tbody></tbody></table><textarea class='bc-report' readonly rows='8'></textarea></div>").appendTo("body");
			$d.dialog({
				autoOpen: false, width: 520, maxHeight: Math.max(300, $(window).height() - 60), resizable: true,
				classes: { "ui-dialog": "dialog-noeffect ui-dialog-shadow" },
				buttons: {
					"Run again": function() { browserCheck.run(); },
					"Copy report": function() { browserCheck.copyReport(); },
					Close: function() { $(this).dialog("close"); }
				}
			});
		}
		$d.find(".bc-report").hide().val("");
		$d.dialog("open");
		browserCheck.track("opened");
		browserCheck.run();
	},

	init: function() {
		const st = browserCheck.state;
		st.ready = true;
		$(document).on("ajaxSuccess", function(e, xhr, settings) { browserCheck.onAnswer(settings, xhr, true); });
		$(document).on("ajaxError", function(e, xhr, settings, thrown) { browserCheck.onAnswer(settings, xhr, false, thrown); });

		if (typeof automapState !== "undefined" && Array.isArray(automapState.listeners)) { automapState.listeners.push(browserCheck.onAutomap); }
		// An automapper call that throws (e.g. a helper script that didn't load) is an outcome too
		if (typeof tripwire !== "undefined" && typeof tripwire.autoMapper === "function" && typeof automapState !== "undefined") {
			const original = tripwire.autoMapper;
			tripwire.autoMapper = function(from, to) {
				try { return original.apply(this, arguments); }
				catch (err) { automapState.note("error", from, to); throw err; }
			};
		}

		st.lastTick = Date.now();
		setInterval(browserCheck.tick, browserCheck.TICK_MS);
		document.addEventListener("freeze", function() { st.frozenAt = Date.now(); });
		document.addEventListener("resume", function() {
			if (st.frozenAt) { const ms = Date.now() - st.frozenAt; st.frozenAt = null; st.lastTick = Date.now(); if (ms > browserCheck.GAP_VISIBLE_MS) { browserCheck.paused(ms, true); } }
		});
		document.addEventListener("visibilitychange", function() { if (document.visibilityState === "hidden") { st.hiddenSeen = true; } });
		st.discarded = !!document.wasDiscarded;

		const afterLoad = function() {
			setTimeout(function() {
				browserCheck.checkScripts();
				if (st.discarded && browserCheck.tracking()) { browserCheck.notice("discarded"); }
			}, browserCheck.CHECK_AFTER_LOAD_MS);
		};
		if (document.readyState === "complete") { afterLoad(); } else { $(window).on("load", afterLoad); }

		$(document).on("click", ".bc-details", function(e) {
			e.preventDefault();
			browserCheck.track("notice_details");
			browserCheck.open();
		});
		$(document).on("click", ".bc-turn-on", function(e) {
			e.preventDefault();
			const $b = $("#toggle-automapper");
			if (!$b.hasClass("active")) { $b.trigger("click"); }
			browserCheck.track("automapper_on");
			$(this).closest(".bc-notice").find(".bc-turn-on").replaceWith("<span>Auto-Mapper on.</span>");
		});
		$(document).on("click", "#browserCheckRun", function(e) { e.preventDefault(); browserCheck.open(); });

		if (typeof forkCommands !== "undefined") {
			forkCommands.register({
				id: "browserCheck.open", title: "Check my browser", group: "App", icon: "info",
				keywords: ["browser", "blocked", "ad blocker", "antivirus", "eset", "tracking", "automapper", "not mapping", "diagnose", "problem"],
				run: function() { browserCheck.open(); }
			});
		}
		if (typeof forkSettings !== "undefined") {
			forkSettings.register({
				section: "general", order: 45, id: "browserCheck", type: "custom", key: "browserCheck", label: "Browser check:",
				keywords: ["browser", "blocked", "ad blocker", "antivirus", "eset", "tracking", "automapper", "sleep"],
				html: "<label><input type='checkbox' id='browserCheck-enabled' /> Warn when the browser blocks or pauses what tracking needs</label>" +
					"<div><input type='button' id='browserCheckRun' value='Check my browser' /></div>" +
					"<div class='bc-settings-hint'>Ad blockers, antivirus web protection and tab sleeping can stop jumps being mapped.</div>",
				load: function(o) { $("#browserCheck-enabled").prop("checked", browserCheck.enabled(o)); },
				save: function(o) { o.browserCheck = { enabled: $("#browserCheck-enabled").prop("checked") }; }
			});
		}
	}
};

if (typeof window !== "undefined" && typeof jQuery !== "undefined" && jQuery.fn && jQuery.fn.dialog) {
	jQuery(function() { browserCheck.init(); });
}
