# Phase 6.1d — Bitdefender Security Gateway reader

## Outcome

Milepost contains a default-off, internal, read-only view over normalized endpoint-security evidence
from the separate 8 West Security Gateway. No Bitdefender credential, raw GravityZone response, or
provider mutation enters Milepost.

The reader source shipped to production on 2026-08-31, but the integration remains disabled and
tenant-dark. This release is not a live provider connection, proof of endpoint monitoring, or
authorization to activate the feature.

## Production source release

- Source: [PR #434](https://github.com/Seckcey/8westit_webapp/pull/434), merged as
  `794ad3cc438382cc3772f69e86cc9735f3317a04`.
- PR CI: [33461152877](https://github.com/Seckcey/8westit_webapp/actions/runs/33461152877);
  main push CI: [33461561679](https://github.com/Seckcey/8westit_webapp/actions/runs/33461561679).
- Protected release: read-only audit
  [33462062488](https://github.com/Seckcey/8westit_webapp/actions/runs/33462062488), deployment
  [33462135355](https://github.com/Seckcey/8westit_webapp/actions/runs/33462135355), and zero-delta
  post-deploy audit [33462203389](https://github.com/Seckcey/8westit_webapp/actions/runs/33462203389)
  all passed.
- No database migration or provider call ran. The protected workflow preserved `config.php`, so the
  new strict default-off gate remains closed and the Security navigation is not shown.

## Ownership

| System | Owns |
|---|---|
| Bitdefender GravityZone and MDR Portal | BEST deployment, security policy, licensing, telemetry, investigations, SOC workflow, containment and response |
| 8 West Security Gateway | Provider credentials and IDs, GravityZone parsing, synchronization, normalized endpoint/incident/usage evidence, replay-safe internal API |
| Milepost | Internal technician presentation of normalized, read-only provider evidence alongside its existing device telemetry |
| 8 West ID / Mission Control | Customer entitlement, price, subscription, billing quantity and customer-facing summaries |
| Safeharbor | Technician ticket workflow |

## Implemented contract

- Literal-true `security_gateway.enabled` release switch; missing, malformed, or false means off.
- An empty tenant allowlist means no request, even if the switch is on.
- Absolute HTTPS origin only, with redirects refused and TLS verification required.
- Dedicated HMAC key ID and 32–256 byte server-only secret.
- Gateway-compatible timestamp, one-use nonce, body digest and HMAC-SHA256 canonical request.
- Closed read route set: tenant `summary`, `endpoints`, and the library contract for `incidents`.
- One MiB response ceiling, bounded timeout, depth-bounded JSON decoding and strict response shapes.
- Exact tenant and provider binding on every normalized record.
- Provider company IDs and endpoint IDs are validated but removed before the presentation model.
- Mock evidence remains visibly marked as test data.
- Missing, stale, unavailable and never-synchronized components remain distinct.
- The page contains no POST handler or provider/endpoint action.

## Honest display limits

`agent_current` means BEST is installed and GravityZone did not report the product as outdated. It does
not prove that every security module, EDR sensor, Advanced Threat Security policy or MDR monitoring path
is enabled. MDR service activation also does not prove every endpoint is monitored. The incidents
component remains unavailable until the Security Gateway has a sandbox-verified incidents contract.

Milepost links a provider endpoint to a device only when the Security Gateway supplies an explicit
`milepost_agent_id`. This slice does not guess by hostname or FQDN.

## Activation gates

All remain open after the default-off production source release:

1. Confirm current Security Gateway code and contract against the approved GravityZone tenant without
   placing credentials in source, chat, logs, tickets or databases.
2. Provision a dedicated Security Gateway database and least-privilege runtime identities.
3. Install one Security Gateway HMAC credential for Milepost with only the `read` scope.
4. Deploy one non-production gateway replica and run its additive migrations under a dedicated
   migration identity.
5. Provision the exact GravityZone company disabled, validate it, activate it and run one bounded sync.
6. Reconcile company, license, endpoint and usage results with GravityZone Control Center.
7. Configure Milepost's ignored server `config.php` with the gateway origin, key ID, protected secret
   and exactly one canary tenant slug.
8. Enable the Milepost switch for that canary only and verify signed-in technician presentation,
   unavailable/stale behavior, mock labeling and tenant isolation.
9. Obtain separate authorization for production activation and wider tenant allowlisting.

The production source release did not configure a credential, call the provider, deploy the separate
gateway, migrate a database, allowlist a tenant, or activate the page.
