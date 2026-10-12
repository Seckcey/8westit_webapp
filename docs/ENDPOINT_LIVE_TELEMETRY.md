# Live usage and Companion versions

This source change covers LOCAL-877371b6-968f-46f9-af76-9f1cd6055440 and
LOCAL-c28967d6-2483-425b-8037-6f1acacbb7df. Source checks and unsigned builds do not prove
deployment, signing, installation, customer delivery, or physical endpoint acceptance.
The original combined source `2b71fb06702f3898311527c0dfec7f4c98eea428` remains recorded in the
[historical 1.26.20 receipt](deployment/NORMAL_WINDOWS_12620_RELEASE_2026_10_11.md).
The current [normal 1.26.21 receipt](deployment/NORMAL_WINDOWS_12621_RELEASE_2026_10_11.md) records
signed native source `ede94f2`, Agent 1.26.21 / Companion 0.1.17, signing `38183099769`,
catalog `0ef6610…`, configuration `e4060b9…` and publication at 17:14:07 Pacific October 11.
The existing serving check passed at 17:14:37. Actual endpoint delivery, installed/running
inventory and visible live viewing remain **Needs testing / Not performed** for this release.
No telemetry schema migration was needed.

The portal received the later [October 11 repair below](#october-11-portal-repair-deployment)
at source `40473617d4f39de8f7c17782dad406a1f91b53cd`. The published Agent/Companion package
is now 1.26.21; that publication leaves the portal at `40473617` and the real-time backend at `2b71fb0`.
Browser/Notepad owner failures predate publication; a 1.26.21 physical install was not observed.
The current decision is to finish publication/docs and stop, with no further Cua diagnosis or retest this round.

## What people see

The Windows computer page keeps current CPU, memory and disk space readings in place and adds
disk read/write activity and network upload/download rates. Space used and disk activity are
different measurements. Disk rates use B/s, KiB/s or MiB/s; network rates use decimal kbps or
Mbps. Missing readings show Unavailable. Sparklines contain actual received samples from the
last three minutes, with gaps for interrupted collection. A timer ages labels only; it never
creates a new reading or adds history. Reading time comes from the endpoint when supported;
report receipt time comes from the backend. Device clock differences do not establish freshness.
New agents also report monotonic collection duration; delayed collection is charged to displayed
sample age so a slow sensor pass cannot make older usage values appear newly sampled.

Performance history has usage, disk activity and network choices, per-line visibility toggles,
and 1h/6h/24h/7d/30d/90d ranges. The 1h view has minute buckets; longer ranges retain the existing
raw/hourly/daily resolution and retention. Charts show historical averages in the selected unit.
New disk activity history starts when supported agents report it; existing records are preserved.
Durable snapshots remain approximately once a minute, independent of faster live viewing.
Snapshots use the actual WSS frame receipt time, and an unchanged cached frame is not appended
again as a new history sample. The existing online/offline presence writer is retained.

## Existing transport and visible-view lifecycle

The agent continues using the existing `milepost.v1` WSS connection. Updated Windows agents
advertise `min_metrics_interval: 2` in hello and accept a two-second cadence only while somebody
is viewing their usage or Companion inventory. Other agents retain their five-second minimum.
The original telemetry PR did not change Agent, Companion, installer or offered-package versions;
the combined published versions are recorded above. Actual sampling
and network delay can exceed the requested interval: two seconds is a requested cadence, not a
guaranteed end-to-end delivery time or evidence of customer acceptance.

The browser uses the same configured WSS route with `?view=metrics`, the same reverse proxy and
subprotocol, and the normal envelope `{t,id,ts,ref,d}`. After the existing signed-in portal
device/tenant check, `agent_live.php?stream=1&watch=1&viewer=<32-hex tab id>` calls the existing
service-signed backend transport at `POST /internal/viewer-open` with positive `agent_id` and
`tenant_id`. The backend checks the currently authenticated agent/tenant pair and returns an
opaque one-use ticket. The browser sends `metrics_view` with `d.ticket` as its first frame.
No ticket, bearer or secret appears in the WSS URL or logs. This route only reads metrics and
cannot dispatch commands, control a screen, create a pairing or change device grants.

Tickets expire after ten seconds. A connected viewer expires after thirty seconds and must
obtain a new ticket through the current portal authorization check. Real metrics frames are
pushed directly from the existing latest-value store; slow viewers drop intermediate frames
instead of building a queue. Multiple viewers share the agent cadence. Hiding the browser tab,
scrolling both live/inventory sections out of view, or leaving the page closes its socket and
releases its tab lease. The last viewer's release restores the configured default cadence.
Crashed HTTP fallback leases expire after fifteen seconds and the five-second sweep restores
cadence within another five seconds. Browser sockets have a thirty-second absolute lifetime.
The new viewer sweep is stopped with the backend; no desktop preview/server/container is needed.

If the backend is older, unavailable or rejects a WSS connection, the browser uses the existing
seven-second HTTP fallback. Each request rechecks portal authorization. A snapshot, offline
device, missing sample, stale sample and reconnect are distinct states. Hidden views stop
requests; requests do not overlap, and late responses from a released view are discarded.
An explicit backend offline result takes precedence over the portal's last-seen estimate.
The page allows only the existing configured WSS origin through its existing CSP seam.

The October 11 acceptance follow-up found that PHP rejected the browser WSS URL validator's
regex with `Unknown modifier ']'`: its `#` delimiter also appeared inside `[^?#]`. This returned
an empty stream URL for the configured `wss://rt.8westit.com/agent`, suppressing both the viewer
ticket and the page's WSS CSP source. Existing portal requests then used the HTTP fallback.
The repair changes the regex delimiter to `~`, retaining the same configured WSS route and
URL rules. The existing PHP telemetry fixture exercises the real helper, treats warnings as
failures, and checks valid routes, disabled integration, and rejected credentials/query/fragment.
The deployment evidence below records the repair's runtime readiness. Frankie's actual visible
one-to-two-second sampling remains an owner acceptance check.

Linux and Mac collectors currently use separate authenticated native telemetry at sixty-second
intervals (`agent-linux/telemetry.go`, `agent-mac/native_telemetry.go`). Their native summaries,
history and missing-reading states are retained. They do not advertise this Windows WSS fast
cadence, and this change does not manufacture fast samples or Companion versions for them.

## October 11 portal repair deployment

MAIN verified the protected portal release on October 11, 2026 Pacific:

| Evidence | Result |
| --- | --- |
| [Repair PR #702](https://github.com/Seckcey/8westit_webapp/pull/702) | Merged to `40473617d4f39de8f7c17782dad406a1f91b53cd`; the portal runtime diff from `2b71fb0` changes only the regex delimiter in `lib/realtime.php` |
| [Exact main CI 38168475794](https://github.com/Seckcey/8westit_webapp/actions/runs/38168475794) | Succeeded at `40473617`, including the executed PHP/MySQL two-tenant suite and container cleanup |
| [Protected deployment 38169469258](https://github.com/Seckcey/8westit_webapp/actions/runs/38169469258) | Succeeded; receiver receipt at 12:47:44 Pacific records target `40473617`, expected prior source `2b71fb0`, one changed file and zero deletions; `current.sha` matches the target |
| Configuration and rollback | Actual configuration checksum matches the receipt; receiver rollback `msxMoE` retains prior source `2b71fb0` and the replaced `lib/realtime.php` |
| Deployed URL helper | `rt_metrics_ws_url()` returns `wss://rt.8westit.com/agent?view=metrics` with realtime already enabled and no PHP warning |
| Visible streaming acceptance | **Pending.** Frankie's original failed observation remains recorded; the tracker is Ready to review after the deployed readiness check |

The operation changed no configuration, schema, feature switch, real-time backend, Agent or
Companion package at that checkpoint, which then remained 1.26.20 / 0.1.16. The later 1.26.21
native publication leaves this portal repair and real-time runtime unchanged. The repair
restores browser stream eligibility; signed-in viewer delivery, visible cadence and customer
acceptance still require their own evidence. Future production work requires fresh ownership,
lock, drift and rollback checks even though this release window has closed.

## Installed versus running Companion

`companion_inventory` is an optional `milepost.companion_inventory.v1` section in Windows
inventory and live metrics. `installed_version` is file-version metadata read at the existing
installed Companion path, checked at most once per minute. It is separate from Agent version,
latest/offered installer version, and a process report. Missing or unreadable metadata is unknown.

The actual running Companion reads its own loaded assembly version and sends a strict
`companion_report` through the existing authenticated pairing pipe once per minute, including
idle/unpaired operation. The broker keeps the existing signed-file/path peer verification and
actual pipe-token identity checks. It binds the report to the kernel client PID, process start,
Windows session and user/logon identity before caching it. The report cannot mint a pairing,
return credentials, extend the pairing throttle, or execute work. Its failure cannot change the
sign-in/control flow. The timer is stopped and disposed during Companion exit.

The Agent verifies the same process still exists with the same start/session before including
its loaded version. Reports expire after 150 seconds measured with a monotonic clock; access
failure, restart, PID reuse, exit or missing report yields unknown. SID/logon identity stays in
the private endpoint cache. Only loaded version, Windows session number and report timestamp
leave in the bounded `running` array. Installed-check, process-report, collection and server
receipt times retain their separate meanings. Multiple logged-in sessions may report different
loaded versions after an update. An installed file version never fills an absent process report.

Inventory is a historical report: initial HTML labels a running version as Last reported.
Current running state requires a fresh live report. Older endpoints explicitly show that
Companion inventory has not been reported. Neither registry metadata nor hostname similarity
is used to infer an actual running version.

## Validation and delivery boundary

Affected existing fixtures cover viewer tenant/signature/one-use boundaries, multi-view release,
old-agent cadence, expiration, read-only routing, backpressure, real timestamps, unavailable
gauges, reconnect data separation, private identity removal, installed/running distinction,
browser hide/age lifecycle, and strict pipe report/pair shapes. Existing Agent, Companion and
peer projects compile without changing their project/version/build definitions.

Historical combined backend/package publication passed at `2b71fb0`; its receipt retains those runs.
The current 1.26.21 receipt records exact `ede94f2` CI, signing, native publication and serving,
separately from portal `40473617` and real-time `2b71fb0`. The earlier real-time closeout snapshot was healthy with
portal reachability and six connections on both existing networks. That snapshot does not prove
fresh samples, cadence, history, version inventory or reconnect behavior on Frankie's endpoint.
The real package-creator/customer installation and Milepost update paths, followed by visible live
usage and Companion checks, remain pending. No unattended device push/install or Downloads copy
was used to establish acceptance. The held blue indicator and security work remain outside this change.
