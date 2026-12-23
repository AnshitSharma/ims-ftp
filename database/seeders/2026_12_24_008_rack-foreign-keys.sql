/*
  2026-12-24 - Let the database itself protect rack links

  Purpose: only PHP checks stopped a rack, site, enclosure, server or network device from being deleted while a
    rack placement still pointed at it (audit finding IMS-DB-004). The 2026-12-23 export has no broken link.
  Affected tables: rack_enclosures, rack_servers, rack_network_devices, racks (constraints only, no rows)
  Related feature: Rack View, Locations
  Before running: take a backup. Run 007 first. If a statement stops with error 1452, a broken link has
    appeared since the export: nothing was changed by that statement, and the link has to be corrected first.
  Idempotent: IF NOT EXISTS on every key.
  Undo: ALTER TABLE <table> DROP FOREIGN KEY <name>.
  Block comments only, so the file still runs if pasting collapses it onto one line.
*/

ALTER TABLE rack_enclosures
  ADD CONSTRAINT fk_rack_enclosures_rack FOREIGN KEY IF NOT EXISTS fk_rack_enclosures_rack (rack_uuid) REFERENCES racks (rack_uuid);

ALTER TABLE rack_servers
  ADD CONSTRAINT fk_rack_servers_rack FOREIGN KEY IF NOT EXISTS fk_rack_servers_rack (rack_uuid) REFERENCES racks (rack_uuid);

ALTER TABLE rack_servers
  ADD CONSTRAINT fk_rack_servers_enclosure FOREIGN KEY IF NOT EXISTS fk_rack_servers_enclosure (enclosure_uuid) REFERENCES rack_enclosures (enclosure_uuid);

ALTER TABLE rack_servers
  ADD CONSTRAINT fk_rack_servers_config FOREIGN KEY IF NOT EXISTS fk_rack_servers_config (config_uuid) REFERENCES server_configurations (config_uuid);

ALTER TABLE rack_network_devices
  ADD CONSTRAINT fk_rack_devices_rack FOREIGN KEY IF NOT EXISTS fk_rack_devices_rack (rack_uuid) REFERENCES racks (rack_uuid);

ALTER TABLE rack_network_devices
  ADD CONSTRAINT fk_rack_devices_unit FOREIGN KEY IF NOT EXISTS fk_rack_devices_unit (inventory_id) REFERENCES networkdeviceinventory (ID);

ALTER TABLE racks
  ADD CONSTRAINT fk_racks_location FOREIGN KEY IF NOT EXISTS fk_racks_location (location_uuid) REFERENCES locations (location_uuid);
