using System;
using System.Collections.Generic;
using System.Diagnostics;
using System.Linq;
using System.Text;
using System.Threading;
using System.Web.Script.Serialization;

namespace EightWest.Agent
{
    public class JobResult
    {
        public bool Success;
        public int ExitCode;
        public string Output = "";
    }

    /// <summary>Executes a queued job on the local machine (runs as the service account = SYSTEM).</summary>
    public static class JobRunner
    {
        /// <summary>
        /// Process-wide single-flight gate. BOTH the real-time push path
        /// (<see cref="RealtimeClient"/>) and the polling path (<c>Worker.DrainJobs</c>)
        /// acquire this before running a job, so a SYSTEM shell from one path can never
        /// overlap one from the other on the same machine (Phase 1 review hardening).
        /// </summary>
        public static readonly SemaphoreSlim ExecGate = new SemaphoreSlim(1, 1);

        public static JobResult Execute(string type, string payload)
        {
            switch ((type ?? "").ToLowerInvariant())
            {
                case "powershell": return RunShell("powershell.exe",
                    "-NoProfile -NonInteractive -ExecutionPolicy Bypass -Command -", payload);
                case "cmd":        return RunShell("cmd.exe", "/Q /C \"" + EscapeForCmd(payload) + "\"", null);
                case "restart":    return Restart(payload);
                case "message":    return ShowMessage(payload);
                // LAN discovery (Phase 5): payload = the target MAC (any common form).
                // lan_scan is NOT here — it needs the API/state, so it lives in Worker.DrainJobs.
                case "wol_send":   return Wol.Send(payload);
                default:           return new JobResult { Success = false, ExitCode = -1, Output = "Unknown job type: " + type };
            }
        }

        private static JobResult RunShell(string exe, string args, string stdin)
        {
            var psi = new ProcessStartInfo(exe, args)
            {
                UseShellExecute = false,
                RedirectStandardOutput = true,
                RedirectStandardError = true,
                RedirectStandardInput = stdin != null,
                CreateNoWindow = true,
            };
            var sb = new StringBuilder();
            var outputGate = new object();
            try
            {
                using (var p = new Process { StartInfo = psi })
                {
                    // stdout/stderr callbacks run independently. They used to mutate the same
                    // StringBuilder concurrently; an exception on that framework callback can
                    // terminate a .NET Framework service process. Serialize and contain both.
                    p.OutputDataReceived += (s, e) => SafeAppend(sb, outputGate, e.Data);
                    p.ErrorDataReceived  += (s, e) => SafeAppend(sb, outputGate, e.Data);
                    p.Start();
                    p.BeginOutputReadLine();
                    p.BeginErrorReadLine();
                    if (stdin != null)
                    {
                        p.StandardInput.Write(payloadOrEmpty(stdin));
                        p.StandardInput.Close();
                    }
                    if (!p.WaitForExit(5 * 60 * 1000)) // 5-minute cap
                    {
                        try { p.Kill(); } catch { }
                        return new JobResult { Success = false, ExitCode = -2,
                            Output = Snapshot(sb, outputGate) + "\n[timed out after 5 minutes]" };
                    }
                    p.WaitForExit(); // flush async buffers
                    return new JobResult { Success = p.ExitCode == 0, ExitCode = p.ExitCode,
                        Output = Snapshot(sb, outputGate) };
                }
            }
            catch (Exception ex)
            {
                return new JobResult { Success = false, ExitCode = -3,
                    Output = Snapshot(sb, outputGate) + "\n" + RuntimeDiagnostics.DescribeException(ex) };
            }
        }

        private static void SafeAppend(StringBuilder sb, object gate, string line)
        {
            if (line == null) return;
            try { lock (gate) sb.AppendLine(line); } catch { }
        }

        private static string Snapshot(StringBuilder sb, object gate)
        {
            try { lock (gate) return sb.ToString(); } catch { return ""; }
        }

        private static string payloadOrEmpty(string s) => s ?? "";

        public class RestartPlan
        {
            public int WarningSeconds = 30;
            public string Comment = "8 West IT scheduled restart";
        }

        public static RestartPlan ParseRestartPlan(string payload)
        {
            var plan = new RestartPlan();
            if (string.IsNullOrWhiteSpace(payload)) return plan;
            try
            {
                var d = new JavaScriptSerializer().Deserialize<Dictionary<string, object>>(payload);
                if (d == null) return plan;
                if (d.ContainsKey("warning_seconds"))
                    plan.WarningSeconds = Math.Max(30, Math.Min(900, Convert.ToInt32(d["warning_seconds"])));
                if (d.ContainsKey("comment"))
                {
                    var clean = new string((Convert.ToString(d["comment"]) ?? "")
                        .Where(ch => !char.IsControl(ch) && ch != '"' && ch != '\\').ToArray()).Trim();
                    if (clean.Length > 0) plan.Comment = clean.Substring(0, Math.Min(120, clean.Length));
                }
            }
            catch { /* malformed payload keeps the safe legacy defaults */ }
            return plan;
        }

        private static JobResult Restart(string payload)
        {
            var plan = ParseRestartPlan(payload);
            var result = RunShell("shutdown.exe",
                "/r /t " + plan.WarningSeconds + " /d p:2:17 /c \"" + plan.Comment + "\"", null);
            if (result.Success)
                result.Output = "Restart scheduled in " + plan.WarningSeconds + " seconds.";
            return result;
        }

        private static JobResult ShowMessage(string msg)
        {
            // msg.exe shows a message box to the active console user.
            try
            {
                Process.Start(new ProcessStartInfo("msg.exe", "* " + EscapeForCmd(msg))
                { UseShellExecute = false, CreateNoWindow = true });
                return new JobResult { Success = true, ExitCode = 0, Output = "Message sent." };
            }
            catch (Exception ex)
            {
                return new JobResult { Success = false, ExitCode = -1,
                    Output = RuntimeDiagnostics.DescribeException(ex) };
            }
        }

        private static string EscapeForCmd(string s) => (s ?? "").Replace("\"", "\\\"");
    }
}
