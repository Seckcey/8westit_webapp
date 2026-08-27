# Westy provider-failure reporting to Safeharbor

## Current status — source only, default off, not deployed

This slice was prepared on 2026-08-27 from Milepost `origin/main` at
`ae0f97ab7163fd2d8dfd6d8a2674c206c7df6201`. Git history is authoritative for its later merge status.

It is **not a production claim**. At this checkpoint:

- the database migration has not been applied in production;
- the Milepost portal code has not been deployed in production;
- the Safeharbor `milepost-westy` source identity and its dedicated secret have not been installed in
  production;
- `westy_failure_reporting.enabled` remains false, both allowlists are empty, and the delivery cron is not
  scheduled; and
- no 8 West IT canary has been delivered.

Merging the source does not turn this feature on. Database migration, portal deployment, server-only
configuration, one genuine 8 West IT canary, and worker scheduling are separate controlled steps.

## The simple rule

When Westy cannot get a usable answer from its AI provider, Milepost can tell Safeharbor, “Westy failed.”
Safeharbor keeps the help-desk ticket open for a human.

When Westy works again, Milepost updates only its own small health record. It sends **no** recovery,
resolved, or closed event. An AI success therefore cannot close a Safeharbor ticket.

## Who owns what

- **Milepost** owns the Westy provider call, the local provider-health row, and the dedicated failure
  delivery mailbox.
- **Safeharbor** owns the ticket, its status, the service workflow, and all human resolution work.
- **8 West ID** owns identity, tenant claims, roles, and preferences. This channel does not create or change
  identity.
- **Coastmark** owns financial posting. This channel has no billing, invoice, payment, or ledger action.

Milepost remains a tenant, asset, and telemetry-context provider. This narrow channel reports only a Westy
provider failure; it does not make Milepost the owner of help-desk work.

## What happens

1. A signed-in user asks Westy a question.
2. A normal, non-empty provider reply is returned as before. Milepost marks that provider healthy locally
   and sends nothing to Safeharbor.
3. A provider-call failure or an otherwise successful call with an empty reply is classified and frozen in
   `westy_failure_outbox` inside the active tenant transaction.
4. The browser request does not wait for Safeharbor.
5. Only after the transport, tenant, service, and worker gates are deliberately enabled may the CLI worker
   send a due row to the one fixed Safeharbor endpoint.
6. Safeharbor may create or update an **open** ticket. It never receives a close or resolve command from
   this channel.

A provider refusal is not reported as a provider outage. Only `provider_call_failed` and `empty_response`
can create a failure row.

## Exact wire message

The JSON body contains exactly this shape:

```json
{
  "event": "failure",
  "app": "milepost",
  "surface": "westy_chat",
  "occurred_at": "2026-08-27T12:34:56Z",
  "failure": {
    "provider": "openai",
    "model": "example-model",
    "http_status": 0,
    "error_class": "provider_call_failed",
    "error_detail": "AI provider request failed."
  }
}
```

`error_class` is exactly `provider_call_failed` or `empty_response`. Its matching `error_detail` is also
closed: `AI provider request failed.` or `AI provider returned an empty reply.` The frozen `occurred_at`
value is UTC. The fixed `http_status` value is `0`; provider-authored error text and raw response details do
not cross this boundary. Milepost may keep its pre-existing bounded, scrubbed local audit sentence, but
that sentence is never an outbox or dispatcher argument because a scrubber cannot prove a customer or
company name is absent.

The body never includes:

- the customer question, chat history, or AI reply;
- a customer email, endpoint name, endpoint identifier, or endpoint action;
- provider or Safeharbor credentials;
- a Safeharbor response body; or
- invoice, payment, ledger, remote-control, or autonomous remediation instructions.

Delivery uses only the fixed endpoint
`https://safeharbor.8westit.com/api/svc/westy.php`. The request identifies the fixed service
`milepost-westy` and uses a timestamped SHA-256 HMAC over the exact frozen body. The dedicated secret lives
only in protected server configuration. It is never placed in Git, documentation, logs, outbox rows, or
delivery diagnostics.

Milepost accepts delivery only when Safeharbor returns HTTP 200 and this exact typed receipt shape:

```json
{
  "ok": true,
  "ticket": 123,
  "action": "created"
}
```

`ticket` may be an integer or `null`; `action` must be `created`, `updated`, or `ignored`. A broad 2xx or an
untyped response is not success. Bounded retries are stored in Milepost; response bodies and secrets are
not.

## Dedicated storage and protected migration

The additive migration is
`portal/db/migrations/2026-08-27_westy_failure_outbox.sql`. It creates only:

- `westy_provider_health` — one tenant-owned local health row per provider, model, and `westy_chat`
  surface; and
- `westy_failure_outbox` — application-frozen, hash-checked failure message fields plus separately
  mutable, bounded delivery state.

The table deliberately has no trigger that claims physical immutability. Milepost inserts
`tenant_id`, `event_id`, `payload_json`, and `payload_sha256` once and its application never updates
those four fields. Before every send, the dispatcher recomputes SHA-256 over the stored payload bytes and
refuses any drift before making a network request. Only delivery fields such as attempt count, bounded
error code, next-attempt time, delivered time, and dead-letter time may change.

This slice does **not** reuse `svc_outbox` or `managed_customer_outbox`. Those tables serve different trust
boundaries and credentials.

The protected migration contract recognizes only these states:

- **S0:** neither table exists;
- **S1:** the exact, empty provider-health table exists and the outbox does not; or
- **S2:** both tables have the exact expected schema.

Any other shape is drift and must stop the run. The normal protected path takes a verified backup before
DDL, applies the pinned migration, checks exact S2, and writes a receipt. A second run must prove it is
already applied rather than changing the schema again.

When the release tooling for this slice is on the exact target default-branch commit and has been copied and
hash-checked on the server, the database-only workflow selection is `westy_failure_outbox`. The guarded
operator phrases are:

- `SYNCED MILEPOST WESTY FAILURE OUTBOX TOOLS FOR <exact target SHA>`
- `APPLY MILEPOST WESTY FAILURE OUTBOX MIGRATION`

Do not type those phrases or run the migration until the protected workflow itself shows the same reviewed
target SHA. Never copy a secret into workflow input or an artifact.

## Controlled activation order

Keep every switch off while completing these steps in order:

1. Deploy and verify Safeharbor's restricted Westy receiver first.
2. A human operator creates the Safeharbor source identity named exactly `milepost-westy`, binds it to the
   intended 8 West IT tenant, and generates one new dedicated HMAC secret. Source registration is an
   operator action; Milepost must never auto-provision it.
3. Store the matching secret only in each application's protected server configuration. Do not reuse an
   OIDC, alert, managed-customer, agent, billing, or remote-control secret.
4. Apply the protected Milepost migration and verify exact S2 plus its backup and receipt.
5. Deploy the Milepost portal source with `westy_failure_reporting.enabled` still false and without a
   scheduled worker. Deployment alone must have zero network effect.
6. Install this server-only configuration, keeping it off:

   ```php
   'westy_failure_reporting' => [
       'enabled'         => false,
       'tenant_slugs'    => [],
       'services'        => [],
       'endpoint'        => 'https://safeharbor.8westit.com/api/svc/westy.php',
       'hmac_secret'     => '', // install the dedicated secret only in protected server config
       'timeout_seconds' => 12,
   ],
   ```

7. Complete the 8 West IT canary below.
8. Schedule the worker only after that canary passes. The suggested cadence is one minute:

   ```text
   * * * * * php /srv/8west/apps/milepost/current/cron/westy_failure_dispatch.php
   ```

The worker is CLI-only. It remains inert while `enabled` is not exactly `true`, and both closed allowlists
must also admit the route. The only legal active tenant allowlist in this release is exactly `['8west']`,
and the only legal service allowlist is exactly `['milepost-westy']`. Empty lists remain legal while the
channel is dark. Any other tenant list is rejected by the application, not merely discouraged by this
runbook.

### Multi-tenant expansion is deliberately blocked

Do not add a second tenant to this channel. Tenant identity is intentionally absent from the privacy-bounded
wire body. Safeharbor's current replay identity can therefore collide if two tenants have the same provider,
model, failure class, and second. Milepost also accepts a model identifier up to 128 characters while the
current Safeharbor receiver retains only 64.

Expansion requires a separately reviewed contract update that adds a privacy-safe opaque event discriminator
to both applications, aligns the 64/128-character model boundary, and proves cross-tenant replay behavior in
both test suites before either allowlist changes. Do not solve this by adding a customer name, tenant slug, or
other identifying customer content to the failure payload.

## First canary — 8 West IT only

8 West IT is the dogfood tenant, so its immutable Milepost slug `8west` is the only first-canary tenant.

1. Leave delivery off and the worker unscheduled.
2. Wait for the first **genuine** Westy provider-call failure or empty response under `8west`. Do not invent
   customer text, break a provider credential, or create a fake outage merely to fill the mailbox.
3. Verify one tenant-owned pending row, its frozen payload hash, allowed error class, and matching fixed
   diagnostic sentence. Do not print the customer question, provider secret, HMAC secret, or a response body while
   checking it.
4. Set `tenant_slugs` to exactly `['8west']`, set `services` to exactly `['milepost-westy']`, and then set
   `enabled` to exactly `true`. Keep the recurring worker unscheduled.
5. Run `portal/cron/westy_failure_dispatch.php` manually once.
6. Verify the Milepost row has a strict accepted receipt outcome and Safeharbor has the matching **open**
   ticket for 8 West IT. Verify no customer body or credential crossed the boundary.
7. Make a normal successful Westy request. Confirm it updates only local provider health, creates no new
   outbox row, sends no recovery event, and does not close the Safeharbor ticket.
8. Run one more manual tick and prove there is no unexpected due work. Only then schedule the one-minute
   worker for the admitted tenant.

If no genuine failure occurs, the canary waits. “Nothing happened” is safer and more honest than fabricating
an incident.

## Rollback and containment

For an urgent transport stop:

1. Set `westy_failure_reporting.enabled` to false.
2. Remove the recurring Westy failure worker from the scheduler.
3. Clear both allowlists after preserving bounded incident evidence.
4. Verify another manual worker invocation reports disabled and sends nothing.
5. If needed, disable the `milepost-westy` identity in Safeharbor only after Milepost delivery is off.

Leave the two additive tables in place and dark. Older Milepost code ignores them, so source rollback does
not require destructive database work. Do not improvise `DROP TABLE`, delete queued events, or restore a
production database during an incident. Any later cleanup or restore needs a separate exact allowlist,
verified backup, isolated restore rehearsal, and explicit authorization.

Pending or dead-lettered rows remain evidence until a human approves a narrow retry or cleanup. Turning the
transport off never changes a Safeharbor ticket's human-owned status.

## Explicit non-goals

This slice does not:

- let AI close, resolve, acknowledge, or suppress a ticket;
- let AI take an endpoint, customer, user, identity, billing, or financial action;
- send a successful or recovered event;
- send customer questions, chat transcripts, replies, emails, endpoint data, telemetry bodies, response
  bodies, or credentials;
- provision the Safeharbor source identity or secret; or
- change the separate customer-directory, Logbook, alert, invoice, remote-control, or report-delivery paths.
