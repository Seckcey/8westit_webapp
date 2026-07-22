<?php
/**
 * Milepost — Phase 2.3 slice 3: dependency-aware NOTIFICATION suppression (PURE, DEFAULT OFF).
 *
 * When a site's gateway/router is down, every device behind it goes "offline" at once and the
 * operator gets one page per device — all noise describing one failure. This slice lets a policy
 * name a gateway device (`alert_dependency.gateway_device`, authored on the admin Policies page,
 * inherited Client→Site→Group→Device like every policy key); while that gateway has an ACTIVE
 * offline alert, notifications for the devices behind it are recorded as SKIPPED instead of sent.
 *
 * What suppression does — and deliberately does NOT do:
 *   - Alerts still OPEN, escalate, and resolve exactly as before: the board stays truthful, MTTA
 *     math still works, and nothing is hidden. ONLY outbound notifications are suppressed.
 *   - Suppressed deliveries are written to alert_deliveries with status='skipped' and the reason —
 *     an auditable record of every notification that was withheld, never a silent drop.
 *   - The gateway's own alerts are NEVER suppressed (self-reference is ignored) — the one page
 *     that explains the outage always goes out.
 *   - Single hop only: a gateway's own gateway is not followed (no chains, no cycles).
 *   - FAIL-CLOSED TOWARD DELIVERY: any malformed policy, missing gateway, archived gateway, or
 *     cross-client reference suppresses NOTHING. A broken config can only ever mean "too many
 *     notifications", never "too few".
 *   - Cross-client isolation is enforced at resolution time: a gateway can only ever suppress
 *     devices of its OWN client, regardless of what a policy document claims.
 *
 * PURE on purpose — no db(), no cfg(). The DB glue (loading the gateway row + its offline-alert
 * state) lives in lib/alerts.php (alert_dependency_suppression()); this lib is the decision core
 * the hermetic suite proves. ABSENT policy key = OFF = byte-identical behaviour.
 */
declare(strict_types=1);

/**
 * Extract the gateway agent id from an EFFECTIVE policy document. Fail-closed: any shape other
 * than ['alert_dependency' => ['gateway_device' => positive-int]] yields null (no suppression).
 */
function mp_alert_dependency_gateway(array $effectiveDoc): ?int
{
    $dep = $effectiveDoc['alert_dependency'] ?? null;
    if (!is_array($dep)) return null;
    $gw = $dep['gateway_device'] ?? null;
    if (is_int($gw) && $gw >= 1) return $gw;
    // Tolerate the JSON round-trip form (numeric string / float that is a whole number).
    if (is_numeric($gw) && (float)$gw >= 1 && (float)$gw === floor((float)$gw)) return (int)$gw;
    return null;
}

/**
 * The suppression decision for one device. Everything the DB glue learned comes in as plain
 * values so the whole decision is hermetically provable.
 *
 * @param int        $agentId        the device an alert notification is about
 * @param ?int       $agentClientId  that device's client (null = unassigned)
 * @param ?int       $gatewayId      mp_alert_dependency_gateway() result (null = no dependency)
 * @param ?array     $gateway        the gateway row ['id','client_id','is_archived',
 *                                   'has_checked_in'] or null when it does not exist
 * @param bool       $gatewayOffline true when the gateway is currently considered offline (an
 *                                   ACTIVE open|acked offline alert, or past its offline window)
 * @return array ['suppress' => bool, 'reason' => string]  reason is '' when not suppressing
 */
function mp_alert_dependency_decide(int $agentId, ?int $agentClientId, ?int $gatewayId,
                                    ?array $gateway, bool $gatewayOffline): array
{
    $no = ['suppress' => false, 'reason' => ''];
    if ($gatewayId === null) return $no;                       // no dependency configured
    if ($gatewayId === $agentId) return $no;                   // self-reference: the gateway itself always pages
    if ($gateway === null) return $no;                         // gateway does not exist — fail toward delivery
    if (!empty($gateway['is_archived'])) return $no;           // retired gateway can gate nothing
    if (empty($gateway['has_checked_in'])) return $no;         // a never-seen "gateway" is a config mistake, not an outage
    $gwClient = isset($gateway['client_id']) && $gateway['client_id'] !== null ? (int)$gateway['client_id'] : null;
    if ($gwClient === null || $agentClientId === null || $gwClient !== $agentClientId) {
        return $no;                                            // cross-client (or unassigned) — structurally refused
    }
    if (!$gatewayOffline) return $no;                          // gateway healthy — deliver normally
    return ['suppress' => true,
            'reason'   => 'suppressed: dependency gateway agent#' . $gatewayId . ' is offline'];
}
