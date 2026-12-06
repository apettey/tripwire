-- Fork-owned: tables of the Wanderer map sync (wanderer/, docs: docker/README.md#wanderer-map-sync).
-- Reference copy of WANDERER_DDL in wanderer/wanderer.inc.php (keep in sync); public/wanderer.php and
-- wanderer_sync.worker.php create them on first use.

-- Linked Wanderer maps (up to WANDERER_MAX_LINKS per mask, one row per link): address, map, encrypted Map API token,
-- interval, status of the last runs
CREATE TABLE IF NOT EXISTS `fork_wanderer_maps` (
      `linkID` int unsigned NOT NULL AUTO_INCREMENT,
      `maskID` decimal(12,1) NOT NULL,
      `baseUrl` varchar(255) NOT NULL,
      `mapSlug` varchar(100) NOT NULL,
      `direction` varchar(4) NOT NULL DEFAULT 'pull',   -- pull (Wanderer -> Tripwire), push (Tripwire -> Wanderer), both
      `token` text NOT NULL,
      `tokenHint` varchar(8) NOT NULL DEFAULT '',
      `intervalMin` tinyint unsigned NOT NULL DEFAULT 2,
      `enabled` tinyint(1) NOT NULL DEFAULT 1,
      `live` tinyint(1) NOT NULL DEFAULT 1,
      `mapName` varchar(100) NOT NULL DEFAULT '',
      `mode` varchar(16) NOT NULL DEFAULT 'polling',
      `sseStatus` varchar(120) NOT NULL DEFAULT '',
      `lastEventID` varchar(40) NOT NULL DEFAULT '',
      `lastEventAt` datetime DEFAULT NULL,
      `lastRunAt` datetime DEFAULT NULL,
      `lastSuccessAt` datetime DEFAULT NULL,
      `plannedAt` datetime DEFAULT NULL,
      `lastError` varchar(255) NOT NULL DEFAULT '',
      `lastErrorAt` datetime DEFAULT NULL,
      `failures` smallint unsigned NOT NULL DEFAULT 0,
      `removeHeld` int DEFAULT NULL,
      `lastCounts` text,
      `nextRunAt` datetime DEFAULT NULL,
      `requestedAt` datetime DEFAULT NULL,
      `firstImportAt` datetime DEFAULT NULL,
      `homeSystemID` int NOT NULL DEFAULT 0,
      `unconnected` int NOT NULL DEFAULT 0,
      `createdBy` varchar(100) NOT NULL DEFAULT '',
      `updatedBy` varchar(100) NOT NULL DEFAULT '',
      `updatedAt` datetime NOT NULL,
      PRIMARY KEY (`linkID`),
      KEY `maskID` (`maskID`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- What a link imported: Wanderer object (kind + id) -> Tripwire rows (ids), created or adopted, its last state
CREATE TABLE IF NOT EXISTS `fork_wanderer_objects` (
      `linkID` int unsigned NOT NULL,
      `kind` varchar(10) NOT NULL,
      `wandererKey` varchar(64) NOT NULL,
      `ids` varchar(64) NOT NULL DEFAULT '',
      `origin` varchar(8) NOT NULL DEFAULT 'created',
      `quiet` tinyint(1) NOT NULL DEFAULT 0,
      `dismissed` tinyint(1) NOT NULL DEFAULT 0,
      `missing` tinyint unsigned NOT NULL DEFAULT 0,
      `missingSince` datetime DEFAULT NULL,
      `expiresAt` int unsigned DEFAULT NULL,
      `state` text NOT NULL,
      `updatedAt` datetime NOT NULL,
      PRIMARY KEY (`linkID`, `kind`, `wandererKey`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- What the push (Tripwire -> Wanderer) wrote or adopted: kind (sys | conn | sig) + key -> Wanderer id, its last state
CREATE TABLE IF NOT EXISTS `fork_wanderer_pushed` (
      `linkID` int unsigned NOT NULL,
      `kind` varchar(8) NOT NULL,
      `pushKey` varchar(40) NOT NULL,
      `wandererID` varchar(64) NOT NULL DEFAULT '',
      `origin` varchar(8) NOT NULL DEFAULT 'created',
      `seen` tinyint(1) NOT NULL DEFAULT 0,
      `attempts` tinyint unsigned NOT NULL DEFAULT 0,
      `missing` tinyint unsigned NOT NULL DEFAULT 0,
      `missingSince` datetime DEFAULT NULL,
      `dismissed` tinyint(1) NOT NULL DEFAULT 0,
      `state` text NOT NULL,
      `updatedAt` datetime NOT NULL,
      PRIMARY KEY (`linkID`, `kind`, `pushKey`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
