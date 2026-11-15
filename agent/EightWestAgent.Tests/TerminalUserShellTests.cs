using System;
using System.Collections.Generic;
using System.Collections.Concurrent;
using System.Diagnostics;
using System.IO;
using System.IO.Pipes;
using System.Linq;
using System.Net.WebSockets;
using System.Reflection;
using System.Runtime.InteropServices;
using System.Security.AccessControl;
using System.Security.Principal;
using System.Text;
using System.Text.RegularExpressions;
using System.Threading;
using System.Threading.Tasks;
using System.Web.Script.Serialization;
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
            QueueBounds(assert);
            InputBackpressure(assert);
            ConcurrentOpens(assert);
            OutputBackpressure(assert);
            OpenOutputOrdering(assert);
            SocketCancellationIsolation(assert);
            ManagerSocketIsolation(assert);
            CloseReasonVocabulary(assert);
            SystemOutputDeadline(assert);
            SystemOutputDeadlineCallbackFailure(assert);
            SystemOutputErrorLabel(assert);
            ClosedSocketWaiters(assert);
            RealtimeWatchdogs(assert);
        }

        private static void Sessions(Action<bool, string> check)
        {
            var console = new TerminalUserSession(1, true, "console.user");
            var remote = new TerminalUserSession(2, true, "remote.user");
            var disconnected = new TerminalUserSession(3, false, "disconnected.user");
            var empty = new TerminalUserSession(4, true, "");
            var inactiveConsole = new TerminalUserSession(1, false, "console.user");
            check(TerminalUserPolicy.PickSession(new[] { remote, console }, 1).SessionId == 1,
                "active console wins when several users are active");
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
            // Literal independent expectations, not a second copy of TokenRefusal's condition.
            var cases = new[] {
                Tuple.Create(false, 1, "admin", (string)null),
                Tuple.Create(false, 1, "tech", (string)null),
                Tuple.Create(false, 2, "admin", "user_is_admin"),
                Tuple.Create(false, 2, "tech", "user_is_admin"),
                Tuple.Create(false, 3, "admin", (string)null),
                Tuple.Create(false, 3, "tech", "user_is_admin"),
                Tuple.Create(true, 1, "admin", "user_is_admin"),
                Tuple.Create(true, 1, "tech", "user_is_admin"),
                Tuple.Create(true, 2, "admin", "user_is_admin"),
                Tuple.Create(true, 2, "tech", "user_is_admin"),
                Tuple.Create(true, 3, "admin", "user_is_admin"),
                Tuple.Create(true, 3, "tech", "user_is_admin")
            };
            foreach (var row in cases)
                check(TerminalUserPolicy.TokenRefusal(row.Item1, (TerminalTokenElevationType)row.Item2, row.Item3) == row.Item4,
                    "literal token table: type=" + row.Item2 + ", elevated=" + row.Item1 + ", role=" + row.Item3);
            foreach (var role in new[] { null, "", "owner", "Admin", "TECH" })
                check(TerminalUserPolicy.TokenRefusal(false, TerminalTokenElevationType.Default, role) == "grant_invalid",
                    "unrecognized role cannot enter user shell");
            check(TerminalUserPolicy.TokenRefusal(false, (TerminalTokenElevationType)0, "admin") == "user_token_failed",
                "unknown token elevation type refuses");
        }

        private static void UserNames(Action<bool, string> check)
        {
            foreach (var name in new[] { @"DOMAIN\First Last", "user.name_01-test@example.com", new string('A', 64),
                "Jos\u00e9", "DOMAIN\\\u7528\u6237", "\u0661\u2167\u00b2", "\U00010400\U0001d7ce",
                string.Concat(Enumerable.Repeat("\U00010400", 32)) })
                check(TerminalUserPolicy.IsValidUserName(name), "approved audit username charset and bound");
            foreach (var name in new[] { null, "", " ", new string('A', 65), "alice\n", "alice\r", "alice\t",
                "a\u0301", "a\u00a0b", "a\u2028b", "a\u200db", "a\u007fb", "\ud800", "\udc00", "\U0001f600",
                string.Concat(Enumerable.Repeat("\U00010400", 33)), "alice/other", "alice:other", "alice\0", "alice'", "alice\"", "alice$", "alice;", "alice|" })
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
            var user = new SecurityIdentifier("S-1-5-5-123-456"); // synthetic logon SID
            var account = new SecurityIdentifier("S-1-5-21-1-2-3-1001");
            var groups = new[] { new KeyValuePair<SecurityIdentifier, uint>(account, 7),
                new KeyValuePair<SecurityIdentifier, uint>(user, 0xc0000007) };
            check(TerminalUserPipe.SelectLogonSid(groups).Equals(user), "TokenGroups selects SE_GROUP_LOGON_ID, not the account SID");
            foreach (uint flags in new uint[] { 0, 7, 0x40000000, 0x80000000 })
                Refusal(check, () => TerminalUserPipe.SelectLogonSid(new[] {
                    new KeyValuePair<SecurityIdentifier, uint>(user, flags) }), "user_token_failed");
            Refusal(check, () => TerminalUserPipe.SelectLogonSid(new KeyValuePair<SecurityIdentifier, uint>[0]), "user_token_failed");
            Refusal(check, () => TerminalUserPipe.CreateSecurity(account), "user_token_failed");
            Refusal(check, () => TerminalUserPipe.CreateSecurity(null), "user_token_failed");
            CheckDacl(check, TerminalUserPipe.CreateSecurity(user), user, "constructed");
            string name = TerminalUserPipe.CreateName();
            using (var current = WindowsIdentity.GetCurrent())
            using (var pipe = TerminalUserPipe.CreateServer(name, TerminalUserPipe.ReadLogonSid(current.Token)))
            {
                CheckDacl(check, pipe.GetAccessControl(), TerminalUserPipe.ReadLogonSid(current.Token), "native pipe");
                uint flags;
                check(GetHandleInformation(pipe.SafePipeHandle, out flags) && (flags & 1) == 0,
                    "server pipe handle is not inheritable");
                uint mode, output, input, maximum;
                check(GetNamedPipeInfo(pipe.SafePipeHandle, out mode, out output, out input, out maximum) && maximum == 1,
                    "native pipe permits exactly one server instance");
                bool rejected = false;
                try { using (TerminalUserPipe.CreateServer(name, TerminalUserPipe.ReadLogonSid(current.Token))) { } }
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
                label + " DACL contains exactly SYSTEM and the target token logon SID");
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
            using (var pipe = TerminalUserPipe.CreateServer(TerminalUserPipe.CreateName(), TerminalUserPipe.ReadLogonSid(current.Token)))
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
            using (var server = TerminalUserPipe.CreateServer(name, TerminalUserPipe.ReadLogonSid(current.Token)))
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
            foreach (bool logProbe in new[] { false, true })
            using (var host = new HostFixture(80, 24, logProbe))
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
                        Encoding.UTF8.GetBytes("Write-Output ('mp-history-' + (Get-PSReadLineOption).HistorySaveStyle); "
                            + "Set-PSReadLineOption -HistorySavePath '" + host.HistoryPath.Replace("'", "''") + "'\r"
                            + "Write-Output ('mp-user-' + 'host-smoke')\r"
                            + "Set-PSReadLineOption -HistorySavePath '" + host.NewHistoryPath.Replace("'", "''") + "'\r"
                            + "Write-Output ('mp-new-' + 'history'); exit 7\r"));
                    bool finished = child.WaitForExit(20000);
                    if (!finished) child.Kill();
                    bool drained = reader.Join(3000);
                    check(finished && child.ExitCode == 7, "real host starts PowerShell and returns its exit status");
                    check(drained && failure == null && exit == 7, "real host emits bounded output followed by a valid exit frame");
                    check(drained && Encoding.UTF8.GetString(data.ToArray()).Contains("mp-user-host-smoke"),
                        "real ConPTY PowerShell command round-trips through the authenticated duplex pipe");
                    check(drained && Encoding.UTF8.GetString(data.ToArray()).Contains("mp-history-SaveNothing"),
                        "PSReadLine history saving is disabled before the first interactive command");
                    check(File.ReadAllText(host.HistoryPath) == "synthetic-existing-history\r\n"
                        && !File.Exists(host.NewHistoryPath), "interactive commands neither change existing history nor create a history file");
                    if (logProbe) check(finished && child.ExitCode == 7,
                        "valid host run calls neither agent logging nor diagnostics (instrumented child exits 93 on any call)");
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
            private readonly string _directory = Path.Combine(AppDomain.CurrentDomain.BaseDirectory, "terminal-host-" + Guid.NewGuid().ToString("N"));
            internal string HistoryPath => Path.Combine(_directory, "ConsoleHost_history.txt");
            internal string NewHistoryPath => Path.Combine(_directory, "new-history.txt");

            internal HostFixture(short cols, short rows, bool logProbe = false)
            {
                try
                {
                    Directory.CreateDirectory(_directory);
                    File.WriteAllText(HistoryPath, "synthetic-existing-history\r\n");
                    string name = TerminalUserPipe.CreateName();
                    byte[] nonce = TerminalUserPipe.CreateNonce();
                    using (var current = WindowsIdentity.GetCurrent())
                        Pipe = TerminalUserPipe.CreateServer(name, TerminalUserPipe.ReadLogonSid(current.Token));
                    string exe = logProbe ? typeof(TerminalUserShellTests).Assembly.Location : typeof(TerminalHost).Assembly.Location;
                    var command = new StringBuilder("\"" + exe + "\" " + (logProbe ? "--terminal-user-host-log-probe " : "") + "--term-host " + name + " "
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
                // Delete only known synthetic fixtures owned by this instance, never profile data.
                if (File.Exists(HistoryPath)) File.Delete(HistoryPath);
                if (File.Exists(NewHistoryPath)) File.Delete(NewHistoryPath);
                if (Directory.Exists(_directory)) Directory.Delete(_directory);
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
                SpinWait.SpinUntil(() => sink.Frames.Count >= frameCount + 2, 3000);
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
                check(!sink.Frames.Any(f => f.Item1 == "term_close" && f.Item2["sid"].Equals("early")),
                    "a denied open never emits a stray term_close");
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

        private static void QueueBounds(Action<bool, string> check)
        {
            foreach (string direction in new[] { "input", "output" })
            using (var entered = new ManualResetEventSlim())
            using (var release = new ManualResetEventSlim())
            using (var failed = new ManualResetEventSlim())
            {
                int writes = 0, faults = 0, failureThread = 0;
                string reason = null;
                using (var queue = new TerminalByteQueue((bytes, cancellation) =>
                {
                    Interlocked.Increment(ref writes);
                    entered.Set();
                    release.Wait(); // deliberately stalled consumer; cleanup must not wait for it
                }, why => { reason = why; failureThread = Thread.CurrentThread.ManagedThreadId;
                    Interlocked.Increment(ref faults); failed.Set(); }, direction + "_overflow", direction + "_timeout", 10000))
                {
                    try
                    {
                        queue.Start();
                        check(queue.Enqueue(new byte[65536]) && entered.Wait(3000), direction + " queue starts one writer");
                        for (int i = 0; i < 3; i++) check(queue.Enqueue(new byte[65536]), direction + " capacity includes queued frames");
                        check(queue.PendingBytes == 262144 && writes == 1, direction + " byte cap includes the stalled in-flight frame");
                        var watch = Stopwatch.StartNew();
                        int producerThread = Thread.CurrentThread.ManagedThreadId;
                        check(!queue.Enqueue(new byte[1], direction == "input" ? 0 : 40), direction + " overflow refuses the frame");
                        check(watch.ElapsedMilliseconds < 1000, direction + " producer is bounded while consumer is blocked");
                        check(failed.Wait(3000) && reason == direction + "_overflow" && failureThread != producerThread,
                            direction + " overflow requests teardown off the producer thread with its clear reason");
                        check(!queue.Enqueue(new byte[1]) && faults == 1 && queue.PendingBytes == 0,
                            direction + " fault clears retained data and fires once");
                    }
                    finally { release.Set(); }
                }
            }
            foreach (string direction in new[] { "input", "output" })
            using (var failed = new ManualResetEventSlim())
            {
                string reason = null;
                using (var queue = new TerminalByteQueue((bytes, cancellation) => cancellation.WaitHandle.WaitOne(),
                    why => { reason = why; failed.Set(); }, direction + "_overflow", direction + "_timeout", 80))
                {
                    queue.Start(); queue.Enqueue(new byte[1]);
                    check(failed.Wait(3000) && reason == direction + "_timeout", direction + " stalled IO triggers its deadline and teardown");
                }
            }
            using (var failed = new ManualResetEventSlim())
            using (var queue = new TerminalByteQueue((bytes, ct) => { }, why => failed.Set(), "overflow", "timeout"))
            {
                for (int i = 0; i < 256; i++) queue.Enqueue(new byte[1]); // deliberately not started
                check(!queue.Enqueue(new byte[1]) && failed.Wait(3000), "tiny frames cannot bypass the separate 256-frame memory bound");
            }
        }

        private static ITerminalShell Relay(Stream input, Stream output, Action<int, bool> exit)
        {
            var type = typeof(TerminalHost).Assembly.GetType("EightWest.Agent.TerminalUserShell");
            var shell = (ITerminalShell)Activator.CreateInstance(type, true);
            type.GetField("_input", BindingFlags.NonPublic | BindingFlags.Instance).SetValue(shell, input);
            type.GetField("_output", BindingFlags.NonPublic | BindingFlags.Instance).SetValue(shell, output);
            type.GetField("_onExit", BindingFlags.NonPublic | BindingFlags.Instance).SetValue(shell, exit);
            type.GetMethod("StartWriter", BindingFlags.NonPublic | BindingFlags.Instance).Invoke(shell, null);
            return shell;
        }

        private static void InputBackpressure(Action<bool, string> check)
        {
            // Exercise the real named-pipe write, with a connected peer that never reads.
            foreach (bool overflow in new[] { true, false })
            using (var current = WindowsIdentity.GetCurrent())
            using (var stopped = new ManualResetEventSlim())
            {
                string name = TerminalUserPipe.CreateName();
                using (var pipe = TerminalUserPipe.CreateServer(name, TerminalUserPipe.ReadLogonSid(current.Token)))
                using (var client = TerminalUserPipe.Connect(name))
                {
                    pipe.WaitForConnection();
                    int exits = 0;
                    var shell = Relay(pipe, new MemoryStream(), (code, clean) => { Interlocked.Increment(ref exits); stopped.Set(); });
                    try
                    {
                        var elapsed = Stopwatch.StartNew();
                        // Two frames exceed the OS pipe buffer without filling our 256 KB queue.
                        shell.Write(new byte[65536]); shell.Write(new byte[65536]);
                        shell.Resize(120, 30);
                        if (overflow) for (int i = 0; i < 8; i++) shell.Write(new byte[65536]);
                        check(elapsed.ElapsedMilliseconds < 1000, "real user input/resize returns promptly despite a non-reading host");
                        check(stopped.Wait(6000) && exits == 1
                            && ((ITerminalShellCloseReason)shell).CloseReason == (overflow ? "input_overflow" : "input_timeout"),
                            "blocked native pipe tears down once for " + (overflow ? "overflow" : "write timeout"));
                        check(!pipe.IsConnected, "input failure closes the authenticated pipe");
                    }
                    finally { shell.Dispose(); }
                }
            }
        }

        private static void ConcurrentOpens(Action<bool, string> check)
        {
            var prior = Log.SinkForTests;
            Log.SinkForTests = (level, text) => { };
            try
            {
                using (var release = new ManualResetEventSlim())
                using (var entered = new CountdownEvent(2))
                using (var complete = new CountdownEvent(8))
                {
                    var sink = new Sink();
                    var spawner = new BlockingSpawner(release, entered);
                    var manager = new TerminalManager(() => "synthetic", sink);
                    var results = new ConcurrentQueue<TerminalOpenResult>();
                    try
                    {
                        var callers = Enumerable.Range(0, 8).Select(i => Task.Run(() => manager.OpenVerifiedUserAsync(
                            "parallel-" + i, 80, 24, "tech", (result, identity) => { results.Enqueue(result); complete.Signal(); }, spawner))).ToArray();
                        check(Task.WaitAll(callers, 3000), "concurrent open calls return while native startup is still blocked");
                        check(entered.Wait(3000) && spawner.Calls == 2 && manager.ActiveSessionIds.Length == 2,
                            "exactly two pending opens reserve the shared cap");
                        check(results.Count == 6 && results.All(r => !r.Accepted && r.Reason == "busy"),
                            "all six competing opens refuse busy without spawning");
                        bool duplicate = false;
                        manager.OpenVerifiedUserAsync(manager.ActiveSessionIds[0], 80, 24, "tech",
                            (r, identity) => duplicate = r.Reason == "busy", spawner);
                        check(duplicate && spawner.Calls == 2, "duplicate pending sid does not start another host");
                        var watch = Stopwatch.StartNew();
                        manager.WriteInput("parallel-0", "YQ=="); manager.Resize("parallel-0", 100, 30);
                        manager.CloseAll(TerminalManager.CloseSocketLost);
                        check(watch.ElapsedMilliseconds < 1000 && manager.ActiveSessionIds.Length == 2,
                            "socket loss can cancel reservations without waiting for spawn; unfinished workers retain their slots");
                        release.Set();
                        check(complete.Wait(3000) && results.All(r => !r.Accepted) && manager.ActiveSessionIds.Length == 0,
                            "cancelled pending opens deny on completion and cannot resurrect sessions");
                        check(spawner.Shells.All(s => s.Killed == 1 && s.Disposed == 1) && !sink.Frames.Any(),
                            "cancelled spawn results are disposed exactly once and emit no stray close");
                    }
                    finally { release.Set(); manager.Shutdown(); }
                }

                using (var release = new ManualResetEventSlim())
                using (var entered = new CountdownEvent(1))
                using (var complete = new ManualResetEventSlim())
                {
                    var sink = new Sink();
                    var immediate = new Spawner();
                    var blocking = new BlockingSpawner(release, entered);
                    var manager = new TerminalManager(() => "synthetic", sink);
                    try
                    {
                        TerminalUserIdentity identity;
                        manager.OpenVerifiedUser("live", 80, 24, "tech", out identity, immediate);
                        TerminalOpenResult pending = null;
                        manager.OpenVerifiedUserAsync("pending", 80, 24, "tech", (r, who) => { pending = r; complete.Set(); }, blocking);
                        check(entered.Wait(3000) && !complete.IsSet, "open acknowledgement waits for the host to finish startup");
                        var watch = Stopwatch.StartNew();
                        manager.WriteInput("live", "YQ=="); manager.Resize("live", 100, 30); manager.Close("live");
                        check(watch.ElapsedMilliseconds < 1000 && immediate.Shells[0].LastInput[0] == 97 && immediate.Shells[0].Killed == 1,
                            "existing session input, resize and close remain usable while another host is accepting");
                        release.Set();
                        check(complete.Wait(3000) && pending.Accepted, "successful background open delivers its acceptance after spawn");
                    }
                    finally { release.Set(); manager.Shutdown(); }
                }
            }
            finally { Log.SinkForTests = prior; }
        }

        private static void OutputBackpressure(Action<bool, string> check)
        {
            var prior = Log.SinkForTests;
            var logs = new ConcurrentQueue<string>();
            Log.SinkForTests = (level, text) => logs.Enqueue(text);
            var sink = new StalledSink();
            var spawner = new Spawner();
            var manager = new TerminalManager(() => "synthetic", sink);
            try
            {
                TerminalUserIdentity identity;
                manager.OpenVerifiedUser("flood", 80, 24, "tech", out identity, spawner);
                var shell = spawner.Shells[0];
                var producer = Task.Run(() => { for (int i = 0; i < 32; i++) shell.Output(new byte[32768]); });
                check(sink.Entered.Wait(3000), "user output reaches the completion-aware socket sink");
                var watch = Stopwatch.StartNew();
                manager.WriteInput("flood", "YQ=="); manager.Resize("flood", 100, 30);
                check(watch.ElapsedMilliseconds < 1000, "a blocked output send does not occupy the receive thread");
                check(producer.Wait(20000) && SpinWait.SpinUntil(() => shell.Disposed == 1, 3000),
                    "a flooded/stalled user output stream tears down within the 15-second output deadline");
                check(sink.Calls == 1 && sink.MaxConcurrent == 1 && manager.ActiveSessionIds.Length == 0,
                    "a stalled socket retains at most one outstanding send for the session");
                SpinWait.SpinUntil(() => sink.Frames.Any(f => f.Item1 == "term_close"), 3000);
                check(sink.Frames.Count(f => f.Item1 == "term_close") == 1
                    && sink.Frames.Last().Item2["reason"].Equals("error"),
                    "output backpressure reports exactly one portal-compatible error close");
                check(SpinWait.SpinUntil(() => logs.Any(line => line == "Terminal: session closed, reason=output_timeout"
                    || line == "Terminal: session closed, reason=output_overflow"), 3000),
                    "output backpressure preserves its specific reason in the local log");
            }
            finally { manager.Shutdown(); Log.SinkForTests = prior; }
        }

        private static void OpenOutputOrdering(Action<bool, string> check)
        {
            var prior = Log.SinkForTests;
            Log.SinkForTests = (level, text) => { };
            try
            {
                foreach (bool earlyExit in new[] { false, true })
                using (var completed = new ManualResetEventSlim())
                {
                    var sink = new Sink();
                    var spawner = new OpeningOutputSpawner { EarlyExit = earlyExit };
                    var manager = new TerminalManager(() => "synthetic", sink);
                    TerminalOpenResult result = null;
                    TerminalUserIdentity identity = null;
                    bool outputBeforeAck = false;
                    try
                    {
                        manager.OpenVerifiedUserAsync("ordered", 80, 24, "tech", (r, who) =>
                        {
                            result = r; identity = who;
                            outputBeforeAck = sink.Frames.Any();
                            sink.Send("term_open_ack", new Dictionary<string, object> { ["accepted"] = r.Accepted }, null);
                            if (r.Accepted) spawner.Shell.Exit(7, true); // races with ack completion
                            completed.Set();
                        }, spawner);
                        check(completed.Wait(3000) && result.Accepted != earlyExit,
                            "background open reports the actual startup outcome (early exit=" + earlyExit + ")");
                        check(!outputBeforeAck, "queued startup output never escapes before the open acknowledgement");
                        if (earlyExit)
                        {
                            check(identity == null && sink.Frames.Count == 1 && sink.Frames.Single().Item1 == "term_open_ack",
                                "failed background startup emits its denial only, with no output, identity or stray close");
                            check(spawner.Shell.Killed == 1 && spawner.Shell.Disposed == 1,
                                "a host that dies during background spawn is disposed exactly once");
                        }
                        else
                        {
                            check(SpinWait.SpinUntil(() => sink.Frames.Count == 3, 3000)
                                && sink.Frames.Select(f => f.Item1).SequenceEqual(new[] { "term_open_ack", "term_out", "term_close" }),
                                "successful open, queued output and clean exit retain wire order");
                            check(identity.UserName == @"TEST\user" && spawner.Shell.Disposed == 1 && spawner.Shell.Killed == 0
                                && sink.Frames.Last().Item2["reason"].Equals("shell_exited"),
                                "clean exit drains queued data before reporting and disposing the accepted shell");
                        }
                    }
                    finally { manager.Shutdown(); }
                }
            }
            finally { Log.SinkForTests = prior; }
        }

        private static void SocketCancellationIsolation(Action<bool, string> check)
        {
            var prior = Log.SinkForTests;
            Log.SinkForTests = (level, text) => { };
            try
            {
                foreach (bool timeout in new[] { false, true })
                using (var realtime = new RealtimeSendFixture())
                using (var failed = new ManualResetEventSlim())
                using (var finished = new ManualResetEventSlim())
                using (var waiting = new CancellationTokenSource())
                {
                    string failure = null;
                    using (var queue = new TerminalByteQueue((bytes, cancellation) =>
                    {
                        try { realtime.Sink.SendAsync("term_out", OutputData("closing", bytes), null, cancellation).GetAwaiter().GetResult(); }
                        finally { finished.Set(); }
                    }, reason => { failure = reason; failed.Set(); }, "output_overflow", "output_timeout", timeout ? 500 : 10000))
                    {
                        try
                        {
                            queue.Enqueue(new byte[32768]); queue.Enqueue(new byte[32768]); queue.Start();
                            check(realtime.Socket.Entered.Wait(3000), "actual realtime sender starts the queued frame (timeout=" + timeout + ")");
                            check(!realtime.Socket.FirstSendToken.CanBeCanceled,
                                "the WebSocket receives a non-cancellable token for an in-flight frame");
                            if (timeout)
                                check(failed.Wait(3000) && failure == "output_timeout", "queue deadline expires while the socket frame is still in flight");
                            else queue.Dispose();
                            check(queue.PendingBytes == 0 && !queue.Enqueue(new byte[1]) && !finished.IsSet
                                && realtime.Socket.State == WebSocketState.Open && realtime.Socket.Aborts == 0,
                                "teardown/deadline drops queued data without completing or aborting the in-flight send");

                            // The same real sink must still cancel a waiter that has not entered SendAsync.
                            var cancelledWaiter = realtime.Sink.SendAsync("term_out", OutputData("cancelled-waiter", new byte[1]), null, waiting.Token);
                            waiting.Cancel();
                            check(SpinWait.SpinUntil(() => cancelledWaiter.IsCompleted, 3000) && cancelledWaiter.IsCanceled
                                && realtime.Socket.Calls == 1, "cancelled send-gate waiter never reaches the WebSocket");
                            var otherSession = realtime.Sink.SendAsync("term_out", OutputData("survivor", new byte[1]), null, CancellationToken.None);
                            var command = realtime.Sink.SendAsync("cmd_result", new Dictionary<string, object> { ["job_id"] = 1 }, null, CancellationToken.None);
                            check(!otherSession.IsCompleted && !command.IsCompleted && realtime.Socket.Calls == 1,
                                "other terminal and command sends wait for the original frame to finish");
                            realtime.Socket.FinishFirstSend();
                            check(Task.WaitAll(new[] { otherSession, command }, 3000) && finished.Wait(3000),
                                "other terminal and command result complete after the original send is released");
                            check(realtime.Socket.State == WebSocketState.Open && realtime.Socket.Aborts == 0
                                && realtime.Socket.Frames.Count == 3 && realtime.Socket.CountOutput("closing") == 1
                                && realtime.Socket.CountOutput("survivor") == 1 && realtime.Socket.CountType("cmd_result") == 1,
                                "channel remains usable and the cancelled session's remaining queue is discarded");
                        }
                        finally { realtime.Socket.FinishFirstSend(); finished.Wait(3000); }
                    }
                }
            }
            finally { Log.SinkForTests = prior; }
        }

        private static Dictionary<string, object> OutputData(string sid, byte[] bytes) =>
            new Dictionary<string, object> { ["sid"] = sid, ["data"] = Convert.ToBase64String(bytes) };

        private static void ManagerSocketIsolation(Action<bool, string> check)
        {
            check(TerminalManager.OutputTimeoutMilliseconds == 15000 && TerminalByteQueue.IoTimeoutMilliseconds == 2000,
                "output has a 15-second deadline while input retains its two-second deadline");
            var prior = Log.SinkForTests;
            Log.SinkForTests = (level, text) => { };
            try
            {
                foreach (bool user in new[] { true, false })
                using (var realtime = new RealtimeSendFixture())
                {
                    var spawner = new Spawner();
                    var manager = new TerminalManager(() => "synthetic-terminal-test", realtime.Sink, spawner);
                    Task producer = null;
                    try
                    {
                        TerminalUserIdentity identity;
                        string grant = TerminalManager.SignGrant(TerminalManager.DeriveTokenHash("synthetic-terminal-test"),
                            1, 1, 1, "abcdefghijklmnopqrstuv", DateTimeOffset.UtcNow.ToUnixTimeSeconds() + 120);
                        var opened = user ? manager.OpenVerifiedUser("closing", 80, 24, "tech", out identity, spawner)
                            : manager.Open("closing", 80, 24, grant);
                        check(opened.Accepted && manager.OpenVerifiedUser("survivor", 80, 24, "tech", out identity, spawner).Accepted,
                            "manager opens both sessions for realtime teardown test (user=" + user + ")");
                        // Two chunks: the first may finish after teardown, the second must be dropped.
                        producer = Task.Run(() => spawner.Shells[0].Output(new byte[65536]));
                        check(realtime.Socket.Entered.Wait(3000), "manager output reaches the actual realtime sender (user=" + user + ")");
                        Thread.Sleep(2300); // Deliberately exceed the former two-second output deadline.
                        check(manager.ActiveSessionIds.Length == 2 && spawner.Shells[0].Disposed == 0
                            && realtime.Socket.State == WebSocketState.Open && !realtime.Socket.FirstSendToken.CanBeCanceled,
                            "a slow 32 KB frame survives the former two-second deadline (user=" + user + ")");
                        var watch = Stopwatch.StartNew();
                        manager.Close("closing");
                        check(watch.ElapsedMilliseconds < 1000 && manager.ActiveSessionIds.SequenceEqual(new[] { "survivor" })
                            && spawner.Shells[0].Disposed == 1 && spawner.Shells[1].Disposed == 0
                            && realtime.Socket.State == WebSocketState.Open,
                            "manager teardown is prompt and leaves the other session and socket alive (user=" + user + ")");
                        spawner.Shells[1].Output(new byte[] { 42 });
                        var command = realtime.Sink.SendAsync("cmd_result", new Dictionary<string, object> { ["job_id"] = 1 }, null, CancellationToken.None);
                        realtime.Socket.FinishFirstSend();
                        check(producer.Wait(3000) && command.Wait(3000)
                            && SpinWait.SpinUntil(() => realtime.Socket.CountOutput("survivor") == 1, 3000),
                            "surviving session and command result send after manager teardown (user=" + user + ")");
                        check(realtime.Socket.CountOutput("closing") == 1 && realtime.Socket.CountType("cmd_result") == 1
                            && realtime.Socket.State == WebSocketState.Open && realtime.Socket.Aborts == 0,
                            "both output paths discard unsent chunks without cancelling the shared socket (user=" + user + ")");
                    }
                    finally { realtime.Socket.FinishFirstSend(); producer?.Wait(3000); manager.Shutdown(); }
                }
            }
            finally { Log.SinkForTests = prior; }
        }

        private static void CloseReasonVocabulary(Action<bool, string> check)
        {
            var prior = Log.SinkForTests;
            var logs = new ConcurrentQueue<string>();
            Log.SinkForTests = (level, text) => logs.Enqueue(text);
            var sink = new Sink();
            var spawner = new Spawner();
            var manager = new TerminalManager(() => "synthetic", sink);
            try
            {
                foreach (string reason in new[] { "input_overflow", "input_timeout", "output_overflow", "output_timeout" })
                {
                    TerminalUserIdentity identity;
                    manager.OpenVerifiedUser("private-session-fixture", 80, 24, "tech", out identity, spawner);
                    var shell = spawner.Shells.Last();
                    shell.CloseReason = reason;
                    manager.WriteInput("private-session-fixture", Convert.ToBase64String(Encoding.UTF8.GetBytes("private-input-fixture")));
                    shell.Exit(-1, false);
                    check(sink.Frames.Last().Item1 == "term_close" && sink.Frames.Last().Item2["reason"].Equals("error"),
                        reason + " maps to the existing portal/backend error close reason");
                    check(logs.Last() == "Terminal: session closed, reason=" + reason,
                        reason + " remains specific locally without session identity or input content");
                }
                check(logs.Count == 4 && sink.Frames.Count == 4, "each queue failure emits one close and one content-free local log");
            }
            finally { manager.Shutdown(); Log.SinkForTests = prior; }
        }

        private const BindingFlags RealtimePrivate = BindingFlags.NonPublic | BindingFlags.Instance;
        private static object RealtimeField(RealtimeClient client, string name)
            => typeof(RealtimeClient).GetField(name, RealtimePrivate).GetValue(client);
        private static void SetRealtimeField(RealtimeClient client, string name, object value)
            => typeof(RealtimeClient).GetField(name, RealtimePrivate).SetValue(client, value);
        private static Task<bool> SendRaw(RealtimeClient client, string type)
            => (Task<bool>)typeof(RealtimeClient).GetMethod("TrySendAsync", RealtimePrivate).Invoke(client,
                new object[] { new JavaScriptSerializer().Serialize(new Dictionary<string, object> {
                    ["t"] = type, ["d"] = OutputData("fixture", new byte[32768]) }), CancellationToken.None });
        private static string SystemGrant() => TerminalManager.SignGrant(TerminalManager.DeriveTokenHash("synthetic"),
            1, 1, 1, "abcdefghijklmnopqrstuv", DateTimeOffset.UtcNow.ToUnixTimeSeconds() + 120);

        private static void SystemOutputDeadline(Action<bool, string> check)
        {
            var prior = Log.SinkForTests;
            var logs = new ConcurrentQueue<string>();
            Log.SinkForTests = (level, text) => logs.Enqueue(text);
            try
            {
                using (var realtime = new RealtimeSendFixture())
                {
                    var spawner = new Spawner();
                    var manager = new TerminalManager(() => "synthetic", realtime.Sink, spawner);
                    Task producer = null;
                    try
                    {
                        check(manager.Open("system-deadline", 80, 24, SystemGrant()).Accepted, "SYSTEM deadline fixture opens");
                        var shell = spawner.Shells[0];
                        var watch = Stopwatch.StartNew();
                        producer = Task.Run(() => shell.Output(new byte[65536]));
                        check(realtime.Socket.Entered.Wait(3000), "SYSTEM deadline starts a real in-flight send");
                        check(SpinWait.SpinUntil(() => logs.Contains("Terminal: session closed, reason=output_timeout"), 18000)
                            && watch.ElapsedMilliseconds >= 14000 && watch.ElapsedMilliseconds < 19000
                            && shell.Killed == 1 && shell.Disposed == 1 && manager.ActiveSessionIds.Length == 0,
                            "SYSTEM shell is torn down once at the 15-second deadline while its frame is in flight");
                        check(!producer.IsCompleted && realtime.Socket.State == WebSocketState.Open && realtime.Socket.Aborts == 0
                            && !realtime.Socket.FirstSendToken.CanBeCanceled,
                            "SYSTEM deadline neither completes nor cancels the in-flight socket send");
                        realtime.Socket.FinishFirstSend();
                        check(producer.Wait(3000) && SpinWait.SpinUntil(() => realtime.Socket.CountType("term_close") == 1, 3000)
                            && realtime.Socket.CountOutput("system-deadline") == 1
                            && realtime.Socket.Frames.Single(f => f["t"].Equals("term_close"))["d"] is Dictionary<string, object> closed
                            && closed["reason"].Equals("error") && shell.Disposed == 1,
                            "SYSTEM timeout discards the next chunk, emits one wire error, and never tears down twice");
                    }
                    finally { realtime.Socket.FinishFirstSend(); producer?.Wait(3000); manager.Shutdown(); }
                }
            }
            finally { Log.SinkForTests = prior; }
        }

        private static void SystemOutputDeadlineCallbackFailure(Action<bool, string> check)
        {
            var prior = Log.SinkForTests;
            var logs = new ConcurrentQueue<string>();
            Log.SinkForTests = (level, text) => logs.Enqueue(text);
            try
            {
                using (var realtime = new RealtimeSendFixture())
                {
                    var spawner = new Spawner();
                    var manager = new TerminalManager(() => "synthetic", realtime.Sink, spawner);
                    Task producer = null;
                    CancellationTokenRegistration throwing = default;
                    try
                    {
                        check(manager.Open("deadline-callback", 80, 24, SystemGrant()).Accepted,
                            "SYSTEM throwing-teardown fixture opens");
                        var sessions = (System.Collections.IDictionary)typeof(TerminalManager)
                            .GetField("_sessions", RealtimePrivate).GetValue(manager);
                        var session = sessions["deadline-callback"];
                        var cancellation = (CancellationTokenSource)session.GetType().GetField("Cancellation").GetValue(session);
                        // Make Teardown throw from session cancellation on the real timer thread.
                        throwing = cancellation.Token.Register(() => { throw new IOException("private-teardown-fixture"); });
                        producer = Task.Run(() => spawner.Shells[0].Output(new byte[] { 42 }));
                        check(realtime.Socket.Entered.Wait(3000), "throwing teardown starts with an in-flight SYSTEM frame");
                        check(SpinWait.SpinUntil(() => logs.Contains("Terminal: output deadline teardown failed."), 25000)
                            && manager.ActiveSessionIds.Length == 0 && !producer.IsCompleted
                            && realtime.Socket.Aborts == 0,
                            "deadline callback contains a teardown exception on the timer thread without aborting the socket");
                        check(logs.SequenceEqual(new[] { "Terminal: output deadline teardown failed." }),
                            "deadline callback logs only its fixed message without private exception text");
                        realtime.Socket.FinishFirstSend();
                        check(producer.Wait(3000), "SYSTEM output caller settles after the contained callback failure");
                    }
                    finally
                    {
                        throwing.Dispose();
                        realtime.Socket.FinishFirstSend();
                        producer?.Wait(3000);
                        manager.Shutdown();
                        // The injected failure intentionally interrupts Teardown before shell cleanup.
                        foreach (var shell in spawner.Shells) { shell.Kill(); shell.Dispose(); }
                    }
                }
            }
            finally { Log.SinkForTests = prior; }
        }

        private static void SystemOutputErrorLabel(Action<bool, string> check)
        {
            var prior = Log.SinkForTests;
            var logs = new ConcurrentQueue<string>();
            Log.SinkForTests = (level, text) => logs.Enqueue(text);
            var sink = new ThrowingOutputSink();
            var spawner = new Spawner();
            var manager = new TerminalManager(() => "synthetic", sink, spawner);
            try
            {
                check(manager.Open("system-error", 80, 24, SystemGrant()).Accepted, "SYSTEM send-error fixture opens");
                spawner.Shells[0].Output(new byte[] { 42 });
                check(logs.SequenceEqual(new[] { "Terminal: session closed, reason=error" })
                    && sink.Frames.Count == 1 && sink.Frames.Single().Item2["reason"].Equals("error")
                    && spawner.Shells[0].Disposed == 1,
                    "ordinary SYSTEM send exceptions log error, never output_timeout or private exception text");
            }
            finally { manager.Shutdown(); Log.SinkForTests = prior; }
        }

        private sealed class ThrowingOutputSink : ITerminalAsyncFrameSink
        {
            internal readonly ConcurrentQueue<Tuple<string, Dictionary<string, object>>> Frames = new ConcurrentQueue<Tuple<string, Dictionary<string, object>>>();
            public void Send(string type, Dictionary<string, object> data, string reference) => Frames.Enqueue(Tuple.Create(type, data));
            public Task SendAsync(string type, Dictionary<string, object> data, string reference, CancellationToken cancellation)
                => Task.FromException(new IOException("private-exception-fixture"));
        }

        private static void ClosedSocketWaiters(Action<bool, string> check)
        {
            var prior = Log.SinkForTests;
            Log.SinkForTests = (level, text) => { };
            try
            {
                using (var realtime = new RealtimeSendFixture())
                {
                    var first = SendRaw(realtime.Client, "term_out");
                    check(realtime.Socket.Entered.Wait(3000), "closed-socket fixture has a stuck frame");
                    var waiters = Enumerable.Range(0, 8).Select(_ => SendRaw(realtime.Client, "pong")).ToArray();
                    check(waiters.All(t => !t.IsCompleted), "uncancellable control-frame waiters queue behind the frame");
                    // External abort without cancelling the connection token exercises the post-gate state check.
                    realtime.Socket.Abort();
                    check(Task.WaitAll(waiters.Cast<Task>().Concat(new[] { first }).ToArray(), 3000)
                        && !first.Result && waiters.All(t => !t.Result) && realtime.Socket.Calls == 1,
                        "waiters recheck the aborted socket and all return false without calling SendAsync");
                }
            }
            finally { Log.SinkForTests = prior; }
        }

        private static void RealtimeWatchdogs(Action<bool, string> check)
        {
            var prior = Log.SinkForTests;
            var logs = new ConcurrentQueue<string>();
            Log.SinkForTests = (level, text) => logs.Enqueue(text);
            try
            {
                check((int)typeof(RealtimeClient).GetField("SendTimeoutMilliseconds", BindingFlags.NonPublic | BindingFlags.Static)
                    .GetRawConstantValue() == 30000, "realtime send watchdog uses a named 30-second bound");
                // Run the actual owner/reconnect loop through a connector that never touches the network.
                using (var metrics = new MetricsCollector())
                using (var firstSocket = new WatchdogWebSocket(true, faultOnStreamDispose: false))
                using (var nextSocket = new WatchdogWebSocket(false, faultOnStreamDispose: false))
                {
                    var connector = new WatchdogConnector(firstSocket, nextSocket);
                    var client = new RealtimeClient("wss://unused.invalid", () => "synthetic", (kind, payload) => new JobResult(),
                        metrics, new AgentState(), null, null, connector);
                    try
                    {
                        client.Start();
                        check(SpinWait.SpinUntil(() => client.IsConnected, 3000), "fake transport completes real hello/welcome");
                        var oldSender = RealtimeField(client, "_sendConnection");
                        var oldSink = (ITerminalAsyncFrameSink)RealtimeField(client, "_terminalSink");
                        var oldManager = (TerminalManager)RealtimeField(client, "_terminal");
                        var spawner = new Spawner();
                        TerminalUserIdentity identity;
                        check(oldManager.OpenVerifiedUser("old-session", 80, 24, "tech", out identity, spawner).Accepted,
                            "reconnect fixture owns a live terminal on the first socket");
                        var send = SendRaw(client, "term_out");
                        check(firstSocket.SendEntered.Wait(3000), "watchdog fixture blocks SendAsync until backing-stream disposal");
                        var watch = Stopwatch.StartNew();
                        var waiters = Enumerable.Range(0, 8).Select(_ => SendRaw(client, "cmd_ack")).ToArray();
                        check(waiters.All(t => !t.IsCompleted), "watchdog fixture has uncancellable control waiters");
                        check(firstSocket.Aborted.Wait(35000) && watch.ElapsedMilliseconds >= 29000 && watch.ElapsedMilliseconds < 35000
                            && !firstSocket.SendToken.CanBeCanceled && !client.IsConnected,
                            "30-second watchdog aborts the wedged socket without cancelling its send token");
                        check(Task.WaitAll(waiters.Cast<Task>().Concat(new[] { send }).ToArray(), 3000)
                            && !send.Result && waiters.All(t => !t.Result),
                            "watchdog disposal settles the late successful send and all queued waiters as false");
                        check(firstSocket.PendingOnAbort && firstSocket.PendingOnSocketDispose && firstSocket.Transport.DisposeCalls == 1,
                            "Abort and socket disposal leave the write pending until the captured backing stream is disposed");
                        check(SpinWait.SpinUntil(() => connector.Calls == 2 && client.IsConnected, 12000)
                            && !ReferenceEquals(oldSender, RealtimeField(client, "_sendConnection"))
                            && !ReferenceEquals(oldManager, RealtimeField(client, "_terminal")),
                            "normal reconnect loop creates a fresh gate, terminal manager and welcomed connection");
                        check(firstSocket.AbortCalls == 1 && firstSocket.DisposeCalls == 1
                            && spawner.Shells[0].Killed == 1 && spawner.Shells[0].Disposed == 1
                            && oldManager.ActiveSessionIds.Length == 0,
                            "watchdog and connection cleanup abort/dispose once and tear down the old session once");
                        bool gateDisposed = false;
                        var oldGate = (SemaphoreSlim)oldSender.GetType().GetField("Gate", RealtimePrivate).GetValue(oldSender);
                        try { oldGate.Wait(0); } catch (ObjectDisposedException) { gateDisposed = true; }
                        check(gateDisposed, "retired connection disposes its gate after every queued sender has completed");
                        int oldFrames = firstSocket.Sends, newTerminalFrames = nextSocket.CountType("term_out") + nextSocket.CountType("term_close");
                        spawner.Shells[0].Output(new byte[] { 42 });
                        oldSink.Send("term_close", new Dictionary<string, object> { ["sid"] = "old-session" }, null);
                        var stale = oldSink.SendAsync("term_out", OutputData("old-session", new byte[1]), null, CancellationToken.None);
                        check(SpinWait.SpinUntil(() => stale.IsCompleted, 3000) && stale.IsFaulted
                            && stale.Exception.GetBaseException() is WebSocketException
                            && firstSocket.Sends == oldFrames && nextSocket.CountType("term_out") + nextSocket.CountType("term_close") == newTerminalFrames,
                            "stale shell output and retained control/output sinks cannot write to either socket after reconnect");
                        var fresh = SendRaw(client, "cmd_result");
                        check(fresh.Wait(3000) && fresh.Result && nextSocket.CountType("cmd_result") == 1,
                            "replacement connection sends successfully through its fresh gate");
                    }
                    finally { client.Stop(); }
                }

                logs = new ConcurrentQueue<string>();
                using (var metrics = new MetricsCollector())
                using (var socket = new WatchdogWebSocket(true, blockedFrameType: "pong"))
                using (var stop = new CancellationTokenSource())
                {
                    var client = new RealtimeClient("wss://unused.invalid", () => "synthetic", (kind, payload) => new JobResult(),
                        metrics, new AgentState(), null, null, new WatchdogConnector(socket));
                    var serve = (Task<bool>)typeof(RealtimeClient).GetMethod("ConnectAndServe", RealtimePrivate)
                        .Invoke(client, new object[] { stop.Token });
                    try
                    {
                        check(SpinWait.SpinUntil(() => client.IsConnected, 3000), "silence fixture completes welcome");
                        socket.Enqueue("{\"t\":\"ping\",\"id\":\"fixture-ping\",\"d\":{}}");
                        check(socket.SendEntered.Wait(3000), "silence fixture wedges ReceiveLoop's in-flight pong");
                        int oldMetricsTick = Environment.TickCount - 61000;
                        SetRealtimeField(client, "_lastMetricsTicks", (long)oldMetricsTick);
                        check(SpinWait.SpinUntil(() => socket.PingReads == 1
                            && (long)RealtimeField(client, "_lastMetricsTicks") != oldMetricsTick
                            && (int)RealtimeField(client, "_sendConnection").GetType().GetField("_users", RealtimePrivate)
                                .GetValue(RealtimeField(client, "_sendConnection")) >= 3, 3000),
                            "receive is stuck sending pong and cadence starts metrics behind the occupied gate");
                        var waiters = Enumerable.Range(0, 4).Select(_ => SendRaw(client, "cmd_ack")).ToArray();
                        // Advance only the last-inbound timestamp: the production silence loop and
                        // 45-second threshold remain unchanged, and the send watchdog is not due yet.
                        SetRealtimeField(client, "_lastInboundTicks", (long)Environment.TickCount - 45000);
                        check(socket.Aborted.Wait(3000) && logs.Any(line => line.Contains("45s silence"))
                            && !logs.Any(line => line.Contains("send timed out")),
                            "independent silence watchdog fires while receive sends pong and metrics waits behind it");
                        check(serve.Wait(3000) && Task.WaitAll(waiters, 3000)
                            && waiters.All(t => !t.Result) && socket.AbortCalls == 1 && socket.DisposeCalls == 1
                            && socket.PendingOnAbort && socket.PendingOnSocketDispose && socket.Transport.DisposeCalls == 1
                            && !client.IsConnected,
                            "stream disposal faults the write, drains receive/cadence and waiters, and returns to the reconnect owner");
                    }
                    finally { stop.Cancel(); socket.Abort(); try { serve.Wait(3000); } catch { } }
                }
            }
            finally { Log.SinkForTests = prior; }
        }

        private sealed class WatchdogConnector : IRealtimeWebSocketConnector
        {
            private readonly WatchdogWebSocket[] _sockets;
            internal int Calls;
            internal WatchdogConnector(params WatchdogWebSocket[] sockets) { _sockets = sockets; }
            public Task<RealtimeWebSocketConnection> ConnectAsync(Uri target, string protocol, CancellationToken cancellation)
            {
                var socket = _sockets[Interlocked.Increment(ref Calls) - 1];
                return Task.FromResult(new RealtimeWebSocketConnection(socket, socket.Transport));
            }
        }

        // Neither Abort nor WebSocket.Dispose completes the write. Only the separately owned
        // backing stream does, proving it is closed before the owner joins the serving loops.
        private sealed class WatchdogWebSocket : WebSocket
        {
            private readonly string _blockedFrameType;
            internal readonly DisposeOnlySendStream Transport;
            private readonly ConcurrentQueue<byte[]> _inbound = new ConcurrentQueue<byte[]>();
            private readonly SemaphoreSlim _available = new SemaphoreSlim(0);
            private readonly CancellationTokenSource _stop = new CancellationTokenSource();
            private readonly ConcurrentQueue<string> _frames = new ConcurrentQueue<string>();
            private int _state = (int)WebSocketState.Open;
            internal readonly ManualResetEventSlim SendEntered = new ManualResetEventSlim(), Aborted = new ManualResetEventSlim();
            internal CancellationToken SendToken;
            internal int Sends, PingReads, AbortCalls, DisposeCalls;
            internal bool PendingOnAbort, PendingOnSocketDispose;
            internal WatchdogWebSocket(bool blockOutput, bool faultOnStreamDispose = true, string blockedFrameType = "term_out")
            {
                _blockedFrameType = blockOutput ? blockedFrameType : null;
                Transport = new DisposeOnlySendStream(faultOnStreamDispose);
                Enqueue("{\"t\":\"welcome\",\"d\":{\"metrics_interval\":60}}");
            }
            internal void Enqueue(string text) { _inbound.Enqueue(Encoding.UTF8.GetBytes(text)); _available.Release(); }
            internal int CountType(string type) => _frames.Count(t => t == type);
            public override WebSocketState State => (WebSocketState)Volatile.Read(ref _state);
            public override WebSocketCloseStatus? CloseStatus => null;
            public override string CloseStatusDescription => null;
            public override string SubProtocol => "milepost.v1";
            public override async Task SendAsync(ArraySegment<byte> buffer, WebSocketMessageType type, bool endOfMessage, CancellationToken cancellation)
            {
                Interlocked.Increment(ref Sends);
                if (State != WebSocketState.Open) throw new WebSocketException();
                var frame = new JavaScriptSerializer().Deserialize<Dictionary<string, object>>(
                    Encoding.UTF8.GetString(buffer.Array, buffer.Offset, buffer.Count));
                string frameType = frame["t"].ToString();
                if (frameType == _blockedFrameType)
                {
                    SendToken = cancellation;
                    SendEntered.Set();
                    using (cancellation.Register(Abort))
                        await Transport.WriteAsync(buffer.Array, buffer.Offset, buffer.Count, cancellation).ConfigureAwait(false);
                }
                _frames.Enqueue(frameType);
            }
            public override async Task<WebSocketReceiveResult> ReceiveAsync(ArraySegment<byte> buffer, CancellationToken cancellation)
            {
                using (var linked = CancellationTokenSource.CreateLinkedTokenSource(cancellation, _stop.Token))
                {
                    await _available.WaitAsync(linked.Token).ConfigureAwait(false);
                    byte[] bytes;
                    if (!_inbound.TryDequeue(out bytes)) throw new WebSocketException();
                    Buffer.BlockCopy(bytes, 0, buffer.Array, buffer.Offset, bytes.Length);
                    if (Encoding.UTF8.GetString(bytes).Contains("fixture-ping")) Interlocked.Increment(ref PingReads);
                    return new WebSocketReceiveResult(bytes.Length, WebSocketMessageType.Text, true);
                }
            }
            public override void Abort()
            {
                Interlocked.Increment(ref AbortCalls);
                Volatile.Write(ref _state, (int)WebSocketState.Aborted);
                PendingOnAbort = SendEntered.IsSet && !Transport.WriteCompleted;
                _stop.Cancel();
                Aborted.Set();
            }
            public override Task CloseAsync(WebSocketCloseStatus status, string description, CancellationToken cancellation)
            { Volatile.Write(ref _state, (int)WebSocketState.Closed); _stop.Cancel(); return Task.CompletedTask; }
            public override Task CloseOutputAsync(WebSocketCloseStatus status, string description, CancellationToken cancellation)
                => CloseAsync(status, description, cancellation);
            public override void Dispose()
            {
                Interlocked.Increment(ref DisposeCalls);
                PendingOnSocketDispose = SendEntered.IsSet && !Transport.WriteCompleted;
                Volatile.Write(ref _state, (int)WebSocketState.Closed);
                _stop.Cancel();
            }
        }

        private sealed class DisposeOnlySendStream : MemoryStream
        {
            private readonly TaskCompletionSource<bool> _write = new TaskCompletionSource<bool>(TaskCreationOptions.RunContinuationsAsynchronously);
            private readonly bool _faultOnDispose;
            internal int DisposeCalls;
            internal bool WriteCompleted => _write.Task.IsCompleted;
            internal DisposeOnlySendStream(bool faultOnDispose) { _faultOnDispose = faultOnDispose; }
            public override Task WriteAsync(byte[] buffer, int offset, int count, CancellationToken cancellation)
                => _write.Task;
            protected override void Dispose(bool disposing)
            {
                if (disposing && Interlocked.Increment(ref DisposeCalls) == 1)
                {
                    if (_faultOnDispose) _write.TrySetException(new ObjectDisposedException(nameof(DisposeOnlySendStream)));
                    else _write.TrySetResult(true);
                }
                base.Dispose(disposing);
            }
        }

        // Exercise the real private realtime sink/send method without connecting, starting the
        // service, or changing the production API solely for testing.
        private sealed class RealtimeSendFixture : IDisposable
        {
            private const BindingFlags PrivateInstance = BindingFlags.NonPublic | BindingFlags.Instance;
            private readonly MetricsCollector _metrics = new MetricsCollector();
            internal readonly RealtimeClient Client;
            internal readonly BlockingWebSocket Socket = new BlockingWebSocket();
            internal readonly ITerminalAsyncFrameSink Sink;
            internal RealtimeSendFixture()
            {
                Client = new RealtimeClient("wss://unused.invalid", () => "synthetic", (kind, payload) => new JobResult(),
                    _metrics, new AgentState(), null);
                typeof(RealtimeClient).GetMethod("InitializeConnection", PrivateInstance)
                    .Invoke(Client, new object[] { new RealtimeWebSocketConnection(Socket, null) });
                Sink = (ITerminalAsyncFrameSink)typeof(RealtimeClient).GetField("_terminalSink", PrivateInstance).GetValue(Client);
            }
            public void Dispose()
            {
                Socket.FinishFirstSend();
                ((TerminalManager)typeof(RealtimeClient).GetField("_terminal", PrivateInstance).GetValue(Client)).Shutdown();
                var sender = typeof(RealtimeClient).GetField("_sendConnection", PrivateInstance).GetValue(Client);
                sender.GetType().GetMethod("Abort", PrivateInstance).Invoke(sender, null);
                _metrics.Dispose();
            }
        }

        // Model the .NET Framework behaviour: cancelling SendAsync aborts the whole socket,
        // which makes later terminal AND command sends fail, even when their tokens are valid.
        private sealed class BlockingWebSocket : WebSocket
        {
            private readonly TaskCompletionSource<bool> _release = new TaskCompletionSource<bool>(TaskCreationOptions.RunContinuationsAsynchronously);
            private int _state = (int)WebSocketState.Open;
            internal readonly ManualResetEventSlim Entered = new ManualResetEventSlim();
            internal readonly ConcurrentQueue<Dictionary<string, object>> Frames = new ConcurrentQueue<Dictionary<string, object>>();
            internal CancellationToken FirstSendToken;
            internal int Calls, Aborts;
            public override WebSocketState State => (WebSocketState)Volatile.Read(ref _state);
            public override WebSocketCloseStatus? CloseStatus => null;
            public override string CloseStatusDescription => null;
            public override string SubProtocol => "milepost.v1";
            public override void Abort() { Interlocked.Increment(ref Aborts); Volatile.Write(ref _state, (int)WebSocketState.Aborted); FinishFirstSend(); }
            internal void FinishFirstSend() => _release.TrySetResult(true);
            internal int CountType(string type) => Frames.Count(frame => frame["t"].Equals(type));
            internal int CountOutput(string sid) => Frames.Count(frame => frame["t"].Equals("term_out")
                && ((Dictionary<string, object>)frame["d"])["sid"].Equals(sid));
            public override async Task SendAsync(ArraySegment<byte> buffer, WebSocketMessageType type, bool endOfMessage, CancellationToken cancellation)
            {
                int call = Interlocked.Increment(ref Calls);
                using (cancellation.Register(Abort))
                {
                    if (call == 1) { FirstSendToken = cancellation; Entered.Set(); await _release.Task.ConfigureAwait(false); }
                    cancellation.ThrowIfCancellationRequested();
                    if (State != WebSocketState.Open) throw new WebSocketException();
                    Frames.Enqueue(new JavaScriptSerializer().Deserialize<Dictionary<string, object>>(
                        Encoding.UTF8.GetString(buffer.Array, buffer.Offset, buffer.Count)));
                }
            }
            public override Task<WebSocketReceiveResult> ReceiveAsync(ArraySegment<byte> buffer, CancellationToken cancellation) => throw new NotSupportedException();
            public override Task CloseAsync(WebSocketCloseStatus status, string description, CancellationToken cancellation) => throw new NotSupportedException();
            public override Task CloseOutputAsync(WebSocketCloseStatus status, string description, CancellationToken cancellation) => throw new NotSupportedException();
            public override void Dispose() { FinishFirstSend(); Volatile.Write(ref _state, (int)WebSocketState.Closed); Entered.Dispose(); }
        }

        private sealed class OpeningOutputSpawner : ITerminalUserShellSpawner
        {
            internal bool EarlyExit;
            internal Shell Shell;
            public ITerminalShell Spawn(short cols, short rows, string role, Action<byte[]> output,
                Action<int, bool> exit, out TerminalUserIdentity identity, CancellationToken cancellation = default)
            {
                identity = new TerminalUserIdentity(7, @"TEST\user");
                Shell = new Shell { Output = output, Exit = exit };
                output(new byte[] { 42 });
                if (EarlyExit) exit(-1, false);
                return Shell;
            }
        }

        private sealed class BlockingSpawner : ITerminalUserShellSpawner
        {
            private readonly ManualResetEventSlim _release;
            private readonly CountdownEvent _entered;
            internal int Calls;
            internal readonly ConcurrentQueue<Shell> Shells = new ConcurrentQueue<Shell>();
            internal BlockingSpawner(ManualResetEventSlim release, CountdownEvent entered)
            { _release = release; _entered = entered; }
            public ITerminalShell Spawn(short cols, short rows, string role, Action<byte[]> output,
                Action<int, bool> exit, out TerminalUserIdentity identity, CancellationToken cancellation = default)
            {
                Interlocked.Increment(ref Calls); _entered.Signal(); _release.Wait();
                identity = new TerminalUserIdentity(7, @"TEST\user");
                var shell = new Shell { Output = output, Exit = exit };
                Shells.Enqueue(shell);
                return shell;
            }
        }

        private sealed class StalledSink : ITerminalAsyncFrameSink
        {
            internal readonly ManualResetEventSlim Entered = new ManualResetEventSlim();
            internal readonly ConcurrentQueue<Tuple<string, Dictionary<string, object>>> Frames = new ConcurrentQueue<Tuple<string, Dictionary<string, object>>>();
            internal int Calls, Concurrent, MaxConcurrent;
            public void Send(string type, Dictionary<string, object> data, string reference) => Frames.Enqueue(Tuple.Create(type, data));
            public async Task SendAsync(string type, Dictionary<string, object> data, string reference, CancellationToken cancellation)
            {
                Interlocked.Increment(ref Calls);
                MaxConcurrent = Math.Max(MaxConcurrent, Interlocked.Increment(ref Concurrent));
                Entered.Set();
                try { await Task.Delay(Timeout.Infinite, cancellation); }
                finally { Interlocked.Decrement(ref Concurrent); }
            }
        }

        private sealed class FragmentedStream : MemoryStream
        {
            internal FragmentedStream(byte[] bytes) : base(bytes) { }
            public override int Read(byte[] buffer, int offset, int count) => base.Read(buffer, offset, Math.Min(count, 3));
        }

        private sealed class Sink : ITerminalFrameSink
        {
            internal readonly ConcurrentQueue<Tuple<string, Dictionary<string, object>>> Frames = new ConcurrentQueue<Tuple<string, Dictionary<string, object>>>();
            public void Send(string type, Dictionary<string, object> data, string reference) => Frames.Enqueue(Tuple.Create(type, data));
        }

        private sealed class Shell : ITerminalShell, ITerminalShellCloseReason
        {
            public string CloseReason { get; set; }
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
                Action<int, bool> exit, out TerminalUserIdentity identity, CancellationToken cancellation = default)
            {
                identity = null;
                if (Refusal != null) throw new TerminalUserShellException(Refusal);
                identity = new TerminalUserIdentity(7, @"TEST\user");
                return Spawn(cols, rows, role, output, exit);
            }
        }
    }
}
