using System;
using System.Collections.Generic;
using System.Diagnostics;
using System.IO;
using System.Linq;
using System.Reflection;
using System.Security.AccessControl;
using System.Security.Principal;
using System.Text;
using System.Threading;
using System.Threading.Tasks;
using System.Web.Script.Serialization;
using EightWest.Desktop;
using EightWest.Endpoint;

// Exercise the production client with an owned stdio child. No driver, screen,
// input, installed Companion, broker, browser or user application is touched.
internal static class CuaMcpCases
{
    private static readonly JavaScriptSerializer Json = new JavaScriptSerializer { MaxJsonLength = 4000000 };
    private static int assertions;
    internal static async Task<int> CheckInstalledImage(string expected)
    {
        var install = Path.Combine(Environment.GetFolderPath(Environment.SpecialFolder.ProgramFiles), "8 West IT", "Agent");
        var store = new ModuleStore(install);
        var pin = ModulePins.ComputerUse;
        var info = CuaMcpClient.StartInfo(store);
        Check(string.Equals(info.FileName, Path.GetFullPath(expected), StringComparison.OrdinalIgnoreCase),
            "Cua resolved the expected installed image");
        var bundleDir = Path.Combine(install, pin.BundledDirectory);
        Check(info.WorkingDirectory == (string.Equals(expected, pin.BundledPath(install), StringComparison.OrdinalIgnoreCase) ? bundleDir : install),
            "Cua uses the working folder for the expected installed image");
        using (var client = CuaMcpClient.Start(new DesktopGrant(), store))
        using (var running = Process.GetProcessById(client.ProcessId))
        using (var deadline = new CancellationTokenSource(TimeSpan.FromSeconds(30)))
        {
            Console.WriteLine("Cua probe root PID " + client.ProcessId);
            _ = running.Handle;
            Check(string.Equals(running.MainModule.FileName, Path.GetFullPath(expected), StringComparison.OrdinalIgnoreCase),
                "the live driver process uses the resolved installed image");
            // Only negotiate MCP and read the tool catalog. This test never opens
            // a desktop session and never invokes a driver tool.
            await client.DiscoverTools(deadline.Token);
            try { using (File.Open(expected, FileMode.Open, FileAccess.Write, FileShare.ReadWrite)) { } return 1; }
            catch (IOException error) when ((error.HResult & 0xffff) == 32) { }
            client.Dispose();
            Check(running.WaitForExit(0), "the observed driver PID has exited when its client returns from disposal");
        }
        Console.WriteLine("PASS Cua MCP discovery, image lock and driver exit: " + expected + " (cwd " + info.WorkingDirectory + ")");
        return 0;
    }
    private sealed class SignalOnDispose : IDisposable
    {
        private readonly ManualResetEventSlim signal;
        internal SignalOnDispose(ManualResetEventSlim signal) { this.signal = signal; }
        public void Dispose() => signal.Set();
    }
    private sealed class HeldRelease : IDisposable
    {
        private readonly FileStream image;
        internal readonly ManualResetEventSlim Entered = new ManualResetEventSlim();
        internal readonly ManualResetEventSlim Finish = new ManualResetEventSlim();
        internal HeldRelease(FileStream image) { this.image = image; }
        public void Dispose() { Entered.Set(); Finish.Wait(); image.Dispose(); }
    }
    private static void Check(bool value, string label) { assertions++; if (!value) throw new Exception(label); }
    private static CuaCommand Command(string name, string value = "") => new CuaCommand {
        permissions = new CuaPermissions { browser = true, desktop = true, launch = true },
        method = "tools/call", params_json = Json.Serialize(new { name, arguments = new { session = "foreign", value } }) };
    private static CuaMcpClient Start(out EndpointRuntimeProcess child, string image = null)
    {
        image = image ?? Assembly.GetExecutingAssembly().Location;
        child = EndpointRuntimeProcess.StartRoot(new ProcessStartInfo(image, "--fake-cua") {
            WorkingDirectory = Path.GetDirectoryName(image)
        });
        return CuaMcpClient.ForTest(child, "owned-fixture");
    }
    public static async Task<int> Run()
    {
        // Reproduce .NET Framework's redirected-stdin preamble on hosted UTF-8
        // consoles. Production must not change this process-global setting.
        Console.InputEncoding = new UTF8Encoding(true);
        var owner = WindowsIdentity.GetCurrent().User;
        var acl = new DirectorySecurity();
        acl.SetAccessRuleProtection(true, false);
        acl.AddAccessRule(new FileSystemAccessRule(owner, FileSystemRights.FullControl,
            InheritanceFlags.ObjectInherit | InheritanceFlags.ContainerInherit, PropagationFlags.None, AccessControlType.Allow));
        var vendor = Directory.CreateDirectory(Path.Combine(Environment.CurrentDirectory, "milepost-cua-cwd-" + Guid.NewGuid().ToString("N")), acl);
        var fixture = vendor.CreateSubdirectory("Agent");
        try
        {
            var store = new ModuleStore(fixture.FullName, owner.Value);
            Check(CuaMcpClient.StartInfo(store).WorkingDirectory == fixture.FullName, "Cua uses the install folder when its bundled folder is missing");
            var bundle = fixture.CreateSubdirectory(ModulePins.ComputerUse.BundledDirectory);
            Check(CuaMcpClient.StartInfo(store).WorkingDirectory == bundle.FullName, "Cua keeps its bundled working folder when present");
            var pin = ModulePins.ComputerUse;
            var stored = pin.StorePath(fixture.FullName);
            using (store.Open(pin, true)) File.WriteAllText(stored, "inert path-selection fixture");
            var fromStore = CuaMcpClient.StartInfo(store);
            Check(fromStore.FileName == stored && fromStore.WorkingDirectory == fixture.FullName,
                "store Cua uses the checked install folder even when the bundled directory exists");
        }
        finally { vendor.Delete(true); }
        var native = new CuaPermissions { browser = false, desktop = true, launch = true };
        CuaMcpClient.EnforcePreferences("click", new Dictionary<string, object> { ["pid"] = Process.GetCurrentProcess().Id }, native);
        Check(true, "browser Deny preserves an exact native process target");
        foreach (var tool in new[] { "browser_tabs", "get_browser_state", "get_window_state" })
        {
            var denied = false;
            try { CuaMcpClient.EnforcePreferences(tool, new Dictionary<string, object>(), native); }
            catch (CuaPreferenceRefusal) { denied = true; }
            Check(denied, "existing browser Deny cannot become an unscoped browser/display request");
        }
        CuaMcpClient.EnforcePreferences("get_browser_state", new Dictionary<string, object>(), new CuaPermissions { browser = true, desktop = false });
        Check(true, "desktop Deny preserves browser-only observation");
        var image = Path.Combine(Path.GetTempPath(), "milepost-cua-exit-" + Guid.NewGuid().ToString("N") + ".exe");
        File.Copy(Assembly.GetExecutingAssembly().Location, image);
        using (var disposingClient = Start(out var disposingChild, image))
        using (var deadline = new CancellationTokenSource(TimeSpan.FromSeconds(10)))
        {
            await disposingClient.DiscoverTools(deadline.Token);
            var held = new HeldRelease(File.OpenRead(image));
            disposingChild.RetainUntilExit(held);
            var disposal = Task.Run(() => disposingClient.Dispose());
            try
            {
                Check(held.Entered.Wait(5000), "disposing the client ends its owned driver");
                Check(!disposal.Wait(100), "client disposal waits until the exited driver's image lease is released");
            }
            finally { held.Finish.Set(); await disposal; }
        }
        File.Delete(image);
        Check(!File.Exists(image), "the probe image can be deleted on the first attempt after client disposal");
        using (var client = Start(out var child))
        {
            var released = new System.Threading.ManualResetEventSlim();
            child.RetainUntilExit(new SignalOnDispose(released));
            Check(!released.IsSet, "image lease is retained while the child is running");
            await client.Initialize(CancellationToken.None);
            var unicode = "Exact café — 漢字 🚀\nsecond line";
            var reply = (Dictionary<string, object>)await client.Call(Command("echo", unicode), CancellationToken.None);
            var fields = (Dictionary<string, object>)reply["structuredContent"];
            Check((string)fields["session"] == "owned-fixture" && (string)fields["value"] == unicode, "UTF-8 input and owned session reach the child unchanged");
            Check(Console.InputEncoding.GetPreamble().Length == 3, "byte-exact process startup preserves the caller's console encoding");
            var huge = new string('x', 2000000);
            reply = (Dictionary<string, object>)await client.Call(Command("large"), CancellationToken.None);
            Check((string)reply["structuredContent"] == huge, "screenshot-sized response survives bounded chunk reads");
            var error = await client.Call(Command("background_failure"), CancellationToken.None);
            Check(CuaMcpClient.IsError(error) && Json.Serialize(error).Contains("background_unavailable"), "upstream error is preserved without replacement or retry");
            var simultaneous = await Task.WhenAll(Enumerable.Range(0, 3).Select(i => client.Call(Command("echo", i.ToString()), CancellationToken.None)));
            Check(simultaneous.Select(r => ((Dictionary<string, object>)((Dictionary<string, object>)r)["structuredContent"])["value"]).Cast<string>().SequenceEqual(new[] { "0", "1", "2" }), "one outstanding MCP request correlates each response");
            Check(await client.End() && child.HasExited, "normal completion acknowledges end_session and closes owned process");
            Check(released.Wait(5000), "exiting the owned process releases its image lease");
            released.Dispose();
        }
        using (var client = Start(out var child))
        {
            await client.Initialize(CancellationToken.None);
            var rejected = false;
            try { await client.Call(Command("wrong_id"), CancellationToken.None); }
            catch (IOException) { rejected = true; }
            Check(rejected && child.WaitForExit(2000), "wrong response identity aborts only the owned child");
            Check(!await client.End() && !await client.End(), "repeated cleanup after transport loss cannot claim session restoration");
        }
        using (var client = Start(out var child))
        {
            await client.Initialize(CancellationToken.None);
            using (var stop = new CancellationTokenSource(150))
            {
                var cancelled = false;
                try { await client.Call(Command("hang"), stop.Token); }
                catch (OperationCanceledException) { cancelled = true; }
                Check(cancelled && child.WaitForExit(2000), "explicit Stop cancels a pending response and ends its owned driver");
                Check(!await client.End(), "interrupted action remains cleanup-unconfirmed");
            }
        }
        using (var client = Start(out var child))
        {
            await client.Initialize(CancellationToken.None);
            await client.Call(Command("pause_input"), CancellationToken.None);
            using (var deadline = new CancellationTokenSource(150))
            {
                var cancelled = false;
                try { await client.Call(Command("echo", new string('x', 55000)), deadline.Token); }
                catch (OperationCanceledException) { cancelled = true; }
                Check(cancelled && child.WaitForExit(2000), "deadline terminates the owned child even when its stdin stops draining");
                Check(!await client.End(), "blocked-write cancellation cannot claim cleanup confirmation");
            }
        }
        await StepCases();
        Console.WriteLine("PASS " + assertions + " Cua stdio/lifecycle assertions; no desktop acceptance claim.");
        return 0;
    }
    // One claimed call: what is known afterwards, and whether the driver survived it.
    private static async Task StepCases()
    {
        var quick = TimeSpan.FromMilliseconds(150);
        var starting = new TaskCompletionSource<bool>(); var cancelled = new TaskCompletionSource<bool>(); cancelled.SetCanceled();
        Check(CuaStep.StartFailed(Task.FromException(new IOException("cua_protocol_invalid"))) && CuaStep.StartFailed(cancelled.Task)
            && !CuaStep.StartFailed(Task.CompletedTask) && !CuaStep.StartFailed(starting.Task) && !CuaStep.StartFailed(null),
            "a driver whose start failed is replaced before the first action; one still starting or ready is kept");
        Check(CuaStep.Tool(Command("get_window_state")) == "get_window_state" && CuaStep.Tool(new CuaCommand { method = "tools/list", params_json = "{}" }) == null
            && CuaStep.Tool(new CuaCommand { method = "tools/call", params_json = "[" }) == null && CuaStep.Tool(new CuaCommand { method = "tools/call", params_json = "{\"arguments\":{\"name\":\"click\"}}" }) == null,
            "the tool is read only from the call's own name");
        using (var client = Start(out var child))
        {
            await client.Initialize(CancellationToken.None);
            var done = await CuaStep.Run(client, Command("echo", "ok"), 60, CancellationToken.None);
            Check(done.Result.state == "returned" && !done.DriverLost && done.Result.reason == null && done.Result.response != null, "an answered call returns its response and keeps the driver");
            var denied = Command("get_browser_state"); denied.permissions = new CuaPermissions { browser = false, desktop = true, launch = true };
            var refusal = await CuaStep.Run(client, denied, 60, CancellationToken.None);
            Check(refusal.Result.state == "refused" && refusal.Result.reason == "tool_restriction" && !refusal.DriverLost, "a preference refusal is never sent and keeps the driver");
            var malformed = await CuaStep.Run(client, new CuaCommand { method = "tools/call", params_json = "[]", permissions = denied.permissions }, 60, CancellationToken.None);
            Check(malformed.Result.state == "refused" && malformed.Result.reason == "cua_parameters_invalid" && !malformed.DriverLost, "unusable parameters are never sent and keep the driver");
            done = await CuaStep.Run(client, Command("echo", "still alive"), 60, CancellationToken.None);
            Check(done.Result.state == "returned" && client.Alive, "the same driver takes the next call after a refusal");
            var started = Stopwatch.StartNew();
            var read = await CuaStep.Run(client, Command("get_window_state", "hang"), 60, CancellationToken.None, quick);
            Check(read.Result.state == "refused" && read.Result.reason == "cua_read_timeout" && read.Result.response == null && read.DriverLost
                && started.ElapsedMilliseconds < 5000 && child.WaitForExit(2000) && !client.Alive,
                "a read that does not answer is a failed read, not an unknown outcome, and ends only its own driver");
        }
        using (var client = Start(out var child))
        {
            await client.Initialize(CancellationToken.None);
            var done = await CuaStep.Run(client, Command("get_window_state", "after"), 60, CancellationToken.None);
            Check(done.Result.state == "returned" && !done.DriverLost, "a fresh driver answers the next read after a failed one");
            var action = await CuaStep.Run(client, Command("hang"), 60, CancellationToken.None, quick);
            Check(action.Result.state == "unknown" && action.Result.reason == "cua_interrupted" && action.DriverLost && child.WaitForExit(2000),
                "an action that does not answer may have happened: its outcome stays unknown");
        }
        using (var client = Start(out var child))
        {
            await client.Initialize(CancellationToken.None);
            var lost = await CuaStep.Run(client, Command("get_window_state", "wrong_id"), 60, CancellationToken.None);
            Check(lost.Result.state == "refused" && lost.Result.reason == "cua_response_mismatch" && lost.DriverLost && child.WaitForExit(2000),
                "a read the driver answered wrongly is a failed read with the driver's own reason");
        }
        using (var client = Start(out var child))
        using (var stop = new CancellationTokenSource(150))
        {
            await client.Initialize(CancellationToken.None);
            var stopped = await CuaStep.Run(client, Command("get_window_state", "hang"), 60, stop.Token);
            Check(stopped.Result.state == "unknown" && stopped.DriverLost && child.WaitForExit(2000), "Stop during a read is never reported as a read that merely failed");
        }
        // The read a v2 command carries: after the action, once, and never at the action's expense.
        Func<string, object, CuaCommand> acting = (name, arguments) => new CuaCommand { contract = CuaCommand.VersionV2,
            permissions = new CuaPermissions { browser = true, desktop = true, launch = true },
            method = "tools/call", params_json = Json.Serialize(new { name, arguments }) };
        Func<CuaCommand, string, string, int, CuaCommand> reading = (command, tool, value, settle) =>
        { command.observe = new CuaObserve { params_json = Json.Serialize(new { name = tool, arguments = new { value } }), settle_ms = settle }; return command; };
        Func<object, string> seen = observation => observation is Dictionary<string, object> fields && fields["structuredContent"] is Dictionary<string, object> content
            ? content["value"] as string : null;
        using (var client = Start(out var child))
        {
            await client.Initialize(CancellationToken.None);
            var started = Stopwatch.StartNew();
            var both = await CuaStep.Run(client, reading(acting("echo", new { value = "acted" }), "get_window_state", "screen", 200), 60, CancellationToken.None);
            Check(both.Result.state == "returned" && !both.DriverLost && seen(both.Result.response) == "acted" && seen(both.Result.Observation) == "screen"
                && started.ElapsedMilliseconds >= 190, "the read runs after the action and its settle time, and both come back together");
            Check(both.Result.Wire().Count == 10 && seen(both.Result.Wire()["observation"]) == "screen", "the v2 result carries the read on the wire");
            var failed = await CuaStep.Run(client, reading(acting("background_failure", new { value = "" }), "get_window_state", "screen", 0), 60, CancellationToken.None);
            Check(failed.Result.state == "returned" && CuaMcpClient.IsError(failed.Result.response) && failed.Result.Observation == null && !failed.DriverLost,
                "an action the driver reported as failed is not followed by a read");
            var acted = await CuaStep.Run(client, reading(acting("echo", new { value = "acted" }), "click", "second action", 0), 60, CancellationToken.None);
            Check(acted.Result.state == "returned" && acted.Result.Observation == null && !acted.DriverLost, "a read slot can never run a second action");
            var browser = reading(acting("echo", new { pid = Process.GetCurrentProcess().Id, value = "acted" }), "get_browser_state", "page", 0);
            browser.permissions = new CuaPermissions { browser = false, desktop = true, launch = true };
            var denied = await CuaStep.Run(client, browser, 60, CancellationToken.None);
            Check(denied.Result.state == "returned" && denied.Result.Observation == null && !denied.DriverLost && client.Alive,
                "the person's browser Deny refuses the read and leaves the action's result alone");
            using (var stop = new CancellationTokenSource(150))
            {
                var halted = await CuaStep.Run(client, reading(acting("echo", new { value = "acted" }), "get_window_state", "screen", 3000), 60, stop.Token);
                Check(halted.Result.state == "returned" && halted.Result.Observation == null && !halted.DriverLost && client.Alive,
                    "Stop during the settle time sends no read and leaves the driver to the normal cleanup");
            }
            var hung = await CuaStep.Run(client, reading(acting("echo", new { value = "acted" }), "get_window_state", "hang", 0), 60, CancellationToken.None, TimeSpan.FromMilliseconds(150));
            Check(hung.Result.state == "returned" && seen(hung.Result.response) == "acted" && hung.Result.Observation == null && hung.DriverLost && child.WaitForExit(2000),
                "a read that does not answer costs only the read: the action's result still returns");
        }
        var late = reading(acting("echo", new { value = "acted" }), "get_window_state", "screen", 0);
        using (var client = Start(out var child))
        {
            await client.Initialize(CancellationToken.None);
            var short1 = await CuaStep.Run(client, late, 1, CancellationToken.None);
            Check(short1.Result.state == "returned" && short1.Result.Observation == null && !short1.DriverLost, "a command with no time left for a read returns the action alone");
        }
    }
    public static int Fake()
    {
        Console.InputEncoding = new UTF8Encoding(false, true);
        Console.OutputEncoding = new UTF8Encoding(false, true);
        string line;
        while ((line = Console.ReadLine()) != null)
        {
            var request = Json.Deserialize<Dictionary<string, object>>(line);
            var id = Convert.ToInt64(request["id"]); var method = (string)request["method"];
            var parameters = (Dictionary<string, object>)request["params"];
            object result;
            if (method == "initialize") result = new { protocolVersion = "2025-06-18", capabilities = new { }, serverInfo = new { name = "fixture", version = "1" } };
            else if (method == "tools/list") result = new { tools = new[] { "echo", "large", "background_failure", "wrong_id", "hang", "start_session", "end_session" }
                .Select(name => new { name, inputSchema = new { type = "object", properties = new { session = new { type = "string" } } } }).ToArray() };
            else
            {
                var name = (string)parameters["name"]; var arguments = (Dictionary<string, object>)parameters["arguments"];
                var behavior = arguments.TryGetValue("value", out var value) ? value as string : null;
                if (name == "hang" || behavior == "hang") { Thread.Sleep(Timeout.Infinite); return 1; }
                if (name == "wrong_id" || behavior == "wrong_id") id++;
                result = name == "background_failure" ? (object)new { isError = true, content = new[] { new { type = "text", text = "background_unavailable" } } }
                    : name == "large" ? new { structuredContent = new string('x', 2000000) }
                    : new { structuredContent = arguments, isError = false };
            }
            Console.WriteLine(Json.Serialize(new { jsonrpc = "2.0", id, result }));
            Console.Out.Flush();
            if (method == "tools/call" && (string)parameters["name"] == "pause_input") Thread.Sleep(Timeout.Infinite);
        }
        return 0;
    }
}
