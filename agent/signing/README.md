# Milepost agent — Authenticode signing (Phase 1C readiness)

This directory is the signing pipeline. **Phase 1C is readiness only: no production certificate exists, no
production artifact is signed, and the wider-rollout gate stays CLOSED.** A self-signed test certificate
creates **no public trust** and is **not** production signing.

## Files

| File | Purpose |
|---|---|
| `signing-manifest.json` | Explicit, wildcard-free classification of every artifact and how it is signed. |
| `signing-receipt.schema.json` | Credential-free receipt format; written only after full verification. Production receipts must carry non-null timestamp evidence; Test receipts may leave it null. |
| `MilepostSigningPolicy.psm1` | Import-safe, side-effect-free policy module — the SINGLE implementation of digest-evidence parsing, timestamp-evidence parsing, cert-store sign arguments (`/sm`), and manifest enforcement. Both the signing tool and its unit tests call it. |
| `MilepostSigningPolicy.Tests.ps1` | Deterministic unit tests for the module (no certificate, no signtool, no network). |
| `Invoke-MilepostAuthenticode.ps1` | The signing tool — `Plan` / `Test` / `Production` / `Verify`. |
| `Test-AuthenticodeReadiness.ps1` | Ephemeral, self-signed end-to-end proof. The only signing CI runs. |

## Verification is fail-closed on real evidence

- **Digest evidence (M1).** The signature digest is PARSED from `signtool verify /v` output (`Hash of file (<alg>)` / `Digest Algorithm: <alg>`) and normalized to uppercase. It is **never defaulted**: an absent digest, SHA-1, or any non-SHA256 value **fails** verification. The value recorded in the receipt is the value actually parsed.
- **Certificate store + `/sm` (M2).** The provider selects a certificate by exact thumbprint and **retains the store it was found in.** A `LocalMachine\My` certificate is signed with `/sm` (signtool searches `CurrentUser` by default); a `CurrentUser\My` certificate is signed without it.
- **Manifest enforcement (M3).** In `Production`, every artifact is matched — by its **canonical path**, never a caller-supplied role — against the committed manifest **before** any certificate lookup. Only a first-party entry marked for a signing phase may be signed. Third-party artifacts (RustDesk), `neverResign` entries, versioned copies, unknown/unclassified paths, ambiguous matches, and out-of-repo / traversal paths are all rejected.
- **Truthful receipts (M4).** `Production` requires `-ReceiptPath`; the receipt's timestamp is the **actual parsed TSA time** from verification (never `Get-Date`), and a required-but-unparseable timestamp **fails closed**.

Full design: [`docs/PHASE_1C_AUTHENTICODE_READINESS.md`](../../docs/PHASE_1C_AUTHENTICODE_READINESS.md).
Requirements and the closed gate: [`docs/security/AUTHENTICODE_WIDER_ROLLOUT_GATE.md`](../../docs/security/AUTHENTICODE_WIDER_ROLLOUT_GATE.md).

## Modes (`Invoke-MilepostAuthenticode.ps1`)

- **Plan** — validate parameters and print what *would* be signed. No signing.
- **Test** — sign with an in-store certificate (e.g. ephemeral). SHA-256. Timestamp optional (the cert is
  disposable).
- **Production** — full fail-closed signing. **RFC 3161 timestamp mandatory.** Verifies every artifact.
  Never uploads or publishes. Refuses the byte-patched delivery path. (Not run in Phase 1C CI.)
- **Verify** — `signtool verify /pa /all /v` only.

## Providers

- **CertificateStore** — a cert in the Windows store, selected by **exact thumbprint** (includes a
  hardware-token cert). Requires Code Signing EKU + private key + in-date; unambiguous. **No PFX path, no
  password, no key export.**
- **ArtifactSigning** — Microsoft Artifact Signing (formerly *Trusted Signing*). Phase 1C builds the
  SignTool `/dlib /dmdf` **argument plan only** — no Azure resource, no auth, no OIDC. Its metadata JSON
  holds only `Endpoint` / `CodeSigningAccountName` / `CertificateProfileName` / `CorrelationId` and **must
  contain no credentials.** Production `ArtifactSigning` is refused in Phase 1C.

## Phase 1D consumes this manifest as artifact evidence

Immutable enrollment delivery (Phase 1D) uses `signing-manifest.json` as the **authoritative artifact
evidence**: the portal resolves the installer for a deployment's variant by matching the filename against a
first-party installer entry here, then streams that exact file **byte-for-byte unchanged** and verifies its
size + SHA-256. Signed artifacts must remain byte-identical during delivery. Production still delivers in
**legacy** mode, no production certificate exists, and the wider-rollout gate stays CLOSED. See
[`docs/PHASE_1D_IMMUTABLE_ENROLLMENT_DELIVERY.md`](../../docs/PHASE_1D_IMMUTABLE_ENROLLMENT_DELIVERY.md).

## Immutable-MSI rule (non-negotiable)

A signed MSI is immutable — **any byte changed after signing invalidates the signature.** The portal's
`download.php` byte-patches the `ENROLLKEY` placeholder into the served template, which is **incompatible**
with a signed MSI. Signed installers deliver enrollment via the existing MSI property instead:

```
msiexec /i EightWestAgent.msi ENROLLKEY=<64-hex-key> PORTAL=<url> /qn
```

Signing order: build agent → **sign exe** → WiX package → **sign MSI** → **verify** → versioned **copies of
the signed MSI**. RustDesk is third-party/vendor-signed and is **never** re-signed by 8 West IT.

## Local use (needs Windows + .NET SDK + WiX 5.0.2 + Windows SDK SignTool)

```powershell
# End-to-end readiness proof with a throwaway self-signed cert (cleans up after itself):
./agent/signing/Test-AuthenticodeReadiness.ps1

# Dogfood templates (unsigned — current default, unchanged):
./agent/build-templates.ps1                      # Variant Both, SigningMode None

# Validate the signing pipeline with your own in-store cert (Test signing; not for the portal path):
./agent/build-templates.ps1 -Variant Lite -SigningMode Test -CertificateThumbprint <40-hex>

# Plan a production command without signing:
./agent/signing/Invoke-MilepostAuthenticode.ps1 -Mode Plan -Provider ArtifactSigning `
  -ArtifactSigningMetadataPath <sample.json> -TimestampUrl http://timestamp.acme/rfc3161 -Artifact <file>
```

`-SigningMode Production` on the templates is **refused** — the templates feed the byte-patched portal path
and cannot be production-signed until the enrollment-delivery migration lands.

## Never

- Never commit a certificate, private key, `.pfx`/`.p12`/`.snk`/`.key`, signed MSI/EXE, receipt, or signing
  log. `.gitignore` covers the key material and build output.
- Never re-sign a third-party binary (RustDesk keeps its vendor signature).
- Never upload or publish a signing output from CI.
- Never claim the gate is open.
