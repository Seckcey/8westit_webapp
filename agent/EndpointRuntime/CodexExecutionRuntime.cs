using System;
using System.Collections;
using System.Collections.Generic;
using System.Diagnostics;
using System.IO;
using System.Linq;
using System.Runtime.InteropServices;
using System.Security.Cryptography;
using System.Text;
using System.Threading;
using System.Threading.Tasks;
using System.Web.Script.Serialization;
using Microsoft.Win32.SafeHandles;

namespace EightWest.Endpoint
{
    // Provider-neutral transport to the unmodified, pinned OpenAI Codex executor.
    // Authorization, endpoint ownership and human approval belong to the caller.
    // No method accepts a model/provider key, Codex login, plugin or remote endpoint.
    public sealed class CodexExecutionRuntime : IDisposable
    {
        public const string Release = "0.160.1";
        public const string ExecutableSha256 = "9e7c59c05cc1ce5677b1f94e835b2ac038ca3be14504e78d558eacdb0ea3f55d";
        public const string BuildIdentity = "sha256:07de09877567c1c1e3a1dd490a32530d4d34e3366dad44a0223650aa439e9605";
        // The pinned executor releases ConPTY ownership through this API. Older
        // Windows keeps the output pipe alive after exit, so TTY cannot truthfully
        // reach Closed there. Pipes and file RPCs do not require this capability.
        public static bool SupportsTty { get; } = HasConPtyRelease();
        private static bool HasConPtyRelease()
        {
            var kernel = GetModuleHandle("kernel32.dll");
            return kernel != IntPtr.Zero && GetProcAddress(kernel, "ReleasePseudoConsole") != IntPtr.Zero;
        }
        [DllImport("kernel32.dll", CharSet = CharSet.Unicode, ExactSpelling = true, EntryPoint = "GetModuleHandleW")]
        private static extern IntPtr GetModuleHandle(string name);
        [DllImport("kernel32.dll", CharSet = CharSet.Ansi, ExactSpelling = true)]
        private static extern IntPtr GetProcAddress(IntPtr module, string name);
        private const int MaxWireCharacters = 2 * 1024 * 1024;
        private readonly EndpointRuntimeProcess process;
        private readonly EndpointProcessJob job = new EndpointProcessJob();
        private readonly List<IDisposable> imageLocks = new List<IDisposable>();
        private readonly SemaphoreSlim calls = new SemaphoreSlim(1, 1);
        private readonly object lifecycle = new object();
        private readonly Dictionary<string, TaskCompletionSource<Dictionary<string, object>>> pending = new Dictionary<string, TaskCompletionSource<Dictionary<string, object>>>();
        private readonly Task reader;
        private readonly Task errors;
        private long sequence;
        private bool disposed;
        public string SessionId { get; private set; }

        private CodexExecutionRuntime(string executable, string runtimeHome)
        {
            try
            {
                imageLocks.Add(LockVerifiedImage(executable));
                // The caller creates its own private home. It must never point at a user's Codex home.
                if (!Path.IsPathRooted(runtimeHome) || !Directory.Exists(runtimeHome)) throw new InvalidOperationException("runtime_home_missing");
                var start = new ProcessStartInfo(Path.GetFullPath(executable),
                    "exec-server --listen stdio -c analytics.enabled=false -c otel.exporter=\"none\" -c otel.trace_exporter=\"none\" -c cli_auth_credentials_store=\"file\"")
                {
                    UseShellExecute = false, CreateNoWindow = true, WorkingDirectory = runtimeHome,
                    RedirectStandardInput = true, RedirectStandardOutput = true, RedirectStandardError = true,
                    StandardOutputEncoding = new UTF8Encoding(false, true), StandardErrorEncoding = new UTF8Encoding(false, true)
                };
                var environment = CleanEnvironment();
                environment["CODEX_HOME"] = runtimeHome;
                // Keep helper startup away from user configuration and model credentials.
                start.EnvironmentVariables.Clear();
                foreach (var entry in environment) start.EnvironmentVariables[entry.Key] = entry.Value;
                process = EndpointRuntimeProcess.Start(start, job);
                reader = ReadMessages();
                errors = DrainErrors();
            }
            catch { Dispose(); throw; }
        }

        public static async Task<CodexExecutionRuntime> Start(string executable, string runtimeHome, CancellationToken cancellation)
        {
            var runtime = new CodexExecutionRuntime(executable, runtimeHome);
            try
            {
                var response = await runtime.Call("initialize", new { clientName = "8West-Westy-v2" }, cancellation);
                var info = Object(response, "environmentInfo");
                if (Text(info, "providerId") != BuildIdentity || Text(info, "platformOs") != "windows")
                    throw new InvalidOperationException("runtime_contract_mismatch");
                runtime.SessionId = Text(response, "sessionId");
                if (!Guid.TryParse(runtime.SessionId, out _)) throw new InvalidOperationException("runtime_contract_mismatch");
                await runtime.Send(new { method = "initialized", @params = new { } });
                return runtime;
            }
            catch { runtime.Dispose(); throw; }
        }

        public Task<Dictionary<string, object>> StartProcess(string processId, string[] argv, string workingDirectory,
            bool tty, bool pipeStdin, CancellationToken cancellation)
        {
            if (string.IsNullOrWhiteSpace(processId) || processId.Length > 128 || argv == null || argv.Length == 0
                || argv.Length > 128 || argv.Any(value => value == null || value.IndexOf('\0') >= 0)
                || argv.Sum(value => value.Length) > 65536 || !Path.IsPathRooted(workingDirectory))
                throw new ArgumentException("invalid_process_request");
            if (tty && !SupportsTty) throw new NotSupportedException("runtime_tty_unsupported");
            return Call("process/start", new { processId, argv, cwd = new Uri(Path.GetFullPath(workingDirectory)).AbsoluteUri,
                env = CleanEnvironment(), tty, pipeStdin, arg0 = (string)null }, cancellation);
        }

        public async Task<RuntimeOutput> Read(string processId, long? afterSequence, int maxBytes, int waitMilliseconds, CancellationToken cancellation)
        {
            if (maxBytes < 1 || maxBytes > 65536 || waitMilliseconds < 0 || waitMilliseconds > 1000) throw new ArgumentException("invalid_read_limit");
            var result = await Call("process/read", new { processId, afterSeq = afterSequence, maxBytes, waitMs = waitMilliseconds }, cancellation);
            var chunks = new List<RuntimeChunk>();
            foreach (var value in (IEnumerable)result["chunks"])
            {
                var chunk = (Dictionary<string, object>)value;
                var stream = Text(chunk, "stream");
                if (stream != "stdout" && stream != "stderr" && stream != "pty") throw new InvalidOperationException("runtime_output_stream");
                var bytes = Convert.FromBase64String(Text(chunk, "chunk"));
                if (bytes.Length > MaxWireCharacters) throw new InvalidOperationException("runtime_output_limit");
                chunks.Add(new RuntimeChunk(Convert.ToInt64(chunk["seq"]), stream, bytes));
            }
            // nextSeq is the next available sequence, not the last acknowledged one.
            return new RuntimeOutput(chunks, Convert.ToInt64(result["nextSeq"]), Convert.ToBoolean(result["exited"]),
                result["exitCode"] == null ? (int?)null : Convert.ToInt32(result["exitCode"]),
                Convert.ToBoolean(result["closed"]), result["failure"] as string);
        }

        public async Task<string> Write(string processId, string writeId, byte[] input, CancellationToken cancellation)
        {
            if (string.IsNullOrWhiteSpace(writeId) || writeId.Length > 128 || input == null || input.Length > 16384) throw new ArgumentException("invalid_input");
            var result = await Call("process/write", new { processId, writeId, chunk = Convert.ToBase64String(input) }, cancellation);
            var status = Text(result, "status");
            if (!new[] { "accepted", "unknownProcess", "stdinClosed", "starting" }.Contains(status)) throw new InvalidOperationException("runtime_write_status");
            return status;
        }

        public async Task<bool> Terminate(string processId, CancellationToken cancellation)
        { return Convert.ToBoolean((await Call("process/terminate", new { processId }, cancellation))["running"]); }

        public async Task<byte[]> ReadFileBlock(string path, long offset, int length, CancellationToken cancellation)
        {
            if (offset < 0 || length < 1 || length > 65536) throw new ArgumentException("invalid_file_read_limit");
            var handle = Guid.NewGuid().ToString("N");
            await Call("fs/open", new { handleId = handle, path = PathUri(path), sandbox = (object)null }, cancellation);
            try
            {
                var result = await Call("fs/readBlock", new { handleId = handle, offset, len = length }, cancellation);
                var bytes = Convert.FromBase64String(Text(result, "chunk"));
                if (bytes.Length > length) throw new InvalidOperationException("runtime_file_read_limit");
                return bytes;
            }
            finally { if (!disposed) await Call("fs/close", new { handleId = handle }, cancellation); }
        }
        public Task<Dictionary<string, object>> WriteFile(string path, byte[] bytes, CancellationToken cancellation)
        {
            if (bytes == null || bytes.Length > 65536) throw new ArgumentException("invalid_file_write_limit");
            return Call("fs/writeFile", new { path = PathUri(path), dataBase64 = Convert.ToBase64String(bytes), followSymlinks = false, sandbox = (object)null }, cancellation);
        }
        public Task<Dictionary<string, object>> Metadata(string path, CancellationToken cancellation)
        { return Call("fs/getMetadata", new { path = PathUri(path), followSymlinks = false, sandbox = (object)null }, cancellation); }
        public Task<Dictionary<string, object>> ReadDirectory(string path, CancellationToken cancellation)
        { return Call("fs/readDirectory", new { path = PathUri(path), sandbox = (object)null }, cancellation); }
        private static string PathUri(string path)
        {
            if (string.IsNullOrWhiteSpace(path) || !Path.IsPathRooted(path) || path.IndexOf('\0') >= 0) throw new ArgumentException("absolute_path_required");
            return new Uri(Path.GetFullPath(path)).AbsoluteUri;
        }

        private async Task<Dictionary<string, object>> Call(string method, object parameters, CancellationToken cancellation)
        {
            await calls.WaitAsync(cancellation);
            try
            {
                cancellation.ThrowIfCancellationRequested();
                var id = Interlocked.Increment(ref sequence).ToString(System.Globalization.CultureInfo.InvariantCulture);
                var completion = new TaskCompletionSource<Dictionary<string, object>>(TaskCreationOptions.RunContinuationsAsynchronously);
                lock (lifecycle)
                {
                    if (disposed) throw new ObjectDisposedException(nameof(CodexExecutionRuntime));
                    pending.Add(id, completion);
                }
                // An interrupted/ambiguous RPC is never resent. Destroy its connection and processes.
                using (cancellation.Register(Dispose))
                using (var timeout = new CancellationTokenSource(TimeSpan.FromSeconds(15)))
                using (timeout.Token.Register(Dispose))
                {
                    try { await Send(new { id, method, @params = parameters }); return await completion.Task; }
                    finally { lock (lifecycle) pending.Remove(id); }
                }
            }
            finally { calls.Release(); }
        }

        private async Task Send(object message)
        {
            var wire = Serializer().Serialize(message);
            if (wire.Length > MaxWireCharacters) throw new InvalidOperationException("runtime_request_limit");
            await process.StandardInput.WriteLineAsync(wire);
            await process.StandardInput.FlushAsync();
        }

        private async Task ReadMessages()
        {
            try
            {
                while (true)
                {
                    var line = await ReadBoundedLine(process.StandardOutput);
                    if (line == null) break;
                    var message = Serializer().Deserialize<Dictionary<string, object>>(line);
                    if (!message.TryGetValue("id", out var id)) continue; // Read uses the durable sequence buffer.
                    TaskCompletionSource<Dictionary<string, object>> completion;
                    lock (lifecycle) pending.TryGetValue(Convert.ToString(id), out completion);
                    if (completion == null) continue;
                    if (message.ContainsKey("error")) completion.TrySetException(new RuntimeRpcException(Text(Object(message, "error"), "message")));
                    else completion.TrySetResult(Object(message, "result"));
                }
            }
            catch (Exception) { /* The public result is unknown; never expose helper configuration/errors. */ }
            finally { Dispose(); }
        }

        private static async Task<string> ReadBoundedLine(StreamReader source)
        {
            var result = new StringBuilder(); var buffer = new char[1];
            while (await source.ReadAsync(buffer, 0, 1) != 0)
            {
                if (buffer[0] == '\n') return result.ToString();
                if (result.Length == MaxWireCharacters) throw new InvalidOperationException("runtime_response_limit");
                if (buffer[0] != '\r') result.Append(buffer[0]);
            }
            if (result.Length != 0) throw new InvalidOperationException("runtime_response_truncated");
            return null;
        }
        private async Task DrainErrors()
        { try { var buffer = new char[4096]; while (await process.StandardError.ReadAsync(buffer, 0, buffer.Length) > 0) { } } catch { } }

        public static Dictionary<string, string> CleanEnvironment()
        {
            var result = new Dictionary<string, string>(StringComparer.OrdinalIgnoreCase);
            foreach (var name in new[] { "SystemRoot", "WINDIR", "ComSpec", "PATH", "PATHEXT", "TEMP", "TMP", "USERPROFILE", "APPDATA", "LOCALAPPDATA", "ProgramFiles", "ProgramData", "ALLUSERSPROFILE", "SystemDrive", "NUMBER_OF_PROCESSORS", "PROCESSOR_ARCHITECTURE" })
            { var value = Environment.GetEnvironmentVariable(name); if (value != null) result[name] = value; }
            return result;
        }

        // The held handles prevent image writes/replacement and parent redirection.
        // Presence can reuse this lease without repeatedly hashing the large runtime.
        public static IDisposable LockVerifiedImage(string path)
        {
            var lease = new ImageLease();
            try
            {
            path = Path.GetFullPath(path);
            var directories = new Stack<string>();
            for (var directory = Directory.GetParent(path); directory != null; directory = directory.Parent) directories.Push(directory.FullName);
            while (directories.Count > 0)
            {
                var directory = directories.Pop();
                var handle = CreateFile(directory, 0, 3, IntPtr.Zero, 3, 0x02200000, IntPtr.Zero);
                if (handle.IsInvalid) { handle.Dispose(); throw new IOException("runtime_directory_unavailable"); }
                lease.Handles.Add(handle);
                if (!GetFileInformationByHandle(handle, out var info) || (info.Attributes & 0x400) != 0) throw new IOException("runtime_reparse_path");
            }
            var image = new FileStream(path, FileMode.Open, FileAccess.Read, FileShare.Read);
            lease.Handles.Add(image);
            if (!GetFileInformationByHandle(image.SafeFileHandle, out var fileInfo) || (fileInfo.Attributes & 0x400) != 0) throw new IOException("runtime_reparse_image");
            using (var hash = SHA256.Create())
                if (BitConverter.ToString(hash.ComputeHash(image)).Replace("-", "").ToLowerInvariant() != ExecutableSha256)
                    throw new InvalidOperationException("runtime_digest_mismatch");
            return lease;
            }
            catch { lease.Dispose(); throw; }
        }
        private sealed class ImageLease : IDisposable
        {
            internal readonly List<IDisposable> Handles = new List<IDisposable>();
            public void Dispose()
            {
                foreach (var handle in Handles.AsEnumerable().Reverse()) handle.Dispose();
                Handles.Clear();
            }
        }
        private static Dictionary<string, object> Object(Dictionary<string, object> value, string key)
        { return value.TryGetValue(key, out var child) && child is Dictionary<string, object> result ? result : throw new InvalidOperationException("runtime_protocol"); }
        private static string Text(Dictionary<string, object> value, string key)
        { return value.TryGetValue(key, out var child) && child is string result ? result : throw new InvalidOperationException("runtime_protocol"); }
        private static JavaScriptSerializer Serializer() => new JavaScriptSerializer { MaxJsonLength = MaxWireCharacters, RecursionLimit = 40 };
        public void Dispose()
        {
            lock (lifecycle)
            {
                if (disposed) return;
                disposed = true;
                job.Dispose();
                foreach (var completion in pending.Values) completion.TrySetException(new IOException("runtime_disconnected_outcome_unknown"));
                pending.Clear();
                foreach (var item in imageLocks.AsEnumerable().Reverse()) item.Dispose();
                imageLocks.Clear();
                try { process.StandardInput.Close(); } catch { }
                process?.Dispose();
            }
        }
        [StructLayout(LayoutKind.Sequential)] private struct FileInformation
        { public uint Attributes; public System.Runtime.InteropServices.ComTypes.FILETIME Creation, Access, Write; public uint Volume, SizeHigh, SizeLow, Links, IndexHigh, IndexLow; }
        [DllImport("kernel32.dll", CharSet = CharSet.Unicode, SetLastError = true)] private static extern SafeFileHandle CreateFile(string path, uint access, uint share, IntPtr security, uint disposition, uint flags, IntPtr template);
        [DllImport("kernel32.dll", SetLastError = true)] private static extern bool GetFileInformationByHandle(SafeFileHandle file, out FileInformation information);
    }

    // .NET Framework Process.Start eagerly emits Console.InputEncoding's preamble
    // to redirected stdin. That corrupts JSON-lines on UTF-8 consoles. Own only these
    // three anonymous pipes; do not mutate console settings or launch through a shell.
    internal sealed class EndpointRuntimeProcess : IDisposable
    {
        private Process process;
        public StreamWriter StandardInput { get; private set; }
        public StreamReader StandardOutput { get; private set; }
        public StreamReader StandardError { get; private set; }
        public bool HasExited => process.HasExited;
        public void Kill() => process.Kill();
        public bool WaitForExit(int milliseconds) => process.WaitForExit(milliseconds);

        public static EndpointRuntimeProcess Start(ProcessStartInfo start, EndpointProcessJob job)
        {
            if (job == null) throw new ArgumentNullException(nameof(job));
            return StartOwned(start, job);
        }
        // Cua may attach to user applications: own its root and stdio without
        // assigning those applications to the terminal executor's kill job.
        public static EndpointRuntimeProcess StartRoot(ProcessStartInfo start) => StartOwned(start, null);
        private static EndpointRuntimeProcess StartOwned(ProcessStartInfo start, EndpointProcessJob job)
        {
            var result = new EndpointRuntimeProcess();
            SafeFileHandle childInput = null, parentInput = null, parentOutput = null, childOutput = null, parentError = null, childError = null;
            var attributes = IntPtr.Zero; var handleList = IntPtr.Zero; var environment = IntPtr.Zero;
            var initialized = false; var created = false; var info = new ProcessInformation();
            try
            {
                var security = new SecurityAttributes { Length = Marshal.SizeOf(typeof(SecurityAttributes)), InheritHandle = 1 };
                if (!CreatePipe(out childInput, out parentInput, ref security, 0)
                    || !CreatePipe(out parentOutput, out childOutput, ref security, 0)
                    || !CreatePipe(out parentError, out childError, ref security, 0)) throw NativeFailure();
                foreach (var handle in new[] { parentInput, parentOutput, parentError })
                    if (!SetHandleInformation(handle, 1, 0)) throw NativeFailure();
                var bytes = IntPtr.Zero;
                InitializeProcThreadAttributeList(IntPtr.Zero, 1, 0, ref bytes);
                if (bytes == IntPtr.Zero) throw NativeFailure();
                attributes = Marshal.AllocHGlobal(bytes);
                if (!InitializeProcThreadAttributeList(attributes, 1, 0, ref bytes)) throw NativeFailure();
                initialized = true;
                handleList = Marshal.AllocHGlobal(IntPtr.Size * 3);
                var inherited = new[] { childInput.DangerousGetHandle(), childOutput.DangerousGetHandle(), childError.DangerousGetHandle() };
                Marshal.Copy(inherited, 0, handleList, inherited.Length);
                if (!UpdateProcThreadAttribute(attributes, 0, new IntPtr(0x20002), handleList, new IntPtr(IntPtr.Size * 3), IntPtr.Zero, IntPtr.Zero)) throw NativeFailure();
                var startup = new StartupInfoEx { Attributes = attributes };
                startup.Info.Size = Marshal.SizeOf(typeof(StartupInfoEx));
                startup.Info.Flags = 0x100; // STARTF_USESTDHANDLES
                startup.Info.Input = inherited[0]; startup.Info.Output = inherited[1]; startup.Info.Error = inherited[2];
                var entries = start.EnvironmentVariables.Keys.Cast<string>().OrderBy(key => key, StringComparer.OrdinalIgnoreCase)
                    .Select(key => key + "=" + start.EnvironmentVariables[key]);
                environment = Marshal.StringToHGlobalUni(string.Join("\0", entries) + "\0\0");
                // CREATE_SUSPENDED | CREATE_UNICODE_ENVIRONMENT | EXTENDED_STARTUPINFO_PRESENT | CREATE_NO_WINDOW
                if (!CreateProcess(start.FileName, new StringBuilder("\"" + start.FileName + "\" " + start.Arguments),
                    IntPtr.Zero, IntPtr.Zero, true, 0x08080404, environment, start.WorkingDirectory, ref startup, out info)) throw NativeFailure();
                created = true;
                result.process = Process.GetProcessById(info.ProcessId);
                // Codex still cannot execute before its required job assignment.
                // Root-only callers explicitly opt out through StartRoot.
                job?.Assign(result.process);
                result.StandardInput = new StreamWriter(new FileStream(parentInput, FileAccess.Write, 4096, false), new UTF8Encoding(false, true)); parentInput = null;
                result.StandardOutput = new StreamReader(new FileStream(parentOutput, FileAccess.Read, 4096, false), new UTF8Encoding(false, true)); parentOutput = null;
                result.StandardError = new StreamReader(new FileStream(parentError, FileAccess.Read, 4096, false), new UTF8Encoding(false, true)); parentError = null;
                if (ResumeThread(info.Thread) == uint.MaxValue) throw NativeFailure();
                return result;
            }
            catch
            {
                if (created) TerminateProcess(info.Process, 1);
                result.Dispose(); throw;
            }
            finally
            {
                foreach (var handle in new[] { childInput, parentInput, parentOutput, childOutput, parentError, childError }) handle?.Dispose();
                if (info.Thread != IntPtr.Zero) CloseHandle(info.Thread);
                if (info.Process != IntPtr.Zero) CloseHandle(info.Process);
                if (initialized) DeleteProcThreadAttributeList(attributes);
                if (attributes != IntPtr.Zero) Marshal.FreeHGlobal(attributes);
                if (handleList != IntPtr.Zero) Marshal.FreeHGlobal(handleList);
                if (environment != IntPtr.Zero) Marshal.FreeHGlobal(environment);
            }
        }
        private static Exception NativeFailure() => new System.ComponentModel.Win32Exception(Marshal.GetLastWin32Error(), "runtime_pipe_start_failed");
        public void Dispose()
        {
            try { StandardInput?.Dispose(); } catch { }
            try { StandardOutput?.Dispose(); } catch { }
            try { StandardError?.Dispose(); } catch { }
            process?.Dispose();
        }
        [StructLayout(LayoutKind.Sequential)] private struct SecurityAttributes { public int Length; public IntPtr Descriptor; public int InheritHandle; }
        [StructLayout(LayoutKind.Sequential)] private struct StartupInfo
        {
            public int Size; public IntPtr Reserved, Desktop, Title;
            public int X, Y, Width, Height, BufferWidth, BufferHeight, Fill, Flags;
            public short ShowWindow, ReservedSize; public IntPtr ReservedBytes, Input, Output, Error;
        }
        [StructLayout(LayoutKind.Sequential)] private struct StartupInfoEx { public StartupInfo Info; public IntPtr Attributes; }
        [StructLayout(LayoutKind.Sequential)] private struct ProcessInformation { public IntPtr Process, Thread; public int ProcessId, ThreadId; }
        [DllImport("kernel32.dll", SetLastError = true)] private static extern bool CreatePipe(out SafeFileHandle read, out SafeFileHandle write, ref SecurityAttributes security, uint size);
        [DllImport("kernel32.dll", SetLastError = true)] private static extern bool SetHandleInformation(SafeFileHandle handle, uint mask, uint flags);
        [DllImport("kernel32.dll", SetLastError = true)] private static extern bool InitializeProcThreadAttributeList(IntPtr list, int count, int flags, ref IntPtr size);
        [DllImport("kernel32.dll", SetLastError = true)] private static extern bool UpdateProcThreadAttribute(IntPtr list, uint flags, IntPtr attribute, IntPtr value, IntPtr size, IntPtr previous, IntPtr returned);
        [DllImport("kernel32.dll")] private static extern void DeleteProcThreadAttributeList(IntPtr list);
        [DllImport("kernel32.dll", EntryPoint = "CreateProcessW", CharSet = CharSet.Unicode, SetLastError = true)] private static extern bool CreateProcess(string application, StringBuilder commandLine, IntPtr processAttributes, IntPtr threadAttributes, bool inherit, uint flags, IntPtr environment, string directory, ref StartupInfoEx startup, out ProcessInformation process);
        [DllImport("kernel32.dll", SetLastError = true)] private static extern uint ResumeThread(IntPtr thread);
        [DllImport("kernel32.dll", SetLastError = true)] private static extern bool TerminateProcess(IntPtr process, uint code);
        [DllImport("kernel32.dll")] private static extern bool CloseHandle(IntPtr handle);
    }

    public sealed class RuntimeRpcException : IOException { public RuntimeRpcException(string message) : base(message) { } }
    public sealed class RuntimeChunk
    {
        public readonly long Sequence; public readonly string Stream; public readonly byte[] Bytes;
        public RuntimeChunk(long sequence, string stream, byte[] bytes) { Sequence = sequence; Stream = stream; Bytes = bytes; }
    }
    public sealed class RuntimeOutput
    {
        public readonly IReadOnlyList<RuntimeChunk> Chunks; public readonly long NextSequence;
        public readonly bool Exited, Closed; public readonly int? ExitCode; public readonly string Failure;
        public RuntimeOutput(IReadOnlyList<RuntimeChunk> chunks, long next, bool exited, int? exitCode, bool closed, string failure)
        { Chunks = chunks; NextSequence = next; Exited = exited; ExitCode = exitCode; Closed = closed; Failure = failure; }
    }

    internal sealed class EndpointProcessJob : IDisposable
    {
        private IntPtr handle;
        private readonly object sync = new object();
        public EndpointProcessJob()
        {
            handle = CreateJobObject(IntPtr.Zero, null);
            if (handle == IntPtr.Zero) throw new IOException("runtime_job_unavailable");
            var limit = new ExtendedLimit { Basic = new BasicLimit { Flags = 0x2000 } };
            if (!SetInformationJobObject(handle, 9, ref limit, (uint)Marshal.SizeOf(typeof(ExtendedLimit)))) { Dispose(); throw new IOException("runtime_job_unavailable"); }
        }
        public void Assign(Process process)
        {
            lock (sync) if (handle == IntPtr.Zero || !AssignProcessToJobObject(handle, process.Handle))
            { try { process.Kill(); } catch { } throw new IOException("runtime_job_unavailable"); }
        }
        public void Dispose() { lock (sync) { if (handle != IntPtr.Zero) { TerminateJobObject(handle, 125); CloseHandle(handle); handle = IntPtr.Zero; } } }
        [StructLayout(LayoutKind.Sequential)] private struct BasicLimit { public long ProcessTime, JobTime; public uint Flags; public UIntPtr Min, Max; public uint Active; public UIntPtr Affinity; public uint Priority, Scheduling; }
        [StructLayout(LayoutKind.Sequential)] private struct IoCounters { public ulong Read, Write, Other, ReadBytes, WriteBytes, OtherBytes; }
        [StructLayout(LayoutKind.Sequential)] private struct ExtendedLimit { public BasicLimit Basic; public IoCounters Io; public UIntPtr ProcessMemory, JobMemory, PeakProcess, PeakJob; }
        [DllImport("kernel32.dll", CharSet = CharSet.Unicode)] private static extern IntPtr CreateJobObject(IntPtr attributes, string name);
        [DllImport("kernel32.dll")] private static extern bool SetInformationJobObject(IntPtr job, int type, ref ExtendedLimit info, uint length);
        [DllImport("kernel32.dll")] private static extern bool AssignProcessToJobObject(IntPtr job, IntPtr process);
        [DllImport("kernel32.dll")] private static extern bool TerminateJobObject(IntPtr job, uint code);
        [DllImport("kernel32.dll")] private static extern bool CloseHandle(IntPtr handle);
    }
}
