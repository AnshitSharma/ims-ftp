/*
  2026-12-24 - Set the Manager and Technician permissions; neither role can delete or remove anything

  Purpose: both roles held nearly every permission (126 and 122 of 136), deletes included. This replaces
    their lists with the ones below.
    Manager: adds and edits stock, vendors and racks; builds, edits, finishes, reopens and deploys any server;
      works on Requests; sees users and roles.
    Technician: adds and edits stock; builds servers and edits the ones they created; places servers and
      devices in racks; works on Requests; sees everything else in stock, servers and racks.
    Neither: any delete; taking parts or a platform out of a server; taking servers, devices or enclosures
      out of a rack; retiring a server; changing users, roles, locations or Request Types. They raise a
      Request, or ask an admin.
    Three early status moves (draft to building, building to validating, validated to building) asked for
      server.edit, which now also means taking parts out. They ask for server.transition like the other moves.
  Affected tables: role_permissions (rows of these two roles only), permissions (two new names if missing,
    and one description), config_status_transitions (the permission of those three moves)
  Related feature: Access Control
  Other roles do not change. Permission names that do not exist here are skipped, so if the cable
    seeder (2026_09_30_001) runs after this one, run this file again.
  Idempotent: running it again leaves the same rows.
  Undo: restore role_permissions and config_status_transitions from the backup. Rows of permissions may stay.
  Block comments only, so the file still runs if pasting collapses it onto one line.
*/

INSERT IGNORE INTO permissions (name, display_name, description, category, is_basic) VALUES
  ('server.deploy',   'Deploy Servers',             'Move a server to the deployed status',         'server', 0),
  ('server.maintain', 'Put Servers in Maintenance', 'Move a server into and out of maintenance',    'server', 0);

UPDATE permissions
   SET description = 'Delete racks, and take servers, devices and enclosures out of them'
 WHERE name = 'rack.delete';

UPDATE config_status_transitions
   SET required_permission = 'server.transition'
 WHERE required_permission = 'server.edit';

START TRANSACTION;

DELETE rp FROM role_permissions rp
  JOIN roles r ON r.id = rp.role_id
 WHERE r.name IN ('manager', 'technician');

INSERT INTO role_permissions (role_id, permission_id, granted)
SELECT r.id, p.id, 1
  FROM roles r
  JOIN permissions p ON p.name IN (
    'auth.login', 'auth.logout', 'auth.change_password', 'dashboard.view', 'search.global', 'notification.view',
    'location.view', 'vendor.view', 'rack.view', 'rack.assign', 'server.view', 'server.view_all',
    'server.create', 'server.edit_details', 'pipeline.create', 'pipeline.view_own', 'pipeline.view_all',
    'pipeline.claim', 'pipeline.act', 'vendor.create', 'vendor.edit', 'rack.create', 'rack.edit',
    'server.edit_all', 'server.finalize', 'server.unfinalize', 'server.transition', 'server.deploy',
    'server.maintain', 'pipeline.template_view', 'users.view', 'roles.view', 'cpu.view', 'cpu.create',
    'cpu.edit', 'ram.view', 'ram.create', 'ram.edit', 'storage.view', 'storage.create', 'storage.edit',
    'motherboard.view', 'motherboard.create', 'motherboard.edit', 'nic.view', 'nic.create', 'nic.edit',
    'caddy.view', 'caddy.create', 'caddy.edit', 'chassis.view', 'chassis.create', 'chassis.edit',
    'pciecard.view', 'pciecard.create', 'pciecard.edit', 'risercard.view', 'risercard.create', 'risercard.edit',
    'hbacard.view', 'hbacard.create', 'hbacard.edit', 'sfp.view', 'sfp.create', 'sfp.edit',
    'serverplatform.view', 'serverplatform.create', 'serverplatform.edit', 'networkdevice.view',
    'networkdevice.create', 'networkdevice.edit', 'cable.view', 'cable.create', 'cable.edit')
 WHERE r.name = 'manager';

INSERT INTO role_permissions (role_id, permission_id, granted)
SELECT r.id, p.id, 1
  FROM roles r
  JOIN permissions p ON p.name IN (
    'auth.login', 'auth.logout', 'auth.change_password', 'dashboard.view', 'search.global', 'notification.view',
    'location.view', 'vendor.view', 'rack.view', 'rack.assign', 'server.view', 'server.view_all',
    'server.create', 'server.edit_details', 'pipeline.create', 'pipeline.view_own', 'pipeline.view_all',
    'pipeline.claim', 'pipeline.act', 'cpu.view', 'cpu.create', 'cpu.edit', 'ram.view', 'ram.create',
    'ram.edit', 'storage.view', 'storage.create', 'storage.edit', 'motherboard.view', 'motherboard.create',
    'motherboard.edit', 'nic.view', 'nic.create', 'nic.edit', 'caddy.view', 'caddy.create', 'caddy.edit',
    'chassis.view', 'chassis.create', 'chassis.edit', 'pciecard.view', 'pciecard.create', 'pciecard.edit',
    'risercard.view', 'risercard.create', 'risercard.edit', 'hbacard.view', 'hbacard.create', 'hbacard.edit',
    'sfp.view', 'sfp.create', 'sfp.edit', 'serverplatform.view', 'serverplatform.create', 'serverplatform.edit',
    'networkdevice.view', 'networkdevice.create', 'networkdevice.edit', 'cable.view', 'cable.create',
    'cable.edit')
 WHERE r.name = 'technician';

COMMIT;
