const favouritesContextMenu = {
	// Fork-owned: right-click menu on a Favourites panel row (favourites-panel.js), like the chain map's: Set Destination /
	// Add Waypoint for the active tracked character or every tracked character (tripwire.esi.setDestination), and Copy the
	// system name. Same plugin (jquery-ui-contextmenu) and look as #chainMenu, with its own menu element (#favouritesMenu).
	// Settings > Routes & Navigation, options.favouritesMenu = {enabled} (missing = on); off: the browser's own menu.
	// Keep `const favouritesContextMenu` on the first line: the test helper strips it to define a global.
	MENU_ID: "favouritesMenu",
	FEATURE: "favouritesMenu",			// catalog id (public/fork/feature-catalog.json)
	ROW_SELECTOR: "li.fav-row",
	DEST_COMMANDS: ["setDest", "addWay", "setDestAll", "addWayAll"],
	LABELS: {
		setDest: "Set Destination",
		addWay: "Add Waypoint",
		setDestAll: "Set Destination (All Tracked)",
		addWayAll: "Add Waypoint (All Tracked)"
	},

	// ---- Pure logic (tested under mocha) ----

	escape: function(text) {
		return String(text === undefined || text === null ? "" : text)
			.replace(/&/g, "&amp;").replace(/</g, "&lt;").replace(/>/g, "&gt;")
			.replace(/"/g, "&quot;").replace(/'/g, "&#39;");
	},

	/** The menu is on (options.favouritesMenu.enabled; on unless explicitly false) */
	enabled: function(opts) {
		return !(opts && opts.favouritesMenu && typeof opts.favouritesMenu === "object" && opts.favouritesMenu.enabled === false);
	},

	/** Right-click opens the menu: it is on and the row's system is known (else the browser's own menu shows) */
	opensMenu: function(opts, system) {
		return favouritesContextMenu.enabled(opts) && !!system;
	},

	/** A wormhole (J-space / class) system: EVE can't set a destination there. Unknown systems count as not routable too. */
	unroutable: function(system) {
		return !system || !!system.class;
	},

	/** The active tracked character's id when it has an ESI entry (the chain map's check), else null */
	activeCharacter: function(opts, characters) {
		const id = opts && opts.tracking ? opts.tracking.active : null;
		return id !== null && id !== undefined && characters && Object.prototype.hasOwnProperty.call(characters, id) && characters[id] ? String(id) : null;
	},

	/** Why the destination entries are disabled for this system, or "" when they are enabled */
	disabledReason: function(system, opts, characters) {
		if (!system) { return "Unknown system"; }
		if (system.class) { return "EVE can't set a destination in wormhole space"; }
		if (!favouritesContextMenu.activeCharacter(opts, characters)) { return "Track a character (EVE SSO) to set destinations in game"; }
		return "";
	},

	/** {setDest, addWay, setDestAll, addWayAll, copySystemName}: which entries are enabled */
	entryStates: function(system, opts, characters) {
		const on = !favouritesContextMenu.disabledReason(system, opts, characters);
		const out = {};
		favouritesContextMenu.DEST_COMMANDS.forEach(function(cmd) { out[cmd] = on; });
		out.copySystemName = !!(system && system.name);
		return out;
	},

	/** The characters a command sends to: the active one, or every tracked one for the "All Tracked" entries */
	targets: function(cmd, opts, characters) {
		if (cmd === "setDest" || cmd === "addWay") {
			const id = favouritesContextMenu.activeCharacter(opts, characters);
			return id ? [id] : [];
		}
		if (cmd === "setDestAll" || cmd === "addWayAll") {
			return Object.keys(characters || {}).filter(function(id) { return !!characters[id]; });
		}
		return [];
	},

	/** Set Destination clears the other waypoints; Add Waypoint keeps them */
	clearsWaypoints: function(cmd) {
		return cmd === "setDest" || cmd === "setDestAll";
	},

	/** The usage action a command records (catalog `use`) */
	usageAction: function(cmd) {
		if (cmd === "setDest" || cmd === "setDestAll") { return "set_destination"; }
		if (cmd === "addWay" || cmd === "addWayAll") { return "add_waypoint"; }
		if (cmd === "copySystemName") { return "copied"; }
		return null;
	},

	/** Copy entry label, like the chain map's */
	copyLabel: function(name) {
		return "Copy \"" + String(name || "") + "\"";
	},

	/** Notice after the ESI calls: {text (plain), color} from the number that worked and the names that failed */
	resultMessage: function(cmd, systemName, ok, failed) {
		failed = failed || [];
		const what = favouritesContextMenu.clearsWaypoints(cmd) ? "Destination set" : "Waypoint added";
		if (!ok && !failed.length) { return { text: "No tracked character to send " + systemName + " to.", color: "red" }; }
		if (!failed.length) {
			return { text: what + " in game: " + systemName + (ok > 1 ? " (" + ok + " characters)" : ""), color: "green" };
		}
		const verb = favouritesContextMenu.clearsWaypoints(cmd) ? "set the destination" : "add the waypoint";
		return { text: "Could not " + verb + " in game for " + failed.join(", ") + (ok ? " (" + ok + " other" + (ok > 1 ? "s" : "") + " done)" : "") + ".", color: ok ? "yellow" : "red" };
	},

	/** The menu's markup (same entries and labels as the chain map's Navigation submenu, at the top level) */
	menuHtml: function() {
		const L = favouritesContextMenu.LABELS;
		const entry = function(cmd) { return "<li data-command='" + cmd + "'><a>" + favouritesContextMenu.escape(L[cmd]) + "</a></li>"; };
		return "<ul id='" + favouritesContextMenu.MENU_ID + "' class='hidden'>"
			+ entry("setDest") + entry("addWay")
			+ "<li>-</li>"
			+ entry("setDestAll") + entry("addWayAll")
			+ "<li>-</li>"
			+ "<li data-command='copySystemName'><a class='favmenu-copy'>Copy system name</a></li>"
			+ "</ul>";
	}
};

if (typeof window !== "undefined" && typeof document !== "undefined" && typeof jQuery !== "undefined") {
	(function() {
		const fcm = favouritesContextMenu;

		function widgetSelector() { return "#" + (typeof favouritesPanel !== "undefined" ? favouritesPanel.WIDGET_ID : "favouritesWidget"); }
		function rowSelector() { return widgetSelector() + " " + fcm.ROW_SELECTOR; }
		function characters() { return (typeof tripwire !== "undefined" && tripwire.esi && tripwire.esi.characters) || {}; }
		function systemOf(id) { return (typeof tripwire !== "undefined" && tripwire.systems && tripwire.systems[id]) || (typeof appData !== "undefined" && appData.systems[id]) || null; }
		function characterName(id) { const c = characters()[id]; return c && c.characterName ? c.characterName : String(id); }
		function notify(text, color) {
			if (typeof Notify !== "undefined") { Notify.trigger(fcm.escape(text), color, color === "green" ? 5000 : 8000); } else { console.log(text); }
		}
		/** Usage statistics (feature-usage.js): literal calls, so the catalog test sees every use word being sent */
		function track(action) {
			if (typeof forkUsage === "undefined") { return; }
			if (action === "set_destination") { forkUsage.track("favouritesMenu", "set_destination"); }
			else if (action === "add_waypoint") { forkUsage.track("favouritesMenu", "add_waypoint"); }
			else if (action === "copied") { forkUsage.track("favouritesMenu", "copied"); }
			else if (action === "menu_opened") { forkUsage.track("favouritesMenu", "menu_opened"); }
		}

		/** Send the destination / waypoint to the command's characters, then one notice for all of them */
		function sendDestination(cmd, systemID) {
			const system = systemOf(systemID);
			const name = system ? system.name : String(systemID);
			if (fcm.disabledReason(system, options, characters())) { return; }	// the entry was disabled: nothing to do
			const ids = fcm.targets(cmd, options, characters());
			if (!ids.length) { const m = fcm.resultMessage(cmd, name, 0, []); notify(m.text, m.color); return; }
			let pending = ids.length, ok = 0;
			const failed = [];
			const finish = function() {
				if (--pending > 0) { return; }
				const m = fcm.resultMessage(cmd, name, ok, failed);
				notify(m.text, m.color);
			};
			ids.forEach(function(id) {
				try {
					tripwire.esi.setDestination(systemID, id, fcm.clearsWaypoints(cmd))
						.done(function() { ok++; })
						.fail(function() { failed.push(characterName(id)); })
						.always(finish);
				} catch (err) {
					console.error("Favourites menu: setDestination failed", err);
					failed.push(characterName(id));
					finish();
				}
			});
		}

		function copyName(systemID) {
			const system = systemOf(systemID);
			if (!system || !system.name) { return; }
			if (navigator.clipboard && navigator.clipboard.writeText) {
				navigator.clipboard.writeText(system.name).catch(function() {});
			}
		}

		function setup() {
			if (!$.fn.contextmenu || !$.moogle || !$.moogle.contextmenu) { return; }	// plugin missing: the native menu stays
			if (!document.getElementById(fcm.MENU_ID)) {
				$(fcm.menuHtml()).appendTo("body");	// not #menuContainer: that sits inside the chain map panel's stacking context
			}
			// Bound on the document with a delegate, so it survives the list being rebuilt and the panel being switched off and on
			$(document).contextmenu({
				delegate: rowSelector(),
				menu: "#" + fcm.MENU_ID,
				addClass: "ui-contextmenu favourites-contextmenu",
				show: { effect: "slideDown", duration: 150 },
				select: function(e, ui) {
					const id = $(ui.target[0]).closest(fcm.ROW_SELECTOR).data("systemid");
					if (!id) { return; }
					if (fcm.DEST_COMMANDS.indexOf(ui.cmd) >= 0) {
						sendDestination(ui.cmd, id);
					} else if (ui.cmd === "copySystemName") {
						copyName(id);
					}
					track(fcm.usageAction(ui.cmd));
				},
				beforeOpen: function(e, ui) {
					const id = $(ui.target[0]).closest(fcm.ROW_SELECTOR).data("systemid");
					const system = systemOf(id);
					if (!system) { return false; }
					const states = fcm.entryStates(system, options, characters());
					const reason = fcm.disabledReason(system, options, characters());
					const $menu = $(this).contextmenu("getMenu");
					fcm.DEST_COMMANDS.forEach(function(cmd) {
						$(this).contextmenu("enableEntry", cmd, states[cmd]);
						$menu.find("li[data-command='" + cmd + "']").attr("title", reason);
					}, this);
					$(this).contextmenu("enableEntry", "copySystemName", states.copySystemName);
					$menu.find(".favmenu-copy").text(fcm.copyLabel(system.name));
					track("menu_opened");
				},
				create: function() {
					// The same fix as the chain map's menu (bad widths from jQuery Position)
					const $menu = $("#" + fcm.MENU_ID);
					$menu.css("width", "auto");
					$menu.find(".ui-front").css({ width: "auto", position: "" });
				}
			});
			// Off in Settings, or a system we don't know: let the browser's own menu through. Checked in the capture phase, before the plugin's handler.
			document.addEventListener("contextmenu", function(e) {
				const row = e.target && e.target.closest ? e.target.closest(rowSelector()) : null;
				if (!row) { return; }
				$(document).contextmenu("option", "autoTrigger", fcm.opensMenu(options, systemOf($(row).data("systemid"))));
			}, true);
		}

		function setupSettings() {
			if (typeof forkSettings === "undefined") { return; }
			// Takes effect at once after Save (read on every right-click); Reset deletes options.favouritesMenu (= on)
			forkSettings.register({
				section: "routes", order: 50.7, id: "favouritesMenu-enabled", type: "checkbox", key: "favouritesMenu",
				label: "", text: "Right-click a favourite to set your destination in game",
				hint: "Off: right-click shows the browser's own menu",
				keywords: "favourites favorites context menu right click destination waypoint autopilot copy",
				get: function() { return fcm.enabled(options); },
				set: function(o, on) { o.favouritesMenu = { enabled: on }; }
			});
		}

		/** A k-space favourite's row on screen (the tip's anchor), or null */
		function tipRow() {
			let found = null;
			$(rowSelector() + ":visible").each(function() {
				const system = systemOf($(this).data("systemid"));
				if (system && !system.class) { found = this; return false; }
			});
			return found;
		}

		function setupTip() {
			if (typeof forkHints === "undefined") { return; }
			// Right-click only, so easy to miss: a beacon on a k-space favourite once the panel has been on screen a while
			forkHints.register({
				id: "favouritesMenu.rightClick", feature: "favouritesMenu", section: "routes",
				trigger: "idle", minCount: 4, kind: "beacon", placement: "right",
				eligible: function() { return fcm.enabled(options) && !!tipRow(); },
				anchor: function() { const row = tipRow(); return row ? $(row).find(".fav-name")[0] || row : null; },
				title: "Right-click a favourite",
				body: "Right-click a system in the Favourites panel to set it as your destination in game or add it as a waypoint, "
					+ "for your tracked character or all of them. Turn the menu off in Settings > Routes & Navigation.\n\nTurn tips off in Settings > General.",
				action: { label: "Show me", run: function() { const row = tipRow(); if (row) { $(document).contextmenu("open", $(row).find(".fav-name")); } } },
				priority: 35, maxShows: 2, cooldownHours: 72, ttlSeconds: 300
			});
		}

		$(function() {
			setup();
			setupSettings();
			setupTip();
		});
	})();
}
