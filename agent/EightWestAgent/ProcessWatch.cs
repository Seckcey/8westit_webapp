using System;
using System.Collections;
using System.Collections.Generic;
using System.Diagnostics;
using System.IO;
using System.Text;

namespace EightWest.Agent
{
    /// <summary>
    /// Smarter Alerts v1 — bounded, policy-driven Windows process presence checks.
    /// Names are executable basenames (with or without .exe). The same canonical name is used as
    /// the metric instance so proc_running:name can be targeted by the existing threshold engine.
    /// </summary>
    public static class ProcessWatch
    {
        public const int MaxProcesses = 32;
        public const int MaxNameLength = 64;

        public static List<string> ParseNames(object directive)
        {
            var result = new List<string>();
            if (!(directive is IEnumerable seq) || directive is string) return result;

            var seen = new HashSet<string>(StringComparer.OrdinalIgnoreCase);
            foreach (var item in seq)
            {
                if (result.Count >= MaxProcesses) break;
                var name = SanitizeName(item as string);
                if (name.Length == 0 || !seen.Add(name)) continue;
                result.Add(name);
            }
            return result;
        }

        public static string SanitizeName(string value)
        {
            if (string.IsNullOrWhiteSpace(value)) return "";
            var raw = value.Trim();
            if (raw.EndsWith(".exe", StringComparison.OrdinalIgnoreCase))
                raw = raw.Substring(0, raw.Length - 4);

            var sb = new StringBuilder(Math.Min(raw.Length, MaxNameLength));
            foreach (var ch in raw)
            {
                if (sb.Length >= MaxNameLength) break;
                if (char.IsLetterOrDigit(ch) || ch == ' ' || ch == '.' || ch == '_' || ch == '-')
                    sb.Append(ch);
            }
            return sb.ToString().Trim();
        }

        public static bool IsRunning(string canonicalName)
        {
            if (string.IsNullOrWhiteSpace(canonicalName)) return false;
            try
            {
                var lookup = Path.GetFileNameWithoutExtension(canonicalName);
                var processes = Process.GetProcessesByName(lookup);
                try { return processes.Length > 0; }
                finally
                {
                    foreach (var process in processes)
                        try { process.Dispose(); } catch { }
                }
            }
            catch { return false; }
        }
    }
}
