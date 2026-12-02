# Agent automatic updates and persistent holds

This change supplies automatic update policy and durable device exceptions. It does not publish an agent release or activate production configuration. Publishing still requires the reviewed, signed package, trusted digest, supported platform, and release-owner approval. A portal code merge never selects a new agent version.

## Operator behavior

Open **Device details → Agent updates** on Linux/macOS, or **Device details → Advanced device details → Monitoring software version** on Windows. An active tenant administrator can **Hold updates** with an optional reason, or **Resume updates**. Other staff can see the status. The POST uses session authentication, CSRF, current role and tenant/device ownership, a policy revision, and transactional audit. A stale browser cannot overwrite a newer hold or resume decision. Reasons are escaped in the UI; audit records record that a reason exists rather than copying its text.

A hold persists across releases, process restarts, check-ins and re-enrollment of the same device identity. Selecting a release cannot override it. Resuming makes the device eligible under the current global and platform policy; it neither clears old work nor forces a reboot. A replacement device identity is a new device and needs its own exception if appropriate.

`agents.target_version` remains a consumed one-release Windows selection. A null/empty target commonly means an earlier update completed; it must never be interpreted as a hold. Consuming a target leaves `update_held`, the reason and the policy revision unchanged.

## Windows core rollout

A Windows computer joins the core track when it reports at least 1.28.0, advertises `modules_v1`,
and the operator sets a core target. Its device page shows that target. An administrator selecting
the release in canary mode selects that exact version. A heartbeat spends the selection once the
reported version reaches or exceeds it.

The core target must be newer and match the signed release catalog. Publish the MSI and both
module files before enabling offers. Agent 1.28.x needs an MSI strictly below 30,000,000 bytes.
Agent 1.29.0 and later accept one strictly below 60,000,000 bytes. A missing or empty module report,
a blocked folder, or a broken core publication withholds the update. A reported `failed` module
appears in the operator report and can retry. The agent verifies the required module pins before
installation. A running job defers both the offer and the download. Setup links still install
through v1, and an eligible installation can move to core on a later heartbeat.

From the portal application root, run `php cron/agent_update_report.php` or
`php cron/agent_update_report.php --json`. The report shows the two targets, rollout mode,
catalog pin prefixes, per-device eligibility and module errors. The `gate` field explains a
common refusal such as a hold. A common gate leaves `reason=null`. The core decision supplies
the reason when it runs. The offer calculation omits running jobs so operators can compare
publication eligibility between checks. Read `blocked` computer rows before enabling a rollout.
Run `php cron/installer_drift_check.php` to verify release bytes, including both module hashes.

For the first S4 deployment, copy the reviewed `portal/cron/agent_update_report.php` to a private
directory as `agent_update_report.php`. Run both captures as `eightwest-milepost` in that directory,
with both core keys absent. Before deployment, load the live portal libraries explicitly.

```sh
umask 077
/usr/bin/php ./agent_update_report.php --app-root=/srv/8west/apps/milepost/current > before.report &&
    awk '/^offer /' before.report > before.offers
```

After deployment, run the installed copy and compare the offer lines.

```sh
umask 077
/usr/bin/php /srv/8west/apps/milepost/current/cron/agent_update_report.php > after.report &&
    awk '/^offer /' after.report > after.offers &&
    diff -u before.offers after.offers
```

An older portal without module reporting prints one availability notice and still lists every
offer. The comparison should be empty for devices whose stored facts stayed the same.

Remove `agent_update.core_target_version` to stop core offers and restore the existing v1 decision
on the next request. Clear `agent_update.enabled` to stop all Windows offers and new downloads.
An installer that already reached the device may finish. Publication and comparison steps are in
the [S4 release procedure](design/AGENT_INSTALL_S4_PORTAL.md#7-release-steps-for-the-coordinator).

## Coverage and controls

| Platform | Automatic path | Eligibility and limits |
| --- | --- | --- |
| Windows | Enrollment/heartbeat MSI directive and authenticated download | Known Windows platform, complete policy storage, unheld, enabled publication, a higher target, verified release media, and no running job. Core adds the capability, module-report and package-size checks above. |
| Linux | Existing native `agent_update` job and signed Ed25519 manifest | Existing approved tenant/client pilot scope, `native_jobs_linux` and `native_update_linux`, supported installed version, published architecture packages, configured signing authority and no conflicting work. Existing 0.2.4 builds with the native update component can use this path. |
| macOS | Existing native `agent_update` job and signed Ed25519 manifest | Existing approved scope and `native_jobs_macos`/`native_update_macos`; the update capability requires 0.5.0+. Older 0.2.4 installations need a local bootstrap to 0.5.0 before they can self-update. |
| Mobile/unknown | None | No mobile updater or platform expansion is introduced. |

Configuration remains server-owned:

- `agent_update.enabled=false` stops Windows offers/downloads and automatic native admission. Native claim/download also refuse updates while disabled. An already downloaded/executing upgrade may finish.
- `agent_update.fleet_wide=true` enables automatic rollout for eligible unheld devices. The default when omitted, and in `config.sample.php`, is true. An existing explicit false is preserved and requires a deliberate activation change.
- `fleet_wide=false` retains exact-release Windows canaries and administrator-requested native upgrades. Holds still win. It pauses queued automatic native claims and downloads.
- Windows has separate v1 and core publications. The v1 track uses `agent_update.target_version` and the existing package-catalog pin or single-template pins. The core track uses `agent_update.core_target_version` and `installer_delivery.core_catalog_sha256`.
- Native publication remains `native_agent_management.releases[platform][architecture]`, its Ed25519 authority, and the existing explicit `pilot_customers`. Automatic policy does not widen pilot membership or local helper permissions. All published architectures for one platform must name the same version.

An offline Windows device receives the current eligible target when it reconnects. Newly enrolled Windows devices use the same locked resolver. Native admission starts on the first heartbeat that establishes supported capabilities; it reads the committed device row, not stale pre-heartbeat capability data. Versions equal to or above the target receive no update, including private Windows builds newer than the public target.

## Native receipt and concurrency model

`agent_auto_updates` contains an explicit system-owned receipt, separate from administrator-owned `native_job_requests`. The receipt binds tenant, customer, device, platform, version, canonical release fingerprint, payload digest and job. The fingerprint covers every published architecture's manifest, including version, package version where applicable, SHA-256, size and source commit. Unknown architectures, inconsistent versions, invalid metadata, altered package bytes or unavailable/mismatched signing authority fail closed before new work is created.

Admission locks the active tenant then the current authenticated device. Receipt insertion, the existing `mp_job_insert` dispatcher, job binding and audit commit together. The unique tenant/device/platform/version key and device lock prevent duplicate heartbeats from creating duplicate jobs. A failed transaction leaves neither an orphan job nor a receipt. No administrator account is manufactured or impersonated.

Claim takes the existing tenant/device/job locks and rechecks customer ownership, current policy, capability, release identity and running work. A hold or paused automatic policy defers an unclaimed update without canceling it; the candidate scan can still deliver unrelated diagnostics. Downloads require current bearer ownership, an unheld device and an exact current running native update authority. A later hold blocks new manifest/artifact handoffs. It cannot undo an installer already downloaded or executing. Results for valid in-flight work remain accepted while held.

If a device reconnects after a newer release appears, only a system job with `status=queued` and `picked_at IS NULL` may be rebound. That state cannot have received native download authority, which requires `running`. The original receipt retains its target and digest, records `superseded_at`, `superseded_job_id` and `superseded_by`, and a new unique release receipt binds the same unclaimed job in the same transaction. An audit records the transition. Manual, claimed, running, failed and uncertain work is never retargeted or replayed. A claim that wins the lock race preserves the original binding and defers the newer publication.

## Failure and operator recovery

The corrected Windows MSI requests graceful exit before file costing and files-in-use validation.
Both the customer installer and the endpoint updater use that MSI. The checked immediate entry uses
the actual caller's existing authority; it does not assume SYSTEM. Equipped Companion
versions consume a protected process-specific shutdown event and run their existing exit cleanup.
An already-running legacy version uses its existing **Exit companion** tray action through an exact
same-user UI Automation helper. The installer checks the retained process, executable path, creation
time, user, logon and session; it does not terminate Companion or replay interrupted work.

An exact ordinary caller can invoke its own legacy tray Exit. A caller already running as SYSTEM can
deliver the existing user helper with the retained target token. An elevated administrator requires
actual administrator membership and successful Windows process creation; its fallback is limited to
the same session and never runs after any child has been created. No credentials, privilege/session
changes, copied stage or scheduled SYSTEM task are added inside MSI. The target must be able to
read/execute the fixed, hash-bound helper image already extracted by MSI. A genuine access or actor
failure stops the installer rather than claiming closure. The existing deferred SYSTEM close remains
as a transactional rescan before old-product removal.

The early close attempt shares one absolute monotonic deadline of at most 45 seconds across helpers.
An inaccessible user shell, identity mismatch, helper failure or unconfirmed exit fails the MSI at
`CloseCompanionBeforeCost`; the retained transactional close can fail at `CloseCompanionBeforeMaintenance`, before old-product
removal and service/file changes. Companion instances already closed during a failed attempt stay closed;
reopen through **Milepost - Westy** in Start or the next logon. Existing update holds, job gates, result
tracking and retry backoff remain. A close failure does not block other authorized Westy work.

The Windows self-updater records the numeric MSI result for the actual target and attempt time in
`C:\ProgramData\8WestIT\Agent\UpdateResults`. A protected per-attempt receipt is published only after
msiexec returns. Exit 0 means Windows Installer completed; 3010 means a restart is required; other
codes mean the MSI failed. Missing, malformed or untrusted receipts remain unknown. The next update
check reports the prior attempt's result, even if a newer directive arrives. Result storage failure does
not deny another authorized update, and older receipts are preserved.

These receipts do not prove the loaded Companion was replaced or restarted. Its reported running
assembly version and the installed file version remain separate facts. The reported laptop still
showing 0.1.16 after a published 0.1.17 update remains a failed/unproven installation result; published
package bytes alone do not establish its cause.

The pre-cost correction is source work and is not part of the previously published 1.26.21 package.
Actual MSI caller contexts, legacy delivery/image access and laptop replacement remain unproven.

This source change is not included in the previously published 1.26.20 / Companion 0.1.16 evidence.
Unsigned builds, hosted compile-only MSI fixtures and owned Windows source fixtures establish compilation,
emitted order/provenance and the reported source behavior. The new fixture's actual SYSTEM delivery,
close-failure retention, later rollback/nested uninstall and signed installed legacy-to-new update remain
**Not performed / Not tested** for Frankie's post-release installation acceptance under the current release
plan. Existing cross-architecture rollback, signing, provenance and normal CI gates remain unchanged.

The device's update section displays the latest automatic request and job status. `queued` means waiting for an allowed claim, `running` means handed to the endpoint, and `done`/`error` describe the endpoint result. Confirm the newly reported agent version before calling an update complete. An `expired` job that was picked up can represent uncertain execution and blocks further automatic admission on that device.

There is no automatic retry of a failed or uncertain request for the same version. An administrator must inspect Activity and the actual endpoint, resolve the cause and, only when execution is understood, use the existing explicit native **Upgrade Milepost agent** operation. Do not reset statuses, delete receipts, clear an old running job or invent a second job to force progress. A newer signed version can proceed after prior work is safely terminal; unknown execution still needs review.

Missing hold columns fail closed for update decisions and show a migration message. Missing automatic receipt storage stops native automatic updates and shows tracking unavailable. Enrollment, heartbeat presence, diagnostics and unrelated Westy work remain available. No update-policy migration failure is permission to remove a hold.

## Deployment, intentional exceptions and activation

The integration/release owner executes this sequence with the normal deploy script (`bash deploy/deploy.sh`, see [deploy/README.md](../deploy/README.md)). Source workers must not run it against production without the assigned window.

1. Refresh production identity, config digest, running source, active jobs, signed installer digests, current publication and ownership. Preserve a verified source/config/database backup and rollback. Reconcile all intervening source/schema changes.
2. Pause update dispatch (`enabled=false`) during the controlled change, preserving the exact former configuration. This is a release-owner configuration change, not an application write. Do not publish an unaccepted private build.
3. Ship the migration with the reviewed portal source: `bash deploy/deploy.sh --migrate portal/db/migrations/2026-10-07_agent_update_policy.sql`. The script dumps the database into its backup folder, applies the plain SQL, then installs the code.
4. The additive migration adds four agent fields and the automatic receipt table; it does not change targets, jobs, enrollment identities or global configuration. If it stops part-way, keep dispatch paused and obtain reviewed recovery; do not rerun arbitrary SQL or drop columns containing policy decisions.
5. Seed only the owner's documented intentional exceptions before activation. Use the root-only `tools/deploy/seed_agent_update_hold.php` with the deployed portal root, fresh expected config SHA-256, tenant ID, device ID, exact hostname, current revision and reason. Default is dry run; `--apply` performs the verified mutation and its audit together. The helper refuses active automatic rollout and preserves an existing hold. It never modifies jobs or release targets. The private release handoff identifies the actual intentional exception; customer identity is not embedded in this migration.
6. Independently verify the held device, reason, policy revision and audit. Verify its unresolved jobs and target are unchanged. Review other intended exceptions individually; never seed all null targets.
7. Restore `enabled=true` and explicitly set `fleet_wide=true` only after the complete schema, intentional holds and current signed publication pass review. Retain the currently approved public target and artifact pins. Check native scope/capability and publication before predicting which devices will update. A privately staged build remains unpublished until separately accepted.
8. Verify actual enrollment/heartbeat responses, native admission/claim receipts, held-device refusals, unchanged signed artifacts and healthy normal application paths. Observe reported versions; offline devices remain pending until they check in. Record the actual source/config/release identities and release the owned locks.

Example seed invocation shape (substitute verified private handoff values; no credentials belong on this command):

```sh
sudo php tools/deploy/seed_agent_update_hold.php \
  --portal-root /srv/8west/apps/milepost/current \
  --expect-config-sha256 VERIFIED_CONFIG_SHA256 \
  --tenant-id TENANT_ID --agent-id DEVICE_ID --hostname EXACT_HOSTNAME \
  --revision CURRENT_REVISION --reason 'Owner requested this device remain pending'
# Review the dry-run result, then repeat the same verified arguments with --apply.
```

Rollback: stop update dispatch first. Restore verified prior source/config only while `enabled=false`; older source does not enforce the new hold fields. Keep the additive fields, receipts, audits and intentional holds. Do not reverse the migration or replay jobs. A full database restore requires its own impact review because later application writes may exist. An interrupted migration stays paused until its state is reconciled against the database dump taken before it. Rehearse recovery on a disposable database, not customer data.

## Validation

`portal/tests/agent_update_policy_mysql_test.php` runs actual enrollment/heartbeat/control endpoints and shared native code against an explicitly opted-in disposable MySQL database. It covers persistence, consumed selections, default new-device behavior, role/tenant/CSRF checks, publication trust, no downgrade, busy work, native capability floors, immutable retarget lineage, concurrent admission/hold/claim races and transaction rollback. Existing installer trust, native operations and endpoint safety suites remain required. The test is part of the full CI MySQL job. Container tests run on Coastline under the shared heavy-test flock, with isolated task containers/database and cleanup afterward.
