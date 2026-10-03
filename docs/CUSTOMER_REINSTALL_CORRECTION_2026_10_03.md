# Customer reinstall correction — 2026-10-03 UTC

The Mike Tricker setup file installed the Windows agent, but the laptop reused the
identity retained by its earlier 8 West Ventures installation. Windows Installer
completion did not mean enrollment into the intended customer. The existing
cross-customer enrollment restriction and customer device filtering behaved correctly.

## Accepted device correction

Frankie identified the affected computer as `8WV-FRANKIE`. At 04:43:29 UTC, the
coordinator used a reviewed wrapper around `mp_native_save_metadata` under the
production receiver's token-owned lock to move tenant 1 / agent 4 from client 2
(8 West Ventures, LLC) to client 12 (Mike Tricker).

Only `client_id` changed. Device identity, credential, display name and nine groups
of history and policy rows were preserved. No enrollment receipt, job result or
new repair permission was created. Audit 179962 and fresh committed readback
confirmed the move; the protected packet remains at
`/srv/8west/backups/customer-enrollment-correction-20261003-agent4`.
The reviewed operator SHA-256 is
`1d90a5f45276296afe767105ba900165ae34416b6ebe75206f02e791298968f3`.

The current authorized customer projection showed the laptop connected and reporting,
with a fresh heartbeat at 04:44:02 UTC. It was excluded from the Ventures device
projection. Frankie then confirmed that it appears in Mike Tricker's Devices tab.
The desktop, agent 2, was not changed. This accepts the corrected device visibility;
it does not establish a fresh installation using the revised bootstrap or a customer repair.

## Permanent installer verification

PR [#567](https://github.com/Seckcey/8westit_webapp/pull/567) was squash-merged as
`f4e9a80aca480ae541e74cf224468ddbce2bb054`. The reviewed PR head was
`b9d124e65985fb3b21ed61a44b2555f7e1414703`; PR CI run 37098353693 passed.

New customer setup downloads verify any retained identity against the intended
customer before starting MSI and then verify an appropriate fresh check-in.
Foreign identity, pending check-in and reboot-required outcomes are explicit.
The installer cannot move an existing device between customers. Details and
validation boundaries are in [Customer installer ownership](CUSTOMER_INSTALLER_OWNERSHIP.md).

Only four deployed files change from production `0288c01ba36820028c531d1bf52d51b42f62ac5d`.
Their Git bytes and release manifests match the tested rehearsal. There is no
agent binary, MSI, schema, configuration or automatic policy change.
Previously downloaded CMD files contain the old bootstrap and need a fresh download.
The corrected laptop does not need another installation.

Exact-main CI [37098909471](https://github.com/Seckcey/8westit_webapp/actions/runs/37098909471)
passed all selected lanes, including Windows installer tests, signing readiness,
native agent builds, customer isolation and repository guards. Read-only audit
[37099374252](https://github.com/Seckcey/8westit_webapp/actions/runs/37099374252)
confirmed the old live baseline. Production deployment
[37099471462](https://github.com/Seckcey/8westit_webapp/actions/runs/37099471462)
completed at 05:20:18 UTC on `milepost-ec2` (`ip-172-31-31-195`), with four changed
files and zero deletions. The actual release archive SHA-256 was
`b22175b75d8831aa9c1f3247082aa6a4e5ff3f7549ec80f019b97b8b3a06faff`.

The receiver retained its rollback and deployment receipt at
`/srv/8west/apps/milepost/deploy-state/backups/milepost-backup-20261003T052016Z-f4e9a80aca480ae541e74cf224468ddbce2bb054.phI3LL`.
Live state, all four deployed file hashes and the unchanged configuration digest
`64e87c2392db9e3127721730f1275ebfb4484beb4a6b10c8d44067a7b9ee8beb`
were independently verified.

An unsigned POST to the new public endpoint returned generic 401; public login
returned 200. An operator read-only library check used the existing, unconsumed
Mike Tricker grant with a synthetic empty identity: current authorization passed,
and the grant was unchanged. This did not create a grant, impersonate a customer
session, provide the laptop credential, or claim a real installation. The laptop
still belonged to client 12 with a fresh heartbeat at 05:22:13 UTC.

No endpoint command was dispatched or cancelled. The pre-existing unresolved
job 4446 retained its running status, September 25 pick time and unknown result;
its age was not treated as proof of cessation. The four installer files and
graceful PHP reload do not change that device's command execution or result path.
Post-deployment audit
[37099621277](https://github.com/Seckcey/8westit_webapp/actions/runs/37099621277)
passed against the installed `f4e9a80` baseline.

## Historical repair continuity

The move exposed a separate conservative block: the reader of four existing
historical cessation receipts required the original client assignment. PR
[#568](https://github.com/Seckcey/8westit_webapp/pull/568) recognizes those existing
facts only for the exact audited move, unchanged identity and original evidence.
It preserves current-customer command checks and all original receipt material.
The exact reviewed head `f7c35d9f35ae684260baf3d7833b981b538df8cb` passed PR CI
37098840819. An isolated integration copy of `f4e9a80` plus these six Git files
passed 142 actual MySQL repair checks and five focused repository guards. Normal
integration produced `9e868e80a8f1ea5e35633589e0960404a27fb67d` at 05:24:18 UTC.
Exact-main CI
[37099710031](https://github.com/Seckcey/8westit_webapp/actions/runs/37099710031)
passed. The release worker also reran the 142 MySQL checks and five guards using
the exact Linux Git bytes of the merged commit. Production audit
[37100214597](https://github.com/Seckcey/8westit_webapp/actions/runs/37100214597)
confirmed the installed `f4e9a80` baseline. Production deployment
[37100348943](https://github.com/Seckcey/8westit_webapp/actions/runs/37100348943)
completed at 05:36:43 UTC, changing only the historical reader and its separate
continuity resource. Its actual archive SHA-256 was
`bc99f5b13fc45a6df6b70f06937e810aa8056d52d48f1e0dc316ede1f62a0a83`.
The receiver retained rollback and receipt at
`/srv/8west/apps/milepost/deploy-state/backups/milepost-backup-20261003T053643Z-9e868e80a8f1ea5e35633589e0960404a27fb67d.elkDh3`.

Independent production verification matched source `9e868e80`, both deployed
file hashes and the unchanged configuration digest. In a read-only transaction,
the actual canonical reader accepted all four historical receipts (426, 432, 438
and 1497). Their complete ordered row hash still matched the protected correction
receipt. The transaction was rolled back; no command or new receipt was created.
The laptop remained client 12, unarchived and not isolated, with a heartbeat at
05:37:17 UTC. Public support login and the customer portal returned 200.
Post-deployment audit
[37100433210](https://github.com/Seckcey/8westit_webapp/actions/runs/37100433210)
passed against the installed `9e868e80` baseline.

Customer-triggered diagnostics, approved repairs and add-on ordering remain separate
work. Neither device visibility nor preservation of a past cessation fact proves
that those features have been released or accepted by a customer.
