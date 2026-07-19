# Production-Signing Sprint — Plan (APPROVED and IMPLEMENTED 2026-07-19)

**Status: IMPLEMENTED (the wider-rollout gate stays CLOSED regardless of this sprint).**
Approved 2026-07-19 with the verbatim line **"Mary and Frankie approve the signing sprint"**
(unlock item (a)); identity validation **passed** under **8 West Ventures, LLC** and the issued
subject is on record below (unlock item (b)). The implementation landed the same day:
`.github/workflows/sign-release.yml`, the ArtifactSigning Production wiring in
`agent/signing/Invoke-MilepostAuthenticode.ps1` + `agent/build-templates.ps1`, the evidence emitter
`agent/signing/New-ImmutableArtifactEvidence.ps1`, publisher alignment in
`agent/signing/signing-manifest.json`, and the posture guard
`tests/repo/sign_release_workflow.test.js`. **The first signed release still requires unlock
item (c)** — the `milepost-signing` environment with the six variables + federated credential —
and a founder-dispatched run verified by its `SIGN RELEASE OK` log marker and receipts.

## What this sprint delivers

Signed `EightWestAgent.exe` + `agent-template-{lite,full}.msi`, produced by a **new, separate,
manual GitHub workflow** (`sign-release.yml`), verified fail-closed by the existing Phase 1C
pipeline, with a credential-free receipt and the Phase 1D `immutable-artifact-evidence.json` for
each signed template. Artifacts are uploaded as workflow artifacts for **Frankie to place** in the
server's installer directory by hand — no workflow gains production-server access.

## Design constraints (all inherited, none new)

1. **`ci.yml` stays test-only forever** — no secrets, no signing credential, no artifact upload.
   Production signing therefore lives in its own `workflow_dispatch`-only workflow, mirroring the
   deploy workflow's shape: manual dispatch, `main`-only, a dedicated **`milepost-signing`**
   environment holding the Azure identifiers, an explicit confirmation phrase
   (`SIGN MILEPOST RELEASE`), and fail-closed validation at every step.
2. **Secretless auth:** Azure OIDC federated credential (already created founder-side, step 6)
   scoped to the signing environment. No PFX, no client secret, no key material anywhere — the
   private key never leaves Azure's HSM.
3. **The existing pipeline is the only signer.** `Invoke-MilepostAuthenticode.ps1 -Mode Production`
   with the **ArtifactSigning** provider (already built in Phase 1C: SignTool `/dlib /dmdf` plan,
   credential-free metadata JSON of Endpoint/Account/Profile). The sprint removes only the
   "refused in Phase 1C" latch for ArtifactSigning Production, changing none of the fail-closed
   semantics: SHA-256 digest evidence parsed (never defaulted), mandatory RFC 3161 timestamp,
   manifest enforcement (RustDesk never re-signed), truthful receipts.
4. **Signing order:** exe signed **before** WiX packaging (gate R2), then the MSIs (R1); verify
   all (`/pa /all /v`); emit receipts + per-variant immutable-artifact evidence.
5. **Publisher-string alignment (from the ISSUED profile, verbatim — never guessed):**
   the actual certificate subject gets copied into `config.sample.php`
   `installer_delivery.expected_publisher` (fail-closed signer substring used by the Phase 1D
   bootstrap) and `EightWestAgent.csproj` `<Company>`; the plan is not executable until the
   founders paste that subject string.

## Explicit non-goals (each its own future founder decision)

- **Opening the wider-rollout gate** — signed artifacts alone do not open it.
- **Flipping `installer_delivery.mode` to `immutable`** (P2) — a separate release.
- **Any agent fleet update** (`agent_update` stays OFF; P5 evidence comes later, dogfood-first).
- Any change to `ci.yml`, the deploy workflow, or the protected deploy path (installers are
  explicitly outside its scope and stay that way).

## Acceptance criteria

1. `sign-release.yml` green run producing: signed exe + both signed MSIs, `signtool verify`
   evidence for each, receipts with parsed TSA timestamps, immutable-artifact evidence records.
2. On a Windows endpoint, the MSI's Properties → Digital Signatures shows the 8 West Ventures
   certificate, timestamped; SmartScreen shows the verified publisher (reputation accrues with
   installs).
3. Repo guards updated the same sprint: the ci-workflow guard must confirm `ci.yml` is untouched;
   a new guard pins `sign-release.yml`'s dispatch-only trigger, environment scoping, confirmation
   phrase, and absence of any server/deploy step.
4. Gate doc + roadmap updated to "production signing IMPLEMENTED; wider-rollout gate still
   CLOSED" — with the honesty guard wording preserved.

## What unlocks execution

Reply with: **(a)** "Mary and Frankie approve the signing sprint", **(b)** the exact certificate
subject string from the issued profile, and **(c)** confirmation the `milepost-signing` GitHub
environment exists with `AZURE_TENANT_ID` / `AZURE_CLIENT_ID` / `AZURE_SUBSCRIPTION_ID` /
`TRUSTED_SIGNING_ENDPOINT` / `TRUSTED_SIGNING_ACCOUNT` / `TRUSTED_SIGNING_PROFILE` set.

> **(b) RECEIVED — 2026-07-19, founder-supplied after `Validation Pass`:**
> `CN=8 West Ventures, LLC, O=8 West Ventures, LLC, STREET=1980 Longs Hill Rd, L=El Cajon,
> S=California, C=US, PC=92021`
> The fail-closed substring configured in `expected_publisher` (and the agent `<Company>` /
> installer `Manufacturer`) is **`8 West Ventures, LLC`** — matching CN and O; alignment landed
> ahead of the sprint in the publisher-legal-entity PR.
>
> **(a) RECEIVED — 2026-07-19, verbatim: "Mary and Frankie approve the signing sprint."**
> **(c) SATISFIED — 2026-07-19:** the `milepost-signing` environment holds the six variables and the
> federated credential (scoped to the environment after an initial `milepost-production` mis-scope
> was corrected in place).
>
> **EXECUTED — 2026-07-19: the first signed release exists.** Run `29684322892` (commit
> `b68e338d…`): exe + both template MSIs signed under `CN=8 West Ventures, LLC`
> (thumbprint `9E9889775CCA07335FD542B60FBBFA69EC329EC3`), timestamped, verified, `SIGN RELEASE OK`;
> receipts + immutable-artifact evidence in the workflow artifact (founder-downloaded). The shakeout
> fixed three real defects en route: the leaf-vs-root verify-evidence parser (PR #73), the WiX Util
> extension missing on fresh runners (PR #74), and the manifest publisher substring that predated the
> issued subject (PR #70). Production installers remain the unsigned legacy templates until the
> `installer_delivery.mode` flip; the wider-rollout gate stays CLOSED.
