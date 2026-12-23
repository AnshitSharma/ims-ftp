/*
  2026-12-24 - Copy serial numbers that were entered after installation into the build rows

  Purpose: config_components keeps its own copy of a unit's serial, taken at install. Editing the
    unit's serial did not update the copy until 2026-12-24 (audit finding IMS-INV-004), so rows
    remain with no serial although the unit has one (49 in the 2026-12 export: 43 RAM, 6 storage).
    Removal now looks at the unit as well, so nothing is blocked while this has not run.
  Affected tables: config_components (update; only live rows whose serial_number is empty)
  Related feature: naming the exact unit on install and removal
  Idempotent: a filled row is never touched. Rows holding a DIFFERENT serial are left alone,
    because those need a physical check first.
  Undo: UPDATE config_components SET serial_number = NULL WHERE id IN (ids listed by the first SELECT).
  Block comments only, so the file still runs if pasting collapses it onto one line.
*/

/* Rows about to change. Keep this list. */
SELECT cc.id, cc.config_uuid, cc.component_type, u.SerialNumber
  FROM config_components cc JOIN cpuinventory u ON u.ID = cc.inventory_id
 WHERE cc.inventory_table = 'cpuinventory' AND cc.removed_at IS NULL AND cc.serial_number IS NULL AND u.SerialNumber IS NOT NULL
UNION ALL
SELECT cc.id, cc.config_uuid, cc.component_type, u.SerialNumber
  FROM config_components cc JOIN raminventory u ON u.ID = cc.inventory_id
 WHERE cc.inventory_table = 'raminventory' AND cc.removed_at IS NULL AND cc.serial_number IS NULL AND u.SerialNumber IS NOT NULL
UNION ALL
SELECT cc.id, cc.config_uuid, cc.component_type, u.SerialNumber
  FROM config_components cc JOIN storageinventory u ON u.ID = cc.inventory_id
 WHERE cc.inventory_table = 'storageinventory' AND cc.removed_at IS NULL AND cc.serial_number IS NULL AND u.SerialNumber IS NOT NULL
UNION ALL
SELECT cc.id, cc.config_uuid, cc.component_type, u.SerialNumber
  FROM config_components cc JOIN nicinventory u ON u.ID = cc.inventory_id
 WHERE cc.inventory_table = 'nicinventory' AND cc.removed_at IS NULL AND cc.serial_number IS NULL AND u.SerialNumber IS NOT NULL
UNION ALL
SELECT cc.id, cc.config_uuid, cc.component_type, u.SerialNumber
  FROM config_components cc JOIN caddyinventory u ON u.ID = cc.inventory_id
 WHERE cc.inventory_table = 'caddyinventory' AND cc.removed_at IS NULL AND cc.serial_number IS NULL AND u.SerialNumber IS NOT NULL
UNION ALL
SELECT cc.id, cc.config_uuid, cc.component_type, u.SerialNumber
  FROM config_components cc JOIN chassisinventory u ON u.ID = cc.inventory_id
 WHERE cc.inventory_table = 'chassisinventory' AND cc.removed_at IS NULL AND cc.serial_number IS NULL AND u.SerialNumber IS NOT NULL
UNION ALL
SELECT cc.id, cc.config_uuid, cc.component_type, u.SerialNumber
  FROM config_components cc JOIN motherboardinventory u ON u.ID = cc.inventory_id
 WHERE cc.inventory_table = 'motherboardinventory' AND cc.removed_at IS NULL AND cc.serial_number IS NULL AND u.SerialNumber IS NOT NULL
UNION ALL
SELECT cc.id, cc.config_uuid, cc.component_type, u.SerialNumber
  FROM config_components cc JOIN pciecardinventory u ON u.ID = cc.inventory_id
 WHERE cc.inventory_table = 'pciecardinventory' AND cc.removed_at IS NULL AND cc.serial_number IS NULL AND u.SerialNumber IS NOT NULL
UNION ALL
SELECT cc.id, cc.config_uuid, cc.component_type, u.SerialNumber
  FROM config_components cc JOIN risercardinventory u ON u.ID = cc.inventory_id
 WHERE cc.inventory_table = 'risercardinventory' AND cc.removed_at IS NULL AND cc.serial_number IS NULL AND u.SerialNumber IS NOT NULL
UNION ALL
SELECT cc.id, cc.config_uuid, cc.component_type, u.SerialNumber
  FROM config_components cc JOIN hbacardinventory u ON u.ID = cc.inventory_id
 WHERE cc.inventory_table = 'hbacardinventory' AND cc.removed_at IS NULL AND cc.serial_number IS NULL AND u.SerialNumber IS NOT NULL
UNION ALL
SELECT cc.id, cc.config_uuid, cc.component_type, u.SerialNumber
  FROM config_components cc JOIN sfpinventory u ON u.ID = cc.inventory_id
 WHERE cc.inventory_table = 'sfpinventory' AND cc.removed_at IS NULL AND cc.serial_number IS NULL AND u.SerialNumber IS NOT NULL;

UPDATE config_components cc JOIN cpuinventory u ON u.ID = cc.inventory_id
   SET cc.serial_number = u.SerialNumber
 WHERE cc.inventory_table = 'cpuinventory' AND cc.removed_at IS NULL AND cc.serial_number IS NULL AND u.SerialNumber IS NOT NULL;

UPDATE config_components cc JOIN raminventory u ON u.ID = cc.inventory_id
   SET cc.serial_number = u.SerialNumber
 WHERE cc.inventory_table = 'raminventory' AND cc.removed_at IS NULL AND cc.serial_number IS NULL AND u.SerialNumber IS NOT NULL;

UPDATE config_components cc JOIN storageinventory u ON u.ID = cc.inventory_id
   SET cc.serial_number = u.SerialNumber
 WHERE cc.inventory_table = 'storageinventory' AND cc.removed_at IS NULL AND cc.serial_number IS NULL AND u.SerialNumber IS NOT NULL;

UPDATE config_components cc JOIN nicinventory u ON u.ID = cc.inventory_id
   SET cc.serial_number = u.SerialNumber
 WHERE cc.inventory_table = 'nicinventory' AND cc.removed_at IS NULL AND cc.serial_number IS NULL AND u.SerialNumber IS NOT NULL;

UPDATE config_components cc JOIN caddyinventory u ON u.ID = cc.inventory_id
   SET cc.serial_number = u.SerialNumber
 WHERE cc.inventory_table = 'caddyinventory' AND cc.removed_at IS NULL AND cc.serial_number IS NULL AND u.SerialNumber IS NOT NULL;

UPDATE config_components cc JOIN chassisinventory u ON u.ID = cc.inventory_id
   SET cc.serial_number = u.SerialNumber
 WHERE cc.inventory_table = 'chassisinventory' AND cc.removed_at IS NULL AND cc.serial_number IS NULL AND u.SerialNumber IS NOT NULL;

UPDATE config_components cc JOIN motherboardinventory u ON u.ID = cc.inventory_id
   SET cc.serial_number = u.SerialNumber
 WHERE cc.inventory_table = 'motherboardinventory' AND cc.removed_at IS NULL AND cc.serial_number IS NULL AND u.SerialNumber IS NOT NULL;

UPDATE config_components cc JOIN pciecardinventory u ON u.ID = cc.inventory_id
   SET cc.serial_number = u.SerialNumber
 WHERE cc.inventory_table = 'pciecardinventory' AND cc.removed_at IS NULL AND cc.serial_number IS NULL AND u.SerialNumber IS NOT NULL;

UPDATE config_components cc JOIN risercardinventory u ON u.ID = cc.inventory_id
   SET cc.serial_number = u.SerialNumber
 WHERE cc.inventory_table = 'risercardinventory' AND cc.removed_at IS NULL AND cc.serial_number IS NULL AND u.SerialNumber IS NOT NULL;

UPDATE config_components cc JOIN hbacardinventory u ON u.ID = cc.inventory_id
   SET cc.serial_number = u.SerialNumber
 WHERE cc.inventory_table = 'hbacardinventory' AND cc.removed_at IS NULL AND cc.serial_number IS NULL AND u.SerialNumber IS NOT NULL;

UPDATE config_components cc JOIN sfpinventory u ON u.ID = cc.inventory_id
   SET cc.serial_number = u.SerialNumber
 WHERE cc.inventory_table = 'sfpinventory' AND cc.removed_at IS NULL AND cc.serial_number IS NULL AND u.SerialNumber IS NOT NULL;
