/*
  2026-12-24 - Store the failure date for every type of part

  Purpose: only four part tables had a FailDate column, so "Failed on" was dropped for the other ten
    (audit finding IMS-INV-017).
  Affected tables: cpu, ram, storage, motherboard, nic, caddy, chassis, pciecard, hbacard and sfp
    inventory tables (new column FailDate, empty)
  Related feature: Inventory
  Idempotent: each column is added once. The code works without it.
  Undo: ALTER TABLE <table> DROP COLUMN FailDate, for each of the ten tables.
  Block comments only, so the file still runs if pasting collapses it onto one line.
*/

ALTER TABLE cpuinventory ADD COLUMN IF NOT EXISTS FailDate DATE NULL DEFAULT NULL COMMENT 'When the component failed';
ALTER TABLE raminventory ADD COLUMN IF NOT EXISTS FailDate DATE NULL DEFAULT NULL COMMENT 'When the component failed';
ALTER TABLE storageinventory ADD COLUMN IF NOT EXISTS FailDate DATE NULL DEFAULT NULL COMMENT 'When the component failed';
ALTER TABLE motherboardinventory ADD COLUMN IF NOT EXISTS FailDate DATE NULL DEFAULT NULL COMMENT 'When the component failed';
ALTER TABLE nicinventory ADD COLUMN IF NOT EXISTS FailDate DATE NULL DEFAULT NULL COMMENT 'When the component failed';
ALTER TABLE caddyinventory ADD COLUMN IF NOT EXISTS FailDate DATE NULL DEFAULT NULL COMMENT 'When the component failed';
ALTER TABLE chassisinventory ADD COLUMN IF NOT EXISTS FailDate DATE NULL DEFAULT NULL COMMENT 'When the component failed';
ALTER TABLE pciecardinventory ADD COLUMN IF NOT EXISTS FailDate DATE NULL DEFAULT NULL COMMENT 'When the component failed';
ALTER TABLE hbacardinventory ADD COLUMN IF NOT EXISTS FailDate DATE NULL DEFAULT NULL COMMENT 'When the component failed';
ALTER TABLE sfpinventory ADD COLUMN IF NOT EXISTS FailDate DATE NULL DEFAULT NULL COMMENT 'When the component failed';
