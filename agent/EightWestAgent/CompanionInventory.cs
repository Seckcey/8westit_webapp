using System;
using System.Collections.Generic;
using System.Diagnostics;
using System.IO;
using EightWest.DesktopSecurity;

namespace EightWest.Agent
{
    // Reports come only from the existing verified pipe peer. Disk metadata is a separate fact.
    internal static class CompanionInventory
    {
        private sealed class Report
        {
            internal uint Pid;
            internal int Session;
            internal long Started;
            internal long ReceiptTicks;
            internal string Version, UserSid, LogonSid;
            internal DateTime Received;
        }
        private static readonly object Sync = new object();
        private static readonly Dictionary<uint, Report> Reports = new Dictionary<uint, Report>();
        private static DateTime installedAt = DateTime.MinValue;
        private static string installedVersion;

        internal static void Record(uint pid, int session, string userSid, string logonSid, string version)
        {
            using (var process = Process.GetProcessById((int)pid))
            {
                if (process.HasExited || process.SessionId != session) return;
                var report = new Report { Pid = pid, Session = session, Started = process.StartTime.ToUniversalTime().Ticks,
                    Version = version, UserSid = userSid, LogonSid = logonSid, Received = DateTime.UtcNow,
                    ReceiptTicks = Stopwatch.GetTimestamp() };
                lock (Sync) { if (Reports.Count < 64 || Reports.ContainsKey(pid)) Reports[pid] = report; }
            }
        }

        internal static Dictionary<string, object> Collect()
        {
            var now = DateTime.UtcNow;
            var running = new List<Dictionary<string, object>>();
            lock (Sync)
            {
                if ((now - installedAt).TotalSeconds >= 60)
                {
                    installedVersion = null;
                    try
                    {
                        var path = DesktopCompanionTrust.CompanionPath;
                        if (File.Exists(path)) installedVersion = FileVersionInfo.GetVersionInfo(path).FileVersion;
                    }
                    catch { /* Installed metadata unreadable remains unknown. */ }
                    installedAt = now;
                }
                var discard = new List<uint>();
                foreach (var pair in Reports)
                {
                    var report = pair.Value;
                    if ((Stopwatch.GetTimestamp() - report.ReceiptTicks) / (double)Stopwatch.Frequency > 150) { discard.Add(pair.Key); continue; }
                    try
                    {
                        using (var process = Process.GetProcessById((int)report.Pid))
                        {
                            if (process.HasExited || process.SessionId != report.Session ||
                                process.StartTime.ToUniversalTime().Ticks != report.Started) { discard.Add(pair.Key); continue; }
                        }
                        // SID/logon bind the private cache; no personal identifiers leave the endpoint.
                        running.Add(new Dictionary<string, object> { ["version"] = report.Version,
                            ["reported_at"] = new DateTimeOffset(report.Received).ToUnixTimeSeconds(),
                            ["windows_session"] = report.Session });
                    }
                    catch { discard.Add(pair.Key); }
                }
                foreach (var pid in discard) Reports.Remove(pid);
                return new Dictionary<string, object> { ["schema"] = "milepost.companion_inventory.v1",
                    ["installed_version"] = installedVersion, ["installed_checked_at"] = new DateTimeOffset(installedAt).ToUnixTimeSeconds(),
                    ["running"] = running, ["running_state"] = running.Count > 0 ? "reported" : "unknown",
                    ["collected_at"] = new DateTimeOffset(now).ToUnixTimeSeconds() };
            }
        }
    }
}
