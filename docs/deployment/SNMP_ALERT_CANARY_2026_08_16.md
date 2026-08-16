# SNMP availability-alert production canary closeout — 2026-08-16

## Outcome

The exact-device SNMP availability-alert state machine passed its bounded production canary on portal
release `75861577fd0713cf229b166b07140ec06fbee67a`. Milepost stayed quiet through two consecutive misses,
opened one tenant-owned critical incident at the third miss, exposed and accepted the normal signed-in
acknowledgement action, auto-resolved on the first fresh successful health report, and queued exactly one
open and one recovery delivery.

The bounded SNMP canary's two original delivery rows were not sent. Microsoft Graph rejected them with
`MailboxNotEnabledForRESTAPI`, which meant the sender configured during that canary was not usable by the
Graph mail API. The delivery outbox retried safely and retained evidence; this was an external mailbox
configuration failure, not an alert-state or dispatcher-integrity failure. Those rows were later skipped
by the normal gate-off cleanup and remain immutable evidence of that result.

Outbound email transport was repaired and accepted later on 2026-08-16. Milepost now uses a dedicated
single-tenant Entra app and REST-capable `milepost@8westit.com` shared mailbox, with Exchange Online
Application RBAC limiting `Application Mail.Send` to that exact mailbox and no configured Entra API
permissions. A positive Graph canary succeeded,
the same app was denied with HTTP 403 for a second valid shared mailbox, the admin `/email_test.php` path
accepted a message, and Exchange message trace reported the exact test as `Delivered`. This closes the
transport blocker without rewriting or releasing the earlier SNMP delivery rows.

## Bounded scope and controls

- tenant 1 / client 1;
- collector agent 10, RPM-DC1, agent 1.20.0;
- profile 2 / collector 3 / saved device 1, `ServerClosetAP` at `192.168.0.145`, as the alert canary;
- profile 3 / collector 4 / saved device 2 at `192.168.0.51`, as the healthy control;
- one exact availability policy on device 1; and
- discovery, interface collection, LLDP collection, SNMPv2c, and every unrelated activation remained off.

A temporary invalid encrypted credential row (id 3) was bound only to profile 2 to produce authentic
recurring-health authentication failures through the normal collector path. The canary recorded no
secret material. After the incident opened, the profile was restored to its original credential (id 2)
and the temporary credential was disabled.

The operator-controlled alert gate edit was checksum-fenced, linted, fsynced, and atomically published.
Its exact config transition was:

1. pre-canary polling config: `e6e98dd784a37c06abcf4cff1cfd29e44f954c57bdd76b2f115a9829cd203aff`;
2. alert-gate enabled: `c261f9d6df2bb139496a95a3aa5fdf471ea179656edc6815ed90c5975af10e72`;
3. alert-gate disabled: restored exactly to `e6e98dd784a37c06abcf4cff1cfd29e44f954c57bdd76b2f115a9829cd203aff`;
4. final pilot-stop config: `1c3708f068d51812807c5571fc8efdcf7adfcc8ee29f9aa304baa1ebae98ee72`.

## State-machine evidence

The bounded pilot began at `2026-08-16T08:18:03Z`. The canary device then produced normal fenced health
reports with `auth_report_rejected`:

- poll run 607: first miss; device degraded; no incident or delivery;
- poll run 609: second miss; device degraded; no incident or delivery;
- poll run 612: third miss at `2026-08-16T08:33:39Z`; device became unreachable and alert 1 opened with
  `opened_poll_run_id=612` and three consecutive failures.

The healthy control device remained reachable. The open edge created exactly one pending email delivery.
The signed-in Alerts page showed the exact device as `OPEN`; the standard acknowledgement action changed
it to `ACKNOWLEDGED` at `2026-08-16T08:35:35Z` with the authenticated administrator recorded as actor 1.

After the original credential was restored, the next eligible fresh successful report was poll run 617 at
`2026-08-16T08:53:42Z`. It returned the device to reachable with zero consecutive failures, auto-resolved
alert 1 with `resolution_reason=recovered` and `last_poll_run_id=617`, and queued exactly one recovery email
delivery. The signed-in active list no longer showed the device; the resolved view showed the same critical
incident as `RESOLVED`.

## Delivery evidence and blocker

The existing alert dispatcher attempted the open delivery four times with normal exponential backoff and
the recovery delivery once. Microsoft Graph returned HTTP 404 with `MailboxNotEnabledForRESTAPI` each time.
Neither row was marked sent. Once the alert gate was disabled, both still-pending canary rows were atomically
terminalized as skipped with the gate-off reason, leaving zero pending network-alert deliveries.

The REST-capable sender and the common Milepost `mailer_send()` transport are now accepted. A later bounded
exact-device incident may be used to prove the full SNMP dispatcher-to-mailbox integration, but must create
new evidence rather than reopening the skipped rows from this canary. Credentials or mailbox secrets must
not be requested, copied, or recorded in this document or chat.

## Final production posture

The final read-only audit at `2026-08-16T08:56:48Z` verified:

- every SNMP discovery, polling, interface, LLDP, alert, and v2c runtime gate off;
- both exact profiles and collectors disabled, with every lease field clear;
- both saved devices reachable; the canary device had zero consecutive failures and retained its fresh
  `2026-08-16T08:53:42Z` success;
- policy 1 disabled with notifications disabled;
- alert 1 retained as resolved/recovered with its open, acknowledgement, and recovery lineage;
- both delivery rows skipped, neither sent, and zero pending network-alert deliveries;
- temporary credential 3 disabled;
- zero running health, interface, LLDP, or credential-test work; and
- no pilot window, stop marker, operation lock, or active auto-stop timer.

This closes the Milepost application-behavior acceptance for the released availability-alert slice and the
shared outbound-email transport. It does not retroactively turn the skipped canary deliveries into sent rows,
or close broader-vendor acceptance or any later SNMP roadmap slice.
