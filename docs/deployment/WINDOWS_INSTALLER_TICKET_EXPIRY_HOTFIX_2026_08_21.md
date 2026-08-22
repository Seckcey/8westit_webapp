# Windows installer ticket-expiry hotfix — 2026-08-21

## Customer impact

A downloaded Windows installer failed at `manifest_request` when it was transferred to a new laptop and
started just after its embedded 30-minute ticket expired. The visible message said only that the laptop
could not retrieve the installation manifest, which made the failure look like a server, antivirus, or
installer problem.

Remote access was investigated separately. The named Windows endpoint was online and reported a current
RustDesk ID, running service, current unattended credential, private-relay readiness, and successful repair.
A stock RustDesk viewer still reported that private-relay ID as offline because the viewer was using
RustDesk's public network instead of the protected 8 West server profile.

## Production evidence

- The Windows installer download completed 30 minutes and 23 seconds before its manifest request.
- The manifest endpoint refused that request because the signed ticket was no longer valid.
- The hourly installer-drift check remained healthy; the signed MSI, evidence record, and release pins
  matched.
- The private RustDesk rendezvous and relay TCP listeners were reachable.
- The affected endpoint's current Milepost decision was `ready`; no remote-readiness reason was open.

No enrollment key, install ticket, RustDesk password, relay profile, or raw request credential was copied
into this record.

## Fix

- Windows download tickets now retain a four-hour transfer window, including on servers whose protected
  configuration still contains the former 30-minute sample value.
- The HMAC signature, purpose binding, deployment-row revalidation, HTTPS-only transport, no-store headers,
  Authorization-header delivery, redirect refusal, and four-hour hard ceiling remain enforced.
- A manifest HTTP 401 now gives a safe, actionable message: download a fresh installer and run it within
  four hours. Network failures keep separate internet-connection guidance.
- The deployment page tells operators how long a downloaded Windows installer remains usable.
- The remote-access page now states plainly that a stock RustDesk viewer cannot reach private 8 West IDs
  and gives the exact Settings → Network → Import Server Config workflow. The protected profile remains
  out of page source, logs, documentation, and source control.

## Verification

- `php portal/tests/immutable_delivery_test.php`
  - 161 checks passed, including the Windows transfer-window regression.
- `Invoke-Pester portal/tests/ImmutableInstallerBootstrap.Tests.ps1`
  - 101 passed, 0 failed, 2 environment-dependent tests skipped.
- PHP syntax checks passed for the changed delivery library, deployment page, remote page, and sample
  configuration.

## Production release

The hotfix was merged in [PR #387](https://github.com/Seckcey/8westit_webapp/pull/387) as
`17b8fadf7eb1f468b7e9760aa32a488c36686b3e`. The exact merge passed all 11 `main` CI jobs in
[run 32556047632](https://github.com/Seckcey/8westit_webapp/actions/runs/32556047632).

The protected release sequence was:

1. An initial read-only dispatch, run `32556332699`, correctly refused before production access because the
   target introduced a previously database-staged migration chain and the tail selection was omitted.
2. Refreshed read-only audit
   [run 32556337500](https://github.com/Seckcey/8westit_webapp/actions/runs/32556337500) pinned the 39-file,
   zero-deletion release package. Final pre-deploy audit
   [run 32556411324](https://github.com/Seckcey/8westit_webapp/actions/runs/32556411324) repeated the protected
   proof after exact server-tool verification. Both selected the already-applied Mine-index tail, planned it
   without a database write, and proved the live `641dd6b…` baseline.
3. Protected deploy [run 32556446765](https://github.com/Seckcey/8westit_webapp/actions/runs/32556446765)
   idempotently re-verified the receipted migration tail and advanced the portal to `17b8fad…`.
4. Zero-delta post-deploy audit
   [run 32556536097](https://github.com/Seckcey/8westit_webapp/actions/runs/32556536097) passed with
   `expected_sha=expected_current_sha=17b8fad…`.

Direct EC2 acceptance then proved the receiver state marker is the exact merge SHA, Apache and MySQL are
active, and the five changed installer/customer-support files are byte-identical to their Git blobs. Executing
the deployed delivery helper against protected production configuration returned `14400` seconds. A fresh S16
laptop also completed the normal Milepost download/install/enrollment path. That successful prompt install is
useful acceptance evidence, but it is not a four-hour delay test; the four-hour behavior is established by the
live helper result plus the regression suites above.

RustDesk remains a separate operator boundary: Milepost-managed endpoints receive the protected relay profile
automatically, while a separately installed stock technician viewer must use the matching protected 8 West
viewer profile. Never put that profile or its credentials in source control, documentation, screenshots, or
support logs.
