/*
  2026-12-24 - Use each refresh token once

  Purpose: a refresh token could be used again and again for 7 days, so a copied one kept working
    unnoticed (audit finding IMS-AUTH-007). With these columns every refresh hands out a new token,
    and presenting an old one again ends that session. Until this has run, refresh works as before.
  Before running: any program outside the IMS pages that calls auth-refresh must store the
    refresh_token it gets back each time.
  Affected tables: auth_tokens (two new columns, one index)
  Related feature: Sign-in sessions
  Idempotent: ADD COLUMN IF NOT EXISTS / ADD INDEX IF NOT EXISTS (MariaDB).
  Undo: ALTER TABLE auth_tokens DROP INDEX k_family, DROP COLUMN family_id, DROP COLUMN rotated_at.
  Block comments only, so the file still runs if pasting collapses it onto one line.
*/

ALTER TABLE auth_tokens
  ADD COLUMN IF NOT EXISTS family_id CHAR(32) DEFAULT NULL COMMENT 'Shared by all tokens of one sign-in',
  ADD COLUMN IF NOT EXISTS rotated_at DATETIME DEFAULT NULL COMMENT 'When this token was exchanged for a newer one',
  ADD INDEX IF NOT EXISTS k_family (family_id);
