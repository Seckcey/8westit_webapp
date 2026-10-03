# Customer mobile release — October 3, 2026

The mobile source and the two mobile feature gates are deployed on verified
`milepost-ec2` (`ip-172-31-31-195`). Safeharbor maintenance ran from 05:04:00 to
05:07:46 Pacific (12:04:00–12:07:46 UTC), **226 seconds**, within the intended
ten-minute window. The existing report schedule is restored and active.

This enables the guidance/status entry point for already admitted customers.
It does not establish a signed-in customer acceptance, provider connection,
enrollment or remote-control session. Intune bindings, Android enterprise mappings
and Android device rows were all zero at verification. The owner's tentative
Jamf Now signup is not integrated by this release. The six pending customer
activations and the separate add-on/MSP work were excluded.

## Exact release and evidence

| Application | Deployed commit | Source PR | Exact-main checks |
| --- | --- | --- | --- |
| Milepost | `df5bde839b1bac87ede7e53c7586407bf49f3596` | [#571](https://github.com/Seckcey/8westit_webapp/pull/571) | [CI](https://github.com/Seckcey/8westit_webapp/actions/runs/37117005578), [mobile](https://github.com/Seckcey/8westit_webapp/actions/runs/37117005568): success |
| Safeharbor | `d97c8f1488fa7ab010234e635f5dfe786529c5ac` | [#155](https://github.com/Seckcey/8_west_helpdesk/pull/155) | [Validate](https://github.com/Seckcey/8_west_helpdesk/actions/runs/37117018837), [mobile](https://github.com/Seckcey/8_west_helpdesk/actions/runs/37117018832): success |

Milepost's manual [audit](https://github.com/Seckcey/8westit_webapp/actions/runs/37121403265),
[deployment](https://github.com/Seckcey/8westit_webapp/actions/runs/37121489789) and
[post-audit](https://github.com/Seckcey/8westit_webapp/actions/runs/37121568561)
all succeeded. The receiver applied four additions and no deletions, preserved
the protected configuration during source installation, and audited all 402
deployable files against the accepted target. Migration selection was `none`.
The deployed workflow archive SHA-256 is
`4f6ccc4c534d792b8f969eed3383cb2b74a95f4af4945c7ab8bbb3f7d6cc6b0d`.
Its build timestamp differs from the preparation archive; target, baseline and
payload agree. The receiver receipt is retained under
`/srv/8west/apps/milepost/deploy-state/backups/milepost-backup-20261003T120125Z-df5bde839b1bac87ede7e53c7586407bf49f3596.oW5psv/deploy-receipt.json`.

Safeharbor used its unchanged clean-checkout installer and exclusive report lock.
The complete source artifact is
`a6a56bbf5f93f8832136069f43e3b71302481d57f38708460c89236053e788ba`;
the actual installed artifact after asset stamping is
`374f27df7a35dce011c30cc449f681a59f3c8262ff4757c481921ecfc9f12494`.
Current and immutable release markers match. See the
[Safeharbor release record](https://github.com/Seckcey/8_west_helpdesk/blob/main/docs/customer-mobile-release-2026-10-03.md).

## Configuration and preservation

Only `customer_mobile.enabled=true` and Safeharbor's `portal_mobile.enabled=true`
were installed. Full loaded-array comparisons against protected pre-release
snapshots proved every other setting unchanged. Both diagnostics gates remain
true, and the existing provider allowlist remains exactly `['8west']`.

| Protected config | SHA-256 after activation |
| --- | --- |
| Milepost | `dc776cbce93ee60b73e7baf1a4ffadd57a0b8d90ffff4fefbee69750417d259d` |
| Safeharbor | `09c67c20c3c60988f1938293b7fd349cc7c95577e99ef1209c0351629cdec96b` |

Seven customer identity/enrollment/synchronization table fingerprints were
unchanged. All 4,695 jobs, including 32 historical queued jobs and one historical
running job, retained their state; there was no recent creation or dispatch.
Customer command receipts remained zero after the HTTP smoke checks. No device,
provider, financial or customer-binding operation was performed, and the
production schema was unchanged.

All 69 pre-existing cron files retained their paths, bytes, owners and modes.
The directory now contains 70 files solely because the reviewed report manager
preserved the old active file under an ignored dot-containing quarantine name;
no active schedule was added. Safeharbor's exact runtime account/grants and both
vhost contents/modes were restored. The report's permanent lock inode `262917`
was retained. Only the expected atomic vhost/report-file inode changes occurred.

## Operational correction and recovery

The new report-control directories inherited setgid from the existing parent,
producing mode `2700` instead of the required `0700`. The unchanged binding
validator refused before creating its bundle or activation evidence. With HTTP
denied, the runtime account locked and reports stopped, the operator verified
those evidence paths were absent and used `chmod 00700` only on the three new
task-owned directories. Their owner/group and mode then matched `root:root 0700`.
The parent, prior controls and permanent lock were untouched. Only the refused
report tail was resumed; source and config installation were not replayed.
Future preparation must verify these directory modes before maintenance.

Reports were rebound to the actual source/config without changing the original
customer, sender, recipient, schedule or delivery proof. Account unlock and
unchanged-grant verification occurred while HTTP was still denied; exact vhost
restoration and report activation followed. All deployment locks were released.

Restore-tested source, configuration and trigger-inclusive SQL snapshots remain
protected under `/srv/8west/backups/customer-mobile-df5bde8-d97c8f1-01a10067` with
their original capture times. Both owned scratch databases and all task test
containers are absent. Never restore an old SQL snapshot over later customer
history. Mobile containment requires the reviewed maintenance/lock sequence,
frontend-off before backend-off, preservation of every other setting and a report
rebind to the resulting config. These release-specific controls are not a generic
permission to replay an installation against future source/configuration.

## Acceptance still pending

Public and certificate-verified origin login probes returned 200 for both apps.
The mobile and existing devices pages returned their unauthenticated sign-in
boundary, the stylesheet returned 200, and the unsigned mobile API returned
`401 service_authentication`. Apache, MySQL and cron were active. These checks
do not prove the signed-in customer journey or provider/device behavior.

A supplemental server-side check at 12:21:27 UTC used the protected service
credential without emitting it. One signed request with an unsupported action
and empty customer scope returned `400 invalid_request`; its exact replay returned
`401 service_replay`. The parser refused before customer/provider handling.
Job (4,695), customer-operation (0), repair-execution (17) and customer-repair
receipt (0) counts were identical before/after; only the expected nonce row was
created. No real customer session was constructed.

Genuine customer login/navigation, an approved provider/customer binding,
ownership-specific physical enrollment and a real device's portal visibility
remain pending. Westy provides guidance only; this release ran no repair or
remote-support session. Earlier synthetic contract/browser evidence remains
synthetic and must not be relabeled as live customer acceptance.

The operator's `production-release-receipt.json` binds the execution evidence;
its SHA-256 is
`e14716b9930d9df62c51bbcbd2a6e7d634523ce1d0a1b07bc6e77bf25e8d382c`.
The coordinator independently verified the live release at 12:09:27 UTC; final
customer/cron/no-command evidence was captured at 12:12:27 UTC. Documentation-only
closeout commits do not change the deployed application source recorded above.
The original receipt is immutable; the additional signed check is recorded in
`supplemental-signed-smoke-20261003.json`, SHA-256
`46f96a50b63c66a297b27fb5165f99591ef8a51c210ca0184af9ea78931da517`.
