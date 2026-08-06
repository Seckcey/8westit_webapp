# Phase 6 slice (a) — Vulnerability + USB visibility (sensing only) — DESIGN

> **STATUS (2026-08-06): BUILT, MERGED AND DEPLOYED — but NOT enabled, and the agent half is NOT
> rolled out.** PRs #238 (portal findings surface), #239 (agent 1.15.0 USB sensor + policy/pin
> lattice), #240 (classification token-matching fix), #241 (the `cfg()`-arity hotfix). Production is
> at `68882d83…`. **`vuln.enabled` is OFF and no policy enables `sensor_usb_storage`**, so nothing in
> this slice is running. Remaining, in order: sign agent 1.15.0 (founder-dispatched), place templates
> + re-pin `config.php`, roll out **with the laptop deliberately ON BATTERY** (that rollout is also
> the F6 proof drill), run the USB drill, then decide separately whether to flip `vuln.enabled`.
> Three defects were found after the per-task reviews passed — one by CI, one by a 34-agent
> adversarial verification pass, and one production fatal found by executing the deployed code. All
> three, and the lessons, are recorded in the roadmap's slice-(a) entries.

**Approved by Frankie 2026-08-06 (chat).** Scope source: `docs/PHASE_6_KICKOFF.md` §3 "6.2 starter".
Founder rulings taken in the brainstorm: (1) CVE approach = **OS-first + curated apps** (no broad NVD
name-matching); (2) agent half ships tonight as **1.15.0**, and its rollout doubles as the **F6
battery proof drill** (laptop deliberately on battery during the self-update).

## 1. Purpose

Inventory-driven security visibility, honestly labeled, feeding the 6.3 compliance packs:

- **Missing-security-updates + curated-app findings (portal only).** Nightly cron downloads
  Microsoft's monthly security-update catalog and a small curated high-risk-app list, stores them in
  reference tables, and computes per-device findings from inventory we already hold. Every finding is
  labeled **"evidence for review — not a scan result"**. No confident match ⇒ **no finding** (honest
  blanks applied to CVEs).
- **USB storage presence (agent 1.15.0).** A 6.1a-template sampled sensor: policy-driven,
  default-off, sensing only. Metric `usb_storage_present` = count of attached removable storage
  devices; device detail lists model names only. Never file names or contents. `0` is a real answer
  and is reported (not a blank — absence of USB devices is the datum).

## 2. Non-goals (binding)

No blocking/encryption/enforcement (a later, separately approved slice). No "vulnerability scanner"
claims anywhere in UI or reports. No broad NVD name-matching. No new default alert rules — both
metrics are informational; alerting is a later decision. No autonomous action. No new event dialects
(R2: any activity rows go through `lib/activity_events.php`).

> **Amendment A1 (2026-08-06, pre-implementation recon).** The planned nightly MSRC fetch, the
> `vuln_catalog_sync.php` cron, and all three new tables are **dropped**. Reason: Phase 3's
> `agent_patch_status.pending_json` already stores each device's pending Windows updates with
> `{kb, title, classification, severity, reboot_required}`, so missing-security-update findings
> compute directly from existing data; the curated app list is code-defined with dated
> fixed-version constants updated via ordinary PRs. Result: **no network egress, no migration, no
> cron** — a strictly smaller, safer slice with the same visible outcome. `lib/vuln.php` computes
> findings on demand from `agent_patch_status` + the inventory JSON. The §3 table below is
> superseded to that extent; everything else stands.

## 3. Components

| Unit | What it does | Depends on |
|---|---|---|
| `portal/cron/vuln_catalog_sync.php` | CLI-only nightly fetch of the MSRC monthly security-update data + curated app list; upserts reference tables. The ONLY component with network egress (Microsoft's public API). Fails closed and quiet: on fetch error, keeps yesterday's catalog and logs. Gated on `vuln.enabled`. | `lib/bootstrap.php`, `lib/vuln.php` |
| `portal/lib/vuln.php` | Pure matching logic: `vuln_missing_updates(deviceInventory, catalog)` and `vuln_curated_findings(softwareList, curatedCatalog)`. Deterministic, no I/O, hermetically tested. Curated list = code-defined array (app → version-extraction + fixed-version data), starting small: Chrome, Edge, Firefox, 7-Zip, Java 8, Adobe Reader. | nothing (pure) |
| Migration `2026-08-06_phase6_vuln.sql` | Two reference tables (`vuln_catalog`, `vuln_curated_apps` — global, correctly tenant-shared) + `vuln_device_findings` keyed by `agent_id` (later `tenant_id` additive). MySQL 8.0.46-safe, block comments, FK names `fk_<table>_<col>`, applied ONLY via the protected path. | — |
| Device page "Security posture" section + fleet column | Read-only render of findings + USB presence, evidence-for-review labeling, honest blanks. JSON endpoints follow the `agent_live.php` session-auth pattern. | `lib/render.php`, `lib/vuln.php` |
| Agent `UsbStorage.cs` (1.15.0) | Removable-storage enumeration (WMI/SetupAPI read-only), count + sanitized model names; collector/Worker wiring on the 6.1a pattern; capability set 14 → 15; closed-world repo guard pinned (no Process.Start, no registry writes, read-only enumeration). | agent policy chain |
| Westy vocabulary | `usb_storage_present` added to `westy_alert_rule_metric_keys()` AND the verbatim list in `portal/tests/westy_drafts_test.php` (parity guard) — added to vocabulary but NO default rule ships. | `lib/westy.php` |

## 4. Kill switches / activation

- `vuln.enabled` (config.php, DEFAULT OFF): gates the cron fetch AND the portal surface.
- USB sensor: policy opt-in (nothing sampled until a policy enables `sensor_usb_storage`), same
  handshake shape as 6.1a. Creating the policy never enables it (the 4A.2 rule).
- Flipping either ON in production is a release requiring founder approval.

## 5. Pin moves (named here, named again in each PR)

C# harness count (ci.yml ×2 + repo guards), `caps.Length` 14 → 15 (three guards), csproj 1.15.0
(+ Product.wxs together), agent metric closed-world key list gains `usb_storage_present`, Westy
vocabulary + parity pins, capabilities_test count.

## 6. Testing / acceptance

- Hermetic PHP suite for `lib/vuln.php` (fixture catalog, no network), including: no-confident-match
  ⇒ zero findings; stale-catalog behavior; labeling text pinned.
- C# harness: USB seam pure tests; closed-world guard.
- Founder-witnessed finish: 1.15.0 signed release; **laptop updates while ON BATTERY** — proves F6;
  USB drill: insert a USB stick → count rises next sample; remove → falls; nothing sampled on
  devices without the policy.
- Honest limits recorded at the end, whatever they turn out to be.

## 7. Sequencing

PR-1: portal (lib/vuln.php + cron + migration artifact + UI + tests + guards).
PR-2: agent 1.15.0 (UsbStorage + wiring + pins) + its portal policy surface.
Then: protected deploy; signed release 31xxx…; thumbprint re-pin per Phase 1D §9 if the leaf
changed; templates + config pins; rollout id 4 first (ON BATTERY, the F6 proof), then id 2.
