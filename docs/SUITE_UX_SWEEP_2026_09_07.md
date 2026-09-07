# 8 West IT 365: first-MSP UX and workflow sweep

Date: 2026-09-07. Release tracking is below; branch validation is not live acceptance.

## Scope and findings

The review covered the seven product applications available in this workspace, their shared
8 West ID entry, Westy surfaces, navigation, first-client guidance, permission boundaries,
waiting/error states, keyboard interaction and phone layouts. It also implemented the critical
Milepost → Safeharbor → Coastmark service workflow. Each app retains its repository and database.
This is a broad product sweep of the main operator journeys; it is not a claim that every
administrator setting, provider operation or restricted-user combination was exercised live.

| Product | Finding and implemented repair | Evidence |
| --- | --- | --- |
| 8 West ID | Your apps could bounce back to the preferred app. Use the permanent launcher escape; return keyboard focus on Escape; explain who can fix missing app access. | PR 115; real renderer fixture; signed-in launcher at desktop and 390px |
| Milepost | Work queue had no alert-bound troubleshooting entry. Add the exact alert/computer context, honest setup blocker, persistent ticket card, exact-command approval, report-versus-recovery states and revised Westy navigation guidance. | 108 existing diagnostics + 87 workflow and 23 actual driver checks; 36 real-asset browser checks; signed-in Home → Needs attention baseline |
| Safeharbor | The existing alert intake did not provide durable Westy ownership, takeover or verified closure. Add the signed workflow contract, current customer mapping, ownership card, human takeover, closure evidence and billing delivery states. Show Westy ownership in queue/client rows and ticket detail. Correct internal-note guidance when no contact exists and replace client Phase 2 placeholders with truthful app-entry guidance. | PRs 112, 114 and 116; database ownership/replay tests; 15 actual row-renderer checks and real PHP/JS desktop/390px browser checks; signed-in client → ticket → queue |
| Coastmark | Imported time drafts showed edit/delete actions that the backend refuses. Remove those controls, show closed-ticket evidence and precise billing blockers; enforce receipt-backed approval and separate policy-controlled posting and delivery. Phone invoice cards expose quantity/rate/amount and expandable calculation details. | PRs 77, 79 and 80; 437 tests with real PostgreSQL isolation; synthetic import → closure → policy preview → post once → send once; actual 390/1440 light/dark line review and details; signed-in Overview → invoice review baseline |
| Logbook | Empty customer state lacked useful next steps and closing navigation could strand keyboard focus. Add role-aware customer/import guidance and restore focus. | PR 95; actual Blade/assets fixture; signed-in Dashboard → Customers at desktop and 390px |
| Cloudline | Empty workspace/client states needed an owner/support action; mobile navigation focus was incomplete. Add role-aware next steps, controlled menu focus and Escape recovery. | PR 218; 14 tests/64 assertions; real Laravel fixture; signed-in Overview → Clients at desktop and 390px |
| Control Panel | A delayed Westy answer could arrive after the operator changed servers; duplicate submissions and retry drafts were unclear. Bind responses to the selected server, clear old context, prevent duplicate sends and restore failed questions. | PR 45; 27 JS checks and Linux CI; signed-in Overview → Applications at desktop and 390px |

Cloudline currently has no active Westy chat widget. The Control Panel Westy remains an adviser.
The executing diagnostic workflow belongs to Milepost; a chat response is never a command receipt.

The final source-copy pass also checked visible templates for unfinished-phase placeholders.
Safeharbor's client overview now uses truthful unavailable summaries and existing app-entry
links. Milepost's advanced automation/script safety-review surfaces still use historical release
phase terminology in their approval explanations. Those existing approval states are preserved;
they are not evidence that the new Westy workflow is activated. A later copy refinement should
map them to plain-English review states without changing the underlying approval contract.

## UX acceptance evidence

Local screenshots and JSON evidence are in the operator artifact directory
`D:/projects/_codex_closeout/suite-ux-20260907/`. The Milepost browser regression script
is committed as `portal/tests/westy_workflow_browser_test.mjs` and runs actual page markup,
JavaScript and CSS with isolated identities and synthetic API replies. It verifies exact alert,
device, CSRF, command hash and one approval; denial; unsafe markup escaping; ticket URL trust;
customer-role refusal; takeover; recovery waiting; terminal polling; and 1440px/390px overflow.

The signed-in baseline used an existing authorized suite session and ordinary product navigation.
No passwords, session stores, provider consent, live command, customer ticket change, invoice
approval, payment or email was used for that baseline. Synthetic invoice approval occurred only
on the disposable localhost fixture with a non-delivering mailer. Captured live screenshots can
reflect Windows compositor scaling; DOM viewport measurements and actual controls were checked.

## Workflow acceptance and migration to the suite

The [Westy workflow guide](WESTY_MSP_WORKFLOW.md) defines the API, approval, ownership,
verification, retry and customer-by-customer activation boundaries. This is implemented
service-to-service API work, not a new central gateway with shared authority.
The [first-MSP operator runbook](FIRST_MSP_PILOT_RUNBOOK_2026_09_07.md) supplies the
named pilot decisions, customer demonstration, acceptance receipts and containment steps.

For the first MSP, use the following acceptance sequence and save one evidence receipt for each:

1. Name the pilot MSP, customer and Windows computer; confirm the MSP owner and a restricted
   technician can sign in and only see their own workspace. Check the preferred-app escape.
2. Create or reconcile the customer's permanent suite identity once; confirm it maps to the same
   customer in Milepost, Safeharbor and Coastmark. Resolve ambiguous imports before enabling work.
3. Enroll the named computer and observe its real capabilities, online state and monitoring.
   Keep existing support tools available during the pilot and document how to stop Westy.
4. Enable only the named tenant/customer and exact alert rules with an active staff sponsor.
   Approve the current assistant revision, inspect the reviewed diagnostic catalog and install
   the separately controlled worker only after the reviewed schema and API keys are ready.
5. Follow one alert through one ticket, Westy ownership, a reviewed check, denied change,
   explicitly approved change, agent result and fresh monitoring recovery. Separately prove
   escalation and human takeover; a command already sent can finish after takeover.
6. Review actual approved technician time and the customer's agreement. Confirm the draft explains
   the charge, shows its source tickets and posts once under a human approval or the separately
   approved posting policy. Send only to the specifically agreed recipient using the independent
   sending approval/policy; preserve provider outcome and invoice ID. Missing approved time is a
   review hold; Westy elapsed-time charges and fixed repair fees are not implemented.
7. Verify the restricted user cannot cross clients, approve beyond their role, access protected
   documentation or alter posted financial records. Complete phone and keyboard acceptance.
8. Agree support ownership, service hours, commercial terms, data import/export and rollback
   procedures with the MSP before widening the rollout. Expand one customer/rule at a time
   after reviewing missed alerts, escalations, duplicate suppression and billing exceptions.

## Release tracking

- ID: https://github.com/Seckcey/8_west_id/pull/115
- Logbook: https://github.com/Seckcey/8_west_logbook/pull/95
- Cloudline: https://github.com/Seckcey/8_west_cloudline/pull/218
- Control Panel: https://github.com/Seckcey/8_west_control_panel/pull/45
- Safeharbor: https://github.com/Seckcey/8_west_helpdesk/pull/112
- Safeharbor queue ownership: https://github.com/Seckcey/8_west_helpdesk/pull/114
- Safeharbor client guidance: https://github.com/Seckcey/8_west_helpdesk/pull/116
- Coastmark: https://github.com/Seckcey/coastmark/pull/77
- Coastmark protected posting policy: https://github.com/Seckcey/coastmark/pull/79
- Coastmark phone invoice review: https://github.com/Seckcey/coastmark/pull/80
- Milepost: https://github.com/Seckcey/8westit_webapp/pull/466

Current completed application releases are ID `bb01ea7af8b8b17061014a8a839fdd32e237204f`,
Logbook `68c10e52b4e2c240f1182ffa53fdb69b619b1cbb`, Cloudline
`4ee28409a6efcf1852c3816136e3daccee51248d`, and Safeharbor
`70cb283f922ea6ab82c8f6f52fdcb97ac4a9f49e`. Each passed its exact release CI
and signed-in desktop/390px acceptance. Safeharbor's new workflow gates remain off.
Their default branches contain separate release documentation with exact receipts.

Control Panel candidate `5222a801b52397c6b3eadef82c8235c2e4ad57e4` is merged
and its sealed image is published; its repository requires a direct instruction naming
Milepost EC2 production before deployment. Coastmark workflow application
`82ccd14e97971a6350e22906c1968d4f4f31c289` is merged with exact-main
`34112403859` quality and PostgreSQL CI passed (437 tests, 2,834 PostgreSQL
assertions with no skips); its production release requires both reviewed
billing migrations before the new source can be installed. Its independently
verified image is retained as intermediate evidence. The phone repair is
merged as `0e73d195f78ec15f170bc6288a05c5995d5407c2`; its exact-main CI
and final image verification are recorded in Coastmark's reviewed release packet.
The [Milepost release packet](MILEPOST_WESTY_RELEASE_PACKET_2026_09_07.md)
links the exact remaining migration/activation plans. Milepost application `a4d075338e3e329ce5a36a23102824aba916ae19` is merged and exact-main CI `34109375756` passed. Protected audit `34110102577` refused its first source release without the workflow migration; production remains `ce25e36c011d4f404171e1dc3f05122f34c73960`. Its reviewed migration/source release is held for approval. The proposed schema/source releases
leave the customer workflow, new schedulers and financial policies off.
The named live pilot, restricted-user acceptance and end-to-end real delivery remain required
before claiming the suite's first unattended MSP incident is complete.
