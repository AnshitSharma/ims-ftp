/*
  2026-12-24 - Drop ten tables that nothing uses

  Purpose: these tables were left behind by the finished migration or were never used by the code
    (audit findings IMS-DB-003 and IMS-DB-007).
  BEFORE RUNNING: take a full backup, and make sure the backend from 24 December 2026 or later is live.
    The older code deletes from config_resources when a server is deleted and would fail without it.
  Kept on purpose: server_configurations_json_archive and user_permissions_retired_grants. They are the
    only copy of old records.
  The trigger is dropped here as well, because it writes to compatibility_log on every status change.
  Affected tables: the ten below, server_configurations (trigger only)
  Related feature: none visible
  Idempotent: IF EXISTS everywhere.
  Undo: restore the tables from the backup.
  Block comments only, so the file still runs if pasting collapses it onto one line.
*/

DROP TRIGGER IF EXISTS tr_server_config_validation;

DROP TABLE IF EXISTS config_resources;
DROP TABLE IF EXISTS server_configuration_history;
DROP TABLE IF EXISTS backfill_quarantine;
DROP TABLE IF EXISTS migration_backfill_state;
DROP TABLE IF EXISTS data_migrations;
DROP TABLE IF EXISTS compatibility_log;
DROP TABLE IF EXISTS compatibility_rules;
DROP TABLE IF EXISTS component_compatibility;
DROP TABLE IF EXISTS component_specifications;
DROP TABLE IF EXISTS acl_permissions;
