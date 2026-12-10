/*
  2026-12-11 - Backfill the SR645 8SFF onboard SATA controller into existing builds

  Purpose: IMS-Frontend commit bf76ce3 (2026-12-10) gave the Lenovo ThinkSystem SR645 8SFF
    platform version (cf62261e-c064-4bbb-b907-4f7d282f3610) an embedded
    included_storage_controller, the Onboard SATA Controller
    (hbacard 3f6c2a8e-91d4-4b7e-a5c0-6d2e8b417f93). A platform install copies its embedded
    parts into the build only at install time, so builds made before that commit
    (U48-Thinksystem SR645, JZ00305E) have no controller row while the platform lock
    already claims hbacard: a locked, empty HBA row.
    This writes the row exactly as server-set-platform does: same platform unit as the
    board (inventory_table = serverplatforminventory), parented to the board's row, no slot.
  Affected tables: config_components (insert)
  Related feature: server compute platforms / embedded included parts
  Idempotent: only builds with no live hbacard row from the platform unit are touched.
  Block comments only, so the file still runs if pasting collapses it onto one line.
*/

INSERT INTO config_components
    (config_uuid, component_type, inventory_table, inventory_id, spec_uuid,
     serial_number, parent_id, slot_ref, added_at, added_by, removed_at)
SELECT mb.config_uuid, 'hbacard', mb.inventory_table, mb.inventory_id,
       '3f6c2a8e-91d4-4b7e-a5c0-6d2e8b417f93',
       mb.serial_number, mb.id, NULL, NOW(), mb.added_by, NULL
  FROM server_configurations sc
  JOIN config_components mb
    ON mb.config_uuid = sc.config_uuid
   AND mb.component_type = 'motherboard'
   AND mb.inventory_table = 'serverplatforminventory'
   AND mb.removed_at IS NULL
 WHERE sc.platform_version_uuid = 'cf62261e-c064-4bbb-b907-4f7d282f3610'
   AND NOT EXISTS (
        SELECT 1 FROM config_components h
         WHERE h.config_uuid = sc.config_uuid
           AND h.component_type = 'hbacard'
           AND h.inventory_table = 'serverplatforminventory'
           AND h.removed_at IS NULL)
ON DUPLICATE KEY UPDATE
    config_uuid = VALUES(config_uuid),
    spec_uuid = VALUES(spec_uuid),
    serial_number = VALUES(serial_number),
    parent_id = VALUES(parent_id),
    slot_ref = NULL,
    added_at = VALUES(added_at),
    added_by = VALUES(added_by),
    removed_at = NULL;

/* What the builds now hold: expect one hbacard row per SR645 8SFF build. */
SELECT cc.config_uuid, sc.server_name, cc.component_type, cc.spec_uuid, cc.parent_id
  FROM config_components cc
  JOIN server_configurations sc ON sc.config_uuid = cc.config_uuid
 WHERE sc.platform_version_uuid = 'cf62261e-c064-4bbb-b907-4f7d282f3610'
   AND cc.component_type = 'hbacard'
   AND cc.removed_at IS NULL;
