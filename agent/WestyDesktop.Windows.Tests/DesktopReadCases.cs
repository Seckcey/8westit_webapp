using System;
using System.Diagnostics;
using System.Collections.Generic;
using System.Reflection;
using System.Threading;
using System.Threading.Tasks;
using System.Windows.Automation;
using System.Windows.Automation.Provider;
using System.Windows.Forms;
using EightWest.Desktop;

// The only UIA target is our own hidden fixture window. No desktop enumeration,
// screenshot, focus change, keyboard/mouse input, agent or backend is involved.
internal static class DesktopReadCases
{
    private sealed class FixtureWindow : Form, IRawElementProviderSimple
    {
        private readonly EventWaitHandle entered, release;
        internal FixtureWindow(string name)
        {
            entered = EventWaitHandle.OpenExisting(name + "-entered");
            release = EventWaitHandle.OpenExisting(name + "-release");
            Text = "Westy read fixture"; ShowInTaskbar = false;
        }
        protected override void WndProc(ref Message m)
        {
            if (m.Msg == 0x003d && m.LParam.ToInt64() == AutomationInteropProvider.RootObjectId)
            {
                m.Result = AutomationInteropProvider.ReturnRawElementProvider(Handle, m.WParam, m.LParam, this);
                return;
            }
            base.WndProc(ref m);
        }
        public ProviderOptions ProviderOptions => ProviderOptions.ServerSideProvider;
        public IRawElementProviderSimple HostRawElementProvider => AutomationInteropProvider.HostProviderFromHandle(Handle);
        public object GetPatternProvider(int patternId) => null;
        public object GetPropertyValue(int propertyId)
        {
            if (propertyId == AutomationElementIdentifiers.NameProperty.Id)
            {
                entered.Set();
                if (!release.WaitOne(15000)) throw new TimeoutException("Fixture release missing");
                return "Westy read fixture";
            }
            if (propertyId == AutomationElementIdentifiers.ControlTypeProperty.Id) return ControlType.Window.Id;
            if (propertyId == AutomationElementIdentifiers.IsControlElementProperty.Id
                || propertyId == AutomationElementIdentifiers.IsContentElementProperty.Id) return true;
            return null;
        }
    }

    internal static int Provider(string name)
    {
        using (var window = new FixtureWindow(name))
        {
            Console.WriteLine(window.Handle.ToInt64()); Console.Out.Flush();
            // Exit without killing even when a provider call is held on its STA.
            Task.Run(() => { Console.ReadLine(); window.BeginInvoke(new Action(Application.ExitThread)); });
            Application.Run();
        }
        return 0;
    }

    internal static int Reproduce()
    {
        var name = "Local\\WestyReadFixture-" + Guid.NewGuid().ToString("N");
        using (var entered = new EventWaitHandle(false, EventResetMode.ManualReset, name + "-entered"))
        using (var release = new EventWaitHandle(false, EventResetMode.ManualReset, name + "-release"))
        using (var provider = Process.Start(new ProcessStartInfo(Assembly.GetExecutingAssembly().Location,
            "--read-provider " + name) { UseShellExecute = false, CreateNoWindow = true,
                RedirectStandardInput = true, RedirectStandardOutput = true }))
        {
            try
            {
                var ready = provider.StandardOutput.ReadLineAsync();
                if (!ready.Wait(5000) || !long.TryParse(ready.Result, out var handle)) throw new Exception("Fixture did not start");
                var reads = new BoundedDesktopReads(750);
                var watch = Stopwatch.StartNew();
                var first = reads.Run(allowed => AutomationElement.FromHandle(new IntPtr(handle)).Current.Name, () => true);
                if (!entered.WaitOne(5000)) throw new Exception("UIA did not enter the fixture's native provider");
                var firstReason = Reason(first);
                var nextReason = Reason(reads.Run(allowed => "next inventory", () => true));
                var laterReason = Reason(reads.Run(allowed => "new task", () => true));
                Console.WriteLine("Native provider held; first=" + firstReason + "; next=" + nextReason
                    + "; later=" + laterReason + "; elapsed_ms=" + watch.ElapsedMilliseconds);
                if (firstReason != "observation_timeout" || nextReason != "observation_busy" || laterReason != "observation_busy")
                    throw new Exception("Expected read-slot poisoning was not reproduced");
                release.Set();
                var recovered = reads.Run(allowed => "recovered", () => true).GetAwaiter().GetResult();
                if (recovered != "recovered") throw new Exception("Owning read did not release");
                Console.WriteLine("PASS: only provider return recovers the original slot");
                return 0;
            }
            finally
            {
                release.Set(); provider.StandardInput.WriteLine(); provider.StandardInput.Flush();
                if (!provider.WaitForExit(5000)) throw new Exception("Task-owned fixture did not exit");
            }
        }
    }

    private static string Reason<T>(Task<T> task)
    {
        try { task.GetAwaiter().GetResult(); return "completed"; }
        catch (InvalidOperationException error) { return error.Message; }
    }

    internal static void Client()
    {
        DesktopReadProcess.Serve(wire => wire == "large" ? new string('x', DesktopReadProcess.ResponseLimit + 1)
            : wire.StartsWith("echo:") ? wire.Substring(5)
            : AutomationElement.FromHandle(new IntPtr(long.Parse(wire))).Current.Name);
    }

    private sealed class Fixture : IDisposable
    {
        internal readonly EventWaitHandle Entered, Release;
        internal readonly Process Process;
        internal readonly long Handle;
        internal Fixture(bool held)
        {
            var name = "Local\\WestyReadFixture-" + Guid.NewGuid().ToString("N");
            Entered = new EventWaitHandle(false, EventResetMode.ManualReset, name + "-entered");
            Release = new EventWaitHandle(!held, EventResetMode.ManualReset, name + "-release");
            Process = System.Diagnostics.Process.Start(new ProcessStartInfo(Assembly.GetExecutingAssembly().Location,
                "--read-provider " + name) { UseShellExecute = false, CreateNoWindow = true,
                    RedirectStandardInput = true, RedirectStandardOutput = true });
            var ready = Process.StandardOutput.ReadLineAsync();
            if (!ready.Wait(5000) || !long.TryParse(ready.Result, out Handle)) throw new Exception("Fixture did not start");
        }
        public void Dispose()
        {
            Release.Set(); Process.StandardInput.WriteLine(); Process.StandardInput.Flush();
            if (!Process.WaitForExit(5000)) throw new Exception("Task-owned provider did not exit");
            Process.Dispose(); Entered.Dispose(); Release.Dispose();
        }
    }

    private static bool Exited(int id)
    {
        try { using (var process = Process.GetProcessById(id)) return process.HasExited; }
        catch (ArgumentException) { return true; }
    }

    internal static int Isolation(string executable = null)
    {
        using (var blocked = new Fixture(true))
        using (var healthy = new Fixture(false))
        {
            var children = new List<int>(); var starts = 0;
            Action<int> started = id =>
            {
                lock (children)
                {
                    foreach (var previous in children) if (!Exited(previous)) throw new Exception("Readers overlapped");
                    children.Add(id); Interlocked.Increment(ref starts);
                }
            };
            var reads = new BoundedDesktopReads(1000);
            Func<string, Func<bool>, string> run = (wire, allowed) => DesktopReadProcess.Run(wire, allowed,
                Assembly.GetExecutingAssembly().Location, "--read-client", started);
            var first = reads.Run(allowed => run(blocked.Handle.ToString(), allowed), () => true);
            if (!blocked.Entered.WaitOne(5000)) throw new Exception("Real UIA provider was not entered");
            if (Reason(first) != "observation_timeout") throw new Exception("Held UIA read did not time out");
            var next = reads.Run(allowed => run(healthy.Handle.ToString(), allowed), () => true).GetAwaiter().GetResult();
            if (next != "Westy read fixture" || blocked.Release.WaitOne(0)) throw new Exception("Fresh native read failed while old provider held");
            var authorized = true;
            var interrupted = reads.Run(allowed => run(blocked.Handle.ToString(), allowed), () => Volatile.Read(ref authorized));
            if (!SpinWait.SpinUntil(() => Volatile.Read(ref starts) >= 3, 1000)) throw new Exception("Cancellation reader did not start");
            Volatile.Write(ref authorized, false);
            if (Reason(interrupted) != "observation_cancelled") throw new Exception("Stop did not cancel its child");
            next = reads.Run(allowed => run(healthy.Handle.ToString(), allowed), () => true).GetAwaiter().GetResult();
            if (next != "Westy read fixture") throw new Exception("New task could not read after Stop");
            if (Reason(reads.Run(allowed => run("large", allowed), () => true)) != "observation_unavailable")
                throw new Exception("Oversized child response accepted");
            const string unicode = "café 日本語 👋 e\u0301";
            if (reads.Run(allowed => run("echo:" + unicode, allowed), () => true).GetAwaiter().GetResult() != unicode)
                throw new Exception("Reader pipe changed Unicode text");
            if (executable != null)
            {
                // Exercise the shipped WinExe entrypoint and JSON DTO on our
                // hidden window. It must refuse the nonforeground target without
                // reading another window or starting the Companion UI/broker.
                var wire = "{\"operation\":\"observe\",\"window\":\"" + healthy.Handle
                    + "\",\"process\":" + healthy.Process.Id
                    + ",\"application\":\"WestyDesktop.Windows.Tests\",\"general\":true}";
                var reply = reads.Run(allowed => DesktopReadProcess.Run(wire, allowed,
                    System.IO.Path.GetFullPath(executable), "--desktop-read", started), () => true).GetAwaiter().GetResult();
                if (!reply.Contains("\"reason\":\"target_changed\"") || !reply.Contains("\"browser_url\":")
                    || !reply.Contains("\"process_id\":" + healthy.Process.Id))
                    throw new Exception("Production reader entrypoint did not return its honest target refusal");
            }
            foreach (var child in children) if (!Exited(child)) throw new Exception("Reader left behind");
            Console.WriteLine("PASS: actual UIA timeout -> fresh UIA read while original provider stays held; Stop -> fresh task; bounded response; "
                + children.Count + " exact owned readers exited; peak one reader");
            return 0;
        }
    }
}
