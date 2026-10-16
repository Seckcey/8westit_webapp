# October 6 security remediation program

Work is authorized for the reviewed 36 packages / 128 audit IDs. The
[disposition ledger](2026-10-06-ledger.json) preserves every original ID and
records source, merge, deployment and verification separately. An open or
conditional finding is not a fixed finding. Runtime observations are point in
time; an absent seeded account or stopped tunnel does not remove the need to
prevent recurrence.

PR609 removed public operational artifacts and prevents their reintroduction.
The coordinator deployed and verified release `054210ee` on October 7 UTC;
the narrow reversible web-server block remains in place. The ledger records
the source, CI, runtime and recovery evidence for M19-03. [Containment and
recovery](public-operations-containment.md) describes the operational procedure.
There were no database changes or agent updates. The coordinator reviews and
applies all production/shared-state changes.

The [private-cache source candidate](../PRIVATE_AUTH_CACHE.md) has component
evidence and is awaiting full CI and coordinated runtime isolation/deployment.
Next comes isolated PHP identities, then tenant-bound alert intake and
browser/companion authority. Key
rotation follows isolation; endpoint token/password rotation follows protected
installation and compatible device upgrades. Consumer compatibility precedes
issuer changes. Preserve explicit agent holds and unknown in-flight work.

The existing endpoint worker retains terminal, desktop, queue, native/runtime,
installer and protected migration ownership. Handoffs must name exact files
and hunks before overlapping edits. All container tests run in isolated
Coastline task projects after acquiring the actual agreed test lock; none run
on the Windows desktop. The release owner verifies backups, rollback, exact
source/CI/runtime identity, active jobs and ordinary positive user paths.

Evidence must contain no secrets or customer record contents. Existing customer
records are never deleted or reassigned as cleanup; any lineage correction
needs an exact backed-up plan reviewed by the release owner. Authorized ordinary
commands and browser/desktop work remain available while dangerous effects
retain exact approval, current actor/device/tenant binding, Stop and revocation.
