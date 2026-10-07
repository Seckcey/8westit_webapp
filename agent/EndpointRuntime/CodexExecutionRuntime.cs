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
        private const int MaxWireCharacters = 2 * 1024 * 1024;
        private readonly Process process = new Process();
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
                process.StartInfo = new ProcessStartInfo(Path.GetFullPath(executable),
                    "exec-server --listen stdio -c analytics.enabled=false -c otel.exporter=\"none\" -c otel.trace_exporter=\"none\" -c cli_auth_credentials_store=\"file\"")
                {
                    UseShellExecute = false, CreateNoWindow = true, WorkingDirectory = runtimeHome,
                    RedirectStandardInput = true, RedirectStandardOutput = true, RedirectStandardError = true,
                    StandardOutputEncoding = new UTF8Encoding(false, true), StandardErrorEncoding = new UTF8Encoding(false, true)
                };
                var environment = CleanEnvironment();
                environment["CODEX_HOME"] = runtimeHome;
                // Keep helper startup away from user configuration and model credentials.
                process.StartInfo.EnvironmentVariables.Clear();
                foreach (var entry in environment) process.StartInfo.EnvironmentVariables[entry.Key] = entry.Value;
                if (!process.Start()) throw new InvalidOperationException("runtime_start_failed");
                // No work is sent until every descendant is covered by kill-on-close.
                job.Assign(process);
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
                process.Dispose();
            }
        }
        [StructLayout(LayoutKind.Sequential)] private struct FileInformation
        { public uint Attributes; public System.Runtime.InteropServices.ComTypes.FILETIME Creation, Access, Write; public uint Volume, SizeHigh, SizeLow, Links, IndexHigh, IndexLow; }
        [DllImport("kernel32.dll", CharSet = CharSet.Unicode, SetLastError = true)] private static extern SafeFileHandle CreateFile(string path, uint access, uint share, IntPtr security, uint disposition, uint flags, IntPtr template);
        [DllImport("kernel32.dll", SetLastError = true)] private static extern bool GetFileInformationByHandle(SafeFileHandle file, out FileInformation information);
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
