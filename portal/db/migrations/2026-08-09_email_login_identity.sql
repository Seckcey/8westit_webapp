/*
  Milepost — email becomes the login identity (founder ruling, Frankie, 2026-08-08).

  WHY
    Multi-tenancy needs a login identity that is unique across every MSP. Usernames are not:
    two MSPs will both have an "admin". Email already is unique, 8 West ID already authenticates
    by email, and it is what technicians expect from other RMMs.

  WHAT THIS DOES — ORDER MATTERS
    1. The column becomes NULLABLE with no default.
    2. Blank emails ('') become NULL. The column defaulted to '' and two rows carry it, so a
       UNIQUE index cannot be added while they collide.
    3. A UNIQUE index is added. MySQL allows MANY NULLs under UNIQUE, so deactivated and
       historical accounts can simply have no email while real addresses stay unique.

    The ALTER MUST come first. The first version of this file had the UPDATE first and failed on
    live data with "Column 'email' cannot be null" — you cannot write NULL into a NOT NULL column.
    It failed on statement one, so nothing was changed, which is the right way for it to be wrong.

  WHY NULLABLE RATHER THAN REQUIRED
    Dead accounts must not be given invented placeholder addresses just to satisfy a constraint.
    A NULL email means "cannot log in by email", which is exactly right for a disabled row.

  SAFETY
    Additive and reversible. It creates no table, drops no column, and touches no row's identity.
    If two ACTIVE rows shared an email the index creation would fail — checked before writing this:
    production has zero duplicate emails.

  REVERSE (if ever needed):
    ALTER TABLE users DROP INDEX uniq_users_email;
    UPDATE users SET email = '' WHERE email IS NULL;
    ALTER TABLE users MODIFY email VARCHAR(190) NOT NULL DEFAULT '';
*/

ALTER TABLE users MODIFY email VARCHAR(190) NULL DEFAULT NULL;

UPDATE users SET email = NULL WHERE email = '';

ALTER TABLE users ADD UNIQUE INDEX uniq_users_email (email);
