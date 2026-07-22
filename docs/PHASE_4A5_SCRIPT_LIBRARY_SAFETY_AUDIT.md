# Phase 4A.5 — Script Library Safety Audit (read-only)

**Status: implemented in code; read-only; activates nothing; `production_ready` remains false. Phase 4A
remains incomplete.** This slice adds a read-only surface that classifies the RISK POSTURE of every saved
library script, so an operator can review what is dangerous BEFORE any future, separately-approved controlled
activation. It approves nothing, enables nothing, deploys nothing, runs nothing, and changes no execution
engine.

It is the natural next non-activating step in Phase 4A. The readiness snapshot
(`phase4_readiness_snapshot()` in `portal/lib/automation.php`) already flags the **script library** as
`audit_pending` — "exists in code, still requires a Phase 4A production-safety review." Phase 4A.3 reviewed
schedule/automation *posture* but listed scripts only as metadata + a "referenced" flag; it never classified
script *content* risk. This slice fills exactly that gap. It does not itself decide the review outcome — a
human still does — and it flips no gate.

---

## 1. What it delivers

A GET-only page at `portal/public/script_audit.php` (linked from the Automatic Fixes hub, alongside the 4A.3
review and the 4A.4 approvals links), driven entirely by the PURE `script_safety_snapshot()` in
`portal/lib/script_audit.php`. For every saved script it surfaces, at a glance:

- **Content risk signals** — heuristic categories detected in the script body: destructive file operations,
  service/process disruption, shutdown/reboot, registry deletion/write, security-tooling/firewall/boot
  changes, remote download / dynamic execution, privilege elevation, account/group management, and
  encoded/obfuscated commands.
- **AI provenance & review** — whether the script is AI-generated and whether it is **AI-approved**; an
  AI-generated script that is not approved is flagged "AI-generated and not AI-approved".
- **Declared risk level** — low / medium / high, or **undeclared** when none is set.
- **Execution reach** — whether the script is referenced at all, and specifically whether it is reachable by
  an **enabled** schedule or automatic fix (the highest-reach case).
- **Attention** — a review-priority hint (high / elevated / baseline). "High" means a script that carries
  risk signals, is AI-unreviewed, or is declared high risk **and** is already reachable by an enabled
  schedule or automatic fix. It is a hint for triage, never a safety verdict.
- **Review flags** — each written as a neutral "…; requires explicit review." prompt, mirroring the 4A.3
  wording. A flag is never phrased as "unsafe", "prohibited", or "malicious".

## 2. Safety model — honest and safe by construction

- **Read-only.** GET-only: the page has no POST handler, form, editable input, CSRF token, save/toggle/
  delete/activation control, and issues no JavaScript network request. A non-GET method is rejected with a
  405 (`Allow: GET`) **after** authentication and **before** any data is gathered. It uses the same
  authentication boundary as the Automatic Fixes hub (`enforce_https()` + `require_login()`) and does **not**
  broaden the role model.
- **The script body is read but never shown.** `script_safety_snapshot()` reads each body **only** to derive
  fixed risk-signal *keys* via `mp_script_risk_signals()`. It **never** emits the body, a matched substring,
  a command payload, a credential, a token, or any raw field. Output rows are built field-by-field from a
  whitelist of safe metadata + fixed catalogue labels + fixed English findings. The hermetic PHP test proves
  this empirically: a body carrying a secret sentinel — even on a line that matches a risk pattern — never
  appears anywhere in the snapshot output. **No script body, command, or secret is ever shown on the page.**
- **Pure and DB-free helper.** `script_safety_snapshot()` performs no database, network, filesystem, or
  logging I/O and mutates nothing; every input is injected. The page gathers via the existing read functions
  (`scripts_list()` / `script_get()` / `schedules_list()` / `automations_list()`) and hands the data in.
- **`production_ready` is hard-coded false.** A detected signal is a prompt for human review, never a verdict
  that a script is unsafe; the absence of signals is never a verdict that a script is safe or approved.
- **No execution engine changes.** `portal/lib/scripts.php`, `portal/lib/automation.php`, and both cron
  dispatchers are untouched. The manual/scheduled/event execution paths, the 4A.4 version-bound approval
  gate, and the master switches are all unchanged. This slice cannot enable, approve, schedule, or run
  anything.

## 3. What this slice does NOT do

- **It activates nothing.** No master switch is flipped, no schedule or automation is enabled, no script is
  approved, and no job/playbook/AI request/endpoint action runs. Turning any automation on remains a
  master-gated, 4A.4-approval-gated release requiring Mary + Frankie authorization.
- **No migration or schema change**, no database access on its own beyond the existing read functions the
  page already relies on, no config change, no agent/installer change, no real-time or deployment change.
- **It does not complete Phase 4A.** The readiness verdict for the script library stays a human review step;
  this slice provides the surface for that review, not the review's conclusion. **Phase 4A remains
  incomplete.**

## 4. Heuristic disclaimer

The content-risk signals are deliberately conservative and err toward flagging: a false positive costs a
reviewer a glance, while a false negative would hide a risk they needed to see. Many legitimate repair
scripts stop services or delete files, so a signal does not imply wrongdoing — it marks a script that
warrants explicit human review before it is ever approved or activated. The signal set is a maintained
catalogue in `mp_script_risk_catalogue()`; extending it is a routine, non-activating change.

## 5. Files

- `portal/lib/script_audit.php` — pure `script_safety_snapshot()`, `mp_script_risk_signals()`,
  `mp_script_risk_catalogue()`, `mp_script_audit_method_allowed()`.
- `portal/public/script_audit.php` — the read-only GET-only page.
- `portal/public/automation.php` — one added navigation anchor (no new POST action).
- `portal/tests/script_audit_test.php` — hermetic, DB-free PHP unit test (includes the no-body-leak proof).
- `tests/repo/script_library_safety_audit.test.js` — the repo guard (purity, read-only, scope, engine +
  Mission Control freeze, doc honesty).
- `docs/MILEPOST_PRODUCT_ROADMAP.md` — status entry for this slice.
