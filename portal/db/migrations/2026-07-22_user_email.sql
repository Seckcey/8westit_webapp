/* Milepost — users.email for self-service password reset (UX-sweep backlog #6, 2026-07-22).

   One additive column. The reset flow itself is STATELESS (an HMAC token bound to the account's
   current password_hash — single-use by construction, no token table), so this is the only schema
   change the feature needs. All portal code TOLERATES this column being absent (pre-migration DB:
   the reset endpoint stays inert with the same generic response; the Users page hides the email UI).

   MySQL 8.0.46 (Percona) compatible: plain ADD COLUMN (no IF NOT EXISTS — MariaDB-only). Written with
   block comments so a pasted application cannot break on lost newlines.

   AUTHORIZATION: this artifact existing in the repo is NOT authorization to apply it. Applying it in
   production requires the separately approved mechanism (founder-executed, after a verified backup —
   precedent: the 2026-07-04 script-metadata migration, roadmap Phase 1E row). */

ALTER TABLE users
  ADD COLUMN email VARCHAR(190) NOT NULL DEFAULT '' AFTER full_name;

/* No backfill: operator-entered per user on the Users page. An account with no email simply cannot
   use self-service reset (admin reset on the Users page remains the fallback). */
