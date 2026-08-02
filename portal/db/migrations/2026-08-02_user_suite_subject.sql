/* Milepost — users.suite_subject: map suite users by the immutable 8 West ID
   subject, never by email (CLAIMS_CONTRACT_V1 rev 2 §4.4). Keying on email
   hands anyone who changes their address a brand-new empty account while
   orphaning the real one — and silently splits one human into two records
   across the four suite apps.

   One additive nullable column + one unique key. Nullable on purpose:
   accounts that predate suite entry keep NULL until their owner next signs
   in through 8 West ID, when the subject is claimed once (users.email first,
   then the local-part username fallback — both restricted to subject-less
   rows) and backfilled. Unique across the install: one 8 West ID subject is
   one person; the same subject must never appear twice.

   All portal SSO code TOLERATES this column being absent (pre-migration DB:
   subject mapping is skipped and the previous email/local-part behavior
   applies unchanged — same tolerance pattern as the 2026-07-22 users.email
   migration).

   MySQL 8.0.46 (Percona) compatible: plain ADD COLUMN (no IF NOT EXISTS —
   MariaDB-only). Written with block comments so a pasted application cannot
   break on lost newlines.

   AUTHORIZATION: this artifact existing in the repo is NOT authorization to
   apply it. Applying it in production requires the separately approved
   mechanism (founder-executed, after a verified backup — precedent: the
   2026-07-22 users.email migration). */

ALTER TABLE users
  ADD COLUMN suite_subject VARCHAR(64) NULL DEFAULT NULL AFTER email;

ALTER TABLE users
  ADD UNIQUE KEY uq_users_suite_subject (suite_subject);
