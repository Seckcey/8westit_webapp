# Hardware upgrade outcomes

Westy can record `needs_hardware_upgrade` on the existing Safeharbor ticket, with measured evidence and practical conditional upgrade options. The original problem remains unresolved. Hardware findings do not close a ticket, reassign its technician, grant automation ownership, start an endpoint job, purchase a part, or install anything. Safeharbor owns the durable notice and mail-provider outcome.

## Evidence and classification

The normal diagnostic completion path calls `mp_hw_session_conclusion()` before saving its final report. It recognizes measured results from the reviewed storage, memory and physical-disk diagnostics, including supported compiled CIM pipelines. This recognition does not restrict other authorized troubleshooting commands.

An actual `Win32_DiskDrive.Status` of `Pred Fail` can establish an automatic hardware-failure finding. Another objective case is a completed `Win32_Processor` measurement in which every reported physical processor has `DataWidth=32`, while this Windows device has an existing explicit, unheld update selection matching the enabled Milepost release target of 1.21.1 or newer. The native MSI enforces an x64 build and `VersionNT64`; the evidence retains that selected requirement. Westy recommends assessing a replacement if the selected release is required. `AddressWidth=32` alone may indicate a 32-bit OS on a 64-bit CPU and never establishes this hardware limit. Clearing or holding the selected update removes this automatic conclusion.

The normal diagnostic/repair conclusion can also create a storage-capacity issue without a manual classification. It requires the original C: capacity alert's stored comparison and threshold, a completed receipt-bound numeric capacity check, the same workflow's successful delivered Windows Temp-only repair with its matching immutable approval identity, a terminal `not_healed` result, and fresh monitoring still breaching the original target. At least two unhealthy post-repair observations must span 60 seconds inside the latest 120-second window. The finding binds the actual repair output/script digests, execution generation, approval, target and observations. It recommends assessing larger storage if required data must remain and explicitly leaves other remediation and compatibility unassessed. This records metadata only; it creates no new cleanup, diagnostic or replay.

Generic errors, one high utilization sample, a full disk, model-written prose and fabricated output from an unrelated command cannot establish an upgrade need. Existing telemetry cannot prove all storage remediation exhausted, maximum supported RAM, or every manufacturer/workload limit. There is no current memory-repair recipe or measured workload RAM minimum, so memory-capacity necessity remains an explicit owner/technician assessment with numeric facts. Subsequent automatic measurements preserve that actual saved basis; they do not claim predictive disk failure. Other authorized diagnostics remain available.

An owner or technician can record an evidenced storage, memory, component-failure or unsupported-hardware decision at **Computer → Device details → Advanced device details → Device email and hardware outcome** in Workspace, or **Computer → System → Device email and hardware outcome** in the classic layout. Select the existing original ticket and a successful completed check from that computer. Capacity assessments require actual numeric capacity facts. Other explicit technician assessments retain the completed source-result digest and the recorded reason. A storage owner may select an upgrade while retaining required data; a limited temporary-file scan does not prove that all other storage remediation is impossible.

Every source job must have a delivered, non-refused immutable `repair_executions` receipt for the exact tenant, device, current customer and client, with the exact script hash. A join to the device's current owner alone is insufficient. The evidence digest includes that execution generation, source-script and result hashes, measured facts, current device/workflow binding, and the decision snapshot. Raw command output is not transmitted to Safeharbor.

Options describe checking the actual storage interface, memory support, serviceability, supported capacity and backup/migration requirements. They do not assert a compatible SKU, a price, a purchase or an installation. A separate volume is not assumed to expand the system drive.

## Stable decisions and durable delivery

An issue is stable for one workflow and constraint. A deliberate change to the preferred upgrade plan or its decision basis advances its contiguous decision revision after the prior plan has an accepted ticket receipt. A changed explanation, timestamp or measurement digest can retain a separate immutable finding without creating a new notice decision. Safeharbor deduplicates ticket notes and notices by workflow/device binding/issue/revision.

Evidence first commits as `prepared`, including when the receiver is unavailable. Before its first mutation, delivery reads the current original ticket and commits the exact event UUID, expected version, timestamp and raw body as `pending` in a separate transaction. Only then is that body submitted. Lost receipts retry the same bytes. Expired events use `hardware_status` to reconcile the original immutable acceptance; an unknown result is never rewritten as a fresh submission. Exhausted or unconfirmed expired delivery becomes `needs_operator` while retaining all original evidence.

A precise receiver `version_conflict`, followed by same-scope `hardware_finding_not_found` and fresh v1 ownership status, proves that event was refused before insertion. Recovery appends a new delivery event with only a fresh event UUID, expected version and occurrence time; all finding facts and the refused event remain immutable. Transport errors and scope/authentication failures never authorize this recovery. Exceptions commit bounded attempt accounting. Ten failed submission or status attempts require operator reconciliation.

Every normal acceptance performs a fresh `hardware_status` read before updating current ownership. Current ticket/status data is stored separately from the immutable acceptance. A failed status read leaves delivery accepted with a separate pending status reconciliation, without a new submission. Routine workflow reconciliation refreshes that current status so the original automatic queue item can finish `needs_human` instead of retaining stale `working` ownership.

Hardware delivery uses its own ledger, leaving the v1/v2 workflow `pending_payload`, approvals, grants, caps and execution history intact. The cron reconciles recorded hardware metadata before its active-queue early return and independently of AI-start permissions. An original workflow with a hardware outcome cannot be marked repaired by ordinary report/recovery reconciliation. Historical acceptance is not current ownership authority.

The exact shared wire contract is [westy-workflow-hardware-v3.json](contracts/westy-workflow-hardware-v3.json). Its canonical SHA-256 is `0d00d6707c97f14273129555385e3d7d613c07c8fea1513af01801b2b4d3dc3f`. Schema 3 adds `hardware_outcome` and `hardware_status` to the existing signed endpoint; schema 1 and 2 retain their contracts.

## Explicit current device email

The device email is a staff-designated relationship with an opaque stable reference and a monotonic revision. Clearing the field removes the designation. No address is inferred from a hostname, Windows/AzureAD user, directory, billing contact, staff member, ticket requester, pairing, or another computer. The feature never seeds a pilot recipient.

Immediately before submission, Safeharbor calls the fixed `https://support.8westit.com/api/svc/westy_hardware_contact.php` resolver. The signed flat request and signed 30-second response use the existing workflow key with dedicated request/response contexts. The endpoint performs a read-only transaction and proves the exact current active tenant/customer/client/device/enrollment/workflow/ticket/finding/decision lineage. It echoes the caller's random request key. A superseded decision, changed binding or old device assignment returns `stale`; a current missing or explicitly cleared relation returns `absent`. Missing storage or a read failure is unavailable, never inferred absence. Neither state selects a fallback address.

The Milepost screen reports ticket-handoff status. Provider acceptance, uncertain submission, delivery failure and actual email outcomes remain Safeharbor evidence.

## Explicit cleanup Stop

**Stop cleanup on this computer** records a specific owner instruction, separately from hardware classification and contact designation. Missing instructions mean Allow. It is bound to the exact tenant, device enrollment, client and customer and survives later tickets. The current Stop is included in diagnostic context; known cleanup is checked at admission and again at polling, guarded execution and real-time delivery. Customer temporary cleanup also rechecks at execution.

The known catalog operations are temporary files, recycle bin, Windows Update download cache, component store, browser caches and disposable installer staging cleanup. Retained imported versions are recognized by their catalog identity and exact body. This is not arbitrary-script policing or a blanket command restriction. Other authorized diagnostics and repairs remain available. A current explicit **Allow cleanup** action clears this device's Stop with an optimistic revision check; stale clears are refused. The feature does not automatically create a Stop from a hardware finding.

Known-body classification treats LF, CRLF and lone CR line endings as equivalent, including retained historical catalog bodies. Original wire bytes, script hashes, approvals and history are preserved. Ordinary native/Companion task mint checks the existing plain command; native claim rechecks its immutable original-command SHA-256 against known current and retained catalog bodies before consuming the task JSON. The already decoded canonical command provides the same exact-body check for mixed newline encodings before transmission. No arbitrary-script parser or blanket command guard is added. Source tests cover known cleanup queued before Stop through the actual native dispatcher, unchanged wire fingerprints, unrelated commands and explicit Allow. The pilot's deployed runtime and saved Stop still require release-owner verification.

The instruction does not cancel an already delivered command or settle unknown history. No queued or historical operation is replayed, no attempt/cap is reset, and no hardware notice grants device execution.

## Release and rollback

This is source preparation until the release lead qualifies and applies it. Deploy the compatible Safeharbor receiver/migration first, then the exact reviewed additive `2026-11-04_westy_hardware_outcomes.sql` migration and Milepost source. The migration adds five empty tables and four finding/delivery immutability and retention triggers. It creates no contact, Stop, finding, endpoint job or email.

Keep all contacts, Stop instructions, issues, evidence, frozen events and receipts on source rollback; there is no destructive down migration. A rollback to older code without the Stop seam must keep affected cleanup routes disabled under release custody. Do not reactivate cleanup under a runtime that cannot enforce the recorded instruction. Production application and the pilot's explicit Stop/outcome recording belong to the release lead; this worker does not merge or deploy.

## Validation

`portal/tests/westy_hardware_test.php` runs real producer/resolver/Stop functions with synthetic SQLite data. `MP_HARDWARE_MYSQL=YES` runs the exact migration, immutable-trigger checks and queued-before-Stop real-time delivery refusal against an explicitly opted-in disposable MySQL database. CI runs both. Focused existing workflow, job, repair-execution and customer-operation regressions remain required.

`westy_alert_queue_mysql_test.php` exercises automatic capacity classification through the existing approved repair and actual queue conclusion. `endpoint_terminal_mysql_test.php` exercises ordinary native JSON dispatch with known cleanup queued before the device Stop, plus unrelated-command and explicit Allow behavior.

Cross-app qualification uses the actual producer/signing helpers, Safeharbor parser/receiver/current-contact consumer, and Milepost receipt/status validators with synthetic data. Container tests run only on Coastline in a unique project under the existing slot and canonical heavy-test lock, with task-owned containers removed afterward. Source, CI and synthetic interoperability are separate from deployed runtime, real provider delivery and customer acceptance.
