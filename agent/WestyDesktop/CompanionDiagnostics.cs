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
        internal static void RecordBrowserAddress(BrowserAddress address, string observation, long window, int process,
            string application, bool foregroundMatch)
        {
            try
            {
                if (address == null) return;
                var line = DateTime.UtcNow.ToString("O") + " operation=browser_address"
                    + (DesktopContract.IsId(observation) ? " observation=" + observation : "")
                    + " window=" + window + " process_id=" + process
                    + " application=" + (application == "chrome" || application == "msedge" ? application : "other")
                    + " foreground_match=" + (foregroundMatch ? "true" : "false")
                    + " reason=" + (address.Reason ?? "available") + " decision=" + address.Decision
                    + " complete=" + (address.Complete ? "true" : "false") + " visited_nodes=" + address.VisitedNodes
                    + " document_urls=" + address.DocumentUrls + " known_address_urls=" + address.KnownAddressUrls
                    + " toolbar_address_urls=" + address.ToolbarAddressUrls
                    + " controller_document_nodes=" + address.ControllerDocuments
                    + " controller_known_address_nodes=" + address.ControllerKnownAddresses
                    + " controller_toolbar_address_nodes=" + address.ControllerToolbarAddresses
                    + " focused_controller_address_nodes=" + address.FocusedControllerAddresses
                    + " first_controller_source=" + address.FirstControllerSource + " first_controller_node=" + address.FirstControllerNode
                    + " first_focused_controller_source=" + address.FirstFocusedControllerSource
                    + " first_focused_controller_node=" + address.FirstFocusedControllerNode;
                if (Sink != null) { Sink(line); return; }
                lock (sync)
                {
                    var directory = Path.Combine(Environment.GetFolderPath(Environment.SpecialFolder.LocalApplicationData), "8WestIT", "Westy");
                    Directory.CreateDirectory(directory);
                    var path = Path.Combine(directory, "browser-address.log");
                    if (File.Exists(path) && new FileInfo(path).Length > 64 * 1024) File.WriteAllText(path, "");
                    File.AppendAllText(path, line + Environment.NewLine);
                }
            }
            catch { /* Diagnostics must never stop a task. */ }
        }
        internal static void Record(string operation, string reason, string task = null, Exception error = null, int status = 0)
        {
            try
            {
                var operations = new[] { "poll", "lease", "connection", "activate", "windows", "observation", "result", "stop", "read" };
                var reasons = new[] { "http_failure", "transport_failure", "connection_interrupted", "action_interrupted", "task_stopped", "disconnected", "recovered" };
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

        // Pointer failure evidence only. Keep counts separate from completion:
        // a usable observation never turns uncertain input into a confirmed action.
        internal static void RecordPointer(string task, string action, int expected, int inserted, int seen,
            uint passed, bool vetoed, Exception error)
        {
            try
            {
                var line = DateTime.UtcNow.ToString("O") + " operation=pointer reason="
                    + (error is OperationCanceledException ? "stopped" : "input_not_confirmed")
                    + (DesktopContract.IsId(task) ? " task=" + task : "")
                    + (DesktopContract.IsId(action) ? " action=" + action : "")
                    + " expected=" + expected + " inserted=" + inserted + " seen=" + seen
                    + " passed=" + passed.ToString("X") + " vetoed=" + (vetoed ? "true" : "false")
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
            catch { /* Diagnostics must never change input state or cause replay. */ }
        }
    }
}
