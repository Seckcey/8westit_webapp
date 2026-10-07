# October 6 security remediation program

Work is authorized for the reviewed 36 packages / 128 audit IDs. The
[disposition ledger](2026-10-06-ledger.json) preserves every original ID and
records source, merge, deployment and verification separately. An open or
conditional finding is not a fixed finding. Runtime observations are point in
time; an absent seeded account or stopped tunnel does not remove the need to
prevent recurrence.

The first release candidate removes public operational artifacts and prevents
their reintroduction. [Containment and recovery](public-operations-containment.md)
includes a narrow reversible web-server block. It does not require app downtime,
database changes or an agent update. The coordinator reviews and applies all
production/shared-state changes; this branch is source and test preparation.

Next comes isolated PHP identities and private validated JWKS/revocation cache
roots, then tenant-bound alert intake and browser/companion authority. Key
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
