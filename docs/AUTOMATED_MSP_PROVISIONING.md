# Automated MSP tenant provisioning contract

**Release state (2026-08-10): implemented in this branch, DEFAULT-OFF, not production evidence.**
The database migration, code deploy, dedicated server secret, and an explicit enablement decision are
all separate protected operations. The fact-derived first-login onboarding checklist is also
implemented in this release candidate; neither implementation is production evidence.

## Protected release order

The production receiver and migration runner are operator-installed under the server deploy-tool
directory, outside the portal application tree. A normal Milepost release intentionally packages
only `portal/lib`, `portal/public`, `portal/resources`, and `portal/cron`, so it **cannot** update
those server tools.

Before either an audit or apply of `tenant_provision_requests`, a root operator must install these
three files from the exact release commit beside the live `receiver.sh`. Every destination must be a
regular, non-symlink file owned by `root:mpdeploy` with mode `0640`; this includes the new
`apply_tenant_provision_requests_migration.php` file and does not rely on a prior owner or mode:

- `tools/deploy/migration_lib.sh`
- `tools/deploy/remote_migrate.sh`
- `tools/deploy/apply_tenant_provision_requests_migration.php`

From a clean checkout at the exact `expected_sha`, the install and mandatory post-install proof are:

```bash
set -euo pipefail
EXPECTED_SHA=<40-lowercase-hex-target-sha>
test "$(git rev-parse HEAD)" = "$EXPECTED_SHA"

for name in migration_lib.sh remote_migrate.sh apply_tenant_provision_requests_migration.php; do
  source_path="tools/deploy/$name"
  commit_hash="$(git show "${EXPECTED_SHA}:$source_path" | sha256sum | awk '{print $1}')"
  source_hash="$(sha256sum "$source_path" | awk '{print $1}')"
  test "$source_hash" = "$commit_hash"
  sudo install -o root -g mpdeploy -m 0640 -- \
    "$source_path" "/srv/8west/apps/milepost/deploy/$name"
done

for name in migration_lib.sh remote_migrate.sh apply_tenant_provision_requests_migration.php; do
  source_hash="$(sha256sum "tools/deploy/$name" | awk '{print $1}')"
  live_path="/srv/8west/apps/milepost/deploy/$name"
  sudo test -f "$live_path"
  sudo test ! -L "$live_path"
  live_stat="$(sudo stat -c '%U:%G %a %F' "$live_path")"
  live_hash="$(sudo sha256sum "$live_path" | awk '{print $1}')"
  test "$live_stat" = "root:mpdeploy 640 regular file"
  test "$live_hash" = "$source_hash"
  printf '%s source_sha256=%s live_sha256=%s stat=%s\n' \
    "$name" "$source_hash" "$live_hash" "$live_stat"
done
```

Any failed `test`, owner/mode/type mismatch, or SHA-256 mismatch stops the release. Record the three
source/live hash pairs and `stat` results with the protected release evidence.

The workflow then requires the separate, target-bound phrase
`SYNCED MILEPOST TENANT PROVISIONING TOOLS FOR <expected_sha>`. This phrase does not apply the
migration; it prevents a release from reaching the old server runner, which cannot recognize the new
catalog entry. While the accepted production commit does not yet contain the fixed receipt-migration
path, the workflow also refuses `migration=none` (or any different migration), so the application
cannot land first. After the first successful guarded application release, later no-migration releases
are allowed because that accepted baseline proves this prerequisite was crossed through the guarded
path. The ordinary `APPLY MILEPOST TENANT PROVISIONING MIGRATION` phrase remains separately required
for apply mode. Release order is: sync and hash-check server tools; protected migration
audit; protected migration apply (with verified logical backup); portal deploy; post-deploy audit;
only then configure the dedicated secret and make a separate activation decision.

## Receiver

`POST /api/svc/tenant_provision.php` accepts exactly one JSON object with exactly three string keys:

```json
{"correlation_id":"ewid:tenant:42:g1","slug":"north-star","name":"North Star MSP"}
```

- `correlation_id`: 1-64 ASCII characters matching `[A-Za-z0-9][A-Za-z0-9._:-]*`. 8 West ID keeps
  one stable value for one tenant generation and retries the frozen payload after response loss.
- `slug`: exact lowercase Milepost tenant slug, 1-64 characters; `8west` and `internal` refuse.
- `name`: exact already-trimmed UTF-8 display name, 1-128 characters, with no control characters.

Extra keys, coercion, trimming, case normalization, and query strings refuse. The request body is
bounded to 4096 bytes.

## Dedicated authentication and replay boundary

This endpoint does not accept `service_secret`. Its independent `tenant_provisioning.secret` must be
a dedicated 64-hex value shared only with 8 West ID. The channel is usable only when literal
`tenant_provisioning.enabled=true`, the replay window is 30-900 seconds, and Milepost is already in
`pool` mode.

Headers:

```text
X-Milepost-Provisioning: <dedicated secret>
X-Milepost-Timestamp: <unix seconds>
X-Milepost-Nonce: <lowercase UUID v4>
X-Milepost-Sign: <lowercase hex HMAC-SHA256>
```

The HMAC input is the exact five-line byte string:

```text
POST
/api/svc/tenant_provision.php
<timestamp>
<nonce>
<sha256 of exact raw JSON body>
```

The existing global `service_nonces` table consumes the UUID after the signature passes. A repeated
nonce refuses even when the body is otherwise valid.

## Durable idempotency and responses

The additive `tenant_provision_requests` table permanently binds the producer correlation id to the
frozen request digest, registry tenant, slug, and original name. Its receipt insert, active tenant
insert, and bounded `tenant_create` audit marker share one transaction. Unique correlation, tenant,
and slug keys serialize concurrent retries.

MySQL commits `CREATE TABLE` even if the runner dies before it can write its final receipt. The
protected runner closes that narrow gap without adopting arbitrary tables: after the logical backup
verifies and before DDL, it writes a bounded `milepost-migration-intent-*.json` outside the
application root. A retry may create the final receipt without running SQL only when the live table
matches the compiled schema exactly, contains zero rows, the intent matches the exact migration
checksum and target commit, and the original backup still matches its recorded size and SHA-256.
Missing/tampered evidence, a non-empty table, or any schema drift refuses for manual review.

- `201`: tenant created; `outcome=created`.
- `200`: exact frozen retry and the same immutable slug is still active; `outcome=existing`.
- `400 {"ok":false,"error":"invalid_request"}`: body/field contract failure.
- `401 {"ok":false,"error":"unauthorized"}`: secret, timestamp, nonce, signature, or replay failure.
- `409 {"ok":false,"error":"provision_conflict"}`: correlation/payload mismatch, pre-existing slug,
  changed immutable lineage, or a suspended/closed tenant.
- `503 {"ok":false,"error":"unavailable"}`: disabled/malformed config, non-pool mode, missing
  migration, or an internal dependency failure.

Success is bounded and contains no numeric database id:

```json
{"ok":true,"outcome":"created","correlation_id":"ewid:tenant:42:g1","tenant":{"slug":"north-star","name":"North Star MSP","status":"active"}}
```

The success name is the original frozen receipt value. A later human display-name edit does not turn
an exact replay into a conflict. Provisioning never reactivates a suspended or closed tenant; billing
lifecycle automation requires a separate reviewed contract.

8 West ID may mark its Milepost provisioning state ACTIVE only after HTTP 200 or 201 and an exact
match of correlation id, slug, frozen name, and `status=active`. All other results remain retryable or
operator-visible according to the producer's bounded state machine.

## SSO operator roles

The tenant slug remains the signed `8west:tenant` join key. Milepost admits only roles it can enforce:

- `owner`, `admin`, `msp_owner`, `msp_admin` -> local `admin`
- `tech`, `msp_tech` -> local `tech`
- `msp_viewer`, `readonly`, and every `client_*` value -> deny

Milepost has no read-only local operator role, so `msp_viewer` fails closed rather than receiving
technician privileges. House role behavior is unchanged.

## Sole tenant-creation boundary

The signed service receiver is the only supported customer-tenant creation path. `tenants.php`
retains house-only lifecycle and recipient administration but has no create action or form, and the
former `tenancy.admission` one-slug config switch is retired. A durable automatic-provisioning
receipt makes an external tenant's admins eligible for `onboarding.php`; it does not grant or alter
tenant authority.

## First-login checklist

Automatically provisioned non-house admins resume a read-only, fact-derived checklist until the
first computer checks in. It reuses existing tenant-scoped product surfaces rather than storing a
parallel wizard state: first client -> deployment/enrollment key -> first `last_seen_at`, with an
optional team-management link back to 8 West ID. Refresh, logout, response retry, and a return visit
derive the same progress from current rows. Technicians, the house tenant, manually admitted tenants,
and completed tenants continue to the normal dashboard.

The Westy spotlight is a presentation layer over those same facts. It explains the existing Client,
Add Computers, installer, check-in, and dashboard controls; it never clicks, submits, installs, or
creates product data. Per-tenant/per-user tutorial state remembers only active, paused, skipped, or
completed presentation plus one versioned scene. A skipped guide leaves a dashboard reminder, can be
replayed, and cannot mark setup complete: only a real tenant-owned agent check-in does that. The four
Westy poses and Driver.js runtime are local, same-origin assets and do not depend on an AI provider.
They are intentionally separate from the suite-wide shared Westy chat layout loaded from
`westy.8westit.com/v1/`: a shared drag/resize/mobile-layout update cannot change tutorial facts,
advance onboarding, submit a form, or replace Milepost's local guide artwork. See
[`SHARED_WESTY_LAYOUT.md`](SHARED_WESTY_LAYOUT.md).
