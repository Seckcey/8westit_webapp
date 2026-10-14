# Original inactive event recovery — October 14, 2026

The approved deleted-client repair used the existing reviewed operator once to
deliver the original inactive event. This was an exact-event recovery, with no
new event, occurrence, version, customer record, canonical rewrite, route change,
key change, schema change, mass dispatch or endpoint action.

## Original identity and final admission

| Field | Preserved value |
| --- | --- |
| Provider / independently resolved local tenant | `8west` / Milepost 1 and Safeharbor 1 |
| Customer | `fe3e1804-a3e9-4b63-b9aa-8ba3c3fe0396` |
| Original outbox / event | `14` / `a634b21e-aa6a-4519-8d61-c55356e2c176` |
| Original version / status / display name | `2` / `inactive` / `8WV-` |
| Raw body | 243 bytes |
| Raw body SHA256 | `b763911af3c2ca1487efe056119f9c60068bf1db687d56910d0684c7cc820ab5` |
| Retained predecessor event | `fc8179b4-83c7-47c9-aae7-af1f640165b3`, active v1 |
| Predecessor raw SHA256 | `d91c9219f178a276018d47c1bd11f5070ca1343a24a5ff0d60cd3cd066c01286` |

The paired portal release had completed and released its locks. Before recovery,
the exact production operator and libraries matched the reviewed `a0c709ba…`
runtime. Configuration SHA256 remained
`955c8bf2b33167d63d50b7a849310387378be94f57bce1c5e1e2847245562ce2`.
The original row remained due, pending, non-dead and within its retry limit;
its frozen tuple and raw hash were unchanged. The existing operator's read-only
plan returned eligible and its exact target-bound confirmation matched.

Safeharbor's fresh pre-send read at **07:22:36 Pacific** showed only the matching
active-v1 receipt and binding 7 / client 19. A global query for the exact inactive
event or this customer found no target receipt, ahead version or conflict.
The current dedicated identity, destination and receiver admission were ready;
the Safeharbor owner confirmed no competing release or receiver operation.

The actual suite kernel mutex serialized the recovery window. The existing
operator revalidated active tenant, transport, exact row, ordered predecessor
and raw bytes under its normal durable tenant/outbox transaction. The receiver's
deployment directory-lock path was not used as a file-flock.

## One actual send and durable result

The existing CLI `deliver-inactive-event` was invoked **once**, in apply mode,
with only the original values above and the full target-bound confirmation.
It returned exit zero, `delivered=true`, `outcome_recorded=true`,
`sender_entered=true`, HTTP **200**, and no delivery error. No retry or replay ran.

Milepost's fresh durable row recorded delivery at **07:24:14 Pacific** /
`2026-10-14T14:24:14Z`. Its body stayed 243 bytes with the same SHA256; event,
customer, version, inactive status and name were unchanged. The original due
timestamp, attempts `0` / maximum `10`, and old active-v1 outbox row were retained.
No error or dead-letter marker was introduced. Configuration remained unchanged.

Safeharbor's read-only postflight at **07:25:40 Pacific** found immutable receipt
**16**, matching the exact tenant, customer, event, binding 7, client 19, name,
inactive version 2 and original raw SHA256. The original September 23 occurrence
was preserved; receipt time was `2026-10-14T14:24:14Z`. Binding 7 projects that
same inactive-v2 event/hash/time and is no longer operational. The original
active-v1 receipt **9**, its hash and times, and client 19's record remain retained.

The actual normal signed-in staff `ticket_new.php` selector was checked before
and after recovery without changing an option or submitting a ticket. It went
from ten to nine client options: client 19 / `8WV-` changed from present to absent.
Client 6 / Email Intake and client 7 / Milepost Intake stayed absent under the
already-released purpose-bound selector rule. No named intake/deleted-client
choice remained. These checks used the existing session, with no fabricated
customer or session and no provider/device action.

Recorded selector evidence SHA256:

- Before: `1f3a4ff9d4d228f67a545d4cf8ef8cf6008e77dec067e59aea4253b795ae7cf2`.
- After: `f53ef3f246dac2a68e2ea5cc0abed067af351aa00b584134da9561da81bb50bb`.

The recovery suite-lock session exited normally. Its kernel holder and the app
deployment mutex were verified absent by **07:28:14 Pacific**. No claim remains
over the runtime. HTTP success, durable outbox state, exact receiver receipt,
retained history and actual selector acceptance together close this named case;
they do not establish every deleted-client or physical-device scenario.

## Historical uncertainty and rollback boundary

The historical pre-recovery HTTP outcome remains unknown. An absent receipt and
attempt count zero did not prove no earlier HTTP request occurred. This operation
retained the original event identity, raw body and receiver idempotency key; the
known current result does not invent an explanation for the older uncertainty.

An unknown current outcome would have stopped automatic retries and required
an exact receiver receipt/projection read first. Once an immutable inactive
receipt commits, source rollback cannot undo it. Do not delete receipts, restore
old data, mark the delivered outbox pending, decrement a version or replay the
old active event. Any legitimate reactivation requires its own authorized event.

This record is documentation-only. It does not authorize future events,
configuration admission, bulk recovery, hard deletion or physical acceptance.
