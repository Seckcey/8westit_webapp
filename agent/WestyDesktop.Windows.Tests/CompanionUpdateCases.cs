using EightWest.Agent;
using EightWest.Desktop;
using System;
using System.Collections.Generic;
using System.Diagnostics;
using System.Drawing;
using System.IO;
using System.Reflection;
using System.Security.Principal;
using System.Security.AccessControl;
using System.Threading;
using System.Windows.Forms;

internal static class CompanionUpdateCases
{
    private static readonly List<Tuple<int, long>> owned = new List<Tuple<int, long>>();
    private static void Check(bool value, string name) { if (!value) throw new Exception("update close: " + name); }
    internal static bool TryChild(string[] args, out int code)
    {
        code = 0;
        if (args.Length != 3 || args[0] != "--update-child") return false;
        Application.SetUnhandledExceptionMode(UnhandledExceptionMode.ThrowException);
        var fixture = new Fixture(args[1], args[2]);
        try { Application.Run(fixture); }
        catch (Exception error) { Console.Error.WriteLine(error.Message); code = 2; }
        finally { fixture.Finish(); fixture.Dispose(); }
        return true;
    }
    internal static void Run()
    {
        var attempt = new DateTime(2026, 10, 12, 3, 0, 0, DateTimeKind.Utc).ToString("o");
        Check(CompanionUpdateResult.Name("1.26.21", attempt) != CompanionUpdateResult.Name("1.26.22", attempt), "result bound to actual attempt target");
        Check(CompanionUpdateResult.Name("1.26.21", attempt) != CompanionUpdateResult.Name("1.26.21", new DateTime(2026, 10, 12, 3, 0, 1, DateTimeKind.Utc).ToString("o")), "result bound to actual attempt time");
        Check(CompanionUpdateResult.Name("../bad", attempt) == null && CompanionUpdateResult.Name("1.26.21", "not-a-time") == null, "invalid receipt identity is unknown");
        Check(CompanionUpdateResult.Parse("0\r\n").State == CompanionUpdateResult.Status.Completed, "MSI completed result");
        Check(CompanionUpdateResult.Parse("3010\r\n").State == CompanionUpdateResult.Status.RestartRequired, "restart is distinct from completion");
        Check(CompanionUpdateResult.Parse("1603").State == CompanionUpdateResult.Status.Failed, "actual MSI failure");
        Check(CompanionUpdateResult.Parse(null).State == CompanionUpdateResult.Status.Unknown && CompanionUpdateResult.Parse("done").State == CompanionUpdateResult.Status.Unknown, "missing or malformed result is unknown");
        Check(CompanionUpdateResult.ReadLatest("../bad", attempt).State == CompanionUpdateResult.Status.Unknown, "untrusted identity never reads an arbitrary receipt");
        var receiptAcl = new DirectorySecurity();
        receiptAcl.SetOwner(new SecurityIdentifier(WellKnownSidType.LocalSystemSid, null));
        receiptAcl.SetAccessRuleProtection(true, false);
        receiptAcl.AddAccessRule(new FileSystemAccessRule(new SecurityIdentifier(WellKnownSidType.LocalSystemSid, null), FileSystemRights.FullControl, AccessControlType.Allow));
        receiptAcl.AddAccessRule(new FileSystemAccessRule(new SecurityIdentifier(WellKnownSidType.BuiltinAdministratorsSid, null), FileSystemRights.FullControl, AccessControlType.Allow));
        Check(CompanionUpdateResult.Trusted(receiptAcl), "SYSTEM/admin owned receipt ACL admitted");
        receiptAcl.AddAccessRule(new FileSystemAccessRule(new SecurityIdentifier(WellKnownSidType.BuiltinUsersSid, null), FileSystemRights.ReadAndExecute, AccessControlType.Allow));
        Check(CompanionUpdateResult.Trusted(receiptAcl), "ordinary read access does not confer receipt write authority");
        receiptAcl.AddAccessRule(new FileSystemAccessRule(new SecurityIdentifier(WellKnownSidType.BuiltinUsersSid, null), FileSystemRights.WriteData, AccessControlType.Allow));
        Check(!CompanionUpdateResult.Trusted(receiptAcl), "ordinary writable receipt is never completion evidence");
        var root = Path.Combine(Path.GetTempPath(), "WestyUpdateClose-" + Guid.NewGuid().ToString("N"));
        Directory.CreateDirectory(root);
        try
        {
            using (var child = Start("signal", Path.Combine(root, "signal.txt")))
            using (var target = CompanionUpdateSession.Target.Open(child.Id))
            {
                Check(target.User.Same(CompanionUpdateSession.CurrentIdentity()), "captures exact user/logon/LUID/session/integrity");
                Check(target.Creation == child.StartTime.ToUniversalTime().ToFileTimeUtc(), "captures exact creation identity");
                Check(!CompanionUpdateShutdown.IsInstalled(target.Path), "test executable outside installed path is not admitted by product discovery");
                using (var signal = EventWaitHandle.OpenExisting(CompanionUpdateSignal.Name(target.Pid, target.Creation),
                    EventWaitHandleRights.ReadPermissions | EventWaitHandleRights.Synchronize))
                    Check(CompanionUpdateSignal.HasExactAccess(signal, new SecurityIdentifier(target.User.User)), "shutdown ACL grants only exact user and SYSTEM");
                Check(CompanionUpdateShutdown.TrySignal(target), "existing lifecycle channel signaled");
                Check(child.WaitForExit(6000) && child.ExitCode == 0 && target.Exited, "retained process exit confirmed");
                Check(File.ReadAllText(Path.Combine(root, "signal.txt")) == "signal\ncleanup\n", "signal performs normal cleanup without watchdog");
            }
            using (var child = Start("stalled", Path.Combine(root, "stalled.txt")))
            using (var target = CompanionUpdateSession.Target.Open(child.Id))
            {
                Check(CompanionUpdateShutdown.TrySignal(target), "stalled fixture receives channel signal");
                Thread.Sleep(150);
                Check(!target.Exited, "signal acknowledgement is not falsely reported as process exit");
                Check(child.WaitForExit(6000) && child.ExitCode == 0, "stalled fixture self-cleans without termination");
                Check(File.ReadAllText(Path.Combine(root, "stalled.txt")) == "watchdog\ncleanup\n", "stalled case retains truthful watchdog result");
            }
            using (var child = Start("legacy", Path.Combine(root, "legacy.txt")))
            using (var target = CompanionUpdateSession.Target.Open(child.Id))
            {
                Check(!CompanionUpdateShutdown.TrySignal(target), "legacy fixture has no lifecycle event");
                var user = CompanionUpdateSession.CurrentIdentity();
                if (user.Ordinary && System.Runtime.InteropServices.RuntimeInformation.IsOSPlatform(System.Runtime.InteropServices.OSPlatform.Windows))
                {
                    bool closed = false; Exception failure = null;
                    var worker = new Thread(() =>
                    {
                        try { closed = CompanionUpdateTray.Close(target, DateTime.UtcNow.AddSeconds(4).Ticks); }
                        catch (Exception error) { failure = error; }
                    }) { IsBackground = true };
                    worker.SetApartmentState(ApartmentState.MTA); worker.Start();
                    Check(worker.Join(7000), "UIA fixture client returns within deadline");
                    try { if (failure != null) throw failure; }
                    catch (InvalidOperationException error) when (error.Message.Contains("shell"))
                    { Console.WriteLine("Legacy tray exposure NOT PERFORMED: " + error.Message); closed = false; }
                    if (closed)
                    {
                        Check(File.ReadAllText(Path.Combine(root, "legacy.txt")) == "tray\ncleanup\n", "legacy menu invocation runs existing cleanup");
                        Console.WriteLine("PASS exact owned legacy tray exit with normal cleanup");
                    }
                    else if (failure == null) Check(false, "ordinary-user shell must close the owned legacy tray fixture");
                }
                else Console.WriteLine("Legacy tray exposure NOT PERFORMED: fixture host is not an ordinary-user UI session.");
                Check(child.WaitForExit(6000) && child.ExitCode == 0, "legacy fixture eventually self-cleans");
            }
            Console.WriteLine("Update lifecycle signal/provenance cases passed; legacy UI result reported separately.");
        }
        finally
        {
            foreach (var identity in owned)
            {
                try
                {
                    using (var child = Process.GetProcessById(identity.Item1))
                        if (child.StartTime.ToUniversalTime().ToFileTimeUtc() == identity.Item2
                            && !child.WaitForExit(8000)) throw new Exception("owned fixture self-exit deadline exceeded");
                }
                catch (ArgumentException) { } // the exact child has already exited
            }
            owned.Clear();
            // Only the three exact fixture receipts in this owned directory.
            foreach (var leaf in new[] { "signal.txt", "stalled.txt", "legacy.txt" }) File.Delete(Path.Combine(root, leaf));
            Directory.Delete(root, false);
        }
    }
    private static Process Start(string mode, string receipt)
    {
        var child = Process.Start(new ProcessStartInfo(Assembly.GetExecutingAssembly().Location,
            "--update-child " + mode + " \"" + receipt + "\"") { UseShellExecute = false, CreateNoWindow = true, RedirectStandardOutput = true });
        owned.Add(Tuple.Create(child.Id, child.StartTime.ToUniversalTime().ToFileTimeUtc()));
        if (child.StandardOutput.ReadLine() != "ready") throw new Exception("update fixture startup failed");
        return child;
    }
    private sealed class Fixture : ApplicationContext
    {
        private readonly System.Windows.Forms.Timer timer = new System.Windows.Forms.Timer { Interval = 50 };
        private readonly Stopwatch clock = Stopwatch.StartNew();
        private readonly CompanionInstance instance;
        private readonly NotifyIcon tray;
        private readonly ContextMenuStrip menu;
        private readonly string receipt, mode;
        private bool exiting;
        internal Fixture(string kind, string path)
        {
            mode = kind; receipt = path;
            if (mode != "legacy") instance = new CompanionInstance("update-fixture-" + Guid.NewGuid().ToString("N"));
            if (mode == "legacy")
            {
                menu = new ContextMenuStrip();
                menu.Items.Add("Open Westy", null, (s, e) => throw new Exception("unrelated Open invoked"));
                menu.Items.Add("Stop computer control", null, (s, e) => throw new Exception("unrelated Stop invoked"));
                menu.Items.Add("Resume computer checks", null, (s, e) => throw new Exception("unrelated Resume invoked"));
                menu.Items.Add("Exit companion", null, (s, e) => { File.AppendAllText(receipt, "tray\n"); ExitThread(); });
                tray = new NotifyIcon { Icon = SystemIcons.Application, Text = "Westy Companion", ContextMenuStrip = menu, Visible = true };
            }
            timer.Tick += (s, e) =>
            {
                if (mode != "stalled" && instance != null && instance.TakeUpdateRequest())
                { File.AppendAllText(receipt, "signal\n"); ExitThread(); }
                else if (clock.ElapsedMilliseconds >= (mode == "legacy" ? 5500 : 2000))
                { File.AppendAllText(receipt, "watchdog\n"); ExitThread(); }
            };
            timer.Start(); Console.WriteLine("ready"); Console.Out.Flush();
        }
        protected override void ExitThreadCore()
        {
            if (exiting) return; exiting = true;
            File.AppendAllText(receipt, "cleanup\n");
            timer.Stop(); timer.Dispose(); tray?.Dispose(); menu?.Dispose(); instance?.Dispose();
            base.ExitThreadCore();
        }
        internal void Finish() { ExitThreadCore(); }
    }
}
