# RS256-only configuration contraction — 2026-08-24

This was a configuration-only identity hardening change on the existing
Milepost application release
`e99f4ea51b735f662af3f6ec719871bd4ad16d53`. It did not deploy source, run a
migration, alter tenant data, or change Smarter Alerts configuration.

## Final accepted state

- Completed at `2026-08-24T04:17:47Z`, after more than 21 hours of clean
  HS256/RS256 overlap observation.
- The server-only Milepost config accepts `RS256` only.
- Milepost's identity-only shared suite secret is absent.
- File ownership and mode are `mpdeploy:www-data 0640`.
- Public login returns HTTP 200 and the deployed SHA remains `e99f4ea`.
- A generated legacy HS256 token was refused with the fixed
  `unexpected_algorithm` audit reason; the browser received the ordinary login
  fallback and no session was created.
- A fresh post-contraction ID session entered the Milepost dashboard without
  another login.
- The protected pre-change backup is
  `/srv/8west/apps/milepost/deploy-state/backups/milepost-config-20260824T041747Z-pre-rs256-only.php`.
- The suite-wide receipt is
  `/srv/8west/backups/ewid/20260824T041747Z-rs256-only-contraction`.

## First-attempt permission regression

The first coordinated contraction attempt stopped during verification because
its Coastmark verification command named a class that does not exist. The
fail-safe correctly restored the consumer configurations, but it copied the
protected mode-`0600` backup over the live Safeharbor and Milepost config files.
Apache could not read those two files and their login routes briefly returned
HTTP 500.

The regression was detected in the same release attempt. Both live files were
returned to mode `0640`; their public login routes returned HTTP 200 before any
second attempt. The corrected procedure preserved and restored each file's
original ownership and mode separately, used the right Coastmark verifier, and
then completed successfully. The failed-attempt artifacts under timestamp
`20260824T041407Z` are retained for audit.

The active Milepost alert-development checkout was not edited, committed,
reset, or deployed by this operation. After the repair, the live config mtime
matched the successful RS256-only contraction, not a later alert-development
change.

## Rollback order

If rollback is required, first restore Milepost to `HS256,RS256` verification
from the protected pre-change config while preserving `mpdeploy:www-data 0640`
and verify public login. Restore the other consumers to dual mode and prove
them live before changing the issuer back to HS256. Do not change alert code,
database state, or the current application SHA as part of this configuration
rollback.
