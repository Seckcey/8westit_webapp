using System;
using System.Collections.Generic;
using System.Diagnostics;
using System.IO;
using System.IO.Pipes;
using System.Linq;
using System.Reflection;
using System.Text;
using System.Text.RegularExpressions;
using System.Threading;
using EightWest.Agent;

namespace EightWest.Agent.Tests
{
    internal static class TerminalUserShellTests
    {
        internal static void Run(Action<bool, string> assert)
        {
            Console.WriteLine("== User shell: session, token, framing, host isolation and lifetime ==");
            Sessions(assert);
            Tokens(assert);
            UserNames(assert);
            Frames(assert);
            HostRelay(assert);
            HostArguments(assert);
            Lifecycle(assert);
        }

        private static void Sessions(Action<bool, string> check)
        {
            var console = new TerminalUserSession(1, true, "console.user");
            var remote = new TerminalUserSession(2, true, "remote.user");
            var disconnected = new TerminalUserSession(3, false, "disconnected.user");
            var empty = new TerminalUserSession(4, true, "");
            var inactiveConsole = new TerminalUserSession(1, false, "console.user");
            check(TerminalUserPolicy.PickSession(new[] { remote, console }, 1).SessionId == 1,
                "active console wins when several users are active (also covers locked WTSActive console)");
            check(TerminalUserPolicy.PickSession(new[] { console, remote }, 1).SessionId == 1,
                "console preference is independent of enumeration order");
            check(TerminalUserPolicy.PickSession(new[] { inactiveConsole, remote, disconnected, empty }, 1).SessionId == 2,
                "one active RDP user is selected when the console is inactive");
            check(TerminalUserPolicy.PickSession(new[] { remote, disconnected }, uint.MaxValue).SessionId == 2,
                "no physical console still permits one active user");
            check(TerminalUserPolicy.PickSession(new[] { empty, remote }, 4).SessionId == 2,
                "an active console without a user does not win");
            Refusal(check, () => TerminalUserPolicy.PickSession(new TerminalUserSession[0], 1), "no_user_session");
            Refusal(check, () => TerminalUserPolicy.PickSession(new[] { inactiveConsole, disconnected, empty,
                new TerminalUserSession(5, true, " "), null }, 1), "no_user_session");
            Refusal(check, () => TerminalUserPolicy.PickSession(new[] { console, remote }, 9), "ambiguous_session");
            Refusal(check, () => TerminalUserPolicy.PickSession(new[] { console, remote }, uint.MaxValue), "ambiguous_session");
        }

        private static void Tokens(Action<bool, string> check)
        {
            foreach (var role in new[] { "admin", "tech" })
            foreach (TerminalTokenElevationType type in Enum.GetValues(typeof(TerminalTokenElevationType)))
            foreach (bool elevated in new[] { false, true })
            {
                string expected = elevated || type == TerminalTokenElevationType.Full
                    || (type == TerminalTokenElevationType.Limited && role == "tech") ? "user_is_admin" : null;
                check(TerminalUserPolicy.TokenRefusal(elevated, type, role) == expected,
                    "token table: " + type + ", elevated=" + elevated + ", role=" + role);
            }
            foreach (var role in new[] { null, "", "owner", "Admin", "TECH" })
                check(TerminalUserPolicy.TokenRefusal(false, TerminalTokenElevationType.Default, role) == "grant_invalid",
                    "unrecognized role cannot enter user shell");
            check(TerminalUserPolicy.TokenRefusal(false, (TerminalTokenElevationType)0, "admin") == "user_token_failed",
                "unknown token elevation type refuses");
        }

        private static void UserNames(Action<bool, string> check)
        {
            foreach (var name in new[] { @"DOMAIN\First Last", "user.name_01-test@example.com", new string('A', 64) })
                check(TerminalUserPolicy.IsValidUserName(name), "approved audit username charset and bound");
            foreach (var name in new[] { null, "", " ", new string('A', 65), "alice\n", "alice\r", "alice\t",
                "Jos\u00e9", "alice/other", "alice:other", "alice\0", "alice'", "alice\"", "alice$", "alice;", "alice|" })
                check(!TerminalUserPolicy.IsValidUserName(name), "unsafe/empty/oversized username refuses without normalization");
        }

        private static byte[] Encode(TerminalHostFrameType type, byte[] payload)
        {
            using (var stream = new MemoryStream())
            { TerminalHostProtocol.Write(stream, type, payload); return stream.ToArray(); }
        }

        private static byte[] Header(byte type, uint length)
        {
            return new[] { type, (byte)length, (byte)(length >> 8), (byte)(length >> 16), (byte)(length >> 24) };
        }

        private static void BadFrame(Action<bool, string> check, byte[] bytes, bool fromHost, string name)
        {
            bool refused = false;
            try { using (var stream = new FragmentedStream(bytes)) TerminalHostProtocol.Read(stream, fromHost); }
            catch (InvalidDataException) { refused = true; }
            check(refused, name);
        }

        private static void Frames(Action<bool, string> check)
        {
            foreach (int length in new[] { 0, 1, 65535, 65536 })
            {
                var payload = Enumerable.Range(0, length).Select(i => (byte)i).ToArray();
                byte[] encoded = Encode(TerminalHostFrameType.Data, payload);
                using (var stream = new FragmentedStream(encoded))
                {
                    var frame = TerminalHostProtocol.Read(stream, true);
                    check(frame.Type == TerminalHostFrameType.Data && frame.Payload.SequenceEqual(payload),
                        "fragmented raw binary frame round-trips at length=" + length);
                    check(TerminalHostProtocol.Read(stream, true) == null, "EOF between frames is distinguished from truncation");
                }
            }
            check(Encode(TerminalHostFrameType.Data, new byte[65536]).Take(5).SequenceEqual(new byte[] { 1, 0, 0, 1, 0 }),
                "payload length is fixed unsigned little endian");
            foreach (uint length in new[] { 65537u, 0x7fffffffu, 0x80000000u, uint.MaxValue })
                BadFrame(check, Header(1, length), true, "oversize/negative-looking length rejected before payload allocation");
            foreach (byte type in new byte[] { 0, 4, 127, 255 })
                BadFrame(check, Header(type, 0), true, "unknown frame type rejected");
            byte[] valid = Encode(TerminalHostFrameType.Data, new byte[] { 0, 255, 128, 13, 10 });
            for (int length = 1; length < valid.Length; length++)
                BadFrame(check, valid.Take(length).ToArray(), true, "truncation rejected at byte " + length);
            foreach (byte type in new byte[] { 2, 3 })
            foreach (uint length in new uint[] { 0, 1, 3, 5, 65536 })
                BadFrame(check, Header(type, length), false, "control frame requires exactly four bytes");
            foreach (var size in new[] { new short[] { 0, 24 }, new short[] { -1, 24 },
                new short[] { 80, 0 }, new short[] { 80, 513 }, new short[] { 513, 24 } })
                BadFrame(check, Header(2, 4).Concat(TerminalHostProtocol.ResizePayload(size[0], size[1])).ToArray(),
                    false, "invalid resize dimensions rejected");
            var resize = Encode(TerminalHostFrameType.Resize, TerminalHostProtocol.ResizePayload(512, 24));
            using (var stream = new FragmentedStream(resize))
            {
                var frame = TerminalHostProtocol.Read(stream, false);
                check(TerminalHostProtocol.ReadDimension(frame.Payload, 0) == 512
                    && TerminalHostProtocol.ReadDimension(frame.Payload, 2) == 24, "resize dimensions decode little endian");
            }
            BadFrame(check, resize, true, "host cannot issue a resize or turn control frames into socket output");
            foreach (int exit in new[] { 0, 42, -1, int.MinValue, int.MaxValue })
                using (var stream = new MemoryStream(Encode(TerminalHostFrameType.Exit, TerminalHostProtocol.Int32Payload(exit))))
                    check(TerminalHostProtocol.ReadInt32(TerminalHostProtocol.Read(stream, true).Payload) == exit,
                        "exit status preserves all signed 32-bit values");
            using (var stream = new MemoryStream(valid.Concat(valid).ToArray()))
                check(TerminalHostProtocol.Read(stream, true).Payload.Length == 5
                    && TerminalHostProtocol.Read(stream, true).Payload.Length == 5
                    && TerminalHostProtocol.Read(stream, true) == null, "concatenated frames retain their boundaries");
            bool oversizedWrite = false;
            try { Encode(TerminalHostFrameType.Data, new byte[65537]); }
            catch (InvalidDataException) { oversizedWrite = true; }
            check(oversizedWrite, "writer cannot generate an oversized frame");
        }

        private static void HostArguments(Action<bool, string> check)
        {
            foreach (var args in new[] { null, new string[0], new[] { "--term-host" },
                new[] { "--term-host", "0", "8", "80", "24" }, new[] { "--term-host", "-1", "8", "80", "24" },
                new[] { "--term-host", "8", "8", "80", "24" }, new[] { "--term-host", "4", "8", "513", "24" },
                new[] { "--term-host", "4", "8", "80", "0" }, new[] { "--term-host", "4", "8", "80", "24", "extra" },
                new[] { "--term-host", "9223372036854775808", "8", "80", "24" } })
                check(TerminalHost.Run(args) == TerminalHost.InvalidHandlesExitCode, "host refuses missing/malformed pipe arguments");
            check(!TerminalHost.AreValidPipeHandles(IntPtr.Zero, new IntPtr(-1)), "host rejects null/pseudo handles");
            using (var signal = new System.Threading.ManualResetEvent(false))
                check(!TerminalHost.AreValidPipeHandles(signal.SafeWaitHandle.DangerousGetHandle(), new IntPtr(0x7ffffffc)),
                    "host refuses a real non-pipe handle");
            using (var a = new AnonymousPipeServerStream(PipeDirection.Out, HandleInheritability.Inheritable))
            using (var b = new AnonymousPipeServerStream(PipeDirection.In, HandleInheritability.Inheritable))
            {
                var read = a.ClientSafePipeHandle.DangerousGetHandle();
                var write = b.ClientSafePipeHandle.DangerousGetHandle();
                check(TerminalHost.AreValidPipeHandles(read, write), "host accepts two distinct inheritable anonymous-pipe handles");
                check(!TerminalHost.AreValidPipeHandles(read, read), "host refuses one handle supplied twice");
                check(!TerminalHost.AreValidPipeHandles(a.SafePipeHandle.DangerousGetHandle(), b.SafePipeHandle.DangerousGetHandle()),
                    "non-inherited pipe ends cannot satisfy host startup");
            }
            var logs = new List<string>();
            var priorLog = Log.SinkForTests;
            var priorDiagnostic = RuntimeDiagnostics.DiagnosticSinkForTests;
            try
            {
                Log.SinkForTests = (level, line) => logs.Add(line);
                RuntimeDiagnostics.DiagnosticSinkForTests = logs.Add;
                check(TerminalHost.Run(new[] { "--term-host", "2147483644", "2147483640", "80", "24" }) == 2,
                    "syntactically valid but invalid OS handles refuse before shell startup");
                check(logs.Count == 0, "invalid host startup does not use agent logging or diagnostics");
            }
            finally { Log.SinkForTests = priorLog; RuntimeDiagnostics.DiagnosticSinkForTests = priorDiagnostic; }
            foreach (string arguments in new[] { "--term-host", "--term-host 0 0 80 24" })
            {
                using (var child = Process.Start(new ProcessStartInfo
                {
                    FileName = typeof(TerminalHost).Assembly.Location,
                    Arguments = arguments, UseShellExecute = false, CreateNoWindow = true,
                    RedirectStandardOutput = true, RedirectStandardError = true,
                    WorkingDirectory = AppDomain.CurrentDomain.BaseDirectory
                }))
                {
                    bool exited = child.WaitForExit(5000);
                    if (!exited) child.Kill();
                    check(exited && child.ExitCode == 2, "actual --term-host entry point exits promptly without service startup");
                    check(child.StandardOutput.ReadToEnd() == "" && child.StandardError.ReadToEnd() == "",
                        "actual host rejection is silent");
                }
            }
        }

        private static void HostRelay(Action<bool, string> check)
        {
            // Drive the actual service-side reader with hostile bytes; no native launch or service state.
            var type = typeof(TerminalHost).Assembly.GetType("EightWest.Agent.TerminalUserShell");
            foreach (var bytes in new[] { Header(255, 0), Header(1, uint.MaxValue), new byte[] { 1, 4 },
                Header(1, 3).Concat(new byte[] { 42 }).ToArray(),
                Encode(TerminalHostFrameType.Resize, TerminalHostProtocol.ResizePayload(80, 24)), new byte[0] })
            {
                var relay = (ITerminalShell)Activator.CreateInstance(type, true);
                var read = new MemoryStream(bytes);
                var write = new MemoryStream();
                int exits = 0, outputs = 0;
                bool clean = true;
                type.GetField("_output", BindingFlags.Instance | BindingFlags.NonPublic).SetValue(relay, read);
                type.GetField("_input", BindingFlags.Instance | BindingFlags.NonPublic).SetValue(relay, write);
                type.GetField("_onOutput", BindingFlags.Instance | BindingFlags.NonPublic).SetValue(relay,
                    new Action<byte[]>(data => outputs++));
                type.GetField("_onExit", BindingFlags.Instance | BindingFlags.NonPublic).SetValue(relay,
                    new Action<int, bool>((code, normal) => { exits++; clean = normal; }));
                type.GetMethod("ReadHost", BindingFlags.Instance | BindingFlags.NonPublic).Invoke(relay, null);
                check(exits == 1 && !clean && outputs == 0 && !read.CanRead && !write.CanWrite,
                    "actual host relay rejects malformed/unauthorized/EOF input and disposes before notifying");
                relay.Kill(); relay.Dispose();
                check(exits == 1, "repeat relay teardown is harmless");
            }
        }

        // Opt-in local smoke: runs only a child of this harness in the current Windows session.
        // It does not query another user's token, start a service, or exercise session-0 launch.
        internal static void HostSmoke(Action<bool, string> check)
        {
            using (var toHost = new AnonymousPipeServerStream(PipeDirection.Out, HandleInheritability.Inheritable))
            using (var fromHost = new AnonymousPipeServerStream(PipeDirection.In, HandleInheritability.Inheritable))
            using (var child = Process.Start(new ProcessStartInfo
            {
                FileName = typeof(TerminalHost).Assembly.Location,
                Arguments = "--term-host " + toHost.GetClientHandleAsString() + " " + fromHost.GetClientHandleAsString() + " 80 24",
                UseShellExecute = false, CreateNoWindow = true,
                // .NET Framework's redirected launch enables inheritance of our two client ends.
                RedirectStandardOutput = true, RedirectStandardError = true,
                WorkingDirectory = AppDomain.CurrentDomain.BaseDirectory
            }))
            {
                toHost.DisposeLocalCopyOfClientHandle();
                fromHost.DisposeLocalCopyOfClientHandle();
                var data = new List<byte>();
                int? exit = null;
                Exception failure = null;
                var reader = new Thread(() =>
                {
                    try
                    {
                        TerminalHostFrame frame;
                        while ((frame = TerminalHostProtocol.Read(fromHost, true)) != null)
                        {
                            if (frame.Type == TerminalHostFrameType.Exit)
                                exit = TerminalHostProtocol.ReadInt32(frame.Payload);
                            else data.AddRange(frame.Payload);
                        }
                    }
                    catch (Exception ex) { failure = ex; }
                }) { IsBackground = true };
                reader.Start();
                try
                {
                    TerminalHostProtocol.Write(toHost, TerminalHostFrameType.Resize, TerminalHostProtocol.ResizePayload(100, 30));
                    TerminalHostProtocol.Write(toHost, TerminalHostFrameType.Data,
                        Encoding.UTF8.GetBytes("Write-Output ('mp-user-' + 'host-smoke'); exit 7\r"));
                    bool finished = child.WaitForExit(20000);
                    if (!finished) child.Kill();
                    bool drained = reader.Join(3000);
                    check(finished && child.ExitCode == 7, "real host starts PowerShell and returns its exit status");
                    check(drained && failure == null && exit == 7, "real host emits bounded output followed by a valid exit frame");
                    check(drained && Encoding.UTF8.GetString(data.ToArray()).Contains("mp-user-host-smoke"),
                        "real ConPTY PowerShell command round-trips through the host's framed pipes");
                    check(child.StandardOutput.ReadToEnd() == "" && child.StandardError.ReadToEnd() == "",
                        "real host uses only its two protocol pipes for output");
                }
                finally
                {
                    if (!child.HasExited) child.Kill();
                    child.WaitForExit(3000);
                    reader.Join(1000);
                }
            }
            HostStopsTree(check, malformed: false);
            HostStopsTree(check, malformed: true);
        }

        private static void HostStopsTree(Action<bool, string> check, bool malformed)
        {
            using (var toHost = new AnonymousPipeServerStream(PipeDirection.Out, HandleInheritability.Inheritable))
            using (var fromHost = new AnonymousPipeServerStream(PipeDirection.In, HandleInheritability.Inheritable))
            using (var ready = new ManualResetEventSlim(false))
            using (var child = Process.Start(new ProcessStartInfo
            {
                FileName = typeof(TerminalHost).Assembly.Location,
                Arguments = "--term-host " + toHost.GetClientHandleAsString() + " " + fromHost.GetClientHandleAsString() + " 120 30",
                UseShellExecute = false, CreateNoWindow = true,
                RedirectStandardOutput = true, RedirectStandardError = true,
                WorkingDirectory = AppDomain.CurrentDomain.BaseDirectory
            }))
            {
                toHost.DisposeLocalCopyOfClientHandle();
                fromHost.DisposeLocalCopyOfClientHandle();
                int descendantId = 0;
                var reader = new Thread(() =>
                {
                    try
                    {
                        var text = new StringBuilder();
                        TerminalHostFrame frame;
                        while ((frame = TerminalHostProtocol.Read(fromHost, true)) != null)
                        {
                            if (frame.Type != TerminalHostFrameType.Data) continue;
                            text.Append(Encoding.UTF8.GetString(frame.Payload));
                            var match = Regex.Match(text.ToString(), @"mp-tree-(\d+)-ready");
                            if (match.Success)
                            {
                                descendantId = int.Parse(match.Groups[1].Value);
                                ready.Set();
                            }
                        }
                    }
                    catch { }
                }) { IsBackground = true };
                reader.Start();
                try
                {
                    TerminalHostProtocol.Write(toHost, TerminalHostFrameType.Data, Encoding.UTF8.GetBytes(
                        "$p=Start-Process -FilePath ($PSHOME+'\\powershell.exe') -ArgumentList '-NoLogo -NoProfile -Command Start-Sleep -Seconds 60' -WindowStyle Hidden -PassThru; "
                        + "Write-Output ('mp-tree-'+$p.Id+'-ready'); Start-Sleep -Seconds 60\r"));
                    bool running = ready.Wait(15000);
                    check(running, "cleanup smoke starts a real PowerShell descendant (malformed=" + malformed + ")");
                    if (!running) return;
                    using (var descendant = Process.GetProcessById(descendantId))
                    {
                        if (malformed) { byte[] bad = Header(255, 0); toHost.Write(bad, 0, bad.Length); toHost.Flush(); }
                        else toHost.Dispose();
                        bool finished = child.WaitForExit(5000);
                        if (!finished) child.Kill();
                        check(finished && child.ExitCode == 1, "host exits promptly on " + (malformed ? "malformed input" : "service pipe loss"));
                        check(descendant.WaitForExit(5000), "host cleanup job kills the shell's descendant");
                    }
                }
                finally
                {
                    if (!child.HasExited) child.Kill();
                    child.WaitForExit(3000);
                    reader.Join(1000);
                }
            }
        }

        private static void Lifecycle(Action<bool, string> check)
        {
            if (!TerminalManager.IsSupported) { Console.WriteLine("  skip  lifecycle: ConPTY export unavailable"); return; }
            var priorLog = Log.SinkForTests;
            var priorDiagnostic = RuntimeDiagnostics.DiagnosticSinkForTests;
            var logs = new List<string>();
            Log.SinkForTests = (level, line) => logs.Add(line);
            RuntimeDiagnostics.DiagnosticSinkForTests = line => { };
            var now = DateTime.UtcNow;
            var sink = new Sink();
            var spawner = new Spawner();
            var manager = new TerminalManager(() => "synthetic-terminal-test", sink, spawner, () => now);
            try
            {
                TerminalUserIdentity identity;
                check(!manager.OpenVerifiedUser("denied", 80, 24, "owner", out identity, spawner).Accepted
                    && identity == null && spawner.Shells.Count == 0, "invalid role refuses before spawning");
                check(manager.OpenVerifiedUser("user1", 80, 24, "tech", out identity, spawner).Accepted
                    && identity.SessionId == 7 && identity.UserName == @"TEST\user", "verified user entry point returns token-derived ack identity");
                string grant = TerminalManager.SignGrant(TerminalManager.DeriveTokenHash("synthetic-terminal-test"),
                    1, 1, 1, "abcdefghijklmnopqrstuv", new DateTimeOffset(now).ToUnixTimeSeconds() + 120);
                check(manager.Open("system1", 80, 24, grant).Accepted, "legacy verified SYSTEM open shares the manager");
                check(manager.OpenVerifiedUser("user2", 80, 24, "admin", out identity, spawner).Reason == "busy"
                    && spawner.Shells.Count == 2, "SYSTEM and user shells share the two-session cap");
                manager.CloseAll(TerminalManager.CloseSocketLost);
                check(spawner.Shells.All(s => s.Killed == 1 && s.Disposed == 1) && manager.ActiveSessionIds.Length == 0,
                    "socket loss tears down both modes exactly once");
                check(sink.Frames.Count == 0, "socket-loss teardown sends no frames");
                foreach (string reason in new[] { "no_user_session", "ambiguous_session", "user_is_admin", "user_token_failed" })
                {
                    spawner.Refusal = reason;
                    check(manager.OpenVerifiedUser("refused", 80, 24, "tech", out identity, spawner).Reason == reason
                        && identity == null && manager.ActiveSessionIds.Length == 0, "native refusal is preserved: " + reason);
                }
                spawner.Refusal = null;
                manager.OpenVerifiedUser("idle", 80, 24, "admin", out identity, spawner);
                var idle = spawner.Shells.Last();
                now += TimeSpan.FromMinutes(15);
                manager.SweepOnce();
                check(idle.Killed == 1 && idle.Disposed == 1 && sink.Frames.Last().Item2["reason"].Equals("idle"),
                    "user session obeys the existing 15-minute idle timeout");
                manager.OpenVerifiedUser("age", 80, 24, "tech", out identity, spawner);
                var age = spawner.Shells.Last();
                now += TimeSpan.FromMinutes(119);
                manager.WriteInput("age", Convert.ToBase64String(new byte[] { 42 }));
                check(age.LastInput.SequenceEqual(new byte[] { 42 }), "user input routes to the user shell");
                now += TimeSpan.FromMinutes(1);
                manager.SweepOnce();
                check(age.Killed == 1 && age.Disposed == 1 && sink.Frames.Last().Item2["reason"].Equals("max_age"),
                    "user session obeys the two-hour cap despite fresh input");
                manager.OpenVerifiedUser("bad", 80, 24, "admin", out identity, spawner);
                var bad = spawner.Shells.Last();
                int frameCount = sink.Frames.Count;
                bad.Output(new byte[65536]);
                check(sink.Frames.Skip(frameCount).Count() == 2
                    && sink.Frames.Skip(frameCount).All(f => f.Item1 == "term_out" && f.Item2.Count == 2),
                    "user output is split into bounded term_out data envelopes only");
                bad.Exit(-1, false); bad.Exit(-1, false);
                check(bad.Killed == 1 && bad.Disposed == 1 && !manager.ActiveSessionIds.Contains("bad")
                    && sink.Frames.Last().Item2["reason"].Equals("error"), "malformed-frame/pump failure tears down exactly once");
                spawner.ExitDuringSpawn = true;
                check(!manager.OpenVerifiedUser("early", 80, 24, "admin", out identity, spawner).Accepted
                    && manager.ActiveSessionIds.Length == 0 && spawner.Shells.Last().Killed == 1
                    && spawner.Shells.Last().Disposed == 1, "host failure before Spawn returns cannot leak a shell or session slot");
                spawner.ExitDuringSpawn = false;
                manager.OpenVerifiedUser("stop", 80, 24, "admin", out identity, spawner);
                manager.Shutdown();
                check(spawner.Shells.Last().Killed == 1 && spawner.Shells.Last().Disposed == 1,
                    "service shutdown tears down a user session");
            }
            finally
            {
                manager.Shutdown();
                Log.SinkForTests = priorLog;
                RuntimeDiagnostics.DiagnosticSinkForTests = priorDiagnostic;
            }
        }

        private static void Refusal(Action<bool, string> check, Action action, string reason)
        {
            string actual = null;
            try { action(); } catch (TerminalUserShellException ex) { actual = ex.Reason; }
            check(actual == reason, "session selection refuses " + reason);
        }

        private sealed class FragmentedStream : MemoryStream
        {
            internal FragmentedStream(byte[] bytes) : base(bytes) { }
            public override int Read(byte[] buffer, int offset, int count) => base.Read(buffer, offset, Math.Min(count, 3));
        }

        private sealed class Sink : ITerminalFrameSink
        {
            internal readonly List<Tuple<string, Dictionary<string, object>>> Frames = new List<Tuple<string, Dictionary<string, object>>>();
            public void Send(string type, Dictionary<string, object> data, string reference) => Frames.Add(Tuple.Create(type, data));
        }

        private sealed class Shell : ITerminalShell
        {
            internal Action<byte[]> Output;
            internal Action<int, bool> Exit;
            internal byte[] LastInput;
            internal int Killed, Disposed;
            public void Write(byte[] data) { LastInput = data; }
            public void Resize(short cols, short rows) { }
            public void Kill() { Killed++; }
            public void Dispose() { Disposed++; }
        }

        private sealed class Spawner : ITerminalShellSpawner, ITerminalUserShellSpawner
        {
            internal readonly List<Shell> Shells = new List<Shell>();
            internal string Refusal;
            internal bool ExitDuringSpawn;
            public ITerminalShell Spawn(short cols, short rows, string command, Action<byte[]> output, Action<int, bool> exit)
            {
                var shell = new Shell { Output = output, Exit = exit };
                Shells.Add(shell);
                if (ExitDuringSpawn) exit(-1, false);
                return shell;
            }
            public ITerminalShell Spawn(short cols, short rows, string role, Action<byte[]> output,
                Action<int, bool> exit, out TerminalUserIdentity identity)
            {
                identity = null;
                if (Refusal != null) throw new TerminalUserShellException(Refusal);
                identity = new TerminalUserIdentity(7, @"TEST\user");
                return Spawn(cols, rows, role, output, exit);
            }
        }
    }
}
