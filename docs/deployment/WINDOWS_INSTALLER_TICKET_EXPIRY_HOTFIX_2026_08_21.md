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
  - 161 checks passed, including the Windows transfer-window regression check.
- `Invoke-Pester portal/tests/ImmutableInstallerBootstrap.Tests.ps1`
  - 101 passed, 0 failed, 2 environment-dependent tests skipped.
- PHP syntax checks passed for the changed delivery library, deployment page, remote page, and sample
  configuration.

## Release boundary

The hotfix merged in PR #387 at `17b8fadf7eb1f468b7e9760aa32a488c36686b3e`. Main push CI `32556047632`
passed, and the combined Self-Healing/script-library release audit `32556337500` returned `AUDIT OK` with 39
changed deployable files and zero deletions. This is release-readiness evidence, not deployment evidence.
Production is fixed only after a separately authorized protected code release completes and a newly downloaded
installer is accepted by the live manifest and artifact endpoints.
