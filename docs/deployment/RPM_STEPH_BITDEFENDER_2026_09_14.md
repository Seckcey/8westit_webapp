# RPM-STEPH Bitdefender preparation — September 14, 2026 UTC

Status: **single-computer Bitdefender deployment succeeded at 04:30:04 UTC**.
Frankie selected RPM-STEPH and then authorized getting RPM's missing prerequisites ready. That
extends the earlier internal-client pilot only to RPM and this computer. No invoices, extra paid
add-ons, broad rollout, credential expansion or compliance certification are implied.

## Current endpoint and protection evidence

The live Milepost computer is agent 7, tenant `8west`, client 1 `RPM`, hostname `RPM-STEPH`,
Windows 11 Pro. Before preparation it was online on agent 1.24.0 without `bitdefender_install`.
Fresh samples before and after its update identify Microsoft Defender Antivirus and report
real-time protection enabled, tamper protection enabled and signature age zero days. The
post-update samples are timestamped **2026-09-14T04:02:43Z**. These contradict a current
unprotected-by-any-AV interpretation, but do not prove managed Bitdefender, EDR, MDR operation,
absence of malware or CMMC/NIST compliance. Defender was not disabled or reconfigured.

## Bounded signed native update

Reused the existing signed release from
[signing run 34744356542](https://github.com/Seckcey/8westit_webapp/actions/runs/34744356542),
source `25325984214963c0a65eb4da222af03921d1a236`. The downloaded full/lite MSI and agent EXE
each had valid Authenticode signatures from 8 West Ventures, LLC. The full MSI's ProductVersion
was read as `1.25.2.0`; its local and server SHA-256 matched
`c630a2384f35a8c2c9db05eef7505b20920a05ea4fdf4be6254264d21067c599`.

The existing production updater advertised 1.24.0 with `fleet_wide=true`. Its config and full
template were backed up privately, then temporarily staged with 1.25.2, the verified full MSI
pin and **`fleet_wide=false`**. No other per-device opt-ins existed. A ten-minute guarded restore
timer was installed before requesting the update. This briefly staged the shared full template;
it was not a permanent publication of new enrollment artifacts or a fleet rollout.

The signed-in device page exposed the correct one-computer update control, but the browser's
JavaScript confirmation transport stalled. The authorized protected operator path therefore set
only agent 7's target flag, with exact tenant/client/hostname/archival guards, a verified native
update directive and an audit entry identifying the operator path. No generic shell installation
job was used. The agent downloaded through the existing authenticated `agent_update.php` route
at **04:02:25 UTC**, then reported **1.25.2** and `bitdefender_install` at **04:02:43 UTC**.
Heartbeat consumed the one-time opt-in; other opt-ins remained zero.
During the **03:59:56–04:03:26 UTC** staging window, the download audit recorded one native
update download, for agent 7, and no `agent_download` or `agent_download_immutable` events.

Immediately afterward, the full MSI and config were restored byte-for-byte to their originals;
the pending restore timer was stopped. The restored target is 1.24.0, fleet setting true, and
full MSI pin `7650753f59cc357d27cb70dbb4eaa426e7d1e4bfa1205829641025f1f5a309a3`.
The updater only increases versions, so restoring publication does not downgrade RPM-STEPH.
Root-only backup and receipt directory:
`/srv/8west/apps/milepost/deploy-state/backups/rpm-steph-agent-20260914`.

## Provider company conflict and resolution

Read-only provider calls verify the already connected partner, **8 West Ventures**, supports
`mspSecurePlus` among its allowed protection models and monthly subscriptions. This is partner
eligibility, not RPM's assigned bundle or verified supplier cost.

The direct-child catalogue contained only the existing internal `8 West IT` customer. A single
authorized `createCompany` request specified customer `RPM`, that exact parent, managed access,
enforced 2FA, monthly Endpoint Security, `mspSecurePlus` and MDR Foundations own use. It supplied
no minimum usage, reserved-seat commitment, extra paid add-ons, new user or email invitation.
The provider returned JSON-RPC `-32602`, `Validation exception: Name already exist`.
The request was **not retried**, and no successful creation is evidenced.

Further read-only checks of the partner's direct/default company lists, company folders and
Companies network container still exposed only the internal customer and no RPM company.
This is an unresolved provider name/visibility conflict; it must not be reported as proof that
RPM does not exist anywhere. Protected operator records are retained root-only at
`/srv/8west/apps/security-gateway/backups/rpm-steph-20260914`.

Frankie signed into GravityZone. The console also showed only the internal customer under the
connected partner. A separately named, authorized customer **RPM - 8 West IT** was then created
under that verified partner; readback confirmed exact parent, customer type, management access,
enforced 2FA, monthly Endpoint Security, `mspSecurePlus` and MDR Foundations. This resolves the
local setup without claiming ownership of any inaccessible company named RPM.

The RPM-owned **RPM - Windows Workstation - Secure Plus** package enables antivirus, advanced
threat control, exploit/network protection, firewall, web/content protection and EDR. Competing
antivirus removal is explicitly enabled and was disclosed before installation. Device control,
relay/Exchange roles and power-user mode are disabled; no optional paid add-ons were selected.
One initial package request was rejected for conflicting legacy/modern module fields. The
corrected request succeeded, and exact company/package ownership and modules were read back.
No Gateway code, credential scopes or route allowlists changed.

## Signed-in installation and fresh provider acceptance

Milepost's normal administrator form connected client 1 RPM to that company with the exact
typed confirmation. Its single-computer package review submitted **receipt 6 / job 4353** for
agent 7 RPM-STEPH at **04:19:08 UTC**. No other computer installation was requested. The job
used the existing authenticated claim and private-link delivery path; no private URL was
copied into operator files or documentation. Installing began at 04:19:48; the receipt reached
awaiting enrollment at 04:25:03, then **succeeded at 04:30:04**. The canonical job is `done`.

Fresh GravityZone evidence identifies exactly RPM-STEPH in the RPM company, managed and licensed,
BEST **8.26.9.664**, product/signatures not outdated, and the applied
**RPM - 8 West IT - MDR recommended (workstation)** policy. Antivirus, EDR, anti-tampering,
firewall, exploit and network protection report enabled. The first update timestamp arrived
naturally at provider-local `2026-09-13T21:28:03`; no forced update or weakened evidence gate
was needed. The UI reports **Without issues**. Milepost's signed-in view subsequently shows
**Done — confirmed by Bitdefender**, **Security software current**, active license and refuses
reinstall over the working product.

GravityZone's MDR service page independently lists RPM as **Active — MDR Foundations for MSP**.
This verifies service activation, not a tested SOC response or compliance certification. Actual
supplier recurring charges remain unverified; the $5.70 allowance is still provisional. Root-only
provider/operator evidence remains in the directory above. Original internal bindings and all
other endpoint installation receipts were preserved.
