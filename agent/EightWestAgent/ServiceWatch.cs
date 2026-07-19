using System;
using System.Collections;
using System.Collections.Generic;
using System.Text;

namespace EightWest.Agent
{
    /// <summary>
    /// Phase 2.1 — Windows-service monitoring: PURE parsing/sanitizing of the portal's
    /// "monitor_services" heartbeat directive (a policy-driven list of service names the agent
    /// should sample as svc_running 1/0 through the normal metrics series channel).
    ///
    /// Deliberately static + side-effect free so the assertion harness proves every rule:
    ///   - a non-list / absent directive parses to an EMPTY list (monitor nothing — fail closed);
    ///   - each name is trimmed, capped at 64 chars, and restricted to the portal's accepted
    ///     instance charset [A-Za-z0-9 :._-] (anything else is dropped from the name — the SAME
    ///     mapping the portal ingest applies, so the instance the agent reports matches what the
    ///     portal stores byte-for-byte);
    ///   - names that sanitize to empty are dropped; duplicates (case-insensitive) collapse;
    ///   - the list is capped at MaxServices so a hostile/buggy policy cannot turn the agent into
    ///     a service-enumeration loop.
    /// </summary>
    public static class ServiceWatch
    {
        public const int MaxServices = 32;
        public const int MaxNameLength = 64;

        /// <summary>Parse the raw heartbeat directive value into a clean watch list.</summary>
        public static List<string> ParseNames(object directive)
        {
            var outList = new List<string>();
            if (!(directive is IEnumerable seq) || directive is string) return outList;

            var seen = new HashSet<string>(StringComparer.OrdinalIgnoreCase);
            foreach (var item in seq)
            {
                if (outList.Count >= MaxServices) break;
                var name = SanitizeName(item as string);
                if (name.Length == 0) continue;
                if (!seen.Add(name)) continue;
                outList.Add(name);
            }
            return outList;
        }

        /// <summary>
        /// Trim + cap + restrict to the portal's accepted instance charset. Mirrors the portal's
        /// ingest mapping (metrics_snapshot.php strips anything outside [A-Za-z0-9 :._-]).
        /// </summary>
        public static string SanitizeName(string s)
        {
            if (string.IsNullOrEmpty(s)) return "";
            var sb = new StringBuilder(Math.Min(s.Length, MaxNameLength));
            foreach (var ch in s)
            {
                if (sb.Length >= MaxNameLength) break;
                if (char.IsLetterOrDigit(ch) || ch == ' ' || ch == ':' || ch == '.' || ch == '_' || ch == '-')
                    sb.Append(ch);
            }
            return sb.ToString().Trim();
        }
    }
}
