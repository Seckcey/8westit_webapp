# Home recent-endpoint release — 2026-09-09

The homepage's upper-right Continue setup tile is replaced by the signed-in operator's
five most recently accessed, distinct computers, newest first. Each row shows its client,
online/offline status and last-opened time, with device and protected remote-access links.
Archived/deleted computers are excluded. Audit, device and client reads retain tenant
boundaries, and another operator's history cannot change the list. Remote-open records
describe a handoff to remote access, not confirmed external session success.

Frankie authorized this release and changed the standing rule to allow safe deployments
without another approval prompt. PR #471 updates the permanent rule and runbook; technical
deployment protections and explicit approval for high-risk exceptions remain in place.

## Release evidence

| Check | Verified result |
|---|---|
| Feature PR | [#470](https://github.com/Seckcey/8westit_webapp/pull/470), source `b34681dbc1afa1738ef09a3b8de4633b4863d9f8` |
| Safe-deployment rule | [#471](https://github.com/Seckcey/8westit_webapp/pull/471), merged as `fd18326f07cff732b7a3b5b5b4b91ca8cdc2dff9` |
| Deployed main | `63abc90240156bdc5e6684f64eb139d6f7dbdc52` |
| Previous baseline, historical | `6808dc10eecc641d479dd2271e816bb023cf3d3f` |
| Exact-main CI | [34409559541](https://github.com/Seckcey/8westit_webapp/actions/runs/34409559541), all required checks passed |
| Pre-deployment audit | [34410322235](https://github.com/Seckcey/8westit_webapp/actions/runs/34410322235), `AUDIT OK` |
| Protected deployment | [34410420730](https://github.com/Seckcey/8westit_webapp/actions/runs/34410420730), `DEPLOY OK` at 22:06 UTC |
| Post-deployment audit | [34410539970](https://github.com/Seckcey/8westit_webapp/actions/runs/34410539970), passed against the deployed revision |
| Runtime scope | Five application files changed, zero deleted; `migration=none` |
| Host and services | `milepost-ec2`, hostname `ip-172-31-31-195`; Apache and MySQL active |
| Release identity | Canonical `/srv/8west/apps/milepost/deploy-state/current.sha` equals the deployed main revision |
| Protected files | Configuration and full/lite installer SHA-256 fingerprints identical before/after |

Backup and receipt:
`/srv/8west/apps/milepost/deploy-state/backups/milepost-backup-20260909T220613Z-63abc90240156bdc5e6684f64eb139d6f7dbdc52.iJCMSe/`.
The protected workflow created `deploy-receipt.json` there; rollback was not needed.

## Acceptance

- 31 executed Home tests cover tenant/user isolation, recency, duplicates, archived/deleted
  devices, missing identity, unrelated audit actions and empty history. The 103 remote-readiness
  tests also passed; remote permission and launch behavior was not changed.
- PR Linux CI passed 1,438 repository checks with zero failures and 23 expected skips.
  The full Windows run encountered missing Linux shell dependencies and byte-sensitive fixture
  differences; the successful Linux and exact-main CI runs are the full-suite evidence.
- Local previews using the actual templates and CSS covered desktop, phone, dark mode,
  long/escaped names, empty/unavailable history, console health and both shortcut destinations.
- After Frankie signed in, the live Home page at `https://support.8westit.com/index.php`
  displayed five rows in the same order as the read-only query for that account. The query
  took 11.51 ms in this probe; that is an observation, not a performance guarantee.
- Live 1440×1000 and 390×844 layouts had no horizontal overflow. The phone tile kept all
  five names and remote-access buttons readable. The old setup tile was absent.
- Opening the first device-name link reached the matching authenticated device page, then
  returned to Home. Remote link destinations matched each device; no remote session was opened.
- Browser logs contained no warnings/errors. The temporary phone viewport was reset, and
  the signed-in live homepage was left open for Frankie.

The release is complete. This documentation closeout does not change the deployed runtime.
For the next deployment, read the current revision from the live marker rather than assuming
this dated release is still current.
