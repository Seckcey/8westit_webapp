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
        internal Fixture(bool held, string executable = null)
        {
            var name = "Local\\WestyReadFixture-" + Guid.NewGuid().ToString("N");
            Entered = new EventWaitHandle(false, EventResetMode.ManualReset, name + "-entered");
            Release = new EventWaitHandle(!held, EventResetMode.ManualReset, name + "-release");
            Process = System.Diagnostics.Process.Start(new ProcessStartInfo(executable ?? Assembly.GetExecutingAssembly().Location,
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

    internal static int Clock(string executable)
    {
        // Load the actual companion's observer and launch its real reader. The
        // hidden fixture cannot be focused, captured, or receive input. Only the
        // parent gets a synthetic authenticated clock; the child has wall time.
        var assembly = Assembly.LoadFrom(System.IO.Path.GetFullPath(executable));
        var contract = assembly.GetType("EightWest.Desktop.DesktopContract", true);
        var clock = contract.GetField("Clock", BindingFlags.Static | BindingFlags.NonPublic).GetValue(null);
        var clockType = clock.GetType();
        var observerType = assembly.GetType("EightWest.Desktop.DesktopObserver", true);
        var observer = Activator.CreateInstance(observerType, new object[] { 2500 });
        var capture = observerType.GetMethod("Observe", BindingFlags.Instance | BindingFlags.NonPublic);
        using (var fixture = new Fixture(false))
        {
            var target = Activator.CreateInstance(assembly.GetType("EightWest.Desktop.WindowChoice", true));
            target.GetType().GetProperty("Handle").SetValue(target, new IntPtr(fixture.Handle));
            target.GetType().GetProperty("ProcessId").SetValue(target, fixture.Process.Id);
            target.GetType().GetProperty("Application").SetValue(target, "WestyDesktop.Windows.Tests");
            foreach (var skew in new[] { -9L, 9L, -86400L, 86400L })
            {
                var pairing = Guid.NewGuid().ToString("N");
                clockType.GetMethod("Bind").Invoke(clock, new object[] { pairing });
                var ticks = Stopwatch.GetTimestamp();
                var server = DateTimeOffset.UtcNow.ToUnixTimeMilliseconds() - skew * 1000;
                clockType.GetMethod("Sample").Invoke(clock, new object[] { pairing, server, ticks, ticks });
                var before = (long)clockType.GetProperty("Now").GetValue(clock);
                var result = capture.Invoke(observer, new object[] { target, false, (Func<bool>)(() => true), true, null, null });
                var observed = (long)result.GetType().GetProperty("observed_at").GetValue(result);
                var reason = (string)result.GetType().GetProperty("reason").GetValue(result);
                var after = (long)clockType.GetProperty("Now").GetValue(clock);
                Console.WriteLine("Reader clock: local_skew_seconds=" + skew + " parent_before=" + before
                    + " observed=" + observed + " parent_after=" + after + " reason=" + reason);
                if (reason != "target_changed") throw new Exception("Real reader did not return the hidden target refusal");
                if (observed < before || observed > after)
                    throw new Exception("Reader replaced authenticated capture time with its unsynchronized wall clock");
                // Retaining this view cannot renew it when the parent clock advances.
                var later = Stopwatch.GetTimestamp();
                clockType.GetMethod("Sample").Invoke(clock, new object[] { pairing, (after + 16) * 1000, later, later });
                if ((long)clockType.GetProperty("Now").GetValue(clock) - observed < 16)
                    throw new Exception("Old capture did not retain its original age");
            }
        }
        Console.WriteLine("PASS: real child observations keep parent capture time with skew in both directions; old views still expire");
        return 0;
    }

    private static Func<Task<T>> LaunchCapture<T>(Func<object> capture)
        => () => Task.FromResult((T)capture());

    internal static int Launch(string executable)
    {
        var assembly = Assembly.LoadFrom(System.IO.Path.GetFullPath(executable));
        object Make(string name) => Activator.CreateInstance(assembly.GetType("EightWest.Desktop." + name, true));
        void Set(object value, string name, object field) => value.GetType().GetProperty(name).SetValue(value, field);
        object Get(object value, string name) => value.GetType().GetProperty(name).GetValue(value);
        var directory = System.IO.Path.Combine(System.IO.Path.GetTempPath(), "WestyLaunch-" + Guid.NewGuid().ToString("N"));
        System.IO.Directory.CreateDirectory(directory);
        var application = "WestyLaunch-" + Guid.NewGuid().ToString("N").Substring(0, 8);
        var copy = System.IO.Path.Combine(directory, application + ".exe");
        var receipt = System.IO.Path.Combine(directory, "literal argument receipt.txt");
        System.IO.File.Copy(Assembly.GetExecutingAssembly().Location, copy);
        try
        {
            using (var fixture = new Fixture(false, copy))
            {
                var now = DateTimeOffset.UtcNow.ToUnixTimeSeconds();
                var grant = Make("DesktopGrant");
                foreach (var name in new[] { "session_id", "task_id", "conversation_id", "epoch" }) Set(grant, name, Guid.NewGuid().ToString("N"));
                Set(grant, "contract", "westy-desktop-v2"); Set(grant, "expires_at", now + 300);
                Set(grant, "origin_channel", "companion"); Set(grant, "subject", "t2u3"); Set(grant, "display_name", "Fixture");
                Set(grant, "device_name", "Synthetic Windows fixture"); Set(grant, "intent", "Launch the owned fixture once");
                Set(grant, "allowed_origins", new string[0]);
                var gate = Make("SessionGate");
                gate.GetType().GetMethod("StartAuthorizedTask").Invoke(gate, new[] { grant, (object)now });
                var observer = Activator.CreateInstance(assembly.GetType("EightWest.Desktop.DesktopObserver", true), new object[] { 2500 });
                var executor = Activator.CreateInstance(assembly.GetType("EightWest.Desktop.DesktopInputExecutor", true), new[] { gate, observer, null });
                var window = Make("DesktopWindow");
                Set(window, "window", fixture.Handle.ToString()); Set(window, "process_id", fixture.Process.Id); Set(window, "application", application);
                var image = executor.GetType().GetMethod("ReadWindowExecutable", BindingFlags.Static | BindingFlags.NonPublic);
                if (image != null)
                {
                    if ((string)image.Invoke(null, new[] { window }) != copy) throw new Exception("Actual same-session image was not resolved");
                    Set(window, "window", "1");
                    if (image.Invoke(null, new[] { window }) != null) throw new Exception("Changed window identity supplied an image");
                    Set(window, "window", fixture.Handle.ToString()); Set(window, "application", "different");
                    if (image.Invoke(null, new[] { window }) != null) throw new Exception("Different application supplied an image");
                    Set(window, "application", application);
                }
                var inventory = Make("DesktopWindowInventory");
                Set(inventory, "inventory_id", Guid.NewGuid().ToString("N")); Set(inventory, "observed_at", now - 18);
                Set(inventory, "windows", Array.CreateInstance(window.GetType(), 0));
                // The owned hidden window is the only capture fixture. This tests
                // the production async launch path without enumerating the user's
                // desktop or changing foreground/input. Path resolution must use
                // this new evidence, not the older empty reviewed inventory.
                var fresh = Make("DesktopWindowInventory");
                Set(fresh, "inventory_id", Guid.NewGuid().ToString("N")); Set(fresh, "observed_at", now);
                var windows = Array.CreateInstance(window.GetType(), 1); windows.SetValue(window, 0); Set(fresh, "windows", windows);
                var action = Make("DesktopAction");
                foreach (var name in new[] { "contract", "session_id", "task_id", "epoch" }) Set(action, name, Get(grant, name));
                Set(action, "action_id", Guid.NewGuid().ToString("N")); Set(action, "observation_id", Get(inventory, "inventory_id"));
                Set(action, "expires_at", now + 30); Set(action, "kind", "launch"); Set(action, "window", "0");
                Set(action, "text", application + ".exe"); Set(action, "review_decision", "ordinary");
                const string literal = "literal & punctuation %PATH%";
                Set(action, "url", "--launch-proof \"" + receipt + "\" \"" + literal + "\"");
                Exception captureError = null; Action duringCapture = null; var captures = 0;
                Func<object> capture = () => { captures++; if (captureError != null) throw captureError; duringCapture?.Invoke(); return fresh; };
                var captureDelegate = typeof(DesktopReadCases).GetMethod("LaunchCapture", BindingFlags.Static | BindingFlags.NonPublic)
                    .MakeGenericMethod(inventory.GetType()).Invoke(null, new object[] { capture });
                object Run()
                {
                    var pending = (Task)executor.GetType().GetMethod("Launch").Invoke(executor, new[] { action, inventory, captureDelegate });
                    pending.GetAwaiter().GetResult();
                    return pending.GetType().GetProperty("Result").GetValue(pending);
                }
                void Refused(string reason)
                {
                    var result = Run();
                    if ((string)Get(result, "state") != "refused" || (string)Get(result, "reason") != reason)
                        throw new Exception("Expected launch refusal: " + reason);
                }
                foreach (var reason in new[] { "observation_busy", "observation_timeout", "observation_cancelled", "desktop_locked" })
                { captureError = new InvalidOperationException(reason); Refused(reason); }
                captureError = null;
                Set(fresh, "observed_at", now - 16); Refused("window_inventory_stale");
                Set(fresh, "observed_at", now); Set(fresh, "inventory_id", Get(inventory, "inventory_id")); Refused("window_inventory_stale");
                Set(fresh, "inventory_id", Guid.NewGuid().ToString("N"));
                Set(action, "observation_id", Guid.NewGuid().ToString("N")); Refused("window_inventory_stale");
                Set(action, "observation_id", Get(inventory, "inventory_id"));
                duringCapture = () => gate.GetType().GetMethod("Stop").Invoke(gate, new object[] { "native_stop" });
                Refused("inactive"); duringCapture = null;
                gate.GetType().GetMethod("StartAuthorizedTask").Invoke(gate, new[] { grant, (object)now });
                if (System.IO.File.Exists(receipt)) throw new Exception("Failed/stale/mismatched capture or Stop launched a process");
                Set(action, "observation_id", Get(inventory, "inventory_id"));
                var launched = Run();
                Console.WriteLine("Actual bare-name launch: state=" + Get(launched, "state") + " reason=" + Get(launched, "reason"));
                if ((string)Get(launched, "state") != "executed") throw new Exception("Actual process image did not launch outside PATH");
                if ((long)Get(inventory, "observed_at") != now - 18 || captures != 9)
                    throw new Exception("Launch skipped its new capture or renewed the original evidence");
                if (!SpinWait.SpinUntil(() => System.IO.File.Exists(receipt) && new System.IO.FileInfo(receipt).Length > 0, 5000))
                    throw new Exception("Launched fixture did not return its literal-argument receipt");
                var content = System.IO.File.ReadAllText(receipt); var split = content.IndexOf('\n');
                if (split < 1 || content.Substring(split + 1) != literal) throw new Exception("Launch reinterpreted literal arguments");
                try { using (var child = Process.GetProcessById(int.Parse(content.Substring(0, split))))
                    if (!child.WaitForExit(5000)) throw new Exception("Owned launch child did not exit"); }
                catch (ArgumentException) { /* The recorded child already exited. */ }
                Refused("action_already_claimed");
                gate.GetType().GetMethod("Stop").Invoke(gate, new object[] { "native_stop" });
                Set(action, "action_id", Guid.NewGuid().ToString("N")); Refused("inactive");
                if (System.IO.File.ReadAllText(receipt) != content) throw new Exception("One-shot launch was repeated");
            }
            Console.WriteLine("PASS: slow-reviewed launch acquires distinct evidence and resolves the actual non-PATH same-session image once; failed/stale/retimed/mismatched capture, replay and Stop refuse; literal arguments preserved");
            return 0;
        }
        finally
        {
            if (System.IO.File.Exists(receipt)) System.IO.File.Delete(receipt);
            System.IO.File.Delete(copy); System.IO.Directory.Delete(directory);
        }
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
