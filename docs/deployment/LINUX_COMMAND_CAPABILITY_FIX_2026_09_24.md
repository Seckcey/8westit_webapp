# Linux command capability correction

Status: command execution accepted on the owner-repaired 0.2.0 canary; permanent 0.2.2 release in progress.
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
