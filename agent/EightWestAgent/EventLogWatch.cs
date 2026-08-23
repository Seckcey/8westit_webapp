using System;
using System.Collections;
using System.Collections.Generic;
using System.Diagnostics;

namespace EightWest.Agent
{
    /// <summary>
    /// Smarter Alerts v1 — enabled-by-default, read-only Windows Event Log burst sensor.
    /// It counts recent Error entries in the bounded System and Application logs. Failures omit a
    /// sample (unknown), never report a fabricated zero. No event text or payload leaves the device.
    /// </summary>
    public static class EventLogWatch
    {
        public const int DefaultIntervalMinutes = 5;
        public const int MaxEntriesPerLog = 2048;
        private static readonly string[] DefaultLogs = { "System", "Application" };

        public sealed class Directive
        {
            public bool Enabled { get; set; } = true;
            public int IntervalMinutes { get; set; } = DefaultIntervalMinutes;
            public List<string> Logs { get; set; } = new List<string>(DefaultLogs);
        }

        public static Directive ParseDirective(object raw)
        {
            var result = new Directive();
            if (raw == null) return result; // enabled by default, including during portal skew
            if (!(raw is IDictionary dict)) return new Directive { Enabled = false, Logs = new List<string>() };

            if (dict.Contains("enabled"))
            {
                var enabled = dict["enabled"];
                if (!(enabled is bool)) return new Directive { Enabled = false, Logs = new List<string>() };
                result.Enabled = (bool)enabled;
            }
            if (!result.Enabled)
            {
                result.Logs = new List<string>();
                return result;
            }
            if (dict.Contains("interval_minutes"))
            {
                try { result.IntervalMinutes = Math.Max(1, Math.Min(60, Convert.ToInt32(dict["interval_minutes"]))); }
                catch { return new Directive { Enabled = false, Logs = new List<string>() }; }
            }
            return result;
        }

        public static Dictionary<string, double> SampleErrorCounts(IEnumerable<string> logs, DateTime sinceUtc)
        {
            var result = new Dictionary<string, double>(StringComparer.OrdinalIgnoreCase);
            if (logs == null) return result;
            foreach (var logName in logs)
            {
                if (!IsAllowedLog(logName)) continue;
                try
                {
                    using (var log = new EventLog(logName))
                    {
                        int count = 0;
                        int scanned = 0;
                        for (int i = log.Entries.Count - 1; i >= 0 && scanned < MaxEntriesPerLog; i--, scanned++)
                        {
                            EventLogEntry entry;
                            try { entry = log.Entries[i]; }
                            catch { break; }
                            if (entry.TimeGenerated.ToUniversalTime() < sinceUtc) break;
                            if (entry.EntryType == EventLogEntryType.Error) count++;
                        }
                        result[logName] = count;
                    }
                }
                catch { /* unreadable log => honest omission */ }
            }
            return result;
        }

        public static bool IsAllowedLog(string value)
            => string.Equals(value, "System", StringComparison.OrdinalIgnoreCase)
               || string.Equals(value, "Application", StringComparison.OrdinalIgnoreCase);
    }
}
