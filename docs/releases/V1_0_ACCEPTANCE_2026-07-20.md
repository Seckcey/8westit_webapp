# Milepost v1.0 — Founder Acceptance Evidence (2026-07-20)

**This is the completed, dated acceptance record cited by the v1.0 declaration.** It executes §5 step 3
of [`../V1_0_RELEASE_BOUNDARY_PROPOSAL.md`](../V1_0_RELEASE_BOUNDARY_PROPOSAL.md) (the P6 founder
acceptance pass) against production `https://support.8westit.com`. Both founders accepted; the raw
evidence trail is the acceptance checklist issue #88 and its comments.

- **Boundary approved:** `V1_0_RELEASE_BOUNDARY_PROPOSAL.md` flipped to APPROVED on merge of PR #93
  (2026-07-20). Hard prerequisites P1–P5 all SATISFIED with evidence (see §2 of that doc).
- **Accepted production code:** `8405e8e04249387f2e9ef9d278724b49a4a071cf` (round-9) — the code running
  in production at acceptance time. This declaration is documentation-only; it deploys nothing and does
  not change the production SHA.

## Row dispositions (checklist #88)

**PASS — verified with live production evidence:**

| # | Surface | Evidence |
|---|---|---|
| 1 | Login + Dashboard | 4 online / 2 offline / 6 total; no console errors |
| 2 | Command palette | Ctrl-K → "RPM-001" filtered → Enter navigated to the device |
| 3 | NOC | KPI/client/site rows plausible; Agent versions 1.6.1×4 / 1.6.0×2; Busiest repopulated |
| 4 | Fleet graphs | 6h/30d/90d redrew with populated CPU/memory/disk series |
| 5 | Baselines | Normal/Learning/Anomalous/No-data states; "detects and reports only" present |
| 6 | Work Queue | 7 ranked items; alert link opened the expected device timeline |
| 7 | Device page | Live tiles updated (CPU 58.7→29.7%), Performance ranges, sane timeline |
| 8 | Alerts status line | Truthfully reports `alerts.escalation` unconfigured/off |
| 11 | Patching | Scan job #47 completed, status refreshed; Export CSV downloaded |
| 12 | Patch install | Defender KB2267602 installed (job #48); post-scan #50 cleared it |
| 14 | Scripts | "Clear temporary files" ran (job #49); run count 27 → 28 |
| 15 | Quick Actions | `tools.enabled` on; Governed Quick Actions surface available and exercised |
| 16 | Live Terminal | `terminal.enabled` on; interactive Console tab runs commands (founder-confirmed) |
| 17 | Remote access | Connect page renders with credentials masked; remote works |
| 18 | Policies | Temp group + `{"monitor_services":["Spooler"]}` assigned; effective-policy preview correct |
| 19 | Service monitoring | `svc_running` samples; Spooler stop → **critical alert at 08:07:31 after the 3-min breach** → restart → **auto-resolved 08:12:31** |
| 20 | Client route | `client.php?id=2` rendered the real client dashboard with sites/devices |
| 21 | Users/admin | Non-admin account showed no admin features (server-side gating confirmed) |
| 22 | Automation posture | `automation` / `automation.scheduled_enabled` / `ai` all Off; `production_ready` false |
| 23 | Kill-switch drill | Restored Spooler; removed temp rule/assignment/policy/group; preview returned to baseline |

**PASS with note:**

- **#9 Alert end-to-end** — the in-app lifecycle is verified: a temporary disk threshold **opened a
  critical alert, was acknowledged from the NOC board at 07:59:58, and auto-resolved at 08:00:30** after
  the rule was removed. **Email delivery failed with SMTP `AUTH failed: 535`** and is **deferred to
  post-1.0** (tracked: [#96](https://github.com/Seckcey/8westit_webapp/issues/96) SMTP credentials,
  [#97](https://github.com/Seckcey/8westit_webapp/issues/97) dispatcher cadence).

**Accepted-dormant** (feature present, gated off by design — a legitimate pass per the checklist):
#10 Reminder chain, #13 Ring health gate, baseline-anomaly alerting, dependency-aware suppression.

## Shipped v1.0 production configuration

Recorded as part of acceptance (turning a kill-switch on is a release; both founders accepted this posture):

- **ON:** `alerts`, `patch`, `winget`, `tools`, `terminal`, `workspace`, `agent_update`, `realtime`.
- **OFF:** `automation` (master + `scheduled_enabled`), `ai`.

This matches the v1.0 boundary: Phase 4 automation ships OFF and AI ships OFF — Milepost monitors and lets
an operator act, but takes **no autonomous action** on endpoints. The version-bound approval layer remains
fail-closed (`automation_approval_decisions` has zero rows).

## Sign-off

- **Frankie** — 2026-07-20 — **accepted** (with note: #9 email deferred post-1.0)
- **Mary** — 2026-07-20 — **accepted**

Recorded on issue #88 (comment 2026-07-20). This completes prerequisite **P6**; all six v1.0 hard
prerequisites (P1–P6) are satisfied.

## Post-1.0 follow-ups (do not block v1.0)

- SMTP alert email — [#96](https://github.com/Seckcey/8westit_webapp/issues/96) /
  dispatcher every-minute cadence — [#97](https://github.com/Seckcey/8westit_webapp/issues/97).
- RT proxy-network durability in compose — [#98](https://github.com/Seckcey/8westit_webapp/pull/98).
- Post-v1.0 backlog: resizable sidebar (#89), device-tile UX (#90), founder future-adds (#91),
  Script Library v1.1 (#92).
