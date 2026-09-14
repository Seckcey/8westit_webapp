# Phase 6.1f / Bitdefender 2D — controlled BEST deployment from Milepost

**Current operational contract:** [Bitdefender operations](BITDEFENDER_OPERATIONS.md). RPM client installation and the scheduled receipt worker are accepted. Admin/tech initiation supersedes the original admin-only ruling. Original release checklists, source-only notes and canary measurements below are historical; current runtime identity is in the roadmap.

## Historical September 13 release record

**RELEASED 2026-09-13; canary SUCCEEDED.** The table retains build, activation and
canary milestones from that release. These measurements are superseded by the current
[operations runbook](BITDEFENDER_OPERATIONS.md) and later RPM acceptance:

| Piece | State |
| --- | --- |
| Agent capability `bitdefender_install` + job type | **built**; advertised by agent 1.25.0 (unsigned build), subsequently installed as signed 1.25.2 on the internal canary and RPM-STEPH |
| Third `deploy` gateway identity, package/link client | **built**; production identity creation is a root-only operator step (release step 5) |
| Deployment state machine, eligibility, matching | **built and wired** |
| **Reconcile** — provider evidence drives `awaiting_enrollment → … → succeeded` | **live and proven** (PR #479; #483 adds the agent-side walk and recovery from a finished job); runs on endpoint-page load; asks an administrator when the match is ambiguous |
| Database schema (migration `bitdefender_deployments`) | **APPLIED in production** — protected run `34731186096`, 2026-09-13; verified S1: both tables, 0 rows, ENUM appended, four FKs |
| Gateway migration 004 + image `ee1dd971…` | **applied and built** on the host (2026-09-13); container recreate is release step 3 |
| Agent-channel API endpoint (`api/bd_install.php`) | **built**, reachable only by an authenticated agent holding the job |
| Deployment ledger persistence + tenancy registration | **built** |
| Technician UI (start, progress, ask-when-unsure) | **built** |
| Signed agent release | **1.25.0** (run `34737089854`), **1.25.1** (run `34743163648`, downloader switch) and **1.25.2** (run `34744356542`, kept stub file name) — 1.25.2 installed on FRANKIE_DESKTOP; the fleet stays on 1.24.0 until the templates are placed |
| Production switches (`GATEWAY_DEPLOYMENT_ENABLED`, `deploy_enabled`) | **on for `8west`** (gateway 02:55, Milepost 04:14 UTC; backups `20260913T025530Z-…-deploy-config.php`, `20260913T041451Z-…-enable-config.php`) |
| Canary (FRANKIE_DESKTOP, agent 2) | **SUCCEEDED** — deployment #5; installed 07:16:58–07:19:58 UTC (agent 1.25.2, exit 0, publisher trusted), matched high at the next gateway sync and walked `awaiting_enrollment → policy_applied → edr_active → succeeded` at 07:26:28 UTC on GravityZone's evidence (Default policy applied, BEST 8.26.9.664 current, antimalware and EDR sensor on; this endpoint reports `license_state=active`) |

The Security Gateway side lives in its own repository; see that repo's `docs/PHASE_2D_ACCEPTANCE.md`
and `docs/PRODUCTION_ACTIVATION.md`.

## Founder rulings (2026-09-11)

Four decisions were put to Frankie in plain language and answered:

1. **Endpoint matching:** Milepost computes a confidence-scored match against the provider's
   endpoints and auto-links only when it is unambiguous; anything else asks a technician.
2. **Ledger ownership:** Milepost owns the deployment record. The Security Gateway is the sole
   authority for the final "is this endpoint really protected" verdict.
3. **Scope:** managed endpoints only. **A device without the Milepost agent does not get
   Bitdefender through Milepost.** There is no agentless installation-link handoff in this slice,
   which also removes the operator link-reveal flow entirely.
4. **Authorization (amended September 14):** an admin or technician must review and explicitly
   confirm a selected computer. Client mapping and scheduled checks never authorize a fleet rollout.

## Ownership boundary

| System | Responsibility |
| --- | --- |
| Bitdefender GravityZone / MDR | Packages, policies, licensing, BEST/EDR state, MDR, provider tasks — system of record |
| 8 West Security Gateway | The GravityZone credential, company ID, package ID and installation link; the normalized catalogue; the provider-side verdict |
| Milepost portal | The deployment ledger, authorization, confirmation, audit, rate limiting, kill switches, technician UI |
| Milepost Windows agent | Downloading the authorized installer, verifying it, running it, reporting a bounded outcome |

Milepost never receives a Bitdefender credential, company ID, endpoint ID, package ID, raw
provider payload or provider error text.

## The job type is dedicated on purpose

`bitdefender_install` is its own job type, with its own capability (`bitdefender_install`) and its
own agent floor (1.25.0). It is deliberately **not** expressible as PowerShell, cmd, a terminal
session, an automation template, a WinGet package, a LAN push, or any arbitrary command.

Two consequences, both enforced by tests:

- An agent that advertises `powershell_jobs`, `action_winget_install` and `lan_scan` and nothing
  else is refused. A generic execution capability can never satisfy this job.
- Every agent built before the compiled installer ships is refused twice over — it does not
  advertise the capability, and it is below the version floor.

The existing `mp_job_insert()` / `api/jobs.php` claim path enforces both under the tenant and
agent row locks, so the refusal holds at mint, at claim, and at real-time delivery.

## The installation link

The link is the sensitive object in this slice. The rule is one sentence: **it exists in exactly
one response and is never written down.**

- It is not stored in the jobs payload. The payload carries a package reference and a one-shot
  ticket; the agent exchanges that ticket for the link at claim time. This is the same shape as
  the reviewed `lan_deploy` credential injection, where the payload carries `cred_ref` and the
  plaintext is produced only at claim.
- It is not stored in the deployment row, the session, the audit detail, any log line, any HTML,
  or any client-side data.
- It is never rendered to a browser at all. With agentless handoff out of scope there is no
  operator reveal flow to protect.
- Agent output is untrusted text that can contain the URL, so an agent never reports free text:
  it reports a code from a closed vocabulary, and anything else collapses to `unknown_error`.

**Accepted residual risk:** a GravityZone installation link cannot be revoked once issued. The
controls are who may ask, an audit record of every ask, and the rule above. This is recorded as
accepted, not mitigated.

## Success is a provider statement, not an exit code

The state machine splits deliberately at `awaiting_enrollment`:

```
requested → authorized → link_acquired → delivered → downloading → verified → installing
                                                                        ↓          ↓
                                                              reboot_required      │
                                                                        ↓          ↓
                                                               awaiting_enrollment ←┘
                                                                        ↓
                                                              policy_applied → edr_active → succeeded
```

Everything up to and including `reboot_required` is what the endpoint told us. Everything from
`awaiting_enrollment` on is what GravityZone told us. `succeeded` is reachable from `edr_active`
and from nowhere else, so **no agent-reported state can ever drive a deployment to success.**

Final success requires GravityZone to show the endpoint under the correct company, with the
expected policy applied, current BEST, active protection modules and the EDR Sensor. The company
check is structural rather than evaluated in Milepost: the gateway only ever returns endpoints for
the tenant's mapped company.

`failed`, `canceled` and `unknown` are reachable from every live state, always. Containment is
never blocked by a master switch.

### The licensing discrepancy

GravityZone reports `licensed=0` for the endpoint and `usedSlots=0` for the company while the MDR
service is active — unexplained since 2026-09-05 and owed to Bitdefender / Rain Networks. A
deployment that reaches `succeeded` therefore reports **enrolled and protected with license state
pending**, explicitly not "licensed". Milepost does not infer coverage or billable quantity from a
successful install.

### Reconcile — how a deployment actually reaches `succeeded`

Nothing on the agent side can move a deployment past `reboot_required` / `awaiting_enrollment`.
The **reconcile** step in `bitdefender_deploy_store.php` (`bd_deploy_reconcile`) is the only
writer of the provider-side states, and it runs every time an administrator or technician opens
the endpoint page while a deployment is in one of `reboot_required`, `awaiting_enrollment`,
`policy_applied` or `edr_active`:

1. **Match.** If the ledger row has no `endpoint_ref`, it reads the tenant's endpoint list through
   the read identity, **applies Milepost's own ledger first** (`bd_deploy_apply_ledger_links`: a
   reference another agent's deployment already recorded is removed; one this agent recorded is
   treated as owned — the gateway's `milepost_linked` flag is off in this release and cannot carry
   this), and scores the rest with `bd_deploy_match_confidence`. `high` links the row
   (`match_confidence = high`, event `endpoint_matched`, source `reconcile`). `low` records
   `low` once and the page offers the candidates to an **administrator** (`bitdefender_confirm_match`,
   CSRF, re-validated live against `bd_deploy_match_confirmable` at the moment of confirmation;
   recorded as `match_confidence = confirmed`, event `match_confirmed`). `none` does nothing and
   waits for the next sync.
2. **Evidence.** With a link, it reads the endpoint detail and reduces it with
   `bd_deploy_evidence_state`: `complete` detail with `agent_current`/`attention_required` and
   the policy `applied` is at least `policy_applied`; `agent_current`, product not outdated,
   `antimalware` and `edr_sensor` both `enabled` is `edr_active`. `stale`/`unavailable` detail
   supports nothing. **License state is never read** (the discrepancy above).
3. **Steps.** `bd_deploy_reconcile_steps` walks forward only, one CAS transition per step, each
   with its own reason (`provider_enrolled`, `provider_policy_applied`, `provider_edr_active`,
   `provider_confirmed`) and source `reconcile`. `edr_active` evidence walks through to
   `succeeded`; weaker evidence never moves a row backward; agent-owned and terminal states are
   never touched.

Every write is idempotent or compare-and-swap, so a page reloaded twice cannot double-apply a step
or overwrite a link. The gateway's own endpoint→agent mapping flag stays **off**; the link is
recorded in Milepost's ledger (founder ruling 2: Milepost owns the list).

The ledger rule exists because of a review finding on this revision: without it, two agents
sharing a hostname (a reimaged machine, an OOBE default name) would let the second claim the first
one's GravityZone endpoint and close as `succeeded` on someone else's evidence. The second
adversarial pass then showed the ledger alone is not enough when *neither* same-named agent is
linked yet, which is why a shared hostname (and a capped listing) now force the rule to ask. The
check is application-level; a one-row-per-reference link table with a unique key is the follow-up
that closes the remaining concurrent-page-load window, and an administrator "unlink" action is the
follow-up for a confirmed link that turns out wrong.

**Historical gap, now closed by the approved five-minute receipt worker and database-backed customer tests:** the first slice had no cron pass. At that time a deployment waited for a page visit. The current approved `8west` worker
checks existing receipts every five minutes, and the customer transaction/reconciliation tests
exercise the database path. Neither page reads nor that worker create installations.

## Eligibility

A deployment is offered only when all of these hold:

- the agent is Windows, not archived, advertises `bitdefender_install`, and is at least 1.25.0;
- no other deployment for that endpoint is in a non-terminal state;
- the provider's evidence for that device says `not_enrolled`.

The last one is the subtle rule. `agent_current` and `attention_required` both mean Bitdefender is
already installed — neither is reinstalled. `stale` and `unknown` mean nobody currently knows,
which is **not** permission to install over a working product; both refuse with their own reason.

## Endpoint matching

After installation, the new GravityZone endpoint must be tied to the Milepost agent. Per the
founder ruling Milepost guesses and asks when unsure:

- **high** — exactly one candidate whose provider display name equals the agent hostname, with no
  competing candidate. Auto-links.
- **low** — more than one candidate, or a candidate whose display name and DNS name disagree.
  A technician confirms.
- **none** — nothing plausible.

An endpoint already linked to a different agent is never a candidate. An endpoint already linked to
*this* agent is the answer regardless of name.

Two more cases are **low** by construction, because the uncertainty is on Milepost's side rather
than the provider's: another Milepost agent in the tenant carries the same hostname (a reimaged
machine, an OOBE default name — whichever page opened first would otherwise take the one endpoint),
or the provider listing hit its 500-endpoint cap (a competitor may be missing from a truncated
list). In both, a single name match is offered to an administrator instead of auto-linked.

A person's answer is recorded as **confirmed**, a fourth confidence distinct from `high`, so an
audit can always tell a rule's guess from an administrator's decision. Only a reference the rule
itself offered as a choice — re-read live at the moment of confirmation — is accepted.

## Competing security software

Milepost never decides to remove another vendor's product. The gateway reports the selected
package's own `removeCompetitors` setting as an explicit warning derived from the provider's
statement, and a setting the provider did not state stays **unknown** — it is never rendered as
"will not remove". The technician sees that warning before the confirmation step.

## Gates, all default off

| Gate | Where |
| --- | --- |
| `security_gateway.enabled` + tenant allowlist | Milepost `config.php` (existing) |
| `security_gateway.deploy_enabled` + third identity | Milepost `config.php` (new) |
| `GATEWAY_DEPLOYMENT_ENABLED` + tenant allowlist | Security Gateway environment (new) |
| `deploy` HMAC scope, alone on its own identity | Security Gateway (new) |
| active admin or tech role + typed `INSTALL BITDEFENDER` confirmation | Milepost and the gateway, both |
| agent capability advertisement + 1.25.0 floor | Milepost job contract |

The deploy credential may not reuse the read key or the action key, or either secret. A key that
can read evidence and a key that can start a scan must not also be able to obtain software that
can uninstall a customer's security product.

## The agent installer

`BitdefenderInstaller.cs` is compiled, narrowly scoped code. It parses a closed-world payload that
carries a deployment id, an opaque package reference and a one-shot ticket — **never a URL and
never a command line** — exchanges the ticket for the private link at run time, downloads over
HTTPS only into a private scratch directory **under the stub's own file name** (it identifies its
package from it; renamed, it exits at once — agent 1.25.2), proves the file, runs it with the single literal argument string
`/bdparams /silent silent` (the GravityZone downloader stub's silent invocation — `/silent`
alone left the stub idle on the first canary until the timeout killed it; fixed in agent 1.25.1),
enforces a 30-minute timeout, and deletes its scratch directory.

Two independent facts are required before anything runs, and neither substitutes for the other:
WinVerifyTrust must prove the Authenticode signature and the Windows trust chain, **and** the
signer must be on the Bitdefender vendor allowlist. Without the second check any validly signed
executable in the world would satisfy the gate. The Bitdefender and RustDesk allowlists are
deliberately separate so a binary signed by one vendor can never run through the other's path,
while both call the same single reviewed `VerifyEmbeddedSignature` rather than a second copy of
the P/Invoke.

Nothing in the installer uninstalls, stops or kills anything. If a competing product is removed,
that is the selected package's own approved behaviour, performed inside the vendor's installer,
after the technician was warned.

The agent now advertises the capability and dispatches the job through its own Worker handler,
on a background thread, holding the process-wide execution gate. The job type deliberately never
reaches `JobRunner.Execute` — that switch is what maps a job onto a shell, and a guard asserts
`JobRunner` does not know this job type exists.

**Historical source-only milestone, superseded by the accepted releases above:** at that point nothing could start a deployment: there was no technician UI, so no `bitdefender_install`
job can be minted. The endpoint is reachable only by an authenticated agent presenting a job it
already holds.

### How the link reaches the agent

The job payload carries `deployment_id`, `package_ref` and a one-shot `ticket` — no URL. The agent
POSTs the ticket to `api/bd_install.php`, which re-checks both kill switches *at the moment of
delivery* (so turning deployment off stops links for work already queued), asks the gateway for the
link as the authorizing operator, and consumes the ticket with an atomic UPDATE guarded on
`link_delivered_at IS NULL`. A replay updates zero rows and gets nothing — there is no
read-then-write window. Only the SHA-256 of the ticket is stored, never the ticket itself.

## Verification performed for this slice

- `portal/tests/bitdefender_deploy_store_seam_test.php` — 7 checks, no database: every SQL statement in the ledger store is held to the tenancy seam's own rules (registered table + explicit predicate through the seam; `tenant_id = :tenant` on any direct prepare; no scoped table bypasses the seam). Added because a review found an `agents`-only read routed through `tenant_prepare()`, which the seam refuses — every reconcile would have thrown and the hermetic suite could not see it (CI's static tenancy guard refused the same statement on the pull request; this suite is the Phase 2D-local check that runs in seconds).
- `portal/tests/bitdefender_deploy_test.php` — 145 hermetic checks (J–R added with the reconcile: evidence verdict, step ladder, choices/confirmation, event reasons). Now executed by `ci.yml`; it was not before this revision.
- `portal/tests/capabilities_test.php` — 82 checks, extended to cover the new capability and job.
- `portal/tests/security_gateway_test.php` — 109 checks, unchanged and still green.
- `tests/repo/phase6_1f_bitdefender_deployment.test.js` — 22 contract guards (three added: reconcile is the only writer of provider states and the agent channel never names one; an ambiguous match is settled only by an administrator from the offered choices; the Phase 2D PHP suites run in CI).
- `agent/EightWestAgent.Tests` — 911 assertions (52 new), and the publisher allowlist was **proven
  non-vacuous**: planting a wrong publisher in the allowlist broke exactly the two gate assertions,
  and reverting restored green.

## Release sequence — the order is the safety

Founder-authorized 2026-09-11: the migration apply, the signed 1.25.0 release, and the first
canary client (**FRANKIE_DESKTOP**). The steps below are what those authorizations unlock.

**Executed 2026-09-13 (all UTC):** step 1 — gateway `ee1dd971…`, Milepost `e3c74ccc…` then
`bb9f835e…` (reconcile); step 2 — protected run `34731186096`, S1 verified live; step 3 — gateway
migration 004, container recreated three times (`ee1dd971…` → `a5b5454e…` → `f5a60641…`, the two
step-8 fixes); step 4 — protected deploys `34733854194`, `34738654032`, `34739869553`,
`34740927589`, `34741987861` (live `1e688acc…`); step 5 — identity `milepost-deploy-v1`, gateway
switches on, Milepost `deploy_enabled=false` then `true` at 04:14; step 6 — agent 1.25.0, then
1.25.1 and 1.25.2 (below); step 8 — first live Packages read: two packages, both
`removes_competing_software`, EDR sensor present; step 9 — five deployment attempts, the fifth
**succeeded** (deployment #5): installed 07:16:58–07:19:58 UTC (agent 1.25.2, exit 0, publisher trusted), matched high at the next gateway sync and walked `awaiting_enrollment → policy_applied → edr_active → succeeded` at 07:26:28 UTC on GravityZone's evidence (Default policy applied, BEST 8.26.9.664 current, antimalware and EDR sensor on; this endpoint reports `license_state=active`).

**What the first real clicks found (each fixed, tested first, guarded, deployed):**

1. *Bare 502 on the catalogue read* — gateway PR #10: classified audit row + WARN.
2. *`getPackageDetails` flags are numbers* — gateway PR #11 decodes the vendor's documented shape.
3. *The card never reached the workspace layout* (production's default look draws only the
   closures it is handed) — PR #480.
4. *Intent ids minted with prefixes the generator refuses* — PR #481 (the request collapsed to
   "could not be started").
5. *The deploy identity could not POST its own link request* (`can_mutate=false` refused every
   POST) — PR #482: `post_routes = ['installation_link']`, nothing else.
6. *Agent stage reports arrive in the agent's order* ("downloading" before the link exchange;
   "verified" with "downloading" never recorded) — PR #483: reports walk the agent-side ladder
   from `delivered`; a deployment is recovered from its finished job.
7. *`/silent` leaves the GravityZone downloader stub idle* (no network, no kit, no log, until the
   30-minute timeout; deployment #3) — agent 1.25.1 launches it with `/bdparams /silent silent`.
8. *The stub exits 3 when renamed* (deployment #4: saved as `bdinstaller.exe`; the stub reads its
   package id from its own file name; Bitdefender: "do not alter the installer file name") —
   agent 1.25.2 keeps the validated `setupdownloader_[…].exe` name.

Also observed and recorded as follow-ups: a timed-out stub survived `Process.Kill()` (orphaned
SYSTEM process; the scratch directory was still removed) — kill the process tree on timeout; and
while a deployment job holds the agent's execution gate (up to 30 minutes) other gated jobs wait
and time out (`rustdesk_execution_gate_unavailable`) — expected, but worth a shorter gate window.

Each step is separately reversible, and the order matters for one reason: **the schema must exist
before the code that reads it, and the code must exist before anything is switched on.** Every gate
stays off until the last step, so completing steps 1–6 changes nothing a technician can see.

| # | Step | Why here |
| --- | --- | --- |
| 1 | Merge the gateway PR and the Milepost PR | Nothing below deploys unmerged code |
| 2 | Apply migration `bitdefender_deployments` through the protected workflow | The portal release in step 4 reads these tables; a portal deployed first would 500 on the endpoint page |
| 3 | Build and deploy the gateway image, **recreating** the container | An env-file edit does not change a running container's environment — this bit the 2A rollout |
| 4 | Deploy the portal through the protected workflow | Code only; every switch still off |
| 5 | Create the `deploy` HMAC identity, root-only, on the host | The same secret goes in the gateway env and Milepost `config.php`. Never reuse the read or action secret — the code refuses it, but the refusal is the backstop, not the plan |
| 6 | Sign agent 1.25.0 and install it on FRANKIE_DESKTOP only | Until an agent advertises the capability, the portal cannot mint the job |
| 7 | Turn on `GATEWAY_DEPLOYMENT_ENABLED` + tenant allowlist, then `deploy_enabled` in Milepost | Two switches, two systems, both explicit |
| 8 | **First live provider call is a READ** — list packages for `8west` | The Packages API has never been called against the live account. Prove the contract with a read before anything issues a link |
| 9 | The canary: one deployment to FRANKIE_DESKTOP | |

### Before step 9, know these two things

**FRANKIE_DESKTOP is the machine Frank works on and the machine Claude Code runs on.** A bad
install disrupts the session doing the installing. Verified 2026-09-11: it has no Bitdefender
(`HKLM\SOFTWARE\Bitdefender\Endpoint Security` absent, no `EPSecurityService`, only Windows
Defender), so it is a valid install canary — and the `8WV-FRANKIE` endpoint already carrying BEST
8.26.9.664 in GravityZone is a **different machine**.

**Windows Defender is present.** If the selected package has `removeCompetitors` set, the vendor
installer will act on it. The UI surfaces that warning before the confirmation box; read it.

### Rollback, per step

- **Switches (7):** set `deploy_enabled=false` in `config.php` and `GATEWAY_DEPLOYMENT_ENABLED=false`
  + recreate the container. Both surfaces go inert immediately; queued work stops getting links,
  because both gates are re-checked at the moment of delivery rather than at request time.
- **Agent (6):** do not roll 1.25.0 further. An older agent never advertises the capability, so the
  portal refuses to mint and the path closes itself.
- **Portal (4) / gateway (3):** the protected workflow's auto-rollback, or start the retained
  previous gateway image.
- **Migration (2):** additive. Two new tables and one appended ENUM value. Restoring the pre-apply
  backup is a separately approved destructive action and is not part of rollback.

**No rollback step removes Bitdefender from an endpoint it reached.** Uninstall is Phase 2C and is
not built or approved.

### What the canary must show before it counts

A deployment that reaches `succeeded` means GravityZone shows the endpoint under the correct
company with its expected policy applied, current BEST, active protection modules and the EDR
Sensor. An installer exit code of 0 is not that, and cannot reach `succeeded` from any agent-side
state.

Licensing stays separately unresolved: GravityZone reports `licensed=0` / `usedSlots=0` while the
service is active, so the canary will report **enrolled and protected with license pending**, and
that is the honest result rather than a defect in this slice.

## Historical follow-ups from the September 13 canary

1. ~~Finish the release sequence~~ — done 2026-09-13; evidence in the Status table above.
2. A named client under the Authenticode wider-rollout gate — open **client-by-client only**;
   Frankie names the client.
3. Follow-ups recorded above: a cron reconcile pass; a database-backed test of
   `bd_deploy_reconcile`; a one-row-per-reference link table with a unique key; an administrator
   unlink action; the gateway mapping flag (recording the link on the gateway side as well); the
   agent killing the installer's process tree on timeout; placing the 1.25.2 templates on the
   server for future enrollments (until then the fleet stays on 1.24.0 and only FRANKIE_DESKTOP
   can be offered a deployment).
4. Phase 2C (uninstall) is not built and not approved.
