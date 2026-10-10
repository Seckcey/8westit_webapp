# Westy launch evidence after a slow review

The launch path originally required its window inventory to remain younger than
15 seconds after independent review finished. An ordinary review could consume
that interval and reject an otherwise authorized launch. This is a demonstrated
source defect; it is not an explanation for every reported browser or typing
failure on installed Full 1.26.16.

Source `46f2fff444be5afc8da94a7dc649c3ccde166749` preserves the inventory and
timestamp that the review actually started against. The native Companion then
captures a distinct current inventory before its one-use launch claim and
resolves the executable from that fresh same-session evidence. It does not
retime old observations, extend action deadlines or change the wire contract.
Saved Deny, task identity, Stop, exact arguments and no replay remain effective.
The native launch is awaited without blocking the UI or takeover path.

The correction requires both the Milepost backend and a newly signed native
package. An older native build still rejects aged launch evidence. No deployment,
new installer or successful laptop launch is established by these source commits.
Installed Full 1.26.16 remains the separate frozen source `5ee83951`.

Focused validation passed 348 portable native assertions, PHP contract checks,
and a disposable real non-PATH process launch with literal arguments and Stop
during capture. The process fixture did not operate the user's foreground,
keyboard or mouse. Build and lint checks passed. These checks do not prove
physical input release or reliable Notepad text delivery.

The first attempted real MySQL suite failed at a pre-existing delayed-review
assertion before the new launch case. Its sampled clock values were not retained,
so the original failure remains unclassified. Follow-up `bf1f16f824a257791da6f392c068be8f25839ff8`
demonstrates the old equality defect using the exact old functions, a real clock
second boundary and the original 16-second wait. The corrected fixture bounds
review time between caller entry and provider entry, measures at least 16 seconds
of actual delay, rejects retimed evidence and prints all timing samples on failure.
The original wait, observation bindings, stale-evidence and expiry assertions
remain.

Hosted run `38025240304` passed that earlier assertion, then exposed a separate
fixture omission: its new 18-second launch review supplied no native presence
updates, so the unchanged 15-second presence guard correctly returned
`desktop_unavailable`. Follow-up `d5379d43` retains the real 18-second delay and
original aged inventory, then calls the real native connection operation during
the reviewer callback. The isolated before/after reproduction retained identical
inventory and live task state; only fresh presence removed that refusal. Stale
presence still refuses. This is fixture evidence, not a full database pass.
Hosted Windows launch run `38025240262` passed the original source candidate.
The corrected head `e6bb46b8` subsequently passed hosted database/repository run
`38025831806` and Windows launch run `38025831823`. These results apply to that
reviewed source head; they do not establish installation or laptop acceptance.

The separate fixed backend repairs were deployed on October 9: Milepost
`f7522b44` through run `38027103894`, and Safeharbor `9d1c23c2` through its existing
receiver. Both application routes returned HTTP 200 and Safeharbor reporting
was restored with its original delivery evidence. Those deployed repairs do
not include this pending launch-freshness change or a new native package.

PR #679 also contains the separately reviewed control-bar corrections described
in [the Companion launch guide](WESTY_COMPANION_LAUNCH.md#control-placement-and-launch-follow-up).
It merged as `7409b31f517e4576fc87ad18003851ce4a36135a`, from reviewed head
`ef0d48abad33bfa0e50bcbaafc95630468ed0347`. That head passed Windows launch run
`38027854676`, database and repository run `38027854692`, and mobile run
`38027854674`. The separate [native text insertion repair](WESTY_NATIVE_TEXT_INSERTION_2026_10_10.md)
has since passed an owned three-step laptop diagnostic; installed-product
acceptance remains pending.
MAIN retains documentation, normal integration and the single private release.
The accepted backup, held security work and uncertain historical executions are unchanged.

## One-file backend delivery

The manual **Launch Freshness Fixed Backend Deployment** workflow
(`.github/workflows/deploy-launch-freshness-backend.yml`) carries only
`portal/lib/desktop_control_v2.php`. Its fixed forward pair is the deployed
`f7522b44a2d4380238400b6f8cff63af64a6c168` to
`4f0cab0f7f6a20ddc3470bb9924e4c2d7527d537`. The latter is a one-file child of
the live base, with the exact PHP bytes reviewed and merged in PR #679.
This keeps ten other deployable paths in current main outside this delivery.

Both forward and rollback packets contain one changed file, no deletions and
450 baseline entries. Rollback restores `4f0cab0f` to `f7522b44`, preserving the
already deployed manual-admin repair. The existing receiver, configuration,
release lock and recovery procedure remain unchanged. No schema migration or
native installer is included.

Run the workflow on current main with `expected_main_sha` set to that exact
commit, `direction: forward` and `mode: audit` first. The controller verifies the
exact PR #679 head and merge, matching backend bytes, successful product-merge
push CI and Windows launch runs, and successful current-controller push CI.
Pending or failed newer runs do not qualify. Both jobs revalidate those facts;
the delivery job also uses the existing production environment and deployment
confirmation. Artifacts are built and transferred within the same workflow run.

The workflow token explicitly needs read access to contents, Actions and pull
requests for these evidence checks. Audit `38031493221` stopped with HTTP 403
while reading PR #679, before artifact delivery or any production operation.
The permission correction grants only the missing pull-request read scope;
all source pins, CI checks and receiver controls remain unchanged. A successful
audit with the corrected hosted token is still required before deployment.

After a successful audit, the release owner checks live activity and ownership
again before using `mode: deploy` and the existing confirmation
`DEPLOY MILEPOST PRODUCTION`. Verify the receiver's recorded target, live PHP
hash and application route afterward. An inverse delivery uses `direction:
rollback`, first audited against the actual `4f0cab0f` baseline. The workflow's
default remains a read-only audit; integration of the controller is not evidence
that either direction has run.

The server correction and the new native launch implementation are both needed
for the complete behavior. This delivery does not change signing authorization,
installed Full 1.26.16, laptop acceptance or unresolved execution history.
