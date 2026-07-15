# Phase 4A.3 — Automation Safety Inventory and Review Packet

**Status: released, deployed to production, and authenticated-visually accepted; read-only;
`production_ready` is always false; activates nothing.** This slice adds a **read-only** review surface so an
authenticated Milepost operator can understand the *current* automation configuration before any future,
separately-approved controlled activation. It was merged (PR #15) and deployed to production at
`28b7b8cdb2ee31ebdc2ace21940aab5fbfbb35d3`, and Frankie confirmed it by authenticated visual check
("all green"). It turns nothing on, completes no Phase 4A step, and approves no automation. **Phase 4A
remains incomplete.**

---

## 1. Purpose and scope

Phase 4A.2 made automation *fail safer by construction* (master gates, safe-by-default saves, gated toggles,
truthful audits). What was still missing was a single place to **see the whole automation posture at a
glance** — which surfaces are contained, which are execution-capable, which are broad, and which are still
unreviewed — expressed in deterministic, non-approving language.

This slice adds exactly that and nothing more:

- a new read-only page `portal/public/automation_review.php`;
- a pure snapshot builder `portal/lib/automation_review.php`;
- one clearly-labeled read-only link ("Review automation safety") from `portal/public/automation.php`.

It is a **review surface, not an approval system and not an activation workflow.**

## 2. Read-only design

- The page is **GET-only**: no POST handler, no form, no editable input, no save, no toggle, no delete, no
  activation control, and no JavaScript network request. It **actively rejects** every non-GET method —
  after enforcing HTTPS and authenticating (`require_login()`), and **before it gathers any data** — with
  HTTP **405** and an `Allow: GET` header; a rejected method reaches no list/snapshot function and touches no
  database. A missing `REQUEST_METHOD` (CLI test fixtures) behaves as GET. The GET/non-GET decision lives in
  the pure `mp_review_method_allowed()`; no CSRF, POST branch, form, or mutation capability is added.
- It uses the **same authentication and authorization boundary** as the Automatic Fixes page
  (`enforce_https(); require_login();`). It does **not** broaden access and invents **no** new role model.
- It **gathers** data through the existing read functions (`scripts_list()`, `schedules_list()`,
  `automations_list()`, `automation_recent_runs()`) and hands those arrays to the pure snapshot builder. It
  does **not** re-implement schedule or event matching and **changes no execution engine**.
- No CSS or JS asset was added, so `MP_ASSET_VER` is **not** bumped.

## 3. Safe snapshot schema

`automation_review_snapshot(array $config, array $scripts, array $schedules, array $automations, array
$recentRuns): array` is **pure and deterministic**: no database, network, filesystem, or logging I/O, and it
mutates nothing. Every input is injected, so the page and the DB-free tests share one code path.

It returns a fixed schema of booleans, known keys, safe English, and whitelisted metadata:

- `phase`, `status` (`Review required`), `production_ready` (**always false**), `summary`;
- `gates.{event,scheduled,ai}` — each `{ key, on, state, label, detail }` (booleans + safe text only);
- `totals` — script/schedule/automation counts, schedules On/Off, automations On/Off, bounded recent count;
- `scripts[]` — `name, language, version, description, run_count, updated_at, referenced`;
- `schedules[]` — `name, script_name, script_missing, scope_type, scope_display, cadence,
  recurrence_valid, last_run, enabled, gate_on, containment, findings[]`;
- `automations[]` — `name, match_rule, match_any, severity, severity_any, script_name, script_missing,
  scope_type, scope_display, cooldown_min, max_per_day, enabled, gate_on, containment, findings[]`;
- `recent[]` — `at, automation_name, device, rule_key, severity, job_id, job_status`.

The snapshot is built **field-by-field from a whitelist**, so an unexpected or malicious field on any input
row (a `body`, a `payload`, a `secret`) is simply never read.

## 4. Deterministic finding rules

Master-gate state is distinguished from individual-row state. Language is fixed:

- **Gate on** → `operational_unverified` — *"Operational but Phase 4A-unverified."* Never approved, healthy,
  safe, or ready.
- **Gate off** → `contained` — explains it prevents that execution path.
- **Row containment** (schedules and automations):
  - individually Off → `individually_off` (**Individually Off**);
  - On + master gate off → `contained_by_master_switch` (**Contained by master switch**);
  - On + master gate on → `execution_capable_unverified` (**Execution-capable, Phase 4A-unverified**).

Objective broad / missing-guard flags — each labeled **Requires explicit review**, never "unsafe" or
"prohibited":

- **Schedules:** global scope; missing referenced script; malformed/unknown recurrence data.
- **Automations:** global scope; blank alert-name condition (any alert name); Any severity; **unrecognized
  severity**; cooldown of zero; maximum-per-day of zero (no configured daily cap); missing referenced script.

A frequent cadence is **not** flagged as unsafe — there is no invented subjective threshold. A script with no
schedule/automation reference is flagged **Not referenced — review before use**; it is never described as
safe or approved.

**Recurrence is strictly validated for review** (pure `mp_review_schedule_valid()`, no mutation): `interval`
needs `interval_min` an integer ≥ 1; `daily` needs `at_time` a strict `HH:MM`/`HH:MM:SS` (hour 00-23, minute
and second 00-59); `weekly` needs that same valid time **and** `dow` an integer 0-6. Anything else sets
`recurrence_valid = false`, displays *unrecognized schedule*, and adds *"Unrecognized recurrence data;
requires explicit review."* The source row is never repaired or normalized.

**Unknown severity is reported truthfully, never normalized to `any`.** `any` / `warning` / `critical` keep
their meaning (`any` still receives the broad-condition finding). An unrecognized stored value is surfaced as
`severity = unrecognized`, `severity_valid = false`, `severity_any = false`, with *"Unrecognized severity
condition; requires explicit review."* The raw malformed value never enters the snapshot or the page, and an
unknown severity is never treated as broad or execution-capable on the strength of its severity alone.

## 5. What is intentionally excluded

No script body, command text, encoded payload, environment, job-payload JSON, raw alert payload, stdout or
stderr, IP address, enrollment data, credential, token, secret, private key, provider diagnostic, or stack
trace enters the snapshot or the page. Recent history is **bounded** to the most recent
`MP_AUTOMATION_REVIEW_RECENT_LIMIT` (30) runs and is clearly labeled historical; historical success never
changes `production_ready`.

## 6. What this slice does NOT do

- **No production inventory was performed during development.** No production database was queried and no
  production host was inspected to build this. The founder-supplied visual evidence from Phase 4A.2 stands as
  recorded and was **not** re-verified against production for this slice.
- **No mutation, no activation.** No switch was flipped, no schedule or automation enabled, no script/job/
  playbook/AI request run.
- **No migration and no schema change.** No approval/acknowledgment table, scheduler, listener, daemon,
  queue worker, or cron entry was added.
- **No Mission Control change.** The accepted read contract and the client route are untouched.

## 7. Frozen backward-compatible client route

The accepted Mission Control-facing route `portal/public/client.php` (contract
`/client.php?id=<canonical-positive-client-id>`) and its dependency paths — `client_dashboard.php`,
`auth.php`, `patch.php`, `render.php`, `index.php`, `login.php`, `client_dashboard_test.php`, both contract
documents, and `ci.yml` — remain **byte-identical to current main** throughout this sprint. A sprint-specific
repository guard proves none of them enters the Phase 4A.3 diff, and the existing authenticated
client-dashboard contract test continues to pass in full.

## 8. Released, deployed, and authenticated-visually accepted

**Merged and deployed.** The Mission Control dependency hold — Mission Control Sprint 2.2 crossing its own
protected production deployment and acceptance gate — was satisfied on founder-supplied acceptance evidence,
after which Mary and Frankie authorized the merge and the controlled production release. This slice was
**merged as PR #15 (merge commit `28b7b8cdb2ee31ebdc2ace21940aab5fbfbb35d3`)** and **deployed to production
through the protected Phase 1E workflow**, advancing production from the prior
`f89a31e944fc1a3a58f3990fbef3f2d3da68875b` (historical prior-production evidence) to
`28b7b8cdb2ee31ebdc2ace21940aab5fbfbb35d3`. Release evidence: merge push CI run **`29446616605`**, read-only
production audit run **`29447507663`**, and protected production deployment run **`29447870277`**; exactly the
three deployable portal files changed, zero deletions, `config.php` unchanged (SHA-256
`0ea32d1c991fa40b2d67ce64f695aeb7dfd8422e05066bc5fda00d487123e5b3`), and **no rollback** occurred.

**Authenticated visual acceptance — founder-supplied.** Frankie reported **"all green"** after an
authenticated visual check: Automatic Fixes remained operational, *Review automation safety* loaded
correctly, the gate states were truthful, the review inventory was read-only, `production_ready` remained
**false**, there were **no editable fields, forms, toggles, save controls, delete controls, or activation
buttons**, navigation back to Automatic Fixes worked, and the accepted client-dashboard route remained
operational. This is **founder-supplied authenticated acceptance evidence**, not an automated authenticated
test.

**The release activated nothing.** No schedule, automation, event rule, AI feature, or tool gate was enabled;
no script, job, playbook, AI request, or endpoint action ran. `production_ready` stays **false** and the
surface stays **read-only**. **Historical successful automation runs do not constitute approval**, and
**enabling any event rule or schedule requires a separate future release authorization** from Mary and
Frankie. Accepted production remains `28b7b8cdb2ee31ebdc2ace21940aab5fbfbb35d3` until another separately
approved production release.

## 9. Phase 4A remains incomplete

This is a review packet, not a sign-off. The next Phase 4A slice — deciding what automation should be
approved for production and under what controls — **requires separate Mary + Frankie approval** and is not
started here.
