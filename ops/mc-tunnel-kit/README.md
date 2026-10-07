# Mission Control database tunnel reference

This is an operator reference, outside the portal deployment tree. Do not copy
this directory into a DocumentRoot or publish it as a download. The former
July 2026 as-built record remains in Git history; it is not a current runbook.
The coordinator's October 6, 2026 Pacific read-only check found no listener on
Coastline TCP 13306. That observation does not establish service ownership,
firewall policy, or permission to restart the retired integration.

The accompanying unit is an **inactive example**, not the live configuration.
It binds IPv4 loopback and requires a previously verified SSH host key.
Provision the known-hosts entry through the release owner's existing trusted
channel before use. Never use trust-on-first-use to send database credentials.
No production service, credential, database grant or network is changed by
moving these source files.

## Preserve the integration boundary

Loopback on a Docker host is not reachable through a container's ordinary
`host-gateway` address. Do not install this example over an existing service and
assume its container clients will keep working. If an authorized Mission
Control owner needs the integration again, review one of these designs in its
own repository and release process:

- Put the tunnel and its sole client in the same private network namespace, so
  the loopback listener serves that client without opening a host listener.
- Bind an explicitly selected private container bridge address, with verified
  host firewall rules permitting only the intended client and denying every
  other interface/source. Never substitute `0.0.0.0` or `::`.

Either design needs an identified application owner, a verified SSH host key,
a tunnel-only identity restricted to the approved destination, narrow database
views/grants, credential custody, health checks, and a reviewed rollback.
Neither is applied or certified by this source change. Preserve the existing
read-only integration until that owner reviews its replacement; do not grant
writes or change customer data as a workaround.

For removal of the formerly public routes and the exact reversible Apache
containment, see [the containment runbook](../../docs/security-remediation/public-operations-containment.md).
