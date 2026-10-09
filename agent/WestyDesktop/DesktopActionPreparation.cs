using System;
using System.Threading.Tasks;

namespace EightWest.Desktop
{
    // Shared production sequencing with injected capture/review surfaces. A
    // successful preparation never replaces Execute's fresh, one-use claim.
    public static class DesktopActionPreparation
    {
        // The bounded read slot's own failures. They describe one read attempt,
        // not its target, so each is reported as its own truthful reason.
        private static bool IsReadFailure(string reason)
            => reason == "observation_busy" || reason == "observation_timeout" || reason == "observation_cancelled";
        public static string ReadFailure(Exception error)
            => error is InvalidOperationException && IsReadFailure(error.Message) ? error.Message : null;

        // Input acceptance and its following read are different facts. A timed
        // out UIA provider must not throw away an already claimed input receipt.
        public static async Task<DesktopResult> CompleteResult(DesktopResult result,
            Func<Task<DesktopObservation>> capture, Func<bool> current, Func<long> now)
        {
            try
            {
                if (current()) result.observation = await capture();
                // A read-slot failure is not a view of the target. Keep it absent:
                // an attached observation would hold the server's observation slot.
                if (result.observation != null && !result.observation.available && IsReadFailure(result.observation.reason))
                    result.observation = null;
                if (result.observation == null || !result.observation.available)
                    result.reason = result.reason ?? "post_observation_unavailable";
            }
            catch (Exception)
            {
                result.observation = null;
                result.reason = result.reason ?? "post_observation_unavailable";
            }
            result.finished_at = now();
            return result;
        }

        public static async Task<string> Prepare(SessionGate gate, DesktopAction action, DesktopObservation reviewed,
            Func<Task<DesktopObservation>> capture, Func<Task<bool>> reviewRequired,
            Func<Task<bool>> requestApproval, Func<long> now)
        {
            var reason = gate.Validate(action, reviewed, now(), false);
            bool required;
            try
            {
                if (action.contract == DesktopContract.ControlVersion
                    && (reason == null || reason == "observation_stale" || reason == "human_approval_required"))
                {
                    var fresh = await capture();
                    // An unavailable fresh view (a busy read, a locked desktop, a
                    // sensitive field) is its own fact, not a changed target.
                    if (fresh != null && !fresh.available) return fresh.reason ?? "observation_unavailable";
                    reason = gate.ValidateReviewed(action, reviewed, fresh, now(), false);
                }
                required = reason == "human_approval_required" || (reason == null && await reviewRequired());
            }
            // A bounded read failure before the claim is a truthful refusal. It
            // never escapes to leave the server action claimed with no receipt.
            catch (Exception error) when (ReadFailure(error) != null) { return error.Message; }
            // A valid action awaiting the person must reach the native dialog.
            // All other refusals still return before it; Execute checks the
            // exact approval fingerprint again before consuming any input.
            if (required) return await requestApproval() ? null : "approval_declined";
            return reason;
        }
    }
}
