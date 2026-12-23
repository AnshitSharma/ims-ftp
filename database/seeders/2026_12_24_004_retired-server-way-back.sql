/*
  2026-12-24 - Let a retired server go back to maintenance

  Purpose: nothing led out of "retired", so its parts could be freed only by deleting the server
    (audit finding IMS-INV-014). In maintenance they can be removed one by one, to stock or as failed.
    Retiring itself still changes no part.
  Affected tables: config_status_transitions (one new row; needs the server.retire permission)
  Related feature: Server status
  Idempotent: INSERT IGNORE on the primary key.
  Undo: DELETE FROM config_status_transitions WHERE from_status = 'retired' AND to_status = 'maintenance'.
  Block comments only, so the file still runs if pasting collapses it onto one line.
*/

INSERT IGNORE INTO config_status_transitions (from_status, to_status, required_permission, requires_validation)
VALUES ('retired', 'maintenance', 'server.retire', 'none');
