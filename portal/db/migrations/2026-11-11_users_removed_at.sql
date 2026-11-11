/*
  Milepost — a removed teammate stays removed (Frankie, 2026-11-11).

  WHY
    "Delete" on the Team page erased the person's row. 8 West ID is the master list of people, so the
    next time that person signed in through it Milepost made them a fresh account, with their old
    access. Refusing them needs something that says "this person was removed from this workspace",
    and a deleted row says nothing.

  WHAT THIS DOES
    Adds one nullable column, users.removed_at. Team's Delete now keeps the row, switches it off
    (is_active = 0, which already ends open sessions and refuses password and 8 West ID sign-in; a
    kept row is also what stops sign-in making the person a new account) and stamps removed_at. The
    stamp stops the Team page switching the row back on; "Put back on the team" clears it and leaves
    the account switched off. 8 West ID sign-in refuses a stamped row before it writes anything.

  SAFETY
    Additive: no table is created, no row is changed, no existing column is touched. Every existing
    account has removed_at NULL, which means "not removed". The code runs without this column too:
    Delete then removes nobody and says a database update is needed (it never erases a person), and
    Disable keeps working. So the code can go out first and this after.

  Apply with: bash deploy/deploy.sh --migrate portal/db/migrations/2026-11-11_users_removed_at.sql

  REVERSE (if ever needed; removed people would then show as ordinary disabled accounts):
    ALTER TABLE users DROP COLUMN removed_at;
*/
SET NAMES utf8mb4;
SET time_zone='+00:00';
ALTER TABLE users ADD COLUMN removed_at DATETIME NULL DEFAULT NULL;
