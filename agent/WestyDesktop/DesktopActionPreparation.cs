using System;
using System.Threading.Tasks;

namespace EightWest.Desktop
{
    // Shared production sequencing with injected capture/review surfaces. A
    // successful preparation never replaces Execute's fresh, one-use claim.
    public static class DesktopActionPreparation
    {
        public static async Task<string> Prepare(SessionGate gate, DesktopAction action, DesktopObservation reviewed,
            Func<Task<DesktopObservation>> capture, Func<Task<bool>> reviewRequired,
            Func<Task<bool>> requestApproval, Func<long> now)
        {
            var reason = gate.Validate(action, reviewed, now(), false);
            if (action.contract == DesktopContract.ControlVersion
                && (reason == null || reason == "observation_stale" || reason == "human_approval_required"))
            {
                var fresh = await capture();
                reason = gate.ValidateReviewed(action, reviewed, fresh, now(), false);
            }
            // A valid action awaiting the person must reach the native dialog.
            // All other refusals still return before it; Execute checks the
            // exact approval fingerprint again before consuming any input.
            if (reason == "human_approval_required" || (reason == null && await reviewRequired()))
                return await requestApproval() ? null : "approval_declined";
            return reason;
        }
    }
}
