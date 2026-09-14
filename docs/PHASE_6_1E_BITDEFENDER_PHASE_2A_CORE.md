# Phase 6.1e — Bitdefender Phase 2A Core operator surface

Current client setup, supported operations and release status: [Bitdefender operations](BITDEFENDER_OPERATIONS.md). Dated acceptance below remains historical evidence; it does not authorize automatic deployment to client computers.

## Status

**Live canary for tenant `8west` since 2026-09-05.** PR #438 merged as
`552089587ad1bcadaf93586664bef08e98c7d4e3` and reached production inside the
`e58af58` release (protected deploy `33933151592`). The gateway side (PRs #4,
#5, #6; image `f6e25907ced214b349d89d81825460f1676b6346`) is deployed with
migration 003 applied, the sync scheduler on for `8west`, and the `quick_scan`
gate on for `8west`. `config.php` carries `actions_enabled=true` and the
`milepost-action-v1` identity. The code is default-off everywhere else: the
sample config still ships every switch off, and no other tenant is allowlisted.

Production evidence (all 2026-09-05 UTC): automatic sync cycles at 02:13:41,
02:39:44, 02:54:45, and 03:13:12; `8WV-FRANKIE` detail complete (online, policy
**8 West IT - MDR recommended (workstation)** applied, BEST `8.26.9.664`,
engine `7.101473`, signatures current, EDR Sensor and antimalware on, malware
infected no, last seen 2026-09-04 17:28:13); canary Quick Scan
`act_c28a9f17ea5e0a8b92dd9ac6f99c98c2` requested through this repo's own
client as Milepost user 7 and `succeeded` at 03:20:35 with an accepted provider
receipt and `security_action_request` / `security_action_accepted` rows in
`audit_log`. The full record, including the two live defects found and fixed
during rollout, the nineteen fail-closed API checks, and the provider-outage
proof, is `docs/PRODUCTION_ACTIVATION.md` in the Security Gateway repository.

### Live GravityZone findings (2026-09-05)

These were established by probing the live account and now bind the gateway's
contract:

- The documented `network/computers` service answers HTTP 404 on the 8 West
  partner account; `getManagedEndpointDetails` and `createScanTask` work on the
  plain `network` service. Before the fix every sync stored
  `provider_detail_unavailable`, so the endpoint read `stale`.
- `getTaskStatus` lives under `network` (v1.0 and v1.1), not `general`; task
  polling needs only the Network API family.
- A successfully finished subtask carries `errorCode: "0"` (a string). Treating
  any non-empty code as failure reported the first canary as `failed` although
  GravityZone had run and completed the scan; fixed in gateway PR #6.
- Monthly usage returns product types 0, 3, and 5 for this company, all zero;
  an unmodeled type with zero usage no longer wipes the usage evidence.
- The rotated key (`ref:gravityzone-2026-09-04-v2`) permits companies,
  licensing, network, policies, packages, quarantine, incidents, push, reports,
  and more. Only the Phase 2A methods are called; the incident component stays
  `unavailable` by design.
- Two installation packages exist for the company ("8 West IT-Default-Install"
  and "8 West IT - Windows Workstation - MDR Pilot"), which Phase 2D will need.
- The endpoint's own `licensed` value is still `0` and license `usedSlots` is
  `0`, so Milepost shows `attention_required` with license `pending`. That is
  the provider's statement; the discrepancy is owed to Bitdefender/Rain Networks.
- Bitdefender MDR has no public API. MDR monitoring state, SOC tickets, and
  "telemetry established" are console/portal only and must stay labeled so.

The implementation preserves the existing ownership boundary:

| System | Responsibility |
| --- | --- |
| Bitdefender GravityZone/MDR | Security policy, BEST/EDR state, licensing, provider tasks and MDR workflow system of record |
| 8 West Security Gateway | Provider credential/ID boundary, synchronization, normalization, task dispatch and authoritative provider-action audit |
| Milepost | Tenant-scoped internal admin/technician inventory, detail, health, confirmation and action-status presentation |

Milepost never receives a Bitdefender credential, provider company/endpoint/task
identifier, raw provider payload, provider error message, or package binary.

## Operator capability

The Security page adds:

- recurring-sync health and bounded sync history;
- endpoint search and protection-state filtering;
- endpoint detail for online state, applied policy, BEST/engine freshness,
  fixed security-module evidence, EDR Sensor, license state, malware evidence,
  last seen, and explicit unknown/unavailable values;
- account-level EDR/MDR license evidence kept separate from endpoint enrollment;
- recent controlled-action history and status;
- one controlled action, Quick Scan, requiring an explicit tenant, eligible
  role, CSRF validation, separate action credential, exact typed confirmation,
  stable idempotency/correlation identity, and gateway acceptance.

The provider action is owned by the gateway, not Milepost's endpoint `jobs`
table. Future BEST deployment will need a dedicated agent capability and job
type; it must not use the generic command or PowerShell path.

When a valid separate action identity remains installed, prior action history
stays readable even while the mutation kill switch is off. Turning off provider
dispatch therefore does not conceal an already accepted, running, or unknown
request from operators.

## Default-off and authorization gates

The existing `security_gateway.enabled` read gate and tenant allowlist remain
authoritative. Actions additionally require all of the following:

- literal-true local action enablement;
- a separate nonempty action key ID and protected HMAC secret;
- the active tenant in the existing allowlist;
- a current internal `admin` or `tech` session;
- the fixed `quick_scan` action and a valid opaque `endpoint_ref`;
- an exact `QUICK SCAN` confirmation entered by the operator;
- an existing stable session-backed intent after an uncertain response.

Missing or malformed configuration hides/refuses actions. The existing read
credential is never reused as an action credential. Gateway HTTP acceptance,
transport timeout, `requested`, or `running` never renders as successful.
If the gateway accepts a request but Milepost's secondary acceptance-audit write
fails, the attached action identity is preserved and the operator sees an
explicit warning not to submit another scan; the gateway's atomic audit remains
authoritative.

## Truthful state rules

- `unknown`, `unavailable`, `stale`, and `never_synced` remain different states.
- Account MDR service availability is not endpoint-specific MDR enrollment or
  proof that telemetry is established in the MDR dashboard.
- Endpoint license state `pending_authentication` and zero provider used slots
  remain visible unresolved evidence when an endpoint is otherwise present;
  Milepost does not infer coverage or billable quantity.
- Quick Scan eligibility permits only `active` or `pending_authentication`
  endpoint license state. This narrow operational allowance does not relabel
  pending authentication as licensed or healthy; every other license state is
  refused before a provider request.
- Malware detected in the prior 24 hours is not labeled as an active infection;
  the provider's separate `infected` value is shown independently.
- An unlinked endpoint can be inspected and explicitly targeted through its
  gateway-generated opaque reference, but Milepost does not guess a device link
  from hostname or FQDN.
- Gateway errors are reduced to a bounded internal code. Provider text and raw
  response content are never shown or stored in the browser-facing audit detail.

## Repository acceptance

The source slice is reviewable only after:

- the hermetic signed-client and page suites cover valid data plus malformed,
  partial, duplicate, oversized and cross-tenant responses;
- role, CSRF, tenant, action-gate, separate-credential, confirmation,
  idempotency, and uncertain-response cases fail closed; a pre-request audit
  failure prevents dispatch, while a post-acceptance audit failure preserves
  the gateway-owned action and warns against resubmission;
- all dynamic provider-derived text is escaped and provider identifiers are
  absent from HTML, client-side data, logs and audit details;
- the legacy read-only guard is narrowed only for the reviewed Quick Scan POST
  and continues to forbid every other provider/endpoint mutation;
- PHP lint, repository guards, two-tenant database isolation, and the complete
  applicable Milepost CI gate pass.

## Separate production acceptance

Merge, migration, credential/configuration changes, deployment, automatic-sync
activation, and the first live Quick Scan each required separate founder
authorization; all were granted and executed on 2026-09-05. Status of the
production acceptance items:

1. two automatic successful sync cycles with visible lease/backoff health —
   **done** (four cycles; health visible on the Security page and in the
   gateway's `sync_schedules`);
2. exact `8WV-FRANKIE` online, policy, BEST/engine, EDR Sensor, freshness,
   license discrepancy and MDR-unknown evidence — **done** (see Status);
3. one confirmed Quick Scan whose provider subtask reaches explicit success —
   **done** (`act_c28a9f17…`);
4. unauthorized role, cross-tenant reference, changed-payload duplicate, stale
   endpoint, timeout and provider-outage refusals — **done at the gateway API**
   (nineteen cases) and in this repo's hermetic suite (106 checks);
5. signed-in admin and technician visual acceptance with no console error —
   **open**; the founder still needs to sign in, view the Phase 2A Security
   page, and run one browser-driven Quick Scan;
6. proof that ordinary Milepost telemetry and jobs continue during gateway
   unavailability — **done** (gateway stopped: reader returned
   `gateway_unavailable` in 0.04 s, heartbeat and pages unaffected).

Policies, Packages, Quarantine, Incidents, Event Push, deployment, policy change,
isolation, repair, update, restart and uninstall remain outside this slice and
need their own approval, even though the rotated key now permits those API
families.
