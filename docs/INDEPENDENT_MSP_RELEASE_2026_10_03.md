# Independent MSP customer portals: October 3, 2026 release

The independent-MSP portal and Westy admission changes were deployed and enabled
on `milepost-ec2` (`ip-172-31-31-195`). This is the verified **15:09:44 UTC**
checkpoint; later releases must be checked separately. Existing customer bindings,
mobile and diagnostic access, report scope, and queued work were preserved.
Actual independent-MSP signup, invitation receipt, customer sign-in and physical
device acceptance remain separate checks.

## Exact release

| Application | Deployed source | Source PR |
|---|---|---|
| Milepost | `801adb7827fa665270af465b8dacce04e35f8290` | [577](https://github.com/Seckcey/8westit_webapp/pull/577), browser fixture repairs [579](https://github.com/Seckcey/8westit_webapp/pull/579) and [580](https://github.com/Seckcey/8westit_webapp/pull/580) |
| 8 West ID | `0665fa4f762c18462eb5a62a46f7ba266fba7382` | [142](https://github.com/Seckcey/8_west_id/pull/142) |
| Safeharbor | `54357621559b4880a5e2571e6c6e900f867aa445` | [159](https://github.com/Seckcey/8_west_helpdesk/pull/159) |

Milepost used the protected production workflow: pre-audit
[37130481968](https://github.com/Seckcey/8westit_webapp/actions/runs/37130481968),
deployment [37130624753](https://github.com/Seckcey/8westit_webapp/actions/runs/37130624753)
at 14:43:56 UTC, then post-audit
[37130715822](https://github.com/Seckcey/8westit_webapp/actions/runs/37130715822).
The receiver applied 13 changed files and no deletions; the final full 402-file
canonical tree matched. No migration or recovery bypass was used.

Exact-source CI [37127866856](https://github.com/Seckcey/8westit_webapp/actions/runs/37127866856)
passed, including all six browser scripts and native/database lanes. Mobile CI
[37127866791](https://github.com/Seckcey/8westit_webapp/actions/runs/37127866791)
passed. The complete browser suite also passed together on Coastline with Node
22.23.3, PHP 8.3.6, Playwright 1.62.0 and matching Chromium. The earlier failing
fixture runs remain historical evidence; production code and assertions were not
weakened to make them pass.

## Activation and preserved state

Milepost's `customer_portal.managed_providers_enabled` and
`westy_workflow.managed_providers_enabled` are true. Safeharbor's managed-provider
workflow flag is true. ID's invitation worker is enabled only for
`customer_scope = managed_providers`, with an empty explicit customer list.
Complete loaded configuration comparisons allowed only these reviewed deltas.

| Application | Enabled protected configuration SHA-256 |
|---|---|
| Milepost | `109e24df9b7bad63cdf40ee29c5d3408be9357fff0525fb753a36f7b9d593dae` |
| ID | `71431dca5148e78375ad8ef63edf6295d4f3f1e7e485f89da9c8d91f3be6b726` |
| Safeharbor | `10d3503c4af0cad7650b95e74e113f36d35846716869d4efc13b94831d299dca` |

The exact ten held cron files and two previously active timers were restored.
Seventy unaffected original cron files retained their bytes, owners, modes and
inodes. The report manager intentionally reinstalled its one schedule and retained
the previous cron inode in a quarantine file. All ten permanent release/lifecycle
lock identities were unchanged, with no holder or held cron filename remaining at
handoff. The six previously activated customers retained ID tenants 11–16 and
Safeharbor bindings 4–9; all nine portal bindings remained active.

The 32 historical queued jobs, running job 4446, existing workflow states,
nine submitted/two uncertain report deliveries, and three accepted billing records
were unchanged. There were no recent endpoint dispatches, customer device
operations, pending mail/chat, independent providers or owner invitation rows.
Public and TLS-origin login checks returned HTTP 200 for all three applications.
Account grants and vhost bytes were restored exactly. Test containers on Coastline
were stopped; no task preview server or tunnel remained.

ID's single private invitation timer is enabled. Its manual first run and natural
scheduled runs completed with zero accepted, uncertain or stale-to-uncertain mail.
The dry run had zero candidates and explicitly performed no database write or
email. No customer, owner, provider, device, purchase or recipient was fabricated.

## Recovery evidence

Private recovery material remains root-only on the production host under
`/srv/8west/backups/independent-msp-20261003-01a10193`. Each application's source,
protected configuration, database, triggers/routines and grants were captured;
independent scratch restores matched full schema definitions and table row bytes.
All scratch databases were removed. The ID metadata collector needed a narrowly
reviewed `mysql --raw` continuation after an escaped large-routine JSON failure;
the original evidence and completed Milepost/Safeharbor backups were retained.

Milepost's source archive SHA-256 is
`b0bbd5d159d4c157e751ae6178d742a27bbd3d57b9d325e206f126388fe7fb10`;
its database dump is
`1ec7fd5c44e24f502bcc2f70a791eefe67c1fd412ba8c982f2114296fb407ac5`.
The protected receiver backup is
`/srv/8west/apps/milepost/deploy-state/backups/milepost-backup-20261003T144356Z-801adb7827fa665270af465b8dacce04e35f8290.szc0TC`.

The final cross-app receipt is `final-runtime-proof.json` in the private backup
root, SHA-256
`34aeab6fa1ba0180bee7f4a21844f35261bff1a08617e616a7f49ff6520b85b5`.
The coordinator independently verified the runtime core and received the released
live execution/default-branch claims. The original three source worktrees remain
clean and intact. This documentation does not authorize another runtime change.

For an activation failure, stop the invitation timer and allow its worker to
finish naturally, then use the reviewed disabled configuration candidates and
report rebind procedure. Preserve current customer data, invitation ledger/cursor,
uploads, report history and permanent locks. Do not restore an older database or
automatically resend uncertain mail.

## Acceptance boundary

Synthetic two-provider isolation, revoked/held-provider admission, invitation
acceptance/retry, and the 521-customer bounded scan passed. These establish tested
policy behavior, not real inbox or physical-device success. A coordinator browser
attempt used an existing staff Owner session and was refused by customer policy;
that is not a customer-path pass. Sign in with the designated real customer
account for the remaining customer navigation check. An eligible independent-MSP
signup, actual recipient acceptance and enrolled-device operation still require
their own evidence.
