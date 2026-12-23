/*
  2026-12-24 - Drop indexes that repeat another index on the same columns

  Purpose: 38 indexes are exact copies of another one, so every write updates them for nothing
    (audit finding IMS-DB-005). One index per column set stays: idx_uuid and idx_server_uuid (ServerUUID on
    hbacardinventory), config_uuid, idx_config_status, idx_created_by, ticket_number, token, name,
    idx_role_permissions_lookup and unique_user_role. Read from the 2026-12-23 export.
  Affected tables: the 12 inventory tables, server_configurations, tickets, password_resets, permissions, roles,
    role_permissions, user_roles. Indexes only, no rows.
  Before running: take a backup. Each table is locked for a moment.
  Do not run 2026_09_21_002 again afterwards: it adds the inventory copies back.
  Idempotent: DROP INDEX IF EXISTS.
  Undo: nothing depends on them; add one back with ALTER TABLE <table> ADD INDEX <name> (<column>).
  Block comments only, so the file still runs if pasting collapses it onto one line.
*/

ALTER TABLE caddyinventory
  DROP INDEX IF EXISTS ix_caddyinventory_uuid,
  DROP INDEX IF EXISTS ix_caddyinventory_serveruuid;

ALTER TABLE chassisinventory
  DROP INDEX IF EXISTS ix_chassisinventory_uuid,
  DROP INDEX IF EXISTS ix_chassisinventory_serveruuid;

ALTER TABLE cpuinventory
  DROP INDEX IF EXISTS ix_cpuinventory_uuid,
  DROP INDEX IF EXISTS ix_cpuinventory_serveruuid;

ALTER TABLE hbacardinventory
  DROP INDEX IF EXISTS ix_hbacardinventory_uuid,
  DROP INDEX IF EXISTS ix_hbacardinventory_serveruuid;

ALTER TABLE motherboardinventory
  DROP INDEX IF EXISTS ix_motherboardinventory_uuid,
  DROP INDEX IF EXISTS ix_motherboardinventory_serveruuid;

ALTER TABLE nicinventory
  DROP INDEX IF EXISTS ix_nicinventory_uuid,
  DROP INDEX IF EXISTS ix_nicinventory_serveruuid;

ALTER TABLE pciecardinventory
  DROP INDEX IF EXISTS ix_pciecardinventory_uuid,
  DROP INDEX IF EXISTS ix_pciecardinventory_serveruuid;

ALTER TABLE raminventory
  DROP INDEX IF EXISTS ix_raminventory_uuid,
  DROP INDEX IF EXISTS ix_raminventory_serveruuid;

ALTER TABLE risercardinventory
  DROP INDEX IF EXISTS ix_risercardinventory_uuid,
  DROP INDEX IF EXISTS ix_risercardinventory_serveruuid;

ALTER TABLE serverplatforminventory
  DROP INDEX IF EXISTS ix_serverplatforminventory_uuid,
  DROP INDEX IF EXISTS ix_serverplatforminventory_serveruuid;

ALTER TABLE sfpinventory
  DROP INDEX IF EXISTS ix_sfpinventory_uuid,
  DROP INDEX IF EXISTS ix_sfpinventory_serveruuid;

ALTER TABLE storageinventory
  DROP INDEX IF EXISTS ix_storageinventory_uuid,
  DROP INDEX IF EXISTS ix_storageinventory_serveruuid;

ALTER TABLE server_configurations
  DROP INDEX IF EXISTS idx_config_uuid_unique,
  DROP INDEX IF EXISTS idx_config_uuid,
  DROP INDEX IF EXISTS idx_status,
  DROP INDEX IF EXISTS idx_server_config_status,
  DROP INDEX IF EXISTS idx_created_by_is_test,
  DROP INDEX IF EXISTS idx_server_config_created_by;

ALTER TABLE tickets
  DROP INDEX IF EXISTS uq_tickets_ticket_number,
  DROP INDEX IF EXISTS idx_ticket_number;

ALTER TABLE password_resets
  DROP INDEX IF EXISTS idx_token;

ALTER TABLE permissions
  DROP INDEX IF EXISTS idx_permission_name;

ALTER TABLE roles
  DROP INDEX IF EXISTS idx_role_name;

ALTER TABLE role_permissions
  DROP INDEX IF EXISTS idx_role_permissions_role_perm;

ALTER TABLE user_roles
  DROP INDEX IF EXISTS idx_user_roles_lookup,
  DROP INDEX IF EXISTS idx_user_roles_user_role;
