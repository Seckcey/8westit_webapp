# Phase 1D — Immutable Enrollment Delivery

**Status: IMPLEMENTED behind a DEFAULT-OFF config switch. Production remains LEGACY. The
Authenticode wider-rollout gate remains CLOSED.** No production certificate exists, no production
installer is signed, nothing is deployed, and no customer/fleet rollout is authorized.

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
2. `download.php` verifies the share token, rechecks the deployment row, issues a **short-lived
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
| Lifetime | long-lived; validity is the row's `is_active` + `expires_at`, rechecked every use | short-lived (default 30 min; **hard max 60 min**) |
| Where | deployment links / QR codes | the generated bootstrap + `Authorization` headers only |
| Dies when | row disabled/expired/deleted, or `app_secret` rotates | it expires, or the row is disabled/expired, or `app_secret` rotates |

Tokens are URL-safe base64 (no padding), verified with `hash_equals`, and strictly checked for
version, purpose, exact field set (no unknown fields), integer/timestamp validity, nonce shape, and
maximum lifetime. There is no algorithm-negotiation field and no IP/user-agent binding.

---

## 3. Ticket lifetime and replay limits (stateless design)

The install ticket is **stateless** — it is not stored server-side, so it cannot be individually
revoked or one-time-limited. The mitigations are:
- a **short TTL** (default 30 min, hard-capped at 60), so the replay window is small;
- **row re-validation on every request** — a disabled or expired deployment kills all its
  outstanding tickets immediately (`is_active`, `expires_at`);
- **no raw key in the ticket** — a captured ticket only lets the holder fetch the same
  deployment's installer during the short window, exactly as the deployment link already allows.

A future hardening (out of scope for Phase 1D) could add server-side single-use nonce tracking; the
nonce field is already present to enable it.

---

## 4. Endpoint contracts

### `GET /installer_manifest.php` — `Authorization: Milepost-Install <ticket>`
- GET only; ticket **only** from the `Authorization` header (never query/form/cookie/alternate).
- Validates the ticket (version, purpose, HMAC, timestamps, max lifetime, nonce, row id), then
  rechecks the row's active/expiry state.
- Resolves the artifact from **trusted config + the signing manifest** (never from the request):
  the variant comes from the row, the filename is validated against a first-party installer entry in
  `agent/signing/signing-manifest.json`, and size/SHA-256 are computed from the actual file.
- Returns JSON: `enrollment_key`, `artifact_url` (https, same origin), `sha256`, `bytes`, `variant`,
  `portal_url`, and `authenticode` (`required`, `expected_publisher`, `allowed_thumbprints`). Every
  value is validated before emitting.
- `Cache-Control: no-store, private`, `Pragma: no-cache`, `nosniff`. Failures are **generic** and
  never reveal whether a deployment exists; the ticket and key are never logged, audited, or echoed.

### `GET /installer_artifact.php` — `Authorization: Milepost-Install <ticket>`
- Same auth + full re-validation. Artifact selection comes only from the row's variant + the signing
  manifest — never from a request parameter.
- Rejects missing / non-regular / outside-root / traversal / unreadable artifacts (realpath
  containment).
- Streams the MSI **verbatim** (`readfile`) with an exact `Content-Length` — no patching, wrapping,
  or recompression. No-store headers, generic errors, and never redirects an authenticated request.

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
- `installer_delivery.mode => 'immutable'` in the production `config.php` (an explicit config flip —
  a release);
- the signing manifest available to the portal — bundled at `portal/installers/signing-manifest.json`
  or present in the repo layout the endpoints look up;
- the installer MSIs present in the trusted installers directory (as today);
- if `require_authenticode` is turned on, real signed installers plus the allowed publisher /
  thumbprints configured — which itself depends on the still-closed Authenticode gate.

---

## 8. Why production remains legacy, and why the gate stays closed

- **Production remains legacy**: the default is `legacy`, and flipping a kill-switch is a release that
  ships a previously-unreviewed surface — it requires Mary + Frankie approval (Prompt 2), not this
  implementation sprint.
- **The wider-rollout gate remains CLOSED**: no production code-signing certificate exists, Microsoft
  Artifact Signing is not configured, production installers are unsigned, and no customer/fleet
  rollout is authorized. Immutable delivery is the *prerequisite* that makes signed installers
  deliverable; it is not itself the act of signing or rolling out. See
  [`docs/security/AUTHENTICODE_WIDER_ROLLOUT_GATE.md`](security/AUTHENTICODE_WIDER_ROLLOUT_GATE.md)
  and [`docs/PHASE_1C_AUTHENTICODE_READINESS.md`](PHASE_1C_AUTHENTICODE_READINESS.md).
