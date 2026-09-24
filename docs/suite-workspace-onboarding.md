# Suite workspace and selected-client activation

**Production activation, September 24:** eligible future-MSP enrollment and managed-client/integration reconciliation are **on**. See the [stopping point](IT_365_STOPPING_POINT_2026_09_24.md) for effective scope and remaining inputs; conservative installation defaults below are not the live state.

`portal/cron/suite_workspace_provision.php --apply` is a local-only adapter for
ID's bounded workspace manifest. It waits for the established ID-to-Milepost
tenant provisioning and reconciles the exact immutable owner subject. It never
enrolls an agent or queues a job. Inactive/conflicting bindings are refused.

`portal/lib/feature_customer_scope.php` adds optional rollout scope to alert
reminders and patch health holds. An absent selector preserves the existing
global configuration contract. An explicit malformed/empty selector denies
activation. Existing clients require both the local tenant ID and canonical
customer UUID. An optional UTC new-tenant cutoff excludes the internal tenants.

Reminder candidates are filtered by selected client before the batch limit.
They still use the established outbox, acknowledgement suppression and
maintenance-window checks. Patch health holds apply only to a rollout explicitly
scoped to the selected client; a shared/site/device rollout is not silently
changed because one of its devices belongs to that client.

The tests cover exact and cross-tenant/client selection, invalid scope,
new-tenant cutoff, real SQLite client lookup, reminder timing and patch gate
behavior. Release acceptance must inspect the effective live scope and an
eligible workflow, not infer activation from the sample config.

Network monitoring still requires actual device targets and credentials.
Missing Linux distribution packages, legacy administrative reconciliation,
and unconfigured third-party webhooks are not ready features merely because
portal handlers exist. Shared ID/Safeharbor directory contracts remain separate
from workspace creation. No financial activity is created by this adapter.
