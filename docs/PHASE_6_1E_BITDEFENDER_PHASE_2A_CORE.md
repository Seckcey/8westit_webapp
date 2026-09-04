# Phase 6.1e — Bitdefender Phase 2A Core operator surface

## Status

Phase 2A Core is implemented in source behind strict default-off controls. It is
not merged or deployed, no production configuration or credential has changed,
no gateway migration has been applied, and no live GravityZone task has been
sent.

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
activation, and the first live Quick Scan each require separate founder
authorization. After those gates, production acceptance requires:

1. two automatic successful sync cycles with visible lease/backoff health;
2. exact `8WV-FRANKIE` online, policy, BEST/engine, EDR Sensor, freshness,
   license discrepancy and MDR-unknown evidence;
3. one confirmed Quick Scan whose provider subtask reaches explicit success;
4. unauthorized role, cross-tenant reference, changed-payload duplicate, stale
   endpoint, timeout and provider-outage refusals;
5. signed-in admin and technician visual acceptance with no console error;
6. proof that ordinary Milepost telemetry and jobs continue during gateway
   unavailability.

Policies, Packages, Quarantine, Incidents, Event Push, deployment, policy change,
isolation, repair, update, restart and uninstall remain outside this slice.
