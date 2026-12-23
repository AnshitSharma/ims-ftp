/*
  2026-12-24 - Drop the trigger that logs status changes to a table nobody reads

  Purpose: tr_server_config_validation writes to compatibility_log on every status change of a server. No code
    reads that table, and a fault in it would block the status change (audit finding IMS-DB-006).
    updated_at, which the trigger also sets, is set by the column itself (ON UPDATE CURRENT_TIMESTAMP).
    The real history is in config_events and inventory_log. The table is left in place.
  Affected tables: server_configurations (trigger only)
  Related feature: Server status
  Idempotent: DROP TRIGGER IF EXISTS.
  Undo: the trigger is at the end of database/baseline/2026_12_23_structure.sql.
  Block comments only, so the file still runs if pasting collapses it onto one line.
*/

DROP TRIGGER IF EXISTS tr_server_config_validation;
