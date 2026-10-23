# Canonical shared customer metadata

Source candidate; deployment, actual existing bindings and user acceptance
require separate release-owner evidence.

`https://support.8westit.com/suite_customer_metadata.php` is the editing flow opened
from verified Safeharbor/Coastmark clients. GET permits normalized `customer_id`
and optional positive `expected_version` snapshot hint. The page reads current
source state; its own CSRF-bound HTML POST changes shared operational name and
active/inactive lifecycle. JSON POST accepts **read/receipt only**, never mutation.
The same verified original-user authority and CSRF protect the form with or without an existing matching Milepost session. A matching local or suite session uses normal shared chrome and Westy with fresh verified presentation. Missing, stale or different sessions use this page's local chrome and the same editing/recovery controls; optional fixed workspace/Westy links do not force a second sign-in or change session authority. The incompatible path never calls the session-resolving footer, logs out another session or clears its pending intents.

## Existing original authority

Reuse configured issuer signature verification, immutable original subject,
existing active Milepost user/current role/provider tenant, product entitlement,
signed session generation/revocation and configured MFA. Reads preserve existing
admin/technician visibility. Writes require existing admin client-management
authority revalidated against the actual row inside the active-tenant transaction.
The verified tenant slug resolves an existing platform-registry tenant ID; the immutable subject then reads only that tenant's existing user through the normal tenant seam, without a global user lookup or resolver allowlist change.
Read grants, service credentials, consumer login, submitted role/tenant, external
IDs and commercial receipts do not grant writes.

Avoid `require_login`, `require_admin` and SSO-attempt callbacks that can provision
users or claim emails. Missing/unmapped requesters use the existing sign-in path;
this feature creates no account, membership, identity, customer, binding or grant.
Original tokens never enter URLs, audit details, saved intents, logs or UI state.

## Retained lifecycle and atomic intent

Only an existing canonical UUID with complete source history can be edited.
Inactive retains its client, assets, keys and history and does not call physical
deletion. Rename preserves the latest lifecycle state, including the existing CLI
rename seam. Active after inactive needs an explicit exact-current-version request
and does not bypass downstream human access restoration. An absent client stays
removed, including when an older accepted receipt says active; it is never recreated.
Only the separate reviewed `restore` operator can return a removed identity-bound
customer, by appending one active version under the same UUID. After it commits, this
page shows the normal projection and its editing continues from that version.

Full intent input includes customer UUID, expected version/name/status, requested
name/status, original subject comparison and random intent UUID. Derive event ID
from a domain/version-separated hash of the effective configured verifier issuer, verified immutable
subject, actual provider tenant, customer UUID and intent UUID. Editable values
are excluded from that ID so reused intent with changed inputs conflicts.

One active-tenant transaction rechecks authority, locks the existing client,
validates complete lineage/current state/full CAS, updates name/version, freezes
one v1 event and mirrors v2 only for an already-bound identity. The existing
throwing tenant-aware audit writer attributes issuer/subject/user/provider,
customer/intent/event/previous version with complete bounded detail and no token,
name or PII hash. Audit failure rolls back the client and both outboxes. No new
requester column or database schema is required.

Same-intent matching checks both frozen predecessor version/name/status and exact
result version/name/status after current authorization. After a missing POST
response, check the saved original intent through authenticated **receipt read**,
which never repeats the write. No recorded result is unconfirmed, not safe to
blindly replay or report completed. Uncertainty stays with that intent and does
not deny unrelated authorized work. Original result and latest projection remain
separate so an old receipt cannot overwrite newer state or resurrect a client.

## Typed projection

Read request keys: `contract` = `suite-customer-metadata-v1`, `action` = `read`,
`customer_id`, `expected_subject`, `read_nonce` (UUIDv4). The subject is comparison
only; verify original bearer independently and match before reading customer data.

Read reply keys: `ok`, `contract`, `actor_subject`, `read_at`, `provider_tenant_id`,
`provider_tenant_slug`, `issuer_suite_tenant_id`, `customer_id`, `client_exists`,
`current`, `events`, `read_nonce`. Use one consistent source snapshot and
private/no-store headers. Events are complete existing schema-1 v1..N history
with eight original fields. Source versions order them; UTC/equal-second times
are valid without a new clock-order rule. Existing 1024-event and whole 512-KiB
limits make overflow unavailable, never truncated success.
Ambiguous duplicate or escaped-equivalent keys in frozen event objects make the projection and retained-current mutation unavailable; stored history is never normalized.

Existing client UUID/name/version must match the final event; state comes from
that event. An absent client returns `client_exists=false`, `current=null`, with
complete historical receipts. Fixed reason-only 401/403/409/503 failures expose
no original identity/token details.

Local provider ID/slug and issuer `issuer_suite_tenant_id` are different namespaces.
Use the existing admitted registry to corroborate their relation; for known
`8west` house context read only the existing billing mapping's two numeric IDs.
No secret, billing function, transport, config change or new mapping is used.
Missing relation yields null issuer ID/unavailable Coastmark projection. Actual
canonical admin write authority is independent of that numeric corroboration.

## Delivery evidence

Safeharbor keeps its existing signed ordered receiver and shows last-synced data.
Coastmark explicitly reads one selected operational snapshot while preserving
accounting fields/history. Consumer convergence is separate from a canonical
mutation receipt. Running producer/consumer paths and actual population/user
acceptance require the release owner's evidence.

Run focused metadata, existing producer/identity lifecycle/native database tests,
relevant tenancy/source guards and rendered disposable staging checks. App
Sergeants own grouped normal PR review/CI/integration; Colonel owns actual
producer-before-consumer release/config/schema/signing. No migration or config
action is introduced. Rollback removes the adapter/UI surface; committed frozen
history remains valid and must never be rewritten.
