# Phase 6.1d — Bitdefender Security Gateway reader

## Outcome

Milepost contains a default-off, internal, read-only view over normalized endpoint-security evidence
from the separate 8 West Security Gateway. No Bitdefender credential, raw GravityZone response, or
provider mutation enters Milepost.

The reader source shipped to production on 2026-08-31. On 2026-09-01 the production config was
activated for exactly the `8west` tenant and connected to the live Security Gateway customer
**8 West IT**. The gateway and Milepost reader both completed a live read-only sync with a
zero-device baseline. This proves the canary connection, not endpoint enrollment or MDR monitoring.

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
  new strict default-off gate remained closed at source-release time.

## Production canary activation

- Activated: 2026-09-01, tenant allowlist exactly `['8west']`.
- Gateway source/image: `12f1685b02464da4191523b9e90279339ccff252` from the separate
  `8_west_it_security` repository.
- Reader identity: `milepost-reader-v1`, with gateway scope `read` only.
- Provider evidence: `source_mode=live`, Customer **8 West IT**, active monthly Endpoint Security,
  endpoint and usage components complete, incidents unavailable, zero endpoints.
- The production Milepost reader successfully fetched and normalized both `summary` and `endpoints`
  through the public tenant route. The provider key never entered Milepost.
- The original ignored production config is retained at
  `/srv/8west/apps/milepost/config-backups/20260901T174757Z-bitdefender-security-gateway-config.php`.
- Public unauthenticated access still redirects to login. Signed-in admin visual acceptance passed
  on 2026-09-01: the live page showed the zero-device baseline, Current endpoint and license-usage
  components, Unavailable MDR incidents, no mutation controls, and zero browser-console errors.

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

## Remaining rollout gates

The gateway deployment, protected credentials, dedicated database, exact-company validation, first
sync, reader configuration, and one-tenant activation gates are closed. The remaining gates are:

1. Enroll the first endpoint, then reconcile GravityZone and Milepost endpoint counts and BEST state.
2. Verify EDR/ATS policy and EDR Sensor deployment before describing any endpoint as EDR-monitored.
3. Complete MDR Portal contacts, preapproved actions, notifications, and per-endpoint monitoring proof
   before describing the tenant as monitored by MDR.
4. Add recurring entitlement revalidation and operational alerting.
5. Obtain separate authorization before adding another tenant, billing by device, incident ingestion,
   Event Push, or any endpoint response action.
