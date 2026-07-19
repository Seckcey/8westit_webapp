# Original Roadmap Capability Baseline

**Baseline date:** 2026-07-18  
**Source:** *Milepost — Product Strategy & Phased Roadmap*, document Version 1.0, June 29, 2026  
**Product-release status:** **PRE-v1.0 — product v1.0 is NOT declared**

The source document's "Version 1.0" is its document version. It defines nine broad product phases but does
not define a product-v1.0 cutoff. This matrix restores that original scope as the planning baseline.

## Classification rules

- **COMPLETE** — the complete original capability is delivered and accepted with repository or production
  evidence.
- **PARTIAL** — meaningful code, infrastructure, or a bounded slice exists, but some original scope,
  activation, rollout, or acceptance is missing.
- **UNBUILT** — no implementation evidence was identified in the repository baseline.
- Classification is deliberately conservative. A bounded sprint may be complete while its parent roadmap
  capability remains partial.

## Summary

| Phase | Original theme | Complete | Partial | Unbuilt | Phase assessment |
|---:|---|---:|---:|---:|---|
| 1 | Real-Time Foundation | 1 | 7 | 0 | PARTIAL |
| 2 | Proactive Monitoring & Smart Alerting | 0 | 3 | 1 | PARTIAL |
| 3 | Patch & Software Management | 0 | 4 | 0 | PARTIAL |
| 4 | Automation & Self-Healing | 0 | 4 | 0 | PARTIAL |
| 5 | Modern Remote Tools & Technician UX | 0 | 2 | 2 | PARTIAL |
| 6 | Security & Compliance | 0 | 0 | 3 | UNBUILT |
| 7 | Broader OS, Mobile & Network Coverage | 0 | 0 | 3 | UNBUILT |
| 8 | Service Operations | 0 | 0 | 2 | UNBUILT |
| 9 | AI Copilot & Autonomous IT | 0 | 1 | 3 | PARTIAL foundation only |
| **Total** |  | **1** | **21** | **14** | **PRE-v1.0** |

## Capability matrix

| ID | Original roadmap capability | Status | Current evidence and remaining scope |
|---:|---|---|---|
| 1.1 | Persistent real-time agent channel with HTTPS polling fallback | **COMPLETE** | Production real-time backend and agent path exist; jobs remain portal-minted and polling remains the supported fallback. |
| 1.2 | Client → Site → Group → Device model with generic policy inheritance | **PARTIAL** | Phase 1F.1 (2026-07-18) delivered the shared core: the full Client→Site→Group→Device schema already existed (`sites`, `device_groups`, `agents.site_id/group_id`, `policies`, `policy_assignments`); the resolver was extracted into one pure, reusable engine with documented deterministic semantics (missing-key=inherit, explicit-null=override, assoc deep-merge, list/scalar replace, `deny` fail-closed union, per-scope priority, missing-ancestor skip, structural cross-client isolation), provenance tracking, 30 hermetic behavioural checks, a repository guard locking the server-only payload/etag exclusions, and an admin-only read-only effective-policy preview (`policy_preview.php`). Phase 1F.2 (2026-07-18) added the authoring surface: admin-only Policies page (groups CRUD + client-matched membership, allowlist-validated policy documents — `thresholds`/`patch_settings` remain unauthorable there — and scoped assignments with etag refresh on every mutation). Still open for COMPLETE: founder visual acceptance of the authoring flow; the `device_groups.parent_id` nested-group design decision; and the "broad reuse across later phases" (2.2 escalation/windows, 4.2 automation scopes), which lands with those phases. See `docs/PHASE_1F1_POLICY_INHERITANCE_CORE.md` + `docs/PHASE_1F2_POLICY_AUTHORING.md`. |
| 1.3 | Modular self-updating agent, secure versioned protocol, health recovery, signed updates | **PARTIAL** | Windows service, versioned real-time protocol, self-update (SHA-256 verified, version-increase-only, host-pinned, decoupled apply), self-heal (stale-binary restart), reconnect/backoff, and service recovery all exist. Phase 1.3 (2026-07-18) extracted the anti-brick self-update guards (version-increase-only + https-host-pin) into pure `UpdateGuards` predicates and added the first unit coverage of them plus the launched/verify backoff and self-heal marker (agent assertion harness; a static repo guard pins the wiring). A visibility slice (2026-07-19) added **fleet running-version visibility**: the NOC's read-only *Agent versions* card (pure `noc_version_snapshot()` — version histogram, not-reported count, below-target count under `version_compare` semantics with unknown versions never counted below target; states explicitly that rollout stays gated). Still incomplete for COMPLETE: a general hot-loaded module system; **production Authenticode signing (GATED — real cert + Mary/Frankie approval)**; capability/feature-flag fleet visibility; and fleet-proven self-update success. See `docs/PHASE_1_3_SELFUPDATE_RELIABILITY.md`. |
| 1.4 | Time-series telemetry store | **PARTIAL** | Metrics ingestion (`agent_metric_samples`), hourly+daily rollups (`agent_metric_rollup`), and tiered retention/pruning all exist. Phase 1.4 (2026-07-18) closed two of the three named gaps: (a) **retention/scale proof** — the window math + prune cutoffs are now a pure, unit-tested `lib/telemetry.php` resolver (the cron routes through it, with a non-destructive `--dry-run` to prove bounds before enabling deletes); and (b) **later-phase consumption** — the previously write-only rollup tables now have their first reader: 30d/90d chart ranges read the hourly/daily aggregates. Still incomplete for COMPLETE: real fleet-scale/retention proof at volume, and the anomaly/baseline consumers (2.x). See `docs/PHASE_1_4_TELEMETRY_RETENTION.md`. |
| 1.5 | API-first control plane with scoped tokens | **PARTIAL** | Agent/service/session APIs and scoped authentication patterns exist. Phase 1.5 slice 1 (2026-07-19) made the control plane **explicit and machine-guarded**: `docs/contracts/CONTROL_PLANE_API_V1.md` inventories all 54 endpoints across seven auth classes (session page/admin, session JSON read/action, agent credential, HMAC service, and a closed public-special list), and `tests/repo/control_plane_contract.test.js` enforces it two-way (every endpoint documented with a truthful class; auth mechanisms contained to their trees; an undocumented or silently-public endpoint fails CI). Still incomplete for COMPLETE: scoped API tokens (schema + security review, approval-gated), an external-integration `/api/v1` surface, and API-first coverage of every technician action. |
| 1.6 | Unified event and job/automation model | **PARTIAL** | Canonical jobs, alerts, and automation records exist and real-time delivery is additive. Phase 1.6 (2026-07-18) made the *implicit* unified event shape explicit: the row→event normalization for the four sources (jobs, alerts, automation_runs, audit keep-list) — previously hand-inlined in `agent_timeline.php` — is now the pure, unit-tested `lib/activity_events.php` (the one common `{ts,source,type,title,severity,status,actor,job_id,alert_id,…}` shape), and the timeline consumes it with byte-identical, leak-safe output. Slice 2 (2026-07-18) unified the *job-mint* side: the hand-inlined `INSERT INTO jobs` (17 sites, five files, four column shapes) is now the pure, fail-closed, unit-tested `lib/jobs.php` (`mp_job_insert()` + the guarded RT→poll demotion), with a repo-wide guard proving the only raw inserts left are the two deliberately-frozen sites (the Phase 4A SHA-frozen script engine and the guard-pinned terminal enqueue); DB behaviour unchanged. Slice 3 (2026-07-19) converged the **RT-first orchestration**: the mint→dispatch→demote/fallback sequence hand-inlined in `agent.php` (queue_job) and `tools.php` (tool_invoke) is now the one `mp_job_dispatch_rt()` (`lib/job_dispatch.php`, injectable RT probes, hermetically proven decision tree; call sites keep auth/audit/messaging and branch on the returned path). Still incomplete for COMPLETE: converging the two hand-mergers (work-queue, workspace summary) onto the event lib, the guard-pinned terminal enqueue's adoption of the dispatcher, and cross-phase patch/security/service-ops/AI orchestration sharing the model. See `docs/PHASE_1_6_UNIFIED_EVENT_MODEL.md` + `docs/PHASE_1_6_2_JOB_MINT_HELPER.md` + `docs/PHASE_1_6_3_RT_DISPATCH_HELPER.md`. |
| 1.7 | AI service layer with governed tool framework | **PARTIAL** | AI-assisted automation and version-bound approval/kill-switch scaffolding exist. The general cross-product tool registry and approved execution layer described by the original roadmap are incomplete. |
| 1.8 | Code-signed MSI plus hardened agent authentication and secret handling | **PARTIAL** | Authentication and secret controls have been hardened, and signing readiness exists. Production binaries remain unsigned and the wider-rollout gate is closed. |
| 2.1 | Broad real-time endpoint health metrics and custom/event-log monitoring | **PARTIAL** | CPU/RAM/per-volume disk, network throughput, SMART health, and temperatures flow through the metrics series channel. Phase 2.1 slice (2026-07-19) added **Windows-service monitoring** riding entirely existing channels: an admin-authored `monitor_services` policy key (strict validation, ≤32 names) → heartbeat directive (best-effort, effective-policy-driven, omitted when empty) → the agent's fail-closed `ServiceWatch` parse + `svc_running` 1/0 samples per watched service (charset parity across authoring/serving/ingest so names survive as instances) → the standard alert engine with a default critical-after-3-stopped-minutes rule. No schema change, no new endpoint. **Reaches endpoints only with a future gated agent rollout** (the code ships in the repo + CI harness now; the MSI remains unsigned and the wider-rollout gate CLOSED). Still incomplete for COMPLETE: process monitoring, custom metrics, and event-log monitoring. |
| 2.2 | Inherited thresholds, maintenance windows, escalation chains, and email/SMS/push/Slack/Teams delivery | **PARTIAL** | Inherited thresholds already resolve through the 1F policy engine (`alert_thresholds_for_agent()` → `effective_policy_for_agent()`); maintenance windows and email + Slack/Discord/Telegram/generic-webhook delivery exist. Phase 2.2 slice (2026-07-19) added the **escalation-chain core**: a DEFAULT-OFF unacked-alert reminder chain (`alerts.escalation` config absent = byte-identical behaviour) — pure `lib/alert_reminders.php` decisions (fail-closed config parsing, clamped floors, once-only or repeating cadence, critical-only default), swept by the existing dispatch cron through the existing outbox (same recipients/channels/backoff; acked alerts excluded; maintenance-symmetric; no schema change). A follow-up slice (same day) added the **Microsoft Teams channel** (`'teams'` webhook type → Adaptive Card envelope via a pure, injection-safe payload builder in `lib/webhook_payloads.php`; same https-only enqueue rule and outbox). Still incomplete for COMPLETE: multi-tier escalation targets (notify person B after person A), SMS/push channels, and founder-configured production use. |
| 2.3 | Dynamic baselines, anomaly detection, and dependency-aware suppression | **PARTIAL** | Phase 2.3 slice 1 (2026-07-19) built the **dynamic-baseline core + anomaly review surface**: pure `lib/baseline.php` learns each device's own baseline from 14 days of hourly rollups (mean/σ overall and per hour-of-day, so a nightly backup spike is normal at 02:00), with fail-honest guards (≥3 days history before classifying; σ floor so flat series can't scream; an absolute-deviation floor so statistical-but-trivial deviations stay quiet); read-only `baselines.php` reports anomalous/elevated/normal/learning/no-data per device. **Detects and reports only — raises no alert, suppresses nothing.** Hermetic suite proves the statistics + classification tiers. Still incomplete for COMPLETE: baseline-driven alerting (approval-gated — changes what operators get paged for), dependency-aware suppression, and broader metric coverage beyond CPU/Memory. |
| 2.4 | NOC dashboard, per-client health views, and telemetry performance graphs | **PARTIAL** | Fleet dashboard and per-client health views exist. Phase 2.4 slice 1 (2026-07-19) added the **NOC dashboard** (`noc.php` + `noc_data.php`, pure `noc_snapshot()` in `lib/noc.php`): fleet KPIs, a per-client worst-wins health rollup (critical/warning/ok), the busiest-devices-now list, and the first **fleet-level** performance graphs (fleet-avg CPU/Memory + busiest-device CPU per bucket; raw for short ranges, the hourly/daily rollups for 30d/90d) drawn by the shared chart renderer via a src override. Read-only; hermetic snapshot suite + repo guard. Still incomplete for COMPLETE: NOC workflow features (acknowledge/assign from the board), per-site drill-down, and richer non-% gauge graphing. |
| 3.1 | Windows and third-party patching plus software deployment/uninstall | **PARTIAL** | Windows Update scan/report and winget actions exist. Full third-party coverage and complete deployment/uninstall behavior remain incomplete. |
| 3.2 | Approval, ring rollout, health gates, and automatic rollback | **PARTIAL** | Patch scheduling/rollout foundations exist (rings, bake time, max_failure_pct auto-halt, manual rollback recourse). Phase 3.2 slice (2026-07-19) added **health-gated ring promotion**: a DEFAULT-OFF gate (`patch.rollout_health_gate` config absent = byte-identical behaviour) that HOLDS promotion to the next ring while the current ring's devices carry active (open/acked) alerts — critical-only by default, `block_on 'any'` optional; pure fail-closed decision lib (`lib/patch_health_gate.php`), applied at the cron's single ring-advance point; it only ever holds (re-checked each tick), never halts or mutates, and the auto-halt is unchanged. Still incomplete for COMPLETE: automatic rollback, richer health signals (baseline anomalies, job failures) feeding the gate, and founder-configured production use. |
| 3.3 | Reboot control, maintenance schedules, and client/site compliance reporting | **PARTIAL** | Some scheduling and update status exist. The complete reboot-control and compliance-reporting workflow remains incomplete. |
| 3.4 | Software inventory and license tracking | **PARTIAL** | Software inventory exists. License ownership, entitlement, and compliance tracking are incomplete. |
| 4.1 | Versioned multi-language script library with parameters, secrets vault, and schedules | **PARTIAL** | Script library, safety review, and scheduled-script foundations exist. Complete multi-language execution, parameters, versioning, and a secrets vault are not accepted at original scope. |
| 4.2 | Event-driven automation, visual builder, and reusable policy scope | **PARTIAL** | Event rules and automation UI/code exist. Controlled activation is unfinished and the complete visual/policy-scoped builder remains incomplete. |
| 4.3 | AI-assisted script generation, review, explanation, and triage | **PARTIAL** | AI-assisted automation/script review scaffolding exists behind gates. Complete accepted production behavior remains unfinished. |
| 4.4 | Guarded self-healing playbooks with approval tiers | **PARTIAL** | Playbooks, review surfaces, containment, and version-bound approvals exist. No automation has been approved for unrestricted use; controlled activation and production acceptance remain. |
| 5.1 | Background terminal, files, services/process/tasks, registry, events, and software tools | **PARTIAL** | The Live Terminal slice is founder-accepted and enabled. File, service/process/task, registry, event-viewer, and software-management tools remain incomplete or unbuilt. |
| 5.2 | Resilient attended remote with multi-monitor, recording, and audit | **PARTIAL** | RustDesk remote-in works through the existing relay. The original hardening, session recording, and complete session-audit scope remain incomplete. |
| 5.3 | Technician mobile app for alerts, actions, and remote access | **UNBUILT** | No accepted iOS/Android technician application exists. Responsive web UI is not the planned native/mobile app capability. |
| 5.4 | Global command palette and keyboard-first technician workflow | **UNBUILT** | Individual keyboard interactions exist, but the original cross-product command palette is not implemented. |
| 6.1 | EDR/AV integration, ransomware behavior/canaries, and governed host isolation | **UNBUILT** | No accepted Phase 6 implementation evidence was identified. |
| 6.2 | Vulnerability scanning/remediation, encryption, USB control, and MFA enforcement | **UNBUILT** | No accepted Phase 6 implementation evidence was identified. |
| 6.3 | CIS security baselines, compliance reports, and audit trails for HIPAA/PCI/CMMC/SOC 2 | **UNBUILT** | General audit logging exists, but the original security-baseline and compliance product capability is not implemented. |
| 7.1 | macOS and Linux agents on the shared modular framework | **UNBUILT** | The shipping agent is Windows-only. |
| 7.2 | iOS/Android mobile-device management | **UNBUILT** | No accepted MDM implementation evidence was identified. |
| 7.3 | SNMP discovery/topology plus server, hypervisor, cloud, website, certificate, and SaaS monitoring | **UNBUILT** | No accepted broad-estate discovery and monitoring implementation evidence was identified. |
| 8.1 | Help desk/ticketing, alert-created tickets, time tracking, and SLAs | **UNBUILT** | No Milepost service-operations implementation matching the original scope was identified. Mission Control remains a separate product and is not substituted here. |
| 8.2 | Branded client portal and automated reports/QBRs from telemetry | **UNBUILT** | No Milepost implementation matching the original scope was identified. Mission Control remains separate and read-only. |
| 9.1 | Natural-language fleet queries across telemetry | **UNBUILT** | No accepted fleet-query copilot exists. |
| 9.2 | Agentic remediation chaining governed tools with approval and audit | **PARTIAL** | Governed actions, kill switches, and version-bound approval foundations exist. A copilot that reasons across and chains those tools is not implemented or activated. |
| 9.3 | Predictive failure and AI-driven anomaly detection | **UNBUILT** | No accepted predictive-failure or anomaly-learning capability exists. |
| 9.4 | Auto-documentation/runbooks, AI client reports, and Tier-1 autopilot | **UNBUILT** | No accepted implementation evidence was identified. |

## Original KPI evidence

The original roadmap names one primary KPI per phase. None has a founder-approved target report proving phase
acceptance at the original scope. Command latency and individual feature tests exist, but they are not a
substitute for the roadmap KPI evidence.

| Phase | Original KPI | Current evidence status |
|---:|---|---|
| 1 | Command round-trip < 1 s; agent auto-update success > 99% | **UNVERIFIED as a fleet acceptance metric** |
| 2 | Actionable-alert ratio; MTTA | **UNVERIFIED** |
| 3 | Patch compliance; failed-patch/rollback rate | **UNVERIFIED at original scope** |
| 4 | Percentage of incidents auto-resolved | **UNVERIFIED; controlled activation incomplete** |
| 5 | Time-to-connect; remote-session reliability | **UNVERIFIED as an acceptance metric** |
| 6 | Mean time to remediate critical vulnerabilities | **UNBUILT / UNVERIFIED** |
| 7 | Percentage of client estate covered | **UNBUILT / UNVERIFIED** |
| 8 | Percentage of tickets auto-created from telemetry | **UNBUILT / UNVERIFIED** |
| 9 | Percentage of workload handled autonomously | **UNBUILT / UNVERIFIED** |

## Release consequence

The July 18 EC2/deployment/UI work remains a successful production milestone. It does not satisfy the
original roadmap as a product-v1.0 release. The next planning pass must turn the PARTIAL and UNBUILT rows
into dependency-ordered, bounded sprints and define a founder-approved product-v1.0 acceptance boundary
before any future v1.0 declaration.
