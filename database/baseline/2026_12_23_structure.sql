-- Structure of the live database on 2026-12-23. No rows.
-- For building an EMPTY database (a test machine, a new server): load this file, then every
-- seeder dated 2026_09_30_001 and 2026_12_24_* in order. It is not a seeder: never run it on a database
-- that already has tables. Roles, permissions, status transitions and similar rows are not in it.
-- The seeders before those are already part of it. (audit finding IMS-DB-001)

SET FOREIGN_KEY_CHECKS = 0;

CREATE TABLE `acl_permissions` (
  `id` int(11) NOT NULL,
  `permission_name` varchar(100) NOT NULL,
  `description` text DEFAULT NULL,
  `category` varchar(50) DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;


CREATE TABLE `auth_tokens` (
  `id` int(11) NOT NULL,
  `user_id` int(6) UNSIGNED NOT NULL,
  `token` varchar(128) NOT NULL,
  `created_at` datetime NOT NULL,
  `expires_at` datetime NOT NULL,
  `last_used_at` datetime DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;


CREATE TABLE `backfill_quarantine` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `run_id` varchar(64) NOT NULL,
  `config_uuid` char(36) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL,
  `component_json` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL COMMENT 'Raw legacy {type, entry} this run could not confidently migrate' CHECK (json_valid(`component_json`)),
  `reason` varchar(191) NOT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci COMMENT='Legacy component entries the backfill Extractor could not migrate (migration P2, U-B.1)';


CREATE TABLE `bulk_operation_keys` (
  `user_id` int(11) NOT NULL,
  `module` varchar(32) NOT NULL,
  `idempotency_key` varchar(100) NOT NULL,
  `operation` varchar(32) DEFAULT NULL,
  `http_code` int(11) DEFAULT NULL,
  `response_json` mediumtext DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `completed_at` timestamp NULL DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


CREATE TABLE `caddyinventory` (
  `ID` int(11) NOT NULL,
  `UUID` varchar(50) NOT NULL COMMENT 'Links to detailed specs in JSON',
  `AssetTag` varchar(20) DEFAULT NULL COMMENT 'System-issued unique unit identifier (BDC-CAD-nnnnnn)',
  `SerialNumber` varchar(50) DEFAULT NULL COMMENT 'Manufacturer serial number',
  `Status` tinyint(1) NOT NULL DEFAULT 1 COMMENT '0=Failed/Decommissioned, 1=Available, 2=In Use',
  `status_v2` enum('available','reserved','allocated','installed','active','maintenance','failed','retired') DEFAULT NULL,
  `ServerUUID` varchar(36) DEFAULT NULL COMMENT 'UUID of server where caddy is installed, if any',
  `Location` varchar(100) DEFAULT NULL COMMENT 'Physical location like datacenter, warehouse',
  `location_uuid` char(36) DEFAULT NULL COMMENT 'Logical FK -> locations.location_uuid',
  `RackPosition` varchar(20) DEFAULT NULL COMMENT 'Specific rack/shelf position',
  `StoreLocation` varchar(100) DEFAULT NULL COMMENT 'Shelf / bin for loose stock, e.g. "Shelf B3"',
  `PurchaseDate` date DEFAULT NULL,
  `InstallationDate` date DEFAULT NULL COMMENT 'When installed in current server',
  `WarrantyEndDate` date DEFAULT NULL,
  `Flag` varchar(50) DEFAULT NULL COMMENT 'Quick status flag or category',
  `Notes` text DEFAULT NULL COMMENT 'Any additional info or history',
  `CreatedAt` timestamp NOT NULL DEFAULT current_timestamp(),
  `UpdatedAt` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  `VendorID` int(11) DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;


CREATE TABLE `chassisinventory` (
  `ID` int(11) NOT NULL,
  `UUID` varchar(50) NOT NULL COMMENT 'Links to detailed specs in JSON',
  `AssetTag` varchar(20) DEFAULT NULL COMMENT 'System-issued unique unit identifier (BDC-CHS-nnnnnn)',
  `SerialNumber` varchar(50) DEFAULT NULL,
  `Status` tinyint(1) NOT NULL DEFAULT 1 COMMENT '0=Failed, 1=Available, 2=In Use',
  `status_v2` enum('available','reserved','allocated','installed','active','maintenance','failed','retired') DEFAULT NULL,
  `ServerUUID` varchar(36) DEFAULT NULL COMMENT 'Server where chassis is installed',
  `Location` varchar(100) DEFAULT NULL,
  `location_uuid` char(36) DEFAULT NULL COMMENT 'Logical FK -> locations.location_uuid',
  `RackPosition` varchar(20) DEFAULT NULL,
  `StoreLocation` varchar(100) DEFAULT NULL COMMENT 'Shelf / bin for loose stock, e.g. "Shelf B3"',
  `PurchaseDate` date DEFAULT NULL,
  `InstallationDate` date DEFAULT NULL,
  `WarrantyEndDate` date DEFAULT NULL,
  `Flag` varchar(50) DEFAULT NULL,
  `Notes` text DEFAULT NULL,
  `CreatedAt` timestamp NOT NULL DEFAULT current_timestamp(),
  `UpdatedAt` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  `VendorID` int(11) DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=latin1 COLLATE=latin1_swedish_ci;


CREATE TABLE `compatibility_log` (
  `id` int(11) NOT NULL,
  `session_id` varchar(64) DEFAULT NULL COMMENT 'Session identifier for grouping related operations',
  `operation_type` varchar(50) NOT NULL COMMENT 'Type of operation (check, validate, build, etc.)',
  `component_type_1` varchar(50) DEFAULT NULL,
  `component_uuid_1` varchar(36) DEFAULT NULL,
  `component_type_2` varchar(50) DEFAULT NULL,
  `component_uuid_2` varchar(36) DEFAULT NULL,
  `compatibility_result` tinyint(1) DEFAULT NULL COMMENT 'Result of compatibility check',
  `compatibility_score` decimal(3,2) DEFAULT NULL COMMENT 'Compatibility score result',
  `applied_rules` longtext DEFAULT NULL COMMENT 'JSON array of rules that were applied',
  `execution_time_ms` int(11) DEFAULT NULL COMMENT 'Execution time in milliseconds',
  `user_id` int(6) UNSIGNED DEFAULT NULL,
  `ip_address` varchar(45) DEFAULT NULL,
  `user_agent` text DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci COMMENT='Audit log for compatibility operations';


CREATE TABLE `compatibility_rules` (
  `id` int(11) NOT NULL,
  `rule_name` varchar(100) NOT NULL COMMENT 'Human-readable rule name',
  `rule_type` varchar(50) NOT NULL COMMENT 'Type of rule (socket, interface, power, etc.)',
  `component_types` varchar(255) NOT NULL COMMENT 'Comma-separated list of component types this rule applies to',
  `rule_definition` longtext NOT NULL COMMENT 'JSON rule definition',
  `rule_priority` int(11) NOT NULL DEFAULT 100 COMMENT 'Rule priority (lower = higher priority)',
  `is_active` tinyint(1) NOT NULL DEFAULT 1 COMMENT 'Whether the rule is active',
  `is_override_allowed` tinyint(1) NOT NULL DEFAULT 0 COMMENT 'Whether admin can override this rule',
  `failure_message` text DEFAULT NULL COMMENT 'Message to show when rule fails',
  `created_by` int(6) UNSIGNED DEFAULT NULL,
  `updated_by` int(6) UNSIGNED DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci COMMENT='Business rules for component compatibility';


CREATE TABLE `component_compatibility` (
  `id` int(11) NOT NULL,
  `component_type_1` varchar(50) NOT NULL COMMENT 'First component type (cpu, motherboard, ram, etc.)',
  `component_uuid_1` varchar(36) NOT NULL COMMENT 'UUID of first component',
  `component_type_2` varchar(50) NOT NULL COMMENT 'Second component type',
  `component_uuid_2` varchar(36) NOT NULL COMMENT 'UUID of second component',
  `compatibility_status` tinyint(1) NOT NULL DEFAULT 1 COMMENT '1=Compatible, 0=Incompatible',
  `compatibility_score` decimal(3,2) DEFAULT 1.00 COMMENT 'Compatibility score (0.00-1.00)',
  `compatibility_notes` text DEFAULT NULL COMMENT 'Additional compatibility information',
  `validation_rules` longtext DEFAULT NULL COMMENT 'JSON rules that determine compatibility',
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci COMMENT='Master compatibility matrix for all components';


CREATE TABLE `component_models` (
  `id` bigint(20) NOT NULL,
  `spec_uuid` char(36) NOT NULL,
  `component_type` varchar(20) NOT NULL COMMENT 'cpu|ram|storage|motherboard|nic|caddy|chassis|pciecard|risercard|hbacard|sfp|serverplatform',
  `model_name` varchar(255) NOT NULL,
  `display_name` varchar(320) DEFAULT NULL,
  `brand` varchar(100) DEFAULT NULL COMMENT 'from the parent group; `manufacturer` on chassis, absent on caddy',
  `series` varchar(120) DEFAULT NULL,
  `part_number` varchar(100) DEFAULT NULL,
  `family` varchar(120) DEFAULT NULL,
  `component_subtype` varchar(60) DEFAULT NULL COMMENT 'pciecard / risercard / hbacard group tier',
  `capacity_gb` int(11) DEFAULT NULL COMMENT 'ram capacity_GB, storage capacity_GB',
  `socket` varchar(60) DEFAULT NULL COMMENT 'cpu, motherboard',
  `form_factor` varchar(60) DEFAULT NULL,
  `interface` varchar(60) DEFAULT NULL COMMENT 'storage, hbacard, pciecard, riser, nic',
  `memory_type` varchar(40) DEFAULT NULL COMMENT 'ram memory_type',
  `tdp_w` int(11) DEFAULT NULL COMMENT 'cpu tdp_W',
  `ports` int(11) DEFAULT NULL COMMENT 'nic port count',
  `specs` longtext NOT NULL,
  `source_checksum` char(40) NOT NULL COMMENT 'sha1 of the canonicalised model object',
  `source_file` varchar(120) NOT NULL,
  `is_retired` tinyint(1) NOT NULL DEFAULT 0,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


CREATE TABLE `component_movements` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `component_type` varchar(20) NOT NULL COMMENT 'cpu | ram | storage | motherboard | nic | caddy | chassis | pciecard | risercard | hbacard | sfp | serverplatform',
  `inventory_id` int(11) NOT NULL COMMENT 'Logical FK -> {component_type}inventory.ID -- the physical unit',
  `component_uuid` char(36) DEFAULT NULL COMMENT 'Logical FK -> the ims-data model UUID',
  `component_name` varchar(255) DEFAULT NULL COMMENT 'Snapshot: model name at the time of the move',
  `serial_number` varchar(100) DEFAULT NULL COMMENT 'Snapshot: the unit''s serial at the time of the move',
  `asset_tag` varchar(100) DEFAULT NULL COMMENT 'Snapshot',
  `from_location_uuid` char(36) DEFAULT NULL COMMENT 'Logical FK -> locations.location_uuid',
  `from_location_name` varchar(100) DEFAULT NULL COMMENT 'Snapshot: survives a rename or delete',
  `from_store_location` varchar(100) DEFAULT NULL COMMENT 'Snapshot of the shelf / bin it left',
  `to_location_uuid` char(36) DEFAULT NULL COMMENT 'Logical FK -> locations.location_uuid',
  `to_location_name` varchar(100) DEFAULT NULL COMMENT 'Snapshot',
  `to_store_location` varchar(100) DEFAULT NULL COMMENT 'Snapshot of the shelf / bin it arrived at',
  `reason` varchar(255) DEFAULT NULL COMMENT 'Free text from the mover',
  `ticket_id` int(10) UNSIGNED DEFAULT NULL COMMENT 'Logical FK -> tickets.id when moved by an approved Request',
  `handover_user_id` int(6) UNSIGNED DEFAULT NULL COMMENT 'Logical FK -> users.id -- WHO PHYSICALLY CARRIED IT',
  `moved_by` int(6) UNSIGNED DEFAULT NULL COMMENT 'Logical FK -> users.id -- who authorised / performed the update',
  `moved_at` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci COMMENT='Physical relocation history for individual inventory units';


CREATE TABLE `component_specifications` (
  `id` int(11) NOT NULL,
  `component_uuid` varchar(36) NOT NULL,
  `component_type` varchar(20) NOT NULL,
  `specification_key` varchar(100) NOT NULL COMMENT 'socket_type, memory_type, form_factor, etc.',
  `specification_value` text NOT NULL,
  `data_type` varchar(20) NOT NULL DEFAULT 'string' COMMENT 'string, integer, decimal, boolean, json',
  `is_searchable` tinyint(1) NOT NULL DEFAULT 1,
  `is_comparable` tinyint(1) NOT NULL DEFAULT 1,
  `unit` varchar(20) DEFAULT NULL COMMENT 'MHz, GB, W, etc.',
  `source` varchar(100) DEFAULT NULL COMMENT 'manufacturer, manual, specification_sheet, etc.',
  `confidence_level` tinyint(1) NOT NULL DEFAULT 5 COMMENT '1-10 confidence in accuracy',
  `last_verified` timestamp NULL DEFAULT NULL,
  `verified_by` int(11) DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


CREATE TABLE `config_components` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `config_uuid` char(36) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL COMMENT 'FK -> server_configurations.config_uuid',
  `component_type` enum('chassis','motherboard','cpu','ram','storage','nic','hbacard','pciecard','risercard','caddy','sfp') NOT NULL,
  `inventory_table` varchar(32) DEFAULT NULL COMMENT 'e.g. raminventory -- soft FK target table name. NULL = a bench build row that reserves no physical unit',
  `inventory_id` bigint(20) UNSIGNED DEFAULT NULL COMMENT 'Soft FK -> {inventory_table}.ID. NULL = a bench build row that reserves no physical unit',
  `spec_uuid` char(36) NOT NULL COMMENT 'Catalog UUID from ims-data/{type}/*.json (ComponentDataService)',
  `serial_number` varchar(191) DEFAULT NULL,
  `parent_id` bigint(20) UNSIGNED DEFAULT NULL COMMENT 'e.g. an SFP''s parent NIC row',
  `slot_ref` varchar(64) DEFAULT NULL COMMENT 'PCIe slot / bay / port identifier this unit occupies',
  `added_at` datetime NOT NULL DEFAULT current_timestamp(),
  `added_by` int(11) NOT NULL DEFAULT 0,
  `removed_at` datetime DEFAULT NULL COMMENT 'Soft-tombstone during the dual-write window ONLY; hard-deleted at U-D.3'
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci COMMENT='Row-per-physical-unit replacement for server_configurations'' JSON component columns (migration P1, U-1.1)';


CREATE TABLE `config_events` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `config_uuid` char(36) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL COMMENT 'FK -> server_configurations.config_uuid',
  `revision` int(10) UNSIGNED NOT NULL COMMENT 'server_configurations.revision at the moment this event was appended',
  `event` enum('add','remove','replace','transition','backfill','delete') NOT NULL,
  `component_type` varchar(16) DEFAULT NULL,
  `component_id` bigint(20) UNSIGNED DEFAULT NULL COMMENT 'FK (soft) -> config_components.id, when applicable',
  `actor` int(11) NOT NULL DEFAULT 0,
  `payload` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL COMMENT 'Free-form snapshot of what changed; shape defined by the writing unit' CHECK (json_valid(`payload`)),
  `created_at` datetime NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci COMMENT='Audit trail / optimistic-concurrency event log (migration P1, U-1.3)';


CREATE TABLE `config_resources` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `config_uuid` char(36) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL COMMENT 'FK -> server_configurations.config_uuid',
  `resource` enum('cpu_socket','dimm_slot','pcie_slot','pcie_lane','m2_slot','u2_slot','drive_bay_2_5','drive_bay_3_5','sfp_port','psu_watt','riser_slot') NOT NULL,
  `provider_id` bigint(20) UNSIGNED NOT NULL COMMENT 'FK -> config_components.id (the component providing this resource)',
  `slot_ref` varchar(64) DEFAULT NULL COMMENT 'Discrete slot identifier; NULL for scalar/pooled resources (pcie_lane, psu_watt)',
  `capacity` int(11) NOT NULL COMMENT 'Provider row: units provided. Consumer row: units consumed.',
  `consumer_id` bigint(20) UNSIGNED DEFAULT NULL COMMENT 'FK -> config_components.id (NULL on a provider row; set on a consumer row)'
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci COMMENT='Resource capacity/consumption ledger (migration P1, U-1.2)';


CREATE TABLE `config_status_transitions` (
  `from_status` enum('draft','building','validating','validated','finalized','deployed','maintenance','retired') NOT NULL,
  `to_status` enum('draft','building','validating','validated','finalized','deployed','maintenance','retired') NOT NULL,
  `required_permission` varchar(64) NOT NULL,
  `requires_validation` enum('none','full') NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;


CREATE TABLE `cpuinventory` (
  `ID` int(11) NOT NULL,
  `UUID` varchar(50) NOT NULL COMMENT 'Links to detailed specs in JSON',
  `AssetTag` varchar(20) DEFAULT NULL COMMENT 'System-issued unique unit identifier (BDC-CPU-nnnnnn)',
  `SerialNumber` varchar(50) DEFAULT NULL COMMENT 'Manufacturer serial number',
  `Status` tinyint(1) NOT NULL DEFAULT 1 COMMENT '0=Failed/Decommissioned, 1=Available, 2=In Use',
  `status_v2` enum('available','reserved','allocated','installed','active','maintenance','failed','retired') DEFAULT NULL,
  `ServerUUID` varchar(36) DEFAULT NULL COMMENT 'UUID of server where CPU is installed, if any',
  `Location` varchar(100) DEFAULT NULL COMMENT 'Physical location like datacenter, warehouse',
  `location_uuid` char(36) DEFAULT NULL COMMENT 'Logical FK -> locations.location_uuid',
  `RackPosition` varchar(20) DEFAULT NULL COMMENT 'Specific rack/shelf position',
  `StoreLocation` varchar(100) DEFAULT NULL COMMENT 'Shelf / bin for loose stock, e.g. "Shelf B3"',
  `PurchaseDate` date DEFAULT NULL,
  `InstallationDate` date DEFAULT NULL COMMENT 'When installed in current server',
  `WarrantyEndDate` date DEFAULT NULL,
  `Flag` varchar(50) DEFAULT NULL COMMENT 'Quick status flag or category',
  `Notes` text DEFAULT NULL COMMENT 'Any additional info or history',
  `CreatedAt` timestamp NOT NULL DEFAULT current_timestamp(),
  `UpdatedAt` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  `VendorID` int(11) DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;


CREATE TABLE `data_migrations` (
  `name` varchar(191) NOT NULL,
  `applied_at` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


CREATE TABLE `hbacardinventory` (
  `ID` int(11) NOT NULL,
  `UUID` varchar(50) NOT NULL COMMENT 'Links to detailed specs in JSON',
  `AssetTag` varchar(20) DEFAULT NULL COMMENT 'System-issued unique unit identifier (BDC-HBA-nnnnnn)',
  `SerialNumber` varchar(50) DEFAULT NULL COMMENT 'Manufacturer serial number',
  `Status` tinyint(1) NOT NULL DEFAULT 1 COMMENT '0=Failed/Decommissioned, 1=Available, 2=In Use',
  `status_v2` enum('available','reserved','allocated','installed','active','maintenance','failed','retired') DEFAULT NULL,
  `ServerUUID` varchar(36) DEFAULT NULL COMMENT 'UUID of server where HBA card is installed, if any',
  `Location` varchar(100) DEFAULT NULL COMMENT 'Physical location like datacenter, warehouse',
  `location_uuid` char(36) DEFAULT NULL COMMENT 'Logical FK -> locations.location_uuid',
  `RackPosition` varchar(20) DEFAULT NULL COMMENT 'Specific rack/shelf position',
  `StoreLocation` varchar(100) DEFAULT NULL COMMENT 'Shelf / bin for loose stock, e.g. "Shelf B3"',
  `PurchaseDate` date DEFAULT NULL,
  `InstallationDate` date DEFAULT NULL COMMENT 'When installed in current server',
  `WarrantyEndDate` date DEFAULT NULL,
  `Flag` varchar(50) DEFAULT NULL COMMENT 'Quick status flag or category',
  `Notes` text DEFAULT NULL COMMENT 'Any additional info or history',
  `CreatedAt` timestamp NOT NULL DEFAULT current_timestamp(),
  `UpdatedAt` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  `VendorID` int(11) DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;


CREATE TABLE `inventory_log` (
  `id` int(11) NOT NULL,
  `user_id` int(10) UNSIGNED DEFAULT NULL,
  `component_type` varchar(50) DEFAULT NULL,
  `component_id` int(11) DEFAULT NULL,
  `action` varchar(100) DEFAULT NULL,
  `old_data` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`old_data`)),
  `new_data` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`new_data`)),
  `notes` text DEFAULT NULL,
  `ip_address` varchar(45) DEFAULT NULL,
  `user_agent` text DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=latin1 COLLATE=latin1_swedish_ci;


CREATE TABLE `inventory_status_transitions` (
  `from_status` enum('available','reserved','allocated','installed','active','maintenance','failed','retired') NOT NULL,
  `to_status` enum('available','reserved','allocated','installed','active','maintenance','failed','retired') NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;


CREATE TABLE `locations` (
  `id` int(11) NOT NULL,
  `location_uuid` char(36) NOT NULL COMMENT 'Stable public identifier',
  `name` varchar(100) NOT NULL COMMENT 'Display name, e.g. Yotta Noida',
  `description` varchar(255) DEFAULT NULL COMMENT 'Short label, e.g. CtrlS',
  `address` varchar(255) DEFAULT NULL COMMENT 'Postal address, free text',
  `latitude` decimal(10,7) DEFAULT NULL COMMENT 'WGS84, ~1cm precision',
  `longitude` decimal(10,7) DEFAULT NULL COMMENT 'WGS84, ~1cm precision',
  `is_active` tinyint(1) NOT NULL DEFAULT 1 COMMENT '0 = retired site, kept for history',
  `notes` text DEFAULT NULL,
  `created_by` int(6) UNSIGNED DEFAULT NULL COMMENT 'Logical FK -> users.id',
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci COMMENT='Physical sites. A rack belongs to one; a component inherits its rack location.';


CREATE TABLE `migration_backfill_state` (
  `run_id` varchar(64) NOT NULL,
  `config_uuid` char(36) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL,
  `status` enum('pending','done','quarantined','error') NOT NULL DEFAULT 'pending',
  `attempts` int(10) UNSIGNED NOT NULL DEFAULT 0,
  `last_error` text DEFAULT NULL,
  `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci COMMENT='Per-config backfill progress, keyed by run (migration P2, U-B.1)';


CREATE TABLE `motherboardinventory` (
  `ID` int(11) NOT NULL,
  `UUID` varchar(50) NOT NULL COMMENT 'Links to detailed specs in JSON',
  `AssetTag` varchar(20) DEFAULT NULL COMMENT 'System-issued unique unit identifier (BDC-MBD-nnnnnn)',
  `SerialNumber` varchar(50) DEFAULT NULL COMMENT 'Manufacturer serial number',
  `Status` tinyint(1) NOT NULL DEFAULT 1 COMMENT '0=Failed/Decommissioned, 1=Available, 2=In Use',
  `status_v2` enum('available','reserved','allocated','installed','active','maintenance','failed','retired') DEFAULT NULL,
  `ServerUUID` varchar(36) DEFAULT NULL COMMENT 'UUID of server where motherboard is installed, if any',
  `Location` varchar(100) DEFAULT NULL COMMENT 'Physical location like datacenter, warehouse',
  `location_uuid` char(36) DEFAULT NULL COMMENT 'Logical FK -> locations.location_uuid',
  `RackPosition` varchar(20) DEFAULT NULL COMMENT 'Specific rack/shelf position',
  `StoreLocation` varchar(100) DEFAULT NULL COMMENT 'Shelf / bin for loose stock, e.g. "Shelf B3"',
  `PurchaseDate` date DEFAULT NULL,
  `InstallationDate` date DEFAULT NULL COMMENT 'When installed in current server',
  `WarrantyEndDate` date DEFAULT NULL,
  `Flag` varchar(50) DEFAULT NULL COMMENT 'Quick status flag or category',
  `Notes` text DEFAULT NULL COMMENT 'Any additional info or history',
  `CreatedAt` timestamp NOT NULL DEFAULT current_timestamp(),
  `UpdatedAt` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  `VendorID` int(11) DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;


CREATE TABLE `networkdeviceinventory` (
  `ID` int(11) NOT NULL,
  `UUID` varchar(50) NOT NULL COMMENT 'Model uuid -- models[].uuid in networkdevice/network-device-level-3.json',
  `AssetTag` varchar(20) DEFAULT NULL COMMENT 'System-issued unique unit identifier (BDC-NET-nnnnnn)',
  `SerialNumber` varchar(50) DEFAULT NULL COMMENT 'Manufacturer serial / service tag',
  `Status` tinyint(1) NOT NULL DEFAULT 1 COMMENT '0=Failed/Decommissioned, 1=Available, 2=In Use (racked)',
  `status_v2` enum('available','reserved','allocated','installed','active','maintenance','failed','retired') DEFAULT NULL,
  `ServerUUID` varchar(36) DEFAULT NULL COMMENT 'Always NULL: a network device is not installed in a server',
  `Location` varchar(100) DEFAULT NULL COMMENT 'Physical location like datacenter, warehouse',
  `location_uuid` char(36) DEFAULT NULL COMMENT 'Logical FK -> locations.location_uuid',
  `RackPosition` varchar(20) DEFAULT NULL COMMENT 'U range when racked, e.g. U40 or U40-U41',
  `StoreLocation` varchar(100) DEFAULT NULL COMMENT 'Shelf / bin for loose stock, e.g. "Shelf B3"',
  `PurchaseDate` date DEFAULT NULL,
  `InstallationDate` date DEFAULT NULL,
  `WarrantyEndDate` date DEFAULT NULL,
  `FailDate` date DEFAULT NULL COMMENT 'When the component failed',
  `Flag` varchar(50) DEFAULT NULL COMMENT 'Quick status flag or category',
  `Notes` text DEFAULT NULL COMMENT 'Any additional info or history',
  `CreatedAt` timestamp NOT NULL DEFAULT current_timestamp(),
  `UpdatedAt` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  `VendorID` int(11) DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;


CREATE TABLE `nicinventory` (
  `ID` int(11) NOT NULL,
  `UUID` varchar(255) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `AssetTag` varchar(20) DEFAULT NULL COMMENT 'System-issued unique unit identifier (BDC-NIC-nnnnnn)',
  `SerialNumber` varchar(50) DEFAULT NULL COMMENT 'Manufacturer serial number',
  `Status` tinyint(1) NOT NULL DEFAULT 1 COMMENT '0=Failed/Decommissioned, 1=Available, 2=In Use',
  `status_v2` enum('available','reserved','allocated','installed','active','maintenance','failed','retired') DEFAULT NULL,
  `ServerUUID` varchar(255) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `Location` varchar(100) DEFAULT NULL COMMENT 'Physical location like datacenter, warehouse',
  `location_uuid` char(36) DEFAULT NULL COMMENT 'Logical FK -> locations.location_uuid',
  `RackPosition` varchar(20) DEFAULT NULL COMMENT 'Specific rack/shelf position',
  `StoreLocation` varchar(100) DEFAULT NULL COMMENT 'Shelf / bin for loose stock, e.g. "Shelf B3"',
  `PurchaseDate` date DEFAULT NULL,
  `InstallationDate` date DEFAULT NULL COMMENT 'When installed in current server',
  `WarrantyEndDate` date DEFAULT NULL,
  `Flag` varchar(50) DEFAULT NULL COMMENT 'Quick status flag or category',
  `Notes` text DEFAULT NULL COMMENT 'Any additional info or history',
  `SourceType` varchar(20) DEFAULT 'component' COMMENT 'component=physical inventory, onboard=motherboard integrated',
  `ParentComponentUUID` varchar(255) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `ParentInventoryID` int(11) DEFAULT NULL COMMENT 'motherboardinventory.ID of the physical board this onboard NIC belongs to; NULL for component NICs',
  `OnboardNICIndex` int(11) DEFAULT NULL COMMENT 'Index of onboard NIC from motherboard specs (1, 2, etc.)',
  `CreatedAt` timestamp NOT NULL DEFAULT current_timestamp(),
  `UpdatedAt` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  `VendorID` int(11) DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;


CREATE TABLE `notifications` (
  `id` int(11) NOT NULL,
  `user_id` int(11) NOT NULL COMMENT 'Recipient',
  `event` varchar(50) NOT NULL COMMENT 'stage_activated, stage_reassigned, pipeline_completed, ...',
  `ticket_id` int(11) DEFAULT NULL COMMENT 'The Request it is about, when there is one',
  `actor_user_id` int(11) DEFAULT NULL COMMENT 'Who caused it',
  `title` varchar(255) NOT NULL,
  `body` text DEFAULT NULL,
  `link` varchar(500) DEFAULT NULL,
  `read_at` datetime DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;


CREATE TABLE `notification_deliveries` (
  `id` int(11) NOT NULL,
  `notification_id` int(11) NOT NULL,
  `channel` enum('email','teams') NOT NULL,
  `recipient` varchar(255) NOT NULL COMMENT 'Email address / Teams UPN at the time of the event',
  `status` enum('pending','sending','sent','failed') NOT NULL DEFAULT 'pending',
  `attempts` tinyint(3) UNSIGNED NOT NULL DEFAULT 0,
  `next_attempt_at` datetime NOT NULL DEFAULT current_timestamp(),
  `last_error` varchar(500) DEFAULT NULL,
  `sent_at` datetime DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;


CREATE TABLE `oauth_login_states` (
  `state_hash` char(64) NOT NULL COMMENT 'SHA-256 of the state value handed to the browser',
  `code_verifier` varchar(128) NOT NULL COMMENT 'PKCE verifier; never leaves the server',
  `nonce` varchar(128) NOT NULL COMMENT 'Expected id_token nonce claim',
  `client_ip` varchar(45) DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `expires_at` datetime NOT NULL,
  `used_at` datetime DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;


CREATE TABLE `password_resets` (
  `id` int(11) NOT NULL,
  `user_id` int(6) UNSIGNED NOT NULL,
  `token` varchar(64) NOT NULL,
  `expires_at` datetime NOT NULL,
  `created_at` datetime DEFAULT current_timestamp(),
  `used_at` datetime DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;


CREATE TABLE `pciecardinventory` (
  `ID` int(11) NOT NULL,
  `UUID` varchar(50) NOT NULL COMMENT 'Links to detailed specs in JSON',
  `AssetTag` varchar(20) DEFAULT NULL COMMENT 'System-issued unique unit identifier (BDC-PCI-nnnnnn)',
  `SerialNumber` varchar(50) DEFAULT NULL COMMENT 'Manufacturer serial number',
  `Status` tinyint(1) NOT NULL DEFAULT 1 COMMENT '0=Failed/Decommissioned, 1=Available, 2=In Use',
  `status_v2` enum('available','reserved','allocated','installed','active','maintenance','failed','retired') DEFAULT NULL,
  `ServerUUID` varchar(36) DEFAULT NULL COMMENT 'UUID of server where PCIe card is installed, if any',
  `Location` varchar(100) DEFAULT NULL COMMENT 'Physical location like datacenter, warehouse',
  `location_uuid` char(36) DEFAULT NULL COMMENT 'Logical FK -> locations.location_uuid',
  `RackPosition` varchar(20) DEFAULT NULL COMMENT 'Specific rack/shelf position',
  `StoreLocation` varchar(100) DEFAULT NULL COMMENT 'Shelf / bin for loose stock, e.g. "Shelf B3"',
  `PurchaseDate` date DEFAULT NULL,
  `InstallationDate` date DEFAULT NULL COMMENT 'When installed in current server',
  `WarrantyEndDate` date DEFAULT NULL,
  `Flag` varchar(50) DEFAULT NULL COMMENT 'Quick status flag or category',
  `Notes` text DEFAULT NULL COMMENT 'Any additional info or history',
  `CreatedAt` timestamp NOT NULL DEFAULT current_timestamp(),
  `UpdatedAt` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  `VendorID` int(11) DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;


CREATE TABLE `permissions` (
  `id` int(11) NOT NULL,
  `name` varchar(100) NOT NULL,
  `display_name` varchar(150) NOT NULL,
  `description` text DEFAULT NULL,
  `category` varchar(50) DEFAULT 'general',
  `is_basic` tinyint(1) DEFAULT 0 COMMENT '1 = basic permission given to new roles',
  `created_at` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;


CREATE TABLE `pipeline_stages` (
  `id` int(11) NOT NULL,
  `pipeline_template_id` int(11) NOT NULL COMMENT 'FK (logical) -> pipeline_templates.id',
  `name` varchar(120) NOT NULL COMMENT 'Stage name, e.g. Approval / Install / Verify',
  `position` int(11) NOT NULL COMMENT '1-based order within the template',
  `default_assignee_user_id` int(6) UNSIGNED DEFAULT NULL COMMENT 'Default owner (user) -> users.id',
  `default_assignee_role_id` int(11) DEFAULT NULL COMMENT 'Default owner (role) -> roles.id',
  `instructions` text DEFAULT NULL COMMENT 'What the owner should do at this stage',
  `effect_type` varchar(40) DEFAULT NULL COMMENT 'NULL = status tracking only. Known: grant_temporary_permission',
  `effect_config` text DEFAULT NULL COMMENT 'JSON parameters for effect_type; ignored when effect_type IS NULL',
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci COMMENT='Ordered stage templates per pipeline type';


CREATE TABLE `pipeline_templates` (
  `id` int(11) NOT NULL,
  `name` varchar(120) NOT NULL COMMENT 'Display name, e.g. RAM Upgrade',
  `description` text DEFAULT NULL,
  `is_active` tinyint(1) NOT NULL DEFAULT 1 COMMENT '0 = archived, cannot start new pipelines',
  `is_system` tinyint(1) NOT NULL DEFAULT 0 COMMENT '1 = built-in type; cannot be deleted/renamed/archived',
  `asks_for_server` tinyint(1) NOT NULL DEFAULT 1 COMMENT '1 = the create form asks which server this request is about (optional context). 0 = do not ask. Applies only to types whose approval step performs no action.',
  `asks_for_components` tinyint(1) NOT NULL DEFAULT 1 COMMENT '1 = the create form offers a Components list. 0 = do not offer it. Applies only to types whose approval step performs no action.',
  `created_by` int(6) UNSIGNED DEFAULT NULL COMMENT 'User who created the type',
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci COMMENT='Pipeline type definitions';


CREATE TABLE `racks` (
  `id` int(11) NOT NULL,
  `rack_uuid` varchar(36) NOT NULL,
  `name` varchar(100) NOT NULL,
  `location` varchar(100) DEFAULT NULL,
  `location_uuid` char(36) DEFAULT NULL COMMENT 'Logical FK -> locations.location_uuid. Supersedes the location text.',
  `floor` varchar(50) DEFAULT NULL COMMENT 'Floor / room within the location, e.g. "2" or "DC-1"',
  `total_u` int(11) NOT NULL DEFAULT 42,
  `numbering_top_down` tinyint(1) NOT NULL DEFAULT 0,
  `notes` text DEFAULT NULL,
  `created_by` int(6) UNSIGNED DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;


CREATE TABLE `rack_enclosures` (
  `id` int(11) NOT NULL,
  `enclosure_uuid` varchar(36) NOT NULL COMMENT 'Stable public identifier',
  `rack_uuid` varchar(36) NOT NULL COMMENT 'FK (logical) -> racks.rack_uuid',
  `name` varchar(100) NOT NULL COMMENT 'Display name, e.g. FX2S-01',
  `chassis_uuid` varchar(36) DEFAULT NULL COMMENT 'FK (logical) -> ims-data chassis spec uuid (the enclosure model)',
  `model` varchar(100) DEFAULT NULL COMMENT 'Snapshot of the spec model name, e.g. PowerEdge FX2s',
  `serial_number` varchar(50) DEFAULT NULL COMMENT 'Service tag of the enclosure itself, operator-entered',
  `start_u` int(11) NOT NULL COMMENT 'Lowest U occupied (1-based)',
  `u_height` int(11) NOT NULL DEFAULT 1 COMMENT 'Number of U occupied (>=1), from the spec u_size',
  `slot_rows` tinyint(4) NOT NULL DEFAULT 1 COMMENT 'Bay grid rows (FX2s = 2)',
  `slot_cols` tinyint(4) NOT NULL DEFAULT 1 COMMENT 'Bay grid columns (FX2s = 2)',
  `notes` text DEFAULT NULL,
  `created_by` int(6) UNSIGNED DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci COMMENT='Blade/modular enclosures placed in racks; servers slot into these';


CREATE TABLE `rack_network_devices` (
  `id` int(11) NOT NULL,
  `rack_uuid` varchar(36) NOT NULL COMMENT 'FK (logical) -> racks.rack_uuid',
  `inventory_id` int(11) NOT NULL COMMENT 'FK (logical) -> networkdeviceinventory.ID',
  `start_u` int(11) NOT NULL COMMENT 'Lowest U occupied (1-based)',
  `u_height` int(11) NOT NULL DEFAULT 1 COMMENT 'Number of U occupied (>=1), snapshot of the spec u_size',
  `created_by` int(6) UNSIGNED DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci COMMENT='Network device placements within racks (U-position)';


CREATE TABLE `rack_servers` (
  `id` int(11) NOT NULL,
  `rack_uuid` varchar(36) NOT NULL,
  `enclosure_uuid` varchar(36) DEFAULT NULL COMMENT 'FK (logical) -> rack_enclosures.enclosure_uuid. NULL = placed directly in the rack.',
  `slot_index` tinyint(4) DEFAULT NULL COMMENT 'Bay number within the enclosure, 1-based row-major. NULL when enclosure_uuid is NULL.',
  `config_uuid` varchar(36) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL COMMENT 'FK (logical) -> server_configurations.config_uuid',
  `start_u` int(11) NOT NULL,
  `u_height` int(11) NOT NULL DEFAULT 1,
  `created_by` int(6) UNSIGNED DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;


CREATE TABLE `raminventory` (
  `ID` int(11) NOT NULL,
  `UUID` varchar(50) NOT NULL COMMENT 'Links to detailed specs in JSON',
  `AssetTag` varchar(20) DEFAULT NULL COMMENT 'System-issued unique unit identifier (BDC-RAM-nnnnnn)',
  `SerialNumber` varchar(50) DEFAULT NULL COMMENT 'Manufacturer serial number',
  `Status` tinyint(1) NOT NULL DEFAULT 1 COMMENT '0=Failed/Decommissioned, 1=Available, 2=In Use',
  `status_v2` enum('available','reserved','allocated','installed','active','maintenance','failed','retired') DEFAULT NULL,
  `ServerUUID` varchar(36) DEFAULT NULL COMMENT 'UUID of server where RAM is installed, if any',
  `Location` varchar(100) DEFAULT NULL COMMENT 'Physical location like datacenter, warehouse',
  `location_uuid` char(36) DEFAULT NULL COMMENT 'Logical FK -> locations.location_uuid',
  `RackPosition` varchar(20) DEFAULT NULL COMMENT 'Specific rack/shelf position',
  `StoreLocation` varchar(100) DEFAULT NULL COMMENT 'Shelf / bin for loose stock, e.g. "Shelf B3"',
  `PurchaseDate` date DEFAULT NULL,
  `InstallationDate` date DEFAULT NULL COMMENT 'When installed in current server',
  `WarrantyEndDate` date DEFAULT NULL,
  `Flag` varchar(50) DEFAULT NULL COMMENT 'Quick status flag or category',
  `Notes` text DEFAULT NULL COMMENT 'Any additional info or history',
  `CreatedAt` timestamp NOT NULL DEFAULT current_timestamp(),
  `UpdatedAt` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  `VendorID` int(11) DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;


CREATE TABLE `revoked_tokens` (
  `jti` varchar(64) NOT NULL,
  `user_id` int(11) NOT NULL,
  `expires_at` datetime NOT NULL,
  `revoked_at` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;


CREATE TABLE `risercardinventory` (
  `ID` int(11) NOT NULL,
  `UUID` varchar(50) NOT NULL COMMENT 'Links to detailed specs in JSON',
  `AssetTag` varchar(20) DEFAULT NULL COMMENT 'System-issued unique unit identifier (BDC-RSR-nnnnnn)',
  `SerialNumber` varchar(50) DEFAULT NULL COMMENT 'Manufacturer serial number',
  `Status` tinyint(1) NOT NULL DEFAULT 1 COMMENT '0=Failed/Decommissioned, 1=Available, 2=In Use',
  `status_v2` enum('available','reserved','allocated','installed','active','maintenance','failed','retired') DEFAULT NULL,
  `ServerUUID` varchar(36) DEFAULT NULL COMMENT 'UUID of server where riser card is installed, if any',
  `Location` varchar(100) DEFAULT NULL COMMENT 'Physical location like datacenter, warehouse',
  `location_uuid` char(36) DEFAULT NULL COMMENT 'Logical FK -> locations.location_uuid',
  `RackPosition` varchar(20) DEFAULT NULL COMMENT 'Specific rack/shelf position',
  `StoreLocation` varchar(100) DEFAULT NULL COMMENT 'Shelf / bin for loose stock, e.g. "Shelf B3"',
  `PurchaseDate` date DEFAULT NULL,
  `InstallationDate` date DEFAULT NULL COMMENT 'When installed in current server',
  `WarrantyEndDate` date DEFAULT NULL,
  `FailDate` date DEFAULT NULL COMMENT 'When the component failed',
  `Flag` varchar(50) DEFAULT NULL COMMENT 'Quick status flag or category',
  `Notes` text DEFAULT NULL COMMENT 'Any additional info or history',
  `CreatedAt` timestamp NOT NULL DEFAULT current_timestamp(),
  `UpdatedAt` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  `VendorID` int(11) DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;


CREATE TABLE `roles` (
  `id` int(11) NOT NULL,
  `name` varchar(50) NOT NULL,
  `display_name` varchar(100) NOT NULL,
  `description` text DEFAULT NULL,
  `is_default` tinyint(1) DEFAULT 0,
  `is_system` tinyint(1) DEFAULT 0 COMMENT '1 = system role, cannot be deleted',
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;


CREATE TABLE `role_permissions` (
  `id` int(11) NOT NULL,
  `role_id` int(11) NOT NULL,
  `permission_id` int(11) NOT NULL,
  `granted` tinyint(1) DEFAULT 1 COMMENT '1 = granted, 0 = denied',
  `created_at` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;


CREATE TABLE `serverplatforminventory` (
  `ID` int(11) NOT NULL,
  `UUID` varchar(50) NOT NULL COMMENT 'Platform VERSION uuid -- models[].uuid in serverplatform/server-platform-level-3.json',
  `AssetTag` varchar(20) DEFAULT NULL COMMENT 'System-issued unique unit identifier (BDC-SPF-nnnnnn)',
  `SerialNumber` varchar(50) DEFAULT NULL COMMENT 'Manufacturer serial / service tag of the box',
  `Status` tinyint(1) NOT NULL DEFAULT 1 COMMENT '0=Failed/Decommissioned, 1=Available, 2=In Use',
  `status_v2` enum('available','reserved','allocated','installed','active','maintenance','failed','retired') DEFAULT NULL,
  `ServerUUID` varchar(36) DEFAULT NULL COMMENT 'UUID of the server configuration this box is built into, if any',
  `Location` varchar(100) DEFAULT NULL COMMENT 'Physical location like datacenter, warehouse',
  `location_uuid` char(36) DEFAULT NULL COMMENT 'Logical FK -> locations.location_uuid',
  `RackPosition` varchar(20) DEFAULT NULL COMMENT 'Specific rack/shelf position',
  `StoreLocation` varchar(100) DEFAULT NULL COMMENT 'Shelf / bin for loose stock, e.g. "Shelf B3"',
  `PurchaseDate` date DEFAULT NULL,
  `InstallationDate` date DEFAULT NULL COMMENT 'When built into its current server',
  `WarrantyEndDate` date DEFAULT NULL,
  `FailDate` date DEFAULT NULL COMMENT 'When the component failed',
  `Flag` varchar(50) DEFAULT NULL COMMENT 'Quick status flag or category',
  `Notes` text DEFAULT NULL COMMENT 'Any additional info or history',
  `CreatedAt` timestamp NOT NULL DEFAULT current_timestamp(),
  `UpdatedAt` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  `VendorID` int(11) DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;


CREATE TABLE `server_configurations` (
  `id` int(11) NOT NULL,
  `config_uuid` varchar(36) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `server_name` varchar(255) NOT NULL COMMENT 'Server name for the configuration',
  `serial_number` varchar(50) DEFAULT NULL COMMENT 'Manufacturer serial of the physical server, typed in by the operator on create. UNIQUE. NULL for virtual/sandbox builds and for imported or pre-existing configs.',
  `description` text DEFAULT NULL COMMENT 'Description of the server configuration',
  `motherboard_uuid` varchar(50) DEFAULT NULL,
  `chassis_uuid` varchar(50) DEFAULT NULL,
  `platform_uuid` varchar(36) DEFAULT NULL COMMENT 'Server compute platform UUID (ims-data/serverplatform spec)',
  `platform_version_uuid` varchar(36) DEFAULT NULL COMMENT 'Installed platform VERSION uuid = serverplatforminventory.UUID; its presence locks the board and chassis',
  `platform_name` varchar(150) DEFAULT NULL COMMENT 'Platform label as stamped at selection time, e.g. HPE ProLiant DL360 Gen10',
  `configuration_status` tinyint(1) NOT NULL DEFAULT 1 COMMENT '0=Draft, 1=Validated, 2=Built, 3=Deployed',
  `status_v2` enum('draft','building','validating','validated','finalized','deployed','maintenance','retired') DEFAULT NULL,
  `is_virtual` tinyint(1) DEFAULT 0 COMMENT '0=Real Server Config, 1=Virtual/Test Config',
  `is_sandbox` tinyint(1) NOT NULL DEFAULT 0 COMMENT '0=Normal config, 1=Compatibility bench build (always is_virtual=1; reserves nothing)',
  `power_consumption` int(11) DEFAULT NULL COMMENT 'Estimated power consumption in watts',
  `compatibility_score` decimal(3,2) DEFAULT NULL COMMENT 'Compatibility score (0.00-1.00), maintained by ServerBuilder (A-L2/F-17)',
  `validation_results` longtext DEFAULT NULL COMMENT 'JSON validation results',
  `created_by` int(6) UNSIGNED DEFAULT NULL COMMENT 'User who created the configuration',
  `updated_by` int(6) UNSIGNED DEFAULT NULL COMMENT 'User who last updated the configuration',
  `built_date` datetime DEFAULT NULL COMMENT 'When the server was physically built',
  `deployed_date` datetime DEFAULT NULL COMMENT 'When the server was deployed',
  `location` varchar(100) DEFAULT NULL COMMENT 'Physical location of built server',
  `location_uuid` char(36) DEFAULT NULL COMMENT 'Logical FK -> locations.location_uuid. Derived from the rack when racked.',
  `rack_position` varchar(20) DEFAULT NULL COMMENT 'Rack position if deployed',
  `notes` text DEFAULT NULL COMMENT 'Additional notes about the configuration',
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  `revision` int(10) UNSIGNED NOT NULL DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci COMMENT='Server configurations and builds';


CREATE TABLE `server_configurations_json_archive` (
  `config_uuid` varchar(36) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL COMMENT 'server_configurations.config_uuid at archive time',
  `archived_at` datetime NOT NULL DEFAULT current_timestamp(),
  `cpu_configuration` longtext DEFAULT NULL,
  `ram_configuration` longtext DEFAULT NULL,
  `storage_configuration` longtext DEFAULT NULL,
  `caddy_configuration` longtext DEFAULT NULL,
  `nic_config` longtext DEFAULT NULL,
  `sfp_configuration` longtext DEFAULT NULL,
  `pciecard_configurations` longtext DEFAULT NULL,
  `hbacard_config` longtext DEFAULT NULL,
  `hbacard_uuid` varchar(36) DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci COMMENT='U-D.3c: frozen copy of the nine legacy JSON columns dropped from server_configurations. Written once by seeder 2026_08_30_002; no application code reads or writes this table.';


CREATE TABLE `server_configuration_history` (
  `id` int(11) NOT NULL,
  `config_uuid` varchar(36) NOT NULL,
  `action` varchar(50) NOT NULL COMMENT 'created, updated, component_added, component_removed, validated, etc.',
  `component_type` varchar(20) DEFAULT NULL,
  `component_uuid` varchar(36) DEFAULT NULL,
  `metadata` text DEFAULT NULL COMMENT 'JSON metadata for the action',
  `created_by` int(11) DEFAULT NULL,
  `user_id` int(11) NOT NULL,
  `changes` longtext DEFAULT NULL COMMENT 'JSON of changes made',
  `old_values` longtext DEFAULT NULL COMMENT 'JSON of old values',
  `new_values` longtext DEFAULT NULL COMMENT 'JSON of new values',
  `ip_address` varchar(45) DEFAULT NULL,
  `user_agent` text DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


CREATE TABLE `server_ip_addresses` (
  `id` int(10) UNSIGNED NOT NULL,
  `config_uuid` varchar(64) NOT NULL,
  `ip_address` varchar(45) NOT NULL,
  `ip_type` enum('public','private') NOT NULL,
  `label` varchar(100) DEFAULT NULL,
  `created_by` int(11) DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


CREATE TABLE `server_movements` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `config_uuid` char(36) NOT NULL COMMENT 'Logical FK -> server_configurations.config_uuid',
  `from_location_uuid` char(36) DEFAULT NULL COMMENT 'Logical FK -> locations.location_uuid',
  `from_location_name` varchar(100) DEFAULT NULL COMMENT 'Snapshot: survives a rename or delete',
  `from_rack_uuid` char(36) DEFAULT NULL COMMENT 'Logical FK -> racks.rack_uuid; NULL when it was unracked',
  `from_rack_name` varchar(100) DEFAULT NULL COMMENT 'Snapshot',
  `from_floor` varchar(50) DEFAULT NULL COMMENT 'Snapshot of racks.floor',
  `from_start_u` int(11) DEFAULT NULL COMMENT 'Lowest U occupied before the move',
  `from_u_height` int(11) DEFAULT NULL COMMENT 'U count before the move',
  `to_location_uuid` char(36) DEFAULT NULL COMMENT 'Logical FK -> locations.location_uuid',
  `to_location_name` varchar(100) DEFAULT NULL COMMENT 'Snapshot',
  `to_rack_uuid` char(36) DEFAULT NULL COMMENT 'NULL when the server was pulled out of the rack',
  `to_rack_name` varchar(100) DEFAULT NULL COMMENT 'Snapshot',
  `to_floor` varchar(50) DEFAULT NULL COMMENT 'Snapshot of racks.floor',
  `to_start_u` int(11) DEFAULT NULL COMMENT 'Lowest U occupied after the move',
  `to_u_height` int(11) DEFAULT NULL COMMENT 'U count after the move',
  `components_moved` int(11) NOT NULL DEFAULT 0 COMMENT 'Inventory rows re-stamped by this move',
  `reason` varchar(255) DEFAULT NULL COMMENT 'Free text from the mover',
  `ticket_id` int(10) UNSIGNED DEFAULT NULL COMMENT 'Logical FK -> tickets.id when moved by an approved Request',
  `moved_by` int(6) UNSIGNED DEFAULT NULL COMMENT 'Logical FK -> users.id',
  `moved_at` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci COMMENT='Physical relocation history for server configurations';


CREATE TABLE `sfpinventory` (
  `ID` int(11) NOT NULL,
  `UUID` varchar(255) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT 'Links to detailed specs in JSON',
  `AssetTag` varchar(20) DEFAULT NULL COMMENT 'System-issued unique unit identifier (BDC-SFP-nnnnnn)',
  `SerialNumber` varchar(50) DEFAULT NULL COMMENT 'Manufacturer serial number',
  `Status` tinyint(1) NOT NULL DEFAULT 1 COMMENT '0=Failed/Decommissioned, 1=Available, 2=In Use',
  `status_v2` enum('available','reserved','allocated','installed','active','maintenance','failed','retired') DEFAULT NULL,
  `ServerUUID` varchar(255) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT 'UUID of server configuration where SFP is used',
  `Location` varchar(100) DEFAULT NULL COMMENT 'Physical location like datacenter, warehouse',
  `location_uuid` char(36) DEFAULT NULL COMMENT 'Logical FK -> locations.location_uuid',
  `RackPosition` varchar(20) DEFAULT NULL COMMENT 'Specific rack/shelf position',
  `StoreLocation` varchar(100) DEFAULT NULL COMMENT 'Shelf / bin for loose stock, e.g. "Shelf B3"',
  `PurchaseDate` date DEFAULT NULL,
  `InstallationDate` date DEFAULT NULL COMMENT 'When installed in current server',
  `WarrantyEndDate` date DEFAULT NULL,
  `Flag` varchar(50) DEFAULT NULL COMMENT 'Quick status flag or category',
  `Notes` text DEFAULT NULL COMMENT 'Any additional info or history',
  `ParentNICUUID` varchar(255) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT 'UUID of NIC card this SFP is installed in',
  `PortIndex` int(11) DEFAULT NULL COMMENT 'Port number on the NIC (1, 2, 3, etc.)',
  `CreatedAt` timestamp NOT NULL DEFAULT current_timestamp(),
  `UpdatedAt` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  `VendorID` int(11) DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci COMMENT='SFP/SFP+ transceiver module inventory';


CREATE TABLE `storageinventory` (
  `ID` int(11) NOT NULL,
  `UUID` varchar(50) NOT NULL COMMENT 'Links to detailed specs in JSON',
  `AssetTag` varchar(20) DEFAULT NULL COMMENT 'System-issued unique unit identifier (BDC-STO-nnnnnn)',
  `SerialNumber` varchar(50) DEFAULT NULL COMMENT 'Manufacturer serial number',
  `Status` tinyint(1) NOT NULL DEFAULT 1 COMMENT '0=Failed/Decommissioned, 1=Available, 2=In Use',
  `status_v2` enum('available','reserved','allocated','installed','active','maintenance','failed','retired') DEFAULT NULL,
  `ServerUUID` varchar(36) DEFAULT NULL COMMENT 'UUID of server where storage is installed, if any',
  `Location` varchar(100) DEFAULT NULL COMMENT 'Physical location like datacenter, warehouse',
  `location_uuid` char(36) DEFAULT NULL COMMENT 'Logical FK -> locations.location_uuid',
  `RackPosition` varchar(20) DEFAULT NULL COMMENT 'Specific rack/shelf position',
  `StoreLocation` varchar(100) DEFAULT NULL COMMENT 'Shelf / bin for loose stock, e.g. "Shelf B3"',
  `PurchaseDate` date DEFAULT NULL,
  `InstallationDate` date DEFAULT NULL COMMENT 'When installed in current server',
  `WarrantyEndDate` date DEFAULT NULL,
  `Flag` varchar(50) DEFAULT NULL COMMENT 'Quick status flag or category',
  `Notes` text DEFAULT NULL COMMENT 'Any additional info or history',
  `CreatedAt` timestamp NOT NULL DEFAULT current_timestamp(),
  `UpdatedAt` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  `VendorID` int(11) DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;


CREATE TABLE `tickets` (
  `id` int(10) UNSIGNED NOT NULL,
  `ticket_number` varchar(20) NOT NULL COMMENT 'Format: TKT-YYYYMMDD-XXXX',
  `title` varchar(255) NOT NULL,
  `description` text NOT NULL,
  `status` enum('draft','pending','approved','in_progress','deployed','completed','rejected','cancelled') NOT NULL DEFAULT 'draft',
  `priority` enum('low','medium','high','urgent') NOT NULL DEFAULT 'medium',
  `target_server_uuid` varchar(36) DEFAULT NULL COMMENT 'Server configuration UUID this ticket targets',
  `requested_access` text DEFAULT NULL COMMENT 'JSON array of permission names the requester asked for; NULL = the whole step ceiling',
  `pipeline_template_id` int(11) DEFAULT NULL COMMENT 'Set => ticket is a pipeline instance (logical FK -> pipeline_templates.id)',
  `pipeline_type_name` varchar(150) DEFAULT NULL COMMENT 'Snapshot of pipeline_templates.name, so a request stays readable after its type is deleted',
  `current_stage_progress_id` int(11) DEFAULT NULL COMMENT 'Active ticket_stage_progress row for this pipeline',
  `parent_ticket_id` int(10) UNSIGNED DEFAULT NULL COMMENT 'This request is a prerequisite OF that one (logical FK -> tickets.id). NULL = top-level.',
  `created_by` int(10) UNSIGNED NOT NULL COMMENT 'User ID who created ticket',
  `assigned_to` int(10) UNSIGNED DEFAULT NULL COMMENT 'User ID assigned to handle ticket',
  `assigned_to_role` int(11) DEFAULT NULL COMMENT 'Role ID assigned to handle ticket (references acl_roles.id)',
  `rejection_reason` text DEFAULT NULL COMMENT 'Required when status = rejected',
  `deployment_notes` text DEFAULT NULL COMMENT 'Notes added during deployment',
  `completion_notes` text DEFAULT NULL COMMENT 'Notes added when completed',
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  `submitted_at` timestamp NULL DEFAULT NULL COMMENT 'When status changed from draft to pending',
  `approved_at` timestamp NULL DEFAULT NULL COMMENT 'When status changed to approved',
  `deployed_at` timestamp NULL DEFAULT NULL COMMENT 'When status changed to deployed',
  `completed_at` timestamp NULL DEFAULT NULL COMMENT 'When status changed to completed'
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='Core ticketing system table';


CREATE TABLE `ticket_actions` (
  `id` int(10) UNSIGNED NOT NULL,
  `ticket_id` int(10) UNSIGNED NOT NULL COMMENT 'Logical FK -> tickets.id (no constraint, by convention)',
  `position` int(11) NOT NULL COMMENT '1-based execution order',
  `action_type` varchar(48) NOT NULL COMMENT 'RequestActionExecutor::ACTION_TYPES key',
  `payload` text NOT NULL COMMENT 'JSON parameters for the action',
  `status` enum('pending','executed','failed') NOT NULL DEFAULT 'pending',
  `result` text DEFAULT NULL COMMENT 'JSON: what happened, or the engine error',
  `executed_at` datetime DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='Work an approved Request performs automatically';


CREATE TABLE `ticket_history` (
  `id` int(10) UNSIGNED NOT NULL,
  `ticket_id` int(10) UNSIGNED NOT NULL,
  `action` varchar(50) NOT NULL COMMENT 'created, submitted, approved, rejected, deployed, completed, etc.',
  `old_value` text DEFAULT NULL COMMENT 'Previous value (JSON for complex data)',
  `new_value` text DEFAULT NULL COMMENT 'New value (JSON for complex data)',
  `changed_by` int(10) UNSIGNED NOT NULL COMMENT 'User ID who made the change',
  `notes` text DEFAULT NULL COMMENT 'Additional notes about the change',
  `ip_address` varchar(45) DEFAULT NULL COMMENT 'IP address of user',
  `user_agent` varchar(255) DEFAULT NULL COMMENT 'Browser/client info',
  `created_at` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='Audit trail for all ticket changes';


CREATE TABLE `ticket_items` (
  `id` int(10) UNSIGNED NOT NULL,
  `ticket_id` int(10) UNSIGNED NOT NULL,
  `component_type` enum('chassis','motherboard','cpu','ram','storage','nic','hbacard','pciecard','risercard','caddy','sfp','serverplatform','networkdevice') NOT NULL,
  `component_uuid` varchar(36) NOT NULL COMMENT 'UUID from All-JSON files',
  `quantity` int(10) UNSIGNED NOT NULL DEFAULT 1,
  `action` enum('add','remove','replace') NOT NULL DEFAULT 'add',
  `component_name` varchar(255) NOT NULL COMMENT 'Component name at time of request',
  `component_specs` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL COMMENT 'Full component specs snapshot' CHECK (json_valid(`component_specs`)),
  `is_validated` tinyint(1) NOT NULL DEFAULT 0 COMMENT '1 if UUID validated against JSON files',
  `is_compatible` tinyint(1) NOT NULL DEFAULT 0 COMMENT '1 if compatible with target server',
  `compatibility_notes` text DEFAULT NULL COMMENT 'Compatibility check results',
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='Components requested in tickets';


CREATE TABLE `ticket_number_counters` (
  `counter_date` date NOT NULL,
  `next_seq` int(10) UNSIGNED NOT NULL DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


CREATE TABLE `ticket_stage_progress` (
  `id` int(11) NOT NULL,
  `ticket_id` int(10) UNSIGNED NOT NULL COMMENT 'FK (logical) -> tickets.id',
  `stage_template_id` int(11) DEFAULT NULL COMMENT 'Source stage (NULL if template later deleted)',
  `name` varchar(120) NOT NULL COMMENT 'Snapshot of stage name',
  `position` int(11) NOT NULL COMMENT 'Snapshot of stage order',
  `status` enum('pending','active','completed','skipped','rejected') NOT NULL DEFAULT 'pending',
  `assigned_to_user_id` int(6) UNSIGNED DEFAULT NULL COMMENT 'Owner (user) for this instance',
  `assigned_to_role_id` int(11) DEFAULT NULL COMMENT 'Owner (role) for this instance',
  `claimed_by_user_id` int(6) UNSIGNED DEFAULT NULL COMMENT 'Who accepted a role-owned stage',
  `claimed_at` timestamp NULL DEFAULT NULL,
  `started_at` timestamp NULL DEFAULT NULL COMMENT 'When the stage became active',
  `completed_at` timestamp NULL DEFAULT NULL,
  `completed_by_user_id` int(6) UNSIGNED DEFAULT NULL,
  `notes` text DEFAULT NULL COMMENT 'What the actor did at this stage',
  `effect_type` varchar(40) DEFAULT NULL COMMENT 'Snapshot of pipeline_stages.effect_type taken when the request was created',
  `effect_config` text DEFAULT NULL COMMENT 'Snapshot of pipeline_stages.effect_config taken when the request was created',
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci COMMENT='Live per-stage state of running pipelines';


CREATE TABLE `users` (
  `id` int(6) UNSIGNED NOT NULL,
  `firstname` varchar(255) DEFAULT NULL,
  `lastname` varchar(255) DEFAULT NULL,
  `username` varchar(30) NOT NULL,
  `password` varchar(255) NOT NULL,
  `email` varchar(50) NOT NULL,
  `status` varchar(20) NOT NULL DEFAULT 'active',
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `password_changed_at` datetime DEFAULT NULL,
  `azure_oid` varchar(64) DEFAULT NULL COMMENT 'Entra ID object id (oid claim); NULL = not linked to a Microsoft account'
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;


CREATE TABLE `user_notification_prefs` (
  `user_id` int(11) NOT NULL,
  `email_enabled` tinyint(1) NOT NULL DEFAULT 1,
  `teams_enabled` tinyint(1) NOT NULL DEFAULT 1,
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;


CREATE TABLE `user_permissions` (
  `id` int(11) NOT NULL,
  `user_id` int(11) NOT NULL,
  `permission_id` int(11) NOT NULL,
  `scope_type` varchar(32) NOT NULL DEFAULT '' COMMENT ''''' = global grant; ''server_config'' = limited to one configuration',
  `scope_id` varchar(64) NOT NULL DEFAULT '' COMMENT 'The scope target (a server_configurations.config_uuid); '''' when global',
  `expires_at` datetime DEFAULT NULL COMMENT 'NULL = permanent grant; otherwise the grant is ignored from this moment on',
  `revoked_at` datetime DEFAULT NULL COMMENT 'Set to revoke a grant before its natural expiry; NULL = not revoked',
  `granted_by` int(6) UNSIGNED DEFAULT NULL COMMENT 'users.id of the approver who created this grant',
  `source_ticket_id` int(10) UNSIGNED DEFAULT NULL COMMENT 'tickets.id of the Request whose approval produced this grant',
  `created_at` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;


CREATE TABLE `user_permissions_retired_grants` (
  `id` int(11) NOT NULL,
  `user_id` int(11) NOT NULL,
  `permission_id` int(11) NOT NULL,
  `permission_name` varchar(100) DEFAULT NULL,
  `scope_type` varchar(32) NOT NULL DEFAULT '',
  `scope_id` varchar(64) NOT NULL DEFAULT '',
  `expires_at` datetime DEFAULT NULL,
  `revoked_at` datetime DEFAULT NULL,
  `granted_by` int(6) UNSIGNED DEFAULT NULL,
  `source_ticket_id` int(10) UNSIGNED DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `retired_at` datetime NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci COMMENT='Temporary/scoped grants removed by seeder 2026_08_23_005';


CREATE TABLE `user_roles` (
  `id` int(11) NOT NULL,
  `user_id` int(6) UNSIGNED NOT NULL,
  `role_id` int(11) NOT NULL,
  `assigned_by` int(6) UNSIGNED DEFAULT NULL,
  `assigned_at` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;


CREATE TABLE `vendors` (
  `id` int(11) NOT NULL,
  `name` varchar(200) NOT NULL,
  `email` varchar(200) DEFAULT NULL,
  `phone` varchar(50) DEFAULT NULL,
  `phone2` varchar(50) DEFAULT NULL COMMENT 'Additional phone number',
  `address` text DEFAULT NULL COMMENT 'Postal address',
  `bank_details` text DEFAULT NULL COMMENT 'Banking information (free-form)',
  `sells` text DEFAULT NULL COMMENT 'CSV of component types the vendor sells',
  `notes` text DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NULL DEFAULT current_timestamp() ON UPDATE current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;


ALTER TABLE `acl_permissions`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `permission_name` (`permission_name`);


ALTER TABLE `auth_tokens`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `token` (`token`),
  ADD KEY `fk_user` (`user_id`);


ALTER TABLE `backfill_quarantine`
  ADD PRIMARY KEY (`id`),
  ADD KEY `k_run_config` (`run_id`,`config_uuid`);


ALTER TABLE `bulk_operation_keys`
  ADD PRIMARY KEY (`user_id`,`module`,`idempotency_key`),
  ADD KEY `ix_bok_created` (`created_at`);


ALTER TABLE `caddyinventory`
  ADD PRIMARY KEY (`ID`),
  ADD UNIQUE KEY `idx_serial_number` (`SerialNumber`),
  ADD UNIQUE KEY `uq_asset_tag` (`AssetTag`),
  ADD KEY `idx_caddy_status` (`Status`),
  ADD KEY `idx_uuid` (`UUID`),
  ADD KEY `idx_server_uuid` (`ServerUUID`),
  ADD KEY `idx_caddyinventory_location` (`location_uuid`),
  ADD KEY `ix_caddyinventory_serveruuid` (`ServerUUID`),
  ADD KEY `ix_caddyinventory_uuid` (`UUID`);


ALTER TABLE `chassisinventory`
  ADD PRIMARY KEY (`ID`),
  ADD UNIQUE KEY `uq_asset_tag` (`AssetTag`),
  ADD UNIQUE KEY `idx_serial_number` (`SerialNumber`),
  ADD KEY `idx_uuid` (`UUID`),
  ADD KEY `idx_server_uuid` (`ServerUUID`),
  ADD KEY `idx_chassis_status` (`Status`),
  ADD KEY `idx_chassisinventory_location` (`location_uuid`),
  ADD KEY `ix_chassisinventory_serveruuid` (`ServerUUID`),
  ADD KEY `ix_chassisinventory_uuid` (`UUID`);


ALTER TABLE `compatibility_log`
  ADD PRIMARY KEY (`id`),
  ADD KEY `idx_session_id` (`session_id`),
  ADD KEY `idx_operation_type` (`operation_type`),
  ADD KEY `idx_user_id` (`user_id`),
  ADD KEY `idx_created_at` (`created_at`);


ALTER TABLE `compatibility_rules`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `rule_name` (`rule_name`),
  ADD KEY `idx_rule_type` (`rule_type`),
  ADD KEY `idx_rule_priority` (`rule_priority`),
  ADD KEY `idx_is_active` (`is_active`);


ALTER TABLE `component_compatibility`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `unique_compatibility` (`component_type_1`,`component_uuid_1`,`component_type_2`,`component_uuid_2`),
  ADD KEY `idx_comp_type_1` (`component_type_1`),
  ADD KEY `idx_comp_type_2` (`component_type_2`),
  ADD KEY `idx_comp_uuid_1` (`component_uuid_1`),
  ADD KEY `idx_comp_uuid_2` (`component_uuid_2`),
  ADD KEY `idx_compatibility_status` (`compatibility_status`);


ALTER TABLE `component_models`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `uq_spec_uuid` (`spec_uuid`),
  ADD KEY `idx_type` (`component_type`),
  ADD KEY `idx_type_retired` (`component_type`,`is_retired`),
  ADD KEY `idx_model_name` (`model_name`),
  ADD KEY `idx_part_number` (`part_number`),
  ADD KEY `idx_brand` (`brand`),
  ADD KEY `idx_type_capacity` (`component_type`,`capacity_gb`),
  ADD KEY `idx_type_socket` (`component_type`,`socket`),
  ADD KEY `idx_type_form_factor` (`component_type`,`form_factor`),
  ADD KEY `idx_checksum` (`source_checksum`);

ALTER TABLE `component_models` ADD FULLTEXT KEY `ft_model_search` (`model_name`,`display_name`,`brand`,`part_number`);


ALTER TABLE `component_movements`
  ADD PRIMARY KEY (`id`),
  ADD KEY `idx_component_movements_unit` (`component_type`,`inventory_id`,`moved_at`),
  ADD KEY `idx_component_movements_to_location` (`to_location_uuid`),
  ADD KEY `idx_component_movements_ticket` (`ticket_id`),
  ADD KEY `idx_component_movements_handover` (`handover_user_id`);


ALTER TABLE `component_specifications`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `unique_component_spec` (`component_uuid`,`specification_key`),
  ADD KEY `idx_component_uuid` (`component_uuid`),
  ADD KEY `idx_component_type` (`component_type`),
  ADD KEY `idx_specification_key` (`specification_key`),
  ADD KEY `idx_is_searchable` (`is_searchable`),
  ADD KEY `idx_is_comparable` (`is_comparable`),
  ADD KEY `idx_verified_by` (`verified_by`);


ALTER TABLE `config_components`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `uq_inventory_once` (`inventory_table`,`inventory_id`,`component_type`),
  ADD UNIQUE KEY `uq_slot_occupancy` (`config_uuid`,`slot_ref`,`removed_at`),
  ADD KEY `k_config` (`config_uuid`),
  ADD KEY `k_parent` (`parent_id`),
  ADD KEY `ix_cc_config_removed` (`config_uuid`,`removed_at`);


ALTER TABLE `config_events`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `uq_config_rev` (`config_uuid`,`revision`);


ALTER TABLE `config_resources`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `uq_discrete` (`config_uuid`,`resource`,`slot_ref`),
  ADD KEY `k_provider` (`provider_id`),
  ADD KEY `k_consumer` (`consumer_id`);


ALTER TABLE `config_status_transitions`
  ADD PRIMARY KEY (`from_status`,`to_status`);


ALTER TABLE `cpuinventory`
  ADD PRIMARY KEY (`ID`),
  ADD UNIQUE KEY `idx_serial_number` (`SerialNumber`),
  ADD UNIQUE KEY `uq_asset_tag` (`AssetTag`),
  ADD KEY `idx_cpu_status` (`Status`),
  ADD KEY `idx_uuid` (`UUID`),
  ADD KEY `idx_server_uuid` (`ServerUUID`),
  ADD KEY `idx_cpuinventory_location` (`location_uuid`),
  ADD KEY `ix_cpuinventory_serveruuid` (`ServerUUID`),
  ADD KEY `ix_cpuinventory_uuid` (`UUID`);


ALTER TABLE `data_migrations`
  ADD PRIMARY KEY (`name`);


ALTER TABLE `hbacardinventory`
  ADD PRIMARY KEY (`ID`),
  ADD UNIQUE KEY `uq_asset_tag` (`AssetTag`),
  ADD UNIQUE KEY `idx_serial_number` (`SerialNumber`),
  ADD KEY `Status` (`Status`),
  ADD KEY `ServerUUID` (`ServerUUID`),
  ADD KEY `idx_uuid` (`UUID`),
  ADD KEY `idx_hbacardinventory_location` (`location_uuid`),
  ADD KEY `ix_hbacardinventory_serveruuid` (`ServerUUID`),
  ADD KEY `ix_hbacardinventory_uuid` (`UUID`);


ALTER TABLE `inventory_log`
  ADD PRIMARY KEY (`id`),
  ADD KEY `user_id` (`user_id`),
  ADD KEY `ix_invlog_type_id_created` (`component_type`,`component_id`,`created_at`);


ALTER TABLE `inventory_status_transitions`
  ADD PRIMARY KEY (`from_status`,`to_status`);


ALTER TABLE `locations`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `uq_locations_uuid` (`location_uuid`),
  ADD UNIQUE KEY `uq_locations_name` (`name`),
  ADD KEY `idx_locations_active` (`is_active`);


ALTER TABLE `migration_backfill_state`
  ADD PRIMARY KEY (`run_id`,`config_uuid`),
  ADD KEY `k_status` (`run_id`,`status`);


ALTER TABLE `motherboardinventory`
  ADD PRIMARY KEY (`ID`),
  ADD UNIQUE KEY `idx_serial_number` (`SerialNumber`),
  ADD UNIQUE KEY `uq_asset_tag` (`AssetTag`),
  ADD KEY `idx_motherboard_status` (`Status`),
  ADD KEY `idx_uuid` (`UUID`),
  ADD KEY `idx_server_uuid` (`ServerUUID`),
  ADD KEY `idx_motherboardinventory_location` (`location_uuid`),
  ADD KEY `ix_motherboardinventory_serveruuid` (`ServerUUID`),
  ADD KEY `ix_motherboardinventory_uuid` (`UUID`);


ALTER TABLE `networkdeviceinventory`
  ADD PRIMARY KEY (`ID`),
  ADD UNIQUE KEY `uq_asset_tag` (`AssetTag`),
  ADD UNIQUE KEY `idx_serial_number` (`SerialNumber`),
  ADD KEY `idx_networkdevice_status` (`Status`),
  ADD KEY `idx_uuid` (`UUID`),
  ADD KEY `idx_server_uuid` (`ServerUUID`),
  ADD KEY `idx_networkdeviceinventory_location` (`location_uuid`);


ALTER TABLE `nicinventory`
  ADD PRIMARY KEY (`ID`),
  ADD UNIQUE KEY `idx_serial_number` (`SerialNumber`),
  ADD UNIQUE KEY `uq_onboard_per_board` (`ParentInventoryID`,`OnboardNICIndex`),
  ADD UNIQUE KEY `uq_asset_tag` (`AssetTag`),
  ADD KEY `idx_nic_status` (`Status`),
  ADD KEY `idx_source_type` (`SourceType`),
  ADD KEY `idx_parent_component` (`ParentComponentUUID`),
  ADD KEY `idx_uuid` (`UUID`),
  ADD KEY `idx_server_uuid` (`ServerUUID`),
  ADD KEY `idx_parent_inventory` (`ParentInventoryID`),
  ADD KEY `idx_nicinventory_location` (`location_uuid`),
  ADD KEY `ix_nicinventory_serveruuid` (`ServerUUID`),
  ADD KEY `ix_nicinventory_uuid` (`UUID`);


ALTER TABLE `notifications`
  ADD PRIMARY KEY (`id`),
  ADD KEY `idx_notifications_user_unread` (`user_id`,`read_at`),
  ADD KEY `idx_notifications_user_created` (`user_id`,`created_at`);


ALTER TABLE `notification_deliveries`
  ADD PRIMARY KEY (`id`),
  ADD KEY `idx_deliveries_due` (`status`,`next_attempt_at`),
  ADD KEY `idx_deliveries_notification` (`notification_id`);


ALTER TABLE `oauth_login_states`
  ADD PRIMARY KEY (`state_hash`),
  ADD KEY `idx_oauth_states_expires` (`expires_at`);


ALTER TABLE `password_resets`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `token` (`token`),
  ADD KEY `idx_token` (`token`),
  ADD KEY `idx_user_expires` (`user_id`,`expires_at`);


ALTER TABLE `pciecardinventory`
  ADD PRIMARY KEY (`ID`),
  ADD UNIQUE KEY `uq_asset_tag` (`AssetTag`),
  ADD UNIQUE KEY `idx_serial_number` (`SerialNumber`),
  ADD KEY `idx_pciecard_status` (`Status`),
  ADD KEY `idx_uuid` (`UUID`),
  ADD KEY `idx_server_uuid` (`ServerUUID`),
  ADD KEY `idx_pciecardinventory_location` (`location_uuid`),
  ADD KEY `ix_pciecardinventory_serveruuid` (`ServerUUID`),
  ADD KEY `ix_pciecardinventory_uuid` (`UUID`);


ALTER TABLE `permissions`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `name` (`name`),
  ADD KEY `idx_permission_name` (`name`),
  ADD KEY `idx_category` (`category`),
  ADD KEY `idx_is_basic` (`is_basic`),
  ADD KEY `idx_permissions_category_basic` (`category`,`is_basic`);


ALTER TABLE `pipeline_stages`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `uq_pipeline_stages_position` (`pipeline_template_id`,`position`),
  ADD KEY `idx_pipeline_stages_template` (`pipeline_template_id`);


ALTER TABLE `pipeline_templates`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `uq_pipeline_templates_name` (`name`);


ALTER TABLE `racks`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `uq_racks_rack_uuid` (`rack_uuid`),
  ADD KEY `idx_racks_location` (`location_uuid`);


ALTER TABLE `rack_enclosures`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `uq_rack_enclosures_uuid` (`enclosure_uuid`),
  ADD KEY `idx_rack_enclosures_rack` (`rack_uuid`);


ALTER TABLE `rack_network_devices`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `uq_rack_network_devices_unit` (`inventory_id`),
  ADD KEY `idx_rack_network_devices_rack` (`rack_uuid`);


ALTER TABLE `rack_servers`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `uq_rack_servers_config` (`config_uuid`),
  ADD UNIQUE KEY `uq_rack_servers_slot` (`enclosure_uuid`,`slot_index`),
  ADD KEY `idx_rack_servers_rack` (`rack_uuid`);


ALTER TABLE `raminventory`
  ADD PRIMARY KEY (`ID`),
  ADD UNIQUE KEY `idx_serial_number` (`SerialNumber`),
  ADD UNIQUE KEY `uq_asset_tag` (`AssetTag`),
  ADD KEY `idx_ram_status` (`Status`),
  ADD KEY `idx_uuid` (`UUID`),
  ADD KEY `idx_server_uuid` (`ServerUUID`),
  ADD KEY `idx_raminventory_location` (`location_uuid`),
  ADD KEY `ix_raminventory_serveruuid` (`ServerUUID`),
  ADD KEY `ix_raminventory_uuid` (`UUID`);


ALTER TABLE `revoked_tokens`
  ADD PRIMARY KEY (`jti`),
  ADD KEY `idx_revoked_tokens_expires_at` (`expires_at`),
  ADD KEY `idx_revoked_tokens_user_id` (`user_id`);


ALTER TABLE `risercardinventory`
  ADD PRIMARY KEY (`ID`),
  ADD UNIQUE KEY `uq_asset_tag` (`AssetTag`),
  ADD UNIQUE KEY `idx_serial_number` (`SerialNumber`),
  ADD KEY `idx_risercard_status` (`Status`),
  ADD KEY `idx_uuid` (`UUID`),
  ADD KEY `idx_server_uuid` (`ServerUUID`),
  ADD KEY `idx_risercardinventory_location` (`location_uuid`),
  ADD KEY `ix_risercardinventory_serveruuid` (`ServerUUID`),
  ADD KEY `ix_risercardinventory_uuid` (`UUID`);


ALTER TABLE `roles`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `name` (`name`),
  ADD KEY `idx_role_name` (`name`),
  ADD KEY `idx_is_default` (`is_default`);


ALTER TABLE `role_permissions`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `unique_role_permission` (`role_id`,`permission_id`),
  ADD KEY `idx_role_id` (`role_id`),
  ADD KEY `idx_permission_id` (`permission_id`),
  ADD KEY `idx_role_permissions_lookup` (`role_id`,`permission_id`,`granted`),
  ADD KEY `idx_role_permissions_role_perm` (`role_id`,`permission_id`,`granted`);


ALTER TABLE `serverplatforminventory`
  ADD PRIMARY KEY (`ID`),
  ADD UNIQUE KEY `uq_asset_tag` (`AssetTag`),
  ADD UNIQUE KEY `idx_serial_number` (`SerialNumber`),
  ADD KEY `idx_serverplatform_status` (`Status`),
  ADD KEY `idx_uuid` (`UUID`),
  ADD KEY `idx_server_uuid` (`ServerUUID`),
  ADD KEY `idx_serverplatforminventory_location` (`location_uuid`),
  ADD KEY `ix_serverplatforminventory_serveruuid` (`ServerUUID`),
  ADD KEY `ix_serverplatforminventory_uuid` (`UUID`);


ALTER TABLE `server_configurations`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `config_uuid` (`config_uuid`),
  ADD UNIQUE KEY `idx_config_uuid_unique` (`config_uuid`),
  ADD UNIQUE KEY `idx_config_uuid` (`config_uuid`),
  ADD UNIQUE KEY `idx_server_configurations_serial_number` (`serial_number`),
  ADD KEY `idx_config_status` (`configuration_status`),
  ADD KEY `idx_created_by` (`created_by`),
  ADD KEY `idx_chassis_uuid` (`chassis_uuid`),
  ADD KEY `idx_created_by_is_test` (`created_by`),
  ADD KEY `idx_created_by_date` (`created_by`,`created_at`),
  ADD KEY `idx_status` (`configuration_status`),
  ADD KEY `idx_created_at` (`created_at`),
  ADD KEY `idx_is_virtual` (`is_virtual`),
  ADD KEY `idx_server_config_created_by` (`created_by`),
  ADD KEY `idx_server_config_status` (`configuration_status`),
  ADD KEY `idx_server_configurations_platform_uuid` (`platform_uuid`),
  ADD KEY `idx_server_configurations_is_sandbox` (`is_sandbox`),
  ADD KEY `idx_server_configurations_platform_version` (`platform_version_uuid`),
  ADD KEY `idx_server_configurations_location` (`location_uuid`);


ALTER TABLE `server_configurations_json_archive`
  ADD PRIMARY KEY (`config_uuid`);


ALTER TABLE `server_configuration_history`
  ADD PRIMARY KEY (`id`),
  ADD KEY `idx_config_uuid` (`config_uuid`),
  ADD KEY `idx_user_id` (`user_id`),
  ADD KEY `idx_action` (`action`),
  ADD KEY `idx_created_at` (`created_at`),
  ADD KEY `idx_component_uuid` (`component_uuid`);


ALTER TABLE `server_ip_addresses`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `uq_server_ip` (`config_uuid`,`ip_address`),
  ADD KEY `idx_server_ip_address` (`ip_address`);


ALTER TABLE `server_movements`
  ADD PRIMARY KEY (`id`),
  ADD KEY `idx_server_movements_config` (`config_uuid`,`moved_at`),
  ADD KEY `idx_server_movements_to_location` (`to_location_uuid`),
  ADD KEY `idx_server_movements_ticket` (`ticket_id`);


ALTER TABLE `sfpinventory`
  ADD PRIMARY KEY (`ID`),
  ADD UNIQUE KEY `uq_asset_tag` (`AssetTag`),
  ADD UNIQUE KEY `idx_serial_number` (`SerialNumber`),
  ADD KEY `idx_uuid` (`UUID`),
  ADD KEY `idx_status` (`Status`),
  ADD KEY `idx_parent_nic` (`ParentNICUUID`),
  ADD KEY `idx_server_uuid` (`ServerUUID`),
  ADD KEY `idx_sfpinventory_location` (`location_uuid`),
  ADD KEY `ix_sfpinventory_serveruuid` (`ServerUUID`),
  ADD KEY `ix_sfpinventory_uuid` (`UUID`);


ALTER TABLE `storageinventory`
  ADD PRIMARY KEY (`ID`),
  ADD UNIQUE KEY `idx_serial_number` (`SerialNumber`),
  ADD UNIQUE KEY `uq_asset_tag` (`AssetTag`),
  ADD KEY `idx_storage_status` (`Status`),
  ADD KEY `idx_uuid` (`UUID`),
  ADD KEY `idx_server_uuid` (`ServerUUID`),
  ADD KEY `idx_storageinventory_location` (`location_uuid`),
  ADD KEY `ix_storageinventory_serveruuid` (`ServerUUID`),
  ADD KEY `ix_storageinventory_uuid` (`UUID`);


ALTER TABLE `tickets`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `ticket_number` (`ticket_number`),
  ADD UNIQUE KEY `uq_tickets_ticket_number` (`ticket_number`),
  ADD KEY `idx_ticket_number` (`ticket_number`),
  ADD KEY `idx_status` (`status`),
  ADD KEY `idx_created_by` (`created_by`),
  ADD KEY `idx_assigned_to` (`assigned_to`),
  ADD KEY `idx_created_at` (`created_at`),
  ADD KEY `idx_target_server` (`target_server_uuid`),
  ADD KEY `idx_tickets_pipeline_template` (`pipeline_template_id`),
  ADD KEY `idx_tickets_parent_status` (`parent_ticket_id`,`status`),
  ADD KEY `ix_tickets_parent` (`parent_ticket_id`);


ALTER TABLE `ticket_actions`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `uq_ticket_actions_position` (`ticket_id`,`position`),
  ADD KEY `idx_ticket_actions_ticket` (`ticket_id`),
  ADD KEY `idx_ticket_actions_status` (`status`);


ALTER TABLE `ticket_history`
  ADD PRIMARY KEY (`id`),
  ADD KEY `idx_ticket_id` (`ticket_id`),
  ADD KEY `idx_action` (`action`),
  ADD KEY `idx_changed_by` (`changed_by`),
  ADD KEY `idx_created_at` (`created_at`),
  ADD KEY `ix_th_ticket_action_created` (`ticket_id`,`action`,`created_at`);


ALTER TABLE `ticket_items`
  ADD PRIMARY KEY (`id`),
  ADD KEY `idx_ticket_id` (`ticket_id`),
  ADD KEY `idx_component_type` (`component_type`),
  ADD KEY `idx_component_uuid` (`component_uuid`);


ALTER TABLE `ticket_number_counters`
  ADD PRIMARY KEY (`counter_date`);


ALTER TABLE `ticket_stage_progress`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `uq_tsp_ticket_position` (`ticket_id`,`position`),
  ADD KEY `idx_tsp_ticket` (`ticket_id`),
  ADD KEY `idx_tsp_status` (`status`),
  ADD KEY `idx_tsp_role` (`assigned_to_role_id`),
  ADD KEY `idx_tsp_user` (`assigned_to_user_id`),
  ADD KEY `ix_tsp_ticket_status` (`ticket_id`,`status`);


ALTER TABLE `users`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `username` (`username`),
  ADD UNIQUE KEY `email` (`email`),
  ADD UNIQUE KEY `uq_users_azure_oid` (`azure_oid`);


ALTER TABLE `user_notification_prefs`
  ADD PRIMARY KEY (`user_id`);


ALTER TABLE `user_permissions`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `uq_user_permission_scope` (`user_id`,`permission_id`,`scope_type`,`scope_id`),
  ADD KEY `idx_user_permissions_user_perm` (`user_id`,`permission_id`),
  ADD KEY `idx_user_permissions_active` (`user_id`,`expires_at`),
  ADD KEY `idx_user_permissions_source` (`source_ticket_id`),
  ADD KEY `idx_user_permissions_scope` (`scope_type`,`scope_id`,`user_id`);


ALTER TABLE `user_permissions_retired_grants`
  ADD PRIMARY KEY (`id`),
  ADD KEY `idx_upr_user` (`user_id`);


ALTER TABLE `user_roles`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `unique_user_role` (`user_id`,`role_id`),
  ADD KEY `idx_user_id` (`user_id`),
  ADD KEY `idx_role_id` (`role_id`),
  ADD KEY `fk_user_roles_assigned_by` (`assigned_by`),
  ADD KEY `idx_user_roles_lookup` (`user_id`,`role_id`),
  ADD KEY `idx_user_roles_user_role` (`user_id`,`role_id`);


ALTER TABLE `vendors`
  ADD PRIMARY KEY (`id`),
  ADD KEY `idx_vendor_name` (`name`);


ALTER TABLE `acl_permissions`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=1;


ALTER TABLE `auth_tokens`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=1;


ALTER TABLE `backfill_quarantine`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT;


ALTER TABLE `caddyinventory`
  MODIFY `ID` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=1;


ALTER TABLE `chassisinventory`
  MODIFY `ID` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=1;


ALTER TABLE `compatibility_log`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=1;


ALTER TABLE `compatibility_rules`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=1;


ALTER TABLE `component_compatibility`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT;


ALTER TABLE `component_models`
  MODIFY `id` bigint(20) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=1;


ALTER TABLE `component_movements`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=1;


ALTER TABLE `component_specifications`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT;


ALTER TABLE `config_components`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=1;


ALTER TABLE `config_events`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=1;


ALTER TABLE `config_resources`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=1;


ALTER TABLE `cpuinventory`
  MODIFY `ID` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=1;


ALTER TABLE `hbacardinventory`
  MODIFY `ID` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=1;


ALTER TABLE `inventory_log`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=1;


ALTER TABLE `locations`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=1;


ALTER TABLE `motherboardinventory`
  MODIFY `ID` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=1;


ALTER TABLE `networkdeviceinventory`
  MODIFY `ID` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=1;


ALTER TABLE `nicinventory`
  MODIFY `ID` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=1;


ALTER TABLE `notifications`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=1;


ALTER TABLE `notification_deliveries`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=1;


ALTER TABLE `password_resets`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=1;


ALTER TABLE `pciecardinventory`
  MODIFY `ID` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=1;


ALTER TABLE `permissions`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=1;


ALTER TABLE `pipeline_stages`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=1;


ALTER TABLE `pipeline_templates`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=1;


ALTER TABLE `racks`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=1;


ALTER TABLE `rack_enclosures`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=1;


ALTER TABLE `rack_network_devices`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=1;


ALTER TABLE `rack_servers`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=1;


ALTER TABLE `raminventory`
  MODIFY `ID` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=1;


ALTER TABLE `risercardinventory`
  MODIFY `ID` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=1;


ALTER TABLE `roles`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=1;


ALTER TABLE `role_permissions`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=1;


ALTER TABLE `serverplatforminventory`
  MODIFY `ID` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=1;


ALTER TABLE `server_configurations`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=1;


ALTER TABLE `server_configuration_history`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=1;


ALTER TABLE `server_ip_addresses`
  MODIFY `id` int(10) UNSIGNED NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=1;


ALTER TABLE `server_movements`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=1;


ALTER TABLE `sfpinventory`
  MODIFY `ID` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=1;


ALTER TABLE `storageinventory`
  MODIFY `ID` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=1;


ALTER TABLE `tickets`
  MODIFY `id` int(10) UNSIGNED NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=1;


ALTER TABLE `ticket_actions`
  MODIFY `id` int(10) UNSIGNED NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=1;


ALTER TABLE `ticket_history`
  MODIFY `id` int(10) UNSIGNED NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=1;


ALTER TABLE `ticket_items`
  MODIFY `id` int(10) UNSIGNED NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=1;


ALTER TABLE `ticket_stage_progress`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=1;


ALTER TABLE `users`
  MODIFY `id` int(6) UNSIGNED NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=1;


ALTER TABLE `user_permissions`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=1;


ALTER TABLE `user_roles`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=1;


ALTER TABLE `vendors`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=1;


ALTER TABLE `auth_tokens`
  ADD CONSTRAINT `fk_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE;


ALTER TABLE `config_components`
  ADD CONSTRAINT `fk_cc_config` FOREIGN KEY (`config_uuid`) REFERENCES `server_configurations` (`config_uuid`),
  ADD CONSTRAINT `fk_cc_parent` FOREIGN KEY (`parent_id`) REFERENCES `config_components` (`id`);


ALTER TABLE `config_events`
  ADD CONSTRAINT `fk_ce_config` FOREIGN KEY (`config_uuid`) REFERENCES `server_configurations` (`config_uuid`);


ALTER TABLE `config_resources`
  ADD CONSTRAINT `fk_cr_config` FOREIGN KEY (`config_uuid`) REFERENCES `server_configurations` (`config_uuid`),
  ADD CONSTRAINT `fk_cr_consumer` FOREIGN KEY (`consumer_id`) REFERENCES `config_components` (`id`),
  ADD CONSTRAINT `fk_cr_provider` FOREIGN KEY (`provider_id`) REFERENCES `config_components` (`id`) ON DELETE CASCADE;


ALTER TABLE `inventory_log`
  ADD CONSTRAINT `inventory_log_ibfk_1` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL;


ALTER TABLE `notification_deliveries`
  ADD CONSTRAINT `fk_deliveries_notification` FOREIGN KEY (`notification_id`) REFERENCES `notifications` (`id`) ON DELETE CASCADE;


ALTER TABLE `password_resets`
  ADD CONSTRAINT `password_resets_ibfk_1` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE;


ALTER TABLE `role_permissions`
  ADD CONSTRAINT `fk_role_permissions_permission` FOREIGN KEY (`permission_id`) REFERENCES `permissions` (`id`) ON DELETE CASCADE,
  ADD CONSTRAINT `fk_role_permissions_role` FOREIGN KEY (`role_id`) REFERENCES `roles` (`id`) ON DELETE CASCADE;


ALTER TABLE `server_configurations`
  ADD CONSTRAINT `fk_server_config_user` FOREIGN KEY (`created_by`) REFERENCES `users` (`id`) ON DELETE SET NULL;


ALTER TABLE `tickets`
  ADD CONSTRAINT `tickets_ibfk_1` FOREIGN KEY (`created_by`) REFERENCES `users` (`id`),
  ADD CONSTRAINT `tickets_ibfk_2` FOREIGN KEY (`assigned_to`) REFERENCES `users` (`id`) ON DELETE SET NULL;


ALTER TABLE `ticket_history`
  ADD CONSTRAINT `ticket_history_ibfk_1` FOREIGN KEY (`ticket_id`) REFERENCES `tickets` (`id`) ON DELETE CASCADE,
  ADD CONSTRAINT `ticket_history_ibfk_2` FOREIGN KEY (`changed_by`) REFERENCES `users` (`id`);


ALTER TABLE `ticket_items`
  ADD CONSTRAINT `ticket_items_ibfk_1` FOREIGN KEY (`ticket_id`) REFERENCES `tickets` (`id`) ON DELETE CASCADE;


ALTER TABLE `user_roles`
  ADD CONSTRAINT `fk_user_roles_assigned_by` FOREIGN KEY (`assigned_by`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  ADD CONSTRAINT `fk_user_roles_role` FOREIGN KEY (`role_id`) REFERENCES `roles` (`id`) ON DELETE CASCADE,
  ADD CONSTRAINT `fk_user_roles_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE;

DELIMITER $$
CREATE TRIGGER `tr_server_config_validation` BEFORE UPDATE ON `server_configurations` FOR EACH ROW BEGIN
    -- Auto-update the updated_at timestamp
    SET NEW.updated_at = CURRENT_TIMESTAMP;
    -- Log the configuration change if there's a status change
    IF OLD.configuration_status != NEW.configuration_status THEN
        INSERT INTO `compatibility_log` 
        (`operation_type`, `component_uuid_1`, `user_id`, `created_at`) 
        VALUES ('status_change', NEW.config_uuid, NEW.updated_by, CURRENT_TIMESTAMP);
    END IF;
END
$$
DELIMITER ;

SET FOREIGN_KEY_CHECKS = 1;
