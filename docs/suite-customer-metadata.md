# Canonical shared customer metadata

Deployed at `caa432e3fc2f798fd028b9af90800ea670c0bded` through PR #753, with the protected admission
artifact applied. The [current release closeout](MANAGED_CUSTOMER_DIRECTORY.md#current-closeout--2026-10-23)
records the eight active canonical clients, exact identity/admission proofs, Lifestyle and Valley
operations, genuine Coastmark directory read and eight Billing-link checks. These scoped results do
not establish every editing/save, keyboard, provider or customer acceptance path.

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

## Client directory (`suite-client-directory-v1`)

The same endpoint and authority also answer one complete roster read. Coastmark
uses it during a user's normal Clients page load, explicit refresh or return
from the editor. It is a JSON POST with
`Authorization: Bearer <original request-current suite JWT>`.

- Request keys, exactly: `contract` = `suite-client-directory-v1`,
  `action` = `read`, `expected_subject` and `read_nonce` (UUIDv4). There is no
  provider, tenant or customer selector and no mutable option. The existing
  duplicate-key, UTF-8 and 8 KiB body limits apply.
- Authority: the unchanged `mp_customer_metadata_actor` (original subject, session
  generation and revocation, current active same-tenant admin or technician,
  Milepost entitlement, admitted provider, configured MFA). `expected_subject` is
  comparison only. The issuer comes from the existing
  `mp_customer_metadata_issuer_tenant` relation and must be present.
- Reply keys, exactly: `ok`, `contract`, `actor_subject`, `provider_tenant_id`,
  `provider_tenant_slug`, `issuer_suite_tenant_id`, `read_nonce`, `read_at`,
  `customers`. `read_at` is an integer of Unix UTC seconds.
- `customers` items, exactly: `customer_id`, `source_version`, `event_id`,
  `display_name`, `status`, `client_exists`.
  - Each item is the latest event of that customer's complete contiguous v1..N
    history, read and validated exactly as the selected-customer read does.
  - A removed client is a tombstone with `client_exists=false`.
  - Items are unique and sorted by UUID bytes.
  - No contact, legal, billing or local numeric client ID is included.
- One read transaction rechecks the actor, then reads the issuer, the roster and
  every history.
- The roster is at most 256 entries, and the reply as served is at most 512 KiB.
  Overflow, invalid provenance, a missing issuer or any invalid lineage is
  HTTP 503 `{ok:false, reason:'directory_unavailable'}`. There is never a
  truncated or partial list, and absence never means deletion.
- Existing private/no-store headers apply. The `suite-customer-metadata-v1`
  read, receipt and editor flows are unchanged.

**Roster membership:** a customer is listed only if this tenant has bound it
through the identity path (`managed_customer_identity_bindings`) and one of these
holds:
- it is an **approved legacy business**: a proved entry of the configured snapshot
  `managed_customer_directory.legacy_admissions` (below);
- its Safeharbor v1 history carries a valid durable admission marker, written by
  the canonical identity create (`created` on v1) or the paired same-UUID restore
  (`restored`). This needs the
  [admission artifact](MANAGED_CUSTOMER_DIRECTORY.md#admitted-business-provenance);
  before it, or on history whose markers are all NULL, nothing is admitted this way.

The dispatch `managed_customer_dispatch.customer_ids`, `tenant_slugs` and
`tenant_wide_slugs` are delivery routing only and never roster membership: a
bound, listed but retired canary has the same routing as an approved business and
is still not listed. A tenant-wide route, unbound outbox history (old canaries),
unadmitted history, the master UUID, the reserved reclaim client and an unadmitted
or suspended provider are never listed. A reclaim row, an invalid row or an invalid
marker makes the whole read unavailable.

**Approved legacy snapshot** (installed for the verified house provider with six birth-pinned entries;
the actual values remain protected server configuration). The block is
`managed_customer_directory.legacy_admissions = {contract:
'milepost-legacy-business-admissions-v1', entries: [...]}`. Each entry has exactly
eight keys:
- `tenant_id`, the actual Milepost tenant id;
- `provider_tenant_slug`;
- `issuer_suite_tenant_id`, the validated 8 West ID issuer;
- `customer_id`;
- `identity_tenant_slug`, the permanent identity binding;
- `initial_event_id`;
- `initial_payload_sha256`;
- `initial_identity_payload_sha256`.

The two digests are SHA-256 of the ORIGINAL stored v1 `payload_json` bytes on the
Safeharbor and 8 West ID channels, never of re-encoded JSON. `config.sample.php`
ships the block with no entries.
- **Absent or empty block.** No legacy business is listed. Markers still apply.
- **Whole-snapshot refusal.** These make every directory read
  `directory_unavailable`: a malformed wrapper or entry, a wrong contract, extra
  or missing keys, non-canonical types, uppercase or invalid UUIDs or digests, the
  master UUID, or a duplicate customer, birth event or identity slug. So does a
  tenant named with two provider tuples, or a slug named under two tenants.
- **Current-provider proof.** Inside the read snapshot, every entry naming the
  reader's tenant id or slug is proved, even one the binding scan would miss:
  - the tenant id, slug and issuer match the actor and the validated issuer
    relation;
  - its permanent binding exists with that slug;
  - both channels' v1 rows are the same active `initial_event_id`, and their raw
    bytes hash to the pinned digests.

  Any failure is `directory_unavailable`, never an omission or a guess.
- **Later history.** Name, status, existence and version still come only from the
  complete contiguous history. A legacy business keeps its membership through
  rename, inactive, deletion, restore and later genuine markers, and needs no
  current `clients` row. No timestamp-order read guard is added.
- **Real stored rows (A112).** The owner executed the existing identity-lifecycle
  MySQL fixture at `0e5ae2e`: all 52 checks passed on MySQL 8.0.46. It invokes the
  actual membership/provenance helper over synthetic stored rows on both channels. It covers:
  - the approved legacy business, versus a bound, dispatch-listed retired canary that
    stays out;
  - both raw birth digests;
  - a configured unbound or wholly absent target;
  - a wrong birth event, issuer, provider or slug;
  - continuity after physical deletion;
  - no dispatch route arising from membership.

  The wholly absent target also lacks its binding; a missing birth with an intact
  binding is not independently isolated. This is SQL/helper evidence, separate from
  an authenticated HTTP directory read.
- **Scope.** The snapshot is roster metadata only. It never changes delivery,
  dispatch allowlists, markers or history.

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
