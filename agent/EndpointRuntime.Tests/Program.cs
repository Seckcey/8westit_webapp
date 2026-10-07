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
    private static async Task<RuntimeOutput> Until(CodexExecutionRuntime runtime, string id, Func<RuntimeOutput, bool> ready)
    {
        var watch = Stopwatch.StartNew();
        while (watch.ElapsedMilliseconds < 10000)
        { var output = await runtime.Read(id, null, 65536, 200, CancellationToken.None); if (ready(output)) return output; }
        throw new TimeoutException("process did not reach expected state: " + id);
    }
    private static string Output(RuntimeOutput result, string stream = "stdout") => string.Concat(result.Chunks.Where(c => c.Stream == stream).Select(c => Encoding.UTF8.GetString(c.Bytes)));
    private static TerminalGrant Grant(string command, string directory, string context = "user")
    {
        var now = DateTimeOffset.UtcNow.ToUnixTimeMilliseconds();
        var payload = new JavaScriptSerializer().Serialize(new { action_id = Guid.NewGuid().ToString("N"), run_id = Guid.NewGuid().ToString("N"), session_id = Guid.NewGuid().ToString("N"), command, working_directory = directory,
            execution_context = context, runtime = TerminalExecution.Runtime, tty = false, timeout_seconds = 60, expires_at = now / 1000 + 60 });
        using (var sha = SHA256.Create()) return TerminalGrant.Parse(payload,
            BitConverter.ToString(sha.ComputeHash(Encoding.UTF8.GetBytes(TerminalExecution.Contract + "\n" + payload))).Replace("-", "").ToLowerInvariant(), now, 0);
    }
    private static async Task Run(string[] args)
    {
        if (args.Length != 1 || !File.Exists(args[0])) throw new ArgumentException("Pass the official pinned Codex executable path.");
        var root = Path.Combine(Path.GetTempPath(), "westy-executor-test-" + Guid.NewGuid().ToString("N"));
        Directory.CreateDirectory(root);
        try
        {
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
                await runtime.StartProcess("terminal", Command("[Console]::WriteLine('terminal-ready'); Start-Sleep -Seconds 90"), root, true, false, CancellationToken.None);
                result = await Until(runtime, "terminal", r => r.Chunks.Any(c => Encoding.UTF8.GetString(c.Bytes).Contains("terminal-ready")));
                Check(result.Chunks.Count > 0, "Windows ConPTY terminal emits output");
                await runtime.Terminate("terminal", CancellationToken.None);
                Check((await Until(runtime, "terminal", r => r.Closed)).Exited, "Stop settles Windows ConPTY process");
                var pidFile = Path.Combine(root, "child.pid");
                var quote = pidFile.Replace("'", "''");
                await runtime.StartProcess("tree", Command("$child=Start-Process -FilePath '" + powershell.Replace("'", "''") + "' -ArgumentList '-NoProfile -NonInteractive -Command Start-Sleep -Seconds 90' -WindowStyle Hidden -PassThru; [IO.File]::WriteAllText('" + quote + "',[string]$child.Id); Start-Sleep -Seconds 90"), root, false, false, CancellationToken.None);
                var watch = Stopwatch.StartNew();
                while (!File.Exists(pidFile) && watch.ElapsedMilliseconds < 10000) await Task.Delay(50);
                Check(File.Exists(pidFile), "synthetic descendant started");
                var childPid = int.Parse(File.ReadAllText(pidFile));
                runtime.Dispose();
                var childExited = false;
                try { using (var child = Process.GetProcessById(childPid)) childExited = child.WaitForExit(5000); }
                catch (ArgumentException) { childExited = true; }
                Check(childExited, "transport disposal terminates descendants");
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
            var startCount = 0; var stopCount = 0; TerminalProgress returned = null;
            var serializer = new JavaScriptSerializer();
            Func<string, object, CancellationToken, Task<TerminalReply>> transport = (operation, data, cancel) =>
            {
                if (operation == "terminal_poll") return Task.FromResult(new TerminalReply { State = "claimed", Grant = peerGrant });
                if (operation == "terminal_start") { startCount++; return Task.FromResult(new TerminalReply { State = "running" }); }
                if (operation == "terminal_stop") { stopCount++; return Task.FromResult(new TerminalReply { State = "stopped" }); }
                var fields = serializer.Deserialize<Dictionary<string, object>>(serializer.Serialize(data));
                returned = serializer.ConvertToType<TerminalProgress>(fields["progress"]);
                return Task.FromResult(new TerminalReply { State = returned.state });
            };
            using var peer = new TerminalPeer(args[0], Path.Combine(root, "peer"), transport);
            Check(await peer.RunOnce(null, null, CancellationToken.None) == "completed" && returned.stdout.Contains("peer-proof") && startCount == 1,
                "native participant authenticates start, streams output and delivers verified final receipt");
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
        finally
        {
            Environment.SetEnvironmentVariable("WESTY_SYNTHETIC_SECRET", null);
            var fullRoot = Path.GetFullPath(root);
            if (Path.GetDirectoryName(fullRoot).Equals(Path.GetFullPath(Path.GetTempPath()).TrimEnd(Path.DirectorySeparatorChar), StringComparison.OrdinalIgnoreCase)
                && Path.GetFileName(fullRoot).StartsWith("westy-executor-test-", StringComparison.Ordinal)) Directory.Delete(fullRoot, true);
        }
    }
}
