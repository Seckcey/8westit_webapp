# Milepost pre-v1.0 production milestone — evidence record (2026-07-18)

One-day evidence trail for a pre-v1.0 production milestone: the Phase 1E.2 EC2 re-baseline (receiver
retarget → audit → reconciliation → adoption), three protected production deployments, the Phase 5.3 UI
redesign, and the founder acceptances of the Phase 5.1 and Phase 5.2 slices. PR #34 prematurely called this
product v1.0. **That product-release label is retracted; the operational evidence below remains valid.** All
run IDs are `deploy-production.yml` runs in this repository; every receiver verdict line below is quoted
from the run logs (secret-free by design).

## 1. Phase 1E.2 — EC2 re-baseline and protected-deployment retarget (COMPLETE)

The first audit dispatch (run **29637760586**) returned `AUDIT OK` **against the retired HostGator layout**
— the receiver and the `milepost-production` GitHub environment were still pointed at the pre-migration
host. Treated as a STOP; the founder confirmed production genuinely runs on EC2 (Option 1) and directed the
retarget. Operator work then performed on the EC2 host (`i-0aca036629e5f6ea5`, Elastic IP verified):

- Dedicated deploy account **`mpdeploy`** created (key-only; no password); deployable tree re-owned
  `mpdeploy:www-data` (modes preserved; Apache/cron group-read verified — cron runs as `www-data`).
- The application root symlink was converted to a **real directory** at `/srv/8west/apps/milepost/current`
  (the receiver refuses a symlinked app root by design, `tools/deploy/lib.sh`); Apache DocumentRoot
  `…/current/public` **measured from the live vhost config** — matches the approved-paths table.
- Receiver tooling installed at `/srv/8west/apps/milepost/deploy/` from `origin/main@e053b2f`
  (root-owned, `mpdeploy` group-read; `receiver.conf` holds the five approved EC2 roots and is the sole
  authority for them). Empty `deploy-state/` + `backups/` created; **no HostGator state was copied**.
- Dedicated Ed25519 deploy key generated; installed with the forced command +
  `no-pty,no-agent-forwarding,no-port-forwarding,no-X11-forwarding,no-user-rc`; EC2 host key pinned from
  the instance itself (not trust-on-first-use). GitHub environment `milepost-production` retargeted
  (HOST/PORT/USER variables + private-key/known_hosts secrets); sshd verified `passwordauthentication no`.
- Receiver smoke test as `mpdeploy`: bogus command rejected with the six-command allowlist message, exit 2.

**First EC2 audit** (run **29639908518**) fail-closed with **104 discrepancies**: 103 were file-mode-only
(`640` live vs `644` baseline — the migration copy), **zero content differences**, plus one real content
difference in `public/.user.ini` (the live copy had been hand-retargeted to the EC2 log path on migration
day; the tracked baseline deliberately still carries the pre-migration value). Approved reconciliation:
modes normalized to `644` across the four deployable subtrees and `.user.ini` restored byte-exact to the
baseline (SHA-256 `a99c0364…` verified before and after). No MISSING, no UNEXPECTED files — the EC2 tree
was **not** a hybrid.

- Run **29640186108** — `AUDIT OK: live deployable tree matches expected_current baseline` with
  `portal=/srv/8west/apps/milepost/current` (the required EC2 evidence).
- Run **29640303064** — `ADOPT OK: deployment state initialized at 28b8d537… (no code deployed)` —
  the controlled adoption; the EC2 tree became the accepted protected-deployment baseline.

## 2. Production deployments (all via the protected workflow; auto-rollback armed; receipts written)

| Run | Verdict | Production SHA | Content |
|---|---|---|---|
| 29640370052 | `DEPLOY OK` | `e053b2ffad87b85533d0e98aebc948c2f91b92f6` | pre-v1.0 feature milestone (Phases 4A.5/4A.6, 5.1, 5.2 code; PRs #26–#31) |
| 29646330679 | `DEPLOY OK` | `710f8e941fb7eaf6c17462473b5309857994b195` | **Phase 5.3 UI redesign** (PR #32) |
| 29648054249 | `DEPLOY OK` | `d0055d78fa6ddc289d566c49fa1618efb2278c8f` | pre-v1.0 polish increment 2 (PR #33) |

Each deploy was preceded by its own green audit run (29646267269 and 29648003134 for the latter two).
`config.php`, installers, `db/`, and the database were untouched by every run.

## 3. Phase 5.3 — UI/UX redesign (founder-directed, presentation-only)

Grouped/iconed sidebar app shell (same DOM contract — mobile hamburger and all nav guards unchanged),
plain-language pass (job types/statuses humanized in twin PHP/JS maps; jargon moved behind Advanced
reveals), clarity components (page subtitles, stat cards, skeleton loading, toasts, masked-secret reveal,
viewer-local time display), page-level fixes (dashboard column diet + health chips, clients overview with
per-client health, PRG on clients/users/enroll-keys, masked remote password and enrollment keys, deploy
("Add Computers") table cleanup, segmented alerts page with local-time maintenance-window entry, condensed
automation governance strip with every pinned truth-statement preserved verbatim, scroll-preserving Work
Queue refresh). Verified by the full repo-guard suite (512 tests, 0 failures, clean-clone non-root Docker)
and a 5-finder/independent-refuter adversarial review whose 5 confirmed findings were all fixed and
re-verified before merge. No schema, endpoint, permission-gate, or kill-switch change.

## 4. Acceptances and the one activation release

- **Phase 5.1 (Work Queue + Technician Workspace)** — founder-accepted on the live redesigned UI
  (2026-07-18).
- **Phase 5.2 (Live Terminal)** — `terminal.enabled` was flipped ON as an explicit, founder-executed
  activation release (timestamped `config.php` backup taken first; `php -l`, ownership `640
  mpdeploy:www-data`, portal 200 OK, and `['enabled' => true]` all verified). The founder then ran the
  acceptance pass — start/run in PowerShell and cmd, lifecycle states, reload/history restore, offline
  queue honesty, close-and-reopen reconciliation, mobile — and reported **"Everything worked as
  advertised."** Decision: **terminal stays ON.** (Turning it OFF remains a one-line config change and is
  always honored.)

## 5. What this milestone does NOT change

- The **Authenticode wider-rollout gate stays CLOSED** — installers/agent binaries remain unsigned;
  dogfood/canary endpoints only.
- **No automation activation**: `automation.enabled`, `automation.scheduled_enabled`, `ai.enabled`,
  `tools.enabled`, `patch.enabled`, `winget.enabled`, `agent_update.enabled` all remain OFF;
  `automation_approval_decisions` still has zero rows.
- The **two compromised secrets remain unresolved** (`service_secret`; the production DB credential
  question) — tracked in `docs/PHASE_1E2_EC2_REBASELINE_AND_DEPLOY_RETARGET.md`; nothing here resolves
  them.
- Mission Control was not touched; its read-only connection is unchanged.


## 6. Product-release correction

**Product v1.0 is NOT declared.** The June 29 strategic roadmap's cover says "Version 1.0" because that is
the document version, not a product release. The strategic plan defines nine broad phases and did not set a
product-v1.0 cutoff. Current implementation is re-baselined capability by capability in
[`docs/ORIGINAL_ROADMAP_CAPABILITY_BASELINE.md`](../ORIGINAL_ROADMAP_CAPABILITY_BASELINE.md). A future
product-v1.0 declaration requires a founder-approved scope boundary, acceptance criteria, and evidence.
