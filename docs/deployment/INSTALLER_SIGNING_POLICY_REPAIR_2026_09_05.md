# Windows installer signing-policy repair — 2026-09-05

The Trueskil installation photo showed a successful manifest request and MSI download followed by
`stage=artifact_verification`. Installation had not started. Production served signed agent 1.24.0
but `installer_delivery.allowed_thumbprints` still named the previous signing certificate.

## Confirmed cause and immediate repair

Both on-disk MSI files matched their release evidence and SHA-256 pins. Independent Windows
Authenticode checks returned `Valid`, publisher `8 West Ventures, LLC`, and an RFC3161 timestamp.
The actual bootstrap policy rejected both files with the old certificate pin and accepted both
with the release's actual certificate. The existing hourly drift check incorrectly reported OK
because it compared size/hash evidence without checking the signing policy sent to Windows.

At 2026-09-05T04:22:39Z the founder-approved operator repair changed only
`installer_delivery.allowed_thumbprints` from `6740C695D560C4B9523847A220AE7B75A73658C2`
to `1D1AA624A7778862FEDE65BB038994308AE0A41C`. The repair verified the host, both MSI hashes,
and the old pin, held the existing deployment lock, checked PHP syntax and configuration equality
except for this one field, and performed an atomic replacement after a concurrent-edit check.

Rollback copy: `/srv/8west/apps/milepost/current/config/config.php.bak-installer-certificate-20260905T042239Z`.
It contains protected configuration and must remain on the server. Restoring it wholesale would
restore the broken pin and could overwrite later operator changes; any rollback must first compare
current state and preserve unrelated settings.

| Variant | Bytes | SHA-256 |
|---|---:|---|
| Full | 24,653,824 | `7650753f59cc357d27cb70dbb4eaa426e7d1e4bfa1205829641025f1f5a309a3` |
| Lite | 675,840 | `c9a7e6f1d0fd3d65dc9295da6b3ffd669b835356f9dc29870af5969ae7903c06` |

Fresh ticket-authenticated HTTPS requests for both variants verified the manifest's byte count,
SHA-256, required Authenticode policy, and corrected certificate pin against the downloaded bytes.
No enrollment key or install ticket was printed or saved. Login remained HTTP 200. This proves
delivery and verification; the client's completed installation and first check-in remain separate
acceptance evidence.

## Prevention and client guidance

- The existing hourly `installer_drift_check.php` now also compares each release signature record
  with the actual required publisher/certificate policy. It reports missing signing policy,
  non-valid signature evidence, wrong publishers, and stale certificate pins. It never updates pins
  or regenerates evidence automatically. Windows still performs cryptographic signature verification.
- Windows result logs and console guidance distinguish size, hash, signature, publisher, and
  certificate-pin failures using fixed, secret-free stage names. Every failed check still prevents
  installation and cleans up transient download storage.
- The generated CMD already requests elevation through `Start-Process -Verb RunAs` when opened
  normally. Instructions now explicitly say to double-click and approve Yes. Standard Windows
  accounts may require administrator credentials. Automated Windows PowerShell 5.1 tests exercise
  the normal-launch approval and cancellation paths with a mocked process launch; no UAC bypass
  or signature bypass was introduced.

## Scope and validation

Implementation is isolated in `D:\projects\8_west_milepost_installer_repair`, branch
`codex/installer-signing-policy-repair`. The Bitdefender checkouts and their uncommitted documentation
remain untouched. Provider configuration, credentials, mappings, migrations, scans, and agent
1.24.0 artifacts/rollout settings are outside this repair.

Local validation: immutable delivery PHP suite 172/172; Windows PowerShell 5.1 bootstrap suite
108 passed, 2 existing runner-dependent tests skipped; focused repository guards 20/20.
The broad repository suite requires the Linux CI environment: this Windows host lacks a working
WSL Bash runtime and has platform-dependent checks. CI and protected portal deployment evidence
will be recorded here when accepted. The certificate configuration correction is already live.
