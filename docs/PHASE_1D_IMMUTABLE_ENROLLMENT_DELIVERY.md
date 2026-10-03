# Phase 1D — Immutable Enrollment Delivery

**Status: LIVE IN PRODUCTION.** Production uses the immutable path with a real 8 West certificate and signed
artifacts; `legacy` remains the code-default rollback path. Wider rollout is still approved client by client,
never inferred from the live delivery mechanism. The 2026-08-21 transfer-window hotfix is deployed at
`17b8fadf7eb1f468b7e9760aa32a488c36686b3e`: Windows bootstraps retain a four-hour transfer window even when
protected production configuration still carries the former 30-minute sample value. See the
[`production incident record`](deployment/WINDOWS_INSTALLER_TICKET_EXPIRY_HOTFIX_2026_08_21.md).

Customer portal setup also checks retained identity and verifies enrollment/check-in as described in
[customer installer ownership verification](CUSTOMER_INSTALLER_OWNERSHIP.md). A Windows Installer
success code alone does not establish that the device joined the selected business. Download a new
setup file after this fix is deployed: previously downloaded CMD files embed the previous bootstrap.

Phase 1D replaces the byte-patched enrollment-delivery architecture with an **immutable** MSI
installation path, so that a signed MSI can be delivered without altering a single byte. It ships
disabled: `installer_delivery.mode` defaults to `legacy`, and legacy remains available as the
migration rollback.

---

## 1. Legacy vs immutable request flow

### Legacy (default, unchanged)
1. `deploy.php` shows a link `…/download.php?k=<enrollment-key>` (the raw key is in the URL).
2. `download.php` reads the template MSI, **byte-patches** the real key into a fixed-length
   placeholder with `substr_replace()`, and streams the mutated bytes.
3. The mutation changes the file, so the MSI **cannot be Authenticode-signed** on this path.

### Immutable (Phase 1D)
1. `deploy.php` shows a link `…/download.php?t=<deployment-share-token>` — a signed token, **never
   the raw key**.
2. `download.php` verifies the share token, rechecks the deployment row, issues a **time-limited
   install ticket**, and hands out a no-store `.cmd` bootstrap containing only the ticket and the
   non-secret portal URL.
3. The bootstrap calls `installer_manifest.php` (ticket-authenticated) for the enrollment key, the
   exact artifact URL, SHA-256, size, variant, portal URL, and Authenticode policy.
4. The bootstrap downloads the **exact, unmodified** MSI from `installer_artifact.php`
   (ticket-authenticated), verifies size + SHA-256 (and Authenticode when required), then runs
   `msiexec /i <msi> ENROLLKEY=<key> PORTAL=<url> /qn /norestart`.
5. **No MSI byte is changed** at any step. The key reaches the service through the existing MSI
   `ENROLLKEY` property and its registry write.

---

## 2. Trust boundaries and token purposes

All token signing uses a **domain-separated subkey** derived from the server `app_secret`
(`HMAC-SHA256(app_secret, "milepost:immutable-enrollment:v1")`). The raw `app_secret` is never used
directly to sign a payload. Two **non-interchangeable** HMAC-SHA256 token types exist; there is no
generic "decode any token" primitive, so one purpose can never be replayed as the other.

| | **Deployment-share token** | **Install ticket** |
|---|---|---|
| Purpose | `deployment-share` | `immutable-install` |
| Carries | version, purpose, enrollment-row id | version, purpose, row id, issued-at, expiry, random nonce |
| Raw key? | **No** | **No** |
| Lifetime | long-lived; validity is the row's `is_active` + `expires_at`, rechecked every use | bounded (default 4 hours; **hard max 4 hours**) |
| Where | deployment links / QR codes | the generated bootstrap + `Authorization` headers only |
| Dies when | row disabled/expired/deleted, or `app_secret` rotates | it expires, or the row is disabled/expired, or `app_secret` rotates |

Tokens are URL-safe base64 (no padding), verified with `hash_equals`, and strictly checked for
version, purpose, exact field set (no unknown fields), integer/timestamp validity, nonce shape, and
maximum lifetime. There is no algorithm-negotiation field and no IP/user-agent binding.

---

## 3. Ticket lifetime and replay limits (stateless design)

The install ticket is **stateless** — it is not stored server-side, so it cannot be individually
revoked or one-time-limited. The mitigations are:
- a **bounded TTL** (default and hard-capped at 4 hours), long enough to transfer the downloaded installer to a new laptop while keeping the replay window finite;
- the Windows download path enforces that four-hour transfer window even when a pre-existing server configuration still contains the former 30-minute sample value;
- **row re-validation on every request** — a disabled or expired deployment kills all its
  outstanding tickets immediately (`is_active`, `expires_at`);
- **no raw key in the ticket** — a captured ticket only lets the holder fetch the same
  deployment's installer during the short window, exactly as the deployment link already allows.

A future hardening (out of scope for Phase 1D) could add server-side single-use nonce tracking; the
nonce field is already present to enable it.

---

## 4. Endpoint contracts

### The artifact evidence chain (trust anchor)

The signing manifest (`agent/signing/signing-manifest.json`) is **policy/classification only** — it has
no release-specific size or SHA-256, and must not be treated as sufficient delivery evidence. Runtime
delivery consumes a separate **release artifact evidence record**
(`installers/immutable-artifact-evidence.json`, kind `milepost-immutable-artifact-evidence`, generated by
the signing/release process) with, per variant: exact `variant`, `filename`, positive `sizeBytes`,
lowercase 64-hex `sha256`, a `signature` object (`status`, `signerSubject`, `thumbprint`,
`digestAlgorithm`, `timestamp`), and a `schemaVersion`. The signing manifest authorizes the *filename
classification*; the evidence record supplies the *size/SHA/signature* the endpoints verify against. The
endpoints **never** self-compute a digest and advertise that same digest as the sole trust check.

### `GET /installer_manifest.php` — `Authorization: Milepost-Install <ticket>`
- GET only; ticket **only** from the `Authorization` header (never query/form/cookie/alternate).
- Fails closed on an empty/weak/sample `app_secret`.
- Validates the ticket (version, purpose, HMAC, timestamps, exclusive expiry, max lifetime, exact-length
  nonce, row id), then rechecks the row's active/expiry state.
- Classifies the variant's filename against the signing manifest, then requires **exactly one** valid
  evidence record for the variant (fails generically on missing / duplicate / malformed / stale /
  mismatched evidence, and fails closed if the evidence file is absent), and confirms the actual
  installer's filename + size + SHA-256 **match the record**.
- Returns JSON: `enrollment_key`, `artifact_url` (exactly `<portal>/installer_artifact.php`), `sha256`
  and `bytes` **from the evidence record**, `variant`, `portal_url`, and `authenticode` (`required`,
  `expected_publisher`, `allowed_thumbprints`). When `required` is true the policy must be complete
  (non-blank publisher + ≥1 valid thumbprint) or the manifest is refused. Every value is validated
  before emitting.
- `Cache-Control: no-store, private`, `Pragma: no-cache`, `nosniff`. Failures are **generic** and
  never reveal whether a deployment exists; the ticket and key are never logged, audited, or echoed.

### `GET /installer_artifact.php` — `Authorization: Milepost-Install <ticket>`
- Same auth + full re-validation (+ `app_secret` check). Artifact selection comes only from the row's
  variant + the signing manifest + the **same evidence record** — never from a request parameter.
- Requires exactly one valid evidence record and confirms the actual installer matches it
  (filename + size + SHA-256) before streaming; rejects missing / non-regular / outside-root /
  traversal / unreadable artifacts (realpath containment).
- Streams the MSI **verbatim** (`readfile`) with the evidence record's exact `Content-Length` — no
  patching, wrapping, or recompression. No-store headers, generic errors, never redirects an
  authenticated request.

---

## 5. Bootstrap verification + cleanup

`portal/resources/immutable_installer_bootstrap.ps1` (Windows PowerShell 5.1 compatible):
- validates HTTPS + ticket shape; requests the manifest with the `Authorization` header, no
  redirects, no query credentials;
- validates every manifest field, including a 64-hex key, https/same-origin URLs, SHA-256 shape,
  positive size, known variant, and signature-policy structure;
- downloads the artifact to a unique temp dir with the `Authorization` header and no redirects;
- **verifies exact byte size and SHA-256 before execution**;
- when policy requires it, verifies Authenticode status = Valid, the expected publisher, and an
  allowed normalized thumbprint — **failing closed** on missing/contradictory evidence;
- runs exactly `msiexec /i <msi> ENROLLKEY=<key> PORTAL=<url> /qn /norestart`, treating `0` and
  `3010` (reboot required) as success;
- **removes the MSI and all temp files in `finally`, on success and every failure path**;
- never prints the key, ticket, `Authorization` header, manifest body, or a secret-bearing command
  line; no transcript, no persistent secret storage.

---

## 6. Rollback procedure

Immutable delivery is a config switch. To roll back during migration, set
`installer_delivery.mode` back to `legacy` in `config.php`. `download.php` then serves the
byte-patched template again, `deploy.php` shows the legacy `?k=` links, and the immutable endpoints
go dormant (they refuse every request unless mode is `immutable`). No code change or redeploy of the
application is required beyond the config edit.

---

## 7. Configuration activation prerequisites (for a later, separately-approved Prompt 2)

Immutable mode is **not** activated by Phase 1D. Before it can be turned on in production, all of the
following must be in place (each is out of scope here):
- a strong production `app_secret` (immutable mode fails closed on an empty/weak/sample secret);
- `installer_delivery.mode => 'immutable'` in the production `config.php` (an explicit config flip —
  a release);
- the signing manifest available to the portal — bundled at `portal/installers/signing-manifest.json`
  or present in the repo layout the endpoints look up;
- the **release artifact evidence record** (`portal/installers/immutable-artifact-evidence.json`,
  generated by the signing/release process) present in the trusted installers directory, matching the
  installers actually deployed there;
- the installer MSIs present in the trusted installers directory (as today), byte-identical to the
  evidence record;
- if `require_authenticode` is turned on, real signed installers plus a non-blank publisher and ≥1
  allowed thumbprint configured — which itself depends on the still-closed Authenticode gate.

None of these (config flip, evidence file, signed installers, certificate) are performed by Phase 1D.

---

## 8. Why production remains legacy, and why the gate stays closed

- **Production remains legacy**: the default is `legacy`, and flipping a kill-switch is a release that
  ships a previously-unreviewed surface — it requires Mary + Frankie approval (Prompt 2), not this
  implementation sprint.
  > **ACTIVATION RECORD (2026-07-19): production flipped to `immutable` — Mary + Frankie approved.**
  > All §7 prerequisites were satisfied first: signed templates (sign-release run `29684322892`),
  > `immutable-artifact-evidence.json`, and `signing-manifest.json` hand-placed in the trusted
  > installers directory (unsigned templates parked as `.bak-unsigned`); `require_authenticode=true`
  > with publisher `8 West Ventures, LLC` and a pinned thumbprint. Verified end-to-end by a fresh
  > dogfood enrollment (bootstrap `.cmd` → verbatim signed MSI → `Valid / CN=8 West Ventures, LLC`
  > installed binary → real key → device online). `legacy` remains the rollback path per §6.
  > Shakeout follow-ups: bootstrap should fail early with a clear message on non-elevated runs
  > (observed as bare msiexec 1603), and the MSI package should be marked x64.
- **The wider-rollout gate remains CLOSED** *[the rationale as written at implementation time — "no
  production certificate exists, Artifact Signing is not configured, installers are unsigned" — was
  superseded 2026-07-19: the certificate exists, Artifact Signing is live, and the served installers are
  signed]*: what still holds is the conclusion — **no customer/fleet rollout is authorized.** Immutable
  delivery is the *prerequisite* that makes signed installers deliverable; it is not itself a rollout
  decision, which stays with the founders. See
  [`docs/security/AUTHENTICODE_WIDER_ROLLOUT_GATE.md`](security/AUTHENTICODE_WIDER_ROLLOUT_GATE.md)
  and [`docs/PHASE_1C_AUTHENTICODE_READINESS.md`](PHASE_1C_AUTHENTICODE_READINESS.md).

---

## 9. STANDING RULE — re-pin `allowed_thumbprints` on EVERY signing run

**The thumbprint pin is per-artifact, not per-product. A new signed build means a new leaf
certificate, and an allow-list that still names the previous leaf cannot match the artifact it
serves — enrollment then fails closed, silently.**

Azure Trusted Signing issues **short-lived leaf certificates** (~3 days: the 1.11.5 signing leaf
`CA2E0C8D…` ran 2026-07-31 → 2026-08-03). The signature itself stays valid indefinitely because it
is RFC3161-timestamped, so an *artifact* never "expires" — but the **pin does go stale**, on every
single signing run.

Where it bites: `id_manifest_response()` (in `portal/lib/installer_delivery.php`) refuses to emit a
manifest unless `require_authenticode` has a non-blank publisher and ≥1 valid 40-hex thumbprint, and
the bootstrap (`portal/resources/immutable_installer_bootstrap.ps1`) then verifies the downloaded
MSI's signer thumbprint against exactly that list. Both are working as designed — a stale pin is a
**correct fail-closed refusal of a legitimate artifact**, which is precisely why it is invisible
until someone tries to enroll a device.

> **FINDING (2026-08-03, during the agent 1.12.0 install).** Production pinned
> `allowed_thumbprints = ['9E9889775CCA07335FD542B60FBBFA69EC329EC3']` while the served
> `agent-template-full.msi` (1.11.5) was signed with leaf `CA2E0C8DBD2CCB80F7AB293838AA2794C3E97DBF`.
> The pin matched **neither** the live artifact nor the incoming 1.12.0 one. **Fresh enrollment was
> failing closed for an unknown period** — it was not detected earlier because nothing enrolls on a
> normal day and the failure surfaces only at the bootstrap, on the endpoint. Corrected in the same
> change that installed 1.12.0: re-pinned to the 1.12.0 leaf
> `F9124513AF8ACB2B200666A2EDF551F6AC4E494B`. **Self-update was never affected** — it pins `sha256`
> (see `agent_update_pin()` / `resolve_agent_update()`), not the thumbprint.

> **VERIFICATION (2026-08-05, dry run — full install deferred by founder decision).** A fresh
> deployment link (kid=37) was generated in the live portal and the bootstrap's verification
> sequence was replayed from a real endpoint over the ticket-authenticated path, stopping short of
> `msiexec`: the manifest emitted `allowed_thumbprints = [F9124513…]` / publisher
> `"8 West Ventures, LLC"` / `required: true`; the served artifact measured the exact manifest
> byte count (24,477,696) and SHA-256 (`9393d693…`, equal to the config pin), and
> `Get-AuthenticodeSignature` returned **Valid** with signer `CN="8 West Ventures, LLC"` and leaf
> thumbprint `F9124513…` ∈ the allow-list (RFC3161-timestamped). Every gate the FINDING broke now
> passes. The `msiexec` install + enroll POST — which the defect never touched — were not
> exercised (no never-enrolled Windows machine was available; a dogfood uninstall/reinstall would
> resume its saved `state.json` identity rather than enroll fresh, so it would not have proven the
> path either). **The first real enrollment of a never-enrolled Windows machine completes this
> record — capture its bootstrap output when it happens.**

**Required steps for every agent release** (all four move together — the artifacts, the two hash
pins, and the thumbprint are one atomic change):

1. Place the signed artifacts + `immutable-artifact-evidence.json` in the trusted installers
   directory, preserving the previous set as `*.bak-<prev-version>`.
2. Update `agent_update.expected_sha256` (both `full` and `lite`) to the new hashes.
3. Update `agent_update.target_version`.
4. **Update `installer_delivery.allowed_thumbprints` to the leaf that signed THIS release** — read it
   from the release's `receipt-agent-template-*.json` (`certificateThumbprint`) or
   `immutable-artifact-evidence.json` (`signature.thumbprint`), never from memory.
5. Assert, after the swap, that each on-disk MSI hashes **equal** its config pin. A mismatch means
   `resolve_agent_update()` returns null and the update is never advertised — which looks exactly
   like a canary no-op rather than an error. Verify it explicitly; do not infer it from silence.
6. Then, and only then, opt in the first canary device.

Two operational traps worth keeping written down, both hit during the 1.12.0 install:

- **Test file existence under `sudo`.** The trusted installers directory is `drwxr-x---
  mpdeploy:www-data` and the login user (`ubuntu`) is in neither. An unprivileged `[ -e "$D/$f" ]`
  cannot traverse it and returns **false for files that exist** — it fails *open*. A re-run guard
  written that way does not guard, and in the 1.12.0 script it would have let a second run copy the
  new artifacts over the `*.bak-<prev>` rollback copies, destroying the rollback point. Use
  `sudo test -e`.
- **A `.bak` that no longer holds the old bytes is not a rollback point.** Verify rollback copies by
  **hash** against the previous release, not by presence.
