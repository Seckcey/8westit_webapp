# Customer device enrollment release — 2026-10-03 UTC

For the subsequent real-customer reinstall finding, accepted laptop assignment correction and
deployed installer verification fix, see the [correction release record](CUSTOMER_REINSTALL_CORRECTION_2026_10_03.md).
The initial release evidence below retains its original scope and acceptance limits.

Customer device status and Windows enrollment are enabled through Safeharbor for currently authorized, explicitly bound customer identities. Owners and admins can create a four-hour, single-use setup link; other customer roles can view status. The immutable signed installer and current identity authorization remain mandatory.

This is the 8 West customer rollout: the production provider allowlist remains `8west`. It does not activate directory, device, repair, or provisioning access for a new independent MSP. End-to-end onboarding of a new MSP remains separate and unproved.

This release does not enable customer-triggered diagnostics, repairs, or add-on orders. Those are follow-on work. No customer announcement, invitation, setup link, endpoint command, purchase, or installation was performed to validate this release. A real customer installation and first heartbeat remain acceptance evidence to obtain separately.

## Exact production release

- Host: `milepost-ec2`, actual hostname `ip-172-31-31-195`.
- Milepost path: `/srv/8west/apps/milepost/current`.
- Milepost source: `0288c01ba36820028c531d1bf52d51b42f62ac5d`, including enrollment PR [#563](https://github.com/Seckcey/8westit_webapp/pull/563) and documentation-only PR #564. Prior runtime: `d72fd0a8ca4bed8868e7ac6c11f075b9b2da944f`.
- Safeharbor source: `6c35301aa5dfb8c624fd271ff49199520d6fd224`, PR [#152](https://github.com/Seckcey/8_west_helpdesk/pull/152).
- Safeharbor source artifact SHA-256: `73ce01f504161f3917929d46584caeb73ef290296f66a6cb2d3dfa9a49a67fb6`.
- Safeharbor installed artifact SHA-256: `6f3a76bbf6ff5917088ae495ce952037309991bf1b3c3cf445004d40f1a4899d`.

The protected [migration run 37093674088](https://github.com/Seckcey/8westit_webapp/actions/runs/37093674088) succeeded. The actual `customer_portal_enrollments` schema independently verified as `S2`, `schema_ok=true`, `drift=false`, with zero rows after release. The migration package SHA-256 was `7d6f85193faea2ac0188a2ab21220beea6b8cbf122712df4778bbb0c0ab36983`.

[Deployment run 37093751710](https://github.com/Seckcey/8westit_webapp/actions/runs/37093751710) changed nine deployable files and deleted none. Its archive SHA-256 was `b79084c5b8c430680ace0f994eae88cf142e1dac6a252af29c2549e005b48a78`. The live state file reports the exact source above. [Post-audit run 37094127899](https://github.com/Seckcey/8westit_webapp/actions/runs/37094127899) verified all 392 baseline files with zero changed/deleted files.

## Protected settings and rollback evidence

Only the reviewed `customer_portal` and Safeharbor `portal_devices` blocks were added. They use a shared, dedicated, nonzero host-held key and the fixed HTTPS service endpoint. Every other loaded setting was compared strictly to its preserved predecessor. No secret was exported into source or this receipt.

- Milepost protected config SHA-256: `64e87c2392db9e3127721730f1275ebfb4484beb4a6b10c8d44067a7b9ee8beb`.
- Safeharbor protected config SHA-256: `2ccb679bcb430d449837f972d755789f134916365d36a3c8c171148d06f2a9a0`.
- Root-only evidence packet: `/srv/8west/backups/customer-devices-20261003-01a0ff5c`.
- Fresh database backups were restored into isolated scratch databases and compared by exact table row bytes, routines, triggers, and events; scratch databases were removed. Milepost: 106 pre-migration tables and 2,769,156 rows. Safeharbor: 68 tables and 2,686 rows.
- Fresh source archives were extracted and compared against all live bytes, modes, and links. Original configuration, deployment controls, grants, vhosts, cron files, report activation, and release markers were retained.
- The official migration also retained its own fresh logical backup and receipt; the deployment retained its ordinary rollback backup and receipt.

## Safeharbor release window and recovered failure

The bounded Safeharbor maintenance window was `03:44:13Z–03:46:17Z` (124 seconds). The portal vhost was temporarily denied, its runtime database account locked after connections drained, and reporting stopped while the source changed. Apache was reloaded, not restarted.

After source/config installation, the reporting controller correctly refused the new control directory because it inherited the parent's setgid bit: `root:root:2700` instead of exactly `root:root:700`. The original operator stopped at `config_enabled`; its fallback could not verify reporting through the same rejected directory. Independent checks confirmed the actual endpoint remained denied, the account locked with zero connections, and reporting absent.

A separately retained bounded resume script pinned the installed source, artifact, configuration, original operator, and current service state. It removed only the inherited directory setgid bit, then completed the original controller preflight, disabled installation, portal reopening, and schedule activation. Resume SHA-256: `ea6a48b1843bba102e336faa3463883c1eccd67d2fec39b588a466a0f61dffc1`. The frozen original operator remains unchanged at SHA-256 `113225297e0e9cbef31c505654e1cfc15d3bcc2b4a95a8e69d9f6f5bafaf2471`.

Final reporting state is active. The report recipient, scope, original delivery evidence, and cron bytes are preserved; only the release/artifact/configuration binding was refreshed. Both vhosts, all existing cron files, and runtime grants match the preserved checksums/content. The runtime account is unlocked.

## Verification and limits

- The installed Safeharbor HTTPS transport successfully authenticated a signed empty-contract request, which the Milepost validator rejected with `400 invalid_request`. Replaying its nonce returned `401 service_replay`; an unsigned request returned `401 service_authentication`. No customer session or identity was fabricated.
- Public and certificate-verified origin login/device pages returned 200 with sign-in required. Unauthenticated Westy returned 401 with the exact `sign_in` reason. Milepost login returned 200.
- All 33 historical PowerShell jobs remained unchanged in their prior categories: 32 queued, never picked, without queue timestamps, plus one previously running job without a queue timestamp. None was expired, retried, dispatched, or removed for this release.
- Pending recent portal chat turns and pending mail were zero at verification. Enrollment rows remained zero.
- Pre-release validation included 60 customer HTTP/MySQL checks, 15 protected migration checks, 15 existing enrollment checks, 150 tenant database assertions, repository/API guards, 18 Safeharbor device tests, 44 portal boundary tests, and desktop/mobile browser flows. PR and exact-main CI passed before release.

The release worker explicitly handed back shared Milepost/Safeharbor release ownership after verification. Further source changes must be compared with these runtime identities before a subsequent deployment.
