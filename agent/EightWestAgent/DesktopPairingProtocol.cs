using System.Collections.Generic;

namespace EightWest.DesktopSecurity
{
    internal static class DesktopPairingProtocol
    {
        internal static bool AllowsReport(Dictionary<string, object> request)
        {
            return request != null && request.Count == 3
                && request.TryGetValue("contract", out var contract) && contract is string && (string)contract == "westy-desktop-v1"
                && request.TryGetValue("action", out var action) && action is string && (string)action == "companion_report"
                && request.TryGetValue("version", out var version) && version is string value
                && System.Text.RegularExpressions.Regex.IsMatch(value, @"\A[0-9]{1,5}\.[0-9]{1,5}\.[0-9]{1,5}(\.[0-9]{1,5})?\z");
        }
        internal static bool Allows(Dictionary<string, object> request)
        {
            if (AllowsReport(request)) return true;
            return request != null && request.Count == 2
                && request.TryGetValue("contract", out var contract) && contract is string && (string)contract == "westy-desktop-v1"
                && request.TryGetValue("action", out var action) && action is string && (string)action == "pair";
        }
    }
}
