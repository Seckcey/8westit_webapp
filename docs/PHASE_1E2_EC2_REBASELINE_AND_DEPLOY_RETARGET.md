# Phase 1E.2 — EC2 Production Re-baseline & Protected-Deployment Retargeting

**Status: repository + operator procedure PREPARED (this is Prompt 1). NOT installed, NOT audited, NOT
adopted, NOT deployed.** This sprint retargets the Phase 1E protected deployment model from the obsolete
HostGator/cPanel layout to the founder-confirmed AWS EC2 layout, adds a fail-closed first-EC2 **adopt**
(state-only bootstrap), and closes out the migration inventory. It **prepares the repository and the operator
procedure only.** It does **not** install the receiver, change any GitHub configuration, audit production,
create deployment state, or deploy application code.

> **The migrated EC2 tree is NOT yet an accepted protected-deployment baseline.** It derives from accepted
> production `28b8d537fa7ef8e2f2a813b980ce34b7cb27bf15` (`expected_current_sha=28b8d537fa7ef8e2f2a813b980ce34b7cb27bf15`),
> but it has not passed the protected-deployment audit. Acceptance requires a **read-only audit** and a
> **controlled adoption** (Prompt 2). Do not claim EC2 is accepted without that evidence.

This document is the design and the operator runbook. The Phase 1E security design is **unchanged**; only the
paths and one new state-only mode are added. See also [`PHASE_1E_PROTECTED_PRODUCTION_DEPLOYMENT.md`](PHASE_1E_PROTECTED_PRODUCTION_DEPLOYMENT.md).

---

## 1. Founder-confirmed EC2 platform and paths (2026-07-17)

| Term | Value |
|---|---|
| Platform | AWS EC2 — Ubuntu 24.04 LTS, Apache, PHP 8.3.x, MySQL 8.0.46 (no cPanel, no LiteSpeed) |
| Production URL | `https://support.8westit.com` |
| **Repository source path** (in this repo, not a server path) | `portal/public` (the deployable public web dir) |
| **EC2 application root** (contains `lib/ public/ resources/ cron/ config/`) | `/srv/8west/apps/milepost/current` |
| **Apache DocumentRoot** | `/srv/8west/apps/milepost/current/public` (application root + `/public`) |
| **External application-log location** | `/srv/8west/logs/applications` |
| **Deployment state / backups / locks** (outside the app root) | `/srv/8west/apps/milepost/deploy-state/` |
| **Canonical cron definition** | `/etc/cron.d/milepost` (the five canonical scripts) |
| **Installer storage** (if outside the deployable tree) | `portal/installers/` in the repo; served OUTSIDE the DocumentRoot on EC2 |

The EC2 data volume is mounted beneath `/srv/8west`; MySQL and operational logs use the data-volume design.
Historical HostGator paths (`public_html/8westit/webapp/portal…`, `/home1/qygiabte/…`) are **no longer the
production target** and appear in this repository only as clearly-labelled history.

---

## 2. What changed vs. Phase 1E (retargeting)

The Phase 1E trust model, gates, archive defenses, rollback, and receipt design are **retained unchanged**.
Only the following changed:

- **`MP_PUBLIC_HTML_ROOT` → `MP_DOCROOT`.** On HostGator the served root (`public_html`) was an **ancestor**
  of the application root, and the tooling required "portal is under public_html." On EC2 the served root is
  the application root's **`public/` child**. The relationship therefore **inverts**: the tooling now
  requires the DocumentRoot to be **exactly `<application-root>/public`** (`mp_docroot_matches_approot` in
  `tools/deploy/lib.sh`).
- **Containment is now "outside the application root."** Deploy state, backups, locks, and the receiver
  tooling must resolve **outside `MP_PORTAL_ROOT`** (the application root). Because the DocumentRoot is a
  child of the app root, this is strictly stronger than the old "outside public_html" rule — sensitive files
  can never live in the deployable **or** the web-served tree.
- **Broad-root denylist (new).** The application root and DocumentRoot are refused if they resolve to a
  broad/critical path — `/`, `/srv`, `/srv/8west`, `/srv/8west/apps`, `/srv/8west/apps/milepost`, `/home`,
  `/usr`, `/var`, `/tmp`, `/etc`, … — or to anything shallower than four path segments
  (`mp_root_is_broad`). The tooling cannot target a broad path even if `receiver.conf` is misconfigured or a
  value leaks from the environment.
- **`adopt` mode (new).** A state-only first-EC2 bootstrap (see §4).

The **approved deployable set is unchanged**: `portal/{lib,public,resources,cron}` mapped to app-root-relative
`lib/ public/ resources/ cron/`. `config.php`, `portal/installers/**`, `portal/db/**`, tests, binaries, and
everything else are excluded by construction and by guard.

The **roots remain the sole authority of the server-side `receiver.conf`** (script-local, never
client-redirectable). No GitHub variable can redirect where a deploy reads or writes. The EC2 values live in
[`../tools/deploy/receiver.conf.example`](../tools/deploy/receiver.conf.example).

---

## 3. Retained Phase 1E security properties (verbatim invariants)

Every one of these holds on EC2 exactly as it did on HostGator:

- **Manual `workflow_dispatch` only** — no push/PR/schedule/release/`workflow_run`/`pull_request_target`
  trigger; deployment code never runs in a PR context.
- **Main-only** — the workflow refuses outside `refs/heads/main` and the `milepost-production` environment
  restricts the deployment branch to `main`.
- **Exact-SHA confirmation** — `expected_sha` is 40-hex and equals `github.sha` (for audit/deploy);
  `github.sha` is confirmed to be the current `main` tip via the authenticated REST API (the checkout uses
  `persist-credentials: false`, so `git fetch` cannot authenticate).
- **Green push-CI requirement** — the latest completed push-event `ci.yml` run for the gated SHA must be
  `success` (a newer failure after an older success refuses).
- **Protected GitHub environment** — `milepost-production` scopes the SSH secrets to the deploy job and
  limits the deployment branch to `main`. (This private-repo plan exposes no required-reviewer rule; there is
  no independent reviewer gate — deployment is gated by the technical checks + the exact confirmation phrase.)
- **Restricted SSH forced command** — the deploy key's `authorized_keys` line runs `receiver.sh` with
  `no-pty,no-agent-forwarding,no-port-forwarding,no-X11-forwarding,no-user-rc`; the receiver accepts only the
  fixed protocol commands and rejects every other `SSH_ORIGINAL_COMMAND`.
- **No interactive shell for the deployment key** — no PTY, no SCP, no password auth; the archive arrives on
  stdin, size-capped before it is fully accepted.
- **Strict release manifest** — baseline/changed/deletions manifests, each validated for safe app paths,
  64-hex sha256, sizes, approved git modes (644/755 only), no duplicates/case-collisions, no forbidden
  extensions.
- **Tar-bomb and path-traversal defenses** — compressed-size ceiling; capped decompression to a plain tar
  with full gzip-pipeline status checked; member-count / per-file / total-byte caps; type gate (only regular
  files + dirs — symlinks/hardlinks/devices/fifos/sockets/sparse rejected); name gate (only
  `files/{lib,public,resources,cron}/**` + the four manifests; no absolute/traversal/backslash/control
  characters); independent post-extraction re-confirmation.
- **Deployment locking** — an exclusive `mkdir` lock with an ownership token, acquired **before** the
  state/baseline gate and held through backup, apply, acceptance, receipt, and the atomic state commit;
  released only by its owner.
- **External deployment state** — the current-commit state file resolves outside the application root.
- **External backups** — every replaced/deleted file is backed up, timestamped, outside the application root,
  before any write.
- **Exact-current-SHA drift protection** — deploy refuses unless the remote state equals
  `expected_current_sha` **and** the whole live deployable tree matches the `expected_current` baseline
  exactly (or, with no state file yet, the live tree matches the baseline exactly — audit-first bootstrap; a
  historical hybrid is never bootstrapped).
- **Audit-only mode** — read-only; validates the archive/manifests, compares baseline vs live (reporting
  MISSING/MISMATCH/UNEXPECTED/SPECIAL, path-only), reports `config.php`'s SHA-256 only, and changes nothing.
- **Automatic rollback on failed verification** — any failure before the atomic state commit restores
  replaced/deleted files (exact content, mode, link count), removes newly-created files and temp siblings,
  restores/removes the state file, and the rollback is then **verified**; an incomplete rollback fails loudly
  (`ROLLBACK INCOMPLETE`), preserves the backup, never advances state, and exits non-zero.
- **No `config.php` changes** — `config.php` is only ever hashed; the deploy asserts it is byte-identical
  before and after, and never writes it.
- **No installer changes** — installers are never packaged, uploaded, or modified.
- **No migration / database changes** — the portal deploy path runs no SQL and touches no database. (The
  separate, fixed-selection Phase 4A.4 migration mechanism is unchanged and is never an arbitrary-SQL
  console; it does not run in adopt mode.)
- **No feature-flag changes** — no kill-switch is flipped; `installer_delivery.mode` stays `legacy`; the
  Authenticode wider-rollout gate is untouched.
- **No Mission Control access** — nothing in this workflow reads, writes, or connects to any Mission Control
  resource.
- **Secret-free receipts and logs** — receipts carry SHAs, counts, timestamps, and roots only; no credential,
  connection string, SQL body, key, or token; no `set -x` anywhere in the tooling.

---

## 4. First-EC2 bootstrap / adoption procedure (read-only audit → controlled adopt)

The migrated EC2 tree must be **adopted** before any deploy. Adoption is deliberately **separate** from
deploying code, and it is **fail-closed**.

**Order of operations (Prompt 2, operator-driven; each is a separate manual dispatch):**

1. **Read-only audit FIRST.** Dispatch the workflow in **`mode: audit`** with
   `expected_current_sha=28b8d537fa7ef8e2f2a813b980ce34b7cb27bf15` and `expected_sha=<current main tip>`. This
   builds the delta `28b8d537… → main`, carries the baseline of the deployable tree at `28b8d537…`, and
   compares it against the live EC2 tree. It **changes nothing**. If the live tree byte-matches the accepted
   baseline → `AUDIT OK`. If not → a **secret-free discrepancy report** (MISSING/MISMATCH/UNEXPECTED/SPECIAL,
   path-only) and a non-zero exit. **A mismatch is a STOP:** do not reconcile, delete, overwrite, or deploy —
   escalate for an approved reconciliation plan.
2. **Controlled adopt (state-only).** Only after a clean audit, dispatch **`mode: adopt`** with
   `expected_sha == expected_current_sha == 28b8d537…` and the exact confirmation phrase
   **`ADOPT MILEPOST EC2 BASELINE`**. Adoption:
   - is **read-only w.r.t. the deployable tree and `config.php`** — it never writes, deletes, or `chmod`s any
     deployable file, and asserts `config.php` is byte-identical;
   - **writes ONLY the external state file** (atomically), and only when **no state file exists yet** and the
     live tree matches the accepted baseline **exactly** (target must equal `expected_current` — a no-op
     release);
   - **never invents or overwrites an already-recorded accepted SHA** — if a state file already exists, it
     refuses;
   - on a mismatch, prints the secret-free discrepancy report and **writes nothing**;
   - writes a bounded, secret-free adoption receipt under the backup root.

   Adoption is gated exactly like a deploy except it records the accepted production SHA (which legitimately
   trails the main tip) instead of the main tip, and it deploys no code. The gate requires
   `expected_sha == expected_current_sha`, a green latest push-CI run for that SHA, main-only dispatch, the
   protected environment, and the adopt confirmation phrase. A migration or migration-recovery selection
   **must not** accompany an adopt (the workflow refuses it).
3. **First real deploy (later).** Once state is `28b8d537…`, a normal `mode: deploy` advances production
   through the usual gated path. Because the deployable tree at `28b8d537…` is byte-identical to `main`, the
   first post-adoption deploy is a runtime no-op for the portal.

**Adoption cannot mutate the live deployable tree, and refuses mismatched content** — those are enforced in
code (`tools/deploy/remote_apply.sh` adopt mode) and proven by the harness scenarios `adopt_success`,
`adopt_state_exists`, `adopt_mismatch`, `adopt_target_not_current`, and by
`tests/repo/ec2_deployment_target.test.js`.

---

## 5. Fail-closed conditions (the tooling refuses, by construction)

The retargeted tooling fails closed if:

- the expected application root is **absent** or is not a real directory (or is a symlink);
- the **DocumentRoot relationship is wrong** (not exactly `<application-root>/public`), or the DocumentRoot is
  absent / a symlink;
- required **external state/backup directories are absent or unsafe**;
- the target **crosses a symlink** (any symlinked component in a live path, or a symlinked app root /
  DocumentRoot);
- **ownership or permissions** violate the documented contract (exact 644/755 live modes; link count 1);
- the **current deployment state cannot be proven** (state file malformed, or the live tree drifted from the
  expected_current baseline);
- the release contains an **unexpected file** (any staged file not in the changed manifest; any archive entry
  outside the allow-list);
- **config, installers, migrations, database files, backups, logs, or secrets** would enter the release;
- the **production target differs from the exact approved root** — a broad path (`/`, `/srv`, `/srv/8west`,
  `/home`, …) or any caller-supplied arbitrary directory is refused.

---

## 6. Operator installation on EC2 (Prompt 2 — do NOT do in Prompt 1)

> None of this is performed in Prompt 1. It is the Prompt-2 operator procedure.

1. **Install the deploy tooling on EC2**, OUTSIDE the application root — e.g. copy `tools/deploy/` to
   `/srv/8west/apps/milepost/deploy/`. Create `/srv/8west/apps/milepost/deploy-state/` (state + backups),
   outside the app root, writable only by the deploy account.
2. **Write the script-local `receiver.conf`** beside `receiver.sh` from
   [`../tools/deploy/receiver.conf.example`](../tools/deploy/receiver.conf.example) with the EC2 values
   (`MP_PORTAL_ROOT=/srv/8west/apps/milepost/current`, `MP_DOCROOT=/srv/8west/apps/milepost/current/public`,
   `MP_BACKUP_ROOT` + `MP_STATE_FILE` under `deploy-state/`, `MP_BASE_URL=https://support.8westit.com`).
   `chmod 600 receiver.conf`.
3. **Generate a dedicated Ed25519 deploy key**; install it in the deploy account's `authorized_keys` with the
   forced command `command="/srv/8west/apps/milepost/deploy/receiver.sh",no-pty,no-agent-forwarding,no-port-forwarding,no-X11-forwarding,no-user-rc …`.
4. **Pin the EC2 host key** for `MILEPOST_SSH_KNOWN_HOSTS` from a trusted source (not trust-on-first-use).
5. **Configure the `milepost-production` GitHub environment** (secrets: `MILEPOST_SSH_PRIVATE_KEY`,
   `MILEPOST_SSH_KNOWN_HOSTS`; variables: `MILEPOST_SSH_HOST`, `MILEPOST_SSH_PORT`, `MILEPOST_SSH_USER`). The
   approved roots are **not** GitHub variables — they are `receiver.conf`'s sole authority.

---

## 7. The exact, bounded Prompt-2 plan

1. **Read-only EC2 audit** — dispatch `mode: audit`, `expected_current_sha=28b8d537…`, `expected_sha=<main
   tip>`; confirm `AUDIT OK` (or STOP on a discrepancy report).
2. **Receiver installation + GitHub environment** — §6, by Frankie, outside the repository.
3. **Protected bootstrap / adoption** — dispatch `mode: adopt` with the `ADOPT MILEPOST EC2 BASELINE` phrase;
   confirm state recorded as `28b8d537…`, no code deployed, `config.php` untouched, adoption receipt written.
4. **Acceptance** — an authenticated visual check that the portal is healthy on EC2; then the first real
   `mode: deploy` (a runtime no-op for the portal) to exercise the full gated path once, or defer to the next
   substantive release.

**Not in scope for either prompt without separate approval:** `service_secret` rotation (blocked on the RT
host), DB-credential replacement (a Mission Control-coordinated cutover action), any automation activation,
any agent/installer change, and the post-adoption **runtime** retargeting of the `.user.ini` log path and the
`portal/cron/*.php` header comments to the EC2 layout.

---

## 8. Boundaries observed in Prompt 1

No SSH to EC2; no HostGator access; no Mission Control access; no DNS/Apache/MySQL/cron/firewall/security-group
/user/sudoer/permission/service change; no receiver created or installed on the host; no GitHub environment,
secret, variable, key, or branch-protection change; the production workflow was not run; no deploy; no
migration applied; no secret rotated; no automation activated; no agent or installer behavior changed; and no
next product feature begun.
