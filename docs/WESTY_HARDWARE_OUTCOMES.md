# Hardware upgrade outcomes

Westy can record `needs_hardware_upgrade` on the existing Safeharbor ticket, with measured evidence and practical conditional upgrade options. The original problem remains unresolved. Hardware findings do not close a ticket, reassign its technician, grant automation ownership, start an endpoint job, purchase a part, or install anything. Safeharbor owns the durable notice and mail-provider outcome.

## Evidence and classification

The normal diagnostic completion path calls `mp_hw_session_conclusion()` before saving its final report. It recognizes measured results from the reviewed storage, memory and physical-disk diagnostics, including supported compiled CIM pipelines. This recognition does not restrict other authorized troubleshooting commands.

An actual `Win32_DiskDrive.Status` of `Pred Fail` can establish an automatic hardware-failure finding. Generic errors, one high utilization sample, a full disk, model-written prose and fabricated output from an unrelated command cannot establish that conclusion. Existing source measurements do not automatically establish every possible manufacturer or workload limit. Capacity and unsupported-hardware assessments retain their explicit measured decision basis; future diagnostics can add objective predicates without requiring a blanket manual approval step.

An owner or technician can record an evidenced storage, memory, component-failure or unsupported-hardware decision at **Computer → System → Device email and hardware outcome**. Select the existing original ticket and a successful completed check from that computer. Capacity assessments require actual numeric capacity facts. Other explicit technician assessments retain the completed source-result digest and the recorded reason. A storage owner may select an upgrade while retaining required data; a limited temporary-file scan does not prove that all other storage remediation is impossible.

Every source job must have a delivered, non-refused immutable `repair_executions` receipt for the exact tenant, device, current customer and client, with the exact script hash. A join to the device's current owner alone is insufficient. The evidence digest includes that execution generation, source-script and result hashes, measured facts, current device/workflow binding, and the decision snapshot. Raw command output is not transmitted to Safeharbor.

Options describe checking the actual storage interface, memory support, serviceability, supported capacity and backup/migration requirements. They do not assert a compatible SKU, a price, a purchase or an installation. A separate volume is not assumed to expand the system drive.

## Stable decisions and durable delivery

An issue is stable for one workflow and constraint. A deliberate change to the preferred upgrade plan or its decision basis advances its contiguous decision revision after the prior plan has an accepted ticket receipt. A changed explanation, timestamp or measurement digest can retain a separate immutable finding without creating a new notice decision. Safeharbor deduplicates ticket notes and notices by workflow/device binding/issue/revision.

Evidence first commits as `prepared`, including when the receiver is unavailable. Before its first mutation, delivery reads the current original ticket and commits the exact event UUID, expected version, timestamp and raw body as `pending` in a separate transaction. Only then is that body submitted. Lost receipts retry the same bytes. Expired events use `hardware_status` to reconcile the original immutable acceptance; an unknown result is never rewritten as a fresh submission. Exhausted or unconfirmed expired delivery becomes `needs_operator` while retaining all original evidence.

Hardware delivery uses its own ledger, leaving the v1/v2 workflow `pending_payload`, approvals, grants, caps and execution history intact. The cron reconciles recorded hardware metadata before its active-queue early return and independently of AI-start permissions. An original workflow with a hardware outcome cannot be marked repaired by ordinary report/recovery reconciliation. Historical acceptance is not current ownership authority.

The exact shared wire contract is [westy-workflow-hardware-v3.json](contracts/westy-workflow-hardware-v3.json). Its canonical SHA-256 is `0d00d6707c97f14273129555385e3d7d613c07c8fea1513af01801b2b4d3dc3f`. Schema 3 adds `hardware_outcome` and `hardware_status` to the existing signed endpoint; schema 1 and 2 retain their contracts.

## Explicit current device email

The device email is a staff-designated relationship with an opaque stable reference and a monotonic revision. Clearing the field removes the designation. No address is inferred from a hostname, Windows/AzureAD user, directory, billing contact, staff member, ticket requester, pairing, or another computer. The feature never seeds a pilot recipient.

Immediately before submission, Safeharbor calls the fixed `https://support.8westit.com/api/svc/westy_hardware_contact.php` resolver. The signed flat request and signed 30-second response use the existing workflow key with dedicated request/response contexts. The endpoint performs a read-only transaction and proves the exact current active tenant/customer/client/device/enrollment/workflow/ticket/finding/decision lineage. It echoes the caller's random request key. A superseded decision, changed binding or old device assignment returns `stale`; a current missing or explicitly cleared relation returns `absent`. Missing storage or a read failure is unavailable, never inferred absence. Neither state selects a fallback address.

The Milepost screen reports ticket-handoff status. Provider acceptance, uncertain submission, delivery failure and actual email outcomes remain Safeharbor evidence.

## Explicit cleanup Stop

**Stop cleanup on this computer** records a specific owner instruction, separately from hardware classification and contact designation. Missing instructions mean Allow. It is bound to the exact tenant, device enrollment, client and customer and survives later tickets. The current Stop is included in diagnostic context; known cleanup is checked at admission and again at polling, guarded execution and real-time delivery. Customer temporary cleanup also rechecks at execution.

The known catalog operations are temporary files, recycle bin, Windows Update download cache, component store, browser caches and disposable installer staging cleanup. Retained imported versions are recognized by their catalog identity and exact body. This is not arbitrary-script policing or a blanket command restriction. Other authorized diagnostics and repairs remain available. A current explicit **Allow cleanup** action clears this device's Stop with an optimistic revision check; stale clears are refused. The feature does not automatically create a Stop from a hardware finding.

The instruction does not cancel an already delivered command or settle unknown history. No queued or historical operation is replayed, no attempt/cap is reset, and no hardware notice grants device execution.

## Release and rollback

This is source preparation until the release lead qualifies and applies it. Deploy the compatible Safeharbor receiver/migration first, then the exact reviewed additive `2026-11-04_westy_hardware_outcomes.sql` migration and Milepost source. The migration adds four empty tables and two finding-immutability/retention triggers. It creates no contact, Stop, finding, endpoint job or email.

Keep all contacts, Stop instructions, issues, evidence, frozen events and receipts on source rollback; there is no destructive down migration. A rollback to older code without the Stop seam must keep affected cleanup routes disabled under release custody. Do not reactivate cleanup under a runtime that cannot enforce the recorded instruction. Production application and the pilot's explicit Stop/outcome recording belong to the release lead; this worker does not merge or deploy.

## Validation

`portal/tests/westy_hardware_test.php` runs real producer/resolver/Stop functions with synthetic SQLite data. `MP_HARDWARE_MYSQL=YES` runs the exact migration, immutable-trigger checks and queued-before-Stop real-time delivery refusal against an explicitly opted-in disposable MySQL database. CI runs both. Focused existing workflow, job, repair-execution and customer-operation regressions remain required.

Cross-app qualification uses the actual producer/signing helpers, Safeharbor parser/receiver/current-contact consumer, and Milepost receipt/status validators with synthetic data. Container tests run only on Coastline in a unique project under the existing slot and canonical heavy-test lock, with task-owned containers removed afterward. Source, CI and synthetic interoperability are separate from deployed runtime, real provider delivery and customer acceptance.
