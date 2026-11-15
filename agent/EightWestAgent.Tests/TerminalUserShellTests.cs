using System;
using System.Collections.Generic;
using System.Diagnostics;
using System.IO;
using System.IO.Pipes;
using System.Linq;
using System.Reflection;
using System.Runtime.InteropServices;
using System.Security.AccessControl;
using System.Security.Principal;
using System.Text;
using System.Text.RegularExpressions;
using System.Threading;
using EightWest.Agent;
using Microsoft.Win32.SafeHandles;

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
            PipeNames(assert);
            PipeSecurity(assert);
            PipeAuthentication(assert);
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
            string name = TerminalUserPipe.CreateName();
            byte[] nonce = TerminalUserPipe.CreateNonce();
            string nonceText = TerminalUserPipe.NonceText(nonce);
            foreach (var args in new[] { null, new string[0], new[] { "--term-host" },
                new[] { "--term-host", "0", "8", "80", "24" }, new[] { "--term-host", "-1", "8", "80", "24" },
                new[] { "--other", name, nonceText, "80", "24" },
                new[] { "--term-host", name, nonceText, "513", "24" },
                new[] { "--term-host", name, nonceText, "80", "0" },
                new[] { "--term-host", name, nonceText, "-1", "24" },
                new[] { "--term-host", name, nonceText, " 80", "24" },
                new[] { "--term-host", name, nonceText, "80", "24", "extra" },
                new[] { "--term-host", name, nonceText, "32768", "24" },
                new[] { "--term-host", name, null, "80", "24" },
                new[] { "--term-host", name, nonceText.Substring(1), "80", "24" },
                new[] { "--term-host", name, nonceText + "0", "80", "24" },
                new[] { "--term-host", name, new string('g', 32), "80", "24" },
                new[] { "--term-host", name.Replace(@"\\.\", @"\\remote\"), nonceText, "80", "24" },
                new[] { "--term-host", null, nonceText, "80", "24" } })
                check(TerminalHost.Run(args) == TerminalHost.InvalidArgumentsExitCode, "host refuses missing/malformed pipe arguments");
            foreach (string text in new[] { nonceText, nonceText.ToUpperInvariant() })
            {
                string parsedName;
                byte[] parsedNonce;
                short cols, rows;
                check(TerminalHost.TryParseArguments(new[] { "--term-host", name, text, "512", "1" },
                    out parsedName, out parsedNonce, out cols, out rows) && parsedName == name
                    && parsedNonce.SequenceEqual(nonce) && cols == 512 && rows == 1,
                    "host parses the exact local pipe name, 128-bit nonce and bounded dimensions");
            }
            var logs = new List<string>();
            var priorLog = Log.SinkForTests;
            var priorDiagnostic = RuntimeDiagnostics.DiagnosticSinkForTests;
            try
            {
                Log.SinkForTests = (level, line) => logs.Add(line);
                RuntimeDiagnostics.DiagnosticSinkForTests = logs.Add;
                check(TerminalHost.Run(new[] { "--term-host", name, "bad", "80", "24" }) == 2,
                    "invalid nonce refuses before pipe connection or shell startup");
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

        private static void PipeNames(Action<bool, string> check)
        {
            var names = Enumerable.Range(0, 64).Select(i => TerminalUserPipe.CreateName()).ToArray();
            check(names.All(TerminalUserPipe.IsValidName) && names.Distinct().Count() == names.Length,
                "CSPRNG pipe names have the exact prefix and independent 128-bit hex suffixes");
            string suffix = new string('a', 32);
            check(TerminalUserPipe.IsValidName(TerminalUserPipe.NamePrefix + suffix.ToUpperInvariant()),
                "pipe-name validator accepts upper-case hex suffixes");
            foreach (string name in new[] { null, "", suffix, TerminalUserPipe.NamePrefix,
                TerminalUserPipe.NamePrefix + suffix.Substring(1), TerminalUserPipe.NamePrefix + suffix + "0",
                TerminalUserPipe.NamePrefix + new string('g', 32),
                TerminalUserPipe.NamePrefix.ToUpperInvariant() + suffix,
                @"\\remote\pipe\milepost-term-" + suffix, @"\\?\pipe\milepost-term-" + suffix,
                TerminalUserPipe.NamePrefix + suffix + "\n", TerminalUserPipe.NamePrefix + suffix + @"\child",
                TerminalUserPipe.NamePrefix + suffix.Substring(1) + "\0" })
                check(!TerminalUserPipe.IsValidName(name), "pipe name rejects other namespaces, lengths and non-hex characters");
            byte[] nonce = TerminalUserPipe.CreateNonce(), parsed;
            check(nonce.Length == 16 && TerminalUserPipe.TryParseNonce(TerminalUserPipe.NonceText(nonce), out parsed)
                && parsed.SequenceEqual(nonce), "runtime-generated 128-bit nonce survives command-line encoding");
        }

        private static void PipeSecurity(Action<bool, string> check)
        {
            var user = new SecurityIdentifier("S-1-5-21-1-2-3-1001"); // synthetic account SID, not a credential
            CheckDacl(check, TerminalUserPipe.CreateSecurity(user), user, "constructed");
            string name = TerminalUserPipe.CreateName();
            using (var current = WindowsIdentity.GetCurrent())
            using (var pipe = TerminalUserPipe.CreateServer(name, current.User))
            {
                CheckDacl(check, pipe.GetAccessControl(), current.User, "native pipe");
                uint flags;
                check(GetHandleInformation(pipe.SafePipeHandle, out flags) && (flags & 1) == 0,
                    "server pipe handle is not inheritable");
                uint mode, output, input, maximum;
                check(GetNamedPipeInfo(pipe.SafePipeHandle, out mode, out output, out input, out maximum) && maximum == 1,
                    "native pipe permits exactly one server instance");
                bool rejected = false;
                try { using (TerminalUserPipe.CreateServer(name, current.User)) { } }
                catch (System.ComponentModel.Win32Exception) { rejected = true; }
                check(rejected, "creating an already reserved pipe name fails instead of attaching another server");
            }
        }

        private static void CheckDacl(Action<bool, string> check, System.IO.Pipes.PipeSecurity security,
            SecurityIdentifier user, string label)
        {
            var rules = security.GetAccessRules(true, true, typeof(SecurityIdentifier)).Cast<PipeAccessRule>().ToArray();
            var system = new SecurityIdentifier(WellKnownSidType.LocalSystemSid, null);
            check(rules.Length == 2 && rules.Count(r => r.IdentityReference.Equals(system)) == 1
                && rules.Count(r => r.IdentityReference.Equals(user)) == 1,
                label + " DACL contains exactly SYSTEM and the target token SID");
            check(security.AreAccessRulesProtected && rules.All(r => !r.IsInherited
                && r.InheritanceFlags == InheritanceFlags.None && r.PropagationFlags == PropagationFlags.None
                && r.AccessControlType == AccessControlType.Allow), label + " DACL is protected with no inherited ACEs");
            check(rules.Where(r => r.IdentityReference.Equals(user))
                .All(r => (r.PipeAccessRights & PipeAccessRights.CreateNewInstance) == 0),
                label + " user ACE grants data IO without permission to create a server instance");
        }

        private static void PipeAuthentication(Action<bool, string> check)
        {
            byte[] nonce = TerminalUserPipe.CreateNonce();
            var correct = Tuple.Create(42u, 7u);
            foreach (var identity in new[] { Tuple.Create(43u, 7u), Tuple.Create(42u, 8u), null })
                CheckHandshake(check, nonce, new byte[0], handle => identity, false,
                    "wrong/missing kernel PID or session refuses before reading nonce bytes");
            CheckHandshake(check, nonce, new byte[0], handle => { throw new IOException(); }, false,
                "kernel identity query failure refuses");
            foreach (int index in new[] { 0, 7, 15 })
            {
                var wrong = (byte[])nonce.Clone();
                wrong[index] ^= 1;
                CheckHandshake(check, nonce, Encode(TerminalHostFrameType.Data, wrong), handle => correct, false,
                    "wrong nonce refuses, including first/middle/last-byte mismatch");
            }
            foreach (var bytes in new[] { Header(1, 15), Header(1, 17), Header(1, uint.MaxValue),
                Header(255, 16), Encode(TerminalHostFrameType.Exit, TerminalHostProtocol.Int32Payload(0)) })
                CheckHandshake(check, nonce, bytes, handle => correct, false,
                    "nonce requires a Data frame with exactly 16 bytes");
            CheckHandshake(check, nonce, Encode(TerminalHostFrameType.Data, nonce), handle => correct, true,
                "matching PID/session/nonce authenticates and consumes exactly one frame");
            foreach (var bytes in new[] { new byte[0], new byte[] { 1, 16 }, Header(1, 16).Concat(new byte[15]).ToArray() })
                CheckHandshake(check, nonce, bytes, handle => correct, false,
                    "connected client with a missing/truncated nonce times out", 150);
            using (var current = WindowsIdentity.GetCurrent())
            using (var pipe = TerminalUserPipe.CreateServer(TerminalUserPipe.CreateName(), current.User))
            {
                var handle = pipe.SafePipeHandle;
                var watch = Stopwatch.StartNew();
                Refusal(check, () => TerminalUserPipe.AcceptHost(pipe, 42, 7, nonce, timeoutMilliseconds: 150), "user_token_failed");
                check(handle.IsClosed && watch.ElapsedMilliseconds < 3000,
                    "connection timeout closes the pending server promptly");
            }
        }

        private static void CheckHandshake(Action<bool, string> check, byte[] nonce, byte[] firstBytes,
            Func<SafePipeHandle, Tuple<uint, uint>> identity, bool accepted, string label, int timeout = 2000)
        {
            string name = TerminalUserPipe.CreateName();
            using (var current = WindowsIdentity.GetCurrent())
            using (var server = TerminalUserPipe.CreateServer(name, current.User))
            using (var client = TerminalUserPipe.Connect(name))
            {
                var handle = server.SafePipeHandle;
                if (firstBytes.Length > 0) client.Write(firstBytes, 0, firstBytes.Length);
                if (accepted) TerminalHostProtocol.Write(client, TerminalHostFrameType.Data, new byte[] { 42 });
                var watch = Stopwatch.StartNew();
                string refusal = null;
                try { TerminalUserPipe.AcceptHost(server, 42, 7, nonce, identity, timeout); }
                catch (TerminalUserShellException error) { refusal = error.Reason; }
                check(accepted ? refusal == null && !handle.IsClosed
                    && TerminalHostProtocol.Read(server, true).Payload.SequenceEqual(new byte[] { 42 })
                    : refusal == "user_token_failed" && handle.IsClosed, label);
                if (timeout == 150) check(watch.ElapsedMilliseconds < 3000, "handshake deadline cancels pending reads promptly");
            }
        }

        [DllImport("kernel32.dll", SetLastError = true)]
        private static extern bool GetHandleInformation(SafePipeHandle handle, out uint flags);
        [DllImport("kernel32.dll", SetLastError = true)]
        private static extern bool GetNamedPipeInfo(SafePipeHandle handle, out uint flags,
            out uint outBufferSize, out uint inBufferSize, out uint maxInstances);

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
            using (var host = new HostFixture(80, 24))
            {
                var pipe = host.Pipe;
                var child = host.Child;
                check(pipe.IsConnected, "real host authenticates via native PID/session queries and its first nonce frame");
                var data = new List<byte>();
                int? exit = null;
                Exception failure = null;
                var reader = new Thread(() =>
                {
                    try
                    {
                        TerminalHostFrame frame;
                        while ((frame = TerminalHostProtocol.Read(pipe, true)) != null)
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
                    TerminalHostProtocol.Write(pipe, TerminalHostFrameType.Resize, TerminalHostProtocol.ResizePayload(100, 30));
                    TerminalHostProtocol.Write(pipe, TerminalHostFrameType.Data,
                        Encoding.UTF8.GetBytes("Write-Output ('mp-user-' + 'host-smoke'); exit 7\r"));
                    bool finished = child.WaitForExit(20000);
                    if (!finished) child.Kill();
                    bool drained = reader.Join(3000);
                    check(finished && child.ExitCode == 7, "real host starts PowerShell and returns its exit status");
                    check(drained && failure == null && exit == 7, "real host emits bounded output followed by a valid exit frame");
                    check(drained && Encoding.UTF8.GetString(data.ToArray()).Contains("mp-user-host-smoke"),
                        "real ConPTY PowerShell command round-trips through the authenticated duplex pipe");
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
            using (var ready = new ManualResetEventSlim(false))
            using (var host = new HostFixture(120, 30))
            {
                var pipe = host.Pipe;
                var child = host.Child;
                int descendantId = 0;
                var reader = new Thread(() =>
                {
                    try
                    {
                        var text = new StringBuilder();
                        TerminalHostFrame frame;
                        while ((frame = TerminalHostProtocol.Read(pipe, true)) != null)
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
                    TerminalHostProtocol.Write(pipe, TerminalHostFrameType.Data, Encoding.UTF8.GetBytes(
                        "$p=Start-Process -FilePath ($PSHOME+'\\powershell.exe') -ArgumentList '-NoLogo -NoProfile -Command Start-Sleep -Seconds 60' -WindowStyle Hidden -PassThru; "
                        + "Write-Output ('mp-tree-'+$p.Id+'-ready'); Start-Sleep -Seconds 60\r"));
                    bool running = ready.Wait(15000);
                    check(running, "cleanup smoke starts a real PowerShell descendant (malformed=" + malformed + ")");
                    if (!running) return;
                    using (var descendant = Process.GetProcessById(descendantId))
                    {
                        if (malformed) { byte[] bad = Header(255, 0); pipe.Write(bad, 0, bad.Length); pipe.Flush(); }
                        else pipe.Dispose();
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

        private sealed class HostFixture : IDisposable
        {
            internal NamedPipeServerStream Pipe { get; private set; }
            internal Process Child { get; private set; }

            internal HostFixture(short cols, short rows)
            {
                try
                {
                    string name = TerminalUserPipe.CreateName();
                    byte[] nonce = TerminalUserPipe.CreateNonce();
                    using (var current = WindowsIdentity.GetCurrent())
                        Pipe = TerminalUserPipe.CreateServer(name, current.User);
                    string exe = typeof(TerminalHost).Assembly.Location;
                    var command = new StringBuilder("\"" + exe + "\" --term-host " + name + " "
                        + TerminalUserPipe.NonceText(nonce) + " " + cols + " " + rows);
                    var startup = new HostStartupInfoEx
                    {
                        Info = new HostStartupInfo { Size = Marshal.SizeOf(typeof(HostStartupInfoEx)), Desktop = @"winsta0\default" }
                    };
                    HostProcessInformation process;
                    // Same-session native launch with FALSE inheritance and no handle attribute list.
                    if (!CreateProcess(exe, command, IntPtr.Zero, IntPtr.Zero, false,
                        0x00080000 | 0x08000000 | 0x00000400, IntPtr.Zero, AppDomain.CurrentDomain.BaseDirectory,
                        ref startup, out process)) throw new System.ComponentModel.Win32Exception();
                    try
                    {
                        Child = Process.GetProcessById((int)process.ProcessId);
                        // Cache a managed process handle while it is alive, so ExitCode remains
                        // available even after the native launch handle is closed and the child exits.
                        if (Child.Handle == IntPtr.Zero) throw new InvalidOperationException();
                    }
                    finally { CloseHandle(process.Thread); CloseHandle(process.Process); }
                    using (var current = Process.GetCurrentProcess())
                        TerminalUserPipe.AcceptHost(Pipe, (uint)Child.Id, (uint)current.SessionId, nonce);
                }
                catch { Dispose(); throw; }
            }

            public void Dispose()
            {
                Pipe?.Dispose();
                if (Child != null)
                {
                    if (!Child.HasExited) Child.Kill();
                    Child.WaitForExit(3000);
                    Child.Dispose();
                }
            }
        }

        [StructLayout(LayoutKind.Sequential, CharSet = CharSet.Unicode)]
        private struct HostStartupInfo
        {
            public int Size; public string Reserved, Desktop, Title;
            public int X, Y, XSize, YSize, XCountChars, YCountChars, FillAttribute, Flags;
            public short ShowWindow, ReservedSize; public IntPtr Reserved2, StdInput, StdOutput, StdError;
        }
        [StructLayout(LayoutKind.Sequential)]
        private struct HostStartupInfoEx { public HostStartupInfo Info; public IntPtr Attributes; }
        [StructLayout(LayoutKind.Sequential)]
        private struct HostProcessInformation { public IntPtr Process, Thread; public uint ProcessId, ThreadId; }
        [DllImport("kernel32.dll", CharSet = CharSet.Unicode, SetLastError = true)]
        private static extern bool CreateProcess(string application, StringBuilder command, IntPtr processSecurity,
            IntPtr threadSecurity, bool inherit, uint flags, IntPtr environment, string directory,
            ref HostStartupInfoEx startup, out HostProcessInformation process);
        [DllImport("kernel32.dll", SetLastError = true)]
        private static extern bool CloseHandle(IntPtr handle);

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
