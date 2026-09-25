# Milepost SSO recovery — September 25, 2026

## Confirmed incident

The signed-in 8 West ID launcher was checked across all visible app tiles.
Milepost's recent production audit records show `suite_authorization_feed_invalid`.
Safeharbor displayed its sign-in page and recorded an invalid authorization inventory.
Cloudline displayed its access-confirmation refusal. Coastmark, Logbook, Control Panel,
and Central reached signed-in dashboards in the existing owner browser.

The live ID authorization feed is fresh, HMAC-valid, and includes the owner as
authorized. One unrelated `subscription_lapsed` record has exact date-only `since`
metadata. Each affected consumer rejected the entire feed because it required a
full timestamp for every record. Read-only, in-memory normalization of that one
field made each deployed parser accept the same inventory. No issuer or stored
feed was changed. A pre-existing local Milepost session masked the broken fresh
SSO path in one browser check; its dashboard alone was not counted as SSO proof.

## Scoped repair

The shared authorization-feed parser now accepts an exact calendar date only for `subscription_lapsed`. Its source-identity test pin advances to the reviewed parser bytes.
Full timestamps remain required for administrative revocations. Invalid calendar
dates, ambiguous formats, trailing bytes, and non-string values still fail closed.
A listed expired subject stays revoked regardless of the date value. Signature,
freshness, exact session generation, tenant, role and product checks are unchanged.
No schema, key, entitlement, identity algorithm, or issuer change is required.

86 authorization-feed checks, the authentication policy test, and 88 SSO/identity checks passed locally.
Regression coverage includes an authorized user alongside an unrelated expired
subscription, the expired subject itself, malformed dates, and administrative
date-only rejection. Existing signature, version, shape and authorization tests
remain in place.

## Release and acceptance

Deployed `144ee6666a936eb1a88459ba3ef7b5eff495fcd0` from [PR #548](https://github.com/Seckcey/8westit_webapp/pull/548) at 03:50 UTC. Exact-main [CI 36091373167](https://github.com/Seckcey/8westit_webapp/actions/runs/36091373167) and protected [deployment 36091917806](https://github.com/Seckcey/8westit_webapp/actions/runs/36091917806) passed.

The deployment changed one application file, with zero deletions and no migration. Previous release: `06e4351d8bfe27230b627ce1998d0c74eeccdb1e`. The protected deployment receipt and rollback artifact are at:
`/srv/8west/apps/milepost/deploy-state/backups/milepost-backup-20260925T034959Z-144ee6666a936eb1a88459ba3ef7b5eff495fcd0.zJnXrX`.

Protected configuration SHA-256 remained `30c43e510a89fa44c6635b194a15189cd1936777753ae35883ef347204516114`. The production parser now returns a versioned inventory for the unchanged fresh signed feed. RPM's previously deployed UniFi integration is retained.

### Suite browser check

All seven visible 8 West ID tiles were clicked again in the owner's signed-in Chrome session on 2026-09-25, approximately 03:52–03:55 UTC.

| App | Observed result |
|---|---|
| Milepost | Home opened; the pre-existing local `seckcey` session remains. This is tile navigation proof, not a clean-session SSO admission test. The deployed parser separately accepted the fresh, HMAC-valid owner authorization feed. |
| Safeharbor | The formerly failing tile admitted Frankie to Queue without a password prompt. |
| Cloudline | The formerly failing `/auth/suite` tile admitted Frankie to Overview; protected Settings and Connections also opened. |
| Coastmark | Home opened as Frankie through the ID tile. |
| Logbook | Dashboard opened as Frankie. |
| Control Panel | Dashboard opened as Frankie. |
| Central | Authenticated dashboard opened with Account and Sign out controls. |

Existing sessions for the unaffected apps were retained; this is not a claim of seven independent clean-browser logins. Cloudline's older Office 365 Email connection displays “Needs attention”; connector repair was outside this SSO change.

### Coordination and boundaries

Frankie explicitly approved the scoped authentication fixes, tests, deployment and repeat tile check at Ultra. Separate task worktrees and `codex/` branches preserved unrelated work. The active Coastmark task explicitly handed over the shared release window. The SSO task held `/run/lock/8west-suite-release.lock` and retained application-specific deployment/report/sync locks while releasing the three apps serially. The lock and Coastline build slot were released after acceptance; the shared record is `D:\projects\SUITE_RELEASE_COORDINATION.md`.

ID, Coastmark, other suite source/runtime, credentials, entitlements and production schema were not changed by this repair. No broad cache clear ran; the versioned-feed latch was retained. A source rollback reintroduces the parser failure while the date-only feed entry remains.
