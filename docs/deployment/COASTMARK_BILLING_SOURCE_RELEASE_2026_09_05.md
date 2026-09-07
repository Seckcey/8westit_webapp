# Coastmark device-count source release — 2026-09-05

This historical source receipt is retained after the September 7 branding
release. Use the [current roadmap](../MILEPOST_PRODUCT_ROADMAP.md) for the next
protected deployment baseline; the device-count source remains enabled.

Milepost's signed device-count source is deployed, activated and accepted for the verified `8west`
tenant. Coastmark can request a customer's actual current enrolled-device count without sharing the
Milepost database. Offline computers count; archived or unattached agents and discovered LAN/SNMP
resources do not. A real empty customer returns zero. Unavailable or unauthorized data never becomes
an estimated or sample count. The exact contract is
[COASTMARK_BILLING_SNAPSHOT_V1.md](../contracts/COASTMARK_BILLING_SNAPSHOT_V1.md).

Coastmark owns its separate consumer deployment, customer mapping, agreements, rates, monthly billing
periods, frozen source evidence and draft invoices. This source records a current snapshot; it cannot
reconstruct historical month-end, peak or prorated counts. Milepost product v1.0 remains undeclared.

## Accepted source and protected deployment

- [PR #429](https://github.com/Seckcey/8westit_webapp/pull/429), merged as
  `0b91b6e3900e1978f7083f2bd3b26fc4b4cc9c49`, requires ownership of the shared pilot-operation lock for
  every SNMP config write, including the stop path. It did not activate polling or scanning.
- [PR #456](https://github.com/Seckcey/8westit_webapp/pull/456), merged as
  `993ffa71899ab520918ce195970bb81c31057d8e`, adds the dedicated HMAC source with durable replay
  refusal, explicit tenant/customer count predicates and a mandatory tenant-attributed audit receipt.
- [Exact-main CI](https://github.com/Seckcey/8westit_webapp/actions/runs/33952376469),
  [pre-deploy audit](https://github.com/Seckcey/8westit_webapp/actions/runs/33952829350),
  [protected deployment](https://github.com/Seckcey/8westit_webapp/actions/runs/33952906122) and
  [post-deploy audit](https://github.com/Seckcey/8westit_webapp/actions/runs/33953204491) succeeded.

The receiver accepted `993ffa71899ab520918ce195970bb81c31057d8e` at **2026-09-05T07:34:25Z** from
the previous guided-experience baseline `1b62e3e4bfceeb4fa269274fe3cdc260083de64a`. Three application
files changed, zero were deleted and no migration ran. The canonical `current.sha` then matched `993ffa7`.
That baseline is now historical; use the current roadmap for future releases.

Protected backup and deployment receipt directory:

```text
/srv/8west/apps/milepost/deploy-state/backups/milepost-backup-20260905T073425Z-993ffa71899ab520918ce195970bb81c31057d8e.FFtKaO
```

The successful post-audit targeted documentation-only main
`43f7c25f572b150e8f2305800f077740dbb1d05b` with expected runtime `993ffa7`; it confirmed the live
deployable tree matches that runtime baseline. The earlier
[audit attempt](https://github.com/Seckcey/8westit_webapp/actions/runs/33953015960) stopped at the
`expected_sha != github.sha` gate before restricted SSH because another documentation task had moved
main. No production operation or runtime failure occurred in that refused attempt.

## Protected activation and live acceptance

At **2026-09-05T07:38Z**, the coordinating operator activated `coastmark_billing_export` with a new,
independent host-generated credential, replay window 300 seconds, local tenant 1 and permanent suite
tenant 1. Both identities were independently verified active with slug `8west`; pool mode remained on.
The credential is never recorded in source, command arguments or output.

The reviewed one-use helper held the deployed shared operation lock, verified config/deployment
identity and fingerprints, and used private staging, PHP lint, strict evaluated-array comparison,
metadata/inode/content compare-and-swap, atomic rename and file/directory fsync. Every original config
source byte and every unrelated evaluated setting was preserved. Config remains
`mpdeploy:www-data 0640` under its `0750` directory. Backup, companion credential, publication record
and success receipt are retained root-only outside the application tree at:

```text
/srv/8west/apps/milepost/deploy-state/coastmark-billing-activation-20260905/
```

| Nonsecret verification | SHA256 |
|---|---|
| Original config | `ece52216658ff2f76755841ad3ae65e11c39b2a7aa0e6b415eb959f66f4f95cc` |
| Activated config | `c357959fdefd55d9ed20b389398c38de550b07b29c33bed7e9096cb72e06f7da` |
| Reviewed activation helper | `95febdde97c42c62c8cf34aa9e7c38059716c07ceca49584a36379205fe38c7c` |

Signed HTTPS acceptance at **2026-09-05T07:41:41Z** verified:

| Request | Result |
|---|---|
| Known 8 West Lifestyle customer `f22fc65c-70ca-439e-b703-f85c82da885d` | HTTP 200; `suite_tenant_id=1`, `tenant_slug=8west`, actual `device_count=0`, current UTC observation |
| Identical nonce replay | HTTP 401 |
| Unknown customer UUID | HTTP 404 |

These are authenticated source checks. The zero is the customer's real current source count; it does
not establish a nonzero device-billing trial. No endpoint enrollment/action, scan, security-provider
call, invoice posting, payment or Stripe test formed part of this Milepost acceptance.

## Validation and recovery

Producer validation passed 67 executable PHP checks and 40 focused repository contracts, including
disposable-database ownership/count/replay cases and unavailable audit infrastructure. Independent
review closed a tenantless-audit fallback before merge. Full required GitHub CI passed.

The separate activation helper passed 29 isolated checks in a disposable network-disabled Linux
container, including all supported config shapes, original-byte preservation, unrelated evaluated
settings, metadata and same-content inode races, foreign-lock refusal, protected artifacts, no secret
output and repeat refusal without rotation. It received an independent read-only review.

Rollback of the channel requires a protected config change that disables only this producer and its
Coastmark consumer, preserving frozen billing evidence. Restoring the retained config backup requires
the same lock, an exact comparison against the recorded post-activation state, private linted staging
and atomic publication; unrelated later config changes must be reviewed first. No rollback was needed.

This closeout changes documentation and the descriptive production-evidence fixture only. It needs
successful documentation CI and merge, with no additional application-server deployment.
