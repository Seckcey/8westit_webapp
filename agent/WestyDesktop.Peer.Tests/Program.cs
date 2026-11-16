using System;
using System.Collections.Generic;
using System.Diagnostics;
using System.IO;
using System.IO.Pipes;
using System.Reflection;
using System.Runtime.InteropServices;
using System.Security.AccessControl;
using System.Security.Principal;
using System.ServiceProcess;
using System.Threading;
using System.Threading.Tasks;
using System.Web.Script.Serialization;
using EightWest.Desktop;
using EightWest.DesktopSecurity;

internal static class Program
{
    private static int assertions;
    internal static void Check(bool value, string name)
    { assertions++; if (!value) throw new Exception(name); }
    internal static void Refuses(Action action, params string[] reasons)
    {
        try { action(); }
        catch (InvalidOperationException error)
        { Check(Array.IndexOf(reasons, error.Message) >= 0, "expected safe refusal code"); return; }
        throw new Exception("expected refusal");
    }
    [DllImport("kernel32.dll", SetLastError = true)] private static extern IntPtr OpenProcess(uint access, bool inherit, uint pid);
    [DllImport("kernel32.dll")] private static extern bool CloseHandle(IntPtr handle);
    [DllImport("kernel32.dll", SetLastError = true)]
    private static extern bool GetNamedPipeServerProcessId(Microsoft.Win32.SafeHandles.SafePipeHandle pipe, out uint pid);
    [DllImport("advapi32.dll", SetLastError = true)]
    private static extern bool GetTokenInformation(IntPtr token, int kind, out int value, int size, out int needed);

    private static int Main(string[] args)
    {
        try
        {
            if (args.Length == 0 || args[0] == "--other-service")
            {
                // The CI script is the only installer. No application code is run
                // as a service, and these unsigned fixtures never contact a backend.
                ServiceBase.Run(new Fixture(args.Length == 0 ? "EightWestAgent" : "WestyPeerOther"));
                return 0;
            }
            switch (args[0])
            {
                case "--ordinary-process-elevated": CompanionLaunchIdentityTests.Elevated(args[1]); break;
                case "--ordinary-process-identity": CompanionLaunchIdentityTests.Ordinary(args[1], int.Parse(args[2])); break;
                case "--ordinary-identity-hold": Thread.Sleep(60000); break;
                case "--pairing-identity": PairingIdentityTests.Run(); break;
                case "--policy": Policy(); break;
                case "--files": Files(args[1], args[2], args[3]); break;
                case "--identity": ClientIdentity(); break;
                case "--reply-close":
                    OrdinaryUser();
                    using (var pipe = Connect())
                    using (var identity = ServicePeerIdentity.Open(pipe.SafePipeHandle))
                    {
                        var request = System.Text.Encoding.UTF8.GetBytes("{\"contract\":\"westy-desktop-v1\",\"action\":\"pair\"}\n");
                        pipe.Write(request, 0, request.Length); pipe.Flush();
                        var reply = new byte[128]; var count = 0; int read;
                        while ((read = pipe.Read(reply, count, reply.Length - count)) > 0)
                        { count += read; Check(count < reply.Length, "bounded fixture reply"); }
                        Check(System.Text.Encoding.UTF8.GetString(reply, 0, count) == "{\"ok\":false,\"reason\":\"fixture_identity_verified\"}\n", "SYSTEM verified actual standard-user token without exporting identity");
                        identity.Recheck(); assertions++;
                    }
                    break;
                case "--wrong-service":
                case "--bad-config":
                    OrdinaryUser();
                    using (var pipe = Connect())
                        Refuses(() => { using (ServicePeerIdentity.Open(pipe.SafePipeHandle)) { } },
                            args[0] == "--bad-config" ? "peer_path" : "peer_service");
                    break;
                case "--restart":
                    OrdinaryUser();
                    using (var pipe = Connect())
                    using (var identity = ServicePeerIdentity.Open(pipe.SafePipeHandle))
                    {
                        File.WriteAllText(args[1] + ".ready", "ready");
                        var watch = Stopwatch.StartNew();
                        while (!File.Exists(args[1] + ".continue") && watch.ElapsedMilliseconds < 30000) Thread.Sleep(100);
                        Check(File.Exists(args[1] + ".continue"), "restart test synchronization");
                        Refuses(identity.Recheck, "peer_service", "broker_unverified");
                    }
                    break;
                default: throw new Exception("unknown fixture mode");
            }
            Console.WriteLine("PASS " + assertions + " peer assertions " + args[0]);
            return 0;
        }
        catch (Exception error)
        {
            // Do not print input, serialized responses, paths or exception bodies.
            Console.Error.WriteLine("FAIL peer fixture " + error.GetType().Name + " after assertion " + assertions);
            return 1;
        }
    }

    private static void Policy()
    {
        ShellWire();
        CuaWire();
        var status = new ServicePeerIdentity.Status { Type = 0x10, State = 4, ProcessId = 123 };
        var command = "\"" + DesktopCompanionTrust.AgentPath + "\"";
        ServicePeerIdentity.RequireExpected(123, 0, status, 0x10, command, "LocalSystem"); assertions++;
        Refuses(() => ServicePeerIdentity.RequireExpected(999, 0, status, 0x10, command, "LocalSystem"), "peer_service");
        Refuses(() => ServicePeerIdentity.RequireExpected(0, 0, status, 0x10, command, "LocalSystem"), "peer_service");
        Refuses(() => ServicePeerIdentity.RequireExpected(123, 2, status, 0x10, command, "LocalSystem"), "peer_session");
        foreach (uint state in new uint[] { 0, 1, 2, 3, 5, 6, 7 })
        { var bad = status; bad.State = state; Refuses(() => ServicePeerIdentity.RequireExpected(123, 0, bad, 0x10, command, "LocalSystem"), "peer_service"); }
        foreach (uint type in new uint[] { 0, 0x20, 0x110, 1, 2 })
        {
            var bad = status; bad.Type = type;
            Refuses(() => ServicePeerIdentity.RequireExpected(123, 0, bad, 0x10, command, "LocalSystem"), "peer_service");
            Refuses(() => ServicePeerIdentity.RequireExpected(123, 0, status, type, command, "LocalSystem"), "peer_service");
        }
        foreach (var account in new[] { "LocalService", "NetworkService", "Administrator", "", null })
            Refuses(() => ServicePeerIdentity.RequireExpected(123, 0, status, 0x10, command, account), "peer_service");
        foreach (var path in new[] { command + " --other", DesktopCompanionTrust.AgentPath, "\"C:\\Temp\\EightWestAgent.exe\"",
            "\"%ProgramFiles%\\8 West IT\\Agent\\EightWestAgent.exe\"", "" , null, command + "\n", " " + command })
            Refuses(() => ServicePeerIdentity.RequireExpected(123, 0, status, 0x10, path, "LocalSystem"), "peer_path");
        DesktopCompanionTrust.RequirePublisher("aabb", "AABB"); assertions++;
        foreach (var publisher in new[] { "ccdd", "", null })
            Refuses(() => DesktopCompanionTrust.RequirePublisher("aabb", publisher), "peer_publisher");
        Refuses(() => DesktopCompanionTrust.RequirePath(Path.Combine(Path.GetTempPath(), "WestyDesktop.exe"), DesktopCompanionTrust.CompanionPath), "peer_path");

        Check(DesktopPairingProtocol.Allows(Request("pair")), "the exact pair request remains supported");
        foreach (var operation in new[] { "observe", "input", "shell", "file", "approve", "token", "http", "identity", "Pair", "pair\n", "", null })
            Check(!DesktopPairingProtocol.Allows(Request(operation)), "no additional pipe operation");
        var request = Request("pair"); request["url"] = "https://example.com";
        Check(!DesktopPairingProtocol.Allows(request), "extra request keys refused");
        request = Request("pair"); request["contract"] = "westy-desktop-v2";
        Check(!DesktopPairingProtocol.Allows(request), "wrong contract refused");
        request = Request("pair"); request["action"] = new[] { "pair" };
        Check(!DesktopPairingProtocol.Allows(request), "non-string action refused");
        Check(!DesktopPairingProtocol.Allows(null), "null request refused");

        var json = new JavaScriptSerializer();
        const long now = 1800000000;
        Check(PairingResponse.Parse(json.Serialize(Response(now)), now).ok, "valid synthetic response");
        foreach (var key in new[] { "ok", "contract", "pairing_id", "native_capability", "native_url", "portal_url", "expires_at" })
        {
            var response = Response(now); response.Remove(key);
            Refuses(() => PairingResponse.Parse(json.Serialize(response), now), "pairing_invalid");
            response = Response(now); response[key] = new[] { "wrong type" };
            Refuses(() => PairingResponse.Parse(json.Serialize(response), now), "pairing_invalid");
        }
        foreach (object expiry in new object[] { now - 1, now, now + 3601, (now + 30).ToString(), (decimal)now + 0.5m })
        { var response = Response(now); response["expires_at"] = expiry; Refuses(() => PairingResponse.Parse(json.Serialize(response), now), "pairing_invalid"); }
        foreach (var key in new[] { "pairing_id", "native_capability", "contract" })
        { var response = Response(now); response[key] += "\n"; Refuses(() => PairingResponse.Parse(json.Serialize(response), now), "pairing_invalid"); }
        foreach (var url in new[] { "http://example.com/api/desktop_native.php", "https://example.com/api/desktop_native.php?token=x", "https://example.com/api/desktop_native.php#x", "https://example.com/other.php" })
        { var response = Response(now); response["native_url"] = url; Refuses(() => PairingResponse.Parse(json.Serialize(response), now), "pairing_invalid"); }
        var extra = Response(now); extra["agent_token"] = "synthetic-unexpected-field";
        Refuses(() => PairingResponse.Parse(json.Serialize(extra), now), "pairing_invalid");
        foreach (var wire in new[] { "{}", "null", "[]", "{", "{\"ok\":\"true\"}", "{\"ok\":true,\"reason\":{}}" })
            Refuses(() => PairingResponse.Parse(wire, now), "pairing_invalid");
    }
    private static void CuaWire()
    {
        var json = new JavaScriptSerializer(); var pairing = new string('c', 32);
        DesktopContract.Clock.Bind(pairing);
        Func<Dictionary<string, object>> payload = () => new Dictionary<string, object> {
            ["ok"] = true, ["state"] = "active",
            ["desktop_clock"] = new Dictionary<string, object> { ["version"] = 1, ["server_unix_ms"] = 1800000000000L },
            ["cua"] = new Dictionary<string, object> {
                ["contract"] = CuaCommand.Version, ["session_id"] = pairing, ["task_id"] = new string('d', 32),
                ["epoch"] = new string('e', 32), ["action_id"] = new string('f', 32), ["expires_at"] = 1800000060L,
                ["method"] = "tools/list", ["params_json"] = "{}",
                ["permissions"] = new Dictionary<string, object> { ["browser"] = true, ["desktop"] = false, ["launch"] = false }
            }
        };
        Func<Dictionary<string, object>, NativeReply> parse = value => NativeTransport.ParseReply(json.Serialize(value), true, "poll", pairing, 1000, 2000);
        Check(parse(payload()).cua.permissions.browser && !parse(payload()).cua.permissions.desktop, "Cua native wire preserves explicit category choices");
        var missing = payload(); missing.Remove("desktop_clock");
        Refuses(() => parse(missing), "desktop_clock_invalid");
        var foreign = payload(); ((Dictionary<string, object>)foreign["cua"])["session_id"] = new string('a', 32);
        Refuses(() => parse(foreign), "native_pairing_changed");
        foreach (var invalid in new object[] { "true", 1, null })
        {
            var changed = payload(); var command = (Dictionary<string, object>)changed["cua"];
            ((Dictionary<string, object>)command["permissions"])["browser"] = invalid;
            Refuses(() => parse(changed), "invalid_response");
        }
        var extra = payload(); ((Dictionary<string, object>)extra["cua"])["untrusted"] = true;
        Refuses(() => parse(extra), "invalid_response");
        var legacy = payload(); legacy.Remove("cua"); legacy["action"] = new Dictionary<string, object>();
        Check(parse(legacy).LegacyDesktopRequested, "old input is only an unsupported-protocol marker, never an executable action");
        foreach (var kind in new[] { "observe", "windows" })
        {
            legacy = payload(); legacy.Remove("cua"); legacy[kind] = true;
            Check(parse(legacy).LegacyDesktopRequested, "old observations use the same task-stop marker");
        }
        var mixed = payload(); mixed["action"] = new Dictionary<string, object>();
        Refuses(() => parse(mixed), "invalid_response");

        // A v2 command names its read, and a held poll says how long the server waited.
        var later = new string('9', 32); DesktopContract.Clock.Bind(later);
        long second = System.Diagnostics.Stopwatch.Frequency, at = second;
        Func<Dictionary<string, object>> v2 = () =>
        {
            var value = payload(); var command = (Dictionary<string, object>)value["cua"];
            command["contract"] = CuaCommand.VersionV2; command["session_id"] = later; command["method"] = "tools/call";
            command["params_json"] = "{\"name\":\"click\",\"arguments\":{}}";
            command["observe"] = new Dictionary<string, object> { ["params_json"] = "{\"name\":\"get_window_state\",\"arguments\":{}}", ["settle_ms"] = 350 };
            return value;
        };
        // Each reply arrives a little later than the last, after a 100 ms round trip.
        Func<Dictionary<string, object>, NativeReply> next = value =>
        { at += second; return NativeTransport.ParseReply(json.Serialize(value), true, "poll", later, at, at + second / 10); };
        var carried = next(v2());
        Check(carried.cua.contract == CuaCommand.VersionV2 && carried.cua.observe.settle_ms == 350
            && carried.cua.observe.params_json.Contains("get_window_state"), "a v2 command carries the read to run after its action");
        var none = v2(); ((Dictionary<string, object>)none["cua"])["observe"] = null;
        Check(next(none).cua.observe == null, "a v2 command without a read says so");
        var unnamed = v2(); ((Dictionary<string, object>)unnamed["cua"]).Remove("observe");
        Refuses(() => next(unnamed), "invalid_response");
        var first = v2(); ((Dictionary<string, object>)first["cua"])["contract"] = CuaCommand.Version;
        Refuses(() => next(first), "invalid_response");
        foreach (var bad in new object[] { "read", 5, new Dictionary<string, object> { ["params_json"] = "{}" },
            new Dictionary<string, object> { ["params_json"] = "{}", ["settle_ms"] = "350" },
            new Dictionary<string, object> { ["params_json"] = 5, ["settle_ms"] = 350 },
            new Dictionary<string, object> { ["params_json"] = "{}", ["settle_ms"] = 350, ["method"] = "tools/call" } })
        {
            var changed = v2(); ((Dictionary<string, object>)changed["cua"])["observe"] = bad;
            Refuses(() => next(changed), "invalid_response");
        }
        Func<Dictionary<string, object>, object, long, NativeReply> waited = (value, held, roundTrip) =>
        {
            if (held != null) ((Dictionary<string, object>)value["desktop_clock"])["held_ms"] = held;
            at += 10 * second;
            return NativeTransport.ParseReply(json.Serialize(value), true, "poll", later, at, at + roundTrip * second / 1000);
        };
        Check(waited(v2(), 8000, 8100).cua != null, "a held poll charges only the network, so a long wait does not refuse the time sample");
        Refuses(() => waited(v2(), null, 8100), "desktop_clock_invalid");
        Refuses(() => waited(v2(), 9000, 8100), "desktop_clock_invalid");
        Refuses(() => waited(v2(), -1, 8100), "desktop_clock_invalid");
        Refuses(() => waited(v2(), 60001, 70000), "desktop_clock_invalid");
        Refuses(() => waited(v2(), 1000, 4200), "desktop_clock_invalid");
        Refuses(() => waited(v2(), "8000", 8100), "invalid_response");
        // A held poll carries no work. It says "again", and the next poll claims on a fresh request.
        Func<object, Dictionary<string, object>> changed2 = flag =>
        { var value = payload(); value.Remove("cua"); value["again"] = flag; return value; };
        Check(next(changed2(true)).again && !next(changed2(false)).again && !next(none).again, "a held poll may say that something changed");
        Refuses(() => next(changed2("yes")), "invalid_response");
        DesktopContract.Clock.Bind(pairing);

        // A server rolled back to a release without the held poll refuses the waiting form.
        var sent = new List<string>();
        Func<string, Func<object, Task<NativeReply>>> server = refusal => data =>
        {
            var wire = json.Serialize(data); sent.Add(wire);
            if (refusal != null && wire.Contains("wait_ms")) throw new InvalidOperationException(refusal);
            return Task.FromResult(new NativeReply { ok = true, state = "active" });
        };
        var current = HeldPoll.Send(server(null), true, 8000).GetAwaiter().GetResult();
        Check(current.Waits && current.Reply.state == "active" && sent.Count == 1 && sent[0].Contains("\"wait_ms\":8000") && sent[0].Contains("\"clock_version\":1"),
            "a server that holds polls is asked once, in the waiting form");
        sent.Clear();
        var rolledBack = HeldPoll.Send(server("invalid_request"), true, 8000).GetAwaiter().GetResult();
        Check(!rolledBack.Waits && rolledBack.Reply.state == "active" && sent.Count == 2 && !sent[1].Contains("wait_ms") && sent[1].Contains("\"clock_version\":1"),
            "after a server rollback the plain poll is sent at once in place of the refused one, and the task carries on");
        sent.Clear();
        var plain = HeldPoll.Send(server("invalid_request"), false, 8000).GetAwaiter().GetResult();
        Check(!plain.Waits && sent.Count == 1 && !sent[0].Contains("wait_ms"), "an older server is only ever sent the plain poll");
        foreach (var reason in new[] { "identity_unavailable", "unauthorized", "task_changed" })
        {
            sent.Clear();
            Refuses(() => HeldPoll.Send(server(reason), true, 8000).GetAwaiter().GetResult(), reason);
            Check(sent.Count == 1, "any other refusal of a held poll is not retried: " + reason);
        }
        sent.Clear();
        Func<object, Task<NativeReply>> down = data => { sent.Add(json.Serialize(data)); throw new InvalidOperationException("invalid_request"); };
        Refuses(() => HeldPoll.Send(down, true, 8000).GetAwaiter().GetResult(), "invalid_request");
        Check(sent.Count == 2, "a plain poll that is refused too is not sent a third time");

        var streak = 0;
        Check(HeldPoll.AskAgain(true, false, 8000, ref streak) && streak == 0, "a poll the server held is followed by the next at once");
        Check(!HeldPoll.AskAgain(true, false, 40, ref streak) && streak == 0, "a poll that came straight back with nothing waits for the timer");
        Check(HeldPoll.AskAgain(true, true, 40, ref streak) && HeldPoll.AskAgain(true, true, 40, ref streak) && streak == 2,
            "a poll cut short because something changed is followed at once");
        Check(!HeldPoll.AskAgain(true, true, 40, ref streak) && !HeldPoll.AskAgain(true, true, 40, ref streak),
            "a server that keeps saying again with nothing to do is not asked in a tight loop");
        Check(HeldPoll.AskAgain(true, false, 900, ref streak) && streak == 0 && HeldPoll.AskAgain(true, true, 40, ref streak), "a real wait starts the count again");
        Check(!HeldPoll.AskAgain(false, true, 8000, ref streak) && streak == 0, "a server that does not hold polls is never asked early");
    }
    private static void ShellWire()
    {
        var json=new JavaScriptSerializer();var now=1800000000L;var tick=2000L;
        var plan=new[]{new ShellStage { command="Get-Process",parameters=new ShellParameter[0] }};
        var policy=ShellPolicy.Load();var script=policy.Compile(plan);var pairing=new string('c',32);
        Func<Dictionary<string,object>> payload=()=>new Dictionary<string,object> {
            ["ok"]=true,["state"]="claimed",["shell_clock"]=new Dictionary<string,object>{{"version",1},{"server_unix_ms",(now+1)*1000}},
            ["shell"]=new Dictionary<string,object> {
                ["policy_version"]=1,["action_id"]=new string('a',32),["run_id"]=new string('b',32),["session_id"]=pairing,
                ["mode"]="inspect",["plan"]=plan,["script"]=script,["effect"]="Synthetic no-execution check",
                ["fingerprint"]=DesktopContract.Hash(script),["timeout_seconds"]=30,["output_limit"]=16384,["expires_at"]=now+180,["approval_required"]=false }
        };
        Func<Dictionary<string,object>,NativeReply> parse=value=>NativeTransport.ParseReply(json.Serialize(value),true,"shell_poll",pairing,1000,2000,()=>tick,1000);
        var reply=parse(payload());policy.Validate(reply.shell,now-5);
        Check(reply.shell.Deadline.RemainingMilliseconds==178000,"actual typed transport accepts six-second skew and charges full RTT without execution");
        tick=180000;Refuses(()=>policy.Validate(reply.shell,now-86400),"native_deadline_expired");tick=2000;
        var missing=payload();missing.Remove("shell_clock");
        try {parse(missing);throw new Exception("missing clock accepted");}
        catch(NativeShellRefusalException error){Check(error.Reason=="native_clock_invalid"&&error.ActionId==new string('a',32)&&error.Fingerprint==DesktopContract.Hash(script),"missing timing produces exact bounded refusal correlation");}
        var malformed=payload();((Dictionary<string,object>)malformed["shell_clock"])["server_unix_ms"]="1800000001000";
        try {parse(malformed);throw new Exception("string clock accepted");}
        catch(NativeShellRefusalException error){Check(error.Reason=="native_invalid_wire","wire clock types are not coerced");}
        var wrongSession=payload();((Dictionary<string,object>)wrongSession["shell"])["session_id"]=new string('d',32);
        try {parse(wrongSession);throw new Exception("foreign session accepted");}
        catch(NativeShellRefusalException){throw new Exception("foreign action gained refusal authority");}
        catch(InvalidOperationException){assertions++;}
        var badFingerprint=payload();((Dictionary<string,object>)badFingerprint["shell"])["fingerprint"]="untrusted";badFingerprint.Remove("shell_clock");
        try {parse(badFingerprint);throw new Exception("bad fingerprint accepted");}
        catch(NativeShellRefusalException){throw new Exception("invalid fingerprint gained refusal authority");}
        catch(InvalidOperationException){assertions++;}
        var injected=payload();((Dictionary<string,object>)injected["shell"])["extra"]="PRIVATE_SYNTHETIC_PAYLOAD";
        try {parse(injected);throw new Exception("extra wire field accepted");}
        catch(NativeShellRefusalException error){Check(error.Message=="native_invalid_wire"&&!error.ToString().Contains("PRIVATE_SYNTHETIC_PAYLOAD"),"malformed correlated wire exposes only fixed refusal metadata");}
        var old=json.DeserializeObject("{\"ok\":true,\"state\":\"idle\"}") as Dictionary<string,object>;
        Check(parse(old).shell==null,"idle reply needs no clock and grants no command");
        Refuses(()=>NativeTransport.ParseReply(json.Serialize(payload()),false,"shell_poll",pairing,1000,2000,()=>tick,1000),"connection_unavailable");
        Refuses(()=>NativeTransport.ParseReply("{",true,"shell_poll",pairing,1000,2000,()=>tick,1000),"invalid_response");
        Check(NativeShellRefusalException.Correlate(new string('a',32),DesktopContract.Hash(script),pairing,pairing,"native_invalid_command")!=null,"valid exact correlation can acknowledge a refusal");
    }
    private static Dictionary<string, object> Request(string action) => new Dictionary<string, object> { ["contract"] = "westy-desktop-v1", ["action"] = action };
    private static Dictionary<string, object> Response(long now) => new Dictionary<string, object>
    {
        ["ok"] = true, ["contract"] = "westy-desktop-v1", ["pairing_id"] = new string('a', 32),
        ["native_capability"] = new string('b', 64), ["native_url"] = "https://example.com/api/desktop_native.php",
        ["portal_url"] = "https://example.com/portal/desktop.php", ["expires_at"] = now + 60
    };
    private static void Files(string trustedA, string trustedB, string reparse)
    {
        var own = Assembly.GetExecutingAssembly().Location;
        DesktopCompanionTrust.RequireSignedFiles(trustedA, trustedA); assertions++;
        DesktopCompanionTrust.RequireSignedFiles(trustedB, trustedB); assertions++;
        Refuses(() => DesktopCompanionTrust.RequireSignedFiles(trustedA, trustedB), "peer_publisher");
        Refuses(() => DesktopCompanionTrust.RequireSignedFiles(own, trustedA), "peer_signature");
        Refuses(() => DesktopCompanionTrust.RequireSignedFiles(trustedA, own), "peer_signature");
        Refuses(() => DesktopCompanionTrust.RequireSignedFiles(reparse, trustedA), "peer_reparse");
        using (var process = Process.GetCurrentProcess())
        {
            Refuses(() => DesktopCompanionTrust.RequirePeer((uint)process.Id, own, own, process.SessionId + 1), "peer_session");
            Refuses(() => DesktopCompanionTrust.RequirePeer((uint)process.Id, trustedA, own, process.SessionId), "peer_path");
            Refuses(() => DesktopCompanionTrust.RequirePeer((uint)process.Id, own, own, process.SessionId), "peer_signature");
        }
    }
    private static void OrdinaryUser()
    {
        using (var identity = WindowsIdentity.GetCurrent())
        {
            Check(!identity.IsSystem && !new WindowsPrincipal(identity).IsInRole(WindowsBuiltInRole.Administrator), "actual standard user");
            Check(GetTokenInformation(identity.Token, 20, out var elevated, sizeof(int), out _) && elevated == 0, "non-elevated token");
        }
    }
    private static void ClientIdentity()
    {
        OrdinaryUser();
        using (var pipe = Connect())
        {
            Check(GetNamedPipeServerProcessId(pipe.SafePipeHandle, out var pid), "real pipe PID available");
            var oldHandle = OpenProcess(0x1000, false, pid);
            var error = Marshal.GetLastWin32Error();
            if (oldHandle != IntPtr.Zero) CloseHandle(oldHandle);
            Check(oldHandle == IntPtr.Zero && error == 5, "old process query must reproduce ACCESS_DENIED");
            Console.WriteLine("OpenProcess denied (5); token is non-elevated and non-administrator.");
            using (var identity = ServicePeerIdentity.Open(pipe.SafePipeHandle)) { identity.Recheck(); assertions++; }
            // The real production entry point gets past identity/path and refuses
            // our unsigned service fixture. There is no runtime signature bypass.
            Refuses(() => { using (BrokerIdentity.RequireAgent(pipe)) { } }, "peer_signature");
        }
    }
    private static NamedPipeClientStream Connect()
    {
        for (var attempt = 0; ; attempt++)
        {
            try { return BrokerPipe.Connect(CancellationToken.None).GetAwaiter().GetResult(); }
            catch (InvalidOperationException error) when (error.Message == "broker_unavailable" && attempt < 30) { Thread.Sleep(100); }
        }
    }

    private sealed class Fixture : ServiceBase
    {
        private readonly CancellationTokenSource stop = new CancellationTokenSource();
        private NamedPipeServerStream pipe;
        internal Fixture(string name) { ServiceName = name; }
        protected override void OnStart(string[] args)
        {
            Task.Run(async () =>
            {
                while (!stop.IsCancellationRequested)
                {
                    var acl = new PipeSecurity(); acl.SetAccessRuleProtection(true, false);
                    acl.AddAccessRule(new PipeAccessRule(new SecurityIdentifier(WellKnownSidType.LocalSystemSid, null), PipeAccessRights.FullControl, AccessControlType.Allow));
                    acl.AddAccessRule(new PipeAccessRule(new SecurityIdentifier(WellKnownSidType.AuthenticatedUserSid, null),
                        PipeAccessRights.ReadData | PipeAccessRights.WriteData | PipeAccessRights.ReadAttributes | PipeAccessRights.WriteAttributes | PipeAccessRights.Synchronize, AccessControlType.Allow));
                    try
                    {
                        using (var server = new NamedPipeServerStream("8WestIT.Westy.Pair.v1", PipeDirection.InOut, 1, PipeTransmissionMode.Byte,
                            PipeOptions.Asynchronous, 4096, 8192, acl))
                        {
                            pipe = server; await server.WaitForConnectionAsync(stop.Token);
                            // Most tests disconnect without a request. One exercises
                            // the production broker's write-then-close lifecycle;
                            // no successful pairing or capability is returned.
                            var buffer = new byte[256]; var count = 0;
                            while (count < buffer.Length && await server.ReadAsync(buffer, count, 1, stop.Token) != 0)
                            { if (buffer[count++] == 10) break; }
                            if (count != 0)
                            {
                                if (count == buffer.Length || buffer[count - 1] != 10
                                    || !DesktopPairingProtocol.Allows(new JavaScriptSerializer().Deserialize<Dictionary<string, object>>(System.Text.Encoding.UTF8.GetString(buffer, 0, count))))
                                    Environment.Exit(4);
                                // Exercise the real token helper as SYSTEM with
                                // BrokerPipe's production identification SQOS.
                                // Assertions compare values in memory only.
                                PairingIdentityTests.VerifyClient(server);
                                Console.WriteLine("PASS " + assertions + " SYSTEM token assertions");
                                var response = System.Text.Encoding.UTF8.GetBytes("{\"ok\":false,\"reason\":\"fixture_identity_verified\"}\n");
                                await server.WriteAsync(response, 0, response.Length, stop.Token);
                                await server.FlushAsync(stop.Token);
                            }
                        }
                    }
                    catch (IOException) { }
                    catch (ObjectDisposedException) { }
                    catch (OperationCanceledException) { }
                    catch (Exception) { Environment.Exit(5); }
                    finally { pipe = null; }
                }
            });
        }
        protected override void OnStop() { stop.Cancel(); pipe?.Dispose(); }
    }
}
