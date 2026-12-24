/*
  2026-12-24 - Remove 26 permissions that no code checks

  Purpose: the role editor lists these names but ticking them does nothing (audit finding IMS-CLEAN-001).
    Nobody gains or loses access.
  Affected tables: permissions, role_permissions (rows of these names only)
  Related feature: Access Control
  Idempotent: deleting rows that are gone changes nothing.
  Undo: restore the rows of both tables from the backup.
  Block comments only, so the file still runs if pasting collapses it onto one line.
*/

DELETE rp FROM role_permissions rp
  JOIN permissions p ON p.id = rp.permission_id
 WHERE p.name IN (
  'compatibility.check', 'compatibility.manage_rules', 'compatibility.view_statistics',
  'permissions.get_all', 'permissions.manage', 'reports.create', 'reports.schedule',
  'roles.update_permissions', 'server.replace', 'server.view_statistics',
  'system.maintenance', 'system.manage_settings', 'system.view_logs',
  'ticket.approve', 'ticket.assign', 'ticket.cancel', 'ticket.complete', 'ticket.create',
  'ticket.delete', 'ticket.deploy', 'ticket.edit_own', 'ticket.manage', 'ticket.reject',
  'ticket.view_all', 'ticket.view_assigned', 'ticket.view_own');

DELETE FROM permissions
 WHERE name IN (
  'compatibility.check', 'compatibility.manage_rules', 'compatibility.view_statistics',
  'permissions.get_all', 'permissions.manage', 'reports.create', 'reports.schedule',
  'roles.update_permissions', 'server.replace', 'server.view_statistics',
  'system.maintenance', 'system.manage_settings', 'system.view_logs',
  'ticket.approve', 'ticket.assign', 'ticket.cancel', 'ticket.complete', 'ticket.create',
  'ticket.delete', 'ticket.deploy', 'ticket.edit_own', 'ticket.manage', 'ticket.reject',
  'ticket.view_all', 'ticket.view_assigned', 'ticket.view_own');
