# Phase 6.1d — Bitdefender Security Gateway reader

Current operational workflow and release boundaries: [Bitdefender operations](BITDEFENDER_OPERATIONS.md). This remains the historical reader acceptance; packages, customer mapping and deliberate installation were accepted in later releases.

## Outcome

Milepost contains a default-off, internal, read-only view over normalized endpoint-security evidence
from the separate 8 West Security Gateway. No Bitdefender credential, raw GravityZone response, or
provider mutation enters Milepost.

The reader source shipped to production on 2026-08-31. On 2026-09-01 the production config was
activated for exactly the `8west` tenant and connected to the live Security Gateway customer
**8 West IT**. The gateway and Milepost reader first completed a live read-only sync with a
zero-device baseline. A later manual sync recorded the first endpoint, `8WV-FRANKIE`; a direct
read-only provider reconciliation confirmed its online, applied-policy and EDR Sensor evidence.
This proves the one-device canary connection, not automatic synchronization or complete MDR
monitoring evidence.

> **Supersession note (updated 2026-09-05):** This remains the historical record for the deployed
> Phase 6.1d read-only canary. Phase 6.1e (sync health, endpoint detail, action history, and Quick
> Scan) is now **live for tenant `8west`**: merged as `5520895`, shipped in release `e58af58`, gateway
> Phase 2A deployed with migration 003, the scheduler and the Quick Scan gate on for `8west`, and a
> canary scan that reached `succeeded`. The provider key was rotated to a wider-scoped credential on
> 2026-09-05; the 2026-09-02 `403` findings for Policy catalog, Packages, Quarantine, Incidents, and
> Event Push no longer describe the key, only what the code still does not call. See
> [`PHASE_6_1E_BITDEFENDER_PHASE_2A_CORE.md`](PHASE_6_1E_BITDEFENDER_PHASE_2A_CORE.md) for the
> current state and the remaining open items.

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
  endpoint and usage components complete, incidents unavailable, one endpoint.
- Two successful sync runs are recorded, at `2026-09-01T17:46:01Z` and
  `2026-09-01T23:50:08Z`. Both were manual; no recurring scheduler is deployed.
- Direct read-only endpoint detail for `8WV-FRANKIE` reported online state, policy
  **8 West IT - MDR recommended (workstation)** applied, EDR Sensor enabled, BEST
  `8.26.9.664`, current product/signatures, and a provider last-seen time. The current gateway
  snapshot does not yet normalize all of those fields.
- The license read reports MDR service status and event-correlator capability, but endpoint-specific
  MDR enrollment is unset. The endpoint `licensed` flag and used-slot count are both zero despite
  the active service and visible endpoint, so Milepost must present licensing as unresolved rather
  than infer healthy coverage.
- The provider endpoint and Milepost agent are not yet explicitly linked; the gateway reports
  `milepost_linked=false` even though both inventories contain `8WV-FRANKIE`.
- The production Milepost reader successfully fetched and normalized both `summary` and `endpoints`
  through the public tenant route. The provider key never entered Milepost.
- The original ignored production config is retained at
  `/srv/8west/apps/milepost/config-backups/20260901T174757Z-bitdefender-security-gateway-config.php`.
- Public unauthenticated access still redirects to login. Signed-in admin visual acceptance passed
  on 2026-09-01 for the original zero-device baseline: Current endpoint and license-usage
  components, Unavailable MDR incidents, no mutation controls, and zero browser-console errors.
  The later one-device state has read-only API evidence but still needs fresh signed-in visual
  acceptance after the richer Phase 2A reader ships.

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
sync, reader configuration, one-tenant activation, first endpoint enrollment, and direct EDR Sensor
read are closed. The remaining gates are:

1. Add recurring synchronization, distributed overlap protection, retry/backoff and visible health;
   two successful manual runs are not automatic-sync acceptance.
2. Normalize current endpoint detail and explicitly link the provider endpoint to the unique Milepost
   device without guessing from hostname alone.
3. Resolve the contradictory zero endpoint-license/used-slot values before presenting licensing as
   healthy or billing from them.
4. Complete MDR Portal contacts, preapproved actions, notifications, and per-endpoint monitoring proof
   before describing the endpoint as monitored by MDR.
5. Expand the protected provider key before implementing Policies, Packages, Incidents, Quarantine or
   Event Push; current read-only probes for those API families return `403`.
6. Obtain separate authorization before another tenant, live provider action, key change, migration,
   production configuration change, deployment, merge, or billing integration.
