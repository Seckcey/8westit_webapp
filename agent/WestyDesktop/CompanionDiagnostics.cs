using System;
using System.IO;
using System.Linq;

namespace EightWest.Desktop
{
    // Content-free, bounded local diagnostics. Never log URLs, bodies, auth,
    // window titles, exception messages/stacks, commands or typed text.
    internal static class CompanionDiagnostics
    {
        private static readonly object sync = new object();
        internal static Action<string> Sink { get; set; }
        internal static void Record(string operation, string reason, string task = null, Exception error = null, int status = 0)
        {
            try
            {
                var operations = new[] { "poll", "lease", "connection", "activate", "windows", "observation", "result", "stop", "read", "cua" };
                var reasons = new[] { "http_failure", "transport_failure", "connection_interrupted", "action_interrupted", "task_stopped", "disconnected", "recovered", "cleanup_unconfirmed", "runtime_unavailable" };
                var line = DateTime.UtcNow.ToString("O") + " operation=" + (operations.Contains(operation) ? operation : "other")
                    + " reason=" + (reasons.Contains(reason) ? reason : "unclassified")
                    + (DesktopContract.IsId(task) ? " task=" + task : "")
                    + (status >= 100 && status <= 599 ? " http_status=" + status : "")
                    + (error == null ? "" : " exception=" + error.GetType().Name + " hresult=" + error.HResult.ToString("X8"));
                if (Sink != null) { Sink(line); return; }
                lock (sync)
                {
                    var directory = Path.Combine(Environment.GetFolderPath(Environment.SpecialFolder.LocalApplicationData), "8WestIT", "Westy");
                    Directory.CreateDirectory(directory);
                    var path = Path.Combine(directory, "companion.log");
                    if (File.Exists(path) && new FileInfo(path).Length > 256 * 1024) File.WriteAllText(path, "");
                    File.AppendAllText(path, line + Environment.NewLine);
                }
            }
            catch { /* Diagnostics must never stop a task. */ }
        }

    }
}
