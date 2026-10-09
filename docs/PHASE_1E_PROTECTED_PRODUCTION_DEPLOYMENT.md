# Phase 1E — Protected GitHub Production Deployment

The [October 9 migration-tooling corrections](deployment/MIGRATION_TOOLING_2026_10_09.md)
describe generated-expression certification and the older jobs-ENUM applier's
pre-ALTER compatibility check. They do not apply a migration; the unchanged shell
wrapper's before-backup behavior remains a separate open item.

## Fixed Westy 1.26.13 backend recipe

`.github/workflows/deploy-westy-12613-backend.yml` is a manual, current-main-controlled
recipe for the reviewed selected backend cut. It does not establish that the cut is
deployed or that private native signing or installation has occurred. The general
`deploy-production.yml` workflow and all its executable gates remain unchanged.

| Direction | Required current backend | Target backend | Baseline / changed / deleted files |
|---|---|---|---|
| Forward | `cc25a818ba03312d7dd0880b247db24904cf0d1f` | `f068406c6e6f07df85d89f073384eee8e31776ea` | 445 / 13 / 0 |
| Rollback | `f068406c6e6f07df85d89f073384eee8e31776ea` | `cc25a818ba03312d7dd0880b247db24904cf0d1f` | 449 / 9 / 4 |

The workflow accepts only `expected_main_sha`, the fixed direction, `audit` or
`deploy` (default `audit`), and the existing deployment confirmation. It accepts no
candidate ref, arbitrary path, migration, adoption, recovery or remote command.
The controller SHA must be the run's `github.sha` and the authenticated current
main tip, with the latest completed push CI successful. The fixed artifact's
target is checked independently; it is never substituted for that controller SHA.

Both jobs use pinned checkouts with no persisted credentials. They execute the
release tools and source checker from the trusted main checkout. Before building,
and again in the protected job before SSH setup, the workflow checks the actual
clean `f068406c6e6f07df85d89f073384eee8e31776ea` candidate with the existing full
source inventory, ancestry, blob/mode and canonical archive checks. The reviewed
Safeharbor binding must remain `d35c657a185e06d54d1012b87fe4fff8f0284a40`.
This uses only the source-checking functions; private signing admission and its
four authorization fields do not grant backend deployment permission. A later
change to the trusted source policy closes this recipe until it is reviewed again.
Actual Safeharbor runtime verification remains its release owner's responsibility.

The unchanged builder reads fixed Git objects and emits only the reviewed portal
delta. `tools/deploy/verify_westy_12613_backend.sh` checks both tuples against
literal SHA-256 pins for all three manifests, exact counts, strict metadata, the
complete regular-file payload, byte hashes and sizes, and approved Git modes.
Archive permissions are neutralized during safe capped extraction; the unchanged
receiver applies the pinned manifest modes. Only the same-run archive and detached
checksum pass between jobs. Each new build records its actual creation time and
archive hash; historical local archive hashes are not reused as a new run's receipt.

The protected job repeats the current-main/latest-CI gate, source proof, artifact
checks and existing `DEPLOY MILEPOST PRODUCTION` confirmation before writing SSH
secrets. It uses the same `milepost-production` environment, branch restriction,
read-only token, pinned host keys, shared `milepost-production-deployment` concurrency
group and fixed `milepost-audit`/`milepost-deploy` receiver. The current private
repository plan has no required-reviewer environment protection; do not describe
this as an independent human approval gate.

The release owner must first retain a successful read-only audit for the chosen
direction and current controller, review its actual run artifact, and establish
a fresh safe window with the app owners. Source CI and a momentary idle preflight
are not a production window. Forward order is verified Safeharbor `d35c657`
consumer, then Milepost `f068406` producer, then separately authorized private
signing/delivery and Frankie's installation. Reverse order is Milepost `cc25a81`
before Safeharbor `e50ad51`. Preserve unknown job results; do not clear or replay
job 4446 to create a window.

Existing receiver controls still require the complete expected runtime baseline,
unchanged protected configuration, deployment and pilot locks, PHP lint, atomic
file/state handling, graceful Apache reload, HTTPS health and rollback evidence.
An abort restores files/state; if reload already occurred, that restoration alone
does not prove the restored PHP runtime is active. The release owner must perform
the established approved reload/health recovery. This source recipe authorizes no
extra backup, schema change, provider call, scheduler mutation, device action or
fleet release.

> **Standing safe-deployment authorization (Frankie, 2026-09-09).** The assistant may merge and
> dispatch safe releases within the requested scope without another approval prompt, following
> the [current workflow rules](../CLAUDE.md#workflow-and-approval-gates). Required tests and exact-main
> CI, live host/revision verification, the read-only audit, backup/rollback, protected deployment
> and acceptance remain mandatory. High-risk exceptions still need explicit approval. This changes
> the conversational approval rule, not the workflow triggers or technical deployment protections.

> **⚠️ EC2 retargeting (Phase 1E.2, 2026-07-17).** Production migrated from HostGator to **AWS EC2** on
> 2026-07-17. The protected deployment **tooling has been retargeted** to the EC2 layout (application root
> `/srv/8west/apps/milepost/current`; Apache DocumentRoot `…/current/public`; deploy state/backups under
> `/srv/8west/apps/milepost/deploy-state/`) and a state-only first-EC2 **adopt** mode was added. **The
> receiver is installed, EC2 adoption is complete, and protected audit/deploy runs now maintain the accepted
> production baseline recorded below.** This document's design, gates, and invariants are unchanged by the move;
> the HostGator specifics below are **historical**. See
> [`PHASE_1E2_EC2_REBASELINE_AND_DEPLOY_RETARGET.md`](PHASE_1E2_EC2_REBASELINE_AND_DEPLOY_RETARGET.md) for the
> EC2 design, paths, adopt procedure, and Prompt-2 plan.

**Status: IMPLEMENTED, CONFIGURED, and used for controlled production deployments on EC2.** The GitHub
environment, secrets, SSH key, and EC2 receiver are configured; the earlier HostGator receiver and releases
below are retained as historical evidence:

> **First controlled bootstrap (historical).** GitHub Actions run **`29347326080`** deployed and
> post-release-verified accepted production SHA **`596a2906447de0b465c7e665d7930adce124a591`** (historical
> bootstrap baseline **`5432d572232aef300be20e2a9beeb84886e4b08e`**). This is **historical evidence only**;
> it is **no longer** the current expected production state.

> **Prior release (historical).** The combined Sprint 2.2 + Phase 4A.2 release advanced production to
> **`f89a31e944fc1a3a58f3990fbef3f2d3da68875b`** (push CI run **`29389948848`**, production audit run
> **`29390078385`**, production deployment run **`29390192045`**). This is **historical release evidence
> only**; it is **no longer** the current expected production state.

> **Historical release evidence.** The Phase 4A.3 release advanced production to
> **`28b7b8cdb2ee31ebdc2ace21940aab5fbfbb35d3`** (PR #15 merge commit) — merge push CI run
> **`29446616605`**, read-only production audit run **`29447507663`**, protected deployment run
> **`29447870277`**; `config.php` unchanged, no rollback. The Phase 4A.4 release then advanced production to
> **`8888f50278d4a34349461f98b6064630d430965f`**. **Both are historical**; neither is the current expected
> production state.
>
> The runtime-consolidation release then advanced production to `28b8d537fa7ef8e2f2a813b980ce34b7cb27bf15`
> (deploy run `29564956411`, post-deploy audit `29565382559` `AUDIT OK`), which also became the recorded EC2
> adoption baseline; the July 18 EC2 deploys advanced it through `e053b2ffad87b85533d0e98aebc948c2f91b92f6`
> and `710f8e941fb7eaf6c17462473b5309857994b195` to `d0055d78fa6ddc289d566c49fa1618efb2278c8f`. **All of
> those are historical.**
>
> The Phase 1.6.2 release then advanced production to `b0a92ef3ed6aee32b7d364f2a9d07f63b420e62e`
> (audit `29668745094`, deploy `29669043091`, 2026-07-19) — now **historical**.
>
> The velocity-sprint batch then advanced production to `bc6ea86676647a8b90ce5821869c77c9a028331d`
> (audit `29670670450`, deploy `29670761906`, 2026-07-19) — now **historical**.
>
> The round-2 batch then advanced production to `80fd44a734af89aea342e0288ff4ce480dfb6243`
> (audit `29671978944`, deploy `29672207085`, 2026-07-19) — now **historical**.
>
> The round-3 batch then advanced production to `caf7e2690b7997ab533115a14c459364d69301a0`
> (audit `29672962497`, deploy `29673257557`, 2026-07-19) — now **historical**.
>
> The round-4 batch then advanced production to `0754efea83cea2ef6379ebff66767f9818508cc8`
> (audit `29674381322`, deploy `29674442850`, 2026-07-19) — now **historical**.
>
> The round-5 batch (PRs #61–#62) advanced production to `bbe11e94e0f9eebb1ae8d3124bad2814a1f8474e`
> (audit `29674923922`, deploy `29675015671`, 2026-07-19) — now **historical**.
>
> The round-6 batch (PRs #69, #71, #72) advanced production to `f0fe9c72a2f92dec8fb66fdde6286e653eab1b54`
> (audit `29682917232`, deploy `29682970968`, 2026-07-19) — now **historical**.
>
> The round-7 batch (PR #77) advanced production to `6af5fa78c18413ecd6eab47bd41183c874d8cb58`
> (audit `29684988732`, deploy `29685039640`, 2026-07-19) — now **historical**.
>
> The round-8 release (PR #81 — Phase 2.3 slices 2–3, both DEFAULT-OFF) advanced production to
> `301ede2c3bff987d42e56bc52d73d4bda12be371` (audit `29707954742`, deploy `29707979369`,
> 2026-07-19) — now **historical**.
>
> The round-9 release (PR #83 — Phase 2.4 slice 3: acknowledge from the NOC board, delegating to the
> existing reviewed `alerts_action.php`; plus the v1.0-proposal row refresh) advanced production to
> `8405e8e04249387f2e9ef9d278724b49a4a071cf` (audit `29710507296`, deploy `29712705909`, 2026-07-20;
> two earlier dispatches for the same SHA, `29709029723` and `29709098613`, failed **CLOSED** at the
> validate gate during a GitHub API partial outage — live evidence the gate refuses when it cannot
> verify the main tip + green-CI preconditions; this SHA is also the v1.0-acceptance production
> code) — now **historical**.
>
> The round-10 release (PR #101 — Script Library v1.1 built-in catalog; and PR #100 — privacy-safe
> sanitized pageview analytics) advanced production to `e6a08ee6f07cdb22dda5affb4a40a071443fe4c2`
> (audit `29794041958`, deploy `29794071798`, 2026-07-21) — now **historical**.
>
> The round-11 release (PR #103 — typed, self-diagnosing catalog-import errors; the sticky import action
> bar; and `docs/UX_SWEEP_BACKLOG.md`) advanced production to `632aaa7c03fe1b1d2d6cfd83bd776294e2cf53f6`
> (audit `29795855282`, deploy `29796076963`, 2026-07-21). **Separately the same day** (not via this
> workflow, whose pinned migration list still knows only `phase4a4_approval_table`): the additive
> `2026-07-04_phase4_ai_scripting.sql` migration was applied to the production database, founder-authorized
> and founder-executed after a verified full backup (`db-migration-2026-07-04-ai-scripting-20260721T022340Z`
> under the deploy-state backups) and verified read-only afterwards — recorded in the roadmap's Phase 1E
> row. Round-11 is now **historical**.
>
> The round-12 release (PR #107 — multi-provider AI Automation Assistant, dark behind DEFAULT-OFF
> `ai.enabled`) advanced production to `574c331a923cd3651cbce56f032dda7d35811867` (audit `29799770056`
> `AUDIT OK` against `632aaa7c…`, deploy `29799804879` `DEPLOY OK`) and is now **historical**, as is the
> round-13 release `a8e41d86ca66bd4245e31a1c77a73ffaad005a97` (PR #116 — hosted macOS one-liner installer,
> dark behind DEFAULT-OFF `mac_agent.enabled`; audit `29818000583` `AUDIT OK` against `574c331a…`, deploy
> `29818629122` `DEPLOY OK`, 2026-07-21), and the round-14 release
> `817143f559f22d627b7b7a17c6df7cdde46830b1` (PR #117 — macOS double-enroll fix: the installers run `-once`
> (persisting the agent identity) BEFORE `launchctl bootstrap`, guard-pinned in
> `tests/repo/mac_install.test.js`; deploy `29822213134` `DEPLOY OK`, 2026-07-21; separately the same day,
> founder-executed via SSH: the Mac agent binaries were staged in `…/current/installers/mac/` — outside the
> deployable tree and the DocumentRoot — and `mac_agent.enabled` was flipped ON in production `config.php`
> with a timestamped backup + lint — operational/config changes recorded in the roadmap, not repo
> deployments).
>
> The round-15 release `b6e665220c972ac047a3517fa3e6e188349a42b9` (PR #126 — UX sweep: resizable sidebar,
> script-library List/Details/Grid views, AI-picker restyle, shared `.mp-sticky-actions` bars;
> presentation-only, `MP_ASSET_VER` → `20260721a`; deploy `29874695917` `DEPLOY OK`, 2026-07-21) is now
> **historical**.
>
> The round-16 release `bd8e78f9b61084292657e928744e100226f52b69` (PR #128 — outbound-email verify path,
> `email_test.php`; deploy `29877646122` `DEPLOY OK`, 2026-07-21, after the fail-closed gate correctly
> REFUSED a truncated-SHA dispatch, run `29877328570`) and the round-17 release
> `9ca9124270c74e56393f093c418acd2e46db6d25` (PR #130 — mailer errors carry the full SMTP response text;
> deploy `29883791263` `DEPLOY OK`, 2026-07-22) are now **historical**.
>
> The round-18 release `b65eeb3c8d4108cec26de850b1e662757eaa61ee` (PR #131 — Microsoft Graph mail
> delivery; deploy `29884567878` `DEPLOY OK`, 2026-07-22; `alerts.graph` credentials then added via the
> staged fail-closed script and outbound email verified from `/email_test.php`) is now **historical**.
>
> The round-19 release `fef19dbf99b32fa60215db64a972e2bdd4dfb853` (PRs #133 + #134 + #135 — 72-hour
> offline-alert window; Mac-only device dashboard with the Windows actions refused server-side;
> self-service forgot-password with stateless single-use tokens; deploy `29886689009` `DEPLOY OK`,
> 2026-07-22; a duplicate dispatch `29886813115` correctly REFUSED by the state gate; the
> `2026-07-22_user_email.sql` migration applied founder-executed after a users-table backup and the
> reset flow verified end-to-end) is now **historical**.
>
> The round-20 batch
> (PRs #137–#141 — security-hardening batch (self-update trust anchor, RBAC, security headers, svc
> query-signing); LAN discovery + Wake-on-LAN with agent 1.7.0; the WoL device-page follow-up; LAN
> push-deploy with agent 1.8.0; and the sticky canary-opt-in incident fix) advanced production to
> accepted SHA **`ec861b49e67b4f5515344a9c476dbc56156f882a`** — founder-dispatched protected deployment
> runs **`29915320558`**, **`29925366553`**, **`29936650352`**, **`29942402897`**, and **`29944156779`**
> (all `DEPLOY OK`, 2026-07-22), each preceded by a read-only `AUDIT OK` (`29915244801`, `29925078807`,
> `29936519899`, `29942337462`, `29944105590`). `config.php` was untouched by the workflow, no workflow
> migration was selected, and no rollback occurred. (Separately the same day, founder-executed via SSH
> with mysqldump backups of the jobs table: the `2026-07-23_lan_discovery.sql` and
> `2026-07-23_lan_deploy.sql` additive migrations were applied and verified; the 1.7.0 and 1.8.0
> template MSIs were hand-placed and SHA-256-verified byte-identical; `config.php` was edited by staged
> lint-checked scripts for the agent_update targets/pins and the LAN gates; and the four stale
> canary-opt-in flags behind the incident were cleared — all satisfied.) The round-20 batch is now
> **historical**, as are the two 2026-07-22 evening releases that followed it —
> `2b9a5531c8fcd0fa655ae7abc4f271409ac52ddd` (PRs #142 + #144 — 8 West ID SSO + config fix; deploy backup
> `20260722T192833Z`) and `973bc1d799ea365b6b378101d446503bfb40e866` (PR #145 — suite settings sync: theme +
> avatar follow the 8 West ID token claims; deploy backup `20260722T201811Z`), recorded 2026-07-27 from the
> receiver's deploy-state evidence.
>
> The Phase 4A.7–4A.9 release `8a5a4fab73d7404dd9feb50167b376aaf38877e6` (PR #146; deployed 2026-07-27,
> deploy backup `20260728T015051Z`, migration `phase4a8_assistant_enum` receipt `20260728T015047Z`) is now
> **historical**, as are the 2026-08-02 suite-SSO full-tree release
> `0790a7788fbe5dc0ad5250d59959e7daf61317f5` (run `30768137552`, backup `20260802T213332Z`) and the
> 2026-08-05 6.1b b1-chain release `604f56a1970d93d8c0dfd0119a20ae2c9e016774` (audit `30989320194`
> `AUDIT OK`; deploy `30989450823` `DEPLOY OK`; backup `20260805T083306Z`).
>
> **Current accepted production (verified from the receiver's canonical state marker).**
> `1cb227bfe009abbb4dbbb3613d52ccdd5c50d9f3` is live as of September 25, 09:59 UTC.
> Exact-main CI `36120264116` passed on attempt 2 after one Windows assertion timing failure
> on attempt 1; protected pre-audit `36121256179`, additive account-sites migration and
> deployment `36121401928`, and zero-delta post-audit `36121612447` passed. The prior
> production revision was `144ee6666a936eb1a88459ba3ef7b5eff495fcd0`.
> [Release and rollback evidence](deployment/UNIFI_ACCOUNT_SITES_RELEASE_2026_09_25.md).
> **Next `expected_current_sha=1cb227bfe009abbb4dbbb3613d52ccdd5c50d9f3`**, after fresh verification.
>
> Historical Linux command release: `ccc8f72c1372afb0607b9a3b992912cfd52371a1`
> shipped September 24, 16:42 UTC (PR #539).
> Exact-main CI `36027944020`, pre-audit `36029022584`, deployment `36029119419` and post-audit
> `36029248110` passed. Linux 0.2.2-1 packages and signatures are verified for both architectures.
> Real command job 6676 passed; signed upgrade job 6683 advanced Coastline from 0.2.0 to 0.2.2,
> preserved agent 17's identity and returned exit 0 after authenticated restart/helper reload.
> The temporary repair override is retired; packaged helper startup is verified without drop-ins.
> Mac files and trust are preserved. No migration ran; only Linux release/installer configuration changed.
> [Release and recovery evidence](deployment/LINUX_COMMAND_CAPABILITY_FIX_2026_09_24.md).
>
> The previous helper/trend release `b5f429e5ca7b9b7f88401f21283801c001d49520` (PR #535),
> exact-main CI `36003837093`, pre-audit `36004850277`, deployment `36004975502` and post-audit
> `36005121775` are historical. [Prior evidence](deployment/LINUX_HELPER_STARTUP_FIX_2026_09_24.md).
>
> **Previous accepted production — historical:**
> `0b73c9e33008b7a5f1bb3b84c404ed9ff7efcc1d` was live as of September 24, 12:48 UTC (PR #536),
> including customer enrollment evidence, monitoring inputs and guarded repair coverage from PR #533.
> Exact-main CI `36000619263`, pre-audit `36001225352`, deployment `36001359012` and
> post-audit `36001509928` passed. The initial PR #533 release was
> `38c736ee759b26f493dc95d79b7361bee8d7a87d` (deployment `35999592502`). Neither release changed
> configuration or ran a migration. Signed-in customer/setup reads passed; new repair flags remain off.
> [Release evidence, operational limits and recovery](CUSTOMER_OPERATIONS_2026_09_24.md).
>
> **Previous accepted production — historical:**
> `951983db7d392d3f54dc587b6553aa9da2adfd56` was deployed on September 24, 11:44 UTC (PR #532).
> Exact-main CI `35993371382`, pre-audit `35994474608`, Android migration-only `35994574643`, native
> migration/deployment `35994689064`, and post-audit `35994849306` passed. Both schemas are exact S2
> with no drift. Linux 0.2.0-1 and Mac 0.5.0 artifacts are published for both architectures; the live PHP
> identity verified all four Ed25519 manifests. Native scope is exactly tenant 1/client 2.
> The first Linux/Mac local upgrades, installed operations/recovery, fresh signed-in browser checks,
> and Android provider/device acceptance remain pending.
> [Release, installation, acceptance limits and recovery](deployment/NATIVE_DEVICE_OPERATIONS_2026_09_24.md).
>
> **Previous accepted production — historical:**
> `a38f1d80e5e2ea4260eb3a285d6eafa24d6378d7` was deployed on September 24 UTC (PR #529). Exact-main CI
> `35964248344`, pre-audit `35964917206`, protected migration/deployment `35965099075`, and post-audit
> `35965694105` passed. Linux delivery is enabled with both pinned packages; Mac 0.4.0 artifacts are published.
> Android's exact schema and Google credential authentication passed; enterprise/device acceptance is pending.
> [Release, acceptance limits and recovery](deployment/DEVICE_AGENTS_RELEASE_2026_09_24.md).
>
> **Previous accepted production — historical:**
> `a06988d38871442f3633d0d7cd90ff9d6c72f7d3` was deployed on September 24 UTC (PR #525). Exact-main CI
> `35952560862`, protected audit `35952986068` and deployment `35953079351` passed.
> Managed clients and per-MSP integrations remain enabled.
> [Acceptance and recovery](../docs/SUITE_INTEGRATION_ACTIVATION_2026_09_23.md).
>
> **Previous accepted production — historical:**
> `d774a4e2e7d68557c4a8ba112983a68dae032b43` is live as of 2026-09-23 UTC (PRs #517 and #518).
> Exact-main CI `35833376379`, pre-audit `35834370687`, protected deployment `35834488414`
> and post-audit `35834588751` passed. The additive Ignore ledger is exact, and the release adds
> Ignore/Restore, Bitdefender customer/package creation and atomic client/setup-key deletion.
> Frankie owns hands-on acceptance; no live test company/package, Ignore decision or client deletion ran.
> [Release and rollback evidence](deployment/ATTENTION_BITDEFENDER_CREATION_RELEASE_2026_09_23.md).
> The former expected revision `d774a4e2e7d68557c4a8ba112983a68dae032b43` is superseded by the current marker above.
>
> The prior `4fc7212fa0782228fdd910c9f2b8724c943effb2` Central foundation is historical.
> The earlier `a0fe25cf74b0f44cb2ef85c93b69ec35473127c5` was the 2026-09-22 federation release (PR #514).
> Exact-main CI `35674713077`, pre-audit `35676177161` and protected deployment
> `35676767037` passed. Live Anthropic federation returned a structured READY;
> no migration or endpoint action ran. Signed-in acceptance awaits fresh MFA.
> [Release and rollback evidence](anthropic-federation-release-2026-09-22.md).
>
> Historical internal pilot: `f17c5b0dd23dcde6c28d6f3b2b12081fdfdb5c04`, PR #505, CI `34822947967`,
> pre-audit `34830011796`, deploy `34830200158`, final audit `34831690179`.
> Its [original record](WESTY_INTERNAL_PILOT_RELEASE_2026_09_14.md) remains historical.
>
> The prior `db272dde6bc2009613469660f49b732db2ffd67e` is historical
> (admin/tech Bitdefender operational closeout, PR #503). Its exact-main CI `34810464984`,
> pre-audit `34811019612`, deployment `34811169114` and post-audit `34811246343` passed.
> No migration, configuration, credential or agent change occurred. Retained rollback backup:
> `/srv/8west/apps/milepost/deploy-state/backups/milepost-backup-20260914T055222Z-db272dde6bc2009613469660f49b732db2ffd67e.z2BTRG`.
> Signed-in acceptance and fresh provider reads confirm RPM-STEPH remains licensed/current,
> with applied policy, active AV/EDR and no new installation job. See
> [the operational release record](BITDEFENDER_OPERATIONS.md).
>
> The prior mapping/report release `144acd2a25daf33f0862921ec4d5fe6f9d0cbf3e` is historical:
> exact-main CI `34807341950`, pre-audit `34807495753`, deploy `34807562435`, post-audit
> `34807618432`. Its original backup and acceptance remain in
> [mapping acceptance](BITDEFENDER_CLIENT_MAPPING_UX.md).
>
> The initial mapping release `b6d16890b2eee52aa429cfa59be7337a524fbc32` and earlier client installation
> portal `13be3e172ce85a892cf19f5132707792b4d79d35` are historical. Their production workflows and
> backups remain in [mapping acceptance](BITDEFENDER_CLIENT_MAPPING_UX.md) and
> [client deployment](BITDEFENDER_CUSTOMER_DEPLOYMENT.md).
>
> The preceding client connection pilot `be4cd7170f361903afc8e454bda053b465744af9` and workspace
> release `c9278787c83aeb584a52b8bef9089a382e2b2ea6` are historical; their acceptance remains in
> [client connections](BITDEFENDER_CLIENT_CONNECTIONS.md) and [workspace implementation](BITDEFENDER_WORKSPACE_IMPLEMENTATION.md).
>
> **Earlier accepted production, historical:** `f328e20c6a698e619f6b062eec10f71c81b128b9` was accepted on 2026-09-13 UTC
> (8 West ID identity release, PR #489: protected audit `34762877593` `AUDIT OK` against the previous
> baseline, deployment `34762921089` `DEPLOY OK`, post-deploy audit `34762966346` `AUDIT OK`; backup
> `/srv/8west/apps/milepost/deploy-state/backups/milepost-backup-20260913T143211Z-f328e20c6a698e619f6b062eec10f71c81b128b9.sWLRxg`;
> `migration=none`). Read-only verification: the served Content-Security-Policy carries
> `img-src 'self' data: https://id.8westit.com`, the vendored package files still match their
> manifest, the login page and the root redirect behave normally.
>
> **Previous accepted production, now historical:** `bb6670ffb44fe4ec9d2b9c03b31bb165b617658a`
> was the accepted live portal state earlier on 2026-09-13 UTC (suite placement release, PR #478 /
> w365 0.2.0: protected audit `34746474107`, deployment `34746530050`, post-deploy audit
> `34746580090`; backup
> `/srv/8west/apps/milepost/deploy-state/backups/milepost-backup-20260913T075917Z-bb6670ffb44fe4ec9d2b9c03b31bb165b617658a.gYf3my`).
>
> **Earlier accepted production, historical:** `1e688acc09065f498fa3b5de63bd80c438185379`
> was the accepted live portal state earlier on 2026-09-13 UTC
> (Bitdefender Phase 2D: PR #483, deployment `34741987861`; `current.sha` read back on the host).
> The 2D release went out as five protected deployments the same day, each superseding the last
> (all now historical except the current): `34733854194`
> (`bb9f835e496bc6f526173f637486cce4aadd5c4f`), `34738654032`
> (`cb5679fbb3111357e419a081f1ddb35a6af7ac2b`), `34739869553`
> (`9f4f68f211b5e924b26287aa07f7e78f3270c5c6`), `34740927589`
> (`6093d040a4779ac859b3aa91d0bdf72ff5f7644c`), `34741987861`
> (`1e688acc09065f498fa3b5de63bd80c438185379`) — after the migrate-only run `34731186096` applied
> `bitdefender_deployments`. Later merges to `main` (agent 1.25.1/1.25.2, guards, docs) changed no
> deployable file. See the
> [Phase 2D record](PHASE_6_1F_BITDEFENDER_PHASE_2D_DEPLOYMENT.md).
>
> **Previous accepted production, now historical:** `63abc90240156bdc5e6684f64eb139d6f7dbdc52`
> (Home recent-endpoint release, deployment `34410420730`, 2026-09-09).
>
> **Previous workflow and phone correction release, now historical.**
> `6808dc10eecc641d479dd2271e816bb023cf3d3f` was the accepted live portal state on 2026-09-08 UTC.
> Exact-main CI `34175646700`, deployment `34176074284` and post-audit `34176195101`
> passed. The preceding approved workflow migration/application release
> `ba4d9c4bc082db8a749a57abb58d9d3da1442f43` passed `34174528232`; its migration
> is applied, with new automation gates still off. That phone correction
> changed two files with no further migration. See [release evidence](WESTY_PRODUCTION_RELEASE_2026_09_08.md).
>
> **Previous branding release, now historical.**
> `ce25e36c011d4f404171e1dc3f05122f34c73960` was accepted on 2026-09-07.
> Exact-main CI `34091798962` and deployment `34091974124` passed with
> `migration=none`. Signed-in desktop/phone acceptance verified cursive branding,
> visible suite drawer artwork and refreshed cache versions. Backup:
> `/srv/8west/apps/milepost/deploy-state/backups/milepost-backup-20260907T064214Z-ce25e36c011d4f404171e1dc3f05122f34c73960.2CppXb`.
> See [branding release evidence](branding-refresh-2026-09-07.md).
>
> **Prior accepted production, now historical.**
> `993ffa71899ab520918ce195970bb81c31057d8e` was accepted on 2026-09-05.
> PR #429's shared SNMP config-write lock and PR #456's signed Coastmark device-count source
> deployed together. Exact-main CI `33952376469`, pre-audit `33952829350`, deploy `33952906122`
> and post-audit `33953204491` passed. Three application files changed, none were deleted, and
> `migration=none`. The separate protected billing-channel activation preserved every other
> evaluated config setting and every original source byte. Signed HTTPS acceptance returned
> the genuine Lifestyle count zero, replay 401 and unknown-customer 404. Backup:
> `/srv/8west/apps/milepost/deploy-state/backups/milepost-backup-20260905T073425Z-993ffa71899ab520918ce195970bb81c31057d8e.FFtKaO`.
> Documentation-only main `43f7c25` was that post-audit target; the runtime baseline then remained
> `993ffa7`. Historical evidence: [billing source release](deployment/COASTMARK_BILLING_SOURCE_RELEASE_2026_09_05.md).
>
> Earlier accepted production, now historical: `1b62e3e4bfceeb4fa269274fe3cdc260083de64a`.
> PR #453 released the guided staff experience. Exact-main CI `33947780254`, protected audit
> `33948138835`, deploy `33948178744`, and zero-delta post-audit `33948245029` passed.
> Thirty application files changed, none were deleted, and `migration=none`. The production
> configuration and both signed MSI files retained their pre-release hashes. Authenticated
> desktop and 390px acceptance covered the staff pages, existing client setup and report,
> and Security detail without creating records or running endpoint/provider actions. Backup:
> `/srv/8west/apps/milepost/deploy-state/backups/milepost-backup-20260905T054928Z-1b62e3e4bfceeb4fa269274fe3cdc260083de64a.2HauR1`.
> Full evidence: [guided experience release](deployment/MILEPOST_GUIDED_EXPERIENCE_RELEASE_2026_09_05.md).
>
> Earlier accepted production, now historical: `39b2acadedb0ceecc18f69a57196388edc65e915`.
> PR #450 added installer signing-policy drift detection, specific verification failure stages,
> and double-click/automatic administrator-prompt instructions. Exact-main CI `33945137948`,
> protected audit `33945479563`, and deploy `33945544294` passed. Four production files changed,
> none were deleted, `migration=none`, and deployment did not change configuration. Backup:
> `/srv/8west/apps/milepost/deploy-state/backups/milepost-backup-20260905T044852Z-39b2acadedb0ceecc18f69a57196388edc65e915.UfoLiB`.
> All four deployed files were hash-verified against the merge commit; the live drift check passed.
> The separately approved one-field certificate correction and successful Trueskil enrollment are
> recorded in [the incident closeout](deployment/INSTALLER_SIGNING_POLICY_REPAIR_2026_09_05.md).
>
> Earlier accepted production, now historical: `e58af585f3bdf201526af894c931635abb910b2b`.
> PR #447 added Westy diagnostics follow-up Q&A on closed sessions (answers-only; the provider
> schema has no `probe_script`, so a closed session never re-opens probes; append-only
> `westy_diag_followups` table, 20-per-session cap). Exact-main push CI `33932645634` and the
> combined protected deploy+migrate run `33933151592` passed; backup receipt
> `/srv/8west/apps/milepost/deploy-state/backups/milepost-backup-20260905T003009Z-e58af585f3bdf201526af894c931635abb910b2b.sqyh0a`.
> The 27th protected migration `westy_diag_followups` ran in the same run (migration receipt
> `milepost-migration-receipt-20260905T003003Z-e58af585f3bdf201526af894c931635abb910b2b.json`,
> verification `ok`).
>
> Earlier accepted production, now historical:
> `fad0212961b96a760e10e07e20239cda49151686` fixed the Westy diagnostics session page's device
> picker (PR #445 — its SELECT omitted `capabilities_json`; the capability check fails closed on
> the absent key, so every device was refused). Exact-main push CI `33914307857`, protected audit
> `33915021540`, and deployment `33915094171` passed on 2026-09-04; backup receipt
> `/srv/8west/apps/milepost/deploy-state/backups/milepost-backup-20260904T201318Z-fad0212961b96a760e10e07e20239cda49151686.gpugk5`.
> No migration ran. The follow-ups release above superseded it on 2026-09-05.
>
> Earlier accepted production, now historical:
> `83d10601ef83d65606e70db505bed9e9940faa51` carried the Westy troubleshooter closeout — PR #439
> shipped the Westy troubleshooter (EncodedCommand job runner, Phase 6.3 Westy diagnostics loop,
> Phase 6.4 real-time terminal) and PR #440 pinned the agent assertion harness at 868. Exact-main
> push CI `33824489469`, protected audit `33824950980`, and deployment `33825039292` passed on
> 2026-09-04; backup receipt
> `/srv/8west/apps/milepost/deploy-state/backups/milepost-backup-20260904T011542Z-83d10601ef83d65606e70db505bed9e9940faa51.MWfRXG`.
> The Phase 6.3 diagnostics migration, the RT backend terminal redeploy, and the signed
> 1.23.0/1.24.0 agent rollout were completed as founder-gated activation tails under this release;
> the same-day picker-fix release above superseded it.
>
> Earlier accepted production, now historical:
> `2657eff4dc7010164571c02ce3718fb441579d4d` carried the network push-install enrollment
> follow-through. Protected audit `33466331251` and deployment `33466422560` passed on 2026-09-01
> against expected-current `794ad3cc…`.
>
> Earlier accepted production, now historical:
> `794ad3cc438382cc3772f69e86cc9735f3317a04` carried PR #434's default-off, read-only Bitdefender
> provider surface. Exact PR CI `33461152877`, exact-main CI `33461561679`, protected audit
> `33462062488`, deployment `33462135355`, and zero-delta post-deploy audit `33462203389` passed.
> No migration ran and `config.php` was untouched. The release did not deploy the separate provider
> gateway, configure credentials, call GravityZone, synchronize a customer, or enable any new
> behavior.
>
> Earlier accepted production, now historical:
> `c1473d41a9eb2da38959b140bbadaaaf5f7aa776` carried PR #412's failure-only
> Westy-to-Safeharbor outbox and remains preserved as historical release evidence.
> `bc0110614605f4f615b44d4061147100f0eccf32` carried PR #410's tenant-wide managed-customer activation.
> Exact-main CI `33072645994`, pre-deploy audit `33073334073`, deploy `33073409560`, and zero-delta final
> audit `33073483221` passed. The exact `8west` producer and minute worker delivered the ordered 8 West IT
> v2/v3 canary to Safeharbor without creating tickets or endpoint actions.
>
> Earlier accepted production, now historical:
> `f19b07a0868a9d4bd62f8a386c9e2bca91c067a1` carried PR #406's separation of the protected local SQL tenant
> id from the stable 8 West ID suite-tenant id in the Logbook export contract. Exact-main CI `33053651714`,
> pre-deploy audit `33054131219`, protected deploy `33054187476`, and zero-delta final audit `33054261996`
> passed. The suite-tenant field remained unconfigured, so the export stayed closed and no dispatcher or
> schedule was activated.
>
> Earlier accepted production, now historical:
> `8ac4f65afbc4a0bfbd38b252484d3a25b908a7a8` carried PR #404's default-off managed-customer directory and
> outbox foundation. Exact-main CI `33049707578`, pre-deploy audit `33050456636`, protected deploy
> `33050533427`, and zero-delta final audit `33050608591` passed. Seven legacy clients stayed unadopted, S2
> remained exact and empty, and no dispatcher config or schedule was installed.
>
> Earlier accepted production, now historical:
> `a598bad9979177c4f7553769c10e314e53c0aab1` carried PR #400's durable Windows service-monitor containment.
> Pre-deploy audit `32757363504` proved the prior `e99f4ea51b735f662af3f6ec719871bd4ad16d53`
> baseline, protected deploy `32757587912` advanced the portal, and zero-delta post-audit `32757735212`
> re-read that accepted marker and returned `AUDIT OK`.
>
> Earlier accepted production, now historical:
> `e99f4ea51b735f662af3f6ec719871bd4ad16d53` carried PR #397's migration-free custom metrics and PR #398's
> strict RS256/JWKS verifier. Exact-main CI `32623133065` and protected deploy `32623472376` passed before
> PR #400 superseded that portal source.
>
> `17b8fadf7eb1f468b7e9760aa32a488c36686b3e` carried PR #387's Windows installer four-hour transfer window
> and private-relay viewer guidance. Exact-main
> CI `32556047632` passed all 11 jobs. A first audit `32556332699` safely refused before production access
> because the required, already database-staged Mine-index tail was omitted; corrected read-only audit
> `32556411324` passed after exact server-tool hash verification. Protected deploy `32556446765` idempotently
> re-verified that migration tail, advanced the portal, and preserved all new application switches off.
> Post-deploy audit `32556536097` reported a zero-delta live tree. Direct EC2 checks proved the state marker,
> active Apache/MySQL, exact Git blobs for all five changed installer/support runtime files, and a live Windows
> transfer TTL of 14,400 seconds.
>
> Earlier accepted production, now historical:
> `641dd6b04da9f1f2d143ea844b1c0cdb9512d439` was the accepted live portal state earlier on 2026-08-21 PDT.
> It is the tip of the live-only Windows installer/RustDesk hotfix line on
> `origin/codex/production-installer-result-hotfix`: eight commits after merge base
> `77d2c0ecf6f74d474aa83d649b27d57f1c7e7580` that are not ancestors of current `main`. A follow-on range/tree
> audit proved all eight have reviewed mainline counterparts (PRs #369/#374/#378/#379/#381/#383). Thirteen of
> 24 hotfix-touched paths are byte-identical; ten of the 11 differences are non-deployed tests, and the only
> deployed overlap adds the v2 job-claim/result safety contract. Protected read-only audit `32555370118`
> built 34 changes / 0 deletions and returned `AUDIT OK` against the exact live baseline. No hotfix-branch merge
> is required. PR #387 later added a reviewed installer-ticket expiry fix to `main`; its push CI
> `32556047632` passed. Refreshed protected read-only audit `32556337500` pinned exact source target
> `17b8fadf7eb1f468b7e9760aa32a488c36686b3e`, built 39 changes / 0 deletions against the 220-file baseline,
> planned the Mine-index migration without a database connection, proved `config.php` untouched, re-read the
> accepted live state, and returned `AUDIT OK`. The marker was
> re-read before every Self-Healing/script-library database-only migration and after the fourth run; it did
> not change. The audited source target was `9baf068a4fefa6368447d2b7223d71bc066cad8a`; at that historical
> checkpoint portal bytes were still pending separate authorization. The later `17b8fad…` release above
> supersedes that pending state. The database-only runs and receipts are recorded in
> [`deployment/SELF_HEALING_SCRIPT_LIBRARY_DB_FOUNDATION_2026_08_21.md`](deployment/SELF_HEALING_SCRIPT_LIBRARY_DB_FOUNDATION_2026_08_21.md).
>
> Earlier accepted production, now historical:
> `04f5633af560602e91e826cbf2cf29fb13a2e301` advanced production on 2026-08-16 with the accepted SNMP
> interface-history closeout record and the maintenance command's schedule-honesty comment. PR #351,
> main CI `31952006859`, read-only audit `31952176291`, protected deploy `31952321123`, and post-deploy
> audit `31952366312` all passed; the receiver changed one deployable file, deleted none, preserved a
> rollback backup/receipt, and then reported `changed=0`, `deleted=0`. An earlier deploy attempt
> (`31952221040`) safely refused before mutation because an operational setup command had accidentally
> created a zero-byte regular file at the directory-token pilot lock path. Exact metadata and empty-file
> SHA-256 were verified; the object was moved intact to a timestamped quarantine name, the operation path
> was proved clear, and the retry passed. Every SNMP runtime gate remained false throughout.
>
> Earlier accepted production, now historical:
> `c6716ea5c4b8907b105325adb30681dfcaa0a7f1` advanced production on 2026-08-16 through the protected
> default-off SNMP interface-history migration and portal release. PR #350 and main CI `31949164424`
> passed, followed by protected migration audit `31949435071`, verified migration/default-off deploy
> `31949478810`, and unchanged post-deploy audit `31949528760`. The verified logical backup was
> 50,304,000 bytes with SHA-256 `e519dbd0217789767bfb8fa6e094ea8e50da8e38a303837a95da14ba6215b516`.
> Signing run `31949610304` published agent 1.21.0 only for RPM-DC1 with `fleet_wide=false`. The bounded
> two-device canary appended 72 immutable per-interface rows, produced honest current traffic and
> reliability rates, then returned every SNMP gate, profile, collector, lease, marker, and timer off.
> Full evidence is in
> [`deployment/SNMP_INTERFACE_HISTORY_CLOSEOUT_2026_08_16.md`](deployment/SNMP_INTERFACE_HISTORY_CLOSEOUT_2026_08_16.md).
>
> Earlier accepted production, now historical:
> `75861577fd0713cf229b166b07140ec06fbee67a` advanced production on 2026-08-16 through the protected
> default-off SNMP LLDP migration and portal release. Main CI `31933528559`, portal audit `31933759031`,
> LLDP migration audit `31934124783`, and protected migration/deploy `31934183533` passed. The migration
> followed a verified logical backup and receipt; exact-schema introspection passed with both LLDP tables
> empty and no activation row. Signing run `31934294140` published agent 1.20.0 only for RPM-DC1 with
> `fleet_wide=false`. Its bounded two-device health/LLDP canary stored green health and safe `unsupported`
> LLDP evidence with zero neighbors, passed signed-in presentation acceptance, and returned every SNMP
> gate/profile/collector/lease/controller object to off or clear. Full evidence is in
> [`deployment/SNMP_LLDP_CLOSEOUT_2026_08_16.md`](deployment/SNMP_LLDP_CLOSEOUT_2026_08_16.md).
>
> Earlier accepted production, now historical:
> `94669af321fe3bf5f8345034dd7aa280078640fc` advanced production on 2026-08-15 through the protected
> default-off SNMP health, availability-alert, and current-interface release. The health, alert, and
> interface schemas were applied through the pinned migration path with verified backups and receipts;
> the post-release audit confirmed exact schema and default-off gates. Agent 1.19.0 was signed and
> published only for the exact RPM collector. The bounded health pilot and interface canary are recorded
> in the Phase 7.3 design record; neither was fleet-wide authorization.
>
> Earlier accepted production, now historical:
> `252a25d789f1ed3d5de8930b398cde1f7a8a9bfa` (PR #335 client SNMP presentation plus PR #336
> production site-lineage hotfix) advanced production on 2026-08-14. Push-to-main CI `31784396995`,
> read-only audit `31784583811`, protected deploy `31784634070`, and post-deploy audit `31784681133`
> all succeeded with `migration=none`. The receiver preserved rollback material at
> `/srv/8west/apps/milepost/deploy-state/backups/milepost-backup-20260814T083728Z-252a25d789f1ed3d5de8930b398cde1f7a8a9bfa.AvrWYL`
> and reported `config.php` unchanged. Signed-in production acceptance executed the changed page and
> showed two saved RPM access points responding, one SNMPv3 login ready, all configured checks marked
> **Not monitoring**, and ongoing monitoring **Off**. A direct password-free configuration check confirmed
> `discovery_enabled=false`, `polling_enabled=false`, and `allow_v2c=false`.
>
> Earlier Phase 7.3 foundation release, now historical:
> `6b239f440a9f81ad795c23b0cdec1a017e8e40bd` (PRs #323 + #326 — default-off SNMP foundation and
> lease-fenced agent polling; push CI `31673601525`, audit `31674531262`, protected migration/deploy
> `31674682480`). Its verified logical DB backup is
> `milepost-dbbackup-20260813T064036Z-6b239f440a9f81ad795c23b0cdec1a017e8e40bd.sql`
> (41,619,297 bytes; SHA-256 `f3aa22eda722619d3dca761a38f0dc7cf83e64fc7be3271a572080db064d462f`).
> All six additive SNMP tables verified exact and empty at that release; no agent was signed, published,
> or rolled out as part of it.
>
> Earlier historical predecessor: `51fbe533dc2eb249bbc3ff87b90647a705f7e19e`
> (PR #324 — durable RustDesk relay lifecycle and heartbeat repair; push CI `31665960428`, read-only
> audit `31666103338`, protected deployment `31666208949`, post-deploy audit `31666847978`; agent
> 1.16.1 signed and accepted on RPM-DC1). Full record:
> [`deployment/RPM_DC1_RUSTDESK_CLOSEOUT_2026_08_12.md`](deployment/RPM_DC1_RUSTDESK_CLOSEOUT_2026_08_12.md).
> Earlier predecessor: `3e2cb75d469a5388b3c96d30ab2fee052d66301b`
> (PR #322 automated OS and third-party patching; push CI `31660990593`, protected audit
> `31661574233`, protected deploy `31661624074`). Earlier predecessors:
> `e72cad03df9656903f3bb7998e8f3d914f7c9685` (PR #320 suite-wide shared Westy v1 layout;
> push CI `31585538096`, audit `31585753803`, deploy `31585818642`) and
> `55d6575987c6e36871aa7e82bc0709cee709331f`
> (PR #314 atomic tenant lifecycle/reclaim; push CI `31460510241`, audit `31460641368`, deploy
> `31460685148`, post-deploy audit `31460737023`). Earlier predecessors: `2d6a5f7ef0c14638686166893c753f5d27428704`
> (PR #313 tenant session/suspension containment and per-tenant cron/metrics failure isolation; push
> CI `31456054296`, audit `31456209625`, deploy `31456249510`, post-deploy audit `31456290491`) and
> `48a691a14581839ffcf05a59a83187b53c28663c`
> (pool-readiness prerequisite and bounded `svc_dispatch` terminal receipt; audit `31439998018`) and
> `32dd300c38b58c0159f4e4d802932830960b9d98` (PR #311 pool-activation readiness; CI
> `31413859020`, audit `31414066290`, deploy `31414143523`, post-deploy audit `31414501776`). The
> house-only Stage-A config release happened after those prerequisites and is recorded in
> `PHASE_7_POOL_ACTIVATION_READINESS.md`; it was not a portal-code deploy. The earlier
> `90af18f0083855728099b482da1bf34a4d679f93` T-SR release and its full execution evidence remain
> preserved below as historical evidence.
>
> ⚠️ **Two-release record correction made in the same commit (2026-08-10).** This block had gone
> stale by TWO releases: it still named `1e07075…` as current, skipping the **T-7 predicate-injection
> release `dfa18d81a9ecadeeb2e160b4e4c3aa901b6e2458`** (PR #305; audit `31360238989` `AUDIT OK`,
> deploy `31360347768` `DEPLOY OK`, 2026-08-10) entirely — and `tests/repo/_helpers.js`
> `CURRENT_PRODUCTION_SHA` had the same lag. Neither guard caught it, because the roadmap's own
> narrative still mentioned `1e07075…`. The live value was re-established from **evidence rather than
> documents**: the read-only audit above reported the host's actual `expected_current`, and the two
> T-7 run records were read back from the Actions API. This is the second consecutive release where
> the recorded SHA had drifted from the running server — treat the documents as claims and the
> receiver's own output as the fact.
>
> Superseded by the above: `1e070757b4e4919c084bbd7ec7f160469f0bd6c2` (PR #302 — the Phase 7 endgame Slice C / T-6
> tenant-lifecycle release) advanced production on 2026-08-10T02:02Z **with the pinned
> `phase7_t6_tenant_settings` migration applied by the protected mechanism** (its SIXTH catalog
> entry): audit `31348605753` `AUDIT OK` (plan-only migration audit included); deploy
> `31348652834` `DEPLOY OK`; verified logical DB backup
> `milepost-dbbackup-20260810T020159Z-…sql` (31,419,225 B, SHA-256 `f9a4ff95…`); `MIGRATION
> APPLIED`, receipt `verification: ok`; receiver backup `…e4oijd`; server-side tooling incl. the
> new T-6 applier installed beforehand, `.bak-20260810`, byte-identical to the repo. Verified by
> execution: `tenant_settings` live with the house seed; `mp_alert_recipients()` run against the
> production DB (tenant 1 config-sourced, tenant 2 in-app-only from the NEW table); `tenants.php`
> live behind the admin gate; drivers clean; zero refusals/fatals. It follows the same-night
> Slice B hotfix `76eaaac…` (PR #301), the Slice B release `761ec64…` (PR #300 — seam ledger
> CLOSED 0/0; its ≈11-minute fail-closed window recorded in the roadmap), and the Slice A release
> `1d0e63e…` (PR #299 — query-aware-only svc verifier; a first audit dispatch was correctly
> REFUSED by the exact-SHA gate on a hand-typed SHA).
> The next release now uses the current `17b8fad…` baseline recorded above; this historical block must not be
> reused as an `expected_current_sha` instruction.
>
> Superseded (releases between T-2 and this one — `463aee10…` T-5 PR #291, `927d3296…` T-4 PR #289,
> `1ac0920e…` T-3 follow-up PR #287, `a87a8384…` T-3 PR #285 — are recorded with full evidence in
> the roadmap's Phase 1E row; the T-2 record below is preserved as written):
> `d902a4b1842cb2d54ffb9f25f8ed9641c71f7d36` (PRs #282 + #283 — the Phase 7 T-2 tenancy release)
> advanced production on 2026-08-09. Read-only audit `31322244229` returned `AUDIT OK` from exact
> baseline `85f9b274…`; protected deploy `31322321050` applied the pinned `phase7_t2_tenancy`
> migration — the FIFTH catalog entry, and the first migration since 4A.8 to ship through the pinned
> path rather than a founder SSH session — after a verified logical DB backup
> (`milepost-dbbackup-20260809T155358Z-…sql`, 29,932,682 bytes, SHA-256 `e9176664…`), reported
> `MIGRATION APPLIED` with the applier's full sixteen-table `schema_ok` acceptance (receipt
> `milepost-migration-receipt-20260809T155358Z-…json`, `verification: ok`, checksum equal to the
> repository-pinned executable-section digest), then `DEPLOY OK` with receiver backup
> `milepost-backup-20260809T155406Z-…b9DGQM`. Server-side tooling was founder-installed to
> `/srv/8west/apps/milepost/deploy/` immediately before the runs (replaced files in `.bak-20260809`,
> every install SHA-256-verified byte-identical to the repository). `config.php` untouched; no
> rollback. Verified by execution: `/login.php` HTTP 200 on the new schema (the request path that
> reads the new `users.tenant_id` through `tenant_resolve()`), zero fatals in the application log.
>
> Superseded: `85f9b274c612b55411147372a730d0988c77a556` (PR #280) advanced production on 2026-08-09 with the
> audited installer-evidence and Wake-on-LAN verdict paths made fail closed. Installer drift now uses
> the same strict envelope and record validation as `installer_manifest`; malformed or duplicate
> evidence cannot report healthy. A Wake is reported sent only when its job has status `done`, exit
> code 0, and a valid `finished_at`, so queued, failed, and unclaimed jobs cannot become “packet sent,
> no response.” Read-only audit `31291016741` returned `AUDIT OK` from exact baseline
> `f9ce4cfa1505db9f10e91736cdfcb467f54d35b7`; protected deploy `31291052428` returned `DEPLOY OK`
> with exactly three deployable files changed. Receiver backup:
> `/srv/8west/apps/milepost/deploy-state/backups/milepost-backup-20260809T024728Z-85f9b274c612b55411147372a730d0988c77a556.sWD3Rm`.
> This deploy used `migration=none`; `config.php` remained untouched at SHA-256
> `8698033975afc06553e9c989af988d700844c966201ff33c79b98484c5039cb9`; no rollback. Post-deploy
> audit `31291093047` returned `AUDIT OK`: exact production state `85f9b274…`, zero changed/deleted
> deployable files, and the same config hash. Public `/login.php` returned HTTP 200; `/logout.php`
> followed two redirects and finished HTTP 200 at `https://id.8westit.com/login.php`. (That "next
> deployment" was the T-2 release above, which dispatched with exactly that expected_current value
> and superseded it.)
>
> **Superseded — email-login identity and migration-order correction.**
> `f9ce4cfa1505db9f10e91736cdfcb467f54d35b7` advanced production in protected deploy
> `31290372685`, after the email-login schema migration had been applied in corrected order following
> a users-table backup (6 rows unchanged, 2 blank emails became `NULL`, unique index present). The
> protected deploy itself used `migration=none`.
>
> **Superseded — first installer/WoL audit slice.**
> `e6b4a842ba9532982fe8e7daa4ee8b9137b089ca` (PR #278) reached production in protected deploy
> `31289677639` before adversarial review found that strict evidence validation was not shared
> consistently and that a Wake verdict still lacked confirmed-success requirements. PR #280 closed
> those two gaps.
>
> **Superseded — tenancy binding slice.**
> `c555093cdd36137f8ef9d17b262b0d83553422e8` (PR #277) advanced production on 2026-08-09 at 00:11Z:
> read-only audit `AUDIT OK`, then protected deployment `DEPLOY OK`, receiver backup
> `20260809T001105Z`, `migration=none`, `config.php` untouched, no rollback. All four online agents
> checked in through the binding heartbeat path with zero PHP fatals and zero logged tenancy refusals.
>
> **SIX deployments on 2026-08-08 went unrecorded here while they happened** — PRs #268, #270, #271,
> #272, #274 and #276. `CURRENT_PRODUCTION_SHA` sat at `4d56a594…` while production moved five times
> past it. **This is the second time in one day that the recorded SHA fell behind the running server**,
> the first having been corrected that morning; it recurred because every deploy was validated against
> the HOST (`deploy-state/current.sha`) rather than against this document, so nothing ever failed. The
> guard cannot catch it — it checks that the documents agree with the repo constant, not that either
> agrees with production. Each of those six is preserved below and in the roadmap's Phase 1E row.
>
> **Superseded — the central-ID logout
> release `4d56a5944b0ea78e71914ce6e80aff0c425b907b` (PR #268) advanced production on 2026-08-08 at
> 20:13Z: read-only audit `31276310455` reported `AUDIT OK: live deployable tree matches expected_current
> baseline`, then protected deployment run `31276354147` reported `DEPLOY OK`. Receiver backup
> `/srv/8west/apps/milepost/deploy-state/backups/milepost-backup-20260808T201316Z-4d56a5944b0ea78e71914ce6e80aff0c425b907b.SSHssB`
> contains `deploy-receipt.json`; `migration=none`; `config.php` remained untouched at SHA-256
> `8698033975afc06553e9c989af988d700844c966201ff33c79b98484c5039cb9`; no rollback. A public
> unauthenticated request to `/logout.php` followed two redirects to `https://id.8westit.com/login.php`
> and finished HTTP 200. **Repository `main` has since advanced to
> `feb72a1df330d0200757f85b5a75911a30d1a3c7` through PRs #270–#273; those tenancy and Westy changes
> are merged but were not part of THAT production deployment. (They have since been deployed — see the
> current entry above.)**
>
> **Superseded — the Wake-on-LAN resolution fix** `1cc9ced618aaf5db1f867c3173250ffdbed1a4d3`
> (PR #264) advanced production on 2026-08-08 at 14:57Z: read-only audit `31263172477` `AUDIT OK`,
> protected deployment run `31263231821` `DEPLOY OK`, receiver backup `20260808T145742Z`,
> `migration=none`, `config.php` untouched, no rollback. The deployed `lib/lan.php` was executed against
> production data and resolved a real wake for RPM-001 to sender RPM-DC1; zero PHP fatals and zero
> HTTP 5xx followed.
>
> **Superseded — suite-wide MFA authentication evidence**
> `41fef3aee45d3ef5943f327757f8f2d5ab2281f0` (PR #263) advanced production on 2026-08-08 at 10:56Z
> (protected deployment runs `31253849934` / `31253876204`). **Recorded retroactively on 2026-08-08:
> this deployment was live but was never written down**, so `CURRENT_PRODUCTION_SHA` and both
> current-state documents sat two deploys behind the running server. The gap was found only because the
> next deploy had to read `deploy-state/current.sha` from the host to learn what was actually live. The
> guard cannot catch this — it checks that the documents agree with the repo constant, not that either
> agrees with production.
>
> **Superseded — the device-page and Westy-chat UX slice**
> `587e14e97d33eae4796d51c4df54917a9e3a9c43` (PR #258 — the device page no longer drags itself down
> while a job runs, and the Westy chat survives navigation) advanced production on 2026-08-08 at 08:32Z:
> read-only audit `31248563927` `AUDIT OK` (no drift), then protected deployment run `31248590067`
> `DEPLOY OK`, receiver backup `20260808T083202Z`, `migration=none`, `config.php` untouched, no
> rollback.
>
> **Superseded — the Westy
> restoration** `fa2b6db55db9ec4dbaf53e0a6a7ab515829766c8` (PRs #259 + #260 — the chat reply schema
> shrunk back under the provider's compiled-grammar limit, which had been refusing every chat outright,
> plus real failure-reason logging on `assistant_chat.php` and `installer_manifest.php`) advanced
> production on 2026-08-08 at 07:03Z: read-only audit `31245259593` `AUDIT OK` (live deployable tree
> matched the expected baseline — no drift), then protected deployment run `31245305521` `DEPLOY OK`,
> receiver backup `20260808T070342Z`, `migration=none`, `config.php` untouched, no rollback.
>
> **Superseded — the avatar CSP fix**
> `29d5f5eab28c0985318a2c033fd40ad058e09a7e` (PR #257 — stop rendering an avatar the CSP blocks, which
> showed as a broken image) advanced production on 2026-08-07 at 20:15Z: protected deployment run
> `31214975970` `DEPLOY OK`, receiver backup `20260807T201459Z`, `migration=none`, `config.php`
> untouched, no rollback.
>
> **Two further releases the same day, both now historical.** `8ef68744cc3091fa7a43b9a37e1afac249e65091`
> (PR #255 — the avatar matched on the immutable suite subject, not an email prefix; run `31154615603`
> `DEPLOY OK` 06:38Z, backup `20260807T063816Z`) and `a9020ac7c93bb78ecc7e4c6316b5b103f484dd9a`
> (PR #254 — app-drawer sidebar and icons; run `31147442688` `DEPLOY OK` 04:27Z, backup
> `20260807T042719Z`). Recorded 2026-08-07 after an audit found this document and the roadmap still
> naming the app-drawer release as current, three deploys behind — the 20:14 dispatch's own gate had
> already read `expected_current_sha=8ef6874`, so the drift predated the day's last deploy.
>
> **Superseded — the app-drawer release** `5fbd91c39c20895e454ced6c83a24d8a934861f0`
> (PRs #249/#250/#251/#252 — the 8 West IT 365 app
> drawer, the ratified Phase 6 completion boundary, and two backlog entries) advanced production on
> 2026-08-07: `AUDIT OK`, then `DEPLOY OK`, receiver backup `20260807T033342Z`, `migration=none`,
> `config.php` untouched, no rollback. **Verified by EXECUTING the deployed drawer on the production
> PHP** — it renders the nine-square waffle, shows the honest sign-in prompt when there is no suite
> token, and leaks no app list; zero PHP fatals and zero HTTP 500s afterwards.
>
> **Deployed after a multi-hour GitHub Actions major outage.** During the outage the deploy gate
> correctly refused to proceed (it requires green push CI, and CI could not run). That is the gate
> working as designed — the merged work simply waited.
>
> Superseded: the 6.3b
> compliance-evidence-pack release `530bfa55f0fc2b73fd8e66c15dddcf56f22c72ba` (PRs #243/#246/#247)
> advanced production on 2026-08-06: `AUDIT OK` run `31089197534`, `DEPLOY OK`, receiver backup
> `20260806T092927Z`, `migration=none`, `config.php` untouched, no rollback. **Verified by EXECUTING
> the new shared signal gatherer against real production data after the deploy** — not by the
> workflow's `DEPLOY OK` alone (see the incident note). It was the `expected_current_sha` for that
> round only; the current value is the one recorded at the top of this section.
>
> **Gate behaviour worth recording: a truncated-SHA dispatch was correctly REFUSED** (run
> `31089187673`, `expected_sha=530bfa55`). The fail-closed exact-40-hex check did its job; this is the
> second time that refusal has been exercised in production and it worked both times.
>
> Superseded: the 6.2 slice-a hotfix release `68882d837ad83ac648ce716c5201cbf117427695`
> (PR #241 — the `cfg()`-arity fix; see the incident note below) advanced production on 2026-08-06: audit run `31080315777`-gated,
> `DEPLOY OK`, receiver backup `20260806T072422Z`, `migration=none`, `config.php` untouched by the
> workflow, no rollback. It was the `expected_current_sha` for that round only; the current value is
> the one recorded above.
>
> **Incident, recorded (2026-08-06).** The deploy immediately before it,
> `01ea3627904ecb6453735730bf493fd246d461b6` (the 6.2 slice-a surface), shipped a fatal:
> `lib/vuln.php` gated on `cfg()['vuln']['enabled']`, but `cfg()` requires a key, so the call threw
> `ArgumentCountError` on every device page that rendered the new section. The protected workflow
> behaved correctly — it deploys bytes, it cannot know a page fatals — and its `DEPLOY OK` is not a
> health check. Detection came from executing the deployed code on the production PHP CLI right after
> the deploy; the fix was deployed as `68882d83…` about twelve minutes later. Both SHAs are preserved
> as historical evidence. **Measured user impact: none** — the access log shows no `agent.php` request
> inside the window and zero HTTP 500s, and no PHP fatal was logged; the window fell in the middle of
> the night. The defect was real and reproducible; it simply never reached a human. **Lesson recorded in the roadmap: a deploy is not verified until the changed
> code path has been EXECUTED against production, not merely linted and reported `DEPLOY OK`.**
>
> Prior releases, now historical: the F6 release `e86351fc262e50be1a6a219314b76013364fc707` (PR #236 —
> agent self-update runs on battery, plus the `agent_update_stalled` metric's portal surface; audit run
> `31066599055` `AUDIT OK`, deploy run `31067445517` `DEPLOY OK`, receiver backup `20260806T030550Z`),
> and before it the 2026-08-05 b4 fix-slice release `862a0e77103ff2397e0744a625425cb02feac633`
> (PRs #229 + #230; audit `31030608269`, deploy `31030801182`, backup `20260805T173702Z`).
>
> Unlike the earlier entries, this one is **not** founder-supplied hearsay: the remote production state file
> was read directly and reports this SHA, and a read-only audit against it returns `AUDIT OK`. Merging a
> documentation-only PR does **not** change production or `expected_current_sha`.
>
> **Keep this in step with `current` in `tests/repo/production_evidence.json`.** The helper exports that value as `CURRENT_PRODUCTION_SHA`, the single
> source of truth for guards asserting what is live; this banner and the roadmap are checked against it. They
> were allowed to drift apart once — the guards then demanded a SHA that had not been production for two
> releases — which is exactly why there is now one constant and this note.

This document remains the design and the operator runbook; the security design, historical limitations, and
runbook below are unchanged.

Phase 1E adds a **separate, manual** GitHub Actions workflow
(`.github/workflows/deploy-production.yml`) that can deploy Milepost **portal** updates to the production host
(HostGator historically; **AWS EC2** after the Phase 1E.2 retargeting) over a **restricted SSH** channel —
only after a chain of fail-closed gates. The test-only `ci.yml` remains free of any deployment, secret,
environment, or SSH capability; Phase 1E.1 adds only a required static-analysis job for these shell scripts.

---

## 1. Trust model (why this is safe)

A production deployment happens only when **every** one of these holds:

1. the workflow was **manually** dispatched (`workflow_dispatch`; there is no push/PR/schedule/release/
   `workflow_run`/`pull_request_target` trigger, so deployment code never runs in a PR context);
2. it is running from **`refs/heads/main`** and deploys **`github.sha`** (the current main tip), never an
   arbitrary input ref;
3. `expected_sha` is valid 40-hex **and equals `github.sha`**, and `github.sha` is the **current tip of
   `refs/heads/main`** (resolved through the authenticated GitHub REST API — see the note below);
4. an **exact push-event run of `ci.yml` for that SHA concluded `success`** (looked up with the read-only
   token, `actions: read`);
5. the **`milepost-production`** environment **scopes the SSH secrets** to this environment and **restricts
   the deployment branch to `main`**;
6. for `deploy` mode, the operator typed the exact phrase **`DEPLOY MILEPOST PRODUCTION`**;
7. the remote **baseline/state agrees** with `expected_current_sha`; and
8. the release package, manifests, paths, and hashes pass **fail-closed validation** on both ends.

> **Environment protection — actual, not aspirational.** This repository is **private** on a GitHub plan
> that exposes environment **secrets, variables, and the deployment-branch restriction**, but **does not
> expose required-reviewer protection rules**. So there is **no independent GitHub reviewer gate**, no
> "administrators cannot bypass" rule, and no "secrets released only after a reviewer approves" behavior.
> A deployment is gated by: a human **manually** dispatching the workflow (audit is read-only; deploy needs
> the exact confirmation phrase), `expected_sha` equalling the current `main` tip, the latest push CI being
> green, and the environment scoping the secrets to `main`. The post-dispatch revalidation in the `deploy`
> job (re-checking the tip, latest green CI, and the artifact) is retained as defense-in-depth and would
> also enforce a reviewer pause if the plan ever gains one.

> **Private-repo main-tip lookup.** The checkout uses `persist-credentials: false`, so `git fetch origin
> main` cannot authenticate to a private repo. The gate resolves `refs/heads/main` through the authenticated
> GitHub REST API (`gh api repos/<owner>/<repo>/git/ref/heads/main`) using the read-only `GH_TOKEN`; it
> never persists checkout credentials, embeds a token in a git remote, or alters credential config.

The workflow token is **read-only** (`contents: read`, `actions: read`). Untrusted inputs never reach a
shell: they are passed through `env:` and validated (40-hex, exact phrase). The far side is a **restricted
forced command** that accepts only the six literal Milepost protocol subcommands — `milepost-audit`,
`milepost-adopt`, `milepost-deploy`, `milepost-migrate-audit`, `milepost-migrate`, and the one-shot
incident-bound `milepost-migrate-recover-29515119556` — and rejects every other `SSH_ORIGINAL_COMMAND` (see
`tools/deploy/receiver.sh`). The three deploy commands (audit/adopt/deploy) run `remote_apply.sh`; the two
migration commands run the fixed, checksum-verified `remote_migrate.sh`; the last is the single incident-bound
recovery.

### Two-job split

- **`validate`** (no environment, no secrets): checks the gates and builds the release package from
  **git-tracked files only**, then uploads it as an artifact.
- **`deploy`** (`environment: milepost-production`): it **re-runs the full gate**
  (main tip, latest green push-CI, and artifact metadata) **before any SSH secret is written**, confirms
  the deploy phrase, **re-verifies the artifact against its detached SHA-256 sidecar**, sets up strict
  SSH, and streams the archive to the restricted receiver for `audit` or `deploy`.

### Defense-in-depth added after Mary's first review

- **Archive is fully inspected before extraction.** The remote enforces a compressed-size ceiling and
  decompresses to a **size-capped plain tar** while checking the full gzip pipeline status — a truncated
  stream, bad CRC/trailer, malformed concatenated member, or any partial output is rejected (an oversized
  decompression is a bomb; a listable tar from partial bytes is never accepted). It then bounds member
  count, per-file size, and total uncompressed bytes, validates every member's **type** (only regular
  files/directories — symlinks, hard links, devices, FIFOs, sockets, and sparse files rejected) and
  **name** (only `files/{lib,public,resources,cron}/**` and the four manifest files; no absolute paths,
  traversal, backslash/control characters, duplicates, or case collisions) **before a single member is
  written**, then extracts with ownership and permissions neutralized into private staging and
  independently re-confirms the extracted counts/sizes.
- **Exact Unix modes and no hard links on live files.** Audit/baseline require each live file's **exact**
  permission mode (only `644`/`755`, matching the approved git mode — `600/640/664/666/700/744/775/777`
  and any special-bit mode are drift), and every deployable live file must have **link count exactly 1**
  (a hard-linked file is refused and reported `SPECIAL`). Deploy applies the exact target mode and
  verifies it; rollback restores exact content, mode, and link count, and the previous state file
  byte-for-byte with its previous mode.
- **Stale-tip / stale-CI protection.** Both the `validate`-job gate and the `deploy`-job revalidation
  re-check the current `main` tip and require the **latest completed push-CI run** for the SHA to be success
  — a newer failing run after an older success refuses. The tip is read via the authenticated REST API
  (no `git fetch`, since the checkout carries no credentials).
- **Race-free baseline gate.** The remote acquires the exclusive lock **before** validating the state file
  and comparing the whole live tree to the baseline, and holds it through backup, apply, acceptance,
  receipt, and the atomic state update. Discrepancy counts are never encoded in an exit status.
- **Universal rollback.** A single failure handler restores replaced/deleted files (with metadata),
  removes newly-created files and temp siblings, restores or removes the state file atomically, and always
  releases the lock — on any failure during backup, writes, deletion, verification, acceptance, receipt,
  or state update.
- **Truthful roots.** All roots are canonicalized; backups/state/lock must resolve **outside** the
  canonical `public_html`; the server-side `receiver.conf` (script-local, never client-redirected) is the
  **sole authority** for the approved roots.

---

## 2. What the workflow can and cannot deploy

**Deployable (portal application code only):** `portal/lib/**`, `portal/public/**`, `portal/resources/**`,
`portal/cron/**` — mapped to app-root-relative `lib/ public/ resources/ cron/` under the approved application
root (EC2: `/srv/8west/apps/milepost/current`; historically HostGator `public_html/8westit/webapp/portal`).

**Never packaged or modified — by construction and by guard:** `portal/config/**` (including production
`config.php`), `portal/installers/**`, `portal/db/**` and migrations, tests, MSI/EXE/binary artifacts,
signing manifests / evidence / keys / certificates / receipts, repository metadata, and everything outside
the four deployable areas. The **portal-deploy path** (`remote_apply.sh`) **never** edits `config.php`,
enables a feature flag, runs SQL or a migration, uploads an installer, installs on an endpoint, or changes
the database. It leaves `installer_delivery.mode` in `legacy` and does not touch the Authenticode
wider-rollout gate.

> **Migrations are a SEPARATE, constrained action — not the portal deploy.** Phase 4A.4 adds a fail-closed,
> fixed-selection migration mechanism (`remote_migrate.sh`, its own confirmation phrase, a verified backup,
> and an exact schema check) for the **one** pinned `automation_approval_decisions` migration. It never
> becomes an arbitrary-SQL console. The portal deploy above still runs no SQL. See
> [`PHASE_4A4_PROTECTED_MIGRATION_DEPLOYMENT.md`](PHASE_4A4_PROTECTED_MIGRATION_DEPLOYMENT.md), including the
> one-time server-side install it requires.

---

## 3. Audit-first bootstrap, deploy, and rollback

The release carries a **baseline manifest** of the deployable tree at `expected_current_sha`, a **changed**
manifest (added/modified, with sha256 + size), and a **deletions** manifest.

- **Audit mode (read-only):** validates the archive/manifests, verifies the approved live + backup roots,
  compares the baseline against live production (reports MISSING / MISMATCH / UNEXPECTED), confirms
  `config.php` exists and reports **only its SHA-256** (never its contents), verifies tools + the lock, and
  acquires/releases the lock **without changing anything**. If no remote state file exists, audit reports
  that **baseline initialization is available** but does **not** initialize it.
- **Deploy mode:** refuses unless the remote state equals `expected_current_sha` **or** (no state file yet)
  the live tree matches the baseline exactly (audit-first bootstrap). Then: take an exclusive lock →
  timestamped backup **outside `public_html`** of every replaced/deleted file (recording newly-created
  ones) → verify hashes/paths + git modes → `php -l` every changed PHP file → copy via temp sibling +
  atomic rename applying the **exact target git mode** → perform only the manifested deletions → confirm
  `config.php` is byte-identical → HTTPS acceptance of a defined route → re-confirm `config.php`
  byte-identical → write a receipt → **atomic state commit** → verify state + receipt + lock release +
  no-temp-remaining, all still under the failure trap. **Any failure before the state commit triggers
  automatic rollback** (restore backups incl. modes, delete newly-created files, restore prior state); the
  **rollback is then verified** — if it cannot fully restore, the deploy prints `ROLLBACK INCOMPLETE`,
  preserves the backup, never advances state, and exits non-zero with manual-recovery instructions.

> **First-run reality (historical hybrid).** The very first audit may reveal that production is **not an
> exact Git commit** — it can be a historical hybrid of hand-edits and past deploys that predates this
> system. When the live tree does not match the `expected_current` baseline exactly, the workflow
> **refuses to initialize** (it never bootstraps a non-exact tree, and never bypasses the baseline gate).
> Reconciling a hybrid into a known-good commit is a **separate, Mary + Frankie-approved reconciliation
> plan**, not something this deploy path is permitted to paper over.

---

## 4. GitHub environment contract (Prompt 2 — Frankie configures)

> Do **not** place real values in the repository. These are configured in GitHub, not committed.

Create the environment **`milepost-production`** with the protection this private-repository plan supports:
- **deployment branch limited to `main`** (the environment can only be used by jobs running on `main`);
- environment **secrets and variables scoped to `milepost-production`** (available only to the `deploy` job,
  which targets this environment — not to the `validate` job).

> **Not available on this plan:** a **required-reviewer** rule, an "administrators cannot bypass" rule, and
> "secrets released only after a reviewer approves" behavior are **not** exposed on the current
> private-repository GitHub plan, so they are **not** configured and must **not** be relied on. Deployment
> is gated by the technical checks (manual dispatch, `expected_sha` == current `main` tip, latest push CI
> green, and the exact deploy confirmation phrase). If the plan later gains required reviewers, add one
> here — the workflow's post-dispatch revalidation already accommodates a reviewer pause.

Environment **secrets**:
- `MILEPOST_SSH_PRIVATE_KEY` — the Ed25519 deployment private key (below).
- `MILEPOST_SSH_KNOWN_HOSTS` — the pinned `known_hosts` line(s) for the production host (EC2 after Phase 1E.2).

Environment **variables** (SSH connection coordinates only):
- `MILEPOST_SSH_HOST`, `MILEPOST_SSH_PORT`, `MILEPOST_SSH_USER`

> The **approved roots** (portal root, backup root, state file, base URL, acceptance route) are **NOT**
> GitHub variables. They are the **sole authority of the server-side `receiver.conf`** (§5), so a change to
> a GitHub variable can never redirect where a deploy reads or writes. The earlier `MILEPOST_PORTAL_ROOT`,
> `MILEPOST_BACKUP_ROOT`, and `MILEPOST_BASE_URL` variables were unused and misleading; they have been
> removed from the workflow and this contract.

---

## 5. Restricted-key installation (Prompt 2)

> **On EC2**, the concrete paths are in
> [`PHASE_1E2_EC2_REBASELINE_AND_DEPLOY_RETARGET.md`](PHASE_1E2_EC2_REBASELINE_AND_DEPLOY_RETARGET.md) §6:
> tooling at `/srv/8west/apps/milepost/deploy/`, state/backups at `/srv/8west/apps/milepost/deploy-state/`,
> both **outside the application root** `/srv/8west/apps/milepost/current`. The HostGator example values below
> are **historical**; the mechanism is identical.

1. **Generate a dedicated key** (no passphrase needed for automation; keep the private key only in the
   GitHub environment secret — never in the repo, never on a laptop long-term):
   `ssh-keygen -t ed25519 -C milepost-deploy -f milepost_deploy`
2. **Install the deploy tooling** on the production host, **outside the application root**, and write a
   **script-local** `receiver.conf` beside `receiver.sh` — copy
   [`tools/deploy/receiver.conf.example`](../tools/deploy/receiver.conf.example) and set `MP_PORTAL_ROOT`,
   `MP_DOCROOT`, `MP_BACKUP_ROOT`, `MP_STATE_FILE`, and `MP_BASE_URL` to the **approved** values (`MP_DOCROOT`
   must be exactly `<MP_PORTAL_ROOT>/public`; backup + state **outside the application root**; base URL HTTPS
   with no credentials/query/fragment). `chmod 600 receiver.conf`. The receiver reads **only** this
   script-local file; a client can never redirect the config path. This file, not a GitHub variable, is the
   sole authority for the approved roots.
3. **Restrict the key** in the deploy account's `authorized_keys` with a forced command and hardening options
   (EC2 path shown; HostGator's `/home/<acct>/milepost-deploy/receiver.sh` was the historical equivalent):
   ```
   command="/srv/8west/apps/milepost/deploy/receiver.sh",no-pty,no-agent-forwarding,no-port-forwarding,no-X11-forwarding,no-user-rc ssh-ed25519 AAAA...deploy-public-key... milepost-deploy
   ```
   The receiver accepts only `milepost-audit`, `milepost-adopt`, and `milepost-deploy` (archive on stdin; plus
   the fixed migration/recovery commands) and **rejects every other command**. There is no interactive shell,
   no SCP, and no password authentication.
4. **Pin the host key:** capture the server's host key line for `MILEPOST_SSH_KNOWN_HOSTS` from a trusted
   source (not trust-on-first-use inside CI).

### Optional archive resource caps (receiver.conf is the sole source)

`receiver.conf` is the **only** source for these caps. At startup the receiver **clears** every deployment
variable that could have been inherited from the SSH environment or the account profile, sources only the
script-local `receiver.conf`, and exports the approved values. Each cap is **clamped to a hard ceiling** it
can never exceed; an omitted value uses the default. The **test-only** `MP_TEST_HTTP_CHECK` acceptance hook
is **never** honored by the production receiver — acceptance is always the built-in HTTPS probe.

| variable | default | hard ceiling | meaning |
|---|---|---|---|
| `MP_MAX_ARCHIVE_BYTES` | 25 MiB | 100 MiB | max compressed archive size |
| `MP_MAX_UNCOMPRESSED_BYTES` | 60 MiB | 220 MiB | max decompressed tar bytes (decompression-bomb bound) |
| `MP_MAX_ARCHIVE_MEMBERS` | 5000 | 50000 | max number of archive members |
| `MP_MAX_FILE_BYTES` | 5 MiB | 25 MiB | max size of any single regular file |
| `MP_MAX_TOTAL_BYTES` | 50 MiB | 200 MiB | max total uncompressed regular-file bytes |
| `MP_MAX_MANIFEST_BYTES` | 5 MiB | 25 MiB | max size of any single manifest file |

---

## 6. Secret rotation & key revocation

**Honest trust statement.** The restricted key **cannot obtain a general shell or reach arbitrary roots**:
the forced command accepts only `milepost-audit` / `milepost-deploy`, and the approved roots come from the
server-side `receiver.conf`, not the client. **But compromise of the deployment private key is still
serious** — a holder of the key can *submit portal-code deployments within the allowed surface* (the four
deployable areas), i.e. push code to production `portal/{lib,public,resources,cron}`. Treat a leaked key as
a production-code-integrity incident: **immediately revoke the `authorized_keys` line and rotate the GitHub
secret** before anything else.

- **Revoke immediately** on suspected compromise: delete the key's `authorized_keys` line on the production
  host (the key can no longer connect at all), then rotate the `MILEPOST_SSH_PRIVATE_KEY` secret. Review
  recent deploy receipts + backups under the backup root for any unexpected deployment.
- **Rotate the deploy key:** generate a new Ed25519 pair, update the `authorized_keys` forced-command line
  on the production host, then update `MILEPOST_SSH_PRIVATE_KEY`. Remove the old key line.
- **Rotate `MILEPOST_SSH_KNOWN_HOSTS`** if the server's host key changes.
- The GitHub token used by the workflow is the ephemeral, read-only `GITHUB_TOKEN`; there is nothing to
  rotate there.

**Artifact integrity vs. release signing.** The detached SHA-256 sidecar verified in the deploy job
(`verify_archive.sh`) protects the **artifact's integrity as it moves through the workflow** (build job →
artifact store → deploy job → the receiver's manifest/hash checks). It is **not an independent server-side
release signature**: it does not cryptographically prove *who* authorized the release independently of the
workflow. **Independent release signing** (e.g. a detached signature the receiver verifies against a pinned
public key, so a release is provably approved even if the CI/artifact path is compromised) is recorded as a
**future deployment-hardening option — it is NOT a property this design currently provides.**

---

## 7. Recovery if GitHub Actions or the production host is unavailable

- **GitHub Actions down:** deployment simply does not happen (there is no other automatic path). The
  green merge commit and the code-only deployment package (Phase 1D-style) remain the source of truth; a
  deploy can be run later once Actions is back.
- **Production host / SSH unreachable:** the deploy job fails closed (strict host-key checking + batch mode)
  and changes nothing. Retry after connectivity returns; audit mode first.
- **A deploy fails mid-flight:** the remote automatically rolls back from the timestamped backup and the
  state file is not advanced. If a rollback itself is interrupted, the backup directory under
  `MILEPOST_BACKUP_ROOT` holds every replaced/deleted file for manual restoration; `config.php` is never in
  scope.

---

## 8. Phase 1E.1 permanent ShellCheck gate

The required test-only CI path includes a separate Linux `shellcheck` job. It downloads only the official
ShellCheck 0.11.0 Linux x86_64 archive from
`https://github.com/koalaman/shellcheck/releases/download/v0.11.0/shellcheck-v0.11.0.linux.x86_64.tar.xz`
into a `RUNNER_TEMP` directory, permits HTTPS redirects only, and verifies SHA-256
`8c3be12b05d5c177a04c29e3c78ce89ac86f1595681cab149b65b97c4e227198` with strict checksum checking
**before extraction**. CI prints the tool's version and requires it to equal `0.11.0`.

The job carries an explicit sorted array of all 11 tracked deployment shell scripts and compares that array
exactly with a sorted, NUL-delimited `git ls-files` enumeration. Any added, removed, reordered, or stale
entry fails before analysis. The final command clears inherited `SHELLCHECK_OPTS` and runs the verified
binary directly with `--norc --external-sources --source-path=. --format=gcc`; there is no ignored-code list,
severity downgrade, exclusion, baseline, alternate rc file, or exit-code masking. The `ci-gate` requires the
ShellCheck job to conclude `success` along with every other substantive CI job.

This is static analysis only. The job has no secret, protected environment, production coordinate, SSH
access, or deployment permission, and none of the listed scripts is executed. The separate manual production
workflow and its main-only, exact-SHA, latest-green-CI, environment-scoping, and deploy-confirmation gates
remain unchanged; the current private-repository plan provides no independent required-reviewer gate.

## 9. Roadmap decisions recorded

See [`docs/MILEPOST_PRODUCT_ROADMAP.md`](MILEPOST_PRODUCT_ROADMAP.md): Phase 3 (Patch & Software Management)
is **implemented** with a hardening backlog (driver/no-KB targeting, machine-context winget limits, broader
rollout evidence, rollback limits); **Phase 4 (Automation & Self-Healing) is implemented in code, but
completeness, production deployment, production kill-switch state, and controlled activation remain
unverified pending Phase 4A** (which will audit and safely activate it behind its kill-switches — nothing
in the script library, scheduled scripts, event-driven automation, self-healing playbooks, AI Automation
Assistant, or activity history is production-ready until then). Production Authenticode continues separately
and still blocks wider agent rollout.

**Nothing in Prompt 1 configured the environment, secrets, SSH key, or receiver, and no deployment ran.**
