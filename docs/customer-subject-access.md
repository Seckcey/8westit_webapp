# Independent customer access for an existing ID account

An explicit permission lets a verified ID subject enter a managed customer's
Safeharbor/Westy context while keeping its original ID role, tenant, products and
session. Existing customer identities keep their original binding path.

Milepost owns the permission ledger. Safeharbor discovers permissions through the
dedicated customer-portal HMAC bridge, then maps provider slug, suite customer UUID
and customer identity slug to its own active binding. Numeric client IDs never
cross applications. Multiple permissions require a client choice; revoked access
never defaults to another client.

Each grant records the original subject/tenant/role, effective customer role,
provider/client/UUID, immutable reference, increasing generation, status, operator
and reason. Every change adds an immutable audit event. There is no Owner, email
or domain shortcut. The model also supports employee identities; employee invites
and customer-admin screens remain future work.

Portal/tools, enrollment links, queued diagnostic delivery, native desktop
authority and security approval/install paths recheck the exact permission.
Existing tenant policies and repair, desktop and commercial approvals still apply.
Existing customer device diagnostics, repairs, enrollment and native control
require the effective client_owner or client_admin role. Supporting individual
employee subjects does not grant those capabilities to client_staff or
client_viewer, and this release does not redesign employee permissions.
Private conversation keys include subject and permission reference/generation.
Restoring access cannot revive earlier chats, tool intents, handoffs or approvals.

## Executable migration packet

Use the reviewed candidate checkout containing:

- portal/db/migrations/2026-10-06_customer_subject_access.sql
- tools/deploy/apply_customer_subject_access_migration.php
- tools/deploy/customer_subject_access_migration_contract.php
- tools/deploy/customer_subject_access_migration_catalog.json
- Existing customer_security_orders_migration_contract.php and its
  westy_diagnostics_migration_contract.php dependency.

The executor pins SQL/catalog hashes and checks server UUID, database, columns,
indexes, foreign keys, CHECK expressions and trigger bodies, including the existing
commercial fact guard. It takes the MySQL named lock
milepost:migration:customer_subject_access and refuses schema drift. Its payload
is additive DDL only. It grants no access and rewrites no existing receipt data.
The prerequisite is the exact existing workspace successor from
2026-10-04_customer_workspace_recipes.sql, including its temporary-file recipes
and cancellation CHECK clauses. The access executor refuses the older schema
and any other drift; it does not apply that prerequisite itself. Migration tests
preserve both original operation history and an existing temporary-file receipt.
Both new access tables explicitly use utf8mb4_unicode_ci; identifier columns keep
their explicit ascii_bin collation. Neither table inherits a database default.

### Recovery from the first collation stop

The initial package at 54c95f3 used SQL SHA256
0f4678466e1200c10c6958134b69c9db5044cde2ee5565cc5720e82e1b65d430 and catalog
0455724aae08cbcf4ed5504a446e464c5f059e459f51c74793449c5b1c19fce8. Its CREATE
statements inherited the database default, while its catalog expected
utf8mb4_0900_ai_ci. Under a utf8mb4_unicode_ci database, the first empty access
table was created and the exact post-statement verification stopped. The retained
receipt can therefore show only verified statements 1 and 2 even though CREATE
statement 3 executed. No membership or application release had been applied.

Retain that original receipt and package unchanged. The revised pinned catalog
recognizes this exact empty table as prefix 3; it does not accept arbitrary
collation drift. Under the established release lock and verified backup, use the
revised plan command below and review the actual target, historical row counts,
new SQL/catalog hashes and completed_statements=3. Use that freshly reviewed hash
and a new private receipt path for apply. Only statements 4 through 16 remain;
there is no DROP, recreation or collation conversion of the existing access
table. The old plan hash cannot authorize this revised package. Verify the final
schema before deploying either application or applying the separate grant.

Tests execute the original byte-pinned CLI to reproduce the actual failure,
then execute the revised CLI to resume under both utf8mb4_unicode_ci and
utf8mb4_0900_ai_ci database defaults. Both new tables retain the explicit intended
collation; legacy and temporary-file receipt fields and the old failure receipt
remain unchanged.

The release owner first holds the established release lock, reconciles the running
and proposed source, verifies a restorable backup and quiet application window,
and confirms the actual portal root/database. This packet does not add a selector
to the normal deployment workflow or authorize a deployment.

From the candidate checkout, set MP_PORTAL_ROOT to the verified portal directory:

    php tools/deploy/apply_customer_subject_access_migration.php \
      --portal-root="$MP_PORTAL_ROOT" --mode=plan

Review the target, row counts, statement count and hashes. Apply the exact current
plan with a new absolute receipt path in an existing private directory:

    php tools/deploy/apply_customer_subject_access_migration.php \
      --portal-root="$MP_PORTAL_ROOT" --mode=apply \
      --plan="$REVIEWED_MIGRATION_PLAN_SHA256" \
      --receipt="$PRIVATE_RECEIPT_DIRECTORY/customer-access-apply.jsonl"
    php tools/deploy/apply_customer_subject_access_migration.php \
      --portal-root="$MP_PORTAL_ROOT" --mode=verify

The 0600 receipt is flushed to disk before and after DDL steps. MySQL DDL is not
transactional. An interruption preserves the partial schema and receipt. Run plan
again: only an exact recognized prefix with no access rows or membership receipts
can resume, with a fresh reviewed hash and a new receipt file. Unknown drift is
refused; nothing is dropped or overwritten. Rollout/grants wait for complete=true.
Earlier individual receipt-schema verifiers will see the new columns/guards as
drift; this successor catalog verifies the extended tables.

## Release and grant sequence

1. Pass both repositories' checks and coordinator review. Validate the packet on
   MySQL 8.0.46, including interruption/resume and existing data preservation.
2. Apply and verify the schema under the release owner's control. Deploy Milepost
   before the matching Safeharbor discovery/session code.
3. Verify the dedicated bridge and active customer mapping. No ID schema, role,
   tenant, product change or global sign-out belongs to this release.
4. Plan the exact subject grant using fresh signed session claims and the active
   Milepost provider administrator's local ID. Apply that reviewed hash and retain
   its reference/generation/audit event.
5. Verify actual Owner portal and companion login, client selection, supported
   device read/check, approvals and existing sign-ins to other apps. Synthetic
   tests do not establish production acceptance.

The initial target, last verified by the release owner on October 5, is provider
8west / Milepost tenant 1, client 2, suite customer UUID
d2cd5603-512e-46ab-b4c4-469563695b2e, customer identity 8-west-ventures.
The ID subject is t1u1, original tenant 8west, original role owner; intended
effective role client_owner. Safeharbor independently resolves that UUID to
client 16/binding 2. Reverify these facts; no production grant is included here.

From the deployed Milepost portal, set the two fresh operator values below:

    php cron/customer_subject_access.php --action=grant --provider=8west \
      --customer=d2cd5603-512e-46ab-b4c4-469563695b2e --subject=t1u1 \
      --session-version="$VERIFIED_ID_SESSION_VERSION" \
      --identity-tenant=8west --identity-role=owner --customer-role=client_owner \
      --actor-user-id="$VERIFIED_MILEPOST_ADMIN_ID" \
      '--reason=Owner-authorized Westy access for 8 West Ventures'

This is read-only until --apply-plan=SHA256 is appended with the exact reviewed
current hash. Plan/apply verifies the active provider administrator, exact business
binding and fresh positive ID authorization. Grant, role change and revoke each
advance the generation. A previously applied plan cannot replay.

## Rollback

Plan/apply --action=revoke for the same exact subject/customer and verified
operator, using its fresh reviewed hash. Revoke does not require an active ID
session. Keep audit events and receipt data, then restore the verified previous
application releases. Retain the additive tables, columns and guards.

Membership diagnostic, enrollment and security receipts store an intentionally
invalid managed identity marker, @access:<reference>, in the historical slug
field. Their immutable JSON wrapper holds the real business identity and original
grant context. New readers reconstruct and reauthorize it; old readers cannot
resolve the marker. Stripped metadata also fails closed. Native saved scopes
include the additional access object, which older exact-schema readers reject.
Existing null-context receipts retain their behavior. Security recovery creates
fresh explicit execution consent for an existing order without a second purchase.

## Windows companion delivery inventory

Source inspected: c1b94cd5735182393255ce013fdab60f93200b0b.

- Product.wxs includes WestyComponents in the main feature unconditionally.
  Both full and lite template builds supply WestyBin. Their variant switch only
  changes RustDesk bundling; both MSIs include Westy.
- build-templates.ps1 builds/signs WestyDesktop.exe before building templates.
  sign-release.yml signs and verifies both full/lite MSIs.
- Customer Windows enrollment sets bundle_rustdesk=1 (full); provider keys can
  select either variant. Immutable delivery resolves the corresponding signed
  MSI. Customer-issued links require immutable Authenticode delivery.
- MSI registers HKLM Run 8WestWesty with --background and an advertised Start menu
  shortcut with --show. Explorer starts Westy under the ordinary user's token;
  an elevated installer custom action does not launch it.
- An install during an existing Windows session may need the Start menu shortcut
  or next sign-in before the tray appears. WebView2 is a prerequisite; the source
  does not bootstrap its runtime installer.

The release owner's October 5 read-only inventory found agent_update enabled
with target_version 1.24.0 and immutable/AuthentiCode-required delivery. Published
lite/full templates were 675840/24653824 bytes; the separately tested 1.26.3 full
MSI was 25022464 bytes. These different artifacts do not establish current
enrollment or fleet delivery of the tested companion. Publication remains with
the release owner after regular-account acceptance.

Remaining rollout proof: every active enrollment/update template and release
manifest must select the signed companion-bearing version; full/lite fresh
installs and upgrades must show the tray in an ordinary session; verify WebView2
availability on supported endpoints. This identity assignment changes no native
code, installer, signing or package distribution. Customer endpoints need no Codex.
