# Reviewed business support enrollment

The website's business signup requests are reviewed by an administrator of the existing `8west` provider at `/support_enrollments.php`. This is a customer intake workflow, separate from an MSP's paid IT 365 signup. It does not create a new provider, collect payment, send an invitation, enroll devices, or activate a support agreement.

## Enablement and deployment

This feature defaults off. After the website private library/inbox is deployed on the same host and runtime permissions are verified, add the following to protected Milepost configuration:

```php
'support_enrollment' => [
    'enabled' => true,
    'library_path' => '/srv/8west/www/8westit.com/current/private/support-enrollment.php',
],
```

The path is trusted server configuration, never a request parameter. The website library loads its existing protected inquiry configuration and derives the separate `enrollments/` sibling of `queue/`. Both PHP applications and the existing staff-notification worker must use the same authorized Unix identity (`www-data` in the established website deployment): directory 0700, records and lock 0600. Verify this on the actual release host; do not make the directory world-readable to compensate for a mismatch. The library and inbox stay outside every document root. Deploy the website private library before enabling this route, and publish the homepage CTA only when this staff path is ready. No schema migration is introduced.

## Review and handoff

1. Open **Clients & computers → Review business signup requests**. Only the current active `8west` tenant's administrator may read or mutate the inbox. Other MSP administrators and customer/technician accounts are refused.
2. Verify the requester's authority and email separately. Check for an existing client; duplicate or conflicting existing customers require operator resolution, not another customer creation. Enter the permanent identity slug and review the frozen business/report/owner contact. The website cannot choose the provider, role, UUID or slug.
3. Confirm the verified contact and approve. A signed, actor-bound, expiring session plan must still match the request. The existing transaction creates one client, immutable identity binding, Safeharbor outbox event and ID outbox event. Creation does not imply delivery of either event.
4. Confirm existing worker configuration admits this exact customer and observe successful Safeharbor and ID delivery. At `https://id.8westit.com/customer-setup.php`, select the same business and finish existing ID projection/lifecycle setup. Any disabled gate or customer allowlist requires the established protected operator procedure; do not widen it to all customers for convenience.
5. Verify the Safeharbor binding and expected customer-only access, then use the separate **Send customer invitation** action in ID after confirming the immutable recipient. Transport acceptance is not inbox delivery or invitation acceptance. The customer must accept their own invitation and verify `https://safeharbor.8westit.com/portal/` shows only their business. Agree service/billing and complete device onboarding separately.

The queue deliberately says **Customer created — access handoff remains** after step 3. It does not infer portal readiness from a database row or email status. Declining a pending request creates no customer or message; follow up separately when appropriate.

## Interrupted approval and rollback

The inbox lock serializes approval and intake. A durable `creating` intent is saved before the database transaction. If a final inbox write fails after commit, use **Recover approval status**. Recovery checks the exact customer slug, request marker, frozen contacts, immutable binding and original v1/v2 event evidence. It adopts only that committed customer. If no binding committed, recovery returns to a fresh review; it never silently creates a customer. Conflicting/missing evidence remains an operator error. Do not manually remove an intent or edit a customer's request marker to force recovery.

Disable the feature and restore the prior application release for rollback. Preserve the private inbox, committed clients, bindings and outboxes; UI rollback does not undo customer creation or an invitation sent separately by ID. Coordinate website rollback so the public form does not advertise an unavailable review route. Back up the private inbox with the existing protected application backup and verify restore/permissions before activation. Retention is reviewed operator work; this workflow does not automatically delete approvals or pending requests.

## Validation

`php portal/tests/managed_customer_operator_test.php` includes real SQLite transactions for provider/role denial, changed contact refusal, single v1/v2 event creation, repeated approval, database rollback, lost final-file acknowledgment recovery and decline behavior. Website tests exercise the real file store separately. Test containers belong on isolated Coastline copies with synthetic data, never the desktop or a production queue. Production release acceptance additionally requires exact release identity, permissions, current worker gates, rollback and signed-in customer portal verification.
