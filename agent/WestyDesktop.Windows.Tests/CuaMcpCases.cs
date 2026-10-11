using System;
using System.Collections.Generic;
using System.Diagnostics;
using System.IO;
using System.Linq;
using System.Reflection;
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
    private static void Check(bool value, string label) { assertions++; if (!value) throw new Exception(label); }
    private static CuaCommand Command(string name, string value = "") => new CuaCommand {
        permissions = new CuaPermissions { browser = true, desktop = true, launch = true },
        method = "tools/call", params_json = Json.Serialize(new { name, arguments = new { session = "foreign", value } }) };
    private static CuaMcpClient Start(out EndpointRuntimeProcess child)
    {
        child = EndpointRuntimeProcess.StartRoot(new ProcessStartInfo(Assembly.GetExecutingAssembly().Location, "--fake-cua") {
            UseShellExecute = false, CreateNoWindow = true, RedirectStandardInput = true, RedirectStandardOutput = true,
            StandardOutputEncoding = new UTF8Encoding(false, true),
            WorkingDirectory = Path.GetDirectoryName(Assembly.GetExecutingAssembly().Location)
        });
        return CuaMcpClient.ForTest(child, "owned-fixture");
    }
    public static async Task<int> Run()
    {
        // Reproduce .NET Framework's redirected-stdin preamble on hosted UTF-8
        // consoles. Production must not change this process-global setting.
        Console.InputEncoding = new UTF8Encoding(true);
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
        using (var client = Start(out var child))
        {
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
        Console.WriteLine("PASS " + assertions + " Cua stdio/lifecycle assertions; no desktop acceptance claim.");
        return 0;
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
                if (name == "hang") { Thread.Sleep(Timeout.Infinite); return 1; }
                if (name == "wrong_id") id++;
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
