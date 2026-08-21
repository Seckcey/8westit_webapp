using System;
using System.Collections.Generic;
using System.Diagnostics;
using System.IO;
using System.Text;
using System.Text.RegularExpressions;

namespace EightWest.Agent
{
    /// <summary>
    /// Third-party application patching via winget (Windows Package Manager) — Phase 3.
    /// Scan() lists available app upgrades; Install() upgrades selected package Ids. winget ships with
    /// App Installer on Win10 1809+/11. The agent runs as LocalSystem, so winget.exe is resolved from
    /// the per-machine WindowsApps DesktopAppInstaller folder (it is usually NOT on SYSTEM's PATH), and
    /// runs in MACHINE context — user-scoped installs may not appear (honest limitation, surfaced in UI).
    /// English-locale table headers are assumed. Never throws; failures return an explicit failed
    /// JobResult and never replace the last known portal status with an empty upgrade list.
    /// </summary>
    public static class WingetManager
    {
        private static string _portalUrl;
        private static Func<string> _token;
        public static void Init(string portalUrl, Func<string> tokenProvider) { _portalUrl = portalUrl; _token = tokenProvider; }

        // Prefer the real per-machine winget.exe (WindowsApps); the PATH entry under a user is a 0-byte
        // App Execution Alias that does not work under SYSTEM. Fall back to PATH, then a bare name.
        private static string ResolveWinget()
        {
            try
            {
                var root = Path.Combine(Environment.GetEnvironmentVariable("ProgramFiles") ?? @"C:\Program Files", "WindowsApps");
                if (Directory.Exists(root))
                {
                    var dirs = Directory.GetDirectories(root, "Microsoft.DesktopAppInstaller_*_x64__8wekyb3d8bbwe");
                    Array.Sort(dirs, StringComparer.OrdinalIgnoreCase); Array.Reverse(dirs);   // newest version first
                    foreach (var d in dirs)
                    {
                        var exe = Path.Combine(d, "winget.exe");
                        if (File.Exists(exe)) return exe;
                    }
                }
            }
            catch { }
            try
            {
                var w = RunRaw("where.exe", "winget.exe", 15000, out _, out _);
                foreach (var line in (w ?? "").Replace("\r", "").Split('\n'))
                {
                    var t = line.Trim();
                    if (t.EndsWith("winget.exe", StringComparison.OrdinalIgnoreCase) && File.Exists(t)) return t;
                }
            }
            catch { }
            return "winget.exe";
        }

        private static bool TryScan(out Dictionary<string, object> report, out string error)
        {
            report = null;
            error = "";
            try
            {
                var winget = ResolveWinget();
                var outp = RunRaw(winget,
                    "upgrade --include-unknown --accept-source-agreements --disable-interactivity",
                    3 * 60 * 1000, out int exitCode, out string stderr);
                var evaluated = EvaluateScanOutput(outp, stderr, exitCode, out var apps);
                if (!evaluated.Success)
                {
                    error = evaluated.Output;
                    return false;
                }
                report = new Dictionary<string, object> { ["apps"] = apps };
                return true;
            }
            catch (Exception ex)
            {
                Log.Warn("winget scan failed: " + ex.Message);
                error = "winget scan failed: " + ex.Message;
                return false;
            }
        }

        public static JobResult ScanAndReport()
        {
            if (!TryScan(out var report, out var error))
                return Failed(error);
            if (!Report(report, out error))
                return Failed("winget scan succeeded, but reporting failed: " + error);
            var apps = report.ContainsKey("apps") ? report["apps"] as System.Collections.ICollection : null;
            return Succeeded("winget scan complete: " + (apps?.Count ?? 0) + " app upgrade(s) available.");
        }

        private static bool Report(Dictionary<string, object> report, out string error)
        {
            error = "";
            if (string.IsNullOrEmpty(_portalUrl) || _token == null)
            {
                error = "winget reporting is not initialized";
                return false;
            }
            try
            {
                new ApiClient(_portalUrl, _token()).Post("/api/winget_report.php", report);
                return true;
            }
            catch (Exception ex)
            {
                Log.Warn("winget report failed: " + ex.Message);
                error = ex.Message;
                return false;
            }
        }

        /// <summary>
        /// Upgrade the given winget package Ids ("Google.Chrome,Mozilla.Firefox"), then re-scan + report.
        /// Long-running; the caller runs this OFF the heartbeat loop. Never throws.
        /// </summary>
        public static JobResult Install(string idCsv)
        {
            var ids = SanitizeIds(idCsv);
            if (ids.Count == 0) return Failed("No valid package Ids requested.", 2);
            var winget = ResolveWinget();
            int ok = 0, fail = 0;
            var msgs = new List<string>();
            foreach (var id in ids)
            {
                try
                {
                    RunRaw(winget,
                        "upgrade --id " + id + " --exact --silent --accept-source-agreements --accept-package-agreements --disable-interactivity",
                        30 * 60 * 1000, out int code, out string stderr);
                    // winget: 0 = success; -1978335189 (0x8A15002B) = no applicable upgrade.
                    if (code == 0) { ok++; msgs.Add(id + ": upgraded"); }
                    else { fail++; msgs.Add(id + ": exit " + code + (string.IsNullOrWhiteSpace(stderr) ? "" : " - " + stderr.Trim())); }
                }
                catch (Exception ex) { fail++; msgs.Add(id + ": " + ex.Message); }
            }
            var result = fail == 0
                ? Succeeded("winget upgrade: " + ok + " ok, 0 failed (of " + ids.Count + "). " + string.Join("; ", msgs))
                : Failed("winget upgrade: " + ok + " ok, " + fail + " failed (of " + ids.Count + "). " + string.Join("; ", msgs));
            var verify = ScanAndReport();
            if (!verify.Success)
            {
                result.Success = false;
                if (result.ExitCode == 0) result.ExitCode = 1;
                result.Output += " Verification failed: " + verify.Output;
            }
            return result;
        }

        public static JobResult EvaluateScanOutput(string stdout, string stderr, int exitCode, out List<object> apps)
        {
            apps = new List<object>();
            if (exitCode != 0)
                return Failed("winget scan exited " + exitCode + (string.IsNullOrWhiteSpace(stderr) ? "." : ": " + stderr.Trim()));

            bool headerFound;
            apps = ParseUpgradeTable(stdout, out headerFound);
            if (apps.Count > 0)
                return Succeeded("winget scan parsed " + apps.Count + " app upgrade(s).");

            var combined = (stdout ?? "") + "\n" + (stderr ?? "");
            if (combined.IndexOf("No applicable upgrade found", StringComparison.OrdinalIgnoreCase) >= 0 ||
                combined.IndexOf("No installed package found matching input criteria", StringComparison.OrdinalIgnoreCase) >= 0)
                return Succeeded("winget scan found no available app upgrades.");

            return Failed(headerFound
                ? "winget scan returned an upgrade table with no valid rows."
                : "winget scan returned unrecognized output; compliance was not changed.");
        }

        // winget package Ids: letters/digits then letters/digits/'.'/'-'/'+'/'_' (Google.Chrome, Microsoft.PowerShell).
        private static readonly Regex IdRe = new Regex(@"^[A-Za-z0-9][A-Za-z0-9.\-+_]{0,127}$", RegexOptions.Compiled);

        private static List<string> SanitizeIds(string csv)
        {
            var list = new List<string>();
            foreach (var raw in (csv ?? "").Split(','))
            {
                var t = raw.Trim();
                if (IdRe.IsMatch(t) && !list.Contains(t)) list.Add(t);
            }
            return list;
        }

        // Parse the fixed-width `winget upgrade` table using the header's column start positions.
        private static List<object> ParseUpgradeTable(string text, out bool headerFound)
        {
            var apps = new List<object>();
            headerFound = false;
            if (string.IsNullOrWhiteSpace(text)) return apps;
            var lines = text.Replace("\r", "").Split('\n');
            int hi = -1;
            for (int i = 0; i < lines.Length; i++)
            {
                var l = lines[i];
                if (l.StartsWith("Name") && l.Contains("Id") && l.Contains("Version") && l.Contains("Available")) { hi = i; break; }
            }
            if (hi < 0) return apps;
            headerFound = true;
            var h = lines[hi];
            int cId = h.IndexOf("Id", StringComparison.Ordinal);
            int cVer = h.IndexOf("Version", StringComparison.Ordinal);
            int cAvail = h.IndexOf("Available", StringComparison.Ordinal);
            int cSrc = h.IndexOf("Source", StringComparison.Ordinal);
            if (cId < 0 || cVer < 0 || cAvail < 0) return apps;
            for (int i = hi + 2; i < lines.Length; i++)   // +2 skips the dashed separator row
            {
                var l = lines[i];
                if (l.Length < cAvail) continue;
                if (l.TrimStart().StartsWith("-")) continue;
                if (Regex.IsMatch(l.Trim(), @"^\d+\s+upgrade", RegexOptions.IgnoreCase)) break;   // trailing summary
                string Slice(int a, int b)
                {
                    if (a >= l.Length) return "";
                    int end = (b < 0 || b > l.Length) ? l.Length : b;
                    return end > a ? l.Substring(a, end - a).Trim() : "";
                }
                var id = Slice(cId, cVer);
                if (id.Length == 0 || !IdRe.IsMatch(id)) continue;
                var avail = Slice(cAvail, cSrc);
                if (avail.Length == 0) continue;
                apps.Add(new Dictionary<string, object>
                {
                    ["id"]        = id,
                    ["name"]      = Slice(0, cId),
                    ["version"]   = Slice(cVer, cAvail),
                    ["available"] = avail,
                    ["source"]    = cSrc >= 0 ? Slice(cSrc, -1) : "",
                });
                if (apps.Count >= 300) break;
            }
            return apps;
        }

        // Run a process, capture stdout + exit code (async reads = no deadlock, hard timeout).
        private static string RunRaw(string exe, string args, int timeoutMs, out int exitCode, out string stderr)
        {
            var psi = new ProcessStartInfo(exe, args)
            {
                UseShellExecute = false,
                RedirectStandardOutput = true,
                RedirectStandardError = true,
                CreateNoWindow = true,
            };
            var outSb = new StringBuilder();
            var errSb = new StringBuilder();
            var outGate = new object();
            var errGate = new object();
            using (var p = new Process { StartInfo = psi })
            {
                p.OutputDataReceived += (s, e) => SafeAppend(outSb, outGate, e.Data);
                p.ErrorDataReceived += (s, e) => SafeAppend(errSb, errGate, e.Data);
                p.Start();
                p.BeginOutputReadLine();
                p.BeginErrorReadLine();
                if (!p.WaitForExit(timeoutMs)) { try { p.Kill(); } catch { } throw new Exception("winget timed out"); }
                p.WaitForExit();
                exitCode = p.ExitCode;
                stderr = Snapshot(errSb, errGate);
                return Snapshot(outSb, outGate);
            }
        }

        private static void SafeAppend(StringBuilder buffer, object gate, string line)
        {
            if (line == null) return;
            try { lock (gate) buffer.AppendLine(line); } catch { }
        }

        private static string Snapshot(StringBuilder buffer, object gate)
        {
            try { lock (gate) return buffer.ToString(); } catch { return ""; }
        }

        private static JobResult Succeeded(string output) =>
            new JobResult { Success = true, ExitCode = 0, Output = output };

        private static JobResult Failed(string output, int exitCode = 1) =>
            new JobResult { Success = false, ExitCode = exitCode, Output = output };
    }
}
