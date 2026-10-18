# Authenticode — Wider-Rollout Gate

**Current authority (Frankie, 2026-10-18): Frankie may approve a rollout for one named client, several
named clients, or all clients at once. An approval covers exactly the release and clients it names.**
Recorded approval: Mac agent 0.6.0 with Westy Companion for Mac 0.1 is approved for **all clients**
(Frankie, 2026-10-18). This supersedes the client-by-client-only limit of the 2026-08-10 ruling in §4;
the rest of that ruling stands. Production signing and immutable delivery are live, but signing proves
artifact identity—it never authorizes distribution. Absence of a refusal is still not an approval.

**Produced:** 2026-07-12, Phase 1A. Baseline commit `5a468f5`.

**Historical record notice:** this document began as the pre-signing gate record. Dated statements
below saying the gate is CLOSED, production is unsigned, or delivery remains legacy are preserved as
historical evidence only and are not current authority. The current authority is the status above,
§4, and §5.

> **Historical framing (2026-07-12):** nothing in this document was implemented at the time it was
> produced. No certificate was obtained, requested, or configured. No build script was changed. No
> signing was performed. This document defines the gate and the open decisions; it does not open the gate.

> **Historical addendum 2026-07-19 — signing capability IMPLEMENTED; the gate itself then REMAINED
> CLOSED.** The approved
> signing sprint (Mary + Frankie, 2026-07-19) wired production signing end-to-end: **Azure Trusted
> Signing (Artifact Signing)** under the legal entity **8 West Ventures, LLC** (identity validation
> passed; the issued subject reads `CN=8 West Ventures, LLC, O=8 West Ventures, LLC, …`), executed only
> by the manual, dispatch-only `.github/workflows/sign-release.yml` (the `milepost-signing` environment,
> OIDC federation — no secret, no PFX, key HSM-held; workflow-artifact output only, no server access)
> through the Phase 1C fail-closed pipeline (exe signed before packaging, MSIs after; mandatory RFC 3161
> timestamps; signer-subject enforcement against the manifest publisher; receipts + Phase 1D
> immutable-artifact evidence). **Signing is not rollout:** production installers remain on the legacy
> delivery until the `installer_delivery.mode` flip (its own approval-gated release), signed templates
> must never be served through the byte-patched path, and wider rollout still requires the §4 founder
> decisions. Verify any signed release by its run log marker `SIGN RELEASE OK` plus receipts — never by
> a green check alone. Guard: `tests/repo/sign_release_workflow.test.js`.
>
> **First signed release — PROVEN 2026-07-19:** run `29684322892` (commit `b68e338d…`) signed
> `EightWestAgent.exe`, `agent-template-lite.msi`, and `agent-template-full.msi` under
> `CN=8 West Ventures, LLC` (thumbprint `9E9889775CCA07335FD542B60FBBFA69EC329EC3`), RFC 3161
> timestamped, independently verified; `SIGN RELEASE OK` with per-artifact SHA-256 digests in the run
> log; receipts + immutable-artifact evidence in the workflow artifact
> `milepost-signed-release-b68e338d…`.
>
> **Immutable delivery of that release went LIVE the same day (Mary + Frankie approved):** signed
> templates + evidence placed in the trusted installers directory, `installer_delivery.mode='immutable'`
> with `require_authenticode=true` + pinned publisher/thumbprint, and a fresh founder-laptop dogfood
> enrollment verified the whole chain (installed binary `Valid / CN=8 West Ventures, LLC`, real
> enrollment key, device online). This satisfies the R1/R2/R6 signing requirements *for the dogfood
> path* and supersedes §1's "ships completely unsigned" as a description of the present. **The GATE
> ITSELF REMAINS CLOSED:** wider rollout (§2 — any non-8-West endpoint, public distribution, fleet-wide
> auto-update) still requires the §4 founder decisions. Signing is necessary, not sufficient.

---

## 1. Historical Phase 1A state — VERIFIED absence at the time, superseded

The measurements in this section describe the unsigned repository and delivery posture observed on
2026-07-12. They are retained as the original threat baseline, not as a statement about today's
signed production artifacts or current rollout authority.

**Historical finding on 2026-07-12: the Milepost agent shipped completely unsigned.**

| Artifact | Signed? | Evidence |
|---|---|---|
| `agent-template-full.msi` | ❌ **No** | No `signtool`, `SignFile`, certificate, `.pfx`, or timestamp reference exists anywhere in `agent/**`. `agent/build-templates.ps1` does: `dotnet build` → SHA-256-verify the RustDesk installer → `wix build`. **There is no signing step.** |
| `agent-template-lite.msi` | ❌ **No** | Same. |
| `EightWestAgent.exe` (the Windows service) | ❌ **No** | `EightWestAgent.csproj` has no signing configuration, and no post-build signing step exists in any script. |
| Any supporting DLL / module | ❌ **No** | Same. |

The codebase **acknowledges this itself**: `agent/EightWestAgent/RustDeskManager.cs:100-103` reads
*"…but only when it matches the pinned SHA-256 (**the MSI is unsigned**; a swapped/corrupted bundle must fall
through to the verified download instead of running)."*

**What protects integrity today:** SHA-256 pinning of the *downloaded* payloads (agent self-update in
`Updater.cs:209-226`, RustDesk installer in `RustDeskManager.cs:138-156`), https-only downloads, host pinning,
and `AllowAutoRedirect = false`.

**What that does NOT provide** — and this is the gap:

- **No proof of origin.** Nothing binds an MSI to 8 West IT *[correction 2026-07-19: the signing legal
  entity is **8 West Ventures, LLC**; "8 West IT" is its DBA]*. A recipient cannot verify who built it.
- **A SHA-256 pin only protects a transfer whose expected hash you already trust.** It cannot authenticate a
  file a technician or customer obtained any other way (email, a copied USB stick, a mirrored download page).
- **Windows will warn.** SmartScreen / "Unknown Publisher" on install; Defender and third-party AV treat an
  unsigned, service-installing, remote-control-bundling MSI as high-risk. Some enterprise environments
  (WDAC / AppLocker / "signed installers only" policy) will simply **refuse to run it**.
- **The build machine is the trust anchor.** Today, whoever can write to the installers directory can serve a
  binary the fleet will install.

---

## 2. Definition of "wider rollout" (the gate's trigger)

**Signing is MANDATORY before wider rollout.** "Wider rollout" means **any** of the following:

1. Installing the agent on **any endpoint not owned and operated by 8 West IT itself** — i.e. the first
   customer-owned machine.
2. Distributing an MSI to **anyone outside 8 West IT staff** (a customer, a contractor, a technician outside
   the company).
3. Enabling **fleet-wide auto-update** (`agent_update.fleet_wide = true`).
4. Publishing an installer at a **publicly reachable download URL** intended for self-service install.
5. Onboarding endpoints at a scale where **manual per-machine verification is no longer practical.**

### The dogfood exception (the only exception)

Continuing to install and update the agent on **8 West IT's own endpoints** — the existing canary/dogfood
machines — is permitted **unsigned**. This is deliberate: it is how the agent gets exercised. The exception is
narrow, and it **ends at the first non-8-West endpoint.**

---

## 3. Requirements to satisfy the gate (all mandatory)

### 3.1 What must be signed

| # | Artifact | Requirement |
|---|---|---|
| R1 | Both MSI packages (`agent-template-full.msi`, `agent-template-lite.msi`) | Authenticode-signed. |
| R2 | The Windows service executable (`EightWestAgent.exe`) | Authenticode-signed **before** it is packaged into the MSI. |
| R3 | Every supporting executable module shipped by 8 West (any first-party `.dll`/`.exe` in the package) | Authenticode-signed. |
| R4 | Any **future executable payload** — an updater stub, a helper, a bootstrapper, a self-extracting archive | Authenticode-signed. **This requirement is forward-looking on purpose:** a future payload must not slip in unsigned simply because it did not exist when this document was written. |
| R5 | Third-party bundled binaries (e.g. the RustDesk installer) | Retain their **vendor's** signature; the SHA-256 pin stays as a second, independent check. **Do not re-sign third-party binaries.** |

### 3.2 Timestamping

| # | Requirement |
|---|---|
| R6 | **Every signature MUST be timestamped** by an RFC 3161 timestamp authority. |
| R7 | Without a timestamp, every signature becomes invalid the moment the certificate expires — **including on already-installed endpoints and already-published MSIs.** A timestamped signature stays valid past certificate expiry. This is non-negotiable. |
| R8 | The build must **fail** if timestamping fails. It must **never** silently produce an untimestamped signature (e.g. because the TSA was briefly unreachable). Retry, then fail loudly. |

### 3.3 Private-key protection

| # | Requirement |
|---|---|
| R9 | The signing private key **must not be exportable**, and **must never** be committed, emailed, put in CI logs, or stored in the repository. `.gitignore` must cover `*.pfx`, `*.p12`, `*.snk`, `*.key`. |
| R10 | The key must live in **hardware or an equivalent HSM-backed service** — a FIPS-140-2 Level 2 hardware token, or a cloud signing service (e.g. an HSM-backed key vault). **This is not optional under current CA rules:** since June 2023, publicly trusted code-signing keys (OV and EV) **must** be generated and stored on certified hardware. A plain exportable `.pfx` on the build machine is no longer issuable for a public cert. |
| R11 | Access to the signing key must be **restricted, attributable, and revocable** — a named person or a service identity, with an audit trail of who signed what and when. |
| R12 | Key compromise must have a **documented response**: revoke, re-issue, re-sign, and re-publish. Note that revocation invalidates **untimestamped** signatures retroactively — another reason R6 is mandatory. |

### 3.4 Build and release verification

| # | Requirement |
|---|---|
| R13 | The release build must **verify its own output** before publishing: `signtool verify /pa /v <artifact>` (or equivalent) must pass on **every** shipped artifact. |
| R14 | The build must **fail closed**. An unsigned or unverifiable artifact must **never** be published. No `--skip-signing` escape hatch on a release build. |
| R15 | The release process must record the **signing certificate thumbprint** used, alongside the artifact's SHA-256, in the release notes / deploy record. |
| R16 | The portal's installer directory must serve only verified artifacts. **Delete-then-upload remains the rule** (cPanel does not overwrite), so a stale unsigned MSI must not be left behind. |
| R17 | The agent's existing SHA-256 pin for self-update **stays** after signing is introduced. Signing and hash-pinning are complementary, not alternatives. |

### 3.5 Certificate rotation

| # | Requirement |
|---|---|
| R18 | Track the certificate's expiry and begin renewal **well before** it (code-signing certs are typically 1–3 years; EV/OV hardware issuance is not same-day). |
| R19 | Rotation must not break already-deployed agents — guaranteed by R6 (timestamping), which is why R6 is a hard requirement rather than a nicety. |
| R20 | On rotation, update the recorded thumbprint (R15) and re-verify the published artifacts. |
| R21 | Plan for **overlap**: the new certificate should be in place and test-signed *before* the old one expires. |

### 3.6 Failure behavior (what "blocked" means in practice)

| # | Requirement |
|---|---|
| R22 | A release build that cannot sign **fails**. It does not warn-and-continue. |
| R23 | A release build that cannot timestamp **fails** (R8). |
| R24 | A release build whose output fails `signtool verify` **fails** (R13). |
| R25 | **An unsigned MSI must never reach the production installer directory** once the gate is in force. |
| R26 | This gate is enforced by **process and by CI**. **As of Phase 1B, CI exists and is green** (`.github/workflows/ci.yml`, `ci-gate`), and Phase 1C adds an `authenticode-readiness` job plus repository guards (`tests/repo/authenticode_readiness.test.js`) that keep the signing pipeline honest on every run. The gate is no longer enforced by discipline alone. *(Historical: at Phase 1A there was no CI; that is corrected here.)* |

---

## 4. Founder rulings — signing is not rollout authorization

> ## ✅ FOUNDER RULING (Frankie, 2026-10-18): ALL-CLIENT APPROVALS ARE ALLOWED.
>
> Frankie may now approve a rollout for all clients at once, as well as for one or several named
> clients. Each approval covers only the release it names. The first such approval: **Mac agent 0.6.0
> with Westy Companion for Mac 0.1, all clients.** This replaces the "one client at a time" and "no
> blanket unlock" limits in the 2026-08-10 ruling below. Everything else in that ruling stands: the
> §3 Authenticode requirements, absence of a refusal is not approval, and signing never authorizes
> distribution by itself.

The 2026-08-10 ruling follows; its client-by-client limits are superseded as stated above.

> ## ✅ FOUNDER RULING (Frankie, 2026-08-10): THE GATE IS **OPEN** — client-by-client.
>
> **The condition set on 2026-08-09 has been met and the founder has opened the gate.** The Phase 7
> T-SR two-tenant leak drill returned **GO** and its remediation is deployed to production
> (`90af18f…`, PR #308). Getting there took two rounds and **nine** fixed cross-tenant defects: the
> drill's first run found two, and an adversarial sweep found seven more *after* the re-run had
> passed the checklist clean. Evidence: 70 live probes as a second tenant, 49/49 public pages clean,
> executed two-tenant DB suite 60/60 with five red-green proofs, guards 66/66 —
> [`docs/PHASE_7_TSR_DRILL_PLAN.md`](../PHASE_7_TSR_DRILL_PLAN.md) §11. The founder also
> **acknowledged the §8 residual architectural risks** and **ruled that `enroll-keys.php` keeps
> `require_login()`** (§11.4) on the same date.
>
> ### What is now permitted — and what is not
>
> **PERMITTED:** expanding the agent install base beyond the dogfood/canary endpoints, **one client
> at a time, each expansion approved by Frankie for that specific client.** The per-client approval
> requirement from the 2026-08-09 ruling **SURVIVES UNCHANGED** — it was reaffirmed when the gate was
> opened (2026-08-10), not superseded by it.
>
> **NOT PERMITTED, and not authorised by this ruling:**
> - A fleet-wide or blanket unlock. There is no "the gate is open so ship it everywhere" reading.
>   Each client is its own decision, and the absence of a refusal is not an approval.
> - Rollout to a client that has not been named and approved. Ask; do not infer from precedent.
> - Any relaxation of the mandatory Authenticode requirements in §3, which continue to apply to
>   every release. Signing remains **necessary and still not sufficient**.
> - D8 (signing the PowerShell scripts the agent executes) remains **deferred**, unchanged.
>
> ### Amendment (Frankie, 2026-09-05): fleet-wide AUTO-UPDATE to agent 1.24.0 authorized
>
> The founder explicitly authorized fleet-wide auto-update for the signed 1.24.0 release:
> `agent_update.fleet_wide` set to `true` in the live config (backed up in place as
> `config.php.bak-20260905-fleetwide`; on-disk template SHA-256 verified equal to the pinned
> hash before the flip, portal lint/health clean after). Every enrolled **Windows** endpoint
> below 1.24.0 self-updates on its next heartbeat — 8 devices across the already-enrolled
> clients (8 West Ventures, RPM, Soft Tissue, Thornton Mortgage) were below target at flip
> time; offline devices update when they next check in. macOS/Linux presence agents ignore
> the `update` directive entirely (no self-update path exists on those platforms).
> **Scope limit:** this amendment covers the auto-update of the EXISTING enrolled base to
> 1.24.0 only. New-client agent installs remain client-by-client under the standing ruling
> above, and §3's signing requirements are unchanged.
>
> ### Why the signing pipeline still says "CLOSED" — deliberate, do not "fix" it
>
> `agent/signing/signing-manifest.json` (`signingPolicy.gateStatus`), `.github/workflows/sign-release.yml`
> and their guards (`tests/repo/authenticode_readiness.test.js`,
> `tests/repo/sign_release_workflow.test.js`) **still assert the gate CLOSED, and were deliberately
> left untouched when the gate opened.** Those assertions are a **safety interlock, not a status
> mirror**: the guard is literally named *"no code claims the wider-rollout gate is open"*, and its
> job is to stop the signing machinery from ever being read as rollout authorization. Flipping it to
> match this ruling would delete that property — a successful signing run could then be mistaken for
> permission to deploy agents. **Authorization lives in THIS document and in CLAUDE.md; the signing
> pipeline only ever certifies that something was signed.**
>
> The cost is that `gateStatus` now reads as a stale literal. Renaming that field to something
> unambiguous (e.g. `signingIsNotRolloutAuthorization: true`) is a tracked follow-up in `NEXT.md` —
> a rename, never a weakening of the negative assertion.
>
> ---
>
> **SUPERSEDED — FOUNDER RULING (Frankie, 2026-08-09): the gate REMAINS CLOSED, with its opening
> condition now decided.** *(Preserved as written; its per-client requirement is carried forward
> above and is still in force.)* The gate opens only after the Phase 7 **T-SR adversarial leak drills pass**, and then
> expands **client-by-client, each expansion founder-approved** — never a fleet-wide unlock. The
> existing dogfood/canary endpoints (which include managed client machines enrolled under the
> pre-gate canary base, e.g. RPM) remain the only permitted install base until then. D8 (signing
> the PowerShell scripts the agent executes) is **deferred**, flagged for revisit. Context note:
> most of the D1–D7 procurement questions below were overtaken by events — production signing has
> been LIVE since 2026-07-19 via Azure Trusted Signing (HSM-held key, `CN=8 West Ventures, LLC`)
> per the Phase 1D/1E records — so this ruling is the decision the section still genuinely needed:
> who may receive the agent, and when. The rows below are preserved as written for history.

*(Post-v1.0 governance, 2026-07-21: these decisions are Frankie's alone; Mary is no longer a required
approver. The section originally required both founders — preserved in the history above.)*

### Historical Phase 1C/1D posture — preserved as written, superseded

The following status paragraphs and D1-D8 table are the decision record from 2026-07-13 through the
Phase 1D implementation. They are **not current authority**. Production signing and immutable delivery
went live on 2026-07-19; T-SR returned GO and Frankie opened this gate client-by-client on 2026-08-10.
D1-D7 were overtaken by the Azure Trusted Signing implementation; D8 remains deferred.

**Status (Phase 1C, 2026-07-13):** the signing **readiness pipeline is implemented and CI-verified with a
disposable self-signed certificate** — see [`docs/PHASE_1C_AUTHENTICODE_READINESS.md`](../PHASE_1C_AUTHENTICODE_READINESS.md).
What is **not** decided, and what still blocks wider rollout: **public-certificate procurement and
production signing** (D1–D8 below), and the **enrollment-delivery migration** (the byte-patched portal path
is incompatible with a signed immutable MSI). Readiness implementation did not require these decisions;
production signing and wider rollout do. The gate remains **CLOSED**.

**Update (Phase 1D):** the **enrollment-delivery migration is now implemented** as an immutable MSI
installation path behind a **DEFAULT-OFF** config switch — signed artifacts are delivered byte-for-byte
identical (share token → short-lived install ticket → verbatim artifact stream → `msiexec ENROLLKEY=…`),
signed artifacts must remain byte-identical during delivery. The signing manifest stays policy/
classification only; a separate **release artifact evidence record** (size + SHA-256 + signature) is the
runtime trust anchor the delivery endpoints verify against. See [`docs/PHASE_1D_IMMUTABLE_ENROLLMENT_DELIVERY.md`](../PHASE_1D_IMMUTABLE_ENROLLMENT_DELIVERY.md).
**Production remains in legacy mode, no production certificate exists, and the gate remains CLOSED.** This
removes the *delivery* blocker; **public-certificate procurement and production signing (D1–D8) still block
wider rollout.**

**Historical D1-D8 decision table (not the current rollout gate):**

| # | Decision | Notes / trade-off |
|---|---|---|
| D1 | **OV or EV code-signing certificate (or Artifact Signing)?** | **Correction (2026-07-13):** an earlier version of this row claimed "EV gets **immediate** SmartScreen reputation." That overclaims. Microsoft's current guidance is that SmartScreen reputation is **earned** from an application's download history and other signals; a valid Authenticode signature (OV **or** EV) is a prerequisite, and EV historically *accelerated* reputation, but Microsoft does **not** document a guarantee of *immediate* reputation, and the landscape has shifted (some CAs have deprecated EV code-signing; Microsoft's own **Artifact Signing**/Trusted Signing is now the recommended managed path). Accurate statement: any properly signed, timestamped release stops the "unknown publisher" block; reputation then builds over time, and EV or a well-known signing service tends to build it faster than a brand-new OV cert — but "immediate" should not be promised. Decide between OV, EV, and **Microsoft Artifact Signing** (see the decision table in the Phase 1C doc); Artifact Signing is the likely preferred direction on custody/automation grounds. |
| D2 | **Which CA / issuer?** | Cost, issuance lead time (EV identity validation for an LLC takes days-to-weeks), and hardware/HSM delivery all vary. |
| D3 | **Where does the key live?** | Hardware token shipped to a person, vs. a cloud signing service (HSM-backed key vault + a signing API). A cloud service is far easier to automate in CI later; a physical token means signing can only happen where the token is. **This decision constrains D4.** |
| D4 | **Who is allowed to sign, and from where?** | Today builds happen on Frankie's Windows workstation. Signing from a developer workstation with a hardware token works but does not scale and is a single point of failure. |
| D5 | **Legal signing identity** | The certificate subject must match the legal entity: **8 West IT, LLC**. Confirm the exact registered name, address, and the verification contact the CA will call. |
| D6 | ~~**Does signing land before or after CI exists?**~~ **RESOLVED.** CI landed first (Phase 1B, green on `main`), then the signing *readiness* pipeline (Phase 1C, this doc's Phase 1C companion). The remaining sequencing question is production signing vs the enrollment-delivery migration: **the migration must land before a signed installer can ship** (a signed MSI cannot be byte-patched), so production signing is gated on it. |
| D7 | **Budget and timeline** | EV certificates plus hardware are a real recurring cost, and issuance is not instant. Wider rollout must be scheduled *after* issuance, not in parallel with it. |
| D8 | **Do we sign the PowerShell scripts** the agent executes (script library / automations)? | Out of scope for this gate, but the same trust question will arise if script execution policy is ever tightened. Flagged, not decided. |

---

## 5. Summary

- **The gate is OPEN; Frankie approves each release for named clients or for all clients (2026-10-18).**
  Mac agent 0.6.0 with Westy Companion is approved for all clients. Absence of a refusal is not
  approval, and an approval for one release grants nothing for another.
- **Production installers and the agent service binary are Authenticode-signed** under
  `CN=8 West Ventures, LLC`, timestamped, and delivered through the immutable path. Every future
  first-party release must continue to satisfy §3.
- **Signing never authorizes rollout.** The signing pipeline proves artifact identity/integrity only;
  client authorization lives in §4 and `CLAUDE.md`.
- **D8 remains deferred.** The gate opening did not authorize signing or changing the execution policy
  of tenant-authored PowerShell.
- **Pool activation is independent.** An approved agent recipient does not imply that
  `tenancy.mode = 'pool'` is live, and a pool flip does not approve an agent recipient. See
  [`docs/PHASE_7_POOL_ACTIVATION_READINESS.md`](../PHASE_7_POOL_ACTIVATION_READINESS.md).

**Historical original summary — preserved as the pre-signing stopping point, not current truth:**

> - **The gate is CLOSED.** The agent is unsigned today — verified, not assumed.
> - **Dogfood on 8 West's own endpoints may continue** unsigned.
> - **The first customer endpoint requires signing.** So does fleet-wide auto-update, and any public download.
> - **Timestamping (R6–R8) and hardware key protection (R10) are the two requirements most likely to be
>   skipped under time pressure, and are the two most expensive to get wrong** — an untimestamped signature
>   breaks every deployed agent at certificate expiry, and a soft key undermines the entire exercise.
> - **Nothing here is implemented, and nothing may be implemented without founder (Frankie) approval on §4.**
