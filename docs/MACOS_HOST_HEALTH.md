# macOS host health v1

Milepost macOS agent 0.4.0 adds a read-only host-health snapshot to its existing authenticated inventory
upload. Health collection does not depend on RustDesk, a console user, or Remote In readiness. The agent
still cannot run portal jobs, scripts, patches, shell commands, or remediations.

## Wire contract

The inventory payload may contain one `macos_health` object with
`schema = milepost.macos_health.v1`. The schema has exactly these fields:

| Field | Type | Meaning |
|---|---|---|
| `schema` | fixed string | `milepost.macos_health.v1` |
| `uptime_seconds` | integer or `null` | Seconds since the kernel boot time |
| `load_1m`, `load_5m`, `load_15m` | number or `null` | Native macOS load averages |
| `memory_total_bytes` | integer or `null` | Physical memory from `hw.memsize` |
| `memory_available_bytes` | integer or `null` | Free + inactive + speculative VM pages |
| `filevault_enabled` | boolean or `null` | FileVault reports exactly On or Off |
| `sip_enabled` | boolean or `null` | System Integrity Protection reports exactly enabled or disabled |
| `application_firewall_enabled` | boolean or `null` | macOS application firewall reports an enabled or disabled global state |
| `collection_status` | string list | Unique values from the closed vocabulary below |

The portal receipt time remains authoritative. The endpoint sends no collection timestamp. Unknown fields
and raw strings are discarded before storage. Literal numeric and boolean types are required; numeric
strings and strings such as `"false"` are refused.

The closed `collection_status` vocabulary is:

- `uptime_unavailable`
- `load_unavailable`
- `memory_total_unavailable`
- `memory_available_unavailable`
- `memory_available_estimated`
- `filevault_unknown`
- `sip_unknown`
- `application_firewall_unknown`
- `collection_truncated`
- `collection_timeout`

`memory_available_bytes` is an operational estimate from free, inactive, and speculative VM pages. It is
not presented as an exact Apple-defined available-memory metric, so every emitted value carries
`memory_available_estimated`. A command timeout also carries the affected fact's unknown/unavailable code
and `collection_timeout`.

## Collection boundary

Every observation uses a fixed absolute Apple executable path and fixed arguments:

| Observation | Native read-only command |
|---|---|
| Uptime | `/usr/sbin/sysctl -n kern.boottime` |
| Load | `/usr/sbin/sysctl -n vm.loadavg` |
| Physical memory | `/usr/sbin/sysctl -n hw.memsize` |
| Available-memory estimate | `/usr/bin/vm_stat` |
| FileVault | `/usr/bin/fdesetup status` |
| SIP | `/usr/bin/csrutil status` |
| Application firewall | `/usr/libexec/ApplicationFirewall/socketfilterfw --getglobalstate` |

Each call has a three-second timeout, a bounded post-exit pipe wait, and retains at most 16 KiB of standard
output. The agent forces the C locale before parsing. Truncated output is never parsed as a complete
observation; the affected fact remains unknown and the report carries `collection_truncated`. Standard error,
command errors, and command output are never serialized. The snapshot contains no username, home path,
process list, PID, serial number beyond the pre-existing generic inventory, FileVault user list, recovery
key, token, RustDesk identifier, network secret, or arbitrary command result.

Transition and custom states fail to `null`. For example, FileVault encryption in progress and a custom
SIP configuration are not collapsed into false. The portal separately checks the macOS platform,
`macos_host_health` capability, and minimum semantic agent version 0.4.0 before accepting this extension.

## Verification and acceptance boundary

Repository tests cover the exact closed shape, parser behavior, numeric bounds, timeout and unknown
handling, command path/argument/timeout/output limits, sanitizer behavior, raw-output exclusion, and
Darwin arm64/amd64 cross-builds. These are synthetic checks; no physical Mac acceptance has been
performed for this slice.

Before customer rollout, verify on controlled current and N-1 macOS devices that Apple command output
matches the parsers for both enabled and disabled FileVault, SIP, and firewall states; compare memory and
uptime observations with the local operating system; exercise command denial and timeout cases; and prove
the stored inventory and signed-in device view retain null/partial states without exposing raw output.
The recently seen live Mac agent at 0.2.4 does not advertise or upload this health contract.

## Combined-release delivery

The macOS agent is delivered as two raw Mach-O files, one for Intel (`amd64`) and one for Apple silicon
(`arm64`). A release bundle is valid only when both files and `mac-agent-release.json` are present. The
manifest fixes the agent version at 0.4.0, binds the bundle to the final combined source commit, and records
each file's architecture, byte size, and SHA-256 digest. `build-release.sh` verifies the Go build metadata on
the trusted build host, including the source revision and clean-source marker. The production validators do
not require Go and never execute a candidate Mac binary; they check the closed manifest, digest, size, and
64-bit Mach-O architecture header with PHP and standard host utilities.

Build both architectures from a clean checkout of the final combined commit on Coastline:

```text
tools/mac-release/build-release.sh <final-40-hex-source-commit> <new-private-bundle-directory>
```

Keep the bundle, stage, and backup directories private and outside the portal web root. The release tools
take their target paths as explicit arguments; derive those paths from the active deployment receiver and
verified production layout rather than shell environment defaults.

Publication belongs in the same coordinated release as the portal code. Publish the Linux bundle first.
Then prepare the Mac stage from the resulting current production config so it contains the Linux changes:

```text
tools/mac-release/prepare-stage.sh <bundle> <current-config.php> <final-source-commit> <new-private-stage>
tools/mac-release/publish-stage.sh <stage> <portal-root> <private-backup-root> <deployed-sha-file> \
  <final-source-commit> /run/lock/8west-deploy.lock
```

The publisher opens the existing canonical regular lock file read-only, checks its identity and observed
metadata, and takes a nonblocking exclusive `flock` on descriptor 8. Production currently uses a root-owned
`0600` file, so the release runs as root. It never creates, truncates, replaces or unlinks this file; exit
releases the descriptor. Do not wrap the publisher in another descriptor holding the same lock.

Preparation refuses a config unless `mac_agent.enabled` is already literal `true`; the helper cannot enable
Mac delivery. It preserves the config text and included settings while changing `mac_agent.sha256_amd64`
and `mac_agent.sha256_arm64`, plus the existing native Mac architecture tuples' hash, integer size and
source commit when their version already matches the release. Versions, paths, flags, membership, keys,
unknown fields and the opposite platform are preserved; an absent native platform stays absent.
Publication requires the protected deployed source SHA to match the manifest,
revalidates the current config after taking the operation lock, installs both service-readable binaries,
and atomically replaces the config last. A config change after staging is refused before either live binary
is replaced. The private backup contains the prior config, any prior binaries, the reviewed manifest, stage
metadata, and a publication receipt.

After publication, verify the live binary digests against the receipt and confirm the installer endpoint
serves each architecture only when its configured digest matches. Signed-in portal acceptance should prove
that Add Computers offers the 0.4.0 Mac installer while existing Linux delivery remains intact. A controlled
Mac install or upgrade, launchd restart, inventory upload, and health-view comparison are separate native
acceptance work; source cross-builds and synthetic endpoint tests do not satisfy that gate.

Rollback must run under the same shared operation lock and restore the two binaries and their matching
config from one backup set, with the config restored last. Do not mix a binary from one release with pins
from another release.
