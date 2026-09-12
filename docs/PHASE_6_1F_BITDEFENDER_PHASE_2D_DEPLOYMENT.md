# Phase 6.1f / Bitdefender 2D — controlled BEST deployment from Milepost

## Status

**SOURCE ONLY — contract slice.** What exists in this repository today is the *contract*: the
dedicated agent capability and job type, the third gateway identity, the package and
installation-link client, and the pure deployment library with its state machine, eligibility
rules and endpoint-matching logic. All of it is inert.

What does **not** exist yet, and must not be described as if it does:

| Piece | State |
| --- | --- |
| Agent capability `bitdefender_install` + job type | **built** (portal side), advertised by **no agent** |
| Third `deploy` gateway identity, package/link client | **built**, configured **nowhere** |
| Deployment state machine, eligibility, matching | **built**, called by nothing yet |
| Database schema (migration artifact) | **written**, registered with **no applier**, applied **nowhere** |
| Protected migration tooling | **built** — catalogue pins, contract, applier, verifier, workflow choice and operator confirmations |
| Agent-channel API endpoint (`api/bd_install.php`) | **built**, reachable only by an authenticated agent holding the job |
| Deployment ledger persistence + tenancy registration | **built** |
| Technician UI | **built** — the endpoint page can start a deployment when every gate is on |
| Windows agent installer code | **built and wired**, capability advertised |
| Signed agent release 1.25.0 | **not built** — the version is bumped, no release cut |
| Production configuration, canary, rollout | **not started** |

The Security Gateway side is in its own repository and its own PR, also source-only; see that
repo's `docs/PHASE_2D_ACCEPTANCE.md`.

## Founder rulings (2026-09-11)

Four decisions were put to Frankie in plain language and answered:

1. **Endpoint matching:** Milepost computes a confidence-scored match against the provider's
   endpoints and auto-links only when it is unambiguous; anything else asks a technician.
2. **Ledger ownership:** Milepost owns the deployment record. The Security Gateway is the sole
   authority for the final "is this endpoint really protected" verdict.
3. **Scope:** managed endpoints only. **A device without the Milepost agent does not get
   Bitdefender through Milepost.** There is no agentless installation-link handoff in this slice,
   which also removes the operator link-reveal flow entirely.
4. **Authorization:** administrators only. Technicians may watch a deployment; they may not start
   one.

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
| admin role + typed `INSTALL BITDEFENDER` confirmation | Milepost and the gateway, both |
| agent capability advertisement + 1.25.0 floor | Milepost job contract |

The deploy credential may not reuse the read key or the action key, or either secret. A key that
can read evidence and a key that can start a scan must not also be able to obtain software that
can uninstall a customer's security product.

## The agent installer

`BitdefenderInstaller.cs` is compiled, narrowly scoped code. It parses a closed-world payload that
carries a deployment id, an opaque package reference and a one-shot ticket — **never a URL and
never a command line** — exchanges the ticket for the private link at run time, downloads over
HTTPS only, proves the file, runs it with the single literal argument `/silent`, enforces a
30-minute timeout, and deletes its scratch directory.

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

**Nothing can start a deployment yet**: there is no technician UI, so no `bitdefender_install`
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

- `portal/tests/bitdefender_deploy_test.php` — 84 hermetic checks.
- `portal/tests/capabilities_test.php` — 82 checks, extended to cover the new capability and job.
- `portal/tests/security_gateway_test.php` — 109 checks, unchanged and still green.
- `tests/repo/phase6_1f_bitdefender_deployment.test.js` — 19 contract guards.
- `agent/EightWestAgent.Tests` — 911 assertions (52 new), and the publisher allowlist was **proven
  non-vacuous**: planting a wrong publisher in the allowlist broke exactly the two gate assertions,
  and reverting restored green.

## Release sequence — the order is the safety

Founder-authorized 2026-09-11: the migration apply, the signed 1.25.0 release, and the first
canary client (**FRANKIE_DESKTOP**). The steps below are what those authorizations unlock; none of
them has been run.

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

## Remaining work and gates

1. **Applying** the migration. The tooling exists and the founder authorized the apply on
   2026-09-11; the apply itself has not been run and needs the operator sequence below.
2. The agent-facing one-shot ticket endpoint, the progress endpoint, and the technician UI.
3. The Windows agent: compiled installer path, Authenticode publisher gate, existing-BEST
   detection, competing-software preflight, timeouts, temp cleanup.
4. Agent 1.25.0 through the signed-release workflow, then a canary.
5. Production configuration on both sides, then a named client under the Authenticode
   wider-rollout gate — which is open **client-by-client only** and needs Frankie to name the
   client.

Until every one of those is done this slice is source-only, and describing it otherwise would be
false.
