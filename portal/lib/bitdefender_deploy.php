<?php
declare(strict_types=1);
/**
 * Milepost — Phase 2D Bitdefender Endpoint Security Tools deployment (PURE).
 *
 * Milepost owns the deployment ledger (founder ruling, 2026-09-11); the Security Gateway owns
 * the provider credential, the company/package identifiers, the installation link, and the
 * final "is this endpoint really protected" verdict. Nothing in this file talks to a provider,
 * a database, or a session: it is the closed vocabulary and the decision logic that the page,
 * the API endpoint and the tests all share, so there is one definition of each rule.
 *
 * Design doc: docs/PHASE_6_1F_BITDEFENDER_PHASE_2D_DEPLOYMENT.md.
 *
 * Three rules carried from the Phase 2A review and worth restating here, because every function
 * below exists to keep one of them true:
 *  - An installer that exits 0 is not a protected endpoint. Only GravityZone's own evidence
 *    closes a deployment, so no transition reaches `succeeded` from an agent-side state.
 *  - "The provider did not say" is not "no". Unknown protection evidence blocks a deployment
 *    instead of authorizing a reinstall over a working product.
 *  - A refusal is a bounded code, never provider or agent text. Agent output can contain the
 *    private installer URL, so it never becomes part of a stored reason.
 */
require_once __DIR__ . '/capabilities.php';

/** The exact phrase an operator types. Deliberately not the Quick Scan phrase. */
function bd_deploy_confirmation(): string
{
    return 'INSTALL BITDEFENDER';
}

/**
 * The stable idempotency key this deployment presents to the gateway.
 *
 * Stable per deployment on purpose: if an agent's link request is retried after a transport
 * failure, the gateway sees the same request identity rather than a fresh one. It is derived
 * rather than random so it survives without another stored column, and it is not a secret —
 * the ticket is what authenticates the exchange.
 */
function bd_deploy_gateway_idempotency(int $deploymentId): string
{
    return sprintf('bd-deploy-%012d', max(0, $deploymentId));
}

/** The agent capability and job type this slice owns. Never a generic execution surface. */
function bd_deploy_job_type(): string
{
    return 'bitdefender_install';
}

/**
 * Admin-only (founder ruling, 2026-09-11), and only while the separately keyed deploy identity
 * is fully configured. A technician may watch a deployment; only an administrator may start one,
 * because the selected package can uninstall a customer's existing security product.
 */
function bd_deploy_role_allowed(array $user, ?array $rawConfig = null): bool
{
    if (mp_security_gateway_deploy_config($rawConfig) === null) return false;
    return (string)($user['role'] ?? '') === 'admin' && (int)($user['id'] ?? 0) > 0;
}

/**
 * The closed deployment state vocabulary, in lifecycle order.
 *
 * The split between the agent-side states and the provider-side states is the load-bearing part:
 * everything up to `installing`/`reboot_required` is what the endpoint told us, and everything
 * from `awaiting_enrollment` on is what GravityZone told us.
 *
 * @return list<string>
 */
function bd_deploy_states(): array
{
    return [
        'requested',           // an administrator confirmed; nothing has happened yet
        'authorized',          // role, gates, tenant, package and eligibility all re-checked
        'link_acquired',       // the gateway issued a private link (never stored)
        'delivered',           // the agent collected the link through its one-shot ticket
        'downloading',         // the agent is fetching the installer over HTTPS
        'verified',            // Authenticode signature and Bitdefender publisher both proved
        'installing',          // the installer is running silently as SYSTEM
        'reboot_required',     // installed, but the endpoint needs a restart to finish
        'awaiting_enrollment', // installed; GravityZone has not shown the endpoint yet
        'policy_applied',      // GravityZone shows the endpoint with its expected policy
        'edr_active',          // GravityZone shows current BEST, active modules and EDR Sensor
        'succeeded',           // provider-confirmed; the only success state
        'failed',
        'canceled',
        'unknown',             // delivery or outcome genuinely indeterminate; never a success
    ];
}

/** @return list<string> */
function bd_deploy_terminal_states(): array
{
    return ['succeeded', 'failed', 'canceled', 'unknown'];
}

/**
 * The legal transition map. PURE and fail-closed: an unrecognized state on either side is
 * never a legal transition, and a terminal state never moves again.
 *
 * `succeeded` is reachable ONLY from `edr_active`. That is the mechanical expression of the
 * rule that installation success is insufficient — an agent can never drive a deployment to
 * success, because every agent-reported state is on the other side of `awaiting_enrollment`.
 */
function bd_deploy_transition_allowed(string $from, string $to): bool
{
    $states = bd_deploy_states();
    if (!in_array($from, $states, true) || !in_array($to, $states, true)) return false;
    if (in_array($from, bd_deploy_terminal_states(), true)) return false;

    // Containment is always permitted from any live state, and never blocked by a master switch.
    if ($to === 'failed' || $to === 'canceled' || $to === 'unknown') return true;

    $forward = [
        'requested' => ['authorized'],
        'authorized' => ['link_acquired'],
        'link_acquired' => ['delivered'],
        'delivered' => ['downloading'],
        'downloading' => ['verified'],
        'verified' => ['installing'],
        'installing' => ['reboot_required', 'awaiting_enrollment'],
        'reboot_required' => ['awaiting_enrollment'],
        'awaiting_enrollment' => ['policy_applied'],
        'policy_applied' => ['edr_active'],
        'edr_active' => ['succeeded'],
    ];
    return in_array($to, $forward[$from] ?? [], true);
}

/** True while a deployment still owns the endpoint and a second one must be refused. */
function bd_deploy_state_in_flight(string $state): bool
{
    return in_array($state, bd_deploy_states(), true)
        && !in_array($state, bd_deploy_terminal_states(), true);
}

/**
 * Decide whether one endpoint may receive a Bitdefender deployment right now. PURE.
 *
 * $providerEndpoint is the gateway's normalized endpoint evidence for this device, or null when
 * the provider has never seen it. `stale` evidence refuses: a deployment decision taken on an
 * unrefreshed snapshot is how a working installation gets overwritten.
 *
 * @param array<string,mixed>      $agentRow        the Milepost agents row
 * @param array<string,mixed>|null $providerEndpoint normalized gateway endpoint, or null
 * @param array<string,mixed>|null $existing        the most recent deployment row, or null
 * @return array{ok:bool,reason:string}
 */
function bd_deploy_eligibility(array $agentRow, ?array $providerEndpoint, ?array $existing): array
{
    if ((int)($agentRow['is_archived'] ?? 0) === 1) {
        return ['ok' => false, 'reason' => 'endpoint_archived'];
    }
    $decision = mp_agent_job_decision($agentRow, bd_deploy_job_type());
    if (!$decision['ok']) {
        return ['ok' => false, 'reason' => $decision['reason']];
    }
    if (is_array($existing) && bd_deploy_state_in_flight((string)($existing['state'] ?? ''))) {
        return ['ok' => false, 'reason' => 'deployment_in_flight'];
    }
    if (is_array($providerEndpoint)) {
        $protection = (string)($providerEndpoint['protection_state'] ?? 'unknown');
        // Anything other than an explicit "the provider has never enrolled this device" is a
        // refusal. agent_current and attention_required both mean Bitdefender is already there;
        // stale and unknown mean nobody currently knows, which is not permission to reinstall.
        if ($protection === 'agent_current' || $protection === 'attention_required') {
            return ['ok' => false, 'reason' => 'already_protected'];
        }
        if ($protection === 'stale') {
            return ['ok' => false, 'reason' => 'provider_evidence_stale'];
        }
        if ($protection !== 'not_enrolled') {
            return ['ok' => false, 'reason' => 'provider_evidence_unknown'];
        }
    }
    return ['ok' => true, 'reason' => 'ok'];
}

/**
 * Score the match between a Milepost agent and the provider's endpoints after an install.
 *
 * Founder ruling (2026-09-11): Milepost may guess, and must ask when unsure. This is that rule
 * in one place. `high` means exactly one unambiguous candidate; anything a human should look at
 * is `low`; nothing plausible is `none`. Ambiguity can never be resolved by picking one.
 *
 * @param array<string,mixed>              $agentRow  needs `id` and `hostname`
 * @param list<array<string,mixed>>        $endpoints normalized gateway endpoints
 * @return array{confidence:string,endpoint_ref:?string}
 */
function bd_deploy_match_confidence(array $agentRow, array $endpoints): array
{
    $none = ['confidence' => 'none', 'endpoint_ref' => null];
    $agentId = (int)($agentRow['id'] ?? 0);
    $hostname = strtolower(trim((string)($agentRow['hostname'] ?? '')));
    if ($hostname === '') return $none;

    $exactName = [];
    $fqdnOnly = [];
    foreach ($endpoints as $endpoint) {
        if (!is_array($endpoint)) continue;
        $ref = (string)($endpoint['endpoint_ref'] ?? '');
        if (!mp_security_gateway_reference_valid($ref, 'endpoint')) continue;
        $linked = ($endpoint['milepost_linked'] ?? false) === true;
        $linkedAgent = $endpoint['milepost_agent_id'] ?? null;
        // An endpoint already owned by this agent is the answer, whatever its name says.
        if ($linked && is_int($linkedAgent) && $linkedAgent === $agentId && $agentId > 0) {
            return ['confidence' => 'high', 'endpoint_ref' => $ref];
        }
        // An endpoint owned by a different agent is never a candidate; claiming it would move
        // another device's provider evidence onto this one.
        if ($linked) continue;

        $name = strtolower(trim((string)($endpoint['name'] ?? '')));
        $fqdnHost = strtolower(trim((string)($endpoint['fqdn'] ?? '')));
        $fqdnHost = $fqdnHost === '' ? '' : explode('.', $fqdnHost)[0];
        if ($name === $hostname) {
            $exactName[] = $ref;
        } elseif ($fqdnHost !== '' && $fqdnHost === $hostname) {
            // The provider's display name disagrees with its own DNS name. That is plausible,
            // and it is precisely the case a person should confirm rather than a rule decide.
            $fqdnOnly[] = $ref;
        }
    }
    $exactName = array_values(array_unique($exactName));
    $fqdnOnly = array_values(array_unique($fqdnOnly));
    if ($exactName === [] && $fqdnOnly === []) return $none;
    // Exactly one unambiguous candidate, and nothing else plausible, is the only auto-link case.
    if (count($exactName) === 1 && $fqdnOnly === []) {
        return ['confidence' => 'high', 'endpoint_ref' => $exactName[0]];
    }
    // More than one device answering to the same name, or a name/DNS disagreement, is the case
    // a human must settle. Milepost never resolves ambiguity by picking one.
    return ['confidence' => 'low', 'endpoint_ref' => null];
}

/** Only an unambiguous match links without a technician. Everything else waits for a person. */
function bd_deploy_match_autolink(array $match): bool
{
    return ($match['confidence'] ?? '') === 'high'
        && mp_security_gateway_reference_valid($match['endpoint_ref'] ?? null, 'endpoint');
}

/**
 * The closed vocabulary of agent-reported outcomes.
 *
 * Agent output is untrusted text that can contain the private installer URL, so it is never
 * stored. Only a code from this list survives; everything else becomes `unknown_error`.
 *
 * @return list<string>
 */
function bd_deploy_outcome_codes(): array
{
    return [
        'ok',
        'already_installed',
        'link_unavailable',
        'download_failed',
        'download_too_large',
        'signature_untrusted_or_invalid',
        'signer_not_allowed',
        'installer_exit_nonzero',
        'installer_timeout',
        'reboot_required',
        'prerequisite_missing',
        'incompatible_security_software',
        'insufficient_disk_space',
        'another_install_in_progress',
        'canceled',
        'unknown_error',
    ];
}

/** Collapse an agent-supplied outcome to the closed vocabulary. Fail-closed by construction. */
function bd_deploy_outcome_code(mixed $value): string
{
    return is_string($value) && in_array($value, bd_deploy_outcome_codes(), true)
        ? $value
        : 'unknown_error';
}

/** The state an agent outcome maps to. An outcome never maps to `succeeded` — only GravityZone does. */
function bd_deploy_state_for_outcome(string $code): string
{
    return match (bd_deploy_outcome_code($code)) {
        'ok' => 'awaiting_enrollment',
        'already_installed' => 'awaiting_enrollment',
        'reboot_required' => 'reboot_required',
        'canceled' => 'canceled',
        'unknown_error' => 'unknown',
        default => 'failed',
    };
}
