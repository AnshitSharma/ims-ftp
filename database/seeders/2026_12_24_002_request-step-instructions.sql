/*
  2026-12-24 - Keep each request's own copy of its step instructions

  Purpose: a request reads its step instructions from the request type. Saving the type replaces
    all its steps, so the text then disappears from requests already open (audit finding
    IMS-PIPE-017). New requests copy the text once this column exists.
  Affected tables: ticket_stage_progress (new column instructions; filled where the step still exists)
  Related feature: Requests
  Idempotent: the column is added once, and a filled row is never touched. The code works without it.
  Undo: ALTER TABLE ticket_stage_progress DROP COLUMN instructions.
  Block comments only, so the file still runs if pasting collapses it onto one line.
*/

ALTER TABLE ticket_stage_progress
  ADD COLUMN IF NOT EXISTS instructions TEXT NULL DEFAULT NULL COMMENT 'Snapshot of pipeline_stages.instructions taken when the request was created';

UPDATE ticket_stage_progress sp
  JOIN pipeline_stages ps ON ps.id = sp.stage_template_id
   SET sp.instructions = ps.instructions
 WHERE sp.instructions IS NULL AND ps.instructions IS NOT NULL;
