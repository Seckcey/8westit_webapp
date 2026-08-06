# Phase 6 slice (a) — Vulnerability + USB visibility — Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Read-only security visibility — missing-security-update + curated-app findings computed from existing data, and a USB-storage-presence sensor (agent 1.15.0) — feeding the 6.3 compliance packs.

**Architecture:** Portal PR-1 adds a pure findings library (`lib/vuln.php`) computed on demand from `agent_patch_status.pending_json` + the agents inventory JSON (Amendment A1: no network, no cron, no migration), rendered in a device-page "Security posture" section behind DEFAULT-OFF `vuln.enabled`. Agent PR-2 adds `UsbStorage.cs` on the AvPosture template: policy-driven `sensor_usb_storage`, metric `usb_storage_present`, capability set 14 → 15.

**Tech Stack:** PHP 8.3 (no framework), MySQL 8.0.46, C#/.NET Framework 4.8, node:test repo guards.

## Global Constraints

- Spec: `docs/superpowers/specs/2026-08-06-phase6-slice-a-vuln-usb-design.md` (incl. Amendment A1).
- Every finding label contains verbatim: `Evidence for review — not a scan result`.
- No confident match ⇒ NO finding (honest blanks). USB count 0 IS reported (a real answer).
- No new default alert rules. No autonomous action. Sensing only.
- `vuln.enabled` DEFAULT OFF; absent key must render byte-identical device page.
- Curated app list is code-defined; each entry carries `as_of` (the dated revision of its fixed-version data).
- Portal JSON endpoints follow `agent_live.php` (session auth, 404 for missing/archived).
- Front-end: `textContent`/`createElement` only; bump `MP_ASSET_VER` if app.css/app.js change.
- Pins that MOVE in PR-2 (name each in the PR description): C# harness count (ci.yml ×2 + repo guards), `caps.Length` 14 → 15 (three guards), csproj + Product.wxs → 1.15.0 together, agent metric closed-world key list + `usb_storage_present`, `westy_alert_rule_metric_keys()` + the verbatim list in `portal/tests/westy_drafts_test.php`, capabilities_test count.
- Templates to imitate: `AvPosture.cs` (sensor), `portal/tests/av_posture_test.php` (hermetic suite), `tests/repo/phase6_1a_av_posture.test.js` (guard), `portal/lib/agent_workspace.php:198` area (device page section).

---

### Task 1: `lib/vuln.php` pure core + hermetic suite (PR-1)

**Files:**
- Create: `portal/lib/vuln.php`
- Test: `portal/tests/vuln_test.php` (DB-free; run with the production-shaped harness used by `av_posture_test.php`)

**Interfaces (Produces):**
- `vuln_evidence_label(): string` — returns exactly `Evidence for review — not a scan result`.
- `vuln_security_update_findings(?array $patchStatus, DateTimeImmutable $now): array` — input is the decoded `agent_patch_status` row (`last_scan_at`, `pending_json` list of `{kb,title,classification,severity,reboot_required}`) or null. Returns `[]` when null/no scan/no security items; else one finding `['type'=>'os_updates','security_pending'=>int,'critical'=>int,'oldest_scan_age_days'=>int,'items'=>[{kb,title,severity}...]]` counting only classifications `Security Updates`/`Critical Updates`/`Definition Updates` EXCLUDED (definitions churn daily and are not evidence).
- `vuln_curated_catalog(): array` — code-defined entries: `['match_names'=>[...], 'display'=>..., 'fixed_version'=>'x.y.z', 'as_of'=>'2026-08-06', 'note'=>...]` for Chrome, Edge, Firefox, 7-Zip, Java 8, Adobe Reader.
- `vuln_curated_findings(array $software, array $catalog): array` — `$software` = inventory `software` list (`name`,`version`,`publisher`). Exact-prefix name match + parseable version REQUIRED, else no finding. Version compare via `version_compare()` after normalizing to dotted numerics; unparseable ⇒ skip (honest blank).

- [ ] Write `portal/tests/vuln_test.php` first — cases: label pinned verbatim; null patch row ⇒ `[]`; pending list with 2 security + 1 definition ⇒ `security_pending === 2`; software `Google Chrome 120.0.1` vs fixed `126.0.6478.126` ⇒ 1 finding; version `126.0.6478.126` ⇒ no finding; garbage version `"—"` ⇒ no finding; unknown app ⇒ no finding; every finding array carries `label === vuln_evidence_label()`.
- [ ] Run: `php portal/tests/vuln_test.php` — expect FAIL (functions undefined).
- [ ] Implement `portal/lib/vuln.php` (pure, no I/O, `declare(strict_types=1)`).
- [ ] Run again — expect ALL PASS, and re-run one neighbor suite (`php portal/tests/av_posture_test.php`) unchanged.
- [ ] Commit `feat: 6.2a vuln findings core - evidence-for-review labeling, honest blanks`.

### Task 2: Device page "Security posture" section behind `vuln.enabled` (PR-1)

**Files:**
- Modify: `portal/lib/agent_workspace.php` (Software area, ~line 198) and the classic layout equivalent in `portal/public/agent.php`
- Modify: `portal/config/config.sample.php` (documented `'vuln' => ['enabled' => false]` block)
- Test: extend `portal/tests/vuln_test.php` with a render-gate check (cfg absent ⇒ section function returns without output)

**Interfaces:** Consumes Task 1 functions; Produces `vuln_render_device_section(int $agentId, array $agentRow): void` in `lib/vuln.php` (queries `agent_patch_status` + inventory JSON via `db()`, renders; top of function: `if (!(cfg()['vuln']['enabled'] ?? false)) return;`).

- [ ] Add the gate test (call with switch absent using the suite's cfg shim; assert no output) — run, FAIL.
- [ ] Implement the section: heading "Security posture", the evidence label rendered under the heading, one row per finding, `e()` on every value, USB presence row reads latest `usb_storage_present` sample IF present (omitted row otherwise — the metric won't exist until PR-2 rolls out; the render must not fabricate it).
- [ ] Run suite — PASS; `php -l` both modified files.
- [ ] Commit `feat: 6.2a device Security posture section, DEFAULT-OFF vuln.enabled`.

### Task 3: Repo guard + PR-1

**Files:**
- Create: `tests/repo/phase6_2_vuln_usb.test.js`
- Modify: `.github/workflows/ci.yml` only if the guard glob doesn't already cover `tests/repo/*.test.js` (it does — verify, don't edit).

- [ ] Guard asserts (comment-stripped source reads): `lib/vuln.php` contains no `curl`, `file_get_contents(` with `http`, `fsockopen`, `exec`/`shell_exec`/`proc_open` (closed world: no network, no exec); the verbatim evidence label appears in `lib/vuln.php`; `config.sample.php` documents `vuln` with `'enabled' => false`; no default alert rule for `usb_storage_present` exists in `lib/alerts.php`.
- [ ] Run `node --test "tests/repo/*.test.js"` — expect only the known Windows-local failure(s) (marketing_root_compat; possibly phase6_1c_isolation).
- [ ] Push branch, open **PR-1** (`feat/6.2-vuln-usb-visibility`), description states Amendment A1 (no network/cron/migration) and that NO pins moved; watch CI green.

### Task 4: `UsbStorage.cs` + harness (PR-2, branch `feat/6.2b-usb-agent` off main after PR-1 merges)

**Files:**
- Create: `agent/EightWestAgent/UsbStorage.cs`
- Modify: `agent/EightWestAgent.Tests/Program.cs` (new assertion block), `agent/EightWestAgent/MetricsCollector.cs` + `Worker.cs` (wiring on the AvPosture pattern), `agent/EightWestAgent/EightWestAgent.csproj` + `agent/installer/Product.wxs` (1.15.0 together)

**Interfaces (Produces):** `UsbStorage.Sample(policyEnabled)` → `(int count, string[] models)`; pure seams `UsbStorage.IsRemovableStorage(string driveType, string mediaType, string interfaceType): bool` and `UsbStorage.SanitizeModel(string raw): string` (trim, cap 64 chars, strip control chars) — harness-tested; WMI query (`Win32_DiskDrive` `InterfaceType='USB'`) read-only, wrapped, exceptions ⇒ sample omitted (honest blank), zero devices ⇒ report 0.

- [ ] Read `AvPosture.cs` + its Worker/MetricsCollector wiring and the 6.1a policy strip in `portal/lib/policy.php` before writing anything.
- [ ] Harness tests first (pure seams: classification truth table incl. USB-interface fixed disk ⇒ true is WRONG — removable media OR USB interface external drive rules per AvPosture-style truth table; sanitize cases) — build, run, FAIL count known.
- [ ] Implement; wire metric `usb_storage_present` (instance empty, value = count) + models into the device-detail payload (endpoint-only, like the canary map); policy key `sensor_usb_storage {enabled, interval_minutes}`; capability string appended, set 14 → 15.
- [ ] `dotnet build` + run harness exe — ALL PASS at the new pinned count.
- [ ] Commit `feat: 6.2b agent 1.15.0 - USB storage presence sensor, sensing only`.

### Task 5: PR-2 portal surface + pin lattice

**Files:**
- Modify: `portal/lib/policy.php` (sensor_usb_storage in the agent payload allowlist; NOT in the etag-excluded server-only set), `portal/lib/westy.php` + `portal/tests/westy_drafts_test.php` (vocabulary + parity — NO default rule), `portal/lib/alerts.php` metric label map only (`'usb_storage_present' => 'USB storage devices'`), agent metric closed-world key list in its guard, `tests/repo/phase6_2_vuln_usb.test.js` (sensing-only closed world over `UsbStorage.cs`: forbid `Process.Start`, `Kill(`, `INetFw`, `netsh`, `Registry`, `advapi`, write-mode file APIs), capability guards ×3, ci.yml harness count ×2, `portal/tests/capabilities_test.php` count.
- Test: run `php portal/tests/westy_drafts_test.php`, `php portal/tests/capabilities_test.php`, full repo guards, harness.

- [ ] Tests/guards first where a pin moves (update the pinned numbers deliberately, one commit).
- [ ] Run everything; push **PR-2** with EVERY moved pin named in the description; CI green.

### Task 6: Operational finish (founder-executed dispatches; assistant does the rest)

- [ ] Merge PR-1 → protected deploy (audit → deploy). Merge PR-2 (no deploy needed until its portal files exist — PR-2's portal surface DOES need a deploy: audit → deploy again at the new SHA).
- [ ] Frankie dispatches `sign-release.yml` at the PR-2 merge SHA; download artifact, verify bytes/signature/ProductVersion 1.15.0 INDEPENDENTLY before placement (the 1.14.0 routine).
- [ ] Place templates with `.bak-1.14.0` rollbacks; re-pin `config.php` (`target_version 1.15.0`, both `expected_sha256`); **check the leaf thumbprint — if changed, re-pin `installer_delivery.allowed_thumbprints` (Phase 1D §9 standing rule; the ~3-day cert makes this LIKELY due this time)**.
- [ ] **F6 proof drill:** laptop id 4 UNPLUGGED (on battery) → portal update click → verify the update COMPLETES on battery and `agent_update_stalled` stays 0; then id 2. Record PASS/FAIL honestly — a FAIL reopens F6.
- [ ] USB drill on id 2: policy scoped to device 2, insert stick → count 1 next sample; remove → 0; no sampling on unpolicied devices.
- [ ] Record everything in the roadmap + spec; move `CURRENT_PRODUCTION_SHA`.
