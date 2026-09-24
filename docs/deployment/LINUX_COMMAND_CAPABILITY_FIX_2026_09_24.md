# Linux command capability correction

Status: Linux 0.2.2 is published, the signed canary upgrade passed, and packaged startup is verified after temporary-override retirement.
The pilot remains only tenant 1/client 2, Linux agent 17, Coastline. Mac, Windows, Android, enrollment,
signing trust and root-owned operation policy are preserved.

## Live diagnosis and acceptance

The owner ran the consolidated runtime repair at 16:06 UTC. Both services started and the helper
retained UID/GID root:root. Command job 6675 nevertheless failed before launch with exit code 1 and
empty output. Its process had `CapPrm=CapEff=000000008004007f`, while the bounding set was
`00000000800400ff`: the service permitted CAP_SETUID but it was missing from the running helper.

[systemd v255's exec setup](https://github.com/systemd/systemd/blob/v255/src/core/exec-invoke.c#L4921-L4929)
drops CAP_SETUID during the relevant seccomp setup when it is not explicitly retained in the ambient
set. The narrow correction is `AmbientCapabilities=CAP_SETUID`, within the existing bounding set.
NoNewPrivileges, seccomp, separate agent/jobs identities and all existing restrictions remain enabled.

The checked owner-run capability repair updated only the known temporary helper override. Its staged
path is `/home/seckcey/milepost-helper-capability-repair.sh`, SHA-256
`5cf4d82c27eee017cc06abb54af5693c6910997ba0650b9182e77e5da6874601`.
It validates package 0.2.0-1, exact existing override, directory/file/lock metadata and the service's
existing CAP_SETUID permission; it holds the operation lock before service mutation and verifies the
effective capability and NoNewPrivileges after restart. It does not grant sudo access.

After the owner applied it, process read-back showed root:root, empty supplementary groups,
`CapPrm=CapEff=00000000800400ff`, `CapAmb=0000000000000080` and `NoNewPrivs=1`.
New portal job **6676**, created 16:16:42 UTC, completed with **exit code 0**. Actual output confirmed:

```text
uid=994(milepost-jobs) gid=986(milepost-jobs) groups=986(milepost-jobs)
Linux
Groups:
CapPrm: 0000000000000000
CapEff: 0000000000000000
CapAmb: 0000000000000000
NoNewPrivs: 1
```

This accepts actual portal dispatch, isolated execution and result delivery. Failed jobs 6629 and
6675 remain terminal records; neither was replayed automatically. Package/service mutations,
reboots, fault-injected rollback and broad native acceptance are not implied by this command result.

## Permanent correction and validation boundary

Agent/helper 0.2.2 and package 0.2.2-1 retain CAP_SETUID explicitly in both root units. The network
daemon keeps its empty capability sets. Command startup clears supplementary groups explicitly;
launch errors now return exit 126 with the fixed-executable OS error instead of a blank exit 1.
The error never contains script text, stdin, environment values or enrollment credentials.

A root-only subprocess regression starts with ambient CAP_SETUID and a supplementary group, then
uses the real command runner to drop to a distinct UID/GID. It verifies the resulting identity,
empty supplementary groups, zero permitted/effective/ambient capabilities and NoNewPrivileges.
The inherited capability set may retain a bit, but it cannot become effective under these conditions.
CI requires this real root test as well as race and package checks. A missing-interpreter fixture
exercises launch failure reporting. Release and signed-upgrade receipts will be appended after execution.

Local validation on Coastline's isolated test container: Go vet and race suite passed; the explicit root identity/startup tests passed; all 36 CI/release guards and 20 native configuration checks passed. The regression pins its OS thread before setting the per-thread NoNewPrivileges flag so the tested child necessarily inherits it.

## Published release and signed upgrade

PR #539 merged as `ccc8f72c1372afb0607b9a3b992912cfd52371a1`. PR CI `36027199091`
and exact-main CI `36027944020` passed. Protected pre-audit `36029022584`, deployment
`36029119419` and post-publication audit `36029248110` passed. No migration ran.
Linux-only publication completed at 16:42:29 UTC; service-identity read-back verified both
artifacts and detached signatures. Mac 0.5.0 pins/bytes and the signing trust key were preserved.

| Architecture | Package | Bytes | SHA-256 |
| --- | --- | ---: | --- |
| amd64 | 0.2.2-1 | 2843290 | `4a1387f12cc749322b8f101fe90e6572fb9f3b621b2b7ffef1c48bfaf769efee` |
| arm64 | 0.2.2-1 | 2568960 | `44b9c9bcc8ee388b0443e78bdeda0335fa6ef51838e44901dd87a73a2b4b4b25` |

Portal job **6683**, created 16:42:50 UTC, completed **done / exit 0** with:

> agent update installed, restarted, authenticated, committed its rollback cache, and reloaded the privileged helper

At 16:43:46 UTC, host read-back confirmed package `0.2.2-1`, agent binary `0.2.2`, helper
`Type=notify`, `Group=root`, ambient CAP_SETUID and both services active with zero automatic
restarts. The portal received agent 17 at version 0.2.2 under the original tenant 1/client 2.
This verifies the direct signed 0.2.0 to 0.2.2 upgrade; it does not establish fault-injected rollback.
Windows agent 4 stayed 1.24.0, active Mac 9 stayed 0.2.4, archived Mac 8 stayed archived,
and Central client 11 stayed empty. Android signup/enterprise bindings remain absent.

Production config SHA-256 after publication:
`5384a7bc649ec150a1171e24b8da4f821fc33036108cc5be0ea3a83d59ab44a1`.
Protected source packet: `/srv/8west/apps/milepost/deploy-state/linux-helper-source-ccc8f72/`.
Recovery directories beneath `/srv/8west/apps/milepost/deploy-state/backups/`:

- `linux-agent-20260924T164228Z-ccc8f72c1372afb0607b9a3b992912cfd52371a1/`.
- `linux-helper-native-config-20260924T164229Z-ccc8f72c1372afb0607b9a3b992912cfd52371a1/`.

The owner completed temporary helper override retirement. The checked script
`/home/seckcey/milepost-helper-retire-override-0.2.2.sh` requires installed 0.2.2-1, the exact known
override and safe file metadata. It holds the operation lock, preserves a root-only recovery copy,
checks protected configuration/policy hashes, and restores the override if packaged startup fails.
Script SHA-256: `3b214bd00d31d7d6ad044e30c0389872bbf1bc2b8f4359c96f9780d8a58461c0`.
The owner's root terminal is required because the SSH account has no sudo access.

Post-upgrade command **6684**, created 16:45:26 UTC, returned **done / exit 0**. It reported
`milepost-agent (linux) 0.2.2`, UID/GID `milepost-jobs`, empty supplementary groups,
zero permitted/effective/ambient capabilities and `NoNewPrivs: 1`.
This command preceded override retirement; packaged startup was verified separately below.

Portal recovery directory:
`milepost-backup-20260924T164204Z-ccc8f72c1372afb0607b9a3b992912cfd52371a1.bYiwzV/`.
Task cleanup removed `/home/seckcey/milepost-linux-capability-d2b1` and the labeled test image;
no task container remains. Release archives/build log are retained locally, published recovery
material is retained on production, and the owner repair/retirement scripts remain available.
Both Milepost services stayed active; backup service was inactive with Result=success and
Uptime Kuma remained healthy. Backup/migration recovery material was not touched.

## Temporary override retired

The owner ran the checked retirement script and reported successful service startup and preserved
configuration/policy. Independent SSH verification on September 24 at approximately 20:15 UTC
confirmed the override file is absent, `DropInPaths` is empty, package 0.2.2-1 is installed, and
both services are active. The packaged helper reports `Type=notify`, `Group=root`,
`AmbientCapabilities=cap_setuid`, `NoNewPrivileges=yes` and zero automatic restarts.
Its process has root UID/GID, no supplementary groups, `CapPrm=CapEff=00000000800400ff`,
`CapAmb=0000000000000080` and `NoNewPrivs=1`.

PR #540's documentation closeout merged as `9783d878ed97495d1961e0cc500bebb39652a982`;
main CI `36030035402` passed. Production remains `ccc8f72c1372afb0607b9a3b992912cfd52371a1`.
After sign-in, fresh portal command **6727**, created 20:16:58 UTC, completed **done / exit 0**.
It reported `Packaged helper acceptance`, agent 0.2.2, UID 994/GID 986 (`milepost-jobs`),
empty supplementary groups, zero permitted/effective/ambient capabilities and `NoNewPrivs: 1`.
This closes command execution acceptance with the packaged helper and no temporary drop-in.
No further root repair is required for this correction. Mac local installation, Android provider/device
acceptance, fault-injected rollback and other untested privileged operations remain separate boundaries.
