# Next Milepost-owned Settings forms

Planning inventory against main `49f1fee9` plus draft provider PR #809. Only
operational alert-recipient discovery/read/save is implemented by that candidate.
This map authorizes no new provider action, grant, migration, feature activation
or production release. Existing local handlers remain the fallback and authority
until a separately reviewed consumer has equivalent behavior and live acceptance.

## Practical sequence

| Priority and form | Existing handler and authority | Reuse and differences requiring review | Local fallback |
|---|---|---|---|
| Current slice: operational recipients | `msp_settings.php`; `mp_msp_recipient_save_state()` in `lib/msp_settings.php`; active own-MSP admin | Existing parser, stored/effective CAS, count-only atomic audit and locked actor/cache check. Empty is opt-out; saving sends no mail and activates no alert/schedule. Complete ID attempted-form and unknown-result tests before consumer integration. | `msp_settings.php` |
| Next bounded form: my Westy preference | `account.php` → `westy_permission_set()` in `lib/westy_perm.php`; current admitted local operator, actor equals target | Keep raw `ask`/`auto`/`yolo`, effective-policy interpretation and explicit Ask choice. Setter joins/owns a transaction and writes its own audit, but currently has no rendered-state CAS or provider post-lock authority callback. Review that shared seam before adapting it; no second writer, new default or another-user target. | `account.php#westy` |
| Separate MSP form: Westy capability restrictions | `westy_settings.php` → `westy_policy_save()` in `lib/westy_capability_policy.php`; active own-MSP admin | Existing tenant/admin locks, revision and atomic audit; page also holds `diag_lock(...,'queue')`. Preserve lock order, installed-storage behavior, every existing capability and the effect on new command delivery. This is a permission change with wider effect than recipient storage; saving must leave Stop and current intake state intact. | `westy_settings.php` |
| Company logo upload/reset | `branding.php` → `mp_brand_write()` in `lib/tenant_branding.php`; active local admin plus current enrolled provider | Existing validated image bytes, 2 MiB limit, PNG/JPEG/WebP and dimension limits, atomic revision/audit. Revision increments under lock but is not a submitted CAS; current lock order starts with actor before provider/tenant. A JSON recipient endpoint cannot carry this multipart form unchanged. Review transport, lost-update behavior and lock order separately; no image/credential proxy or cross-app numeric IDs. | `branding.php` |
| Read-only audit discovery | `audit_trail.php` and `audit_export.php`; existing own-MSP admin | Preserve scoped filters, pagination and separately authorized CSV/export response. Reading is not a generic arbitrary-query facility; do not copy sensitive audit detail into discovery. | Sidebar Audit Trail |

The next implementation proposal should choose one row, inventory its exact
read/write/audit and transaction contract, define typed outcomes and unknown
recovery, and add original-principal plus current locked authority checks without
changing its ordinary local behavior. It must not simply add the panel to ID and
treat visibility or an ID client role as Milepost permission. No row other than
recipients is admitted by `suite-milepost-settings-v1`.

## Operations that cannot be folded into a settings save

| Operation | Existing authority and effect | Required distinction and fallback |
|---|---|---|
| Resume alert investigation | `westy_intake_resume()`; active MSP admin, queue mutex, exact intake revision, required capabilities, stopped state and no active queue | Explicit operation at `westy_settings.php`, separate from capability save. It allows new eligible alerts; it is not replay of stopped/deferred/attempted items. Preserve Stop, cursor, revision, queue and audit semantics. A timeout must not trigger blind Resume retry. |
| Mail diagnostics / Send | `email_test.php`; house tenant administrator before global transport access; `mailer_send()` on explicit POST | Real external email side effect. Keep local house-only diagnostics/Send; recipient save never invokes it. Delivery acceptance is distinct from execution or provider acknowledgement. |
| Local sign-in security and operator administration | `account.php` local password path; `users.php` with `mp_user_create()`, `mp_user_set_email()`, `set_password()`, active-state and delete handlers | Password recovery remains house-local; issuer sessions use ID security. Operator creation, disabling, email changes, reset and deletion change access or credentials and are distinct from ID client People. Keep local handlers; no credential/grant/lifecycle extension in #809. Each operation requires its own authority, concurrency, recovery and audit review before a remote form. |
| Tenant lifecycle and cross-MSP administration | `tenants.php`; house admin only; `mp_tenant_lifecycle_atomic()` for suspend/reactivate/close | Cross-MSP control plane can reclaim devices and stop keys/jobs/deliveries. Existing lifecycle confirmations, exact target and irreversible consequences remain explicit. Its cross-tenant recipient editor is not the own-MSP recipient panel. Stay local. |
| Client monitoring and network integrations | `customer_monitoring.php`, `network_integrations.php`; own-MSP admin plus scoped client | Separate config saves from credential create/rotate/disable, test/cancel, device retirement and monitoring changes. These have distinct secrets and device/queue effects. No generic action passthrough or numeric-client cross-app selector; retain local client navigation. |
| Policies, updates and automation | `policies.php`/`lib/policy_admin.php`, `patches.php`, `automation.php` | Policy documents/groups/assignments, rollout/schedule controls and execution are separate domains. Preserve each handler's scope, validators, audit and operational effect rather than make the recipient dispatcher generic. Keep normal support navigation. |

## Recovery and release boundaries

An ID-hosted form must pin its original actor/workspace/session, protect CSRF and
persist one attempted intent before transport. No response, an invalid response
or generic `settings_unavailable` may be an unknown committed result. Read-current
may show matching values but cannot prove which write produced them. A new save
needs a fresh form and deliberate submission; unknown history does not block
unrelated authorized settings. More consequential operations need their own
reviewed receipt/reconciliation semantics rather than inheriting recipient CAS.

Provider release, actual ID consumer implementation/release and authenticated
acceptance remain separately owned. Preserve local discovery throughout outage
and rollback. Remove a duplicate entry only after the relevant form is live,
authorized for the same actors and witnessed through its normal user path.
