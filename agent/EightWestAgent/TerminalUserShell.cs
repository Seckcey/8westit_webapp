using System;
using System.Collections.Generic;
using System.ComponentModel;
using System.Globalization;
using System.IO;
using System.IO.Pipes;
using System.Runtime.InteropServices;
using System.Security.AccessControl;
using System.Security.Cryptography;
using System.Security.Principal;
using System.Text;
using System.Threading;
using System.Threading.Tasks;
using Microsoft.Win32.SafeHandles;

namespace EightWest.Agent
{
    public sealed class TerminalUserShellException : Exception
    {
        public string Reason { get; }
        public TerminalUserShellException(string reason) : base(reason) { Reason = reason; }
    }

    public sealed class TerminalUserIdentity
    {
        public uint SessionId { get; }
        public string UserName { get; }
        public TerminalUserIdentity(uint sessionId, string userName)
        { SessionId = sessionId; UserName = userName; }
    }

    public sealed class TerminalUserSession
    {
        public uint SessionId { get; }
        public bool Active { get; }
        public string UserName { get; }
        public TerminalUserSession(uint sessionId, bool active, string userName)
        { SessionId = sessionId; Active = active; UserName = userName; }
    }

    public enum TerminalTokenElevationType { Default = 1, Full = 2, Limited = 3 }

    /// <summary>Pure decisions shared by the native launch path and assertion harness.</summary>
    public static class TerminalUserPolicy
    {
        public const string NoUserSession = "no_user_session";
        public const string AmbiguousSession = "ambiguous_session";
        public const string UserIsAdmin = "user_is_admin";
        public const string UserTokenFailed = "user_token_failed";

        public static TerminalUserSession PickSession(IEnumerable<TerminalUserSession> sessions,
            uint consoleSessionId)
        {
            TerminalUserSession console = null, single = null;
            int count = 0;
            foreach (var session in sessions)
            {
                if (session == null || !session.Active || string.IsNullOrWhiteSpace(session.UserName)) continue;
                if (session.SessionId == consoleSessionId) console = session;
                single = session;
                count++;
            }
            if (console != null) return console;
            if (count == 1) return single;
            throw new TerminalUserShellException(count == 0 ? NoUserSession : AmbiguousSession);
        }

        /// <returns>Null if allowed; otherwise the fixed refusal reason.</returns>
        public static string TokenRefusal(bool elevated, TerminalTokenElevationType elevationType, string role)
        {
            if (role != "admin" && role != "tech") return TerminalManager.ReasonGrantInvalid;
            if (elevated || elevationType == TerminalTokenElevationType.Full) return UserIsAdmin;
            if (elevationType == TerminalTokenElevationType.Limited)
                return role == "tech" ? UserIsAdmin : null;
            return elevationType == TerminalTokenElevationType.Default ? null : UserTokenFailed;
        }

        public static bool IsValidUserName(string name)
        {
            if (string.IsNullOrWhiteSpace(name) || name.Length > 64) return false;
            for (int i = 0; i < name.Length; i++)
            {
                char c = name[i];
                if (c == ' ' || c == '.' || c == '_' || c == '@' || c == '\\' || c == '-') continue;
                var category = CharUnicodeInfo.GetUnicodeCategory(name, i);
                bool letter = category >= UnicodeCategory.UppercaseLetter && category <= UnicodeCategory.OtherLetter;
                bool number = category >= UnicodeCategory.DecimalDigitNumber && category <= UnicodeCategory.OtherNumber;
                if (!letter && !number) return false;
                if (char.IsHighSurrogate(c)) i++; // supplementary letters/numbers count as two UTF-16 units
            }
            return true;
        }
    }

    public interface ITerminalUserShellSpawner
    {
        ITerminalShell Spawn(short cols, short rows, string verifiedRole, Action<byte[]> onOutput,
            Action<int, bool> onExit, out TerminalUserIdentity identity, CancellationToken cancellation = default);
    }

    public sealed class TerminalUserShellSpawner : ITerminalUserShellSpawner
    {
        public ITerminalShell Spawn(short cols, short rows, string verifiedRole, Action<byte[]> onOutput,
            Action<int, bool> onExit, out TerminalUserIdentity identity, CancellationToken cancellation = default)
        {
            identity = null;
            if (verifiedRole != "admin" && verifiedRole != "tech")
                throw new TerminalUserShellException(TerminalManager.ReasonGrantInvalid);
            var selected = TerminalUserPolicy.PickSession(EnumerateSessions(),
                TerminalUserNative.WTSGetActiveConsoleSessionId());
            TerminalKernelHandle token;
            if (!TerminalUserNative.WTSQueryUserToken(selected.SessionId, out token))
            {
                token?.Dispose();
                throw new TerminalUserShellException(TerminalUserPolicy.UserTokenFailed);
            }
            using (token)
            {
                string name, profile;
                SecurityIdentifier logonSid;
                IntPtr environment = IntPtr.Zero;
                try
                {
                    // Never query a linked token or substitute an elevated/full token.
                    int elevated = ReadTokenInt(token, 20); // TokenElevation
                    var type = (TerminalTokenElevationType)ReadTokenInt(token, 18); // TokenElevationType
                    string refusal = TerminalUserPolicy.TokenRefusal(elevated != 0, type, verifiedRole);
                    if (refusal != null) throw new TerminalUserShellException(refusal);
                    if (unchecked((uint)ReadTokenInt(token, 12)) != selected.SessionId) // TokenSessionId
                        throw new TerminalUserShellException(TerminalUserPolicy.UserTokenFailed);
                    // Use the token's identity, not a potentially stale WTS display name, in the ack.
                    using (var user = new WindowsIdentity(token.DangerousGetHandle()))
                    { name = user.Name; }
                    logonSid = TerminalUserPipe.ReadLogonSid(token.DangerousGetHandle());
                    if (!TerminalUserPolicy.IsValidUserName(name))
                        throw new TerminalUserShellException(TerminalUserPolicy.UserTokenFailed);
                    uint length = 0;
                    TerminalUserNative.GetUserProfileDirectory(token, null, ref length);
                    if (length == 0 || length > 32768) throw new Win32Exception();
                    var buffer = new StringBuilder((int)length);
                    if (!TerminalUserNative.GetUserProfileDirectory(token, buffer, ref length))
                        throw new Win32Exception();
                    profile = buffer.ToString();
                    if (string.IsNullOrWhiteSpace(profile) || !Path.IsPathRooted(profile))
                        throw new Win32Exception();
                    if (!TerminalUserNative.CreateEnvironmentBlock(out environment, token, false))
                        throw new Win32Exception();
                }
                catch (TerminalUserShellException) { throw; }
                catch
                {
                    if (environment != IntPtr.Zero) TerminalUserNative.DestroyEnvironmentBlock(environment);
                    throw new TerminalUserShellException(TerminalUserPolicy.UserTokenFailed);
                }
                try
                {
                    var shell = TerminalUserShell.Start(token, selected.SessionId, logonSid,
                        environment, profile, cols, rows, onOutput, onExit, cancellation);
                    identity = new TerminalUserIdentity(selected.SessionId, name);
                    return shell;
                }
                finally { TerminalUserNative.DestroyEnvironmentBlock(environment); }
            }
        }

        private static int ReadTokenInt(TerminalKernelHandle token, int informationClass)
        {
            int value, returned;
            if (!TerminalUserNative.GetTokenInformation(token, informationClass, out value, sizeof(int), out returned)
                || returned != sizeof(int)) throw new Win32Exception();
            return value;
        }

        private static List<TerminalUserSession> EnumerateSessions()
        {
            IntPtr buffer = IntPtr.Zero;
            try
            {
                int count;
                if (!TerminalUserNative.WTSEnumerateSessions(IntPtr.Zero, 0, 1, out buffer, out count))
                    throw new Win32Exception();
                var sessions = new List<TerminalUserSession>();
                int size = Marshal.SizeOf(typeof(TerminalUserNative.WtsSession));
                for (int i = 0; i < count; i++)
                {
                    var session = (TerminalUserNative.WtsSession)Marshal.PtrToStructure(
                        IntPtr.Add(buffer, checked(i * size)), typeof(TerminalUserNative.WtsSession));
                    if (session.State != 0) continue; // WTSActive, including a locked console
                    IntPtr user = IntPtr.Zero;
                    try
                    {
                        int bytes;
                        if (!TerminalUserNative.WTSQuerySessionInformation(IntPtr.Zero, session.SessionId,
                            5, out user, out bytes)) throw new Win32Exception(); // WTSUserName
                        sessions.Add(new TerminalUserSession(session.SessionId, true, Marshal.PtrToStringUni(user)));
                    }
                    finally { if (user != IntPtr.Zero) TerminalUserNative.WTSFreeMemory(user); }
                }
                return sessions;
            }
            catch { throw new TerminalUserShellException(TerminalUserPolicy.UserTokenFailed); }
            finally { if (buffer != IntPtr.Zero) TerminalUserNative.WTSFreeMemory(buffer); }
        }
    }

    /// <summary>Service-side bounded relay. Host bytes cannot supply ack identity or socket envelopes.</summary>
    internal sealed class TerminalUserShell : ITerminalShell, ITerminalShellCloseReason
    {
        private TerminalKernelHandle _job;
        private Stream _input, _output;
        private TerminalByteQueue _writer;
        private int _disposed, _exitSignaled;
        private Action<byte[]> _onOutput;
        private Action<int, bool> _onExit;
        public string CloseReason { get; private set; }

        internal static TerminalUserShell Start(TerminalKernelHandle token, uint sessionId,
            SecurityIdentifier logonSid, IntPtr environment,
            string profile, short cols, short rows, Action<byte[]> onOutput, Action<int, bool> onExit,
            CancellationToken cancellation = default)
        {
            var shell = new TerminalUserShell { _onOutput = onOutput, _onExit = onExit };
            NamedPipeServerStream pipe = null;
            CancellationTokenRegistration cancelled = default;
            var process = new TerminalUserNative.ProcessInformation();
            try
            {
                string pipeName = TerminalUserPipe.CreateName();
                byte[] nonce = TerminalUserPipe.CreateNonce();
                // Reserve the sole local instance for this logon, BEFORE launching the host.
                pipe = TerminalUserPipe.CreateServer(pipeName, logonSid);
                shell._job = TerminalUserNative.CreateKillJob();
                shell._input = shell._output = pipe;
                cancelled = cancellation.Register(shell.Dispose);
                cancellation.ThrowIfCancellationRequested();
                var startup = new TerminalUserNative.StartupInfoEx
                {
                    StartupInfo = new TerminalUserNative.StartupInfo
                    {
                        Size = Marshal.SizeOf(typeof(TerminalUserNative.StartupInfoEx)),
                        Desktop = @"winsta0\default"
                    }
                    // No attribute list and no inherited handles across Windows sessions.
                };
                string exe = Path.Combine(AppDomain.CurrentDomain.BaseDirectory, "EightWestAgent.exe");
                var command = new StringBuilder(string.Format(CultureInfo.InvariantCulture,
                    "\"{0}\" --term-host {1} {2} {3} {4}", exe,
                    pipeName, TerminalUserPipe.NonceText(nonce), cols, rows));
                // Suspension closes the spawn/AssignProcessToJobObject race: no child runs uncontained.
                const uint flags = 0x00000400 | 0x00080000 | 0x08000000 | 0x00000004;
                TerminalUserNative.Check(TerminalUserNative.CreateProcessAsUser(token, exe, command,
                    IntPtr.Zero, IntPtr.Zero, false, flags, environment, profile, ref startup, out process));
                TerminalUserNative.Check(TerminalUserNative.AssignProcessToJobObject(shell._job, process.Process));
                if (TerminalUserNative.ResumeThread(process.Thread) == uint.MaxValue) throw new Win32Exception();
                TerminalUserPipe.AcceptHost(pipe, process.ProcessId, sessionId, nonce);
                // Authentication consumes the nonce frame; only subsequent terminal output is relayed.
                cancellation.ThrowIfCancellationRequested();
                pipe = null; // ownership transferred
                shell.StartWriter();
                new Thread(shell.ReadHost) { IsBackground = true, Name = "MilepostUserTerminal" }.Start();
                return shell;
            }
            catch (Exception error)
            {
                if (process.Process != IntPtr.Zero) TerminalUserNative.TerminateProcess(process.Process, 1);
                shell.Dispose();
                throw new TerminalUserShellException(error is TerminalUserShellException refusal
                    ? refusal.Reason : TerminalManager.ReasonConPtyFailed);
            }
            finally
            {
                cancelled.Dispose();
                TerminalUserPipe.Close(pipe);
                TerminalUserNative.Close(ref process.Thread);
                TerminalUserNative.Close(ref process.Process);
            }
        }

        private void ReadHost()
        {
            try
            {
                while (Volatile.Read(ref _disposed) == 0)
                {
                    var frame = TerminalHostProtocol.Read(_output, fromHost: true);
                    if (frame == null) break; // EOF without an exit frame is abnormal
                    if (frame.Type == TerminalHostFrameType.Exit)
                    {
                        SignalExit(TerminalHostProtocol.ReadInt32(frame.Payload), true);
                        return;
                    }
                    // Parser rejects resize/unknown types in this direction. Only raw terminal data escapes.
                    _onOutput(frame.Payload);
                }
            }
            catch { /* No host bytes or exception text belong in service logs. */ }
            SignalExit(-1, false);
        }

        private void SignalExit(int code, bool clean)
        {
            if (Interlocked.Exchange(ref _exitSignaled, 1) != 0 || Volatile.Read(ref _disposed) != 0) return;
            // Kill the job even if the callback fails, or the host fabricates an exit frame.
            Dispose();
            try { _onExit(code, clean); } catch { }
        }

        public void Write(byte[] data)
        {
            if (data == null || data.Length == 0) return;
            if (data.Length > TerminalByteQueue.CapacityBytes)
            {
                // Reuse the queue's asynchronous failure path without copying an oversized input.
                _writer?.Enqueue(data);
                return;
            }
            for (int offset = 0; offset < data.Length && Volatile.Read(ref _disposed) == 0;)
            {
                int length = Math.Min(TerminalHostProtocol.MaxPayload, data.Length - offset);
                var payload = new byte[length];
                Buffer.BlockCopy(data, offset, payload, 0, length);
                if (!QueueFrame(TerminalHostFrameType.Data, payload)) return;
                offset += length;
            }
        }

        public void Resize(short cols, short rows)
        {
            QueueFrame(TerminalHostFrameType.Resize, TerminalHostProtocol.ResizePayload(cols, rows));
        }

        private bool QueueFrame(TerminalHostFrameType type, byte[] payload)
        {
            if (Volatile.Read(ref _disposed) != 0 || _writer == null) return false;
            using (var frame = new MemoryStream())
            {
                TerminalHostProtocol.Write(frame, type, payload);
                return _writer.Enqueue(frame.ToArray()); // zero wait on the receive thread
            }
        }

        private void StartWriter()
        {
            // .NET Framework pipe WriteAsync may not cancel an already-pending native write.
            // The queue's deadline also calls SignalExit -> Dispose, which closes the pipe
            // (cancelling its native IO) and kills the host job without waiting for this writer.
            _writer = new TerminalByteQueue((bytes, cancellation) =>
                _input.WriteAsync(bytes, 0, bytes.Length, cancellation).GetAwaiter().GetResult(),
                reason => { CloseReason = reason; SignalExit(-1, false); }, "input_overflow", "input_timeout");
            if (Volatile.Read(ref _disposed) != 0) _writer.Dispose();
            else _writer.Start();
        }

        public void Kill() => Dispose();

        public void Dispose()
        {
            if (Interlocked.Exchange(ref _disposed, 1) != 0) return;
            // Do not take the writer lock: a hostile host may have stopped reading.
            _writer?.Dispose();
            _job?.Dispose(); // KILL_ON_JOB_CLOSE terminates host, conhost, PowerShell and descendants
            // User-level processes launched through WMI or Task Scheduler may run outside this
            // job and outlive it. The job does not grant them any additional privileges.
            TerminalUserPipe.Close(_input as PipeStream);
            _input?.Dispose();
            _output?.Dispose();
        }
    }

    /// <summary>One local duplex pipe, created before launch and authenticated before relay startup.</summary>
    public static class TerminalUserPipe
    {
        public const string NamePrefix = @"\\.\pipe\milepost-term-";
        public const int NonceLength = 16;
        public const int ConnectTimeoutMilliseconds = 10000;
        // Individual rights omit CreateNewInstance, which GENERIC_WRITE would otherwise grant.
        private const PipeAccessRights ClientRights = PipeAccessRights.ReadData | PipeAccessRights.WriteData
            | PipeAccessRights.ReadAttributes | PipeAccessRights.WriteAttributes | PipeAccessRights.Synchronize;

        public static byte[] CreateNonce()
        {
            var bytes = new byte[NonceLength];
            using (var random = RandomNumberGenerator.Create()) random.GetBytes(bytes);
            return bytes;
        }

        public static string NonceText(byte[] nonce)
        {
            if (nonce == null || nonce.Length != NonceLength) throw new ArgumentException(nameof(nonce));
            return BitConverter.ToString(nonce).Replace("-", "").ToLowerInvariant();
        }

        public static string CreateName() => NamePrefix + NonceText(CreateNonce());

        public static bool IsValidName(string name) => name != null
            && name.Length == NamePrefix.Length + NonceLength * 2
            && name.StartsWith(NamePrefix, StringComparison.Ordinal) && IsHex(name, NamePrefix.Length);

        private static bool IsHex(string text, int offset)
        {
            for (int i = offset; i < text.Length; i++)
                if (HexValue(text[i]) < 0) return false;
            return true;
        }

        private static int HexValue(char value) => value >= '0' && value <= '9' ? value - '0'
            : value >= 'a' && value <= 'f' ? value - 'a' + 10
            : value >= 'A' && value <= 'F' ? value - 'A' + 10 : -1;

        public static bool TryParseNonce(string text, out byte[] nonce)
        {
            nonce = null;
            if (text == null || text.Length != NonceLength * 2 || !IsHex(text, 0)) return false;
            nonce = new byte[NonceLength];
            for (int i = 0; i < nonce.Length; i++)
                nonce[i] = (byte)(HexValue(text[i * 2]) << 4 | HexValue(text[i * 2 + 1]));
            return true;
        }

        public static SecurityIdentifier SelectLogonSid(IEnumerable<KeyValuePair<SecurityIdentifier, uint>> groups)
        {
            SecurityIdentifier found = null;
            foreach (var group in groups)
                if ((group.Value & 0xc0000000u) == 0xc0000000u) // SE_GROUP_LOGON_ID, both bits required
                {
                    if (found != null || group.Key == null || !group.Key.IsWellKnown(WellKnownSidType.LogonIdsSid))
                        throw new TerminalUserShellException(TerminalUserPolicy.UserTokenFailed);
                    found = group.Key;
                }
            return found ?? throw new TerminalUserShellException(TerminalUserPolicy.UserTokenFailed);
        }

        public static SecurityIdentifier ReadLogonSid(IntPtr token)
        {
            IntPtr buffer = IntPtr.Zero;
            try
            {
                int size;
                TerminalUserNative.GetTokenInformation(token, 2, IntPtr.Zero, 0, out size); // TokenGroups
                if (size < IntPtr.Size || size > 1024 * 1024) throw new Win32Exception();
                buffer = Marshal.AllocHGlobal(size);
                int returned;
                TerminalUserNative.Check(TerminalUserNative.GetTokenInformation(token, 2, buffer, size, out returned));
                int count = Marshal.ReadInt32(buffer);
                int offset = (int)Marshal.OffsetOf(typeof(TerminalUserNative.TokenGroups), "First");
                int stride = Marshal.SizeOf(typeof(TerminalUserNative.SidAndAttributes));
                if (returned > size || count < 0 || count > (returned - offset) / stride) throw new Win32Exception();
                var groups = new List<KeyValuePair<SecurityIdentifier, uint>>();
                for (int i = 0; i < count; i++)
                {
                    var group = (TerminalUserNative.SidAndAttributes)Marshal.PtrToStructure(
                        IntPtr.Add(buffer, offset + i * stride), typeof(TerminalUserNative.SidAndAttributes));
                    groups.Add(new KeyValuePair<SecurityIdentifier, uint>(new SecurityIdentifier(group.Sid), group.Attributes));
                }
                return SelectLogonSid(groups);
            }
            catch { throw new TerminalUserShellException(TerminalUserPolicy.UserTokenFailed); }
            finally { if (buffer != IntPtr.Zero) Marshal.FreeHGlobal(buffer); }
        }

        public static PipeSecurity CreateSecurity(SecurityIdentifier logonSid)
        {
            if (logonSid == null || !logonSid.IsWellKnown(WellKnownSidType.LogonIdsSid))
                throw new TerminalUserShellException(TerminalUserPolicy.UserTokenFailed);
            var security = new PipeSecurity();
            security.SetAccessRuleProtection(true, false);
            security.AddAccessRule(new PipeAccessRule(new SecurityIdentifier(WellKnownSidType.LocalSystemSid, null),
                PipeAccessRights.FullControl, AccessControlType.Allow));
            security.AddAccessRule(new PipeAccessRule(logonSid, ClientRights, AccessControlType.Allow));
            return security;
        }

        public static NamedPipeServerStream CreateServer(string name, SecurityIdentifier logonSid)
        {
            if (!IsValidName(name)) throw new ArgumentException(nameof(name));
            byte[] descriptor = CreateSecurity(logonSid).GetSecurityDescriptorBinaryForm();
            var pinned = GCHandle.Alloc(descriptor, GCHandleType.Pinned);
            SafePipeHandle handle = null;
            try
            {
                var security = new TerminalUserNative.SecurityAttributes
                {
                    Size = Marshal.SizeOf(typeof(TerminalUserNative.SecurityAttributes)),
                    Descriptor = pinned.AddrOfPinnedObject(), Inherit = false
                };
                const uint openMode = 0x00000003 | 0x00080000 | 0x40000000; // DUPLEX, FIRST_PIPE_INSTANCE, OVERLAPPED
                const uint pipeMode = 0x00000008; // byte mode, blocking IO, PIPE_REJECT_REMOTE_CLIENTS
                handle = TerminalUserNative.CreateNamedPipe(name, openMode, pipeMode, 1,
                    TerminalHostProtocol.MaxPayload, TerminalHostProtocol.MaxPayload, 0, ref security);
                if (handle.IsInvalid) throw new Win32Exception();
                var pipe = new NamedPipeServerStream(PipeDirection.InOut, true, false, handle);
                handle = null; // stream owns it
                return pipe;
            }
            finally { handle?.Dispose(); pinned.Free(); }
        }

        public static NamedPipeClientStream Connect(string name)
        {
            if (!IsValidName(name)) throw new ArgumentException(nameof(name));
            var pipe = new NamedPipeClientStream(".", name.Substring(@"\\.\pipe\".Length),
                ClientRights, PipeOptions.Asynchronous, TokenImpersonationLevel.Identification,
                HandleInheritability.None);
            try { pipe.Connect(ConnectTimeoutMilliseconds); return pipe; }
            catch { Close(pipe); throw; }
        }

        // The optional identity reader is the test seam. Production always uses both kernel queries.
        public static void AcceptHost(NamedPipeServerStream pipe, uint expectedPid, uint expectedSession,
            byte[] expectedNonce, Func<SafePipeHandle, Tuple<uint, uint>> readClientIdentity = null,
            int timeoutMilliseconds = ConnectTimeoutMilliseconds)
        {
            try
            {
                if (expectedPid == 0 || expectedNonce == null || expectedNonce.Length != NonceLength
                    || timeoutMilliseconds <= 0) throw new InvalidDataException();
                using (var timeout = new CancellationTokenSource(timeoutMilliseconds))
                {
                    // Cancel native IO as well: a connected client that never sends a complete nonce
                    // must not retain a pending read/connection or a session slot after the deadline.
                    using (timeout.Token.Register(() => Close(pipe)))
                        AuthenticateAsync(pipe, expectedPid, expectedSession, expectedNonce,
                            readClientIdentity ?? ReadClientIdentity, timeout.Token).GetAwaiter().GetResult();
                    // Unregister (and wait for any running callback) before the final check, so
                    // timeout cleanup cannot close a pipe after it has been accepted by the relay.
                    timeout.Token.ThrowIfCancellationRequested();
                }
            }
            catch
            {
                Close(pipe);
                throw new TerminalUserShellException(TerminalUserPolicy.UserTokenFailed);
            }
        }

        private static async Task AuthenticateAsync(NamedPipeServerStream pipe, uint expectedPid,
            uint expectedSession, byte[] expectedNonce, Func<SafePipeHandle, Tuple<uint, uint>> readClientIdentity,
            CancellationToken cancellation)
        {
            await pipe.WaitForConnectionAsync(cancellation).ConfigureAwait(false);
            var identity = readClientIdentity(pipe.SafePipeHandle);
            if (identity == null || identity.Item1 != expectedPid || identity.Item2 != expectedSession)
                throw new InvalidDataException();
            // Reuse the unchanged Data framing for a single 16-byte nonce, consumed here only.
            var header = new byte[5];
            await ReadExactlyAsync(pipe, header, cancellation).ConfigureAwait(false);
            if (header[0] != (byte)TerminalHostFrameType.Data || TerminalHostProtocol.ReadInt32(header, 1) != NonceLength)
                throw new InvalidDataException();
            var nonce = new byte[NonceLength];
            await ReadExactlyAsync(pipe, nonce, cancellation).ConfigureAwait(false);
            // Fixed-size comparison with no data-dependent early exit.
            int difference = 0;
            for (int i = 0; i < NonceLength; i++) difference |= nonce[i] ^ expectedNonce[i];
            if (difference != 0) throw new InvalidDataException();
        }

        private static async Task ReadExactlyAsync(Stream input, byte[] bytes, CancellationToken cancellation)
        {
            for (int offset = 0; offset < bytes.Length;)
            {
                int read = await input.ReadAsync(bytes, offset, bytes.Length - offset, cancellation).ConfigureAwait(false);
                if (read == 0) throw new InvalidDataException();
                offset += read;
            }
        }

        private static Tuple<uint, uint> ReadClientIdentity(SafePipeHandle pipe)
        {
            uint pid, session;
            TerminalUserNative.Check(TerminalUserNative.GetNamedPipeClientProcessId(pipe, out pid));
            TerminalUserNative.Check(TerminalUserNative.GetNamedPipeClientSessionId(pipe, out session));
            return Tuple.Create(pid, session);
        }

        internal static void Close(PipeStream pipe)
        {
            if (pipe == null) return;
            try { TerminalUserNative.CancelIoEx(pipe.SafePipeHandle, IntPtr.Zero); }
            catch (InvalidOperationException) { } // Already closed, or Connect failed before a handle existed.
            finally { pipe.Dispose(); }
        }
    }

    internal sealed class TerminalKernelHandle : SafeHandleZeroOrMinusOneIsInvalid
    {
        public TerminalKernelHandle() : base(true) { }
        protected override bool ReleaseHandle() => TerminalUserNative.CloseHandle(handle);
    }

    /// <summary>Synchronous anonymous-pipe IO with cancellation, without FileStream's buffering/locks.</summary>
    internal sealed class TerminalPipeStream : Stream
    {
        private readonly SafeFileHandle _handle;
        private readonly bool _read;
        private int _disposed;
        internal TerminalPipeStream(SafeFileHandle handle, bool read) { _handle = handle; _read = read; }
        public override bool CanRead => _read;
        public override bool CanWrite => !_read;
        public override bool CanSeek => false;
        public override long Length => throw new NotSupportedException();
        public override long Position { get => throw new NotSupportedException(); set => throw new NotSupportedException(); }
        public override void Flush() { }
        public override long Seek(long offset, SeekOrigin origin) => throw new NotSupportedException();
        public override void SetLength(long value) => throw new NotSupportedException();
        public override int Read(byte[] buffer, int offset, int count)
        {
            if (!_read) throw new NotSupportedException();
            if (Volatile.Read(ref _disposed) != 0) throw new ObjectDisposedException(nameof(TerminalPipeStream));
            if (count == 0) return 0;
            var chunk = new byte[count];
            uint read;
            if (!TerminalUserNative.ReadFile(_handle, chunk, (uint)count, out read, IntPtr.Zero))
            {
                if (Marshal.GetLastWin32Error() == 109) return 0; // ERROR_BROKEN_PIPE
                throw new IOException("Terminal pipe read failed.");
            }
            Buffer.BlockCopy(chunk, 0, buffer, offset, (int)read);
            return (int)read;
        }
        public override void Write(byte[] buffer, int offset, int count)
        {
            if (_read) throw new NotSupportedException();
            while (count > 0)
            {
                if (Volatile.Read(ref _disposed) != 0) throw new ObjectDisposedException(nameof(TerminalPipeStream));
                var chunk = new byte[count];
                Buffer.BlockCopy(buffer, offset, chunk, 0, count);
                uint written;
                if (!TerminalUserNative.WriteFile(_handle, chunk, (uint)count, out written, IntPtr.Zero) || written == 0)
                    throw new IOException("Terminal pipe write failed.");
                offset += (int)written;
                count -= (int)written;
            }
        }
        protected override void Dispose(bool disposing)
        {
            if (Interlocked.Exchange(ref _disposed, 1) == 0)
            {
                TerminalUserNative.CancelIoEx(_handle, IntPtr.Zero);
                _handle.Dispose();
            }
            base.Dispose(disposing);
        }
    }

    internal sealed class TerminalProcessAttributes : IDisposable
    {
        private IntPtr _list;
        private bool _initialized;
        internal TerminalProcessAttributes(int count)
        {
            IntPtr size = IntPtr.Zero;
            TerminalUserNative.InitializeProcThreadAttributeList(IntPtr.Zero, count, 0, ref size);
            _list = Marshal.AllocHGlobal(size);
            if (!TerminalUserNative.InitializeProcThreadAttributeList(_list, count, 0, ref size))
            { Dispose(); throw new Win32Exception(); }
            _initialized = true;
        }
        internal TerminalUserNative.StartupInfoEx StartupInfo => new TerminalUserNative.StartupInfoEx
        {
            StartupInfo = new TerminalUserNative.StartupInfo { Size = Marshal.SizeOf(typeof(TerminalUserNative.StartupInfoEx)) },
            Attributes = _list
        };
        internal void AddPseudoConsole(IntPtr console) => TerminalUserNative.Check(
            TerminalUserNative.UpdateProcThreadAttribute(_list, 0, (IntPtr)0x00020016,
                console, (IntPtr)IntPtr.Size, IntPtr.Zero, IntPtr.Zero));
        public void Dispose()
        {
            if (_initialized) TerminalUserNative.DeleteProcThreadAttributeList(_list);
            _initialized = false;
            if (_list != IntPtr.Zero) Marshal.FreeHGlobal(_list);
            _list = IntPtr.Zero;
        }
    }

    /// <summary>Native helpers have no agent startup, configuration, logging or network dependencies.</summary>
    internal static class TerminalUserNative
    {
        internal static void Check(bool success) { if (!success) throw new Win32Exception(); }
        internal static void Close(ref IntPtr handle)
        { if (handle != IntPtr.Zero) CloseHandle(handle); handle = IntPtr.Zero; }
        internal static void CreateAnonymousPipe(out SafeFileHandle read, out SafeFileHandle write, bool inherit)
        {
            var security = new SecurityAttributes { Size = Marshal.SizeOf(typeof(SecurityAttributes)), Inherit = inherit };
            if (!CreatePipe(out read, out write, ref security, 0))
            { read?.Dispose(); write?.Dispose(); throw new Win32Exception(); }
        }
        internal static TerminalKernelHandle CreateKillJob()
        {
            var job = CreateJobObject(IntPtr.Zero, null);
            try
            {
                if (job.IsInvalid) throw new Win32Exception();
                var limits = new JobLimits();
                limits.Basic.Flags = 0x00002000; // JOB_OBJECT_LIMIT_KILL_ON_JOB_CLOSE, no breakaway
                Check(SetInformationJobObject(job, 9, ref limits, (uint)Marshal.SizeOf(typeof(JobLimits))));
                return job;
            }
            catch { job.Dispose(); throw; }
        }

        [StructLayout(LayoutKind.Sequential)] internal struct WtsSession { public uint SessionId; public IntPtr Station; public int State; }
        [StructLayout(LayoutKind.Sequential)] internal struct SidAndAttributes { public IntPtr Sid; public uint Attributes; }
        [StructLayout(LayoutKind.Sequential)] internal struct TokenGroups { public uint Count; public SidAndAttributes First; }
        [StructLayout(LayoutKind.Sequential)] internal struct SecurityAttributes { public int Size; public IntPtr Descriptor; [MarshalAs(UnmanagedType.Bool)] public bool Inherit; }
        [StructLayout(LayoutKind.Sequential)] internal struct Coord { public short X, Y; }
        [StructLayout(LayoutKind.Sequential, CharSet = CharSet.Unicode)] internal struct StartupInfo
        {
            public int Size; public string Reserved, Desktop, Title;
            public int X, Y, XSize, YSize, XCountChars, YCountChars, FillAttribute, Flags;
            public short ShowWindow, ReservedSize; public IntPtr Reserved2, StdInput, StdOutput, StdError;
        }
        [StructLayout(LayoutKind.Sequential)] internal struct StartupInfoEx { public StartupInfo StartupInfo; public IntPtr Attributes; }
        [StructLayout(LayoutKind.Sequential)] internal struct ProcessInformation { public IntPtr Process, Thread; public uint ProcessId, ThreadId; }
        [StructLayout(LayoutKind.Sequential)] internal struct JobBasicLimits
        { public long ProcessTime, JobTime; public uint Flags; public UIntPtr MinWorkingSet, MaxWorkingSet; public uint ActiveProcesses; public UIntPtr Affinity; public uint Priority, Scheduling; }
        [StructLayout(LayoutKind.Sequential)] internal struct IoCounters { public ulong ReadOps, WriteOps, OtherOps, ReadBytes, WriteBytes, OtherBytes; }
        [StructLayout(LayoutKind.Sequential)] internal struct JobLimits
        { public JobBasicLimits Basic; public IoCounters Io; public UIntPtr ProcessMemory, JobMemory, PeakProcessMemory, PeakJobMemory; }

        [DllImport("wtsapi32.dll", EntryPoint = "WTSEnumerateSessionsW", SetLastError = true)] internal static extern bool WTSEnumerateSessions(IntPtr server, int reserved, int version, out IntPtr sessions, out int count);
        [DllImport("wtsapi32.dll", EntryPoint = "WTSQuerySessionInformationW", SetLastError = true)] internal static extern bool WTSQuerySessionInformation(IntPtr server, uint session, int info, out IntPtr buffer, out int bytes);
        [DllImport("wtsapi32.dll")] internal static extern void WTSFreeMemory(IntPtr memory);
        [DllImport("wtsapi32.dll", SetLastError = true)] internal static extern bool WTSQueryUserToken(uint session, out TerminalKernelHandle token);
        [DllImport("kernel32.dll")] internal static extern uint WTSGetActiveConsoleSessionId();
        [DllImport("advapi32.dll", SetLastError = true)] internal static extern bool GetTokenInformation(TerminalKernelHandle token, int info, out int value, int length, out int returned);
        [DllImport("advapi32.dll", SetLastError = true)] internal static extern bool GetTokenInformation(IntPtr token, int info, IntPtr buffer, int length, out int returned);
        [DllImport("userenv.dll", CharSet = CharSet.Unicode, SetLastError = true)] internal static extern bool GetUserProfileDirectory(TerminalKernelHandle token, StringBuilder profile, ref uint size);
        [DllImport("userenv.dll", SetLastError = true)] internal static extern bool CreateEnvironmentBlock(out IntPtr environment, TerminalKernelHandle token, bool inherit);
        [DllImport("userenv.dll")] internal static extern bool DestroyEnvironmentBlock(IntPtr environment);
        [DllImport("advapi32.dll", CharSet = CharSet.Unicode, SetLastError = true)] internal static extern bool CreateProcessAsUser(TerminalKernelHandle token, string application, StringBuilder command, IntPtr processSecurity, IntPtr threadSecurity, bool inherit, uint flags, IntPtr environment, string directory, ref StartupInfoEx startup, out ProcessInformation process);
        [DllImport("kernel32.dll", CharSet = CharSet.Unicode, SetLastError = true)] internal static extern bool CreateProcess(string application, StringBuilder command, IntPtr processSecurity, IntPtr threadSecurity, bool inherit, uint flags, IntPtr environment, string directory, ref StartupInfoEx startup, out ProcessInformation process);
        [DllImport("kernel32.dll", SetLastError = true)] internal static extern bool CreatePipe(out SafeFileHandle read, out SafeFileHandle write, ref SecurityAttributes security, uint size);
        [DllImport("kernel32.dll", SetLastError = true)] internal static extern bool ReadFile(SafeFileHandle handle, byte[] buffer, uint length, out uint read, IntPtr overlapped);
        [DllImport("kernel32.dll", SetLastError = true)] internal static extern bool WriteFile(SafeFileHandle handle, byte[] buffer, uint length, out uint written, IntPtr overlapped);
        [DllImport("kernel32.dll", SetLastError = true)] internal static extern bool CancelIoEx(SafeFileHandle handle, IntPtr overlapped);
        [DllImport("kernel32.dll", SetLastError = true)] internal static extern bool CancelIoEx(SafePipeHandle handle, IntPtr overlapped);
        [DllImport("kernel32.dll", CharSet = CharSet.Unicode, SetLastError = true)] internal static extern SafePipeHandle CreateNamedPipe(string name, uint openMode, uint pipeMode, uint maxInstances, uint outBufferSize, uint inBufferSize, uint timeout, ref SecurityAttributes security);
        [DllImport("kernel32.dll", SetLastError = true)] internal static extern bool GetNamedPipeClientProcessId(SafePipeHandle pipe, out uint processId);
        [DllImport("kernel32.dll", SetLastError = true)] internal static extern bool GetNamedPipeClientSessionId(SafePipeHandle pipe, out uint sessionId);
        [DllImport("kernel32.dll", SetLastError = true)] internal static extern bool CloseHandle(IntPtr handle);
        [DllImport("kernel32.dll", SetLastError = true)] internal static extern uint ResumeThread(IntPtr thread);
        [DllImport("kernel32.dll", SetLastError = true)] internal static extern uint WaitForSingleObject(IntPtr handle, uint milliseconds);
        [DllImport("kernel32.dll", SetLastError = true)] internal static extern bool GetExitCodeProcess(IntPtr process, out uint code);
        [DllImport("kernel32.dll", SetLastError = true)] internal static extern bool TerminateProcess(IntPtr process, uint code);
        [DllImport("kernel32.dll", CharSet = CharSet.Unicode, SetLastError = true)] private static extern TerminalKernelHandle CreateJobObject(IntPtr security, string name);
        [DllImport("kernel32.dll", SetLastError = true)] private static extern bool SetInformationJobObject(TerminalKernelHandle job, int info, ref JobLimits limits, uint size);
        [DllImport("kernel32.dll", SetLastError = true)] internal static extern bool AssignProcessToJobObject(TerminalKernelHandle job, IntPtr process);
        [DllImport("kernel32.dll", SetLastError = true)] internal static extern bool InitializeProcThreadAttributeList(IntPtr list, int count, uint flags, ref IntPtr size);
        [DllImport("kernel32.dll", SetLastError = true)] internal static extern bool UpdateProcThreadAttribute(IntPtr list, uint flags, IntPtr attribute, IntPtr value, IntPtr size, IntPtr previous, IntPtr returned);
        [DllImport("kernel32.dll")] internal static extern void DeleteProcThreadAttributeList(IntPtr list);
        [DllImport("kernel32.dll")] internal static extern int CreatePseudoConsole(Coord size, SafeFileHandle input, SafeFileHandle output, uint flags, out IntPtr console);
        [DllImport("kernel32.dll")] internal static extern int ResizePseudoConsole(IntPtr console, Coord size);
        [DllImport("kernel32.dll")] internal static extern void ClosePseudoConsole(IntPtr console);
        [DllImport("kernel32.dll", SetLastError = true)] internal static extern bool SetStdHandle(int handle, IntPtr value);
    }
}
