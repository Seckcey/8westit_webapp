# Reviewed laptop assignment and historical cessation continuity

Frankie confirmed that `8WV-FRANKIE` was the laptop intended for Mike Tricker. On October 3,
2026 at 04:43:29 UTC, the integration owner corrected tenant 1 / agent 4 from client 2
(8 West Ventures, LLC) to client 12 (Mike Tricker), using the unchanged canonical
`mp_native_save_metadata` function under the production deployment mutex and a guarded transaction.
Operator SHA-256: `1d90a5f45276296afe767105ba900165ae34416b6ebe75206f02e791298968f3`.

The transaction changed only `client_id`, preserved UID, credential, display name and nine groups
of history/policy rows, and inserted audit 179962 with action `customer_device_assignment_corrected`.
The private before/committed receipt is retained at
`/srv/8west/backups/customer-enrollment-correction-20261003-agent4`.
No enrollment receipt or job result was manufactured. Agent 2 (the desktop) was not changed.
The coordinator verified the current customer projection and a fresh check-in, and Frankie confirmed
that the laptop appears in Mike Tricker's Devices view. This is device visibility acceptance;
new installer acceptance and customer-approved repair acceptance remain separate.

The four old PowerShell jobs 426, 432, 438 and 1497 retain their unknown results and their existing
reviewed cessation receipts. They are not considered stopped merely because they expired. The
original authenticated diagnostic evidence, boot continuity and original receipt fingerprints were
validated before the move. The exact old isolation job 357 also remained untouched, with current
isolation off and reviewed cessation/boot evidence. All active or unresolved current execution
would have refused the correction. No newly effective automation policy was admitted.

The existing historical receipt reader also pinned the current client to the original client 2.
The authorized move therefore made those old cessation facts unreadable to new job admission,
leaving new repairs safely blocked. The narrow follow-up recognizes an existing receipt only when
all original evidence still matches and the separate continuity resource matches:

- The original tenant, agent and source client, plus the exact current destination and customer UUID.
- The unchanged stable agent UID digest, exact assignment audit ID, timestamp, action and detail.
- A receipt recorded no later than the correction, with no later enrollment, token reset, archive or
  recorded correction event for that device.

The original reconciliation manifest, fingerprint material, jobs, receipts, workflow history and
write-time original-owner checks are unchanged. Only the read of an existing historical cessation
receipt can use this reviewed continuity. A later actual result supersedes its unknown-result fact;
altered evidence, a current unsettled execution, a different destination or changed identity refuses.

This does not infer a complete history of unlogged metadata moves away and back. The exact reviewed
audit, current destination/identity and original cessation evidence are the boundary. It grants no
command permission: new work still needs current-customer authorization and its own immutable
execution receipt; old-customer receipts remain undeliverable. The customer diagnostic/repair
feature is a separate release and is not made ready by this correction alone.

The actual MySQL repair suite covers these continuity refusals, immutable history, current-owner
fencing and old-customer claim refusal. This follow-up was deployed as `9e868e80` at
05:36:43 UTC. The [release record](CUSTOMER_REINSTALL_CORRECTION_2026_10_03.md) contains exact
source, CI, deployment, rollback and production verification evidence, including unchanged
historical receipt bytes and continued Mike Tricker device reporting.
