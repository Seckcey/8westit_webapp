<?php
/**
 * Milepost — which agents the portal may reach over the realtime channel (PURE, standalone-loadable).
 *
 * A realtime `command` frame is only a wake-up for a current agent: it claims the job from the
 * portal over HTTPS and runs what the portal returns (lib/job_rt_claim.php). An OLDER agent runs
 * the type and payload the frame itself carries, so the realtime backend could make it run
 * anything. The portal cannot change agents already installed, but it can stop using the channel
 * for them: it does not advertise the realtime endpoint to them and never pushes to them.
 */
declare(strict_types=1);

/**
 * The first Windows agent version that treats a realtime `command` frame as a wake-up and claims
 * the job from the portal over HTTPS (lib/job_rt_claim.php). An older agent runs whatever type and
 * payload a frame carries, so the portal neither advertises the realtime endpoint to it nor pushes
 * to it: it stays on HTTPS polling.
 */
const MP_RT_WAKEUP_MIN_VERSION = '1.27.0';

/** PURE: does this agent take realtime wake-ups? A Windows agent on a parseable version >= 1.27.0. */
function rt_version_takes_wakeups(string $osName, string $agentVersion): bool
{
    $v = trim($agentVersion);
    return stripos($osName, 'windows') !== false
        && preg_match('/^[0-9]+\.[0-9]+\.[0-9]+$/D', $v) === 1
        && version_compare($v, MP_RT_WAKEUP_MIN_VERSION, '>=');
}
