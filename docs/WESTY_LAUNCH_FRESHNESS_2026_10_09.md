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

The separate control-bar placement, connection-renewal and typing investigations
retain their own claims and evidence. They are not included in this source slice.
MAIN retains documentation, normal integration and the single private release.
The accepted backup, held security work and uncertain historical executions are
unchanged.
