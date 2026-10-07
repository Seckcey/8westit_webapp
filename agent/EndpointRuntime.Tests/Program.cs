using System;
using System.Collections.Generic;
using System.Diagnostics;
using System.IO;
using System.Linq;
using System.Text;
using System.Threading;
using System.Threading.Tasks;
using System.Security.Cryptography;
using System.Web.Script.Serialization;
using EightWest.Endpoint;

internal static class Program
{
    private static string powershell = Path.Combine(Environment.GetFolderPath(Environment.SpecialFolder.Windows), "System32", "WindowsPowerShell", "v1.0", "powershell.exe");
    private static int checks;
    private static void Check(bool condition, string message)
    { if (!condition) throw new Exception(message); checks++; Console.WriteLine("PASS " + message); }
    public static int Main(string[] args)
    { try { Run(args).GetAwaiter().GetResult(); return 0; } catch (Exception e) { Console.Error.WriteLine(e); return 1; } }
    private static string[] Command(string script) => new[] { powershell, "-NoLogo", "-NoProfile", "-NonInteractive", "-EncodedCommand", Convert.ToBase64String(Encoding.Unicode.GetBytes(script)) };
    private static string StartSyntheticChild(string directory)
    {
        var sleep = Convert.ToBase64String(Encoding.Unicode.GetBytes("[Threading.Thread]::Sleep(90000)"));
        return "$start=[Diagnostics.ProcessStartInfo]::new(); $start.FileName='" + powershell.Replace("'", "''")
            + "'; $start.Arguments='-NoLogo -NoProfile -NonInteractive -EncodedCommand " + sleep
            + "'; $start.WorkingDirectory='" + directory.Replace("'", "''")
            + "'; $start.UseShellExecute=$false; $start.CreateNoWindow=$true; $child=[Diagnostics.Process]::Start($start); ";
    }
    private static async Task<RuntimeOutput> Until(CodexExecutionRuntime runtime, string id, Func<RuntimeOutput, bool> ready)
    {
        var watch = Stopwatch.StartNew(); long? after = null; RuntimeOutput last = null;
        var chunks = new List<RuntimeChunk>();
        while (watch.ElapsedMilliseconds < 10000)
        {
            var output = await runtime.Read(id, after, 65536, 200, CancellationToken.None);
            foreach (var chunk in output.Chunks)
            {
                if (after != null && chunk.Sequence <= after) throw new Exception("fixture received repeated or unordered output");
                chunks.Add(chunk);
                after = chunk.Sequence; // Acknowledge only bytes actually returned by this bounded read.
            }
            if (chunks.Sum(chunk => chunk.Bytes.Length) > 65536) throw new Exception("fixture output exceeded its bound");
            last = new RuntimeOutput(chunks.ToArray(), output.NextSequence, output.Exited, output.ExitCode, output.Closed, output.Failure);
            if (ready(last)) return last;
        }
        // This harness runs only fixed synthetic commands. Retain bounded output
        // and process evidence when a child-launch fixture fails on hosted Windows.
        if (last != null)
        {
            var diagnostic = new JavaScriptSerializer().Serialize(new { process = id, last.Exited, last.Closed, last.ExitCode,
                last.Failure, output = string.Concat(last.Chunks.Select(c => Encoding.UTF8.GetString(c.Bytes))) });
            Console.Error.WriteLine("synthetic fixture timeout: " + diagnostic.Substring(0, Math.Min(diagnostic.Length, 4096)));
        }
        throw new TimeoutException("process did not reach expected state: " + id + " exited=" + last?.Exited
            + " closed=" + last?.Closed + " exitCodePresent=" + last?.ExitCode.HasValue + " nextSequence=" + last?.NextSequence);
    }
    private static string Output(RuntimeOutput result, string stream = "stdout") => string.Concat(result.Chunks.Where(c => c.Stream == stream).Select(c => Encoding.UTF8.GetString(c.Bytes)));
    private static bool RuntimeProcessMatches(Func<string> readExecutable, Func<bool> hasExited, string executable)
    {
        try
        {
            var actual = readExecutable();
            if (!string.IsNullOrEmpty(actual)) return string.Equals(actual, executable, StringComparison.OrdinalIgnoreCase);
            if (hasExited()) return false;
            throw new IOException("Cannot identify a live runtime process during the orphan check.");
        }
        // .NET Framework can return a null module or throw from FileName as an
        // enumerated process exits. Unknown identity is safe to omit only when
        // that same Process confirms exit; a live or unqueryable process fails.
        catch (InvalidOperationException) when (hasExited()) { return false; }
        catch (System.ComponentModel.Win32Exception) when (hasExited()) { return false; }
        catch (NullReferenceException) when (hasExited()) { return false; }
    }
    private static int RuntimeProcessCount(string executable)
    {
        var count = 0;
        foreach (var process in Process.GetProcessesByName(Path.GetFileNameWithoutExtension(executable)))
            using (process)
            {
                if (RuntimeProcessMatches(() => process.MainModule?.FileName, () => process.HasExited, executable)) count++;
            }
        return count;
    }
    private static ProcessStartInfo NativeStartInfo(string executable, string directory)
    {
        var start = new ProcessStartInfo(executable, "exec-server --listen stdio") { WorkingDirectory = directory };
        start.EnvironmentVariables.Clear();
        foreach (var item in CodexExecutionRuntime.CleanEnvironment()) start.EnvironmentVariables[item.Key] = item.Value;
        start.EnvironmentVariables["CODEX_HOME"] = directory;
        return start;
    }
    private static async Task StartupChecks(string executable, string root)
    {
        Check(RuntimeProcessMatches(() => executable, () => false, executable), "orphan census counts a matching live executable");
        Check(!RuntimeProcessMatches(() => Path.Combine(root, "other.exe"), () => false, executable), "orphan census excludes a positively identified different executable");
        Check(!RuntimeProcessMatches(() => null, () => true, executable), "orphan census omits a null module only after confirmed exit");
        var liveNullRefused = false;
        try { RuntimeProcessMatches(() => null, () => false, executable); }
        catch (IOException) { liveNullRefused = true; }
        Check(liveNullRefused, "orphan census refuses an unidentified live process");
        foreach (var failure in new Exception[] { new InvalidOperationException(), new System.ComponentModel.Win32Exception(5), new NullReferenceException() })
        {
            Check(!RuntimeProcessMatches(() => throw failure, () => true, executable), "orphan census accepts confirmed exit after " + failure.GetType().Name);
            var liveRefused = false;
            try { RuntimeProcessMatches(() => throw failure, () => false, executable); }
            catch (Exception error) { liveRefused = ReferenceEquals(error, failure); }
            Check(liveRefused, "orphan census preserves live query failure " + failure.GetType().Name);
        }
        var exitQueryRefused = false;
        try { RuntimeProcessMatches(() => null, () => throw new System.ComponentModel.Win32Exception(5), executable); }
        catch (System.ComponentModel.Win32Exception) { exitQueryRefused = true; }
        Check(exitQueryRefused, "orphan census refuses an unqueryable exit state");
        var originalEncoding = Console.InputEncoding;
        try
        {
            foreach (var encoding in new Encoding[] { new UTF8Encoding(true), new UTF8Encoding(false), Encoding.GetEncoding(437) })
            {
                Console.InputEncoding = encoding; // Fixture only: production never changes this process-global setting.
                var before = Console.InputEncoding;
                var home = Path.Combine(root, Guid.NewGuid().ToString("N")); Directory.CreateDirectory(home);
                using (var runtime = await CodexExecutionRuntime.Start(executable, home, CancellationToken.None))
                {
                    var file = Path.Combine(home, "unicode.txt");
                    var expected = "caf\u00e9 \u2603 \ud83d\ude80";
                    await runtime.WriteFile(file, Encoding.UTF8.GetBytes(expected), CancellationToken.None);
                    Check(Encoding.UTF8.GetString(await runtime.ReadFileBlock(file, 0, 100, CancellationToken.None)) == expected
                        && Console.InputEncoding.CodePage == before.CodePage && Console.InputEncoding.GetPreamble().SequenceEqual(before.GetPreamble()),
                        "byte-exact Unicode RPC preserves console encoding " + encoding.CodePage + " preamble=" + encoding.GetPreamble().Length);
                }
            }
            Console.InputEncoding = new UTF8Encoding(true);
            var homes = Enumerable.Range(0, 3).Select(_ => Path.Combine(root, Guid.NewGuid().ToString("N"))).ToArray();
            foreach (var home in homes) Directory.CreateDirectory(home);
            var starts = homes.Select(home => Task.Run(() => CodexExecutionRuntime.Start(executable, home, CancellationToken.None))).ToArray();
            try
            {
                var runtimes = await Task.WhenAll(starts);
                Check(runtimes.Select(runtime => runtime.SessionId).Distinct().Count() == 3, "concurrent starts retain three independent handshake/pipe sessions");
            }
            finally { foreach (var start in starts) if (start.Status == TaskStatus.RanToCompletion) start.Result.Dispose(); }
        }
        finally { Console.InputEncoding = originalEncoding; }

        // Allow the deliberately disposed runtime jobs to finish before measuring only failed starts.
        for (var attempt = 0; attempt < 50 && RuntimeProcessCount(executable) != 0; attempt++) await Task.Delay(20);
        var baselineProcesses = RuntimeProcessCount(executable);
        // Warm framework exception/cancellation machinery before measuring repeated
        // failures, so one-time CLR handles are not mistaken for leaked pipe handles.
        using (var warmJob = new EndpointProcessJob())
        {
            try { using (EndpointRuntimeProcess.Start(NativeStartInfo(Path.Combine(root, "missing.exe"), root), warmJob)) { } }
            catch (System.ComponentModel.Win32Exception) { }
            warmJob.Dispose();
            try { using (EndpointRuntimeProcess.Start(NativeStartInfo(executable, root), warmJob)) { } }
            catch (IOException) { }
        }
        using (var warmCancellation = new CancellationTokenSource(1))
        {
            try { using (await CodexExecutionRuntime.Start(executable, root, warmCancellation.Token)) { } }
            catch (OperationCanceledException) { }
            catch (IOException) { if (!warmCancellation.IsCancellationRequested) throw; }
        }
        await Task.Delay(250); GC.Collect(); GC.WaitForPendingFinalizers();
        using var self = Process.GetCurrentProcess(); self.Refresh(); var baselineHandles = self.HandleCount;
        for (var attempt = 0; attempt < 5; attempt++)
        {
            using var job = new EndpointProcessJob();
            var refused = false;
            try { using (EndpointRuntimeProcess.Start(NativeStartInfo(Path.Combine(root, "missing.exe"), root), job)) { } }
            catch (System.ComponentModel.Win32Exception) { refused = true; }
            Check(refused, "native launch failure closes its pipe handles " + attempt);
            job.Dispose(); refused = false;
            try { using (EndpointRuntimeProcess.Start(NativeStartInfo(executable, root), job)) { } }
            catch (IOException error) { refused = error.Message == "runtime_job_unavailable"; }
            Check(refused, "failed job assignment refuses the still-suspended runtime " + attempt);
        }
        for (var attempt = 0; attempt < 3; attempt++)
        {
            using var cancellation = new CancellationTokenSource(1);
            var refused = false;
            try { using (await CodexExecutionRuntime.Start(executable, root, cancellation.Token)) { } }
            catch (OperationCanceledException) { refused = true; }
            catch (IOException) { refused = cancellation.IsCancellationRequested; }
            Check(refused, "cancelled initialization returns no usable session " + attempt);
        }
        for (var attempt = 0; attempt < 100 && RuntimeProcessCount(executable) != baselineProcesses; attempt++) await Task.Delay(20);
        Check(RuntimeProcessCount(executable) == baselineProcesses, "failed launches, assignment and initialization leave no runtime orphan");
        await Task.Delay(250); GC.Collect(); GC.WaitForPendingFinalizers(); self.Refresh();
        Check(self.HandleCount <= baselineHandles + 2, "repeated failed startup does not leak pipe/process handles (before=" + baselineHandles + ", after=" + self.HandleCount + ")");
    }
    private static TerminalGrant Grant(string command, string directory, string context = "user", bool tty = false)
    {
        var now = DateTimeOffset.UtcNow.ToUnixTimeMilliseconds();
        var payload = new JavaScriptSerializer().Serialize(new { action_id = Guid.NewGuid().ToString("N"), run_id = Guid.NewGuid().ToString("N"), session_id = Guid.NewGuid().ToString("N"), command, working_directory = directory,
            execution_context = context, runtime = TerminalExecution.Runtime, tty, timeout_seconds = 60, expires_at = now / 1000 + 60 });
        using (var sha = SHA256.Create()) return TerminalGrant.Parse(payload,
            BitConverter.ToString(sha.ComputeHash(Encoding.UTF8.GetBytes(TerminalExecution.Contract + "\n" + payload))).Replace("-", "").ToLowerInvariant(), now, 0);
    }
    private static async Task Run(string[] args)
    {
        if (args.Length < 1 || args.Length > 2 || !File.Exists(args[0])) throw new ArgumentException("Pass the official pinned Codex executable path and optional required TTY capability.");
        if (args.Length == 2)
        {
            if (args[1] != "--tty-required" && args[1] != "--tty-unavailable") throw new ArgumentException("Invalid required TTY capability.");
            Check(CodexExecutionRuntime.SupportsTty == (args[1] == "--tty-required"), "actual Windows TTY API capability matches this required CI lane");
        }
        var root = Path.Combine(Path.GetTempPath(), "westy-executor-test-" + Guid.NewGuid().ToString("N"));
        Directory.CreateDirectory(root);
        Exception primaryFailure = null;
        try
        {
            await StartupChecks(Path.GetFullPath(args[0]), root);
            var wrong = Path.Combine(root, "wrong.exe"); File.WriteAllText(wrong, "not-the-runtime");
            var rejected = false;
            try { using (await CodexExecutionRuntime.Start(wrong, root, CancellationToken.None)) { } }
            catch (InvalidOperationException e) { rejected = e.Message == "runtime_digest_mismatch"; }
            Check(rejected, "modified runtime rejected before execution");
            Environment.SetEnvironmentVariable("WESTY_SYNTHETIC_SECRET", "never-forward-this");
            Check(!CodexExecutionRuntime.CleanEnvironment().ContainsKey("WESTY_SYNTHETIC_SECRET"), "unlisted environment secrets excluded");
            using (var runtime = await CodexExecutionRuntime.Start(args[0], root, CancellationToken.None))
            {
                Check(Guid.TryParse(runtime.SessionId, out _), "pinned runtime starts without login");
                var syntheticFile = Path.Combine(root, "sample.txt");
                await runtime.WriteFile(syntheticFile, Encoding.UTF8.GetBytes("first\nsecond\n"), CancellationToken.None);
                Check(Encoding.UTF8.GetString(await runtime.ReadFileBlock(syntheticFile, 6, 7, CancellationToken.None)) == "second\n", "actual runtime file write and bounded offset read");
                Check(Convert.ToBoolean((await runtime.Metadata(syntheticFile, CancellationToken.None))["isFile"]), "actual runtime file metadata");
                Check(((System.Collections.IEnumerable)(await runtime.ReadDirectory(root, CancellationToken.None))["entries"]).Cast<object>().Any(), "actual runtime directory listing");
                var foreignHome = Path.Combine(root, "other-owner"); Directory.CreateDirectory(foreignHome);
                using (var foreign = await CodexExecutionRuntime.Start(args[0], foreignHome, CancellationToken.None))
                {
                    Check(await foreign.Write("input", "foreign-write", Encoding.UTF8.GetBytes("must-not-arrive\n"), CancellationToken.None) == "unknownProcess", "process input cannot cross executor sessions");
                }
                await runtime.StartProcess("plain", Command("[Console]::WriteLine('ready'); [Console]::Error.WriteLine('diagnostic'); exit 7"), root, false, false, CancellationToken.None);
                var result = await Until(runtime, "plain", r => r.Closed);
                Check(result.Exited && result.ExitCode == 7 && Output(result).Contains("ready") && Output(result, "stderr").Contains("diagnostic"), "exit code and separated stdout/stderr preserved");
                rejected = false;
                try { await runtime.StartProcess("plain", Command("'duplicate'"), root, false, false, CancellationToken.None); }
                catch (RuntimeRpcException) { rejected = true; }
                Check(rejected, "duplicate process identity cannot replay");
                await runtime.StartProcess("input", Command("[Console]::WriteLine('ready'); while($true){$s=[Console]::ReadLine(); if($null -eq $s){break}; [Console]::WriteLine('echo:'+ $s)}"), root, false, true, CancellationToken.None);
                var first = await Until(runtime, "input", r => Output(r).Contains("ready"));
                Check(await runtime.Write("input", "input-1", Encoding.UTF8.GetBytes("hello\n"), CancellationToken.None) == "accepted", "follow-up input accepted");
                Check(await runtime.Write("input", "input-1", Encoding.UTF8.GetBytes("hello\n"), CancellationToken.None) == "accepted", "duplicate write receipt recovered");
                result = await Until(runtime, "input", r => Output(r).Contains("echo:hello"));
                Check(Output(result).Split(new[] { "echo:hello" }, StringSplitOptions.None).Length == 2, "same write identity executes only once");
                var cursor = first.Chunks.Max(c => c.Sequence);
                result = await runtime.Read("input", cursor, 65536, 0, CancellationToken.None);
                Check(result.Chunks.All(c => c.Sequence > cursor) && Output(result).Contains("echo:hello"), "sequence cursor returns fresh output without a gap");
                await runtime.Terminate("input", CancellationToken.None);
                result = await Until(runtime, "input", r => r.Closed);
                Check(result.Exited, "Stop settles a running input process");
                if (CodexExecutionRuntime.SupportsTty)
                {
                await runtime.StartProcess("tty-input", Command("[Console]::WriteLine('tty-input-ready'); $line=[Console]::ReadLine(); [Console]::WriteLine('tty-echo:'+ $line); exit 0"), root, true, false, CancellationToken.None);
                result = await Until(runtime, "tty-input", r => Output(r, "pty").Contains("tty-input-ready"));
                Check(await runtime.Write("tty-input", "tty-write-1", Encoding.UTF8.GetBytes("hello-tty\n"), CancellationToken.None) == "accepted", "ConPTY accepts follow-up input");
                result = await Until(runtime, "tty-input", r => r.Closed);
                Check(result.Exited && result.ExitCode == 0 && Output(result, "pty").Contains("tty-echo:hello-tty"), "ConPTY natural exit drains actual follow-up output");
                var terminalPidFile = Path.Combine(root, "terminal.pid");
                var terminalDescendantFile = Path.Combine(root, "terminal-child.pid");
                var terminalStartedAt = DateTime.UtcNow;
                await runtime.StartProcess("terminal", Command("[IO.File]::WriteAllText('" + terminalPidFile.Replace("'", "''") + "',[string]$PID); "
                    + "[Console]::WriteLine('synthetic-before-child-launch'); "
                    + StartSyntheticChild(root)
                    + "[IO.File]::WriteAllText('" + terminalDescendantFile.Replace("'", "''") + "',[string]$child.Id); [Console]::WriteLine('terminal-ready'); Start-Sleep -Seconds 90"), root, true, false, CancellationToken.None);
                result = await Until(runtime, "terminal", r => r.Chunks.Any(c => Encoding.UTF8.GetString(c.Bytes).Contains("terminal-ready")));
                Check(result.Chunks.Count > 0, "Windows ConPTY terminal emits output");
                using (var terminalChild = Process.GetProcessById(int.Parse(File.ReadAllText(terminalPidFile))))
                using (var terminalDescendant = Process.GetProcessById(int.Parse(File.ReadAllText(terminalDescendantFile))))
                {
                    // Hold the exact live process before Stop; a later PID lookup can observe reuse.
                    Check(terminalChild.Handle != IntPtr.Zero && !terminalChild.HasExited
                        && terminalChild.StartTime.ToUniversalTime() >= terminalStartedAt.AddSeconds(-1)
                        && string.Equals(terminalChild.MainModule.FileName, powershell, StringComparison.OrdinalIgnoreCase),
                        "ConPTY child identity is held before Stop");
                    Check(terminalDescendant.Handle != IntPtr.Zero && !terminalDescendant.HasExited
                        && terminalDescendant.StartTime.ToUniversalTime() >= terminalStartedAt.AddSeconds(-1)
                        && string.Equals(terminalDescendant.MainModule.FileName, powershell, StringComparison.OrdinalIgnoreCase),
                        "ConPTY descendant identity is held before Stop");
                    await runtime.Terminate("terminal", CancellationToken.None);
                    try { Check((await Until(runtime, "terminal", r => r.Closed)).Exited, "Stop settles Windows ConPTY process"); }
                    catch (TimeoutException)
                    {
                        Console.Error.WriteLine("ConPTY drain timeout: heldChildExited=" + terminalChild.HasExited + " heldDescendantExited=" + terminalDescendant.HasExited);
                        throw;
                    }
                    Check(terminalChild.WaitForExit(1000), "the exact held ConPTY child has exited after its confirmed Stop receipt");
                    Check(terminalDescendant.WaitForExit(1000), "the exact held ConPTY descendant has exited after its confirmed Stop receipt");
                }
                }
                else
                {
                    var refusedMarker = Path.Combine(root, "unsupported-tty-must-not-run.txt");
                    rejected = false;
                    try { await runtime.StartProcess("unsupported-tty", Command("[IO.File]::WriteAllText('" + refusedMarker.Replace("'", "''") + "','unexpected')"), root, true, false, CancellationToken.None); }
                    catch (NotSupportedException error) { rejected = error.Message == "runtime_tty_unsupported"; }
                    Check(rejected && !File.Exists(refusedMarker), "unsupported TTY is refused before process/start with no command effects");
                    rejected = false;
                    try { await runtime.Read("unsupported-tty", null, 4096, 0, CancellationToken.None); }
                    catch (RuntimeRpcException) { rejected = true; }
                    Check(rejected, "unsupported TTY created no executor process identity");
                    await runtime.StartProcess("after-tty-refusal", Command("[Console]::WriteLine('pipe-still-available'); exit 0"), root, false, false, CancellationToken.None);
                    result = await Until(runtime, "after-tty-refusal", r => r.Closed);
                    Check(result.Exited && result.ExitCode == 0 && Output(result).Contains("pipe-still-available"), "ordinary piped commands remain available after unsupported TTY refusal");
                }
                var pidFile = Path.Combine(root, "child.pid");
                var quote = pidFile.Replace("'", "''");
                var childStartedAt = DateTime.UtcNow;
                await runtime.StartProcess("tree", Command("[Console]::WriteLine('synthetic-before-child-launch'); " + StartSyntheticChild(root)
                    + "[IO.File]::WriteAllText('" + quote + "',[string]$child.Id); [Threading.Thread]::Sleep(90000)"), root, false, false, CancellationToken.None);
                await Until(runtime, "tree", r => File.Exists(pidFile));
                Check(File.Exists(pidFile), "synthetic descendant started");
                var childPid = int.Parse(File.ReadAllText(pidFile));
                using (var child = Process.GetProcessById(childPid))
                {
                    Check(child.Handle != IntPtr.Zero && !child.HasExited && child.StartTime.ToUniversalTime() >= childStartedAt.AddSeconds(-1)
                        && string.Equals(child.MainModule.FileName, powershell, StringComparison.OrdinalIgnoreCase),
                        "non-TTY descendant identity is held before transport disposal");
                    runtime.Dispose();
                    Check(child.WaitForExit(5000), "transport disposal terminates the exact held descendant");
                }
                rejected = false;
                try { await runtime.Read("tree", null, 4096, 0, CancellationToken.None); }
                catch (ObjectDisposedException) { rejected = true; }
                Check(rejected, "lost transport stays unknown instead of reconnecting or replaying");
            }
            Check(!File.Exists(Path.Combine(root, "auth.json")), "execution needs no Codex auth file");
            var changed = Grant("'original'", root); changed.command = "'replacement'";
            rejected = false;
            try { changed.Validate(); } catch (InvalidOperationException) { rejected = true; }
            Check(rejected, "grant mutation cannot substitute command after validation");
            var terminal = new TerminalExecution(args[0], root);
            var taskGrant = Grant("[Console]::WriteLine('terminal-task-ready'); $line=[Console]::ReadLine(); [Console]::WriteLine('reply:'+ $line)", root);
            var supplied = false;
            var final = await terminal.Execute(taskGrant, (progress, cancel) => {
                var control = new TerminalControl { state = "running" };
                if (!supplied && progress.stdout.Contains("terminal-task-ready")) { supplied = true; control.input = new TerminalInput { sequence = 1, write_id = Guid.NewGuid().ToString("N"), chars = "from-task\n" }; }
                return Task.FromResult(control);
            }, CancellationToken.None);
            Check(final.state == "completed" && final.exit_code == 0 && final.stdout.Contains("reply:from-task") && final.input_sequence == 1, "shared task executor continues stdin and returns actual verified output");
            var revoke = Grant("[Console]::WriteLine('running-before-stop'); Start-Sleep -Seconds 90", root);
            final = await terminal.Execute(revoke, (progress, cancel) => Task.FromResult(new TerminalControl { state = progress.stdout.Contains("running-before-stop") ? "cancelled" : "running" }), CancellationToken.None);
            Check(final.state == "unknown" && final.exit_code == null && final.stdout.Contains("running-before-stop"), "task lease revocation preserves output and reports unknown effects");
            var peerGrant = Grant("[Console]::WriteLine('peer-proof')", root);
            var startCount = 0; var stopCount = 0; var actualCapabilityAdvertised = false; var currentStartCapability = false; TerminalProgress returned = null;
            var serializer = new JavaScriptSerializer();
            Func<string, object, CancellationToken, Task<TerminalReply>> transport = (operation, data, cancel) =>
            {
                if (operation == "terminal_poll")
                {
                    var presence = serializer.Deserialize<Dictionary<string, object>>(serializer.Serialize(data));
                    actualCapabilityAdvertised = presence.Count == 2 && (string)presence["runtime"] == TerminalExecution.Runtime
                        && presence["tty_supported"] is bool && (bool)presence["tty_supported"] == CodexExecutionRuntime.SupportsTty;
                    return Task.FromResult(new TerminalReply { State = "claimed", Grant = peerGrant });
                }
                if (operation == "terminal_start")
                {
                    var start = serializer.Deserialize<Dictionary<string, object>>(serializer.Serialize(data));
                    currentStartCapability = start.Count == 4 && start["tty_supported"] is bool
                        && (bool)start["tty_supported"] == CodexExecutionRuntime.SupportsTty;
                    startCount++; return Task.FromResult(new TerminalReply { State = "running" });
                }
                if (operation == "terminal_stop") { stopCount++; return Task.FromResult(new TerminalReply { State = "stopped" }); }
                var fields = serializer.Deserialize<Dictionary<string, object>>(serializer.Serialize(data));
                returned = serializer.ConvertToType<TerminalProgress>(fields["progress"]);
                return Task.FromResult(new TerminalReply { State = returned.state });
            };
            using var peer = new TerminalPeer(args[0], Path.Combine(root, "peer"), transport);
            Check(await peer.RunOnce(null, null, CancellationToken.None) == "completed" && returned.stdout.Contains("peer-proof") && startCount == 1,
                "native participant authenticates start, streams output and delivers verified final receipt");
            Check(actualCapabilityAdvertised, "native presence advertises actual TTY API capability separately from ordinary execution");
            Check(currentStartCapability, "authenticated native start reports current actual TTY capability after any local approval");
            await peer.RunOnce(null, null, CancellationToken.None);
            Check(startCount == 1 && stopCount == 2, "durable native receipt rejects reconnect replay before start");
            Check(!Directory.GetFiles(Path.Combine(root, "peer"), "*.receipt", SearchOption.AllDirectories).Any(p => File.ReadAllText(p).Contains("peer-proof")),
                "durable receipt does not retain script or output");
            var wrongContext = false;
            var wirePayload = serializer.Serialize(new { peerGrant.action_id, peerGrant.run_id, peerGrant.session_id, peerGrant.command, peerGrant.working_directory,
                peerGrant.execution_context, peerGrant.runtime, peerGrant.tty, peerGrant.timeout_seconds, peerGrant.expires_at });
            var wire = serializer.Deserialize<Dictionary<string, object>>(serializer.Serialize(new { ok = true, state = "claimed",
                terminal = new { contract = TerminalExecution.Contract, payload_json = wirePayload, fingerprint = peerGrant.fingerprint, approval_required = false, effect = "Print synthetic text" },
                server_unix_ms = DateTimeOffset.UtcNow.ToUnixTimeMilliseconds() }));
            try { TerminalReply.Parse(wire, "terminal_poll", "system", null, 0); } catch (InvalidOperationException) { wrongContext = true; }
            Check(wrongContext, "service rejects a signed-in-user grant rather than elevating it");
            wrongContext = false;
            try { TerminalReply.Parse(wire, "terminal_poll", "user", Guid.NewGuid().ToString("N"), 0); } catch (InvalidOperationException) { wrongContext = true; }
            Check(wrongContext, "companion refuses a grant for another logon pairing");
            var approvalCalled = false;
            using var dangerous = new TerminalPeer(args[0], Path.Combine(root, "review"), (operation, data, token) => Task.FromResult(
                operation == "terminal_poll" ? new TerminalReply { State = "claimed", Grant = Grant("Write-Output 'approval-fixture'", root), ApprovalRequired = true }
                : operation == "terminal_stop" ? new TerminalReply { State = "stopped" } : throw new Exception("declined work reached start")));
            Check(await dangerous.RunOnce((grant, effect) => { approvalCalled = true; return Task.FromResult(false); }, null, CancellationToken.None) == "cancelled"
                && approvalCalled, "human decline prevents process start");
            if (!CodexExecutionRuntime.SupportsTty)
            {
                var unsupportedStops = 0;
                using var unsupported = new TerminalPeer(args[0], Path.Combine(root, "unsupported-tty"), (operation, data, token) =>
                {
                    if (operation == "terminal_poll") return Task.FromResult(new TerminalReply { State = "claimed", Grant = Grant("'must-not-run'", root, tty: true), ApprovalRequired = true });
                    if (operation == "terminal_stop") { unsupportedStops++; return Task.FromResult(new TerminalReply { State = "stopped" }); }
                    throw new Exception("unsupported TTY reached dispatch");
                });
                Check(await unsupported.RunOnce((grant, effect) => throw new Exception("unsupported TTY requested approval"), null, CancellationToken.None) == "unsupported"
                    && unsupportedStops == 1 && !Directory.Exists(Path.Combine(root, "unsupported-tty")),
                    "unsupported claimed TTY refuses before approval, durable claim and dispatch while settling its claim");
            }
            var invalidImage = Path.Combine(root, "invalid-runtime.exe");
            File.WriteAllText(invalidImage, "not the pinned runtime");
            var advertised = false;
            using (var invalid = new TerminalPeer(invalidImage, Path.Combine(root, "invalid"), (operation, data, token) =>
                { advertised = true; throw new Exception("invalid runtime advertised readiness"); }))
                Check(await invalid.RunOnce(null, null, CancellationToken.None) == "unsupported" && !advertised,
                    "altered runtime never advertises availability or claims work");
            using (CodexExecutionRuntime.LockVerifiedImage(args[0]))
            {
                var blocked = false;
                try { using (File.Open(args[0], FileMode.Open, FileAccess.Write, FileShare.ReadWrite)) { } }
                catch (IOException) { blocked = true; }
                Check(blocked, "verified presence lease prevents runtime replacement while cached");
            }
            Console.WriteLine(checks + " assertions passed.");
        }
        catch (Exception error) { primaryFailure = error; throw; }
        finally
        {
            Environment.SetEnvironmentVariable("WESTY_SYNTHETIC_SECRET", null);
            var fullRoot = Path.GetFullPath(root);
            try
            {
                if (Path.GetDirectoryName(fullRoot).Equals(Path.GetFullPath(Path.GetTempPath()).TrimEnd(Path.DirectorySeparatorChar), StringComparison.OrdinalIgnoreCase)
                    && Path.GetFileName(fullRoot).StartsWith("westy-executor-test-", StringComparison.Ordinal)) Directory.Delete(fullRoot, true);
            }
            catch (Exception cleanup)
            {
                Console.Error.WriteLine("Synthetic fixture cleanup failed: " + cleanup);
                if (primaryFailure == null) throw;
            }
        }
    }
}
