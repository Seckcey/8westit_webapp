using System;
using System.Collections.Generic;
using System.IO;
using System.Linq;
using System.Net;
using System.Net.Http;
using System.Reflection;
using System.Runtime.Serialization;
using System.Threading;
using System.Threading.Tasks;
using System.Windows.Forms;

// Calls the actual production Poll/CheckLease/transport/gate, without constructing
// the application context (no timers, hooks, WebView, pairing, providers or input).
internal static class DesktopConnectionCases
{
    private const BindingFlags Fields = BindingFlags.Instance | BindingFlags.NonPublic;
    private static readonly string Pair = new string('a', 32), TaskId = new string('b', 32), Epoch = new string('c', 32);
    private static object Get(object value, string name) => value.GetType().GetProperty(name).GetValue(value);
    private static void Set(object value, string name, object field) => value.GetType().GetField(name, Fields).SetValue(value, field);
    private static object Call(object value, string name, params object[] args) => value.GetType().GetMethod(name).Invoke(value, args);
    private static void Check(bool value, string message) { if (!value) throw new Exception(message); }
    private static HttpResponseMessage Reply(string body, HttpStatusCode status = HttpStatusCode.OK)
        => new HttpResponseMessage(status) { Content = new StringContent(body) };

    private sealed class HttpFixture : HttpMessageHandler
    {
        internal readonly List<string> Operations = new List<string>();
        internal Func<string, Task<HttpResponseMessage>> Respond;
        protected override async Task<HttpResponseMessage> SendAsync(HttpRequestMessage request, CancellationToken cancellation)
        {
            var wire = await request.Content.ReadAsStringAsync();
            var operation = new[] { "poll", "lease", "stop", "result", "connection" }
                .Single(name => wire.Contains("\"operation\":\"" + name + "\""));
            Operations.Add(operation);
            return await Respond(operation);
        }
    }

    internal static int Run(string executable)
    {
        var assembly = Assembly.LoadFrom(Path.GetFullPath(executable));
        var contextType = assembly.GetType("EightWest.Desktop.CompanionContext", true);
        var gateType = assembly.GetType("EightWest.Desktop.SessionGate", true);
        var grantType = assembly.GetType("EightWest.Desktop.DesktopGrant", true);
        var transportType = assembly.GetType("EightWest.Desktop.NativeTransport", true);
        var diagnostics = assembly.GetType("EightWest.Desktop.CompanionDiagnostics", true);
        var clock = assembly.GetType("EightWest.Desktop.DesktopContract", true).GetField("Clock", BindingFlags.Static | BindingFlags.NonPublic).GetValue(null);
        Call(clock, "Bind", Pair);
        var now = DateTimeOffset.UtcNow.ToUnixTimeSeconds();
        var gate = Activator.CreateInstance(gateType);
        var grant = Activator.CreateInstance(grantType);
        foreach (var item in new Dictionary<string, object> {
            ["contract"] = "westy-desktop-v2", ["session_id"] = Pair, ["task_id"] = TaskId, ["epoch"] = Epoch,
            ["conversation_id"] = new string('d', 32), ["origin_channel"] = "companion", ["subject"] = "t1u2",
            ["display_name"] = "Fixture", ["device_name"] = "Fixture", ["intent"] = "Synthetic recovery",
            ["expires_at"] = now + 300, ["allowed_origins"] = new string[0] }) grantType.GetProperty(item.Key).SetValue(grant, item.Value);
        Call(gate, "StartAuthorizedTask", grant, now);

        var transport = Activator.CreateInstance(transportType, true);
        ((HttpClient)transportType.GetField("client", Fields).GetValue(transport)).Dispose();
        var http = new HttpFixture();
        Set(transport, "client", new HttpClient(http));
        var pairing = Activator.CreateInstance(assembly.GetType("EightWest.Desktop.PairingResponse", true));
        foreach (var item in new Dictionary<string, object> { ["pairing_id"] = Pair, ["native_url"] = "https://fixture.invalid/api/desktop_native.php",
            ["native_capability"] = new string('0', 64), ["expires_at"] = now + 600 }) pairing.GetType().GetProperty(item.Key).SetValue(pairing, item.Value);
        Set(transport, "pairing", pairing);
        Set(transport, "lifetime", Activator.CreateInstance(assembly.GetType("EightWest.Desktop.PairingLifetime", true), Pair, now + 600, now));

        var context = FormatterServices.GetUninitializedObject(contextType);
        var chat = (Form)Activator.CreateInstance(assembly.GetType("EightWest.Desktop.CompanionWindow", true), true);
        var shutdown = new CancellationTokenSource();
        var observer = Activator.CreateInstance(assembly.GetType("EightWest.Desktop.DesktopObserver", true), new object[] { 2500 });
        var executor = Activator.CreateInstance(assembly.GetType("EightWest.Desktop.DesktopInputExecutor", true), new object[] { gate, observer, null });
        var terminal = Activator.CreateInstance(assembly.GetType("EightWest.Endpoint.TerminalPeer", true), new object[] { "unused", "unused", null });
        Set(context, "gate", gate); Set(context, "chat", chat); Set(context, "shutdown", shutdown); Set(context, "transport", transport);
        Set(context, "executor", executor); Set(context, "terminal", terminal); Set(context, "connected", true); Set(context, "paired", true);
        var events = new List<string>();
        diagnostics.GetProperty("Sink", BindingFlags.Static | BindingFlags.NonPublic).SetValue(null, new Action<string>(line => events.Add(line)));
        Func<string, Task> invoke = name => Task.Run(async () =>
            await (Task)contextType.GetMethod(name, Fields).Invoke(context, null));
        var activeLease = "{\"ok\":true,\"state\":\"active\",\"task_id\":\"" + TaskId + "\",\"epoch\":\"" + Epoch + "\"}";
        try
        {
            http.Respond = operation => Task.FromResult(Reply("{\"ok\":false,\"reason\":\"service_unavailable\"}", HttpStatusCode.ServiceUnavailable));
            invoke("Poll").GetAwaiter().GetResult();
            Check((bool)Get(gate, "Active") && (bool)Get(gate, "ConnectionInterrupted"), "actual 503 poll permanently stopped the task");
            Check(!(bool)Call(gate, "CanObserve", now) && !(bool)Call(gate, "InjectIfActive", Epoch, now, new Action(() => { throw new Exception("input dispatched"); })),
                "interrupted transport authorized observation or input");
            Check(http.Operations.SequenceEqual(new[] { "poll" }), "a failed poll replayed work or posted Stop");
            invoke("Poll").GetAwaiter().GetResult();
            Check(http.Operations.Count == 1, "a suspended task polled an action before its lease recovered");
            http.Respond = operation => Task.FromResult(Reply(activeLease));
            invoke("CheckLease").GetAwaiter().GetResult();
            Check((bool)Get(gate, "Active") && !(bool)Get(gate, "ConnectionInterrupted") && (bool)Call(gate, "CanObserve", now),
                "a fresh exact active lease failed to recover the same task");

            // A lease response begun before another failed request is not a fresh
            // recovery. It must wait for a subsequent exact lease instead.
            var late = new TaskCompletionSource<HttpResponseMessage>();
            var lateEntered = new ManualResetEventSlim();
            http.Respond = operation => { lateEntered.Set(); return late.Task; };
            var pending = invoke("CheckLease");
            Check(lateEntered.Wait(3000), "fixture lease did not reach transport");
            Call(gate, "InterruptConnection", grant);
            late.SetResult(Reply(activeLease)); pending.GetAwaiter().GetResult();
            Check((bool)Get(gate, "ConnectionInterrupted"), "old in-flight lease revived a newer interruption");
            http.Respond = operation => Task.FromResult(Reply(activeLease));
            invoke("CheckLease").GetAwaiter().GetResult();
            Check(!(bool)Get(gate, "ConnectionInterrupted"), "new exact lease did not recover");

            http.Respond = operation => Task.FromResult(Reply("{\"ok\":false,\"reason\":\"cleanup_unavailable\"}", HttpStatusCode.ServiceUnavailable));
            invoke("CheckLease").GetAwaiter().GetResult();
            Check((bool)Get(gate, "Active") && (bool)Get(gate, "ConnectionInterrupted"), "a transient lease failure cancelled its task");
            http.Respond = operation => Task.FromResult(Reply(activeLease));
            invoke("CheckLease").GetAwaiter().GetResult();
            Check(!(bool)Get(gate, "ConnectionInterrupted"), "lease did not recover after its 503");

            Call(gate, "InterruptConnection", grant);
            Call(gate, "Stop", "native_stop");
            Check(!(bool)Call(gate, "RestoreConnection", grant, now, (long)Get(gate, "ConnectionRevision")), "late recovery revived explicit Stop");
            Call(gate, "StartAuthorizedTask", grant, now);
            http.Respond = operation => Task.FromResult(Reply(activeLease.Replace(Epoch, new string('f', 32))));
            invoke("CheckLease").GetAwaiter().GetResult();
            Check(!(bool)Get(gate, "Active"), "wrong-epoch lease kept task authority");
            Call(gate, "StartAuthorizedTask", grant, now);
            Set(context, "desktopActionInFlight", true);
            http.Respond = operation => Task.FromResult(Reply("{\"ok\":false,\"reason\":\"service_unavailable\"}", HttpStatusCode.ServiceUnavailable));
            invoke("CheckLease").GetAwaiter().GetResult();
            Check(!(bool)Get(gate, "Active"), "an interrupted in-flight action was eligible for recovery/replay");
            Check(events.Any(line => line.Contains("operation=poll") && line.Contains("http_status=503"))
                && events.Any(line => line.Contains("reason=recovered")), "content-free diagnostics missed the failure/recovery");
            Check(!string.Join("\n", events).Contains("fixture.invalid") && !string.Join("\n", events).Contains(new string('0', 64)),
                "diagnostics exposed URL or capability");
            Console.WriteLine("PASS: production HTTP503 poll/lease -> suspended same task -> fresh exact lease recovery; no replay/Stop; old lease, explicit Stop, wrong epoch and in-flight action remain fenced");
            return 0;
        }
        finally
        {
            diagnostics.GetProperty("Sink", BindingFlags.Static | BindingFlags.NonPublic).SetValue(null, null);
            ((IDisposable)transport).Dispose(); ((IDisposable)terminal).Dispose(); chat.Dispose(); shutdown.Dispose();
        }
    }
}
