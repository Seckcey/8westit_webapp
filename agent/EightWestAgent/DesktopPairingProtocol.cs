using System.Collections.Generic;

namespace EightWest.DesktopSecurity
{
    internal static class DesktopPairingProtocol
    {
        internal static bool Allows(Dictionary<string, object> request)
        {
            return request != null && request.Count == 2
                && request.TryGetValue("contract", out var contract) && contract is string && (string)contract == "westy-desktop-v1"
                && request.TryGetValue("action", out var action) && action is string && (string)action == "pair";
        }
    }
}
