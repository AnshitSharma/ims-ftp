/*
  2026-12-24 - Remove notifications of users who no longer exist

  Purpose: deleting a user used to leave their notifications behind, with delivery rows that hold an email
    address (audit finding IMS-DB-008). The code now removes them with the user; this clears the old ones.
  Affected tables: notifications, notification_deliveries (by its foreign key)
  Related feature: Notifications
  Idempotent: a second run finds nothing.
  Undo: restore the rows from the backup.
  Block comments only, so the file still runs if pasting collapses it onto one line.
*/

DELETE n FROM notifications n
  LEFT JOIN users u ON u.id = n.user_id
 WHERE u.id IS NULL;
