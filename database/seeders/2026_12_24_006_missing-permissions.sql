/*
  2026-12-24 - Add the permissions the code checks but the table never had

  Purpose: seven permission names are checked in code or in config_status_transitions and have no row,
    so only admin and super_admin (who bypass the check) could do these things and nobody else could be
    given them (audit finding IMS-AUTH-002).
  No role is given any of them here: nobody's access changes. Grant them in Access Control if wanted.
  Affected tables: permissions
  Related feature: Access Control
  Idempotent: INSERT IGNORE on the unique name.
  Undo: DELETE FROM permissions WHERE name IN (the seven names below).
  Block comments only, so the file still runs if pasting collapses it onto one line.
*/

INSERT IGNORE INTO permissions (name, display_name, description, category, is_basic) VALUES
  ('acl.manage',              'Manage Access Control',    'See the permissions of any user',                          'user_management', 0),
  ('users.reset_password',    'Reset User Passwords',     'Set a new password for another user',                      'user_management', 0),
  ('server.edit_finalized',   'Edit Finished Servers',    'Change the details of a server that is finished',          'server', 0),
  ('server.delete_finalized', 'Delete Finished Servers',  'Delete a server that is finished',                         'server', 0),
  ('server.deploy',           'Deploy Servers',           'Move a server to the deployed status',                     'server', 0),
  ('server.maintain',         'Put Servers in Maintenance', 'Move a server into and out of maintenance',              'server', 0),
  ('server.retire',           'Retire Servers',           'Retire a server, or bring a retired one back to maintenance', 'server', 0);
