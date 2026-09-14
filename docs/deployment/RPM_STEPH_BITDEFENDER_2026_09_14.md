# RPM-STEPH Bitdefender preparation — September 14, 2026 UTC

Status: **agent prerequisite complete; company resolution and Bitdefender deployment pending**.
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

## Provider company conflict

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

The provider console currently requires interactive sign-in. The outstanding action is to
identify the existing RPM account there and establish its exact ownership/access, then verify
or configure its approved Secure Plus assignment and RPM-specific Windows package. No RPM
mapping, package mutation, private installation-link request or BEST installation occurred.
The internal client mapping, Gateway credential scopes and route allowlists remain unchanged.

Once the exact company is resolved, use Milepost's normal client connection and single-computer
install review with explicit module/removal evidence. Verify RPM-company enrollment, policy,
installed and active protection, licensing and actual MDR status after installation. An exit
code or newly present service alone cannot close deployment acceptance.
