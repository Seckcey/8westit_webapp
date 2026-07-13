# Phase 1C — Authenticode Readiness and Immutable Artifact Gate

**Produced:** 2026-07-13. Branch `phase-1c-authenticode-readiness`, cut from `main` @ `c7c48f1`.
**The wider-rollout gate remains CLOSED.** Phase 1C builds a real, testable, fail-closed Authenticode
pipeline **without a production certificate** and **without opening the gate.**

---

## 1. What Phase 1C implements

A provider-neutral Authenticode signing + verification pipeline, proven end-to-end in CI with a
**disposable self-signed certificate** — no production identity, no secrets, nothing published.

- **Signing manifest** (`agent/signing/signing-manifest.json`) — explicit, wildcard-free classification of
  every artifact.
- **Signing tool** (`agent/signing/Invoke-MilepostAuthenticode.ps1`) — `Plan` / `Test` / `Production` /
  `Verify` modes; `CertificateStore` and `ArtifactSigning` providers; fail-closed.
- **Ephemeral readiness test** (`agent/signing/Test-AuthenticodeReadiness.ps1`) — the only signing
  operation Phase 1C runs in CI. Builds the real `EightWestAgent.exe`, signs + verifies it and the Lite
  MSI with a throwaway cert, proves that byte-patching a signed MSI breaks the signature, writes a
  credential-free receipt, and cleans up in a `finally` block.
- **Receipt schema** (`agent/signing/signing-receipt.schema.json`) — machine-readable, credential-free
  evidence, written only after every artifact verifies.
- **Build integration** (`agent/build-templates.ps1`) — `-Variant` / `-SigningMode` parameters; the
  immutable signing order; default dogfood behaviour unchanged.
- **CI job** `authenticode-readiness` (windows-2022), wired into `ci-gate`.
- **Guards** (`tests/repo/authenticode_readiness.test.js`) keeping all of the above honest on every run.

## 2. What remains deliberately UNIMPLEMENTED

- No public code-signing certificate is procured or ordered.
- No Azure **Artifact Signing** account, certificate profile, OIDC, secret, or environment is created. The
  `ArtifactSigning` provider **plans** the SignTool `/dlib /dmdf` command only; it does not authenticate or
  sign. Its production support is **not proven** and will not be claimed until a later authorized sprint
  actually signs with the service.
- No production identity is used, no production installer is signed, nothing is uploaded to
  `support.8westit.com`, and no customer/fleet rollout is authorized.
- The portal's byte-patched delivery path (`portal/public/download.php`) is **unchanged** and dogfood-only.

## 3. Exact artifact inventory

| Logical name | Path | Party | Signing phase | Notes |
|---|---|---|---|---|
| `agent-service-exe` | `.../net48/EightWestAgent.exe` | first-party | **before** packaging | The **only** first-party signable executable. No first-party DLLs exist (all references are .NET Framework BCL). `.exe.config` is XML, not signed. |
| `installer-lite-msi` | `dist/templates/agent-template-lite.msi` | first-party | **after** packaging | Agent downloads RustDesk on first run. |
| `installer-full-msi` | `dist/templates/agent-template-full.msi` | first-party | **after** packaging | Bundles the vendor-signed RustDesk installer. |
| `installer-*-versioned` | `agent-template-<v>-v<ver>.msi` | first-party | none (copy of signed) | Byte-copy made **after** signing; carries the embedded signature; never re-signed. |
| `rustdesk-bundled-installer` | `installer/rustdesk-setup.exe` | **third-party** | **never** | RustDesk 1.4.8, **vendor-signed**. Never re-signed by 8 West IT; integrity guaranteed by the pinned SHA-256 gate. |

## 4. Signing order (immutable)

1. `dotnet build` → `EightWestAgent.exe`
2. **Sign** `EightWestAgent.exe` (first-party) **before** packaging
3. **Verify** the signed executable
4. `wix build` — packages the **already-signed** exe into the MSI
5. Placeholder sanity check (before MSI signing)
6. **Sign** the MSI **after** packaging is complete
7. **Verify** the signed MSI
8. Create versioned **copies from the signed MSI** (a copy preserves the signature byte-for-byte)

No byte change ever occurs after MSI signing.

## 5. Verification order

Every signature is verified with `signtool verify /pa /all /v`, requiring: **zero exit code**, no warning,
a captured signer subject, certificate thumbprint, digest algorithm (**SHA-256** only), and — in
**Production** — a present RFC 3161 timestamp. A verify warning or nonzero exit is treated as failure.

## 6. Receipt format

`signing-receipt.schema.json`. Per artifact: filename, logical role, product version, file size, SHA-256,
signing provider, signer subject, certificate thumbprint / issuer / validity dates, signature digest,
timestamp authority, timestamp time, SignTool version, build commit SHA, verification result. It contains
**no credential, token, password, private-key reference, or secret**. A release receipt is written **only
after every required artifact verifies** (`allVerified: true`).

## 7. Why MSI byte-patching breaks Authenticode — and why signed MSIs must be immutable

Authenticode signs a hash of the file. **Any byte changed after signing invalidates the signature.** The
portal's current delivery (`portal/public/download.php:65`) does
`substr_replace($bytes, $key, $pos, strlen($ph))` — it **byte-patches** the 64-char `ENROLLKEY` placeholder
into the served template MSI per client. That mutation would break any Authenticode signature on the MSI.

This is proven in CI: the readiness test signs a Lite MSI, copies it, byte-patches the placeholder with a
fake key in the copy, and asserts the copy **fails** `signtool verify` (locally reproduced as
`0x80096010` / `TRUST_E_BAD_DIGEST`) while the original still verifies.

**Therefore a production-signed MSI must be immutable**, and enrollment must be delivered a different way.

## 8. The immutable-installer contract — existing `ENROLLKEY` support

`agent/installer/Product.wxs` **already** exposes the enrollment key as an MSI property (`Property
Id="ENROLLKEY"`), so a signed, unmutated MSI can receive the key at install time:

```
msiexec /i EightWestAgent.msi ENROLLKEY=<64-hex-key> PORTAL=<url> /qn
```

This is the immutable-installer contract. It does **not** require touching the signed bytes.

## 9. Why the portal delivery path is not migrated in this sprint

Switching production delivery from byte-patched templates to immutable `ENROLLKEY`-property installers is a
**runtime change** to how the portal serves and how enrollment reaches the endpoint. That is a separate,
approval-gated **enrollment-delivery migration** sprint. Phase 1C is signing *readiness*: it leaves
`download.php` untouched, keeps the byte-patched path dogfood-only, and does **not** switch delivery. The
build script even **refuses** `-SigningMode Production` for the templates, because a production-signed
template fed to the byte-patcher would be broken by design.

## 10. Why the gate remains closed

- No public code-signing certificate exists; nothing is production-signed.
- Enrollment delivery for signed immutable MSIs is not yet migrated (§9).
- The signing-identity, CA, key-custody, budget, and timeline decisions (D1–D8 in the gate doc) are not yet
  made.

Wider rollout stays prohibited. Existing dogfood/canary endpoints remain the only exception.

## 11. Provider contracts

### CertificateStore
A code-signing certificate exposed through the Windows certificate store — **including a hardware-token-
backed certificate**. Selected by **exact thumbprint**. Requires the Code Signing EKU, a private key, and
current validity; rejects an ambiguous selection. It does **not** accept a PFX path or password and never
exports the private key. This provider **executes** signing (with the ephemeral cert in Test; with a real
HSM/token cert in a future authorized Production run).

### Artifact Signing (Microsoft; formerly *Trusted Signing*)
The official SignTool DLib flow: `/dlib`, `/dmdf`, SHA-256 file digest, RFC 3161 timestamp, SHA-256
timestamp digest. Phase 1C constructs the **argument plan** only. It creates no Azure resource, does not
authenticate, uses no OIDC, and puts no real account/profile/tenant/subscription/endpoint value in the
repository — only a placeholder metadata schema (`Endpoint`, `CodeSigningAccountName`,
`CertificateProfileName`, `CorrelationId`), which must contain **no credentials**. Production
`ArtifactSigning` is explicitly **refused** by the tool in Phase 1C.

## 12. Decision table — Artifact Signing vs public CA cert on a hardware token

| Dimension | **Microsoft Artifact Signing** (formerly Trusted Signing) | **Public CA cert on a hardware token** |
|---|---|---|
| Private-key custody | Keys generated/held in a Microsoft-managed **HSM** (FIPS 140-2 Level 2+); never leaves the service. | Key on a **FIPS hardware token** in someone's possession; never exportable. |
| Automation | API/DLib flow designed for CI; signs from any authorized runner. | Signing only where the token is physically plugged in. |
| GitHub integration | Supported via the SignTool DLib flow (auth via Azure identity/OIDC in a later sprint). | Manual; a hosted runner cannot reach a physical token. |
| Auditability | Central, per-signing audit trail in Azure. | Whatever the operator records; weaker. |
| Availability | Service-backed; no single physical dependency. | Single physical token = single point of failure. |
| Recovery | Re-issue via the service. | Re-ship a token; slower. |
| Identity validation | Azure-verified subscriber + a certificate profile tied to the legal entity. | CA performs OV/EV identity validation on **8 West IT, LLC**. |
| Recurring cost | Subscription/usage-based. | Per-cert (1–3 yr) + token hardware. |
| Operator dependency | Low — any authorized identity can sign. | High — tied to the token holder. |
| Timestamp behaviour | RFC 3161 timestamping (same requirement either way). | RFC 3161 timestamping. |
| Certificate rotation | Managed by the service/profile. | Manual re-issue + overlap before expiry. |
| Blast radius | Scoped Azure identity; revocable centrally. | A lost/stolen token is a physical-key compromise. |

**Recommendation (evidence-based, not procured):** **Microsoft Artifact Signing** is the likely preferred
direction — HSM-backed key custody, lifecycle management, central auditability, and supported build
integration make it the better fit for automating signing in CI later, and it avoids the single-point-of-
failure of a physical token. **Unknowns that must be confirmed before committing:** regional availability
and 8 West IT's eligibility/onboarding, the exact identity-validation process and lead time for an LLC,
current pricing, and how the CI auth (managed identity / OIDC) will be set up **without** putting a secret
in this repo. None of this is procured or configured here.

## 13. Remaining decisions for Mary and Frankie

1. **Signing approach:** Artifact Signing vs hardware-token public cert (§12). Recommended: Artifact Signing.
2. **Procure the certificate/service** — including CA/issuer, legal subject (**8 West IT, LLC**), budget,
   and issuance lead time. (Not authorized in this sprint.)
3. **Authorize the enrollment-delivery migration** (§14) — required before any signed installer can ship.
4. **Wire `ci-gate` into a branch-protection required check** — a separate GitHub-settings decision.

## 14. Exact next sprint — enrollment-delivery migration (required before wider rollout)

Migrate production enrollment from **byte-patching** (`download.php`) to the **immutable `ENROLLKEY`
property** contract (§8). Concretely: serve a single signed, unmutated MSI and deliver the per-client key
via the install command / a companion mechanism that does not touch the MSI bytes; retire the placeholder
patch on the production path; keep SHA-256 pinning. This is a runtime change to the portal and enrollment
flow, so it is its own approval-gated sprint. Until it lands, signed installers cannot ship and the gate
stays closed.

## 15. Failure, rollback, compromise, rotation, timestamps

- **Fail-closed:** a missing artifact, an unsigned first-party file, a third-party artifact in the 8 West
  signing set, a missing/failed timestamp (Production), or any verification warning/nonzero result **fails
  the build**. There is no `--skip-signing` escape hatch and no silent unsigned fallback.
- **Rollback:** because Phase 1C changes only CI/tests/tooling/docs (no production delivery), rollback is
  simply reverting the branch — no deployed artifact to withdraw.
- **Certificate compromise:** revoke the certificate, re-issue, re-sign, and re-publish. Revocation
  invalidates **untimestamped** signatures retroactively — which is why RFC 3161 timestamping is mandatory
  (a timestamped signature stays valid past revocation/expiry for already-installed endpoints).
- **Rotation:** track expiry; obtain and **test-sign** with the new certificate *before* the old expires;
  overlap so already-deployed agents (protected by timestamping) are unaffected.
- **Timestamps:** Production requires an RFC 3161 TSA (`/tr … /td SHA256`), retried a bounded number of
  times, then fatal. Test mode may omit network timestamping because its certificate is disposable.

## 16. CI test signing is NOT production signing

The CI readiness job signs with a **self-signed test certificate created and destroyed within the run**. A
self-signed certificate creates **no public trust** — Windows/SmartScreen would still warn. It proves the
*pipeline* works; it does not make any artifact trustworthy to a customer. **No customer rollout is
authorized.**
